<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Openly booking core, phase 6b (2026-12-02): forms, bringing customers back, no-shows, Book buttons.
 * Part of Openly_Bk (used inside the class, so it shares its tenant-safe SQL helpers); every SQL string
 * carries {T}.
 *
 *   Forms      health declaration / consent / questions per service, with a signature drawn by finger
 *              or mouse. Asked at booking (the booking answer says "form needed" until it comes) or
 *              sent before the visit (a link in the confirmation and reminder that opens the booking
 *              page). "Valid for N months": a returning customer doesn't fill it again. Tables
 *              {forms} (the owner's forms) and {signed} (answers + signature, owner-only).
 *   People     one row per customer email ({people}): birthday, stopped messages, no-shows forgiven,
 *              what was sent once. Who agreed to news and offers: trait-openly-bk-news.php.
 *   Come back  "Time to book again" N weeks after a visit (per service), birthday, win-back after N
 *              months, a review request after a visit. The tick sends each once (email and / or SMS),
 *              at most 40 a run. All but the review request are ads: only to people who agreed
 *              (news_allows), each with its stop link (since 1.5.0).
 *   No-shows   after N no-shows a customer pays a deposit / the full price online, or can't book
 *              online at all (the owner's choice); a fee note and the cancel rules shown before booking.
 *   Links      the booking link and one per service (Book buttons for Instagram, Facebook, Google…).
 */
trait Openly_Bk_Care {

    /* ================= forms ================= */

    const FORM_TYPES = [ 'heading', 'text', 'textarea', 'choice', 'yesno', 'check', 'date', 'signature' ];

    /** A form as the owner saved it: { name, intro, fields[], valid_months }. */
    private static function clean_form( array $in, array $old = [] ): array {
        $g      = static fn( $k, $d = null ) => array_key_exists( $k, $in ) ? $in[ $k ] : ( $old[ $k ] ?? $d );
        $fields = [];
        foreach ( array_slice( (array) $g( 'fields', [] ), 0, 40 ) as $f ) {
            if ( ! is_array( $f ) ) continue;
            $type  = in_array( $f['type'] ?? '', self::FORM_TYPES, true ) ? $f['type'] : 'text';
            $label = mb_substr( sanitize_textarea_field( (string) ( $f['label'] ?? '' ) ), 0, $type === 'heading' || $type === 'check' ? 1500 : 300 );
            if ( $label === '' ) continue;
            $id    = (string) ( $f['id'] ?? '' );
            $opts  = $type === 'choice' ? array_slice( array_values( array_filter( array_map( static fn( $o ) => mb_substr( sanitize_text_field( (string) $o ), 0, 80 ), (array) ( $f['options'] ?? [] ) ) ) ), 0, 20 ) : [];
            if ( $type === 'choice' && ! $opts ) continue;
            $fields[] = [
                'id'       => preg_match( '/^f[a-z0-9]{3,12}$/', $id ) ? $id : 'f' . substr( md5( $label . count( $fields ) . microtime() ), 0, 8 ),
                'type'     => $type,
                'label'    => $label,
                'options'  => $opts,
                'required' => $type !== 'heading' && ! empty( $f['required'] ),
                // yes / no: a "yes" asks for details (e.g. "Do you take medication? Which?").
                'details'  => $type === 'yesno' && ! empty( $f['details'] ),
            ];
        }
        return [
            'name'         => mb_substr( sanitize_text_field( (string) $g( 'name', '' ) ), 0, 120 ),
            'intro'        => mb_substr( sanitize_textarea_field( (string) $g( 'intro', '' ) ), 0, 2000 ),
            'fields'       => $fields,
            // 0 = every visit; else a signed form counts for this many months.
            'valid_months' => min( 36, max( 0, (int) $g( 'valid_months', 12 ) ) ),
        ];
    }

    private static function row_form( $row ): ?array {
        if ( ! $row ) return null;
        $row  = (array) $row;
        $data = json_decode( (string) $row['data'], true );
        return [ 'id' => (int) $row['id'], 'status' => (string) $row['status'], 'updated' => (string) $row['updated'] ] + self::clean_form( is_array( $data ) ? $data : [] );
    }

    public static function form( int $id ): ?array {
        return $id ? self::row_form( self::one( 'SELECT * FROM {forms} WHERE id = %d AND {T}', $id ) ) : null;
    }

    public static function forms(): array {
        return array_values( array_filter( array_map( [ __CLASS__, 'row_form' ], self::rows( "SELECT * FROM {forms} WHERE status <> 'deleted' AND {T} ORDER BY sort ASC, id ASC LIMIT 50" ) ) ) );
    }

    public static function save_form( array $in ) {
        $id  = absint( $in['id'] ?? 0 );
        $old = $id ? self::form( $id ) : null;
        if ( $id && ! $old ) return new WP_Error( 'missing', 'That form isn\'t there any more.' );
        if ( ! $id && (int) self::val( "SELECT COUNT(*) FROM {forms} WHERE status <> 'deleted' AND {T}" ) >= 50 ) return new WP_Error( 'limit', 'You can have up to 50 forms.' );
        $data = self::clean_form( $in, $old ?: [] );
        if ( $data['name'] === '' ) return new WP_Error( 'name', 'Give the form a name.' );
        if ( ! array_filter( $data['fields'], static fn( $f ) => $f['type'] !== 'heading' ) ) return new WP_Error( 'fields', 'Add at least one question or a signature.' );
        $row = [ 'status' => ( $in['status'] ?? ( $old['status'] ?? 'active' ) ) === 'off' ? 'off' : 'active', 'data' => wp_json_encode( $data ), 'updated' => self::now() ];
        if ( $id ) {
            self::upd( 'forms', $row, $id );
        } else {
            $row['created'] = self::now();
            $row['sort']    = (int) self::val( 'SELECT COALESCE(MAX(sort), 0) + 1 FROM {forms} WHERE {T}' );
            $id = self::port()->insert( 'forms', $row );
        }
        return self::form( $id );
    }

    /** Deleted forms leave services; the signed copies stay (they're the customer's record). */
    public static function delete_form( int $id ) {
        if ( ! self::form( $id ) ) return new WP_Error( 'missing', 'That form isn\'t there any more.' );
        self::upd( 'forms', [ 'status' => 'deleted', 'updated' => self::now() ], $id );
        foreach ( self::services() as $s ) {
            if ( (int) ( $s['form']['id'] ?? 0 ) === $id ) self::save_service( [ 'id' => $s['id'], 'form' => [ 'id' => 0, 'when' => 'booking' ] ] );
        }
        return true;
    }

    /** Ready-made forms the owner starts from (and edits). */
    public static function form_templates(): array {
        $l = [ __CLASS__, 'l' ];
        return [
            [
                'key' => 'health', 'name' => $l( 'Health declaration', 'הצהרת בריאות' ),
                'intro' => $l( 'Please answer honestly: it helps us treat you safely. Your answers stay private with us.', 'נבקש לענות בכנות: זה עוזר לנו לטפל בך בבטחה. התשובות נשארות אצלנו בלבד.' ),
                'valid_months' => 12,
                'fields' => [
                    [ 'type' => 'date', 'label' => $l( 'Date of birth', 'תאריך לידה' ), 'required' => true ],
                    [ 'type' => 'yesno', 'label' => $l( 'Do you have allergies (to medicine, cosmetics, latex…)?', 'יש לך רגישויות או אלרגיות (לתרופות, קוסמטיקה, לטקס…)?' ), 'required' => true, 'details' => true ],
                    [ 'type' => 'yesno', 'label' => $l( 'Do you take medication regularly?', 'האם את/ה נוטל/ת תרופות באופן קבוע?' ), 'required' => true, 'details' => true ],
                    [ 'type' => 'yesno', 'label' => $l( 'Do you have skin problems, an infection or a wound in the treated area?', 'יש לך בעיית עור, זיהום או פצע באזור הטיפול?' ), 'required' => true, 'details' => true ],
                    [ 'type' => 'yesno', 'label' => $l( 'Are you pregnant or breastfeeding?', 'האם את בהיריון או מניקה?' ), 'required' => false ],
                    [ 'type' => 'yesno', 'label' => $l( 'Do you have a medical condition we should know about (diabetes, heart, epilepsy…)?', 'יש לך מצב רפואי שכדאי שנדע עליו (סוכרת, לב, אפילפסיה…)?' ), 'required' => true, 'details' => true ],
                    [ 'type' => 'check', 'label' => $l( 'I declare that the details above are true, and I\'ll tell you if anything changes.', 'אני מצהיר/ה שהפרטים נכונים, ואעדכן אם משהו ישתנה.' ), 'required' => true ],
                    [ 'type' => 'signature', 'label' => $l( 'Signature', 'חתימה' ), 'required' => true ],
                ],
            ],
            [
                'key' => 'consent', 'name' => $l( 'Treatment consent', 'הסכמה לטיפול' ),
                'intro' => $l( 'Please read and sign before your treatment.', 'נא לקרוא ולחתום לפני הטיפול.' ),
                'valid_months' => 12,
                'fields' => [
                    [ 'type' => 'heading', 'label' => $l( 'The treatment was explained to me, including what to expect, possible side effects and how to care for it afterwards. I had the chance to ask questions.', 'הוסבר לי על הטיפול, כולל למה לצפות, תופעות לוואי אפשריות ואיך לטפל אחריו. ניתנה לי הזדמנות לשאול שאלות.' ) ],
                    [ 'type' => 'check', 'label' => $l( 'I agree to the treatment.', 'אני מסכים/ה לטיפול.' ), 'required' => true ],
                    [ 'type' => 'check', 'label' => $l( 'You may take before and after photos for my file (never shared without my OK).', 'אפשר לצלם תמונות לפני ואחרי לתיק שלי (לא יפורסמו בלי אישורי).' ), 'required' => false ],
                    [ 'type' => 'signature', 'label' => $l( 'Signature', 'חתימה' ), 'required' => true ],
                ],
            ],
            [
                'key' => 'intake', 'name' => $l( 'A few questions before we meet', 'כמה שאלות לפני שנפגשים' ),
                'intro' => $l( 'This helps us get ready for you.', 'זה עוזר לנו להתכונן אלייך.' ),
                'valid_months' => 0,
                'fields' => [
                    [ 'type' => 'textarea', 'label' => $l( 'What would you like to get out of this visit?', 'מה היית רוצה לקבל מהפגישה?' ), 'required' => true ],
                    [ 'type' => 'choice', 'label' => $l( 'Is this your first time?', 'זו הפעם הראשונה?' ), 'options' => [ $l( 'Yes', 'כן' ), $l( 'No', 'לא' ) ], 'required' => false ],
                    [ 'type' => 'text', 'label' => $l( 'Anything else we should know?', 'משהו נוסף שכדאי שנדע?' ), 'required' => false ],
                ],
            ],
        ];
    }

    /** What the customer sees (no ids of others, nothing private). */
    public static function public_form( array $f ): array {
        return [ 'id' => (int) $f['id'], 'name' => $f['name'], 'intro' => $f['intro'], 'fields' => $f['fields'], 'valid_months' => (int) $f['valid_months'] ];
    }

    /** The service's form when it has a live one: [ form, when ] or null. */
    public static function service_form( ?array $svc ): ?array {
        $id = (int) ( $svc['form']['id'] ?? 0 );
        if ( ! $id ) return null;
        $f = self::form( $id );
        return $f && $f['status'] === 'active' ? [ $f, (string) ( $svc['form']['when'] ?? 'booking' ) ] : null;
    }

    /** The newest still-valid signed copy of a form for this person (or this booking when it counts per visit). */
    private static function signed_valid( array $f, string $email, string $phone, int $booking_id = 0 ): ?array {
        if ( (int) $f['valid_months'] === 0 ) {
            return $booking_id ? self::one( "SELECT * FROM {signed} WHERE form_id = %d AND booking_id = %d AND status = 'signed' AND {T} ORDER BY id DESC LIMIT 1", (int) $f['id'], $booking_id ) : null;
        }
        $email = strtolower( trim( $email ) );
        if ( $email === '' && $phone === '' ) return null;
        return self::one(
            "SELECT * FROM {signed} WHERE form_id = %d AND status = 'signed' AND expires_utc > %s AND (" . ( $email !== '' ? 'email = %s' : '1=0' ) . ' OR ' . ( $phone !== '' ? 'phone = %s' : '1=0' ) . ') AND {T} ORDER BY id DESC LIMIT 1',
            ...array_merge( [ (int) $f['id'], self::now() ], $email !== '' ? [ $email ] : [], $phone !== '' ? [ $phone ] : [] )
        );
    }

    /** Does this booking still need its form? → [ form, when, signed? ] or null when the service has none. */
    public static function form_state( array $b ): ?array {
        $sf = self::service_form( self::service( (int) $b['service_id'] ) );
        if ( ! $sf ) return null;
        [ $f, $when ] = $sf;
        $done = self::signed_valid( $f, (string) $b['email'], self::digits( (string) $b['phone'] ), (int) $b['id'] );
        return [ 'form' => $f, 'when' => $when, 'signed' => $done ];
    }

    private static function digits( string $phone ): string {
        $d = preg_replace( '/\D/', '', $phone );
        return strlen( $d ) >= 6 ? $d : '';
    }

    /** The customer's answers checked against the form → [ answers, signature ] or a WP_Error. */
    private static function form_answers( array $f, $in ) {
        $in      = is_array( $in ) ? $in : [];
        $given   = is_array( $in['answers'] ?? null ) ? $in['answers'] : [];
        $answers = [];
        $sig     = '';
        foreach ( $f['fields'] as $q ) {
            if ( $q['type'] === 'heading' ) continue;
            $v = $given[ $q['id'] ] ?? '';
            if ( $q['type'] === 'signature' ) {
                $data = (string) ( $in['signature'] ?? '' );
                if ( $data !== '' ) {
                    $ok  = preg_match( '#^data:image/png;base64,([A-Za-z0-9+/=]+)$#', $data, $m ) && strlen( $data ) <= 400000;
                    $raw = $ok ? base64_decode( $m[1], true ) : false;
                    if ( ! $raw || substr( $raw, 0, 8 ) !== "\x89PNG\r\n\x1a\n" || strlen( $raw ) < 200 ) return new WP_Error( 'signature', self::l( 'The signature didn\'t come through. Please sign again.', 'החתימה לא התקבלה. אפשר לחתום שוב.' ), [ 'status' => 400 ] );
                    $sig = $data;
                }
                if ( $q['required'] && $sig === '' ) return new WP_Error( 'signature', self::l( 'Please sign the form.', 'צריך לחתום על הטופס.' ), [ 'status' => 400 ] );
                continue;
            }
            $detail = '';
            if ( $q['type'] === 'check' ) {
                $v = ! empty( $v ) ? 'yes' : '';
            } elseif ( $q['type'] === 'yesno' ) {
                $v = in_array( $v, [ 'yes', 'no' ], true ) ? $v : '';
                if ( $v === 'yes' && $q['details'] ) $detail = mb_substr( sanitize_textarea_field( (string) ( $given[ $q['id'] . '_details' ] ?? '' ) ), 0, 1000 );
            } elseif ( $q['type'] === 'date' ) {
                $v = preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $v ) ? (string) $v : '';
            } elseif ( $q['type'] === 'choice' ) {
                $v = in_array( (string) $v, $q['options'], true ) ? (string) $v : '';
            } else {
                $v = $q['type'] === 'textarea' ? mb_substr( sanitize_textarea_field( (string) $v ), 0, 3000 ) : mb_substr( sanitize_text_field( (string) $v ), 0, 300 );
            }
            if ( $q['required'] && $v === '' ) return new WP_Error( 'answer', sprintf( self::l( 'Please answer "%s".', 'צריך לענות על "%s".' ), mb_substr( $q['label'], 0, 80 ) ), [ 'status' => 400 ] );
            $answers[] = [ 'id' => $q['id'], 'type' => $q['type'], 'label' => $q['label'], 'value' => $v, 'details' => $detail ];
        }
        return [ $answers, $sig ];
    }

    /** Signs a form for a booking (at booking or from the booking page). → the signed row id or a WP_Error. */
    public static function form_sign( array $f, array $b, $in ) {
        $got = self::form_answers( $f, $in );
        if ( is_wp_error( $got ) ) return $got;
        [ $answers, $sig ] = $got;
        $months = (int) $f['valid_months'];
        $id = self::port()->insert( 'signed', [
            'form_id' => (int) $f['id'], 'booking_id' => (int) $b['id'], 'form_name' => mb_substr( $f['name'], 0, 120 ),
            'name' => mb_substr( (string) $b['name'], 0, 190 ), 'email' => strtolower( (string) $b['email'] ), 'phone' => self::digits( (string) $b['phone'] ),
            'answers' => wp_json_encode( [ 'intro' => $f['intro'], 'items' => $answers ] ), 'signature' => $sig,
            'lang' => mb_substr( (string) self::port()->profile( 'lang' ), 0, 8 ), 'ip_hash' => self::ip_hash(), 'status' => 'signed',
            'expires_utc' => $months ? self::sql_time( strtotime( '+' . $months . ' months' ) ) : null,
            'created' => self::now(),
        ] );
        if ( ! $id ) return new WP_Error( 'save', self::l( 'Something went wrong. Please try again.', 'משהו השתבש. אפשר לנסות שוב.' ), [ 'status' => 500 ] );
        self::log( (int) $b['id'], 'form_signed', $f['name'] );
        return $id;
    }

    /** One signed copy for the owner ($full: with the signature picture). */
    public static function signed_view( array $r, bool $full = false ): array {
        $a = json_decode( (string) $r['answers'], true );
        return [
            'id' => (int) $r['id'], 'form_id' => (int) $r['form_id'], 'form' => (string) $r['form_name'], 'booking_id' => (int) $r['booking_id'],
            'name' => (string) $r['name'], 'email' => (string) $r['email'], 'phone' => (string) $r['phone'],
            'signed' => gmdate( 'c', self::ts( $r['created'] ) ), 'signed_local' => self::fmt( 'Y-m-d H:i', self::ts( $r['created'] ) ),
            'expires' => $r['expires_utc'] ? gmdate( 'c', self::ts( $r['expires_utc'] ) ) : '', 'valid' => ! $r['expires_utc'] || self::ts( $r['expires_utc'] ) > time(),
            'has_signature' => (string) $r['signature'] !== '',
        ] + ( $full ? [ 'intro' => (string) ( $a['intro'] ?? '' ), 'items' => (array) ( $a['items'] ?? [] ), 'signature' => (string) $r['signature'] ] : [] );
    }

    /** Owner: signed copies of a booking, or a person's (email / phone). */
    public static function signed_list( array $p ): array {
        $bid   = absint( $p['booking_id'] ?? 0 );
        $email = strtolower( sanitize_email( (string) ( $p['email'] ?? '' ) ) );
        $phone = self::digits( (string) ( $p['phone'] ?? '' ) );
        if ( $bid ) {
            $b = self::booking( $bid );
            if ( ! $b ) return [ 'items' => [] ];
            $email = $email ?: strtolower( (string) $b['email'] );
            $phone = $phone ?: self::digits( (string) $b['phone'] );
        }
        if ( $email === '' && $phone === '' && ! $bid ) return [ 'items' => [] ];
        $rows = self::rows(
            "SELECT * FROM {signed} WHERE status = 'signed' AND (booking_id = %d" . ( $email !== '' ? ' OR email = %s' : '' ) . ( $phone !== '' ? ' OR phone = %s' : '' ) . ') AND {T} ORDER BY id DESC LIMIT 50',
            ...array_merge( [ $bid ?: -1 ], $email !== '' ? [ $email ] : [], $phone !== '' ? [ $phone ] : [] )
        );
        return [ 'items' => array_map( static fn( $r ) => self::signed_view( $r ), $rows ) ];
    }

    public static function forms_state(): array {
        $counts = [];
        foreach ( self::rows( "SELECT form_id, COUNT(*) AS n FROM {signed} WHERE status = 'signed' AND {T} GROUP BY form_id" ) as $r ) $counts[ (int) $r['form_id'] ] = (int) $r['n'];
        $used = [];
        foreach ( self::services() as $s ) {
            $fid = (int) ( $s['form']['id'] ?? 0 );
            if ( $fid ) $used[ $fid ][] = $s['name'];
        }
        return [
            'forms' => array_map( static fn( $f ) => $f + [ 'signed' => $counts[ $f['id'] ] ?? 0, 'services' => $used[ $f['id'] ] ?? [] ], self::forms() ),
            'templates' => self::form_templates(),
        ];
    }

    /* ================= people ================= */

    /** The person behind an email (else a phone): their row, or null. */
    public static function person( string $email, string $phone = '' ): ?array {
        $email = strtolower( trim( $email ) );
        $phone = self::digits( $phone );
        if ( $email !== '' ) {
            $r = self::one( 'SELECT * FROM {people} WHERE email = %s AND {T} LIMIT 1', $email );
            if ( $r ) return $r;
        }
        return $phone !== '' ? self::one( "SELECT * FROM {people} WHERE email = '' AND phone = %s AND {T} LIMIT 1", $phone ) : null;
    }

    /** Adds or updates a person; $set: birthday, care_ok, optout, noshow_base, sent. → the row. */
    public static function person_touch( string $email, string $phone, string $name, array $set = [] ): ?array {
        $email = strtolower( trim( $email ) );
        $phone = self::digits( $phone );
        if ( $email === '' && $phone === '' ) return null;
        $p   = self::person( $email, $phone );
        // Another number in a later booking: the agreement to SMS was for the old one.
        if ( $p && $phone !== '' && (string) $p['phone'] !== '' && substr( $phone, -9 ) !== substr( (string) $p['phone'], -9 ) ) self::news_drop_sms( $p, 'phone' );
        $row = [ 'updated' => self::now() ];
        if ( $name !== '' ) $row['name'] = mb_substr( $name, 0, 190 );
        if ( $phone !== '' ) $row['phone'] = $phone;
        foreach ( [ 'birthday', 'care_ok', 'optout', 'noshow_base' ] as $k ) {
            if ( array_key_exists( $k, $set ) ) $row[ $k ] = $set[ $k ];
        }
        if ( array_key_exists( 'sent', $set ) ) $row['sent'] = wp_json_encode( $set['sent'] );
        if ( $p ) {
            self::upd( 'people', $row, (int) $p['id'] );
            return self::one( 'SELECT * FROM {people} WHERE id = %d AND {T}', (int) $p['id'] );
        }
        $id = self::port()->insert( 'people', $row + [ 'email' => $email, 'phone' => $phone, 'name' => mb_substr( $name, 0, 190 ), 'birthday' => '', 'care_ok' => 0, 'optout' => 0, 'noshow_base' => 0, 'sent' => '{}', 'created' => self::now() ] );
        return $id ? self::one( 'SELECT * FROM {people} WHERE id = %d AND {T}', $id ) : null;
    }

    /** "MM-DD" from "YYYY-MM-DD" / "MM-DD" / "DD/MM" (else ''). */
    public static function clean_birthday( $v ): string {
        $v = trim( (string) $v );
        if ( preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m ) ) { $mo = (int) $m[2]; $d = (int) $m[3]; }
        elseif ( preg_match( '/^(\d{2})-(\d{2})$/', $v, $m ) ) { $mo = (int) $m[1]; $d = (int) $m[2]; }
        else return '';
        return checkdate( $mo, $d, 2000 ) ? sprintf( '%02d-%02d', $mo, $d ) : '';
    }

    private static function sent_of( ?array $p ): array {
        $s = $p ? json_decode( (string) ( $p['sent'] ?? '' ), true ) : null;
        return is_array( $s ) ? $s : [];
    }

    /** No-shows of this person here (the owner can forgive: the count starts again). */
    public static function noshow_count( string $email, string $phone = '' ): int {
        $email = strtolower( trim( $email ) );
        $phone = trim( $phone );
        if ( $email === '' && $phone === '' ) return 0;
        $n = (int) self::val(
            "SELECT COUNT(*) FROM {bookings} WHERE status = 'noshow' AND (" . ( $email !== '' ? 'LOWER(email) = %s' : '1=0' ) . ' OR ' . ( $phone !== '' ? 'phone = %s' : '1=0' ) . ') AND {T}',
            ...array_merge( $email !== '' ? [ $email ] : [], $phone !== '' ? [ $phone ] : [] )
        );
        $p = self::person( $email, $phone );
        return max( 0, $n - (int) ( $p['noshow_base'] ?? 0 ) );
    }

    /** The owner's view of a person: no-shows, birthday, messages, signed forms. */
    public static function person_view( array $p ): array {
        $email = strtolower( sanitize_email( (string) ( $p['email'] ?? '' ) ) );
        $phone = mb_substr( preg_replace( '/[^0-9+\-\s()]/', '', (string) ( $p['phone'] ?? '' ) ), 0, 40 );
        $row   = self::person( $email, $phone );
        $s     = self::settings()['noshow'];
        $n     = self::noshow_count( $email, $phone );
        return [
            'email' => $email, 'phone' => $phone, 'known' => (bool) $row,
            'noshows' => $n, 'noshow_rule' => $s['on'] && $n >= $s['after'] ? $s['action'] : '',
            'birthday' => (string) ( $row['birthday'] ?? '' ), 'care_ok' => ! empty( $row['care_ok'] ), 'optout' => ! empty( $row['optout'] ),
            'news' => self::news_view( $row ),
            'forms' => self::signed_list( [ 'email' => $email, 'phone' => $phone ] )['items'],
        ];
    }

    /**
     * Owner: birthday, forgive no-shows, and updates: news_add { how, agreed, note } (an agreement in writing or in a
     * recorded call), news_off (take them off), news_stop (they asked the business to stop).
     */
    public static function person_save( array $p ) {
        $email = strtolower( sanitize_email( (string) ( $p['email'] ?? '' ) ) );
        $phone = (string) ( $p['phone'] ?? '' );
        if ( $email === '' && self::digits( $phone ) === '' ) return new WP_Error( 'who', 'This customer has no email or phone.' );
        $set = [];
        if ( array_key_exists( 'birthday', $p ) ) $set['birthday'] = self::clean_birthday( $p['birthday'] );
        $name = mb_substr( sanitize_text_field( (string) ( $p['name'] ?? '' ) ), 0, 190 );
        $by   = mb_substr( sanitize_text_field( (string) ( $p['_by'] ?? '' ) ), 0, 120 );
        // An agreement needs how and when, and someone who stopped can only come back by themselves (1.5.0).
        if ( ! empty( $p['care_ok'] ) || ( array_key_exists( 'optout', $p ) && empty( $p['optout'] ) ) ) {
            return new WP_Error( 'consent', self::l( 'Add them under News and offers on their card: how they agreed, and when.', 'אפשר להוסיף בכרטיס הלקוח, תחת "חדשות ומבצעים": איך הגיעה ההסכמה ומתי.' ), [ 'status' => 409 ] );
        }
        if ( is_array( $p['news_add'] ?? null ) ) {
            $done = self::news_mark( $email, $phone, $name, [ '_by' => $by ] + $p['news_add'] );
            if ( is_wp_error( $done ) ) return $done;
        }
        if ( ! empty( $p['news_stop'] ) || ! empty( $p['optout'] ) ) {
            $row = self::person_touch( $email, $phone, $name );
            if ( $row ) self::news_stop( $row, 'owner' );
        } elseif ( ! empty( $p['news_off'] ) || array_key_exists( 'care_ok', $p ) ) {
            $row = self::person( $email, $phone );
            if ( $row && empty( $row['optout'] ) ) self::news_remove( $row, $by );
        }
        if ( ! empty( $p['forgive'] ) ) {
            $all = (int) self::val( "SELECT COUNT(*) FROM {bookings} WHERE status = 'noshow' AND (" . ( $email !== '' ? 'LOWER(email) = %s' : '1=0' ) . ' OR ' . ( trim( $phone ) !== '' ? 'phone = %s' : '1=0' ) . ') AND {T}', ...array_merge( $email !== '' ? [ $email ] : [], trim( $phone ) !== '' ? [ trim( $phone ) ] : [] ) );
            $set['noshow_base'] = $all;
        }
        self::person_touch( $email, $phone, $name, $set );
        return self::person_view( [ 'email' => $email, 'phone' => $phone ] );
    }

    /* ================= settings: come back, no-shows ================= */

    const CARE = [ 'again', 'birthday', 'winback', 'review' ];

    private static function clean_care( $c ): array {
        $c   = is_array( $c ) ? $c : [];
        $one = static function ( $x ) {
            $x = is_array( $x ) ? $x : [];
            return [ 'on' => ! empty( $x['on'] ), 'channel' => in_array( $x['channel'] ?? '', [ 'email', 'sms', 'both' ], true ) ? $x['channel'] : 'email' ];
        };
        $texts = [];
        foreach ( self::CARE as $k ) {
            $t = mb_substr( sanitize_textarea_field( (string) ( $c['texts'][ $k ] ?? '' ) ), 0, 600 );
            $texts[ $k ] = trim( $t ) !== '' ? $t : self::care_text( $k );
        }
        $url = esc_url_raw( (string) ( $c['review']['url'] ?? '' ), [ 'https' ] );
        return [
            'again'    => $one( $c['again'] ?? [] ) + [ 'weeks' => min( 52, max( 1, (int) ( $c['again']['weeks'] ?? 6 ) ) ) ],
            'birthday' => $one( $c['birthday'] ?? [] ) + [ 'ask' => ! isset( $c['birthday']['ask'] ) || ! empty( $c['birthday']['ask'] ) ],
            'winback'  => $one( $c['winback'] ?? [] ) + [ 'months' => in_array( (int) ( $c['winback']['months'] ?? 3 ), [ 2, 3, 4, 6, 9, 12 ], true ) ? (int) ( $c['winback']['months'] ?? 3 ) : 3 ],
            'review'   => $one( $c['review'] ?? [] ) + [ 'url' => mb_substr( $url, 0, 500 ), 'hours' => in_array( (int) ( $c['review']['hours'] ?? 3 ), [ 1, 3, 24, 48 ], true ) ? (int) ( $c['review']['hours'] ?? 3 ) : 3 ],
            'texts'    => $texts,
        ];
    }

    /** The ready-made texts ({first_name} {service} {store} {link}). */
    public static function care_text( string $k ): string {
        switch ( $k ) {
            case 'again':    return self::l( 'Hi {first_name}, it\'s been a while since your {service} at {store}. Want to book the next one? {link}', 'היי {first_name}, עבר קצת זמן מאז ה{service} שלך ב{store}. רוצה לקבוע את הבא? {link}' );
            case 'birthday': return self::l( 'Happy birthday, {first_name}! Everyone at {store} wishes you a wonderful year. {link}', 'יום הולדת שמח, {first_name}! כולנו ב{store} מאחלים לך שנה נפלאה. {link}' );
            case 'winback':  return self::l( 'Hi {first_name}, we miss you at {store}! Book a time that suits you: {link}', 'היי {first_name}, מתגעגעים אלייך ב{store}! אפשר לקבוע זמן שנוח לך: {link}' );
            case 'review':   return self::l( 'Hi {first_name}, thank you for coming to {store}! Would you leave us a short review? {link}', 'היי {first_name}, תודה שהגעת ל{store}! נשמח אם תשאיר/י לנו ביקורת קצרה: {link}' );
        }
        return '';
    }

    private static function clean_noshow( $n ): array {
        $n = is_array( $n ) ? $n : [];
        return [
            'on'      => ! empty( $n['on'] ),
            'after'   => min( 5, max( 1, (int) ( $n['after'] ?? 2 ) ) ),
            'action'  => in_array( $n['action'] ?? '', [ 'deposit', 'full', 'block' ], true ) ? $n['action'] : 'deposit',
            'percent' => min( 100, max( 10, (int) ( $n['percent'] ?? 50 ) ) ),
            // Shown to customers before they book, e.g. "Missed bookings may be charged ₪50".
            'note'    => mb_substr( sanitize_text_field( (string) ( $n['note'] ?? '' ) ), 0, 300 ),
        ];
    }

    /* ================= before a booking goes through ================= */

    /**
     * The checks a customer's booking passes before it is confirmed or paid (stores' details / book, the
     * platform's too): no-show rule, the form asked at booking, birthday and "news" consent. $b: the held
     * booking (its details saved), $in: what the booking page sent. → true or a WP_Error (codes noshow_block,
     * noshow_pay, form_needed: data { status, form }).
     */
    public static function before_book( array $b, array $svc, array $in, bool $paying_with_pass = false ) {
        $email = (string) $b['email'];
        $phone = (string) $b['phone'];
        // 1. No-shows.
        $rule = self::settings()['noshow'];
        if ( $rule['on'] && self::noshow_count( $email, $phone ) >= $rule['after'] ) {
            $contact = (array) self::port()->profile( 'contact' );
            $how     = trim( implode( ' · ', array_filter( [ (string) ( $contact['phone'] ?? '' ), (string) ( $contact['email'] ?? '' ) ] ) ) );
            $call    = self::l( 'Please contact us to book', 'כדי לקבוע אפשר ליצור איתנו קשר' ) . ( $how !== '' ? ': ' . $how : '.' );
            if ( $rule['action'] === 'block' ) {
                return new WP_Error( 'noshow_block', self::l( 'Online booking isn\'t open for you because of missed bookings. ', 'קביעה באתר לא פתוחה עבורך בגלל תורים שהוחמצו. ' ) . $call, [ 'status' => 403 ] );
            }
            if ( ! $paying_with_pass ) {
                $price = (float) $b['price'];
                $need  = $rule['action'] === 'full' ? $price : round( $price * $rule['percent'] / 100, (int) self::port()->profile( 'decimals' ) );
                if ( $need > (float) $b['due_now'] + 0.004 ) {
                    if ( method_exists( self::port(), 'can_charge' ) && self::port()->can_charge() && $need > 0 ) {
                        self::upd( 'bookings', [ 'due_now' => $need, 'updated' => self::now() ], (int) $b['id'] );
                        self::log( (int) $b['id'], 'noshow_pay', (string) $need );
                    } elseif ( $need > 0 ) {
                        return new WP_Error( 'noshow_pay', self::l( 'Because of missed bookings, this booking needs a payment we can\'t take online. ', 'בגלל תורים שהוחמצו, התור הזה דורש תשלום שאי אפשר לקבל באתר. ' ) . $call, [ 'status' => 403 ] );
                    }
                }
            }
        }
        // 2. The form asked at booking.
        $sf = self::service_form( $svc );
        if ( $sf && $sf[1] === 'booking' && ! self::signed_valid( $sf[0], $email, self::digits( $phone ), (int) $b['id'] ) ) {
            if ( ! is_array( $in['form'] ?? null ) ) {
                return new WP_Error( 'form_needed', self::l( 'Please fill in this form to book.', 'כדי לקבוע צריך למלא את הטופס.' ), [ 'status' => 409, 'form' => self::public_form( $sf[0] ) ] );
            }
            $signed = self::form_sign( $sf[0], self::booking( (int) $b['id'] ) ?: $b, $in['form'] );
            if ( is_wp_error( $signed ) ) {
                $data = (array) $signed->get_error_data();
                return new WP_Error( $signed->get_error_code(), $signed->get_error_message(), $data + [ 'form' => self::public_form( $sf[0] ) ] );
            }
        }
        // 3. Birthday and "send me news" (only when the owner asks for them).
        $care = self::settings()['care'];
        $set  = [];
        $bday = $care['birthday']['on'] && $care['birthday']['ask'] ? self::clean_birthday( $in['birthday'] ?? '' ) : '';
        if ( $bday !== '' ) $set['birthday'] = $bday;
        if ( ! empty( $in['care_ok'] ) && ( $care['birthday']['on'] || $care['winback']['on'] ) ) $set['care_ok'] = 1;
        self::person_touch( $email, $phone, (string) $b['name'], $set );
        // News and offers: the box was ticked (the sentence saved is the one this server shows for that language).
        if ( ! empty( $in['news'] ) && self::news_box()['show'] ) {
            $lang = (string) ( $in['lang'] ?? '' );
            self::news_join( $email, $phone, (string) $b['name'], [ 'src' => 'booking', 'booking' => (int) $b['id'], 'lang' => $lang, 'text' => self::news_text( $lang ), 'birthday' => $care['birthday']['on'] ] );
        }
        return true;
    }

    /** A WP_Error from before_book as a body for the booking page: { code, message, form? }. */
    public static function gate_body( WP_Error $e ): array {
        $data = (array) $e->get_error_data();
        return [ 'code' => 'bk_' . $e->get_error_code(), 'message' => $e->get_error_message() ] + ( isset( $data['form'] ) ? [ 'form' => $data['form'] ] : [] );
    }

    /* ================= what customers see ================= */

    /** The rules shown before booking: cancel / move, refunds, no-shows. */
    public static function policy( array $svc ): array {
        $s     = self::settings();
        $hours = array_key_exists( 'cancel_hours', $svc['rules'] ) ? (int) $svc['rules']['cancel_hours'] : (int) $s['rules']['cancel_hours'];
        $moves = (int) $s['rules']['moves'];
        $out   = [];
        $what  = $moves > 0 ? self::l( 'cancel or move', 'לבטל או להזיז' ) : self::l( 'cancel', 'לבטל' );
        $out[] = $hours > 0
            ? sprintf( self::l( 'You can %1$s online up to %2$d hours before. Later, please contact us.', 'אפשר %1$s באתר עד %2$d שעות לפני. אחר כך, צריך ליצור איתנו קשר.' ), $what, $hours )
            : sprintf( self::l( 'You can %s online until the start.', 'אפשר %s באתר עד תחילת התור.' ), $what );
        if ( in_array( $svc['pay'], [ 'full', 'deposit' ], true ) ) {
            $refund = array_key_exists( 'refund', $svc['rules'] ) ? $svc['rules']['refund'] : $s['rules']['refund'];
            $out[]  = $refund === 'full'
                ? self::l( 'Cancel in time and your payment is refunded.', 'ביטול בזמן: התשלום מוחזר.' )
                : ( $svc['pay'] === 'deposit' ? self::l( 'The deposit isn\'t refunded when you cancel.', 'המקדמה לא מוחזרת בביטול.' ) : self::l( 'The payment isn\'t refunded when you cancel.', 'התשלום לא מוחזר בביטול.' ) );
        }
        $n = $s['noshow'];
        if ( $n['note'] !== '' ) $out[] = $n['note'];
        if ( $n['on'] && (int) $n['after'] === 1 ) {
            $out[] = $n['action'] === 'block'
                ? self::l( 'After a missed booking, booking online closes.', 'אחרי תור שהוחמץ, הקביעה באתר נסגרת.' )
                : ( $n['action'] === 'full' ? self::l( 'After a missed booking, online bookings are paid in full when booking.', 'אחרי תור שהוחמץ, תורים באתר משולמים במלואם בזמן הקביעה.' ) : self::l( 'After a missed booking, online bookings need a deposit.', 'אחרי תור שהוחמץ, תורים באתר דורשים מקדמה.' ) );
        } elseif ( $n['on'] ) {
            $out[] = sprintf(
                $n['action'] === 'block'
                    ? self::l( 'After %d missed bookings, booking online closes.', 'אחרי %d תורים שהוחמצו, הקביעה באתר נסגרת.' )
                    : ( $n['action'] === 'full' ? self::l( 'After %d missed bookings, online bookings are paid in full when booking.', 'אחרי %d תורים שהוחמצו, תורים באתר משולמים במלואם בזמן הקביעה.' ) : self::l( 'After %d missed bookings, online bookings need a deposit.', 'אחרי %d תורים שהוחמצו, תורים באתר דורשים מקדמה.' ) ),
                $n['after']
            );
        }
        return $out;
    }

    /** The booking page's extras: the form (when it still waits), the messages switch. */
    public static function shopper_care( array $b ): array {
        $fs   = self::form_state( $b );
        $p    = self::person( (string) $b['email'], (string) $b['phone'] );
        $care = self::settings()['care'];
        $any  = false;
        foreach ( self::CARE as $k ) $any = $any || $care[ $k ]['on'];
        return [
            'form' => $fs ? [
                'name' => $fs['form']['name'], 'when' => $fs['when'], 'done' => (bool) $fs['signed'],
                'fields' => $fs['signed'] ? null : self::public_form( $fs['form'] ),
            ] : null,
            'care' => [ 'any' => $any || ! empty( $p['optout'] ), 'stopped' => ! empty( $p['optout'] ) ],
            'news' => self::news_box() + [ 'on' => self::news_state( $p ) === 'yes' ],
            'note' => (string) ( self::service( (int) $b['service_id'] )['customer_note'] ?? '' ),
        ];
    }

    /** The booking page: sign the form, stop / start the messages. → true or a WP_Error. */
    public static function shopper_care_act( array $b, string $action, array $in ) {
        if ( $action === 'form' ) {
            $fs = self::form_state( $b );
            if ( ! $fs ) return new WP_Error( 'form', self::l( 'There\'s no form for this booking.', 'אין טופס לתור הזה.' ), [ 'status' => 404 ] );
            if ( $fs['signed'] ) return true;
            if ( in_array( $b['status'], [ 'cancelled', 'expired' ], true ) ) return new WP_Error( 'status', self::l( 'This booking was cancelled.', 'התור הזה בוטל.' ), [ 'status' => 409 ] );
            $done = self::form_sign( $fs['form'], $b, is_array( $in['form'] ?? null ) ? $in['form'] : [] );
            return is_wp_error( $done ) ? $done : true;
        }
        // News and offers: their own switch on the booking page. "optin" (older pages, no sentence shown) only ends a stop.
        if ( in_array( $action, [ 'optout', 'optin', 'news_on' ], true ) ) {
            $p = self::person_touch( (string) $b['email'], (string) $b['phone'], (string) $b['name'], $action === 'optin' ? [ 'optout' => 0 ] : [] );
            if ( $p && $action === 'optout' ) self::news_stop( $p, 'manage' );
            if ( $action === 'news_on' ) {
                $lang = (string) ( $in['lang'] ?? '' );
                self::news_join( (string) $b['email'], (string) $b['phone'], (string) $b['name'], [ 'src' => 'manage', 'booking' => (int) $b['id'], 'lang' => $lang, 'text' => self::news_text( $lang ), 'birthday' => self::settings()['care']['birthday']['on'] ] );
            }
            self::log( (int) $b['id'], $action );
            return true;
        }
        return new WP_Error( 'action', 'Unknown action.', [ 'status' => 400 ] );
    }

    /** The booking link and one per service (Book buttons). */
    public static function book_links(): array {
        $path = self::settings()['waitlist']['path'];
        $base = self::front() . ( $path === '/' ? '/' : $path );
        $sep  = strpos( $base, '?' ) === false ? '?' : '&';
        $out  = [];
        foreach ( self::services( true ) as $s ) {
            $out[] = [ 'id' => (int) $s['id'], 'name' => $s['name'], 'url' => $base . $sep . 'service=' . (int) $s['id'] . '#book', 'hidden' => $s['status'] === 'hidden' ];
        }
        return [ 'book' => self::front() !== '' ? $base : '', 'services' => $out ];
    }

    /* ================= the email card ================= */

    /** Card rows: the note for the customer, the form still to fill in (the email links to the booking page). */
    private static function care_rows( array $b ): array {
        $rows = [];
        if ( ! in_array( $b['status'], [ 'confirmed', 'pending', 'requested' ], true ) ) return $rows;
        $svc = self::service( (int) $b['service_id'] );
        if ( $svc && ( $svc['customer_note'] ?? '' ) !== '' ) $rows[] = [ 'kind' => 'note', 'k' => self::l( 'Before you come', 'לפני שמגיעים' ), 'v' => (string) $svc['customer_note'] ];
        $fs = self::form_state( $b );
        if ( $fs && ! $fs['signed'] && is_email( (string) $b['email'] ) ) {
            $rows[] = [ 'kind' => 'form', 'k' => self::l( 'Please fill in', 'נא למלא' ), 'v' => $fs['form']['name'], 'link' => true, 'href' => self::manage_url( $b ) . '&form=1' ];
        }
        return $rows;
    }

    /* ================= the clock: come-back messages ================= */

    private static function care_on(): bool {
        $c = self::settings()['care'];
        foreach ( self::CARE as $k ) if ( $c[ $k ]['on'] ) return true;
        return false;
    }

    /** When the come-back messages run next (unix), or 0. Once a day from 10:00 in the business's time. */
    private static function care_due(): int {
        if ( ! self::care_on() ) return 0;
        $next = (int) self::port()->cache_get( 'care_next' );
        return $next ?: time();
    }

    private static function care_tick( float $until ): void {
        if ( ! self::care_on() ) return;
        $next = (int) self::port()->cache_get( 'care_next' );
        if ( $next && $next > time() ) return;
        $local = ( new DateTimeImmutable( 'now', self::tz() ) );
        // Daytime only (a test may widen it).
        [ $from, $to ] = (array) apply_filters( 'openly_bk_care_hours', [ 10, 20 ] ) + [ 10, 20 ];
        if ( (int) $local->format( 'G' ) < (int) $from || (int) $local->format( 'G' ) >= (int) $to ) {
            // Only during the day; the next run is tomorrow (or today) at 10:00.
            $at = $local->setTime( 10, 0 );
            if ( $at <= $local ) $at = $at->modify( '+1 day' );
            self::port()->cache_set( 'care_next', $at->getTimestamp(), 2 * DAY_IN_SECONDS );
            return;
        }
        $budget = 40;
        $c      = self::settings()['care'];
        if ( $c['review']['on'] && $c['review']['url'] !== '' ) $budget = self::care_review( $c, $budget, $until );
        if ( $c['again']['on'] ) $budget = self::care_again( $c, $budget, $until );
        if ( $c['birthday']['on'] ) $budget = self::care_birthday( $c, $budget, $until, $local );
        if ( $c['winback']['on'] ) $budget = self::care_winback( $c, $budget, $until );
        // More waiting (the budget ran out): another round in 15 minutes; else tomorrow at 10:00. Review requests
        // follow visits through the day: every hour.
        $soon = $budget <= 0 || microtime( true ) > $until;
        $at   = $soon ? time() + 15 * MINUTE_IN_SECONDS : ( $c['review']['on'] ? time() + HOUR_IN_SECONDS : $local->setTime( 10, 0 )->modify( '+1 day' )->getTimestamp() );
        self::port()->cache_set( 'care_next', $at, 2 * DAY_IN_SECONDS );
    }

    /** Marks a booking's come-back flag once (two runs never send twice). */
    private static function care_mark( array $b, string $flag ): bool {
        $old = (string) ( $b['care'] ?? '' );
        if ( strpos( $old, $flag ) !== false ) return false;
        return (bool) self::run( 'UPDATE {bookings} SET care = %s WHERE id = %d AND care = %s AND {T}', $old . $flag, (int) $b['id'], $old );
    }

    private static function care_review( array $c, int $budget, float $until ): int {
        $h    = (int) $c['review']['hours'];
        $rows = self::rows( "SELECT * FROM {bookings} WHERE status IN ('done','confirmed') AND email <> '' AND end_utc <= %s AND end_utc >= %s AND care NOT LIKE %s AND {T} ORDER BY end_utc LIMIT 60", self::sql_time( time() - $h * HOUR_IN_SECONDS ), self::sql_time( time() - $h * HOUR_IN_SECONDS - 2 * DAY_IN_SECONDS ), '%r%' );
        foreach ( $rows as $b ) {
            if ( $budget <= 0 || microtime( true ) > $until ) break;
            if ( ! self::care_mark( $b, 'r' ) ) continue;
            $p = self::person( (string) $b['email'], (string) $b['phone'] );
            // Once per person: regular customers aren't asked after every visit.
            if ( ! empty( $p['optout'] ) || ! empty( self::sent_of( $p )['review'] ) ) continue;
            if ( self::care_send( 'review', $b, $c ) ) {
                $budget--;
                self::person_touch( (string) $b['email'], (string) $b['phone'], (string) $b['name'], [ 'sent' => [ 'review' => time() ] + self::sent_of( $p ) ] );
            }
        }
        return $budget;
    }

    private static function care_again( array $c, int $budget, float $until ): int {
        foreach ( self::services() as $svc ) {
            $weeks = (int) ( $svc['again_weeks'] ?? -1 );
            $weeks = $weeks < 0 ? (int) $c['again']['weeks'] : $weeks;
            if ( $weeks <= 0 || $svc['status'] === 'off' ) continue;
            $at   = time() - $weeks * WEEK_IN_SECONDS;
            $rows = self::rows( "SELECT * FROM {bookings} WHERE service_id = %d AND status IN ('done','confirmed') AND email <> '' AND start_utc < %s AND start_utc >= %s AND care NOT LIKE %s AND {T} ORDER BY start_utc LIMIT 60", (int) $svc['id'], self::sql_time( $at ), self::sql_time( $at - 3 * DAY_IN_SECONDS ), '%a%' );
            foreach ( $rows as $b ) {
                if ( $budget <= 0 || microtime( true ) > $until ) return $budget;
                if ( ! self::care_mark( $b, 'a' ) ) continue;
                $p = self::person( (string) $b['email'], (string) $b['phone'] );
                if ( ! self::news_allows( 'again', $p ) ) continue;
                // Already booked again (this service, after that visit): nothing to remind.
                $again = (int) self::val( "SELECT COUNT(*) FROM {bookings} WHERE service_id = %d AND LOWER(email) = %s AND start_utc > %s AND status IN ('confirmed','pending','requested','done') AND {T}", (int) $svc['id'], strtolower( (string) $b['email'] ), (string) $b['start_utc'] );
                if ( $again ) continue;
                if ( self::care_send( 'again', $b, $c ) ) $budget--;
            }
        }
        return $budget;
    }

    private static function care_birthday( array $c, int $budget, float $until, DateTimeImmutable $local ): int {
        $md   = $local->format( 'm-d' );
        $days = [ $md ];
        if ( $md === '02-28' && ! (int) $local->format( 'L' ) ) $days[] = '02-29';
        $year = $local->format( 'Y' );
        $rows = self::rows( "SELECT * FROM {people} WHERE birthday IN (%s, %s) AND optout = 0 AND (care_ok = 1 OR news >= 4) AND email <> '' AND {T} LIMIT 100", $days[0], $days[1] ?? $days[0] );
        foreach ( $rows as $p ) {
            if ( $budget <= 0 || microtime( true ) > $until ) break;
            $sent = self::sent_of( $p );
            if ( ( $sent['birthday'] ?? '' ) === $year ) continue;
            $b = self::one( "SELECT * FROM {bookings} WHERE LOWER(email) = %s AND status NOT IN ('held','expired') AND {T} ORDER BY start_utc DESC LIMIT 1", (string) $p['email'] );
            if ( ! $b ) continue;
            self::person_touch( (string) $p['email'], '', '', [ 'sent' => [ 'birthday' => $year ] + $sent ] );
            if ( self::care_send( 'birthday', $b, $c ) ) $budget--;
        }
        return $budget;
    }

    private static function care_winback( array $c, int $budget, float $until ): int {
        $at   = strtotime( '-' . (int) $c['winback']['months'] . ' months' );
        $rows = self::rows(
            "SELECT LOWER(email) AS em, MAX(start_utc) AS last_start FROM {bookings} WHERE status IN ('done','confirmed','pending','requested') AND email <> '' AND {T} GROUP BY LOWER(email) HAVING MAX(start_utc) < %s AND MAX(start_utc) >= %s LIMIT 200",
            self::sql_time( $at ), self::sql_time( $at - 7 * DAY_IN_SECONDS )
        );
        foreach ( $rows as $r ) {
            if ( $budget <= 0 || microtime( true ) > $until ) break;
            $p = self::person( (string) $r['em'] );
            if ( ! $p || ! self::news_allows( 'winback', $p ) ) continue;
            $sent = self::sent_of( $p );
            if ( ( $sent['winback'] ?? '' ) === (string) $r['last_start'] ) continue;
            $b = self::one( "SELECT * FROM {bookings} WHERE LOWER(email) = %s AND start_utc = %s AND {T} LIMIT 1", (string) $r['em'], (string) $r['last_start'] );
            if ( ! $b ) continue;
            self::person_touch( (string) $p['email'], '', '', [ 'sent' => [ 'winback' => (string) $r['last_start'] ] + $sent ] );
            if ( self::care_send( 'winback', $b, $c ) ) $budget--;
        }
        return $budget;
    }

    /** Subject lines of the come-back emails. */
    public static function care_subject( string $k ): string {
        switch ( $k ) {
            case 'again':    return self::l( 'Time for your next {service_name}?', 'הגיע הזמן ל{service_name} הבא?' );
            case 'birthday': return self::l( 'Happy birthday from {store_name}', 'יום הולדת שמח מ{store_name}' );
            case 'winback':  return self::l( 'We miss you at {store_name}', 'מתגעגעים אלייך ב{store_name}' );
            case 'review':   return self::l( 'How was your visit to {store_name}?', 'איך היה הביקור ב{store_name}?' );
        }
        return '{store_name}';
    }

    /**
     * One come-back message now, from the owner's click (Openly Bookings Home, 1.3.0): $k again | winback, $b one of the
     * customer's bookings (name, email, phone, service), $text the owner's text ({first_name} {service} {store} {link}).
     * The same channels and allowances as the automatic ones; only to a customer who agreed to news and offers.
     */
    public static function care_send_now( string $k, array $b, string $text ): bool {
        if ( ! in_array( $k, [ 'again', 'winback' ], true ) ) return false;
        $p = self::person( (string) $b['email'], (string) $b['phone'] );
        if ( ! self::news_allows( $k, $p ) ) return false;
        $c = self::settings()['care'];
        $text = trim( mb_substr( sanitize_textarea_field( $text ), 0, 500 ) );
        if ( $text !== '' ) $c['texts'][ $k ] = strpos( $text, '{link}' ) === false ? $text . ' {link}' : $text;
        return self::care_send( $k, $b, $c );
    }

    /** One come-back message (email and / or SMS by its channel). → sent by any channel. */
    private static function care_send( string $k, array $b, array $c ): bool {
        // Read again right before sending: a stop that came in meanwhile wins.
        $p    = self::person( (string) $b['email'], (string) $b['phone'] ) ?: self::person_touch( (string) $b['email'], (string) $b['phone'], (string) $b['name'] );
        $ad   = $k !== 'review';
        $stop = $p ? self::news_url( $p ) : '';
        if ( $stop === '' ) return false;
        $svc  = self::service( (int) $b['service_id'] );
        $path = self::settings()['waitlist']['path'];
        $base = self::front() . $path;
        $sep  = strpos( $base, '?' ) === false ? '?' : '&';
        $link = $k === 'review' ? (string) $c['review']['url'] : ( $k === 'again' && $svc && $svc['status'] !== 'off' ? $base . $sep . 'service=' . (int) $svc['id'] . '#book' : $base );
        $first = trim( explode( ' ', (string) $b['name'] )[0] ?? '' );
        $fill  = [ '{first_name}' => $first, '{service}' => $svc ? $svc['name'] : '', '{store}' => html_entity_decode( (string) self::port()->profile( 'name' ), ENT_QUOTES ) ];
        $text  = strtr( (string) $c['texts'][ $k ], $fill );
        // In the email the link is the button.
        $email_text = trim( preg_replace( '/[\s:]*\{link\}[\s:]*/u', ' ', $text ) );
        $email_text = preg_replace( '/^(Hi|היי) ,/u', '$1,', $email_text );
        $channel = $c[ $k ]['channel'];
        $sent    = false;
        if ( $channel !== 'sms' && ( $ad ? self::news_can_mail() : self::port()->can_mail() ) && is_email( (string) $b['email'] ) && self::news_allows( $k, $p, 'email' ) ) {
            $args = self::email_args( $b );
            $args['booking_url'] = $link;
            $args['care_text']   = $email_text;
            $args['care_button'] = $k === 'review' ? self::l( 'Leave a review', 'לכתיבת ביקורת' ) : self::l( 'Book a time', 'לקביעת תור' );
            $args['optout_url']  = $stop;
            if ( $ad ) {
                $args['subject_prefix'] = self::news_prefix();
                $args['ad_footer']      = self::news_footer( $stop );
            }
            $args['booking']     = [ 'rows' => [], 'google' => '', 'outlook' => '', 'manage' => $link, 'labels' => [] ];
            $args['team']        = false;
            $args['care']        = $k;
            $args['customer_email'] = (string) $b['email'];
            try {
                self::port()->mail( 'booking_' . $k, (string) $b['email'], self::care_subject( $k ), $args, [] );
                $sent = true;
            } catch ( \Throwable $e ) {
                error_log( '[openly bookings] come-back email: ' . $e->getMessage() ); // phpcs:ignore
            }
        }
        if ( $channel !== 'email' && self::digits( (string) $b['phone'] ) !== '' && self::port()->has_messages() && self::news_allows( $k, $p, 'sms' ) ) {
            $res = self::port()->sms( [
                'do' => 'send', 'pref' => 'sms', 'key' => 'booking_' . $k, 'to' => (string) $b['phone'], 'lang' => self::port()->profile( 'lang' ) === 'he' ? 'he' : 'en',
                'country' => (string) self::port()->profile( 'country' ), 'params' => [], 'payloads' => [], 'sms' => self::news_sms( strtr( $text, [ '{link}' => $link ] ), $stop, false ),
            ] );
            $sent = $sent || ( is_array( $res ) && ( $res['sent'] ?? '' ) !== '' );
        }
        self::log( (int) $b['id'], 'care', $k );
        return $sent;
    }

    /* ================= privacy ================= */

    private static function care_erase( string $email ): void {
        $email = strtolower( $email );
        if ( $email === '' ) return;
        self::run( "UPDATE {signed} SET name = '', email = '', phone = '', answers = '', signature = '', status = 'erased' WHERE email = %s AND {T}", $email );
        self::run( 'DELETE FROM {people} WHERE email = %s AND {T}', $email );
    }

    /** Owner deletes one signed copy (it's gone for good). */
    public static function signed_delete( int $id ) {
        if ( ! self::one( 'SELECT id FROM {signed} WHERE id = %d AND {T}', $id ) ) return new WP_Error( 'missing', 'That form isn\'t there any more.' );
        self::run( "UPDATE {signed} SET answers = '', signature = '', status = 'erased' WHERE id = %d AND {T}", $id );
        return true;
    }

    /** Owner dashboard: the care ops. */
    private static function care_dashboard( string $op, array $p ) {
        switch ( $op ) {
            case 'appt_forms':
                return self::forms_state();
            case 'appt_form_save':
                $f = self::save_form( $p );
                return is_wp_error( $f ) ? $f : [ 'form' => $f ] + self::forms_state();
            case 'appt_form_delete':
                $done = self::delete_form( absint( $p['id'] ?? 0 ) );
                return is_wp_error( $done ) ? $done : self::forms_state();
            case 'appt_signed':
                return self::signed_list( $p );
            case 'appt_signed_get':
                $r = self::one( "SELECT * FROM {signed} WHERE id = %d AND status = 'signed' AND {T}", absint( $p['id'] ?? 0 ) );
                return $r ? self::signed_view( $r, true ) : new WP_Error( 'missing', 'That form isn\'t there any more.' );
            case 'appt_signed_delete':
                $done = self::signed_delete( absint( $p['id'] ?? 0 ) );
                return is_wp_error( $done ) ? $done : [ 'ok' => true ];
            case 'appt_person':
                return self::person_view( $p );
            case 'appt_person_save':
                return self::person_save( $p );
            case 'appt_links':
                return self::book_links();
        }
        return null;
    }
}
