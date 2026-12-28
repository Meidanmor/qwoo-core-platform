<?php
if ( ! defined( 'ABSPATH' ) ) exit;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Automattic\WooCommerce\StoreApi\Schemas\V1\CartItemSchema;

/**
 * Appointments in the shop: a paid booking's way through the cart and the checkout.
 * The public routes are Qwoo_Appointments_Public (includes/class-appointments-public.php).
 *
 * A paid booking: the block holds the time, saves the form, then adds the service's
 * hidden product with qwoo_booking { hold } (Store API add-item). The cart line keeps
 * the hold for 30 minutes, the placed order for 60; paying confirms it.
 */
class Qwoo_Appointments_Shop extends Qwoo_Appointments_Public {

    const ITEM = 'qwoo_booking';
    private static $listing = false;

    public static function init() {
        add_action( 'init', [ __CLASS__, 'register_store_api' ] );
        add_filter( 'woocommerce_store_api_add_to_cart_data', [ __CLASS__, 'add_to_cart_data' ], 10, 2 );
        add_filter( 'woocommerce_add_to_cart_validation', [ __CLASS__, 'validate_add' ], 10, 6 );
        add_action( 'woocommerce_before_calculate_totals', [ __CLASS__, 'set_prices' ], 20 );
        add_filter( 'woocommerce_get_item_data', [ __CLASS__, 'item_data' ], 10, 2 );
        add_action( 'woocommerce_checkout_create_order_line_item', [ __CLASS__, 'order_line' ], 10, 3 );
        add_action( 'woocommerce_store_api_checkout_order_processed', [ __CLASS__, 'on_placed' ], 6 );
        add_action( 'woocommerce_order_status_changed', [ __CLASS__, 'on_status' ], 20, 4 );
        add_filter( 'woocommerce_order_item_get_formatted_meta_data', [ __CLASS__, 'hide_item_meta' ], 20, 2 );
        add_action( 'woocommerce_remove_cart_item', [ __CLASS__, 'on_remove' ], 10, 2 );
        // The hidden products behind paid services stay out of product lists and search.
        add_filter( 'rest_request_before_callbacks', [ __CLASS__, 'mark_product_list' ], 10, 3 );
        add_action( 'pre_get_posts', [ __CLASS__, 'hide_from_lists' ] );
        // A service shown as a product: grids say "Book" and open its page (the Booking calendar there).
        add_filter( 'woocommerce_product_has_options', static fn( $has, $product = null ) => $has || ( $product instanceof WC_Product && self::is_booking_product( $product ) ), 10, 2 );
    }

    /* ---------------- the cart and the checkout ---------------- */

    /** Cart lines say which booking they hold (the storefront keeps each one as its own line). */
    public static function register_store_api() {
        if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) return;
        woocommerce_store_api_register_endpoint_data( [
            'endpoint'        => CartItemSchema::IDENTIFIER,
            'namespace'       => 'qwoo_booking',
            'data_callback'   => [ __CLASS__, 'cart_item_ext' ],
            'schema_callback' => static fn() => [],
        ] );
        // Products that are services: the storefront draws the Booking calendar for them.
        woocommerce_store_api_register_endpoint_data( [
            'endpoint'        => \Automattic\WooCommerce\StoreApi\Schemas\V1\ProductSchema::IDENTIFIER,
            'namespace'       => 'qwoo_booking',
            'data_callback'   => static function ( $product ) {
                if ( ! $product instanceof WC_Product || ! self::is_booking_product( $product ) ) return [];
                $svc = Qwoo_Appointments::service_of_product( $product->get_id() );
                return $svc ? [ 'service_id' => (int) $svc['id'], 'duration' => (int) $svc['duration'], 'pay' => $svc['pay'] ] : [];
            },
            'schema_callback' => static fn() => [],
        ] );
    }

    public static function cart_item_ext( $item ): array {
        $pass = is_array( $item ) ? (int) ( $item[ self::ITEM ]['pass'] ?? 0 ) : 0;
        if ( $pass ) {
            $row = Qwoo_Appointments::pass_row( $pass );
            if ( ! $row ) return [];
            $v = Qwoo_Appointments::pass_view( $row, false );
            return [ 'key' => (string) ( $item[ self::ITEM ]['hold'] ?? '' ), 'hold' => (string) ( $item[ self::ITEM ]['hold'] ?? '' ), 'when' => sprintf( self::l( '%d sessions', '%d כניסות' ), (int) $v['total'] ), 'place' => '', 'until' => '', 'kept' => in_array( $row['status'], [ 'pending', 'active' ], true ) ];
        }
        $hold = is_array( $item ) ? (string) ( $item[ self::ITEM ]['hold'] ?? '' ) : '';
        $id   = is_array( $item ) ? (int) ( $item[ self::ITEM ]['id'] ?? 0 ) : 0;
        $b    = $id ? Qwoo_Appointments::booking( $id ) : null;
        if ( $hold === '' || ! $b ) return [];
        return [
            'key'   => $hold,
            'hold'  => $hold,
            'when'  => Qwoo_Appointments::when_text( $b ),
            'place' => (string) $b['place'],
            'until' => $b['hold_until'] ? gmdate( 'c', strtotime( $b['hold_until'] . ' UTC' ) ) : '',
            'kept'  => in_array( $b['status'], [ 'held', 'pending', 'confirmed' ], true ),
        ];
    }

    private static function is_booking_product( $product ): bool {
        $id = $product instanceof WC_Product ? $product->get_id() : (int) $product;
        return $id && in_array( $id, Qwoo_Appointments::product_ids(), true );
    }

    public static function add_to_cart_data( $data, $request ) {
        $product = wc_get_product( (int) ( $data['id'] ?? 0 ) );
        if ( ! $product || ! self::is_booking_product( $product ) ) return $data;
        $given = $request['qwoo_booking'] ?? null;
        // A package (punch card): its pass waits for this order's payment.
        $pkg_id = (int) $product->get_meta( '_qwoo_appt_package' );
        if ( $pkg_id ) {
            $row = Qwoo_Appointments::pass_by_code( is_array( $given ) ? (string) ( $given['hold'] ?? '' ) : '' );
            if ( ! $row || $row['status'] !== 'pending' || (int) $row['package_id'] !== $pkg_id ) {
                throw new RouteException( 'qwoo_booking_details', esc_html( self::l( 'Choose the package again.', 'צריך לבחור את החבילה שוב.' ) ), 400 );
            }
            $data['quantity']                     = 1;
            $data['cart_item_data'][ self::ITEM ] = [ 'pass' => (int) $row['id'], 'hold' => (string) $row['code'] ];
            return $data;
        }
        $held  = self::held( is_array( $given ) ? (string) ( $given['hold'] ?? '' ) : '' );
        if ( is_wp_error( $held ) ) throw new RouteException( 'qwoo_booking_expired', esc_html( $held->get_error_message() ), 410 );
        [ $b, $s ] = $held;
        if ( (int) $s['product_id'] !== $product->get_id() || $b['email'] === '' ) {
            throw new RouteException( 'qwoo_booking_details', esc_html( self::l( 'Choose a time and fill in your details first.', 'צריך לבחור זמן ולמלא פרטים קודם.' ) ), 400 );
        }
        Qwoo_Appointments::extend_hold( (int) $b['id'], Qwoo_Appointments::CART_MIN );
        $data['quantity']                     = 1;
        $data['cart_item_data'][ self::ITEM ] = [ 'id' => (int) $b['id'], 'hold' => (string) $b['hold_token'] ];
        return $data;
    }

    public static function validate_add( $ok, $product_id, $quantity, $variation_id = 0, $variations = [], $cart_item_data = [] ) {
        if ( $ok && self::is_booking_product( (int) $product_id ) && empty( $cart_item_data[ self::ITEM ] ) ) {
            wc_add_notice( self::l( 'Book this on the booking page.', 'את זה קובעים בעמוד קביעת התור.' ), 'error' );
            return false;
        }
        return $ok;
    }

    public static function set_prices( $cart ) {
        if ( ! $cart instanceof WC_Cart ) return;
        foreach ( $cart->get_cart() as $item ) {
            $pass = (int) ( $item[ self::ITEM ]['pass'] ?? 0 );
            if ( $pass && isset( $item['data'] ) && $item['data'] instanceof WC_Product ) {
                $row = Qwoo_Appointments::pass_row( $pass );
                if ( $row ) $item['data']->set_price( (float) $row['price'] );
                continue;
            }
            $id = (int) ( $item[ self::ITEM ]['id'] ?? 0 );
            if ( ! $id || ! isset( $item['data'] ) || ! $item['data'] instanceof WC_Product ) continue;
            $b = Qwoo_Appointments::booking( $id );
            if ( $b ) $item['data']->set_price( (float) $b['due_now'] );
        }
    }

    public static function item_data( $data, $item ) {
        $pass = (int) ( $item[ self::ITEM ]['pass'] ?? 0 );
        if ( $pass && ( $row = Qwoo_Appointments::pass_row( $pass ) ) ) {
            $data[] = [ 'key' => self::l( 'Sessions', 'כניסות' ), 'value' => (string) (int) $row['total'] ];
            return $data;
        }
        $id = (int) ( $item[ self::ITEM ]['id'] ?? 0 );
        $b  = $id ? Qwoo_Appointments::booking( $id ) : null;
        if ( ! $b ) return $data;
        $data[] = [ 'key' => self::l( 'When', 'מתי' ), 'value' => Qwoo_Appointments::when_text( $b ) ];
        if ( (int) $b['seats'] > 1 ) $data[] = [ 'key' => self::l( 'Places', 'מקומות' ), 'value' => (string) (int) $b['seats'] ];
        if ( $b['place'] !== '' ) $data[] = [ 'key' => self::l( 'Where', 'איפה' ), 'value' => (string) $b['place'] ];
        $rest = (float) $b['price'] - (float) $b['due_now'];
        if ( $rest > 0 ) $data[] = [ 'key' => self::l( 'To pay there', 'לתשלום במקום' ), 'value' => html_entity_decode( wp_strip_all_tags( wc_price( $rest ) ), ENT_QUOTES ) ];
        return $data;
    }

    public static function on_remove( $key, $cart ) {
        $item = $cart instanceof WC_Cart ? ( $cart->removed_cart_contents[ $key ] ?? $cart->get_cart_item( $key ) ) : null;
        $hold = is_array( $item ) ? (string) ( $item[ self::ITEM ]['hold'] ?? '' ) : '';
        if ( $hold !== '' ) Qwoo_Appointments::release_hold( $hold );
    }

    public static function order_line( $item, $cart_item_key, $values ) {
        $pass = (int) ( $values[ self::ITEM ]['pass'] ?? 0 );
        if ( $pass ) {
            $item->add_meta_data( '_qwoo_pass', $pass, true );
            return;
        }
        $id = (int) ( $values[ self::ITEM ]['id'] ?? 0 );
        $b  = $id ? Qwoo_Appointments::booking( $id ) : null;
        if ( ! $b ) return;
        $item->add_meta_data( '_qwoo_booking', $id, true );
        $item->add_meta_data( self::l( 'When', 'מתי' ), Qwoo_Appointments::when_text( $b ), true );
        if ( $b['place'] !== '' ) $item->add_meta_data( self::l( 'Where', 'איפה' ), (string) $b['place'], true );
    }

    public static function hide_item_meta( $meta, $item ) {
        return array_filter( (array) $meta, static fn( $m ) => ! in_array( $m->key ?? '', [ '_qwoo_booking', '_qwoo_pass' ], true ) );
    }

    private static function bookings_of( WC_Order $order ): array {
        $ids = [];
        foreach ( $order->get_items() as $item ) {
            $id = (int) $item->get_meta( '_qwoo_booking' );
            if ( $id ) $ids[] = $id;
        }
        return $ids;
    }

    /** Placing the order: the times are still held (or free again), and stay held while it's paid. */
    public static function on_placed( $order ) {
        if ( ! $order instanceof WC_Order ) return;
        foreach ( self::bookings_of( $order ) as $id ) {
            $b = Qwoo_Appointments::booking( $id );
            if ( ! $b ) continue;
            $mine = (int) $b['order_id'] === $order->get_id() || ! $b['order_id'];
            $ok   = $mine && in_array( $b['status'], [ 'held', 'pending', 'confirmed' ], true ) && ( $b['status'] === 'confirmed' || ! $b['hold_until'] || strtotime( $b['hold_until'] . ' UTC' ) > time() );
            if ( ! $ok ) {
                throw new RouteException( 'qwoo_booking_expired', esc_html( self::l( 'We couldn\'t keep the time you chose any longer. Remove it from your cart and choose it again.', 'לא יכולנו לשמור יותר את הזמן שבחרת. אפשר להסיר אותו מהעגלה ולבחור אותו שוב.' ) ), 409 );
            }
            if ( $b['status'] !== 'confirmed' ) {
                Qwoo_Appointments::mark_pending( $id, $order->get_id(), (int) $order->get_customer_id() ?: (int) $b['customer_id'], Qwoo_Appointments::ORDER_MIN );
            }
        }
    }

    public static function on_status( $order_id, $from, $to, $order ) {
        if ( ! $order instanceof WC_Order ) $order = wc_get_order( $order_id );
        if ( ! $order ) return;
        // Packages bought in this order: paid = the customer gets the code; cancelled / refunded = closed.
        foreach ( $order->get_items() as $item ) {
            $pass = (int) $item->get_meta( '_qwoo_pass' );
            if ( ! $pass ) continue;
            if ( in_array( $to, wc_get_is_paid_statuses(), true ) ) Qwoo_Appointments::pass_activate( $pass, $order->get_id() );
            elseif ( $to === 'refunded' ) Qwoo_Appointments::pass_update( [ 'id' => $pass, 'action' => 'refunded', 'note' => 'Order #' . $order->get_id() ] );
            elseif ( in_array( $to, [ 'cancelled', 'failed' ], true ) ) Qwoo_Appointments::pass_update( [ 'id' => $pass, 'action' => 'cancel', 'why' => 'Order #' . $order->get_id() ] );
        }
        foreach ( self::bookings_of( $order ) as $id ) {
            $b = Qwoo_Appointments::booking( $id );
            if ( ! $b ) continue;
            if ( in_array( $to, wc_get_is_paid_statuses(), true ) ) {
                if ( ! Qwoo_Appointments::confirm( $id, $order->get_id() ) ) {
                    $order->add_order_note( self::l( 'This order paid for a booking whose time was taken in the meantime. Contact the customer to choose another time (Appointments → Calendar).', 'ההזמנה הזו שילמה על תור שהזמן שלו נתפס בינתיים. כדאי ליצור קשר עם הלקוח ולבחור זמן אחר (תורים ← יומן).' ) );
                }
            } elseif ( $to === 'on-hold' && $b['status'] === 'pending' ) {
                // Waiting for a bank transfer: the time stays kept until the owner decides.
                Qwoo_Appointments::keep_hold( $id );
            } elseif ( in_array( $to, [ 'cancelled', 'failed', 'refunded' ], true ) ) {
                Qwoo_Appointments::cancel( $id, 'order', $b['status'] === 'confirmed' );
            }
        }
    }

    /* ---------------- out of product lists ---------------- */

    public static function mark_product_list( $response, $handler, $request ) {
        // Lists of chosen products keep hidden services they name, except while Appointments is off (nothing can be booked).
        if ( $request instanceof WP_REST_Request && $request->get_route() === '/wc/store/v1/products' && ( ! $request->get_param( 'include' ) || ! Qwoo_Appointments::active() ) ) {
            self::$listing = true;
        }
        return $response;
    }

    public static function hide_from_lists( $query ) {
        if ( ! $query instanceof WP_Query ) return;
        $type = $query->get( 'post_type' );
        if ( $type !== 'product' && ! in_array( 'product', (array) $type, true ) ) return;
        // Product lists and searches on the storefront (the Store API), never a product asked for by id.
        if ( ! self::$listing && ! ( $query->is_search() && ! is_admin() ) ) return;
        $hidden = Qwoo_Appointments::hidden_product_ids();
        if ( $hidden ) $query->set( 'post__not_in', array_merge( (array) $query->get( 'post__not_in' ), $hidden ) );
    }
}

Qwoo_Appointments_Shop::init();
