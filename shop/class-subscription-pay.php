<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * How subscriptions get paid (Qwoo_Subscriptions). One interface:
 *   can_renew( gateway id )        whether a method can charge again by itself (offered at checkout)
 *   capture( order )               after a paid order: { auto, ref, card } to charge later, or null (pay by link)
 *   charge( sub, order, attempt )  true (paid) or a WP_Error; never a fake success
 *
 * Adapters:
 *   stripe   the WooCommerce Stripe Gateway saves the card (forced for subscription orders); renewals are a
 *            PaymentIntent with off_session + confirm through Stripe's API, keyed per order + attempt.
 *            Not tried against a live Stripe account yet.
 *   cardcom  the first payment page is opened as ChargeAndCreateToken (only when the owner confirmed the terminal
 *            has the "tokens" permission: Settings → Subscriptions); the token comes from LowProfile/GetLpResult
 *            (TokenInfo) and renewals go through Transactions/Transaction. Not tried against a real terminal.
 *   grow     TODO: Grow's recurring charges need Grow's premium recurring service and its API docs; until then
 *            Grow renewals come as a pay link (the shopper pays on Grow's page again).
 * Anything else (bank transfer, cash, …): the pay link.
 *
 * The pay page: /pay/<order>?key=<order key> on the storefront. GET qwoo/v1/pay-order tells what's owed and how it
 * can be paid; POST opens the provider's page (Cardcom, Grow) or a Stripe payment the page confirms with Stripe.js,
 * then POST pay-order/stripe-done checks it with Stripe and completes the order.
 */
class Qwoo_Sub_Pay {

    /** Order meta: a saved-card charge without an answer, { key, pi }. */
    const UNSURE = '_qwoo_sub_unsure';

    public static function init() {
        // Stripe: keep the card of an order that starts a subscription (also for shoppers who aren't signed in yet).
        add_filter( 'wc_stripe_force_save_payment_method', [ __CLASS__, 'stripe_force_save' ], 10, 2 );
        add_filter( 'wc_stripe_force_save_source', [ __CLASS__, 'stripe_force_save' ], 10, 2 );
        // Cardcom: a subscription's first payment page also makes a token.
        add_filter( 'http_request_args', [ __CLASS__, 'cardcom_token_page' ], 10, 2 );
    }

    /* ---------------- which methods can renew ---------------- */

    public static function can_renew( string $gateway ): bool {
        if ( $gateway === 'stripe' ) return self::stripe_key() !== '';
        if ( $gateway === 'cardcom_card' ) return self::cardcom_on();
        return false;
    }

    /** For Settings → Subscriptions: each connected method and how its renewals are paid. */
    public static function methods_state(): array {
        $out = [];
        $gws = function_exists( 'WC' ) && WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : [];
        foreach ( $gws as $id => $g ) {
            if ( ( $g->enabled ?? 'no' ) !== 'yes' ) continue;
            $kind = 'link';
            $note = '';
            if ( $id === 'stripe' ) $kind = self::stripe_key() !== '' ? 'auto' : 'link';
            elseif ( $id === 'cardcom_card' ) { $kind = self::cardcom_on() ? 'auto' : 'needs'; $note = 'cardcom_tokens'; }
            elseif ( strpos( $id, 'grow_' ) === 0 ) { $kind = 'link'; $note = 'grow_recurring'; }
            $out[] = [ 'id' => (string) $id, 'title' => wp_strip_all_tags( (string) $g->get_title() ), 'renew' => $kind, 'note' => $note ];
        }
        return $out;
    }

    /* ---------------- capture after the first (or any paid) order ---------------- */

    /** { auto, ref, card } when the order's method left something to charge later, else null. */
    public static function capture( WC_Order $order ): ?array {
        $m = (string) $order->get_payment_method();
        if ( $m === 'stripe' || strpos( $m, 'stripe' ) === 0 ) {
            $customer = (string) $order->get_meta( '_stripe_customer_id' );
            $pm       = (string) $order->get_meta( '_stripe_source_id' );
            if ( $customer !== '' && $pm !== '' && self::stripe_key() !== '' ) {
                $card = trim( (string) $order->get_meta( '_qwoo_sub_card' ) );
                return [ 'auto' => 'stripe', 'ref' => [ 'customer' => $customer, 'pm' => $pm ], 'card' => $card ];
            }
            return null;
        }
        if ( $m === 'cardcom_card' && self::cardcom_on() ) {
            $token = self::cardcom_token( $order );
            if ( $token ) return [ 'auto' => 'cardcom', 'ref' => $token, 'card' => $token['last4'] !== '' ? '•••• ' . $token['last4'] : '' ];
        }
        return null;
    }

    /** Charges a renewal order with the saved card. True when paid; a WP_Error (with a plain reason) when not. */
    public static function charge( array $s, WC_Order $order, int $attempt ) {
        $ref = json_decode( (string) $s['pay_ref'], true );
        if ( ! is_array( $ref ) ) return new WP_Error( 'no_ref', 'No saved card.' );
        if ( $s['auto'] === 'stripe' ) return self::stripe_charge( $ref, $order, $attempt );
        if ( $s['auto'] === 'cardcom' ) return self::cardcom_charge( $ref, $order, $attempt );
        return new WP_Error( 'no_adapter', 'This payment method can\'t charge by itself.' );
    }

    /* ---------------- Stripe ---------------- */

    private static function stripe_settings(): array {
        $s = get_option( 'woocommerce_stripe_settings', [] );
        return is_array( $s ) ? $s : [];
    }

    private static function stripe_key(): string {
        $s = self::stripe_settings();
        if ( ( $s['enabled'] ?? 'no' ) !== 'yes' ) return '';
        $test = ( $s['testmode'] ?? 'no' ) === 'yes';
        return (string) ( $test ? ( $s['test_secret_key'] ?? '' ) : ( $s['secret_key'] ?? '' ) );
    }

    private static function stripe_publishable(): string {
        $s    = self::stripe_settings();
        $test = ( $s['testmode'] ?? 'no' ) === 'yes';
        return (string) ( $test ? ( $s['test_publishable_key'] ?? '' ) : ( $s['publishable_key'] ?? '' ) );
    }

    public static function stripe_force_save( $force, $customer = null ) {
        if ( $force ) return $force;
        $cart = function_exists( 'WC' ) ? WC()->cart : null;
        return $cart && Qwoo_Subscriptions::cart_has_sub( $cart ) ? true : $force;
    }

    /** Amount in Stripe's smallest unit. */
    private static function stripe_amount( float $total, string $currency ): int {
        if ( class_exists( 'WC_Stripe_Helper' ) && method_exists( 'WC_Stripe_Helper', 'get_stripe_amount' ) ) return (int) WC_Stripe_Helper::get_stripe_amount( $total, strtolower( $currency ) );
        $zero = [ 'bif', 'clp', 'djf', 'gnf', 'jpy', 'kmf', 'krw', 'mga', 'pyg', 'rwf', 'ugx', 'vnd', 'vuv', 'xaf', 'xof', 'xpf' ];
        return in_array( strtolower( $currency ), $zero, true ) ? (int) round( $total ) : (int) round( $total * 100 );
    }

    private static function stripe_api( string $method, string $path, array $body = [], string $idem = '' ) {
        $key = self::stripe_key();
        if ( $key === '' ) return new WP_Error( 'stripe_off', 'Stripe isn\'t connected.' );
        $headers = [ 'Authorization' => 'Bearer ' . $key, 'Stripe-Version' => '2024-06-20' ];
        if ( $idem !== '' ) $headers['Idempotency-Key'] = $idem;
        $res = wp_remote_request( 'https://api.stripe.com/v1/' . ltrim( $path, '/' ), [ 'method' => $method, 'timeout' => 30, 'headers' => $headers, 'body' => $method === 'GET' ? null : $body ] );
        if ( is_wp_error( $res ) ) return new WP_Error( 'stripe_unreachable', 'Stripe can\'t be reached right now.' );
        $json = json_decode( (string) wp_remote_retrieve_body( $res ), true );
        $code = (int) wp_remote_retrieve_response_code( $res );
        if ( ! is_array( $json ) ) return new WP_Error( 'stripe_bad', 'Stripe didn\'t answer as expected.' );
        if ( $code >= 400 || isset( $json['error'] ) ) {
            $e = (array) ( $json['error'] ?? [] );
            // Our key was already used for a charge with other details (the card changed since): that charge decides.
            if ( ( $e['type'] ?? '' ) === 'idempotency_error' ) return new WP_Error( 'stripe_unreachable', (string) ( $e['message'] ?? '' ) );
            return new WP_Error( 'stripe_' . sanitize_key( (string) ( $e['code'] ?? $code ) ), (string) ( $e['message'] ?? 'Stripe refused the payment.' ), [ 'http' => $code, 'answer' => $json, 'decline' => (string) ( $e['decline_code'] ?? '' ), 'intent' => (array) ( $e['payment_intent'] ?? [] ) ] );
        }
        return $json;
    }

    /**
     * A charge without an answer: it may have gone through. The order remembers it, and the next try asks about
     * (or repeats, with the same key) that same charge, so the card is never charged twice.
     */
    private static function unsure( WC_Order $order, string $key, string $name, string $pi = '', string $customer = '' ): WP_Error {
        $was = self::was_unsure( $order );
        if ( $was && time() - (int) $was['at'] > 3 * DAY_IN_SECONDS ) {
            // It can't stay open for good: the owner is told, and the renewal goes on.
            self::clear( $order );
            $order->add_order_note( sprintf( '%1$s never told whether the saved card was charged for this order. Look for it in %1$s before taking another payment.', $name ) );
            return new WP_Error( 'unsure_over', $name . ' never told whether the card was charged. Look for it there.' );
        }
        $order->update_meta_data( self::UNSURE, [ 'key' => $key, 'pi' => $pi !== '' ? $pi : (string) ( $was['pi'] ?? '' ), 'at' => (int) ( $was['at'] ?? time() ), 'customer' => $customer !== '' ? $customer : (string) ( $was['customer'] ?? '' ), 'name' => $name ] );
        $order->save_meta_data();
        return new WP_Error( 'unsure', $name . ' didn\'t answer. The payment is looked up again within the hour, and the card isn\'t charged twice.' );
    }

    /** What the order remembers of a charge without an answer: { key, pi, at, customer, name }. */
    private static function was_unsure( WC_Order $order ): ?array {
        $u = $order->get_meta( self::UNSURE );
        return is_array( $u ) && ! empty( $u['key'] ) ? $u + [ 'pi' => '', 'at' => time(), 'customer' => '', 'name' => '' ] : null;
    }

    private static function clear( WC_Order $order ): void {
        $order->delete_meta_data( self::UNSURE );
        $order->save_meta_data();
    }

    /**
     * Only looks up a charge without an answer, and settles it: '' nothing to look up, 'paid' (the order is completed,
     * or the money is written on an order that was paid another way), 'none' (it never happened), 'unsure'.
     */
    public static function look( WC_Order $order ): string {
        $u = self::was_unsure( $order );
        if ( ! $u ) return '';
        // It may still be on its way.
        if ( time() - (int) $u['at'] < 120 ) return 'unsure';
        if ( $u['name'] === 'Stripe' ) {
            $pi = self::stripe_find( $u );
            if ( is_wp_error( $pi ) || $pi && ( $pi['status'] ?? '' ) === 'processing' ) return 'unsure';
            self::clear( $order );
            if ( ! $pi || ( $pi['status'] ?? '' ) !== 'succeeded' ) return 'none';
            if ( Qwoo_Pay_Watch::settled( $order ) ) {
                Qwoo_Pay_Watch::add_extra( $order, 'Stripe', (float) $order->get_total(), (string) $pi['id'] );
                $order->save();
            } else self::stripe_done_order( $order, $pi, (string) $u['customer'], (string) ( is_string( $pi['payment_method'] ?? null ) ? $pi['payment_method'] : '' ) );
            return 'paid';
        }
        $s  = Qwoo_Cardcom::settings();
        $tx = self::cardcom_find( $s, (string) $u['key'] );
        if ( is_wp_error( $tx ) ) return 'unsure';
        self::clear( $order );
        if ( ! $tx ) return 'none';
        if ( Qwoo_Pay_Watch::settled( $order ) ) {
            Qwoo_Pay_Watch::add_extra( $order, 'Cardcom', (float) $order->get_total(), (string) (int) $tx['TranzactionId'] );
            $order->save();
        } else self::cardcom_done_order( $order, $tx, $s, '' );
        return 'paid';
    }

    /**
     * The Stripe payment behind a charge without an answer: by its id, else among the customer's payments. Null when
     * there is none, a WP_Error when Stripe couldn't be asked.
     */
    private static function stripe_find( array $u ) {
        if ( $u['pi'] !== '' ) {
            $pi = self::stripe_api( 'GET', 'payment_intents/' . rawurlencode( (string) $u['pi'] ) );
            return is_wp_error( $pi ) && (int) ( $pi->get_error_data()['http'] ?? 0 ) === 404 ? null : $pi;
        }
        $list = self::stripe_api( 'GET', 'payment_intents?limit=100&customer=' . rawurlencode( (string) $u['customer'] ) );
        if ( is_wp_error( $list ) ) return $list;
        foreach ( (array) ( $list['data'] ?? [] ) as $pi ) if ( ( $pi['metadata']['try'] ?? '' ) === $u['key'] ) return $pi;
        return null;
    }

    private static function stripe_charge( array $ref, WC_Order $order, int $attempt ) {
        $key = 'qwoo-sub-' . $order->get_id() . '-' . $attempt . '-' . substr( md5( (string) $order->get_order_key() ), 0, 8 );
        $was = self::was_unsure( $order );
        $cus = (string) ( $ref['customer'] ?? '' );
        if ( $was ) $key = (string) $was['key'];
        $pi = $was ? self::stripe_find( $was ) : null;
        if ( $was && is_wp_error( $pi ) ) return self::unsure( $order, $key, 'Stripe' );
        // Not there: sent (again) with the same key, so a first one that is only late isn't charged a second time.
        if ( ! $pi ) $pi = self::stripe_api( 'POST', 'payment_intents', [
            'amount'         => self::stripe_amount( (float) $order->get_total(), $order->get_currency() ),
            'currency'       => strtolower( $order->get_currency() ),
            'customer'       => (string) ( $ref['customer'] ?? '' ),
            'payment_method' => (string) ( $ref['pm'] ?? '' ),
            'off_session'    => 'true',
            'confirm'        => 'true',
            'description'    => mb_substr( html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES ) . ' #' . $order->get_order_number(), 0, 200 ),
            'metadata'       => [ 'order_id' => (string) $order->get_id(), 'subscription' => (string) $order->get_meta( Qwoo_Subscriptions::ORDER_META ), 'try' => $key ],
        ], $key );
        if ( is_wp_error( $pi ) ) {
            $code = $pi->get_error_code();
            $http = (int) ( $pi->get_error_data()['http'] ?? 0 );
            if ( in_array( $code, [ 'stripe_unreachable', 'stripe_bad' ], true ) || $http >= 500 || $http === 409 || $http === 429 ) return self::unsure( $order, $key, 'Stripe', '', $cus );
            $order->delete_meta_data( self::UNSURE );
            $order->save_meta_data();
            $why  = $code === 'stripe_authentication_required' ? 'The bank asked the shopper to confirm this payment.' : $pi->get_error_message();
            return new WP_Error( $code, $why );
        }
        if ( ( $pi['status'] ?? '' ) === 'processing' ) return self::unsure( $order, $key, 'Stripe', (string) ( $pi['id'] ?? '' ), $cus );
        $order->delete_meta_data( self::UNSURE );
        $order->save_meta_data();
        if ( ( $pi['status'] ?? '' ) !== 'succeeded' ) {
            return new WP_Error( 'stripe_' . sanitize_key( (string) ( $pi['status'] ?? 'unknown' ) ), 'The payment didn\'t go through (' . (string) ( $pi['status'] ?? '?' ) . ').' );
        }
        self::stripe_done_order( $order, $pi, (string) ( $ref['customer'] ?? '' ), (string) ( $ref['pm'] ?? '' ) );
        return true;
    }

    private static function stripe_done_order( WC_Order $order, array $pi, string $customer, string $pm ): void {
        $order->set_payment_method( 'stripe' );
        $gw = function_exists( 'WC' ) ? ( WC()->payment_gateways()->payment_gateways()['stripe'] ?? null ) : null;
        if ( $gw ) $order->set_payment_method_title( wp_strip_all_tags( (string) $gw->get_title() ) );
        $order->update_meta_data( '_stripe_intent_id', (string) $pi['id'] );
        if ( $customer !== '' ) $order->update_meta_data( '_stripe_customer_id', $customer );
        if ( $pm !== '' ) $order->update_meta_data( '_stripe_source_id', $pm );
        $card = $pi['charges']['data'][0]['payment_method_details']['card']['last4'] ?? ( $pi['latest_charge']['payment_method_details']['card']['last4'] ?? '' );
        if ( $card !== '' ) $order->update_meta_data( '_qwoo_sub_card', '•••• ' . sanitize_text_field( (string) $card ) );
        $order->add_order_note( 'Paid with Stripe (subscription renewal): ' . (string) $pi['id'] );
        $order->save();
        $order->payment_complete( (string) ( is_string( $pi['latest_charge'] ?? null ) ? $pi['latest_charge'] : $pi['id'] ) );
    }

    /* ---------------- Cardcom ---------------- */

    private static function cardcom_on(): bool {
        return class_exists( 'Qwoo_Cardcom' ) && Qwoo_Cardcom::ready( 'card' ) && get_woocommerce_currency() === 'ILS' && Qwoo_Subscriptions::settings()['cardcom_tokens'];
    }

    /** LowProfile/Create for an order with a subscription line: ChargeAndCreateToken instead of ChargeOnly. */
    public static function cardcom_token_page( $args, $url ) {
        if ( strpos( (string) $url, 'secure.cardcom.solutions' ) === false || strpos( (string) $url, 'LowProfile/Create' ) === false ) return $args;
        if ( ! self::cardcom_on() || ! is_string( $args['body'] ?? null ) ) return $args;
        $body = json_decode( $args['body'], true );
        if ( ! is_array( $body ) || ( $body['Operation'] ?? '' ) !== 'ChargeOnly' ) return $args;
        $order = ctype_digit( (string) ( $body['ReturnValue'] ?? '' ) ) ? wc_get_order( (int) $body['ReturnValue'] ) : null;
        if ( ! $order || $order->get_payment_method() !== 'cardcom_card' || ! self::order_needs_card( $order ) ) return $args;
        $body['Operation'] = 'ChargeAndCreateToken';
        $args['body']      = wp_json_encode( $body );
        return $args;
    }

    /** A first order with a subscription line, or a renewal order: its card should be kept. */
    private static function order_needs_card( WC_Order $order ): bool {
        if ( $order->get_meta( Qwoo_Subscriptions::ORDER_META ) ) return true;
        foreach ( $order->get_items() as $item ) {
            $plan = $item->get_meta( Qwoo_Subscriptions::ITEM_META );
            if ( is_array( $plan ) && ! empty( $plan['on'] ) ) return true;
        }
        return false;
    }

    /** The token from Cardcom's result for the order's page: { token, exp (MMYY), last4, terminal }, or null. */
    private static function cardcom_token( WC_Order $order ): ?array {
        $lp = (string) $order->get_meta( '_qwoo_cardcom_lp_id' );
        $s  = Qwoo_Cardcom::settings();
        if ( $lp === '' || $s['api_name'] === '' ) return null;
        $data = Qwoo_Cardcom::api( 'LowProfile/GetLpResult', [ 'TerminalNumber' => (int) $s['terminal'], 'ApiName' => $s['api_name'], 'LowProfileId' => $lp ] );
        if ( is_wp_error( $data ) ) return null;
        $t = is_array( $data['TokenInfo'] ?? null ) ? $data['TokenInfo'] : null;
        if ( ! $t || empty( $t['Token'] ) ) return null;
        $month = (int) ( $t['CardMonth'] ?? 0 );
        $year  = (int) ( $t['CardYear'] ?? 0 );
        if ( ( ! $month || ! $year ) && preg_match( '/^(\d{4})(\d{2})/', (string) ( $t['TokenExDate'] ?? '' ), $m ) ) {
            $year  = (int) $m[1];
            $month = (int) $m[2];
        }
        if ( ! $month || ! $year ) return null;
        return [
            'token'    => sanitize_text_field( (string) $t['Token'] ),
            'exp'      => sprintf( '%02d%02d', $month, $year % 100 ),
            'last4'    => sanitize_text_field( (string) $order->get_meta( '_qwoo_cardcom_last4' ) ),
            'terminal' => (string) $s['terminal'],
        ];
    }

    /** The charge Cardcom made under our id: its details, null when there is none, a WP_Error when it couldn't be asked. */
    private static function cardcom_find( array $s, string $key ) {
        $tx = Qwoo_Cardcom::api( 'Transactions/GetTransactionByExternalUniqTran', [ 'TerminalNumber' => (int) $s['terminal'], 'ApiName' => $s['api_name'], 'ExternalUniqTranId' => $key ] );
        if ( is_wp_error( $tx ) ) {
            $code = (int) ( $tx->get_error_data()['cardcom_code'] ?? 0 );
            return $code > 0 && ! in_array( $code, Openly_Pay_Cardcom::OUR_FAULT, true ) ? null : $tx;
        }
        return (int) ( $tx['TranzactionId'] ?? 0 ) > 0 && empty( $tx['IsRefund'] ) ? $tx : null;
    }

    private static function cardcom_charge( array $ref, WC_Order $order, int $attempt ) {
        $s   = Qwoo_Cardcom::settings();
        $was = self::was_unsure( $order );
        $key = $was ? (string) $was['key'] : 'qwoo-sub-' . $order->get_id() . '-' . $attempt;
        $off = $s['terminal'] === '' || $s['api_name'] === '';
        if ( $was && ( $off || (string) ( $ref['terminal'] ?? '' ) !== (string) $s['terminal'] ) ) return self::unsure( $order, $key, 'Cardcom' );
        if ( $off ) return new WP_Error( 'cardcom_off', 'Cardcom isn\'t connected.' );
        if ( (string) ( $ref['terminal'] ?? '' ) !== (string) $s['terminal'] ) return new WP_Error( 'cardcom_terminal', 'The card was saved on another Cardcom terminal.' );
        $tx  = null;
        if ( $was ) {
            $tx = self::cardcom_find( $s, $key );
            if ( is_wp_error( $tx ) ) return self::unsure( $order, $key, 'Cardcom' );
        }
        if ( ! $tx ) {
            $tx = Qwoo_Cardcom::api( 'Transactions/Transaction', [
                'TerminalNumber'     => (int) $s['terminal'],
                'ApiName'            => $s['api_name'],
                'Amount'             => round( (float) $order->get_total(), 2 ),
                'Token'              => (string) $ref['token'],
                'CardExpirationMMYY' => (string) $ref['exp'],
                // Cardcom refuses the same id twice (error 608).
                'ExternalUniqTranId' => $key,
                'NumOfPayments'      => 1,
                'ISOCoinId'          => 1,
            ] );
            if ( is_wp_error( $tx ) ) {
                $code = $tx->get_error_code();
                if ( in_array( $code, [ 'qwoo_cardcom_unreachable', 'qwoo_cardcom_bad_answer' ], true ) ) return self::unsure( $order, $key, 'Cardcom' );
                $first = $code === 'qwoo_cardcom_608' ? self::cardcom_find( $s, $key ) : null;
                if ( is_wp_error( $first ) ) return self::unsure( $order, $key, 'Cardcom' );
                if ( ! $first ) {
                    $order->delete_meta_data( self::UNSURE );
                    $order->save_meta_data();
                    return new WP_Error( 'cardcom_declined', $tx->get_error_message() );
                }
                $tx = $first;
            }
        }
        if ( (int) ( $tx['TranzactionId'] ?? 0 ) < 1 ) return self::unsure( $order, $key, 'Cardcom' );
        self::cardcom_done_order( $order, $tx, $s, (string) ( $ref['last4'] ?? '' ) );
        return true;
    }

    private static function cardcom_done_order( WC_Order $order, array $tx, array $s, string $last4 ): void {
        $id = (string) (int) $tx['TranzactionId'];
        $order->delete_meta_data( self::UNSURE );
        $order->set_payment_method( 'cardcom_card' );
        $order->set_payment_method_title( Qwoo_Cardcom::method( 'card' )['title'] ?? 'Credit card' );
        $order->update_meta_data( '_qwoo_cardcom_tx_id', $id );
        $order->update_meta_data( '_qwoo_cardcom_approval', sanitize_text_field( (string) ( $tx['ApprovalNumber'] ?? '' ) ) );
        $order->update_meta_data( '_qwoo_cardcom_last4', sanitize_text_field( (string) ( $tx['Last4CardDigitsString'] ?? $last4 ) ) );
        $order->update_meta_data( '_qwoo_cardcom_terminal', (string) $s['terminal'] );
        // TODO: an invoice for token charges (Cardcom's Document part of Transactions/Transaction) when the owner uses Cardcom invoices.
        $order->add_order_note( 'Paid with Cardcom (saved card, subscription renewal): transaction ' . $id . '.' );
        $order->save();
        $order->payment_complete( $id );
    }

    /* ---------------- the pay page ---------------- */

    /** The order a pay link names, when its key matches and it still waits for payment. */
    private static function linked_order( WP_REST_Request $r ) {
        $order = wc_get_order( absint( $r->get_param( 'order' ) ) );
        $key   = (string) $r->get_param( 'key' );
        if ( ! $order || $key === '' || ! hash_equals( (string) $order->get_order_key(), $key ) ) {
            return new WP_Error( 'missing', Qwoo_I18n::t( 'Not found.' ), [ 'status' => 404 ] );
        }
        return $order;
    }

    /** Methods a pay link can use: Stripe, and the pages of Cardcom, Grow, PayPlus and PayPal (bank transfer and cash can't be paid online). */
    private static function online_methods(): array {
        $gws = function_exists( 'WC' ) && WC()->payment_gateways() ? WC()->payment_gateways()->get_available_payment_gateways() : [];
        $out = [];
        foreach ( $gws as $id => $g ) {
            if ( $id === 'stripe' && self::stripe_key() !== '' && self::stripe_publishable() !== '' ) $out[] = [ 'id' => 'stripe', 'title' => wp_strip_all_tags( (string) $g->get_title() ), 'kind' => 'stripe' ];
            elseif ( strpos( (string) $id, 'cardcom_' ) === 0 || strpos( (string) $id, 'grow_' ) === 0 || in_array( $id, [ 'payplus', 'openly_paypal' ], true ) ) $out[] = [ 'id' => (string) $id, 'title' => wp_strip_all_tags( (string) $g->get_title() ), 'kind' => 'page' ];
        }
        return $out;
    }

    public static function rest_order( WP_REST_Request $r ) {
        $order = self::linked_order( $r );
        if ( is_wp_error( $order ) ) return $order;
        $sub   = Qwoo_Subscriptions::get( (int) $order->get_meta( Qwoo_Subscriptions::ORDER_META ) );
        $items = [];
        foreach ( $order->get_items() as $item ) $items[] = [ 'name' => $item->get_name(), 'qty' => (int) $item->get_quantity(), 'total' => Qwoo_Subscriptions::money( (float) $item->get_total() + (float) $item->get_total_tax() ) ];
        $out = [
            'id'       => $order->get_id(),
            'number'   => $order->get_order_number(),
            'paid'     => $order->is_paid(),
            'payable'  => ! $order->is_paid() && $order->has_status( [ 'pending', 'failed', 'on-hold' ] ),
            'total'    => Qwoo_Subscriptions::money( $order->get_total() ),
            'items'    => $items,
            'email'    => (string) $order->get_billing_email(),
            'methods'  => self::online_methods(),
            'stripe'   => self::stripe_publishable() !== '' ? [ 'publishable' => self::stripe_publishable() ] : null,
            'subscription' => $sub ? [ 'name' => (string) $sub['name'], 'period_text' => Qwoo_Subscriptions::period_text( (int) $sub['every'], (string) $sub['unit'] ), 'amount_text' => Qwoo_Subscriptions::money( $sub['amount'] ) ] : null,
        ];
        $res = rest_ensure_response( $out );
        $res->header( 'Cache-Control', 'no-store, private' );
        $res->header( 'X-Robots-Tag', 'noindex' );
        return $res;
    }

    /** Opens the chosen method: { redirect } (Cardcom / Grow page) or { stripe: { client_secret, publishable } }. */
    public static function rest_pay( WP_REST_Request $r ) {
        $order = self::linked_order( $r );
        if ( is_wp_error( $order ) ) return $order;
        if ( $order->is_paid() || ! $order->has_status( [ 'pending', 'failed', 'on-hold' ] ) ) return new WP_Error( 'paid', Qwoo_I18n::t( 'This order has nothing to pay.' ), [ 'status' => 409 ] );
        // The saved card may have been charged a moment ago (no answer came): not a second payment before that is known.
        $look = self::look( $order );
        if ( $look === 'paid' ) return new WP_Error( 'paid', Qwoo_I18n::t( 'This order has nothing to pay.' ), [ 'status' => 409 ] );
        if ( $look === 'unsure' ) return new WP_Error( 'checking', Qwoo_I18n::t( 'We\'re checking whether your saved card was already charged. Try again in an hour.' ), [ 'status' => 409 ] );
        // Three tries a minute per order: a pay page is no place to hammer a provider.
        $k = 'qwoo_pay_rl_' . $order->get_id();
        $n = (int) get_transient( $k );
        if ( $n >= 3 ) return new WP_Error( 'busy', Qwoo_I18n::t( 'Too many attempts. Try again in a minute.' ), [ 'status' => 429 ] );
        set_transient( $k, $n + 1, MINUTE_IN_SECONDS );
        $method = (string) $r->get_param( 'method' );
        if ( ! in_array( $method, array_column( self::online_methods(), 'id' ), true ) ) return new WP_Error( 'method', Qwoo_I18n::t( 'This payment method isn\'t available right now. Choose another one.' ), [ 'status' => 400 ] );
        if ( $method === 'stripe' ) {
            $customer = '';
            $sub = Qwoo_Subscriptions::get( (int) $order->get_meta( Qwoo_Subscriptions::ORDER_META ) );
            $ref = $sub && $sub['auto'] === 'stripe' ? json_decode( (string) $sub['pay_ref'], true ) : null;
            if ( is_array( $ref ) ) $customer = (string) ( $ref['customer'] ?? '' );
            if ( $customer === '' ) {
                $c = self::stripe_api( 'POST', 'customers', [ 'email' => (string) $order->get_billing_email(), 'name' => trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ) ], 'qwoo-cust-' . $order->get_id() );
                if ( is_wp_error( $c ) ) return new WP_Error( 'stripe', Qwoo_I18n::t( 'The payment page couldn\'t be opened. Check your details and try again, or choose another payment method.' ), [ 'status' => 502 ] );
                $customer = (string) $c['id'];
            }
            $pi = self::stripe_api( 'POST', 'payment_intents', [
                'amount'             => self::stripe_amount( (float) $order->get_total(), $order->get_currency() ),
                'currency'           => strtolower( $order->get_currency() ),
                'customer'           => $customer,
                'setup_future_usage' => 'off_session',
                'automatic_payment_methods' => [ 'enabled' => 'true', 'allow_redirects' => 'never' ],
                'metadata'           => [ 'order_id' => (string) $order->get_id() ],
            ], 'qwoo-pay-' . $order->get_id() . '-' . substr( md5( $order->get_order_key() . gmdate( 'YmdH' ) ), 0, 10 ) );
            if ( is_wp_error( $pi ) ) return new WP_Error( 'stripe', Qwoo_I18n::t( 'The payment page couldn\'t be opened. Check your details and try again, or choose another payment method.' ), [ 'status' => 502 ] );
            $order->update_meta_data( '_qwoo_pay_intent', (string) $pi['id'] );
            $order->save();
            return rest_ensure_response( [ 'stripe' => [ 'client_secret' => (string) $pi['client_secret'], 'publishable' => self::stripe_publishable() ] ] );
        }
        $order->set_payment_method( $method );
        $gw = WC()->payment_gateways()->payment_gateways()[ $method ] ?? null;
        if ( $gw ) $order->set_payment_method_title( wp_strip_all_tags( (string) $gw->get_title() ) );
        $order->save();
        if ( $method === 'payplus' ) $url = Qwoo_PayPlus::start_payment( $order );
        elseif ( $method === 'openly_paypal' ) $url = Qwoo_PayPal::start_payment( $order );
        else $url = strpos( $method, 'cardcom_' ) === 0 ? Qwoo_Cardcom::start_payment( $order, substr( $method, 8 ) ) : Qwoo_Grow::start_payment( $order, substr( $method, 5 ) );
        if ( is_wp_error( $url ) ) return new WP_Error( $url->get_error_code(), $url->get_error_message(), [ 'status' => 400 ] );
        return rest_ensure_response( [ 'redirect' => (string) $url ] );
    }

    /** After Stripe.js confirmed the payment on the pay page: check it with Stripe, then complete the order. */
    public static function rest_stripe_done( WP_REST_Request $r ) {
        $order = self::linked_order( $r );
        if ( is_wp_error( $order ) ) return $order;
        if ( $order->is_paid() ) return rest_ensure_response( [ 'paid' => true ] );
        $id = (string) $order->get_meta( '_qwoo_pay_intent' );
        if ( $id === '' ) return new WP_Error( 'none', Qwoo_I18n::t( 'Not found.' ), [ 'status' => 404 ] );
        $pi = self::stripe_api( 'GET', 'payment_intents/' . rawurlencode( $id ) . '?expand[]=latest_charge' );
        if ( is_wp_error( $pi ) ) return new WP_Error( 'stripe', $pi->get_error_message(), [ 'status' => 502 ] );
        $minor = self::stripe_amount( (float) $order->get_total(), $order->get_currency() );
        if ( ( $pi['status'] ?? '' ) !== 'succeeded' || (int) ( $pi['amount_received'] ?? 0 ) < $minor || (string) ( $pi['metadata']['order_id'] ?? '' ) !== (string) $order->get_id() ) {
            return rest_ensure_response( [ 'paid' => false, 'status' => (string) ( $pi['status'] ?? '' ) ] );
        }
        self::stripe_done_order( $order, $pi, (string) ( $pi['customer'] ?? '' ), (string) ( is_array( $pi['payment_method'] ?? null ) ? $pi['payment_method']['id'] : ( $pi['payment_method'] ?? '' ) ) );
        return rest_ensure_response( [ 'paid' => true ] );
    }
}
