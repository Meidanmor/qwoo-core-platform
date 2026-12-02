<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * The payment providers, order-agnostic. Every provider class has the same static methods:
 *
 *   start( array $creds, array $p )        opens the provider's payment page.
 *       $p: method (card | bit | applepay | googlepay), amount (float), currency, ref (our id, comes back
 *       in the answer), description, name, phone, email, company, address, city, lang (he | en),
 *       success_url, cancel_url (Cardcom: failed too), notify_url, invoice (bool), lines (null = can't be
 *       itemised, else [ { name, qty, total, sku } ] with tax), external_id (document number field),
 *       labels: { item, customer, whole } (texts for an empty line name, an empty buyer name, the one-line
 *       fallback), max_payments, installments_from.
 *       → [ 'url' => the page, 'ref' => what check() needs later ] or a WP_Error. Codes: openly_pay_name,
 *       openly_pay_phone, openly_pay_sum, openly_pay_bit_max, openly_pay_bit (Cardcom gave no Bit page),
 *       openly_pay_start (with data api = the provider's own WP_Error, when it refused).
 *   check( array $creds, array $ref, float $amount, string $expect_ref )   asks the provider (never trusts a notice).
 *       → [ 'status' => 'paid' | 'open' | 'mismatch' | 'other', 'sum' => float, 'tx' => normalised details, 'raw' => the provider's
 *       transaction ] or a WP_Error whose code ends with _retry (the provider couldn't be asked: try again later).
 *       'other' = the answer names another payment (Cardcom ReturnValue / LowProfileId differ).
 *   approve( array $creds, array $ref, array $raw )  what the provider needs after a payment (Grow); true or a WP_Error.
 *   refund( array $creds, array $ref, array $tx, float $amount, float $total )  → [ 'tx' => the refund's id ] or a WP_Error.
 *
 * tx (normalised): id, token (Grow), approval, last4, brand, payments, doc_number, doc_url, doc_error.
 * HTTP goes through wp_safe_remote_post: tests fake the providers with the pre_http_request filter.
 */
class Openly_Pay {

    const PROVIDERS = [ 'grow' => 'Openly_Pay_Grow', 'cardcom' => 'Openly_Pay_Cardcom' ];

    /** key => default name (the ways to pay both providers offer). */
    const METHODS = [
        'card'      => 'Credit card',
        'bit'       => 'Bit',
        'applepay'  => 'Apple Pay',
        'googlepay' => 'Google Pay',
    ];

    /** The provider class for a key, or ''. */
    public static function provider( string $key ): string {
        return self::PROVIDERS[ $key ] ?? '';
    }

    /** "054-123 4567", "+972 54…" → "0541234567"; '' when it isn't an Israeli mobile number. */
    public static function israeli_mobile( $phone ): string {
        $digits = preg_replace( '/\D+/', '', (string) $phone );
        if ( strpos( $digits, '972' ) === 0 ) {
            $digits = '0' . substr( $digits, 3 );
        }
        return preg_match( '/^05\d{8}$/', $digits ) ? $digits : '';
    }

    /** An amount with two decimals and a dot ("129.90"), as the providers want it. */
    public static function amount( $n ): string {
        return number_format( round( (float) $n, 2 ), 2, '.', '' );
    }

    /** Whether installments are offered for this payment (cards only, from an amount when one is set). */
    public static function installments( array $p ): int {
        $max  = (int) ( $p['max_payments'] ?? 1 );
        $from = (string) ( $p['installments_from'] ?? '' );
        if ( ( $p['method'] ?? '' ) !== 'card' || $max <= 1 ) {
            return 0;
        }
        return $from === '' || (float) $p['amount'] >= (float) $from ? $max : 0;
    }

    /** A provider page's address, https on one of the provider's hosts; '' otherwise. */
    public static function page_url( string $url, string $hosts_regex ): string {
        $url  = esc_url_raw( $url, [ 'https' ] );
        $host = (string) wp_parse_url( $url, PHP_URL_HOST );
        return $url !== '' && preg_match( $hosts_regex, $host ) ? $url : '';
    }
}
