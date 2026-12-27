<?php
if ( ! defined( 'ABSPATH' ) ) exit;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Automattic\WooCommerce\StoreApi\Schemas\V1\CartItemSchema;
use Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema;
use Automattic\WooCommerce\StoreApi\Schemas\V1\ProductSchema;

require_once __DIR__ . '/class-deals-engine.php';

class Qwoo_Deal_Invalid extends Exception {}

/**
 * Deals (Marketing → Deals, 2026-12-14): price rules that apply in the cart by
 * themselves, with no code to type. Buy X get Y, quantity steps, bundle
 * prices, spend-and-get (percent, amount, a gift product) and free shipping.
 *
 * How a deal reaches the money (and why this way):
 *   Each deal that applies is put on the cart as a coupon WooCommerce never
 *   saved ("virtual", code qwoo-deal-<id>, type qwoo_deal). The amounts per
 *   line come from Qwoo_Deals_Engine; WooCommerce's own coupon code does the
 *   rest. So, with nothing of ours in between:
 *     - a line keeps its full price as subtotal and what was paid as total,
 *       tax is worked out on what was paid (prices with or without tax);
 *     - the order has a coupon line per deal with its amount, emails and the
 *       order page show a discount, refunds work on what was paid;
 *     - a discount code typed by the shopper applies after the deals, on what
 *       is left of each line (WooCommerce never lets a line go under zero);
 *     - cashback, gift cards and "free from" shipping see the lower total.
 *   A negative fee would be taxed apart from its lines and refunded apart; a
 *   changed line price would lose the original price and compound when totals
 *   are worked out twice in a request. Nothing here changes a product's price.
 *
 * Nothing the browser sends is trusted: the deals are worked out again on
 * every calculation of the cart, from the cart's own lines. The deal codes
 * can't be typed in (they are valid only while the engine says so).
 *
 * Limits ("X times in total", "Y per customer") count orders that were paid
 * (processing, on hold, completed). Placing an order holds a place for an hour,
 * so two shoppers can't both take the last one; cancelled, failed and refunded
 * orders give theirs back. Table qwoo_deal_uses.
 */
class Qwoo_Deals {

    const OPTION    = 'qwoo_deals';
    const SEQ       = 'qwoo_deals_seq';
    const PREFIX    = 'qwoo-deal-';
    const TYPE      = 'qwoo_deal';
    const GIFT      = 'qwoo_deal_gift';      // cart line data: the deal that gave this line
    const LINE_META = '_qwoo_deals';         // order line: [ [ id, label, amount ] ]
    const GIFT_META = '_qwoo_deal_gift';     // order line: the deal that gave it
    const CODE_META = '_qwoo_deal';          // order coupon line: [ id, name, label, shipping ]
    const BLOCKED   = 'qwoo_deals_blocked';  // session: deals this shopper can't have (found when placing the order)
    const DECLINED  = 'qwoo_deals_declined'; // session: gifts the shopper took out of the cart
    const HOLD_MIN  = 60;                    // minutes an unpaid order keeps its place in a limit
    const MAX_DEALS = 100;
    const MAX_IDS   = 300;
    const TYPES     = [ 'bxgy', 'tiers', 'bundle', 'spend', 'shipping' ];

    private static $all      = null;   // the saved deals, this request
    private static $R        = null;   // what the engine said for the cart, this request
    private static $busy     = false;
    private static $actual   = [];     // code => [ line key => cents ] as WooCommerce applied them
    private static $notes    = [];     // lines for the shopper (a code taken off…)
    private static $counts   = null;
    private static $facts    = [];     // product id => categories, tags, …
    private static $first    = [];

    public static function init() {
        // The cart.
        add_action( 'woocommerce_before_calculate_totals', [ __CLASS__, 'before_totals' ], 999 );
        add_filter( 'woocommerce_coupon_discount_types', [ __CLASS__, 'coupon_types' ] );
        add_filter( 'woocommerce_get_shop_coupon_data', [ __CLASS__, 'coupon_data' ], 10, 3 );
        add_filter( 'woocommerce_coupon_is_valid', [ __CLASS__, 'coupon_valid' ], 50, 2 );
        add_filter( 'woocommerce_coupon_is_valid_for_product', [ __CLASS__, 'coupon_for_product' ], 50, 4 );
        add_filter( 'woocommerce_coupon_get_discount_amount', [ __CLASS__, 'coupon_amount' ], 50, 5 );
        add_filter( 'woocommerce_coupon_custom_discounts_array', [ __CLASS__, 'coupon_lines' ], 50, 2 );
        add_filter( 'pre_option_woocommerce_calc_discounts_sequentially', [ __CLASS__, 'sequential' ] );
        add_filter( 'woocommerce_package_rates', [ __CLASS__, 'package_rates' ], 30, 2 );
        add_filter( 'woocommerce_cart_shipping_packages', [ __CLASS__, 'packages' ], 30 );
        add_action( 'woocommerce_remove_cart_item', [ __CLASS__, 'on_line_removed' ], 10, 2 );
        add_action( 'woocommerce_cart_emptied', [ __CLASS__, 'forget' ] );
        add_action( 'init', [ __CLASS__, 'register_store_api' ] );
        add_filter( 'woocommerce_store_api_product_quantity_editable', [ __CLASS__, 'gift_qty_locked' ], 10, 3 );
        // Orders.
        add_action( 'woocommerce_checkout_create_order_coupon_item', [ __CLASS__, 'order_code' ], 10, 4 );
        add_action( 'woocommerce_checkout_create_order_line_item', [ __CLASS__, 'order_line' ], 20, 4 );
        add_action( 'woocommerce_store_api_checkout_order_processed', [ __CLASS__, 'on_placed' ], 5 );
        add_action( 'woocommerce_checkout_order_processed', [ __CLASS__, 'on_placed_classic' ], 5, 3 );
        add_action( 'woocommerce_order_status_changed', [ __CLASS__, 'on_status' ], 20, 4 );
        add_action( 'woocommerce_before_trash_order', [ __CLASS__, 'on_gone' ] );
        add_action( 'woocommerce_before_delete_order', [ __CLASS__, 'on_gone' ] );
        add_filter( 'woocommerce_get_order_item_totals', [ __CLASS__, 'order_item_totals' ], 15, 3 );
        add_filter( 'woocommerce_hidden_order_itemmeta', [ __CLASS__, 'hidden_meta' ] );
        add_filter( 'rest_request_after_callbacks', [ __CLASS__, 'store_order_answer' ], 10, 3 );
        add_filter( 'woocommerce_order_item_get_formatted_meta_data', [ __CLASS__, 'formatted_meta' ], 10, 2 );
    }

    private static function l( string $en, string $he ): string {
        return class_exists( 'Qwoo_I18n' ) && Qwoo_I18n::default_code() === 'he' ? $he : $en;
    }

    private static function dp(): int {
        return function_exists( 'wc_get_price_decimals' ) ? (int) wc_get_price_decimals() : 2;
    }

    private static function money( float $v ): string {
        return html_entity_decode( wp_strip_all_tags( wc_price( $v ) ), ENT_QUOTES );
    }

    private static function from_cents( int $c ): float {
        return round( $c / ( 10 ** self::dp() ), self::dp() );
    }

    public static function code( int $id ): string {
        return self::PREFIX . $id;
    }

    /** The deal a coupon code stands for, or 0. */
    public static function code_id( $code ): int {
        return is_string( $code ) && preg_match( '/^' . preg_quote( self::PREFIX, '/' ) . '(\d{1,9})$/', strtolower( trim( $code ) ), $m ) ? (int) $m[1] : 0;
    }

    /* ================================================================
       The saved deals
       ================================================================ */

    public static function all(): array {
        if ( self::$all === null ) {
            $raw       = get_option( self::OPTION, [] );
            self::$all = [];
            foreach ( is_array( $raw ) ? $raw : [] as $d ) {
                if ( is_array( $d ) && (int) ( $d['id'] ?? 0 ) > 0 && in_array( $d['type'] ?? '', self::TYPES, true ) ) self::$all[ (int) $d['id'] ] = $d;
            }
        }
        return self::$all;
    }

    /** Codes the shopper typed: a list of an order's or cart's codes without the deals' own. */
    public static function real_codes( $codes ): array {
        if ( $codes instanceof WC_Cart ) $codes = $codes->get_applied_coupons();
        return array_values( array_filter( (array) $codes, static fn( $c ) => stripos( (string) $c, self::PREFIX ) !== 0 ) );
    }

    /** An order's codes for a list: typed codes as they are, deals by the name shoppers saw. */
    public static function named_codes( $order ): array {
        $out = self::real_codes( $order->get_coupon_codes() );
        foreach ( self::for_order( $order ) as $d ) $out[] = self::l( 'Deal', 'מבצע' ) . ': ' . ( $d['label'] !== '' ? $d['label'] : $d['name'] );
        return $out;
    }

    public static function get( int $id ): ?array {
        return self::all()[ $id ] ?? null;
    }

    private static function store( array $all ): void {
        update_option( self::OPTION, array_values( $all ), false );
        self::$all    = null;
        self::$R      = null;
        self::$counts = null;
        self::$badge_list = null;
    }

    public static function empty_filter(): array {
        return [ 'products' => [], 'variations' => [], 'categories' => [], 'tags' => [], 'attributes' => [] ];
    }

    public static function defaults(): array {
        return [
            'id' => 0, 'name' => '', 'label' => '', 'on' => false, 'type' => 'bxgy', 'priority' => 10,
            'starts' => '', 'ends' => '', 'days' => [], 'hours' => [ 'from' => '', 'to' => '' ],
            'items' => self::empty_filter(), 'exclude' => self::empty_filter(),
            'skip_sale' => false, 'skip_subs' => true, 'skip_courses' => false,
            'cart_min' => 0, 'cart_max' => 0, 'qty_min' => 0, 'qty_max' => 0,
            'who' => 'all', 'emails' => [], 'audience' => '', 'first_order' => false,
            'limit_total' => 0, 'limit_customer' => 0,
            'coupons' => 'yes', 'with_deals' => 'exclusive', 'badge' => true,
            'rule' => [],
        ];
    }

    /* ---------------- checking what the owner (or the AI) sent ---------------- */

    private static function fail( string $msg ): void {
        throw new Qwoo_Deal_Invalid( $msg );
    }

    /** A whole number in a range; anything else is refused (never quietly changed). */
    private static function whole( $v, string $what, int $min, int $max, int $empty = 0 ): int {
        if ( $v === null || $v === '' || $v === false ) return $empty;
        if ( is_string( $v ) ) $v = trim( $v );
        if ( is_bool( $v ) || ! is_numeric( $v ) || (float) $v != floor( (float) $v ) ) self::fail( "$what must be a whole number." );
        $n = (int) $v;
        if ( $n < $min || $n > $max ) self::fail( "$what must be from $min to $max." );
        return $n;
    }

    /** An amount of money, more than zero; '' / null / 0 = not set when $required is false. */
    private static function amount( $v, string $what, bool $required ): float {
        if ( is_string( $v ) ) $v = str_replace( ',', '.', trim( $v ) );
        if ( $v === null || $v === '' || $v === false || ( ! $required && is_numeric( $v ) && (float) $v == 0 ) ) {
            if ( $required ) self::fail( "$what is missing." );
            return 0.0;
        }
        if ( is_bool( $v ) || ! is_numeric( $v ) || ! is_finite( (float) $v ) ) self::fail( "$what must be a number, like 100." );
        $f = round( (float) $v, self::dp() );
        if ( $f <= 0 ) self::fail( "$what must be more than zero." );
        if ( $f > 1000000 ) self::fail( "$what is too big." );
        return $f;
    }

    private static function percent( $v, string $what ): float {
        if ( is_string( $v ) ) $v = str_replace( [ ',', '%' ], [ '.', '' ], trim( $v ) );
        if ( $v === null || $v === '' || is_bool( $v ) || ! is_numeric( $v ) || ! is_finite( (float) $v ) ) self::fail( "$what must be a percent, like 20." );
        $f = round( (float) $v, 2 );
        if ( $f <= 0 || $f > 100 ) self::fail( "$what must be more than 0 and up to 100." );
        return floor( $f ) == $f ? (int) $f : $f;
    }

    private static function choice( $v, array $allowed, string $what, string $default ): string {
        if ( $v === null || $v === '' ) return $default;
        if ( ! is_string( $v ) || ! in_array( $v, $allowed, true ) ) self::fail( "$what must be one of: " . implode( ', ', $allowed ) . '.' );
        return $v;
    }

    private static function id_list( $v, string $what ): array {
        if ( $v === null || $v === '' ) return [];
        if ( ! is_array( $v ) ) self::fail( "$what must be a list." );
        $out = [];
        foreach ( $v as $x ) {
            if ( is_bool( $x ) || ! is_numeric( $x ) || (int) $x <= 0 || (float) $x != (int) $x ) self::fail( "$what holds something that isn't an id." );
            $out[ (int) $x ] = (int) $x;
        }
        if ( count( $out ) > self::MAX_IDS ) self::fail( "$what is too long (up to " . self::MAX_IDS . ').' );
        return array_values( $out );
    }

    /** The products, categories, tags and option values of a filter, each checked that it exists. */
    private static function clean_filter( $f, string $what ): array {
        $out = self::empty_filter();
        if ( $f === null || $f === '' || $f === [] ) return $out;
        if ( ! is_array( $f ) ) self::fail( "$what isn't right." );
        if ( array_diff( array_keys( $f ), array_keys( $out ) ) ) self::fail( "$what holds something we don't know: " . implode( ', ', array_diff( array_keys( $f ), array_keys( $out ) ) ) . '.' );
        foreach ( self::id_list( $f['products'] ?? [], "$what: products" ) as $id ) {
            $post = get_post( $id );
            if ( ! $post || $post->post_type !== 'product' || in_array( $post->post_status, [ 'trash', 'auto-draft' ], true ) ) self::fail( "$what: product $id doesn't exist." );
            $out['products'][] = $id;
        }
        foreach ( self::id_list( $f['variations'] ?? [], "$what: product options" ) as $id ) {
            $post = get_post( $id );
            if ( ! $post || $post->post_type !== 'product_variation' || $post->post_status === 'trash' ) self::fail( "$what: the product option $id doesn't exist." );
            $out['variations'][] = $id;
        }
        foreach ( [ 'categories' => [ 'product_cat', 'category' ], 'tags' => [ 'product_tag', 'tag' ] ] as $k => $t ) {
            foreach ( self::id_list( $f[ $k ] ?? [], "$what: $k" ) as $id ) {
                $term = get_term( $id, $t[0] );
                if ( ! $term || is_wp_error( $term ) ) self::fail( "$what: the {$t[1]} $id doesn't exist." );
                $out[ $k ][] = $id;
            }
        }
        $attrs = $f['attributes'] ?? [];
        if ( $attrs !== null && $attrs !== '' && ! is_array( $attrs ) ) self::fail( "$what: options must be a list." );
        foreach ( (array) $attrs as $a ) {
            if ( ! is_array( $a ) ) self::fail( "$what: an option isn't right." );
            $tax = sanitize_key( (string) ( $a['taxonomy'] ?? '' ) );
            if ( $tax === '' || strpos( $tax, 'pa_' ) !== 0 || ! taxonomy_exists( $tax ) ) self::fail( "$what: the option \"$tax\" doesn't exist." );
            $terms = [];
            foreach ( self::id_list( $a['terms'] ?? [], "$what: option values" ) as $id ) {
                $term = get_term( $id, $tax );
                if ( ! $term || is_wp_error( $term ) ) self::fail( "$what: the option value $id doesn't exist." );
                $terms[] = $id;
            }
            if ( $terms ) $out['attributes'][] = [ 'taxonomy' => $tax, 'terms' => $terms ];
        }
        return $out;
    }

    private static function clean_moment( $v, string $what ): string {
        if ( $v === null || $v === '' ) return '';
        if ( ! is_string( $v ) ) self::fail( "$what must be a date and time, like 2027-01-31 18:00." );
        $v = str_replace( 'T', ' ', trim( $v ) );
        if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $v ) ) $v .= $what === 'The end' ? ' 23:59' : ' 00:00';
        $v = substr( $v, 0, 16 );
        $d = DateTime::createFromFormat( '!Y-m-d H:i', $v, wp_timezone() );
        if ( ! $d || $d->format( 'Y-m-d H:i' ) !== $v ) self::fail( "$what must be a date and time, like 2027-01-31 18:00." );
        return $v;
    }

    private static function clean_steps( $steps, bool $money, string $kind ): array {
        if ( ! is_array( $steps ) || ! $steps ) self::fail( 'Add at least one step.' );
        if ( count( $steps ) > 10 ) self::fail( 'Up to 10 steps.' );
        $out = [];
        foreach ( array_values( $steps ) as $i => $s ) {
            $n = $i + 1;
            if ( ! is_array( $s ) ) self::fail( "Step $n isn't right." );
            $from = $money ? self::amount( $s['from'] ?? null, "Step $n: the amount to reach", true ) : self::whole( $s['from'] ?? null, "Step $n: the quantity to reach", 1, 100000, -1 );
            if ( $from === -1 ) self::fail( "Step $n: the quantity to reach is missing." );
            if ( $kind === 'gift' ) {
                $out[] = [ 'from' => $from, 'value' => 0 ];
                continue;
            }
            $value = $kind === 'percent' ? self::percent( $s['value'] ?? null, "Step $n: the percent" ) : self::amount( $s['value'] ?? null, "Step $n: the amount", true );
            $out[] = [ 'from' => $from, 'value' => $value ];
        }
        usort( $out, static fn( $a, $b ) => $a['from'] <=> $b['from'] );
        foreach ( $out as $i => $s ) {
            if ( $i === 0 ) continue;
            $p = $out[ $i - 1 ];
            if ( $s['from'] == $p['from'] ) self::fail( 'Two steps start at the same number.' );
            // A bigger step can't be worse for the shopper: that is always a typing mistake.
            if ( $kind === 'price' ? $s['value'] > $p['value'] : $s['value'] < $p['value'] ) self::fail( 'A higher step gives less than the step before it. Check the numbers.' );
        }
        return $out;
    }

    /**
     * Everything a deal may hold, checked. Returns the deal, or a WP_Error whose message says what to fix.
     * Unknown fields are refused, numbers out of range are refused, things that contradict are refused.
     */
    public static function clean( $in ) {
        try {
            return self::clean_or_fail( $in );
        } catch ( Qwoo_Deal_Invalid $e ) {
            return new WP_Error( 'deal', $e->getMessage() );
        }
    }

    private static function clean_or_fail( $in ): array {
        if ( ! is_array( $in ) ) self::fail( 'The deal isn\'t right.' );
        $d       = self::defaults();
        $unknown = array_diff( array_keys( $in ), array_keys( $d ), [ 'created', 'updated' ] );
        if ( $unknown ) self::fail( 'The deal holds something we don\'t know: ' . implode( ', ', $unknown ) . '.' );

        $out         = $d;
        $out['id']   = self::whole( $in['id'] ?? 0, 'The id', 0, 999999999 );
        $out['name'] = mb_substr( trim( sanitize_text_field( (string) ( is_scalar( $in['name'] ?? '' ) ? $in['name'] ?? '' : '' ) ) ), 0, 80 );
        if ( $out['name'] === '' ) self::fail( 'Give the deal a name (only you see it).' );
        $out['label'] = mb_substr( trim( sanitize_text_field( (string) ( is_scalar( $in['label'] ?? '' ) ? $in['label'] ?? '' : '' ) ) ), 0, 60 );
        if ( $out['label'] === '' ) self::fail( 'Write what shoppers see in the cart, like "1+1 on shirts".' );
        $out['on']   = ! empty( $in['on'] );
        $out['type'] = self::choice( $in['type'] ?? null, self::TYPES, 'The kind of deal', '' );
        if ( $out['type'] === '' ) self::fail( 'Choose the kind of deal.' );
        $out['priority'] = self::whole( $in['priority'] ?? 10, 'The priority', 1, 99, 10 );

        // When.
        $out['starts'] = self::clean_moment( $in['starts'] ?? '', 'The start' );
        $out['ends']   = self::clean_moment( $in['ends'] ?? '', 'The end' );
        if ( $out['starts'] !== '' && $out['ends'] !== '' && $out['ends'] <= $out['starts'] ) self::fail( 'The deal ends before it starts. Check the dates.' );
        $days = $in['days'] ?? [];
        if ( $days !== null && $days !== '' && ! is_array( $days ) ) self::fail( 'The days must be a list.' );
        foreach ( (array) $days as $day ) $out['days'][] = self::whole( $day, 'A day of the week', 0, 6, -1 );
        if ( in_array( -1, $out['days'], true ) ) self::fail( 'A day of the week is missing.' );
        $out['days'] = array_values( array_unique( $out['days'] ) );
        sort( $out['days'] );
        if ( count( $out['days'] ) === 7 ) $out['days'] = [];
        $hours = $in['hours'] ?? null;
        if ( is_array( $hours ) && ( ( $hours['from'] ?? '' ) !== '' || ( $hours['to'] ?? '' ) !== '' ) ) {
            foreach ( [ 'from', 'to' ] as $k ) {
                if ( ! is_string( $hours[ $k ] ?? null ) || ! preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $hours[ $k ] ) ) self::fail( 'The hours need a start and an end, like 16:00 and 19:00.' );
            }
            if ( $hours['from'] === $hours['to'] ) self::fail( 'The hours start and end at the same time.' );
            $out['hours'] = [ 'from' => $hours['from'], 'to' => $hours['to'] ];
        } elseif ( $hours !== null && $hours !== '' && ! is_array( $hours ) ) {
            self::fail( 'The hours need a start and an end, like 16:00 and 19:00.' );
        }

        // What.
        $out['items']   = self::clean_filter( $in['items'] ?? null, 'The deal\'s items' );
        $out['exclude'] = self::clean_filter( $in['exclude'] ?? null, 'The items left out' );
        foreach ( [ 'products' => 'product', 'variations' => 'product option', 'categories' => 'category', 'tags' => 'tag' ] as $k => $word ) {
            $both = array_intersect( $out['items'][ $k ], $out['exclude'][ $k ] );
            if ( $both ) self::fail( "The $word " . reset( $both ) . ' is both in the deal and left out of it. Choose one.' );
        }
        foreach ( [ 'skip_sale', 'skip_subs', 'skip_courses', 'badge', 'first_order' ] as $k ) {
            if ( array_key_exists( $k, $in ) ) $out[ $k ] = ! empty( $in[ $k ] );
        }

        // Cart.
        $out['cart_min'] = self::amount( $in['cart_min'] ?? 0, 'The smallest cart', false );
        $out['cart_max'] = self::amount( $in['cart_max'] ?? 0, 'The biggest cart', false );
        if ( $out['cart_max'] > 0 && $out['cart_min'] > $out['cart_max'] ) self::fail( 'The smallest cart is bigger than the biggest cart.' );
        $out['qty_min'] = self::whole( $in['qty_min'] ?? 0, 'The smallest quantity', 0, 100000 );
        $out['qty_max'] = self::whole( $in['qty_max'] ?? 0, 'The biggest quantity', 0, 100000 );
        if ( $out['qty_max'] > 0 && $out['qty_min'] > $out['qty_max'] ) self::fail( 'The smallest quantity is bigger than the biggest quantity.' );

        // Who.
        $out['who'] = self::choice( $in['who'] ?? null, [ 'all', 'signed_in' ], 'Who gets the deal', 'all' );
        $emails     = $in['emails'] ?? [];
        if ( is_string( $emails ) ) $emails = preg_split( '/[\s,;]+/', $emails, -1, PREG_SPLIT_NO_EMPTY );
        if ( ! is_array( $emails ) ) self::fail( 'The emails must be a list.' );
        foreach ( $emails as $e ) {
            $e = strtolower( trim( (string) ( is_scalar( $e ) ? $e : '' ) ) );
            if ( $e === '' ) continue;
            if ( ! is_email( $e ) ) self::fail( "\"$e\" isn't an email address." );
            $out['emails'][ $e ] = $e;
        }
        $out['emails'] = array_values( $out['emails'] );
        if ( count( $out['emails'] ) > 500 ) self::fail( 'Up to 500 emails. For more people, use an audience.' );
        $aud = sanitize_key( (string) ( is_scalar( $in['audience'] ?? '' ) ? $in['audience'] ?? '' : '' ) );
        if ( $aud !== '' ) {
            if ( ! class_exists( 'Qwoo_Personalization' ) || ! Qwoo_Personalization::audience( $aud ) ) self::fail( 'This audience doesn\'t exist any more.' );
            if ( ! Qwoo_Personalization::plan_allows() ) self::fail( 'Audiences are part of the Pro and Plus plans.' );
            $out['audience'] = $aud;
        }
        if ( $out['emails'] || $out['audience'] !== '' || $out['first_order'] ) $out['who'] = 'signed_in';
        $out['limit_total']    = self::whole( $in['limit_total'] ?? 0, 'The limit for everyone', 0, 10000000 );
        $out['limit_customer'] = self::whole( $in['limit_customer'] ?? 0, 'The limit per customer', 0, 100000 );
        if ( $out['limit_total'] > 0 && $out['limit_customer'] > $out['limit_total'] ) self::fail( 'The limit per customer is bigger than the limit for everyone.' );

        $out['coupons']    = self::choice( $in['coupons'] ?? null, [ 'yes', 'deal_off', 'no' ], 'Discount codes with this deal', 'yes' );
        $out['with_deals'] = self::choice( $in['with_deals'] ?? null, [ 'exclusive', 'stack' ], 'Other deals with this deal', 'exclusive' );

        // The rule of each kind.
        $r = $in['rule'] ?? [];
        if ( ! is_array( $r ) ) self::fail( 'The deal\'s rule is missing.' );
        $known = [
            'bxgy'     => [ 'buy', 'get', 'get_from', 'get_items', 'reward', 'value', 'pick', 'repeat', 'max_times' ],
            'tiers'    => [ 'kind', 'count_by', 'steps', 'max_units' ],
            'bundle'   => [ 'qty', 'price', 'pick', 'repeat', 'max_times' ],
            'spend'    => [ 'reward', 'steps', 'gift' ],
            'shipping' => [ 'min', 'methods' ],
        ][ $out['type'] ];
        if ( array_diff( array_keys( $r ), $known ) ) self::fail( 'The rule holds something that doesn\'t belong to this kind of deal: ' . implode( ', ', array_diff( array_keys( $r ), $known ) ) . '.' );
        $rule   = [];
        $repeat = static function () use ( $r, &$rule ) {
            $rule['repeat']    = array_key_exists( 'repeat', $r ) ? ! empty( $r['repeat'] ) : true;
            $rule['max_times'] = self::whole( $r['max_times'] ?? 0, 'The most times in one order', 0, 10000 );
            if ( ! $rule['repeat'] && $rule['max_times'] > 1 ) self::fail( 'The deal is set to work once per order, but also up to ' . $rule['max_times'] . ' times. Choose one.' );
            if ( ! $rule['repeat'] ) $rule['max_times'] = 0;
        };
        switch ( $out['type'] ) {
            case 'bxgy':
                $rule['buy'] = self::whole( $r['buy'] ?? null, 'How many to buy', 1, 1000, -1 );
                $rule['get'] = self::whole( $r['get'] ?? null, 'How many they get', 1, 1000, -1 );
                if ( $rule['buy'] === -1 || $rule['get'] === -1 ) self::fail( 'Say how many to buy and how many they get.' );
                $rule['get_from']  = self::choice( $r['get_from'] ?? null, [ 'same', 'other' ], 'Where the items they get come from', 'same' );
                $rule['get_items'] = self::empty_filter();
                if ( $rule['get_from'] === 'other' ) {
                    $rule['get_items'] = self::clean_filter( $r['get_items'] ?? null, 'The items they get' );
                    if ( Qwoo_Deals_Engine::filter_empty( $rule['get_items'] ) ) self::fail( 'Choose the items they get.' );
                    if ( Qwoo_Deals_Engine::filter_empty( $out['items'] ) ) self::fail( 'Choose the items to buy (or let them get items from the same ones).' );
                } elseif ( ! Qwoo_Deals_Engine::filter_empty( $r['get_items'] ?? null ) ) {
                    self::fail( 'Items to get were chosen, but the deal gives from the same items. Choose one.' );
                }
                $rule['reward'] = self::choice( $r['reward'] ?? null, [ 'free', 'percent', 'amount' ], 'What they get', 'free' );
                $rule['value']  = 0;
                if ( $rule['reward'] === 'percent' ) $rule['value'] = self::percent( $r['value'] ?? null, 'The percent off' );
                if ( $rule['reward'] === 'amount' ) $rule['value'] = self::amount( $r['value'] ?? null, 'The amount off each', true );
                if ( $rule['reward'] === 'free' && ! in_array( $r['value'] ?? 0, [ 0, '0', '', null ], true ) ) self::fail( 'A free item has no amount. Choose a percent or an amount off instead, or remove the number.' );
                $rule['pick'] = self::choice( $r['pick'] ?? null, [ 'cheapest', 'expensive' ], 'Which items get the discount', 'cheapest' );
                $repeat();
                break;
            case 'tiers':
                $rule['kind']      = self::choice( $r['kind'] ?? null, [ 'percent', 'amount', 'price' ], 'The kind of discount', 'percent' );
                $rule['count_by']  = self::choice( $r['count_by'] ?? null, [ 'set', 'product' ], 'How items are counted', 'set' );
                $rule['steps']     = self::clean_steps( $r['steps'] ?? null, false, $rule['kind'] );
                $rule['max_units'] = self::whole( $r['max_units'] ?? 0, 'The most items that get the discount', 0, 100000 );
                break;
            case 'bundle':
                $rule['qty'] = self::whole( $r['qty'] ?? null, 'How many items in the bundle', 2, 1000, -1 );
                if ( $rule['qty'] === -1 ) self::fail( 'Say how many items are in the bundle.' );
                $rule['price'] = self::amount( $r['price'] ?? null, 'The bundle\'s price', true );
                $rule['pick']  = self::choice( $r['pick'] ?? null, [ 'cheapest', 'expensive' ], 'Which items make the bundle', 'cheapest' );
                $repeat();
                break;
            case 'spend':
                $rule['reward'] = self::choice( $r['reward'] ?? null, [ 'percent', 'amount', 'gift' ], 'What they get', 'percent' );
                $rule['steps']  = self::clean_steps( $r['steps'] ?? null, true, $rule['reward'] );
                if ( $rule['reward'] === 'gift' ) {
                    if ( count( $rule['steps'] ) > 1 ) self::fail( 'A gift has one amount to reach.' );
                    $rule['gift'] = self::clean_gift( $r['gift'] ?? null );
                } else {
                    if ( ! empty( $r['gift'] ) ) self::fail( 'A gift was chosen, but the deal gives a discount. Choose one.' );
                    if ( $rule['reward'] === 'amount' ) {
                        foreach ( $rule['steps'] as $s ) {
                            if ( $s['value'] >= $s['from'] ) self::fail( 'The amount off (' . self::money( $s['value'] ) . ') is as big as the amount to reach (' . self::money( $s['from'] ) . '). That gives the items away.' );
                        }
                    }
                }
                break;
            case 'shipping':
                $rule['min']     = self::amount( $r['min'] ?? 0, 'The amount to reach', false );
                $rule['methods'] = [];
                $methods         = $r['methods'] ?? [];
                if ( ! is_array( $methods ) ) self::fail( 'The delivery methods must be a list.' );
                foreach ( $methods as $m ) {
                    if ( ! is_string( $m ) || ! preg_match( '/^[a-z0-9_]{1,40}(:\d{1,9})?$/', $m ) ) self::fail( 'A delivery method isn\'t right.' );
                    $rule['methods'][] = $m;
                }
                $rule['methods'] = array_values( array_unique( $rule['methods'] ) );
                break;
        }
        $out['rule'] = $rule;
        if ( $out['type'] === 'shipping' ) $out['badge'] = ! empty( $in['badge'] ) && ! Qwoo_Deals_Engine::filter_empty( $out['items'] );
        return $out;
    }

    private static function clean_gift( $g ): array {
        if ( ! is_array( $g ) ) self::fail( 'Choose the gift product.' );
        if ( array_diff( array_keys( $g ), [ 'product', 'variation', 'qty', 'percent' ] ) ) self::fail( 'The gift holds something we don\'t know.' );
        $pid = self::whole( $g['product'] ?? 0, 'The gift product', 0, PHP_INT_MAX );
        $vid = self::whole( $g['variation'] ?? 0, 'The gift\'s option', 0, PHP_INT_MAX );
        if ( $pid <= 0 ) self::fail( 'Choose the gift product.' );
        $why = self::gift_problem( $pid, $vid, 1, false );
        if ( $why !== '' ) self::fail( $why );
        $pct = array_key_exists( 'percent', $g ) && $g['percent'] !== '' && $g['percent'] !== null ? self::percent( $g['percent'], 'The gift\'s discount' ) : 100;
        return [ 'product' => $pid, 'variation' => $vid, 'qty' => self::whole( $g['qty'] ?? 1, 'How many gifts', 1, 20, 1 ), 'percent' => $pct ];
    }

    /** '' when this product can be a gift (and, with $stock, is in stock now), else why not. */
    private static function gift_problem( int $pid, int $vid, int $qty, bool $stock, int $in_cart = 0 ): string {
        $parent = wc_get_product( $pid );
        if ( ! $parent || $parent->get_status() !== 'publish' ) return 'The gift product doesn\'t exist or isn\'t published.';
        if ( $parent->is_type( 'variable' ) ) {
            if ( $vid <= 0 ) return 'The gift product has options (like size). Choose which one is the gift.';
            $p = wc_get_product( $vid );
            if ( ! $p || ! $p->is_type( 'variation' ) || $p->get_parent_id() !== $pid ) return 'The gift\'s option doesn\'t belong to the gift product.';
            foreach ( $p->get_variation_attributes() as $v ) {
                if ( (string) $v === '' ) return 'The gift\'s option leaves a choice open ("Any"). Choose an option with every choice set.';
            }
        } elseif ( $parent->is_type( 'simple' ) ) {
            if ( $vid > 0 ) return 'The gift product has no options. Remove the option.';
            $p = $parent;
        } else {
            return 'This kind of product can\'t be a gift.';
        }
        if ( class_exists( 'Qwoo_Gift_Cards' ) && Qwoo_Gift_Cards::is_gift( $parent ) ) return 'A gift card can\'t be the gift.';
        if ( class_exists( 'Qwoo_Subscriptions' ) && ( Qwoo_Subscriptions::plan( $p ) || Qwoo_Subscriptions::plan( $parent ) ) ) return 'A subscription can\'t be the gift.';
        if ( class_exists( 'Qwoo_Product_Fields' ) && get_post_meta( $pid, Qwoo_Product_Fields::META, true ) ) return 'A product with custom fields can\'t be the gift (the shopper would have nothing to fill in).';
        if ( ! $p->is_purchasable() || (float) $p->get_price() <= 0 ) return 'The gift product has no price, so it can\'t be bought or given.';
        if ( $stock ) {
            if ( ! $p->is_in_stock() ) return 'out';
            if ( $p->managing_stock() && ! $p->backorders_allowed() && (float) $p->get_stock_quantity() < $qty + $in_cart ) return 'out';
        }
        return '';
    }

    /* ---------------- saying a deal in words, and what to be careful of ---------------- */

    private static function pct( $v ): string {
        return rtrim( rtrim( number_format( (float) $v, 2, '.', '' ), '0' ), '.' ) . '%';
    }

    /** [ en, he ]: what the deal does, in one or two sentences. */
    public static function describe( array $d ): array {
        $r  = $d['rule'] ?? [];
        $m  = static fn( $v ) => self::money( (float) $v );
        $en = '';
        $he = '';
        switch ( $d['type'] ?? '' ) {
            case 'bxgy':
                $what_en = $r['reward'] === 'free' ? 'free' : ( $r['reward'] === 'percent' ? 'at ' . self::pct( $r['value'] ) . ' off' : 'with ' . $m( $r['value'] ) . ' off each' );
                $what_he = $r['reward'] === 'free' ? 'חינם' : ( $r['reward'] === 'percent' ? 'ב-' . self::pct( $r['value'] ) . ' הנחה' : 'עם ' . $m( $r['value'] ) . ' הנחה על כל אחד' );
                $from_en = ( $r['get_from'] ?? 'same' ) === 'other' ? ' from the chosen "get" items' : '';
                $from_he = ( $r['get_from'] ?? 'same' ) === 'other' ? ' מהפריטים שנבחרו לקבלה' : '';
                $en = "Buy {$r['buy']}, get {$r['get']}$from_en $what_en. The discount goes to the " . ( $r['pick'] === 'expensive' ? 'most expensive' : 'cheapest' ) . ' items.';
                $he = "קונים {$r['buy']}, מקבלים {$r['get']}$from_he $what_he. ההנחה ניתנת על הפריטים ה" . ( $r['pick'] === 'expensive' ? 'יקרים' : 'זולים' ) . ' ביותר.';
                // From the same items: "buy 5, get 1" starts at 6 in the cart (owners read it as 5; chat 47).
                if ( ( $r['get_from'] ?? 'same' ) !== 'other' ) {
                    $set = (int) $r['buy'] + (int) $r['get'];
                    $en .= " It takes $set items in the cart.";
                    $he .= " צריך $set פריטים בעגלה.";
                }
                break;
            case 'tiers':
                $parts_en = [];
                $parts_he = [];
                foreach ( (array) ( $r['steps'] ?? [] ) as $s ) {
                    $v_en = $r['kind'] === 'percent' ? self::pct( $s['value'] ) . ' off' : ( $r['kind'] === 'amount' ? $m( $s['value'] ) . ' off each' : $m( $s['value'] ) . ' each' );
                    $v_he = $r['kind'] === 'percent' ? self::pct( $s['value'] ) . ' הנחה' : ( $r['kind'] === 'amount' ? $m( $s['value'] ) . ' הנחה על כל פריט' : $m( $s['value'] ) . ' לפריט' );
                    $parts_en[] = "from {$s['from']} items: $v_en";
                    $parts_he[] = "מ-{$s['from']} פריטים: $v_he";
                }
                $en = ucfirst( implode( '; ', $parts_en ) ) . '.' . ( ( $r['count_by'] ?? 'set' ) === 'product' ? ' Each product is counted on its own.' : ' All the deal\'s items are counted together.' );
                $he = implode( '; ', $parts_he ) . '.' . ( ( $r['count_by'] ?? 'set' ) === 'product' ? ' כל מוצר נספר בנפרד.' : ' כל פריטי המבצע נספרים יחד.' );
                if ( ! empty( $r['max_units'] ) ) {
                    $en .= " Up to {$r['max_units']} items per order get the discount.";
                    $he .= " עד {$r['max_units']} פריטים בהזמנה מקבלים את ההנחה.";
                }
                break;
            case 'bundle':
                $en = "Any {$r['qty']} items for " . $m( $r['price'] ) . ' together.';
                $he = "כל {$r['qty']} פריטים ב-" . $m( $r['price'] ) . ' יחד.';
                break;
            case 'spend':
                $parts_en = [];
                $parts_he = [];
                foreach ( (array) ( $r['steps'] ?? [] ) as $s ) {
                    if ( $r['reward'] === 'gift' ) {
                        $g    = $r['gift'] ?? [];
                        $p    = wc_get_product( (int) ( $g['variation'] ?? 0 ) ?: (int) ( $g['product'] ?? 0 ) );
                        $name = $p ? wp_strip_all_tags( $p->get_name() ) : '#' . (int) ( $g['product'] ?? 0 );
                        $qty  = (int) ( $g['qty'] ?? 1 ) > 1 ? ' ×' . (int) $g['qty'] : '';
                        $free = (float) ( $g['percent'] ?? 100 ) >= 100;
                        $parts_en[] = 'spend ' . $m( $s['from'] ) . ": \"$name\"$qty is added to the cart " . ( $free ? 'for free' : 'at ' . self::pct( $g['percent'] ) . ' off' ) . ' (while it is in stock)';
                        $parts_he[] = 'קונים ב-' . $m( $s['from'] ) . ": \"$name\"$qty נוסף לעגלה " . ( $free ? 'חינם' : 'ב-' . self::pct( $g['percent'] ) . ' הנחה' ) . ' (כל עוד הוא במלאי)';
                    } else {
                        $parts_en[] = 'spend ' . $m( $s['from'] ) . ': ' . ( $r['reward'] === 'percent' ? self::pct( $s['value'] ) : $m( $s['value'] ) ) . ' off';
                        $parts_he[] = 'קונים ב-' . $m( $s['from'] ) . ': ' . ( $r['reward'] === 'percent' ? self::pct( $s['value'] ) : $m( $s['value'] ) ) . ' הנחה';
                    }
                }
                $en = ucfirst( implode( '; ', $parts_en ) ) . '.';
                $he = implode( '; ', $parts_he ) . '.';
                break;
            case 'shipping':
                $en = 'Free shipping' . ( ! empty( $r['min'] ) ? ' from ' . $m( $r['min'] ) : '' ) . ( ! empty( $r['methods'] ) ? ' (chosen delivery methods only)' : '' ) . '.';
                $he = 'משלוח חינם' . ( ! empty( $r['min'] ) ? ' מ-' . $m( $r['min'] ) : '' ) . ( ! empty( $r['methods'] ) ? ' (רק בשיטות המשלוח שנבחרו)' : '' ) . '.';
                break;
        }
        if ( in_array( $d['type'] ?? '', [ 'bxgy', 'bundle' ], true ) ) {
            if ( empty( $r['repeat'] ) ) {
                $en .= ' Once per order.';
                $he .= ' פעם אחת בהזמנה.';
            } elseif ( ! empty( $r['max_times'] ) ) {
                $en .= " Up to {$r['max_times']} times per order.";
                $he .= " עד {$r['max_times']} פעמים בהזמנה.";
            } else {
                $en .= ' Repeats as long as there are enough items.';
                $he .= ' חוזר כל עוד יש מספיק פריטים.';
            }
        }
        $all = Qwoo_Deals_Engine::filter_empty( $d['items'] ?? null );
        $en .= $all ? ' On every product.' : ' Only on the chosen items.';
        $he .= $all ? ' על כל המוצרים.' : ' רק על הפריטים שנבחרו.';
        $not_en = [ 'gift cards', 'bookings' ];
        $not_he = [ 'כרטיסי מתנה', 'תורים' ];
        if ( ! Qwoo_Deals_Engine::filter_empty( $d['exclude'] ?? null ) ) { $not_en[] = 'the items you left out'; $not_he[] = 'הפריטים שהוצאו'; }
        if ( ! empty( $d['skip_sale'] ) ) { $not_en[] = 'items on sale'; $not_he[] = 'פריטים במבצע'; }
        if ( ! empty( $d['skip_subs'] ) ) { $not_en[] = 'subscriptions'; $not_he[] = 'מנויים'; }
        if ( ! empty( $d['skip_courses'] ) ) { $not_en[] = 'courses'; $not_he[] = 'קורסים'; }
        $en .= ' Never on: ' . implode( ', ', $not_en ) . '.';
        $he .= ' לא חל על: ' . implode( ', ', $not_he ) . '.';
        $c_en = [];
        $c_he = [];
        if ( ! empty( $d['starts'] ) ) { $c_en[] = 'from ' . $d['starts']; $c_he[] = 'מ-' . $d['starts']; }
        if ( ! empty( $d['ends'] ) ) { $c_en[] = 'until ' . $d['ends']; $c_he[] = 'עד ' . $d['ends']; }
        if ( ! empty( $d['days'] ) ) {
            $names_en = [ 'Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat' ];
            $names_he = [ 'א\'', 'ב\'', 'ג\'', 'ד\'', 'ה\'', 'ו\'', 'ש\'' ];
            $c_en[]   = 'on ' . implode( ', ', array_map( static fn( $x ) => $names_en[ $x ], $d['days'] ) );
            $c_he[]   = 'בימים ' . implode( ', ', array_map( static fn( $x ) => $names_he[ $x ], $d['days'] ) );
        }
        if ( ! empty( $d['hours']['from'] ) ) { $c_en[] = "between {$d['hours']['from']} and {$d['hours']['to']}"; $c_he[] = "בין {$d['hours']['from']} ל-{$d['hours']['to']}"; }
        if ( ! empty( $d['cart_min'] ) ) { $c_en[] = 'cart of ' . $m( $d['cart_min'] ) . ' or more'; $c_he[] = 'עגלה של ' . $m( $d['cart_min'] ) . ' ומעלה'; }
        if ( ! empty( $d['cart_max'] ) ) { $c_en[] = 'cart up to ' . $m( $d['cart_max'] ); $c_he[] = 'עגלה עד ' . $m( $d['cart_max'] ); }
        if ( ! empty( $d['qty_min'] ) ) { $c_en[] = "at least {$d['qty_min']} of the deal's items"; $c_he[] = "לפחות {$d['qty_min']} מפריטי המבצע"; }
        if ( ! empty( $d['qty_max'] ) ) { $c_en[] = "at most {$d['qty_max']} of the deal's items"; $c_he[] = "לכל היותר {$d['qty_max']} מפריטי המבצע"; }
        if ( ! empty( $d['emails'] ) ) { $c_en[] = count( $d['emails'] ) . ' chosen customers, signed in'; $c_he[] = count( $d['emails'] ) . ' לקוחות שנבחרו, מחוברים לחשבון'; }
        elseif ( ! empty( $d['audience'] ) ) { $c_en[] = 'signed-in shoppers in the chosen audience'; $c_he[] = 'קונים מחוברים שנמצאים בקהל שנבחר'; }
        elseif ( ( $d['who'] ?? 'all' ) === 'signed_in' ) { $c_en[] = 'signed-in shoppers only'; $c_he[] = 'רק קונים מחוברים לחשבון'; }
        if ( ! empty( $d['first_order'] ) ) { $c_en[] = 'first order only'; $c_he[] = 'רק בהזמנה ראשונה'; }
        if ( ! empty( $d['limit_total'] ) ) { $c_en[] = "{$d['limit_total']} orders in total"; $c_he[] = "{$d['limit_total']} הזמנות בסך הכול"; }
        if ( ! empty( $d['limit_customer'] ) ) { $c_en[] = "{$d['limit_customer']} per customer"; $c_he[] = "{$d['limit_customer']} לכל לקוח"; }
        if ( $c_en ) {
            $en .= ' When: ' . implode( '; ', $c_en ) . '.';
            $he .= ' מתי: ' . implode( '; ', $c_he ) . '.';
        }
        $cp = $d['coupons'] ?? 'yes';
        $en .= $cp === 'yes' ? ' Discount codes still work, on what is left after the deal.' : ( $cp === 'no' ? ' Discount codes can\'t be used with it.' : ' A discount code in the cart turns this deal off.' );
        $he .= $cp === 'yes' ? ' קודי הנחה עדיין עובדים, על מה שנשאר אחרי המבצע.' : ( $cp === 'no' ? ' אי אפשר להשתמש איתו בקודי הנחה.' : ' קוד הנחה בעגלה מבטל את המבצע הזה.' );
        if ( ( $d['with_deals'] ?? 'exclusive' ) === 'stack' ) {
            $en .= ' Adds up with other deals on the same items.';
            $he .= ' מצטבר עם מבצעים אחרים על אותם פריטים.';
        } else {
            $en .= ' An item gets one deal only.';
            $he .= ' פריט מקבל מבצע אחד בלבד.';
        }
        return [ 'en' => trim( $en ), 'he' => trim( $he ) ];
    }

    /** How deep the discount goes on the items it touches, in percent (0 = can't say). */
    private static function depth( array $d ): float {
        $r = $d['rule'] ?? [];
        switch ( $d['type'] ?? '' ) {
            case 'bxgy':
                $share = (int) $r['get'] / max( 1, (int) $r['buy'] + (int) $r['get'] );
                if ( $r['reward'] === 'free' ) return 100 * $share;
                if ( $r['reward'] === 'percent' ) return (float) $r['value'] * $share;
                return 0;
            case 'tiers':
                return $r['kind'] === 'percent' ? (float) max( array_column( $r['steps'], 'value' ) ) : 0;
            case 'spend':
                if ( $r['reward'] === 'percent' ) return (float) max( array_column( $r['steps'], 'value' ) );
                if ( $r['reward'] === 'amount' ) return max( array_map( static fn( $s ) => 100 * $s['value'] / max( 0.01, $s['from'] ), $r['steps'] ) );
                return 0;
        }
        return 0;
    }

    /** [ [ code, en, he ] ]: things worth a second look before this deal goes live. Never stops a save. */
    public static function warnings( array $d ): array {
        $w     = [];
        $r     = $d['rule'] ?? [];
        $depth = self::depth( $d );
        $open  = empty( $d['ends'] ) && empty( $d['limit_total'] );
        $add   = static function ( string $code, string $en, string $he ) use ( &$w ) { $w[] = [ 'code' => $code, 'en' => $en, 'he' => $he ]; };
        if ( $depth >= 100 ) $add( 'all_free', 'This takes 100% off: the items are given away.', 'המבצע מוריד 100%: הפריטים ניתנים חינם.' );
        elseif ( $depth >= 50 && $open ) $add( 'big_open', 'A big discount with no end date and no limit. Consider adding one.', 'הנחה גדולה בלי תאריך סיום ובלי הגבלה. כדאי לשקול להוסיף.' );
        if ( ( $d['type'] ?? '' ) === 'bxgy' && $r['reward'] === 'free' && $open && empty( $r['max_times'] ) && ! empty( $r['repeat'] ) ) $add( 'free_open', 'Free items with no end date, no limit and no cap per order.', 'פריטים חינם בלי תאריך סיום, בלי הגבלה ובלי תקרה להזמנה.' );
        if ( ( $r['pick'] ?? '' ) === 'expensive' ) $add( 'expensive', 'The most expensive items get the discount. Most stores give it to the cheapest.', 'ההנחה ניתנת על הפריטים היקרים ביותר. ברוב החנויות היא ניתנת על הזולים.' );
        if ( ( $d['with_deals'] ?? '' ) === 'stack' ) $add( 'stack', 'This deal adds up with other deals on the same items.', 'המבצע מצטבר עם מבצעים אחרים על אותם פריטים.' );
        if ( ( $d['coupons'] ?? 'yes' ) === 'yes' && $depth >= 30 ) $add( 'codes', 'Discount codes work on top of this deal. To stop that, change "Discount codes".', 'קודי הנחה עובדים בנוסף למבצע. כדי למנוע זאת, שנו את "קודי הנחה".' );
        if ( ( $d['type'] ?? '' ) === 'tiers' && $r['kind'] === 'price' ) $add( 'price_each', 'A fixed price for each item applies to every item in the deal, cheap or expensive.', 'מחיר קבוע לפריט חל על כל פריט במבצע, זול או יקר.' );
        if ( ( $d['type'] ?? '' ) === 'spend' && $r['reward'] === 'gift' && empty( $d['limit_customer'] ) && $open ) $add( 'gift_open', 'A gift with no end date and no limit. Each order that reaches the amount gets one.', 'מתנה בלי תאריך סיום ובלי הגבלה. כל הזמנה שמגיעה לסכום מקבלת אחת.' );
        if ( ! empty( $d['first_order'] ) || ! empty( $d['limit_customer'] ) ) $add( 'sign_in', 'Shoppers are recognised by their account, and by their email when they place the order.', 'קונים מזוהים לפי החשבון שלהם, ולפי האימייל כשהם מבצעים את ההזמנה.' );
        return $w;
    }

    /** live | off | scheduled | ended | used_up */
    public static function state( array $d ): string {
        if ( empty( $d['on'] ) ) return 'off';
        $tz  = wp_timezone();
        $now = time();
        if ( ! empty( $d['ends'] ) ) {
            $e = DateTime::createFromFormat( '!Y-m-d H:i', $d['ends'], $tz );
            if ( $e && $now >= $e->getTimestamp() + 60 ) return 'ended';
        }
        if ( ! empty( $d['limit_total'] ) && ( self::counts()['used'][ (int) $d['id'] ] ?? 0 ) >= (int) $d['limit_total'] ) return 'used_up';
        if ( ! empty( $d['starts'] ) ) {
            $s = DateTime::createFromFormat( '!Y-m-d H:i', $d['starts'], $tz );
            if ( $s && $now < $s->getTimestamp() ) return 'scheduled';
        }
        return 'live';
    }

    /* ================================================================
       Counting uses
       ================================================================ */

    public static function table(): string {
        global $wpdb;
        return $wpdb->prefix . 'qwoo_deal_uses';
    }

    /** Called by qwoo_maybe_install_push_table (QWOO_PUSH_DB_VERSION 12). */
    public static function install_tables() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $t       = self::table();
        $charset = $wpdb->get_charset_collate();
        dbDelta( "CREATE TABLE $t (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        deal_id BIGINT UNSIGNED NOT NULL,
        order_id BIGINT UNSIGNED NOT NULL,
        user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
        email VARCHAR(190) NOT NULL DEFAULT '',
        amount DECIMAL(14,4) NOT NULL DEFAULT 0,
        total DECIMAL(14,4) NOT NULL DEFAULT 0,
        state VARCHAR(8) NOT NULL DEFAULT 'held',
        created_at DATETIME NOT NULL,
        PRIMARY KEY  (id),
        KEY deal_state (deal_id, state),
        KEY order_id (order_id),
        KEY email (email)
        ) $charset;" );
    }

    private static function fresh(): string {
        return gmdate( 'Y-m-d H:i:s', time() - self::HOLD_MIN * MINUTE_IN_SECONDS );
    }

    /** [ used [ deal => n ], mine [ deal => n ] ] for this shopper: paid orders, and orders placed in the last hour. */
    private static function counts(): array {
        if ( self::$counts !== null ) return self::$counts;
        global $wpdb;
        $t    = self::table();
        $used = [];
        $mine = [];
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT deal_id, COUNT(*) AS n FROM $t WHERE state = 'done' OR ( state = 'held' AND created_at >= %s ) GROUP BY deal_id", self::fresh() ), ARRAY_A );
        foreach ( (array) $rows as $r ) $used[ (int) $r['deal_id'] ] = (int) $r['n'];
        [ $user, $email ] = self::shopper();
        if ( $user > 0 || $email !== '' ) {
            $rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT deal_id, COUNT(*) AS n FROM $t WHERE ( state = 'done' OR ( state = 'held' AND created_at >= %s ) ) AND ( ( user_id > 0 AND user_id = %d ) OR ( email <> '' AND email = %s ) ) GROUP BY deal_id",
                self::fresh(), $user, $email ), ARRAY_A );
            foreach ( (array) $rows as $r ) $mine[ (int) $r['deal_id'] ] = (int) $r['n'];
        }
        return self::$counts = [ 'used' => $used, 'mine' => $mine ];
    }

    /** [ account id, email ] of the shopper as far as we know them now. */
    private static function shopper(): array {
        $user  = (int) get_current_user_id();
        $email = '';
        if ( $user > 0 ) {
            $u     = get_userdata( $user );
            $email = $u ? strtolower( (string) $u->user_email ) : '';
        }
        return [ $user, $email ];
    }

    private static function paid_before( int $user, string $email, int $not_order = 0 ): bool {
        $key = $user . '|' . $email . '|' . $not_order;
        if ( isset( self::$first[ $key ] ) ) return self::$first[ $key ];
        $had  = false;
        $base = [ 'status' => [ 'wc-processing', 'wc-completed', 'wc-on-hold' ], 'limit' => 2, 'return' => 'ids', 'type' => 'shop_order' ];
        foreach ( array_filter( [ $user > 0 ? [ 'customer_id' => $user ] : null, $email !== '' ? [ 'billing_email' => $email ] : null ] ) as $by ) {
            $ids = array_diff( array_map( 'intval', (array) wc_get_orders( $base + $by ) ), [ $not_order ] );
            if ( $ids ) {
                $had = true;
                break;
            }
        }
        return self::$first[ $key ] = $had;
    }

    /* ================================================================
       The cart
       ================================================================ */

    private static function product_facts( int $pid ): array {
        if ( isset( self::$facts[ $pid ] ) ) return self::$facts[ $pid ];
        $cats = array_map( 'intval', (array) wc_get_product_term_ids( $pid, 'product_cat' ) );
        $with = $cats;
        foreach ( $cats as $c ) $with = array_merge( $with, array_map( 'intval', (array) get_ancestors( $c, 'product_cat', 'taxonomy' ) ) );
        $attrs  = [];
        $parent = wc_get_product( $pid );
        if ( $parent ) {
            foreach ( $parent->get_attributes() as $a ) {
                if ( $a instanceof WC_Product_Attribute && $a->is_taxonomy() ) $attrs[ $a->get_name() ] = array_map( 'intval', (array) $a->get_options() );
            }
        }
        return self::$facts[ $pid ] = [
            'cats'     => array_values( array_unique( $with ) ),
            'tags'     => array_map( 'intval', (array) wc_get_product_term_ids( $pid, 'product_tag' ) ),
            'attrs'    => $attrs,
            'giftcard' => class_exists( 'Qwoo_Gift_Cards' ) && $parent && Qwoo_Gift_Cards::is_gift( $parent ),
            'course'   => (bool) get_post_meta( $pid, '_qwoo_course', false ),
            'sub'      => class_exists( 'Qwoo_Subscriptions' ) && $parent && Qwoo_Subscriptions::is_sub_product( $parent ),
        ];
    }

    /** The cart as the engine reads it: whole numbers, and what each line is. */
    public static function lines( WC_Cart $cart ): array {
        $dp    = self::dp();
        $lines = [];
        foreach ( $cart->get_cart() as $key => $item ) {
            $p = $item['data'] ?? null;
            if ( ! $p instanceof WC_Product ) continue;
            $pid   = (int) ( $item['product_id'] ?? 0 );
            $vid   = (int) ( $item['variation_id'] ?? 0 );
            $qty   = $item['quantity'] ?? 0;
            $whole = is_numeric( $qty ) && (float) $qty == floor( (float) $qty ) && (float) $qty >= 1 && (float) $qty <= Qwoo_Deals_Engine::MAX_QTY;
            $price = (float) $p->get_price();
            $unit  = 0;
            if ( $whole && is_finite( $price ) && $price > 0 ) {
                // The line as WooCommerce counts it (price × quantity, in cents), rounded down, then per unit rounded down.
                $line = floor( round( $price * (int) $qty * ( 10 ** $dp ), 4 ) );
                $unit = $line > 0 && $line / (int) $qty <= Qwoo_Deals_Engine::MAX_UNIT ? intdiv( (int) $line, (int) $qty ) : 0;
            }
            $f     = self::product_facts( $pid );
            $attrs = $f['attrs'];
            // A variation counts only the value that was chosen, not every value the product comes in.
            foreach ( (array) ( $item['variation'] ?? [] ) as $name => $slug ) {
                $tax = substr( (string) $name, 0, 10 ) === 'attribute_' ? substr( (string) $name, 10 ) : (string) $name;
                if ( strpos( $tax, 'pa_' ) !== 0 ) continue;
                $term = (string) $slug !== '' ? get_term_by( 'slug', (string) $slug, $tax ) : null;
                $attrs[ $tax ] = $term ? [ (int) $term->term_id ] : [];
            }
            $lines[] = [
                'key'       => (string) $key,
                'product'   => $pid,
                'variation' => $vid,
                'qty'       => $whole ? (int) $qty : 0,
                'unit'      => $unit,
                'cats'      => $f['cats'],
                'tags'      => $f['tags'],
                'attrs'     => $attrs,
                'sale'      => (bool) $p->is_on_sale(),
                'giftcard'  => $f['giftcard'] || ! empty( $item['qwoo_gift'] ),
                'booking'   => ! empty( $item['qwoo_booking'] ),
                'sub'       => isset( $item['qwoo_sub_base'] ) || ( class_exists( 'Qwoo_Subscriptions' ) && Qwoo_Subscriptions::plan( $p ) ) || ( $vid === 0 && $f['sub'] ),
                'course'    => $f['course'] || ( $vid > 0 && get_post_meta( $vid, '_qwoo_course', false ) ),
                'gift_of'   => (int) ( $item[ self::GIFT ] ?? 0 ),
            ];
        }
        return $lines;
    }

    /** The facts the engine's gate needs about now and this shopper. */
    public static function ctx( bool $has_coupon, array $deals ): array {
        [ $user, $email ] = self::shopper();
        $need_first = false;
        foreach ( $deals as $d ) if ( ! empty( $d['first_order'] ) ) $need_first = true;
        $session = function_exists( 'WC' ) && WC()->session ? WC()->session : null;
        return [
            'dp'          => self::dp(),
            'now'         => time(),
            'tz'          => wp_timezone(),
            'user'        => $user,
            'email'       => $email,
            'first'       => $need_first && $user > 0 ? ! self::paid_before( $user, $email ) : null,
            'in_audience' => static function ( string $id ) use ( $user, $email ): bool {
                if ( $user <= 0 || ! class_exists( 'Qwoo_Personalization' ) || ! Qwoo_Personalization::plan_allows() ) return false;
                // By what the account bought and is (orders, subscriber…); never by what a browser says about itself.
                return (bool) Qwoo_Personalization::matches( [ 'customer_id' => $user, 'signals' => [] ], $id, $email );
            },
            'used'        => self::counts()['used'],
            'mine'        => self::counts()['mine'],
            'has_coupon'  => $has_coupon,
            'blocked'     => $session ? (array) $session->get( self::BLOCKED, [] ) : [],
        ];
    }

    private static function live_deals(): array {
        return array_filter( self::all(), static fn( $d ) => ! empty( $d['on'] ) );
    }

    /** Before every calculation of the cart: work the deals out again from the cart itself. */
    public static function before_totals( $cart ) {
        if ( self::$busy || ! $cart instanceof WC_Cart ) return;
        self::$busy   = true;
        self::$actual = [];
        try {
            self::$R = self::work( $cart );
        } catch ( Throwable $e ) {
            // Anything unexpected: no deal at all. Never a guess.
            error_log( 'Qwoo_Deals: ' . $e->getMessage() . ' @ ' . basename( $e->getFile() ) . ':' . $e->getLine() );
            self::$R = [ 'deals' => [], 'hints' => [], 'skipped' => [] ];
            self::set_codes( $cart, self::real_codes( $cart ), [] );
        }
        self::$busy = false;
    }

    private static function set_codes( WC_Cart $cart, array $real, array $deal_ids ): void {
        $codes = $real;
        foreach ( $deal_ids as $id ) $codes[] = self::code( (int) $id );
        $cart->set_applied_coupons( array_values( array_unique( $codes ) ) );
    }

    private static function work( WC_Cart $cart ): array {
        $deals = self::live_deals();
        $real  = self::real_codes( $cart );
        $R     = [ 'deals' => [], 'hints' => [], 'skipped' => [] ];
        if ( ! $deals ) {
            self::sync_gifts( $cart, [], $R );
            self::set_codes( $cart, $real, [] );
            return $R;
        }
        for ( $i = 0; $i < 5; $i++ ) {
            $R = Qwoo_Deals_Engine::run( $deals, self::lines( $cart ), self::ctx( (bool) $real, $deals ) );
            // A deal that doesn't go with discount codes wins: the codes come off, and everything is worked out again.
            if ( $real ) {
                $strict = null;
                foreach ( $R['deals'] as $id => $x ) {
                    if ( ( $deals[ $id ]['coupons'] ?? 'yes' ) === 'no' ) $strict = $deals[ $id ];
                }
                if ( $strict ) {
                    foreach ( $real as $code ) {
                        self::$notes[] = sprintf( self::l( 'The code %1$s can\'t be used together with "%2$s", so it was taken off.', 'אי אפשר להשתמש בקוד %1$s יחד עם "%2$s", ולכן הוא הוסר.' ), strtoupper( $code ), $strict['label'] );
                    }
                    $real = [];
                    continue;
                }
            }
            if ( ! self::sync_gifts( $cart, $deals, $R ) ) break;
        }
        // If the gifts still hadn't settled, the last answer is for a cart that changed since: work it out once more, no more changes.
        if ( $i >= 5 ) $R = Qwoo_Deals_Engine::run( $deals, self::lines( $cart ), self::ctx( (bool) $real, $deals ) );
        // Only deals that do something go on the cart.
        foreach ( $R['deals'] as $id => $x ) {
            if ( $x['amount'] <= 0 && ! $x['shipping'] ) unset( $R['deals'][ $id ] );
        }
        self::set_codes( $cart, $real, array_keys( $R['deals'] ) );
        return $R;
    }

    /** Adds the gift lines the deals earned, removes the ones they no longer do. True when the cart changed. */
    private static function sync_gifts( WC_Cart $cart, array $deals, array $R ): bool {
        $want = [];
        foreach ( $R['deals'] as $id => $x ) {
            $g = $deals[ $id ]['rule']['gift'] ?? null;
            if ( ! empty( $x['gift'] ) && is_array( $g ) ) $want[ (int) $id ] = $g;
        }
        $session  = WC()->session;
        $declined = $session ? array_filter( (array) $session->get( self::DECLINED, [] ) ) : [];
        $changed  = false;
        $have     = [];
        foreach ( $cart->cart_contents as $key => $item ) {
            $id = (int) ( $item[ self::GIFT ] ?? 0 );
            if ( $id <= 0 ) continue;
            $g  = $want[ $id ] ?? null;
            $ok = $g && empty( $have[ $id ] ) && (int) $item['product_id'] === (int) $g['product'] && (int) $item['variation_id'] === (int) $g['variation'];
            if ( $ok ) {
                $others = self::qty_elsewhere( $cart, $item, $key );
                $ok     = self::gift_problem( (int) $g['product'], (int) $g['variation'], (int) $g['qty'], true, $others ) === '';
            }
            if ( ! $ok ) {
                unset( $cart->cart_contents[ $key ] );
                $changed = true;
                continue;
            }
            $have[ $id ] = true;
            if ( (float) $item['quantity'] != (int) $g['qty'] ) {
                $cart->cart_contents[ $key ]['quantity'] = (int) $g['qty'];
                $changed = true;
            }
        }
        foreach ( $want as $id => $g ) {
            if ( ! empty( $have[ $id ] ) || ! empty( $declined[ $id ] ) ) continue;
            $pid     = (int) $g['product'];
            $vid     = (int) $g['variation'];
            $product = wc_get_product( $vid ?: $pid );
            if ( ! $product ) continue;
            $others = 0;
            foreach ( $cart->cart_contents as $item ) {
                if ( (int) $item['product_id'] === $pid && (int) $item['variation_id'] === $vid ) $others += (int) $item['quantity'];
            }
            if ( self::gift_problem( $pid, $vid, (int) $g['qty'], true, $others ) !== '' ) continue;
            $variation = $vid ? (array) $product->get_variation_attributes() : [];
            $data      = [ self::GIFT => $id ];
            $key       = $cart->generate_cart_id( $pid, $vid, $variation, $data );
            $cart->cart_contents[ $key ] = array_merge( $data, [
                'key'          => $key,
                'product_id'   => $pid,
                'variation_id' => $vid,
                'variation'    => $variation,
                'quantity'     => (int) $g['qty'],
                'data'         => $product,
                'data_hash'    => wc_get_cart_item_data_hash( $product ),
            ] );
            $changed = true;
        }
        // A gift the shopper took out is offered again once they earn it anew.
        if ( $session && $declined && array_diff_key( $declined, $want ) ) $session->set( self::DECLINED, array_intersect_key( $declined, $want ) );
        return $changed;
    }

    private static function qty_elsewhere( WC_Cart $cart, array $item, string $not_key ): int {
        $n = 0;
        foreach ( $cart->cart_contents as $key => $other ) {
            if ( $key !== $not_key && (int) $other['product_id'] === (int) $item['product_id'] && (int) $other['variation_id'] === (int) $item['variation_id'] ) $n += (int) $other['quantity'];
        }
        return $n;
    }

    public static function on_line_removed( $key, $cart ) {
        if ( self::$busy || ! $cart instanceof WC_Cart ) return;
        $id = (int) ( $cart->cart_contents[ $key ][ self::GIFT ] ?? 0 );
        if ( $id <= 0 || ! WC()->session ) return;
        $declined        = (array) WC()->session->get( self::DECLINED, [] );
        $declined[ $id ] = 1;
        WC()->session->set( self::DECLINED, $declined );
    }

    public static function forget() {
        if ( ! function_exists( 'WC' ) || ! WC()->session ) return;
        WC()->session->set( self::BLOCKED, null );
        WC()->session->set( self::DECLINED, null );
    }

    /** A gift's quantity is the deal's, not the shopper's. */
    public static function gift_qty_locked( $editable, $product = null, $cart_item = null ) {
        return is_array( $cart_item ) && ! empty( $cart_item[ self::GIFT ] ) ? false : $editable;
    }

    /** The engine's answer for the cart of this request (worked out now when nothing asked yet). */
    private static function result(): array {
        if ( self::$R === null && ! self::$busy && function_exists( 'WC' ) && WC()->cart instanceof WC_Cart && ! WC()->cart->is_empty() ) self::before_totals( WC()->cart );
        return self::$R ?? [ 'deals' => [], 'hints' => [], 'skipped' => [] ];
    }

    /* ---------------- the deal as a coupon WooCommerce never saved ---------------- */

    public static function coupon_types( $types ) {
        $types            = is_array( $types ) ? $types : [];
        $types[ self::TYPE ] = 'Deal';
        return $types;
    }

    public static function coupon_data( $data, $code, $coupon = null ) {
        $id = self::code_id( $code );
        if ( ! $id || ! self::get( $id ) ) return $data;
        return [
            'discount_type'  => self::TYPE,
            'amount'         => 0,
            'individual_use' => false,
            'free_shipping'  => false,
            'description'    => (string) self::get( $id )['label'],
        ];
    }

    /** A deal's code is good only while the engine says the deal applies. Nobody can type one in. */
    public static function coupon_valid( $valid, $coupon ) {
        if ( ! $coupon instanceof WC_Coupon ) return $valid;
        $id = self::code_id( $coupon->get_code() );
        $R  = self::result();
        if ( $id ) return isset( $R['deals'][ $id ] );
        // A real code, while a deal that doesn't go with codes is on the cart.
        foreach ( $R['deals'] as $did => $x ) {
            $deal = self::get( (int) $did );
            if ( $deal && ( $deal['coupons'] ?? 'yes' ) === 'no' ) {
                throw new Exception( esc_html( sprintf( self::l( 'Discount codes can\'t be used together with "%s".', 'אי אפשר להשתמש בקודי הנחה יחד עם "%s".' ), $deal['label'] ) ), 0 );
            }
        }
        return $valid;
    }

    public static function coupon_for_product( $valid, $product, $coupon, $values ) {
        if ( ! $coupon instanceof WC_Coupon ) return $valid;
        $id = self::code_id( $coupon->get_code() );
        if ( ! $id ) return $valid;
        $key = is_array( $values ) ? (string) ( $values['key'] ?? '' ) : '';
        return $key !== '' && ! empty( self::result()['deals'][ $id ]['lines'][ $key ] );
    }

    /** What one unit of the line gets from this deal; WooCommerce multiplies by the quantity and never goes over what the line still costs. */
    public static function coupon_amount( $discount, $discounting_amount, $cart_item, $single, $coupon ) {
        if ( ! $coupon instanceof WC_Coupon ) return $discount;
        $id = self::code_id( $coupon->get_code() );
        if ( ! $id ) return $discount;
        $key   = is_array( $cart_item ) ? (string) ( $cart_item['key'] ?? '' ) : '';
        $qty   = is_array( $cart_item ) ? (float) ( $cart_item['quantity'] ?? 0 ) : 0;
        $cents = $key !== '' ? (int) ( self::result()['deals'][ $id ]['lines'][ $key ] ?? 0 ) : 0;
        if ( $cents <= 0 || $qty <= 0 ) return 0;
        return $cents / $qty / ( 10 ** self::dp() );
    }

    /** The final cents per line: never more than the engine said, never more than WooCommerce allowed. */
    public static function coupon_lines( $discounts, $coupon ) {
        if ( ! $coupon instanceof WC_Coupon ) return $discounts;
        $id = self::code_id( $coupon->get_code() );
        if ( ! $id ) return $discounts;
        $said = self::result()['deals'][ $id ]['lines'] ?? [];
        $out  = [];
        foreach ( (array) $discounts as $key => $cents ) {
            $out[ $key ] = max( 0, (int) min( floor( (float) $cents + 0.5 ), (int) ( $said[ $key ] ?? 0 ) ) );
        }
        self::$actual[ $coupon->get_code() ] = array_filter( $out );
        return $out;
    }

    /** With a deal on the cart, every discount works on what is left of a line after the one before it. */
    public static function sequential( $value ) {
        return self::$R !== null && ! empty( self::$R['deals'] ) ? 'yes' : $value;
    }

    /* ---------------- free shipping ---------------- */

    private static function shipping_deals(): array {
        $out = [];
        foreach ( ( self::$R['deals'] ?? [] ) as $id => $x ) {
            if ( ! empty( $x['shipping'] ) && self::get( (int) $id ) ) $out[ (int) $id ] = $x;
        }
        return $out;
    }

    /** The rates are kept per package: the package says which shipping deals made them. */
    public static function packages( $packages ) {
        $mark = [];
        foreach ( self::shipping_deals() as $id => $x ) $mark[] = $id . ':' . implode( ',', $x['methods'] );
        if ( ! is_array( $packages ) ) return $packages;
        foreach ( $packages as $i => $package ) {
            if ( is_array( $package ) ) $packages[ $i ]['qwoo_deals'] = implode( '|', $mark );
        }
        return $packages;
    }

    public static function package_rates( $rates, $package ) {
        if ( ! is_array( $rates ) || ! $rates ) return $rates;
        foreach ( self::shipping_deals() as $id => $x ) {
            $deal = self::get( $id );
            foreach ( $rates as $rate ) {
                if ( ! $rate instanceof WC_Shipping_Rate ) continue;
                if ( $x['methods'] && ! in_array( $rate->get_method_id(), $x['methods'], true ) && ! in_array( $rate->get_method_id() . ':' . $rate->get_instance_id(), $x['methods'], true ) ) continue;
                if ( (float) $rate->get_cost() <= 0 ) continue;
                $rate->set_cost( 0 );
                $rate->set_taxes( [] );
                $rate->add_meta_data( 'qwoo_deal', (string) $deal['label'] );
            }
        }
        return $rates;
    }

    /* ---------------- Store API ---------------- */

    public static function register_store_api() {
        if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) return;
        foreach ( [ CartSchema::IDENTIFIER => 'cart_ext', CartItemSchema::IDENTIFIER => 'cart_item_ext', ProductSchema::IDENTIFIER => 'product_ext' ] as $endpoint => $fn ) {
            woocommerce_store_api_register_endpoint_data( [
                'endpoint'        => $endpoint,
                'namespace'       => 'qwoo_deals',
                'data_callback'   => [ __CLASS__, $fn ],
                'schema_callback' => static fn() => [],
            ] );
        }
    }

    private static function minor( float $v ): string {
        return (string) (int) round( $v * ( 10 ** self::dp() ) );
    }

    /** { applied: [ { id, code, label, amount, tax, shipping, gift, lines } ], total, total_tax, hints: [ { id, label, text } ], notes } */
    public static function cart_ext(): array {
        $out = [ 'applied' => [], 'total' => '0', 'total_tax' => '0', 'hints' => [], 'notes' => array_values( array_unique( self::$notes ) ), 'prefix' => self::PREFIX ];
        $cart = function_exists( 'WC' ) ? WC()->cart : null;
        if ( ! $cart instanceof WC_Cart ) return $out;
        $R   = self::result();
        $sum = 0.0;
        $tax = 0.0;
        foreach ( $R['deals'] as $id => $x ) {
            $deal = self::get( (int) $id );
            $code = self::code( (int) $id );
            if ( ! $deal || ! in_array( $code, (array) $cart->get_applied_coupons(), true ) ) continue;
            $a = (float) $cart->get_coupon_discount_amount( $code, true );
            $t = (float) $cart->get_coupon_discount_tax_amount( $code );
            if ( $a + $t <= 0 && empty( $x['shipping'] ) ) continue;
            $sum += $a;
            $tax += $t;
            $out['applied'][] = [
                'id'       => (int) $id,
                'code'     => $code,
                'label'    => (string) $deal['label'],
                'amount'   => self::minor( $a ),
                'tax'      => self::minor( $t ),
                'shipping' => ! empty( $x['shipping'] ),
                'gift'     => ! empty( $x['gift'] ),
                'lines'    => array_map( 'strval', array_keys( self::$actual[ $code ] ?? $x['lines'] ) ),
            ];
        }
        $out['total']     = self::minor( $sum );
        $out['total_tax'] = self::minor( $tax );
        foreach ( $R['hints'] as $h ) {
            $deal = self::get( (int) $h['id'] );
            if ( ! $deal ) continue;
            $need = (int) $h['need'];
            if ( $need <= 0 ) continue;
            if ( $h['kind'] === 'amount' ) {
                $text = sprintf( self::l( 'Add %1$s more to get: %2$s', 'עוד %1$s ומקבלים: %2$s' ), self::money( self::from_cents( $need ) ), $deal['label'] );
            } elseif ( $need === 1 ) {
                $text = sprintf( self::l( 'Add 1 more to get: %s', 'עוד פריט אחד ומקבלים: %s' ), $deal['label'] );
            } else {
                $text = sprintf( self::l( 'Add %1$d more to get: %2$s', 'עוד %1$d פריטים ומקבלים: %2$s' ), $need, $deal['label'] );
            }
            $out['hints'][] = [ 'id' => (int) $h['id'], 'label' => (string) $deal['label'], 'text' => $text ];
        }
        $out['hints'] = array_slice( $out['hints'], 0, 3 );
        return $out;
    }

    /** { deals: [ { id, label, amount } ], gift } for a cart line. */
    public static function cart_item_ext( $item ): array {
        $key = is_array( $item ) ? (string) ( $item['key'] ?? '' ) : '';
        if ( $key === '' ) return [];
        $R     = self::result();
        $deals = [];
        foreach ( $R['deals'] as $id => $x ) {
            $cents = (int) ( ( self::$actual[ self::code( (int) $id ) ] ?? $x['lines'] )[ $key ] ?? 0 );
            $deal  = self::get( (int) $id );
            if ( $cents > 0 && $deal ) $deals[] = [ 'id' => (int) $id, 'label' => (string) $deal['label'], 'amount' => (string) $cents ];
        }
        $gift = (int) ( $item[ self::GIFT ] ?? 0 );
        if ( ! $deals && ! $gift ) return [];
        return [ 'deals' => $deals, 'gift' => $gift > 0 ];
    }

    /** The deals a product page or card may name: live now, for everyone, with a badge. */
    private static $badge_list = null;

    private static function badge_deals(): array {
        if ( self::$badge_list !== null ) return self::$badge_list;
        $list = [];
        $ctx  = [ 'now' => time(), 'tz' => wp_timezone(), 'user' => 0, 'used' => self::live_deals() ? self::counts()['used'] : [] ];
        foreach ( self::live_deals() as $d ) {
            if ( empty( $d['badge'] ) || $d['who'] !== 'all' || $d['emails'] || $d['audience'] !== '' || $d['first_order'] ) continue;
            if ( Qwoo_Deals_Engine::gate( $d, $ctx ) !== '' ) continue;
            $list[] = $d;
        }
        usort( $list, static fn( $a, $b ) => [ $a['priority'], $a['id'] ] <=> [ $b['priority'], $b['id'] ] );
        return self::$badge_list = $list;
    }

    /** { badge, badges } for a product (cards, the product page). */
    public static function product_ext( $product ): array {
        if ( ! $product instanceof WC_Product || ! self::badge_deals() ) return [];
        $pid = $product->get_parent_id() ?: $product->get_id();
        $f   = self::product_facts( $pid );
        $line = [
            'ok' => true, 'key' => 'p', 'product' => $pid, 'variation' => $product->get_parent_id() ? $product->get_id() : 0,
            'cats' => $f['cats'], 'tags' => $f['tags'], 'attrs' => $f['attrs'], 'sale' => (bool) $product->is_on_sale(),
            'giftcard' => $f['giftcard'], 'booking' => false, 'sub' => $f['sub'], 'course' => $f['course'], 'gift_of' => 0,
        ];
        $variations = $product->is_type( 'variable' ) ? array_map( 'intval', (array) $product->get_children() ) : [];
        $badges     = [];
        foreach ( self::badge_deals() as $d ) {
            $hit = Qwoo_Deals_Engine::eligible( $line, $d, $d['items'] );
            // A deal on chosen options of this product names the product too.
            if ( ! $hit && $variations && array_intersect( $variations, (array) $d['items']['variations'] ) ) {
                $hit = Qwoo_Deals_Engine::eligible( $line, $d, null );
            }
            if ( $hit ) $badges[] = [ 'id' => (int) $d['id'], 'label' => (string) $d['label'] ];
        }
        return $badges ? [ 'badge' => $badges[0]['label'], 'badges' => array_slice( $badges, 0, 3 ) ] : [];
    }

    /* ================================================================
       Orders
       ================================================================ */

    public static function order_code( $item, $code, $coupon, $order ) {
        $id   = self::code_id( $code );
        $deal = $id ? self::get( $id ) : null;
        if ( ! $deal || ! $item instanceof WC_Order_Item_Coupon ) return;
        $x = self::result()['deals'][ $id ] ?? [];
        $item->add_meta_data( self::CODE_META, [ 'id' => $id, 'name' => (string) $deal['name'], 'label' => (string) $deal['label'], 'type' => (string) $deal['type'], 'shipping' => ! empty( $x['shipping'] ) ], true );
    }

    public static function order_line( $item, $cart_item_key, $values, $order ) {
        if ( ! $item instanceof WC_Order_Item_Product ) return;
        $R    = self::result();
        $rows = [];
        foreach ( $R['deals'] as $id => $x ) {
            $cents = (int) ( ( self::$actual[ self::code( (int) $id ) ] ?? $x['lines'] )[ (string) $cart_item_key ] ?? 0 );
            $deal  = self::get( (int) $id );
            if ( $cents > 0 && $deal ) $rows[] = [ 'id' => (int) $id, 'label' => (string) $deal['label'], 'amount' => self::from_cents( $cents ) ];
        }
        if ( ! empty( $values[ self::GIFT ] ) ) $item->add_meta_data( self::GIFT_META, (int) $values[ self::GIFT ], true );
        if ( ! $rows ) return;
        $item->add_meta_data( self::LINE_META, $rows, true );
        $item->add_meta_data( self::l( 'Deal', 'מבצע' ), implode( ', ', array_column( $rows, 'label' ) ), true );
    }

    public static function hidden_meta( $keys ) {
        return array_merge( (array) $keys, [ self::LINE_META, self::GIFT_META, self::CODE_META ] );
    }

    public static function formatted_meta( $meta, $item ) {
        return array_filter( (array) $meta, static fn( $m ) => ! in_array( $m->key ?? '', [ self::LINE_META, self::GIFT_META, self::CODE_META ], true ) );
    }

    /** The deals an order got: [ [ id, name, label, amount (with tax), shipping, code ] ]. */
    public static function for_order( $order ): array {
        if ( ! $order instanceof WC_Abstract_Order ) return [];
        $out = [];
        foreach ( $order->get_items( 'coupon' ) as $item ) {
            $id = self::code_id( $item->get_code() );
            if ( ! $id ) continue;
            $m    = $item->get_meta( self::CODE_META );
            $deal = self::get( $id );
            $out[] = [
                'id'       => $id,
                'code'     => $item->get_code(),
                'name'     => (string) ( $m['name'] ?? $deal['name'] ?? '' ),
                'label'    => (string) ( $m['label'] ?? $deal['label'] ?? self::l( 'Deal', 'מבצע' ) ),
                'amount'   => round( (float) $item->get_discount() + (float) $item->get_discount_tax(), self::dp() ),
                'net'      => (float) $item->get_discount(),
                'shipping' => ! empty( $m['shipping'] ),
            ];
        }
        return $out;
    }

    /**
     * The storefront's order answer (thank-you page; the Store API order has no place for extra data): adds
     * qwoo_deals: [ { code, label, amount (minor units, with tax), shipping } ]. The route has checked the order key.
     */
    public static function store_order_answer( $response, $handler, $request ) {
        if ( ! $response instanceof WP_REST_Response || $response->get_status() !== 200 || ! $request instanceof WP_REST_Request ) return $response;
        if ( $request->get_method() !== 'GET' || ! preg_match( '#^/wc/store/v1/order/(\d+)$#', (string) $request->get_route(), $m ) ) return $response;
        $data = $response->get_data();
        if ( ! is_array( $data ) || (int) ( $data['id'] ?? 0 ) !== (int) $m[1] ) return $response;
        $order = wc_get_order( (int) $m[1] );
        if ( ! $order ) return $response;
        $data['qwoo_deals'] = array_map( static fn( $d ) => [ 'code' => $d['code'], 'label' => $d['label'], 'amount' => self::minor( (float) $d['amount'] ), 'shipping' => $d['shipping'] ], self::for_order( $order ) );
        $response->set_data( $data );
        return $response;
    }

    /** Emails and order pages: a row for each deal instead of one "Discount", and the codes' part apart. */
    public static function order_item_totals( $rows, $order, $tax_display = '' ) {
        $deals = self::for_order( $order );
        if ( ! $deals || ! is_array( $rows ) ) return $rows;
        $incl  = ( $tax_display ?: get_option( 'woocommerce_tax_display_cart' ) ) === 'incl';
        $mine  = [];
        $spent = 0.0;
        foreach ( $deals as $n => $d ) {
            $amount = $incl ? $d['amount'] : $d['net'];
            $spent += $amount;
            if ( $amount > 0 ) $mine[ 'qwoo_deal_' . $n ] = [ 'label' => $d['label'] . ':', 'value' => '-' . wc_price( $amount, [ 'currency' => $order->get_currency() ] ) ];
            elseif ( $d['shipping'] ) $mine[ 'qwoo_deal_' . $n ] = [ 'label' => $d['label'] . ':', 'value' => self::l( 'Free shipping', 'משלוח חינם' ) ];
        }
        $rest = (float) $order->get_discount_total() + ( $incl ? (float) $order->get_discount_tax() : 0 ) - $spent;
        $out  = [];
        $put  = false;
        foreach ( $rows as $key => $row ) {
            if ( $key === 'discount' ) {
                $out += $mine;
                $put  = true;
                if ( $rest > 0.004 ) {
                    $row['value'] = '-' . wc_price( $rest, [ 'currency' => $order->get_currency() ] );
                    $out[ $key ]  = $row;
                }
                continue;
            }
            if ( ! $put && in_array( $key, [ 'shipping', 'payment_method', 'order_total' ], true ) ) {
                $out += $mine;
                $put  = true;
            }
            $out[ $key ] = $row;
        }
        return $put ? $out : $out + $mine;
    }

    /* ---------------- placing the order: the limits are checked again, for real ---------------- */

    public static function on_placed_classic( $order_id, $posted = null, $order = null ) {
        $order = $order instanceof WC_Order ? $order : wc_get_order( $order_id );
        if ( $order ) self::on_placed( $order );
    }

    /**
     * The order is about to be paid. Each deal on it: is this shopper still allowed (by the order's email too),
     * and is there still room in its limits? A place is taken first and counted after, so of two orders placed
     * at the same moment for the last place only one goes through.
     */
    public static function on_placed( $order ) {
        if ( ! $order instanceof WC_Order ) return;
        $deals = self::for_order( $order );
        global $wpdb;
        $t = self::table();
        if ( ! $deals ) {
            $wpdb->delete( $t, [ 'order_id' => $order->get_id(), 'state' => 'held' ] );
            return;
        }
        $user  = (int) $order->get_customer_id();
        $email = strtolower( trim( (string) $order->get_billing_email() ) );
        $on    = array_column( $deals, 'id' );
        // Deals the order had on an earlier try and no longer has.
        foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, deal_id FROM $t WHERE order_id = %d AND state = 'held'", $order->get_id() ), ARRAY_A ) as $row ) {
            if ( ! in_array( (int) $row['deal_id'], $on, true ) ) $wpdb->delete( $t, [ 'id' => (int) $row['id'] ] );
        }
        foreach ( $deals as $d ) {
            $deal = self::get( (int) $d['id'] );
            $why  = '';
            if ( ! $deal || empty( $deal['on'] ) ) {
                $why = 'off';
            } elseif ( ! empty( $deal['first_order'] ) && self::paid_before( $user, $email, $order->get_id() ) ) {
                $why = 'first_order';
            }
            $row_id = 0;
            if ( $why === '' ) {
                $row_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $t WHERE order_id = %d AND deal_id = %d ORDER BY id ASC LIMIT 1", $order->get_id(), (int) $d['id'] ) );
                $data   = [ 'user_id' => $user, 'email' => $email, 'amount' => $d['amount'], 'total' => (float) $order->get_total() ];
                if ( $row_id ) {
                    $wpdb->update( $t, $data + [ 'created_at' => gmdate( 'Y-m-d H:i:s' ), 'state' => 'held' ], [ 'id' => $row_id ] );
                } else {
                    $wpdb->insert( $t, $data + [ 'deal_id' => (int) $d['id'], 'order_id' => $order->get_id(), 'state' => 'held', 'created_at' => gmdate( 'Y-m-d H:i:s' ) ] );
                    $row_id = (int) $wpdb->insert_id;
                }
                if ( ! $row_id ) {
                    $why = 'limit'; // the place couldn't be written: with a limit, that means no
                    if ( empty( $deal['limit_total'] ) && empty( $deal['limit_customer'] ) ) $why = '';
                } else {
                    $live = $wpdb->prepare( "( state = 'done' OR ( state = 'held' AND created_at >= %s ) )", self::fresh() );
                    if ( ! empty( $deal['limit_total'] ) ) {
                        $n = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $t WHERE deal_id = %d AND id <= %d AND $live", (int) $d['id'], $row_id ) );
                        if ( $n > (int) $deal['limit_total'] ) $why = 'limit';
                    }
                    if ( $why === '' && ! empty( $deal['limit_customer'] ) ) {
                        $n = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $t WHERE deal_id = %d AND id <= %d AND $live AND ( ( user_id > 0 AND user_id = %d ) OR ( email <> '' AND email = %s ) )", (int) $d['id'], $row_id, $user, $email ) );
                        if ( $n > (int) $deal['limit_customer'] ) $why = 'limit_mine';
                    }
                }
            }
            if ( $why === '' ) continue;
            if ( $row_id ) $wpdb->delete( $t, [ 'id' => $row_id ] );
            // Everything this order held goes back; the deal is off for this shopper's cart.
            $wpdb->delete( $t, [ 'order_id' => $order->get_id(), 'state' => 'held' ] );
            self::$counts = null;
            if ( WC()->session ) {
                $blocked                    = (array) WC()->session->get( self::BLOCKED, [] );
                $blocked[ (int) $d['id'] ] = $why;
                WC()->session->set( self::BLOCKED, $blocked );
            }
            self::$R = null;
            if ( WC()->cart ) WC()->cart->calculate_totals();
            $msg = [
                'first_order' => self::l( '"%s" is for a first order only, and this email already has one. The cart was updated; check the total and place the order again.', '"%s" מיועד להזמנה ראשונה בלבד, ולאימייל הזה כבר יש הזמנה. העגלה עודכנה; כדאי לבדוק את הסכום ולבצע את ההזמנה שוב.' ),
                'limit_mine'  => self::l( 'You already used "%s" the most times it allows. The cart was updated; check the total and place the order again.', 'כבר השתמשת ב-"%s" מספר הפעמים המותר. העגלה עודכנה; כדאי לבדוק את הסכום ולבצע את ההזמנה שוב.' ),
            ][ $why ] ?? self::l( '"%s" just ended. The cart was updated; check the total and place the order again.', '"%s" הסתיים עכשיו. העגלה עודכנה; כדאי לבדוק את הסכום ולבצע את ההזמנה שוב.' );
            $msg = sprintf( $msg, $d['label'] );
            if ( class_exists( RouteException::class ) && did_action( 'woocommerce_store_api_checkout_order_processed' ) ) throw new RouteException( 'qwoo_deal_gone', esc_html( $msg ), 409 );
            throw new Exception( esc_html( $msg ) );
        }
        self::$counts = null;
    }

    public static function on_status( $order_id, $from, $to, $order = null ) {
        $order = $order instanceof WC_Order ? $order : wc_get_order( $order_id );
        if ( ! $order ) return;
        global $wpdb;
        $t = self::table();
        if ( in_array( $to, [ 'processing', 'completed', 'on-hold' ], true ) ) {
            $deals = self::for_order( $order );
            if ( ! $deals ) return;
            foreach ( $deals as $d ) {
                $data = [ 'state' => 'done', 'user_id' => (int) $order->get_customer_id(), 'email' => strtolower( trim( (string) $order->get_billing_email() ) ), 'amount' => $d['amount'], 'total' => (float) $order->get_total() ];
                $id   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $t WHERE order_id = %d AND deal_id = %d ORDER BY id ASC LIMIT 1", $order->get_id(), (int) $d['id'] ) );
                if ( $id ) $wpdb->update( $t, $data, [ 'id' => $id ] );
                else $wpdb->insert( $t, $data + [ 'deal_id' => (int) $d['id'], 'order_id' => $order->get_id(), 'created_at' => gmdate( 'Y-m-d H:i:s' ) ] );
            }
        } elseif ( in_array( $to, [ 'cancelled', 'failed', 'refunded' ], true ) ) {
            $wpdb->update( $t, [ 'state' => 'void' ], [ 'order_id' => $order->get_id() ] );
        }
        self::$counts = null;
    }

    public static function on_gone( $order_id ) {
        global $wpdb;
        $wpdb->update( self::table(), [ 'state' => 'void' ], [ 'order_id' => (int) $order_id ] );
        self::$counts = null;
    }

    /* ================================================================
       The dashboard (growth operations deals_list, deal_get, deal_save, deal_check, deal_toggle, deal_delete)
       ================================================================ */

    private static function stats(): array {
        global $wpdb;
        $t   = self::table();
        $out = [];
        foreach ( (array) $wpdb->get_results( "SELECT deal_id, COUNT(*) AS n, COALESCE(SUM(amount), 0) AS given, COALESCE(SUM(total), 0) AS sales FROM $t WHERE state = 'done' GROUP BY deal_id", ARRAY_A ) as $r ) {
            $out[ (int) $r['deal_id'] ] = [ 'uses' => (int) $r['n'], 'given' => (float) $r['given'], 'sales' => (float) $r['sales'] ];
        }
        return $out;
    }

    /** The names behind a deal's ids, for the editor's chips. */
    private static function names( array $d ): array {
        $names   = [ 'products' => [], 'variations' => [], 'categories' => [], 'tags' => [], 'attributes' => [], 'terms' => [] ];
        $filters = [ $d['items'] ?? [], $d['exclude'] ?? [], $d['rule']['get_items'] ?? [] ];
        $gift    = $d['rule']['gift'] ?? null;
        if ( is_array( $gift ) ) $filters[] = [ 'products' => [ (int) $gift['product'] ], 'variations' => array_filter( [ (int) $gift['variation'] ] ) ];
        foreach ( $filters as $f ) {
            foreach ( [ 'products', 'variations' ] as $k ) {
                foreach ( (array) ( $f[ $k ] ?? [] ) as $id ) {
                    $p = wc_get_product( (int) $id );
                    $names[ $k ][ (int) $id ] = $p ? wp_strip_all_tags( $p->get_name() ) : '';
                }
            }
            foreach ( [ 'categories' => 'product_cat', 'tags' => 'product_tag' ] as $k => $tax ) {
                foreach ( (array) ( $f[ $k ] ?? [] ) as $id ) {
                    $term = get_term( (int) $id, $tax );
                    $names[ $k ][ (int) $id ] = $term && ! is_wp_error( $term ) ? $term->name : '';
                }
            }
            foreach ( (array) ( $f['attributes'] ?? [] ) as $a ) {
                $names['attributes'][ $a['taxonomy'] ] = wc_attribute_label( $a['taxonomy'] );
                foreach ( (array) $a['terms'] as $id ) {
                    $term = get_term( (int) $id, $a['taxonomy'] );
                    $names['terms'][ (int) $id ] = $term && ! is_wp_error( $term ) ? $term->name : '';
                }
            }
        }
        return $names;
    }

    private static function view( array $d, bool $full = false ): array {
        $st  = self::stats()[ (int) $d['id'] ] ?? [ 'uses' => 0, 'given' => 0.0, 'sales' => 0.0 ];
        $out = [
            'deal'     => array_replace( self::defaults(), $d ),
            'state'    => self::state( $d ),
            'summary'  => self::describe( $d ),
            'warnings' => self::warnings( $d ),
            'stats'    => $st,
        ];
        if ( $full ) $out['names'] = self::names( $d );
        return $out;
    }

    private static function meta(): array {
        $audiences = [];
        if ( class_exists( 'Qwoo_Personalization' ) && Qwoo_Personalization::plan_allows() ) {
            foreach ( Qwoo_Personalization::audiences() as $a ) $audiences[] = [ 'id' => (string) $a['id'], 'name' => (string) ( $a['name'] ?? $a['id'] ) ];
        }
        $methods = [];
        if ( class_exists( 'WC_Shipping_Zones' ) ) {
            $zones   = WC_Shipping_Zones::get_zones();
            $zones[] = [ 'zone_id' => 0 ];
            foreach ( $zones as $z ) {
                $zone = new WC_Shipping_Zone( (int) ( $z['zone_id'] ?? $z['id'] ?? 0 ) );
                foreach ( $zone->get_shipping_methods( true ) as $m ) {
                    $methods[] = [ 'id' => $m->id . ':' . $m->get_instance_id(), 'name' => $m->get_title(), 'zone' => $zone->get_zone_name() ];
                }
            }
        }
        // Product options and their values, for "only items with this option value" (the editor's lists).
        $attributes = [];
        foreach ( array_slice( (array) wc_get_attribute_taxonomies(), 0, 60 ) as $a ) {
            $tax = wc_attribute_taxonomy_name( $a->attribute_name );
            if ( ! taxonomy_exists( $tax ) ) continue;
            $terms = get_terms( [ 'taxonomy' => $tax, 'hide_empty' => false, 'number' => 200 ] );
            if ( is_wp_error( $terms ) || ! $terms ) continue;
            $attributes[] = [ 'taxonomy' => $tax, 'name' => (string) $a->attribute_label, 'terms' => array_map( static fn( $t ) => [ 'id' => (int) $t->term_id, 'name' => (string) $t->name ], array_values( $terms ) ) ];
        }
        return [
            'attributes' => $attributes,
            'currency'  => get_woocommerce_currency(),
            'timezone'  => wp_timezone_string(),
            'now'       => wp_date( 'Y-m-d H:i' ),
            'tax_incl'  => wc_prices_include_tax(),
            'audiences' => $audiences,
            'methods'   => $methods,
            'max'       => self::MAX_DEALS,
        ];
    }

    public static function dashboard( string $op, array $p ) {
        switch ( $op ) {
            case 'deals_list':
                $items = array_map( static fn( $d ) => self::view( $d ), array_values( self::all() ) );
                usort( $items, static fn( $a, $b ) => [ $a['deal']['priority'], $a['deal']['id'] ] <=> [ $b['deal']['priority'], $b['deal']['id'] ] );
                return [ 'items' => $items ] + self::meta();
            case 'deal_get':
                $d = self::get( (int) ( $p['id'] ?? 0 ) );
                if ( ! $d ) return new WP_Error( 'deal', 'This deal doesn\'t exist any more.' );
                return self::view( $d, true ) + self::meta();
            case 'deal_check':
                $d = self::clean( is_array( $p['deal'] ?? null ) ? $p['deal'] : [] );
                if ( is_wp_error( $d ) ) return [ 'ok' => false, 'error' => $d->get_error_message() ];
                return [ 'ok' => true, 'summary' => self::describe( $d ), 'warnings' => self::warnings( $d ) ];
            case 'deal_save':
                return self::save( is_array( $p['deal'] ?? null ) ? $p['deal'] : [] );
            case 'deal_toggle':
                $d = self::get( (int) ( $p['id'] ?? 0 ) );
                if ( ! $d ) return new WP_Error( 'deal', 'This deal doesn\'t exist any more.' );
                unset( $d['created'], $d['updated'] );
                return self::save( [ 'on' => ! empty( $p['on'] ) ] + $d );
            case 'deal_options':
                // A product's options (variations), to choose which one is a gift or is in a deal.
                $p = wc_get_product( (int) ( $p['product'] ?? 0 ) );
                $out = [];
                if ( $p && $p->is_type( 'variable' ) ) {
                    foreach ( array_slice( (array) $p->get_children(), 0, 200 ) as $vid ) {
                        $v = wc_get_product( (int) $vid );
                        if ( ! $v || $v->get_status() !== 'publish' ) continue;
                        $out[] = [ 'id' => (int) $vid, 'name' => wp_strip_all_tags( wc_get_formatted_variation( $v, true, false, false ) ) ?: '#' . $vid, 'any' => in_array( '', array_map( 'strval', (array) $v->get_attributes() ), true ) ];
                    }
                }
                return [ 'product' => $p ? $p->get_id() : 0, 'name' => $p ? wp_strip_all_tags( $p->get_name() ) : '', 'options' => $out ];
            case 'deal_delete':
                $all = self::all();
                $id  = (int) ( $p['id'] ?? 0 );
                if ( ! isset( $all[ $id ] ) ) return new WP_Error( 'deal', 'This deal doesn\'t exist any more.' );
                unset( $all[ $id ] );
                self::store( $all );
                return [ 'ok' => true ];
        }
        return new WP_Error( 'deal', 'Unknown operation.' );
    }

    /** Checks and saves one deal (new when it has no id). Returns its view, or a WP_Error. */
    public static function save( array $in ) {
        $d = self::clean( $in );
        if ( is_wp_error( $d ) ) return $d;
        $all = self::all();
        $now = time();
        if ( $d['id'] > 0 ) {
            if ( ! isset( $all[ $d['id'] ] ) ) return new WP_Error( 'deal', 'This deal doesn\'t exist any more.' );
            $d['created'] = (int) ( $all[ $d['id'] ]['created'] ?? $now );
        } else {
            if ( count( $all ) >= self::MAX_DEALS ) return new WP_Error( 'deal', 'Up to ' . self::MAX_DEALS . ' deals. Delete one you no longer need.' );
            // Ids are never used twice: an order's deal code always points to the deal it was.
            $d['id'] = max( (int) get_option( self::SEQ, 0 ), $all ? max( array_keys( $all ) ) : 0 ) + 1;
            update_option( self::SEQ, $d['id'], false );
            $d['created'] = $now;
        }
        $d['updated']    = $now;
        $all[ $d['id'] ] = $d;
        self::store( $all );
        return self::view( $d, true ) + self::meta();
    }

    /* ---------------- the store file (Copy your store) ---------------- */

    /** The deals for a store file: rules only, never how often they were used. */
    public static function export(): array {
        return array_values( array_map( static function ( $d ) {
            unset( $d['created'], $d['updated'] );
            return $d;
        }, self::all() ) );
    }

    /**
     * Deals from a store file. Ids of products, categories… are another store's: $map( kind, id ) gives this
     * store's id or 0. A deal that loses any of its items isn't brought in (it could turn into a deal on
     * everything). Every deal arrives turned off, for the owner to look at first. Returns how many came in.
     */
    public static function import( array $deals, callable $map ): int {
        $done   = 0;
        $filter = static function ( $f ) use ( $map, &$lost ) {
            $out = self::empty_filter();
            foreach ( [ 'products' => 'product', 'variations' => 'product', 'categories' => 'product_cat', 'tags' => 'product_tag' ] as $k => $kind ) {
                foreach ( (array) ( $f[ $k ] ?? [] ) as $id ) {
                    $new = (int) $map( $kind, (int) $id );
                    if ( $new > 0 ) $out[ $k ][] = $new;
                    else $lost = true;
                }
            }
            foreach ( (array) ( $f['attributes'] ?? [] ) as $a ) {
                $terms = [];
                foreach ( (array) ( $a['terms'] ?? [] ) as $id ) {
                    $new = (int) $map( (string) ( $a['taxonomy'] ?? '' ), (int) $id );
                    if ( $new > 0 ) $terms[] = $new;
                    else $lost = true;
                }
                if ( $terms ) $out['attributes'][] = [ 'taxonomy' => (string) $a['taxonomy'], 'terms' => $terms ];
            }
            return $out;
        };
        foreach ( $deals as $d ) {
            if ( ! is_array( $d ) ) continue;
            $lost = false;
            unset( $d['id'], $d['created'], $d['updated'] );
            $d['on']       = false;
            $d['audience'] = '';
            $d['emails']   = [];
            $d['items']    = $filter( $d['items'] ?? [] );
            $d['exclude']  = $filter( $d['exclude'] ?? [] );
            if ( isset( $d['rule']['get_items'] ) ) $d['rule']['get_items'] = $filter( $d['rule']['get_items'] );
            if ( isset( $d['rule']['gift'] ) && is_array( $d['rule']['gift'] ) ) {
                $d['rule']['gift']['product']   = (int) $map( 'product', (int) ( $d['rule']['gift']['product'] ?? 0 ) );
                $d['rule']['gift']['variation'] = ! empty( $d['rule']['gift']['variation'] ) ? (int) $map( 'product', (int) $d['rule']['gift']['variation'] ) : 0;
                if ( $d['rule']['gift']['product'] <= 0 ) $lost = true;
            }
            if ( isset( $d['rule']['methods'] ) ) $d['rule']['methods'] = []; // another store's delivery methods
            if ( $lost ) continue;
            if ( ! is_wp_error( self::save( $d ) ) ) $done++;
        }
        return $done;
    }
}

Qwoo_Deals::init();
