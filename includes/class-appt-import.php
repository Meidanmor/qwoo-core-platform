<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Bookings brought in from Openly Bookings when a bookings business upgrades to a full store (platform action
 * appt_import, called by the platform's create-store job: step import_bookings, then once more at the switch).
 *
 * The rows keep their ids, so the bookings' links, the calendar events and the Booking block's service keep
 * pointing at the same things. The platform sends pages of rows; each call is safe to repeat (rows are replaced
 * by id). Params (all optional):
 *   services, staff   [ { id, status, sort, data, created, updated } ]  (data: the engine's JSON)
 *   bookings          [ booking rows as the engine keeps them ]  (order_id / customer_id are the platform's: reset)
 *   slots             [ { resource, unit, seat, booking_id, sess } ]  for the bookings in this call (theirs are
 *                     replaced; a group's shared time rows, booking_id 0, are kept once)
 *   settings          the engine's settings (the store's feed key and alert address stay its own)
 *   legacy            { secret, max }: the old manage-link secret (Openly_Bk::check_key) and the newest id it covers
 *   packages, passes, waitlist  phase 6a: packages sold, the packages customers hold (their codes keep working;
 *                     a platform payment number becomes a note), people still waiting for a place
 *   forms, signed, people  phase 6b: the owner's forms, the signed copies (answers + signature), people
 *                     (birthday, news consent, messages stopped, no-shows forgiven, what was sent once)
 *   customers         people with no booking to find them by (added by hand, or only a phone number):
 *                     [ { id, email, phone, name, tags, note, created } ], see Qwoo_Moved_Customers
 * Answers { services, staff, bookings, slots, packages, passes, waitlist, forms, signed, people, customers } counts.
 */
class Qwoo_Appt_Import {

    const SERVICE_COLS = [ 'id', 'status', 'sort', 'data', 'created', 'updated' ];
    const STAFF_COLS   = [ 'id', 'status', 'sort', 'data', 'created', 'updated' ];
    const BOOKING_COLS = [ 'id', 'service_id', 'staff_id', 'sess', 'start_utc', 'end_utc', 'seats', 'status', 'hold_until', 'hold_token', 'ip_hash',
        'customer_id', 'name', 'email', 'phone', 'answers', 'place', 'price', 'due_now', 'currency', 'order_id', 'lang', 'tz', 'moves', 'reminded',
        'source', 'video', 'cal_event', 'cal_state', 'cal_tries', 'cal_flag', 'cal_note', 'confirm_state', 'confirm_at', 'note', 'log', 'created', 'updated',
        'parts', 'series', 'pass_id', 'care' ];
    // Phase 6a: packages, the packages customers hold, the waitlist.
    const PACKAGE_COLS  = [ 'id', 'status', 'sort', 'data', 'created', 'updated' ];
    const PASS_COLS     = [ 'id', 'package_id', 'code', 'name', 'email', 'phone', 'customer_id', 'total', 'used', 'expires_utc', 'status', 'price', 'currency', 'source', 'pay_ref', 'note', 'log', 'created', 'updated' ];
    const WAITLIST_COLS = [ 'id', 'service_id', 'staff_id', 'day', 'start_utc', 'seats', 'parts', 'name', 'email', 'phone', 'lang', 'status', 'booking_id', 'offered_at', 'created', 'updated' ];
    // Phase 6b: forms, signed copies, people.
    const FORM_COLS    = [ 'id', 'status', 'sort', 'data', 'created', 'updated' ];
    const SIGNED_COLS  = [ 'id', 'form_id', 'booking_id', 'form_name', 'name', 'email', 'phone', 'answers', 'signature', 'lang', 'ip_hash', 'status', 'expires_utc', 'created' ];
    const PEOPLE_COLS  = [ 'id', 'email', 'phone', 'name', 'birthday', 'care_ok', 'optout', 'noshow_base', 'news', 'news_at', 'news_log', 'sent', 'created', 'updated' ];
    const STATUSES     = [ 'confirmed', 'pending', 'requested', 'cancelled', 'noshow', 'done', 'blocked', 'declined' ];
    const MAX_ROWS     = 500;

    public static function run( array $p ) {
        global $wpdb;
        if ( ! class_exists( 'Qwoo_Appointments' ) ) {
            return new WP_Error( 'qwoo_appt_import', 'Appointments aren\'t installed on this store.', [ 'status' => 409 ] );
        }
        Qwoo_Appointments::maybe_install();
        $out = [ 'services' => 0, 'staff' => 0, 'bookings' => 0, 'slots' => 0, 'packages' => 0, 'passes' => 0, 'waitlist' => 0, 'forms' => 0, 'signed' => 0, 'people' => 0, 'customers' => 0 ];

        if ( is_array( $p['legacy'] ?? null ) && preg_match( '/^[a-f0-9]{64}$/', (string) ( $p['legacy']['secret'] ?? '' ) ) ) {
            $old = get_option( 'qwoo_appt_legacy_secret', [] );
            $max = max( (int) ( $p['legacy']['max'] ?? 0 ), is_array( $old ) ? (int) ( $old['max'] ?? 0 ) : 0 );
            update_option( 'qwoo_appt_legacy_secret', [ 'secret' => (string) $p['legacy']['secret'], 'max' => $max, 'from' => 'openly-bookings' ], false );
        }

        if ( is_array( $p['settings'] ?? null ) ) {
            $in   = array_intersect_key( $p['settings'], array_flip( [ 'enabled', 'hours', 'dates', 'rules', 'reminders', 'confirm_text', 'terms', 'quick', 'channels', 'sms_texts', 'waitlist', 'care', 'noshow' ] ) );
            $done = Qwoo_Appointments::save_settings( $in );
            if ( is_wp_error( $done ) ) {
                unset( $in['enabled'] );
                Qwoo_Appointments::save_settings( $in );
            }
        }

        foreach ( [ 'services' => self::SERVICE_COLS, 'staff' => self::STAFF_COLS ] as $kind => $cols ) {
            $table = $kind === 'services' ? Qwoo_Appointments::services_table() : Qwoo_Appointments::staff_table();
            foreach ( array_slice( (array) ( $p[ $kind ] ?? [] ), 0, self::MAX_ROWS ) as $row ) {
                $row = self::clean( $row, $cols );
                if ( ! $row || (int) $row['id'] <= 0 ) continue;
                if ( $kind === 'services' ) $row['product_id'] = 0; // "Also show it as a product" starts again here
                if ( $wpdb->replace( $table, $row ) !== false ) $out[ $kind ]++;
            }
        }

        // Phase 6a: packages (a store sells them online through its own hidden product), passes, the waitlist.
        $port = Qwoo_Appointments::port();
        foreach ( array_slice( (array) ( $p['packages'] ?? [] ), 0, self::MAX_ROWS ) as $row ) {
            $row = self::clean( $row, self::PACKAGE_COLS );
            if ( ! $row || (int) $row['id'] <= 0 ) continue;
            if ( $wpdb->replace( $port->table( 'packages' ), $row ) !== false ) {
                $out['packages']++;
                $pkg = Qwoo_Appointments::package( (int) $row['id'] );
                if ( $pkg ) Qwoo_Appointments::sync_package_product( $pkg );
            }
        }
        foreach ( array_slice( (array) ( $p['passes'] ?? [] ), 0, 5000 ) as $row ) {
            $row = self::clean( $row, self::PASS_COLS );
            if ( ! $row || (int) $row['id'] <= 0 ) continue;
            if ( (int) ( $row['pay_ref'] ?? 0 ) > 0 ) {
                $row['note'] = trim( (string) ( $row['note'] ?? '' ) . ' Paid on Openly Bookings (payment ' . (int) $row['pay_ref'] . ').' );
            }
            $row['pay_ref']     = 0;
            $row['customer_id'] = 0;
            if ( $wpdb->replace( $port->table( 'passes' ), $row ) !== false ) $out['passes']++;
        }
        foreach ( array_slice( (array) ( $p['waitlist'] ?? [] ), 0, 5000 ) as $row ) {
            $row = self::clean( $row, self::WAITLIST_COLS );
            if ( ! $row || (int) $row['id'] <= 0 || ! in_array( (string) ( $row['status'] ?? '' ), [ 'waiting', 'offered' ], true ) ) continue;
            if ( $wpdb->replace( $port->table( 'waitlist' ), $row ) !== false ) $out['waitlist']++;
        }

        // Phase 6b: forms, the signed copies (ids kept: bookings point at them), people.
        foreach ( [ 'forms' => self::FORM_COLS, 'signed' => self::SIGNED_COLS, 'people' => self::PEOPLE_COLS ] as $kind => $cols ) {
            foreach ( array_slice( (array) ( $p[ $kind ] ?? [] ), 0, 5000 ) as $row ) {
                $row = self::clean( $row, $cols );
                if ( ! $row || (int) $row['id'] <= 0 ) continue;
                if ( $wpdb->replace( $port->table( $kind ), $row ) !== false ) $out[ $kind ]++;
            }
        }

        if ( ! empty( $p['customers'] ) && is_array( $p['customers'] ) ) {
            $kept             = Qwoo_Moved_Customers::import( $p['customers'] );
            $out['customers'] = count( $kept );
            Qwoo_Platform_Dashboard::keep_moved_notes( $kept );
        }

        $ids = [];
        foreach ( array_slice( (array) ( $p['bookings'] ?? [] ), 0, self::MAX_ROWS ) as $row ) {
            $row = self::clean( $row, self::BOOKING_COLS );
            if ( ! $row || (int) $row['id'] <= 0 || ! in_array( (string) ( $row['status'] ?? '' ), self::STATUSES, true ) ) continue;
            // The platform's payment and customer numbers mean nothing here: the booking keeps its sums, the log says where it was paid.
            if ( (int) ( $row['order_id'] ?? 0 ) > 0 ) {
                $log   = json_decode( (string) ( $row['log'] ?? '' ), true );
                $log   = is_array( $log ) ? $log : [];
                $log[] = [ 't' => gmdate( 'Y-m-d H:i:s' ), 'e' => 'note', 'by' => 'openly', 'd' => 'Paid on Openly Bookings (payment ' . (int) $row['order_id'] . ').' ];
                $row['log'] = wp_json_encode( array_slice( $log, -60 ) );
            }
            $row['order_id']    = 0;
            $user               = is_email( (string) ( $row['email'] ?? '' ) ) ? get_user_by( 'email', (string) $row['email'] ) : null;
            $row['customer_id'] = $user ? (int) $user->ID : 0;
            if ( $wpdb->replace( Qwoo_Appointments::bookings_table(), $row ) !== false ) {
                $out['bookings']++;
                $ids[] = (int) $row['id'];
            }
        }

        // The time each booking takes (the double-booking guard): theirs again, as the platform had it.
        if ( $ids ) {
            $slots = Qwoo_Appointments::slots_table();
            $wpdb->query( 'DELETE FROM ' . $slots . ' WHERE booking_id IN (' . implode( ',', array_map( 'intval', $ids ) ) . ')' );
            foreach ( array_slice( (array) ( $p['slots'] ?? [] ), 0, 20000 ) as $s ) {
                if ( ! is_array( $s ) ) continue;
                $bid = (int) ( $s['booking_id'] ?? 0 );
                if ( $bid && ! in_array( $bid, $ids, true ) ) continue;
                $res  = substr( preg_replace( '/[^A-Za-z0-9_:.-]/', '', (string) ( $s['resource'] ?? '' ) ), 0, 40 );
                $sess = substr( preg_replace( '/[^A-Za-z0-9_:.-]/', '', (string) ( $s['sess'] ?? '' ) ), 0, 40 );
                if ( $res === '' ) continue;
                $done = $wpdb->query( $wpdb->prepare(
                    "INSERT IGNORE INTO $slots (resource, unit, seat, booking_id, sess) VALUES (%s, %d, %d, %d, %s)",
                    $res, (int) ( $s['unit'] ?? 0 ), (int) ( $s['seat'] ?? 0 ), $bid, $sess
                ) );
                if ( $done ) $out['slots']++;
            }
        }
        return $out;
    }

    /** Only the table's own columns, as strings / numbers / null. */
    private static function clean( $row, array $cols ) {
        if ( ! is_array( $row ) ) return null;
        $out = [];
        foreach ( $cols as $c ) {
            if ( ! array_key_exists( $c, $row ) ) continue;
            $v = $row[ $c ];
            if ( is_array( $v ) ) $v = wp_json_encode( $v );
            $out[ $c ] = $v === null ? null : ( is_bool( $v ) ? (int) $v : $v );
        }
        return isset( $out['id'] ) ? $out : null;
    }
}
