<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Customers brought over from Openly Bookings who have no order, account or booking with an email here: people the
 * owner added by hand, and people with only a phone number (Qwoo_Appt_Import, param customers). The dashboard's
 * Customers list shows them (keys c<id>) until the same person shows up as an account, a guest or a booker
 * (trait-platform-customers.php). Ids are the platform's, so bringing them over again changes nothing.
 */
class Qwoo_Moved_Customers {

    const FLAG = 'qwoo_moved_customers'; // set once the table is made; stores that never upgraded have none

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
