<?php
if ( ! defined( 'ABSPATH' ) ) exit;

// Grow's API itself (no orders) is the shared pay core: lib/booking-core/pay (Openly_Pay_Grow), also used by the platform.
require_once dirname( __DIR__ ) . '/lib/booking-core/pay/pay.php';

/**
 * Grow (Meshulam) payments for Israeli stores, through Grow's Light API
 * (https://developers.grow.business/reference/introduction).
 *
 * Each method is its own WooCommerce payment method (Qwoo_Grow_Gateway):
 * credit card, Bit, Apple Pay and Google Pay, each with the page code Grow
 * gives the business for it. The owner enters their own Grow identifiers
 * (userId + page codes) in the dashboard; there's no platform apiKey.
 *
 * The flow (Grow's "payment process"):
 *   1. Checkout: createPaymentProcess answers with a payment page address,
 *      which the Store API returns as payment_result.redirect_url. The
 *      order waits "pending payment".
 *   2. Grow calls notifyUrl (qwoo-grow/v1/notify, outside the "qwoo"
 *      namespace, which needs the storefront's proxy secret). The address
 *      carries the order id and a signature; the payload itself isn't
 *      trusted (Grow doesn't sign it): the store asks Grow for the process
 *      (getPaymentProcessInfo, with the process token only it and Grow
 *      know) and checks it was paid in full before completing the order.
 *   3. Then approveTransaction, which Grow requires after every payment.
 * The storefront can also ask qwoo-grow/v1/check (order id + key) when the
 * shopper comes back, in case Grow's call is late.
 *
 * Settings: option qwoo_grow. Order meta: _qwoo_grow_* (process and
 * transaction identifiers; never shown to the shopper).
 */
class Qwoo_Grow {

    const OPTION = 'qwoo_grow';

    /** key => [ Grow transactionTypeId, default name ]. */
    const METHODS = [
        'card'      => [ 1, 'Credit card' ],
        'bit'       => [ 6, 'Bit' ],
        'applepay'  => [ 13, 'Apple Pay' ],
        'googlepay' => [ 14, 'Google Pay' ],
    ];

    /** Grow refuses Bit payments above this (error 271). */
    const BIT_MAX = Openly_Pay_Grow::BIT_MAX;

    const LIVE_URL    = Openly_Pay_Grow::LIVE_URL;
    const SANDBOX_URL = Openly_Pay_Grow::SANDBOX_URL;

    public static function init() {
        add_filter( 'woocommerce_payment_gateways', [ __CLASS__, 'register_gateways' ] );
        add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
    }

    public static function register_gateways( $gateways ) {
        require_once __DIR__ . '/class-grow-gateway.php';
        foreach ( array_keys( self::METHODS ) as $key ) {
            $gateways[] = new Qwoo_Grow_Gateway( $key );
        }
        return $gateways;
    }

    /* ---------------- settings ---------------- */

    /** The saved settings, with every field present. */
    public static function settings() {
        $saved = get_option( self::OPTION, [] );
        $saved = is_array( $saved ) ? $saved : [];
        $out   = [
            'test'              => ! empty( $saved['test'] ),
            'user_id'           => (string) ( $saved['user_id'] ?? '' ),
            'max_payments'      => max( 1, min( 12, (int) ( $saved['max_payments'] ?? 1 ) ) ),
            'installments_from' => (string) ( $saved['installments_from'] ?? '' ),
            'invoices'          => ! empty( $saved['invoices'] ),
            'methods'           => [],
        ];
        foreach ( self::METHODS as $key => [ , $name ] ) {
            $m                      = (array) ( $saved['methods'][ $key ] ?? [] );
            $out['methods'][ $key ] = [
                'enabled'   => ! empty( $m['enabled'] ),
                'page_code' => (string) ( $m['page_code'] ?? '' ),
                'title'     => (string) ( $m['title'] ?? '' ) !== '' ? (string) $m['title'] : Qwoo_I18n::t( $name ),
            ];
        }
        return $out;
    }

    /** One method's settings: { enabled, page_code, title }. */
    public static function method( $key ) {
        return self::settings()['methods'][ $key ] ?? [ 'enabled' => false, 'page_code' => '', 'title' => '' ];
    }

    /** Whether a method can take payments: turned on, identifiers in, prices in shekels. */
    public static function ready( $key ) {
        $s = self::settings();
        $m = $s['methods'][ $key ] ?? null;
        return $m && $m['enabled'] && $s['user_id'] !== '' && $m['page_code'] !== '' && get_woocommerce_currency() === 'ILS';
    }

    /** For the dashboard (Settings → Payments). Grow's identifiers aren't secrets: they only open payment pages that pay this business. */
    public static function dashboard_state() {
        $s       = self::settings();
        $methods = [];
        foreach ( self::METHODS as $key => [ , $name ] ) {
            $methods[ $key ] = $s['methods'][ $key ] + [ 'name' => $name ];
        }
        return [
            'currency'          => get_woocommerce_currency(),
            'storefront'        => self::storefront() !== '',
            'test'              => $s['test'],
            'user_id'           => $s['user_id'],
            'max_payments'      => $s['max_payments'],
            'installments_from' => $s['installments_from'],
            'invoices'          => $s['invoices'],
            'methods'           => $methods,
        ];
    }

    /**
     * Saves what the dashboard sent (fields not sent keep their value):
     * { test, user_id, max_payments, installments_from, invoices,
     *   methods: { card: { enabled, page_code, title }, … } }.
     * Returns null, or an error message for the owner.
     */
    public static function save( array $in ) {
        $s  = self::settings();
        $id = static fn( $v ) => trim( (string) $v );

        if ( array_key_exists( 'test', $in ) ) {
            $s['test'] = ! empty( $in['test'] );
        }
        if ( array_key_exists( 'user_id', $in ) ) {
            $s['user_id'] = $id( $in['user_id'] );
            if ( $s['user_id'] !== '' && ! preg_match( '/^[A-Za-z0-9]{6,40}$/', $s['user_id'] ) ) {
                return 'The business ID (userId) is the code Grow gave you: letters and numbers only. Copy it again from Grow.';
            }
        }
        if ( array_key_exists( 'max_payments', $in ) ) {
            $n = (int) $in['max_payments'];
            if ( $n < 1 || $n > 12 ) {
                return 'Installments can go up to 12 payments.';
            }
            $s['max_payments'] = $n;
        }
        if ( array_key_exists( 'installments_from', $in ) ) {
            $from = trim( (string) $in['installments_from'] );
            if ( $from !== '' && ( ! is_numeric( $from ) || (float) $from < 0 || (float) $from > 1000000 ) ) {
                return 'Enter the order total from which installments are offered, or leave it empty.';
            }
            $s['installments_from'] = $from === '' ? '' : wc_format_decimal( $from, 2 );
        }
        if ( array_key_exists( 'invoices', $in ) ) {
            $s['invoices'] = ! empty( $in['invoices'] );
        }
        foreach ( (array) ( $in['methods'] ?? [] ) as $key => $m ) {
            if ( ! isset( self::METHODS[ $key ] ) || ! is_array( $m ) ) {
                continue;
            }
            $name = self::METHODS[ $key ][1];
            if ( array_key_exists( 'page_code', $m ) ) {
                $code = $id( $m['page_code'] );
                if ( $code !== '' && ! preg_match( '/^[A-Za-z0-9]{6,40}$/', $code ) ) {
                    return Qwoo_I18n::t( 'The page code for {name} is letters and numbers only. Copy it again from Grow.', [ 'name' => $name ] );
                }
                $s['methods'][ $key ]['page_code'] = $code;
            }
            if ( array_key_exists( 'title', $m ) ) {
                $title = trim( sanitize_text_field( (string) $m['title'] ) );
                if ( mb_strlen( $title ) > 100 ) {
                    return 'Names at checkout can be up to 100 characters.';
                }
                $s['methods'][ $key ]['title'] = $title;
            }
            if ( array_key_exists( 'enabled', $m ) ) {
                $s['methods'][ $key ]['enabled'] = ! empty( $m['enabled'] );
            }
        }
        foreach ( $s['methods'] as $key => $m ) {
            if ( ! $m['enabled'] ) {
                continue;
            }
            $name = self::METHODS[ $key ][1];
            if ( $s['user_id'] === '' ) {
                return 'Add your Grow business ID (userId) first.';
            }
            if ( $m['page_code'] === '' ) {
                return Qwoo_I18n::t( 'Add the page code Grow gave you for {name}, or turn {name} off.', [ 'name' => $name ] );
            }
            if ( get_woocommerce_currency() !== 'ILS' ) {
                return 'Grow takes payments in shekels only. Change your store\'s currency to ILS in Store details first.';
            }
        }
        // A default name is saved as empty, so it follows the store's language.
        foreach ( self::METHODS as $key => [ , $name ] ) {
            if ( $s['methods'][ $key ]['title'] === Qwoo_I18n::t( $name ) ) {
                $s['methods'][ $key ]['title'] = '';
            }
        }
        update_option( self::OPTION, $s );
        return null;
    }

    /* ---------------- Grow's API ---------------- */

    /**
     * POSTs to a Light API method (as form data, which Grow requires) and
     * answers with its `data`, or a WP_Error with Grow's message (Openly_Pay_Grow::api).
     */
    public static function api( $method, array $fields, $test = null ) {
        $test = $test === null ? self::settings()['test'] : (bool) $test;
        return Openly_Pay_Grow::api( $method, $fields, $test );
    }

    /** The identifiers in the pay core's shape (Openly_Pay_Grow): { test, user_id, methods: { key: { page_code } } }. */
    private static function creds() {
        $s = self::settings();
        return [ 'test' => $s['test'], 'user_id' => $s['user_id'], 'methods' => array_map( static fn( $m ) => [ 'page_code' => $m['page_code'] ], $s['methods'] ) ];
    }

    /* ---------------- checkout ---------------- */

    /** The storefront's address ('' when none is set yet). */
    public static function storefront() {
        return class_exists( 'Qwoo_Technical_Settings' ) ? Qwoo_Technical_Settings::get_primary_frontend_domain() : '';
    }

    /**
     * Opens Grow's payment page for an order (Openly_Pay_Grow::start makes
     * the createPaymentProcess call) and saves the order meta.
     * Returns the page's address, or a WP_Error with a message for the shopper.
     */
    public static function start_payment( WC_Order $order, $key ) {
        $s    = self::settings();
        $m    = $s['methods'][ $key ];
        $site = self::storefront();
        if ( ! self::ready( $key ) || $site === '' ) {
            return new WP_Error( 'qwoo_grow_off', Qwoo_I18n::t( 'This payment method isn\'t available right now. Choose another one.' ) );
        }

        $back = [ 'orderId' => $order->get_id(), 'order_key' => $order->get_order_key(), 'billing_email' => $order->get_billing_email(), 'pm' => 'grow_' . $key ];
        $page = Openly_Pay_Grow::start( self::creds(), [
            'method'            => $key,
            'amount'            => (float) $order->get_total(),
            'currency'          => $order->get_currency(),
            'ref'               => (string) $order->get_id(),
            'description'       => Qwoo_I18n::t( 'Order #{n}', [ 'n' => $order->get_order_number() ] ) . ' ' . html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
            'name'              => trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
            'phone'             => $order->get_billing_phone(),
            'email'             => $order->get_billing_email(),
            'company'           => $order->get_billing_company(),
            // Grow adds "&response=success" and the cFields to this address.
            'success_url'       => add_query_arg( array_map( 'rawurlencode', $back ), $site . '/thank-you' ),
            'cancel_url'        => $site . '/checkout',
            'notify_url'        => self::notify_url( $order ),
            'max_payments'      => $s['max_payments'],
            'installments_from' => $s['installments_from'],
            'invoice'           => $s['invoices'],
            'lines'             => $s['invoices'] ? self::invoice_lines( $order ) : null,
            'labels'            => [ 'item' => Qwoo_I18n::t( 'Item' ) ],
        ] );
        if ( is_wp_error( $page ) ) {
            switch ( $page->get_error_code() ) {
                case 'openly_pay_name':
                    return new WP_Error( 'qwoo_grow_name', Qwoo_I18n::t( 'Enter your first and last name to pay with {method}.', [ 'method' => $m['title'] ] ) );
                case 'openly_pay_phone':
                    return new WP_Error( 'qwoo_grow_phone', Qwoo_I18n::t( 'Enter an Israeli mobile number (05…) to pay with {method}.', [ 'method' => $m['title'] ] ) );
                case 'openly_pay_sum':
                    return new WP_Error( 'qwoo_grow_sum', Qwoo_I18n::t( 'This order has nothing to pay.' ) );
                case 'openly_pay_bit_max':
                    return new WP_Error( 'qwoo_grow_bit_max', Qwoo_I18n::t( 'Bit payments are up to {max}. Choose another payment method.', [ 'max' => '₪' . number_format( self::BIT_MAX ) ] ) );
                case 'openly_pay_off':
                    return new WP_Error( 'qwoo_grow_off', Qwoo_I18n::t( 'This payment method isn\'t available right now. Choose another one.' ) );
            }
            $api = $page->get_error_data()['api'] ?? null;
            if ( is_wp_error( $api ) ) {
                $order->add_order_note( 'Grow didn\'t open a payment page: ' . $api->get_error_message() );
            }
            return new WP_Error( 'qwoo_grow_start', Qwoo_I18n::t( 'The payment page couldn\'t be opened. Check your details and try again, or choose another payment method.' ) );
        }

        $order->update_meta_data( '_qwoo_grow_process_id', $page['ref']['process_id'] );
        $order->update_meta_data( '_qwoo_grow_process_token', $page['ref']['process_token'] );
        $order->update_meta_data( '_qwoo_grow_page_code', $page['ref']['page_code'] );
        $order->update_meta_data( '_qwoo_grow_test', $s['test'] ? 'yes' : 'no' );
        Qwoo_Pay_Watch::opened( $order, 'grow' );
        $order->add_order_note( $s['test'] ? 'Grow test payment page opened (sandbox: no real money).' : 'Grow payment page opened. Waiting for the payment.' );
        $order->save();
        return $page['url'];
    }

    /** Where Grow reports the payment: this order, signed so nobody else can point Grow (or anyone) at another order. */
    private static function notify_url( WC_Order $order ) {
        return add_query_arg( [ 'o' => $order->get_id(), 'k' => self::sign( $order->get_id() ) ], rest_url( 'qwoo-grow/v1/notify' ) );
    }

    private static function sign( $order_id ) {
        return substr( hash_hmac( 'sha256', 'grow-notify|' . (int) $order_id, wp_salt( 'auth' ) ), 0, 32 );
    }

    /**
     * The order's lines for Grow's invoice, in the pay core's shape: [ { name, qty, total, sku } ], totals
     * with tax (Openly_Pay_Grow::lines splits them and checks they add up to the total exactly; when they
     * don't, Grow invoices the total as one sum). Null with a negative fee (a discount line).
     */
    private static function invoice_lines( WC_Order $order ) {
        $lines = [];
        foreach ( $order->get_items() as $item ) {
            $product = $item->get_product();
            $lines[] = [ 'name' => $item->get_name(), 'qty' => $item->get_quantity(), 'total' => (float) $item->get_total() + (float) $item->get_total_tax(), 'sku' => $product ? (string) $product->get_sku() : '' ];
        }
        $shipping = (float) $order->get_shipping_total() + (float) $order->get_shipping_tax();
        if ( $shipping > 0 ) {
            $lines[] = [ 'name' => Qwoo_I18n::t( 'Shipping' ) . ( $order->get_shipping_method() ? ': ' . $order->get_shipping_method() : '' ), 'qty' => 1, 'total' => $shipping ];
        }
        foreach ( $order->get_fees() as $fee ) {
            $amount = (float) $fee->get_total() + (float) $fee->get_total_tax();
            if ( $amount < 0 ) {
                return null;
            }
            if ( $amount > 0 ) {
                $lines[] = [ 'name' => $fee->get_name(), 'qty' => 1, 'total' => $amount ];
            }
        }
        return $lines;
    }

    /** "054-123 4567", "+972 54…" → "0541234567"; '' when it isn't an Israeli mobile number. */
    public static function israeli_mobile( $phone ) {
        return Openly_Pay::israeli_mobile( $phone );
    }

    /* ---------------- after the payment ---------------- */

    public static function register_routes() {
        // Called by Grow's servers, which don't have the storefront's proxy
        // secret: outside the protected "qwoo" namespace on purpose. The
        // signed address picks the order; the payment is checked with Grow.
        register_rest_route( 'qwoo-grow/v1', '/notify', [
            'methods'             => 'POST',
            'callback'            => [ __CLASS__, 'rest_notify' ],
            'permission_callback' => '__return_true',
        ] );
        // The storefront, when the shopper comes back: the order key proves it's theirs.
        register_rest_route( 'qwoo-grow/v1', '/check', [
            'methods'             => 'GET',
            'callback'            => [ __CLASS__, 'rest_check' ],
            'permission_callback' => '__return_true',
        ] );
    }

    public static function rest_notify( WP_REST_Request $r ) {
        $id    = absint( $r->get_param( 'o' ) );
        $sig   = (string) $r->get_param( 'k' );
        $order = $id ? wc_get_order( $id ) : null;
        if ( ! $order || ! hash_equals( self::sign( $id ), $sig ) || ! Qwoo_Pay_Watch::has( $order, 'grow' ) ) {
            return new WP_REST_Response( [ 'ok' => false ], 404 );
        }
        $result = self::confirm( $order );
        // Grow tries again later when it doesn't get a 200: only ask for that when Grow couldn't be reached.
        if ( is_wp_error( $result ) ) {
            return new WP_REST_Response( [ 'ok' => false ], 503 );
        }
        return new WP_REST_Response( [ 'ok' => true ], 200 );
    }

    public static function rest_check( WP_REST_Request $r ) {
        $id    = absint( $r->get_param( 'order' ) );
        $key   = (string) $r->get_param( 'key' );
        $order = $id ? wc_get_order( $id ) : null;
        if ( ! $order || $key === '' || ! hash_equals( $order->get_order_key(), $key ) || ! Qwoo_Pay_Watch::has( $order, 'grow' ) ) {
            return new WP_Error( 'qwoo_grow_no_order', 'Order not found.', [ 'status' => 404 ] );
        }
        // At most one question to Grow per order every 5 seconds.
        $limit = 'qwoo_grow_chk_' . $id;
        if ( ! Qwoo_Pay_Watch::settled( $order ) && ! get_transient( $limit ) ) {
            set_transient( $limit, 1, 5 );
            Qwoo_Pay_Watch::check( $order, false );
            $order = wc_get_order( $id );
        }
        return [ 'paid' => $order->is_paid(), 'status' => $order->get_status() ];
    }

    /** Asks about the order's pages and completes it when one was paid (Qwoo_Pay_Watch::check): true, false (not yet) or a WP_Error. */
    public static function confirm( WC_Order $order ) {
        return Qwoo_Pay_Watch::check( $order );
    }

    /** Grow's names for a page (null: the one the order's meta names), null when there is none. */
    private static function page_ref( WC_Order $order, ?array $page ): ?array {
        $ref = [ 'process_id' => Qwoo_Pay_Watch::of( $order, $page, '_qwoo_grow_process_id' ), 'process_token' => Qwoo_Pay_Watch::of( $order, $page, '_qwoo_grow_process_token' ), 'page_code' => Qwoo_Pay_Watch::of( $order, $page, '_qwoo_grow_page_code' ) ];
        return in_array( '', $ref, true ) ? null : $ref + [ 'test' => Qwoo_Pay_Watch::of( $order, $page, '_qwoo_grow_test' ) === 'yes' ];
    }

    /** Asks Grow about that page: { status, sum, meta (what to keep on the order), raw }, or a WP_Error when it couldn't be asked. */
    public static function ask( WC_Order $order, ?array $page = null ) {
        $open = [ 'status' => 'open', 'sum' => 0.0, 'meta' => [], 'raw' => [] ];
        $ref  = self::page_ref( $order, $page );
        if ( ! $ref ) {
            return $open;
        }
        $check = Openly_Pay_Grow::check( self::creds(), $ref, (float) $order->get_total() );
        if ( is_wp_error( $check ) ) {
            return $check;
        }
        if ( $check['status'] === 'open' ) {
            return $open;
        }
        $meta = [];
        foreach ( [ 'transactionId' => '_qwoo_grow_tx_id', 'transactionToken' => '_qwoo_grow_tx_token', 'asmachta' => '_qwoo_grow_asmachta', 'cardSuffix' => '_qwoo_grow_card_suffix', 'cardBrand' => '_qwoo_grow_card_brand', 'allPaymentsNum' => '_qwoo_grow_payments' ] as $field => $key ) {
            $meta[ $key ] = sanitize_text_field( (string) ( $check['raw'][ $field ] ?? '' ) );
        }
        return [ 'status' => $check['status'], 'sum' => $check['sum'], 'meta' => $meta, 'raw' => $check['raw'] ];
    }

    /**
     * Completes the order when its page was paid in full, and approves the transaction (once each;
     * Qwoo_Pay_Watch::check holds the lock). True, false (not yet) or a WP_Error.
     */
    public static function settle( WC_Order $order, ?array $page = null ) {
        $got = self::ask( $order, $page );
        if ( is_wp_error( $got ) ) {
            return $got;
        }
        if ( $got['status'] === 'open' ) {
            return false;
        }
        $paid    = $got['raw'];
        $settled = Qwoo_Pay_Watch::settled( $order );
        if ( ! $settled ) {
            Qwoo_Pay_Watch::use_page( $order, $page );
            foreach ( $got['meta'] as $k => $v ) {
                $order->update_meta_data( $k, $v );
            }
        }
        if ( $got['status'] === 'mismatch' ) {
            if ( ! $settled && $order->get_meta( '_qwoo_grow_sum_warned' ) !== 'yes' ) {
                $order->update_meta_data( '_qwoo_grow_sum_warned', 'yes' );
                $order->add_order_note( sprintf( 'Grow reports a payment of %s, but the order total is %s. The order was not marked as paid: check it in Grow.', wc_format_decimal( $got['sum'], 2 ), wc_format_decimal( $order->get_total(), 2 ) ) );
                $order->update_status( 'on-hold' );
                $order->save();
            }
            return false;
        }
        if ( ! $settled ) {
            $parts = array_filter( [
                trim( ( $paid['cardBrand'] ?? '' ) . ( ! empty( $paid['cardSuffix'] ) ? ' ••' . $paid['cardSuffix'] : '' ) ),
                ! empty( $paid['asmachta'] ) ? 'approval ' . $paid['asmachta'] : '',
                (int) ( $paid['allPaymentsNum'] ?? 1 ) > 1 ? (int) $paid['allPaymentsNum'] . ' payments' : '',
            ] );
            $order->add_order_note( ( $order->get_meta( '_qwoo_grow_test' ) === 'yes' ? 'Paid with Grow (test, no real money)' : 'Paid with Grow' ) . ( $parts ? ': ' . implode( ', ', $parts ) : '' ) . '.' );
            $order->payment_complete( sanitize_text_field( (string) ( $paid['transactionId'] ?? '' ) ) );
        }
        if ( $order->get_meta( '_qwoo_grow_approved' ) !== 'yes' ) {
            $approved = Openly_Pay_Grow::approve( self::creds(), self::page_ref( $order, $page ), $paid );
            if ( is_wp_error( $approved ) ) {
                // The payment stands either way (Grow's docs); the clock tries it again.
                error_log( 'qwoo: Grow approveTransaction for order ' . $order->get_id() . ': ' . $approved->get_error_message() );
            } else {
                $order->update_meta_data( '_qwoo_grow_approved', 'yes' );
            }
            $order->save();
        }
        return true;
    }

    /** Refunds through Grow (the dashboard's "Refund the payment"). True, or a WP_Error with Grow's message. */
    public static function refund( WC_Order $order, $amount ) {
        $tx    = (string) $order->get_meta( '_qwoo_grow_tx_id' );
        $token = (string) $order->get_meta( '_qwoo_grow_tx_token' );
        if ( $tx === '' || $token === '' ) {
            return new WP_Error( 'qwoo_grow_refund', 'This order has no Grow payment to refund.' );
        }
        $ref  = [ 'page_code' => (string) $order->get_meta( '_qwoo_grow_page_code' ), 'test' => $order->get_meta( '_qwoo_grow_test' ) === 'yes' ];
        $data = Qwoo_Pay_Watch::refund( $order, $amount, 'Grow', static fn() => Openly_Pay_Grow::refund( self::creds(), $ref, [ 'id' => $tx, 'token' => $token ], (float) $amount, (float) $order->get_total() ) );
        if ( is_wp_error( $data ) ) {
            return $data;
        }
        $order->add_order_note( sprintf( 'Refunded %s through Grow%s.', wc_format_decimal( $amount, 2 ), $data['tx'] !== '' ? ' (transaction ' . $data['tx'] . ')' : '' ) );
        return true;
    }
}

Qwoo_Grow::init();
