<?php
if ( ! defined( 'ABSPATH' ) ) exit;

// Cardcom's API itself (no orders) is the shared pay core: lib/booking-core/pay (Openly_Pay_Cardcom), also used by the platform.
require_once dirname( __DIR__ ) . '/lib/booking-core/pay/pay.php';

/**
 * Cardcom payments (Israel), through Cardcom's API v11 "Low Profile" payment
 * page (https://secure.cardcom.solutions/Api/v11/Docs).
 *
 * Each way to pay is its own WooCommerce payment method (Qwoo_Cardcom_Gateway):
 * credit card, Bit, Apple Pay and Google Pay. All of them open one Cardcom
 * page (LowProfile/Create): Bit goes to the page's Bit address (UrlToBit);
 * Apple Pay and Google Pay are buttons Cardcom shows on its card page when
 * they're turned on for the owner's terminal. The owner enters their own
 * terminal number and API name (and the API password, only for refunds).
 *
 * The flow:
 *   1. Checkout: LowProfile/Create answers with the page's address, which the
 *      Store API returns as payment_result.redirect_url. The order waits
 *      "pending payment". The storefront either sends the shopper there or,
 *      when the owner chose "inside the checkout", opens it in a frame (card
 *      payments only).
 *   2. Cardcom calls WebHookUrl (qwoo-cardcom/v1/notify, outside the "qwoo"
 *      namespace, which needs the storefront's proxy secret). The address
 *      carries the order id and a signature; the payload isn't trusted: the
 *      store asks Cardcom (LowProfile/GetLpResult with the page id it saved)
 *      and checks the order, the result and the full sum before completing
 *      the order.
 * The storefront can also ask qwoo-cardcom/v1/check (order id + key) when the
 * shopper comes back, in case Cardcom's call is late.
 *
 * Settings: option qwoo_cardcom (the API password is never sent back to the
 * dashboard). Order meta: _qwoo_cardcom_* (never shown to the shopper).
 */
class Qwoo_Cardcom {

    const OPTION = 'qwoo_cardcom';

    /** key => default name. */
    const METHODS = [
        'card'      => 'Credit card',
        'bit'       => 'Bit',
        'applepay'  => 'Apple Pay',
        'googlepay' => 'Google Pay',
    ];

    const API = Openly_Pay_Cardcom::API;

    /** Cardcom's pages and their Bit page. */
    const HOSTS = '/(^|\.)(cardcom\.solutions|cardcom\.co\.il)$/';

    public static function init() {
        add_filter( 'woocommerce_payment_gateways', [ __CLASS__, 'register_gateways' ] );
        add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
    }

    public static function register_gateways( $gateways ) {
        require_once __DIR__ . '/class-cardcom-gateway.php';
        foreach ( array_keys( self::METHODS ) as $key ) {
            $gateways[] = new Qwoo_Cardcom_Gateway( $key );
        }
        return $gateways;
    }

    /* ---------------- settings ---------------- */

    /** The saved settings, with every field present (the password too: only for this class). */
    public static function settings() {
        $saved = get_option( self::OPTION, [] );
        $saved = is_array( $saved ) ? $saved : [];
        $out   = [
            'test'              => ! empty( $saved['test'] ),
            'terminal'          => (string) ( $saved['terminal'] ?? '' ),
            'api_name'          => (string) ( $saved['api_name'] ?? '' ),
            'api_password'      => (string) ( $saved['api_password'] ?? '' ),
            'display'           => ( $saved['display'] ?? '' ) === 'frame' ? 'frame' : 'redirect',
            'max_payments'      => max( 1, min( 36, (int) ( $saved['max_payments'] ?? 1 ) ) ),
            'installments_from' => (string) ( $saved['installments_from'] ?? '' ),
            'invoices'          => ! empty( $saved['invoices'] ),
            'methods'           => [],
        ];
        foreach ( self::METHODS as $key => $name ) {
            $m                      = (array) ( $saved['methods'][ $key ] ?? [] );
            $out['methods'][ $key ] = [
                'enabled' => ! empty( $m['enabled'] ),
                'title'   => (string) ( $m['title'] ?? '' ) !== '' ? (string) $m['title'] : Qwoo_I18n::t( $name ),
            ];
        }
        return $out;
    }

    /** One method's settings: { enabled, title }. */
    public static function method( $key ) {
        return self::settings()['methods'][ $key ] ?? [ 'enabled' => false, 'title' => '' ];
    }

    /** Whether a method can take payments: turned on, details in (Bit: shekels only). */
    public static function ready( $key ) {
        $s = self::settings();
        $m = $s['methods'][ $key ] ?? null;
        if ( ! $m || ! $m['enabled'] || $s['terminal'] === '' || $s['api_name'] === '' ) {
            return false;
        }
        return $key !== 'bit' || get_woocommerce_currency() === 'ILS';
    }

    /** How the storefront shows the page for a method: 'frame' (card only, when the owner chose it) or 'redirect'. */
    public static function display( $key ) {
        return $key === 'card' && self::settings()['display'] === 'frame' ? 'frame' : 'redirect';
    }

    /** For the dashboard (Settings → Payments). The API password is never sent, only whether one is saved. */
    public static function dashboard_state() {
        $s       = self::settings();
        $methods = [];
        foreach ( self::METHODS as $key => $name ) {
            $methods[ $key ] = $s['methods'][ $key ] + [ 'name' => $name ];
        }
        return [
            'currency'          => get_woocommerce_currency(),
            'storefront'        => self::storefront() !== '',
            'test'              => $s['test'],
            'terminal'          => $s['terminal'],
            'api_name'          => $s['api_name'],
            'has_password'      => $s['api_password'] !== '',
            'display'           => $s['display'],
            'max_payments'      => $s['max_payments'],
            'installments_from' => $s['installments_from'],
            'invoices'          => $s['invoices'],
            'methods'           => $methods,
        ];
    }

    /**
     * Saves what the dashboard sent (fields not sent keep their value):
     * { test, terminal, api_name, api_password, display, max_payments,
     *   installments_from, invoices, methods: { card: { enabled, title }, … } }.
     * An empty api_password keeps the saved one; clear_password removes it.
     * New terminal details are checked with Cardcom first.
     * Returns null, or an error message for the owner.
     */
    public static function save( array $in ) {
        $s   = self::settings();
        $old = [ $s['terminal'], $s['api_name'] ];

        if ( array_key_exists( 'test', $in ) ) {
            $s['test'] = ! empty( $in['test'] );
        }
        if ( array_key_exists( 'terminal', $in ) ) {
            $s['terminal'] = trim( (string) $in['terminal'] );
            if ( $s['terminal'] !== '' && ! preg_match( '/^\d{1,10}$/', $s['terminal'] ) ) {
                return 'The terminal number is digits only. Copy it again from Cardcom.';
            }
        }
        if ( array_key_exists( 'api_name', $in ) ) {
            $s['api_name'] = trim( (string) $in['api_name'] );
            if ( $s['api_name'] !== '' && ! preg_match( '/^[A-Za-z0-9_.\-]{2,60}$/', $s['api_name'] ) ) {
                return 'The API name is the user name Cardcom gave you for the API: letters, numbers, - and _ only. Copy it again from Cardcom.';
            }
        }
        if ( ! empty( $in['clear_password'] ) ) {
            $s['api_password'] = '';
        } elseif ( isset( $in['api_password'] ) && trim( (string) $in['api_password'] ) !== '' ) {
            $password = trim( (string) $in['api_password'] );
            if ( strlen( $password ) > 100 || preg_match( '/[\x00-\x1f]/', $password ) ) {
                return 'That API password doesn\'t look right. Copy it again from Cardcom.';
            }
            $s['api_password'] = $password;
        }
        if ( array_key_exists( 'display', $in ) ) {
            $s['display'] = $in['display'] === 'frame' ? 'frame' : 'redirect';
        }
        if ( array_key_exists( 'max_payments', $in ) ) {
            $n = (int) $in['max_payments'];
            if ( $n < 1 || $n > 36 ) {
                return 'Installments can go up to 36 payments.';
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
            if ( $s['terminal'] === '' || $s['api_name'] === '' ) {
                return 'Add your Cardcom terminal number and API name first.';
            }
            if ( $key === 'bit' && get_woocommerce_currency() !== 'ILS' ) {
                return 'Bit takes payments in shekels only. Change your store\'s currency to ILS in Store details, or turn Bit off.';
            }
        }
        // New terminal details: one test call, so a typo shows now and not at a shopper's checkout.
        if ( $s['terminal'] !== '' && $s['api_name'] !== '' && [ $s['terminal'], $s['api_name'] ] !== $old ) {
            $error = self::check_details( $s['terminal'], $s['api_name'] );
            if ( $error !== null ) {
                return $error;
            }
        }
        // A default name is saved as empty, so it follows the store's language.
        foreach ( self::METHODS as $key => $name ) {
            if ( $s['methods'][ $key ]['title'] === Qwoo_I18n::t( $name ) ) {
                $s['methods'][ $key ]['title'] = '';
            }
        }
        update_option( self::OPTION, $s, false );
        return null;
    }

    /** Opens (and leaves unused) a 1-shekel page with these details. Null when Cardcom accepts them. */
    private static function check_details( $terminal, $api_name ) {
        $site = self::storefront() !== '' ? self::storefront() : home_url();
        $data = Openly_Pay_Cardcom::check_details( (string) $terminal, (string) $api_name, $site, rest_url( 'qwoo-cardcom/v1/notify' ) );
        if ( $data === null ) {
            return null;
        }
        if ( $data->get_error_code() === 'qwoo_cardcom_603' ) {
            return 'Cardcom didn\'t accept this terminal number and API name. Check both in your Cardcom account (Settings → API) and try again.';
        }
        return 'Cardcom: ' . $data->get_error_message();
    }

    /* ---------------- Cardcom's API ---------------- */

    /**
     * POSTs JSON to an API v11 method and answers with Cardcom's answer, or a
     * WP_Error with Cardcom's message, ResponseCode other than 0 (Openly_Pay_Cardcom::api).
     */
    public static function api( $method, array $body ) {
        return Openly_Pay_Cardcom::api( $method, $body );
    }

    /** The details in the pay core's shape (Openly_Pay_Cardcom): { test, terminal, api_name, api_password }. */
    private static function creds() {
        $s = self::settings();
        return [ 'test' => $s['test'], 'terminal' => $s['terminal'], 'api_name' => $s['api_name'], 'api_password' => $s['api_password'] ];
    }

    /* ---------------- checkout ---------------- */

    /** The storefront's address ('' when none is set yet). */
    public static function storefront() {
        return class_exists( 'Qwoo_Technical_Settings' ) ? Qwoo_Technical_Settings::get_primary_frontend_domain() : '';
    }

    /**
     * Opens Cardcom's payment page for an order (Openly_Pay_Cardcom::start). Returns the page's address
     * (Bit: the Bit page), or a WP_Error with a message for the shopper.
     */
    public static function start_payment( WC_Order $order, $key ) {
        $s    = self::settings();
        $site = self::storefront();
        if ( ! self::ready( $key ) || $site === '' ) {
            return new WP_Error( 'qwoo_cardcom_off', Qwoo_I18n::t( 'This payment method isn\'t available right now. Choose another one.' ) );
        }

        $pm   = 'cardcom_' . $key;
        $back = [ 'orderId' => $order->get_id(), 'order_key' => $order->get_order_key(), 'billing_email' => $order->get_billing_email(), 'pm' => $pm ];
        // In a frame, Cardcom's page sends the frame back: a small storefront page (/__pay-return)
        // moves the whole window on, since the store's own pages refuse to show inside Cardcom's page.
        $frame   = self::display( $key ) === 'frame';
        $success = $frame ? add_query_arg( array_map( 'rawurlencode', $back + [ 'to' => 'thank-you' ] ), $site . '/__pay-return' ) : add_query_arg( array_map( 'rawurlencode', $back ), $site . '/thank-you' );
        $failed  = $frame ? $site . '/__pay-return?to=checkout' : $site . '/checkout';

        $page = Openly_Pay_Cardcom::start( self::creds(), [
            'method'            => $key,
            'amount'            => (float) $order->get_total(),
            'currency'          => get_woocommerce_currency(),
            'ref'               => (string) $order->get_id(),
            'lang'              => strpos( (string) get_locale(), 'he' ) === 0 ? 'he' : 'en',
            'description'       => Qwoo_I18n::t( 'Order #{n}', [ 'n' => $order->get_order_number() ] ) . ' ' . html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
            'name'              => trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
            'phone'             => $order->get_billing_phone(),
            'email'             => $order->get_billing_email(),
            'company'           => $order->get_billing_company(),
            'address'           => $order->get_billing_address_1(),
            'city'              => $order->get_billing_city(),
            'external_id'       => (string) $order->get_order_number(),
            'success_url'       => $success,
            'cancel_url'        => $failed,
            'notify_url'        => self::notify_url( $order ),
            'max_payments'      => $s['max_payments'],
            'installments_from' => $s['installments_from'],
            'invoice'           => $s['invoices'],
            'lines'             => $s['invoices'] ? self::invoice_lines( $order ) : null,
            'labels'            => [ 'item' => Qwoo_I18n::t( 'Item' ), 'customer' => Qwoo_I18n::t( 'Customer' ), 'whole' => Qwoo_I18n::t( 'Order #{n}', [ 'n' => $order->get_order_number() ] ) ],
        ] );
        if ( is_wp_error( $page ) ) {
            if ( $page->get_error_code() === 'openly_pay_sum' ) {
                return new WP_Error( 'qwoo_cardcom_sum', Qwoo_I18n::t( 'This order has nothing to pay.' ) );
            }
            if ( $page->get_error_code() === 'openly_pay_bit' ) {
                $order->add_order_note( 'Cardcom gave no Bit page: Bit may not be turned on for this Cardcom terminal.' );
                return new WP_Error( 'qwoo_cardcom_bit', Qwoo_I18n::t( 'This payment method isn\'t available right now. Choose another one.' ) );
            }
            if ( $page->get_error_code() === 'openly_pay_off' ) {
                return new WP_Error( 'qwoo_cardcom_off', Qwoo_I18n::t( 'This payment method isn\'t available right now. Choose another one.' ) );
            }
            $api = $page->get_error_data()['api'] ?? null;
            if ( is_wp_error( $api ) ) {
                $order->add_order_note( 'Cardcom didn\'t open a payment page: ' . $api->get_error_message() );
            }
            return new WP_Error( 'qwoo_cardcom_start', Qwoo_I18n::t( 'The payment page couldn\'t be opened. Check your details and try again, or choose another payment method.' ) );
        }

        $order->update_meta_data( '_qwoo_cardcom_lp_id', $page['ref']['lp_id'] );
        $order->update_meta_data( '_qwoo_cardcom_terminal', $s['terminal'] );
        $order->update_meta_data( '_qwoo_cardcom_test', $s['test'] ? 'yes' : 'no' );
        $order->add_order_note( $s['test'] ? 'Cardcom test payment page opened (test terminal).' : 'Cardcom payment page opened. Waiting for the payment.' );
        $order->save();
        return $page['url'];
    }

    /** Where Cardcom reports the payment: this order, signed so nobody can point it at another order. */
    private static function notify_url( WC_Order $order ) {
        return add_query_arg( [ 'o' => $order->get_id(), 'k' => self::sign( $order->get_id() ) ], rest_url( 'qwoo-cardcom/v1/notify' ) );
    }

    private static function sign( $order_id ) {
        return substr( hash_hmac( 'sha256', 'cardcom-notify|' . (int) $order_id, wp_salt( 'auth' ) ), 0, 32 );
    }

    /**
     * The order's lines for Cardcom's document, in the pay core's shape: [ { name, qty, total, sku } ], totals
     * with tax. Null with a negative fee (a discount): Openly_Pay_Cardcom::lines then sends one line with
     * the whole total, as it does when the lines don't add up to it exactly.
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

    /* ---------------- after the payment ---------------- */

    public static function register_routes() {
        // Called by Cardcom's servers, which don't have the storefront's proxy
        // secret: outside the protected "qwoo" namespace on purpose. The
        // signed address picks the order; the payment is checked with Cardcom.
        register_rest_route( 'qwoo-cardcom/v1', '/notify', [
            'methods'             => [ 'POST', 'GET' ],
            'callback'            => [ __CLASS__, 'rest_notify' ],
            'permission_callback' => '__return_true',
        ] );
        // The storefront, when the shopper comes back: the order key proves it's theirs.
        register_rest_route( 'qwoo-cardcom/v1', '/check', [
            'methods'             => 'GET',
            'callback'            => [ __CLASS__, 'rest_check' ],
            'permission_callback' => '__return_true',
        ] );
    }

    public static function rest_notify( WP_REST_Request $r ) {
        $id    = absint( $r->get_param( 'o' ) );
        $sig   = (string) $r->get_param( 'k' );
        $order = $id ? wc_get_order( $id ) : null;
        if ( ! $order || ! hash_equals( self::sign( $id ), $sig ) || strpos( (string) $order->get_payment_method(), 'cardcom_' ) !== 0 ) {
            return new WP_REST_Response( [ 'ok' => false ], 404 );
        }
        $result = self::confirm( $order );
        if ( is_wp_error( $result ) && $result->get_error_code() === 'qwoo_cardcom_retry' ) {
            return new WP_REST_Response( [ 'ok' => false ], 503 );
        }
        return new WP_REST_Response( [ 'ok' => true ], 200 );
    }

    public static function rest_check( WP_REST_Request $r ) {
        $id    = absint( $r->get_param( 'order' ) );
        $key   = (string) $r->get_param( 'key' );
        $order = $id ? wc_get_order( $id ) : null;
        if ( ! $order || $key === '' || ! hash_equals( $order->get_order_key(), $key ) || strpos( (string) $order->get_payment_method(), 'cardcom_' ) !== 0 ) {
            return new WP_Error( 'qwoo_cardcom_no_order', 'Order not found.', [ 'status' => 404 ] );
        }
        // At most one question to Cardcom per order every 5 seconds.
        $limit = 'qwoo_cardcom_chk_' . $id;
        if ( ! $order->is_paid() && ! get_transient( $limit ) ) {
            set_transient( $limit, 1, 5 );
            self::confirm( $order );
            $order = wc_get_order( $id );
        }
        $response = rest_ensure_response( [ 'paid' => $order->is_paid(), 'status' => $order->get_status() ] );
        $response->header( 'Cache-Control', 'no-store' );
        return $response;
    }

    /**
     * Asks Cardcom whether the order's payment page was paid, in full (Openly_Pay_Cardcom::check), and if
     * so completes the order (once). True when paid, false when not (yet), or a WP_Error when Cardcom
     * couldn't be asked.
     */
    public static function confirm( WC_Order $order ) {
        $lp       = (string) $order->get_meta( '_qwoo_cardcom_lp_id' );
        $terminal = (string) $order->get_meta( '_qwoo_cardcom_terminal' );
        $test     = $order->get_meta( '_qwoo_cardcom_test' ) === 'yes';
        if ( $lp === '' || $terminal === '' ) {
            return false;
        }
        if ( $order->is_paid() ) {
            return true;
        }
        $s = self::settings();
        if ( $s['terminal'] !== $terminal || $s['api_name'] === '' ) {
            // The terminal changed since the page opened: Cardcom must be asked with the old one.
            $order->add_order_note( 'The Cardcom terminal changed after this payment page opened, so the payment can\'t be checked automatically. Check it in Cardcom.' );
            return false;
        }

        // One at a time per order (Cardcom's call and the storefront's check can meet).
        $lock = 'qwoo_cardcom_lock_' . $order->get_id();
        if ( ! add_option( $lock, time(), '', 'no' ) ) {
            if ( time() - (int) get_option( $lock ) < 60 ) {
                return $order->is_paid();
            }
            update_option( $lock, time(), false );
        }
        try {
            $check = Openly_Pay_Cardcom::check( self::creds(), [ 'lp_id' => $lp, 'terminal' => $terminal, 'test' => $test ], (float) $order->get_total(), (string) $order->get_id() );
            if ( is_wp_error( $check ) ) {
                return $check;
            }
            if ( $check['status'] === 'other' ) {
                error_log( 'qwoo: Cardcom result for order ' . $order->get_id() . ' names another order.' );
                return false;
            }
            if ( $check['status'] === 'open' ) {
                return false;
            }
            if ( $check['status'] === 'mismatch' ) {
                if ( $order->get_meta( '_qwoo_cardcom_sum_warned' ) !== 'yes' ) {
                    $order->update_meta_data( '_qwoo_cardcom_sum_warned', 'yes' );
                    $order->add_order_note( sprintf( 'Cardcom reports a payment of %s, but the order total is %s. The order was not marked as paid: check it in Cardcom.', wc_format_decimal( $check['sum'], 2 ), wc_format_decimal( $order->get_total(), 2 ) ) );
                    $order->update_status( 'on-hold' );
                    $order->save();
                }
                return false;
            }

            $tx = $check['tx'];
            $order->update_meta_data( '_qwoo_cardcom_tx_id', $tx['id'] );
            $order->update_meta_data( '_qwoo_cardcom_approval', $tx['approval'] );
            $order->update_meta_data( '_qwoo_cardcom_last4', $tx['last4'] );
            $order->update_meta_data( '_qwoo_cardcom_payments', $tx['payments'] );
            if ( $tx['doc_number'] !== '' || $tx['doc_url'] !== '' ) {
                $order->update_meta_data( '_qwoo_cardcom_doc_number', $tx['doc_number'] );
                $order->update_meta_data( '_qwoo_cardcom_doc_url', $tx['doc_url'] );
            }
            $parts = array_filter( [
                $tx['last4'] !== '' ? '••' . $tx['last4'] : '',
                $tx['approval'] !== '' ? 'approval ' . $tx['approval'] : '',
                (int) $tx['payments'] > 1 ? (int) $tx['payments'] . ' payments' : '',
                $tx['doc_number'] !== '' ? 'document ' . $tx['doc_number'] : '',
            ] );
            $order->add_order_note( ( $test ? 'Paid with Cardcom (test terminal)' : 'Paid with Cardcom' ) . ( $parts ? ': ' . implode( ', ', $parts ) : '' ) . '.' );
            if ( ! empty( $tx['doc_failed'] ) ) {
                $order->add_order_note( 'Cardcom didn\'t make the invoice: ' . $tx['doc_error'] );
            }
            $order->payment_complete( $tx['id'] );
            return true;
        } finally {
            delete_option( $lock );
        }
    }

    /** Refunds through Cardcom (needs the API password). True, or a WP_Error with Cardcom's message. */
    public static function refund( WC_Order $order, $amount ) {
        $tx = (int) $order->get_meta( '_qwoo_cardcom_tx_id' );
        $s  = self::settings();
        if ( $tx <= 0 ) {
            return new WP_Error( 'qwoo_cardcom_refund', 'This order has no Cardcom payment to refund.' );
        }
        $data = Openly_Pay_Cardcom::refund( self::creds(), [], [ 'id' => $tx ], (float) $amount, (float) $order->get_total() );
        if ( is_wp_error( $data ) ) {
            return $data;
        }
        $order->add_order_note( sprintf( 'Refunded %s through Cardcom%s.', wc_format_decimal( $amount, 2 ), $data['tx'] !== '' ? ' (transaction ' . $data['tx'] . ')' : '' ) . ( $s['invoices'] ? ' If Cardcom made an invoice for this order, make the matching credit document in Cardcom.' : '' ) );
        return true;
    }
}

Qwoo_Cardcom::init();
