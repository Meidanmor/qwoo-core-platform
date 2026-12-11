<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Customers brought over from Openly Bookings who have no order, account or booking with an email here: people the
 * owner added by hand, and people with only a phone number (Qwoo_Appt_Import, param customers). The dashboard's
 * Customers list shows them (keys c<id>) until the same person shows up as an account, a guest or a booker
 * (trait-platform-customers.php). Ids are the platform's, so bringing them over again changes nothing.
 *
 * Also people the owner adds in the store's own Customers, by hand or from a file (add(), 2026-12-11): their ids start
 * at OWN, far above the platform's, so the two never meet.
 */
class Qwoo_Moved_Customers {

    const FLAG = 'qwoo_moved_customers'; // set once the table is made; stores that never upgraded have none

    const OWN  = 1000000000;
    const LAST = 'qwoo_moved_customers_last';

    public static function table(): string {
        global $wpdb;
        return $wpdb->prefix . 'qwoo_moved_customers';
    }

    public static function exists(): bool {
        return (bool) get_option( self::FLAG );
    }

    private static function install(): void {
        if ( self::exists() ) {
            return;
        }
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta( 'CREATE TABLE ' . self::table() . " (
            id bigint(20) unsigned NOT NULL,
            email varchar(190) NOT NULL DEFAULT '',
            phone varchar(40) NOT NULL DEFAULT '',
            name varchar(190) NOT NULL DEFAULT '',
            note text NULL,
            created datetime NULL,
            PRIMARY KEY  (id),
            KEY email (email)
        ) " . $wpdb->get_charset_collate() . ';' );
        update_option( self::FLAG, 1 );
    }

    /** [ { id, email, phone, name, tags, note, created } ] → [ rows kept ]. The tags go in front of the note as #words. */
    public static function import( array $rows ): array {
        global $wpdb;
        $out = [];
        foreach ( array_slice( $rows, 0, 5000 ) as $r ) {
            $id    = is_array( $r ) ? absint( $r['id'] ?? 0 ) : 0;
            $email = $id ? mb_strtolower( sanitize_email( (string) ( $r['email'] ?? '' ) ) ) : '';
            $phone = $id ? mb_substr( trim( preg_replace( '/[^\d\s+().\-]/', '', (string) ( $r['phone'] ?? '' ) ) ), 0, 40 ) : '';
            if ( ! $id || ( $email === '' && self::digits( $phone ) === '' ) ) {
                continue;
            }
            $tags = array_filter( array_map( static fn( $t ) => trim( sanitize_text_field( $t ) ), explode( ',', (string) ( $r['tags'] ?? '' ) ) ), 'strlen' );
            $note = trim( implode( ' ', array_map( static fn( $t ) => '#' . str_replace( ' ', '_', ltrim( $t, '#' ) ), $tags ) ) . "\n" . sanitize_textarea_field( (string) ( $r['note'] ?? '' ) ) );
            $at   = strtotime( (string) ( $r['created'] ?? '' ) . ' UTC' );
            self::install();
            $row = [
                'id'      => $id,
                'email'   => $email,
                'phone'   => $phone,
                'name'    => mb_substr( trim( sanitize_text_field( (string) ( $r['name'] ?? '' ) ) ), 0, 190 ),
                'note'    => mb_substr( $note, 0, 2000 ),
                'created' => gmdate( 'Y-m-d H:i:s', $at ?: time() ),
            ];
            if ( $wpdb->replace( self::table(), $row ) !== false ) {
                $out[] = $row;
            }
        }
        return $out;
    }

    /**
     * Adds people from the owner's list: [ { name, email, phone, note } ], already checked (clean(), no doubles).
     * Returns the new ids.
     */
    public static function add( array $rows ): array {
        global $wpdb;
        if ( ! $rows ) {
            return [];
        }
        self::install();
        $out = [];
        $now = gmdate( 'Y-m-d H:i:s' );
        $id  = max( self::OWN, (int) get_option( self::LAST, 0 ), (int) $wpdb->get_var( 'SELECT MAX(id) FROM ' . self::table() ) ); // phpcs:ignore
        foreach ( $rows as $r ) {
            $id++;
            if ( $wpdb->insert( self::table(), [ 'id' => $id, 'email' => $r['email'], 'phone' => $r['phone'], 'name' => $r['name'], 'note' => $r['note'], 'created' => $now ] ) ) {
                $out[] = $id;
            }
        }
        update_option( self::LAST, $id, false ); // a number is never used twice: undoing an old import can't take someone new
        return $out;
    }

    /** Takes back people the owner added (never the ones from Openly Bookings). Returns their rows. */
    public static function remove( array $ids ): array {
        global $wpdb;
        $gone = [];
        foreach ( array_unique( array_map( 'absint', $ids ) ) as $id ) {
            $row = $id > self::OWN ? self::get( $id ) : null;
            if ( $row && $wpdb->delete( self::table(), [ 'id' => $id ] ) ) {
                $gone[] = $row;
            }
        }
        return $gone;
    }

    /** New details for one of them (the owner fixed a name or a number). */
    public static function set_details( int $id, array $row ): void {
        global $wpdb;
        $wpdb->update( self::table(), array_intersect_key( $row, array_flip( [ 'name', 'phone', 'email' ] ) ), [ 'id' => $id ] );
    }

    /** One row of a list, cleaned: { name, email, phone, note, problem: '' | empty | email | phone | contact }. */
    public static function clean( $r, string $country ): array {
        $text  = static fn( $k, $max ) => is_array( $r ) && is_scalar( $r[ $k ] ?? null ) ? mb_substr( trim( sanitize_text_field( str_replace( [ '<', '>' ], '', (string) $r[ $k ] ) ) ), 0, $max ) : '';
        $name  = $text( 'name', 190 );
        $typed = $text( 'email', 190 );
        $email = mb_strtolower( sanitize_email( $typed ) );
        $email = is_email( $email ) ? $email : '';
        $raw   = $text( 'phone', 60 );
        $phone = self::phone( $raw, $country );
        $note  = is_array( $r ) && is_scalar( $r['note'] ?? null ) ? mb_substr( trim( sanitize_textarea_field( str_replace( [ '<', '>' ], '', (string) $r['note'] ) ) ), 0, 2000 ) : '';
        $bad   = '';
        if ( $name === '' && $typed === '' && $raw === '' ) {
            $bad = 'empty';
        } elseif ( $email === '' && $phone === '' ) {
            $bad = $raw !== '' ? 'phone' : ( $typed !== '' ? 'email' : 'contact' );
        }
        return [ 'name' => $name !== '' ? $name : ( $email ?: $phone ), 'email' => $email, 'phone' => $phone, 'note' => $note, 'problem' => $bad ];
    }

    /** A phone as the owner would write it: spreadsheets drop the leading 0 of Israeli numbers, it comes back. '' = not a number. */
    private static function phone( string $raw, string $country ): string {
        $phone = trim( preg_replace( '/[^\d\s+().\-]/', '', $raw ) );
        $d     = preg_replace( '/\D/', '', $phone );
        if ( strlen( $d ) < 7 || strlen( $d ) > 15 ) {
            return '';
        }
        if ( $country === 'IL' && $d === $phone && preg_match( '/^(5\d{8}|[23489]\d{7}|7\d{8})$/', $d ) ) {
            return '0' . $d;
        }
        return mb_substr( $phone, 0, 30 );
    }

    /** The note of someone known only by this phone number ('' = none), for when they order or book. */
    public static function phone_note( string $phone, bool $clear = false ): string {
        $digits = self::digits( $phone );
        $note   = '';
        foreach ( $digits === '' ? [] : self::all() as $m ) {
            if ( $m['email'] === '' && (string) $m['note'] !== '' && self::digits( $m['phone'] ) === $digits ) {
                $note = $note ?: (string) $m['note'];
                if ( $clear ) {
                    self::set_note( (int) $m['id'], '' );
                }
            }
        }
        return $note;
    }

    /** Every one of them: [ { id, email, phone, name, note, created } ]. */
    public static function all(): array {
        global $wpdb;
        return self::exists() ? (array) $wpdb->get_results( 'SELECT * FROM ' . self::table() . ' ORDER BY id LIMIT 50000', ARRAY_A ) : []; // phpcs:ignore
    }

    public static function get( int $id ): ?array {
        global $wpdb;
        return self::exists() ? ( $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ), ARRAY_A ) ?: null ) : null; // phpcs:ignore
    }

    public static function set_note( int $id, string $note ): void {
        global $wpdb;
        $wpdb->update( self::table(), [ 'note' => $note ], [ 'id' => $id ] );
    }

    /** Their details deleted (privacy requests): by email, or one phone-only person by id. */
    public static function forget( string $email, int $id = 0 ): void {
        global $wpdb;
        if ( ! self::exists() ) {
            return;
        }
        if ( $email !== '' ) {
            $wpdb->delete( self::table(), [ 'email' => mb_strtolower( $email ) ] );
        }
        if ( $id ) {
            $wpdb->delete( self::table(), [ 'id' => $id ] );
        }
    }

    /** A phone number to compare by: its last 9 digits ('' when it's too short to tell anyone by). */
    public static function digits( string $phone ): string {
        $d = preg_replace( '/\D/', '', $phone );
        return strlen( $d ) >= 7 ? substr( $d, -9 ) : '';
    }
}
