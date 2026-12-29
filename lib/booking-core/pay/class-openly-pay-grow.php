<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Grow (Meshulam) Light API (https://developers.grow.business/reference/introduction), order-agnostic
 * (Openly_Pay has the shape every provider answers).
 *
 * $creds: { test, user_id, methods: { card: { page_code }, bit: { page_code }, … } }.
 * $ref (from start): { process_id, process_token, page_code, test }.
 * The notice Grow sends isn't signed: check() asks getPaymentProcessInfo with the process token only we and
 * Grow know, and wants statusCode 2 (paid) with the full sum. approveTransaction follows every payment.
 */
class Openly_Pay_Grow {

    /** key => Grow transactionTypeId. */
    const TYPES = [ 'card' => 1, 'bit' => 6, 'applepay' => 13, 'googlepay' => 14 ];

    /** Grow refuses Bit payments above this (error 271). */
    const BIT_MAX = 3600;

    const LIVE_URL    = 'https://secure.meshulam.co.il/api/light/server/1.0/';
    const SANDBOX_URL = 'https://sandbox.meshulam.co.il/api/light/server/1.0/';

    /** Grow's payment pages. */
    const HOSTS = '/(^|\.)(meshulam\.co\.il|grow\.link|grow\.business)$/';

    /** Grow's published sandbox identifiers (its docs' demo business): test mode only. */
    const SANDBOX_IDS = [ 'user_id' => '4ec1d595ae764243', 'card' => '0b7a16e03b25', 'bit' => 'e20c9458e9f3' ];

    /**
     * POSTs to a Light API method (as form data, which Grow requires) and answers with its `data`, or a
     * WP_Error with Grow's message.
     */
    public static function api( $method, array $fields, $test ) {
        $boundary = 'qwoo' . wp_generate_password( 24, false );
        $body     = '';
        foreach ( $fields as $name => $value ) {
            if ( $value === null || is_array( $value ) ) {
                continue;
            }
            $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"" . str_replace( [ '"', "\r", "\n" ], '', (string) $name ) . "\"\r\n\r\n" . $value . "\r\n";
        }
        $body .= "--{$boundary}--\r\n";

        $response = wp_safe_remote_post( ( $test ? self::SANDBOX_URL : self::LIVE_URL ) . $method, [
            'timeout' => 25,
            'headers' => [ 'Content-Type' => 'multipart/form-data; boundary=' . $boundary, 'Accept' => 'application/json' ],
            'body'    => $body,
        ] );
        if ( is_wp_error( $response ) ) {
            error_log( 'qwoo: Grow ' . $method . ' failed: ' . $response->get_error_message() );
            return new WP_Error( 'qwoo_grow_unreachable', 'Grow can\'t be reached right now. Try again in a minute.', [ 'status' => 502 ] );
        }
        $json = json_decode( (string) wp_remote_retrieve_body( $response ), true );
        if ( ! is_array( $json ) ) {
            error_log( 'qwoo: Grow ' . $method . ' answered HTTP ' . wp_remote_retrieve_response_code( $response ) . ' without JSON.' );
            return new WP_Error( 'qwoo_grow_bad_answer', 'Grow didn\'t answer as expected. Try again in a minute.', [ 'status' => 502 ] );
        }
        if ( (string) ( $json['status'] ?? '' ) !== '1' ) {
            $err  = is_array( $json['err'] ?? null ) ? $json['err'] : [];
            $code = (int) ( $err['id'] ?? 0 );
            $text = trim( wp_strip_all_tags( (string) ( $err['message'] ?? '' ) ) );
            error_log( sprintf( 'qwoo: Grow %s error %d: %s', $method, $code, $text ) );
            return new WP_Error( 'qwoo_grow_' . $code, $text !== '' ? $text : 'Grow refused the request.', [ 'status' => 400, 'grow_code' => $code ] );
        }
        return is_array( $json['data'] ?? null ) ? $json['data'] : [];
    }

    /** Grow asks for no special characters: letters (any language), digits, spaces and . , - ( ) / # only. */
    public static function clean( $text, $max ) {
        $text = html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES );
        $text = preg_replace( '/[^\p{L}\p{N}\s.,\-()\/#]/u', ' ', $text );
        $text = trim( preg_replace( '/\s+/u', ' ', $text ) );
        return mb_substr( $text, 0, $max );
    }

    /** Opens Grow's payment page (see Openly_Pay::start). */
    public static function start( array $creds, array $p ) {
        $method = (string) ( $p['method'] ?? '' );
        $code   = (string) ( $creds['methods'][ $method ]['page_code'] ?? '' );
        $test   = ! empty( $creds['test'] );
        $amount = round( (float) ( $p['amount'] ?? 0 ), 2 );
        if ( ! isset( self::TYPES[ $method ] ) || $code === '' || (string) ( $creds['user_id'] ?? '' ) === '' ) {
            return new WP_Error( 'openly_pay_off', 'This payment method isn\'t set up.' );
        }
        $name = self::clean( (string) ( $p['name'] ?? '' ), 60 );
        if ( count( preg_split( '/\s+/u', $name, -1, PREG_SPLIT_NO_EMPTY ) ) < 2 ) {
            return new WP_Error( 'openly_pay_name', 'Enter a first and last name.' );
        }
        $phone = Openly_Pay::israeli_mobile( $p['phone'] ?? '' );
        if ( $phone === '' ) {
            return new WP_Error( 'openly_pay_phone', 'Enter an Israeli mobile number (05…).' );
        }
        if ( $amount <= 0 ) {
            return new WP_Error( 'openly_pay_sum', 'Nothing to pay.' );
        }
        if ( $method === 'bit' && $amount > self::BIT_MAX ) {
            return new WP_Error( 'openly_pay_bit_max', 'Bit payments are up to ' . self::BIT_MAX . '.' );
        }

        $fields = [
            'pageCode'            => $code,
            'userId'              => (string) $creds['user_id'],
            'chargeType'          => '1',
            'sum'                 => Openly_Pay::amount( $amount ),
            'description'         => self::clean( (string) ( $p['description'] ?? '' ), 100 ),
            // Grow adds "&response=success" and the cFields to this address.
            'successUrl'          => (string) $p['success_url'],
            'cancelUrl'           => (string) $p['cancel_url'],
            'notifyUrl'           => (string) $p['notify_url'],
            'pageField[fullName]' => $name,
            'pageField[phone]'    => $phone,
            'cField1'             => (string) ( $p['ref'] ?? '' ),
        ];
        if ( is_email( (string) ( $p['email'] ?? '' ) ) ) {
            $fields['pageField[email]'] = (string) $p['email'];
        }
        // Installments: cards only; the payer picks 1…max on Grow's page.
        $max = Openly_Pay::installments( $p + [ 'amount' => $amount ] );
        if ( $max > 1 ) {
            $fields['maxPaymentNum'] = (string) $max;
        }
        // Grow's invoice: the lines, when they add up to the amount exactly (Grow refuses otherwise).
        if ( ! empty( $p['invoice'] ) ) {
            $lines = self::lines( $p['lines'] ?? null, $amount, (string) ( $p['labels']['item'] ?? 'Item' ) );
            if ( $lines ) {
                foreach ( $lines as $i => $line ) {
                    foreach ( $line as $field => $value ) {
                        $fields[ "productData[{$i}][{$field}]" ] = $value;
                    }
                }
                $company                          = self::clean( (string) ( $p['company'] ?? '' ), 60 );
                $fields['pageField[invoiceName]'] = $company !== '' ? $company : $name;
            }
        }

        $data = self::api( 'createPaymentProcess', $fields, $test );
        if ( is_wp_error( $data ) ) {
            return new WP_Error( 'openly_pay_start', $data->get_error_message(), [ 'api' => $data ] );
        }
        $url = Openly_Pay::page_url( (string) ( $data['url'] ?? '' ), self::HOSTS );
        if ( $url === '' || empty( $data['processId'] ) || empty( $data['processToken'] ) ) {
            error_log( 'qwoo: Grow createPaymentProcess answered without a usable page address.' );
            return new WP_Error( 'openly_pay_start', 'Grow answered without a usable page address.' );
        }
        return [ 'url' => $url, 'ref' => [ 'process_id' => (string) $data['processId'], 'process_token' => (string) $data['processToken'], 'page_code' => $code, 'test' => $test ] ];
    }

    /**
     * Lines for Grow's invoice: [ { catalogNumber, quantity, price, itemDescription } ], prices with tax.
     * [] when they can't add up to the amount exactly (null lines, rounding): Grow then invoices the sum as one.
     */
    public static function lines( $given, float $amount, string $item_label ): array {
        if ( ! is_array( $given ) || ! $given ) {
            return [];
        }
        $lines = [];
        $sum   = 0.0;
        foreach ( $given as $g ) {
            $total = round( (float) ( $g['total'] ?? 0 ), 2 );
            $qty   = max( 1, (int) ( $g['qty'] ?? 1 ) );
            $name  = (string) ( $g['name'] ?? '' );
            $unit  = round( $total / $qty, 2 );
            if ( abs( $unit * $qty - $total ) > 0.001 ) {
                // Doesn't split evenly: one line for all of them.
                $name = $name . ' x' . $qty;
                $qty  = 1;
                $unit = $total;
            }
            $lines[] = [ 'catalogNumber' => self::clean( (string) ( $g['sku'] ?? '' ), 40 ), 'quantity' => (string) $qty, 'price' => Openly_Pay::amount( $unit ), 'itemDescription' => self::clean( $name, 100 ) ];
            $sum    += $unit * $qty;
        }
        if ( abs( $sum - $amount ) > 0.005 ) {
            return [];
        }
        // Grow's item names can't be empty.
        foreach ( $lines as $i => $line ) {
            if ( $line['itemDescription'] === '' ) {
                $lines[ $i ]['itemDescription'] = $item_label;
            }
        }
        return $lines;
    }

    /** Asks Grow whether the payment process was paid, in full (see Openly_Pay::check). */
    public static function check( array $creds, array $ref, float $amount, string $expect_ref = '' ) {
        $data = self::api( 'getPaymentProcessInfo', [ 'pageCode' => (string) $ref['page_code'], 'processId' => (string) $ref['process_id'], 'processToken' => (string) $ref['process_token'] ], ! empty( $ref['test'] ) );
        if ( is_wp_error( $data ) ) {
            return new WP_Error( 'qwoo_grow_retry', $data->get_error_message() );
        }
        $paid = null;
        foreach ( (array) ( $data['transactions'] ?? [] ) as $tx ) {
            // statusCode 2 = paid ("שולם").
            if ( is_array( $tx ) && (string) ( $tx['statusCode'] ?? '' ) === '2' ) {
                $paid = $tx;
                break;
            }
        }
        if ( ! $paid ) {
            return [ 'status' => 'open', 'sum' => 0.0, 'tx' => [], 'raw' => [] ];
        }
        $sum = (float) ( $paid['sum'] ?? 0 );
        $tx  = [
            'id'       => sanitize_text_field( (string) ( $paid['transactionId'] ?? '' ) ),
            'token'    => sanitize_text_field( (string) ( $paid['transactionToken'] ?? '' ) ),
            'approval' => sanitize_text_field( (string) ( $paid['asmachta'] ?? '' ) ),
            'last4'    => sanitize_text_field( (string) ( $paid['cardSuffix'] ?? '' ) ),
            'brand'    => sanitize_text_field( (string) ( $paid['cardBrand'] ?? '' ) ),
            'payments' => sanitize_text_field( (string) ( $paid['allPaymentsNum'] ?? '' ) ),
        ];
        return [ 'status' => abs( $sum - $amount ) > 0.01 ? 'mismatch' : 'paid', 'sum' => $sum, 'tx' => $tx, 'raw' => $paid ];
    }

    /** approveTransaction, which Grow requires after every payment. True, or a WP_Error (retried on the next check). */
    public static function approve( array $creds, array $ref, array $raw ) {
        $fields = [ 'pageCode' => (string) $ref['page_code'], 'processId' => (string) $ref['process_id'], 'processToken' => (string) $ref['process_token'] ];
        foreach ( [ 'transactionId', 'transactionToken', 'transactionTypeId', 'paymentType', 'sum', 'firstPaymentSum', 'periodicalPaymentSum', 'paymentsNum', 'allPaymentsNum', 'paymentDate', 'asmachta', 'description', 'fullName', 'payerPhone', 'payerEmail', 'cardSuffix', 'cardType', 'cardTypeCode', 'cardBrand', 'cardBrandCode', 'cardExp' ] as $field ) {
            $fields[ $field ] = is_scalar( $raw[ $field ] ?? null ) ? (string) $raw[ $field ] : '';
        }
        $out = self::api( 'approveTransaction', $fields, ! empty( $ref['test'] ) );
        return is_wp_error( $out ) ? $out : true;
    }

    /** refundTransaction ($total unused: Grow takes the sum). */
    public static function refund( array $creds, array $ref, array $tx, float $amount, float $total = 0 ) {
        if ( (string) ( $tx['id'] ?? '' ) === '' || (string) ( $tx['token'] ?? '' ) === '' ) {
            return new WP_Error( 'qwoo_grow_refund', 'There is no Grow payment to refund.' );
        }
        $data = self::api( 'refundTransaction', [
            'userId'           => (string) ( $creds['user_id'] ?? '' ),
            'pageCode'         => (string) ( $ref['page_code'] ?? '' ),
            'transactionId'    => (string) $tx['id'],
            'transactionToken' => (string) $tx['token'],
            'refundSum'        => Openly_Pay::amount( $amount ),
        ], ! empty( $ref['test'] ) );
        if ( is_wp_error( $data ) ) {
            // No answer (or one that can't be read): the refund may have gone through.
            return new WP_Error( 'qwoo_grow_refund', 'Grow: ' . $data->get_error_message(), [ 'unsure' => in_array( $data->get_error_code(), [ 'qwoo_grow_unreachable', 'qwoo_grow_bad_answer' ], true ) ] );
        }
        return [ 'tx' => sanitize_text_field( (string) ( $data['transactionId'] ?? '' ) ) ];
    }
}
