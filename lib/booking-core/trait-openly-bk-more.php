<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Openly booking core, phase 6a (2026-12-02): what competitors have that we lacked. Part of Openly_Bk
 * (used inside the class, so it shares its tenant-safe SQL helpers); every SQL string carries {T}.
 *
 *   Waitlist   a full time (or a whole day) → the customer joins; when a place frees up the next in
 *              line is told (email + SMS by the owner's channel) and, for an exact time, the time is
 *              held for them for a while (one at a time), or everyone is told and the first to book
 *              gets it. Table {waitlist}.
 *   Series     the owner books "every week / 2 weeks / month, N times or until a date"; conflicts are
 *              listed first; one booking row per time with the same `series`.
 *   Packages   punch cards: N sessions of chosen services, a price, an expiry. Sold by the owner or
 *              online (the host's payment flow), used with a code at booking (no payment then). Tables
 *              {packages} (what's sold) and {passes} (what a customer holds); bookings.pass_id.
 *   Visits     add-ons on a service (+ minutes, + price) and other services "that can be added to a
 *              visit", back to back with the same person: one booking, its `parts` (JSON), its total
 *              time and price.
 */
trait Openly_Bk_More {

    /** Set while the engine holds the lock: waitlist offers wait for the tick then (they take the lock). */
    private static $locked = false;

    /** One extra row for the next email card (a series, the rest of a cancelled series). */
    private static $card_extra = [];

    /* ================= visits: add-ons and services added to a visit ================= */

    /** Up to 10 add-ons { id, name, minutes, price }. */
    public static function clean_addons( $list ): array {
        $out = [];
        foreach ( array_slice( is_array( $list ) ? $list : [], 0, 10 ) as $a ) {
            if ( ! is_array( $a ) ) continue;
            $name = mb_substr( sanitize_text_field( (string) ( $a['name'] ?? '' ) ), 0, 80 );
            if ( $name === '' ) continue;
            $id = (string) ( $a['id'] ?? '' );
            $out[] = [
                'id'      => preg_match( '/^x[a-z0-9]{3,12}$/', $id ) ? $id : 'x' . substr( md5( $name . count( $out ) . microtime() ), 0, 8 ),
                'name'    => $name,
                'minutes' => min( 240, max( 0, intdiv( (int) ( $a['minutes'] ?? 0 ), 5 ) * 5 ) ),
                'price'   => max( 0, round( (float) ( $a['price'] ?? 0 ), 4 ) ),
            ];
        }
        return $out;
    }

    /**
     * The visit a customer (or the owner) put together: the main service with add-ons and other services back
     * to back. $want: [ 'x…' add-on ids, 's<id>' services ] (or a comma list). → [ service as booked (longer,
     * dearer), parts ] or a WP_Error. No parts: the service as it is.
     */
    public static function visit( array $svc, $want ) {
        if ( is_string( $want ) ) $want = $want === '' ? [] : explode( ',', $want );
        $want = array_slice( array_values( array_unique( array_filter( array_map( 'strval', (array) $want ) ) ) ), 0, 6 );
        if ( ! $want ) return [ $svc, [] ];
        if ( (int) $svc['capacity'] > 1 ) return new WP_Error( 'parts', self::l( 'Add-ons can\'t be added to a group time.', 'אי אפשר להוסיף תוספות לזמן קבוצתי.' ), [ 'status' => 400 ] );
        $parts = [];
        $staff = $svc['staff'];
        foreach ( $want as $w ) {
            if ( $w[0] === 'x' ) {
                $hit = null;
                foreach ( (array) ( $svc['addons'] ?? [] ) as $a ) if ( $a['id'] === $w ) $hit = $a;
                if ( ! $hit ) return new WP_Error( 'parts', self::l( 'One of the add-ons isn\'t offered any more. Please choose again.', 'אחת התוספות כבר לא מוצעת. אפשר לבחור שוב.' ), [ 'status' => 400 ] );
                $parts[] = [ 'type' => 'addon', 'id' => $hit['id'], 'name' => $hit['name'], 'minutes' => (int) $hit['minutes'], 'price' => (float) $hit['price'] ];
                continue;
            }
            $other = preg_match( '/^s(\d+)$/', $w, $m ) ? self::service( (int) $m[1] ) : null;
            if ( ! $other || $other['id'] === $svc['id'] || $other['status'] !== 'active' || empty( $other['together'] ) || (int) $other['capacity'] > 1 ) {
                return new WP_Error( 'parts', self::l( 'That service can\'t be added to this visit.', 'אי אפשר להוסיף את השירות הזה לביקור.' ), [ 'status' => 400 ] );
            }
            // Back to back with the same person: someone who gives every service in the visit.
            if ( $staff || $other['staff'] ) {
                $staff = $staff && $other['staff'] ? array_values( array_intersect( $staff, $other['staff'] ) ) : [];
                if ( ! $staff ) return new WP_Error( 'parts', self::l( 'Nobody on the team gives all of these together. Please book them one by one.', 'אף אחד בצוות לא נותן את כל אלה יחד. אפשר לקבוע אותם בנפרד.' ), [ 'status' => 400 ] );
            }
            $parts[] = [ 'type' => 'service', 'id' => (int) $other['id'], 'name' => $other['name'], 'minutes' => (int) $other['duration'], 'price' => (float) $other['price'] ];
        }
        return [ self::with_parts( $svc, $parts, $staff ), $parts ];
    }

    /** The service with the parts' time and price added (staff narrowed to who gives them all). */
    private static function with_parts( array $svc, array $parts, ?array $staff = null ): array {
        if ( ! $parts ) return $svc;
        $min = 0;
        $add = 0.0;
        foreach ( $parts as $p ) {
            $min += (int) ( $p['minutes'] ?? 0 );
            $add += (float) ( $p['price'] ?? 0 );
        }
        $svc['duration'] = min( 1440, (int) $svc['duration'] + $min );
        $svc['price']    = round( (float) $svc['price'] + $add, 4 );
        if ( $staff !== null ) $svc['staff'] = $staff;
        $svc['parts']    = $parts;
        return $svc;
    }

    /** A booking's parts as saved (what it was booked with, at that time's minutes and prices). */
    public static function parts_of( array $b ): array {
        $p = json_decode( (string) ( $b['parts'] ?? '' ), true );
        return is_array( $p ) ? array_values( array_filter( $p, 'is_array' ) ) : [];
    }

    /** The service a booking takes time for: its service plus its parts (moving, retaking a paid time). */
    private static function svc_of( array $b ): ?array {
        $svc = self::service( (int) $b['service_id'] );
        if ( ! $svc ) return null;
        $parts = self::parts_of( $b );
        return $parts ? self::with_parts( $svc, $parts ) : $svc;
    }

    /** "Haircut + Beard + Wash". */
    private static function parts_text( array $b ): string {
        return implode( ' + ', array_map( static fn( $p ) => (string) ( $p['name'] ?? '' ), self::parts_of( $b ) ) );
    }

    /** Add-ons and services that can join a visit, for the booking page. */
    public static function public_addons( array $svc ): array {
        return array_map( static fn( $a ) => [ 'id' => $a['id'], 'name' => $a['name'], 'minutes' => (int) $a['minutes'], 'price' => (float) $a['price'] ], (array) ( $svc['addons'] ?? [] ) );
    }

    /* ================= series (recurring bookings the owner adds) ================= */

    /** { every: week | 2weeks | 3weeks | 4weeks | month, count 2..52, until Y-m-d } cleaned, or null. */
    private static function clean_repeat( $r ): ?array {
        if ( ! is_array( $r ) ) return null;
        $every = in_array( $r['every'] ?? '', [ 'week', '2weeks', '3weeks', '4weeks', 'month' ], true ) ? $r['every'] : '';
        if ( $every === '' ) return null;
        $until = self::clean_date( $r['until'] ?? '' );
        $count = (int) ( $r['count'] ?? 0 );
        if ( $until === '' && $count < 2 ) $count = 4;
        return [ 'every' => $every, 'count' => $until !== '' ? 52 : min( 52, max( 2, $count ) ), 'until' => $until ];
    }

    /** The series' start times (unix), the first one included: same wall-clock time in the business's zone. */
    private static function repeat_starts( int $first, array $r ): array {
        $tz    = self::tz();
        $at    = ( new DateTimeImmutable( '@' . $first ) )->setTimezone( $tz );
        $limit = $at->modify( '+400 days' );
        $until = $r['until'] !== '' ? new DateTimeImmutable( $r['until'] . ' 23:59', $tz ) : null;
        $out   = [];
        for ( $n = 0; $n < $r['count']; $n++ ) {
            if ( $r['every'] === 'month' ) {
                // The same day of the month; the 31st becomes the month's last day.
                $y = (int) $at->format( 'Y' );
                $m = (int) $at->format( 'n' ) + $n;
                $y += intdiv( $m - 1, 12 );
                $m  = ( $m - 1 ) % 12 + 1;
                $d  = min( (int) $at->format( 'j' ), (int) ( new DateTimeImmutable( sprintf( '%04d-%02d-01', $y, $m ) ) )->format( 't' ) );
                $t  = new DateTimeImmutable( sprintf( '%04d-%02d-%02d %s', $y, $m, $d, $at->format( 'H:i' ) ), $tz );
            } else {
                $weeks = [ 'week' => 1, '2weeks' => 2, '3weeks' => 3, '4weeks' => 4 ][ $r['every'] ];
                $t     = new DateTimeImmutable( $at->modify( '+' . ( $n * 7 * $weeks ) . ' days' )->format( 'Y-m-d' ) . ' ' . $at->format( 'H:i' ), $tz );
            }
            if ( $t > $limit || ( $until && $t > $until ) ) break;
            $out[] = $t->getTimestamp();
        }
        return $out;
    }

    /** Before saving a series: each time, and whether it's free (the owner's rules: no notice / how far ahead). */
    public static function repeat_check( array $in ) {
        $svc = self::service( absint( $in['service_id'] ?? 0 ) );
        if ( ! $svc ) return new WP_Error( 'service', 'Choose a service.' );
        $v = self::visit( $svc, $in['parts'] ?? [] );
        if ( is_wp_error( $v ) ) return $v;
        $svc   = $v[0];
        $start = self::parse_start( $in['start'] ?? '' );
        $r     = self::clean_repeat( $in['repeat'] ?? null );
        if ( ! $start || ! $r ) return new WP_Error( 'repeat', 'Choose the first time and how often it repeats.' );
        $staff = absint( $in['staff_id'] ?? 0 );
        $seats = max( 1, min( (int) $svc['capacity'], (int) ( $in['seats'] ?? 1 ) ) );
        self::expire_holds();
        $items = [];
        foreach ( self::repeat_starts( $start, $r ) as $ts ) {
            $free    = (bool) self::free_staff( $svc, $ts, [ 'owner' => true, 'seats' => $seats, 'staff' => $staff ] );
            $items[] = [ 'start' => gmdate( 'Y-m-d\TH:i:s\Z', $ts ), 'local' => self::fmt( 'Y-m-d H:i', $ts ), 'free' => $free ];
        }
        return [ 'items' => $items, 'free' => count( array_filter( $items, static fn( $i ) => $i['free'] ) ), 'total' => count( $items ) ];
    }

    /** The owner books a series: every free time of it (the taken ones are skipped and listed). */
    private static function owner_create_series( array $in, array $r ) {
        $start = self::parse_start( $in['start'] ?? '' );
        if ( ! $start ) return new WP_Error( 'start', 'Choose a day and time.' );
        $sid     = 's' . strtolower( wp_generate_password( 10, false, false ) );
        $made    = [];
        $skipped = [];
        foreach ( self::repeat_starts( $start, $r ) as $ts ) {
            $one = self::owner_create( array_merge( $in, [ 'start' => gmdate( 'Y-m-d\TH:i:s\Z', $ts ), 'repeat' => null, 'tell' => false, '_series' => $sid ] ) );
            if ( is_wp_error( $one ) ) {
                if ( in_array( $one->get_error_code(), [ 'taken', 'busy' ], true ) ) { $skipped[] = self::fmt( 'Y-m-d H:i', $ts ); continue; }
                if ( ! $made ) return $one;
                $skipped[] = self::fmt( 'Y-m-d H:i', $ts );
                continue;
            }
            $made[] = $one;
        }
        if ( ! $made ) return new WP_Error( 'taken', 'None of these times are free. Choose another time.' );
        $first = self::booking( (int) $made[0]['id'] );
        if ( ! empty( $in['tell'] ) && $first && self::reachable( $first ) ) self::send( 'booking_confirmed', $first );
        return self::owner_view( $first ) + [ 'made' => count( $made ), 'skipped' => $skipped ];
    }

    /** A series' bookings, oldest first (the owner's series view). */
    public static function series( string $sid, int $only = 0 ): array {
        if ( ! preg_match( '/^s[a-z0-9]{10}$/', $sid ) ) return [ 'items' => [] ];
        $rows = self::rows( "SELECT * FROM {bookings} WHERE series = %s AND status NOT IN ('held','expired') AND {T}" . ( $only ? sprintf( ' AND staff_id = %d', $only ) : '' ) . ' ORDER BY start_utc ASC LIMIT 60', $sid );
        return [ 'items' => array_values( array_map( [ __CLASS__, 'owner_view' ], $rows ) ) ];
    }

    /** This booking and the later ones of its series are cancelled (one email names how many). */
    private static function cancel_rest( array $b, bool $tell, string $why ) {
        if ( (string) ( $b['series'] ?? '' ) === '' ) return self::cancel( (int) $b['id'], 'owner', $tell, $why );
        $rows = self::rows( "SELECT id FROM {bookings} WHERE series = %s AND start_utc >= %s AND status IN ('confirmed','pending','requested') AND {T} ORDER BY start_utc ASC LIMIT 60", (string) $b['series'], (string) $b['start_utc'] );
        foreach ( $rows as $r ) self::cancel( (int) $r['id'], 'owner', false, $why );
        if ( $tell && self::reachable( $b ) && $rows ) {
            $first = self::booking( (int) $rows[0]['id'] );
            if ( count( $rows ) > 1 ) self::$card_extra = [ 'kind' => 'series', 'k' => self::l( 'Also cancelled', 'בוטלו גם' ), 'v' => sprintf( self::l( 'The next %d times in this series', '%d הפעמים הבאות בסדרה' ), count( $rows ) - 1 ) ];
            self::send( 'booking_cancelled', $first, [ 'by' => 'owner' ] );
            self::$card_extra = [];
        }
        return true;
    }

    /** The "Repeats" line of a series' first confirmation. */
    private static function series_row( array $b ): ?array {
        if ( (string) ( $b['series'] ?? '' ) === '' || $b['status'] === 'cancelled' ) return null;
        $rows = self::col( "SELECT start_utc FROM {bookings} WHERE series = %s AND status IN ('confirmed','pending') AND start_utc >= %s AND {T} ORDER BY start_utc ASC LIMIT 60", (string) $b['series'], (string) $b['start_utc'] );
        if ( count( $rows ) < 2 ) return null;
        $last = self::ts( (string) end( $rows ) );
        return [ 'kind' => 'series', 'k' => self::l( 'Repeats', 'חוזר' ), 'v' => sprintf( self::l( '%d times, until %s', '%d פעמים, עד %s' ), count( $rows ), self::fmt( self::l( 'j F Y', 'j בF Y' ), $last ) ) ];
    }

    /* ================= waitlist ================= */

    /** Settings → Waitlist: on, one at a time (held for them) or everyone at once, how long they have, where people book. */
    private static function clean_waitlist( $w ): array {
        $w = is_array( $w ) ? $w : [];
        $path = '/' . ltrim( (string) preg_replace( '#[^A-Za-z0-9/_\-.%]#', '', (string) ( $w['path'] ?? '/' ) ), '/' );
        return [
            'on'      => ! array_key_exists( 'on', $w ) || ! empty( $w['on'] ),
            'mode'    => ( $w['mode'] ?? '' ) === 'all' ? 'all' : 'one',
            'minutes' => in_array( (int) ( $w['minutes'] ?? 60 ), [ 15, 30, 60, 120, 240 ], true ) ? (int) ( $w['minutes'] ?? 60 ) : 60,
            'path'    => mb_substr( $path, 0, 120 ),
        ];
    }

    private static function wl_link( array $e, string $claim = '' ): string {
        $base = self::front() . self::settings()['waitlist']['path'];
        if ( $claim !== '' ) return $base . ( strpos( $base, '?' ) === false ? '?' : '&' ) . 'claim=' . $claim;
        return $base . ( strpos( $base, '?' ) === false ? '?' : '&' ) . http_build_query( [ 'service' => (int) $e['service_id'], 'date' => (string) $e['day'] ] );
    }

    /** The customer joins the waitlist for a full time (start) or a whole day. → { ok, id, position } or a WP_Error. */
    public static function waitlist_join( array $svc, array $in ) {
        $w = self::settings()['waitlist'];
        if ( ! $w['on'] ) return new WP_Error( 'waitlist', self::l( 'The waitlist isn\'t open.', 'רשימת ההמתנה לא פתוחה.' ), [ 'status' => 403 ] );
        $v = self::visit( $svc, $in['parts'] ?? [] );
        if ( is_wp_error( $v ) ) return $v;
        [ $vsvc, $parts ] = $v;
        $name  = mb_substr( sanitize_text_field( (string) ( $in['name'] ?? '' ) ), 0, 190 );
        $email = sanitize_email( (string) ( $in['email'] ?? '' ) );
        $phone = mb_substr( preg_replace( '/[^0-9+\-\s()]/', '', (string) ( $in['phone'] ?? '' ) ), 0, 40 );
        if ( $name === '' ) return new WP_Error( 'name', self::l( 'Please write your name.', 'צריך לכתוב שם.' ), [ 'status' => 400 ] );
        if ( ! is_email( $email ) ) return new WP_Error( 'email', self::l( 'Please write a valid email address.', 'צריך לכתוב כתובת מייל תקינה.' ), [ 'status' => 400 ] );
        $day   = self::clean_date( $in['date'] ?? '' );
        $start = self::parse_start( $in['start'] ?? '' );
        if ( $start ) $day = self::fmt( 'Y-m-d', $start );
        $today = self::fmt( 'Y-m-d', time() );
        $last  = self::fmt( 'Y-m-d', time() + (int) self::rule( $svc, 'ahead' ) * DAY_IN_SECONDS );
        if ( $day === '' || $day < $today || $day > $last || ( $start && $start <= time() ) ) return new WP_Error( 'date', self::l( 'Choose a day you can book.', 'צריך לבחור יום שאפשר לקבוע בו.' ), [ 'status' => 400 ] );
        $staff = absint( $in['staff'] ?? 0 );
        if ( $staff && ! in_array( $staff, self::service_staff( $vsvc ), true ) ) $staff = 0;
        $seats = max( 1, min( (int) $svc['max_seats'], (int) ( $in['seats'] ?? 1 ) ) );
        // Free right now: no need to wait.
        $free = $start ? (bool) self::free_staff( $vsvc, $start, [ 'seats' => $seats, 'staff' => $staff ] ) : ! empty( array_filter( self::free_times( $vsvc, $day, $day, [ 'seats' => $seats, 'staff' => $staff ] )[ $day ] ?? [] ) );
        if ( $free ) return new WP_Error( 'free', self::l( 'There\'s a free time here right now: you can book it.', 'יש כאן זמן פנוי עכשיו: אפשר לקבוע אותו.' ), [ 'status' => 409 ] );
        if ( self::port()->limit( 'waitlist', 10, HOUR_IN_SECONDS ) ) return new WP_Error( 'slow', self::l( 'Too many tries. Please wait a bit.', 'יותר מדי ניסיונות. אפשר לנסות שוב בעוד קצת.' ), [ 'status' => 429 ] );
        $same = self::one( "SELECT id FROM {waitlist} WHERE service_id = %d AND email = %s AND day = %s AND status IN ('waiting','offered') AND " . ( $start ? 'start_utc = %s' : 'start_utc IS NULL AND %s = %s' ) . ' AND {T}', (int) $svc['id'], strtolower( $email ), $day, ...( $start ? [ self::sql_time( $start ) ] : [ '1', '1' ] ) );
        if ( $same ) {
            $id = (int) $same['id'];
        } else {
            if ( (int) self::val( "SELECT COUNT(*) FROM {waitlist} WHERE email = %s AND status = 'waiting' AND {T}", strtolower( $email ) ) >= 10 ) {
                return new WP_Error( 'many', self::l( 'You\'re already waiting for 10 times. Remove one first.', 'כבר יש לך 10 המתנות. צריך להסיר אחת קודם.' ), [ 'status' => 400 ] );
            }
            $now = self::now();
            $id  = self::port()->insert( 'waitlist', [
                'service_id' => (int) $svc['id'], 'staff_id' => $staff, 'day' => $day, 'start_utc' => $start ? self::sql_time( $start ) : null,
                'seats' => $seats, 'parts' => $parts ? wp_json_encode( $parts ) : '', 'name' => $name, 'email' => strtolower( $email ), 'phone' => $phone,
                'lang' => preg_match( '/^[a-z]{2}(-[A-Za-z]{2})?$/', (string) ( $in['lang'] ?? '' ) ) ? (string) $in['lang'] : '', 'status' => 'waiting', 'created' => $now, 'updated' => $now,
            ] );
            if ( ! $id ) return new WP_Error( 'save', self::l( 'Something went wrong. Please try again.', 'משהו השתבש. אפשר לנסות שוב.' ), [ 'status' => 500 ] );
            self::wl_mail( 'booking_waitlist', self::wl_row( $id ) );
        }
        $pos = (int) self::val( "SELECT COUNT(*) FROM {waitlist} WHERE service_id = %d AND day = %s AND status = 'waiting' AND id <= %d AND {T}", (int) $svc['id'], $day, $id );
        return [ 'ok' => true, 'id' => $id, 'position' => max( 1, $pos ) ];
    }

    private static function wl_row( int $id ): ?array {
        return $id ? self::one( 'SELECT * FROM {waitlist} WHERE id = %d AND {T}', $id ) : null;
    }

    /** A place may have freed up: offers go out now, or on the next tick while the lock is held. */
    private static function waitlist_freed( int $service_id = 0 ): void {
        if ( self::$locked ) { self::port()->cache_set( 'wl_due', 1, HOUR_IN_SECONDS ); return; }
        self::waitlist_check( $service_id, microtime( true ) + 4 );
    }

    /**
     * Goes over the waiting people (oldest first) and tells those whose time or day has a free place now.
     * One at a time (mode one) holds an exact time for the next person for `minutes`; everyone (mode all), or a
     * whole day, gets a link to book (first to book gets it).
     */
    public static function waitlist_check( int $service_id = 0, float $until = 0 ): int {
        $w = self::settings()['waitlist'];
        // Gone by: waiting for a day that passed, or an exact time that started.
        self::run( "UPDATE {waitlist} SET status = 'expired', updated = %s WHERE status IN ('waiting','offered') AND (day < %s OR (start_utc IS NOT NULL AND start_utc < %s)) AND {T}", self::now(), self::fmt( 'Y-m-d', time() ), self::now() );
        if ( ! $w['on'] ) return 0;
        $rows = self::rows( "SELECT * FROM {waitlist} WHERE status = 'waiting'" . ( $service_id ? sprintf( ' AND service_id = %d', $service_id ) : '' ) . ' AND {T} ORDER BY id ASC LIMIT 40' );
        $sent = 0;
        $seen = [];
        foreach ( $rows as $e ) {
            if ( $until && microtime( true ) > $until ) break;
            $svc = self::service( (int) $e['service_id'] );
            if ( ! $svc || $svc['status'] === 'off' ) { self::upd( 'waitlist', [ 'status' => 'expired', 'updated' => self::now() ], (int) $e['id'] ); continue; }
            $parts = json_decode( (string) $e['parts'], true );
            $vsvc  = is_array( $parts ) && $parts ? self::with_parts( $svc, $parts ) : $svc;
            $staff = (int) $e['staff_id'];
            $seats = max( 1, (int) $e['seats'] );
            $start = $e['start_utc'] ? self::ts( $e['start_utc'] ) : 0;
            // One check per time per round: the next person in line for the same time waits for this one.
            $k = $e['service_id'] . '|' . ( $start ?: $e['day'] ) . '|' . $staff;
            if ( isset( $seen[ $k ] ) ) continue;
            if ( $start ) {
                $who = self::free_staff( $vsvc, $start, [ 'seats' => $seats, 'staff' => $staff ] );
                if ( ! $who ) continue;
                $seen[ $k ] = 1;
                if ( $w['mode'] === 'one' && $start - time() > 20 * MINUTE_IN_SECONDS ) {
                    if ( self::wl_offer_hold( $e, $vsvc, $start, $staff ?: (int) $who[0], $w['minutes'] ) ) $sent++;
                    continue;
                }
            } else {
                $day = self::free_times( $vsvc, (string) $e['day'], (string) $e['day'], [ 'seats' => $seats, 'staff' => $staff ] )[ $e['day'] ] ?? [];
                if ( ! $day ) continue;
            }
            // A link to book: everyone waiting for it is told (the first to book gets it).
            if ( self::wl_offer_link( $e, $start ) ) $sent++;
        }
        return $sent;
    }

    /** Holds the exact time for the next person in line and tells them. */
    private static function wl_offer_hold( array $e, array $vsvc, int $start, int $staff, int $minutes ): bool {
        $team = self::service_staff( $vsvc );
        $held = self::hold( $vsvc, $start, max( 1, (int) $e['seats'] ), $team ? $staff : 0, self::parts_of( $e ) );
        if ( is_wp_error( $held ) ) return false;
        $until = min( time() + $minutes * 60, $start - 10 * MINUTE_IN_SECONDS );
        self::upd( 'bookings', [ 'hold_until' => self::sql_time( max( time() + 10 * MINUTE_IN_SECONDS, $until ) ), 'source' => 'waitlist', 'ip_hash' => '', 'name' => (string) $e['name'], 'email' => (string) $e['email'], 'phone' => (string) $e['phone'], 'lang' => (string) $e['lang'] ], (int) $held['id'] );
        self::upd( 'waitlist', [ 'status' => 'offered', 'booking_id' => (int) $held['id'], 'offered_at' => self::now(), 'updated' => self::now() ], (int) $e['id'] );
        $b = self::booking( (int) $held['id'] );
        self::wl_mail( 'booking_waitlist_offer', self::wl_row( (int) $e['id'] ), $b ? (string) $b['hold_token'] : '', $b ? self::ts( $b['hold_until'] ) : 0 );
        return true;
    }

    private static function wl_offer_link( array $e, int $start ): bool {
        $ok = (bool) self::run( "UPDATE {waitlist} SET status = 'offered', offered_at = %s, updated = %s WHERE id = %d AND status = 'waiting' AND {T}", self::now(), self::now(), (int) $e['id'] );
        if ( $ok ) self::wl_mail( 'booking_waitlist_offer', self::wl_row( (int) $e['id'] ) );
        return $ok;
    }

    /** The waitlist's emails (joined / a place is free) and, for an offer, a text message by the owner's channel. */
    private static function wl_mail( string $id, ?array $e, string $claim = '', int $hold_until = 0 ): void {
        if ( ! $e ) return;
        $svc   = self::service( (int) $e['service_id'] );
        $start = $e['start_utc'] ? self::ts( $e['start_utc'] ) : 0;
        $day   = new DateTimeImmutable( $e['day'] . ' 12:00', self::tz() );
        $date  = $start ? self::fmt( 'l, j F Y', $start ) : self::fmt( 'l, j F Y', $day->getTimestamp() );
        $time  = $start ? self::fmt( 'H:i', $start ) : self::l( 'Any time', 'כל שעה' );
        $link  = $id === 'booking_waitlist_offer' ? self::wl_link( $e, $claim ) : self::front() . '/';
        $first = trim( explode( ' ', (string) $e['name'] )[0] ?? '' );
        $sname = ( $svc ? $svc['name'] : '' ) . ( self::parts_text( $e ) !== '' ? ' + ' . self::parts_text( $e ) : '' );
        $rows  = [
            [ 'kind' => 'service', 'k' => self::l( 'Service', 'שירות' ), 'v' => $sname ],
            [ 'kind' => 'when', 'k' => self::l( 'When', 'מתי' ), 'v' => $date . ' · ' . $time ],
        ];
        if ( $id === 'booking_waitlist_offer' ) {
            $rows[] = $claim !== '' && $hold_until
                ? [ 'kind' => 'hold', 'k' => self::l( 'Kept for you until', 'שמור לך עד' ), 'v' => self::fmt( 'H:i', $hold_until ) . ' (' . self::fmt( self::l( 'j M', 'j בM' ), $hold_until ) . ')' ]
                : [ 'kind' => 'hold', 'k' => self::l( 'Good to know', 'חשוב לדעת' ), 'v' => self::l( 'Others were told too: the first to book gets it.', 'גם אחרים קיבלו הודעה: מי שקובע ראשון מקבל.' ) ];
        }
        $args = [
            'first_name' => $first, 'service_name' => $sname, 'booking_date' => $date, 'booking_time' => $time, 'booking_place' => '', 'customer_name' => (string) $e['name'],
            'booking_url' => $link, 'calendar_url' => '', 'owner_url' => '',
            'booking' => [ 'rows' => $rows, 'google' => '', 'outlook' => '', 'manage' => $link, 'labels' => [ 'manage' => $id === 'booking_waitlist_offer' ? self::l( 'Book this time', 'לקביעת התור' ) : self::l( 'See free times', 'לזמנים הפנויים' ) ] ],
            'team' => false, 'waitlist' => true, 'customer_email' => (string) $e['email'],
        ];
        if ( self::port()->can_mail() && is_email( (string) $e['email'] ) ) {
            $subject = $id === 'booking_waitlist_offer'
                ? self::l( 'A place opened up: {service_name}, {booking_date}', 'התפנה מקום: {service_name}, {booking_date}' )
                : self::l( 'You\'re on the waitlist: {service_name}', 'נרשמת לרשימת ההמתנה: {service_name}' );
            try {
                self::port()->mail( $id, (string) $e['email'], $subject, $args, [] );
            } catch ( \Throwable $x ) {
                error_log( '[openly bookings] waitlist email: ' . $x->getMessage() ); // phpcs:ignore
            }
        }
        if ( $id !== 'booking_waitlist_offer' || strlen( preg_replace( '/\D/', '', (string) $e['phone'] ) ) < 6 || ! self::port()->has_messages() ) return;
        $s = self::settings();
        if ( ( $s['channels']['booking_waitlist_offer'] ?? 'sms' ) === 'none' ) return;
        $fill = [ 'first_name' => $first, 'service' => $sname, 'store' => html_entity_decode( (string) self::port()->profile( 'name' ), ENT_QUOTES ), 'date' => $start ? self::fmt( self::l( 'l, j F', 'l, j בF' ), $start ) : self::fmt( self::l( 'l, j F', 'l, j בF' ), $day->getTimestamp() ), 'time' => $time, 'link' => $link ];
        $sms  = strtr( (string) ( $s['sms_texts']['booking_waitlist_offer'] ?? self::default_sms( 'booking_waitlist_offer' ) ), array_combine( array_map( static fn( $k ) => '{' . $k . '}', array_keys( $fill ) ), array_values( $fill ) ) );
        self::port()->sms( [
            'do' => 'send', 'pref' => 'sms', 'key' => 'booking_waitlist_offer', 'to' => (string) $e['phone'], 'lang' => self::port()->profile( 'lang' ) === 'he' ? 'he' : 'en',
            'country' => (string) self::port()->profile( 'country' ), 'params' => array_values( $fill ), 'payloads' => [], 'sms' => $sms,
        ] );
    }

    /**
     * The waitlist link (?claim=<token>): the time kept for this person, with their details filled in, so the
     * booking page goes straight to the form. → { hold, id, until, service, start, staff, name, email, phone, parts }.
     */
    public static function waitlist_claim( string $token ) {
        $b = self::booking_by_hold( $token );
        if ( ! $b || $b['status'] !== 'held' || ( $b['source'] ?? '' ) !== 'waitlist' || self::ts( $b['hold_until'] ) < time() ) {
            return new WP_Error( 'expired', self::l( 'This place isn\'t kept any more. Have a look at the other free times.', 'המקום הזה כבר לא שמור. אפשר לראות את הזמנים הפנויים האחרים.' ), [ 'status' => 410 ] );
        }
        $p = self::staff_one( (int) $b['staff_id'] );
        return [
            'hold' => (string) $b['hold_token'], 'id' => (int) $b['id'], 'until' => gmdate( 'c', self::ts( $b['hold_until'] ) ), 'service' => (int) $b['service_id'],
            'start' => gmdate( 'Y-m-d\TH:i:s\Z', self::ts( $b['start_utc'] ) ), 'local' => self::fmt( 'Y-m-d H:i', self::ts( $b['start_utc'] ) ), 'staff' => $p ? $p['name'] : '', 'staff_id' => (int) $b['staff_id'],
            'seats' => (int) $b['seats'], 'name' => (string) $b['name'], 'email' => (string) $b['email'], 'phone' => (string) $b['phone'],
            'parts' => array_map( static fn( $x ) => ( $x['type'] === 'addon' ? (string) $x['id'] : 's' . (int) $x['id'] ), self::parts_of( $b ) ),
        ];
    }

    /** A kept time that ran out or got booked: its waitlist entry follows (called from expire_holds / confirm). */
    private static function wl_after( array $b, string $status ): void {
        if ( ( $b['source'] ?? '' ) !== 'waitlist' ) return;
        self::run( "UPDATE {waitlist} SET status = %s, updated = %s WHERE booking_id = %d AND status = 'offered' AND {T}", $status, self::now(), (int) $b['id'] );
        if ( $status === 'missed' ) self::port()->cache_set( 'wl_due', 1, HOUR_IN_SECONDS );
    }

    /** The owner's list: who's waiting (and lately offered / booked), soonest day first. */
    public static function waitlist_list( array $p, int $only = 0 ): array {
        self::expire_holds();
        $show = (string) ( $p['status'] ?? '' );
        $where = $show === 'all' ? "status IN ('waiting','offered','booked','missed','expired')" : "status IN ('waiting','offered')";
        $rows = self::rows( "SELECT * FROM {waitlist} WHERE $where AND day >= %s AND {T}" . ( $only ? sprintf( ' AND staff_id IN (0, %d)', $only ) : '' ) . ' ORDER BY day ASC, start_utc ASC, id ASC LIMIT 300', self::fmt( 'Y-m-d', time() - ( $show === 'all' ? 14 * DAY_IN_SECONDS : 0 ) ) );
        $items = [];
        $place = [];
        foreach ( $rows as $e ) {
            $svc  = self::service( (int) $e['service_id'] );
            $p2   = self::staff_one( (int) $e['staff_id'] );
            $k    = $e['service_id'] . '|' . $e['day'];
            if ( $e['status'] === 'waiting' ) $place[ $k ] = ( $place[ $k ] ?? 0 ) + 1;
            $items[] = [
                'id' => (int) $e['id'], 'service_id' => (int) $e['service_id'], 'service' => ( $svc ? $svc['name'] : '' ) . ( self::parts_text( $e ) !== '' ? ' + ' . self::parts_text( $e ) : '' ),
                'staff' => $p2 ? $p2['name'] : '', 'staff_id' => (int) $e['staff_id'], 'day' => (string) $e['day'],
                'local' => $e['start_utc'] ? self::fmt( 'Y-m-d H:i', self::ts( $e['start_utc'] ) ) : '', 'start' => $e['start_utc'] ? gmdate( 'Y-m-d\TH:i:s\Z', self::ts( $e['start_utc'] ) ) : '',
                'seats' => (int) $e['seats'], 'name' => (string) $e['name'], 'email' => (string) $e['email'], 'phone' => (string) $e['phone'], 'status' => (string) $e['status'],
                'booking_id' => (int) $e['booking_id'], 'position' => $e['status'] === 'waiting' ? $place[ $k ] : 0,
                'offered_at' => $e['offered_at'] ? gmdate( 'c', self::ts( $e['offered_at'] ) ) : '', 'created' => gmdate( 'c', self::ts( $e['created'] ) ),
            ];
        }
        return [ 'items' => $items, 'settings' => self::settings()['waitlist'], 'waiting' => count( array_filter( $items, static fn( $i ) => $i['status'] === 'waiting' ) ) ];
    }

    /** The owner: remove someone, or tell them now (a link to book that day, whatever is free). */
    public static function waitlist_update( array $p ) {
        $e = self::wl_row( absint( $p['id'] ?? 0 ) );
        if ( ! $e ) return new WP_Error( 'missing', 'That person isn\'t on the waitlist any more.' );
        switch ( (string) ( $p['action'] ?? '' ) ) {
            case 'remove':
                if ( $e['status'] === 'offered' && (int) $e['booking_id'] ) {
                    $b = self::booking( (int) $e['booking_id'] );
                    if ( $b && $b['status'] === 'held' ) self::release_hold( (string) $b['hold_token'] );
                }
                self::upd( 'waitlist', [ 'status' => 'removed', 'updated' => self::now() ], (int) $e['id'] );
                break;
            case 'tell':
                if ( ! in_array( $e['status'], [ 'waiting', 'missed' ], true ) ) return new WP_Error( 'status', 'They were already told.' );
                self::upd( 'waitlist', [ 'status' => 'waiting' ], (int) $e['id'] );
                self::wl_offer_link( $e, 0 );
                break;
            case 'check':
                self::waitlist_check( (int) $e['service_id'], microtime( true ) + 6 );
                break;
            default:
                return new WP_Error( 'action', 'Unknown action.' );
        }
        return self::waitlist_list( [] );
    }

    /* ================= packages (punch cards) ================= */

    private static function clean_package( array $in, array $old = [] ): array {
        $g = static fn( $k, $d = null ) => array_key_exists( $k, $in ) ? $in[ $k ] : ( $old[ $k ] ?? $d );
        return [
            'name'        => mb_substr( sanitize_text_field( (string) $g( 'name', '' ) ), 0, 120 ),
            'description' => mb_substr( sanitize_textarea_field( (string) $g( 'description', '' ) ), 0, 1000 ),
            // Empty = every service.
            'services'    => array_slice( array_values( array_unique( array_filter( array_map( 'absint', (array) $g( 'services', [] ) ) ) ) ), 0, 100 ),
            'sessions'    => min( 200, max( 1, (int) $g( 'sessions', 10 ) ) ),
            'price'       => max( 0, round( (float) $g( 'price', 0 ), 2 ) ),
            // Days it stays good after it's bought (0 = no end).
            'days'        => min( 1825, max( 0, (int) $g( 'days', 365 ) ) ),
            // Customers can buy it on the booking page.
            'online'      => ! array_key_exists( 'online', $in ) ? (bool) ( $old['online'] ?? true ) : ! empty( $in['online'] ),
        ];
    }

    private static function row_package( $row ): ?array {
        if ( ! $row ) return null;
        $data = json_decode( (string) $row['data'], true );
        return [ 'id' => (int) $row['id'], 'status' => (string) $row['status'], 'sort' => (int) $row['sort'] ] + self::clean_package( [], is_array( $data ) ? $data : [] );
    }

    public static function package( int $id ): ?array {
        return $id ? self::row_package( self::one( 'SELECT * FROM {packages} WHERE id = %d AND {T}', $id ) ) : null;
    }

    public static function packages( bool $public = false ): array {
        $rows = self::rows( 'SELECT * FROM {packages} WHERE {T}' . ( $public ? " AND status = 'active'" : '' ) . ' ORDER BY sort ASC, id ASC LIMIT 50' );
        $out  = array_values( array_filter( array_map( [ __CLASS__, 'row_package' ], $rows ) ) );
        return $public ? array_values( array_filter( $out, static fn( $p ) => $p['online'] ) ) : $out;
    }

    /** What the booking page shows of a package. */
    public static function public_package( array $p ): array {
        $names = [];
        foreach ( $p['services'] as $sid ) { $s = self::service( $sid ); if ( $s && $s['status'] !== 'off' ) $names[] = $s['name']; }
        return [ 'id' => $p['id'], 'name' => $p['name'], 'description' => $p['description'], 'sessions' => $p['sessions'], 'price' => $p['price'], 'days' => $p['days'], 'services' => $p['services'], 'service_names' => $names ];
    }

    public static function save_package( array $in ) {
        $id  = absint( $in['id'] ?? 0 );
        $old = $id ? self::package( $id ) : null;
        if ( $id && ! $old ) return new WP_Error( 'missing', 'That package doesn\'t exist any more.' );
        if ( ! $id && (int) self::val( 'SELECT COUNT(*) FROM {packages} WHERE {T}' ) >= 50 ) return new WP_Error( 'limit', 'You can have up to 50 packages.' );
        $data = self::clean_package( $in, $old ?: [] );
        if ( $data['name'] === '' ) return new WP_Error( 'name', 'Give the package a name.' );
        $row = [ 'status' => ( $in['status'] ?? ( $old['status'] ?? 'active' ) ) === 'off' ? 'off' : 'active', 'data' => wp_json_encode( $data ), 'updated' => self::now() ];
        if ( $id ) {
            self::upd( 'packages', $row, $id );
        } else {
            $row['created'] = self::now();
            $row['sort']    = (int) self::val( 'SELECT COALESCE(MAX(sort), 0) + 1 FROM {packages} WHERE {T}' );
            $id = self::port()->insert( 'packages', $row );
        }
        $pkg = self::package( $id );
        // A store keeps a hidden product behind it (bought through the cart). Optional port method.
        if ( $pkg && method_exists( self::port(), 'package_saved' ) ) self::port()->package_saved( $pkg );
        return $pkg;
    }

    /** The product a store sells a package through (0 = none: the platform's own payment page, or not sold online). */
    public static function package_product( int $id ): int {
        return method_exists( self::port(), 'package_product' ) ? (int) self::port()->package_product( $id ) : 0;
    }

    public static function pass_by_code( string $code ): ?array {
        $c = self::clean_code( $code );
        return $c !== '' ? self::one( 'SELECT * FROM {passes} WHERE code = %s AND {T}', $c ) : null;
    }

    /** A booking that took a package session didn't happen after all (the time was taken): the session goes back. */
    public static function pass_release( int $booking_id ): void {
        $b = self::booking( $booking_id );
        if ( $b ) self::pass_return( $b );
    }

    public static function delete_package( int $id ) {
        if ( ! self::package( $id ) ) return [ 'ok' => true ];
        $sold = (int) self::val( "SELECT COUNT(*) FROM {passes} WHERE package_id = %d AND status IN ('active','pending') AND {T}", $id );
        if ( $sold ) return new WP_Error( 'sold', sprintf( '%d customers hold this package. Turn it off instead: they can still use it.', $sold ) );
        if ( method_exists( self::port(), 'package_deleted' ) ) self::port()->package_deleted( $id );
        self::del( 'packages', $id );
        return [ 'ok' => true ];
    }

    /** A code people can read out: XXXX-XXXX, never 0/O or 1/I. */
    private static function new_pass_code(): string {
        $abc = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        for ( $try = 0; $try < 8; $try++ ) {
            $c = '';
            for ( $i = 0; $i < 8; $i++ ) $c .= $abc[ random_int( 0, 31 ) ];
            $c = substr( $c, 0, 4 ) . '-' . substr( $c, 4 );
            if ( ! self::val( 'SELECT id FROM {passes} WHERE code = %s AND {T}', $c ) ) return $c;
        }
        return 'P' . strtoupper( bin2hex( random_bytes( 5 ) ) );
    }

    private static function clean_code( $code ): string {
        $c = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', (string) $code ) );
        return strlen( $c ) === 8 ? substr( $c, 0, 4 ) . '-' . substr( $c, 4 ) : ( preg_match( '/^P[0-9A-F]{10}$/', $c ) ? $c : '' );
    }

    public static function pass_row( int $id ): ?array {
        return $id ? self::one( 'SELECT * FROM {passes} WHERE id = %d AND {T}', $id ) : null;
    }

    /** A new pass. $status: active (sold by the owner, or paid) / pending (waiting for an online payment). */
    public static function pass_create( array $pkg, array $who, string $source, string $status = 'active', int $used = 0 ): int {
        $now = self::now();
        return self::port()->insert( 'passes', [
            'package_id' => (int) $pkg['id'], 'code' => self::new_pass_code(), 'name' => mb_substr( sanitize_text_field( (string) ( $who['name'] ?? '' ) ), 0, 190 ),
            'email' => strtolower( sanitize_email( (string) ( $who['email'] ?? '' ) ) ), 'phone' => mb_substr( preg_replace( '/[^0-9+\-\s()]/', '', (string) ( $who['phone'] ?? '' ) ), 0, 40 ),
            'customer_id' => self::port()->customer_id(), 'total' => (int) $pkg['sessions'], 'used' => min( (int) $pkg['sessions'], max( 0, $used ) ),
            'expires_utc' => $status === 'active' && $pkg['days'] ? self::sql_time( time() + (int) $pkg['days'] * DAY_IN_SECONDS ) : null,
            'status' => $status, 'price' => (float) $pkg['price'], 'currency' => (string) self::port()->profile( 'currency' ), 'source' => $source, 'pay_ref' => 0,
            'note' => '', 'created' => $now, 'updated' => $now,
        ] );
    }

    /** An online purchase was paid: the pass is good from now, and the customer gets its code. */
    public static function pass_activate( int $id, int $pay_ref = 0 ): bool {
        $r = self::pass_row( $id );
        if ( ! $r ) return false;
        if ( $r['status'] === 'active' ) return true;
        if ( $r['status'] !== 'pending' ) return false;
        $pkg = self::package( (int) $r['package_id'] );
        $exp = $pkg && $pkg['days'] ? self::sql_time( time() + (int) $pkg['days'] * DAY_IN_SECONDS ) : null;
        self::upd( 'passes', [ 'status' => 'active', 'expires_utc' => $exp, 'pay_ref' => $pay_ref, 'updated' => self::now() ], $id );
        self::pass_log( $id, 'paid' );
        $r = self::pass_row( $id );
        self::pass_mail( $r );
        do_action( 'openly_bk_pass', self::pass_view( $r ), 'bought' );
        return true;
    }

    private static function pass_log( int $id, string $type, string $note = '' ): void {
        $r = self::pass_row( $id );
        if ( ! $r ) return;
        $log   = json_decode( (string) $r['log'], true );
        $log   = is_array( $log ) ? $log : [];
        $log[] = [ 't' => time(), 'type' => $type, 'note' => mb_substr( $note, 0, 200 ) ];
        self::upd( 'passes', [ 'log' => wp_json_encode( array_slice( $log, -60 ) ) ], $id );
    }

    /** active | used | expired | cancelled | refunded | pending. */
    private static function pass_state( array $r ): string {
        if ( $r['status'] !== 'active' ) return (string) $r['status'];
        if ( $r['expires_utc'] && self::ts( $r['expires_utc'] ) < time() ) return 'expired';
        return (int) $r['used'] >= (int) $r['total'] ? 'used' : 'active';
    }

    public static function pass_view( array $r, bool $owner = true ): array {
        $pkg = self::package( (int) $r['package_id'] );
        $out = [
            'id' => (int) $r['id'], 'package_id' => (int) $r['package_id'], 'package' => $pkg ? $pkg['name'] : '', 'code' => (string) $r['code'],
            'total' => (int) $r['total'], 'used' => (int) $r['used'], 'left' => max( 0, (int) $r['total'] - (int) $r['used'] ),
            'expires' => $r['expires_utc'] ? self::fmt( 'Y-m-d', self::ts( $r['expires_utc'] ) ) : '', 'state' => self::pass_state( $r ),
            'services' => $pkg ? $pkg['services'] : [],
        ];
        if ( ! $owner ) return $out;
        $log = json_decode( (string) $r['log'], true );
        return $out + [
            'name' => (string) $r['name'], 'email' => (string) $r['email'], 'phone' => (string) $r['phone'], 'price' => (float) $r['price'], 'currency' => (string) $r['currency'],
            'source' => (string) $r['source'], 'pay_ref' => (int) $r['pay_ref'], 'note' => (string) $r['note'], 'created' => gmdate( 'c', self::ts( $r['created'] ) ),
            'bookings' => array_values( array_map( static fn( $b ) => [ 'id' => (int) $b['id'], 'local' => self::fmt( 'Y-m-d H:i', self::ts( $b['start_utc'] ) ), 'status' => (string) $b['status'] ], self::rows( "SELECT id, start_utc, status FROM {bookings} WHERE pass_id = %d AND status NOT IN ('held','expired') AND {T} ORDER BY start_utc DESC LIMIT 200", (int) $r['id'] ) ) ),
            'log' => is_array( $log ) ? array_map( static fn( $x ) => [ 'at' => gmdate( 'c', (int) $x['t'] ), 'type' => (string) $x['type'], 'note' => (string) $x['note'] ], $log ) : [],
        ];
    }

    /** The owner's packages screen: what's sold, and who holds what. */
    public static function packages_state( array $p ): array {
        $search = mb_substr( sanitize_text_field( (string) ( $p['search'] ?? '' ) ), 0, 100 );
        $where  = "status <> 'pending'";
        $args   = [];
        if ( $search !== '' ) {
            $like  = '%' . $GLOBALS['wpdb']->esc_like( $search ) . '%';
            $where .= ' AND (name LIKE %s OR email LIKE %s OR phone LIKE %s OR code LIKE %s)';
            array_push( $args, $like, $like, $like, $like );
        }
        $rows = self::rows( "SELECT * FROM {passes} WHERE $where AND {T} ORDER BY id DESC LIMIT 300", ...$args );
        $sold = [];
        foreach ( self::rows( "SELECT package_id, COUNT(*) AS n FROM {passes} WHERE status = 'active' AND {T} GROUP BY package_id" ) as $r ) $sold[ (int) $r['package_id'] ] = (int) $r['n'];
        return [
            'packages' => array_map( static fn( $pk ) => $pk + [ 'holders' => $sold[ $pk['id'] ] ?? 0 ], self::packages() ),
            'passes'   => array_values( array_map( [ __CLASS__, 'pass_view' ], $rows ) ),
            'currency' => self::port()->profile( 'currency' ),
        ];
    }

    /** The owner sells a package at the counter (cash, card at the shop…) or moves in a punch card already started. */
    public static function pass_sell( array $p ) {
        $pkg = self::package( absint( $p['package_id'] ?? 0 ) );
        if ( ! $pkg ) return new WP_Error( 'package', 'Choose a package.' );
        $name = mb_substr( sanitize_text_field( (string) ( $p['name'] ?? '' ) ), 0, 190 );
        if ( $name === '' ) return new WP_Error( 'name', 'Write the customer\'s name.' );
        $email = sanitize_email( (string) ( $p['email'] ?? '' ) );
        if ( $email !== '' && ! is_email( $email ) ) return new WP_Error( 'email', 'That email address doesn\'t look right.' );
        $id = self::pass_create( $pkg, [ 'name' => $name, 'email' => $email, 'phone' => (string) ( $p['phone'] ?? '' ) ], 'owner', 'active', (int) ( $p['used'] ?? 0 ) );
        if ( ! $id ) return new WP_Error( 'save', 'Something went wrong. Please try again.' );
        $note = mb_substr( sanitize_textarea_field( (string) ( $p['note'] ?? '' ) ), 0, 500 );
        if ( $note !== '' ) self::upd( 'passes', [ 'note' => $note ], $id );
        self::pass_log( $id, 'sold', mb_substr( sanitize_text_field( (string) ( $p['paid'] ?? '' ) ), 0, 40 ) );
        $r = self::pass_row( $id );
        if ( ! empty( $p['tell'] ) && is_email( (string) $r['email'] ) ) self::pass_mail( $r );
        $r = self::pass_row( $id );
        do_action( 'openly_bk_pass', self::pass_view( $r ), 'bought' );
        return self::pass_view( $r );
    }

    /** The owner: sessions + / −, more days, a note, cancel, send the code again. */
    public static function pass_update( array $p ) {
        $r = self::pass_row( absint( $p['id'] ?? 0 ) );
        if ( ! $r ) return new WP_Error( 'missing', 'That package isn\'t there any more.' );
        $id = (int) $r['id'];
        switch ( (string) ( $p['action'] ?? '' ) ) {
            case 'sessions':
                $n = max( -200, min( 200, (int) ( $p['n'] ?? 0 ) ) );
                self::upd( 'passes', [ 'total' => max( (int) $r['used'], min( 400, (int) $r['total'] + $n ) ), 'updated' => self::now() ], $id );
                self::pass_log( $id, 'sessions', (string) $n );
                break;
            case 'used':
                $n = max( 0, min( (int) $r['total'], (int) ( $p['n'] ?? 0 ) ) );
                self::upd( 'passes', [ 'used' => $n, 'updated' => self::now() ], $id );
                self::pass_log( $id, 'used', (string) $n );
                break;
            case 'expires':
                $d = self::clean_date( $p['date'] ?? '' );
                self::upd( 'passes', [ 'expires_utc' => $d !== '' ? self::sql_time( ( new DateTimeImmutable( $d . ' 23:59', self::tz() ) )->getTimestamp() ) : null, 'updated' => self::now() ], $id );
                self::pass_log( $id, 'expires', $d );
                break;
            case 'note':
                self::upd( 'passes', [ 'note' => mb_substr( sanitize_textarea_field( (string) ( $p['note'] ?? '' ) ), 0, 500 ), 'updated' => self::now() ], $id );
                break;
            case 'details':
                $email = sanitize_email( (string) ( $p['email'] ?? $r['email'] ) );
                self::upd( 'passes', [ 'name' => mb_substr( sanitize_text_field( (string) ( $p['name'] ?? $r['name'] ) ), 0, 190 ) ?: $r['name'], 'email' => is_email( $email ) ? strtolower( $email ) : ( $email === '' ? '' : $r['email'] ), 'phone' => mb_substr( preg_replace( '/[^0-9+\-\s()]/', '', (string) ( $p['phone'] ?? $r['phone'] ) ), 0, 40 ), 'updated' => self::now() ], $id );
                break;
            case 'cancel':
                if ( ! in_array( $r['status'], [ 'active', 'pending' ], true ) ) return new WP_Error( 'status', 'This package is already closed.' );
                self::upd( 'passes', [ 'status' => 'cancelled', 'updated' => self::now() ], $id );
                self::pass_log( $id, 'cancelled', mb_substr( sanitize_text_field( (string) ( $p['why'] ?? '' ) ), 0, 200 ) );
                break;
            case 'refunded':
                // The host gave the money back (its own payment flow): the package closes.
                self::upd( 'passes', [ 'status' => 'refunded', 'updated' => self::now() ], $id );
                self::pass_log( $id, 'refunded', mb_substr( sanitize_text_field( (string) ( $p['note'] ?? '' ) ), 0, 200 ) );
                break;
            case 'resend':
                if ( ! is_email( (string) $r['email'] ) ) return new WP_Error( 'email', 'This package has no email address.' );
                self::pass_mail( $r );
                break;
            default:
                return new WP_Error( 'action', 'Unknown action.' );
        }
        return self::pass_view( self::pass_row( $id ) );
    }

    /** The customer's email with their code and a link to book with it. */
    private static function pass_mail( array $r ): void {
        if ( ! self::port()->can_mail() || ! is_email( (string) $r['email'] ) ) return;
        $v     = self::pass_view( $r, false );
        $link  = self::front() . self::settings()['waitlist']['path'] . ( strpos( self::settings()['waitlist']['path'], '?' ) === false ? '?' : '&' ) . 'pass=' . rawurlencode( $v['code'] );
        $first = trim( explode( ' ', (string) $r['name'] )[0] ?? '' );
        $rows  = [
            [ 'kind' => 'service', 'k' => self::l( 'Package', 'חבילה' ), 'v' => $v['package'] ],
            [ 'kind' => 'code', 'k' => self::l( 'Your code', 'הקוד שלך' ), 'v' => $v['code'] ],
            [ 'kind' => 'left', 'k' => self::l( 'Sessions', 'כניסות' ), 'v' => sprintf( self::l( '%1$d of %2$d left', 'נשארו %1$d מתוך %2$d' ), $v['left'], $v['total'] ) ],
        ];
        if ( $v['expires'] !== '' ) $rows[] = [ 'kind' => 'expires', 'k' => self::l( 'Good until', 'בתוקף עד' ), 'v' => self::fmt( self::l( 'j F Y', 'j בF Y' ), self::ts( (string) $r['expires_utc'] ) ) ];
        try {
            self::port()->mail( 'booking_package', (string) $r['email'], self::l( 'Your package at {store_name}: {service_name}', 'החבילה שלך ב{store_name}: {service_name}' ), [
                'first_name' => $first, 'service_name' => $v['package'], 'booking_date' => '', 'booking_time' => '', 'booking_place' => '', 'customer_name' => (string) $r['name'],
                'booking_url' => $link, 'calendar_url' => '', 'owner_url' => '', 'pass_code' => $v['code'],
                'booking' => [ 'rows' => $rows, 'google' => '', 'outlook' => '', 'manage' => $link, 'labels' => [ 'manage' => self::l( 'Book with your package', 'לקביעת תור עם החבילה' ) ] ],
                'team' => false, 'package' => true,
            ], [] );
        } catch ( \Throwable $x ) {
            error_log( '[openly bookings] package email: ' . $x->getMessage() ); // phpcs:ignore
        }
        self::pass_log( (int) $r['id'], 'email' );
    }

    /** Whether a code can pay for this service now (for the booking page). $email: the booking's, when the pass has one. */
    public static function pass_check( string $code, int $service_id, string $email = '' ) {
        $c = self::clean_code( $code );
        $r = $c !== '' ? self::one( 'SELECT * FROM {passes} WHERE code = %s AND {T}', $c ) : null;
        $no = static fn( $why ) => new WP_Error( 'pass', $why, [ 'status' => 400 ] );
        if ( ! $r || $r['status'] === 'pending' ) return $no( self::l( 'We couldn\'t find a package with this code.', 'לא מצאנו חבילה עם הקוד הזה.' ) );
        $state = self::pass_state( $r );
        if ( $state === 'expired' ) return $no( self::l( 'This package has expired.', 'תוקף החבילה הזאת הסתיים.' ) );
        if ( $state === 'used' ) return $no( self::l( 'This package has no sessions left.', 'לא נשארו כניסות בחבילה הזאת.' ) );
        if ( $state !== 'active' ) return $no( self::l( 'This package can\'t be used any more.', 'כבר אי אפשר להשתמש בחבילה הזאת.' ) );
        $pkg = self::package( (int) $r['package_id'] );
        if ( $pkg && $pkg['services'] && ! in_array( $service_id, $pkg['services'], true ) ) return $no( self::l( 'This package isn\'t for this service.', 'החבילה הזאת לא מתאימה לשירות הזה.' ) );
        if ( $email !== '' && $r['email'] !== '' && strtolower( $email ) !== strtolower( (string) $r['email'] ) ) return $no( self::l( 'Use the email address the package was bought with.', 'צריך להשתמש בכתובת המייל שאיתה נקנתה החבילה.' ) );
        return [ 'ok' => true, 'id' => (int) $r['id'], 'package' => $pkg ? $pkg['name'] : '', 'left' => max( 0, (int) $r['total'] - (int) $r['used'] ), 'expires' => $r['expires_utc'] ? self::fmt( 'Y-m-d', self::ts( $r['expires_utc'] ) ) : '', 'needs_email' => $r['email'] !== '' ];
    }

    /**
     * Pays a held booking with a package session (once, atomically: the last session can't go twice). The booking
     * then asks no payment: its price is only what its add-ons / extra services cost (paid there). → true / WP_Error.
     */
    public static function pass_use( int $booking_id, string $code, bool $owner = false ) {
        $b = self::booking( $booking_id );
        if ( ! $b ) return new WP_Error( 'missing', 'That booking doesn\'t exist any more.' );
        // The owner chose the package themselves: no email check.
        $ok = self::pass_check( $code, (int) $b['service_id'], $owner ? '' : (string) $b['email'] );
        if ( is_wp_error( $ok ) ) return $ok;
        $done = self::run( "UPDATE {passes} SET used = used + 1, updated = %s WHERE id = %d AND status = 'active' AND used < total AND (expires_utc IS NULL OR expires_utc > %s) AND {T}", self::now(), $ok['id'], self::now() );
        if ( ! $done ) return new WP_Error( 'pass', self::l( 'This package has no sessions left.', 'לא נשארו כניסות בחבילה הזאת.' ), [ 'status' => 400 ] );
        $rest = 0.0;
        foreach ( self::parts_of( $b ) as $p ) $rest += (float) ( $p['price'] ?? 0 );
        self::upd( 'bookings', [ 'pass_id' => $ok['id'], 'price' => round( $rest * max( 1, (int) $b['seats'] ), 4 ), 'due_now' => 0, 'updated' => self::now() ], $booking_id );
        self::pass_log( $ok['id'], 'booking', (string) $booking_id );
        self::log( $booking_id, 'pass', $ok['package'] );
        return true;
    }

    /** A booking paid with a session was cancelled in time (or declined): the session goes back. */
    private static function pass_return( array $b ): void {
        $pid = (int) ( $b['pass_id'] ?? 0 );
        if ( ! $pid ) return;
        if ( self::run( 'UPDATE {passes} SET used = used - 1, updated = %s WHERE id = %d AND used > 0 AND {T}', self::now(), $pid ) ) {
            self::pass_log( $pid, 'returned', (string) (int) $b['id'] );
            self::upd( 'bookings', [ 'pass_id' => 0 ], (int) $b['id'] );
            self::log( (int) $b['id'], 'pass_back' );
        }
    }

    /** A customer's own packages (My bookings): by their signed-in email / phone digits. */
    public static function passes_for( string $email, string $phone_digits = '' ): array {
        $email = strtolower( $email );
        if ( $email === '' && strlen( $phone_digits ) < 6 ) return [];
        $rows = self::rows( "SELECT * FROM {passes} WHERE status = 'active' AND (email = %s OR (%s <> '' AND REPLACE(REPLACE(REPLACE(phone,' ',''),'-',''),'+','') LIKE %s)) AND {T} ORDER BY id DESC LIMIT 20", $email !== '' ? $email : '-', $phone_digits, '%' . $GLOBALS['wpdb']->esc_like( substr( $phone_digits, -9 ) ) );
        return array_values( array_filter( array_map( static fn( $r ) => self::pass_view( $r, false ), $rows ), static fn( $v ) => $v['state'] === 'active' ) );
    }

    /** Online purchases nobody paid for in an hour are closed. */
    private static function passes_tidy(): void {
        self::run( "UPDATE {passes} SET status = 'cancelled', updated = %s WHERE status = 'pending' AND created < %s AND {T}", self::now(), self::sql_time( time() - 2 * HOUR_IN_SECONDS ) );
    }

    /** The extras' part of the tick: kept times, the waitlist, unpaid packages. */
    private static function more_tick( float $until ): void {
        self::passes_tidy();
        if ( (int) self::val( "SELECT COUNT(*) FROM {waitlist} WHERE status IN ('waiting','offered') AND {T}" ) ) {
            self::port()->cache_set( 'wl_due', 0, 60 );
            self::waitlist_check( 0, $until );
        }
    }

    /** When the waitlist should be looked at again (a missed offer, or a freed place while the lock was held). */
    private static function more_due(): int {
        if ( ! self::port()->cache_get( 'wl_due' ) ) return 0;
        return (int) self::val( "SELECT COUNT(*) FROM {waitlist} WHERE status = 'waiting' AND {T}" ) ? time() : 0;
    }
}

