<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Openly's demo stores (the shared demos backend, 2026-12-02): a shopper can browse, fill the cart and go to
 * the checkout, but placing the order stops before any payment with "This is a demo store · Build yours" and
 * the link to the platform's sign-up. The platform's setup script turns it on per sub-site:
 *
 *   option qwoo_demo_store = { on: true, build_url: "https://app.openly.co.il/…" }
 *
 * Normal stores never have the option, so nothing changes for them.
 */
class Qwoo_Demo_Store {

    const OPTION = 'qwoo_demo_store';

    public static function init() {
        // First: placing the order (POST /wc/store/v1/checkout) answers before WooCommerce checks anything else
        // (it would otherwise say a payment method is missing first).
        add_filter( 'rest_request_before_callbacks', [ __CLASS__, 'stop_rest' ], 5, 3 );
        // Fires while the Store API checkout reads the shopper's details, before any payment is taken.
        add_action( 'woocommerce_store_api_checkout_update_order_from_request', [ __CLASS__, 'stop_checkout' ], 1, 0 );
        // The classic checkout (not used by the storefront, but never a way around it).
        add_action( 'woocommerce_checkout_process', [ __CLASS__, 'stop_classic' ], 1 );
        // The storefront reads "demo" from the site pointer: rewrite it when the platform turns it on or off.
        foreach ( [ 'add_option_', 'update_option_', 'delete_option_' ] as $hook ) {
            add_action( $hook . self::OPTION, [ __CLASS__, 'pointer' ] );
        }
    }

    public static function pointer() {
        if ( class_exists( 'Qwoo_Site_Content' ) ) Qwoo_Site_Content::write_pointer();
    }

    public static function on() {
        $o = get_option( self::OPTION, [] );
        return is_array( $o ) && ! empty( $o['on'] );
    }

    /** Where "Build yours" goes: the platform's sign-up (https only), else ''. */
    public static function build_url() {
        $o   = get_option( self::OPTION, [] );
        $url = is_array( $o ) ? esc_url_raw( (string) ( $o['build_url'] ?? '' ) ) : '';
        return strpos( $url, 'https://' ) === 0 ? $url : '';
    }

    /** The message, in the store's language (Hebrew or English). */
    public static function message() {
        $he  = strpos( (string) get_locale(), 'he' ) === 0;
        $url = self::build_url();
        $msg = $he ? 'זו חנות לדוגמה, אז ההזמנה לא נשלחה · בנו חנות משלכם' : 'This is a demo store, so no order was placed · Build yours';
        return $url !== '' ? $msg . ': ' . $url : $msg;
    }

    /** For qwoo/v1/site and current.json: the storefront knows it's a demo before the shopper presses Place order. */
    public static function site_fields() {
        return self::on() ? [ 'demo' => [ 'build_url' => self::build_url() ] ] : [];
    }

    public static function stop_rest( $response, $handler, $request ) {
        if ( ! is_wp_error( $response ) && $request instanceof WP_REST_Request && $request->get_method() === 'POST'
            && preg_match( '#^/wc/store(/v\d+)?/checkout/?$#', (string) $request->get_route() ) && self::on() ) {
            // build_url: the storefront shows its own "This is a demo store · Build yours" card with this link.
            return new WP_Error( 'qwoo_demo_store', self::message(), [ 'status' => 400, 'build_url' => self::build_url() ] );
        }
        return $response;
    }

    public static function stop_checkout() {
        if ( ! self::on() ) {
            return;
        }
        if ( class_exists( '\Automattic\WooCommerce\StoreApi\Exceptions\RouteException' ) ) {
            throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'qwoo_demo_store', esc_html( self::message() ), 400 );
        }
        throw new Exception( self::message() );
    }

    public static function stop_classic() {
        if ( self::on() && function_exists( 'wc_add_notice' ) ) {
            wc_add_notice( esc_html( self::message() ), 'error' );
        }
    }
}

Qwoo_Demo_Store::init();
