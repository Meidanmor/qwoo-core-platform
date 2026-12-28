<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Data exports for the owner's dashboard: orders (one row per order line),
 * customers with their addresses, reviews, email subscribers, bookings and
 * gift cards. Each action answers one page:
 *
 *   { columns: [ keys ], rows: [ [ cells in column order ] ], page, pages, total }
 *
 * The dashboard asks for page 1, 2… until page >= pages, turns the keys
 * into translated headers and writes the CSV in the browser (formulas off).
 * Nothing is written to disk here. Only what the owner already sees in the
 * dashboard goes out (no IP hashes, sign-in data or internal logs).
 *
 * export_counts: how many of each, for Settings → Copy your store →
 * Download all your data.
 */
trait Qwoo_Platform_Exports {

    /** Orders per page (each can have several lines), and rows per page for the others. */
    protected static $export_rows_per_page   = 500;

    protected static function export_page( array $params ) {
        return max( 1, min( 10000, (int) ( $params['page'] ?? 1 ) ) );
    }

    protected static function export_answer( array $columns, array $rows, $page, $total, $per ) {
        return [
            'columns' => $columns,
            'rows'    => $rows,
            'page'    => $page,
            'pages'   => max( 1, (int) ceil( $total / $per ) ),
            'total'   => (int) $total,
        ];
    }

    /** A time from the database (UTC) in the store's own time; '' when empty. */
    protected static function export_time( $utc ) {
        if ( empty( $utc ) || $utc === '0000-00-00 00:00:00' ) {
            return '';
        }
        $ts = is_numeric( $utc ) ? (int) $utc : strtotime( $utc . ' UTC' );
        return $ts ? wp_date( 'Y-m-d H:i', $ts ) : '';
    }

    protected static function export_table_exists( $table ) {
        global $wpdb;
        return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table;
    }

    /* ---------------- customers ---------------- */

    protected static $export_address_parts = [ 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country' ];

    /**
     * { page, bookers }: every customer (accounts, guests and, unless bookers is 0, people who only
     * booked, as the Customers list), A–Z, with billing and shipping addresses.
     */
    protected static function action_customers_export( array $params ) {
        $page = self::export_page( $params );
        $per  = self::$export_rows_per_page;
        $all  = array_values( self::customer_groups( self::customer_with_bookers( $params ) ) );
        usort( $all, static fn( $a, $b ) => strcasecmp( $a['name'] ?: $a['email'], $b['name'] ?: $b['email'] ) );
        $part = array_slice( $all, ( $page - 1 ) * $per, $per );

        $columns = [ 'name', 'email', 'phone', 'account', 'orders', 'spent', 'currency', 'first_order', 'last_order', 'joined' ];
        foreach ( [ 'billing', 'shipping' ] as $kind ) {
            $columns[] = $kind . '_name';
            foreach ( self::$export_address_parts as $p ) {
                $columns[] = $kind . '_' . $p;
            }
        }
        $currency = qwoo_currency();
        $day      = static fn( $ts ) => $ts ? wp_date( 'Y-m-d', (int) $ts ) : '';
        $rows     = [];
        foreach ( $part as $c ) {
            $row = [ $c['name'], $c['email'], $c['phone'], $c['account'] ? 'yes' : 'no', (int) $c['orders'], $c['spent'], $currency, $day( $c['first'] ?? 0 ), $c['orders'] ? $day( $c['last'] ?? 0 ) : '', $day( $c['registered'] ?? 0 ) ];
            $addr = self::export_customer_addresses( (string) $c['key'] );
            foreach ( [ 'billing', 'shipping' ] as $kind ) {
                $row[] = trim( ( $addr[ $kind ]['first_name'] ?? '' ) . ' ' . ( $addr[ $kind ]['last_name'] ?? '' ) );
                foreach ( self::$export_address_parts as $p ) {
                    $row[] = (string) ( $addr[ $kind ][ $p ] ?? '' );
                }
            }
            $rows[] = $row;
        }
        return self::export_answer( $columns, $rows, $page, count( $all ), $per );
    }

    /** An account's saved addresses, or a guest's from their latest order ('g<order id>'). */
    protected static function export_customer_addresses( $key ) {
        $out = [ 'billing' => [], 'shipping' => [] ];
        if ( preg_match( '/^u(\d+)$/', $key, $m ) ) {
            $id = (int) $m[1];
            foreach ( [ 'billing', 'shipping' ] as $kind ) {
                foreach ( array_merge( [ 'first_name', 'last_name' ], self::$export_address_parts ) as $p ) {
                    $out[ $kind ][ $p ] = (string) get_user_meta( $id, $kind . '_' . $p, true );
                }
            }
        } elseif ( preg_match( '/^g(\d+)$/', $key, $m ) ) {
            $order = qwoo_order( (int) $m[1] );
            if ( $order ) {
                $out['billing']  = $order->get_address( 'billing' );
                $out['shipping'] = $order->get_address( 'shipping' );
            }
        }
        return $out;
    }

    /* ---------------- email subscribers ---------------- */

    /** { page }: everyone on the marketing list (not the suppressed addresses), oldest first. */
    protected static function action_subscribers_export( array $params ) {
        global $wpdb;
        $page    = self::export_page( $params );
        $per     = self::$export_rows_per_page;
        $columns = [ 'email', 'name', 'status', 'source', 'consent', 'consent_date', 'unsubscribe_date', 'added' ];
        $t       = Qwoo_Email_Marketing::subs_table();
        if ( ! self::export_table_exists( $t ) ) {
            return self::export_answer( $columns, [], $page, 0, $per );
        }
        $total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $t WHERE source <> 'suppressed'" );
        $list  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT email, name, status, source, consent_text, consent_at, created, updated FROM $t WHERE source <> 'suppressed' ORDER BY id ASC LIMIT %d OFFSET %d", $per, ( $page - 1 ) * $per ), ARRAY_A );
        $rows  = [];
        foreach ( $list as $s ) {
            $rows[] = [
                $s['email'], $s['name'], $s['status'], $s['source'], $s['consent_text'],
                self::export_time( $s['consent_at'] ),
                // No own column: the last change of someone who left the list.
                $s['status'] === 'unsub' ? self::export_time( $s['updated'] ) : '',
                self::export_time( $s['created'] ),
            ];
        }
        return self::export_answer( $columns, $rows, $page, $total, $per );
    }

    /* ---------------- bookings ---------------- */

    /**
     * { page, _staff (from the platform: someone who sees only their own
     * bookings) }: every booking but holds in progress and blocked times,
     * newest start first.
     */
    protected static function action_bookings_export( array $params ) {
        global $wpdb;
        $page    = self::export_page( $params );
        $per     = self::$export_rows_per_page;
        $columns = [ 'service', 'staff', 'start', 'end', 'customer', 'phone', 'email', 'status', 'seats', 'price', 'deposit', 'currency', 'order', 'place', 'notes', 'answers', 'created' ];
        $t       = Qwoo_Appointments::bookings_table();
        if ( ! self::export_table_exists( $t ) ) {
            return self::export_answer( $columns, [], $page, 0, $per );
        }
        $where = "status NOT IN ('held','blocked')";
        $only  = (int) ( $params['_staff'] ?? 0 );
        if ( $only ) {
            $where .= $wpdb->prepare( ' AND staff_id = %d', $only );
        }
        $total    = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $t WHERE $where" );
        $list     = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $t WHERE $where ORDER BY start_utc DESC, id DESC LIMIT %d OFFSET %d", $per, ( $page - 1 ) * $per ), ARRAY_A );
        $services = [];
        $staff    = [];
        $rows     = [];
        foreach ( $list as $b ) {
            $sid = (int) $b['service_id'];
            $pid = (int) $b['staff_id'];
            if ( ! array_key_exists( $sid, $services ) ) {
                $svc              = Qwoo_Appointments::service( $sid );
                $services[ $sid ] = $svc ? (string) $svc['name'] : '';
            }
            if ( $pid && ! array_key_exists( $pid, $staff ) ) {
                $person        = Qwoo_Appointments::staff_one( $pid );
                $staff[ $pid ] = $person ? (string) $person['name'] : '';
            }
            $answers = json_decode( (string) $b['answers'], true );
            $answers = is_array( $answers ) ? implode( '; ', array_map( static function ( $k, $v ) {
                $v = is_array( $v ) ? implode( ', ', array_map( 'strval', $v ) ) : (string) $v;
                return is_int( $k ) ? $v : $k . ': ' . $v;
            }, array_keys( $answers ), $answers ) ) : '';
            $rows[] = [
                $services[ $sid ],
                $pid ? $staff[ $pid ] : '',
                self::export_time( $b['start_utc'] ),
                self::export_time( $b['end_utc'] ),
                $b['name'], $b['phone'], $b['email'], $b['status'], (int) $b['seats'],
                qwoo_decimal( $b['price'], qwoo_decimals() ),
                qwoo_decimal( $b['due_now'], qwoo_decimals() ),
                $b['currency'],
                (int) $b['order_id'] ?: '',
                $b['place'],
                (string) $b['note'],
                $answers,
                self::export_time( $b['created'] ),
            ];
        }
        return self::export_answer( $columns, $rows, $page, $total, $per );
    }

    /* ---------------- counts ---------------- */

    /** How many of each kind there is (Download all your data). */
    protected static function action_export_counts() {
        global $wpdb;
        $count = static function ( $table, $where = '1=1' ) use ( $wpdb ) {
            return self::export_table_exists( $table ) ? (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table WHERE $where" ) : 0;
        };
        $orders = qwoo_orders( [ 'type' => 'shop_order', 'status' => array_map( static fn( $s ) => substr( $s, 3 ), array_keys( qwoo_order_statuses() ) ), 'limit' => 1, 'paginate' => true, 'return' => 'ids' ] );
        $products = wp_count_posts( 'product' );
        return [
            'orders'      => (int) $orders->total,
            'products'    => (int) ( $products->publish ?? 0 ) + (int) ( $products->draft ?? 0 ) + (int) ( $products->private ?? 0 ) + (int) ( $products->pending ?? 0 ),
            'customers'   => count( self::customer_groups( true ) ),
            'reviews'     => (int) get_comments( [ 'type' => 'review', 'post_type' => 'product', 'status' => 'all', 'count' => true ] ),
            'subscribers' => $count( Qwoo_Email_Marketing::subs_table(), "source <> 'suppressed'" ),
            'bookings'    => $count( Qwoo_Appointments::bookings_table(), "status NOT IN ('held','blocked')" ),
            'gift_cards'  => QWOO_HAS_SHOP ? $count( Qwoo_Gift_Cards::cards_table(), "kind = 'gift'" ) : 0,
        ];
    }
}
