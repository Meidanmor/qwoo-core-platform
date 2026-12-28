<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Data exports of the shop: orders (one row per order line), product reviews, gift cards (Qwoo_Platform_Exports has the rest). */
trait Qwoo_Platform_Exports_Shop {

    /** Orders per page (each can have several lines). */
    protected static $export_orders_per_page = 150;

    protected static $export_order_columns = [
        'order', 'date', 'status', 'customer', 'email', 'phone',
        'billing_company', 'billing_address_1', 'billing_address_2', 'billing_city', 'billing_state', 'billing_postcode', 'billing_country',
        'shipping_name', 'shipping_company', 'shipping_address_1', 'shipping_address_2', 'shipping_city', 'shipping_state', 'shipping_postcode', 'shipping_country', 'shipping_phone',
        'product', 'sku', 'quantity', 'line_total', 'product_answers',
        'shipping_method', 'shipping_cost', 'coupons', 'discount', 'tax', 'order_total', 'currency', 'payment_method', 'customer_note',
        'courier', 'tracking_number', 'tracking_url',
    ];

    /**
     * { page, filter (a status, as the Orders list), search, from, to (Y-m-d,
     * the store's days) }: newest first, one row per order line.
     */
    protected static function action_orders_export( array $params ) {
        $page   = self::export_page( $params );
        $per    = self::$export_orders_per_page;
        $filter = in_array( $params['filter'] ?? '', self::ORDER_FILTERS, true ) ? $params['filter'] : '';
        $search = mb_substr( sanitize_text_field( (string) ( $params['search'] ?? '' ) ), 0, 100 );
        $all    = array_map( static fn( $s ) => substr( $s, 3 ), array_keys( wc_get_order_statuses() ) );
        $status = $filter !== '' ? [ $filter ] : $all;
        $day    = static fn( $v ) => preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $v ) ? (string) $v : '';
        $from   = $day( $params['from'] ?? '' );
        $to     = $day( $params['to'] ?? '' );
        $tz     = wp_timezone();
        $from_ts = $from !== '' ? ( new DateTimeImmutable( $from . ' 00:00:00', $tz ) )->getTimestamp() : 0;
        $to_ts   = $to !== '' ? ( new DateTimeImmutable( $to . ' 23:59:59', $tz ) )->getTimestamp() : 0;

        if ( $search !== '' ) {
            $orders = [];
            foreach ( array_map( 'intval', wc_order_search( $search ) ) as $id ) {
                $order = wc_get_order( $id );
                if ( ! $order || $order->get_type() !== 'shop_order' || ! in_array( $order->get_status(), $status, true ) ) {
                    continue;
                }
                $made = $order->get_date_created() ? $order->get_date_created()->getTimestamp() : 0;
                if ( ( $from_ts && $made < $from_ts ) || ( $to_ts && $made > $to_ts ) ) {
                    continue;
                }
                $orders[] = $order;
            }
            usort( $orders, static fn( $a, $b ) => $b->get_id() <=> $a->get_id() );
            $total  = count( $orders );
            $orders = array_slice( $orders, ( $page - 1 ) * $per, $per );
        } else {
            $args = [
                'type'     => 'shop_order',
                'status'   => $status,
                'limit'    => $per,
                'page'     => $page,
                'paginate' => true,
                'orderby'  => 'date',
                'order'    => 'DESC',
            ];
            if ( $from_ts || $to_ts ) {
                $args['date_created'] = ( $from_ts ?: 0 ) . '...' . ( $to_ts ?: time() + DAY_IN_SECONDS );
            }
            $result = wc_get_orders( $args );
            $orders = $result->orders;
            $total  = (int) $result->total;
        }

        $statuses = wc_get_order_statuses();
        $rows     = [];
        foreach ( $orders as $o ) {
            $made  = $o->get_date_created();
            $base  = [
                'order'             => $o->get_order_number(),
                'date'              => $made ? wp_date( 'Y-m-d H:i', $made->getTimestamp() ) : '',
                'status'            => $statuses[ 'wc-' . $o->get_status() ] ?? $o->get_status(),
                'customer'          => trim( $o->get_billing_first_name() . ' ' . $o->get_billing_last_name() ),
                'email'             => $o->get_billing_email(),
                'phone'             => $o->get_billing_phone(),
                'billing_company'   => $o->get_billing_company(),
                'billing_address_1' => $o->get_billing_address_1(),
                'billing_address_2' => $o->get_billing_address_2(),
                'billing_city'      => $o->get_billing_city(),
                'billing_state'     => $o->get_billing_state(),
                'billing_postcode'  => $o->get_billing_postcode(),
                'billing_country'   => $o->get_billing_country(),
                'shipping_name'     => trim( $o->get_shipping_first_name() . ' ' . $o->get_shipping_last_name() ),
                'shipping_company'  => $o->get_shipping_company(),
                'shipping_address_1' => $o->get_shipping_address_1(),
                'shipping_address_2' => $o->get_shipping_address_2(),
                'shipping_city'     => $o->get_shipping_city(),
                'shipping_state'    => $o->get_shipping_state(),
                'shipping_postcode' => $o->get_shipping_postcode(),
                'shipping_country'  => $o->get_shipping_country(),
                'shipping_phone'    => method_exists( $o, 'get_shipping_phone' ) ? $o->get_shipping_phone() : '',
                'product'           => '',
                'sku'               => '',
                'quantity'          => '',
                'line_total'        => '',
                'product_answers'   => '',
                'shipping_method'   => html_entity_decode( (string) $o->get_shipping_method(), ENT_QUOTES ),
                'shipping_cost'     => wc_format_decimal( $o->get_shipping_total(), wc_get_price_decimals() ),
                'coupons'           => implode( ', ', class_exists( 'Qwoo_Deals' ) ? Qwoo_Deals::named_codes( $o ) : $o->get_coupon_codes() ),
                'discount'          => wc_format_decimal( $o->get_discount_total(), wc_get_price_decimals() ),
                'tax'               => wc_format_decimal( $o->get_total_tax(), wc_get_price_decimals() ),
                'order_total'       => wc_format_decimal( $o->get_total(), wc_get_price_decimals() ),
                'currency'          => $o->get_currency(),
                'payment_method'    => html_entity_decode( (string) $o->get_payment_method_title(), ENT_QUOTES ),
                'customer_note'     => $o->get_customer_note(),
                'courier'           => (string) $o->get_meta( '_qwoo_courier' ),
                'tracking_number'   => (string) $o->get_meta( '_qwoo_tracking_number' ),
                'tracking_url'      => (string) $o->get_meta( '_qwoo_tracking_url' ),
            ];
            $items = $o->get_items( 'line_item' );
            if ( ! $items ) {
                $rows[] = array_values( $base );
                continue;
            }
            foreach ( $items as $item ) {
                $product = $item->get_product();
                $line    = $base;
                $line['product']    = html_entity_decode( (string) $item->get_name(), ENT_QUOTES );
                $line['sku']        = $product ? (string) $product->get_sku() : '';
                $line['quantity']   = (int) $item->get_quantity();
                $line['line_total'] = wc_format_decimal( (float) $item->get_total() + (float) $item->get_total_tax(), wc_get_price_decimals() );
                $line['product_answers'] = Qwoo_Product_Fields::order_item_text( $item );
                $rows[] = array_values( $line );
            }
        }
        return self::export_answer( self::$export_order_columns, $rows, $page, $total, $per );
    }

    /** { page }: approved and waiting product reviews, newest first. */
    protected static function action_reviews_export( array $params ) {
        $page  = self::export_page( $params );
        $per   = self::$export_rows_per_page;
        $args  = [ 'type' => 'review', 'post_type' => 'product', 'status' => 'all' ];
        $total = (int) get_comments( $args + [ 'count' => true ] );
        $rows  = [];
        foreach ( get_comments( $args + [ 'number' => $per, 'offset' => ( $page - 1 ) * $per, 'orderby' => 'comment_date_gmt', 'order' => 'DESC' ] ) as $c ) {
            $r      = self::review_item( $c );
            $rows[] = [
                $r['product']['name'] ?? '',
                $r['rating'] ?: '',
                $r['title'],
                $r['text'],
                $r['author'],
                $r['email'],
                self::export_time( $r['date'] ),
                $r['status'],
                $r['verified'] ? 'yes' : 'no',
                $r['reply']['text'] ?? '',
                ! empty( $r['reply']['date'] ) ? self::export_time( $r['reply']['date'] ) : '',
            ];
        }
        return self::export_answer( [ 'product', 'rating', 'title', 'text', 'name', 'email', 'date', 'status', 'verified', 'reply', 'reply_date' ], $rows, $page, $total, $per );
    }

    /** { page }: every gift card, newest first. */
    protected static function action_gift_cards_export( array $params ) {
        global $wpdb;
        $page    = self::export_page( $params );
        $per     = self::$export_rows_per_page;
        $columns = [ 'code', 'amount', 'balance', 'currency', 'status', 'order', 'buyer_name', 'buyer_email', 'from_name', 'recipient_name', 'recipient_email', 'send_date', 'sent', 'expiry', 'email_status' ];
        $t       = Qwoo_Gift_Cards::cards_table();
        if ( ! self::export_table_exists( $t ) ) {
            return self::export_answer( $columns, [], $page, 0, $per );
        }
        // Cashback credit rides on the same table (kind = 'credit'): not gift cards.
        $total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $t WHERE kind = 'gift'" );
        $list  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $t WHERE kind = 'gift' ORDER BY id DESC LIMIT %d OFFSET %d", $per, ( $page - 1 ) * $per ), ARRAY_A );
        $rows  = [];
        foreach ( $list as $c ) {
            $rows[] = [
                $c['code'],
                wc_format_decimal( $c['amount'], wc_get_price_decimals() ),
                wc_format_decimal( $c['balance'], wc_get_price_decimals() ),
                $c['currency'],
                Qwoo_Gift_Cards::state( $c ),
                (int) $c['order_id'] ?: '',
                $c['buyer_name'], $c['buyer_email'], $c['from_name'], $c['to_name'], $c['to_email'],
                self::export_time( $c['send_at'] ),
                self::export_time( $c['sent_at'] ),
                self::export_time( $c['expires_at'] ),
                $c['email_status'],
            ];
        }
        return self::export_answer( $columns, $rows, $page, $total, $per );
    }
}
