<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Cardcom API v11 "Low Profile" payment page (https://secure.cardcom.solutions/Api/v11/Docs), order-agnostic
 * (Openly_Pay has the shape every provider answers).
 *
 * $creds: { test, terminal, api_name, api_password (refunds only) }.
 * $ref (from start): { lp_id, terminal, test }.
 * The webhook isn't trusted: check() asks LowProfile/GetLpResult with the page id we saved and wants our ref back,
 * a successful, non-refund transaction and the full sum. Bit = the page's Bit address (UrlToBit, shekels only);
 * Apple Pay / Google Pay are buttons on the card page when they're on for the terminal.
 */
class Openly_Pay_Cardcom {

    const API = 'https://secure.cardcom.solutions/api/v11/';

    /** Cardcom's numbers for currencies (its docs: 1 = ILS, 2 = USD). */
    const COINS = [ 'ILS' => 1, 'USD' => 2 ];

    /** Answers about our details, not about the payment: 603 = wrong terminal / API name. */
    const OUR_FAULT = [ 603 ];

    /** Cardcom's pages and their Bit page. */
    const HOSTS = '/(^|\.)(cardcom\.solutions|cardcom\.co\.il)$/';

    /**
     * POSTs JSON to an API v11 method and answers with Cardcom's answer, or a WP_Error with Cardcom's message
     * (ResponseCode other than 0).
     */
    public static function api( $method, array $body ) {
        $response = wp_safe_remote_post( self::API . $method, [
            'timeout' => 25,
            'headers' => [ 'Content-Type' => 'application/json', 'Accept' => 'application/json' ],
            'body'    => wp_json_encode( $body ),
        ] );
        if ( is_wp_error( $response ) ) {
            error_log( 'qwoo: Cardcom ' . $method . ' failed: ' . $response->get_error_message() );
            return new WP_Error( 'qwoo_cardcom_unreachable', 'Cardcom can\'t be reached right now. Try again in a minute.', [ 'status' => 502 ] );
        }
        $json = json_decode( (string) wp_remote_retrieve_body( $response ), true );
        if ( ! is_array( $json ) ) {
            error_log( 'qwoo: Cardcom ' . $method . ' answered HTTP ' . wp_remote_retrieve_response_code( $response ) . ' without JSON.' );
            return new WP_Error( 'qwoo_cardcom_bad_answer', 'Cardcom didn\'t answer as expected. Try again in a minute.', [ 'status' => 502 ] );
        }
        $code = (int) ( $json['ResponseCode'] ?? -1 );
        if ( $code !== 0 ) {
            $text = trim( wp_strip_all_tags( (string) ( $json['Description'] ?? '' ) ) );
            error_log( sprintf( 'qwoo: Cardcom %s error %d: %s', $method, $code, $text ) );
            return new WP_Error( 'qwoo_cardcom_' . $code, $text !== '' ? $text : 'Cardcom refused the request.', [ 'status' => 400, 'cardcom_code' => $code, 'answer' => $json ] );
        }
        return $json;
    }

    /** Plain text for Cardcom's fields: no tags, no control characters, no quotes or angle brackets. */
    public static function clean( $text, $max ) {
        $text = html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES );
        $text = preg_replace( '/[\x00-\x1f<>"\'\\\\]/u', ' ', $text );
        $text = trim( preg_replace( '/\s+/u', ' ', $text ) );
        return mb_substr( $text, 0, $max );
    }

    /**
     * Opens (and leaves unused) a 1-shekel page with these details: null when Cardcom accepts them, else the
     * WP_Error (code qwoo_cardcom_603 = wrong terminal / API name).
     */
    public static function check_details( string $terminal, string $api_name, string $site, string $notify ) {
        $data = self::api( 'LowProfile/Create', [
            'TerminalNumber'     => (int) $terminal,
            'ApiName'            => $api_name,
            'Amount'             => 1,
            'ReturnValue'        => 'qwoo-check',
            'ProductName'        => 'Check',
            'SuccessRedirectUrl' => $site,
            'FailedRedirectUrl'  => $site,
            'WebHookUrl'         => $notify,
        ] );
        return is_wp_error( $data ) ? $data : null;
    }

    /** Opens Cardcom's payment page (see Openly_Pay::start). Bit: the page's Bit address. */
    public static function start( array $creds, array $p ) {
        $method = (string) ( $p['method'] ?? '' );
        $amount = round( (float) ( $p['amount'] ?? 0 ), 2 );
        if ( ! isset( Openly_Pay::METHODS[ $method ] ) || (string) ( $creds['terminal'] ?? '' ) === '' || (string) ( $creds['api_name'] ?? '' ) === '' ) {
            return new WP_Error( 'openly_pay_off', 'This payment method isn\'t set up.' );
        }
        if ( $amount <= 0 ) {
            return new WP_Error( 'openly_pay_sum', 'Nothing to pay.' );
        }
        $coin = self::COINS[ strtoupper( (string) ( $p['currency'] ?? 'ILS' ) ) ] ?? 0;
        if ( ! $coin ) {
            return new WP_Error( 'openly_pay_off', 'Cardcom takes shekels and dollars here.' );
        }
        $name  = self::clean( (string) ( $p['name'] ?? '' ), 50 );
        $email = is_email( (string) ( $p['email'] ?? '' ) ) ? (string) $p['email'] : '';
        $body  = [
            'TerminalNumber'     => (int) $creds['terminal'],
            'ApiName'            => (string) $creds['api_name'],
            'Operation'          => 'ChargeOnly',
            'ReturnValue'        => (string) ( $p['ref'] ?? '' ),
            'Amount'             => $amount,
            // The name (ISOCoinName) isn't read at this level: without the number Cardcom charges shekels.
            'ISOCoinId'          => $coin,
            'Language'           => ( $p['lang'] ?? '' ) === 'he' ? 'he' : 'en',
            'ProductName'        => self::clean( (string) ( $p['description'] ?? '' ), 100 ),
            'SuccessRedirectUrl' => (string) $p['success_url'],
            'FailedRedirectUrl'  => (string) $p['cancel_url'],
            'CancelRedirectUrl'  => (string) $p['cancel_url'],
            'WebHookUrl'         => (string) $p['notify_url'],
            'UIDefinition'       => array_filter( [
                'CardOwnerNameValue'  => $name,
                'CardOwnerEmailValue' => $email,
                'CardOwnerPhoneValue' => self::clean( (string) ( $p['phone'] ?? '' ), 20 ),
            ] ),
        ];
        // Installments: cards only; the payer picks 1…max on Cardcom's page.
        $max = Openly_Pay::installments( $p + [ 'amount' => $amount ] );
        if ( $max > 1 ) {
            $body['AdvancedDefinition'] = [ 'MaxNumOfPayments' => $max ];
        }
        // Cardcom's invoice / receipt, made by Cardcom once the payment goes through.
        if ( ! empty( $p['invoice'] ) ) {
            $company          = self::clean( (string) ( $p['company'] ?? '' ), 50 );
            $body['Document'] = array_filter( [
                'Name'          => $company !== '' ? $company : ( $name !== '' ? $name : (string) ( $p['labels']['customer'] ?? 'Customer' ) ),
                'Email'         => $email,
                'IsSendByEmail' => $email !== '' ? true : null,
                'Mobile'        => self::clean( (string) ( $p['phone'] ?? '' ), 20 ),
                'AddressLine1'  => self::clean( (string) ( $p['address'] ?? '' ), 100 ),
                'City'          => self::clean( (string) ( $p['city'] ?? '' ), 50 ),
                'ExternalId'    => (string) ( $p['external_id'] ?? '' ),
                'Products'      => self::lines( $p['lines'] ?? null, $amount, (array) ( $p['labels'] ?? [] ) ),
            ], static fn( $v ) => $v !== '' && $v !== null );
        }

        $data = self::api( 'LowProfile/Create', $body );
        if ( is_wp_error( $data ) ) {
            return new WP_Error( 'openly_pay_start', $data->get_error_message(), [ 'api' => $data ] );
        }
        $url = (string) ( $method === 'bit' ? ( $data['UrlToBit'] ?? '' ) : ( $data['Url'] ?? '' ) );
        if ( $method === 'bit' && $url === '' ) {
            return new WP_Error( 'openly_pay_bit', 'Cardcom gave no Bit page: Bit may not be turned on for this Cardcom terminal.' );
        }
        $page = Openly_Pay::page_url( $url, self::HOSTS );
        if ( $page === '' || empty( $data['LowProfileId'] ) ) {
            error_log( 'qwoo: Cardcom LowProfile/Create answered without a usable page address (' . (string) wp_parse_url( $url, PHP_URL_HOST ) . ').' );
            return new WP_Error( 'openly_pay_start', 'Cardcom answered without a usable page address.' );
        }
        return [ 'url' => $page, 'ref' => [ 'lp_id' => sanitize_text_field( (string) $data['LowProfileId'] ), 'terminal' => (string) $creds['terminal'], 'test' => ! empty( $creds['test'] ) ] ];
    }

    /**
     * Lines for Cardcom's document: [ { ProductID, Description, Quantity, UnitCost, TotalLineCost } ], prices
     * with tax. When they don't add up to the amount exactly (null lines, rounding), one line with the whole
     * amount (labels.whole), so Cardcom accepts it.
     */
    public static function lines( $given, float $amount, array $labels ): array {
        $lines = [];
        $sum   = 0.0;
        foreach ( is_array( $given ) ? $given : [] as $g ) {
            $total = round( (float) ( $g['total'] ?? 0 ), 2 );
            $qty   = max( 1, (int) ( $g['qty'] ?? 1 ) );
            $line  = [ 'Description' => self::clean( (string) ( $g['name'] ?? '' ), 100 ) ?: (string) ( $labels['item'] ?? 'Item' ), 'Quantity' => $qty, 'UnitCost' => round( $total / $qty, 2 ), 'TotalLineCost' => $total ];
            $sku   = self::clean( (string) ( $g['sku'] ?? '' ), 40 );
            if ( $sku !== '' ) {
                $line['ProductID'] = $sku;
            }
            $lines[] = $line;
            $sum    += $total;
        }
        if ( ! is_array( $given ) || ! $lines || abs( $sum - $amount ) > 0.005 ) {
            return [ [ 'Description' => self::clean( (string) ( $labels['whole'] ?? 'Payment' ), 100 ), 'Quantity' => 1, 'UnitCost' => $amount, 'TotalLineCost' => $amount ] ];
        }
        return $lines;
    }

    /** Asks Cardcom whether the page was paid, in full (see Openly_Pay::check). */
    public static function check( array $creds, array $ref, float $amount, string $expect_ref = '' ) {
        $lp   = (string) ( $ref['lp_id'] ?? '' );
        $data = self::api( 'LowProfile/GetLpResult', [ 'TerminalNumber' => (int) ( $ref['terminal'] ?? 0 ), 'ApiName' => (string) ( $creds['api_name'] ?? '' ), 'LowProfileId' => $lp ] );
        if ( is_wp_error( $data ) ) {
            $code = (int) ( $data->get_error_data()['cardcom_code'] ?? 0 );
            // Not paid (yet): the page is open, or the payer's attempt failed.
            if ( $code > 0 && ! in_array( $code, self::OUR_FAULT, true ) ) {
                return [ 'status' => 'open', 'sum' => 0.0, 'tx' => [], 'raw' => [] ];
            }
            return new WP_Error( 'qwoo_cardcom_retry', $data->get_error_message() );
        }
        if ( (string) ( $data['ReturnValue'] ?? '' ) !== $expect_ref || (string) ( $data['LowProfileId'] ?? $lp ) !== $lp ) {
            return [ 'status' => 'other', 'sum' => 0.0, 'tx' => [], 'raw' => [] ];
        }
        $tx = is_array( $data['TranzactionInfo'] ?? null ) ? $data['TranzactionInfo'] : null;
        if ( ! $tx || (int) ( $tx['ResponseCode'] ?? -1 ) !== 0 || ! empty( $tx['IsRefund'] ) ) {
            return [ 'status' => 'open', 'sum' => 0.0, 'tx' => [], 'raw' => [] ];
        }
        $sum = (float) ( $tx['Amount'] ?? 0 );
        $doc = is_array( $data['DocumentInfo'] ?? null ) ? $data['DocumentInfo'] : null;
        $ok  = $doc && (int) ( $doc['ResponseCode'] ?? -1 ) === 0;
        $out = [
            'id'         => (string) (int) ( $tx['TranzactionId'] ?? $data['TranzactionId'] ?? 0 ),
            'approval'   => sanitize_text_field( (string) ( $tx['ApprovalNumber'] ?? '' ) ),
            'last4'      => sanitize_text_field( (string) ( $tx['Last4CardDigitsString'] ?? '' ) ),
            'payments'   => (string) (int) ( $tx['NumberOfPayments'] ?? 1 ),
            'doc_number' => $ok ? sanitize_text_field( (string) ( $doc['DocumentNumber'] ?? '' ) ) : '',
            'doc_url'    => $ok ? esc_url_raw( (string) ( $doc['DocumentUrl'] ?? '' ), [ 'https' ] ) : '',
            'doc_error'  => $doc && ! $ok ? sanitize_text_field( (string) ( $doc['Description'] ?? '' ) ) : '',
            'doc_failed' => $doc && ! $ok,
        ];
        return [ 'status' => abs( $sum - $amount ) > 0.01 ? 'mismatch' : 'paid', 'sum' => $sum, 'tx' => $out, 'raw' => $tx ];
    }

    /** Nothing to do after a Cardcom payment. */
    public static function approve( array $creds, array $ref, array $raw ) {
        return true;
    }

    /** Transactions/RefundByTransactionId (needs the API password); a part of $total = PartialSum. */
    public static function refund( array $creds, array $ref, array $tx, float $amount, float $total = 0 ) {
        $id = (int) ( $tx['id'] ?? 0 );
        if ( $id <= 0 ) {
            return new WP_Error( 'qwoo_cardcom_refund', 'There is no Cardcom payment to refund.' );
        }
        if ( (string) ( $creds['api_password'] ?? '' ) === '' ) {
            return new WP_Error( 'qwoo_cardcom_refund', 'To refund through Cardcom, add your Cardcom API password in Settings → Payments.' );
        }
        $body = [ 'ApiName' => (string) $creds['api_name'], 'ApiPassword' => (string) $creds['api_password'], 'TransactionId' => $id, 'AllowMultipleRefunds' => true ];
        if ( abs( $amount - $total ) > 0.005 ) {
            $body['PartialSum'] = round( $amount, 2 );
        }
        $data = self::api( 'Transactions/RefundByTransactionId', $body );
        if ( is_wp_error( $data ) ) {
            // No answer (or one that can't be read): the refund may have gone through.
            return new WP_Error( 'qwoo_cardcom_refund', 'Cardcom: ' . $data->get_error_message(), [ 'unsure' => in_array( $data->get_error_code(), [ 'qwoo_cardcom_unreachable', 'qwoo_cardcom_bad_answer' ], true ) ] );
        }
        return [ 'tx' => ! empty( $data['NewTranzactionId'] ) ? (string) (int) $data['NewTranzactionId'] : '' ];
    }
}
