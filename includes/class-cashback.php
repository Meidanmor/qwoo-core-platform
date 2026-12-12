<?php
if ( ! defined( 'ABSPATH' ) ) exit;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;

/**
 * Cashback (Marketing → Cashback, 2026-12-12): shoppers with an account get a
 * share of what they paid back as store credit for their next orders.
 *
 * The credit rides on the gift card balance code (Qwoo_Gift_Cards): each
 * account has one hidden card (kind = 'credit' in the cards table, customer_id
 * = the account, a code nobody can type). So paying with it at checkout, the
 * "balance changed" check (409), giving it back when an order is cancelled /
 * fails / is refunded in full, and the order's totals lines are the gift card
 * code's. Credit pays before gift cards, up to the owner's share of the
 * products' total, and only when the shopper leaves "Use my credit" ticked
 * (on by default; cart/extensions, namespace qwoo-giftcard, action credit).
 *
 * Earning: when an order becomes Completed (not when paid, so returns made
 * before that never create credit), percent × the products' total after
 * discounts (with tax, without gift card lines), plus shipping when the owner
 * says so, less the part paid with credit or gift cards. Once per order.
 * A refund takes back the same share of that order's credit (all of it when
 * the order is refunded in full); never below a balance of zero: what was
 * already spent stays spent, and the order gets a note saying so.
 *
 * Expiry is per earned amount ("lot"): each credit added (earned, or added by
 * the owner) is a row in the ledger with lot_left and its own expires_at
 * (validity months from that day; 0 = never). Spending takes from the lot
 * that expires first, so the oldest credit is used first. When a lot's date
 * passes, what is left of it comes off the balance ("expired"). There is no
 * cron: lots expire when the balance is read (cart, checkout, My account, the
 * dashboard) and in the push engine's runs; the balance shown is always after
 * that check.
 *
 * Every change is a ledger row (earned, used, returned, added, removed,
 * expired, refund) with its order and reason: My account → Credit and the
 * dashboard's customer page show it. "Credit added" can start an automation
 * (qwoo_credit_added) and sends the shopper the "Credit added" store email.
 */
class Qwoo_Cashback {

    const OPTION      = 'qwoo_cashback';
    const SESSION     = 'qwoo_use_credit';   // false = the shopper unticked "Use my credit"
    const EARNED_META = '_qwoo_cb_earned';   // credit given for the order (once)
    const LOT_META    = '_qwoo_cb_lot';      // its ledger row (the lot a refund takes from first)
    const BACK_META   = '_qwoo_cb_back';     // credit taken back by refunds so far
    const LOTS_META   = '_qwoo_cb_lots';     // [ lot id => amount ] the order's credit came from
    const MONTHS      = [ 0, 3, 6, 12, 18, 24, 36 ];
    const MAX_ADJUST  = 100000;

    public static function init() {
        add_action( 'woocommerce_order_status_completed', [ __CLASS__, 'on_completed' ], 30, 2 );
        add_action( 'woocommerce_order_refunded', [ __CLASS__, 'on_refunded' ], 30, 2 );
        add_action( 'qwoo_gc_moved', [ __CLASS__, 'on_moved' ], 10, 3 );
        add_action( 'rest_api_init', [ __CLASS__, 'routes' ] );
        add_action( 'qwoo_push_tick', [ __CLASS__, 'expire_sweep' ] );
    }

    private static function l( string $en, string $he ): string {
        return class_exists( 'Qwoo_I18n' ) && Qwoo_I18n::default_code() === 'he' ? $he : $en;
    }

    private static function now(): string {
        return gmdate( 'Y-m-d H:i:s' );
    }

    private static function round( $v ): float {
        return round( (float) $v, wc_get_price_decimals() );
    }

    private static function money( float $v ): string {
        return html_entity_decode( wp_strip_all_tags( wc_price( $v ) ), ENT_QUOTES );
    }

    private static function minor( $v ): string {
        return (string) (int) round( (float) $v * ( 10 ** wc_get_price_decimals() ) );
    }

    private static function iso( $gmt ): string {
        return $gmt ? gmdate( 'c', strtotime( $gmt . ' UTC' ) ) : '';
    }

    /* ---------------- settings ---------------- */

    public static function defaults(): array {
        return [ 'on' => false, 'percent' => 10, 'shipping' => false, 'months' => 12, 'max_share' => 100, 'notice' => true, 'notice_text' => '' ];
    }

    public static function default_notice(): string {
        return self::l( 'Shoppers with an account get {percent} of their purchase back as credit for their next order. {login}', 'קונים עם חשבון מקבלים {percent} מהקנייה בחזרה כקרדיט לקנייה הבאה. {login}' );
    }

    public static function settings(): array {
        $s = get_option( self::OPTION, [] );
        return self::clean( is_array( $s ) ? $s : [] );
    }

    public static function clean( $in ): array {
        $in  = is_array( $in ) ? $in : [];
        $d   = self::defaults();
        $out = [
            'on'          => array_key_exists( 'on', $in ) ? ! empty( $in['on'] ) : $d['on'],
            'percent'     => isset( $in['percent'] ) ? round( max( 1, min( 50, (float) $in['percent'] ) ), 2 ) : $d['percent'],
            'shipping'    => array_key_exists( 'shipping', $in ) ? ! empty( $in['shipping'] ) : $d['shipping'],
            'months'      => isset( $in['months'] ) && in_array( (int) $in['months'], self::MONTHS, true ) ? (int) $in['months'] : $d['months'],
            'max_share'   => isset( $in['max_share'] ) ? max( 1, min( 100, (int) $in['max_share'] ) ) : $d['max_share'],
            'notice'      => array_key_exists( 'notice', $in ) ? ! empty( $in['notice'] ) : $d['notice'],
            'notice_text' => mb_substr( trim( sanitize_textarea_field( (string) ( $in['notice_text'] ?? '' ) ) ), 0, 300 ),
        ];
        if ( floor( $out['percent'] ) == $out['percent'] ) $out['percent'] = (int) $out['percent'];
        return $out;
    }

    /** Saves what was sent; the rest stays. */
    public static function save( array $p ): array {
        $now = self::settings();
        $new = self::clean( array_merge( $now, array_intersect_key( $p, self::defaults() ) ) );
        update_option( self::OPTION, $new, false );
        // The storefront reads the percent from the live pointer (site_fields).
        if ( class_exists( 'Qwoo_Site_Content' ) ) Qwoo_Site_Content::write_pointer();
        return self::dashboard_state();
    }

    /** For the live pointer (current.json): { cashback: { percent } } while cashback is on, else nothing. */
    public static function site_fields(): array {
        $s = self::settings();
        return $s['on'] && (float) $s['percent'] > 0 ? [ 'cashback' => [ 'percent' => (float) $s['percent'] ] ] : [];
    }

    private static function pct_label( array $s ): string {
        return rtrim( rtrim( number_format( (float) $s['percent'], 2, '.', '' ), '0' ), '.' ) . '%';
    }

    /* ---------------- tables ---------------- */

    public static function table(): string {
        global $wpdb;
        return $wpdb->prefix . 'qwoo_credit_log';
    }

    /** Called by Qwoo_Gift_Cards::install_tables(). */
    public static function install_tables() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $t = self::table();
        dbDelta( "CREATE TABLE $t (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        user_id BIGINT UNSIGNED NOT NULL,
        card_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
        type VARCHAR(12) NOT NULL,
        amount DECIMAL(14,4) NOT NULL DEFAULT 0,
        lot_left DECIMAL(14,4) NULL,
        expires_at DATETIME NULL,
        order_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
        note VARCHAR(255) NOT NULL DEFAULT '',
        who VARCHAR(80) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL,
        PRIMARY KEY  (id),
        KEY user_id (user_id, id),
        KEY lots (user_id, lot_left),
        KEY order_id (order_id)
        ) " . $wpdb->get_charset_collate() . ';' );
    }

    private static function ledger( int $user, int $card, string $type, float $amount, int $order_id = 0, string $note = '', string $who = '', ?float $lot = null, ?string $expires = null ): int {
        global $wpdb;
        $wpdb->insert( self::table(), [
            'user_id'    => $user,
            'card_id'    => $card,
            'type'       => $type,
            'amount'     => $amount,
            'lot_left'   => $lot,
            'expires_at' => $expires,
            'order_id'   => $order_id,
            'note'       => mb_substr( $note, 0, 255 ),
            'who'        => mb_substr( $who, 0, 80 ),
            'created_at' => self::now(),
        ] );
        return (int) $wpdb->insert_id;
    }

    /* ---------------- the account's credit card ---------------- */

    /** The account's hidden credit card; made on the first credit when $make. */
    public static function card_for( int $user, bool $make = false ): ?array {
        global $wpdb;
        if ( $user <= 0 ) return null;
        $t   = Qwoo_Gift_Cards::cards_table();
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t WHERE kind = 'credit' AND customer_id = %d ORDER BY id LIMIT 1", $user ), ARRAY_A );
        if ( $row || ! $make ) return $row ?: null;
        $u   = get_userdata( $user );
        $now = self::now();
        // A code that can never be typed at checkout (not the gift card pattern): the card is spent only by its account.
        $ok  = $wpdb->insert( $t, [
            'code'         => substr( 'CR' . $user . '-' . bin2hex( random_bytes( 5 ) ), 0, 20 ),
            'kind'         => 'credit',
            'status'       => 'active',
            'amount'       => 0,
            'balance'      => 0,
            'currency'     => get_woocommerce_currency(),
            'customer_id'  => $user,
            'buyer_name'   => $u ? (string) $u->display_name : '',
            'buyer_email'  => $u ? (string) $u->user_email : '',
            'email_status' => 'none',
            'send_at'      => $now,
            'sent_at'      => $now,
            'created_at'   => $now,
            'updated_at'   => $now,
        ] );
        if ( ! $ok ) return null;
        return Qwoo_Gift_Cards::card( (int) $wpdb->insert_id );
    }

    /** The account's balance now (after expiring what is due). */
    public static function balance( int $user ): float {
        self::expire_due( $user );
        $card = self::card_for( $user );
        return $card ? max( 0.0, (float) $card['balance'] ) : 0.0;
    }

    /* ---------------- moving credit ---------------- */

    /** Adds credit as a new lot. Returns the ledger row id (0 = nothing added). */
    public static function credit( int $user, float $amount, string $type, int $order_id = 0, string $note = '', string $who = '' ): int {
        global $wpdb;
        $amount = self::round( $amount );
        if ( $user <= 0 || $amount <= 0 ) return 0;
        $card = self::card_for( $user, true );
        if ( ! $card ) return 0;
        $wpdb->query( $wpdb->prepare( 'UPDATE ' . Qwoo_Gift_Cards::cards_table() . " SET balance = balance + %f, amount = amount + %f, status = 'active', updated_at = %s WHERE id = %d", $amount, $amount, self::now(), (int) $card['id'] ) );
        $months  = (int) self::settings()['months'];
        $expires = $months > 0 ? gmdate( 'Y-m-d H:i:s', strtotime( '+' . $months . ' months' ) ) : null;
        $id      = self::ledger( $user, (int) $card['id'], $type, $amount, $order_id, $note, $who, $amount, $expires );
        if ( $id ) {
            self::tell_shopper( $user, $amount, $expires );
            do_action( 'qwoo_credit_added', $user, $amount, $type, $order_id, $id );
        }
        return $id;
    }

    /**
     * Takes up to $amount off the balance (never below zero), from the lot that
     * expires first ($prefer's lot first). Returns what was taken.
     */
    public static function debit( int $user, float $amount, string $type, int $order_id = 0, string $note = '', string $who = '', int $prefer = 0 ): float {
        global $wpdb;
        $amount = self::round( $amount );
        if ( $user <= 0 || $amount <= 0 ) return 0.0;
        for ( $try = 0; $try < 3; $try++ ) {
            $card = self::card_for( $user );
            if ( ! $card ) return 0.0;
            $take = self::round( min( $amount, (float) $card['balance'] ) );
            if ( $take <= 0 ) return 0.0;
            $rows = $wpdb->query( $wpdb->prepare( 'UPDATE ' . Qwoo_Gift_Cards::cards_table() . ' SET balance = balance - %f, updated_at = %s WHERE id = %d AND balance >= %f', $take, self::now(), (int) $card['id'], $take - 0.00001 ) );
            if ( $rows === 1 ) {
                self::consume( $user, $take, $prefer );
                self::ledger( $user, (int) $card['id'], $type, -$take, $order_id, $note, $who );
                return $take;
            }
        }
        return 0.0;
    }

    /** Takes $amount from the lots, the one that expires first first ($prefer first of all). [ lot id => amount ]. */
    private static function consume( int $user, float $amount, int $prefer = 0 ): array {
        global $wpdb;
        $t    = self::table();
        $lots = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, lot_left FROM $t WHERE user_id = %d AND lot_left > 0 ORDER BY (id = %d) DESC, (expires_at IS NULL), expires_at, id LIMIT 500", $user, $prefer ), ARRAY_A );
        $out  = [];
        foreach ( $lots as $lot ) {
            if ( $amount <= 0 ) break;
            $take = self::round( min( (float) $lot['lot_left'], $amount ) );
            if ( $take <= 0 ) continue;
            $wpdb->query( $wpdb->prepare( "UPDATE $t SET lot_left = GREATEST(0, lot_left - %f) WHERE id = %d", $take, (int) $lot['id'] ) );
            $out[ (int) $lot['id'] ] = $take;
            $amount = self::round( $amount - $take );
        }
        return $out;
    }

    /** Lots whose date passed: what is left of each comes off the balance. */
    public static function expire_due( int $user = 0, int $limit = 50 ): int {
        global $wpdb;
        $t     = self::table();
        $where = $user ? $wpdb->prepare( ' AND user_id = %d', $user ) : '';
        $due   = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, user_id, card_id, lot_left FROM $t WHERE lot_left > 0 AND expires_at IS NOT NULL AND expires_at <= %s$where ORDER BY expires_at LIMIT %d", self::now(), $limit ), ARRAY_A );
        $n     = 0;
        foreach ( $due as $lot ) {
            // The lot is closed first (once, also with two requests at the same moment).
            $rows = $wpdb->query( $wpdb->prepare( "UPDATE $t SET lot_left = 0 WHERE id = %d AND lot_left = %f", (int) $lot['id'], (float) $lot['lot_left'] ) );
            if ( $rows !== 1 ) continue;
            $card = Qwoo_Gift_Cards::card( (int) $lot['card_id'] );
            $take = $card ? self::round( min( (float) $lot['lot_left'], max( 0, (float) $card['balance'] ) ) ) : 0.0;
            if ( $take > 0 ) {
                $wpdb->query( $wpdb->prepare( 'UPDATE ' . Qwoo_Gift_Cards::cards_table() . ' SET balance = GREATEST(0, balance - %f), updated_at = %s WHERE id = %d', $take, self::now(), (int) $lot['card_id'] ) );
                self::ledger( (int) $lot['user_id'], (int) $lot['card_id'], 'expired', -$take );
                $n++;
            }
        }
        return $n;
    }

    public static function expire_sweep() {
        self::expire_due( 0, 200 );
    }

    /**
     * The gift card code took credit for an order (delta < 0) or gave it back
     * (delta > 0). Fired by Qwoo_Gift_Cards::take_for / give_back for every card;
     * only the credit cards matter here.
     */
    public static function on_moved( $card_id, $delta, $order ) {
        $card = Qwoo_Gift_Cards::card( (int) $card_id );
        if ( ! $card || ( $card['kind'] ?? 'gift' ) !== 'credit' || ! $order instanceof WC_Order ) return;
        $user  = (int) $card['customer_id'];
        $delta = self::round( $delta );
        if ( $delta < 0 ) {
            $lots = self::consume( $user, -$delta );
            $was  = (array) ( $order->get_meta( self::LOTS_META ) ?: [] );
            foreach ( $lots as $id => $amt ) $was[ $id ] = self::round( ( $was[ $id ] ?? 0 ) + $amt );
            $order->update_meta_data( self::LOTS_META, $was );
            $order->save_meta_data();
            self::ledger( $user, (int) $card_id, 'used', $delta, $order->get_id() );
            return;
        }
        if ( $delta <= 0 ) return;
        global $wpdb;
        // Back into the lots it came from (an expired lot then expires again on the next check).
        $left = $delta;
        foreach ( (array) ( $order->get_meta( self::LOTS_META ) ?: [] ) as $id => $amt ) {
            $back = self::round( min( (float) $amt, $left ) );
            if ( $back <= 0 ) continue;
            $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . ' SET lot_left = COALESCE(lot_left, 0) + %f WHERE id = %d', $back, (int) $id ) );
            $left = self::round( $left - $back );
        }
        $order->delete_meta_data( self::LOTS_META );
        $order->save_meta_data();
        $months  = (int) self::settings()['months'];
        $expires = $months > 0 ? gmdate( 'Y-m-d H:i:s', strtotime( '+' . $months . ' months' ) ) : null;
        self::ledger( $user, (int) $card_id, 'returned', $delta, $order->get_id(), '', '', $left > 0 ? $left : null, $left > 0 ? $expires : null );
    }

    /* ---------------- checkout ---------------- */

    /** Whether the shopper wants their credit used (on unless they unticked it). */
    public static function wants(): bool {
        $v = WC()->session ? WC()->session->get( self::SESSION, null ) : null;
        return $v === null ? true : (bool) $v;
    }

    public static function set_wanted( bool $on ): void {
        if ( WC()->session ) WC()->session->set( self::SESSION, $on );
    }

    /**
     * What the account's credit pays of the cart / order (Qwoo_Gift_Cards::allocate):
     * [ id, code, amount, balance, credit ] or null. $products: the products'
     * total after discounts (no gift card lines), $payable: what cards may pay.
     */
    public static function for_cart( int $user, float $products, float $payable ): ?array {
        if ( $user <= 0 || $payable <= 0 || ! self::wants() ) return null;
        $card = self::card_for( $user );
        if ( ! $card || (float) $card['balance'] <= 0 ) return null;
        self::expire_due( $user );
        $card = self::card_for( $user );
        $cap  = $products * self::settings()['max_share'] / 100;
        $use  = self::round( min( (float) $card['balance'], $cap, $payable ) );
        if ( $use <= 0 ) return null;
        return [ 'id' => (int) $card['id'], 'code' => (string) $card['code'], 'amount' => $use, 'balance' => (float) $card['balance'], 'credit' => true ];
    }

    /** cart/extensions { namespace: qwoo-giftcard, data: { action: credit, on } }. */
    public static function cart_update( array $data ): void {
        if ( ! is_user_logged_in() ) {
            throw new RouteException( 'qwoo_credit_login', esc_html( self::l( 'Sign in to use your credit.', 'כדי להשתמש בקרדיט צריך להתחבר.' ) ), 401 );
        }
        self::set_wanted( ! empty( $data['on'] ) );
    }

    /**
     * The cart's extensions.qwoo_giftcard.credit: what the storefront shows by
     * the totals (notice for visitors, "Use my credit", what this order earns).
     * Amounts in the smallest currency unit, like the Store API. Null when the
     * store gives no cashback and the shopper has no credit.
     */
    public static function cart_info( array $alloc, ?WC_Cart $cart ): ?array {
        $s    = self::settings();
        $user = get_current_user_id();
        $bal  = $user ? self::balance( $user ) : 0.0;
        if ( ! $s['on'] && $bal <= 0 ) return null;
        $used = 0.0;
        $paid = 0.0;
        foreach ( $alloc as $a ) {
            $paid += (float) $a['amount'];
            if ( ! empty( $a['credit'] ) ) $used += (float) $a['amount'];
        }
        $earn = 0.0;
        // What this cart gives back: for a visitor too ("Sign in and get ₪X back", Cart Totals / Order Summary).
        if ( $s['on'] && $cart ) {
            $base = Qwoo_Gift_Cards::cart_products( $cart );
            if ( $s['shipping'] ) $base += (float) $cart->get_shipping_total() + (float) $cart->get_shipping_tax();
            $earn = self::round( max( 0, $base - $paid ) * $s['percent'] / 100 );
        }
        $notice = '';
        if ( $s['on'] && $s['notice'] && ! $user ) {
            $notice = str_replace( '{percent}', self::pct_label( $s ), $s['notice_text'] !== '' ? $s['notice_text'] : self::default_notice() );
        }
        return [
            'on'        => (bool) $s['on'],
            'signed_in' => (bool) $user,
            'percent'   => $s['percent'],
            'balance'   => self::minor( $bal ),
            'use'       => self::wants(),
            'amount'    => self::minor( $used ),
            'earn'      => self::minor( $user ? $earn : 0 ),
            'could_earn'=> self::minor( $earn ), // visitors: what signing in would give back
            'max_share' => (int) $s['max_share'],
            'notice'    => $notice, // {login} stays: the storefront makes it the sign-in link
        ];
    }

    /* ---------------- earning and refunds ---------------- */

    /** What the order's cashback counts: products after discounts (+ shipping), less what credit / gift cards paid. */
    public static function base_for( WC_Order $order ): float {
        $s    = self::settings();
        $base = 0.0;
        foreach ( $order->get_items() as $item ) {
            if ( ! $item instanceof WC_Order_Item_Product || $item->get_meta( Qwoo_Gift_Cards::ORDER_ITEM ) ) continue;
            $base += (float) $item->get_total() + (float) $item->get_total_tax();
        }
        if ( $s['shipping'] ) $base += (float) $order->get_shipping_total() + (float) $order->get_shipping_tax();
        foreach ( (array) ( $order->get_meta( Qwoo_Gift_Cards::USED_META ) ?: [] ) as $u ) $base -= (float) ( $u['amount'] ?? 0 );
        return max( 0.0, self::round( $base ) );
    }

    public static function on_completed( $order_id, $order = null ) {
        if ( ! $order instanceof WC_Order ) $order = wc_get_order( $order_id );
        if ( ! $order || $order->get_type() !== 'shop_order' || $order->get_meta( self::EARNED_META ) !== '' ) return;
        $s    = self::settings();
        $user = (int) $order->get_customer_id();
        if ( ! $s['on'] || $user <= 0 ) return;
        $total = (float) $order->get_total();
        // Refunded before it was completed: only the part that stayed paid earns.
        $kept  = $total > 0 ? max( 0.0, 1 - (float) $order->get_total_refunded() / $total ) : 1.0;
        $earn  = self::round( self::base_for( $order ) * $s['percent'] / 100 * $kept );
        $order->update_meta_data( self::EARNED_META, (string) $earn );
        $order->save_meta_data();
        if ( $earn <= 0 ) return;
        $lot = self::credit( $user, $earn, 'earned', $order->get_id() );
        if ( ! $lot ) return;
        $order->update_meta_data( self::LOT_META, $lot );
        $order->save_meta_data();
        $order->add_order_note( sprintf( self::l( 'Cashback: %s credit added to the customer\'s account.', 'קאשבק: %s קרדיט נוסף לחשבון של הלקוח.' ), self::money( $earn ) ) );
    }

    /** A refund takes back its share of the order's credit (all of what's left on a full refund). */
    public static function on_refunded( $order_id, $refund_id ) {
        $order = wc_get_order( $order_id );
        if ( ! $order ) return;
        $earned = (float) $order->get_meta( self::EARNED_META );
        if ( $earned <= 0 ) return;
        $back   = (float) $order->get_meta( self::BACK_META );
        $open   = self::round( $earned - $back );
        if ( $open <= 0 ) return;
        $refund = wc_get_order( $refund_id );
        $amount = $refund ? (float) $refund->get_amount() : 0.0;
        $total  = (float) $order->get_total();
        $take   = ( $total <= 0 || (float) $order->get_remaining_refund_amount() <= 0 ) ? $open : self::round( min( $open, $earned * $amount / $total ) );
        if ( $take <= 0 ) return;
        $order->update_meta_data( self::BACK_META, (string) self::round( $back + $take ) );
        $order->save_meta_data();
        $user  = (int) $order->get_customer_id();
        $taken = self::debit( $user, $take, 'refund', $order->get_id(), '', '', (int) $order->get_meta( self::LOT_META ) );
        if ( $taken + 0.00001 >= $take ) {
            $order->add_order_note( sprintf( self::l( 'Cashback: %s credit taken back for the refund.', 'קאשבק: %s קרדיט הורד בגלל הזיכוי.' ), self::money( $taken ) ) );
        } else {
            $order->add_order_note( sprintf( self::l( 'Cashback: the refund should take back %1$s credit, but the customer had only %2$s left (the rest was already spent). Nothing more was taken.', 'קאשבק: הזיכוי היה אמור להוריד %1$s קרדיט, אבל ללקוח נשארו רק %2$s (השאר כבר נוצל). לא הורד יותר מזה.' ), self::money( $take ), self::money( $taken ) ) );
        }
    }

    /* ---------------- the shopper's email ---------------- */

    private static function tell_shopper( int $user, float $amount, ?string $expires ): void {
        $u = get_userdata( $user );
        if ( ! $u || ! is_email( $u->user_email ) || ! class_exists( 'Qwoo_Store_Emails' ) ) return;
        $args = self::email_args( $user, $amount, $expires );
        Qwoo_Store_Emails::send_own( 'credit_added', (string) $u->user_email, self::l( 'You have {credit_amount} credit at {store_name}', 'יש לך {credit_amount} קרדיט ב{store_name}' ), $args );
    }

    public static function email_args( int $user, float $amount, ?string $expires ): array {
        $u = get_userdata( $user );
        $card = self::card_for( $user );
        return [
            'first_name'     => $u ? (string) ( $u->first_name ?: $u->display_name ) : '',
            'credit_amount'  => self::money( $amount ),
            'credit_balance' => self::money( $card ? (float) $card['balance'] : $amount ),
            'credit_expiry'  => $expires ? wp_date( get_option( 'date_format' ), strtotime( $expires . ' UTC' ) ) : self::l( 'no end date', 'ללא תאריך תפוגה' ),
        ];
    }

    /* ---------------- My account → Credit ---------------- */

    public static function routes() {
        register_rest_route( 'qwoo/v1', '/my-credit', [ 'methods' => 'GET', 'callback' => [ __CLASS__, 'rest_mine' ], 'permission_callback' => 'qwoo_require_login' ] );
    }

    public static function rest_mine() {
        $user = get_current_user_id();
        $s    = self::settings();
        $bal  = self::balance( $user );
        $next = self::next_expiry( $user );
        $date = static fn( $gmt ) => $gmt ? wp_date( get_option( 'date_format' ), strtotime( $gmt . ' UTC' ) ) : '';
        $res  = rest_ensure_response( [
            'on'      => (bool) $s['on'],
            'percent' => $s['percent'],
            'balance' => self::money( $bal ),
            'amount'  => $bal,
            'next'    => $next ? [ 'amount' => self::money( $next['amount'] ), 'date' => $date( $next['at'] ) ] : null,
            'history' => array_map( static fn( $e ) => [
                'type'   => $e['type'],
                'amount' => ( (float) $e['amount'] >= 0 ? '+' : '−' ) . self::money( abs( (float) $e['amount'] ) ),
                'order'  => (int) $e['order_id'],
                'date'   => $date( $e['created_at'] ),
            ], self::history( $user, 50 ) ),
        ] );
        $res->header( 'Cache-Control', 'no-store' );
        return $res;
    }

    /** The next lot to expire: { amount, at } or null. */
    public static function next_expiry( int $user ): ?array {
        global $wpdb;
        $t   = self::table();
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT expires_at, SUM(lot_left) AS amount FROM $t WHERE user_id = %d AND lot_left > 0 AND expires_at IS NOT NULL GROUP BY expires_at ORDER BY expires_at LIMIT 1", $user ), ARRAY_A );
        return $row ? [ 'amount' => (float) $row['amount'], 'at' => (string) $row['expires_at'] ] : null;
    }

    public static function history( int $user, int $limit = 50 ): array {
        global $wpdb;
        $t = self::table();
        return (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, type, amount, expires_at, order_id, note, who, created_at FROM $t WHERE user_id = %d ORDER BY id DESC LIMIT %d", $user, $limit ), ARRAY_A );
    }

    /* ---------------- the dashboard (growth cb_* operations) ---------------- */

    public static function dashboard_state(): array {
        global $wpdb;
        $s     = self::settings();
        $t     = Qwoo_Gift_Cards::cards_table();
        $l     = self::table();
        $stats = (array) $wpdb->get_row( "SELECT COUNT(*) AS n, COALESCE(SUM(balance), 0) AS open FROM $t WHERE kind = 'credit' AND balance > 0", ARRAY_A );
        $given = (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(amount), 0) FROM $l WHERE type = 'earned' AND created_at >= %s", gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ) ) );
        return [
            'settings'       => $s,
            'default_notice' => self::default_notice(),
            'months'         => self::MONTHS,
            'currency'       => get_woocommerce_currency(),
            'stats'          => [ 'people' => (int) ( $stats['n'] ?? 0 ), 'open' => (float) ( $stats['open'] ?? 0 ), 'earned_30' => $given ],
        ];
    }

    /** A customer's credit for the dashboard: balance, next expiry, history. */
    public static function customer( int $user ): array {
        $bal  = self::balance( $user );
        $next = self::next_expiry( $user );
        return [
            'account'  => true,
            'on'       => (bool) self::settings()['on'],
            'balance'  => $bal,
            'currency' => get_woocommerce_currency(),
            'next'     => $next ? [ 'amount' => $next['amount'], 'at' => self::iso( $next['at'] ) ] : null,
            'history'  => array_map( static fn( $e ) => [
                'type'     => $e['type'],
                'amount'   => (float) $e['amount'],
                'order_id' => (int) $e['order_id'],
                'note'     => (string) $e['note'],
                'who'      => (string) $e['who'],
                'expires'  => self::iso( $e['expires_at'] ),
                'at'       => self::iso( $e['created_at'] ),
            ], self::history( $user, 100 ) ),
        ];
    }

    /** { do: add | remove, amount, reason } by the owner (or the AI after the owner's OK). */
    public static function adjust( int $user, array $p, string $who ) {
        $amount = round( (float) str_replace( ',', '.', (string) ( $p['amount'] ?? '' ) ), wc_get_price_decimals() );
        if ( $amount <= 0 || $amount > self::MAX_ADJUST ) return new WP_Error( 'cb', 'Enter the amount, like 20.' );
        $reason = mb_substr( trim( sanitize_text_field( (string) ( $p['reason'] ?? '' ) ) ), 0, 200 );
        if ( $reason === '' ) return new WP_Error( 'cb', 'Write the reason, like "Sorry for the late delivery". It goes in the history.' );
        $do = (string) ( $p['do'] ?? 'add' );
        if ( $do === 'add' ) {
            if ( ! self::credit( $user, $amount, 'added', 0, $reason, $who ) ) return new WP_Error( 'cb', 'The credit couldn\'t be added. Try again.' );
        } elseif ( $do === 'remove' ) {
            $have = self::balance( $user );
            if ( $have <= 0 ) return new WP_Error( 'cb', 'This customer has no credit to remove.' );
            if ( $amount > $have + 0.00001 ) return new WP_Error( 'cb', sprintf( 'This customer has only %s credit. Remove that much or less.', self::money( $have ) ) );
            self::debit( $user, $amount, 'removed', 0, $reason, $who );
        } else {
            return new WP_Error( 'cb', 'Choose add or remove.' );
        }
        return self::customer( $user );
    }
}

Qwoo_Cashback::init();
