<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * How prices name the currency (Settings → Store details → "Next to prices", owner 2026-12-30):
 * - sign: the currency's sign, ₪ / $ / € (the default, everywhere);
 * - name: its short name, ש״ח on a Hebrew page, NIS on others, the currency's code for the rest (USD).
 *
 * One place: WooCommerce's own currency symbol, which the Store API, the order emails, invoices and every
 * wc_price() use. A name always has a space beside the number. Option `qwoo_currency_show`.
 */
class Qwoo_Currency_Show {

    const OPTION = 'qwoo_currency_show';

    public static function init() {
        add_filter( 'woocommerce_currency_symbol', [ __CLASS__, 'symbol' ], 20, 2 );
        add_filter( 'option_woocommerce_currency_pos', [ __CLASS__, 'position' ], 20 );
    }

    public static function get(): string {
        return get_option( self::OPTION ) === 'name' ? 'name' : 'sign';
    }

    public static function save( $value ): bool {
        if ( ! in_array( $value, [ 'sign', 'name' ], true ) ) return false;
        update_option( self::OPTION, $value, true );
        return true;
    }

    public static function name_of( string $currency ): string {
        if ( $currency === 'ILS' ) return Qwoo_I18n::default_code() === 'he' ? 'ש״ח' : 'NIS';
        return $currency;
    }

    public static function symbol( $symbol, $currency ) {
        return self::get() === 'name' && is_string( $currency ) && $currency !== '' ? self::name_of( $currency ) : $symbol;
    }

    public static function position( $pos ) {
        if ( self::get() !== 'name' ) return $pos;
        return [ 'left' => 'left_space', 'right' => 'right_space' ][ $pos ] ?? $pos;
    }
}

Qwoo_Currency_Show::init();
