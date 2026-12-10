<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Openly booking core 1.5.0: who agreed to get news and offers (advertising), and the stop link.
 * Part of Openly_Bk (used inside the class); every SQL string carries {T}.
 *
 *   The box     "Get news and offers (ads) from X by SMS and email": its own line, never ticked, optional. The
 *               sentence is written here, by the server: what is saved is always what the customer saw.
 *   {people}    news      what they agreed to: 1 email + 2 SMS + 4 birthday greeting (0 = nothing)
 *               news_at   when it last changed
 *               news_log  what happened and when, newest first; only added to, never rewritten
 *               optout    they stopped (it wins over everything; only the customer can come back)
 *               care_ok   the older "send me news" tick: still counts for birthday and win-back only
 *   Advertising "time to book again", birthday, win-back and the business's own updates (Openly Bookings).
 *               Each carries the business's name, says it is an ad, and a stop link. No address, no email.
 *   Stop link   <site>/n/<person>-<code>: asks once, no sign-in; stops SMS and email together. Messages
 *               about the customer's own bookings go on.
 */
trait Openly_Bk_News {

    private static $news_email = 1;
    private static $news_sms   = 2;
    private static $news_bday  = 4;

    /** How the owner got an agreement given outside the site (never "in person": it can't be shown later). */
    public static function news_hows(): array {
        return [ 'message' => self::l( 'Message', 'הודעה' ), 'email' => self::l( 'Email', 'מייל' ), 'form' => self::l( 'Signed form', 'טופס חתום' ), 'call' => self::l( 'Recorded call', 'שיחה מוקלטת' ) ];
    }

    /* ================= the sentence ================= */

    private static function news_name(): string {
        return trim( html_entity_decode( (string) self::port()->profile( 'name' ), ENT_QUOTES ) );
    }

    private static function news_lang( $lang ): string {
        $lang = strtolower( substr( (string) $lang, 0, 2 ) );
        return $lang === 'he' || $lang === 'iw' ? 'he' : ( $lang !== '' ? 'en' : ( self::port()->profile( 'lang' ) === 'he' ? 'he' : 'en' ) );
    }

    /** The sentence beside the box, or ($page) under the email-only sign-up on the booking page. */
    public static function news_text( string $lang = '', bool $page = false ): string {
        $he   = self::news_lang( $lang ) === 'he';
        $name = self::news_name();
        $bday = self::settings()['care']['birthday']['on'];
        if ( $page ) {
            return $he
                ? 'בלחיצה על "להצטרף" אני מבקש/ת לקבל חדשות ומבצעים (פרסומת) מאת ' . $name . ' במייל. אפשר להפסיק בכל זמן.'
                : 'By pressing "Join" I ask to get news and offers (ads) from ' . $name . ' by email. I can stop at any time.';
        }
        if ( $bday ) {
            return $he
                ? 'לקבל חדשות, מבצעים וברכת יום הולדת (פרסומת) מאת ' . $name . ' ב־SMS ובמייל. אפשר להפסיק בכל זמן.'
                : 'Get news, offers and a birthday greeting (ads) from ' . $name . ' by SMS and email. You can stop at any time.';
        }
        return $he
            ? 'לקבל חדשות ומבצעים (פרסומת) מאת ' . $name . ' ב־SMS ובמייל. אפשר להפסיק בכל זמן.'
            : 'Get news and offers (ads) from ' . $name . ' by SMS and email. You can stop at any time.';
    }

    /** The box on the booking page: always for a bookings business; in a store while a come-back message is on. */
    public static function news_box( string $lang = '' ): array {
        $c    = self::settings()['care'];
        $show = (bool) self::port()->profile( 'news' ) || $c['again']['on'] || $c['birthday']['on'] || $c['winback']['on'];
        return [ 'show' => $show, 'text' => $show ? self::news_text( $lang ) : '' ];
    }

    /* ================= who agreed ================= */

    /** 'stopped' | 'yes' | 'no'. */
    public static function news_state( ?array $p ): string {
        if ( ! $p ) return 'no';
        if ( ! empty( $p['optout'] ) ) return 'stopped';
        return (int) ( $p['news'] ?? 0 ) & 3 ? 'yes' : 'no';
    }

    /**
     * Whether this person may get this message now, on this channel ('email' | 'sms'): again, birthday, winback,
     * news = advertising; review = one question about one visit (only a stop blocks it).
     */
    public static function news_allows( string $kind, ?array $p, string $channel = '' ): bool {
        if ( ! empty( $p['optout'] ) ) return false;
        if ( $kind === 'review' ) return true;
        if ( ! $p ) return false;
        // The tick from before 1.5.0 said "send me news": kept for what it was asked for.
        if ( ! empty( $p['care_ok'] ) && in_array( $kind, [ 'birthday', 'winback' ], true ) ) return true;
        $news = (int) ( $p['news'] ?? 0 );
        if ( $kind === 'birthday' && ! ( $news & self::$news_bday ) ) return false;
        return (bool) ( $news & ( $channel === 'email' ? self::$news_email : ( $channel === 'sms' ? self::$news_sms : 3 ) ) );
    }

    public static function news_log_of( ?array $p ): array {
        $l = $p ? json_decode( (string) ( $p['news_log'] ?? '' ), true ) : null;
        return is_array( $l ) ? array_values( array_filter( $l, 'is_array' ) ) : [];
    }

    /** One more line in the record (the first agreement always stays, however long the list gets). */
    private static function news_logged( array $p, array $rec ): string {
        $log = self::news_log_of( $p );
        array_unshift( $log, [ 'at' => self::now() ] + $rec );
        if ( count( $log ) > 100 ) $log = array_merge( array_slice( $log, 0, 99 ), [ end( $log ) ] );
        return (string) wp_json_encode( $log, JSON_UNESCAPED_UNICODE );
    }

    /**
     * The person agreed. $in: src (booking | manage | mine | page | owner), text (what they saw), lang, channels
     * ([ 'email', 'sms' ]), birthday (the sentence had the greeting), booking, and for the owner's mark: how,
     * agreed (Y-m-d), note, by. An agreement for SMS needs a phone, for email an address. → the row or null.
     */
    public static function news_join( string $email, string $phone, string $name, array $in ): ?array {
        $had = self::person( $email, $phone );
        $p   = self::person_touch( $email, $phone, $name );
        if ( ! $p ) return null;
        $ch   = (array) ( $in['channels'] ?? [ 'email', 'sms' ] );
        $bits = ( in_array( 'email', $ch, true ) && is_email( (string) $p['email'] ) ? self::$news_email : 0 )
            | ( in_array( 'sms', $ch, true ) && (string) $p['phone'] !== '' ? self::$news_sms : 0 );
        if ( ! $bits ) return null;
        if ( ! empty( $in['birthday'] ) ) $bits |= self::$news_bday;
        $was  = $had && empty( $had['optout'] ) ? (int) ( $p['news'] ?? 0 ) : 0;
        $last = self::news_log_of( $p )[0] ?? null;
        // The same press twice (details, then book): one record.
        if ( $last && ( $last['w'] ?? '' ) === 'on' && ! empty( $in['booking'] ) && (int) ( $last['booking'] ?? 0 ) === (int) $in['booking'] && ( $was | $bits ) === $was ) return $p;
        $rec = [
            'w' => 'on', 'src' => (string) ( $in['src'] ?? 'booking' ), 'text' => (string) ( $in['text'] ?? '' ), 'lang' => self::news_lang( $in['lang'] ?? '' ),
            'ch' => $bits & 3, 'email' => (string) $p['email'], 'phone' => (string) $p['phone'], 'booking' => (int) ( $in['booking'] ?? 0 ),
        ];
        foreach ( [ 'how', 'agreed', 'note', 'by', 'asked' ] as $k ) if ( (string) ( $in[ $k ] ?? '' ) !== '' ) $rec[ $k ] = (string) $in[ $k ];
        self::upd( 'people', [ 'news' => $was | $bits, 'optout' => 0, 'news_at' => self::now(), 'news_log' => self::news_logged( $p, $rec ), 'updated' => self::now() ], (int) $p['id'] );
        return self::one( 'SELECT * FROM {people} WHERE id = %d AND {T}', (int) $p['id'] );
    }

    /**
     * They asked to stop ($src: link | manage | mine | sms): every row with this email or phone, SMS and email
     * together. Messages about their own bookings go on. → how many people rows were marked.
     */
    public static function news_stop( array $p, string $src = 'link' ): int {
        $rows = [ (int) $p['id'] => $p ];
        if ( (string) $p['email'] !== '' ) {
            foreach ( self::rows( 'SELECT * FROM {people} WHERE email = %s AND {T} LIMIT 20', (string) $p['email'] ) as $r ) $rows[ (int) $r['id'] ] = $r;
        }
        $tail = strlen( (string) $p['phone'] ) >= 9 ? substr( (string) $p['phone'], -9 ) : '';
        if ( $tail !== '' ) {
            foreach ( self::rows( 'SELECT * FROM {people} WHERE SUBSTR(phone, -9) = %s AND {T} LIMIT 50', $tail ) as $r ) $rows[ (int) $r['id'] ] = $r;
        }
        $n = 0;
        foreach ( $rows as $r ) {
            if ( ! empty( $r['optout'] ) ) continue;
            self::upd( 'people', [ 'optout' => 1, 'news' => 0, 'care_ok' => 0, 'news_at' => self::now(), 'news_log' => self::news_logged( $r, [ 'w' => 'stop', 'src' => $src ] ), 'updated' => self::now() ], (int) $r['id'] );
            $n++;
        }
        return $n;
    }

    /** The owner takes someone off the list (they didn't ask to stop: the box may bring them back). */
    private static function news_remove( array $p, string $by ): void {
        self::upd( 'people', [ 'news' => 0, 'care_ok' => 0, 'news_at' => self::now(), 'news_log' => self::news_logged( $p, array_filter( [ 'w' => 'off', 'src' => 'owner', 'by' => $by ] ) ), 'updated' => self::now() ], (int) $p['id'] );
    }

    /** A number that isn't theirs any more (another phone in a later booking, or it can't get messages): SMS stops, email goes on. */
    public static function news_drop_sms( array $p, string $why ): void {
        $news = (int) ( $p['news'] ?? 0 );
        if ( ! ( $news & self::$news_sms ) ) return;
        $left = $news & ~self::$news_sms;
        if ( ! ( $left & 3 ) ) $left = 0;
        self::upd( 'people', [ 'news' => $left, 'news_at' => self::now(), 'news_log' => self::news_logged( $p, [ 'w' => 'sms_off', 'src' => $why, 'phone' => (string) $p['phone'] ] ), 'updated' => self::now() ], (int) $p['id'] );
    }

    /* ================= the stop link ================= */

    private static function news_code( int $id, string $secret ): string {
        return substr( hash_hmac( 'sha256', 'news-stop|' . $id, $secret ), 0, 16 );
    }

    /** A person's own stop link (it opens nothing else: no name, no bookings). */
    public static function news_url( array $p ): string {
        return self::front() . '/n/' . (int) $p['id'] . '-' . self::news_code( (int) $p['id'], (string) self::port()->secret( 'manage' ) );
    }

    /** The person behind a stop link's code, or null. */
    public static function news_by_token( string $token ): ?array {
        if ( ! preg_match( '/^(\d{1,18})-([a-f0-9]{16})$/', $token, $m ) ) return null;
        $id = (int) $m[1];
        $ok = hash_equals( self::news_code( $id, (string) self::port()->secret( 'manage' ) ), $m[2] );
        // Links sent by a bookings business before it became a full store.
        $legacy = self::port()->profile( 'legacy_manage' );
        if ( ! $ok && is_array( $legacy ) && (string) ( $legacy['secret'] ?? '' ) !== '' ) $ok = hash_equals( self::news_code( $id, (string) $legacy['secret'] ), $m[2] );
        return $ok ? self::one( 'SELECT * FROM {people} WHERE id = %d AND {T}', $id ) : null;
    }

    /** The stop page: { name, state } or a WP_Error; $stop: the button was pressed. */
    public static function news_page( string $token, bool $stop ) {
        $p = self::news_by_token( $token );
        if ( ! $p ) return new WP_Error( 'link', self::l( 'This link isn\'t complete. Please open it again from the message.', 'הקישור לא שלם. אפשר לפתוח אותו שוב מההודעה.' ), [ 'status' => 404 ] );
        if ( $stop ) {
            self::news_stop( $p, 'link' );
            $p['optout'] = 1;
        }
        return [ 'kind' => 'stop', 'name' => self::news_name(), 'done' => ! empty( $p['optout'] ) ];
    }

    /* ================= what every ad carries ================= */

    /** The word the law asks for at the start of an ad's subject. */
    public static function news_prefix(): string {
        if ( self::port()->profile( 'lang' ) === 'he' ) return 'פרסומת: ';
        return self::port()->profile( 'country' ) === 'IL' ? 'פרסומת / Ad: ' : 'Ad: ';
    }

    /** Ads by email carry the business's address: without one they don't go out. */
    public static function news_can_mail(): bool {
        return trim( (string) self::port()->profile( 'address' ) ) !== '' && self::port()->can_mail();
    }

    /** An ad as a text message: "Name: text", and the stop line the owner can't take out. */
    public static function news_sms( string $text, string $stop, bool $always = true ): string {
        $name = self::news_name();
        $text = trim( $text );
        if ( $always || mb_stripos( $text, $name ) === false ) $text = $name . ': ' . $text;
        return $text . "\n" . self::l( 'Stop: ', 'להסרה: ' ) . $stop;
    }

    /** The bottom lines of an ad by email: { line, why, label, url }. */
    public static function news_footer( string $stop ): array {
        $c = (array) self::port()->profile( 'contact' );
        return [
            'line'  => implode( ' · ', array_filter( array_map( 'trim', [ self::news_name(), (string) self::port()->profile( 'address' ), (string) ( $c['phone'] ?? '' ), (string) ( $c['email'] ?? '' ) ] ) ) ),
            'why'   => self::l( 'You got this email because you asked for news and offers from us.', 'קיבלת את המייל הזה כי ביקשת לקבל חדשות ומבצעים מאיתנו.' ),
            'label' => self::l( 'Unsubscribe', 'להסרה מהרשימה' ),
            'url'   => $stop,
        ];
    }

    /* ================= the dashboard ================= */

    /** A person's updates for the owner: state, since when, and what happened. */
    public static function news_view( ?array $p ): array {
        $log = [];
        foreach ( self::news_log_of( $p ) as $r ) {
            $log[] = [
                'w' => (string) ( $r['w'] ?? '' ), 'at' => gmdate( 'c', self::ts( (string) ( $r['at'] ?? '' ) ) ), 'src' => (string) ( $r['src'] ?? '' ),
                'text' => (string) ( $r['text'] ?? '' ), 'email' => (string) ( $r['email'] ?? '' ), 'phone' => (string) ( $r['phone'] ?? '' ),
                'booking' => (int) ( $r['booking'] ?? 0 ), 'how' => (string) ( self::news_hows()[ $r['how'] ?? '' ] ?? '' ), 'agreed' => (string) ( $r['agreed'] ?? '' ),
                'note' => (string) ( $r['note'] ?? '' ), 'by' => (string) ( $r['by'] ?? '' ), 'ch' => (int) ( $r['ch'] ?? 0 ),
            ];
        }
        $news = (int) ( $p['news'] ?? 0 );
        return [
            'state' => self::news_state( $p ), 'at' => ! empty( $p['news_at'] ) ? gmdate( 'c', self::ts( (string) $p['news_at'] ) ) : '',
            'email' => (bool) ( $news & self::$news_email ), 'sms' => (bool) ( $news & self::$news_sms ), 'birthday' => (bool) ( $news & self::$news_bday ),
            // Agreed before 1.5.0 to birthday and "We miss you" only.
            'older' => ! empty( $p['care_ok'] ) && ! $news && empty( $p['optout'] ),
            'log' => $log, 'hows' => self::news_hows(),
        ];
    }

    /** The owner marks an agreement given in writing or in a recorded call. $in: how, agreed (Y-m-d), note, _by. → true or a WP_Error. */
    private static function news_mark( string $email, string $phone, string $name, array $in ) {
        $p = self::person( $email, $phone );
        if ( ! empty( $p['optout'] ) ) {
            return new WP_Error( 'stopped', self::l( 'This customer asked to stop. Only they can come back: when booking, or in My bookings.', 'הלקוח ביקש להפסיק. רק הוא יכול לחזור: בקביעת תור או בעמוד "התורים שלי".' ), [ 'status' => 409 ] );
        }
        $how  = (string) ( $in['how'] ?? '' );
        $date = (string) ( $in['agreed'] ?? '' );
        if ( ! isset( self::news_hows()[ $how ] ) ) return new WP_Error( 'how', self::l( 'Choose how they agreed.', 'צריך לבחור איך הגיעה ההסכמה.' ), [ 'status' => 400 ] );
        $day = preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
        if ( ! $day || $date > self::fmt( 'Y-m-d', time() ) || $date < '2000-01-01' ) return new WP_Error( 'agreed', self::l( 'Enter the day they agreed (today or earlier).', 'צריך לבחור את היום שבו הלקוח הסכים (היום או לפני).' ), [ 'status' => 400 ] );
        $row = self::news_join( $email, $phone, $name, [
            'src' => 'owner', 'how' => $how, 'agreed' => $date, 'note' => mb_substr( sanitize_text_field( (string) ( $in['note'] ?? '' ) ), 0, 300 ),
            'by' => mb_substr( sanitize_text_field( (string) ( $in['_by'] ?? '' ) ), 0, 120 ),
        ] );
        return $row ? true : new WP_Error( 'who', self::l( 'This customer has no email or phone.', 'ללקוח הזה אין מייל או טלפון.' ), [ 'status' => 400 ] );
    }
}
