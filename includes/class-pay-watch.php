<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Keeps an eye on payments made on a payment company's page (Grow, Cardcom, PayPlus, PayPal), so money that was
 * taken always reaches its order (2026-12-29):
 *
 *   - every page opened for an order is remembered (order meta PAGES), not only the last one: a shopper who
 *     opened two pages, or changed the way to pay, can still finish on the first
 *   - an order whose page is still open is looked up by itself for three days (the push clock), so a lost notice
 *     or a closed tab doesn't lose the payment
 *   - WooCommerce's "cancel unpaid orders" asks the company first, and waits when it can't be asked
 *   - an order that was paid once is never paid again by a page that reloads (cancelled or refunded by the owner);
 *     a second payment that came in for it is written on the order
 *   - a refund whose answer got lost isn't sent again before the owner looked
 *
 * Each company's class has settle( $order, $page ) (asks about one page and completes the order) and
 * ask( $order, $page ) (only asks). The page is passed along and only written on the order (use_page) once it
 * proved to be paid: WooCommerce's order objects share their meta, so a value set "just to look" would be saved.
 */
class Qwoo_Pay_Watch {

    const PAGES  = '_qwoo_pay_pages';     // [ { kind, method, title, at, id, meta: {…}, extra } ]
    const EXTRA  = '_qwoo_pay_extra';     // [ { name, sum, tx, at } ]: money that came in on top of the order's payment
    const UNSURE = '_qwoo_refund_unsure'; // { sum, at, asked }: a refund without an answer
    const ROW    = 'qwoo_pay_open_';      // option per order that is still looked up: { at, n, due }
    const LOCK   = 'qwoo_pay_lock_';

    /** The waits after a company couldn't be asked: a lasting fault isn't asked about every few minutes for days. */
    const WAITS = [ 900, 3600, 21600, 86400 ];

    /** When an open page is looked up again, in seconds after it opened. */
    const STEPS = [ 300, 900, 2400, 7200, 21600, 86400, 172800, 259200 ];

    /** The companies: class, name, the meta that names a page (the first one is its id) and the payment's number. */
    const KINDS = [
        'cardcom' => [ 'class' => 'Qwoo_Cardcom', 'name' => 'Cardcom', 'keys' => [ '_qwoo_cardcom_lp_id', '_qwoo_cardcom_terminal', '_qwoo_cardcom_test' ], 'tx' => '_qwoo_cardcom_tx_id' ],
        'grow'    => [ 'class' => 'Qwoo_Grow', 'name' => 'Grow', 'keys' => [ '_qwoo_grow_process_id', '_qwoo_grow_process_token', '_qwoo_grow_page_code', '_qwoo_grow_test' ], 'tx' => '_qwoo_grow_tx_id' ],
        'payplus' => [ 'class' => 'Qwoo_PayPlus', 'name' => 'PayPlus', 'keys' => [ '_qwoo_payplus_page_request', '_qwoo_payplus_test', '_qwoo_payplus_key' ], 'tx' => '_qwoo_payplus_tx_uid' ],
        'paypal'  => [ 'class' => 'Qwoo_PayPal', 'name' => 'PayPal', 'keys' => [ '_qwoo_paypal_order', '_qwoo_paypal_test', '_qwoo_paypal_client' ], 'tx' => '_qwoo_paypal_capture' ],
    ];

    /** The order whose refund had no answer in this request (wc_create_refund() passes on only the message of an error). */
    private static $unsure_refund = 0;

    /** The error of a refund that may have gone through. */
    public static function refund_unsure( WC_Order $order, string $text ): WP_Error {
        self::$unsure_refund = $order->get_id();
        return new WP_Error( 'qwoo_refund_unsure', $text );
    }

    public static function was_refund_unsure( WC_Order $order ): bool {
        return self::$unsure_refund === $order->get_id();
    }

    public static function init() {
        add_filter( 'woocommerce_cancel_unpaid_order', [ __CLASS__, 'before_cancel' ], 50, 2 );
        add_action( 'qwoo_push_tick', [ __CLASS__, 'tick' ] );
        add_filter( 'qwoo_push_next_due', [ __CLASS__, 'next_due' ] );
        add_action( 'woocommerce_order_refunded', [ __CLASS__, 'refunded' ], 10, 2 );
    }

    /** The company behind a payment method id, '' for others. */
    public static function kind( string $method ): string {
        if ( strpos( $method, 'cardcom_' ) === 0 ) return 'cardcom';
        if ( strpos( $method, 'grow_' ) === 0 ) return 'grow';
        if ( $method === 'payplus' ) return 'payplus';
        return $method === 'openly_paypal' ? 'paypal' : '';
    }

    /** Whether the order ever had this company's page (its way to pay may have changed since). */
    public static function has( WC_Order $order, string $kind ): bool {
        return self::kind( (string) $order->get_payment_method() ) === $kind || in_array( $kind, array_column( self::pages( $order ), 'kind' ), true );
    }

    /**
     * Paid, now or once: a cancelled or refunded order that was paid stays as the owner left it. An order that was
     * marked paid by mistake and set back to waiting (a paid date, but no payment behind it) still waits for its money.
     */
    public static function settled( WC_Order $order ): bool {
        if ( $order->is_paid() ) return true;
        if ( $order->get_date_paid() === null ) return false;
        return ! $order->has_status( [ 'pending', 'on-hold', 'failed' ] ) || (string) $order->get_transaction_id() !== '';
    }

    /* ---------------- locks ---------------- */

    /**
     * Takes a lock, or one whose holder is gone for $ttl seconds. Straight in the database, where only one request
     * can add the row: add_option() can say yes to two requests that come together. Returns what to release with, '' when taken.
     */
    private static function lock( string $name, int $ttl ): string {
        global $wpdb;
        $mine = time() . '|' . wp_generate_password( 12, false );
        if ( $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, $mine ) ) === 1 ) return $mine;
        $held = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
        if ( $held === '' || time() - (int) $held < $ttl ) return '';
        return $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $mine, $name, $held ) ) === 1 ? $mine : '';
    }

    /** Still working: the lock counts from now. False when another request took it over. */
    private static function hold( string $name, string &$mine ): bool {
        global $wpdb;
        $next = time() . '|' . wp_generate_password( 12, false );
        if ( $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $next, $name, $mine ) ) !== 1 ) return false;
        $mine = $next;
        return true;
    }

    private static function unlock( string $name, string $mine ): void {
        global $wpdb;
        $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $name, $mine ) );
    }

    /** The pages opened for the order, the newest first (an order from before this list: the one its meta names). */
    public static function pages( WC_Order $order ): array {
        $list = $order->get_meta( self::PAGES );
        $list = is_array( $list ) ? array_values( array_filter( $list, static fn( $p ) => is_array( $p ) && isset( self::KINDS[ $p['kind'] ?? '' ] ) && ! empty( $p['id'] ) ) ) : [];
        if ( ! $list ) {
            $kind = self::kind( (string) $order->get_payment_method() );
            $page = $kind !== '' ? self::page( $order, $kind ) : null;
            $made = $order->get_date_created();
            return $page ? [ [ 'at' => $made ? $made->getTimestamp() : 0 ] + $page ] : [];
        }
        return array_reverse( $list );
    }

    private static function page( WC_Order $order, string $kind ): ?array {
        $meta = [];
        foreach ( self::KINDS[ $kind ]['keys'] as $k ) $meta[ $k ] = (string) $order->get_meta( $k );
        $id = reset( $meta );
        return $id === '' ? null : [ 'kind' => $kind, 'method' => (string) $order->get_payment_method(), 'title' => (string) $order->get_payment_method_title(), 'at' => time(), 'id' => $id, 'meta' => $meta ];
    }

    /** A payment page was opened: called by start_payment() after it set the page's meta, before it saves the order. */
    public static function opened( WC_Order $order, string $kind ): void {
        $page = self::page( $order, $kind );
        if ( ! $page ) return;
        $list   = $order->get_meta( self::PAGES );
        $list   = is_array( $list ) ? array_values( array_filter( $list, static fn( $p ) => is_array( $p ) && ( $p['id'] ?? '' ) !== $page['id'] ) ) : [];
        $list[] = $page;
        $order->update_meta_data( self::PAGES, array_slice( $list, -12 ) );
        self::row( $order->get_id(), [ 'at' => time(), 'n' => 0, 'due' => time() + self::STEPS[0] ] );
        // The clock runs when something is due: let it know.
        if ( class_exists( 'Qwoo_Push_Engine' ) ) Qwoo_Push_Engine::note_due( time() + self::STEPS[0] );
    }

    private static function row( int $id, array $row ): void {
        update_option( self::ROW . $id, wp_json_encode( $row ), false );
    }

    /** What the page says for a meta key, else the order's own (settle and ask read through this). */
    public static function of( WC_Order $order, ?array $page, string $key ): string {
        return (string) ( $page['meta'][ $key ] ?? $order->get_meta( $key ) );
    }

    /** The order as it is in the database now, not a copy kept since this request began (another request may have paid it). */
    private static function fresh( int $id ): ?WC_Order {
        clean_post_cache( $id );
        // Without WooCommerce's own order tables the order's meta has a cache of its own.
        WC_Cache_Helper::invalidate_cache_group( 'object_' . $id );
        try {
            $store = WC_Data_Store::load( 'order' );
            if ( $store->has_callable( 'clear_cached_data' ) ) $store->clear_cached_data( [ $id ] );
            if ( class_exists( '\\Automattic\\WooCommerce\\Caches\\OrderCache' ) ) wc_get_container()->get( \Automattic\WooCommerce\Caches\OrderCache::class )->remove( $id );
        } catch ( Throwable $e ) {
            error_log( 'qwoo: order cache: ' . $e->getMessage() );
        }
        $order = wc_get_order( $id );
        return $order instanceof WC_Order ? $order : null;
    }

    /** This page was paid: the order's meta and way to pay follow it (the caller saves). */
    public static function use_page( WC_Order $order, ?array $page ): void {
        if ( ! $page ) return;
        foreach ( (array) $page['meta'] as $k => $v ) {
            if ( (string) $order->get_meta( $k ) !== (string) $v ) $order->update_meta_data( $k, $v );
        }
        if ( (string) $page['method'] !== '' && $order->get_payment_method() !== $page['method'] ) {
            $order->set_payment_method( $page['method'] );
            $order->set_payment_method_title( (string) $page['title'] );
        }
    }

    /**
     * Asks the companies about the order's pages and completes the order when one of them was paid in full.
     * True when the order is (or once was) paid, false when it isn't (yet), a WP_Error when a company couldn't
     * be asked or another request is asking right now. $all: every page, and a look for a second payment; else the
     * newest three.
     */
    public static function check( WC_Order $order, bool $all = true ) {
        $id   = $order->get_id();
        $lock = self::LOCK . $id;
        // One at a time per order: the company's notice, the shopper's page and the clock can meet.
        $mine = self::lock( $lock, 90 );
        if ( $mine === '' ) {
            $now = self::fresh( $id );
            // Not "not paid": the other request may be about to find the payment.
            return $now && self::settled( $now ) ? true : new WP_Error( 'qwoo_pay_busy', 'This payment is being checked right now.' );
        }
        try {
            $order = self::fresh( $id );
            if ( ! $order ) return false;
            $pages = self::pages( $order );
            if ( self::settled( $order ) ) {
                self::after_paid( $order, $pages, $all, static function () use ( $lock, &$mine ) { return self::hold( $lock, $mine ); } );
                return true;
            }
            $was   = $order->get_status();
            $error = null;
            $down  = [];
            $list  = $all ? $pages : array_slice( $pages, 0, 3 );
            // PayPal last: it takes the money only when we ask it to, so the other pages must have said no first.
            $list  = array_merge( array_filter( $list, static fn( $p ) => $p['kind'] !== 'paypal' ), array_filter( $list, static fn( $p ) => $p['kind'] === 'paypal' ) );
            // A page of another company opened in the last half hour: the shopper may be typing a card there now.
            $newest = $pages[0] ?? null;
            $typing = $newest && $newest['kind'] !== 'paypal' && time() - (int) $newest['at'] < 1800;
            foreach ( $list as $page ) {
                if ( isset( $down[ $page['kind'] ] ) ) continue;
                $o = wc_get_order( $id );
                if ( $page['kind'] === 'paypal' ) $page['hold'] = $typing || $error || self::money_in( $o );
                if ( $was === 'trash' ) {
                    // The owner threw the order away: only a payment that was made brings it back.
                    if ( $page['kind'] === 'paypal' ) continue;
                    $got = call_user_func( [ self::KINDS[ $page['kind'] ]['class'], 'ask' ], $o, $page );
                    if ( ! is_wp_error( $got ) && $got['status'] === 'open' ) continue;
                    if ( ! is_wp_error( $got ) ) {
                        $o->untrash();
                        $o = self::fresh( $id );
                        $o->add_order_note( 'A payment for this order came in after it was moved to the trash, so the order is back. Send it, or refund the payment.' );
                    }
                }
                $res = call_user_func( [ self::KINDS[ $page['kind'] ]['class'], 'settle' ], $o, $page );
                $ours = self::hold( $lock, $mine );
                if ( $res === true ) {
                    $o = self::fresh( $id );
                    if ( $o && ! self::settled( $o ) ) self::note_once( $o, '_qwoo_pay_not_open', 'This order was paid, but its status didn\'t let it be marked as paid. Change the status yourself.' );
                    if ( $was === 'cancelled' ) $o->add_order_note( 'This payment came in after the order was cancelled, so the order is open again. Send it, or refund the payment.' );
                    return true;
                }
                if ( is_wp_error( $res ) ) {
                    $error = $res;
                    $down[ $page['kind'] ] = true;
                }
                if ( ! $ours ) return new WP_Error( 'qwoo_pay_busy', 'This payment is being checked right now.' );
            }
            return $error ?? false;
        } finally {
            self::unlock( $lock, $mine );
        }
    }

    /** Money already came in for the order, in another sum or held for review: nothing more is taken by itself. */
    private static function money_in( WC_Order $order ): bool {
        foreach ( array_keys( self::KINDS ) as $k ) if ( $order->get_meta( '_qwoo_' . $k . '_sum_warned' ) === 'yes' ) return true;
        return $order->get_meta( '_qwoo_paypal_pending' ) === 'yes';
    }

    /** Money that came in on top of the order's own payment: on the order screen until the owner refunds it. */
    public static function add_extra( WC_Order $o, string $name, float $sum, string $tx ): void {
        $extra   = $o->get_meta( self::EXTRA );
        $extra   = is_array( $extra ) ? $extra : [];
        if ( $tx !== '' && in_array( $tx, array_column( $extra, 'tx' ), true ) ) return;
        $extra[] = [ 'name' => $name, 'sum' => $sum, 'tx' => $tx, 'at' => time() ];
        $o->update_meta_data( self::EXTRA, $extra );
        $o->add_order_note( sprintf( 'The customer paid twice: another payment of %s came in through %s (transaction %s). Refund it in %s.', wc_format_decimal( $sum, 2 ), $name, $tx, $name ) );
    }

    /** The order is paid: Grow's approval that didn't get through, and a second payment through another page. */
    private static function after_paid( WC_Order $order, array $pages, bool $all, callable $hold ): void {
        $paid_by = self::paid_page( $order, $pages );
        if ( $paid_by && $paid_by['kind'] === 'grow' && $order->get_meta( '_qwoo_grow_approved' ) !== 'yes' ) {
            Qwoo_Grow::settle( $order, $paid_by );
        }
        if ( ! $all ) return;
        $end  = microtime( true ) + 40;
        $down = [];
        foreach ( $pages as $page ) {
            // PayPal only takes the money when we ask it to, and we don't for a paid order.
            if ( $page['kind'] === 'paypal' || ! empty( $page['extra'] ) || ( $paid_by && $paid_by['id'] === $page['id'] ) || isset( $down[ $page['kind'] ] ) ) continue;
            if ( microtime( true ) > $end || ! $hold() ) return;
            $kind = self::KINDS[ $page['kind'] ];
            $got  = call_user_func( [ $kind['class'], 'ask' ], $order, $page );
            if ( is_wp_error( $got ) ) $down[ $page['kind'] ] = true;
            if ( is_wp_error( $got ) || ! in_array( $got['status'], [ 'paid', 'mismatch' ], true ) ) continue;
            if ( ! $hold() ) return;
            $sum  = wc_format_decimal( $got['sum'], 2 );
            $tx   = (string) ( $got['meta'][ $kind['tx'] ] ?? '' );
            $o    = self::fresh( $order->get_id() );
            $by   = (string) $o->get_transaction_id();
            // This is the payment the order already has.
            if ( $tx !== '' && ( $by === $tx || (string) $o->get_meta( $kind['tx'] ) === $tx ) ) continue;
            $list = $o->get_meta( self::PAGES );
            $list = is_array( $list ) ? $list : [];
            foreach ( $list as $i => $p ) if ( ( $p['id'] ?? '' ) === $page['id'] ) $list[ $i ]['extra'] = true;
            $o->update_meta_data( self::PAGES, $list );
            if ( ! $paid_by && $by === '' && $got['status'] === 'mismatch' ) {
                $o->add_order_note( sprintf( 'This order was marked as paid by hand, and %1$s reports a payment of %2$s for it (transaction %3$s) while its total is %4$s. Check it in %1$s.', $kind['name'], $sum, $tx, wc_format_decimal( $o->get_total(), 2 ) ) );
            } elseif ( ! $paid_by && $by === '' ) {
                // The owner marked the order as paid before the notice came: this is that payment. It can be refunded from the order now.
                self::use_page( $o, $page );
                foreach ( $got['meta'] as $k => $v ) $o->update_meta_data( $k, $v );
                $o->set_transaction_id( $tx );
                $o->add_order_note( sprintf( '%s confirms the payment of %s for this order (transaction %s).', $kind['name'], $sum, $tx ) );
                $paid_by = $page;
            } else {
                self::add_extra( $o, $kind['name'], (float) $got['sum'], $tx );
            }
            $o->save();
        }
    }

    /** The page that paid the order, null when it was paid another way. */
    private static function paid_page( WC_Order $order, array $pages ): ?array {
        $kind = self::kind( (string) $order->get_payment_method() );
        if ( $kind === '' || (string) $order->get_meta( self::KINDS[ $kind ]['tx'] ) === '' ) return null;
        $id = (string) $order->get_meta( self::KINDS[ $kind ]['keys'][0] );
        foreach ( $pages as $p ) if ( $p['id'] === $id ) return $p;
        return null;
    }

    /** WooCommerce is about to cancel an unpaid order (its stock is held too long): was it paid after all? */
    public static function before_cancel( $cancel, $order ) {
        static $start = 0;
        $start = $start ?: microtime( true );
        if ( ! $cancel || ! $order instanceof WC_Order ) return $cancel;
        $pages = self::pages( $order );
        if ( ! $pages ) return $cancel;
        // The rest waits for the next round.
        if ( microtime( true ) - $start > 25 ) return false;
        $res = self::check( $order );
        if ( $res === true || is_wp_error( $res ) && $res->get_error_code() === 'qwoo_pay_busy' ) return false;
        $now = self::fresh( $order->get_id() );
        if ( ! $now || ! $now->has_status( 'pending' ) ) return false;
        if ( is_wp_error( $res ) ) {
            if ( time() - (int) $pages[0]['at'] < DAY_IN_SECONDS ) return false;
            $now->add_order_note( sprintf( '%s didn\'t answer for a day, so it isn\'t known whether this order was paid. Look for it there.', self::KINDS[ $pages[0]['kind'] ]['name'] ) );
        }
        return $cancel;
    }

    /* ---------------- the clock ---------------- */

    private static function rows(): array {
        global $wpdb;
        $out = [];
        foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT 500", $wpdb->esc_like( self::ROW ) . '%' ), ARRAY_A ) as $r ) {
            $row = json_decode( (string) $r['option_value'], true );
            $out[ (int) substr( $r['option_name'], strlen( self::ROW ) ) ] = is_array( $row ) ? $row + [ 'at' => 0, 'n' => 0, 'due' => 0 ] : [ 'at' => 0, 'n' => 0, 'due' => 0 ];
        }
        uasort( $out, static fn( $a, $b ) => $a['due'] <=> $b['due'] );
        return $out;
    }

    public static function next_due( $due ) {
        $rows = self::rows();
        $first = $rows ? max( time() + 60, (int) reset( $rows )['due'] ) : 0;
        return $first && ( ! $due || $first < $due ) ? $first : $due;
    }

    public static function tick( $until = 0 ): void {
        if ( ! function_exists( 'wc_get_order' ) ) return;
        $end = microtime( true ) + 20;
        if ( (float) $until > 0 ) $end = min( $end, (float) $until );
        foreach ( self::rows() as $id => $row ) {
            if ( $row['due'] > time() || microtime( true ) > $end ) break;
            // Moved on first: a page that breaks the run is not tried again and again.
            self::row( $id, [ 'due' => time() + 900 ] + $row );
            $order = wc_get_order( $id );
            $res   = $order instanceof WC_Order ? self::check( $order ) : null;
            $order = $order instanceof WC_Order ? wc_get_order( $id ) : null;
            if ( ! $order || ! self::follow( $order, $row, $res ) ) delete_option( self::ROW . $id );
        }
    }

    /** Sets the order's next look; false when nothing is left to wait for. */
    private static function follow( WC_Order $order, array $row, $res ): bool {
        $age = time() - (int) $row['at'];
        if ( is_wp_error( $res ) && $age < 7 * DAY_IN_SECONDS ) {
            $busy = $res->get_error_code() === 'qwoo_pay_busy';
            $e    = (int) ( $row['e'] ?? 0 );
            self::row( $order->get_id(), [ 'due' => time() + ( $busy ? 120 : self::WAITS[ min( $e, count( self::WAITS ) - 1 ) ] ), 'e' => $busy ? $e : $e + 1 ] + $row );
            return true;
        }
        if ( self::settled( $order ) && count( self::pages( $order ) ) < 2 && ! ( self::kind( (string) $order->get_payment_method() ) === 'grow' && $order->get_meta( '_qwoo_grow_approved' ) !== 'yes' ) ) return false;
        $n = (int) $row['n'] + 1;
        while ( isset( self::STEPS[ $n ] ) && self::STEPS[ $n ] <= $age ) $n++;
        if ( isset( self::STEPS[ $n ] ) ) {
            self::row( $order->get_id(), [ 'at' => (int) $row['at'], 'n' => $n, 'due' => (int) $row['at'] + self::STEPS[ $n ] ] );
            return true;
        }
        // PayPal holds some payments for review, for days.
        if ( ! self::settled( $order ) && $order->get_meta( '_qwoo_paypal_pending' ) === 'yes' && $age < 45 * DAY_IN_SECONDS ) {
            self::row( $order->get_id(), [ 'at' => (int) $row['at'], 'n' => $n, 'due' => time() + DAY_IN_SECONDS ] );
            return true;
        }
        return false;
    }

    /* ---------------- refunds ---------------- */

    /**
     * Sends a refund ($send → true or a WP_Error, whose data has 'unsure' when no answer came back). After a lost
     * answer the next try is stopped once, so the owner looks at the company's site before sending it again.
     */
    public static function refund( WC_Order $order, $amount, string $name, callable $send ) {
        $id   = $order->get_id();
        $lock = 'qwoo_refund_lock_' . $id;
        $mine = self::lock( $lock, 90 );
        if ( $mine === '' ) return new WP_Error( 'qwoo_refund_busy', 'Another refund for this order is being sent. Try again in a minute.' );
        try {
            $o      = wc_get_order( $id );
            $unsure = $o->get_meta( self::UNSURE );
            if ( is_array( $unsure ) ) {
                $asked = (int) ( $unsure['asked'] ?? 0 );
                if ( ! $asked || time() - $asked < 20 || time() - $asked > 1800 ) {
                    if ( ! $asked || time() - $asked > 1800 ) {
                        $unsure['asked'] = time();
                        $o->update_meta_data( self::UNSURE, $unsure );
                        $o->save_meta_data();
                    }
                    return self::refund_unsure( $order, sprintf( '%1$s didn\'t answer when %2$s was refunded, so it may have gone through. Look at this payment in %1$s first. If the refund is there, record it here without sending money. If it isn\'t, send it again in half a minute.', $name, wc_format_decimal( $unsure['sum'] ?? 0, 2 ) ) );
                }
                $o->delete_meta_data( self::UNSURE );
                $o->save_meta_data();
            }
            $res = $send();
            if ( is_wp_error( $res ) && ! empty( $res->get_error_data()['unsure'] ) ) {
                $o->update_meta_data( self::UNSURE, [ 'sum' => (float) $amount, 'at' => time() ] );
                $o->save_meta_data();
                $o->add_order_note( sprintf( '%1$s didn\'t answer when %2$s was refunded. Look at this payment in %1$s before refunding again.', $name, wc_format_decimal( $amount, 2 ) ) );
                return self::refund_unsure( $order, sprintf( '%1$s didn\'t answer, so the refund may have gone through. Look at this payment in %1$s before refunding again.', $name ) );
            }
            return $res;
        } finally {
            self::unlock( $lock, $mine );
        }
    }

    /** A refund was recorded: the one without an answer is settled when it's the same sum. */
    public static function refunded( $order_id, $refund_id ): void {
        $order  = wc_get_order( $order_id );
        $refund = wc_get_order( $refund_id );
        $unsure = $order ? $order->get_meta( self::UNSURE ) : null;
        if ( is_array( $unsure ) && $refund && abs( (float) $refund->get_amount() - (float) ( $unsure['sum'] ?? 0 ) ) < 0.01 ) {
            $order->delete_meta_data( self::UNSURE );
            $order->save_meta_data();
        }
    }

    /* ---------------- the dashboard ---------------- */

    /** For the order screen: can the payment be looked up now, a payment made in test mode, money that came in twice. */
    public static function view( WC_Order $order ): array {
        $extra = $order->get_meta( self::EXTRA );
        return [
            'pay_check' => ! self::settled( $order ) && (bool) self::pages( $order ),
            'pay_extra' => is_array( $extra ) ? array_map( static fn( $e ) => [ 'name' => (string) ( $e['name'] ?? '' ), 'sum' => (float) ( $e['sum'] ?? 0 ), 'tx' => (string) ( $e['tx'] ?? '' ) ], $extra ) : [],
        ];
    }

    /** Paid in a company's test mode: no real money came in. */
    public static function test_payment( WC_Order $order ): bool {
        $kind = self::kind( (string) $order->get_payment_method() );
        return $kind !== '' && $order->get_meta( '_qwoo_' . $kind . '_test' ) === 'yes' && (string) $order->get_meta( self::KINDS[ $kind ]['tx'] ) !== '';
    }

    /** A note that is written once per order, not at every look. */
    public static function note_once( WC_Order $order, string $flag, string $text ): void {
        $o = wc_get_order( $order->get_id() );
        if ( ! $o || $o->get_meta( $flag ) === 'yes' ) return;
        $o->update_meta_data( $flag, 'yes' );
        $o->save_meta_data();
        $o->add_order_note( $text );
    }
}

Qwoo_Pay_Watch::init();
