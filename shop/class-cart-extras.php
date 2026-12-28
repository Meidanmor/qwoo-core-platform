<?php
if ( ! defined( 'ABSPATH' ) ) exit;

use Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema;

/**
 * What the storefront's cart answers carry for the Store builder's cart blocks
 * (Store API cart: extensions.qwoo):
 *
 *   free_shipping { min, total, before_discount } — for the Free Shipping Bar:
 *     min    the lowest free shipping minimum of the shopper's shipping zone
 *            (Settings → Shipping; a Flat rate's "Free from" counts too), in the smallest currency unit like the
 *            Store API's prices; "0" when free shipping needs no minimum; null
 *            when the zone has no free shipping by amount (only by coupon, or none).
 *     total  what WooCommerce compares with it: the cart's shown subtotal, less
 *            discounts unless the method counts before them.
 */
class Qwoo_Cart_Extras {

    public static function init() {
        add_action( 'init', [ __CLASS__, 'register' ] );
        add_filter( 'woocommerce_package_rates', [ __CLASS__, 'package_rates' ], 20, 2 );
        add_filter( 'woocommerce_order_item_display_meta_key', [ __CLASS__, 'meta_label' ] );
    }

    /**
     * Shipping rules the dashboard adds to WooCommerce's methods (Settings → Shipping):
     *   qwoo_free_from (Flat rate, Local pickup)  the method costs nothing once
     *     the cart, after discounts, reaches this amount.
     *   qwoo_member_pct / qwoo_member_min (Flat rate, Local pickup, the pickup point methods)
     *     signed-in shoppers pay pct % less once the cart, after discounts,
     *     reaches min (0 = any cart). Visitors see the normal price, and the rate
     *     carries qwoo_member_price (smallest currency unit) for a short note.
     *   qwoo_hide (Free shipping)  instance ids of the zone's other methods to
     *     hide while this free shipping is offered (WooCommerce only offers it
     *     when its own rule — amount, code — is met).
     */
    /** The order's shipping line shows "Pickup address", not the meta key. */
    public static function meta_label( $key ) {
        if ( $key !== 'qwoo_pickup_address' ) return $key;
        $he = class_exists( 'Qwoo_I18n' ) && Qwoo_I18n::default_code() === 'he';
        return $he ? 'כתובת לאיסוף' : 'Pickup address';
    }

    public static function package_rates( $rates, $package ) {
        if ( ! is_array( $rates ) || ! $rates ) return $rates;
        $total = null;
        $hide  = [];
        foreach ( $rates as $rate ) {
            if ( ! $rate instanceof WC_Shipping_Rate ) continue;
            $type = $rate->get_method_id();
            // Local pickup's address rides on the rate: the Store API shows it (meta_data) and WooCommerce
            // copies it to the order's shipping line (emails, the order page).
            if ( $type === 'local_pickup' ) {
                $address = trim( (string) self::method_option( $type, $rate->get_instance_id(), 'qwoo_pickup_address' ) );
                if ( $address !== '' ) $rate->add_meta_data( 'qwoo_pickup_address', $address );
            }
            if ( $type === 'flat_rate' || $type === 'local_pickup' || isset( Qwoo_Couriers::METHODS[ $type ] ) ) {
                $from = (float) wc_format_decimal( self::method_option( $type, $rate->get_instance_id(), 'qwoo_free_from' ) );
                if ( $from > 0 ) {
                    if ( $total === null ) $total = self::cart_amount( false, $package );
                    if ( $total >= $from ) {
                        $rate->set_cost( 0 );
                        $rate->set_taxes( [] );
                        continue;
                    }
                }
                $pct = min( 100, max( 0, (float) wc_format_decimal( self::method_option( $type, $rate->get_instance_id(), 'qwoo_member_pct' ) ) ) );
                if ( $pct <= 0 || (float) $rate->get_cost() <= 0 ) continue;
                if ( $total === null ) $total = self::cart_amount( false, $package );
                if ( $total < (float) wc_format_decimal( self::method_option( $type, $rate->get_instance_id(), 'qwoo_member_min' ) ) ) continue;
                $keep = 1 - $pct / 100;
                if ( is_user_logged_in() ) {
                    $rate->set_cost( round( (float) $rate->get_cost() * $keep, wc_get_price_decimals() ) );
                    $rate->set_taxes( array_map( static fn( $tax ) => round( (float) $tax * $keep, wc_get_price_decimals() ), (array) $rate->get_taxes() ) );
                } else {
                    // What it would cost signed in (with tax, like the Store API's price), for the "₪15 for signed-in shoppers" note.
                    $member = ( (float) $rate->get_cost() + array_sum( array_map( 'floatval', (array) $rate->get_taxes() ) ) ) * $keep;
                    $rate->add_meta_data( 'qwoo_member_price', (string) (int) round( $member * ( 10 ** wc_get_price_decimals() ) ) );
                }
            } elseif ( $type === 'free_shipping' ) {
                foreach ( explode( ',', self::method_option( $type, $rate->get_instance_id(), 'qwoo_hide' ) ) as $id ) {
                    if ( (int) $id > 0 ) $hide[ (int) $id ] = true;
                }
            }
        }
        if ( $hide ) {
            foreach ( $rates as $key => $rate ) {
                if ( $rate instanceof WC_Shipping_Rate && $rate->get_method_id() !== 'free_shipping' && isset( $hide[ (int) $rate->get_instance_id() ] ) ) {
                    unset( $rates[ $key ] );
                }
            }
        }
        return $rates;
    }

    private static function method_option( $type, $instance_id, $key ) {
        $settings = get_option( "woocommerce_{$type}_" . (int) $instance_id . '_settings', [] );
        return is_array( $settings ) && isset( $settings[ $key ] ) ? (string) $settings[ $key ] : '';
    }

    /** What WooCommerce's free shipping compares with its minimum (WC_Shipping_Free_Shipping::is_available). */
    private static function cart_amount( $before_discount, $package = null ) {
        $cart = function_exists( 'WC' ) ? WC()->cart : null;
        if ( ! $cart ) return (float) ( $package['contents_cost'] ?? 0 );
        $total = (float) $cart->get_displayed_subtotal();
        if ( ! $before_discount ) {
            $total -= (float) $cart->get_discount_total();
            if ( $cart->display_prices_including_tax() ) $total -= (float) $cart->get_discount_tax();
        }
        return $total;
    }

    public static function register() {
        if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) || ! class_exists( CartSchema::class ) ) {
            return;
        }
        woocommerce_store_api_register_endpoint_data( [
            'endpoint'        => CartSchema::IDENTIFIER,
            'namespace'       => 'qwoo',
            'data_callback'   => [ __CLASS__, 'data' ],
            'schema_callback' => static fn() => [
                'free_shipping' => [
                    'description' => 'The free shipping minimum of the shopper\'s zone and the cart amount it is compared with (smallest currency unit).',
                    'type'        => [ 'object', 'null' ],
                    'context'     => [ 'view', 'edit' ],
                    'readonly'    => true,
                ],
            ],
        ] );
        // The order (thank-you page): where to collect it, for local pickup with an address.
        $order_schema = 'Automattic\WooCommerce\StoreApi\Schemas\V1\OrderSchema';
        if ( class_exists( $order_schema ) ) {
            woocommerce_store_api_register_endpoint_data( [
                'endpoint'        => $order_schema::IDENTIFIER,
                'namespace'       => 'qwoo_pickup',
                'data_callback'   => static function ( $order ) {
                    if ( ! $order instanceof WC_Order ) return [];
                    foreach ( $order->get_items( 'shipping' ) as $line ) {
                        $address = trim( (string) $line->get_meta( 'qwoo_pickup_address' ) );
                        if ( $address !== '' ) return [ 'address' => $address ];
                    }
                    return [];
                },
                'schema_callback' => static fn() => [],
            ] );
        }
    }

    public static function data() {
        return [ 'free_shipping' => self::free_shipping() ];
    }

    private static function free_shipping() {
        if ( ! function_exists( 'WC' ) || ! WC()->cart || ! class_exists( 'WC_Shipping_Zones' ) ) {
            return null;
        }
        try {
            $packages = WC()->cart->get_shipping_packages();
            $package  = is_array( $packages ) && $packages ? reset( $packages ) : [ 'destination' => [] ];
            $zone     = WC_Shipping_Zones::get_zone_matching_package( $package );
        } catch ( Throwable $e ) {
            return null;
        }
        $min    = null;
        $before = false;
        foreach ( $zone->get_shipping_methods( true ) as $method ) {
            if ( $method instanceof WC_Shipping_Flat_Rate ) { // "Free from" on a paid delivery
                $amount = (float) wc_format_decimal( $method->get_instance_option( 'qwoo_free_from', '' ) );
                if ( $amount > 0 && ( $min === null || $amount < $min ) ) {
                    $min    = $amount;
                    $before = false;
                }
                continue;
            }
            if ( ! $method instanceof WC_Shipping_Free_Shipping ) continue;
            $requires = (string) $method->get_option( 'requires', '' );
            if ( $requires === 'coupon' ) continue; // Only with a code: no amount to reach.
            $amount = $requires === '' ? 0.0 : (float) wc_format_decimal( $method->get_option( 'min_amount', 0 ) );
            if ( $requires !== '' && $amount <= 0 ) continue;
            if ( $min === null || $amount < $min ) {
                $min    = $amount;
                $before = $method->get_option( 'ignore_discounts', 'no' ) === 'yes';
            }
        }
        if ( $min === null ) return null;

        $total = self::cart_amount( $before );
        $unit = static fn( $v ) => (string) (int) round( max( 0, (float) $v ) * ( 10 ** wc_get_price_decimals() ) );
        return [ 'min' => $unit( $min ), 'total' => $unit( $total ), 'before_discount' => $before ];
    }
}

Qwoo_Cart_Extras::init();
