<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * What a store file brings that only a store has: deals and Openly Courses (the rest:
 * includes/trait-platform-package.php and shop/trait-platform-migration.php).
 */
trait Qwoo_Platform_Package_Shop {

    /**
     * The file's deals, once its products and categories are here: each with this store's ids, turned off. A deal
     * that would lose one of its products or categories isn't added (it could become a deal on everything).
     */
    protected static function package_deals() {
        $deals = get_option( 'qwoo_deals_pending' );
        delete_option( 'qwoo_deals_pending' );
        if ( ! is_array( $deals ) || ! $deals || ! class_exists( 'Qwoo_Deals' ) ) return;
        try {
            $added = Qwoo_Deals::import( $deals, static function ( $kind, $old ) {
                if ( $kind === 'product' ) return self::mig_post( [ 'product', 'product_variation' ], (int) $old );
                if ( $kind === 'product_cat' || $kind === 'product_tag' || strpos( (string) $kind, 'pa_' ) === 0 ) return taxonomy_exists( (string) $kind ) ? self::mig_term( (string) $kind, (int) $old ) : 0;
                return 0;
            } );
        } catch ( Throwable $e ) {
            self::mig_problem( 'The deals weren\'t copied: ' . $e->getMessage() );
            return;
        }
        if ( $added > 0 ) self::mig_note( $added . ( $added === 1 ? ' deal was' : ' deals were' ) . ' added turned off. Look at each one in Marketing → Deals before turning it on.' );
        if ( $added < count( $deals ) ) self::mig_note( ( count( $deals ) - $added ) . ' of the file\'s deals weren\'t added: their products or categories aren\'t in this store, or this store already has the most deals it can hold.' );
    }

    /**
     * Openly Courses from the file: each course (brought in before = updated), its pictures and files, then which of
     * this store's products give access. Needs Openly Courses on for this store.
     */
    protected static function mig_phase_courses() {
        $data = self::mig_fetch( 'courses' );
        if ( is_wp_error( $data ) ) return $data;
        if ( ! class_exists( 'Qwoo_Courses' ) || ! Qwoo_Courses::on() ) {
            if ( ! empty( $data['courses'] ) ) self::mig_note( 'Openly Courses isn\'t on for this store, so the courses in the file weren\'t added.' );
            return true;
        }
        $map = [];
        foreach ( (array) ( $data['courses'] ?? [] ) as $c ) {
            if ( ! is_array( $c ) || ! is_array( $c['data'] ?? null ) ) continue;
            $old = (int) ( $c['id'] ?? 0 );
            $d   = $c['data'];
            $d['image'] = ! empty( $d['image'] ) ? self::mig_image( $d['image'] ) : 0;
            foreach ( (array) ( $d['modules'] ?? [] ) as $mi => $m ) {
                foreach ( (array) ( $m['lessons'] ?? [] ) as $li => $l ) {
                    $d['modules'][ $mi ]['lessons'][ $li ]['files'] = array_values( array_filter( array_map( [ __CLASS__, 'mig_image' ], (array) ( $l['files'] ?? [] ) ) ) );
                    if ( ( $l['video']['source'] ?? '' ) === 'media' ) $d['modules'][ $mi ]['lessons'][ $li ]['video']['value'] = ! empty( $l['video']['value'] ) ? self::mig_image( $l['video']['value'] ) : 0;
                }
            }
            $id    = $old ? self::mig_post( 'qwoo_course', $old ) : 0;
            $saved = Qwoo_Courses::dashboard( [ 'op' => 'save', 'params' => [ 'id' => $id, 'title' => (string) ( $c['title'] ?? '' ), 'slug' => (string) ( $c['slug'] ?? '' ), 'status' => (string) ( $c['status'] ?? 'draft' ) ] + $d ] );
            if ( is_wp_error( $saved ) ) {
                self::mig_count( 'courses', 'skipped' );
                self::mig_problem( sprintf( 'Course “%s” wasn\'t added: %s', (string) ( $c['title'] ?? '' ), $saved->get_error_message() ) );
                continue;
            }
            if ( $old ) update_post_meta( (int) $saved['id'], Qwoo_Migration::META, self::mig_ref( $old ) );
            $map[ $old ] = (int) $saved['id'];
            self::mig_count( 'courses', $id ? 'updated' : 'created' );
        }
        foreach ( (array) ( $data['products'] ?? [] ) as $old_product => $link ) {
            $pid = self::mig_post( 'product', (int) $old_product );
            if ( ! $pid ) continue;
            $ids = array_values( array_filter( array_map( static fn( $o ) => (int) ( $map[ (int) $o ] ?? 0 ), (array) ( $link['courses'] ?? [] ) ) ) );
            if ( $ids ) Qwoo_Courses::link_product( $pid, $ids, (int) ( $link['days'] ?? 0 ) );
        }
        return true;
    }
}
