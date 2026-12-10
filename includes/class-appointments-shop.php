<?php
if ( ! defined( 'ABSPATH' ) ) exit;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Automattic\WooCommerce\StoreApi\Schemas\V1\CartItemSchema;

/**
 * Appointments on the storefront (the Booking block, the booking page, My account):
 * the public routes, and a paid booking's way through the cart and the checkout.
 *
 *   GET  appointments/services       what can be booked (the block's list)
 *   GET  appointments/times          free times of a service between two dates
 *   POST appointments/hold           keeps a time for 10 minutes → { hold }
 *   POST appointments/release        lets it go
 *   POST appointments/details        the form (a paid booking, before the cart)
 *   POST appointments/book           the form + confirm (free, or pay there)
 *   GET  appointments/manage         a booking by its link (id + key)
 *   POST appointments/manage         cancel or move it by its link
 *   GET  appointments/ics            the booking as a calendar file (id + key)
 *   GET  appointments/feed           the owner's subscribe link (key)
 *   GET  appointments/mine           the signed-in shopper's bookings
 *
 * A paid booking: the block holds the time, saves the form, then adds the service's
 * hidden product with qwoo_booking { hold } (Store API add-item). The cart line keeps
 * the hold for 30 minutes, the placed order for 60; paying confirms it.
 * Limits are counted in the callbacks, never in permission_callback.
 */
class Qwoo_Appointments_Shop {

    const NS   = 'qwoo/v1';
    const ITEM = 'qwoo_booking';
    private static $listing = false;

    public static function init() {
        add_action( 'rest_api_init', [ __CLASS__, 'routes' ] );
        add_action( 'init', [ __CLASS__, 'register_store_api' ] );
        add_filter( 'woocommerce_store_api_add_to_cart_data', [ __CLASS__, 'add_to_cart_data' ], 10, 2 );
        add_filter( 'woocommerce_add_to_cart_validation', [ __CLASS__, 'validate_add' ], 10, 6 );
        add_action( 'woocommerce_before_calculate_totals', [ __CLASS__, 'set_prices' ], 20 );
        add_filter( 'woocommerce_get_item_data', [ __CLASS__, 'item_data' ], 10, 2 );
        add_action( 'woocommerce_checkout_create_order_line_item', [ __CLASS__, 'order_line' ], 10, 3 );
        add_action( 'woocommerce_store_api_checkout_order_processed', [ __CLASS__, 'on_placed' ], 6 );
        add_action( 'woocommerce_order_status_changed', [ __CLASS__, 'on_status' ], 20, 4 );
        add_filter( 'woocommerce_order_item_get_formatted_meta_data', [ __CLASS__, 'hide_item_meta' ], 20, 2 );
        add_action( 'woocommerce_remove_cart_item', [ __CLASS__, 'on_remove' ], 10, 2 );
        // The hidden products behind paid services stay out of product lists and search.
        add_filter( 'rest_request_before_callbacks', [ __CLASS__, 'mark_product_list' ], 10, 3 );
        add_action( 'pre_get_posts', [ __CLASS__, 'hide_from_lists' ] );
        // A service shown as a product: grids say "Book" and open its page (the Booking calendar there).
        add_filter( 'woocommerce_product_has_options', static fn( $has, $product = null ) => $has || ( $product instanceof WC_Product && self::is_booking_product( $product ) ), 10, 2 );
    }

    private static function l( string $en, string $he ): string { return Qwoo_Appointments::l( $en, $he ); }

    private static function limited( string $action, int $max, int $seconds ): bool {
        return Qwoo_Appointments::port()->limit( $action, $max, $seconds );
    }

    private static function slow_down(): WP_REST_Response {
        return new WP_REST_Response( [ 'message' => self::l( 'Too many tries. Please wait a minute.', 'יותר מדי ניסיונות. אפשר לחכות דקה.' ) ], 429 );
    }

    private static function fail( WP_Error $e ): WP_REST_Response {
        $data = $e->get_error_data();
        return new WP_REST_Response( [ 'code' => $e->get_error_code(), 'message' => $e->get_error_message() ], (int) ( is_array( $data ) ? ( $data['status'] ?? 400 ) : 400 ) );
    }

    private static function no_cache( $data, int $status = 200 ): WP_REST_Response {
        $r = new WP_REST_Response( $data, $status );
        $r->header( 'Cache-Control', 'no-store, max-age=0' );
        return $r;
    }

    public static function routes() {
        $open = [ 'permission_callback' => '__return_true' ];
        register_rest_route( self::NS, '/appointments/services', [ 'methods' => 'GET', 'callback' => [ __CLASS__, 'rest_services' ] ] + $open );
        register_rest_route( self::NS, '/appointments/times', [ 'methods' => 'GET', 'callback' => [ __CLASS__, 'rest_times' ] ] + $open );
        register_rest_route( self::NS, '/appointments/hold', [ 'methods' => 'POST', 'callback' => [ __CLASS__, 'rest_hold' ] ] + $open );
        register_rest_route( self::NS, '/appointments/release', [ 'methods' => 'POST', 'callback' => [ __CLASS__, 'rest_release' ] ] + $open );
        register_rest_route( self::NS, '/appointments/details', [ 'methods' => 'POST', 'callback' => [ __CLASS__, 'rest_details' ] ] + $open );
        register_rest_route( self::NS, '/appointments/book', [ 'methods' => 'POST', 'callback' => [ __CLASS__, 'rest_book' ] ] + $open );
        register_rest_route( self::NS, '/appointments/manage', [ 'methods' => [ 'GET', 'POST' ], 'callback' => [ __CLASS__, 'rest_manage' ] ] + $open );
        register_rest_route( self::NS, '/appointments/ics', [ 'methods' => 'GET', 'callback' => [ __CLASS__, 'rest_ics' ] ] + $open );
        // The stop link in ads (/n/<code>): GET asks, POST stops.
        register_rest_route( self::NS, '/appointments/news', [ 'methods' => [ 'GET', 'POST' ], 'callback' => [ __CLASS__, 'rest_news' ] ] + $open );
        register_rest_route( self::NS, '/appointments/feed', [ 'methods' => 'GET', 'callback' => [ __CLASS__, 'rest_feed' ] ] + $open );
        register_rest_route( self::NS, '/appointments/mine', [ 'methods' => 'GET', 'callback' => [ __CLASS__, 'rest_mine' ], 'permission_callback' => 'qwoo_require_login' ] );
        // Phase 6a: the waitlist, its kept-time link, packages (check a code, buy one).
        register_rest_route( self::NS, '/appointments/waitlist', [ 'methods' => 'POST', 'callback' => [ __CLASS__, 'rest_waitlist' ] ] + $open );
        register_rest_route( self::NS, '/appointments/claim', [ 'methods' => 'GET', 'callback' => [ __CLASS__, 'rest_claim' ] ] + $open );
        register_rest_route( self::NS, '/appointments/pass', [ 'methods' => 'GET', 'callback' => [ __CLASS__, 'rest_pass' ] ] + $open );
        register_rest_route( self::NS, '/appointments/pass/start', [ 'methods' => 'POST', 'callback' => [ __CLASS__, 'rest_pass_start' ] ] + $open );
    }

    /* ---------------- what shoppers see ---------------- */

    public static function public_service( array $s ): array {
        return [
            'id' => (int) $s['id'], 'name' => $s['name'], 'description' => $s['description'], 'category' => $s['category'],
            'image' => $s['image'] ? (string) wp_get_attachment_image_url( $s['image'], 'medium_large' ) : '',
            'duration' => (int) $s['duration'], 'price' => (float) $s['price'], 'pay' => $s['pay'], 'due_now' => Qwoo_Appointments::due_now( $s ),
            'capacity' => (int) $s['capacity'], 'max_seats' => (int) $s['max_seats'],
            'place' => [ 'type' => $s['place']['type'], 'text' => Qwoo_Appointments::place_text( $s ) ],
            'questions' => $s['questions'], 'product_id' => in_array( $s['pay'], [ 'full', 'deposit' ], true ) ? (int) $s['product_id'] : 0,
            'hidden' => $s['status'] === 'hidden',
            // Who gives it (first names and photos only), and whether "anyone available" is offered.
            'staff' => array_map( static function ( $id ) {
                $p = Qwoo_Appointments::staff_one( $id );
                return [ 'id' => $id, 'name' => $p['name'], 'bio' => $p['bio'], 'photo' => $p['photo'] ? (string) wp_get_attachment_image_url( $p['photo'], 'thumbnail' ) : '' ];
            }, Qwoo_Appointments::service_staff( $s ) ),
            'anyone' => (bool) $s['anyone'],
            'approval' => $s['approval'] === 'owner',
            // Phase 6a: add-ons, and whether it can be added to another service's visit.
            'addons' => Qwoo_Appointments::public_addons( $s ),
            'together' => ! empty( $s['together'] ),
            // Phase 6b: the rules shown before booking, and the form it asks for (its questions come when needed).
            'policy' => Qwoo_Appointments::policy( $s ),
            'form' => ( $sf = Qwoo_Appointments::service_form( $s ) ) ? [ 'name' => $sf[0]['name'], 'when' => $sf[1] ] : null,
        ];
    }

    public static function rest_services( WP_REST_Request $r ) {
        if ( ! Qwoo_Appointments::active() ) return self::no_cache( [ 'enabled' => false, 'services' => [] ] );
        $want = absint( $r->get_param( 'id' ) );
        $list = [];
        foreach ( Qwoo_Appointments::services( true ) as $s ) {
            if ( $s['status'] === 'hidden' && $s['id'] !== $want ) continue;
            $list[] = self::public_service( $s );
        }
        $settings = Qwoo_Appointments::settings();
        return self::no_cache( [
            'enabled' => true, 'services' => $list, 'tz' => wp_timezone_string(), 'currency' => get_woocommerce_currency(),
            'week_start' => (int) get_option( 'start_of_week', 0 ), 'terms' => $settings['terms'], 'confirm_text' => $settings['confirm_text'],
            'cancel_hours' => (int) $settings['rules']['cancel_hours'], 'today' => wp_date( 'Y-m-d' ),
            // Phase 6a: the waitlist and the packages customers can buy here (through the cart).
            'waitlist' => [ 'on' => $settings['waitlist']['on'], 'mode' => $settings['waitlist']['mode'] ],
            'packages' => array_values( array_map( static fn( $p ) => Qwoo_Appointments::public_package( $p ) + [ 'buy' => (bool) Qwoo_Appointments::package_product( (int) $p['id'] ) ], Qwoo_Appointments::packages( true ) ) ),
            // Any active package (also the ones only the owner sells): without one, the booking form hides "Have a package code?".
            'pass_codes' => (bool) array_filter( Qwoo_Appointments::packages(), static fn( $p ) => ( $p['status'] ?? '' ) === 'active' ),
            // Phase 6b: ask for a birthday / "send me news" at booking.
            'care' => [ 'birthday' => $settings['care']['birthday']['on'] && $settings['care']['birthday']['ask'], 'consent' => $settings['care']['birthday']['on'] || $settings['care']['winback']['on'], 'news' => Qwoo_Appointments::news_box( (string) $r->get_param( 'lang' ) ) ],
        ] );
    }

    private static function service_from( $id ): ?array {
        $s = Qwoo_Appointments::service( absint( $id ) );
        return $s && $s['status'] !== 'off' && Qwoo_Appointments::active() ? $s : null;
    }

    public static function rest_times( WP_REST_Request $r ) {
        if ( self::limited( 'times', 120, 60 ) ) return self::slow_down();
        $s = self::service_from( $r->get_param( 'service' ) );
        if ( ! $s ) return self::no_cache( [ 'message' => self::l( 'This service can\'t be booked right now.', 'אי אפשר לקבוע את השירות הזה כרגע.' ) ], 404 );
        Qwoo_Appointments::expire_holds();
        // Add-ons / services added to the visit make it longer.
        $v = Qwoo_Appointments::visit( $s, (string) $r->get_param( 'parts' ) );
        if ( is_wp_error( $v ) ) return self::fail( $v );
        $days = Qwoo_Appointments::free_times( $v[0], (string) $r->get_param( 'from' ), (string) $r->get_param( 'to' ), [ 'seats' => max( 1, (int) $r->get_param( 'seats' ) ), 'staff' => absint( $r->get_param( 'staff' ) ), 'with_taken' => (bool) $r->get_param( 'taken' ) ] );
        // Who is free stays on the store: the shopper sees times only.
        foreach ( $days as $date => $list ) {
            $days[ $date ] = array_map( static fn( $slot ) => array_diff_key( $slot, [ 'staff' => 1 ] ), $list );
        }
        return self::no_cache( [ 'days' => (object) $days ] );
    }

    public static function rest_hold( WP_REST_Request $r ) {
        if ( self::limited( 'hold', 15, 600 ) ) return self::slow_down();
        $in = (array) $r->get_json_params();
        $s  = self::service_from( $in['service'] ?? 0 );
        if ( ! $s ) return self::no_cache( [ 'message' => self::l( 'This service can\'t be booked right now.', 'אי אפשר לקבוע את השירות הזה כרגע.' ) ], 404 );
        $start = Qwoo_Appointments::parse_start( $in['start'] ?? '' );
        if ( ! $start ) return self::no_cache( [ 'message' => self::l( 'Pick a time.', 'צריך לבחור זמן.' ) ], 400 );
        $v = Qwoo_Appointments::visit( $s, $in['parts'] ?? [] );
        if ( is_wp_error( $v ) ) return self::fail( $v );
        $held = Qwoo_Appointments::hold( $v[0], $start, (int) ( $in['seats'] ?? 1 ), absint( $in['staff'] ?? 0 ), $v[1] );
        return is_wp_error( $held ) ? self::fail( $held ) : self::no_cache( $held );
    }

    /* ---------------- phase 6a: waitlist and packages ---------------- */

    public static function rest_waitlist( WP_REST_Request $r ) {
        if ( self::limited( 'waitlist', 10, 600 ) ) return self::slow_down();
        $in = (array) $r->get_json_params();
        $s  = self::service_from( $in['service'] ?? 0 );
        if ( ! $s ) return self::no_cache( [ 'message' => self::l( 'This service can\'t be booked right now.', 'אי אפשר לקבוע את השירות הזה כרגע.' ) ], 404 );
        if ( trim( (string) ( $in['website'] ?? '' ) ) !== '' ) return self::no_cache( [ 'message' => self::l( 'Please try again.', 'אפשר לנסות שוב.' ) ], 400 );
        $done = Qwoo_Appointments::waitlist_join( $s, $in );
        return is_wp_error( $done ) ? self::fail( $done ) : self::no_cache( $done );
    }

    public static function rest_claim( WP_REST_Request $r ) {
        if ( self::limited( 'claim', 30, 600 ) ) return self::slow_down();
        $done = Qwoo_Appointments::waitlist_claim( (string) $r->get_param( 'token' ) );
        return is_wp_error( $done ) ? self::fail( $done ) : self::no_cache( $done );
    }

    public static function rest_pass( WP_REST_Request $r ) {
        if ( self::limited( 'pass', 20, 600 ) ) return self::slow_down();
        $done = Qwoo_Appointments::pass_check( (string) $r->get_param( 'code' ), absint( $r->get_param( 'service' ) ), sanitize_email( (string) $r->get_param( 'email' ) ) );
        return is_wp_error( $done ) ? self::fail( $done ) : self::no_cache( array_diff_key( $done, [ 'id' => 1 ] ) );
    }

    /** Buying a package: a pass waiting for its payment, then the cart (its hidden product) and the checkout. */
    public static function rest_pass_start( WP_REST_Request $r ) {
        if ( self::limited( 'pass_start', 10, 600 ) ) return self::slow_down();
        $in  = (array) $r->get_json_params();
        $pkg = Qwoo_Appointments::package( absint( $in['package'] ?? 0 ) );
        $pid = $pkg ? Qwoo_Appointments::package_product( (int) $pkg['id'] ) : 0;
        if ( ! $pkg || $pkg['status'] !== 'active' || ! $pkg['online'] || ! $pid || ! Qwoo_Appointments::active() ) return self::no_cache( [ 'message' => self::l( 'This package can\'t be bought online right now.', 'אי אפשר לקנות את החבילה הזאת באתר כרגע.' ) ], 404 );
        $name  = sanitize_text_field( (string) ( $in['name'] ?? '' ) );
        $email = sanitize_email( (string) ( $in['email'] ?? '' ) );
        if ( $name === '' || ! is_email( $email ) ) return self::no_cache( [ 'message' => self::l( 'Please write your name and email.', 'צריך לכתוב שם ומייל.' ) ], 400 );
        $id = Qwoo_Appointments::pass_create( $pkg, [ 'name' => $name, 'email' => $email, 'phone' => (string) ( $in['phone'] ?? '' ) ], 'online', 'pending' );
        $row = $id ? Qwoo_Appointments::pass_row( $id ) : null;
        if ( ! $row ) return self::no_cache( [ 'message' => self::l( 'Something went wrong. Please try again.', 'משהו השתבש. אפשר לנסות שוב.' ) ], 500 );
        return self::no_cache( [ 'product_id' => $pid, 'hold' => (string) $row['code'], 'price' => (float) $pkg['price'], 'name' => $pkg['name'] ] );
    }

    public static function rest_release( WP_REST_Request $r ) {
        $in = (array) $r->get_json_params();
        Qwoo_Appointments::release_hold( (string) ( $in['hold'] ?? '' ) );
        return self::no_cache( [ 'ok' => true ] );
    }

    /** The held booking behind a token, still held, with its service. */
    private static function held( string $token ) {
        $b = Qwoo_Appointments::booking_by_hold( $token );
        if ( ! $b || $b['status'] !== 'held' || strtotime( $b['hold_until'] . ' UTC' ) < time() ) {
            return new WP_Error( 'expired', self::l( 'We couldn\'t keep that time any longer. Please pick it again.', 'לא יכולנו לשמור את הזמן הזה יותר. אפשר לבחור אותו שוב.' ), [ 'status' => 410 ] );
        }
        $s = Qwoo_Appointments::service( (int) $b['service_id'] );
        if ( ! $s ) return new WP_Error( 'service', self::l( 'This service can\'t be booked right now.', 'אי אפשר לקבוע את השירות הזה כרגע.' ), [ 'status' => 404 ] );
        return [ $b, $s ];
    }

    public static function rest_details( WP_REST_Request $r ) {
        if ( self::limited( 'details', 30, 600 ) ) return self::slow_down();
        $in   = (array) $r->get_json_params();
        $held = self::held( (string) ( $in['hold'] ?? '' ) );
        if ( is_wp_error( $held ) ) return self::fail( $held );
        [ $b, $s ] = $held;
        $d = Qwoo_Appointments::clean_details( $s, $in );
        if ( is_wp_error( $d ) ) return self::fail( $d );
        Qwoo_Appointments::save_details( (int) $b['id'], $d );
        // Phase 6b: no-show rule, the form asked at booking, birthday.
        $gate = Qwoo_Appointments::before_book( Qwoo_Appointments::booking( (int) $b['id'] ), $s, $in );
        if ( is_wp_error( $gate ) ) return self::gate( $gate );
        return self::no_cache( [ 'ok' => true, 'product_id' => (int) $s['product_id'] ] );
    }

    public static function rest_book( WP_REST_Request $r ) {
        if ( self::limited( 'book', 10, 600 ) ) return self::slow_down();
        $in   = (array) $r->get_json_params();
        $held = self::held( (string) ( $in['hold'] ?? '' ) );
        if ( is_wp_error( $held ) ) return self::fail( $held );
        [ $b, $s ] = $held;
        // Phase 6a: a package session pays for it (no checkout then).
        $code = trim( (string) ( $in['pass'] ?? '' ) );
        if ( $code === '' && in_array( $s['pay'], [ 'full', 'deposit' ], true ) && (float) $b['due_now'] > 0 ) return self::no_cache( [ 'message' => self::l( 'This service is paid at checkout.', 'השירות הזה משולם בקופה.' ) ], 400 );
        $d = Qwoo_Appointments::clean_details( $s, $in );
        if ( is_wp_error( $d ) ) return self::fail( $d );
        // Honeypot: a field people never see.
        if ( trim( (string) ( $in['website'] ?? '' ) ) !== '' ) return self::no_cache( [ 'message' => self::l( 'Please try again.', 'אפשר לנסות שוב.' ) ], 400 );
        Qwoo_Appointments::save_details( (int) $b['id'], $d );
        // Phase 6b: no-show rule, the form asked at booking, birthday.
        $gate = Qwoo_Appointments::before_book( Qwoo_Appointments::booking( (int) $b['id'] ), $s, $in, $code !== '' );
        if ( is_wp_error( $gate ) ) return self::gate( $gate );
        if ( $code !== '' ) {
            if ( self::limited( 'pass', 20, 600 ) ) return self::slow_down();
            $used = Qwoo_Appointments::pass_use( (int) $b['id'], $code );
            if ( is_wp_error( $used ) ) return self::fail( $used );
        }
        if ( ! Qwoo_Appointments::confirm( (int) $b['id'] ) ) {
            if ( $code !== '' ) Qwoo_Appointments::pass_release( (int) $b['id'] );
            return self::no_cache( [ 'message' => self::l( 'That time was just taken. Please pick another one.', 'הזמן הזה נתפס הרגע. אפשר לבחור זמן אחר.' ) ], 409 );
        }
        $b = Qwoo_Appointments::booking( (int) $b['id'] );
        return self::no_cache( self::shopper_view( $b ) + [ 'key' => Qwoo_Appointments::key( (int) $b['id'], (string) $b['email'] ) ] );
    }

    /** A before-booking refusal with its code (and the form to fill in). */
    private static function gate( WP_Error $e ) {
        $data = (array) $e->get_error_data();
        return self::no_cache( Qwoo_Appointments::gate_body( $e ), (int) ( $data['status'] ?? 400 ) );
    }

    /** A booking as its shopper sees it. */
    public static function shopper_view( array $b ): array {
        $s     = Qwoo_Appointments::service( (int) $b['service_id'] );
        $start = (int) strtotime( $b['start_utc'] . ' UTC' );
        $on    = in_array( $b['status'], [ 'confirmed', 'pending', 'requested' ], true ) && $start > time();
        $hours = $s && array_key_exists( 'cancel_hours', $s['rules'] ) ? (int) $s['rules']['cancel_hours'] : (int) Qwoo_Appointments::settings()['rules']['cancel_hours'];
        $moves = (int) Qwoo_Appointments::settings()['rules']['moves'];
        $in_time = $start - $hours * HOUR_IN_SECONDS > time();
        $card  = Qwoo_Appointments::email_card( $b );
        [ $can_answer, $answer_until ] = Qwoo_Appointments::answer_window( $b );
        return [
            // "Are you coming?" (the service asks before the appointment).
            'confirm' => (string) ( $b['confirm_state'] ?? '' ), 'can_answer' => $can_answer, 'answer_until' => $answer_until ? gmdate( 'Y-m-d\TH:i:s\Z', $answer_until ) : '',
            'id' => (int) $b['id'], 'service_id' => (int) $b['service_id'], 'service' => $s ? $s['name'] : '', 'status' => (string) $b['status'],
            'start' => gmdate( 'Y-m-d\TH:i:s\Z', $start ), 'end' => gmdate( 'Y-m-d\TH:i:s\Z', strtotime( $b['end_utc'] . ' UTC' ) ),
            'local' => wp_date( 'Y-m-d H:i', $start ), 'tz' => wp_timezone_string(), 'seats' => (int) $b['seats'], 'place' => (string) $b['place'],
            'video' => $s && $s['place']['type'] === 'video' && $b['status'] === 'confirmed' ? ( (string) $b['video'] ?: (string) $s['place']['link'] ) : '',
            'price' => (float) $b['price'], 'due_now' => (float) $b['due_now'], 'currency' => (string) $b['currency'], 'paid' => (bool) $b['order_id'],
            'name' => (string) $b['name'], 'rows' => $card['rows'],
            // A request can always be taken back before it starts; a booking only in time.
            'can_cancel' => $on && ( $in_time || $b['status'] === 'requested' ), 'can_move' => $on && $in_time && $b['status'] !== 'requested' && (int) $b['moves'] < $moves && $s && $s['status'] !== 'off',
            'staff' => ( $p = Qwoo_Appointments::staff_one( (int) $b['staff_id'] ) ) ? $p['name'] : '', 'staff_id' => (int) $b['staff_id'],
            'cancel_hours' => $hours, 'google' => $card['google'], 'outlook' => $card['outlook'],
            'ics' => $b['email'] !== '' ? rtrim( (string) ( class_exists( 'Qwoo_Technical_Settings' ) ? Qwoo_Technical_Settings::get_primary_frontend_domain() : home_url() ), '/' ) . '/wp-json/qwoo/v1/appointments/ics?id=' . (int) $b['id'] . '&k=' . Qwoo_Appointments::key( (int) $b['id'], (string) $b['email'] ) : '',
            'refund' => $s ? ( array_key_exists( 'refund', $s['rules'] ) ? $s['rules']['refund'] : Qwoo_Appointments::settings()['rules']['refund'] ) : 'keep',
            // The booking page's blocks (Store builder → Shop pages → Booking page): the service's own
            // message, where it happens (an "Open in Maps" link only for a place), the store's contact
            // details, and "Book again" (the service's product page, when it's shown as a product).
            'page_message' => $s ? (string) ( $s['page_message'] ?? '' ) : '',
            'place_type'   => $s ? (string) $s['place']['type'] : '',
            'contact'      => self::store_contact(),
            'again'        => $s && $s['status'] !== 'off' && ! empty( $s['in_shop'] ) && (int) $s['product_id'] ? '/product/' . rawurlencode( (string) get_post_field( 'post_name', (int) $s['product_id'] ) ) : '',
            // Phase 6a: add-ons / extra services, and the package that paid for it.
            'parts'        => array_map( static fn( $x ) => [ 'name' => (string) $x['name'], 'minutes' => (int) $x['minutes'], 'price' => (float) $x['price'] ], Qwoo_Appointments::parts_of( $b ) ),
            'pass'         => (int) ( $b['pass_id'] ?? 0 ) && ( $pr = Qwoo_Appointments::pass_row( (int) $b['pass_id'] ) ) ? Qwoo_Appointments::pass_view( $pr, false ) : null,
        ] + Qwoo_Appointments::shopper_care( $b );
    }

    /** The store's own phone and email (Settings → contact details), for the booking page's contact line. */
    private static function store_contact(): array {
        return (array) Qwoo_Appointments::port()->profile( 'contact' );
    }

    public static function rest_manage( WP_REST_Request $r ) {
        if ( self::limited( 'manage', 40, 600 ) ) return self::slow_down();
        $in = $r->get_method() === 'POST' ? (array) $r->get_json_params() : $r->get_query_params();
        $b  = Qwoo_Appointments::booking( absint( $in['id'] ?? 0 ) );
        // The same answer for a wrong id or a wrong key.
        if ( ! $b || ! Qwoo_Appointments::check_key( $b, (string) ( $in['k'] ?? '' ) ) ) {
            return self::no_cache( [ 'message' => self::l( 'This link doesn\'t open a booking. Check the link in your email.', 'הקישור הזה לא פותח תור. כדאי לבדוק את הקישור במייל.' ) ], 404 );
        }
        if ( $r->get_method() === 'POST' ) {
            $view = self::shopper_view( $b );
            $act  = (string) ( $in['action'] ?? '' );
            if ( $act === 'cancel' ) {
                if ( ! $view['can_cancel'] ) return self::no_cache( [ 'message' => self::l( 'It\'s too late to cancel online. Please contact us.', 'כבר מאוחר לבטל באתר. אפשר ליצור איתנו קשר.' ) ], 403 );
                $done = Qwoo_Appointments::cancel( (int) $b['id'], 'shopper' );
                if ( is_wp_error( $done ) ) return self::fail( $done );
            } elseif ( $act === 'coming' || $act === 'not_coming' ) {
                // Answering the question may cancel even after the online-cancel deadline: the store asked.
                if ( ! $view['can_answer'] ) return self::no_cache( [ 'message' => self::l( 'It\'s too late to answer online. Please contact us.', 'כבר מאוחר לענות באתר. אפשר ליצור איתנו קשר.' ) ], 403 );
                $done = Qwoo_Appointments::answer( (int) $b['id'], $act === 'coming' );
                if ( is_wp_error( $done ) ) return self::fail( $done );
            } elseif ( $act === 'move' ) {
                if ( ! $view['can_move'] ) return self::no_cache( [ 'message' => self::l( 'This booking can\'t be moved online. Please contact us.', 'אי אפשר להזיז את התור הזה באתר. אפשר ליצור איתנו קשר.' ) ], 403 );
                $done = Qwoo_Appointments::move( (int) $b['id'], Qwoo_Appointments::parse_start( $in['start'] ?? '' ), 'shopper' );
                if ( is_wp_error( $done ) ) return self::fail( $done );
            } elseif ( in_array( $act, [ 'form', 'optout', 'optin', 'news_on' ], true ) ) {
                // Phase 6b: the form before the visit; stopping the come-back messages.
                if ( $act === 'form' && self::limited( 'form', 10, 600 ) ) return self::slow_down();
                $done = Qwoo_Appointments::shopper_care_act( $b, $act, $in );
                if ( is_wp_error( $done ) ) return self::fail( $done );
            } else {
                return self::no_cache( [ 'message' => 'Unknown action.' ], 400 );
            }
            $b = Qwoo_Appointments::booking( (int) $b['id'] );
        }
        return self::no_cache( self::shopper_view( $b ) );
    }

    /** The stop page: no sign-in, nothing personal shown; opening it stops nothing (mail scanners open links too). */
    public static function rest_news( WP_REST_Request $r ) {
        if ( self::limited( 'news', 30, 600 ) ) return self::slow_down();
        $in  = $r->get_method() === 'POST' ? (array) $r->get_json_params() : [];
        $out = Qwoo_Appointments::news_page( (string) ( $in['t'] ?? $r->get_param( 't' ) ), $r->get_method() === 'POST' && ( $in['action'] ?? '' ) === 'stop' );
        return is_wp_error( $out ) ? self::fail( $out ) : self::no_cache( $out );
    }

    public static function rest_ics( WP_REST_Request $r ) {
        if ( self::limited( 'ics', 30, 600 ) ) return self::slow_down();
        $b = Qwoo_Appointments::booking( absint( $r->get_param( 'id' ) ) );
        if ( ! $b || ! Qwoo_Appointments::check_key( $b, (string) $r->get_param( 'k' ) ) ) return new WP_REST_Response( [ 'message' => 'Not found.' ], 404 );
        self::calendar_out( Qwoo_Appointments::ics_for( $b ), 'booking-' . (int) $b['id'] . '.ics' );
    }

    public static function rest_feed( WP_REST_Request $r ) {
        if ( self::limited( 'feed', 60, 3600 ) ) return self::slow_down();
        $text = Qwoo_Appointments::feed( (string) $r->get_param( 'k' ) );
        if ( $text === null ) return new WP_REST_Response( [ 'message' => 'Not found.' ], 404 );
        self::calendar_out( $text, 'bookings.ics', false );
    }

    private static function calendar_out( string $text, string $name, bool $download = true ): void {
        nocache_headers();
        header( 'Content-Type: text/calendar; charset=utf-8' );
        header( 'Content-Disposition: ' . ( $download ? 'attachment' : 'inline' ) . '; filename="' . $name . '"' );
        header( 'X-Robots-Tag: noindex' );
        header( 'X-Content-Type-Options: nosniff' );
        echo $text; // phpcs:ignore -- a calendar file, built from escaped values
        exit;
    }

    public static function rest_mine( WP_REST_Request $r ) {
        $user = wp_get_current_user();
        if ( ! $user->ID ) return self::no_cache( [ 'bookings' => [] ] );
        // Only bookings made while signed in to this account (or tied to it by its order):
        // a guest can type any email, so an email match proves nothing.
        $rows = Qwoo_Appointments::customer_bookings( (int) $user->ID, 100 );
        $out = [];
        foreach ( $rows as $b ) {
            $v = self::shopper_view( $b );
            if ( $b['email'] !== '' ) $v['key'] = Qwoo_Appointments::key( (int) $b['id'], (string) $b['email'] );
            $out[] = $v;
        }
        return self::no_cache( [ 'bookings' => $out ] );
    }

    /* ---------------- the cart and the checkout ---------------- */

    /** Cart lines say which booking they hold (the storefront keeps each one as its own line). */
    public static function register_store_api() {
        if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) return;
        woocommerce_store_api_register_endpoint_data( [
            'endpoint'        => CartItemSchema::IDENTIFIER,
            'namespace'       => 'qwoo_booking',
            'data_callback'   => [ __CLASS__, 'cart_item_ext' ],
            'schema_callback' => static fn() => [],
        ] );
        // Products that are services: the storefront draws the Booking calendar for them.
        woocommerce_store_api_register_endpoint_data( [
            'endpoint'        => \Automattic\WooCommerce\StoreApi\Schemas\V1\ProductSchema::IDENTIFIER,
            'namespace'       => 'qwoo_booking',
            'data_callback'   => static function ( $product ) {
                if ( ! $product instanceof WC_Product || ! self::is_booking_product( $product ) ) return [];
                $svc = Qwoo_Appointments::service_of_product( $product->get_id() );
                return $svc ? [ 'service_id' => (int) $svc['id'], 'duration' => (int) $svc['duration'], 'pay' => $svc['pay'] ] : [];
            },
            'schema_callback' => static fn() => [],
        ] );
    }

    public static function cart_item_ext( $item ): array {
        $pass = is_array( $item ) ? (int) ( $item[ self::ITEM ]['pass'] ?? 0 ) : 0;
        if ( $pass ) {
            $row = Qwoo_Appointments::pass_row( $pass );
            if ( ! $row ) return [];
            $v = Qwoo_Appointments::pass_view( $row, false );
            return [ 'key' => (string) ( $item[ self::ITEM ]['hold'] ?? '' ), 'hold' => (string) ( $item[ self::ITEM ]['hold'] ?? '' ), 'when' => sprintf( self::l( '%d sessions', '%d כניסות' ), (int) $v['total'] ), 'place' => '', 'until' => '', 'kept' => in_array( $row['status'], [ 'pending', 'active' ], true ) ];
        }
        $hold = is_array( $item ) ? (string) ( $item[ self::ITEM ]['hold'] ?? '' ) : '';
        $id   = is_array( $item ) ? (int) ( $item[ self::ITEM ]['id'] ?? 0 ) : 0;
        $b    = $id ? Qwoo_Appointments::booking( $id ) : null;
        if ( $hold === '' || ! $b ) return [];
        return [
            'key'   => $hold,
            'hold'  => $hold,
            'when'  => Qwoo_Appointments::when_text( $b ),
            'place' => (string) $b['place'],
            'until' => $b['hold_until'] ? gmdate( 'c', strtotime( $b['hold_until'] . ' UTC' ) ) : '',
            'kept'  => in_array( $b['status'], [ 'held', 'pending', 'confirmed' ], true ),
        ];
    }

    private static function is_booking_product( $product ): bool {
        $id = $product instanceof WC_Product ? $product->get_id() : (int) $product;
        return $id && in_array( $id, Qwoo_Appointments::product_ids(), true );
    }

    public static function add_to_cart_data( $data, $request ) {
        $product = wc_get_product( (int) ( $data['id'] ?? 0 ) );
        if ( ! $product || ! self::is_booking_product( $product ) ) return $data;
        $given = $request['qwoo_booking'] ?? null;
        // A package (punch card): its pass waits for this order's payment.
        $pkg_id = (int) $product->get_meta( '_qwoo_appt_package' );
        if ( $pkg_id ) {
            $row = Qwoo_Appointments::pass_by_code( is_array( $given ) ? (string) ( $given['hold'] ?? '' ) : '' );
            if ( ! $row || $row['status'] !== 'pending' || (int) $row['package_id'] !== $pkg_id ) {
                throw new RouteException( 'qwoo_booking_details', esc_html( self::l( 'Choose the package again.', 'צריך לבחור את החבילה שוב.' ) ), 400 );
            }
            $data['quantity']                     = 1;
            $data['cart_item_data'][ self::ITEM ] = [ 'pass' => (int) $row['id'], 'hold' => (string) $row['code'] ];
            return $data;
        }
        $held  = self::held( is_array( $given ) ? (string) ( $given['hold'] ?? '' ) : '' );
        if ( is_wp_error( $held ) ) throw new RouteException( 'qwoo_booking_expired', esc_html( $held->get_error_message() ), 410 );
        [ $b, $s ] = $held;
        if ( (int) $s['product_id'] !== $product->get_id() || $b['email'] === '' ) {
            throw new RouteException( 'qwoo_booking_details', esc_html( self::l( 'Choose a time and fill in your details first.', 'צריך לבחור זמן ולמלא פרטים קודם.' ) ), 400 );
        }
        Qwoo_Appointments::extend_hold( (int) $b['id'], Qwoo_Appointments::CART_MIN );
        $data['quantity']                     = 1;
        $data['cart_item_data'][ self::ITEM ] = [ 'id' => (int) $b['id'], 'hold' => (string) $b['hold_token'] ];
        return $data;
    }

    public static function validate_add( $ok, $product_id, $quantity, $variation_id = 0, $variations = [], $cart_item_data = [] ) {
        if ( $ok && self::is_booking_product( (int) $product_id ) && empty( $cart_item_data[ self::ITEM ] ) ) {
            wc_add_notice( self::l( 'Book this on the booking page.', 'את זה קובעים בעמוד קביעת התור.' ), 'error' );
            return false;
        }
        return $ok;
    }

    public static function set_prices( $cart ) {
        if ( ! $cart instanceof WC_Cart ) return;
        foreach ( $cart->get_cart() as $item ) {
            $pass = (int) ( $item[ self::ITEM ]['pass'] ?? 0 );
            if ( $pass && isset( $item['data'] ) && $item['data'] instanceof WC_Product ) {
                $row = Qwoo_Appointments::pass_row( $pass );
                if ( $row ) $item['data']->set_price( (float) $row['price'] );
                continue;
            }
            $id = (int) ( $item[ self::ITEM ]['id'] ?? 0 );
            if ( ! $id || ! isset( $item['data'] ) || ! $item['data'] instanceof WC_Product ) continue;
            $b = Qwoo_Appointments::booking( $id );
            if ( $b ) $item['data']->set_price( (float) $b['due_now'] );
        }
    }

    public static function item_data( $data, $item ) {
        $pass = (int) ( $item[ self::ITEM ]['pass'] ?? 0 );
        if ( $pass && ( $row = Qwoo_Appointments::pass_row( $pass ) ) ) {
            $data[] = [ 'key' => self::l( 'Sessions', 'כניסות' ), 'value' => (string) (int) $row['total'] ];
            return $data;
        }
        $id = (int) ( $item[ self::ITEM ]['id'] ?? 0 );
        $b  = $id ? Qwoo_Appointments::booking( $id ) : null;
        if ( ! $b ) return $data;
        $data[] = [ 'key' => self::l( 'When', 'מתי' ), 'value' => Qwoo_Appointments::when_text( $b ) ];
        if ( (int) $b['seats'] > 1 ) $data[] = [ 'key' => self::l( 'Places', 'מקומות' ), 'value' => (string) (int) $b['seats'] ];
        if ( $b['place'] !== '' ) $data[] = [ 'key' => self::l( 'Where', 'איפה' ), 'value' => (string) $b['place'] ];
        $rest = (float) $b['price'] - (float) $b['due_now'];
        if ( $rest > 0 ) $data[] = [ 'key' => self::l( 'To pay there', 'לתשלום במקום' ), 'value' => html_entity_decode( wp_strip_all_tags( wc_price( $rest ) ), ENT_QUOTES ) ];
        return $data;
    }

    public static function on_remove( $key, $cart ) {
        $item = $cart instanceof WC_Cart ? ( $cart->removed_cart_contents[ $key ] ?? $cart->get_cart_item( $key ) ) : null;
        $hold = is_array( $item ) ? (string) ( $item[ self::ITEM ]['hold'] ?? '' ) : '';
        if ( $hold !== '' ) Qwoo_Appointments::release_hold( $hold );
    }

    public static function order_line( $item, $cart_item_key, $values ) {
        $pass = (int) ( $values[ self::ITEM ]['pass'] ?? 0 );
        if ( $pass ) {
            $item->add_meta_data( '_qwoo_pass', $pass, true );
            return;
        }
        $id = (int) ( $values[ self::ITEM ]['id'] ?? 0 );
        $b  = $id ? Qwoo_Appointments::booking( $id ) : null;
        if ( ! $b ) return;
        $item->add_meta_data( '_qwoo_booking', $id, true );
        $item->add_meta_data( self::l( 'When', 'מתי' ), Qwoo_Appointments::when_text( $b ), true );
        if ( $b['place'] !== '' ) $item->add_meta_data( self::l( 'Where', 'איפה' ), (string) $b['place'], true );
    }

    public static function hide_item_meta( $meta, $item ) {
        return array_filter( (array) $meta, static fn( $m ) => ! in_array( $m->key ?? '', [ '_qwoo_booking', '_qwoo_pass' ], true ) );
    }

    private static function bookings_of( WC_Order $order ): array {
        $ids = [];
        foreach ( $order->get_items() as $item ) {
            $id = (int) $item->get_meta( '_qwoo_booking' );
            if ( $id ) $ids[] = $id;
        }
        return $ids;
    }

    /** Placing the order: the times are still held (or free again), and stay held while it's paid. */
    public static function on_placed( $order ) {
        if ( ! $order instanceof WC_Order ) return;
        foreach ( self::bookings_of( $order ) as $id ) {
            $b = Qwoo_Appointments::booking( $id );
            if ( ! $b ) continue;
            $mine = (int) $b['order_id'] === $order->get_id() || ! $b['order_id'];
            $ok   = $mine && in_array( $b['status'], [ 'held', 'pending', 'confirmed' ], true ) && ( $b['status'] === 'confirmed' || ! $b['hold_until'] || strtotime( $b['hold_until'] . ' UTC' ) > time() );
            if ( ! $ok ) {
                throw new RouteException( 'qwoo_booking_expired', esc_html( self::l( 'We couldn\'t keep the time you chose any longer. Remove it from your cart and choose it again.', 'לא יכולנו לשמור יותר את הזמן שבחרת. אפשר להסיר אותו מהעגלה ולבחור אותו שוב.' ) ), 409 );
            }
            if ( $b['status'] !== 'confirmed' ) {
                Qwoo_Appointments::mark_pending( $id, $order->get_id(), (int) $order->get_customer_id() ?: (int) $b['customer_id'], Qwoo_Appointments::ORDER_MIN );
            }
        }
    }

    public static function on_status( $order_id, $from, $to, $order ) {
        if ( ! $order instanceof WC_Order ) $order = wc_get_order( $order_id );
        if ( ! $order ) return;
        // Packages bought in this order: paid = the customer gets the code; cancelled / refunded = closed.
        foreach ( $order->get_items() as $item ) {
            $pass = (int) $item->get_meta( '_qwoo_pass' );
            if ( ! $pass ) continue;
            if ( in_array( $to, wc_get_is_paid_statuses(), true ) ) Qwoo_Appointments::pass_activate( $pass, $order->get_id() );
            elseif ( $to === 'refunded' ) Qwoo_Appointments::pass_update( [ 'id' => $pass, 'action' => 'refunded', 'note' => 'Order #' . $order->get_id() ] );
            elseif ( in_array( $to, [ 'cancelled', 'failed' ], true ) ) Qwoo_Appointments::pass_update( [ 'id' => $pass, 'action' => 'cancel', 'why' => 'Order #' . $order->get_id() ] );
        }
        foreach ( self::bookings_of( $order ) as $id ) {
            $b = Qwoo_Appointments::booking( $id );
            if ( ! $b ) continue;
            if ( in_array( $to, wc_get_is_paid_statuses(), true ) ) {
                if ( ! Qwoo_Appointments::confirm( $id, $order->get_id() ) ) {
                    $order->add_order_note( self::l( 'This order paid for a booking whose time was taken in the meantime. Contact the customer to choose another time (Appointments → Calendar).', 'ההזמנה הזו שילמה על תור שהזמן שלו נתפס בינתיים. כדאי ליצור קשר עם הלקוח ולבחור זמן אחר (תורים ← יומן).' ) );
                }
            } elseif ( $to === 'on-hold' && $b['status'] === 'pending' ) {
                // Waiting for a bank transfer: the time stays kept until the owner decides.
                Qwoo_Appointments::keep_hold( $id );
            } elseif ( in_array( $to, [ 'cancelled', 'failed', 'refunded' ], true ) ) {
                Qwoo_Appointments::cancel( $id, 'order', $b['status'] === 'confirmed' );
            }
        }
    }

    /* ---------------- out of product lists ---------------- */

    public static function mark_product_list( $response, $handler, $request ) {
        // Lists of chosen products keep hidden services they name, except while Appointments is off (nothing can be booked).
        if ( $request instanceof WP_REST_Request && $request->get_route() === '/wc/store/v1/products' && ( ! $request->get_param( 'include' ) || ! Qwoo_Appointments::active() ) ) {
            self::$listing = true;
        }
        return $response;
    }

    public static function hide_from_lists( $query ) {
        if ( ! $query instanceof WP_Query ) return;
        $type = $query->get( 'post_type' );
        if ( $type !== 'product' && ! in_array( 'product', (array) $type, true ) ) return;
        // Product lists and searches on the storefront (the Store API), never a product asked for by id.
        if ( ! self::$listing && ! ( $query->is_search() && ! is_admin() ) ) return;
        $hidden = Qwoo_Appointments::hidden_product_ids();
        if ( $hidden ) $query->set( 'post__not_in', array_merge( (array) $query->get( 'post__not_in' ), $hidden ) );
    }
}

Qwoo_Appointments_Shop::init();
