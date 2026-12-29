<?php
if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! trait_exists( 'Openly_Bk_More', false ) ) require_once __DIR__ . '/trait-openly-bk-more.php';
if ( ! trait_exists( 'Openly_Bk_Care', false ) ) require_once __DIR__ . '/trait-openly-bk-care.php';
if ( ! trait_exists( 'Openly_Bk_News', false ) ) require_once __DIR__ . '/trait-openly-bk-news.php';

/**
 * Openly booking core: the appointments engine shared by stores (Qwoo_Appointments, a thin
 * facade with Qwoo_Bk_Store_Port) and, later, the platform's Openly Bookings (one port per
 * business). Everything outside plain WordPress goes through the port (Openly_Bk_Port):
 * tables and the tenant, settings, the lock, the business's profile, emails, SMS, calendars,
 * payments, owner alerts, status events, cache, secrets.
 *
 * Tenant rule: every SQL string here carries {T} (the port's tenant predicate: "1=1" on a
 * store, "store_id = N" on the platform) and its tables as {services} {bookings} {staff}
 * {slots}; rows are added through the port (insert / insert_many). self::q() refuses a
 * query without {T}, and qwoo-dev/tools/check-booking-core.mjs fails on one.
 * Shared with qwoo-platform by qwoo-dev/tools/sync-booking-core.mjs: edit it here only.
 *
 * Appointments (dashboard: Appointments → Calendar, Services, Hours, Settings).
 * Plan: plans/appointments.md (phase 1: one calendar for the store, no staff yet,
 * no outside calendars yet; an iCal link out).
 *
 *   services  qwoo_appt_services: what shoppers book (length, price, payment,
 *             free time around it, places for groups, where, fixed times for classes)
 *   bookings  qwoo_appt_bookings: one row per booking (or per "busy" time the owner blocks)
 *   slots     qwoo_appt_slots: the 5-minute units a booking takes. Its primary key
 *             (resource, unit, seat) is what makes double booking impossible: two
 *             shoppers can't insert the same unit, whatever the timing.
 *             - one-to-one: resource 'r0', seat 0, the booking's id
 *             - groups: the session's time on 'r0' (seat 0, booking 0, sess = g<svc>-<unit>)
 *               and one row per place on resource = sess, seats 1..capacity
 *   settings  option qwoo_appt_settings: weekly hours, special dates, time rules, reminders
 *
 * All times are stored in UTC; hours are wall-clock times in the store's time zone
 * (wp_timezone), so 9:00 stays 9:00 across the clock change.
 *
 * Holding: picking a time takes its units with status 'held' for 10 minutes (30 once
 * it's in the cart, 60 once the order is placed). Expired holds are let go whenever
 * times are read or written, and on the tick chain (qwoo_push_tick; no cron).
 *
 * Paying: a paid service has a hidden product (one per service); the cart line carries
 * the hold (Qwoo_Appointments_Shop). A paid order confirms the booking.
 *
 * The shopper's manage link (/booking/<id>?k=<key>) is the key: an HMAC of the id and
 * the email, never stored. Bookings are personal data: removed with the shopper's account.
 */
class Openly_Bk {

    // Phase 6a: waitlist, series, packages, add-ons / visits (trait-openly-bk-more.php).
    use Openly_Bk_More;
    // Phase 6b: forms, come-back messages, no-shows, Book links (trait-openly-bk-care.php).
    use Openly_Bk_Care;
    // 1.5.0: who agreed to news and offers, the stop link, what every ad carries.
    use Openly_Bk_News;

    const VERSION     = '1.5.4';
    const BUSY_TTL    = 120;
    const UNIT        = 300; // 5 minutes
    const PAY         = [ 'free', 'full', 'deposit', 'there' ];
    const PLACES      = [ 'business', 'phone', 'video', 'customer' ];
    const SERVICE_ON  = [ 'active', 'hidden', 'off' ];
    // Statuses whose units are taken.
    const BUSY        = [ 'held', 'pending', 'requested', 'confirmed', 'done', 'noshow', 'blocked' ];
    const STEPS       = [ 0, 5, 10, 15, 20, 30, 45, 60, 90, 120 ];
    const HOLD_MIN    = 10;
    const CART_MIN    = 30;
    const ORDER_MIN   = 60;
    const MAX_RANGE   = 62; // days per slots request
    const MAX_SERVICES = 100;

    /* ---------------- the port ---------------- */

    /** @var Openly_Bk_Port|null the port in use (set by with()), else the default one. */
    private static $port = null;
    private static $default_port = null;

    /** The port used when nothing else is set (a store sets its own at load). */
    public static function set_default_port( Openly_Bk_Port $port ): void {
        self::$default_port = $port;
        self::$staff_cache  = null;
    }

    public static function port(): Openly_Bk_Port {
        $p = self::$port ?? self::$default_port;
        if ( ! $p ) throw new LogicException( 'Openly_Bk: no port set.' );
        return $p;
    }

    /** Runs $fn with $port (one business), then puts the previous one back, whatever happens. */
    public static function with( Openly_Bk_Port $port, callable $fn ) {
        $prev              = self::$port;
        self::$port        = $port;
        self::$staff_cache = null;
        try {
            return $fn();
        } finally {
            self::$port        = $prev;
            self::$staff_cache = null;
        }
    }

    /* ---------------- SQL (every string carries {T}) ---------------- */

    /** {services} {bookings} {staff} {slots} → tables, {T} → the tenant predicate; prepared with $args. */
    private static function q( string $sql, ...$args ): string {
        if ( strpos( $sql, '{T}' ) === false ) throw new LogicException( 'Openly_Bk: a query without {T}.' );
        global $wpdb;
        $p   = self::port();
        $sql = strtr( $sql, [
            '{services}' => $p->table( 'services' ), '{bookings}' => $p->table( 'bookings' ),
            '{staff}' => $p->table( 'staff' ), '{slots}' => $p->table( 'slots' ),
            '{waitlist}' => $p->table( 'waitlist' ), '{packages}' => $p->table( 'packages' ), '{passes}' => $p->table( 'passes' ),
            '{forms}' => $p->table( 'forms' ), '{signed}' => $p->table( 'signed' ), '{people}' => $p->table( 'people' ), '{T}' => '(' . $p->t() . ')',
        ] );
        return $args ? $wpdb->prepare( $sql, ...$args ) : $sql;
    }

    private static function rows( string $sql, ...$args ): array {
        global $wpdb;
        return (array) $wpdb->get_results( self::q( $sql, ...$args ), ARRAY_A );
    }

    private static function one( string $sql, ...$args ): ?array {
        global $wpdb;
        $row = $wpdb->get_row( self::q( $sql, ...$args ), ARRAY_A );
        return $row ?: null;
    }

    private static function col( string $sql, ...$args ): array {
        global $wpdb;
        return (array) $wpdb->get_col( self::q( $sql, ...$args ) );
    }

    private static function val( string $sql, ...$args ) {
        global $wpdb;
        return $wpdb->get_var( self::q( $sql, ...$args ) );
    }

    private static function run( string $sql, ...$args ) {
        global $wpdb;
        return $wpdb->query( self::q( $sql, ...$args ) );
    }

    /** UPDATE one row by id (null = NULL, everything else as text, like $wpdb->update). */
    private static function upd( string $table, array $data, int $id ) {
        $set  = [];
        $args = [];
        foreach ( $data as $k => $v ) {
            if ( ! preg_match( '/^[a-z_]+$/', (string) $k ) ) continue;
            if ( $v === null ) { $set[] = "`$k` = NULL"; continue; }
            $set[]  = "`$k` = %s";
            $args[] = $v;
        }
        if ( ! $set ) return 0;
        $args[] = $id;
        return self::run( 'UPDATE {' . $table . '} SET ' . implode( ', ', $set ) . ' WHERE id = %d AND {T}', ...$args );
    }

    private static function del( string $table, int $id ) {
        return self::run( 'DELETE FROM {' . $table . '} WHERE id = %d AND {T}', $id );
    }

    /* ---------------- basics ---------------- */

    public static function services_table() { return self::port()->table( 'services' ); }
    public static function bookings_table() { return self::port()->table( 'bookings' ); }
    public static function slots_table() { return self::port()->table( 'slots' ); }

    public static function l( string $en, string $he ): string {
        return self::port()->profile( 'lang' ) === 'he' ? $he : $en;
    }

    private static function now(): string { return gmdate( 'Y-m-d H:i:s' ); }
    private static function sql_time( int $ts ): string { return gmdate( 'Y-m-d H:i:s', $ts ); }
    private static function ts( ?string $sql ): int { return $sql ? (int) strtotime( $sql . ' UTC' ) : 0; }

    /** The business's time zone, and a date in it. */
    private static function tz(): DateTimeZone { return self::port()->profile( 'tz' ); }
    private static function fmt( string $format, int $ts, ?DateTimeZone $zone = null ): string {
        $out = (string) wp_date( $format, $ts, $zone ?: self::tz() );
        // A Hebrew business on a site whose own language is English (the platform): WordPress gives English day and month
        // names ("Thursday, 3 December" inside a Hebrew email). Same words as WordPress's he_IL.
        return self::port()->profile( 'lang' ) === 'he' && preg_match( '/[A-Za-z]/', $out ) ? strtr( $out, self::HE_DATE_WORDS ) : $out;
    }

    private const HE_DATE_WORDS = [
        'Sunday' => 'יום ראשון', 'Monday' => 'יום שני', 'Tuesday' => 'יום שלישי', 'Wednesday' => 'יום רביעי', 'Thursday' => 'יום חמישי',
        'Friday' => 'יום שישי', 'Saturday' => 'שבת', 'January' => 'ינואר', 'February' => 'פברואר', 'March' => 'מרץ', 'April' => 'אפריל',
        'May' => 'מאי', 'June' => 'יוני', 'July' => 'יולי', 'August' => 'אוגוסט', 'September' => 'ספטמבר', 'October' => 'אוקטובר',
        'November' => 'נובמבר', 'December' => 'דצמבר',
        'Sun' => 'יום א׳', 'Mon' => 'יום ב׳', 'Tue' => 'יום ג׳', 'Wed' => 'יום ד׳', 'Thu' => 'יום ה׳', 'Fri' => 'יום ו׳', 'Sat' => 'שבת',
        'Jan' => 'ינו׳', 'Feb' => 'פבר׳', 'Mar' => 'מרץ', 'Apr' => 'אפר׳', 'Jun' => 'יוני', 'Jul' => 'יולי', 'Aug' => 'אוג׳', 'Sep' => 'ספט׳',
        'Oct' => 'אוק׳', 'Nov' => 'נוב׳', 'Dec' => 'דצמ׳',
    ];

    /** The settings as saved (before cleaning). */
    private static function raw(): array {
        $s = self::port()->get( 'settings' );
        return is_array( $s ) ? $s : [];
    }

    private static function front(): string { return (string) self::port()->profile( 'front' ); }

    /** The plan includes it (or the store was never told a plan: everything on). */
    public static function plan_allows(): bool {
        return self::port()->allows();
    }

    public static function active(): bool {
        return self::plan_allows() && ! empty( self::settings()['enabled'] );
    }

    /** The tables, made or updated by the port. */
    public static function maybe_install() {
        self::port()->install();
    }

    /* ---------------- settings ---------------- */

    private static function default_hours(): array {
        // Sunday..Saturday; minutes after midnight. Israel: Sunday to Thursday, Friday morning.
        $he  = self::port()->profile( 'lang' ) === 'he';
        $day = [ [ 540, 1080 ] ];
        return $he
            ? [ $day, $day, $day, $day, $day, [ [ 540, 840 ] ], [] ]
            : [ [], $day, $day, $day, $day, $day, [] ];
    }

    public static function settings(): array {
        $s = self::raw();
        $s = is_array( $s ) ? $s : [];
        $r = is_array( $s['rules'] ?? null ) ? $s['rules'] : [];
        $m = is_array( $s['reminders'] ?? null ) ? $s['reminders'] : [];
        return [
            'enabled'   => ! empty( $s['enabled'] ),
            'hours'     => isset( $s['hours'] ) ? self::clean_week( $s['hours'] ) : self::default_hours(),
            'dates'     => self::clean_dates( $s['dates'] ?? [] ),
            'rules'     => [
                'notice'      => min( 43200, max( 0, (int) ( $r['notice'] ?? 120 ) ) ),
                'ahead'       => min( 730, max( 1, (int) ( $r['ahead'] ?? 60 ) ) ),
                'step'        => in_array( (int) ( $r['step'] ?? 15 ), self::STEPS, true ) ? (int) ( $r['step'] ?? 15 ) : 15,
                'max_per_day' => min( 500, max( 0, (int) ( $r['max_per_day'] ?? 0 ) ) ),
                'cancel_hours' => min( 720, max( 0, (int) ( $r['cancel_hours'] ?? 24 ) ) ),
                'moves'       => min( 10, max( 0, (int) ( $r['moves'] ?? 2 ) ) ),
                'refund'      => in_array( $r['refund'] ?? '', [ 'full', 'keep', 'none' ], true ) ? $r['refund'] : 'keep',
            ],
            'reminders' => [
                'day'    => ! array_key_exists( 'day', $m ) || ! empty( $m['day'] ),
                'hours2' => ! empty( $m['hours2'] ),
            ],
            'notify_to'    => is_email( $s['notify_to'] ?? '' ) ? (string) $s['notify_to'] : '',
            'confirm_text' => mb_substr( (string) ( $s['confirm_text'] ?? '' ), 0, 1000 ),
            'terms'        => mb_substr( (string) ( $s['terms'] ?? '' ), 0, 500 ),
            // The owner's own WhatsApp messages (sent by hand from a booking, wa.me links).
            'quick'        => array_key_exists( 'quick', $s ) ? self::clean_quick( $s['quick'] ) : self::default_quick(),
            // Booking messages by phone (the platform sends them: QP_Messages): wa = WhatsApp, else SMS.
            'channels'     => self::clean_channels( $s['channels'] ?? [] ),
            'sms_texts'    => self::clean_sms_texts( $s['sms_texts'] ?? [] ),
            'feed'         => self::feed_key( $s ),
            // Phase 6a: the waitlist for full times and days.
            'waitlist'     => self::clean_waitlist( $s['waitlist'] ?? [] ),
            // Phase 6b: messages that bring customers back, and no-show protection.
            'care'         => self::clean_care( $s['care'] ?? [] ),
            'noshow'       => self::clean_noshow( $s['noshow'] ?? [] ),
        ];
    }

    /** When a message is useful: before the visit, on its day, after it, any time (the send panel puts the fitting ones first). */
    const QUICK_MOMENTS = [ 'before', 'day', 'after', 'any' ];

    /** The starting messages' ids and when each is useful (saved lists from before 1.4.0 have no moment). */
    const QUICK_DEFAULTS = [ 'mremind' => 'before', 'mlate1' => 'day', 'mway1' => 'before', 'mthank1' => 'after', 'mgap1' => 'any' ];

    /**
     * Up to 30 { id, name, text, moment, on }: texts with {first_name} {name} {service} {date} {time} {staff} {store}
     * {link} (the booking) {page} (the booking page). moment: before | day | after | any (a starting message's own when
     * missing, else any); on: offered in the send panel (missing = true; off keeps it).
     */
    public static function clean_quick( $list ): array {
        $out = [];
        foreach ( array_slice( is_array( $list ) ? $list : [], 0, 30 ) as $q ) {
            if ( ! is_array( $q ) ) continue;
            $name = mb_substr( sanitize_text_field( (string) ( $q['name'] ?? '' ) ), 0, 60 );
            $text = mb_substr( sanitize_textarea_field( (string) ( $q['text'] ?? '' ) ), 0, 1000 );
            if ( $name === '' || $text === '' ) continue;
            $id     = (string) ( $q['id'] ?? '' );
            $id     = preg_match( '/^m[a-z0-9]{4,12}$/', $id ) ? $id : 'm' . substr( md5( $name . $text . count( $out ) ), 0, 8 );
            $moment = (string) ( $q['moment'] ?? '' );
            $out[]  = [
                'id'     => $id,
                'name'   => $name,
                'text'   => $text,
                'moment' => in_array( $moment, self::QUICK_MOMENTS, true ) ? $moment : ( self::QUICK_DEFAULTS[ $id ] ?? 'any' ),
                'on'     => ! array_key_exists( 'on', $q ) || ! empty( $q['on'] ),
            ];
        }
        return $out;
    }

    /** The booking messages that can also go to the customer's phone, and how each goes by default. */
    const PHONE_MESSAGES = [ 'booking_confirmed' => 'wa', 'booking_reminder' => 'none', 'booking_confirm_request' => 'wa', 'booking_moved' => 'wa', 'booking_cancelled' => 'wa', 'booking_requested' => 'none', 'booking_declined' => 'sms', 'booking_waitlist_offer' => 'sms' ];

    private static function clean_channels( $in ): array {
        $out = [];
        foreach ( self::PHONE_MESSAGES as $id => $default ) {
            $v = is_array( $in ) ? (string) ( $in[ $id ] ?? $default ) : $default;
            $out[ $id ] = in_array( $v, [ 'wa', 'sms', 'none' ], true ) ? $v : $default;
        }
        return $out;
    }

    /** The SMS texts (WhatsApp's are fixed by Meta's approved templates). Empty = the ready-made one. */
    private static function clean_sms_texts( $in ): array {
        $out = [];
        foreach ( array_keys( self::PHONE_MESSAGES ) as $id ) {
            $t = is_array( $in ) ? mb_substr( sanitize_textarea_field( (string) ( $in[ $id ] ?? '' ) ), 0, 600 ) : '';
            $out[ $id ] = trim( $t ) !== '' ? $t : self::default_sms( $id );
        }
        return $out;
    }

    public static function default_sms( string $id ): string {
        switch ( $id ) {
            case 'booking_confirmed':       return self::l( 'Hi {first_name}, your {service} at {store} is booked for {date} at {time}. Details: {link}', 'היי {first_name}, התור שלך ל{service} ב{store} נקבע ל{date} בשעה {time}. פרטים: {link}' );
            case 'booking_reminder':        return self::l( 'Reminder: {service} at {store} on {date} at {time}. Details: {link}', 'תזכורת: {service} ב{store} ב{date} בשעה {time}. פרטים: {link}' );
            case 'booking_confirm_request': return self::l( 'Hi {first_name}, are you coming to {service} at {store} on {date} at {time}? Answer here: {link}', 'היי {first_name}, מגיעים ל{service} ב{store} ב{date} בשעה {time}? לתשובה: {link}' );
            case 'booking_moved':           return self::l( 'Hi {first_name}, your {service} at {store} moved to {date} at {time}. Details: {link}', 'היי {first_name}, התור שלך ל{service} ב{store} הוזז ל{date} בשעה {time}. פרטים: {link}' );
            case 'booking_cancelled':       return self::l( 'Hi {first_name}, your {service} at {store} on {date} at {time} is cancelled. To book again: {link}', 'היי {first_name}, התור שלך ל{service} ב{store} ב{date} בשעה {time} בוטל. לקביעה מחדש: {link}' );
            case 'booking_requested':       return self::l( 'Hi {first_name}, we got your request for {service} on {date} at {time}. We\'ll confirm soon. {link}', 'היי {first_name}, קיבלנו את הבקשה שלך ל{service} ב{date} בשעה {time}. נאשר בקרוב. {link}' );
            case 'booking_declined':        return self::l( 'Hi {first_name}, sorry, we couldn\'t confirm {service} on {date} at {time}. Pick another time: {link}', 'היי {first_name}, מצטערים, לא יכולנו לאשר {service} ב{date} בשעה {time}. אפשר לבחור זמן אחר: {link}' );
            case 'booking_waitlist_offer':  return self::l( 'Hi {first_name}, a place opened up at {store}: {service}, {date} {time}. Book it here: {link}', 'היי {first_name}, התפנה מקום ב{store}: {service}, {date} {time}. לקביעה: {link}' );
        }
        return '';
    }

    /** The texts' fill-ins for one booking: first name, service, store, date, time, link (the WhatsApp templates' order). */
    private static function phone_fill( array $b ): array {
        $svc   = self::service( (int) $b['service_id'] );
        $start = self::ts( $b['start_utc'] );
        $card  = self::email_args( $b );
        $link  = is_email( (string) $b['email'] ) ? self::manage_url( $b ) : self::front() . '/';
        return [
            'first_name' => (string) ( $card['first_name'] ?? strtok( (string) $b['name'], ' ' ) ),
            'service'    => $svc ? (string) $svc['name'] : '',
            'store'      => html_entity_decode( (string) self::port()->profile( 'name' ), ENT_QUOTES ),
            'date'       => self::fmt( self::l( 'l, j F', 'l, j בF' ), $start ),
            'time'       => self::fmt( 'H:i', $start ),
            'link'       => $link,
        ];
    }

    /** The key on WhatsApp's answer buttons (c|x:<id>:<key>), so only this booking's message answers it. */
    public static function reply_key( array $b ): string {
        return substr( hash_hmac( 'sha256', (int) $b['id'] . '|' . strtolower( (string) $b['email'] ) . '|' . preg_replace( '/\D/', '', (string) $b['phone'] ), self::port()->secret( 'reply' ) ), 0, 16 );
    }

    /** A booking message to the customer's phone, by the channel the owner chose (the platform sends it). */
    private static function phone( string $id, array $b ): void {
        if ( ! isset( self::PHONE_MESSAGES[ $id ] ) || strlen( preg_replace( '/\D/', '', (string) $b['phone'] ) ) < 6 ) return;
        if ( ! self::port()->has_messages() ) return;
        $s    = self::settings();
        $pref = $s['channels'][ $id ] ?? 'none';
        if ( $pref === 'none' ) return;
        $fill = self::phone_fill( $b );
        $sms  = strtr( (string) ( $s['sms_texts'][ $id ] ?? '' ), array_combine( array_map( static fn( $k ) => '{' . $k . '}', array_keys( $fill ) ), array_values( $fill ) ) );
        $key  = self::reply_key( $b );
        $lang = self::port()->profile( 'lang' ) === 'he' ? 'he' : 'en';
        $res  = self::port()->sms( [
            'do' => 'send', 'pref' => $pref, 'key' => $id, 'to' => (string) $b['phone'], 'lang' => $lang,
            'country' => (string) self::port()->profile( 'country' ),
            'params' => array_values( $fill ), 'payloads' => [ 'c:' . (int) $b['id'] . ':' . $key, 'x:' . (int) $b['id'] . ':' . $key ], 'sms' => $sms,
        ] );
        $sent = is_array( $res ) ? (string) ( $res['sent'] ?? '' ) : '';
        // The SMS's id at the platform: it adds "delivered" / "didn't arrive" to the history by it (QP_Sms_Log).
        $ref  = is_array( $res ) && preg_match( '/^[A-Za-z0-9-]{8,40}$/', (string) ( $res['ref'] ?? '' ) ) ? ':' . $res['ref'] : '';
        self::log( (int) $b['id'], $sent !== '' ? 'phone' : 'phone_fail', $sent !== '' ? $sent . ':' . $id . $ref : ( is_array( $res ) ? (string) ( $res['error'] ?? '' ) : 'unreachable' ) . ':' . $id );
    }

    /**
     * A WhatsApp answer button (from the platform's webhook): { id, coming, k }. Returns the text the
     * platform sends back in the chat.
     */
    public static function phone_reply( array $p ): array {
        $b = self::booking( absint( $p['id'] ?? 0 ) );
        if ( ! $b || ! hash_equals( self::reply_key( $b ), (string) ( $p['k'] ?? '' ) ) ) return [ 'ok' => false, 'text' => '' ];
        $fill = self::phone_fill( $b );
        [ $can ] = self::answer_window( $b );
        if ( ! $can ) {
            // Already answered the same way: say so again; anything else can't change here.
            if ( $b['status'] === 'confirmed' && $b['confirm_state'] === 'yes' && ! empty( $p['coming'] ) ) return [ 'ok' => true, 'text' => strtr( self::l( 'Thanks, you\'re confirmed. See you on {date} at {time}.', 'תודה, אישרת הגעה. נתראה ב{date} בשעה {time}.' ), [ '{date}' => $fill['date'], '{time}' => $fill['time'] ] ) ];
            return [ 'ok' => false, 'text' => strtr( self::l( 'This booking can\'t be changed here any more. Details: {link}', 'כבר אי אפשר לשנות את התור הזה כאן. פרטים: {link}' ), [ '{link}' => $fill['link'] ] ) ];
        }
        $done = self::answer( (int) $b['id'], ! empty( $p['coming'] ) );
        if ( is_wp_error( $done ) ) return [ 'ok' => false, 'text' => strtr( self::l( 'Something went wrong. You can answer here: {link}', 'משהו השתבש. אפשר לענות כאן: {link}' ), [ '{link}' => $fill['link'] ] ) ];
        self::log( (int) $b['id'], 'whatsapp_answer', ! empty( $p['coming'] ) ? 'yes' : 'no' );
        return [ 'ok' => true, 'text' => strtr( ! empty( $p['coming'] )
            ? self::l( 'Thanks {first_name}! See you on {date} at {time}.', 'תודה {first_name}! נתראה ב{date} בשעה {time}.' )
            : self::l( 'Your booking is cancelled. To book another time: {shop}', 'התור שלך בוטל. לקביעת זמן אחר: {shop}' ), [ '{first_name}' => $fill['first_name'], '{date}' => $fill['date'], '{time}' => $fill['time'], '{shop}' => self::front() . '/' ] ) ];
    }

    /**
     * Starting messages (1.4.0: five, all on, no "מתעכב/ת" slashes), until the owner saves their own list. "How to get
     * here" carries the business's address (Business details / the store address) and falls back to the booking link.
     */
    public static function default_quick(): array {
        $addr = trim( (string) self::port()->profile( 'address' ) );
        $way  = $addr !== ''
            ? self::l( "Hi {first_name}, see you on {date} at {time}.\nThe address: ", "היי {first_name}, מחכים לך ב{date} בשעה {time}.\nהכתובת: " ) . $addr . '.'
            : self::l( 'Hi {first_name}, see you on {date} at {time}. How to find us: {link}', 'היי {first_name}, מחכים לך ב{date} בשעה {time}. איך מגיעים: {link}' );
        $list = [
            [ 'id' => 'mremind', 'name' => self::l( 'See you soon', 'נתראה בקרוב' ), 'text' => self::l( 'Hi {first_name}, just a reminder: {service} at {store} on {date} at {time}. All the details: {link}', 'היי {first_name}, רק מזכירים: {service} ב{store} ב{date} בשעה {time}. כל הפרטים כאן: {link}' ) ],
            [ 'id' => 'mlate1', 'name' => self::l( 'Running a little late', 'מתעכבים קצת' ), 'text' => self::l( 'Hi {first_name}, we\'re running about 15 minutes late for your {service} at {time}. Sorry, see you soon!', 'היי {first_name}, יש לנו עיכוב קטן של בערך רבע שעה לתור שלך ל{service} בשעה {time}. סליחה, נתראה בקרוב!' ) ],
            [ 'id' => 'mway1', 'name' => self::l( 'How to get here', 'איך מגיעים' ), 'text' => $way ],
            [ 'id' => 'mthank1', 'name' => self::l( 'Thanks for coming', 'תודה שבאת' ), 'text' => self::l( 'Thank you {first_name}, it was lovely! Whenever you\'d like to book the next one: {page}', 'תודה {first_name}, היה כיף! כשנוח לך לקבוע את הפעם הבאה: {page}' ) ],
            [ 'id' => 'mgap1', 'name' => self::l( 'A spot opened up', 'התפנה מקום' ), 'text' => self::l( 'Hi {first_name}, a spot opened up for {service} on {date} at {time}. Want it? You can book here: {page}', 'היי {first_name}, התפנה מקום ל{service} ב{date} בשעה {time}. רוצה אותו? אפשר לקבוע כאן: {page}' ) ],
        ];
        return array_map( static fn( $q ) => $q + [ 'moment' => self::QUICK_DEFAULTS[ $q['id'] ], 'on' => true ], $list );
    }

    /** The booking page's address ({page} in the WhatsApp messages): the page with the Booking block (Settings → Waitlist), "/" on a bookings business. */
    public static function page_url(): string {
        $path = (string) ( self::settings()['waitlist']['path'] ?? '/' );
        return self::front() . ( $path === '' ? '/' : $path );
    }

    private static function feed_key( array $s ): string {
        $k = (string) ( $s['ics_key'] ?? '' );
        if ( preg_match( '/^[a-f0-9]{48}$/', $k ) ) return $k;
        $k = bin2hex( random_bytes( 24 ) );
        $s['ics_key'] = $k;
        self::port()->set( 'settings', $s );
        return $k;
    }

    /** A week: 7 lists of [from, to] minutes; ranges sorted, inside the day, not overlapping. */
    public static function clean_week( $week ): array {
        $out = [];
        for ( $d = 0; $d < 7; $d++ ) {
            $out[] = self::clean_ranges( is_array( $week ) ? ( $week[ $d ] ?? [] ) : [] );
        }
        return $out;
    }

    private static function clean_ranges( $ranges ): array {
        $list = [];
        foreach ( (array) $ranges as $r ) {
            if ( ! is_array( $r ) || count( $r ) < 2 ) continue;
            $a = self::minutes( $r[0] );
            $b = self::minutes( $r[1] );
            if ( $a === null || $b === null || $b <= $a ) continue;
            $list[] = [ $a, $b ];
        }
        usort( $list, static fn( $x, $y ) => $x[0] <=> $y[0] );
        $out = [];
        foreach ( $list as $r ) {
            if ( $out && $r[0] < $out[ count( $out ) - 1 ][1] ) continue;
            $out[] = $r;
            if ( count( $out ) >= 6 ) break;
        }
        return $out;
    }

    /** 540, "09:00" → minutes after midnight (0..1440, 5-minute steps). */
    private static function minutes( $v ): ?int {
        if ( is_string( $v ) && preg_match( '/^(\d{1,2}):(\d{2})$/', $v, $m ) ) $v = (int) $m[1] * 60 + (int) $m[2];
        if ( ! is_numeric( $v ) ) return null;
        $v = (int) $v;
        if ( $v < 0 || $v > 1440 ) return null;
        return intdiv( $v, 5 ) * 5;
    }

    private static function clean_date( $v ): string {
        $v = is_scalar( $v ) ? (string) $v : '';
        return preg_match( '/^\d{4}-\d{2}-\d{2}$/', $v ) && checkdate( (int) substr( $v, 5, 2 ), (int) substr( $v, 8, 2 ), (int) substr( $v, 0, 4 ) ) ? $v : '';
    }

    private static function clean_dates( $dates ): array {
        $out = [];
        foreach ( (array) $dates as $d ) {
            if ( ! is_array( $d ) ) continue;
            $from = self::clean_date( $d['from'] ?? '' );
            $to   = self::clean_date( $d['to'] ?? '' ) ?: $from;
            if ( $from === '' || $to < $from ) continue;
            $out[] = [
                'id'     => preg_match( '/^[a-z0-9]{4,16}$/', (string) ( $d['id'] ?? '' ) ) ? (string) $d['id'] : substr( md5( $from . $to . count( $out ) ), 0, 10 ),
                'from'   => $from,
                'to'     => $to,
                'closed' => ! empty( $d['closed'] ),
                'ranges' => empty( $d['closed'] ) ? self::clean_ranges( $d['ranges'] ?? [] ) : [],
                'note'   => mb_substr( sanitize_text_field( (string) ( $d['note'] ?? '' ) ), 0, 80 ),
                'holiday' => ! empty( $d['holiday'] ),
            ];
            if ( count( $out ) >= 400 ) break;
        }
        usort( $out, static fn( $a, $b ) => strcmp( $a['from'], $b['from'] ) );
        return $out;
    }

    public static function save_settings( array $in ) {
        if ( ! empty( $in['enabled'] ) && ! self::plan_allows() ) return new WP_Error( 'plan', 'Appointments aren\'t part of this plan.' );
        $old = self::raw();
        $old = is_array( $old ) ? $old : [];
        $new = $old;
        if ( array_key_exists( 'enabled', $in ) ) $new['enabled'] = ! empty( $in['enabled'] );
        if ( array_key_exists( 'hours', $in ) ) $new['hours'] = self::clean_week( $in['hours'] );
        if ( array_key_exists( 'dates', $in ) ) $new['dates'] = self::clean_dates( $in['dates'] );
        if ( is_array( $in['rules'] ?? null ) ) $new['rules'] = array_intersect_key( $in['rules'], array_flip( [ 'notice', 'ahead', 'step', 'max_per_day', 'cancel_hours', 'moves', 'refund' ] ) );
        if ( is_array( $in['reminders'] ?? null ) ) $new['reminders'] = [ 'day' => ! empty( $in['reminders']['day'] ), 'hours2' => ! empty( $in['reminders']['hours2'] ) ];
        if ( array_key_exists( 'notify_to', $in ) ) $new['notify_to'] = sanitize_email( (string) $in['notify_to'] );
        if ( array_key_exists( 'confirm_text', $in ) ) $new['confirm_text'] = mb_substr( sanitize_textarea_field( (string) $in['confirm_text'] ), 0, 1000 );
        if ( array_key_exists( 'terms', $in ) ) $new['terms'] = mb_substr( sanitize_text_field( (string) $in['terms'] ), 0, 500 );
        if ( array_key_exists( 'quick', $in ) ) $new['quick'] = self::clean_quick( $in['quick'] );
        if ( is_array( $in['channels'] ?? null ) ) $new['channels'] = self::clean_channels( $in['channels'] );
        if ( is_array( $in['sms_texts'] ?? null ) ) {
            // Texts left as the ready-made ones aren't saved, so a language change still reads well.
            $texts = self::clean_sms_texts( $in['sms_texts'] );
            $new['sms_texts'] = array_filter( $texts, static fn( $t, $id ) => $t !== self::default_sms( $id ), ARRAY_FILTER_USE_BOTH );
        }
        if ( is_array( $in['waitlist'] ?? null ) ) $new['waitlist'] = self::clean_waitlist( $in['waitlist'] );
        if ( is_array( $in['care'] ?? null ) ) {
            // Texts left as the ready-made ones aren't saved, so a language change still reads well.
            $care = self::clean_care( $in['care'] );
            foreach ( self::CARE as $k ) if ( $care['texts'][ $k ] === self::care_text( $k ) ) unset( $care['texts'][ $k ] );
            $new['care'] = $care;
        }
        if ( is_array( $in['noshow'] ?? null ) ) $new['noshow'] = self::clean_noshow( $in['noshow'] );
        if ( ! empty( $in['new_feed'] ) ) $new['ics_key'] = bin2hex( random_bytes( 24 ) );
        self::port()->set( 'settings', $new );
        self::port()->settings_saved();
        return self::dashboard_state();
    }

    /* ---------------- services ---------------- */

    private static function clean_service( array $in, array $old = [] ): array {
        $g   = static fn( $k, $d = null ) => array_key_exists( $k, $in ) ? $in[ $k ] : ( $old[ $k ] ?? $d );
        $dur = max( 5, min( 720, (int) $g( 'duration', 60 ) ) );
        $dur = intdiv( $dur, 5 ) * 5;
        $cap = max( 1, min( 500, (int) $g( 'capacity', 1 ) ) );
        $price = max( 0, round( (float) $g( 'price', 0 ), 4 ) );
        $pay = in_array( $g( 'pay', 'free' ), self::PAY, true ) ? (string) $g( 'pay', 'free' ) : 'free';
        if ( $price <= 0 && in_array( $pay, [ 'full', 'deposit' ], true ) ) $pay = 'free';
        $place = is_array( $g( 'place', [] ) ) ? $g( 'place', [] ) : [];
        $times = is_array( $g( 'times', [] ) ) ? $g( 'times', [] ) : [];
        $fixed = [];
        for ( $d = 0; $d < 7; $d++ ) {
            $list = [];
            foreach ( (array) ( $times['fixed'][ $d ] ?? [] ) as $t ) {
                $m = self::minutes( $t );
                if ( $m !== null && $m + $dur <= 1440 ) $list[ $m ] = $m;
            }
            ksort( $list );
            $fixed[] = array_values( array_slice( $list, 0, 24 ) );
        }
        $rules = is_array( $g( 'rules', [] ) ) ? $g( 'rules', [] ) : [];
        $own   = [];
        foreach ( [ 'notice' => [ 0, 43200 ], 'ahead' => [ 1, 730 ], 'cancel_hours' => [ 0, 720 ] ] as $k => [ $lo, $hi ] ) {
            if ( isset( $rules[ $k ] ) && $rules[ $k ] !== '' && $rules[ $k ] !== null ) $own[ $k ] = min( $hi, max( $lo, (int) $rules[ $k ] ) );
        }
        if ( isset( $rules['step'] ) && $rules['step'] !== '' && in_array( (int) $rules['step'], self::STEPS, true ) ) $own['step'] = (int) $rules['step'];
        if ( in_array( $rules['refund'] ?? '', [ 'full', 'keep', 'none' ], true ) ) $own['refund'] = $rules['refund'];
        $questions = [];
        foreach ( (array) $g( 'questions', [] ) as $q ) {
            if ( ! is_array( $q ) ) continue;
            $label = mb_substr( sanitize_text_field( (string) ( $q['label'] ?? '' ) ), 0, 150 );
            if ( $label === '' ) continue;
            $type  = in_array( $q['type'] ?? '', [ 'text', 'textarea', 'choice', 'checkbox' ], true ) ? $q['type'] : 'text';
            $opts  = $type === 'choice' ? array_values( array_filter( array_map( static fn( $o ) => mb_substr( sanitize_text_field( (string) $o ), 0, 80 ), (array) ( $q['options'] ?? [] ) ) ) ) : [];
            $questions[] = [
                'id'       => preg_match( '/^q[a-z0-9]{3,12}$/', (string) ( $q['id'] ?? '' ) ) ? $q['id'] : 'q' . substr( md5( $label . count( $questions ) ), 0, 8 ),
                'label'    => $label,
                'type'     => $type,
                'options'  => array_slice( $opts, 0, 20 ),
                'required' => ! empty( $q['required'] ),
            ];
            if ( count( $questions ) >= 10 ) break;
        }
        $deposit_type = $g( 'deposit_type', 'amount' ) === 'percent' ? 'percent' : 'amount';
        $deposit      = max( 0, (float) $g( 'deposit', 0 ) );
        if ( $deposit_type === 'percent' ) $deposit = min( 100, $deposit );
        $image = absint( $g( 'image', 0 ) );
        $staff = array_values( array_unique( array_filter( array_map( 'absint', (array) $g( 'staff', [] ) ) ) ) );
        $cf     = is_array( $g( 'confirm', [] ) ) ? $g( 'confirm', [] ) : [];
        $before = min( 10080, max( 15, (int) ( $cf['before'] ?? 1440 ) ) );
        $by     = min( 1440, max( 0, (int) ( $cf['answer_by'] ?? 120 ) ) );
        return [
            // Ask the customer to confirm: $before minutes before the start, answers until $answer_by
            // minutes before it; no answer keeps the booking marked "Not confirmed", or cancels it.
            'confirm'       => [ 'on' => ! empty( $cf['on'] ), 'before' => $before, 'answer_by' => $by < $before ? $by : 0, 'no_answer' => ( $cf['no_answer'] ?? '' ) === 'cancel' ? 'cancel' : 'keep' ],
            // Who gives it (Appointments → Staff); none = the store's own calendar.
            'staff'         => array_slice( $staff, 0, 100 ),
            'anyone'        => ! array_key_exists( 'anyone', $in ) ? (bool) ( $old['anyone'] ?? true ) : ! empty( $in['anyone'] ),
            // The owner approves each booking: the time is held for approval_hours, then declined by itself.
            'approval'      => $g( 'approval', 'auto' ) === 'owner' ? 'owner' : 'auto',
            'approval_hours' => min( 168, max( 1, (int) $g( 'approval_hours', 24 ) ) ),
            'name'          => mb_substr( sanitize_text_field( (string) $g( 'name', '' ) ), 0, 120 ),
            'description'   => mb_substr( sanitize_textarea_field( (string) $g( 'description', '' ) ), 0, 2000 ),
            // Shown to the customer on their booking page (the Message For This Service block), e.g. "Come 10 minutes early".
            'page_message'  => mb_substr( sanitize_textarea_field( (string) $g( 'page_message', '' ) ), 0, 1000 ),
            'category'      => mb_substr( sanitize_text_field( (string) $g( 'category', '' ) ), 0, 60 ),
            'image'         => $image && self::port()->is_image( $image ) ? $image : 0,
            'duration'      => $dur,
            'price'         => $price,
            'pay'           => $pay,
            'deposit_type'  => $deposit_type,
            'deposit'       => round( $deposit, 4 ),
            'buffer_before' => min( 240, max( 0, intdiv( (int) $g( 'buffer_before', 0 ), 5 ) * 5 ) ),
            'buffer_after'  => min( 240, max( 0, intdiv( (int) $g( 'buffer_after', 0 ), 5 ) * 5 ) ),
            'capacity'      => $cap,
            'max_seats'     => max( 1, min( $cap, (int) $g( 'max_seats', 1 ) ) ),
            'place'         => [
                'type'    => in_array( $place['type'] ?? '', self::PLACES, true ) ? $place['type'] : 'business',
                'address' => mb_substr( sanitize_text_field( (string) ( $place['address'] ?? '' ) ), 0, 255 ),
                'link'    => mb_substr( esc_url_raw( (string) ( $place['link'] ?? '' ), [ 'https' ] ), 0, 500 ),
                // Video calls: a Google Meet link made for each booking (needs Google Calendar connected).
                'meet'    => ! empty( $place['meet'] ),
                'note'    => mb_substr( sanitize_text_field( (string) ( $place['note'] ?? '' ) ), 0, 255 ),
            ],
            'times'         => [ 'mode' => ( $times['mode'] ?? '' ) === 'fixed' ? 'fixed' : 'step', 'fixed' => $fixed ],
            'rules'         => $own,
            'questions'     => $questions,
            // Also a product in the shop (grids, search, its own page), in these categories.
            'in_shop'       => ! array_key_exists( 'in_shop', $in ) ? (bool) ( $old['in_shop'] ?? false ) : ! empty( $in['in_shop'] ),
            'shop_categories' => array_slice( array_values( array_filter( array_map( 'absint', (array) $g( 'shop_categories', [] ) ) ) ), 0, 20 ),
            // Phase 6a: add-ons (+ minutes, + price), and "can be added to another service's visit" (back to back).
            'addons'        => $cap > 1 ? [] : self::clean_addons( $g( 'addons', [] ) ),
            'together'      => $cap > 1 ? false : ( ! array_key_exists( 'together', $in ) ? (bool) ( $old['together'] ?? false ) : ! empty( $in['together'] ) ),
            // Phase 6b: its form (asked at booking, or sent before the visit), "time to book again" after N weeks
            // (-1 = the business's default, 0 = never) and a note for the customer in the confirmation and reminder.
            'form'          => self::clean_service_form( $g( 'form', [] ) ),
            'again_weeks'   => max( -1, min( 52, (int) $g( 'again_weeks', -1 ) ) ),
            'customer_note' => mb_substr( sanitize_textarea_field( (string) $g( 'customer_note', '' ) ), 0, 500 ),
        ];
    }

    private static function clean_service_form( $f ): array {
        $f = is_array( $f ) ? $f : [];
        return [ 'id' => absint( $f['id'] ?? 0 ), 'when' => ( $f['when'] ?? '' ) === 'before' ? 'before' : 'booking' ];
    }

    private static function row_service( $row ): ?array {
        if ( ! $row ) return null;
        $row  = (array) $row;
        $data = json_decode( (string) $row['data'], true );
        $data = self::clean_service( is_array( $data ) ? $data : [] );
        return [ 'id' => (int) $row['id'], 'status' => (string) $row['status'], 'sort' => (int) $row['sort'], 'product_id' => (int) $row['product_id'] ] + $data;
    }

    public static function service( int $id ): ?array {
        return $id ? self::row_service( self::one( 'SELECT * FROM {services} WHERE id = %d AND {T}', $id ) ) : null;
    }

    public static function services( bool $public = false ): array {
        $rows = self::rows( 'SELECT * FROM {services} WHERE {T}' . ( $public ? " AND status <> 'off'" : '' ) . ' ORDER BY sort ASC, id ASC LIMIT ' . self::MAX_SERVICES );
        return array_values( array_filter( array_map( [ __CLASS__, 'row_service' ], $rows ) ) );
    }

    /** What a shopper pays at checkout for one place. */
    public static function due_now( array $svc ): float {
        $price = (float) $svc['price'];
        if ( $svc['pay'] === 'full' ) return $price;
        if ( $svc['pay'] === 'deposit' ) {
            $d = $svc['deposit_type'] === 'percent' ? $price * (float) $svc['deposit'] / 100 : (float) $svc['deposit'];
            return round( min( $price, max( 0, $d ) ), (int) self::port()->profile( 'decimals' ) );
        }
        return 0.0;
    }

    public static function save_service( array $in ) {
        $id  = absint( $in['id'] ?? 0 );
        $old = $id ? self::service( $id ) : null;
        if ( $id && ! $old ) return new WP_Error( 'missing', 'That service doesn\'t exist any more.' );
        if ( ! $id && (int) self::val( 'SELECT COUNT(*) FROM {services} WHERE {T}' ) >= self::MAX_SERVICES ) return new WP_Error( 'limit', 'You can have up to 100 services.' );
        $data = self::clean_service( $in, $old ?: [] );
        if ( $data['name'] === '' ) return new WP_Error( 'name', 'Give the service a name.' );
        if ( $data['times']['mode'] === 'fixed' && ! array_filter( $data['times']['fixed'] ) ) return new WP_Error( 'times', 'Add at least one start time, or choose "Any free time".' );
        $status = in_array( $in['status'] ?? ( $old['status'] ?? 'active' ), self::SERVICE_ON, true ) ? ( $in['status'] ?? ( $old['status'] ?? 'active' ) ) : 'active';
        $now    = self::now();
        $row    = [ 'status' => $status, 'data' => wp_json_encode( $data ), 'updated' => $now ];
        if ( isset( $in['sort'] ) ) $row['sort'] = (int) $in['sort'];
        if ( $id ) {
            self::upd( 'services', $row, $id );
        } else {
            $row['created'] = $now;
            $row['sort']    = $row['sort'] ?? (int) self::val( 'SELECT COALESCE(MAX(sort), 0) + 1 FROM {services} WHERE {T}' );
            $id = self::port()->insert( 'services', $row );
        }
        $svc = self::service( $id );
        // A store keeps a product behind a paid service, or one shown in the shop (Qwoo_Appointments::sync_product).
        if ( $svc ) self::port()->service_saved( $svc );
        return self::service( $id );
    }

    /** The service's product (a store's "show as a product"), set by the port. */
    public static function set_product_id( int $service_id, int $product_id ): void {
        self::upd( 'services', [ 'product_id' => $product_id ], $service_id );
    }

    public static function delete_service( int $id ) {
        $svc = self::service( $id );
        if ( ! $svc ) return [ 'ok' => true ];
        $future = (int) self::val( "SELECT COUNT(*) FROM {bookings} WHERE service_id = %d AND status IN ('held','pending','confirmed') AND start_utc > %s AND {T}", $id, self::now() );
        if ( $future ) return new WP_Error( 'busy', sprintf( 'This service has %d upcoming bookings. Cancel or move them first, or turn the service off.', $future ) );
        self::port()->service_deleted( $svc );
        self::del( 'services', $id );
        return [ 'ok' => true ];
    }

    public static function sort_services( array $ids ) {
        foreach ( array_values( array_map( 'absint', $ids ) ) as $n => $id ) {
            self::upd( 'services', [ 'sort' => $n + 1 ], $id );
        }
        return [ 'ok' => true ];
    }

    /* ---------------- the lock (one writer at a time while checking and taking units; the primary key is the last word) ---------------- */

    private static function lock(): bool {
        $ok = self::port()->lock();
        if ( $ok ) self::$locked = true;
        return $ok;
    }

    private static function unlock(): void {
        self::$locked = false;
        self::port()->unlock();
    }

    /* ---------------- free times ---------------- */

    private static function rule( array $svc, string $key ) {
        return array_key_exists( $key, $svc['rules'] ) ? $svc['rules'][ $key ] : self::settings()['rules'][ $key ];
    }

    /**
     * The day's opening ranges (minutes) for a staff member (0 = the store): their own
     * special dates first, then the store's (a store holiday closes everyone), then their
     * week (or the store's when they work the store's hours).
     */
    private static function day_ranges( string $date, array $s, int $staff = 0 ): array {
        $person = $staff ? self::staff_one( $staff ) : null;
        $lists  = $person && $person['dates'] ? [ $person['dates'], $s['dates'] ] : [ $s['dates'] ];
        foreach ( $lists as $dates ) {
            foreach ( $dates as $d ) {
                if ( $d['from'] <= $date && $date <= $d['to'] ) {
                    return [ 'ranges' => $d['closed'] ? [] : $d['ranges'], 'special' => true ];
                }
            }
        }
        $week = $person && is_array( $person['hours'] ) ? $person['hours'] : $s['hours'];
        $dt   = new DateTimeImmutable( $date . ' 12:00', self::tz() );
        return [ 'ranges' => $week[ (int) $dt->format( 'w' ) ] ?? [], 'special' => false ];
    }

    /** The slots resource of a staff member (r0 = the store, for services without staff). */
    private static function resource( int $staff ): string {
        return 'r' . max( 0, $staff );
    }

    /** Taken units of a resource in [from, to): unit => sess ('' = one-to-one or busy), leaving out $exclude's own rows. */
    private static function taken( int $u0, int $u1, int $exclude = 0, string $exclude_sess = '', int $staff = 0 ): array {
        $rows  = self::rows( 'SELECT unit, booking_id, sess FROM {slots} WHERE resource = %s AND unit >= %d AND unit < %d AND {T}', self::resource( $staff ), $u0, $u1 );
        $taken = [];
        foreach ( $rows as $r ) {
            if ( $exclude && (int) $r['booking_id'] === $exclude ) continue;
            if ( $exclude_sess !== '' && $r['sess'] === $exclude_sess ) continue;
            $taken[ (int) $r['unit'] ] = (string) $r['sess'];
        }
        return $taken;
    }

    /** Places taken per group session (sess => count), leaving out $exclude's own. */
    private static function seats_taken( int $u0, int $u1, int $exclude = 0 ): array {
        $rows = self::rows( "SELECT sess, booking_id FROM {slots} WHERE resource LIKE 'g%%' AND unit >= %d AND unit < %d AND seat > 0 AND {T}", $u0, $u1 );
        $out  = [];
        foreach ( $rows as $r ) {
            if ( $exclude && (int) $r['booking_id'] === $exclude ) continue;
            $out[ $r['sess'] ] = ( $out[ $r['sess'] ] ?? 0 ) + 1;
        }
        return $out;
    }

    private static function sess_for( array $svc, int $start, int $staff = 0 ): string {
        if ( $svc['capacity'] <= 1 ) return '';
        return 'g' . $svc['id'] . '-' . ( $staff ? $staff . '-' : '' ) . intdiv( $start, self::UNIT );
    }

    /** The staff ids that give a service and are on (none: the service is the store's own, staff 0). */
    public static function service_staff( array $svc ): array {
        $out = [];
        foreach ( (array) ( $svc['staff'] ?? [] ) as $id ) {
            $p = self::staff_one( (int) $id );
            if ( $p && $p['status'] === 'active' ) $out[] = (int) $id;
        }
        return $out;
    }

    /** [ first unit, end unit (exclusive) ] a booking at $start takes, with its free time around it. */
    private static function units( array $svc, int $start ): array {
        $a = $start - $svc['buffer_before'] * 60;
        $b = $start + ( $svc['duration'] + $svc['buffer_after'] ) * 60;
        return [ intdiv( $a, self::UNIT ), (int) ceil( $b / self::UNIT ) ];
    }

    /**
     * Free times for a service between two store dates (Y-m-d, inclusive):
     * [ date => [ { start (ISO UTC), time (store H:i), left (places, groups), staff: [ids free] } ] ].
     * $opt: owner (the owner adding a booking: no notice or "how far ahead"), staff (one
     * person; 0 = anyone who gives it), seats, exclude (a booking being moved), fresh.
     */
    public static function free_times( array $svc, string $from, string $to, array $opt = [] ): array {
        $from = self::clean_date( $from );
        $to   = self::clean_date( $to );
        if ( $from === '' || $to === '' || $to < $from ) return [];
        $tz    = self::tz();
        $start = new DateTimeImmutable( $from . ' 00:00', $tz );
        $end   = new DateTimeImmutable( $to . ' 00:00', $tz );
        if ( $end->diff( $start )->days > self::MAX_RANGE ) $end = $start->modify( '+' . self::MAX_RANGE . ' days' );
        $who  = self::service_staff( $svc );
        $want = (int) ( $opt['staff'] ?? 0 );
        if ( ! $who ) {
            if ( ! empty( $svc['staff'] ) ) return []; // everyone who gives it is off
            $who = [ 0 ];
        } elseif ( $want ) {
            $who = in_array( $want, $who, true ) ? [ $want ] : [];
        }
        $out = [];
        foreach ( $who as $staff ) {
            foreach ( self::free_times_of( $svc, $start, $end, $opt, $staff ) as $date => $list ) {
                $out[ $date ] = $out[ $date ] ?? [];
                foreach ( $list as $slot ) {
                    $k    = $slot['start'];
                    $busy = ! empty( $slot['taken'] ); // only with $opt['with_taken']
                    if ( ! isset( $out[ $date ][ $k ] ) || ( ! $busy && ! empty( $out[ $date ][ $k ]['taken'] ) ) ) {
                        $out[ $date ][ $k ] = $slot + [ 'staff' => [] ];
                    } elseif ( ! $busy && isset( $slot['left'] ) ) {
                        $out[ $date ][ $k ]['left'] = max( (int) $out[ $date ][ $k ]['left'], (int) $slot['left'] );
                    }
                    if ( ! $busy ) $out[ $date ][ $k ]['staff'][] = $staff;
                }
            }
        }
        foreach ( $out as $date => $list ) {
            ksort( $list );
            $out[ $date ] = array_values( $list );
        }
        ksort( $out );
        return $out;
    }

    /** One person's (or the store's) free times. */
    private static function free_times_of( array $svc, DateTimeImmutable $start, DateTimeImmutable $end, array $opt, int $staff ): array {
        $s       = self::settings();
        $owner   = ! empty( $opt['owner'] );
        $exclude = (int) ( $opt['exclude'] ?? 0 );
        $ex_sess = (string) ( $opt['exclude_sess'] ?? '' );
        $seats   = max( 1, (int) ( $opt['seats'] ?? 1 ) );
        $show_taken = ! empty( $opt['with_taken'] );
        $now     = time();
        $min_ts  = $owner ? 0 : $now + (int) self::rule( $svc, 'notice' ) * 60;
        $max_ts  = $owner ? PHP_INT_MAX : $now + (int) self::rule( $svc, 'ahead' ) * DAY_IN_SECONDS;
        $step    = (int) self::rule( $svc, 'step' ) ?: (int) $svc['duration'];
        $dur     = (int) $svc['duration'];
        $u0      = intdiv( $start->getTimestamp() - DAY_IN_SECONDS, self::UNIT );
        $u1      = intdiv( $end->modify( '+2 days' )->getTimestamp(), self::UNIT );
        $taken   = self::taken( $u0, $u1, $exclude, $ex_sess, $staff );
        // Their own calendar (Google): its busy times take the same units.
        foreach ( self::busy( $u0 * self::UNIT, $u1 * self::UNIT, ! empty( $opt['fresh'] ), $staff ) as [ $a, $b ] ) {
            for ( $u = max( $u0, intdiv( $a, self::UNIT ) ); $u < min( $u1, (int) ceil( $b / self::UNIT ) ); $u++ ) $taken[ $u ] = '';
        }
        $places  = $svc['capacity'] > 1 ? self::seats_taken( $u0, $u1, $exclude ) : [];
        $per_day = self::day_counts( $start->getTimestamp(), $end->modify( '+1 day' )->getTimestamp(), $exclude, $staff );
        $max_day = (int) $s['rules']['max_per_day'];
        $out     = [];
        for ( $day = $start; $day <= $end; $day = $day->modify( '+1 day' ) ) {
            $date = $day->format( 'Y-m-d' );
            $list = [];
            if ( ! $max_day || $owner || ( $per_day[ $date ] ?? 0 ) < $max_day ) {
                $info   = self::day_ranges( $date, $s, $staff );
                $ranges = $info['ranges'];
                $cands  = [];
                if ( $svc['times']['mode'] === 'fixed' ) {
                    $fixed = $svc['times']['fixed'][ (int) $day->format( 'w' ) ] ?? [];
                    foreach ( $fixed as $m ) {
                        if ( ! $info['special'] ) { $cands[] = $m; continue; }
                        foreach ( $ranges as $r ) {
                            if ( $m >= $r[0] && $m + $dur <= $r[1] ) { $cands[] = $m; break; }
                        }
                    }
                } else {
                    foreach ( $ranges as $r ) {
                        for ( $m = $r[0]; $m + $dur <= $r[1]; $m += $step ) $cands[] = $m;
                    }
                }
                foreach ( $cands as $m ) {
                    $ts = $day->setTime( intdiv( $m, 60 ), $m % 60 )->getTimestamp();
                    if ( $ts < $min_ts || $ts > $max_ts ) continue;
                    [ $a, $b ] = self::units( $svc, $ts );
                    $sess = self::sess_for( $svc, $ts, $staff );
                    $ok   = true;
                    for ( $u = $a; $u < $b; $u++ ) {
                        if ( isset( $taken[ $u ] ) && ( $sess === '' || $taken[ $u ] !== $sess ) ) { $ok = false; break; }
                    }
                    $slot = [ 'start' => gmdate( 'Y-m-d\TH:i:s\Z', $ts ), 'time' => sprintf( '%02d:%02d', intdiv( $m, 60 ), $m % 60 ) ];
                    // The Booking block can show taken times in grey ("with_taken"); never for booking checks.
                    if ( ! $ok ) { if ( $show_taken ) $list[] = $slot + [ 'taken' => true ]; continue; }
                    if ( $sess !== '' ) {
                        $left = (int) $svc['capacity'] - (int) ( $places[ $sess ] ?? 0 );
                        if ( $left < $seats ) { if ( $show_taken ) $list[] = $slot + [ 'taken' => true ]; continue; }
                        $slot['left'] = $left;
                    }
                    $list[] = $slot;
                }
            }
            $out[ $date ] = $list;
        }
        return $out;
    }

    /** Bookings that take time, per store date, between two moments (one person's, or the store's). */
    private static function day_counts( int $from, int $to, int $exclude = 0, int $staff = 0 ): array {
        $rows = self::col( "SELECT start_utc FROM {bookings} WHERE status IN ('held','pending','requested','confirmed','done','noshow') AND start_utc >= %s AND start_utc < %s AND id <> %d AND staff_id = %d AND {T}", self::sql_time( $from ), self::sql_time( $to ), $exclude, $staff );
        $out  = [];
        foreach ( $rows as $r ) {
            $d = self::fmt( 'Y-m-d', self::ts( $r ) );
            $out[ $d ] = ( $out[ $d ] ?? 0 ) + 1;
        }
        return $out;
    }

    /** Whether $start is one of the service's free times right now ($opt staff: for that person). */
    private static function is_free( array $svc, int $start, array $opt = [] ): bool {
        return (bool) self::free_staff( $svc, $start, $opt );
    }

    /** Who is free at $start (staff ids; [0] for a service without staff). */
    private static function free_staff( array $svc, int $start, array $opt = [] ): array {
        $date = self::fmt( 'Y-m-d', $start );
        $want = gmdate( 'Y-m-d\TH:i:s\Z', $start );
        foreach ( self::free_times( $svc, $date, $date, $opt + [ 'fresh' => true ] )[ $date ] ?? [] as $slot ) {
            if ( $slot['start'] === $want ) return $slot['staff'];
        }
        return [];
    }

    /* ---------------- staff ---------------- */

    public static function staff_table() { return self::port()->table( 'staff' ); }

    private static $staff_cache = null;

    /** How many staff the plan allows (0 = no limit). */
    public static function staff_limit(): int {
        return self::port()->staff_limit();
    }

    private static function clean_staff( array $in, array $old = [] ): array {
        $g     = static fn( $k, $d = null ) => array_key_exists( $k, $in ) ? $in[ $k ] : ( $old[ $k ] ?? $d );
        $photo = absint( $g( 'photo', 0 ) );
        $hours = $g( 'hours', null );
        $cal   = $old['cal'] ?? [];
        return [
            'name'     => mb_substr( sanitize_text_field( (string) $g( 'name', '' ) ), 0, 80 ),
            'email'    => is_email( (string) $g( 'email', '' ) ) ? sanitize_email( (string) $g( 'email', '' ) ) : '',
            'bio'      => mb_substr( sanitize_textarea_field( (string) $g( 'bio', '' ) ), 0, 500 ),
            'photo'    => $photo && self::port()->is_image( $photo ) ? $photo : 0,
            'color'    => sanitize_hex_color( (string) $g( 'color', '' ) ) ?: '',
            // null = the store's hours
            'hours'    => is_array( $hours ) ? self::clean_week( $hours ) : null,
            'dates'    => self::clean_dates( $g( 'dates', [] ) ),
            // Whose calendar: the store's connected calendar, their own, or none.
            'calendar' => in_array( $g( 'calendar', 'store' ), [ 'store', 'own', 'none' ], true ) ? (string) $g( 'calendar', 'store' ) : 'store',
            'notify'   => ! array_key_exists( 'notify', $in ) ? ( $old['notify'] ?? true ) : ! empty( $in['notify'] ),
            'cal'      => is_array( $cal ) ? $cal : [],
        ];
    }

    private static function row_staff( $row ): ?array {
        if ( ! $row ) return null;
        $row  = (array) $row;
        $data = json_decode( (string) $row['data'], true );
        $data = is_array( $data ) ? $data : [];
        return [ 'id' => (int) $row['id'], 'status' => (string) $row['status'], 'sort' => (int) $row['sort'] ] + self::clean_staff( [], $data + [ 'cal' => $data['cal'] ?? [] ] );
    }

    public static function staff_list(): array {
        if ( self::$staff_cache === null ) {
            $rows = self::rows( 'SELECT * FROM {staff} WHERE {T} ORDER BY sort ASC, id ASC LIMIT 200' );
            self::$staff_cache = [];
            foreach ( $rows as $r ) {
                $p = self::row_staff( $r );
                if ( $p ) self::$staff_cache[ $p['id'] ] = $p;
            }
        }
        return self::$staff_cache;
    }

    public static function staff_one( int $id ): ?array {
        return $id ? ( self::staff_list()[ $id ] ?? null ) : null;
    }

    public static function save_staff( array $in, int $only = 0 ) {
        $id= absint( $in['id'] ?? 0 );
        if ( $only && $id !== $only ) return new WP_Error( 'access', 'You can change your own details only.' );
        $old = $id ? self::staff_one( $id ) : null;
        if ( $id && ! $old ) return new WP_Error( 'missing', 'That person isn\'t on your team any more.' );
        if ( $only ) {
            // Someone with "only their own bookings": their hours, days off, photo and words.
            $in = array_intersect_key( $in, array_flip( [ 'hours', 'dates', 'bio', 'photo' ] ) );
        }
        $limit = self::staff_limit();
        if ( ! $id && $limit && count( array_filter( self::staff_list(), static fn( $p ) => $p['status'] === 'active' ) ) >= $limit ) {
            return new WP_Error( 'limit', sprintf( 'Your plan has room for %d people. See Plan & billing for more.', $limit ) );
        }
        $data = self::clean_staff( $in, $old ?: [] );
        if ( $data['name'] === '' ) return new WP_Error( 'name', 'Write their name.' );
        $status = $only ? ( $old['status'] ?? 'active' ) : ( ( $in['status'] ?? ( $old['status'] ?? 'active' ) ) === 'off' ? 'off' : 'active' );
        $row    = [ 'status' => $status, 'data' => wp_json_encode( $data ), 'updated' => self::now() ];
        if ( $id ) {
            self::upd( 'staff', $row, $id );
        } else {
            $id = self::port()->insert( 'staff', $row + [ 'sort' => count( self::staff_list() ) + 1, 'created' => self::now() ] );
        }
        self::$staff_cache = null;
        // "Gives these services" from the staff card.
        if ( ! $only && is_array( $in['services'] ?? null ) ) {
            $want = array_map( 'absint', $in['services'] );
            foreach ( self::services() as $svc ) {
                $has  = in_array( $id, $svc['staff'], true );
                $gets = in_array( $svc['id'], $want, true );
                if ( $has === $gets ) continue;
                $list = $gets ? array_merge( $svc['staff'], [ $id ] ) : array_values( array_diff( $svc['staff'], [ $id ] ) );
                self::upd( 'services', [ 'data' => wp_json_encode( self::clean_service( [ 'staff' => $list ], $svc ) ), 'updated' => self::now() ], $svc['id'] );
            }
        }
        return self::staff_view( self::staff_one( $id ) );
    }

    public static function delete_staff( int $id ) {
        if ( ! self::staff_one( $id ) ) return [ 'ok' => true ];
        $future = (int) self::val( "SELECT COUNT(*) FROM {bookings} WHERE staff_id = %d AND status IN ('held','pending','requested','confirmed') AND start_utc > %s AND {T}", $id, self::now() );
        if ( $future ) return new WP_Error( 'busy', sprintf( 'They have %d upcoming bookings. Move them to someone else first, or turn them off.', $future ) );
        foreach ( self::services() as $svc ) {
            if ( in_array( $id, $svc['staff'], true ) ) {
                self::upd( 'services', [ 'data' => wp_json_encode( self::clean_service( [ 'staff' => array_values( array_diff( $svc['staff'], [ $id ] ) ) ], $svc ) ) ], $svc['id'] );
            }
        }
        self::del( 'staff', $id );
        self::$staff_cache = null;
        return [ 'ok' => true ];
    }

    public static function staff_view( ?array $p ): ?array {
        if ( ! $p ) return null;
        return $p + [
            'photo_url' => $p['photo'] ? self::port()->image_url( $p['photo'], 'thumbnail' ) : '',
            'services'  => array_values( array_map( static fn( $s ) => $s['id'], array_filter( self::services(), static fn( $s ) => in_array( $p['id'], $s['staff'], true ) ) ) ),
        ];
    }

    /** The least busy of these people that day (anyone available). */
    private static function pick_staff( array $ids, int $start ): int {
        if ( count( $ids ) < 2 ) return (int) ( $ids[0] ?? 0 );
        $day  = ( new DateTimeImmutable( '@' . $start ) )->setTimezone( self::tz() )->setTime( 0, 0 )->getTimestamp();
        $best = 0;
        $low  = PHP_INT_MAX;
        foreach ( $ids as $id ) {
            $n = array_sum( self::day_counts( $day, $day + DAY_IN_SECONDS, 0, (int) $id ) );
            if ( $n < $low ) { $low = $n; $best = (int) $id; }
        }
        return $best;
    }

    /* ---------------- the owner's calendar (Google, through the platform) ---------------- */

    public static function calendar(): array {
        $c = self::port()->get( 'calendar' );
        $c = is_array( $c ) ? $c : [];
        return [ 'connected' => ! empty( $c['connected'] ), 'provider' => (string) ( $c['provider'] ?? '' ), 'email' => (string) ( $c['email'] ?? '' ), 'invite' => ! empty( $c['invite'] ), 'error' => (string) ( $c['error'] ?? '' ) ];
    }

    /**
     * Whose connected calendar a person's bookings use: 0 = the store's, a staff id = their
     * own, null = none. Staff 0 is the store itself (services without staff).
     */
    public static function cal_target( int $staff ): ?int {
        if ( $staff ) {
            $p = self::staff_one( $staff );
            if ( ! $p || $p['calendar'] === 'none' ) return null;
            if ( $p['calendar'] === 'own' ) return ! empty( $p['cal']['connected'] ) ? $staff : null;
        }
        return self::calendar()['connected'] ? 0 : null;
    }

    private static function cal_info( int $link ): array {
        if ( ! $link ) return self::calendar();
        $p = self::staff_one( $link );
        return [ 'connected' => ! empty( $p['cal']['connected'] ), 'provider' => (string) ( $p['cal']['provider'] ?? '' ), 'email' => (string) ( $p['cal']['email'] ?? '' ), 'invite' => ! empty( $p['cal']['invite'] ), 'error' => '' ];
    }

    private static function calendar_error( string $error ): void {
        $c = self::port()->get( 'calendar' );
        if ( ! is_array( $c ) || ( $c['error'] ?? '' ) === $error ) return;
        $c['error'] = $error;
        self::port()->set( 'calendar', $c );
    }

    /**
     * Busy times of the owner's calendar between two moments: [ [ start, end ] ] (unix).
     * Kept for 2 minutes (and dropped when Google says something changed); $fresh asks
     * again (before a time is held). When the calendar can't be reached, nothing is
     * busy: bookings still work.
     */
    public static function busy( int $from, int $to, bool $fresh = false, int $staff = 0 ): array {
        $link = self::cal_target( $staff );
        if ( $link === null || ! self::port()->has_calendar() ) return [];
        $a   = intdiv( $from, DAY_IN_SECONDS ) * DAY_IN_SECONDS;
        $b   = (int) ceil( $to / DAY_IN_SECONDS ) * DAY_IN_SECONDS;
        $key = 'busy_' . md5( (int) self::port()->get( 'busy_gen' ) . '|' . $link . '|' . $a . '|' . $b );
        $hit = $fresh ? false : self::port()->cache_get( $key );
        if ( is_array( $hit ) ) return $hit;
        $res = self::port()->calendar( [ 'do' => 'busy', 'staff' => $link, 'from' => gmdate( 'c', $a ), 'to' => gmdate( 'c', $b ) ], 8 );
        if ( ! is_array( $res ) || empty( $res['connected'] ) || ! is_array( $res['busy'] ?? null ) ) {
            if ( ! $link ) self::calendar_error( is_array( $res ) && array_key_exists( 'connected', $res ) && ! $res['connected'] ? 'disconnected' : 'unreachable' );
            self::port()->cache_set( $key, [], 30 );
            return [];
        }
        if ( ! $link ) self::calendar_error( '' );
        $tz  = self::tz();
        $out = [];
        foreach ( $res['busy'] as $iv ) {
            if ( ! is_array( $iv ) || count( $iv ) < 2 ) continue;
            // [ start, end, the event's own page in Google / Outlook ] (the link only for the dashboard).
            $web = (string) ( $iv[2] ?? '' );
            $web = preg_match( '#^https://(www\.google\.com/calendar/|calendar\.google\.com/|outlook\.(live|office365|office)\.com/)#', $web ) ? esc_url_raw( $web ) : '';
            // The event's keys, so the owner can tell the platform not to block with it (dashboard only).
            $keys = [ 'id' => self::cal_key( $iv[3] ?? '' ), 'series' => self::cal_key( $iv[4] ?? '' ), 'cal' => mb_substr( sanitize_text_field( (string) ( $iv[5] ?? '' ) ), 0, 255 ) ];
            if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $iv[0] ) ) {
                // An all-day event: whole days in the store's time zone.
                $s = date_create_immutable( $iv[0] . ' 00:00', $tz );
                $e = date_create_immutable( $iv[1] . ' 00:00', $tz );
                if ( $s && $e ) $out[] = [ $s->getTimestamp(), $e->getTimestamp(), $web, $keys ];
                continue;
            }
            $s = strtotime( (string) $iv[0] );
            $e = strtotime( (string) $iv[1] );
            if ( $s && $e && $e > $s ) $out[] = [ $s, $e, $web, $keys ];
        }
        self::port()->cache_set( $key, $out, self::BUSY_TTL );
        return $out;
    }

    /** A Google / Microsoft event id: letters, digits and a few signs only. */
    private static function cal_key( $v ): string {
        return substr( (string) preg_replace( '/[^A-Za-z0-9_\-=@.+]/', '', (string) $v ), 0, 255 );
    }

    /**
     * Puts the booking in the owner's calendar, moves it there, or takes it out.
     * Failed tries are tried again on the tick chain (5 times).
     */
    public static function cal_sync( int $id ): void {
        $b = self::booking( $id );
        if ( ! $b || ! self::port()->has_calendar() ) return;
        $link = self::cal_target( (int) $b['staff_id'] );
        if ( $link === null ) return;
        // A pasted calendar link (Apple iCloud, any .ics) is read only: bookings aren't written there.
        if ( self::cal_info( $link )['provider'] === 'ical' ) return;
        $live = in_array( $b['status'], [ 'confirmed', 'done', 'noshow', 'blocked' ], true );
        if ( ! $live ) {
            if ( $b['cal_event'] === '' ) return;
            $res = self::port()->calendar( [ 'do' => 'delete', 'staff' => $link, 'event_id' => $b['cal_event'] ], 8 );
            $ok  = is_array( $res ) && ( ! empty( $res['ok'] ) || ( array_key_exists( 'connected', $res ) && ! $res['connected'] ) );
            self::upd( 'bookings', $ok ? [ 'cal_event' => '', 'cal_state' => 'ok', 'cal_tries' => 0 ] : [ 'cal_state' => 'retry', 'cal_tries' => (int) $b['cal_tries'] + 1 ], $id );
            return;
        }
        if ( in_array( $b['status'], [ 'done', 'noshow' ], true ) && $b['cal_event'] !== '' ) return; // nothing to change for a past one
        $res = self::port()->calendar( [ 'do' => 'write', 'staff' => $link, 'event' => self::cal_event( $b, $link ) ], 10 );
        if ( is_array( $res ) && ! empty( $res['event_id'] ) ) {
            $set = [ 'cal_event' => mb_substr( (string) $res['event_id'], 0, 255 ), 'cal_state' => 'ok', 'cal_tries' => 0 ];
            if ( ! empty( $res['meet'] ) && preg_match( '#^https://(meet\.google\.com|teams\.microsoft\.com|teams\.live\.com)/#', (string) $res['meet'] ) ) $set['video'] = mb_substr( (string) $res['meet'], 0, 500 );
            self::upd( 'bookings', $set, $id );
            return;
        }
        if ( is_array( $res ) && array_key_exists( 'connected', $res ) && ! $res['connected'] ) return;
        self::upd( 'bookings', [ 'cal_state' => 'retry', 'cal_tries' => (int) $b['cal_tries'] + 1 ], $id );
    }

    /** The event as the owner sees it in their calendar (the customer sees only the title, place and link when invited). */
    private static function cal_event( array $b, int $link = 0 ): array {
        $svc     = self::service( (int) $b['service_id'] );
        $invite  = self::cal_info( $link )['invite'] && $b['email'] !== '' && $b['status'] !== 'blocked';
        if ( $b['status'] === 'blocked' ) {
            $summary = self::l( 'Busy', 'תפוס' ) . ( $b['note'] ? ' · ' . $b['note'] : '' );
            $desc    = '';
        } else {
            $summary = ( $svc ? $svc['name'] : self::l( 'Booking', 'תור' ) ) . ' · ' . $b['name'] . ( (int) $b['seats'] > 1 ? ' (' . (int) $b['seats'] . ')' : '' );
            $lines   = [];
            if ( ! $invite ) {
                // Only in the owner's own copy: the guest would see the description too.
                $lines = array_filter( [ $b['phone'], $b['email'] ] );
                foreach ( (array) json_decode( (string) $b['answers'], true ) as $a ) $lines[] = ( $a['label'] ?? '' ) . ': ' . ( $a['value'] ?? '' );
                if ( $b['note'] ) $lines[] = $b['note'];
            }
            $owner = self::owner_link( (int) $b['id'] );
            if ( $owner !== '' && ! $invite ) $lines[] = $owner;
            if ( $invite ) $lines[] = self::l( 'Move or cancel:', 'הזזה או ביטול:' ) . ' ' . self::manage_url( $b );
            $desc = implode( "\n", $lines );
        }
        $meet = $svc && $svc['place']['type'] === 'video' && ! empty( $svc['place']['meet'] ) && $b['status'] !== 'blocked';
        return [
            'booking' => (int) $b['id'], 'event_id' => (string) $b['cal_event'],
            'start' => gmdate( 'c', self::ts( $b['start_utc'] ) ), 'end' => gmdate( 'c', self::ts( $b['end_utc'] ) ),
            'summary' => $summary, 'description' => $desc, 'location' => $meet ? '' : (string) $b['place'],
            'attendee' => $invite ? (string) $b['email'] : '', 'attendee_name' => (string) $b['name'], 'meet' => $meet && $b['video'] === '',
        ];
    }

    /** From the platform: the owner connected or disconnected a calendar. */
    public static function cal_link( array $p ): array {
        $info  = [
            'connected' => ! empty( $p['connected'] ), 'provider' => sanitize_key( (string) ( $p['provider'] ?? '' ) ),
            'email' => sanitize_email( (string) ( $p['email'] ?? '' ) ), 'invite' => ! empty( $p['invite'] ), 'error' => '',
        ];
        $staff = absint( $p['staff'] ?? 0 );
        if ( $staff ) {
            // A staff member's own calendar: kept on their card.
            $person = self::staff_one( $staff );
            if ( ! $person ) return [ 'ok' => false ];
            $data          = array_diff_key( $person, array_flip( [ 'id', 'status', 'sort' ] ) );
            $data['cal']   = $info;
            if ( $info['connected'] ) $data['calendar'] = 'own';
            elseif ( $data['calendar'] === 'own' ) $data['calendar'] = 'store';
            self::upd( 'staff', [ 'data' => wp_json_encode( $data ), 'updated' => self::now() ], $staff );
            self::$staff_cache = null;
        } else {
            self::port()->set( 'calendar', $info );
        }
        self::port()->set( 'busy_gen', (int) self::port()->get( 'busy_gen' ) + 1 );
        // Upcoming bookings go into a newly connected calendar (the tick chain does the rest).
        if ( ! empty( $p['connected'] ) && $info['provider'] !== 'ical' ) {
            self::run( "UPDATE {bookings} SET cal_state = 'retry', cal_tries = 0 WHERE status IN ('confirmed','blocked') AND cal_event = '' AND start_utc > %s AND {T}", self::now() );
        }
        return [ 'ok' => true ];
    }

    /**
     * From the platform: Google said the calendar changed. Busy times are read again;
     * our events that were moved or deleted there are flagged on their booking (the
     * booking itself never changes by itself: the customer wasn't told).
     */
    public static function cal_changed( array $p ): array {
        self::port()->set( 'busy_gen', (int) self::port()->get( 'busy_gen' ) + 1 );
        $flagged = 0;
        foreach ( array_slice( (array) ( $p['events'] ?? [] ), 0, 250 ) as $e ) {
            $b = is_array( $e ) ? self::booking( absint( $e['booking'] ?? 0 ) ) : null;
            // Outlook can only say which event was deleted (not whose): found by its event id.
            if ( ! $b && is_array( $e ) && (string) ( $e['event'] ?? '' ) !== '' ) {
                $b = self::one( 'SELECT * FROM {bookings} WHERE cal_event = %s AND {T} LIMIT 1', (string) $e['event'] );
            }
            if ( ! $b || ! in_array( $b['status'], [ 'confirmed', 'pending' ], true ) || $b['cal_event'] !== (string) ( $e['event'] ?? '' ) ) continue;
            $flag = '';
            $note = '';
            if ( ( $e['status'] ?? '' ) === 'cancelled' ) {
                $flag = 'deleted';
            } else {
                $s = strtotime( (string) ( $e['start'] ?? '' ) );
                $f = strtotime( (string) ( $e['end'] ?? '' ) );
                if ( $s && $f && ( $s !== self::ts( $b['start_utc'] ) || $f !== self::ts( $b['end_utc'] ) ) ) {
                    $flag = 'moved';
                    $note = self::fmt( 'Y-m-d H:i', $s ) . '–' . self::fmt( 'H:i', $f );
                }
            }
            if ( $flag !== '' && ( $flag !== $b['cal_flag'] || $note !== $b['cal_note'] ) ) {
                self::upd( 'bookings', [ 'cal_flag' => $flag, 'cal_note' => $note ], (int) $b['id'] );
                self::log( (int) $b['id'], 'cal_' . $flag, $note );
                $flagged++;
            }
        }
        return [ 'ok' => true, 'flagged' => $flagged ];
    }

    /** Bookings still to put in the calendar (the tick chain). */
    private static function cal_retry( float $until ): void {
        $rows = self::col(
            "SELECT id FROM {bookings} WHERE cal_state = 'retry' AND cal_tries < 5 AND updated < %s AND {T} ORDER BY id LIMIT 10",
            self::sql_time( time() - 5 * MINUTE_IN_SECONDS )
        );
        foreach ( $rows as $id ) {
            if ( microtime( true ) > $until ) return;
            self::upd( 'bookings', [ 'updated' => self::now() ], (int) $id );
            self::cal_sync( (int) $id );
        }
    }

    /* ---------------- taking and letting go ---------------- */

    /** Takes the booking's units on its person's resource. False: someone else has them. Call inside the lock. */
    private static function take_units( int $booking_id, array $svc, int $start, int $seats, int $staff = 0 ): bool {
        [ $a, $b ] = self::units( $svc, $start );
        $sess  = self::sess_for( $svc, $start, $staff );
        $res   = self::resource( $staff );
        $cols  = [ 'resource', 'unit', 'seat', 'booking_id', 'sess' ];
        $fmt   = [ '%s', '%d', '%d', '%d', '%s' ];
        if ( $sess === '' ) {
            $values = [];
            for ( $u = $a; $u < $b; $u++ ) $values[] = [ $res, $u, 0, $booking_id, '' ];
            if ( ! self::port()->insert_many( 'slots', $cols, $fmt, $values ) ) {
                self::drop_units( $booking_id );
                return false;
            }
            return true;
        }
        // A group: its session's time once on the person's resource, then a row per place.
        $existing = self::rows( 'SELECT unit, sess FROM {slots} WHERE resource = %s AND unit >= %d AND unit < %d AND {T}', $res, $a, $b );
        $have     = [];
        foreach ( $existing as $r ) {
            if ( $r['sess'] !== $sess ) return false;
            $have[ (int) $r['unit'] ] = true;
        }
        $used = array_map( 'intval', self::col( 'SELECT seat FROM {slots} WHERE resource = %s AND seat > 0 AND {T}', $sess ) );
        $free = array_values( array_diff( range( 1, (int) $svc['capacity'] ), $used ) );
        if ( count( $free ) < $seats ) return false;
        $values = [];
        for ( $i = 0; $i < $seats; $i++ ) $values[] = [ $sess, intdiv( $start, self::UNIT ), $free[ $i ], $booking_id, $sess ];
        if ( ! self::port()->insert_many( 'slots', $cols, $fmt, $values ) ) {
            self::drop_units( $booking_id );
            return false;
        }
        $missing = [];
        for ( $u = $a; $u < $b; $u++ ) {
            if ( empty( $have[ $u ] ) ) $missing[] = [ $res, $u, 0, 0, $sess ];
        }
        if ( $missing && ! self::port()->insert_many( 'slots', $cols, $fmt, $missing ) ) {
            self::drop_units( $booking_id );
            self::tidy_session( $sess );
            return false;
        }
        return true;
    }

    /** The booking's own unit rows go. */
    private static function drop_units( int $booking_id ): void {
        self::run( 'DELETE FROM {slots} WHERE booking_id = %d AND {T}', $booking_id );
    }

    /** A group session nobody is in any more lets go of its time. */
    private static function tidy_session( string $sess ): void {
        if ( $sess === '' ) return;
        $left = (int) self::val( 'SELECT COUNT(*) FROM {slots} WHERE resource = %s AND seat > 0 AND {T}', $sess );
        if ( ! $left ) self::run( "DELETE FROM {slots} WHERE resource LIKE 'r%%' AND sess = %s AND {T}", $sess );
    }

    private static function release_units( array $b ): void {
        self::drop_units( (int) $b['id'] );
        self::tidy_session( (string) $b['sess'] );
    }

    /**
     * Lets go of holds that ran out (a shopper who left, an order never paid), and
     * declines requests the owner didn't answer in time.
     */
    public static function expire_holds(): void {
        $rows = self::rows( "SELECT * FROM {bookings} WHERE status IN ('held','pending','requested') AND hold_until IS NOT NULL AND hold_until < %s AND {T} LIMIT 200", self::now() );
        foreach ( $rows as $b ) {
            if ( $b['status'] === 'requested' ) {
                self::decline( (int) $b['id'], self::l( 'Not answered in time', 'לא נענה בזמן' ), 'expired' );
                continue;
            }
            self::release_units( $b );
            self::upd( 'bookings', [ 'status' => 'expired', 'hold_until' => null, 'updated' => self::now() ], (int) $b['id'] );
            // A kept waitlist time ran out: the next person in line (the tick tells them; the lock may be held here).
            self::wl_after( $b, 'missed' );
            if ( $b['status'] !== 'held' || ( $b['source'] ?? '' ) === 'waitlist' ) self::port()->cache_set( 'wl_due', 1, HOUR_IN_SECONDS );
        }
    }

    /* ---------------- bookings ---------------- */

    public static function booking( int $id ): ?array {
        return $id ? self::one( 'SELECT * FROM {bookings} WHERE id = %d AND {T}', $id ) : null;
    }

    public static function booking_by_hold( string $token ): ?array {
        if ( ! preg_match( '/^[a-f0-9]{40}$/', $token ) ) return null;
        return self::one( 'SELECT * FROM {bookings} WHERE hold_token = %s AND {T}', $token );
    }

    /** A signed-in customer's own bookings (newest first). */
    public static function customer_bookings( int $customer_id, int $limit = 100 ): array {
        if ( ! $customer_id ) return [];
        return self::rows( "SELECT * FROM {bookings} WHERE customer_id = %d AND status IN ('confirmed','pending','requested','done','noshow','cancelled') AND {T} ORDER BY start_utc DESC LIMIT %d", $customer_id, $limit );
    }

    /** A placed order holds the time while it's paid (the store's checkout: Qwoo_Appointments_Shop). */
    public static function mark_pending( int $id, int $order_id, int $customer_id, int $minutes ): void {
        self::upd( 'bookings', [
            'status' => 'pending', 'order_id' => $order_id, 'hold_until' => gmdate( 'Y-m-d H:i:s', time() + $minutes * 60 ),
            'customer_id' => $customer_id, 'updated' => gmdate( 'Y-m-d H:i:s' ),
        ], $id );
    }

    /** Kept with no end (an order waiting for a bank transfer). */
    public static function keep_hold( int $id ): void {
        self::upd( 'bookings', [ 'hold_until' => null ], $id );
    }

    private static function log( int $id, string $type, string $note = '' ): void {
        $b   = self::booking( $id );
        if ( ! $b ) return;
        $log = json_decode( (string) $b['log'], true );
        $log = is_array( $log ) ? $log : [];
        $log[] = [ 't' => time(), 'type' => $type, 'note' => mb_substr( $note, 0, 200 ) ];
        self::upd( 'bookings', [ 'log' => wp_json_encode( array_slice( $log, -40 ) ) ], $id );
    }

    private static function ip_hash(): string {
        $ip = self::port()->client_ip();
        return $ip !== '' ? substr( hash_hmac( 'sha256', $ip, self::port()->secret( 'ip' ) ), 0, 32 ) : '';
    }

    /**
     * Holds a time for a shopper (10 minutes). { hold, id, until, staff } or a WP_Error.
     * The time must be one of the service's free times right now. $staff: the person
     * chosen (0 = anyone: the least busy of those free then).
     */
    public static function hold( array $svc, int $start, int $seats = 1, int $staff = 0, array $parts = [] ) {
        $seats = max( 1, min( (int) $svc['max_seats'], $seats ) );
        if ( $svc['capacity'] <= 1 ) $seats = 1;
        $team = self::service_staff( $svc );
        if ( $team && ! $staff && empty( $svc['anyone'] ) ) return new WP_Error( 'staff', self::l( 'Choose who you\'d like to book with.', 'צריך לבחור עם מי לקבוע.' ), [ 'status' => 400 ] );
        $ip = self::ip_hash();
        if ( $ip !== '' ) {
            $open = (int) self::val( "SELECT COUNT(*) FROM {bookings} WHERE ip_hash = %s AND status = 'held' AND hold_until > %s AND {T}", $ip, self::now() );
            if ( $open >= 3 ) return new WP_Error( 'holds', self::l( 'You already have times waiting. Finish one of them first.', 'יש לך כבר זמנים שמחכים. כדאי לסיים אחד מהם קודם.' ), [ 'status' => 429 ] );
        }
        if ( ! self::lock() ) return new WP_Error( 'busy', self::l( 'Many people are booking right now. Please try again.', 'הרבה אנשים קובעים עכשיו. אפשר לנסות שוב.' ), [ 'status' => 503 ] );
        try {
            self::expire_holds();
            $free = self::free_staff( $svc, $start, [ 'seats' => $seats, 'staff' => $staff ] );
            if ( ! $free ) {
                return new WP_Error( 'taken', self::l( 'That time was just taken. Please pick another one.', 'הזמן הזה נתפס הרגע. אפשר לבחור זמן אחר.' ), [ 'status' => 409 ] );
            }
            $who   = $team ? ( $staff ?: self::pick_staff( $free, $start ) ) : 0;
            $token = bin2hex( random_bytes( 20 ) );
            $now   = self::now();
            $id    = self::port()->insert( 'bookings', [
                'service_id' => (int) $svc['id'], 'staff_id' => $who, 'sess' => self::sess_for( $svc, $start, $who ),
                'start_utc' => self::sql_time( $start ), 'end_utc' => self::sql_time( $start + $svc['duration'] * 60 ),
                'seats' => $seats, 'status' => 'held', 'hold_until' => self::sql_time( time() + self::HOLD_MIN * 60 ), 'hold_token' => $token,
                'ip_hash' => $ip, 'customer_id' => self::port()->customer_id(), 'price' => (float) $svc['price'] * $seats, 'due_now' => self::due_now( $svc ) * $seats,
                'currency' => self::port()->profile( 'currency' ), 'place' => self::place_text( $svc ), 'created' => $now, 'updated' => $now,
                'parts' => $parts ? wp_json_encode( array_values( $parts ) ) : '',
            ] );
            if ( ! $id || ! self::take_units( $id, $svc, $start, $seats, $who ) ) {
                if ( $id ) self::del( 'bookings', $id );
                return new WP_Error( 'taken', self::l( 'That time was just taken. Please pick another one.', 'הזמן הזה נתפס הרגע. אפשר לבחור זמן אחר.' ), [ 'status' => 409 ] );
            }
            $person = $who ? self::staff_one( $who ) : null;
            return [ 'hold' => $token, 'id' => $id, 'until' => gmdate( 'c', time() + self::HOLD_MIN * 60 ), 'staff' => $person ? $person['name'] : '' ];
        } finally {
            self::unlock();
        }
    }

    /** The shopper changed their mind: the time goes back. */
    public static function release_hold( string $token ): void {
        $b = self::booking_by_hold( $token );
        if ( ! $b || $b['status'] !== 'held' ) return;
        self::release_units( $b );
        self::upd( 'bookings', [ 'status' => 'expired', 'hold_until' => null, 'updated' => self::now() ], (int) $b['id'] );
    }

    public static function extend_hold( int $id, int $minutes ): void {
        self::upd( 'bookings', [ 'hold_until' => self::sql_time( time() + $minutes * 60 ), 'updated' => self::now() ], $id );
    }

    /** The booking form's answers, cleaned against the service's questions. */
    public static function clean_details( array $svc, array $in ) {
        $name  = mb_substr( sanitize_text_field( (string) ( $in['name'] ?? '' ) ), 0, 190 );
        $email = sanitize_email( (string) ( $in['email'] ?? '' ) );
        $phone = mb_substr( preg_replace( '/[^0-9+\-\s()]/', '', (string) ( $in['phone'] ?? '' ) ), 0, 40 );
        if ( $name === '' ) return new WP_Error( 'name', self::l( 'Please write your name.', 'צריך לכתוב שם.' ) );
        if ( ! is_email( $email ) ) return new WP_Error( 'email', self::l( 'Please write a valid email address.', 'צריך לכתוב כתובת מייל תקינה.' ) );
        if ( strlen( preg_replace( '/\D/', '', $phone ) ) < 6 ) return new WP_Error( 'phone', self::l( 'Please write your phone number.', 'צריך לכתוב מספר טלפון.' ) );
        $given   = is_array( $in['answers'] ?? null ) ? $in['answers'] : [];
        $answers = [];
        foreach ( $svc['questions'] as $q ) {
            $v = $given[ $q['id'] ] ?? '';
            if ( $q['type'] === 'checkbox' ) $v = ! empty( $v ) ? self::l( 'Yes', 'כן' ) : '';
            else $v = $q['type'] === 'textarea' ? mb_substr( sanitize_textarea_field( (string) $v ), 0, 2000 ) : mb_substr( sanitize_text_field( (string) $v ), 0, 300 );
            if ( $q['type'] === 'choice' && $v !== '' && ! in_array( $v, $q['options'], true ) ) $v = '';
            if ( $q['required'] && $v === '' ) return new WP_Error( 'answer', sprintf( self::l( 'Please answer "%s".', 'צריך לענות על "%s".' ), $q['label'] ) );
            if ( $v !== '' ) $answers[] = [ 'label' => $q['label'], 'value' => $v ];
        }
        if ( $svc['place']['type'] === 'customer' ) {
            $address = mb_substr( sanitize_text_field( (string) ( $in['address'] ?? '' ) ), 0, 255 );
            if ( $address === '' ) return new WP_Error( 'address', self::l( 'Please write the address.', 'צריך לכתוב את הכתובת.' ) );
            $answers[] = [ 'label' => self::l( 'Address', 'כתובת' ), 'value' => $address, 'address' => true ];
        }
        $tz = (string) ( $in['tz'] ?? '' );
        return [
            'name' => $name, 'email' => $email, 'phone' => $phone, 'answers' => $answers,
            'lang' => preg_match( '/^[a-z]{2}(-[A-Za-z]{2})?$/', (string) ( $in['lang'] ?? '' ) ) ? (string) $in['lang'] : '',
            'tz'   => in_array( $tz, timezone_identifiers_list(), true ) ? $tz : '',
        ];
    }

    public static function save_details( int $id, array $d ): void {
        self::upd( 'bookings', [
            'name' => $d['name'], 'email' => $d['email'], 'phone' => $d['phone'], 'answers' => wp_json_encode( $d['answers'] ),
            'lang' => $d['lang'], 'tz' => $d['tz'], 'updated' => self::now(),
        ], $id );
        foreach ( $d['answers'] as $a ) {
            if ( ! empty( $a['address'] ) ) self::upd( 'bookings', [ 'place' => mb_substr( $a['value'], 0, 255 ) ], $id );
        }
    }

    /**
     * A held (or paid) booking becomes a booking: emails go out. A service the owner
     * approves becomes a request instead (the time stays held until they answer);
     * $approved: the owner said yes.
     */
    public static function confirm( int $id, int $order_id = 0, bool $approved = false ): bool {
        $b = self::booking( $id );
        if ( ! $b ) return false;
        if ( $b['status'] === 'confirmed' ) return true;
        $svc = self::svc_of( $b );
        if ( $b['status'] === 'expired' || $b['status'] === 'cancelled' ) {
            // Paid after the hold ran out: take the time again if it's still free.
            if ( ! $svc || ! self::lock() ) return false;
            try {
                $ok = self::take_units( $id, $svc, self::ts( $b['start_utc'] ), (int) $b['seats'], (int) $b['staff_id'] );
            } finally {
                self::unlock();
            }
            if ( ! $ok ) return false;
        }
        $order = $order_id ?: (int) $b['order_id'];
        if ( ! $approved && $svc && $svc['approval'] === 'owner' && $b['source'] !== 'owner' ) {
            if ( $b['status'] === 'requested' ) return true;
            $until = min( self::ts( $b['start_utc'] ) - 15 * MINUTE_IN_SECONDS, time() + (int) $svc['approval_hours'] * HOUR_IN_SECONDS );
            self::upd( 'bookings', [ 'status' => 'requested', 'hold_until' => self::sql_time( max( time() + 15 * MINUTE_IN_SECONDS, $until ) ), 'hold_token' => '', 'order_id' => $order, 'updated' => self::now() ], $id );
            self::log( $id, 'requested' );
            $b = self::booking( $id );
            self::wl_after( $b, 'booked' );
            self::send( 'booking_requested', $b );
            self::send( 'booking_request', $b );
            self::port()->alert( $id, (string) $b['name'], self::l( 'Waiting for you: ', 'מחכה לאישורך: ' ) . self::title_for( $b ) . ' · ' . self::fmt( 'D j M, H:i', self::ts( $b['start_utc'] ) ) );
            self::port()->booking_event( $b, 'requested' );
            return true;
        }
        self::upd( 'bookings', [ 'status' => 'confirmed', 'hold_until' => null, 'hold_token' => '', 'order_id' => $order, 'updated' => self::now() ], $id );
        self::log( $id, $approved ? 'approved' : 'confirmed' );
        // Into the owner's calendar first: a Meet link made there goes into the confirmation.
        self::cal_sync( $id );
        $b = self::booking( $id );
        self::wl_after( $b, 'booked' );
        self::send( 'booking_confirmed', $b );
        if ( ! $approved ) {
            self::send( 'booking_new', $b );
            self::port()->alert( $id, (string) $b['name'], self::title_for( $b ) . ' · ' . self::fmt( 'D j M, H:i', self::ts( $b['start_utc'] ) ) );
        }
        self::port()->booking_event( $b, 'confirmed' );
        return true;
    }

    /** The owner says no to a request (or nobody answered in time): the time goes back, a payment is refunded. */
    public static function decline( int $id, string $why = '', string $by = 'owner' ) {
        $b = self::booking( $id );
        if ( ! $b || $b['status'] !== 'requested' ) return new WP_Error( 'status', 'Only requests can be declined.' );
        self::release_units( $b );
        self::upd( 'bookings', [ 'status' => 'cancelled', 'hold_until' => null, 'updated' => self::now() ], $id );
        self::log( $id, 'declined', $by . ( $why !== '' ? ': ' . $why : '' ) );
        self::refund_all( $b, self::l( 'Booking request declined', 'בקשת התור נדחתה' ) );
        self::pass_return( $b );
        $b = self::booking( $id );
        if ( self::reachable( $b ) ) self::send( 'booking_declined', $b, [ 'why' => $why ] );
        self::port()->booking_event( $b, 'declined' );
        self::waitlist_freed( (int) $b['service_id'] );
        return true;
    }

    /** The booking's whole payment back (a declined request). */
    private static function refund_all( array $b, string $reason ): void {
        // The port refunds what this booking's payment paid (a store: its order lines), and notes a failure.
        self::port()->pay( 'refund', $b, [
            'reason' => $reason,
            'failed' => self::l( 'The booking request was declined, but the refund didn\'t go through (%s). Refund it from the order.', 'בקשת התור נדחתה, אבל ההחזר לא עבר (%s). אפשר להחזיר מההזמנה.' ),
        ] );
    }

    /** Cancels a booking (the shopper's link or the owner). */
    public static function cancel( int $id, string $by, bool $tell = true, string $why = '' ) {
        $b = self::booking( $id );
        if ( ! $b ) return new WP_Error( 'missing', 'That booking doesn\'t exist any more.' );
        if ( in_array( $b['status'], [ 'cancelled', 'expired' ], true ) ) return true;
        self::release_units( $b );
        self::upd( 'bookings', [ 'status' => 'cancelled', 'hold_until' => null, 'updated' => self::now() ], $id );
        self::log( $id, 'cancelled', $by . ( $why !== '' ? ': ' . $why : '' ) );
        self::cal_sync( $id );
        $was_on = in_array( $b['status'], [ 'confirmed', 'pending', 'requested' ], true );
        // A request the shopper takes back is refunded in full (the owner never said yes).
        if ( $b['status'] === 'requested' ) self::refund_all( $b, self::l( 'Booking request withdrawn', 'בקשת התור בוטלה' ) );
        elseif ( $was_on && in_array( $by, [ 'shopper', 'noanswer' ], true ) ) self::refund_on_cancel( $b );
        // A package session goes back (customers can only cancel in time).
        if ( $was_on ) self::pass_return( $b );
        $b = self::booking( $id );
        if ( $was_on && $tell && self::reachable( $b ) ) self::send( 'booking_cancelled', $b, [ 'by' => $by ] );
        if ( $was_on && $by === 'shopper' ) self::send( 'booking_cancelled_team', $b );
        self::port()->booking_event( $b, 'cancelled' );
        if ( $was_on ) self::waitlist_freed( (int) $b['service_id'] );
        return true;
    }

    /** The store's refund rule when a shopper cancels in time. */
    private static function refund_on_cancel( array $b ): void {
        if ( ! self::port()->pay( 'paid', $b ) ) return;
        $svc  = self::service( (int) $b['service_id'] );
        $rule = $svc ? (string) self::rule( $svc, 'refund' ) : self::settings()['rules']['refund'];
        if ( $rule !== 'full' ) {
            self::port()->pay( 'note', $b, [ 'text' => self::l( 'The customer cancelled the booking. Your rule keeps the payment.', 'הלקוח ביטל את התור. לפי הכלל שלך התשלום נשאר.' ) ] );
            return;
        }
        self::refund_all( $b, self::l( 'Booking cancelled by the customer', 'התור בוטל על ידי הלקוח' ) );
    }

    /** Moves a booking to another free time (the owner may also give it to someone else on the team). */
    public static function move( int $id, int $start, string $by, bool $tell = true, int $to_staff = -1 ) {
        $b   = self::booking( $id );
        $svc = $b ? self::svc_of( $b ) : null;
        if ( ! $b || ! $svc ) return new WP_Error( 'missing', 'That booking doesn\'t exist any more.' );
        if ( ! in_array( $b['status'], [ 'confirmed', 'pending', 'requested' ], true ) ) return new WP_Error( 'status', 'Only upcoming bookings can be moved.' );
        $staff = $by === 'owner' && $to_staff >= 0 && ( ! $to_staff || in_array( $to_staff, self::service_staff( $svc ), true ) ) ? $to_staff : (int) $b['staff_id'];
        if ( self::service_staff( $svc ) && ! $staff ) $staff = (int) $b['staff_id'];
        if ( ! self::lock() ) return new WP_Error( 'busy', self::l( 'Please try again in a moment.', 'אפשר לנסות שוב בעוד רגע.' ), [ 'status' => 503 ] );
        try {
            self::expire_holds();
            $opt = [ 'exclude' => $id, 'owner' => $by === 'owner', 'seats' => (int) $b['seats'], 'staff' => $staff ];
            if ( $b['sess'] !== '' && ! self::others_in( $b ) ) $opt['exclude_sess'] = $b['sess'];
            if ( ! self::is_free( $svc, $start, $opt ) ) return new WP_Error( 'taken', self::l( 'That time isn\'t free. Please pick another one.', 'הזמן הזה לא פנוי. אפשר לבחור זמן אחר.' ), [ 'status' => 409 ] );
            $old_start = self::ts( $b['start_utc'] );
            $old_staff = (int) $b['staff_id'];
            self::release_units( $b );
            if ( ! self::take_units( $id, $svc, $start, (int) $b['seats'], $staff ) ) {
                self::take_units( $id, $svc, $old_start, (int) $b['seats'], $old_staff );
                return new WP_Error( 'taken', self::l( 'That time was just taken. Please pick another one.', 'הזמן הזה נתפס הרגע. אפשר לבחור זמן אחר.' ), [ 'status' => 409 ] );
            }
            self::upd( 'bookings', [
                'start_utc' => self::sql_time( $start ), 'end_utc' => self::sql_time( $start + $svc['duration'] * 60 ), 'staff_id' => $staff,
                'sess' => self::sess_for( $svc, $start, $staff ), 'reminded' => 0, 'cal_flag' => '', 'cal_note' => '', 'confirm_state' => '', 'confirm_at' => null,
                'moves' => (int) $b['moves'] + ( $by === 'shopper' ? 1 : 0 ), 'updated' => self::now(),
            ], $id );
        } finally {
            self::unlock();
        }
        self::log( $id, 'moved', $by . ': ' . self::fmt( 'Y-m-d H:i', $old_start ) . ' → ' . self::fmt( 'Y-m-d H:i', $start ) );
        // Another person's calendar: out of the old one, into the new one.
        if ( $old_staff !== $staff && $b['cal_event'] !== '' ) {
            self::upd( 'bookings', [ 'status' => 'cancelled' ], $id );
            self::upd( 'bookings', [ 'staff_id' => $old_staff ], $id );
            self::cal_sync( $id );
            self::upd( 'bookings', [ 'status' => $b['status'], 'staff_id' => $staff, 'cal_event' => '' ], $id );
        }
        self::cal_sync( $id );
        $b = self::booking( $id );
        if ( $tell && self::reachable( $b ) ) self::send( 'booking_moved', $b );
        if ( $by === 'shopper' ) self::send( 'booking_new', $b, [ 'moved' => true ] );
        // The old time is free now.
        self::waitlist_freed( (int) $b['service_id'] );
        return true;
    }

    private static function others_in( array $b ): bool {
        return (int) self::val( 'SELECT COUNT(*) FROM {slots} WHERE resource = %s AND seat > 0 AND booking_id <> %d AND {T}', $b['sess'], (int) $b['id'] ) > 0;
    }

    /** The owner adds a booking by hand (a phone call) or blocks time (for one person, or the store). */
    public static function owner_create( array $in ) {
        // Phase 6a: "Repeats" (every week / 2 weeks / month…): one booking per free time, same series.
        $repeat = empty( $in['block'] ) ? self::clean_repeat( $in['repeat'] ?? null ) : null;
        if ( $repeat ) return self::owner_create_series( $in, $repeat );
        $start = self::parse_start( $in['start'] ?? '' );
        if ( ! $start ) return new WP_Error( 'start', 'Choose a day and time.' );
        $now   = self::now();
        $staff = absint( $in['staff_id'] ?? 0 );
        if ( $staff && ! self::staff_one( $staff ) ) return new WP_Error( 'staff', 'That person isn\'t on your team any more.' );
        if ( ! empty( $in['block'] ) ) {
            $minutes = max( 5, min( 24 * 60, intdiv( (int) ( $in['minutes'] ?? 60 ), 5 ) * 5 ) );
            $busy    = [ 'id' => 0, 'capacity' => 1, 'duration' => $minutes, 'buffer_before' => 0, 'buffer_after' => 0 ];
            if ( ! self::lock() ) return new WP_Error( 'busy', 'Please try again in a moment.' );
            try {
                $id = self::port()->insert( 'bookings', [ 'service_id' => 0, 'staff_id' => $staff, 'start_utc' => self::sql_time( $start ), 'end_utc' => self::sql_time( $start + $minutes * 60 ), 'status' => 'blocked', 'source' => 'owner', 'note' => mb_substr( sanitize_text_field( (string) ( $in['note'] ?? '' ) ), 0, 200 ), 'created' => $now, 'updated' => $now ] );
                if ( ! self::take_units( $id, $busy, $start, 1, $staff ) ) {
                    self::del( 'bookings', $id );
                    return new WP_Error( 'taken', 'Part of that time is already booked. Move or cancel those bookings first.' );
                }
            } finally {
                self::unlock();
            }
            self::cal_sync( $id );
            return self::owner_view( self::booking( $id ) );
        }
        $svc = self::service( absint( $in['service_id'] ?? 0 ) );
        if ( ! $svc ) return new WP_Error( 'service', 'Choose a service.' );
        $visit = self::visit( $svc, $in['parts'] ?? [] );
        if ( is_wp_error( $visit ) ) return $visit;
        [ $svc, $parts ] = $visit;
        $series = preg_match( '/^s[a-z0-9]{10}$/', (string) ( $in['_series'] ?? '' ) ) ? (string) $in['_series'] : '';
        $team = self::service_staff( $svc );
        if ( $team && $staff && ! in_array( $staff, $team, true ) ) return new WP_Error( 'staff', 'That person doesn\'t give this service.' );
        if ( ! $team ) $staff = 0;
        $details = self::clean_details( $svc, $in + [ 'email' => '' ] );
        // The owner may add someone without an email (a walk-in): only a name is needed then.
        if ( is_wp_error( $details ) && in_array( $details->get_error_code(), [ 'email', 'phone' ], true ) ) {
            $details = [ 'name' => mb_substr( sanitize_text_field( (string) ( $in['name'] ?? '' ) ), 0, 190 ), 'email' => is_email( $in['email'] ?? '' ) ? sanitize_email( $in['email'] ) : '', 'phone' => mb_substr( preg_replace( '/[^0-9+\-\s()]/', '', (string) ( $in['phone'] ?? '' ) ), 0, 40 ), 'answers' => [], 'lang' => '', 'tz' => '' ];
            if ( $details['name'] === '' ) return new WP_Error( 'name', 'Write the customer\'s name.' );
        } elseif ( is_wp_error( $details ) ) {
            return $details;
        }
        if ( ! self::lock() ) return new WP_Error( 'busy', 'Please try again in a moment.' );
        try {
            self::expire_holds();
            $seats = max( 1, min( (int) $svc['capacity'], (int) ( $in['seats'] ?? 1 ) ) );
            $free  = self::free_staff( $svc, $start, [ 'owner' => true, 'seats' => $seats, 'staff' => $staff ] );
            if ( ! $free ) return new WP_Error( 'taken', 'That time isn\'t free. Choose another time, or move what\'s there first.' );
            if ( $team && ! $staff ) $staff = self::pick_staff( $free, $start );
            $id = self::port()->insert( 'bookings', [
                'service_id' => (int) $svc['id'], 'staff_id' => $staff, 'sess' => self::sess_for( $svc, $start, $staff ), 'start_utc' => self::sql_time( $start ), 'end_utc' => self::sql_time( $start + $svc['duration'] * 60 ),
                'seats' => $seats, 'status' => 'held', 'hold_until' => self::sql_time( time() + 300 ), 'price' => (float) $svc['price'] * $seats, 'currency' => self::port()->profile( 'currency' ),
                'place' => self::place_text( $svc ), 'source' => 'owner', 'created' => $now, 'updated' => $now,
                'parts' => $parts ? wp_json_encode( $parts ) : '', 'series' => $series,
            ] );
            if ( ! self::take_units( $id, $svc, $start, $seats, $staff ) ) {
                self::del( 'bookings', $id );
                return new WP_Error( 'taken', 'That time was just taken.' );
            }
        } finally {
            self::unlock();
        }
        self::save_details( $id, $details );
        $user = $details['email'] !== '' ? self::port()->customer_by_email( $details['email'] ) : 0;
        if ( $user ) self::upd( 'bookings', [ 'customer_id' => $user ], $id );
        self::upd( 'bookings', [ 'status' => 'confirmed', 'hold_until' => null, 'note' => mb_substr( sanitize_textarea_field( (string) ( $in['note'] ?? '' ) ), 0, 2000 ), 'updated' => self::now() ], $id );
        self::log( $id, 'created', 'owner' );
        // Paid with a package the customer holds (the owner picked it: no email check).
        if ( trim( (string) ( $in['pass'] ?? '' ) ) !== '' ) {
            $used = self::pass_use( $id, (string) $in['pass'], true );
            if ( is_wp_error( $used ) ) self::log( $id, 'pass_fail', $used->get_error_message() );
        }
        self::cal_sync( $id );
        $b = self::booking( $id );
        if ( ! empty( $in['tell'] ) && self::reachable( $b ) ) self::send( 'booking_confirmed', $b );
        self::port()->booking_event( $b, 'confirmed' );
        return self::owner_view( $b );
    }

    public static function parse_start( $v ): int {
        $v = is_scalar( $v ) ? trim( (string) $v ) : '';
        if ( $v === '' ) return 0;
        // "2026-11-18T10:00" without a zone = the store's time; with Z / an offset = that moment.
        if ( preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?$/', $v ) ) {
            $d = date_create_immutable( str_replace( 'T', ' ', $v ), self::tz() );
        } else {
            $d = date_create_immutable( $v );
        }
        if ( ! $d ) return 0;
        $ts = $d->getTimestamp();
        return $ts % 60 === 0 ? $ts : 0;
    }

    /* ---------------- words ---------------- */

    public static function place_text( array $svc ): string {
        $p = $svc['place'];
        switch ( $p['type'] ) {
            case 'phone':    return $p['note'] !== '' ? $p['note'] : self::l( 'Phone call', 'שיחת טלפון' );
            case 'video':    return self::l( 'Video call', 'שיחת וידאו' );
            case 'customer': return self::l( 'At your address', 'בכתובת שלך' );
        }
        if ( $p['address'] !== '' ) return $p['address'];
        return (string) self::port()->profile( 'address' );
    }

    public static function when_text( array $b, string $tz = '' ): string {
        $ts   = self::ts( $b['start_utc'] );
        $zone = $tz !== '' && in_array( $tz, timezone_identifiers_list(), true ) ? new DateTimeZone( $tz ) : self::tz();
        return self::fmt( 'l, j F Y', $ts, $zone ) . ' · ' . self::fmt( 'H:i', $ts, $zone );
    }

    /* ---------------- links ---------------- */

    public static function key( int $id, string $email ): string {
        return substr( hash_hmac( 'sha256', $id . '|' . strtolower( $email ), self::port()->secret( 'manage' ) ), 0, 40 );
    }

    public static function check_key( array $b, string $k ): bool {
        if ( $b['email'] === '' || ! preg_match( '/^[a-f0-9]{40}$/', $k ) ) return false;
        if ( hash_equals( self::key( (int) $b['id'], (string) $b['email'] ), $k ) ) return true;
        // A business that moved here from Openly Bookings (the platform's appt_import): links sent before the move were
        // made with its old secret, for the bookings it brought (ids up to legacy_max).
        $legacy = self::port()->profile( 'legacy_manage' );
        if ( ! is_array( $legacy ) || (string) ( $legacy['secret'] ?? '' ) === '' || (int) $b['id'] > (int) ( $legacy['max'] ?? 0 ) ) return false;
        return hash_equals( substr( hash_hmac( 'sha256', (int) $b['id'] . '|' . strtolower( (string) $b['email'] ), (string) $legacy['secret'] ), 0, 40 ), $k );
    }

    public static function manage_url( array $b ): string {
        return self::front() . '/booking/' . (int) $b['id'] . '?k=' . self::key( (int) $b['id'], (string) $b['email'] );
    }

    /** The owner's subscribe link (feed_base: where the business serves its feed). */
    public static function feed_url(): string {
        return (string) self::port()->profile( 'feed_base' ) . '?k=' . self::settings()['feed'];
    }

    private static function title_for( array $b ): string {
        $svc   = self::service( (int) $b['service_id'] );
        $parts = self::parts_text( $b );
        return ( $svc ? $svc['name'] : self::l( 'Booking', 'תור' ) ) . ( $parts !== '' ? ' + ' . $parts : '' );
    }

    /** Google Calendar's "add" link for the shopper. */
    public static function google_link( array $b ): string {
        $fmt = static fn( $sql ) => gmdate( 'Ymd\THis\Z', self::ts( $sql ) );
        return 'https://calendar.google.com/calendar/render?' . http_build_query( [
            'action'   => 'TEMPLATE',
            'text'     => self::title_for( $b ) . ' · ' . html_entity_decode( (string) self::port()->profile( 'name' ), ENT_QUOTES ),
            'dates'    => $fmt( $b['start_utc'] ) . '/' . $fmt( $b['end_utc'] ),
            'details'  => self::manage_url( $b ),
            'location' => (string) $b['place'],
        ], '', '&', PHP_QUERY_RFC3986 );
    }

    public static function outlook_link( array $b ): string {
        $fmt = static fn( $sql ) => gmdate( 'Y-m-d\TH:i:s\Z', self::ts( $sql ) );
        return 'https://outlook.live.com/calendar/0/deeplink/compose?' . http_build_query( [
            'subject' => self::title_for( $b ) . ' · ' . html_entity_decode( (string) self::port()->profile( 'name' ), ENT_QUOTES ),
            'startdt' => $fmt( $b['start_utc'] ), 'enddt' => $fmt( $b['end_utc'] ),
            'body' => self::manage_url( $b ), 'location' => (string) $b['place'], 'path' => '/calendar/action/compose', 'rru' => 'addevent',
        ], '', '&', PHP_QUERY_RFC3986 );
    }

    /* ---------------- iCal ---------------- */

    private static function ics_text( string $v ): string {
        $v = str_replace( [ '\\', ';', ',', "\r\n", "\n" ], [ '\\\\', '\;', '\,', '\n', '\n' ], $v );
        return $v;
    }

    private static function ics_fold( string $line ): string {
        $out = '';
        while ( strlen( $line ) > 74 ) {
            $cut = 74;
            while ( $cut > 1 && ( ord( $line[ $cut ] ) & 0xC0 ) === 0x80 ) $cut--; // never split a UTF-8 letter
            $out .= substr( $line, 0, $cut ) . "\r\n ";
            $line = substr( $line, $cut );
        }
        return $out . $line;
    }

    private static function ics_event( array $b, bool $full, string $method = '' ): array {
        $host = wp_parse_url( self::front(), PHP_URL_HOST ) ?: 'store';
        $name = self::title_for( $b );
        $lines = [
            'BEGIN:VEVENT',
            'UID:booking-' . (int) $b['id'] . '@' . $host,
            'DTSTAMP:' . gmdate( 'Ymd\THis\Z' ),
            'DTSTART:' . gmdate( 'Ymd\THis\Z', self::ts( $b['start_utc'] ) ),
            'DTEND:' . gmdate( 'Ymd\THis\Z', self::ts( $b['end_utc'] ) ),
            'SEQUENCE:' . max( 0, intdiv( self::ts( $b['updated'] ) - self::ts( $b['created'] ), 60 ) ),
        ];
        if ( $b['status'] === 'blocked' ) {
            $lines[] = 'SUMMARY:' . self::ics_text( self::l( 'Busy', 'תפוס' ) . ( $b['note'] ? ' · ' . $b['note'] : '' ) );
        } elseif ( $method !== '' ) {
            // The shopper's own copy.
            $lines[] = 'SUMMARY:' . self::ics_text( $name . ' · ' . html_entity_decode( (string) self::port()->profile( 'name' ), ENT_QUOTES ) );
            $lines[] = 'DESCRIPTION:' . self::ics_text( self::manage_url( $b ) );
            if ( $b['place'] !== '' ) $lines[] = 'LOCATION:' . self::ics_text( (string) $b['place'] );
            $lines[] = 'STATUS:' . ( $b['status'] === 'cancelled' ? 'CANCELLED' : 'CONFIRMED' );
        } else {
            $first = trim( explode( ' ', (string) $b['name'] )[0] ?? '' );
            $lines[] = 'SUMMARY:' . self::ics_text( $name . ( $full ? ' · ' . $b['name'] : ( $first !== '' ? ' · ' . $first : '' ) ) );
            if ( $full ) {
                $desc = array_filter( [ $b['phone'], $b['email'] ] );
                foreach ( (array) json_decode( (string) $b['answers'], true ) as $a ) $desc[] = ( $a['label'] ?? '' ) . ': ' . ( $a['value'] ?? '' );
                if ( $b['note'] ) $desc[] = $b['note'];
                $lines[] = 'DESCRIPTION:' . self::ics_text( implode( "\n", $desc ) );
            }
            if ( $b['place'] !== '' && $full ) $lines[] = 'LOCATION:' . self::ics_text( (string) $b['place'] );
        }
        $lines[] = 'END:VEVENT';
        return $lines;
    }

    private static function ics_wrap( array $events, string $method = '' ): string {
        $lines = array_merge( [ 'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Openly//Appointments//EN', 'CALSCALE:GREGORIAN' ], $method !== '' ? [ 'METHOD:' . $method ] : [ 'X-WR-CALNAME:' . self::ics_text( html_entity_decode( (string) self::port()->profile( 'name' ), ENT_QUOTES ) ) ], $events, [ 'END:VCALENDAR' ] );
        return implode( "\r\n", array_map( [ __CLASS__, 'ics_fold' ], $lines ) ) . "\r\n";
    }

    /** One booking as a calendar file (the email's attachment, the "Apple / other" link). */
    public static function ics_for( array $b ): string {
        return self::ics_wrap( self::ics_event( $b, false, 'PUBLISH' ), 'PUBLISH' );
    }

    /** The owner's subscribe link: bookings from 30 days back to a year ahead. */
    public static function feed( string $k ): ?string {
        $s = self::settings();
        if ( ! preg_match( '/^[a-f0-9]{48}$/', $k ) || ! hash_equals( $s['feed'], $k ) ) return null;
        $full = ! empty( self::raw()['feed_full'] );
        $rows = self::rows( "SELECT * FROM {bookings} WHERE status IN ('confirmed','pending','done','blocked') AND start_utc >= %s AND start_utc < %s AND {T} ORDER BY start_utc LIMIT 3000", self::sql_time( time() - 30 * DAY_IN_SECONDS ), self::sql_time( time() + 366 * DAY_IN_SECONDS ) );
        $events = [];
        foreach ( $rows as $b ) $events = array_merge( $events, self::ics_event( $b, $full ) );
        return self::ics_wrap( $events );
    }

    /* ---------------- emails ---------------- */

    /** Store emails (Qwoo_Store_Emails): their tokens and the booking's card. */
    public static function email_args( array $b ): array {
        $svc = self::service( (int) $b['service_id'] );
        $ts  = self::ts( $b['start_utc'] );
        $first = trim( explode( ' ', (string) $b['name'] )[0] ?? '' );
        return [
            'first_name'     => $first,
            'service_name'   => $svc ? self::title_for( $b ) : '',
            'booking_date'   => self::fmt( 'l, j F Y', $ts ),
            'booking_time'   => self::fmt( 'H:i', $ts ),
            'booking_place'  => (string) $b['place'],
            'customer_name'  => (string) $b['name'],
            'customer_phone' => (string) ( $b['phone'] ?? '' ),
            'customer_email' => (string) ( $b['email'] ?? '' ),
            'booking_url'    => self::manage_url( $b ),
            'calendar_url'   => self::google_link( $b ),
            'owner_url'      => self::owner_link( (int) $b['id'] ),
        ];
    }

    private static function owner_link( int $id ): string {
        $base = rtrim( (string) self::port()->profile( 'owner_base' ), '/' );
        return $base !== '' ? $base . '/app/appointments/' . $id : '';
    }

    /** What the booking_details email block shows. */
    public static function email_card( array $b ): array {
        $svc     = self::service( (int) $b['service_id'] );
        $ts      = self::ts( $b['start_utc'] );
        $minutes = (int) round( ( self::ts( $b['end_utc'] ) - $ts ) / 60 );
        $rows    = [];
        $rows[]  = [ 'kind' => 'service', 'k' => self::l( 'Service', 'שירות' ), 'v' => $svc ? self::title_for( $b ) : '' ];
        $rows[]  = [ 'kind' => 'when', 'k' => self::l( 'When', 'מתי' ), 'v' => self::fmt( 'l, j F Y', $ts ) . ' · ' . self::fmt( 'H:i', $ts ) . ' (' . sprintf( self::l( '%d minutes', '%d דקות' ), $minutes ) . ')' ];
        if ( $b['tz'] !== '' && $b['tz'] !== self::port()->profile( 'tz_name' ) && in_array( $b['tz'], timezone_identifiers_list(), true ) ) {
            $rows[] = [ 'kind' => 'your_time', 'k' => self::l( 'Your time', 'אצלך' ), 'v' => self::fmt( 'l, j F · H:i', $ts, new DateTimeZone( $b['tz'] ) ) ];
        }
        $person = self::staff_one( (int) $b['staff_id'] );
        if ( $person ) $rows[] = [ 'kind' => 'staff', 'k' => self::l( 'With', 'עם' ), 'v' => $person['name'] ];
        if ( (int) $b['seats'] > 1 ) $rows[] = [ 'kind' => 'seats', 'k' => self::l( 'Places', 'מקומות' ), 'v' => (string) (int) $b['seats'] ];
        if ( $b['place'] !== '' ) $rows[] = [ 'kind' => 'place', 'k' => self::l( 'Where', 'איפה' ), 'v' => (string) $b['place'] ];
        $video = $b['video'] !== '' ? (string) $b['video'] : ( $svc ? (string) $svc['place']['link'] : '' );
        if ( $svc && $svc['place']['type'] === 'video' && $video !== '' && $b['status'] === 'confirmed' ) $rows[] = [ 'kind' => 'video', 'k' => self::l( 'Video link', 'קישור לשיחה' ), 'v' => $video, 'link' => true ];
        $series = self::series_row( $b );
        if ( $series ) $rows[] = $series;
        if ( self::$card_extra ) $rows[] = self::$card_extra;
        foreach ( self::care_rows( $b ) as $r ) $rows[] = $r;
        if ( (int) ( $b['pass_id'] ?? 0 ) && ( $pass = self::pass_row( (int) $b['pass_id'] ) ) ) {
            $pv     = self::pass_view( $pass, false );
            $rows[] = [ 'kind' => 'pass', 'k' => self::l( 'Paid with', 'שולם עם' ), 'v' => $pv['package'] . ' · ' . sprintf( self::l( '%d sessions left', 'נשארו %d כניסות' ), $pv['left'] ) ];
        }
        if ( (float) $b['due_now'] > 0 && $b['order_id'] ) $rows[] = [ 'kind' => 'paid', 'k' => self::l( 'Paid', 'שולם' ), 'v' => self::port()->money( (float) $b['due_now'], (string) $b['currency'] ) ];
        $rest = (float) $b['price'] - ( $b['order_id'] ? (float) $b['due_now'] : 0 );
        if ( $rest > 0 && $svc && ( $svc['pay'] !== 'free' || (int) ( $b['pass_id'] ?? 0 ) ) ) $rows[] = [ 'kind' => 'rest', 'k' => self::l( 'To pay there', 'לתשלום במקום' ), 'v' => self::port()->money( $rest, (string) $b['currency'] ) ];
        return [ 'rows' => $rows, 'google' => self::google_link( $b ), 'outlook' => self::outlook_link( $b ), 'manage' => self::manage_url( $b ), 'labels' => [ 'google' => 'Google', 'outlook' => 'Outlook', 'manage' => self::l( 'Move or cancel', 'הזזה או ביטול' ) ] ];
    }

    /** The subject a booking email has when the owner didn't write one. */
    public static function default_subject( string $id, bool $moved = false ): string {
        switch ( $id ) {
            case 'booking_confirmed':      return self::l( 'Your booking at {store_name}: {booking_date}', 'התור שלך ב{store_name}: {booking_date}' );
            case 'booking_reminder':       return self::l( 'Reminder: {service_name} on {booking_date} at {booking_time}', 'תזכורת: {service_name} ב{booking_date} בשעה {booking_time}' );
            case 'booking_moved':          return self::l( 'Your booking moved to {booking_date} at {booking_time}', 'התור שלך הוזז ל{booking_date} בשעה {booking_time}' );
            case 'booking_cancelled':      return self::l( 'Your booking was cancelled', 'התור שלך בוטל' );
            case 'booking_requested':      return self::l( 'We got your request: {service_name}, {booking_date}', 'קיבלנו את הבקשה שלך: {service_name}, {booking_date}' );
            case 'booking_declined':       return self::l( 'About your request for {booking_date}', 'לגבי הבקשה שלך ל{booking_date}' );
            case 'booking_new':            return $moved ? self::l( 'Booking moved: {customer_name}, {booking_date} {booking_time}', 'תור הוזז: {customer_name}, {booking_date} {booking_time}' ) : self::l( 'New booking: {customer_name}, {booking_date} {booking_time}', 'תור חדש: {customer_name}, {booking_date} {booking_time}' );
            case 'booking_request':        return self::l( 'Waiting for you: {customer_name}, {booking_date} {booking_time}', 'מחכה לאישורך: {customer_name}, {booking_date} {booking_time}' );
            case 'booking_cancelled_team': return self::l( 'Booking cancelled: {customer_name}, {booking_date} {booking_time}', 'תור בוטל: {customer_name}, {booking_date} {booking_time}' );
            case 'booking_confirm_request': return self::l( 'Are you coming? {service_name}, {booking_date} at {booking_time}', 'מגיעים? {service_name}, {booking_date} בשעה {booking_time}' );
            case 'booking_unconfirmed':    return self::l( 'Not confirmed: {customer_name}, {booking_date} {booking_time}', 'לא אושר: {customer_name}, {booking_date} {booking_time}' );
            case 'booking_waitlist':       return self::l( 'You\'re on the waitlist: {service_name}', 'נרשמת לרשימת ההמתנה: {service_name}' );
            case 'booking_waitlist_offer': return self::l( 'A place opened up: {service_name}, {booking_date}', 'התפנה מקום: {service_name}, {booking_date}' );
            case 'booking_package':        return self::l( 'Your package at {store_name}: {service_name}', 'החבילה שלך ב{store_name}: {service_name}' );
        }
        return '{store_name}';
    }

    /** The owner's email: the new-order recipient the platform sets at setup (the account's email), else the site's. */
    public static function owner_email(): string {
        return (string) self::port()->profile( 'owner_email' );
    }

    const TEAM_EMAILS = [ 'booking_new', 'booking_request', 'booking_cancelled_team', 'booking_unconfirmed' ];

    /** Sends one of the booking emails (store emails catalog). Team emails also go to the staff member it's with. */
    /** 1.5.3: a customer with only a phone number is told too (a message, by the owner's channel choice; send() skips the email). */
    private static function reachable( array $b ): bool {
        return (string) $b['email'] !== '' || (string) $b['phone'] !== '';
    }

    public static function send( string $id, array $b, array $extra = [] ): void {
        if ( ! self::port()->can_mail() ) return;
        $team = in_array( $id, self::TEAM_EMAILS, true );
        if ( $team ) {
            // The owner's own list for this email (store emails → To), else Settings' address, else the owner.
            $list = array_filter( self::port()->mail_to( $id ), 'is_email' );
            $to   = $list ?: [ self::settings()['notify_to'] ?: self::owner_email() ];
            $p    = self::staff_one( (int) $b['staff_id'] );
            if ( $p && $p['notify'] && is_email( $p['email'] ) ) $to[] = $p['email'];
            $to = implode( ',', array_unique( array_map( 'strtolower', $to ) ) );
        } else {
            self::phone( $id, $b );
            $to = (string) $b['email'];
            if ( ! is_email( $to ) ) return;
        }
        $args     = self::email_args( $b ) + [ 'booking' => self::email_card( $b ), 'team' => $team ];
        $defaults = [ $id => self::default_subject( $id, ! empty( $extra['moved'] ) ) ];
        // The customer's own copy as a calendar file: [ file name => text ].
        $files = [];
        if ( ! $team && in_array( $id, [ 'booking_confirmed', 'booking_moved', 'booking_reminder' ], true ) ) {
            $files[ 'booking-' . (int) $b['id'] . '.ics' ] = self::ics_for( $b );
        }
        $result = '';
        try {
            self::port()->mail( $id, $to, $defaults[ $id ] ?? '{store_name}', $args, $files );
            // Sent, failed or switched off by the owner: only what really went out is written as sent.
            if ( method_exists( self::port(), 'mail_result' ) ) $result = self::port()->mail_result();
        } catch ( \Throwable $e ) {
            $result = 'failed';
            error_log( '[openly bookings] email ' . $id . ': ' . $e->getMessage() ); // phpcs:ignore
        }
        if ( $result !== 'off' ) self::log( (int) $b['id'], $result === 'failed' ? 'email_fail' : 'email', $id );
    }

    /* ---------------- the customer confirms (asked before the appointment) ---------------- */

    /** [ service id => confirm rule ] for the services that ask. */
    private static function confirm_rules(): array {
        $out = [];
        foreach ( self::services() as $svc ) {
            if ( ! empty( $svc['confirm']['on'] ) ) $out[ (int) $svc['id'] ] = $svc['confirm'];
        }
        return $out;
    }

    /** Upcoming confirmed bookings of those services that wait for a question or an answer. */
    private static function confirm_rows( array $rules, int $limit = 60 ): array {
        if ( ! $rules ) return [];
        $in = implode( ',', array_map( 'intval', array_keys( $rules ) ) );
        return self::rows( "SELECT * FROM {bookings} WHERE status = 'confirmed' AND confirm_state IN ('','asked') AND service_id IN ($in) AND start_utc > %s AND {T} ORDER BY start_utc LIMIT %d", self::now(), $limit );
    }

    /** When the next question or deadline is due (unix), or 0. */
    private static function confirm_next(): int {
        $rules = self::confirm_rules();
        $next  = 0;
        foreach ( self::confirm_rows( $rules ) as $b ) {
            $r     = $rules[ (int) $b['service_id'] ];
            $start = self::ts( $b['start_utc'] );
            $at    = $b['confirm_state'] === '' ? $start - $r['before'] * 60 : $start - $r['answer_by'] * 60;
            $next  = $next ? min( $next, $at ) : $at;
        }
        return $next ? max( time(), $next ) : 0;
    }

    /** Sets the confirm state only while it is still $from (two runs never send twice). */
    private static function confirm_set( int $id, string $from, string $to, bool $stamp = false ): bool {
        return (bool) self::run( 'UPDATE {bookings} SET confirm_state = %s' . ( $stamp ? ', confirm_at = %s' : '' ) . ' WHERE id = %d AND confirm_state = %s AND {T}', ...array_merge( [ $to ], $stamp ? [ self::now() ] : [], [ $id, $from ] ) );
    }

    /** Asks when it's time, and handles the bookings nobody answered for. */
    private static function confirm_tick( float $until ): void {
        $rules = self::confirm_rules();
        foreach ( self::confirm_rows( $rules ) as $b ) {
            if ( microtime( true ) > $until ) return;
            $id    = (int) $b['id'];
            $r     = $rules[ (int) $b['service_id'] ];
            $start = self::ts( $b['start_utc'] );
            $ask   = $start - $r['before'] * 60;
            $last  = $start - $r['answer_by'] * 60;
            if ( $b['confirm_state'] === '' ) {
                if ( time() < $ask ) continue;
                // Booked after the moment to ask (booking it was the answer), or no time left to answer.
                if ( self::ts( $b['created'] ) >= $ask || time() >= $last || ( ! is_email( (string) $b['email'] ) && strlen( preg_replace( '/\D/', '', (string) $b['phone'] ) ) < 6 ) ) {
                    self::confirm_set( $id, '', 'none' );
                    continue;
                }
                if ( ! self::confirm_set( $id, '', 'asked', true ) ) continue;
                self::log( $id, 'confirm_asked' );
                self::send( 'booking_confirm_request', self::booking( $id ) );
                continue;
            }
            if ( time() < $last || ! self::confirm_set( $id, 'asked', 'no', true ) ) continue;
            self::log( $id, 'confirm_none', $r['no_answer'] );
            if ( $r['no_answer'] === 'cancel' ) self::cancel( $id, 'noanswer', true, self::l( 'Not confirmed in time', 'לא אושר בזמן' ) );
            $b = self::booking( $id );
            self::send( 'booking_unconfirmed', $b );
            self::port()->booking_event( $b, 'not_confirmed' );
        }
    }

    /**
     * The customer's answer (the booking page, later WhatsApp buttons), or the owner marking it after a
     * call ($by owner). Coming: confirmed. Not coming: cancelled like the customer's own cancel.
     */
    public static function answer( int $id, bool $coming, string $by = 'shopper' ) {
        $b = self::booking( $id );
        if ( ! $b || $b['status'] !== 'confirmed' || self::ts( $b['start_utc'] ) <= time() ) return new WP_Error( 'status', self::l( 'This booking can\'t be answered any more.', 'כבר אי אפשר לענות על התור הזה.' ) );
        if ( $coming ) {
            self::upd( 'bookings', [ 'confirm_state' => 'yes', 'confirm_at' => self::now(), 'updated' => self::now() ], $id );
            self::log( $id, 'confirm_yes', $by );
            self::port()->booking_event( self::booking( $id ), 'customer_confirmed' );
            return true;
        }
        $done = self::cancel( $id, $by, true, self::l( 'Can\'t make it', 'לא יכול/ה להגיע' ) );
        if ( is_wp_error( $done ) ) return $done;
        self::upd( 'bookings', [ 'confirm_state' => 'cancel', 'confirm_at' => self::now() ], $id );
        return true;
    }

    /** What the customer may answer, for the booking page: [ can, until (unix) ]. */
    public static function answer_window( array $b ): array {
        $svc = self::service( (int) $b['service_id'] );
        if ( $b['status'] !== 'confirmed' || ! in_array( $b['confirm_state'], [ 'asked', 'no' ], true ) || ! $svc ) return [ false, 0 ];
        $start = self::ts( $b['start_utc'] );
        // A booking kept after no answer can still be confirmed until it starts.
        $until = $b['confirm_state'] === 'no' ? $start : $start - (int) $svc['confirm']['answer_by'] * 60;
        return [ $until > time(), $until ];
    }

    /* ---------------- reminders (the tick chain) ---------------- */

    public static function tick( float $until ) {
        self::expire_holds();
        if ( ! self::plan_allows() ) return;
        self::cal_retry( $until );
        self::confirm_tick( $until );
        self::more_tick( $until );
        self::care_tick( $until );
        $s    = self::settings()['reminders'];
        $jobs = [];
        if ( $s['day'] ) $jobs[] = [ 1, 24 * 60 ];
        if ( $s['hours2'] ) $jobs[] = [ 2, 120 ];
        foreach ( $jobs as [ $bit, $minutes ] ) {
            $rows = self::rows(
                "SELECT * FROM {bookings} WHERE status = 'confirmed' AND (email <> '' OR phone <> '') AND (reminded & %d) = 0 AND start_utc > %s AND start_utc <= %s AND {T} ORDER BY start_utc LIMIT 30",
                $bit, self::now(), self::sql_time( time() + $minutes * 60 )
            );
            foreach ( $rows as $b ) {
                if ( microtime( true ) > $until ) return;
                // Booked a moment ago for the same day: the confirmation is enough for the day-before one.
                $fresh = self::ts( $b['created'] ) > self::ts( $b['start_utc'] ) - $minutes * 60;
                self::run( 'UPDATE {bookings} SET reminded = reminded | %d WHERE id = %d AND {T}', $bit, (int) $b['id'] );
                if ( ! ( $fresh && $bit === 1 ) ) self::send( 'booking_reminder', $b );
            }
        }
        // Yesterday's bookings are done.
        $done = self::rows( "SELECT * FROM {bookings} WHERE status = 'confirmed' AND end_utc < %s AND {T} LIMIT 100", self::sql_time( time() - 6 * HOUR_IN_SECONDS ) );
        foreach ( $done as $b ) {
            self::upd( 'bookings', [ 'status' => 'done' ], (int) $b['id'] );
            self::port()->booking_event( array_merge( $b, [ 'status' => 'done' ] ), 'done' );
        }
    }

    /** 1.5.3: how many reminders should have gone out more than $grace seconds ago and didn't (the platform warns, QP_Job_Watch). */
    public static function late_reminders( int $grace ): int {
        if ( ! self::plan_allows() ) return 0;
        $s = self::settings()['reminders'];
        $n = 0;
        foreach ( [ [ 'day', 1, DAY_IN_SECONDS ], [ 'hours2', 2, 2 * HOUR_IN_SECONDS ] ] as [ $key, $bit, $before ] ) {
            if ( ! $s[ $key ] ) continue;
            $rows = self::rows(
                "SELECT created, start_utc FROM {bookings} WHERE status = 'confirmed' AND (email <> '' OR phone <> '') AND (reminded & %d) = 0 AND start_utc > %s AND start_utc <= %s AND {T} LIMIT 200",
                $bit, self::now(), self::sql_time( time() + $before - $grace )
            );
            // Booked after its reminder time: late only once a run had time to see it.
            foreach ( $rows as $b ) if ( self::ts( $b['created'] ) <= time() - $grace ) $n++;
        }
        return $n;
    }

    public static function next_due( $due ) {
        $s     = self::settings()['reminders'];
        $cands = [];
        $ask   = self::confirm_next();
        if ( $ask ) $cands[] = $ask;
        foreach ( [ [ 'day', 1, DAY_IN_SECONDS ], [ 'hours2', 2, 2 * HOUR_IN_SECONDS ] ] as [ $key, $bit, $before ] ) {
            if ( ! $s[ $key ] ) continue;
            $first = self::val( "SELECT MIN(start_utc) FROM {bookings} WHERE status = 'confirmed' AND (email <> '' OR phone <> '') AND (reminded & %d) = 0 AND start_utc > %s AND {T}", $bit, self::now() );
            if ( $first ) $cands[] = max( time(), self::ts( $first ) - $before );
        }
        $hold = self::val( "SELECT MIN(hold_until) FROM {bookings} WHERE status IN ('held','pending','requested') AND hold_until IS NOT NULL AND {T}" );
        // Bookings that didn't reach a calendar yet: another try in 5 minutes.
        if ( self::val( "SELECT id FROM {bookings} WHERE cal_state = 'retry' AND cal_tries < 5 AND {T} LIMIT 1" ) ) $cands[] = time() + 5 * MINUTE_IN_SECONDS;
        if ( $hold ) $cands[] = self::ts( $hold );
        $more = self::more_due();
        if ( $more ) $cands[] = $more;
        $care = self::care_due();
        if ( $care ) $cands[] = $care;
        if ( ! $cands ) return $due;
        $unix = min( $cands );
        return $due && $due < $unix ? $due : $unix;
    }

    /* ---------------- the dashboard ---------------- */

    public static function owner_view( ?array $b ): ?array {
        if ( ! $b ) return null;
        $svc    = self::service( (int) $b['service_id'] );
        $person = self::staff_one( (int) $b['staff_id'] );
        $log    = json_decode( (string) $b['log'], true );
        return [
            'id' => (int) $b['id'], 'service_id' => (int) $b['service_id'], 'service' => $svc ? $svc['name'] : '',
            'staff_id' => (int) $b['staff_id'], 'staff' => $person ? $person['name'] : '',
            'start' => gmdate( 'Y-m-d\TH:i:s\Z', self::ts( $b['start_utc'] ) ), 'end' => gmdate( 'Y-m-d\TH:i:s\Z', self::ts( $b['end_utc'] ) ),
            'local' => self::fmt( 'Y-m-d H:i', self::ts( $b['start_utc'] ) ), 'local_end' => self::fmt( 'Y-m-d H:i', self::ts( $b['end_utc'] ) ),
            'status' => (string) $b['status'], 'seats' => (int) $b['seats'], 'name' => (string) $b['name'], 'email' => (string) $b['email'], 'phone' => (string) $b['phone'],
            'answers' => (array) ( json_decode( (string) $b['answers'], true ) ?: [] ), 'place' => (string) $b['place'],
            'price' => (float) $b['price'], 'due_now' => (float) $b['due_now'], 'currency' => (string) $b['currency'], 'order_id' => (int) $b['order_id'],
            'customer_id' => (int) $b['customer_id'], 'source' => (string) $b['source'], 'note' => (string) $b['note'], 'moves' => (int) $b['moves'],
            'video' => (string) $b['video'], 'cal_state' => (string) $b['cal_state'], 'cal_flag' => (string) $b['cal_flag'], 'cal_note' => (string) $b['cal_note'], 'in_calendar' => $b['cal_event'] !== '',
            'hold_until' => $b['hold_until'] ? gmdate( 'c', self::ts( $b['hold_until'] ) ) : '', 'created' => gmdate( 'c', self::ts( $b['created'] ) ),
            // The customer's answer: '' not asked, asked, yes, no (no answer), none (not needed), cancel (can't make it).
            // The customer's own booking page, for the owner's WhatsApp messages ({link}).
            'manage_url' => is_email( (string) $b['email'] ) ? self::manage_url( $b ) : '',
            'confirm' => (string) ( $b['confirm_state'] ?? '' ), 'confirm_at' => ! empty( $b['confirm_at'] ) ? gmdate( 'c', self::ts( $b['confirm_at'] ) ) : '',
            // Phase 6a: add-ons / extra services, the series it belongs to, the package that paid it.
            'parts' => self::parts_of( $b ), 'series' => (string) ( $b['series'] ?? '' ), 'pass_id' => (int) ( $b['pass_id'] ?? 0 ),
            'pass' => (int) ( $b['pass_id'] ?? 0 ) && ( $pr = self::pass_row( (int) $b['pass_id'] ) ) ? self::pass_view( $pr, false ) : null,
            'source_waitlist' => ( $b['source'] ?? '' ) === 'waitlist',
            // Phase 6b: missed bookings of this customer, the service's form and whether it's signed.
            'noshows' => $b['status'] !== 'blocked' ? self::noshow_count( (string) $b['email'], (string) $b['phone'] ) : 0,
            'form' => ( $fs = self::form_state( $b ) ) ? [ 'name' => $fs['form']['name'], 'when' => $fs['when'], 'signed_id' => $fs['signed'] ? (int) $fs['signed']['id'] : 0 ] : null,
            'log' => is_array( $log ) ? array_map( static fn( $e ) => [ 'at' => gmdate( 'c', (int) $e['t'] ), 'type' => (string) $e['type'], 'note' => (string) $e['note'] ], $log ) : [],
        ];
    }

    private static function service_view( array $svc ): array {
        return $svc + [ 'image_url' => $svc['image'] ? self::port()->image_url( $svc['image'], 'medium' ) : '', 'due_now' => self::due_now( $svc ) ];
    }

    /** $only: someone who sees only their own bookings (a staff id, from the platform's People access). */
    public static function dashboard_state( int $only = 0 ): array {
        self::expire_holds();
        $s     = self::settings();
        $now   = self::now();
        $week  = self::sql_time( time() + 7 * DAY_IN_SECONDS );
        $mine  = $only ? sprintf( ' AND staff_id = %d', $only ) : '';
        $count = static fn( string $where, ...$args ) => (int) self::val( 'SELECT COUNT(*) FROM {bookings} WHERE {T} AND ' . $where . $mine, ...$args );
        $staff = array_values( array_map( [ __CLASS__, 'staff_view' ], self::staff_list() ) );
        return [
            'allowed'   => self::plan_allows(),
            'only'      => $only,
            'settings'  => array_diff_key( $s, [ 'feed' => 1 ] ) + [ 'feed_full' => ! empty( self::raw()['feed_full'] ) ],
            'services'  => array_map( [ __CLASS__, 'service_view' ], self::services() ),
            'staff'     => $only ? array_values( array_filter( $staff, static fn( $p ) => $p['id'] === $only ) ) : $staff,
            'staff_limit' => self::staff_limit(),
            // For "Show in the shop as a product": the store's product categories.
            'categories' => $only ? [] : self::port()->categories(),
            'feed_url'  => $only ? '' : self::feed_url(),
            'calendar'  => self::calendar(),
            'flagged'   => $count( "cal_flag <> '' AND status IN ('confirmed','pending') AND start_utc > %s", $now ),
            'requests'  => $count( "status = 'requested' AND start_utc > %s", $now ),
            // Phase 6a: people waiting for a place, packages on sale.
            'waiting'   => $only ? 0 : (int) self::val( "SELECT COUNT(*) FROM {waitlist} WHERE status = 'waiting' AND {T}" ),
            'packages_on' => $only ? 0 : (int) self::val( "SELECT COUNT(*) FROM {packages} WHERE status = 'active' AND {T}" ),
            // Phase 6b: forms a service can ask for, and the booking links.
            'forms'     => $only ? [] : array_map( static fn( $f ) => [ 'id' => $f['id'], 'name' => $f['name'], 'status' => $f['status'] ], self::forms() ),
            'links'     => $only ? null : self::book_links(),
            'tz'        => self::port()->profile( 'tz_name' ),
            'tz_unset'  => (bool) self::port()->profile( 'tz_unset' ),
            'currency'  => self::port()->profile( 'currency' ),
            'country'   => (string) self::port()->profile( 'country' ),
            'address'   => (string) self::port()->profile( 'address' ),
            // 1.4.0: the WhatsApp messages screen (back to the original wording) and {page}.
            'quick_defaults' => $only ? [] : self::default_quick(),
            'page_url'  => self::page_url(),
            'counts'    => [
                'today'    => $count( "status IN ('confirmed','pending') AND start_utc >= %s AND start_utc < %s", self::sql_time( strtotime( 'today', time() ) ), self::sql_time( strtotime( 'tomorrow', time() ) ) ),
                'week'     => $count( "status IN ('confirmed','pending') AND start_utc >= %s AND start_utc < %s", $now, $week ),
                'upcoming' => $count( "status IN ('confirmed','pending') AND start_utc >= %s", $now ),
            ],
        ];
    }

    /** Bookings between two moments (the calendar), or a list; one person's with staff. */
    public static function listing( array $p, int $only = 0 ): array {
        self::expire_holds();
        $from = self::parse_start( $p['from'] ?? '' ) ?: strtotime( 'today' );
        $to   = self::parse_start( $p['to'] ?? '' ) ?: $from + 7 * DAY_IN_SECONDS;
        $to   = min( $to, $from + 100 * DAY_IN_SECONDS );
        $where = 'start_utc >= %s AND start_utc < %s';
        $args  = [ self::sql_time( $from ), self::sql_time( $to ) ];
        $status = (string) ( $p['status'] ?? '' );
        if ( $status === 'all' ) {
            $where .= " AND status NOT IN ('held','expired')";
        } elseif ( $status === 'unconfirmed' ) {
            // Waiting for the customer's answer, or not confirmed.
            $where .= " AND status = 'confirmed' AND confirm_state IN ('asked','no')";
        } elseif ( in_array( $status, [ 'confirmed', 'cancelled', 'done', 'noshow', 'pending', 'requested' ], true ) ) {
            $where .= ' AND status = %s';
            $args[] = $status;
        } else {
            $where .= " AND status IN ('confirmed','pending','requested','done','noshow','blocked','held')";
        }
        $staff = $only ?: absint( $p['staff'] ?? 0 );
        if ( $staff ) {
            $where .= ' AND staff_id = %d';
            $args[] = $staff;
        }
        $search = mb_substr( sanitize_text_field( (string) ( $p['search'] ?? '' ) ), 0, 100 );
        if ( $search !== '' ) {
            $like  = '%' . $GLOBALS['wpdb']->esc_like( $search ) . '%';
            $where .= ' AND (name LIKE %s OR email LIKE %s OR phone LIKE %s)';
            array_push( $args, $like, $like, $like );
        }
        $rows = self::rows( "SELECT * FROM {bookings} WHERE {T} AND $where ORDER BY start_utc ASC LIMIT 1000", ...$args );
        $out  = [ 'items' => array_values( array_map( [ __CLASS__, 'owner_view' ], $rows ) ), 'from' => gmdate( 'c', $from ), 'to' => gmdate( 'c', $to ) ];
        // The week / day view also shows busy times from connected calendars (times and a link only).
        if ( $status === '' && $search === '' && $to - $from <= 32 * DAY_IN_SECONDS ) $out['outside'] = self::outside_busy( $from, $to, $staff, $only );
        return $out;
    }

    /**
     * Busy times from the connected Google / Outlook calendars for the dashboard calendar,
     * cut per day: [ { local, local_end, link, staff } ]. Everyone: the store's calendar and
     * each person's own one; a staff member sees only their own connected calendar.
     */
    private static function outside_busy( int $from, int $to, int $staff, int $only ): array {
        $targets = [];
        if ( $only ) {
            $p = self::staff_one( $only );
            if ( $p && $p['calendar'] === 'own' && self::cal_target( $only ) !== null ) $targets[ $only ] = $only;
        } elseif ( $staff ) {
            $t = self::cal_target( $staff );
            if ( $t !== null ) $targets[ $t ] = $staff;
        } else {
            if ( self::cal_target( 0 ) !== null ) $targets[0] = 0;
            foreach ( self::staff_list() as $p ) {
                if ( $p['calendar'] === 'own' && self::cal_target( (int) $p['id'] ) !== null ) $targets[ (int) $p['id'] ] = (int) $p['id'];
            }
        }
        $tz  = self::tz();
        $out = [];
        foreach ( $targets as $link => $who ) {
            foreach ( self::busy( $from, $to, false, (int) $link ) as $iv ) {
                $s = max( (int) $iv[0], $from );
                $e = min( (int) $iv[1], $to );
                // One piece per day, so a long or all-day event shows on each day it covers.
                while ( $s < $e && count( $out ) < 600 ) {
                    $next = ( new DateTimeImmutable( '@' . $s ) )->setTimezone( $tz )->setTime( 0, 0 )->modify( '+1 day' )->getTimestamp();
                    $end  = min( $e, $next );
                    $out[] = [ 'local' => self::fmt( 'Y-m-d H:i', $s ), 'local_end' => self::fmt( 'Y-m-d H:i', $end ), 'link' => (string) ( $iv[2] ?? '' ), 'staff' => $who, 'cal_staff' => (int) $link, 'event' => is_array( $iv[3] ?? null ) ? $iv[3] : null ];
                    $s = $end;
                }
            }
        }
        return $out;
    }

    public static function owner_update( array $p, int $only = 0 ) {
        $id = absint( $p['id'] ?? 0 );
        $b  = self::booking( $id );
        if ( ! $b || ( $only && (int) $b['staff_id'] !== $only ) ) return new WP_Error( 'missing', 'That booking doesn\'t exist any more.' );
        $tell = ! empty( $p['tell'] );
        switch ( (string) ( $p['action'] ?? '' ) ) {
            case 'approve':
                if ( $b['status'] !== 'requested' ) return new WP_Error( 'status', 'This booking isn\'t waiting for you.' );
                $r = self::confirm( $id, 0, true ) ? true : new WP_Error( 'taken', 'That time isn\'t free any more.' );
                break;
            case 'decline':
                $r = self::decline( $id, mb_substr( sanitize_text_field( (string) ( $p['why'] ?? '' ) ), 0, 200 ) );
                break;
            case 'cancel':
                if ( $b['status'] === 'blocked' ) {
                    self::release_units( $b );
                    // Out of the calendar too, then gone.
                    self::upd( 'bookings', [ 'status' => 'cancelled' ], $id );
                    self::cal_sync( $id );
                    self::del( 'bookings', $id );
                    return [ 'deleted' => true ];
                }
                $r = self::cancel( $id, 'owner', $tell, mb_substr( sanitize_text_field( (string) ( $p['why'] ?? '' ) ), 0, 200 ) );
                break;
            case 'cancel_rest':
                if ( ! in_array( $b['status'], [ 'confirmed', 'pending', 'requested' ], true ) ) return new WP_Error( 'status', 'This booking can\'t be cancelled.' );
                $r = self::cancel_rest( $b, $tell, mb_substr( sanitize_text_field( (string) ( $p['why'] ?? '' ) ), 0, 200 ) );
                break;
            case 'move':
                $to = $only ? -1 : ( array_key_exists( 'staff_id', $p ) ? absint( $p['staff_id'] ) : -1 );
                $r  = self::move( $id, self::parse_start( $p['start'] ?? '' ), 'owner', $tell, $to );
                break;
            case 'noshow':
            case 'done':
            case 'confirmed':
                if ( ! in_array( $b['status'], [ 'confirmed', 'done', 'noshow' ], true ) ) return new WP_Error( 'status', 'This booking can\'t be marked like that.' );
                self::upd( 'bookings', [ 'status' => $p['action'], 'updated' => self::now() ], $id );
                self::log( $id, $p['action'] );
                self::port()->booking_event( self::booking( $id ), $p['action'] );
                $r = true;
                break;
            case 'note':
                self::upd( 'bookings', [ 'note' => mb_substr( sanitize_textarea_field( (string) ( $p['note'] ?? '' ) ), 0, 2000 ), 'updated' => self::now() ], $id );
                $r = true;
                break;
            case 'unflag':
                // The owner looked at what changed in their calendar.
                self::upd( 'bookings', [ 'cal_flag' => '', 'cal_note' => '' ], $id );
                $r = true;
                break;
            case 'cal_again':
                self::upd( 'bookings', [ 'cal_tries' => 0 ], $id );
                self::cal_sync( $id );
                $r = true;
                break;
            case 'customer_yes':
                $r = self::answer( $id, true, 'owner' );
                break;
            case 'resend':
                if ( $b['email'] === '' ) return new WP_Error( 'email', 'This booking has no email address.' );
                self::send( 'booking_confirmed', $b );
                $r = true;
                break;
            default:
                return new WP_Error( 'action', 'Unknown action.' );
        }
        return is_wp_error( $r ) ? $r : self::owner_view( self::booking( $id ) );
    }

    public static function feed_full( bool $on ): array {
        $s = self::raw();
        $s = is_array( $s ) ? $s : [];
        $s['feed_full'] = $on;
        self::port()->set( 'settings', $s );
        return self::dashboard_state();
    }

    /**
     * Growth ops from the dashboard (Qwoo_Platform_Growth). $p['_staff'] is set by the
     * platform only (never the browser's) for someone the owner invited with "only their
     * own bookings": they see and change their own bookings and hours, nothing else.
     */
    public static function dashboard( string $op, array $p ) {
        $only = absint( $p['_staff'] ?? 0 );
        if ( $only ) {
            if ( ! self::staff_one( $only ) ) return new WP_Error( 'access', 'Your place on the team was removed. Ask the store owner.' );
            if ( ! in_array( $op, [ 'appt_state', 'appt_list', 'appt_get', 'appt_times', 'appt_create', 'appt_update', 'appt_staff_save', 'appt_insights', 'appt_series', 'appt_repeat_check', 'appt_signed', 'appt_signed_get', 'appt_person' ], true ) ) {
                return new WP_Error( 'access', 'Only the store owner can change this.' );
            }
            $p['staff']    = $only;
            $p['staff_id'] = $only;
        }
        switch ( $op ) {
            case 'appt_state':
                return self::dashboard_state( $only );
            case 'appt_settings_save':
                return self::save_settings( $p );
            case 'appt_feed_full':
                return self::feed_full( ! empty( $p['on'] ) );
            case 'appt_service_save':
                return self::save_service( $p );
            case 'appt_service_delete':
                return self::delete_service( absint( $p['id'] ?? 0 ) );
            case 'appt_services_sort':
                return self::sort_services( (array) ( $p['ids'] ?? [] ) );
            case 'appt_staff_save':
                $saved = self::save_staff( $p, $only );
                return is_wp_error( $saved ) ? $saved : [ 'person' => $saved, 'state' => self::dashboard_state( $only ) ];
            case 'appt_staff_delete':
                $done = self::delete_staff( absint( $p['id'] ?? 0 ) );
                return is_wp_error( $done ) ? $done : self::dashboard_state();
            case 'appt_list':
                return self::listing( $p, $only );
            case 'appt_get':
                $row = self::booking( absint( $p['id'] ?? 0 ) );
                if ( $row && $only && (int) $row['staff_id'] !== $only ) $row = null;
                $b = self::owner_view( $row );
                return $b ?: new WP_Error( 'missing', 'That booking doesn\'t exist any more.' );
            case 'appt_times':
                $svc = self::service( absint( $p['service_id'] ?? 0 ) );
                if ( ! $svc ) return new WP_Error( 'service', 'Choose a service.' );
                $exclude = absint( $p['exclude'] ?? 0 );
                return [ 'days' => self::free_times( $svc, (string) ( $p['from'] ?? '' ), (string) ( $p['to'] ?? '' ), [ 'owner' => true, 'exclude' => $exclude, 'staff' => absint( $p['staff'] ?? 0 ) ] ) ];
            case 'appt_create':
                if ( ! self::plan_allows() ) return new WP_Error( 'plan', 'Appointments aren\'t part of this plan.' );
                return self::owner_create( $p );
            case 'appt_update':
                return self::owner_update( $p, $only );
            case 'appt_insights':
                return self::insights( (int) ( $p['days'] ?? 30 ), $only );
            case 'appt_cal_link':
                return self::cal_link( $p );
            case 'appt_cal_changed':
                return self::cal_changed( $p );
            case 'appt_reply':
                return self::phone_reply( $p );
            /* Phase 6a */
            case 'appt_series':
                return self::series( (string) ( $p['series'] ?? '' ), $only );
            case 'appt_repeat_check':
                return self::repeat_check( $p );
            case 'appt_waitlist':
                return self::waitlist_list( $p );
            case 'appt_waitlist_update':
                return self::waitlist_update( $p );
            case 'appt_packages':
                return self::packages_state( $p );
            case 'appt_package_save':
                $saved = self::save_package( $p );
                return is_wp_error( $saved ) ? $saved : self::packages_state( [] );
            case 'appt_package_delete':
                $done = self::delete_package( absint( $p['id'] ?? 0 ) );
                return is_wp_error( $done ) ? $done : self::packages_state( [] );
            case 'appt_pass_sell':
                return self::pass_sell( $p );
            case 'appt_pass_update':
                return self::pass_update( $p );
        }
        // Phase 6b: forms, people, links.
        $care = self::care_dashboard( $op, $p );
        if ( $care !== null ) return $care;
        return new WP_Error( 'op', 'Unknown action.' );
    }

    /**
     * Appointments → Insights: the last $days days (bookings that started in them): how many,
     * cancelled, no-shows, takings (price of what took place or is confirmed), per service, per
     * person, per weekday and hour, and how many customers came back.
     */
    public static function insights( int $days, int $only = 0 ): array {
        $days = in_array( $days, [ 7, 30, 90, 365 ], true ) ? $days : 30;
        $from = self::sql_time( time() - $days * DAY_IN_SECONDS );
        $to   = self::now();
        $mine = $only ? sprintf( ' AND staff_id = %d', $only ) : '';
        $rows = self::rows( "SELECT id, service_id, staff_id, status, start_utc, price, email, seats FROM {bookings} WHERE start_utc >= %s AND start_utc < %s AND status IN ('confirmed','done','noshow','cancelled') AND {T}" . $mine . ' LIMIT 20000', $from, $to );
        $out  = [ 'days' => $days, 'total' => 0, 'done' => 0, 'cancelled' => 0, 'noshow' => 0, 'takings' => 0.0, 'currency' => self::port()->profile( 'currency' ), 'services' => [], 'staff' => [], 'weekdays' => array_fill( 0, 7, 0 ), 'hours' => array_fill( 0, 24, 0 ), 'customers' => 0, 'returning' => 0 ];
        $people = [];
        foreach ( $rows as $r ) {
            $out['total']++;
            $st = (string) $r['status'];
            if ( $st === 'cancelled' ) { $out['cancelled']++; continue; }
            if ( $st === 'noshow' ) { $out['noshow']++; continue; }
            $out['done']++;
            $out['takings'] += (float) $r['price'];
            $sid = (int) $r['service_id'];
            $out['services'][ $sid ] = ( $out['services'][ $sid ] ?? 0 ) + 1;
            if ( (int) $r['staff_id'] ) $out['staff'][ (int) $r['staff_id'] ] = ( $out['staff'][ (int) $r['staff_id'] ] ?? 0 ) + 1;
            $ts = self::ts( $r['start_utc'] );
            $out['weekdays'][ (int) self::fmt( 'w', $ts ) ]++;
            $out['hours'][ (int) self::fmt( 'G', $ts ) ]++;
            if ( $r['email'] !== '' ) $people[ strtolower( $r['email'] ) ] = ( $people[ strtolower( $r['email'] ) ] ?? 0 ) + 1;
        }
        $out['customers'] = count( $people );
        $out['returning'] = count( array_filter( $people, static fn( $n ) => $n > 1 ) );
        $names = [];
        foreach ( self::services() as $s ) $names[ $s['id'] ] = $s['name'];
        $out['services'] = array_values( array_map( static fn( $id, $n ) => [ 'id' => $id, 'name' => $names[ $id ] ?? '—', 'count' => $n ], array_keys( $out['services'] ), $out['services'] ) );
        usort( $out['services'], static fn( $a, $b ) => $b['count'] <=> $a['count'] );
        $out['staff'] = array_values( array_map( static fn( $id, $n ) => [ 'id' => $id, 'name' => self::staff_one( $id )['name'] ?? '—', 'count' => $n ], array_keys( $out['staff'] ), $out['staff'] ) );
        usort( $out['staff'], static fn( $a, $b ) => $b['count'] <=> $a['count'] );
        $out['takings'] = round( $out['takings'], 2 );
        return $out;
    }

    /** A booking as webhooks and automation webhooks send it. */
    public static function webhook_data( array $b, string $status ): array {
        $svc    = self::service( (int) $b['service_id'] );
        $person = self::staff_one( (int) $b['staff_id'] );
        return [
            'id' => (int) $b['id'], 'status' => $status, 'service' => $svc ? $svc['name'] : '', 'service_id' => (int) $b['service_id'],
            'staff' => $person ? $person['name'] : '', 'staff_id' => (int) $b['staff_id'],
            'start' => gmdate( 'c', self::ts( $b['start_utc'] ) ), 'end' => gmdate( 'c', self::ts( $b['end_utc'] ) ), 'local_start' => self::fmt( 'Y-m-d H:i', self::ts( $b['start_utc'] ) ),
            'seats' => (int) $b['seats'], 'name' => (string) $b['name'], 'email' => (string) $b['email'], 'phone' => (string) $b['phone'],
            'answers' => (array) ( json_decode( (string) $b['answers'], true ) ?: [] ), 'place' => (string) $b['place'],
            'price' => (float) $b['price'], 'paid_now' => (float) $b['due_now'], 'currency' => (string) $b['currency'], 'order_id' => (int) $b['order_id'],
            'extras' => array_map( static fn( $x ) => [ 'type' => (string) $x['type'], 'name' => (string) $x['name'], 'minutes' => (int) $x['minutes'], 'price' => (float) $x['price'] ], self::parts_of( $b ) ),
            'series' => (string) ( $b['series'] ?? '' ), 'package_id' => (int) ( $b['pass_id'] ?? 0 ),
        ];
    }

    /* ---------------- privacy ---------------- */

    /** A deleted customer account: their bookings keep their times, without who they were. */
    public static function forget_customer( int $customer_id, string $email = '' ) {
        if ( $email !== '' ) {
            self::care_erase( $email );
            self::run( "UPDATE {waitlist} SET name = '', email = '', phone = '', status = 'removed' WHERE email = %s AND {T}", strtolower( $email ) );
            return self::run( "UPDATE {bookings} SET name = '', email = '', phone = '', answers = NULL, customer_id = 0 WHERE {T} AND (customer_id = %d OR email = %s)", $customer_id, $email );
        }
        return self::run( "UPDATE {bookings} SET name = '', email = '', phone = '', answers = NULL, customer_id = 0 WHERE {T} AND customer_id = %d", $customer_id );
    }

    /** The same for an email address (a privacy request); how many rows changed. */
    public static function erase_by_email( string $email ) {
        self::care_erase( $email );
        self::run( "UPDATE {waitlist} SET name = '', email = '', phone = '', status = 'removed' WHERE email = %s AND {T}", strtolower( $email ) );
        self::run( "UPDATE {passes} SET name = '', email = '', phone = '' WHERE email = %s AND {T}", strtolower( $email ) );
        return self::run( "UPDATE {bookings} SET name = '', email = '', phone = '', answers = NULL, customer_id = 0 WHERE email = %s AND {T}", $email );
    }
}

