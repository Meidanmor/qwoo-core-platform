<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * What the platform's ready-made workers read (yallaflow-ai YFAI_Workers, used by Qwoo_Platform_Dashboard):
 *
 *   worker_watch { op: stock }        products sold out, or that sell out within ~7 days by the last 30 days' pace,
 *                                      with an amount to order (enough for about 30 days). Reads only.
 *   worker_watch { op: unanswered }   Inbox conversations whose last word is the shopper's and reviews with no reply,
 *                                      waiting 24 hours or more (up to 30 days back). Reads only.
 *   growth { op: carts_report }       the abandoned carts report: checkouts left without paying (the block checkout's
 *                                      drafts), at which step, the shopping funnel, and whether the cart reminders
 *                                      (email automations, the push reminder) are on and sending. No email addresses.
 *
 * The stock and unanswered workers run without AI, every hour: answers stay small (50 items at most).
 */
trait Qwoo_Platform_Watch {

    private static function action_worker_watch( array $params ) {
        $op = (string) ( $params['op'] ?? '' );
        if ( $op === 'stock' ) {
            return self::watch_stock( max( 1, min( 30, (int) ( $params['days'] ?? 7 ) ) ) );
        }
        if ( $op === 'unanswered' ) {
            return self::watch_unanswered( max( 1, min( 168, (int) ( $params['hours'] ?? 24 ) ) ) );
        }
        return self::bad( 'Unknown watch.' );
    }

    /* ---------------- stock ---------------- */

    private static function watch_stock( int $within ): array {
        global $wpdb;
        $since = wp_date( 'Y-m-d', time() - 30 * DAY_IN_SECONDS );
        // Products and variations that track stock, plus products marked "out of stock" by hand.
        $rows = (array) $wpdb->get_results(
            "SELECT p.ID, p.post_parent, p.post_type,
                    MAX(CASE WHEN m.meta_key = '_manage_stock' THEN m.meta_value END) AS manage,
                    MAX(CASE WHEN m.meta_key = '_stock' THEN m.meta_value END) AS stock,
                    MAX(CASE WHEN m.meta_key = '_stock_status' THEN m.meta_value END) AS status
             FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key IN ('_manage_stock','_stock','_stock_status')
             WHERE p.post_type IN ('product','product_variation') AND p.post_status = 'publish'
             GROUP BY p.ID
             HAVING manage = 'yes' OR status = 'outofstock'
             LIMIT 3000",
            ARRAY_A
        );
        if ( ! $rows ) {
            return [ 'items' => [], 'tracked' => 0 ];
        }
        // Units sold in 30 days: per product from the store's own sales table, per variation from WooCommerce's lookup.
        $sold_p = [];
        if ( class_exists( 'Qwoo_Analytics' ) ) {
            $lines = Qwoo_Analytics::lines_table();
            foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT product_id, SUM(units) AS n FROM $lines WHERE paid = 1 AND day >= %s GROUP BY product_id", $since ), ARRAY_A ) as $r ) {
                $sold_p[ (int) $r['product_id'] ] = (int) $r['n'];
            }
        }
        $sold_v = [];
        $lookup = $wpdb->prefix . 'wc_order_product_lookup';
        $stats  = $wpdb->prefix . 'wc_order_stats';
        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $lookup ) ) === $lookup && $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $stats ) ) === $stats ) {
            foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT l.variation_id, SUM(l.product_qty) AS n FROM $lookup l JOIN $stats s ON s.order_id = l.order_id WHERE l.variation_id > 0 AND l.date_created >= %s AND s.status IN ('wc-processing','wc-completed','wc-on-hold') GROUP BY l.variation_id", $since . ' 00:00:00' ), ARRAY_A ) as $r ) {
                $sold_v[ (int) $r['variation_id'] ] = (int) $r['n'];
            }
        }
        $items = [];
        foreach ( $rows as $r ) {
            $id     = (int) $r['ID'];
            $var    = $r['post_type'] === 'product_variation';
            $parent = $var ? (int) $r['post_parent'] : $id;
            $managed = $r['manage'] === 'yes';
            $stock   = $managed ? (float) $r['stock'] : null;
            $out     = $managed ? $stock <= 0 : $r['status'] === 'outofstock';
            $sold    = $var ? ( $sold_v[ $id ] ?? null ) : ( $sold_p[ $id ] ?? 0 );
            $per_day = $sold !== null ? $sold / 30 : null;
            $days    = ( $managed && ! $out && $per_day ) ? $stock / $per_day : null;
            if ( ! $out && ( $days === null || $days > $within ) ) {
                continue;
            }
            $product = wc_get_product( $id );
            if ( ! $product || ( $var && ! $product->get_parent_id() ) ) {
                continue;
            }
            if ( $product->is_type( 'variable' ) && ! $managed ) {
                continue;
            }
            $suggest = $per_day ? (int) max( 1, ceil( $per_day * 30 - max( 0, (float) $stock ) ) ) : null;
            $items[] = [
                'id'        => $id,
                'product'   => $parent,
                'name'      => html_entity_decode( wp_strip_all_tags( $product->get_name() ), ENT_QUOTES, 'UTF-8' ),
                'sku'       => (string) $product->get_sku(),
                'stock'     => $stock === null ? null : (float) $stock,
                'sold_30'   => $sold,
                'per_day'   => $per_day === null ? null : round( $per_day, 2 ),
                'days_left' => $days === null ? null : round( $days, 1 ),
                'sold_out'  => $out,
                'suggest'   => $suggest,
            ];
        }
        usort( $items, static fn( $a, $b ) => [ $a['sold_out'] ? 0 : 1, $a['days_left'] ?? 0, - (int) $a['sold_30'] ] <=> [ $b['sold_out'] ? 0 : 1, $b['days_left'] ?? 0, - (int) $b['sold_30'] ] );
        return [ 'items' => array_slice( $items, 0, 50 ), 'more' => max( 0, count( $items ) - 50 ), 'tracked' => count( $rows ), 'within' => $within ];
    }

    /* ---------------- unanswered ---------------- */

    private static function watch_unanswered( int $hours ): array {
        global $wpdb;
        $before = gmdate( 'Y-m-d H:i:s', time() - $hours * HOUR_IN_SECONDS );
        $after  = gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS );
        $convs  = [];
        if ( class_exists( 'Qwoo_Inbox' ) ) {
            $t = Qwoo_Inbox::conversations();
            if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) === $t ) {
                foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, name, topic, preview, updated FROM $t WHERE status <> 'solved' AND last_author = 'shopper' AND updated <= %s AND updated >= %s ORDER BY updated ASC LIMIT 50", $before, $after ), ARRAY_A ) as $c ) {
                    $convs[] = [
                        'id'      => (int) $c['id'],
                        'name'    => self::watch_first_name( (string) $c['name'] ),
                        'topic'   => mb_substr( (string) $c['topic'], 0, 80 ),
                        'preview' => mb_substr( (string) $c['preview'], 0, 90 ),
                        'since'   => (int) strtotime( $c['updated'] . ' UTC' ),
                    ];
                }
            }
        }
        $reviews = [];
        $list    = get_comments( [
            'type'       => 'review',
            'post_type'  => 'product',
            'status'     => 'all',
            'number'     => 80,
            'orderby'    => 'comment_date_gmt',
            'order'      => 'ASC',
            'date_query' => [ [ 'column' => 'comment_date_gmt', 'before' => $before, 'after' => $after, 'inclusive' => true ] ],
        ] );
        foreach ( (array) $list as $c ) {
            if ( ! in_array( $c->comment_approved, [ '0', '1' ], true ) || ( class_exists( 'Qwoo_Reviews' ) && Qwoo_Reviews::reply_of( (int) $c->comment_ID ) ) ) {
                continue;
            }
            $reviews[] = [
                'id'      => (int) $c->comment_ID,
                'product' => html_entity_decode( wp_strip_all_tags( get_the_title( (int) $c->comment_post_ID ) ), ENT_QUOTES, 'UTF-8' ),
                'rating'  => (int) get_comment_meta( $c->comment_ID, 'rating', true ),
                'name'    => self::watch_first_name( (string) $c->comment_author ),
                'pending' => $c->comment_approved === '0',
                'since'   => (int) strtotime( $c->comment_date_gmt . ' UTC' ),
            ];
            if ( count( $reviews ) >= 50 ) {
                break;
            }
        }
        return [ 'conversations' => $convs, 'reviews' => $reviews, 'hours' => $hours ];
    }

    private static function watch_first_name( string $name ): string {
        $parts = preg_split( '/\s+/u', trim( $name ), -1, PREG_SPLIT_NO_EMPTY );
        return $parts ? mb_substr( $parts[0], 0, 40 ) : '';
    }

    /* ---------------- abandoned carts (growth op carts_report) ---------------- */

    private static function carts_report( array $p ): array {
        global $wpdb;
        $days  = max( 1, min( 31, (int) ( $p['days'] ?? 7 ) ) );
        $from  = time() - $days * DAY_IN_SECONDS;
        $wait  = class_exists( 'Qwoo_Technical_Settings' ) ? (int) Qwoo_Technical_Settings::get_abandoned_cart_threshold() : 60;
        // Checkouts left without paying: the block checkout keeps each one as a draft order.
        $drafts = wc_get_orders( [ 'status' => 'checkout-draft', 'limit' => 300, 'date_modified' => '>' . $from, 'orderby' => 'date', 'order' => 'DESC' ] );
        $steps  = [ 'contact' => 0, 'address' => 0, 'payment' => 0 ];
        $value  = 0.0;
        $email  = 0;
        $tops   = [];
        $count  = 0;
        foreach ( (array) $drafts as $o ) {
            if ( ! $o instanceof WC_Order || ! $o->get_item_count() ) {
                continue;
            }
            $modified = $o->get_date_modified() ? $o->get_date_modified()->getTimestamp() : 0;
            if ( $modified > time() - $wait * 60 ) {
                continue; // still shopping
            }
            $count++;
            $has_email = is_email( (string) $o->get_billing_email() );
            $has_addr  = trim( (string) ( $o->get_shipping_address_1() ?: $o->get_billing_address_1() ) ) !== '';
            $steps[ ! $has_email ? 'contact' : ( $has_addr ? 'payment' : 'address' ) ]++;
            $email += $has_email ? 1 : 0;
            $value += (float) $o->get_total();
            foreach ( $o->get_items() as $item ) {
                $pid = (int) $item->get_product_id();
                if ( ! isset( $tops[ $pid ] ) ) {
                    $tops[ $pid ] = [ 'id' => $pid, 'name' => html_entity_decode( wp_strip_all_tags( $item->get_name() ), ENT_QUOTES, 'UTF-8' ), 'carts' => 0, 'units' => 0 ];
                }
                $tops[ $pid ]['carts']++;
                $tops[ $pid ]['units'] += (int) $item->get_quantity();
            }
        }
        usort( $tops, static fn( $a, $b ) => $b['carts'] <=> $a['carts'] );
        // Paid orders in the same days (to compare).
        $paid = 0;
        if ( class_exists( 'Qwoo_Analytics' ) ) {
            $t    = Qwoo_Analytics::orders_table();
            $paid = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $t WHERE paid = 1 AND day >= %s", wp_date( 'Y-m-d', $from ) ) );
        }
        // The shopping funnel (visitors counted by the store, when visitor counting is on).
        $funnel = null;
        if ( class_exists( 'Qwoo_Personalization' ) ) {
            $st = Qwoo_Personalization::stats_table();
            if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $st ) ) === $st ) {
                $f = [];
                foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT item, SUM(n) AS n FROM $st WHERE metric = 'funnel' AND day >= %s GROUP BY item", wp_date( 'Y-m-d', $from ) ), ARRAY_A ) as $r ) {
                    $f[ (string) $r['item'] ] = (int) $r['n'];
                }
                if ( array_sum( $f ) > 0 ) {
                    $funnel = [ 'visited' => $f['visited'] ?? 0, 'viewed' => $f['viewed'] ?? 0, 'cart' => $f['cart'] ?? 0, 'checkout' => $f['checkout'] ?? 0, 'ordered' => $f['ordered'] ?? 0 ];
                }
            }
        }
        // The reminders: email automations started by a left cart, and the push reminder.
        $emails = [];
        if ( class_exists( 'Qwoo_Automations' ) ) {
            $runs = Qwoo_Automations::table();
            foreach ( Qwoo_Automations::flows() as $flow ) {
                if ( ( $flow['trigger']['type'] ?? '' ) !== 'cart_left' ) {
                    continue;
                }
                $started = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $runs WHERE flow_id = %s AND created >= %s", (string) $flow['id'], gmdate( 'Y-m-d H:i:s', $from ) ) );
                $sent    = [ 'sent' => 0, 'opened' => 0, 'clicked' => 0, 'orders' => 0 ];
                $subject = [];
                foreach ( (array) ( $flow['steps'] ?? [] ) as $step ) {
                    if ( ( $step['type'] ?? '' ) !== 'email' || empty( $step['campaign_id'] ) || ! class_exists( 'Qwoo_Email_Marketing' ) ) {
                        continue;
                    }
                    $s = Qwoo_Email_Marketing::campaign_stats( (int) $step['campaign_id'] );
                    foreach ( $sent as $k => $v ) {
                        $sent[ $k ] = $v + (int) ( $s[ $k ] ?? 0 );
                    }
                    $row = Qwoo_Email_Marketing::campaign_row( (int) $step['campaign_id'] );
                    if ( $row ) {
                        $subject[] = [ 'campaign_id' => (int) $step['campaign_id'], 'subject' => (string) $row['subject'] ];
                    }
                }
                $emails[] = [
                    'id'             => (string) $flow['id'],
                    'name'           => (string) ( $flow['name'] ?? '' ),
                    'on'             => ! empty( $flow['on'] ),
                    'after_minutes'  => (int) ( $flow['trigger']['minutes'] ?? 60 ),
                    'emails'         => $subject,
                    'started_period' => $started,
                    'results_all'    => $sent,
                ];
            }
        }
        $push = null;
        if ( class_exists( 'Qwoo_Push' ) ) {
            $a = Qwoo_Push::automation( 'cart_left' );
            if ( $a ) {
                $c    = class_exists( 'Qwoo_Push_Engine' ) ? (array) Qwoo_Push_Engine::counts_by_ref( 'cart_left', $days ) : [];
                $push = [ 'on' => ! empty( $a['on'] ), 'after_minutes' => (int) ( $a['wait'] ?? 0 ), 'period' => $c['cart_left'] ?? [ 'sent' => 0, 'opened' => 0, 'failed' => 0, 'waiting' => 0 ] ];
            }
        }
        return [
            'days'          => $days,
            'left'          => [ 'carts' => $count, 'value' => round( $value, 2 ), 'currency' => get_woocommerce_currency(), 'with_email' => $email, 'step' => $steps ],
            'left_note'     => 'Checkouts started and left without paying (a cart counts once it has been quiet ' . $wait . ' minutes). step: contact = left before giving an email, address = before the address, payment = at payment. Carts that never reached the checkout are only in the funnel.',
            'products'      => array_slice( $tops, 0, 10 ),
            'paid_orders'   => $paid,
            'funnel'        => $funnel,
            'email_reminders' => $emails,
            'email_allowed' => class_exists( 'Qwoo_Automations' ) ? Qwoo_Automations::allowed() : false,
            'push_reminder' => $push,
        ];
    }
}
