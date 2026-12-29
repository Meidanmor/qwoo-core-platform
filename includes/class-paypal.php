<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * PayPal payments (any country), through PayPal's Orders v2 REST API.
 *
 * One WooCommerce payment method, "paypal": checkout makes a PayPal order and
 * sends the shopper to PayPal to approve it (payment_source.paypal with
 * return / cancel addresses; no PayPal script on the storefront). The owner
 * enters a REST app's Client ID and Secret (developer.paypal.com → Apps &
 * Credentials), live or sandbox.
 *
 * The flow:
 *   1. Checkout: POST /v2/checkout/orders (intent CAPTURE, the order's total,
 *      custom_id = the order id). PayPal answers with its payer-action link,
 *      which the Store API returns as payment_result.redirect_url.
 *   2. The shopper approves and comes back to /thank-you. The storefront asks
 *      qwoo-paypal/v1/check (order id + key); the store asks PayPal for the
 *      order, captures it when approved (one capture, idempotent request id)
 *      and checks the capture, the sum and the currency before completing.
 *   Money moves only at the capture, so an approval with no return takes nothing.
 *
 * Settings: option qwoo_paypal (the secret is never sent back to the dashboard).
 * Order meta: _qwoo_paypal_* (never shown to the shopper).
 */
class Qwoo_PayPal {

    const OPTION  = 'qwoo_paypal';
    const LIVE    = 'https://api-m.paypal.com';
    const SANDBOX = 'https://api-m.sandbox.paypal.com';
    const HOSTS   = '/(^|\.)paypal\.com$/';

    /** Currencies PayPal takes (developer.paypal.com → supported currencies); zero-decimal ones apart. */
    const CURRENCIES = [ 'AUD', 'BRL', 'CAD', 'CNY', 'CZK', 'DKK', 'EUR', 'HKD', 'HUF', 'ILS', 'JPY', 'MYR', 'MXN', 'TWD', 'NZD', 'NOK', 'PHP', 'PLN', 'GBP', 'SGD', 'SEK', 'CHF', 'THB', 'USD' ];
    const NO_DECIMALS = [ 'HUF', 'JPY', 'TWD' ];

    public static function init() {
        add_filter( 'woocommerce_payment_gateways', [ __CLASS__, 'register_gateway' ] );
        add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
    }

    public static function register_gateway( $gateways ) {
        if ( class_exists( 'Qwoo_PayPal_Gateway' ) ) $gateways[] = new Qwoo_PayPal_Gateway();
        return $gateways;
    }

    /* ---------------- settings ---------------- */

    public static function settings(): array {
        $saved = get_option( self::OPTION, [] );
        $saved = is_array( $saved ) ? $saved : [];
        return [
            'enabled'   => ! empty( $saved['enabled'] ),
            'test'      => ! empty( $saved['test'] ),
            'client_id' => (string) ( $saved['client_id'] ?? '' ),
            'secret'    => (string) ( $saved['secret'] ?? '' ),
            'title'     => (string) ( $saved['title'] ?? '' ) !== '' ? (string) $saved['title'] : 'PayPal',
        ];
    }

    public static function currency_ok(): bool {
        return in_array( get_woocommerce_currency(), self::CURRENCIES, true );
    }

    public static function ready(): bool {
        $s = self::settings();
        return $s['enabled'] && $s['client_id'] !== '' && $s['secret'] !== '' && self::currency_ok() && self::storefront() !== '';
    }

    public static function dashboard_state(): array {
        $s = self::settings();
        return [
            'currency'    => get_woocommerce_currency(),
            'currency_ok' => self::currency_ok(),
            'storefront'  => self::storefront() !== '',
            'enabled'     => $s['enabled'],
            'test'        => $s['test'],
            'client_id'   => $s['client_id'],
            'has_secret'  => $s['secret'] !== '',
            'title'       => $s['title'],
        ];
    }

    /** Saves what the dashboard sent; new details are checked with PayPal (a token). Null, or a message. */
    public static function save( array $in ) {
        $s   = get_option( self::OPTION, [] );
        $s   = is_array( $s ) ? $s : [];
        $cur = self::settings();
        $old = [ $cur['client_id'], $cur['secret'], $cur['test'] ];

        if ( array_key_exists( 'test', $in ) ) $s['test'] = ! empty( $in['test'] );
        if ( array_key_exists( 'enabled', $in ) ) $s['enabled'] = ! empty( $in['enabled'] );
        if ( array_key_exists( 'client_id', $in ) ) {
            $v = trim( (string) $in['client_id'] );
            if ( $v !== '' && ! preg_match( '/^[A-Za-z0-9_\-]{20,128}$/', $v ) ) {
                return 'That Client ID doesn\'t look right. Copy it again from PayPal (Apps & Credentials).';
            }
            $s['client_id'] = $v;
        }
        if ( ! empty( $in['clear_secret'] ) ) {
            $s['secret'] = '';
        } elseif ( isset( $in['secret'] ) && trim( (string) $in['secret'] ) !== '' ) {
            $v = trim( (string) $in['secret'] );
            if ( ! preg_match( '/^[A-Za-z0-9_\-]{20,128}$/', $v ) ) {
                return 'That Secret doesn\'t look right. Copy it again from PayPal (Apps & Credentials).';
            }
            $s['secret'] = $v;
        }
        if ( array_key_exists( 'title', $in ) ) {
            $title = trim( sanitize_text_field( (string) $in['title'] ) );
            if ( mb_strlen( $title ) > 100 ) return 'Names at checkout can be up to 100 characters.';
            $s['title'] = $title === 'PayPal' ? '' : $title;
        }
        $new = [ (string) ( $s['client_id'] ?? '' ), (string) ( $s['secret'] ?? '' ), ! empty( $s['test'] ) ];
        if ( ! empty( $s['enabled'] ) ) {
            if ( $new[0] === '' || $new[1] === '' ) return 'Add your PayPal Client ID and Secret first.';
            if ( ! self::currency_ok() ) return sprintf( 'PayPal doesn\'t take payments in %s. Change the store\'s currency, or leave PayPal off.', get_woocommerce_currency() );
        }
        if ( $new[0] !== '' && $new[1] !== '' && $new !== $old ) {
            delete_transient( self::token_key( $new[0], $new[2] ) );
            $token = self::token( [ 'client_id' => $new[0], 'secret' => $new[1], 'test' => $new[2] ] );
            if ( is_wp_error( $token ) ) {
                return 'PayPal didn\'t accept this Client ID and Secret' . ( $new[2] ? ' as sandbox details' : ' as live details' ) . '. Check them in PayPal (Apps & Credentials), and that the Sandbox / Live switch matches.';
            }
        }
        update_option( self::OPTION, $s, false );
        return null;
    }

    /* ---------------- PayPal's API ---------------- */

    private static function base( bool $test ): string {
        return $test ? self::SANDBOX : self::LIVE;
    }

    private static function token_key( string $client, bool $test ): string {
        return 'qwoo_paypal_tok_' . substr( md5( $client . '|' . ( $test ? 't' : 'l' ) ), 0, 12 );
    }

    /** An access token (kept until a minute before it runs out), or WP_Error. */
    private static function token( ?array $creds = null ) {
        $s   = $creds ?? self::settings();
        $key = self::token_key( (string) $s['client_id'], ! empty( $s['test'] ) );
        $tok = get_transient( $key );
        if ( is_string( $tok ) && $tok !== '' ) return $tok;
        $res = wp_remote_post( self::base( ! empty( $s['test'] ) ) . '/v1/oauth2/token', [
            'timeout' => 20,
            'headers' => [ 'Authorization' => 'Basic ' . base64_encode( $s['client_id'] . ':' . $s['secret'] ), 'Content-Type' => 'application/x-www-form-urlencoded' ],
            'body'    => 'grant_type=client_credentials',
        ] );
        if ( is_wp_error( $res ) ) return new WP_Error( 'qwoo_paypal_retry', 'PayPal didn\'t answer.' );
        $json = json_decode( (string) wp_remote_retrieve_body( $res ), true );
        if ( (int) wp_remote_retrieve_response_code( $res ) !== 200 || empty( $json['access_token'] ) ) {
            return new WP_Error( 'qwoo_paypal_auth', 'PayPal refused the details.' );
        }
        set_transient( $key, (string) $json['access_token'], max( 60, (int) ( $json['expires_in'] ?? 3600 ) - 120 ) );
        return (string) $json['access_token'];
    }

    /** One call: [ status, data ] or WP_Error (no answer / no token). */
    public static function api( string $method, string $path, ?array $body = null, string $request_id = '' ) {
        $s     = self::settings();
        $token = self::token();
        if ( is_wp_error( $token ) ) return $token;
        $headers = [ 'Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json', 'Prefer' => 'return=representation' ];
        if ( $request_id !== '' ) $headers['PayPal-Request-Id'] = $request_id;
        $res = wp_remote_request( self::base( $s['test'] ) . $path, [
            'method'  => $method,
            'timeout' => 25,
            'headers' => $headers,
            'body'    => $body === null ? null : wp_json_encode( $body ),
        ] );
        if ( is_wp_error( $res ) ) return new WP_Error( 'qwoo_paypal_retry', 'PayPal didn\'t answer.' );
        $code = (int) wp_remote_retrieve_response_code( $res );
        if ( $code === 401 ) delete_transient( self::token_key( $s['client_id'], $s['test'] ) );
        if ( $code >= 500 ) return new WP_Error( 'qwoo_paypal_retry', 'PayPal answered ' . $code . '.' );
        $data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
        return [ $code, is_array( $data ) ? $data : [] ];
    }

    private static function error_text( array $data ): string {
        $issue = (string) ( $data['details'][0]['issue'] ?? '' );
        $desc  = (string) ( $data['details'][0]['description'] ?? $data['message'] ?? '' );
        return sanitize_text_field( trim( $issue . ( $issue !== '' && $desc !== '' ? ': ' : '' ) . $desc ) );
    }

    public static function money( float $v, string $currency ): string {
        return in_array( $currency, self::NO_DECIMALS, true ) ? (string) (int) round( $v ) : number_format( $v, 2, '.', '' );
    }

    /* ---------------- checkout ---------------- */

    public static function storefront(): string {
        return class_exists( 'Qwoo_Technical_Settings' ) ? (string) Qwoo_Technical_Settings::get_primary_frontend_domain() : '';
    }

    /** Makes the PayPal order and answers with PayPal's approval page, or a WP_Error for the shopper. */
    public static function start_payment( WC_Order $order ) {
        $s    = self::settings();
        $site = self::storefront();
        $cur  = get_woocommerce_currency();
        if ( ! self::ready() ) {
            return new WP_Error( 'qwoo_paypal_off', Qwoo_I18n::t( 'This payment method isn\'t available right now. Choose another one.' ) );
        }
        $total = (float) $order->get_total();
        if ( $total <= 0 ) return new WP_Error( 'qwoo_paypal_sum', Qwoo_I18n::t( 'This order has nothing to pay.' ) );
        if ( in_array( $cur, self::NO_DECIMALS, true ) && abs( $total - round( $total ) ) > 0.001 ) {
            return new WP_Error( 'qwoo_paypal_sum', Qwoo_I18n::t( 'This payment method isn\'t available right now. Choose another one.' ) );
        }
        $back = [ 'orderId' => $order->get_id(), 'order_key' => $order->get_order_key(), 'billing_email' => $order->get_billing_email(), 'pm' => 'openly_paypal' ];
        $lang = strpos( (string) get_locale(), 'he' ) === 0 ? 'he-IL' : str_replace( '_', '-', (string) get_locale() );
        $body = [
            'intent'         => 'CAPTURE',
            'purchase_units' => [ [
                'reference_id' => (string) $order->get_id(),
                'custom_id'    => (string) $order->get_id(),
                'invoice_id'   => 'openly-' . substr( md5( home_url() ), 0, 6 ) . '-' . $order->get_id() . '-' . substr( (string) $order->get_order_key(), -6 ),
                'description'  => mb_substr( Qwoo_I18n::t( 'Order #{n}', [ 'n' => $order->get_order_number() ] ) . ' ' . html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES ), 0, 127 ),
                'amount'       => [ 'currency_code' => $cur, 'value' => self::money( $total, $cur ) ],
            ] ],
            'payment_source' => [ 'paypal' => [ 'experience_context' => array_filter( [
                'return_url'          => add_query_arg( array_map( 'rawurlencode', $back ), $site . '/thank-you' ),
                'cancel_url'          => $site . '/checkout',
                'user_action'         => 'PAY_NOW',
                'shipping_preference' => 'NO_SHIPPING',
                'brand_name'          => mb_substr( html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES ), 0, 127 ),
                'locale'              => preg_match( '/^[a-z]{2}-[A-Z]{2}$/', $lang ) ? $lang : null,
            ] ) ] ],
        ];
        $out = self::api( 'POST', '/v2/checkout/orders', $body, 'openly-create-' . $order->get_id() . '-' . substr( md5( wp_json_encode( $body['purchase_units'] ) ), 0, 10 ) );
        $url = '';
        if ( ! is_wp_error( $out ) && $out[0] < 300 ) {
            foreach ( (array) ( $out[1]['links'] ?? [] ) as $l ) {
                if ( in_array( $l['rel'] ?? '', [ 'payer-action', 'approve' ], true ) ) { $url = (string) ( $l['href'] ?? '' ); break; }
            }
        }
        $host = $url !== '' ? (string) wp_parse_url( $url, PHP_URL_HOST ) : '';
        if ( $url === '' || strpos( $url, 'https://' ) !== 0 || ! preg_match( self::HOSTS, $host ) ) {
            $order->add_order_note( 'PayPal didn\'t open a payment page' . ( is_wp_error( $out ) ? ': ' . $out->get_error_message() : ( ! empty( $out[1] ) ? ': ' . self::error_text( $out[1] ) : '.' ) ) );
            return new WP_Error( 'qwoo_paypal_start', Qwoo_I18n::t( 'The payment page couldn\'t be opened. Check your details and try again, or choose another payment method.' ) );
        }
        $order->update_meta_data( '_qwoo_paypal_order', sanitize_text_field( (string) $out[1]['id'] ) );
        $order->update_meta_data( '_qwoo_paypal_test', $s['test'] ? 'yes' : 'no' );
        $order->update_meta_data( '_qwoo_paypal_client', substr( hash( 'sha256', $s['client_id'] ), 0, 16 ) );
        Qwoo_Pay_Watch::opened( $order, 'paypal' );
        $order->add_order_note( $s['test'] ? 'PayPal sandbox payment opened.' : 'PayPal payment opened. Waiting for the shopper to approve it.' );
        $order->save();
        return $url;
    }

    /* ---------------- after the approval ---------------- */

    public static function register_routes() {
        register_rest_route( 'qwoo-paypal/v1', '/check', [
            'methods'             => 'GET',
            'callback'            => [ __CLASS__, 'rest_check' ],
            'permission_callback' => '__return_true',
        ] );
    }

    public static function rest_check( WP_REST_Request $r ) {
        $id    = absint( $r->get_param( 'order' ) );
        $key   = (string) $r->get_param( 'key' );
        $order = $id ? wc_get_order( $id ) : null;
        if ( ! $order || $key === '' || ! hash_equals( $order->get_order_key(), $key ) || ! Qwoo_Pay_Watch::has( $order, 'paypal' ) ) {
            return new WP_Error( 'qwoo_paypal_no_order', 'Order not found.', [ 'status' => 404 ] );
        }
        $limit = 'qwoo_paypal_chk_' . $id;
        if ( ! Qwoo_Pay_Watch::settled( $order ) && ! get_transient( $limit ) ) {
            set_transient( $limit, 1, 4 );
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

    /**
     * Captures the approved PayPal order (once) and completes the WooCommerce order when the capture
     * is complete, for this order, in full (Qwoo_Pay_Watch::check holds the lock). True when paid, false
     * when not (yet), or a WP_Error when PayPal couldn't be asked.
     */
    public static function settle( WC_Order $order, ?array $page = null ) {
        $pp = Qwoo_Pay_Watch::of( $order, $page, '_qwoo_paypal_order' );
        if ( $pp === '' ) return false;
        $s = self::settings();
        if ( substr( hash( 'sha256', $s['client_id'] ), 0, 16 ) !== Qwoo_Pay_Watch::of( $order, $page, '_qwoo_paypal_client' ) || ( $s['test'] ? 'yes' : 'no' ) !== Qwoo_Pay_Watch::of( $order, $page, '_qwoo_paypal_test' ) ) {
            Qwoo_Pay_Watch::note_once( $order, '_qwoo_paypal_changed', 'The PayPal details changed after this payment opened, so it can\'t be checked automatically. Check it in PayPal.' );
            return false;
        }
        $got = self::api( 'GET', '/v2/checkout/orders/' . rawurlencode( $pp ) );
        if ( is_wp_error( $got ) ) return $got;
        [ $code, $data ] = $got;
        // Busy, or our details aren't accepted: nothing is known about the payment.
        if ( in_array( $code, [ 401, 403, 429 ], true ) || $code >= 500 ) return new WP_Error( 'qwoo_paypal_retry', 'PayPal answered ' . $code . '.' );
        if ( $code !== 200 ) return false;
        if ( ( $data['status'] ?? '' ) === 'APPROVED' ) {
            // Another page may have been paid, or is being filled in now (Qwoo_Pay_Watch::check): not taken yet.
            if ( ! empty( $page['hold'] ) ) return false;
            // An older payment, from before the cart changed: the money isn't taken.
            $asked = $data['purchase_units'][0]['amount']['value'] ?? null;
            if ( $asked !== null && abs( (float) $asked - (float) $order->get_total() ) > 0.01 ) return false;
            $cap = self::api( 'POST', '/v2/checkout/orders/' . rawurlencode( $pp ) . '/capture', null, 'openly-capture-' . $pp );
            if ( is_wp_error( $cap ) ) return $cap;
            [ $code, $data ] = $cap;
            if ( $code === 429 || $code >= 500 ) return new WP_Error( 'qwoo_paypal_retry', 'PayPal answered ' . $code . '.' );
            if ( $code >= 300 ) {
                $text = self::error_text( $data );
                if ( $order->get_meta( '_qwoo_paypal_cap_failed' ) !== $text ) {
                    $order->update_meta_data( '_qwoo_paypal_cap_failed', $text );
                    $order->add_order_note( 'PayPal didn\'t take the payment' . ( $text !== '' ? ': ' . $text : '.' ) );
                    $order->save();
                }
                return false;
            }
        }
        if ( ( $data['status'] ?? '' ) !== 'COMPLETED' ) return false;
        $unit    = (array) ( $data['purchase_units'][0] ?? [] );
        $capture = (array) ( $unit['payments']['captures'][0] ?? [] );
        $custom  = (string) ( $capture['custom_id'] ?? $unit['custom_id'] ?? '' );
        if ( $custom !== '' && $custom !== (string) $order->get_id() ) {
            error_log( 'qwoo: PayPal order for order ' . $order->get_id() . ' names another order.' );
            return false;
        }
        // PayPal took money (or holds it) for this page: the order follows it.
        Qwoo_Pay_Watch::use_page( $order, $page );
        $status = (string) ( $capture['status'] ?? '' );
        $sum    = (float) ( $capture['amount']['value'] ?? 0 );
        $cur    = (string) ( $capture['amount']['currency_code'] ?? '' );
        if ( $status === 'PENDING' ) {
            if ( $order->get_meta( '_qwoo_paypal_pending' ) !== 'yes' ) {
                $order->update_meta_data( '_qwoo_paypal_pending', 'yes' );
                $order->update_meta_data( '_qwoo_paypal_capture', sanitize_text_field( (string) ( $capture['id'] ?? '' ) ) );
                $order->add_order_note( 'PayPal is holding this payment for review (' . sanitize_text_field( (string) ( $capture['status_details']['reason'] ?? 'pending' ) ) . '). Check it in PayPal before sending the order.' );
                $order->update_status( 'on-hold' );
                $order->save();
            }
            return false;
        }
        if ( $status !== 'COMPLETED' ) {
            // Held for review, and PayPal said no in the end.
            if ( in_array( $status, [ 'DECLINED', 'FAILED' ], true ) && $order->get_meta( '_qwoo_paypal_pending' ) === 'yes' ) {
                $order->delete_meta_data( '_qwoo_paypal_pending' );
                $order->update_status( 'failed', 'PayPal turned this payment down after its review: no money came in.' );
                $order->save();
            }
            return false;
        }
        if ( $cur !== get_woocommerce_currency() || abs( $sum - (float) $order->get_total() ) > 0.01 ) {
            if ( $order->get_meta( '_qwoo_paypal_sum_warned' ) !== 'yes' ) {
                $order->update_meta_data( '_qwoo_paypal_sum_warned', 'yes' );
                $order->update_meta_data( '_qwoo_paypal_capture', sanitize_text_field( (string) ( $capture['id'] ?? '' ) ) );
                $order->add_order_note( sprintf( 'PayPal took %s %s, but the order total is %s %s. The order was not marked as paid: check it in PayPal.', wc_format_decimal( $sum, 2 ), $cur, wc_format_decimal( $order->get_total(), 2 ), get_woocommerce_currency() ) );
                $order->update_status( 'on-hold' );
                $order->save();
            }
            return false;
        }
        $cid = sanitize_text_field( (string) ( $capture['id'] ?? '' ) );
        $order->update_meta_data( '_qwoo_paypal_capture', $cid );
        $payer = sanitize_email( (string) ( $data['payer']['email_address'] ?? $data['payment_source']['paypal']['email_address'] ?? '' ) );
        $order->add_order_note( ( $order->get_meta( '_qwoo_paypal_test' ) === 'yes' ? 'Paid with PayPal (sandbox)' : 'Paid with PayPal' ) . ( $payer !== '' ? ' by ' . $payer : '' ) . ( $cid !== '' ? ', capture ' . $cid : '' ) . '.' );
        $order->payment_complete( $cid );
        return true;
    }

    /** Refunds a capture. True, or a WP_Error with PayPal's message. */
    public static function refund( WC_Order $order, $amount ) {
        $cid = (string) $order->get_meta( '_qwoo_paypal_capture' );
        // A cancelled order can be refunded too: it's the money that counts.
        if ( $cid === '' || ! Qwoo_Pay_Watch::settled( $order ) && $order->get_meta( '_qwoo_paypal_sum_warned' ) !== 'yes' ) return new WP_Error( 'qwoo_paypal_refund', 'This order has no PayPal payment to refund.' );
        $cur = (string) $order->get_currency();
        // The same request number again: PayPal answers with the first refund, it doesn't make another.
        for ( $try = 0; $try < 2; $try++ ) {
            $out = self::api( 'POST', '/v2/payments/captures/' . rawurlencode( $cid ) . '/refund', [ 'amount' => [ 'value' => self::money( (float) $amount, $cur ), 'currency_code' => $cur ] ], 'openly-refund-' . $order->get_id() . '-' . md5( $amount . '|' . count( $order->get_refunds() ) ) );
            if ( ! is_wp_error( $out ) || $out->get_error_code() !== 'qwoo_paypal_retry' ) break;
        }
        if ( is_wp_error( $out ) ) return $out->get_error_code() === 'qwoo_paypal_retry' ? Qwoo_Pay_Watch::refund_unsure( $order, 'PayPal didn\'t answer, so the refund may have gone through. Look at this payment in PayPal before refunding again.' ) : $out;
        if ( $out[0] >= 300 ) return new WP_Error( 'qwoo_paypal_refund', 'PayPal: ' . self::error_text( $out[1] ) );
        $order->add_order_note( sprintf( 'Refunded %s through PayPal (%s).', wc_format_decimal( $amount, 2 ), sanitize_text_field( (string) ( $out[1]['id'] ?? '' ) ) ) );
        return true;
    }
}

add_action( 'plugins_loaded', static function () {
    if ( ! class_exists( 'WC_Payment_Gateway' ) || class_exists( 'Qwoo_PayPal_Gateway' ) ) return;

    class Qwoo_PayPal_Gateway extends WC_Payment_Gateway {
        public function __construct() {
            $s                        = Qwoo_PayPal::settings();
            $this->id                 = 'openly_paypal';
            $this->method_title       = 'PayPal';
            $this->method_description = 'PayPal through Openly. Set up in the Openly dashboard: Settings → Payments.';
            $this->has_fields         = false;
            $this->supports           = [ 'products', 'refunds' ];
            $this->enabled            = $s['enabled'] ? 'yes' : 'no';
            $this->title              = $s['title'];
            $this->description        = '';
        }

        public function is_available() {
            return Qwoo_PayPal::ready() && parent::is_available();
        }

        public function process_payment( $order_id ) {
            $order = wc_get_order( $order_id );
            if ( ! $order ) return [ 'result' => 'failure' ];
            $url = Qwoo_PayPal::start_payment( $order );
            if ( is_wp_error( $url ) ) {
                wc_add_notice( $url->get_error_message(), 'error' );
                return [ 'result' => 'failure' ];
            }
            return [ 'result' => 'success', 'redirect' => $url ];
        }

        public function can_refund_order( $order ) {
            return $order && $order->get_meta( '_qwoo_paypal_capture' ) !== '';
        }

        public function process_refund( $order_id, $amount = null, $reason = '' ) {
            $order = wc_get_order( $order_id );
            if ( ! $order || $amount === null ) return new WP_Error( 'qwoo_paypal_refund', 'Nothing to refund.' );
            return Qwoo_PayPal::refund( $order, $amount );
        }
    }
}, 20 );

Qwoo_PayPal::init();
