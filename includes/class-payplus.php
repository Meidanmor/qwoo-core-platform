<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * PayPlus payments (Israeli stores), through PayPlus's REST API payment pages
 * (https://docs.payplus.co.il/en/payplus/latest/post-paymentpages-generatelink).
 *
 * One WooCommerce payment method, "payplus": the shopper pays on the owner's
 * PayPlus payment page, which shows the ways to pay the owner turned on in
 * PayPlus (card, Bit, Apple Pay, Google Pay…). The owner enters their API key,
 * secret key and payment page UID (PayPlus → Settings → API).
 *
 * The flow (like Cardcom's):
 *   1. Checkout: PaymentPages/generateLink answers with the page's address,
 *      which the Store API returns as payment_result.redirect_url. The order
 *      waits "pending payment" with the page's page_request_uid.
 *   2. PayPlus calls refURL_callback (qwoo-payplus/v1/notify, outside the
 *      "qwoo" namespace). The address carries the order id and a signature;
 *      the payload isn't trusted: the store asks PayPlus (PaymentPages/ipn with
 *      the saved page_request_uid) and checks the result and the full sum
 *      before completing the order.
 *   3. The storefront asks qwoo-payplus/v1/check (order id + key) when the
 *      shopper comes back, in case PayPlus's call is late.
 *
 * Settings: option qwoo_payplus (the secret key is never sent back to the
 * dashboard). Order meta: _qwoo_payplus_* (never shown to the shopper).
 *
 * Not tried against PayPlus yet: the ipn answer's field names aren't in the
 * docs, so the answer is read for every documented name (see find()).
 */
class Qwoo_PayPlus {

    const OPTION   = 'qwoo_payplus';
    const LIVE     = 'https://restapi.payplus.co.il/api/v1.0/';
    const STAGING  = 'https://restapidev.payplus.co.il/api/v1.0/';
    const HOSTS    = '/(^|\.)payplus\.co\.il$/';

    public static function init() {
        add_filter( 'woocommerce_payment_gateways', [ __CLASS__, 'register_gateway' ] );
        add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
    }

    public static function register_gateway( $gateways ) {
        if ( class_exists( 'Qwoo_PayPlus_Gateway' ) ) $gateways[] = new Qwoo_PayPlus_Gateway();
        return $gateways;
    }

    /* ---------------- settings ---------------- */

    public static function settings(): array {
        $saved = get_option( self::OPTION, [] );
        $saved = is_array( $saved ) ? $saved : [];
        return [
            'enabled'           => ! empty( $saved['enabled'] ),
            'test'              => ! empty( $saved['test'] ),
            'api_key'           => (string) ( $saved['api_key'] ?? '' ),
            'secret_key'        => (string) ( $saved['secret_key'] ?? '' ),
            'page_uid'          => (string) ( $saved['page_uid'] ?? '' ),
            'title'             => (string) ( $saved['title'] ?? '' ) !== '' ? (string) $saved['title'] : Qwoo_I18n::t( 'Credit card, Bit and more' ),
            'max_payments'      => max( 1, min( 36, (int) ( $saved['max_payments'] ?? 1 ) ) ),
            'installments_from' => (string) ( $saved['installments_from'] ?? '' ),
            'invoices'          => ! empty( $saved['invoices'] ),
        ];
    }

    /** Can take payments: on, details in, an Israeli store. */
    public static function ready(): bool {
        $s = self::settings();
        return $s['enabled'] && $s['api_key'] !== '' && $s['secret_key'] !== '' && $s['page_uid'] !== '' && self::storefront() !== '';
    }

    public static function dashboard_state(): array {
        $s = self::settings();
        return [
            'currency'          => get_woocommerce_currency(),
            'storefront'        => self::storefront() !== '',
            'enabled'           => $s['enabled'],
            'test'              => $s['test'],
            'api_key'           => $s['api_key'],
            'has_secret'        => $s['secret_key'] !== '',
            'page_uid'          => $s['page_uid'],
            'title'             => $s['title'],
            'max_payments'      => $s['max_payments'],
            'installments_from' => $s['installments_from'],
            'invoices'          => $s['invoices'],
            'notify_url'        => rest_url( 'qwoo-payplus/v1/notify' ),
        ];
    }

    /**
     * Saves what the dashboard sent (fields not sent keep their value). An empty secret_key keeps the
     * saved one. New details are checked with PayPlus first (one unused page). Null, or a message.
     */
    public static function save( array $in ) {
        $s   = get_option( self::OPTION, [] );
        $s   = is_array( $s ) ? $s : [];
        $cur = self::settings();
        $old = [ $cur['api_key'], $cur['secret_key'], $cur['page_uid'], $cur['test'] ];

        if ( array_key_exists( 'test', $in ) ) $s['test'] = ! empty( $in['test'] );
        if ( array_key_exists( 'enabled', $in ) ) $s['enabled'] = ! empty( $in['enabled'] );
        foreach ( [ 'api_key' => 'API key', 'page_uid' => 'payment page UID' ] as $k => $name ) {
            if ( ! array_key_exists( $k, $in ) ) continue;
            $v = trim( (string) $in[ $k ] );
            if ( $v !== '' && ! preg_match( '/^[A-Za-z0-9\-]{8,80}$/', $v ) ) {
                return sprintf( 'That %s doesn\'t look right. Copy it again from PayPlus (Settings → API).', $name );
            }
            $s[ $k ] = $v;
        }
        if ( ! empty( $in['clear_secret'] ) ) {
            $s['secret_key'] = '';
        } elseif ( isset( $in['secret_key'] ) && trim( (string) $in['secret_key'] ) !== '' ) {
            $v = trim( (string) $in['secret_key'] );
            if ( ! preg_match( '/^[A-Za-z0-9\-]{8,120}$/', $v ) ) {
                return 'That secret key doesn\'t look right. Copy it again from PayPlus (Settings → API).';
            }
            $s['secret_key'] = $v;
        }
        if ( array_key_exists( 'title', $in ) ) {
            $title = trim( sanitize_text_field( (string) $in['title'] ) );
            if ( mb_strlen( $title ) > 100 ) return 'Names at checkout can be up to 100 characters.';
            $s['title'] = $title === Qwoo_I18n::t( 'Credit card, Bit and more' ) ? '' : $title;
        }
        if ( array_key_exists( 'max_payments', $in ) ) {
            $n = (int) $in['max_payments'];
            if ( $n < 1 || $n > 36 ) return 'Installments can go up to 36 payments.';
            $s['max_payments'] = $n;
        }
        if ( array_key_exists( 'installments_from', $in ) ) {
            $from = trim( (string) $in['installments_from'] );
            if ( $from !== '' && ( ! is_numeric( $from ) || (float) $from < 0 || (float) $from > 1000000 ) ) {
                return 'Enter the order total from which installments are offered, or leave it empty.';
            }
            $s['installments_from'] = $from === '' ? '' : wc_format_decimal( $from, 2 );
        }
        if ( array_key_exists( 'invoices', $in ) ) $s['invoices'] = ! empty( $in['invoices'] );

        $new = [ (string) ( $s['api_key'] ?? '' ), (string) ( $s['secret_key'] ?? '' ), (string) ( $s['page_uid'] ?? '' ), ! empty( $s['test'] ) ];
        if ( ! empty( $s['enabled'] ) && ( $new[0] === '' || $new[1] === '' || $new[2] === '' ) ) {
            return 'Add your PayPlus API key, secret key and payment page UID first.';
        }
        if ( $new[0] !== '' && $new[1] !== '' && $new[2] !== '' && $new !== $old ) {
            $error = self::check_details( $new[0], $new[1], $new[2], $new[3] );
            if ( $error !== null ) return $error;
        }
        update_option( self::OPTION, $s, false );
        return null;
    }

    /** Opens (and leaves unused) a 1-shekel page with these details. Null when PayPlus accepts them. */
    private static function check_details( string $key, string $secret, string $page, bool $test ) {
        $site = self::storefront() !== '' ? self::storefront() : home_url();
        $data = self::api( 'PaymentPages/generateLink', [
            'payment_page_uid'  => $page,
            'amount'            => 1,
            'currency_code'     => get_woocommerce_currency(),
            'sendEmailApproval' => false,
            'sendEmailFailure'  => false,
            'charge_method'     => 1,
            'refURL_success'    => $site,
            'refURL_failure'    => $site,
            'more_info'         => 'openly-check',
            'expiry_datetime'   => 1,
        ], [ 'api_key' => $key, 'secret_key' => $secret, 'test' => $test ] );
        if ( ! is_wp_error( $data ) ) return null;
        return 'PayPlus didn\'t accept these details: ' . $data->get_error_message() . ' Check the API key, the secret key and the payment page UID in PayPlus (Settings → API), and whether they are test (staging) or live details.';
    }

    /* ---------------- PayPlus's API ---------------- */

    /** POSTs JSON; answers with PayPlus's data, or a WP_Error with its message. */
    public static function api( string $path, array $body, ?array $creds = null ) {
        $s     = $creds ?? self::settings();
        $base  = ! empty( $s['test'] ) ? self::STAGING : self::LIVE;
        $res   = wp_remote_post( $base . $path, [
            'timeout' => 25,
            // Both header styles: the docs show api-key / secret-key, PayPlus's own WooCommerce plugin sends one Authorization JSON.
            'headers' => [
                'Content-Type'  => 'application/json',
                'api-key'       => (string) $s['api_key'],
                'secret-key'    => (string) $s['secret_key'],
                'Authorization' => (string) wp_json_encode( [ 'api_key' => (string) $s['api_key'], 'secret_key' => (string) $s['secret_key'] ] ),
            ],
            'body'    => wp_json_encode( $body ),
        ] );
        if ( is_wp_error( $res ) ) return new WP_Error( 'qwoo_payplus_retry', 'PayPlus didn\'t answer: ' . $res->get_error_message() );
        $code = (int) wp_remote_retrieve_response_code( $res );
        $json = json_decode( (string) wp_remote_retrieve_body( $res ), true );
        $ok   = is_array( $json ) && ( ( $json['results']['status'] ?? '' ) === 'success' || (string) ( $json['results']['code'] ?? '' ) === '0' );
        // Busy, or our details aren't accepted: nothing is known about the payment.
        if ( $code >= 500 || $code === 429 || ! is_array( $json ) ) return new WP_Error( 'qwoo_payplus_retry', 'PayPlus answered ' . $code . '.' );
        if ( $code === 401 || $code === 403 ) return new WP_Error( 'qwoo_payplus_keys', 'PayPlus didn\'t accept the keys.' );
        if ( $code >= 300 || ! $ok ) {
            $msg = is_array( $json ) ? (string) ( $json['results']['description'] ?? $json['message'] ?? $json['error'] ?? '' ) : '';
            return new WP_Error( 'qwoo_payplus_api', $msg !== '' ? sanitize_text_field( $msg ) : 'PayPlus answered ' . $code . '.' );
        }
        return is_array( $json['data'] ?? null ) ? $json['data'] : [];
    }

    /** The first value under any of these keys, anywhere in the answer (PayPlus nests transaction details). */
    private static function find( $data, array $keys ) {
        if ( ! is_array( $data ) ) return null;
        foreach ( $keys as $k ) {
            if ( array_key_exists( $k, $data ) && ! is_array( $data[ $k ] ) && $data[ $k ] !== null && $data[ $k ] !== '' ) return $data[ $k ];
        }
        foreach ( $data as $v ) {
            if ( is_array( $v ) ) {
                $hit = self::find( $v, $keys );
                if ( $hit !== null ) return $hit;
            }
        }
        return null;
    }

    /* ---------------- checkout ---------------- */

    public static function storefront(): string {
        return class_exists( 'Qwoo_Technical_Settings' ) ? (string) Qwoo_Technical_Settings::get_primary_frontend_domain() : '';
    }

    /** Opens the PayPlus page for an order: its address, or a WP_Error for the shopper. */
    public static function start_payment( WC_Order $order ) {
        $s    = self::settings();
        $site = self::storefront();
        if ( ! self::ready() ) {
            return new WP_Error( 'qwoo_payplus_off', Qwoo_I18n::t( 'This payment method isn\'t available right now. Choose another one.' ) );
        }
        $total = round( (float) $order->get_total(), 2 );
        if ( $total <= 0 ) return new WP_Error( 'qwoo_payplus_sum', Qwoo_I18n::t( 'This order has nothing to pay.' ) );

        $back = [ 'orderId' => $order->get_id(), 'order_key' => $order->get_order_key(), 'billing_email' => $order->get_billing_email(), 'pm' => 'payplus' ];
        $name = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
        $body = [
            'payment_page_uid'  => $s['page_uid'],
            'amount'            => $total,
            'currency_code'     => get_woocommerce_currency(),
            'charge_method'     => 1,
            'sendEmailApproval' => false,
            'sendEmailFailure'  => false,
            'language_code'     => strpos( (string) get_locale(), 'he' ) === 0 ? 'he' : 'en',
            'refURL_success'    => add_query_arg( array_map( 'rawurlencode', $back ), $site . '/thank-you' ),
            'refURL_failure'    => $site . '/checkout',
            'refURL_cancel'     => $site . '/checkout',
            'refURL_callback'   => self::notify_url( $order ),
            'send_failure_callback' => false,
            'more_info'         => (string) $order->get_id(),
            'more_info_2'       => (string) $order->get_order_number(),
            'customer'          => array_filter( [
                'customer_name' => $name !== '' ? $name : $order->get_billing_email(),
                'email'         => $order->get_billing_email(),
                'phone'         => $order->get_billing_phone(),
                'address'       => $order->get_billing_address_1(),
                'city'          => $order->get_billing_city(),
            ], static fn( $v ) => $v !== '' && $v !== null ),
        ];
        // Installments follow the PayPlus payment page's own settings, as in PayPlus's WooCommerce plugin: the docs' `payments`
        // sets an exact number of installments, not a maximum (2026-12-21). max_payments / installments_from stay saved, unused.
        if ( $s['invoices'] ) {
            $body['initial_invoice'] = true;
            $items = self::items( $order );
            if ( $items ) $body['items'] = $items;
        }
        $data = self::api( 'PaymentPages/generateLink', $body );
        $url  = is_array( $data ) ? (string) ( $data['payment_page_link'] ?? '' ) : '';
        $host = $url !== '' ? (string) wp_parse_url( $url, PHP_URL_HOST ) : '';
        if ( is_wp_error( $data ) || $url === '' || ! preg_match( self::HOSTS, $host ) || strpos( $url, 'https://' ) !== 0 ) {
            $order->add_order_note( 'PayPlus didn\'t open a payment page' . ( is_wp_error( $data ) ? ': ' . $data->get_error_message() : '.' ) );
            return new WP_Error( 'qwoo_payplus_start', Qwoo_I18n::t( 'The payment page couldn\'t be opened. Check your details and try again, or choose another payment method.' ) );
        }
        $order->update_meta_data( '_qwoo_payplus_page_request', sanitize_text_field( (string) ( $data['page_request_uid'] ?? '' ) ) );
        $order->update_meta_data( '_qwoo_payplus_test', $s['test'] ? 'yes' : 'no' );
        $order->update_meta_data( '_qwoo_payplus_key', substr( hash( 'sha256', $s['api_key'] ), 0, 16 ) );
        Qwoo_Pay_Watch::opened( $order, 'payplus' );
        $order->add_order_note( $s['test'] ? 'PayPlus test payment page opened (staging details).' : 'PayPlus payment page opened. Waiting for the payment.' );
        $order->save();
        return $url;
    }

    /** The order's lines for PayPlus's invoice (prices with VAT); null when they don't add up to the total. */
    private static function items( WC_Order $order ): ?array {
        $items = [];
        $sum   = 0.0;
        foreach ( $order->get_items() as $item ) {
            $qty   = max( 1, (int) $item->get_quantity() );
            $total = (float) $item->get_total() + (float) $item->get_total_tax();
            $items[] = [ 'name' => mb_substr( $item->get_name(), 0, 120 ), 'quantity' => $qty, 'price' => round( $total / $qty, 2 ), 'vat_type' => 0 ];
            $sum += round( $total / $qty, 2 ) * $qty;
        }
        $ship = (float) $order->get_shipping_total() + (float) $order->get_shipping_tax();
        if ( $ship > 0 ) {
            $items[] = [ 'name' => Qwoo_I18n::t( 'Shipping' ), 'quantity' => 1, 'price' => round( $ship, 2 ), 'vat_type' => 0, 'shipping' => true ];
            $sum    += round( $ship, 2 );
        }
        foreach ( $order->get_fees() as $fee ) {
            $amount = round( (float) $fee->get_total() + (float) $fee->get_total_tax(), 2 );
            if ( $amount == 0 ) continue;
            $items[] = [ 'name' => mb_substr( $fee->get_name(), 0, 120 ), 'quantity' => 1, 'price' => $amount, 'vat_type' => 0 ];
            $sum    += $amount;
        }
        if ( abs( $sum - (float) $order->get_total() ) > 0.01 ) {
            return [ [ 'name' => Qwoo_I18n::t( 'Order #{n}', [ 'n' => $order->get_order_number() ] ), 'quantity' => 1, 'price' => round( (float) $order->get_total(), 2 ), 'vat_type' => 0 ] ];
        }
        return $items;
    }

    private static function notify_url( WC_Order $order ): string {
        return add_query_arg( [ 'o' => $order->get_id(), 'k' => self::sign( $order->get_id() ) ], rest_url( 'qwoo-payplus/v1/notify' ) );
    }

    private static function sign( $order_id ): string {
        return substr( hash_hmac( 'sha256', 'payplus-notify|' . (int) $order_id, wp_salt( 'auth' ) ), 0, 32 );
    }

    /* ---------------- after the payment ---------------- */

    public static function register_routes() {
        // PayPlus's servers have no proxy secret: outside "qwoo" on purpose. The signed address picks the order.
        register_rest_route( 'qwoo-payplus/v1', '/notify', [
            'methods'             => [ 'POST', 'GET' ],
            'callback'            => [ __CLASS__, 'rest_notify' ],
            'permission_callback' => '__return_true',
        ] );
        register_rest_route( 'qwoo-payplus/v1', '/check', [
            'methods'             => 'GET',
            'callback'            => [ __CLASS__, 'rest_check' ],
            'permission_callback' => '__return_true',
        ] );
    }

    public static function rest_notify( WP_REST_Request $r ) {
        $id    = absint( $r->get_param( 'o' ) );
        $order = $id ? wc_get_order( $id ) : null;
        if ( ! $order || ! hash_equals( self::sign( $id ), (string) $r->get_param( 'k' ) ) || ! Qwoo_Pay_Watch::has( $order, 'payplus' ) ) {
            return new WP_REST_Response( [ 'ok' => false ], 404 );
        }
        $result = self::confirm( $order );
        if ( is_wp_error( $result ) ) {
            return new WP_REST_Response( [ 'ok' => false ], 503 );
        }
        return new WP_REST_Response( [ 'ok' => true ], 200 );
    }

    public static function rest_check( WP_REST_Request $r ) {
        $id    = absint( $r->get_param( 'order' ) );
        $key   = (string) $r->get_param( 'key' );
        $order = $id ? wc_get_order( $id ) : null;
        if ( ! $order || $key === '' || ! hash_equals( $order->get_order_key(), $key ) || ! Qwoo_Pay_Watch::has( $order, 'payplus' ) ) {
            return new WP_Error( 'qwoo_payplus_no_order', 'Order not found.', [ 'status' => 404 ] );
        }
        $limit = 'qwoo_payplus_chk_' . $id;
        if ( ! Qwoo_Pay_Watch::settled( $order ) && ! get_transient( $limit ) ) {
            set_transient( $limit, 1, 5 );
            Qwoo_Pay_Watch::check( $order, false );
            $order = wc_get_order( $id );
        }
        $response = rest_ensure_response( [ 'paid' => $order->is_paid(), 'status' => $order->get_status() ] );
        $response->header( 'Cache-Control', 'no-store' );
        return $response;
    }

    /** Asks about the order's pages and completes it when one was paid (Qwoo_Pay_Watch::check): true, false (not yet) or a WP_Error. */
    public static function confirm( WC_Order $order ) {
        return Qwoo_Pay_Watch::check( $order );
    }

    /** Asks PayPlus about the page the order's meta names: { status, sum, meta (what to keep on the order), note }, or a WP_Error when it couldn't be asked. */
    public static function ask( WC_Order $order, ?array $page = null ) {
        $open = [ 'status' => 'open', 'sum' => 0.0, 'meta' => [], 'note' => [] ];
        $uid  = Qwoo_Pay_Watch::of( $order, $page, '_qwoo_payplus_page_request' );
        if ( $uid === '' ) return $open;
        $s = self::settings();
        if ( substr( hash( 'sha256', $s['api_key'] ), 0, 16 ) !== Qwoo_Pay_Watch::of( $order, $page, '_qwoo_payplus_key' ) || ( $s['test'] ? 'yes' : 'no' ) !== Qwoo_Pay_Watch::of( $order, $page, '_qwoo_payplus_test' ) ) {
            Qwoo_Pay_Watch::note_once( $order, '_qwoo_payplus_changed', 'The PayPlus details changed after this payment page opened, so the payment can\'t be checked automatically. Check it in PayPlus.' );
            return $open;
        }
        $data = self::api( 'PaymentPages/ipn', [ 'payment_request_uid' => $uid ] );
        if ( is_wp_error( $data ) ) {
            // "Not found" until the shopper pays.
            return in_array( $data->get_error_code(), [ 'qwoo_payplus_retry', 'qwoo_payplus_keys' ], true ) ? $data : $open;
        }
        $status = (string) self::find( $data, [ 'status_code' ] );
        $ref    = (string) self::find( $data, [ 'more_info' ] );
        $sum    = self::find( $data, [ 'amount', 'amount_paid', 'total' ] );
        $cur    = strtoupper( (string) self::find( $data, [ 'currency', 'currency_code' ] ) );
        $tx     = (string) ( self::find( $data, [ 'transaction_uid' ] ) ?? self::find( (array) ( $data['transaction'] ?? [] ), [ 'uid' ] ) ?? '' );
        // As PayPlus's own plugin: the code is 000 and, when the answer says it, the status is approved.
        $state = strtolower( (string) ( $data['status'] ?? self::find( (array) ( $data['transaction'] ?? [] ), [ 'status' ] ) ?? '' ) );
        if ( $status !== '000' || ( $state !== '' && $state !== 'approved' ) ) return $open;
        if ( $ref !== '' && $ref !== (string) $order->get_id() ) {
            error_log( 'qwoo: PayPlus result for order ' . $order->get_id() . ' names another order.' );
            return $open;
        }
        $last4    = (string) self::find( $data, [ 'four_digits', 'card_last_four', 'last_four_digits' ] );
        $approval = (string) self::find( $data, [ 'approval_number', 'approval_num' ] );
        $method   = (string) self::find( $data, [ 'method', 'payment_method', 'charge_method_name' ] );
        $payments = (int) self::find( $data, [ 'number_of_payments', 'payments' ] );
        // The sum, and the currency when the answer names one (a code of three letters).
        $wrong = $sum === null || abs( (float) $sum - (float) $order->get_total() ) > 0.01 || ( preg_match( '/^[A-Z]{3}$/', $cur ) && $cur !== $order->get_currency() );
        return [
            'status' => $wrong ? 'mismatch' : 'paid',
            'sum'    => (float) $sum,
            'meta'   => [ '_qwoo_payplus_tx_uid' => sanitize_text_field( $tx ) ],
            'note'   => array_filter( [
                $method !== '' ? sanitize_text_field( $method ) : '',
                $last4 !== '' ? '••' . sanitize_text_field( $last4 ) : '',
                $approval !== '' ? 'approval ' . sanitize_text_field( $approval ) : '',
                $payments > 1 ? $payments . ' payments' : '',
            ] ),
        ];
    }

    /** Completes the order when its page was paid in full (once; Qwoo_Pay_Watch::check holds the lock). True, false or a WP_Error. */
    public static function settle( WC_Order $order, ?array $page = null ) {
        $got = self::ask( $order, $page );
        if ( is_wp_error( $got ) ) return $got;
        if ( $got['status'] === 'open' ) return false;
        Qwoo_Pay_Watch::use_page( $order, $page );
        foreach ( $got['meta'] as $k => $v ) $order->update_meta_data( $k, $v );
        if ( $got['status'] === 'mismatch' ) {
            if ( $order->get_meta( '_qwoo_payplus_sum_warned' ) !== 'yes' ) {
                $order->update_meta_data( '_qwoo_payplus_sum_warned', 'yes' );
                $order->add_order_note( sprintf( 'PayPlus reports a payment of %s, but the order total is %s. The order was not marked as paid: check it in PayPlus.', $got['sum'] > 0 ? wc_format_decimal( $got['sum'], 2 ) : '?', wc_format_decimal( $order->get_total(), 2 ) ) );
                $order->update_status( 'on-hold' );
                $order->save();
            }
            return false;
        }
        $order->add_order_note( ( $order->get_meta( '_qwoo_payplus_test' ) === 'yes' ? 'Paid with PayPlus (staging)' : 'Paid with PayPlus' ) . ( $got['note'] ? ': ' . implode( ', ', $got['note'] ) : '' ) . '.' );
        $order->payment_complete( $got['meta']['_qwoo_payplus_tx_uid'] );
        return true;
    }

    /** Refunds through PayPlus. True, or a WP_Error with PayPlus's message. */
    public static function refund( WC_Order $order, $amount ) {
        $tx = (string) $order->get_meta( '_qwoo_payplus_tx_uid' );
        if ( $tx === '' ) return new WP_Error( 'qwoo_payplus_refund', 'This order has no PayPlus payment to refund.' );
        if ( (float) $amount <= 0 || (float) $amount > (float) $order->get_total() + 0.001 ) return new WP_Error( 'qwoo_payplus_refund', 'The refund can be up to the order total.' );
        $body = [ 'transaction_uid' => $tx, 'amount' => round( (float) $amount, 2 ), 'more_info' => 'Refund for order ' . $order->get_order_number() ];
        if ( self::settings()['invoices'] ) $body['initial_invoice'] = true;
        $data = Qwoo_Pay_Watch::refund( $order, $amount, 'PayPlus', static function () use ( $body ) {
            $data = self::api( 'Transactions/RefundByTransactionUID', $body );
            return is_wp_error( $data ) && $data->get_error_code() === 'qwoo_payplus_retry' ? new WP_Error( 'qwoo_payplus_retry', $data->get_error_message(), [ 'unsure' => true ] ) : $data;
        } );
        if ( is_wp_error( $data ) ) return $data;
        // PayPlus's "success" is the request; the refund itself must also say 000 (as PayPlus's own plugin checks).
        $code = (string) ( $data['transaction']['status_code'] ?? self::find( $data, [ 'status_code' ] ) ?? '' );
        if ( $code !== '000' ) {
            $why = (string) ( self::find( $data, [ 'status_description', 'description' ] ) ?? '' );
            return new WP_Error( 'qwoo_payplus_refund', 'PayPlus didn\'t make the refund' . ( $why !== '' ? ': ' . sanitize_text_field( $why ) : ( $code !== '' ? ' (code ' . sanitize_text_field( $code ) . ')' : '' ) ) . '. Check it in PayPlus.' );
        }
        $rid = (string) ( $data['transaction']['uid'] ?? '' );
        $order->add_order_note( sprintf( 'Refunded %s through PayPlus%s.', wc_format_decimal( $amount, 2 ), $rid !== '' ? ' (transaction ' . sanitize_text_field( $rid ) . ')' : '' ) );
        return true;
    }
}

/** The checkout method. Settings live in Qwoo_PayPlus (the dashboard edits them). */
add_action( 'plugins_loaded', static function () {
    if ( ! class_exists( 'WC_Payment_Gateway' ) || class_exists( 'Qwoo_PayPlus_Gateway' ) ) return;

    class Qwoo_PayPlus_Gateway extends WC_Payment_Gateway {
        public function __construct() {
            $s                        = Qwoo_PayPlus::settings();
            $this->id                 = 'payplus';
            $this->method_title       = 'PayPlus';
            $this->method_description = 'Payments through PayPlus. Set up in the Openly dashboard: Settings → Payments.';
            $this->has_fields         = false;
            $this->supports           = [ 'products', 'refunds' ];
            $this->enabled            = $s['enabled'] ? 'yes' : 'no';
            $this->title              = $s['title'];
            $this->description        = '';
        }

        public function is_available() {
            return Qwoo_PayPlus::ready() && parent::is_available();
        }

        public function process_payment( $order_id ) {
            $order = wc_get_order( $order_id );
            if ( ! $order ) return [ 'result' => 'failure' ];
            $url = Qwoo_PayPlus::start_payment( $order );
            if ( is_wp_error( $url ) ) {
                wc_add_notice( $url->get_error_message(), 'error' );
                return [ 'result' => 'failure' ];
            }
            return [ 'result' => 'success', 'redirect' => $url ];
        }

        public function can_refund_order( $order ) {
            return $order && $order->get_meta( '_qwoo_payplus_tx_uid' ) !== '';
        }

        public function process_refund( $order_id, $amount = null, $reason = '' ) {
            $order = wc_get_order( $order_id );
            if ( ! $order || $amount === null ) return new WP_Error( 'qwoo_payplus_refund', 'Nothing to refund.' );
            return Qwoo_PayPlus::refund( $order, $amount );
        }
    }
}, 20 );

Qwoo_PayPlus::init();
