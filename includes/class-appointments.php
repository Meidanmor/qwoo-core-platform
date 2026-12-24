<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once dirname( __DIR__ ) . '/lib/booking-core/booking-core.php';
require_once __DIR__ . '/class-bk-store-port.php';

/**
 * Appointments on a store (dashboard: Appointments → Calendar, Services, Hours, Settings).
 *
 * The engine is the shared booking core (lib/booking-core: Openly_Bk, also run by the platform
 * for Openly Bookings); this class is the store's thin facade: it sets the store's port
 * (Qwoo_Bk_Store_Port: same tables, options and links as before), hooks the engine into
 * WordPress, and keeps what only a store has: the product behind a paid service ("show as a
 * product") and the WordPress privacy hooks. Every Qwoo_Appointments::x() other code calls
 * still works: the engine's public methods are inherited.
 * Plan: plans/appointments.md; the shared core: plans/bookings-architecture.md §1.
 */
class Qwoo_Appointments extends Openly_Bk {

    const OPTION      = 'qwoo_appt_settings';
    const DB_OPTION   = 'qwoo_appt_db';
    const DB_VERSION  = '7'; // 7: people.news, news_at, news_log (who agreed to news and offers). 6: forms, signed, people; bookings.care (phase 6b). 5: waitlist, packages, passes; bookings.parts / series / pass_id (phase 6a)
    const CALENDAR    = 'qwoo_appt_calendar'; // { connected, provider, email, invite } (the platform sets it)
    const BUSY_GEN    = 'qwoo_appt_busy_gen'; // bumped when Google says something changed
    const PRODUCTS    = 'qwoo_appt_products';
    const LISTED      = 'qwoo_appt_listed'; // service products shown in the shop
    const PKG_PRODUCTS = 'qwoo_appt_pkg_products'; // package id => its hidden product (phase 6a)
    const LOCK        = 'qwoo_appt_lock';
    const FEATURE     = 'appointments';

    public static function init() {
        self::set_default_port( new Qwoo_Bk_Store_Port() );
        add_action( 'init', [ __CLASS__, 'maybe_install' ] );
        add_action( 'qwoo_push_tick', [ __CLASS__, 'tick' ] );
        add_filter( 'qwoo_push_next_due', [ __CLASS__, 'next_due' ] );
        add_action( 'qwoo_booking_status', [ __CLASS__, 'plan_run' ], 20 );
        add_action( 'deleted_user', [ __CLASS__, 'forget_user' ], 10, 3 );
        add_filter( 'wp_privacy_personal_data_erasers', [ __CLASS__, 'register_eraser' ] );
    }

    /** A booking was made or changed: the storefront's minute call starts the run when its reminder is due, cron job or not. */
    public static function plan_run(): void {
        $next = (int) self::next_due( 0 );
        if ( $next && class_exists( 'Qwoo_Push_Engine' ) ) Qwoo_Push_Engine::note_due( $next );
    }

    /* ---------------- the hidden product behind a paid service ---------------- */

    public static function product_ids(): array {
        return array_values( array_filter( array_map( 'intval', (array) get_option( self::PRODUCTS, [] ) ) ) );
    }

    public static function forget_product( int $id ): void {
        if ( ! $id ) return;
        update_option( self::PRODUCTS, array_values( array_diff( self::product_ids(), [ $id ] ) ), false );
    }

    /**
     * A paid service gets a hidden virtual product named after it (the cart line); one that
     * stops being paid keeps it, unused. "Show in the shop" makes that product a visible one
     * (product grids, search, its own page with the Booking calendar in Add to Cart's place),
     * with the service's description, photo, price and chosen categories.
     */
    public static function sync_product( ?array $svc ): void {
        if ( ! $svc || ! function_exists( 'wc_get_product' ) ) return;
        $paid    = in_array( $svc['pay'], [ 'full', 'deposit' ], true );
        $shown   = ! empty( $svc['in_shop'] ) && $svc['status'] !== 'off';
        $product = $svc['product_id'] ? wc_get_product( $svc['product_id'] ) : null;
        if ( ! $paid && ! $shown && ! $product ) return;
        if ( ! $product || $product->get_status() === 'trash' ) {
            $product = new WC_Product_Simple();
        }
        $product->set_name( $svc['name'] );
        $product->set_status( 'publish' );
        $product->set_catalog_visibility( $shown && $svc['status'] === 'active' ? 'visible' : 'hidden' );
        if ( $shown ) {
            $product->set_description( wpautop( esc_html( $svc['description'] ) ) );
            $product->set_short_description( '' );
        }
        $product->set_virtual( true );
        $product->set_sold_individually( true );
        $product->set_manage_stock( false );
        $product->set_stock_status( 'instock' );
        $product->set_tax_status( 'taxable' );
        // A free service shows no price (it's never bought through the cart).
        $price = (float) $svc['price'] > 0 ? (string) $svc['price'] : '';
        $product->set_regular_price( $price );
        $product->set_price( $price );
        $product->set_reviews_allowed( $shown );
        $product->update_meta_data( '_qwoo_appt_service', (int) $svc['id'] );
        if ( $svc['image'] ) $product->set_image_id( (int) $svc['image'] );
        $pid = (int) $product->save();
        if ( $pid && $pid !== (int) $svc['product_id'] ) self::set_product_id( (int) $svc['id'], $pid );
        // Categories: the chosen ones when shown in the shop, else none (WooCommerce puts "Uncategorized" on every save).
        if ( $pid ) wp_set_object_terms( $pid, $shown ? array_values( array_filter( array_map( 'absint', (array) ( $svc['shop_categories'] ?? [] ) ), static fn( $t ) => term_exists( $t, 'product_cat' ) ) ) : [], 'product_cat' );
        if ( $pid && ! in_array( $pid, self::product_ids(), true ) ) update_option( self::PRODUCTS, array_merge( self::product_ids(), [ $pid ] ), false );
        $listed = array_values( array_diff( (array) get_option( self::LISTED, [] ), [ $pid ] ) );
        if ( $pid && $shown && $svc['status'] === 'active' ) $listed[] = $pid;
        update_option( self::LISTED, array_map( 'intval', $listed ), false );
    }

    /**
     * The service products kept out of product lists and searches: all but the ones shown in the shop,
     * and all of them while Appointments is off (turned off, or not in the plan), since none can be booked.
     */
    public static function hidden_product_ids(): array {
        if ( ! self::active() ) return array_map( 'intval', self::product_ids() );
        return array_values( array_diff( self::product_ids(), array_map( 'intval', (array) get_option( self::LISTED, [] ) ) ) );
    }

    public static function service_of_product( int $product_id ): ?array {
        $product = $product_id ? wc_get_product( $product_id ) : null;
        $sid     = $product ? (int) $product->get_meta( '_qwoo_appt_service' ) : 0;
        return $sid ? self::service( $sid ) : null;
    }

    /**
     * A package sold online gets a hidden virtual product (the cart line, priced from the pass); off / not sold
     * online: the product is drafted. Never listed (it's in the hidden products list).
     */
    public static function sync_package_product( array $pkg ): void {
        if ( ! function_exists( 'wc_get_product' ) ) return;
        $map     = (array) get_option( self::PKG_PRODUCTS, [] );
        $pid     = (int) ( $map[ $pkg['id'] ] ?? 0 );
        $product = $pid ? wc_get_product( $pid ) : null;
        $sell    = $pkg['status'] === 'active' && ! empty( $pkg['online'] ) && (float) $pkg['price'] > 0;
        if ( ! $sell && ! $product ) return;
        if ( ! $product || $product->get_status() === 'trash' ) $product = new WC_Product_Simple();
        $product->set_name( $pkg['name'] );
        $product->set_status( $sell ? 'publish' : 'draft' );
        $product->set_catalog_visibility( 'hidden' );
        $product->set_virtual( true );
        $product->set_sold_individually( true );
        $product->set_manage_stock( false );
        $product->set_stock_status( 'instock' );
        $product->set_regular_price( (string) $pkg['price'] );
        $product->set_price( (string) $pkg['price'] );
        $product->set_reviews_allowed( false );
        $product->update_meta_data( '_qwoo_appt_package', (int) $pkg['id'] );
        $new = (int) $product->save();
        if ( ! $new ) return;
        wp_set_object_terms( $new, [], 'product_cat' );
        $map[ $pkg['id'] ] = $new;
        update_option( self::PKG_PRODUCTS, $map, false );
        if ( ! in_array( $new, self::product_ids(), true ) ) update_option( self::PRODUCTS, array_merge( self::product_ids(), [ $new ] ), false );
    }

    public static function forget_package_product( int $id ): void {
        $map = (array) get_option( self::PKG_PRODUCTS, [] );
        $pid = (int) ( $map[ $id ] ?? 0 );
        if ( $pid ) {
            wp_trash_post( $pid );
            self::forget_product( $pid );
        }
        unset( $map[ $id ] );
        update_option( self::PKG_PRODUCTS, $map, false );
    }

    /* ---------------- privacy ---------------- */

    public static function forget_user( $id, $reassign = null, $user = null ) {
        $email = $user instanceof WP_User ? $user->user_email : '';
        self::forget_customer( (int) $id, (string) $email );
    }

    public static function register_eraser( $erasers ) {
        $erasers['qwoo-appointments'] = [ 'eraser_friendly_name' => 'Appointments', 'callback' => [ __CLASS__, 'erase_email' ] ];
        return $erasers;
    }

    public static function erase_email( $email, $page = 1 ) {
        $n = self::erase_by_email( (string) $email );
        return [ 'items_removed' => (bool) $n, 'items_retained' => false, 'messages' => [], 'done' => true ];
    }
}

Qwoo_Appointments::init();
