<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-subscription-pay.php';

/**
 * Subscriptions for any product (2026-12-12, plans/courses-round3.md section 1).
 *
 * A product (or each of its variations) is sold either with one payment or as a subscription:
 * every N day / week / month / year, until cancelled or for N payments, an optional free trial and an
 * optional sign-up fee, and whether the shopper may cancel from My account. Settings live in the
 * product's (or the variation's) meta _qwoo_sub; the editor's "How it's sold" card saves them
 * (fields.subscription, only when sent).
 *
 * One engine:
 *   - The cart charges today's part: the sign-up fee (with a trial) or the price + the fee.
 *   - When the first order is paid (processing / completed), one subscription per line, in the table
 *     qwoo_subscriptions; everything that happens to it goes into qwoo_subscription_events.
 *   - Each renewal is a new WooCommerce order (pending): emails, invoices and analytics work as for any order.
 *     It is charged by the provider's saved card (Qwoo_Sub_Pay: Stripe, Cardcom; Grow falls back for now),
 *     or the shopper gets a "payment due" email with a pay link (/pay/<order>?key=… on the storefront).
 *   - A payment that doesn't go through is tried again after 1, 3 and 7 days (Settings → Subscriptions), then
 *     the subscription is paused (access off, paying the open order brings it back) or cancelled.
 *   - Courses: a course product sold as a subscription opens the course while the subscription is active
 *     (trial / active / due); paused, cancelled (after the paid time) and ended close it.
 *
 * No cron: tick() runs from the platform's workers clock (signed action subscriptions_tick, only for stores
 * that told the platform a due time: POST /stores/{id}/subscriptions-due) and from the store's own
 * qwoo_push_tick. One run at a time (an option lock), each row claimed before it is charged, and every
 * charge carries an idempotency key per order and attempt, so two wake-ups never charge twice.
 */
class Qwoo_Subscriptions {

    const OPTION     = 'qwoo_subscriptions';
    const META       = '_qwoo_sub';          // product / variation: the plan
    const ITEM_META  = '_qwoo_sub_plan';     // order line: the plan + the recurring unit price, as bought
    const ORDER_META = '_qwoo_sub_id';       // renewal order → its subscription
    const ORIGIN_META = '_qwoo_sub_made';    // first order: subscriptions were made (once)
    const LOCK       = 'qwoo_subs_lock';
    const TOLD       = 'qwoo_subs_told';     // the due time the platform was last told
    const UNITS      = [ 'day', 'week', 'month', 'year' ];
    const STATUSES   = [ 'trial', 'active', 'due', 'paused', 'cancelled', 'ended' ];
    /** Statuses that keep access open (a payment being retried keeps it until the last retry). */
    const OPEN       = [ 'trial', 'active', 'due' ];

    private static $told_queued = false;

    public static function init() {
        add_action( 'woocommerce_before_calculate_totals', [ __CLASS__, 'cart_prices' ], 30 );
        add_action( 'woocommerce_checkout_create_order_line_item', [ __CLASS__, 'line_item' ], 20, 4 );
        add_filter( 'woocommerce_available_payment_gateways', [ __CLASS__, 'gateways' ], 50 );
        add_action( 'woocommerce_order_status_processing', [ __CLASS__, 'order_paid' ], 15 );
        add_action( 'woocommerce_order_status_completed', [ __CLASS__, 'order_paid' ], 15 );
        add_action( 'woocommerce_order_status_cancelled', [ __CLASS__, 'order_undone' ], 15 );
        add_action( 'woocommerce_order_status_refunded', [ __CLASS__, 'order_undone' ], 15 );
        add_action( 'woocommerce_blocks_loaded', [ __CLASS__, 'store_api' ] );
        add_action( 'rest_api_init', [ __CLASS__, 'routes' ] );
        add_action( 'qwoo_push_tick', [ __CLASS__, 'push_tick' ] );
        add_filter( 'qwoo_push_next_due', [ __CLASS__, 'push_next_due' ] );
        // Openly Courses: a renewal order opens nothing by itself; the subscription decides (set_access).
        add_filter( 'qwoo_courses_skip_order', static fn( $skip, $order ) => $skip || ( $order instanceof WC_Order && $order->get_meta( self::ORDER_META ) ), 10, 2 );
        // Products list badges and the type filter (Qwoo_Platform_Dashboard::product_kinds / product_kind_ids).
        add_filter( 'qwoo_product_kinds', [ __CLASS__, 'kinds' ], 10, 2 );
        add_filter( 'qwoo_product_kind_ids', [ __CLASS__, 'kind_ids' ], 10, 2 );
        add_action( 'transition_post_status', [ __CLASS__, 'product_status' ], 20, 3 );
        Qwoo_Sub_Pay::init();
    }

    /* ---------------- small helpers ---------------- */

    private static function l( string $en, string $he ): string {
        return class_exists( 'Qwoo_I18n' ) && Qwoo_I18n::default_code() === 'he' ? $he : $en;
    }

    private static function now(): string {
        return gmdate( 'Y-m-d H:i:s' );
    }

    private static function ts( $gmt ): int {
        return $gmt ? (int) strtotime( $gmt . ' UTC' ) : 0;
    }

    private static function iso( $gmt ): string {
        return $gmt ? gmdate( 'c', self::ts( $gmt ) ) : '';
    }

    public static function money( $v ): string {
        return html_entity_decode( wp_strip_all_tags( wc_price( (float) $v ) ), ENT_QUOTES );
    }

    private static function date_text( $gmt ): string {
        return $gmt ? wp_date( get_option( 'date_format' ) ?: 'j F Y', self::ts( $gmt ) ) : '';
    }

    /** The store's base country is Israel (WooCommerce → store address): the stricter consumer rules below apply. */
    public static function is_il(): bool {
        $country = function_exists( 'WC' ) && WC()->countries ? (string) WC()->countries->get_base_country() : explode( ':', (string) get_option( 'woocommerce_default_country', '' ) )[0];
        return $country === 'IL';
    }

    /** Billed once a year or less often (yearly refund rule, yearly reminders). */
    public static function is_yearly( int $every, string $unit ): bool {
        return $unit === 'year' || ( $unit === 'month' && $every >= 12 );
    }

    /** The shopper may cancel by themselves: always for plans that run until cancelled; "N payments" plans when the owner allowed it. */
    public static function shopper_can_cancel( array $s ): bool {
        return (int) $s['payments_total'] === 0 || (int) $s['cancel_ok'] === 1;
    }

    /** The store's contact email (the same one the legal pages show). */
    public static function store_email(): string {
        $own   = (array) get_option( 'qwoo_store_contact', [] );
        $order = (array) get_option( 'woocommerce_new_order_settings', [] );
        $email = (string) ( $own['email'] ?? '' ) ?: ( (string) ( $order['recipient'] ?? '' ) ?: (string) get_option( 'admin_email' ) );
        $email = trim( explode( ',', $email )[0] );
        return is_email( $email ) ? $email : '';
    }

    public static function table(): string {
        global $wpdb;
        return $wpdb->prefix . 'qwoo_subscriptions';
    }

    public static function events_table(): string {
        global $wpdb;
        return $wpdb->prefix . 'qwoo_subscription_events';
    }

    /** Called by Qwoo_Push_Engine::install_tables() (QWOO_PUSH_DB_VERSION 11). */
    public static function install_tables() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $c = $wpdb->get_charset_collate();
        dbDelta( 'CREATE TABLE ' . self::table() . " (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        status VARCHAR(10) NOT NULL DEFAULT 'active',
        user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
        email VARCHAR(190) NOT NULL DEFAULT '',
        origin_order BIGINT UNSIGNED NOT NULL DEFAULT 0,
        origin_item BIGINT UNSIGNED NOT NULL DEFAULT 0,
        product_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
        variation_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
        qty INT UNSIGNED NOT NULL DEFAULT 1,
        name VARCHAR(255) NOT NULL DEFAULT '',
        amount DECIMAL(14,4) NOT NULL DEFAULT 0,
        currency VARCHAR(8) NOT NULL DEFAULT '',
        every SMALLINT UNSIGNED NOT NULL DEFAULT 1,
        unit VARCHAR(6) NOT NULL DEFAULT 'month',
        anchor TINYINT UNSIGNED NOT NULL DEFAULT 0,
        payments_total INT UNSIGNED NOT NULL DEFAULT 0,
        payments_made INT UNSIGNED NOT NULL DEFAULT 0,
        cancel_ok TINYINT(1) NOT NULL DEFAULT 1,
        trial_end DATETIME NULL,
        next_date DATETIME NULL,
        ends_at DATETIME NULL,
        access TINYINT(1) NOT NULL DEFAULT 1,
        last_order BIGINT UNSIGNED NOT NULL DEFAULT 0,
        retry TINYINT UNSIGNED NOT NULL DEFAULT 0,
        retry_at DATETIME NULL,
        reminded DATETIME NULL,
        method VARCHAR(60) NOT NULL DEFAULT '',
        method_title VARCHAR(120) NOT NULL DEFAULT '',
        auto VARCHAR(10) NOT NULL DEFAULT '',
        pay_ref TEXT NULL,
        card VARCHAR(60) NOT NULL DEFAULT '',
        lock_until DATETIME NULL,
        created DATETIME NOT NULL,
        updated DATETIME NOT NULL,
        PRIMARY KEY  (id),
        KEY status_next (status, next_date),
        KEY retry_at (retry_at),
        KEY user_id (user_id),
        KEY origin_order (origin_order),
        KEY last_order (last_order)
        ) $c;" );
        dbDelta( 'CREATE TABLE ' . self::events_table() . " (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        sub_id BIGINT UNSIGNED NOT NULL,
        type VARCHAR(20) NOT NULL,
        note VARCHAR(255) NOT NULL DEFAULT '',
        order_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
        who VARCHAR(20) NOT NULL DEFAULT '',
        created DATETIME NOT NULL,
        PRIMARY KEY  (id),
        KEY sub_id (sub_id, id)
        ) $c;" );
    }

    private static function tables_ok(): bool {
        static $ok = null;
        if ( $ok === null ) {
            global $wpdb;
            $ok = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', self::table() ) ) === self::table();
            if ( ! $ok ) {
                self::install_tables();
                $ok = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', self::table() ) ) === self::table();
            }
        }
        return $ok;
    }

    /* ---------------- settings (Settings → Subscriptions) ---------------- */

    public static function defaults(): array {
        return [
            'retries'       => [ 1, 3, 7 ],   // days after the failed payment, one try each
            'after'         => 'pause',       // pause | cancel, after the last retry
            'remind_days'   => 7,             // before a yearly (or longer) renewal; 0 = no reminder (never 0 in Israel)
            'remind_trial'  => true,          // 3 days before a pay-by-link trial ends (a saved card is always reminded)
            'receipt'       => true,          // "Renewed" email after each paid renewal
            'shopper_cancel'=> true,          // the default for new "N payments" plans (open-ended ones can always be cancelled)
            'pay_link'      => true,          // methods that can't charge again are offered, with a pay link each time
            'cardcom_tokens'=> false,         // the owner confirmed their Cardcom terminal has the token permission
        ];
    }

    public static function settings(): array {
        $s = get_option( self::OPTION, [] );
        return self::clean_settings( is_array( $s ) ? $s : [] );
    }

    public static function clean_settings( $in ): array {
        $in  = is_array( $in ) ? $in : [];
        $d   = self::defaults();
        $ret = $d['retries'];
        if ( isset( $in['retries'] ) && is_array( $in['retries'] ) ) {
            $ret = array_values( array_filter( array_map( static fn( $n ) => max( 0, min( 30, (int) $n ) ), array_slice( $in['retries'], 0, 5 ) ) ) );
            sort( $ret );
            $ret = array_values( array_unique( $ret ) );
        }
        $bool = static fn( $k ) => array_key_exists( $k, $in ) ? ! empty( $in[ $k ] ) : $d[ $k ];
        return [
            'retries'        => $ret,
            'after'          => ( $in['after'] ?? $d['after'] ) === 'cancel' ? 'cancel' : 'pause',
            // Israel: a notice before a yearly renewal is required, so at least a day (Legal, 2026-12-12).
            'remind_days'    => isset( $in['remind_days'] ) ? max( self::is_il() ? 1 : 0, min( 60, (int) $in['remind_days'] ) ) : $d['remind_days'],
            'remind_trial'   => $bool( 'remind_trial' ),
            'receipt'        => $bool( 'receipt' ),
            'shopper_cancel' => $bool( 'shopper_cancel' ),
            'pay_link'       => $bool( 'pay_link' ),
            'cardcom_tokens' => $bool( 'cardcom_tokens' ),
        ];
    }

    public static function save_settings( array $p ): array {
        $new = self::clean_settings( array_merge( self::settings(), array_intersect_key( $p, self::defaults() ) ) );
        update_option( self::OPTION, $new, false );
        return self::settings_state();
    }

    public static function settings_state(): array {
        return [ 'settings' => self::settings(), 'methods' => Qwoo_Sub_Pay::methods_state(), 'il' => self::is_il(), 'terms' => self::terms_state() ];
    }

    /* ---------------- plans (product / variation meta) ---------------- */

    /** A plan cleaned: { on, every, unit, payments, trial_days, signup_fee, cancel }. */
    public static function clean_plan( $in ): array {
        $in   = is_array( $in ) ? $in : [];
        $unit = in_array( $in['unit'] ?? '', self::UNITS, true ) ? $in['unit'] : 'month';
        $max  = [ 'day' => 365, 'week' => 52, 'month' => 24, 'year' => 5 ][ $unit ];
        $fee  = trim( str_replace( ',', '.', (string) ( $in['signup_fee'] ?? '' ) ) );
        $payments = max( 0, min( 360, (int) ( $in['payments'] ?? 0 ) ) ); // 0 = until cancelled
        return [
            'on'         => ! empty( $in['on'] ),
            'every'      => max( 1, min( $max, (int) ( $in['every'] ?? 1 ) ) ),
            'unit'       => $unit,
            'payments'   => $payments,
            'trial_days' => max( 0, min( 365, (int) ( $in['trial_days'] ?? 0 ) ) ),
            'signup_fee' => is_numeric( $fee ) && (float) $fee > 0 ? wc_format_decimal( min( 1000000, (float) $fee ), wc_get_price_decimals() ) : '',
            // A plan that runs until cancelled can always be cancelled by the shopper on the site (consumer law,
            // Legal 2026-12-12); the switch is only for "N payments" plans.
            'cancel'     => $payments === 0 ? true : ( array_key_exists( 'cancel', $in ) ? ! empty( $in['cancel'] ) : self::settings()['shopper_cancel'] ),
        ];
    }

    /** The plan of a product or variation, or null when it's sold with one payment. A variation never falls back to its parent. */
    public static function plan( $product ): ?array {
        $id = $product instanceof WC_Product ? $product->get_id() : (int) $product;
        if ( ! $id ) return null;
        $raw = get_post_meta( $id, self::META, true );
        if ( ! is_array( $raw ) || empty( $raw['on'] ) ) return null;
        return self::clean_plan( $raw );
    }

    public static function set_plan( int $id, ?array $plan ): void {
        if ( $plan && ! empty( $plan['on'] ) ) update_post_meta( $id, self::META, self::clean_plan( $plan ) );
        else delete_post_meta( $id, self::META );
        self::queue_pointer();
    }

    /* ---------------- the storefront's "Cancel a subscription" footer link (live pointer) ---------------- */

    private static $pointer_queued = false;

    /** The live pointer is written again once the request ends (it skips writing when nothing changed). */
    public static function queue_pointer(): void {
        if ( self::$pointer_queued || ! class_exists( 'Qwoo_Site_Content' ) ) return;
        self::$pointer_queued = true;
        add_action( 'shutdown', static function () {
            Qwoo_Site_Content::write_pointer();
        }, 40 );
    }

    /** A published product (or a published variation of one) is sold as a subscription. */
    public static function has_sub_products(): bool {
        global $wpdb;
        return (bool) $wpdb->get_var( $wpdb->prepare(
            "SELECT m.post_id FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id LEFT JOIN {$wpdb->posts} pp ON pp.ID = p.post_parent
             WHERE m.meta_key = %s AND m.meta_value LIKE %s AND p.post_status = 'publish'
             AND ( p.post_type = 'product' OR ( p.post_type = 'product_variation' AND pp.post_status = 'publish' ) ) LIMIT 1",
            self::META, '%"on";b:1%' ) );
    }

    /** For the live pointer (current.json): { subs: true } while the store sells a subscription (footer link to cancel one). */
    public static function site_fields(): array {
        return self::has_sub_products() ? [ 'subs' => true ] : [];
    }

    /** A product published or taken down: the footer link may come or go. */
    public static function product_status( $new, $old, $post ) {
        if ( $new === $old || ! $post instanceof WP_Post || ! in_array( $post->post_type, [ 'product', 'product_variation' ], true ) ) return;
        if ( $new === 'publish' || $old === 'publish' ) self::queue_pointer();
    }

    /** Whether a product or any of its variations is sold as a subscription. */
    public static function is_sub_product( WC_Product $p ): bool {
        if ( self::plan( $p ) ) return true;
        if ( $p->is_type( 'variable' ) ) {
            foreach ( $p->get_children() as $vid ) {
                if ( self::plan( (int) $vid ) ) return true;
            }
        }
        return false;
    }

    public static function kinds( $kinds, $p ) {
        if ( $p instanceof WC_Product && self::is_sub_product( $p ) ) $kinds[] = 'subscription';
        return $kinds;
    }

    public static function kind_ids( $ids, $kind ) {
        if ( $kind !== 'subscription' ) return $ids;
        global $wpdb;
        $rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT p.ID, p.post_parent, p.post_type FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = %s AND m.meta_value LIKE %s", self::META, '%"on";b:1%' ), ARRAY_A );
        $out  = [];
        foreach ( $rows as $r ) $out[] = $r['post_type'] === 'product_variation' ? (int) $r['post_parent'] : (int) $r['ID'];
        return array_values( array_unique( array_merge( (array) $ids, array_filter( $out ) ) ) );
    }

    /** A plan's words in the store's language: "₪99 a month", "₪250 every 3 months". */
    public static function period_text( int $every, string $unit ): string {
        $one = [ 'day' => [ 'a day', 'ליום' ], 'week' => [ 'a week', 'לשבוע' ], 'month' => [ 'a month', 'לחודש' ], 'year' => [ 'a year', 'לשנה' ] ];
        $many = [ 'day' => [ 'days', 'ימים' ], 'week' => [ 'weeks', 'שבועות' ], 'month' => [ 'months', 'חודשים' ], 'year' => [ 'years', 'שנים' ] ];
        if ( $every === 1 ) return self::l( $one[ $unit ][0], $one[ $unit ][1] );
        return self::l( 'every ' . $every . ' ' . $many[ $unit ][0], 'כל ' . $every . ' ' . $many[ $unit ][1] );
    }

    /* ---------------- the product editor ---------------- */

    /** For the editor: { subscription: { on, every, …, variations: { id: plan } } }. */
    public static function for_editor( WC_Product $p ): array {
        $plan = self::plan( $p );
        $out  = $plan ?: self::clean_plan( [ 'on' => false ] );
        $out['variations'] = (object) [];
        if ( $p->is_type( 'variable' ) ) {
            $vars = [];
            foreach ( $p->get_children() as $vid ) {
                $vp = self::plan( (int) $vid );
                if ( $vp ) $vars[ (int) $vid ] = $vp;
            }
            $out['variations'] = (object) $vars;
            if ( $vars ) $out['on'] = true;
        }
        $out['active'] = self::count_for_product( $p->get_id() );
        return [ 'subscription' => $out ];
    }

    /**
     * A product save: only when fields.subscription was sent. Simple products: the plan itself. Products with
     * options: subscription.variations [ { id, options: { name: choice }, …plan } ] matched to this product's
     * variations by id, else by their options (a variation made in this same save has no id yet).
     */
    public static function save_product( WC_Product $p, array $f ) {
        if ( ! array_key_exists( 'subscription', $f ) ) return;
        $in = is_array( $f['subscription'] ) ? $f['subscription'] : [];
        // A gift card is never a subscription.
        if ( class_exists( 'Qwoo_Gift_Cards' ) && Qwoo_Gift_Cards::is_gift( $p ) ) {
            self::set_plan( $p->get_id(), null );
            return;
        }
        if ( ! $p->is_type( 'variable' ) ) {
            self::set_plan( $p->get_id(), $in );
            return;
        }
        self::set_plan( $p->get_id(), null );
        $rows = is_array( $in['variations'] ?? null ) ? $in['variations'] : [];
        $by_options = [];
        foreach ( $p->get_children() as $vid ) {
            $by_options[ self::options_key( self::variation_options( (int) $vid ) ) ] = (int) $vid;
        }
        $children = array_map( 'intval', $p->get_children() );
        $done     = [];
        foreach ( $rows as $key => $row ) {
            if ( ! is_array( $row ) ) continue;
            $vid = (int) ( $row['id'] ?? ( is_numeric( $key ) ? $key : 0 ) );
            if ( ! in_array( $vid, $children, true ) ) {
                $vid = is_array( $row['options'] ?? null ) ? (int) ( $by_options[ self::options_key( $row['options'] ) ] ?? 0 ) : 0;
            }
            if ( ! $vid || isset( $done[ $vid ] ) ) continue;
            $done[ $vid ] = true;
            self::set_plan( $vid, empty( $in['on'] ) ? null : $row );
        }
        // Variations the editor didn't mention keep nothing (one payment).
        foreach ( $children as $vid ) {
            if ( ! isset( $done[ $vid ] ) ) self::set_plan( $vid, null );
        }
    }

    /** A variation's options as names: { "Plan": "Monthly" } ("" = any). */
    private static function variation_options( int $vid ): array {
        $v = wc_get_product( $vid );
        if ( ! $v || ! $v->is_type( 'variation' ) ) return [];
        $parent = wc_get_product( $v->get_parent_id() );
        $out    = [];
        foreach ( $parent ? $parent->get_attributes() : [] as $key => $attr ) {
            if ( ! $attr->get_variation() ) continue;
            $stored = (string) ( $v->get_attributes( 'edit' )[ $key ] ?? '' );
            if ( $attr->is_taxonomy() ) {
                $name = wc_attribute_label( $attr->get_name() );
                $term = $stored !== '' ? get_term_by( 'slug', $stored, $attr->get_name() ) : null;
                $val  = $term ? html_entity_decode( $term->name, ENT_QUOTES ) : $stored;
            } else {
                $name = $attr->get_name();
                $val  = $stored;
                foreach ( $attr->get_options() as $o ) {
                    if ( sanitize_title( $o ) === sanitize_title( $stored ) ) $val = $o;
                }
            }
            $out[ $name ] = $val;
        }
        return $out;
    }

    private static function options_key( array $opts ): string {
        $norm = [];
        foreach ( $opts as $k => $v ) $norm[ mb_strtolower( trim( (string) $k ) ) ] = mb_strtolower( trim( (string) $v ) );
        ksort( $norm );
        return wp_json_encode( $norm );
    }

    private static function count_for_product( int $pid ): int {
        if ( ! self::tables_ok() ) return 0;
        global $wpdb;
        return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::table() . " WHERE product_id = %d AND status IN ('trial','active','due')", $pid ) );
    }

    /** The store file (Qwoo_Store_Package): the plan of a product or variation, or null. */
    public static function export_meta( int $id ): ?array {
        return self::plan( $id );
    }

    public static function import_meta( int $id, $plan ): void {
        self::set_plan( $id, is_array( $plan ) ? $plan : null );
    }

    /* ---------------- the cart and the checkout ---------------- */

    /** The plan of a cart line's product (the variation's own, for a variation). */
    private static function line_plan( $line ): ?array {
        $p = is_array( $line ) ? ( $line['data'] ?? null ) : null;
        return $p instanceof WC_Product ? self::plan( $p ) : null;
    }

    public static function cart_has_sub( $cart = null ): bool {
        $cart = $cart ?: ( function_exists( 'WC' ) ? WC()->cart : null );
        if ( ! $cart ) return false;
        foreach ( $cart->get_cart() as $line ) {
            if ( self::line_plan( $line ) ) return true;
        }
        return false;
    }

    /**
     * Today's price of a subscription line: the sign-up fee during a trial, else the price + the fee. The
     * line keeps its recurring price in qwoo_sub_base (the hook runs more than once per request).
     */
    public static function cart_prices( $cart ) {
        if ( ! $cart instanceof WC_Cart ) return;
        foreach ( $cart->cart_contents as $key => $line ) {
            $plan = self::line_plan( $line );
            if ( ! $plan ) continue;
            if ( ! isset( $line['qwoo_sub_base'] ) ) {
                $cart->cart_contents[ $key ]['qwoo_sub_base'] = (float) $line['data']->get_price( 'edit' );
            }
            $base = (float) $cart->cart_contents[ $key ]['qwoo_sub_base'];
            $fee  = (float) $plan['signup_fee'];
            $cart->cart_contents[ $key ]['data']->set_price( $plan['trial_days'] > 0 ? $fee : $base + $fee );
        }
    }

    /** The plan as bought goes with the order line (renewals charge this price, not later changes). */
    public static function line_item( $item, $cart_key, $values, $order ) {
        $plan = self::line_plan( $values );
        if ( ! $plan ) return;
        $base = isset( $values['qwoo_sub_base'] ) ? (float) $values['qwoo_sub_base'] : (float) $values['data']->get_price( 'edit' );
        $item->add_meta_data( self::ITEM_META, $plan + [ 'price' => wc_format_decimal( $base, wc_get_price_decimals() ) ], true );
    }

    /**
     * A cart with a subscription: the methods that can charge again by themselves, plus (when the owner allows
     * pay by link) every other method, whose renewals come as a pay link. When nothing would be left, every
     * method stays (with pay links): a checkout with no way to pay helps nobody.
     */
    public static function gateways( $gateways ) {
        if ( ! is_array( $gateways ) || ( is_admin() && ! wp_doing_ajax() && ! defined( 'REST_REQUEST' ) ) ) return $gateways;
        if ( ! self::cart_has_sub() || self::settings()['pay_link'] ) return $gateways;
        $auto = array_filter( $gateways, static fn( $g, $id ) => Qwoo_Sub_Pay::can_renew( (string) $id ), ARRAY_FILTER_USE_BOTH );
        return $auto ?: $gateways;
    }

    /* ---------------- Store API (product page, cart) ---------------- */

    public static function store_api() {
        if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) return;
        woocommerce_store_api_register_endpoint_data( [
            'endpoint'        => \Automattic\WooCommerce\StoreApi\Schemas\V1\ProductSchema::IDENTIFIER,
            'namespace'       => 'qwoo_sub',
            'data_callback'   => [ __CLASS__, 'product_ext' ],
            'schema_callback' => static fn() => [],
        ] );
        woocommerce_store_api_register_endpoint_data( [
            'endpoint'        => \Automattic\WooCommerce\StoreApi\Schemas\V1\CartItemSchema::IDENTIFIER,
            'namespace'       => 'qwoo_sub',
            'data_callback'   => [ __CLASS__, 'cart_item_ext' ],
            'schema_callback' => static fn() => [],
        ] );
    }

    /** What the storefront shows next to the price. Prices in the smallest unit, like the Store API's. */
    private static function plan_view( array $plan, float $price ): array {
        $minor = static fn( $v ) => (string) (int) round( (float) $v * ( 10 ** wc_get_price_decimals() ) );
        return [
            'every'      => $plan['every'],
            'unit'       => $plan['unit'],
            'payments'   => $plan['payments'],
            'trial_days' => $plan['trial_days'],
            'signup_fee' => $minor( $plan['signup_fee'] ),
            'price'      => $minor( $price ),
            'cancel'     => $plan['cancel'],
        ];
    }

    public static function product_ext( $product ): array {
        if ( ! $product instanceof WC_Product ) return [];
        $plan = self::plan( $product );
        if ( $plan ) return [ 'plan' => self::plan_view( $plan, (float) $product->get_price( 'edit' ) ) ];
        if ( ! $product->is_type( 'variable' ) ) return [];
        $vars = [];
        foreach ( $product->get_children() as $vid ) {
            $vp = self::plan( (int) $vid );
            $v  = $vp ? wc_get_product( $vid ) : null;
            if ( $v ) $vars[ (string) (int) $vid ] = self::plan_view( $vp, (float) $v->get_price( 'edit' ) );
        }
        return $vars ? [ 'variations' => (object) $vars ] : [];
    }

    public static function cart_item_ext( $line ): array {
        $plan = self::line_plan( $line );
        if ( ! $plan ) return [];
        $base  = isset( $line['qwoo_sub_base'] ) ? (float) $line['qwoo_sub_base'] : (float) $line['data']->get_price( 'edit' );
        $qty   = max( 1, (int) ( $line['quantity'] ?? 1 ) );
        $trial = $plan['trial_days'] > 0;
        $first = $trial ? time() + $plan['trial_days'] * DAY_IN_SECONDS : self::add_period( time(), $plan['every'], $plan['unit'], (int) gmdate( 'j' ) );
        $fmt   = get_option( 'date_format' ) ?: 'j F Y';
        // "N payments": the date of the last one (today counts as the first, or the trial's end does).
        $last = 0;
        if ( $plan['payments'] > 0 ) {
            $last = $trial ? $first : time();
            for ( $i = 1; $i < $plan['payments']; $i++ ) $last = self::add_period( $last, $plan['every'], $plan['unit'], (int) gmdate( 'j', $trial ? $first : time() ) );
        }
        $gateways = function_exists( 'WC' ) && WC()->payment_gateways() ? array_keys( WC()->payment_gateways()->payment_gateways() ) : [];
        // The checkout's agreement line (Legal 2026-12-12): the parts the storefront needs to say it in full.
        return self::plan_view( $plan, $base * $qty ) + [
            'next'         => gmdate( 'c', $first ),
            'next_text'    => wp_date( $fmt, $first ),
            'last_text'    => $last ? wp_date( $fmt, $last ) : '',
            'contact'      => $plan['cancel'] ? '' : self::store_email(),
            // Israel, billed yearly or less often: cancelling refunds the unused part.
            'refund'       => $plan['cancel'] && self::is_il() && self::is_yearly( $plan['every'], $plan['unit'] ),
            // Methods that keep the card and charge each renewal; any other method gets a payment link each time.
            'auto_methods' => array_values( array_filter( $gateways, static fn( $id ) => Qwoo_Sub_Pay::can_renew( (string) $id ) ) ),
        ];
    }

    /* ---------------- dates ---------------- */

    /** $from + N units (UTC), a month keeping its day (the 31st becomes the month's last day). */
    public static function add_period( int $from, int $every, string $unit, int $anchor = 0 ): int {
        $d = ( new DateTimeImmutable( '@' . $from ) )->setTimezone( new DateTimeZone( 'UTC' ) );
        if ( $unit === 'day' ) return $d->modify( '+' . $every . ' days' )->getTimestamp();
        if ( $unit === 'week' ) return $d->modify( '+' . ( 7 * $every ) . ' days' )->getTimestamp();
        $months = $unit === 'year' ? 12 * $every : $every;
        $day    = $anchor ?: (int) $d->format( 'j' );
        $first  = $d->setDate( (int) $d->format( 'Y' ), (int) $d->format( 'n' ), 1 )->modify( '+' . $months . ' months' );
        return $first->setDate( (int) $first->format( 'Y' ), (int) $first->format( 'n' ), min( $day, (int) $first->format( 't' ) ) )->getTimestamp();
    }

    /* ---------------- subscriptions ---------------- */

    public static function get( int $id ): ?array {
        if ( ! $id || ! self::tables_ok() ) return null;
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ), ARRAY_A );
        return $row ?: null;
    }

    private static function update( int $id, array $set ): void {
        global $wpdb;
        $set['updated'] = self::now();
        $wpdb->update( self::table(), $set, [ 'id' => $id ] );
        self::queue_tell();
    }

    public static function event( int $sub_id, string $type, string $note = '', int $order_id = 0, string $who = '' ): void {
        global $wpdb;
        $wpdb->insert( self::events_table(), [ 'sub_id' => $sub_id, 'type' => substr( $type, 0, 20 ), 'note' => mb_substr( $note, 0, 250 ), 'order_id' => $order_id, 'who' => substr( $who, 0, 20 ), 'created' => self::now() ] );
    }

    /** The first order is paid: one subscription per subscription line (once per order). A paid renewal moves its subscription on. */
    public static function order_paid( $order_id ) {
        $order = wc_get_order( $order_id );
        if ( ! $order || ! self::tables_ok() ) return;
        $sub_id = (int) $order->get_meta( self::ORDER_META );
        if ( $sub_id ) {
            self::renewal_paid( $sub_id, $order );
            return;
        }
        if ( $order->get_meta( self::ORIGIN_META ) ) return;
        $lines = [];
        foreach ( $order->get_items() as $item ) {
            $plan = $item->get_meta( self::ITEM_META );
            if ( is_array( $plan ) && ! empty( $plan['on'] ) ) $lines[] = [ $item, $plan ];
        }
        if ( ! $lines ) return;
        $order->update_meta_data( self::ORIGIN_META, 1 );
        $order->save();
        $user = self::buyer( $order );
        $ref  = Qwoo_Sub_Pay::capture( $order );
        global $wpdb;
        foreach ( $lines as [ $item, $plan ] ) {
            $plan  = self::clean_plan( $plan ) + [ 'price' => (float) ( $plan['price'] ?? 0 ) ];
            $now   = time();
            $trial = $plan['trial_days'] > 0;
            $next  = $trial ? $now + $plan['trial_days'] * DAY_IN_SECONDS : self::add_period( $now, $plan['every'], $plan['unit'], (int) gmdate( 'j', $now ) );
            $wpdb->insert( self::table(), [
                'status'         => $trial ? 'trial' : 'active',
                'user_id'        => $user,
                'email'          => (string) $order->get_billing_email(),
                'origin_order'   => $order->get_id(),
                'origin_item'    => $item->get_id(),
                'product_id'     => (int) $item->get_product_id(),
                'variation_id'   => (int) $item->get_variation_id(),
                'qty'            => max( 1, (int) $item->get_quantity() ),
                'name'           => mb_substr( (string) $item->get_name(), 0, 250 ),
                'amount'         => round( (float) $plan['price'] * max( 1, (int) $item->get_quantity() ), 4 ),
                'currency'       => (string) $order->get_currency(),
                'every'          => $plan['every'],
                'unit'           => $plan['unit'],
                'anchor'         => (int) gmdate( 'j', $next ),
                'payments_total' => $plan['payments'],
                'payments_made'  => $trial ? 0 : 1,
                'cancel_ok'      => $plan['cancel'] ? 1 : 0,
                'trial_end'      => $trial ? gmdate( 'Y-m-d H:i:s', $next ) : null,
                'next_date'      => gmdate( 'Y-m-d H:i:s', $next ),
                'access'         => 1,
                'last_order'     => $order->get_id(),
                'method'         => (string) $order->get_payment_method(),
                'method_title'   => mb_substr( (string) $order->get_payment_method_title(), 0, 120 ),
                'auto'           => $ref ? $ref['auto'] : '',
                'pay_ref'        => $ref ? wp_json_encode( $ref['ref'] ) : null,
                'card'           => $ref ? (string) $ref['card'] : '',
                'created'        => self::now(),
                'updated'        => self::now(),
            ] );
            $id = (int) $wpdb->insert_id;
            if ( ! $id ) continue;
            self::event( $id, 'started', $trial ? sprintf( 'Free trial until %s', self::date_text( gmdate( 'Y-m-d H:i:s', $next ) ) ) : 'First payment', $order->get_id() );
            $order->add_order_note( sprintf( 'Subscription #%d started (%s).', $id, self::money( $plan['price'] * max( 1, (int) $item->get_quantity() ) ) . ' ' . self::period_text( $plan['every'], $plan['unit'] ) ) );
            do_action( 'qwoo_subscription_event', 'started', self::get( $id ) );
        }
        self::queue_tell();
    }

    /** The order's customer account: its own, one with its email, or a new one (My account → Subscriptions needs one). */
    private static function buyer( WC_Order $order ): int {
        $uid = (int) $order->get_customer_id();
        if ( $uid ) return $uid;
        $email = sanitize_email( (string) $order->get_billing_email() );
        if ( $email === '' ) return 0;
        $user = get_user_by( 'email', $email );
        if ( ! $user ) {
            $id = wc_create_new_customer( $email, '', wp_generate_password( 24 ), [ 'first_name' => $order->get_billing_first_name(), 'last_name' => $order->get_billing_last_name() ] );
            if ( is_wp_error( $id ) ) return 0;
            $user = get_user_by( 'id', $id );
        }
        $order->set_customer_id( $user->ID );
        $order->save();
        return (int) $user->ID;
    }

    /** The first order was cancelled or refunded: its subscriptions stop now. */
    public static function order_undone( $order_id ) {
        if ( ! self::tables_ok() ) return;
        global $wpdb;
        $ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . self::table() . " WHERE origin_order = %d AND status IN ('trial','active','due','paused')", (int) $order_id ) ) );
        foreach ( $ids as $id ) self::cancel( $id, 'system', true, 'The first order was cancelled or refunded.' );
    }

    /** A renewal order was paid (the card, the pay link, or the owner marking it paid). */
    private static function renewal_paid( int $sub_id, WC_Order $order ) {
        $s = self::get( $sub_id );
        if ( ! $s || (int) $s['last_order'] !== $order->get_id() || $order->get_meta( '_qwoo_sub_counted' ) ) return;
        $order->update_meta_data( '_qwoo_sub_counted', 1 );
        $order->save();
        // Paid another way while a charge of the saved card had no answer: that one may have gone through as well.
        if ( Qwoo_Sub_Pay::look( $order ) === 'unsure' ) $order->add_order_note( 'This order is paid, but the saved card may have been charged for it too (no answer came). Look for it at the payment company, and refund it if it\'s there.' );
        $made = (int) $s['payments_made'] + 1;
        // The next date follows the schedule; after a long pause it starts again from today.
        $base = self::ts( $s['next_date'] ) ?: time();
        if ( in_array( $s['status'], [ 'paused', 'cancelled' ], true ) || $base < time() - DAY_IN_SECONDS * 40 ) $base = time();
        $next = self::add_period( $base, (int) $s['every'], (string) $s['unit'], (int) $s['anchor'] );
        $set  = [ 'status' => 'active', 'payments_made' => $made, 'next_date' => gmdate( 'Y-m-d H:i:s', $next ), 'retry' => 0, 'retry_at' => null, 'access' => 1, 'ends_at' => null, 'trial_end' => null ];
        $ref  = Qwoo_Sub_Pay::capture( $order );
        if ( $ref ) {
            $set += [ 'auto' => $ref['auto'], 'pay_ref' => wp_json_encode( $ref['ref'] ), 'card' => (string) $ref['card'], 'method' => (string) $order->get_payment_method(), 'method_title' => mb_substr( (string) $order->get_payment_method_title(), 0, 120 ) ];
        }
        self::update( $sub_id, $set );
        self::set_access( self::get( $sub_id ), true );
        self::event( $sub_id, 'renewed', sprintf( 'Paid %s', self::money( $order->get_total() ) ), $order->get_id() );
        $s = self::get( $sub_id );
        if ( self::settings()['receipt'] ) self::mail( 'sub_renewed', $s, $order );
        do_action( 'qwoo_subscription_event', 'renewed', $s );
    }


    /** Makes the renewal order (pending): the line as bought, the addresses and shipping of the first order. */
    private static function make_renewal_order( array $s ) {
        $origin = wc_get_order( (int) $s['origin_order'] );
        $pid    = (int) ( $s['variation_id'] ?: $s['product_id'] );
        $p      = wc_get_product( $pid );
        $order  = wc_create_order( [ 'customer_id' => (int) $s['user_id'], 'created_via' => 'subscription' ] );
        if ( is_wp_error( $order ) ) return $order;
        $qty   = max( 1, (int) $s['qty'] );
        $total = (float) $s['amount'];
        if ( $p ) {
            $item_id = $order->add_product( $p, $qty, [ 'subtotal' => $total, 'total' => $total ] );
        } else {
            $item = new WC_Order_Item_Product();
            $item->set_name( (string) $s['name'] );
            $item->set_quantity( $qty );
            $item->set_subtotal( $total );
            $item->set_total( $total );
            $order->add_item( $item );
            $item_id = $item->get_id();
        }
        if ( $origin ) {
            $order->set_address( $origin->get_address( 'billing' ), 'billing' );
            $order->set_address( $origin->get_address( 'shipping' ), 'shipping' );
            // Shipping goes again only when the first order shipped nothing but this line (a box every month).
            $lines = array_filter( $origin->get_items(), static fn( $i ) => $i instanceof WC_Order_Item_Product );
            if ( count( $lines ) === 1 && $p && $p->needs_shipping() ) {
                foreach ( $origin->get_items( 'shipping' ) as $ship ) {
                    $copy = new WC_Order_Item_Shipping();
                    $copy->set_method_title( $ship->get_method_title() );
                    $copy->set_method_id( $ship->get_method_id() );
                    $copy->set_instance_id( $ship->get_instance_id() );
                    $copy->set_total( $ship->get_total() );
                    $order->add_item( $copy );
                }
            }
        } elseif ( is_email( $s['email'] ) ) {
            $order->set_billing_email( (string) $s['email'] );
        }
        if ( $s['method'] !== '' ) {
            $order->set_payment_method( (string) $s['method'] );
            $order->set_payment_method_title( (string) $s['method_title'] );
        }
        $order->update_meta_data( self::ORDER_META, (int) $s['id'] );
        $order->set_currency( $s['currency'] ?: get_woocommerce_currency() );
        $order->calculate_totals();
        $order->set_status( 'pending' );
        $order->add_order_note( sprintf( 'Renewal of subscription #%d.', (int) $s['id'] ) );
        $order->save();
        return $order;
    }

    /* ---------------- the tick ---------------- */

    private static function claim( int $id ): bool {
        global $wpdb;
        $now = self::now();
        return (bool) $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . ' SET lock_until = %s WHERE id = %d AND (lock_until IS NULL OR lock_until < %s)', gmdate( 'Y-m-d H:i:s', time() + 180 ), $id, $now ) );
    }

    private static function release( int $id ): void {
        global $wpdb;
        $wpdb->update( self::table(), [ 'lock_until' => null ], [ 'id' => $id ] );
    }

    public static function push_tick( $deadline = 0 ) {
        self::tick( $deadline ? max( 3, (int) ( (float) $deadline - microtime( true ) ) ) : 15 );
    }

    public static function push_next_due( $next ) {
        $mine = self::next_due();
        return $mine && ( ! $next || $mine < $next ) ? $mine : $next;
    }

    /**
     * Runs what's due for up to $budget seconds: renewals, retries, the end of paid time, reminders.
     * Returns { ran, next } (next = the earliest due time, 0 = nothing waits).
     */
    public static function tick( int $budget = 20 ): array {
        if ( ! self::tables_ok() ) return [ 'ran' => 0, 'next' => 0 ];
        if ( class_exists( 'Qwoo_Store_Suspension' ) && Qwoo_Store_Suspension::suspended() ) return [ 'ran' => 0, 'next' => self::next_due(), 'suspended' => true ];
        if ( ! add_option( self::LOCK, time(), '', false ) ) {
            if ( (int) get_option( self::LOCK ) > time() - 300 ) return [ 'ran' => 0, 'next' => self::next_due(), 'busy' => true ];
            update_option( self::LOCK, time(), false );
        }
        $start = microtime( true );
        $ran   = 0;
        global $wpdb;
        $t = self::table();
        try {
            while ( microtime( true ) - $start < $budget ) {
                $now = self::now();
                $id  = (int) $wpdb->get_var( $wpdb->prepare(
                    "SELECT id FROM $t WHERE (lock_until IS NULL OR lock_until < %s) AND (
                        (status IN ('trial','active') AND next_date <= %s)
                        OR (status = 'due' AND retry_at IS NOT NULL AND retry_at <= %s)
                        OR (status IN ('cancelled','ended','paused') AND access = 1 AND (ends_at IS NULL OR ends_at <= %s))
                    ) ORDER BY id LIMIT 1", $now, $now, $now, $now ) );
                if ( ! $id ) break;
                if ( ! self::claim( $id ) ) continue;
                try {
                    self::run_one( $id );
                } catch ( Throwable $e ) {
                    error_log( '[qwoo subs] #' . $id . ': ' . $e->getMessage() );
                    self::event( $id, 'error', mb_substr( $e->getMessage(), 0, 200 ) );
                    // Not again for an hour.
                    $wpdb->update( $t, [ 'lock_until' => gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ) ], [ 'id' => $id ] );
                    continue;
                }
                self::release( $id );
                $ran++;
            }
            if ( microtime( true ) - $start < $budget ) self::reminders();
        } finally {
            delete_option( self::LOCK );
        }
        $next = self::next_due();
        self::tell_platform( $next );
        return [ 'ran' => $ran, 'next' => $next ];
    }

    private static function run_one( int $id ): void {
        $s = self::get( $id );
        if ( ! $s ) return;
        $now = time();
        // Paid time over after a cancel / end / pause: access closes.
        if ( in_array( $s['status'], [ 'cancelled', 'ended', 'paused' ], true ) ) {
            self::update( $id, [ 'access' => 0 ] );
            self::set_access( self::get( $id ), false );
            return;
        }
        if ( in_array( $s['status'], [ 'trial', 'active' ], true ) && self::ts( $s['next_date'] ) <= $now ) {
            // Every payment made: the subscription ends with its paid time.
            if ( (int) $s['payments_total'] > 0 && (int) $s['payments_made'] >= (int) $s['payments_total'] ) {
                self::update( $id, [ 'status' => 'ended', 'access' => 0, 'ends_at' => self::now() ] );
                self::set_access( self::get( $id ), false );
                self::event( $id, 'ended', sprintf( 'All %d payments made.', (int) $s['payments_total'] ) );
                do_action( 'qwoo_subscription_event', 'ended', self::get( $id ) );
                return;
            }
            self::renew( $s, 'system' );
            return;
        }
        if ( $s['status'] === 'due' && self::ts( $s['retry_at'] ) <= $now ) {
            self::retry( $s );
        }
    }

    /** A new renewal order, then a charge (saved card) or a pay link. */
    public static function renew( array $s, string $who = 'system' ) {
        $order = self::make_renewal_order( $s );
        if ( is_wp_error( $order ) ) {
            self::event( (int) $s['id'], 'error', $order->get_error_message(), 0, $who );
            return $order;
        }
        $retries = self::settings()['retries'];
        self::update( (int) $s['id'], [
            'status'     => 'due',
            'last_order' => $order->get_id(),
            'retry'      => 0,
            'retry_at'   => $retries ? gmdate( 'Y-m-d H:i:s', time() + $retries[0] * DAY_IN_SECONDS ) : gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
            'reminded'   => null,
        ] );
        self::event( (int) $s['id'], 'renewal', sprintf( 'Renewal order #%s for %s', $order->get_order_number(), self::money( $order->get_total() ) ), $order->get_id(), $who );
        return self::collect( self::get( (int) $s['id'] ), $order, $who, true );
    }

    /** Charges the saved card, or sends the pay link. Returns 'paid', 'failed', 'link' or 'unsure' (no answer yet). */
    private static function collect( array $s, WC_Order $order, string $who, bool $first ): string {
        if ( $order->is_paid() ) return 'paid';
        if ( (float) $order->get_total() <= 0 ) {
            $order->payment_complete();
            return 'paid';
        }
        if ( $s['auto'] !== '' ) {
            $again = (bool) $order->get_meta( Qwoo_Sub_Pay::UNSURE );
            $res   = Qwoo_Sub_Pay::charge( $s, $order, (int) $s['retry'] );
            if ( $res === true ) return 'paid';
            if ( is_wp_error( $res ) && $res->get_error_code() === 'unsure' ) {
                // Not a refusal: nothing to tell the shopper, and no new charge. The same one is looked up in an hour.
                if ( ! $again ) self::event( (int) $s['id'], 'waiting', $res->get_error_message(), $order->get_id(), $who );
                self::update( (int) $s['id'], [ 'retry_at' => gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ) ] );
                return 'unsure';
            }
            $why = is_wp_error( $res ) ? $res->get_error_message() : 'The payment didn\'t go through.';
            self::event( (int) $s['id'], 'failed', $why, $order->get_id(), $who );
            $order->add_order_note( 'Subscription charge failed: ' . $why );
            self::mail( 'sub_payment_failed', self::get( (int) $s['id'] ), $order );
            do_action( 'qwoo_subscription_event', 'failed', self::get( (int) $s['id'] ) );
            return 'failed';
        }
        self::event( (int) $s['id'], 'link', $first ? 'Pay link sent' : 'Pay link sent again', $order->get_id(), $who );
        self::mail( $first ? 'sub_payment_due' : 'sub_payment_failed', self::get( (int) $s['id'] ), $order );
        if ( ! $first ) do_action( 'qwoo_subscription_event', 'failed', self::get( (int) $s['id'] ) );
        return 'link';
    }

    /** A retry: charge again (or send the link again); after the last one, pause or cancel. */
    private static function retry( array $s ) {
        $order   = wc_get_order( (int) $s['last_order'] );
        $retries = self::settings()['retries'];
        $n       = (int) $s['retry'] + 1;
        if ( ! $order ) {
            self::renew( $s );
            return;
        }
        if ( $order->is_paid() ) {
            self::renewal_paid( (int) $s['id'], $order );
            return;
        }
        if ( $order->get_meta( Qwoo_Sub_Pay::UNSURE ) && $s['auto'] !== '' ) {
            // The last charge had no answer: the same try again, not the next one.
            self::update( (int) $s['id'], [ 'retry_at' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ) ] );
            self::collect( self::get( (int) $s['id'] ), $order, 'system', false );
            return;
        }
        if ( $n > count( $retries ) ) {
            self::after_last_retry( $s, $order );
            return;
        }
        $next_gap = $retries[ $n ] ?? null;
        self::update( (int) $s['id'], [ 'retry' => $n, 'retry_at' => gmdate( 'Y-m-d H:i:s', time() + ( $next_gap !== null ? ( $next_gap - $retries[ $n - 1 ] ) : 1 ) * DAY_IN_SECONDS ) ] );
        self::collect( self::get( (int) $s['id'] ), $order, 'system', false );
    }

    private static function after_last_retry( array $s, WC_Order $order ) {
        if ( self::settings()['after'] === 'cancel' ) {
            $order->update_status( 'cancelled', 'Subscription cancelled: the payment didn\'t go through.' );
            self::cancel( (int) $s['id'], 'system', true, 'The payment didn\'t go through after every retry.', 'failed' );
            return;
        }
        // Paused: access closes now; paying the open order (My account → Pay now) brings it back.
        self::update( (int) $s['id'], [ 'status' => 'paused', 'retry_at' => null, 'access' => 0 ] );
        self::set_access( self::get( (int) $s['id'] ), false );
        self::event( (int) $s['id'], 'paused', 'Paused: the payment didn\'t go through after every retry.' );
        self::mail( 'sub_paused', self::get( (int) $s['id'] ), $order );
        do_action( 'qwoo_subscription_event', 'paused', self::get( (int) $s['id'] ) );
    }

    /** Reminders: before a yearly (or longer) renewal, and before a trial ends. */
    private static function reminders(): void {
        global $wpdb;
        $s   = self::settings();
        $t   = self::table();
        $now = time();
        if ( $s['remind_days'] > 0 ) {
            $rows = (array) $wpdb->get_results( $wpdb->prepare(
                "SELECT * FROM $t WHERE status = 'active' AND (unit = 'year' OR (unit = 'month' AND every >= 12)) AND next_date <= %s AND next_date > %s AND (reminded IS NULL OR reminded < DATE_SUB(next_date, INTERVAL 60 DAY)) LIMIT 20",
                gmdate( 'Y-m-d H:i:s', $now + $s['remind_days'] * DAY_IN_SECONDS ), self::now() ), ARRAY_A );
            foreach ( $rows as $r ) {
                if ( (int) $r['payments_total'] > 0 && (int) $r['payments_made'] >= (int) $r['payments_total'] ) continue;
                $wpdb->update( $t, [ 'reminded' => self::now() ], [ 'id' => (int) $r['id'] ] );
                self::mail( 'sub_renewal_reminder', $r, null );
                self::event( (int) $r['id'], 'reminder', 'Renewal reminder sent' );
            }
        }
        // A trial whose saved card will be charged is always reminded (its amount and date); the switch is for pay-by-link trials.
        $rows = (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM $t WHERE status = 'trial' AND next_date <= %s AND next_date > %s AND reminded IS NULL" . ( $s['remind_trial'] ? '' : " AND auto <> ''" ) . ' LIMIT 20',
            gmdate( 'Y-m-d H:i:s', $now + 3 * DAY_IN_SECONDS ), self::now() ), ARRAY_A );
        foreach ( $rows as $r ) {
            $wpdb->update( $t, [ 'reminded' => self::now() ], [ 'id' => (int) $r['id'] ] );
            self::mail( 'sub_trial_ending', $r, null );
            self::event( (int) $r['id'], 'reminder', 'Trial ending reminder sent' );
        }
    }

    /** The earliest time something waits (unix), 0 = nothing. */
    public static function next_due(): int {
        if ( ! self::tables_ok() ) return 0;
        global $wpdb;
        $t    = self::table();
        $list = array_filter( [
            $wpdb->get_var( "SELECT MIN(next_date) FROM $t WHERE status IN ('trial','active')" ),
            $wpdb->get_var( "SELECT MIN(retry_at) FROM $t WHERE status = 'due'" ),
            $wpdb->get_var( "SELECT MIN(IFNULL(ends_at, updated)) FROM $t WHERE status IN ('cancelled','ended','paused') AND access = 1" ),
        ] );
        $times = array_map( [ __CLASS__, 'ts' ], $list );
        // Reminders: a yearly renewal within the reminder days, a trial within 3 days (checked a day ahead).
        $s = self::settings();
        if ( $s['remind_days'] > 0 ) {
            $y = $wpdb->get_var( "SELECT MIN(next_date) FROM $t WHERE status = 'active' AND (unit = 'year' OR (unit = 'month' AND every >= 12)) AND reminded IS NULL" );
            if ( $y ) $times[] = self::ts( $y ) - $s['remind_days'] * DAY_IN_SECONDS;
        }
        $tr = $wpdb->get_var( "SELECT MIN(next_date) FROM $t WHERE status = 'trial' AND reminded IS NULL" . ( $s['remind_trial'] ? '' : " AND auto <> ''" ) );
        if ( $tr ) $times[] = self::ts( $tr ) - 3 * DAY_IN_SECONDS;
        $times = array_filter( $times );
        return $times ? max( 1, (int) min( $times ) ) : 0;
    }

    /** Tells the platform when to wake this store next (once the request ends, only when it changed). */
    public static function queue_tell(): void {
        if ( self::$told_queued ) return;
        self::$told_queued = true;
        add_action( 'shutdown', static function () {
            self::tell_platform( self::next_due() );
        }, 50 );
    }

    public static function tell_platform( int $next ): void {
        // Rounded to the minute: small moves don't need a call.
        $next = $next ? (int) ( floor( $next / 60 ) * 60 ) : 0;
        if ( (int) get_option( self::TOLD, -1 ) === $next ) return;
        if ( ! class_exists( 'Qwoo_Platform_Connection' ) ) return;
        try {
            $answer = Qwoo_Platform_Connection::post( 'subscriptions-due', [ 'next' => $next ], 8 );
            if ( is_array( $answer ) && ! empty( $answer['ok'] ) ) update_option( self::TOLD, $next, false );
        } catch ( Throwable $e ) {
            error_log( '[qwoo subs] tell platform: ' . $e->getMessage() );
        }
    }

    /* ---------------- owner and shopper actions ---------------- */

    /**
     * Cancels. $now: access closes now (the owner's choice, or a cancelled first order); otherwise the shopper keeps
     * what they paid for until the next date. An open renewal order is cancelled.
     */
    public static function cancel( int $id, string $who, bool $now = false, string $why = '', string $reason = '' ) {
        $s = self::get( $id );
        if ( ! $s ) return new WP_Error( 'missing', 'This subscription doesn\'t exist.' );
        if ( in_array( $s['status'], [ 'cancelled', 'ended' ], true ) ) return self::view( $s, true );
        // A charge whose answer got lost: it may have paid this period after all.
        $last = $s['status'] === 'due' ? wc_get_order( (int) $s['last_order'] ) : null;
        $look = $last ? Qwoo_Sub_Pay::look( $last ) : '';
        if ( $look === 'paid' ) $s = self::get( $id );
        if ( $look === 'unsure' ) $last->add_order_note( 'The subscription was cancelled while it isn\'t known yet whether the saved card was charged for this order. Look for it at the payment company, and refund it if it\'s there.' );
        $open = $s['status'] === 'due' ? wc_get_order( (int) $s['last_order'] ) : null;
        if ( $open && ! $open->is_paid() && $open->has_status( [ 'pending', 'failed', 'on-hold' ] ) ) {
            $open->update_status( 'cancelled', 'The subscription was cancelled.' );
        }
        // Israel, billed yearly or less often, cancelled by the shopper: the unused part of the paid year goes back
        // (pro rata from now, Consumer Protection Law 13ד per Legal 2026-12-12) and access ends now.
        $refund_due = $who === 'shopper' && ! $now && $s['status'] === 'active' && self::is_il() && self::is_yearly( (int) $s['every'], (string) $s['unit'] ) && self::ts( $s['next_date'] ) > time();
        // Paid time left: trial and active keep access until the next date; due / paused have none left.
        $keep  = ! $now && ! $refund_due && in_array( $s['status'], [ 'trial', 'active' ], true ) && self::ts( $s['next_date'] ) > time();
        // Cancelled first: a refund that empties the order must not come back here through order_undone().
        self::update( $id, [ 'status' => 'cancelled', 'retry_at' => null, 'ends_at' => $keep ? $s['next_date'] : self::now(), 'access' => $keep ? 1 : 0 ] );
        if ( ! $keep ) self::set_access( self::get( $id ), false );
        self::event( $id, 'cancelled', $why !== '' ? $why : ( $keep ? sprintf( 'Cancelled. Access until %s.', self::date_text( $s['next_date'] ) ) : 'Cancelled.' ), 0, $who );
        $refund = $refund_due ? self::refund_unused( $s ) : [];
        $after  = self::get( $id );
        if ( $refund ) {
            $text = self::money( $refund['amount'] );
            self::event( $id, 'refund', ! empty( $refund['unsure'] ) ? sprintf( 'Unused part %s: %s', $text, $refund['why'] ) : ( $refund['manual'] ? sprintf( 'Unused part %s: return it to the customer by hand (%s).', $text, $refund['why'] ) : sprintf( 'Unused part refunded: %s', $text ) ), (int) $refund['order'], $who );
        }
        // The cancelled email's sentence: the paid time left, the refund, or why it was cancelled.
        $note = '';
        if ( $refund ) {
            $note = $refund['manual']
                ? sprintf( self::l( 'The unused part, %s, will be returned to you.', 'החלק שלא נוצל, %s, יוחזר אליך.' ), self::money( $refund['amount'] ) )
                : sprintf( self::l( 'The unused part, %s, is on its way back to your card.', 'החלק שלא נוצל, %s, יוחזר לכרטיס.' ), self::money( $refund['amount'] ) );
        } elseif ( $keep ) {
            $note = sprintf( self::l( 'You can use it until %s.', 'אפשר להמשיך להשתמש בו עד %s.' ), self::date_text( $s['next_date'] ) );
        } elseif ( $reason === 'failed' ) {
            $note = self::l( 'It was cancelled because the payment didn\'t go through. You can subscribe again any time.', 'הוא בוטל כי התשלום לא עבר. אפשר להצטרף שוב בכל זמן.' );
        }
        self::mail( 'sub_cancelled', $after, null, [ 'sub_cancel_note' => $note, 'sub_refund' => $refund ? self::money( $refund['amount'] ) : '' ] );
        do_action( 'qwoo_subscription_event', 'cancelled', $after );
        return self::view( $after, true ) + ( $refund ? [ 'refund' => self::money( $refund['amount'] ), 'refund_manual' => $refund['manual'] ] : [] );
    }

    /** The start of the period that ends at $next (one period back). */
    private static function period_start( int $next, int $every, string $unit ): int {
        $d = ( new DateTimeImmutable( '@' . $next ) )->setTimezone( new DateTimeZone( 'UTC' ) );
        if ( $unit === 'day' ) return $d->modify( '-' . $every . ' days' )->getTimestamp();
        if ( $unit === 'week' ) return $d->modify( '-' . ( 7 * $every ) . ' days' )->getTimestamp();
        return $d->modify( '-' . ( $unit === 'year' ? 12 * $every : $every ) . ' months' )->getTimestamp();
    }

    /**
     * Refunds the unused share of the last paid period (pro rata from now) on the order that paid it. Through the
     * payment provider when it can refund; otherwise a manual refund is recorded and the owner is told to return the
     * money by hand. Returns { amount, manual, order, why } or [] when nothing is due back.
     */
    private static function refund_unused( array $s ): array {
        $order = wc_get_order( (int) $s['last_order'] );
        if ( ! $order || ! $order->is_paid() ) return [];
        $next  = self::ts( $s['next_date'] );
        $start = self::period_start( $next, (int) $s['every'], (string) $s['unit'] );
        $left  = max( 0, min( 1, ( $next - time() ) / max( 1, $next - $start ) ) );
        // The period's price (a sign-up fee isn't refunded), never more than what's left on the order.
        $base   = min( (float) $s['amount'], (float) $order->get_total() - (float) $order->get_total_refunded() );
        $amount = round( $base * $left, wc_get_price_decimals() );
        if ( $amount <= 0 ) return [];
        $gws   = function_exists( 'WC' ) && WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : [];
        $gw    = $gws[ $order->get_payment_method() ] ?? null;
        $auto  = $gw && $gw->supports( 'refunds' ) && ( ! method_exists( $gw, 'can_refund_order' ) || $gw->can_refund_order( $order ) );
        $why   = '';
        $reason = sprintf( 'Subscription #%d cancelled by the customer: the unused part of the period.', (int) $s['id'] );
        $r = wc_create_refund( [ 'order_id' => $order->get_id(), 'amount' => $amount, 'reason' => $reason, 'refund_payment' => $auto, 'restock_items' => false ] );
        if ( is_wp_error( $r ) && $auto && Qwoo_Pay_Watch::was_refund_unsure( $order ) ) {
            // It may have gone through: nothing is recorded, and nobody is told to send the money again before looking.
            $why = $r->get_error_message();
            $order->add_order_note( sprintf( 'Subscription #%d was cancelled by the customer and %s goes back to them. %s', (int) $s['id'], self::money( $amount ), $why ) );
            self::tell_owner_refund( $s, $order, $amount, $why, true );
            return [ 'amount' => $amount, 'manual' => true, 'unsure' => true, 'order' => $order->get_id(), 'why' => $why ];
        }
        if ( is_wp_error( $r ) && $auto ) {
            $why  = $r->get_error_message();
            $auto = false;
            $r    = wc_create_refund( [ 'order_id' => $order->get_id(), 'amount' => $amount, 'reason' => $reason, 'refund_payment' => false, 'restock_items' => false ] );
        }
        if ( is_wp_error( $r ) ) $why = $r->get_error_message();
        if ( ! $auto ) {
            if ( $why === '' ) $why = $gw ? 'the payment method can\'t refund by itself' : 'no payment method to refund through';
            $order->add_order_note( sprintf( 'Subscription #%d was cancelled by the customer. Return %s to them by hand (%s).', (int) $s['id'], self::money( $amount ), $why ) );
            self::tell_owner_refund( $s, $order, $amount, $why );
        }
        return [ 'amount' => $amount, 'manual' => ! $auto, 'order' => $order->get_id(), 'why' => $why ];
    }

    /** A refund the payment provider couldn't make: the owner gets an email (and the subscription's history says it). */
    private static function tell_owner_refund( array $s, WC_Order $order, float $amount, string $why, bool $unsure = false ): void {
        $to = self::store_email();
        if ( $to === '' ) return;
        $platform = get_option( 'qwoo_platform_connection', [] );
        $base     = is_array( $platform ) ? rtrim( (string) ( $platform['platform_url'] ?? '' ), '/' ) : '';
        $subject  = sprintf( self::l( 'Return %1$s to a customer by hand: %2$s', 'צריך להחזיר %1$s ללקוח ידנית: %2$s' ), self::money( $amount ), (string) $s['name'] );
        $text     = sprintf( self::l(
            "%1\$s cancelled their yearly subscription to %2\$s. The unused part, %3\$s, goes back to them, but the payment method couldn't refund it by itself (%4\$s).\n\nPlease return %3\$s to the customer by hand (order #%5\$s). The refund is already recorded on the order.",
            "%1\$s ביטל/ה את המנוי השנתי ל%2\$s. החלק שלא נוצל, %3\$s, מוחזר ללקוח, אבל אמצעי התשלום לא יכול להחזיר אותו לבד (%4\$s).\n\nצריך להחזיר ללקוח %3\$s ידנית (הזמנה %5\$s). ההחזר כבר רשום בהזמנה."
        ), (string) $s['email'], (string) $s['name'], self::money( $amount ), $why, $order->get_order_number() );
        if ( $unsure ) {
            $subject = sprintf( self::l( 'Check a refund of %1$s: %2$s', 'צריך לבדוק החזר של %1$s: %2$s' ), self::money( $amount ), (string) $s['name'] );
            $text    = sprintf( self::l(
                "%1\$s cancelled their yearly subscription to %2\$s, and the unused part, %3\$s, goes back to them. We sent the refund, but the payment company didn't answer, so it may have gone through.\n\nPlease look at the payment of order #%4\$s on the payment company's site first. If the refund is there, record it on the order without sending money. If it isn't, refund it from the order.",
                "%1\$s ביטל/ה את המנוי השנתי ל%2\$s, והחלק שלא נוצל, %3\$s, מוחזר ללקוח. שלחנו את ההחזר, אבל חברת התשלומים לא ענתה, ולכן ייתכן שהוא כבר בוצע.\n\nקודם צריך לבדוק את התשלום של הזמנה %4\$s באתר של חברת התשלומים. אם ההחזר מופיע שם, רושמים אותו בהזמנה בלי לשלוח כסף. אם לא, עושים החזר מתוך ההזמנה."
            ), (string) $s['email'], (string) $s['name'], self::money( $amount ), $order->get_order_number() );
        }
        if ( $base !== '' ) $text .= "\n\n" . $base . '/subscriptions/' . (int) $s['id'];
        wp_mail( $to, $subject, $text );
    }

    public static function pause( int $id, string $who ) {
        $s = self::get( $id );
        if ( ! $s || ! in_array( $s['status'], [ 'trial', 'active', 'due' ], true ) ) return new WP_Error( 'state', 'Only a running subscription can be paused.' );
        self::update( $id, [ 'status' => 'paused', 'retry_at' => null, 'access' => 0 ] );
        self::set_access( self::get( $id ), false );
        self::event( $id, 'paused', 'Paused by the store.', 0, $who );
        do_action( 'qwoo_subscription_event', 'paused', self::get( $id ) );
        return self::view( self::get( $id ), true );
    }

    /** Back from a pause: with an unpaid renewal it waits for that payment (due); else active from the next date. */
    public static function resume( int $id, string $who ) {
        $s = self::get( $id );
        if ( ! $s || $s['status'] !== 'paused' ) return new WP_Error( 'state', 'Only a paused subscription can be resumed.' );
        $open = wc_get_order( (int) $s['last_order'] );
        if ( $open && (int) $open->get_meta( self::ORDER_META ) === $id && ! $open->is_paid() && $open->has_status( [ 'pending', 'failed', 'on-hold' ] ) ) {
            self::update( $id, [ 'status' => 'due', 'retry' => 0, 'retry_at' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ), 'access' => 1 ] );
        } else {
            $next = max( self::ts( $s['next_date'] ), time() + HOUR_IN_SECONDS );
            self::update( $id, [ 'status' => 'active', 'next_date' => gmdate( 'Y-m-d H:i:s', $next ), 'access' => 1 ] );
        }
        self::set_access( self::get( $id ), true );
        self::event( $id, 'resumed', 'Resumed by the store.', 0, $who );
        return self::view( self::get( $id ), true );
    }

    /** "Charge now": an open renewal is charged (or its link sent) again; a running one renews today. */
    public static function charge_now( int $id, string $who ) {
        $s = self::get( $id );
        if ( ! $s || ! in_array( $s['status'], [ 'trial', 'active', 'due', 'paused' ], true ) ) return new WP_Error( 'state', 'This subscription can\'t be charged now.' );
        if ( ! self::claim( $id ) ) return new WP_Error( 'busy', 'This subscription is being charged right now. Try again in a few minutes.' );
        try {
            $open = in_array( $s['status'], [ 'due', 'paused' ], true ) ? wc_get_order( (int) $s['last_order'] ) : null;
            if ( $open && ! $open->is_paid() && $open->has_status( [ 'pending', 'failed', 'on-hold' ] ) ) {
                if ( $s['auto'] === '' ) return new WP_Error( 'no_card', 'There is no saved card to charge. Send the pay link instead.' );
                $res = self::collect( $s, $open, $who, false );
            } else {
                if ( $s['auto'] === '' && $who !== 'system' ) {
                    // No card: the renewal order is made and its pay link goes out.
                    $r = self::renew( $s, $who );
                    return is_wp_error( $r ) ? $r : self::view( self::get( $id ), true ) + [ 'result' => $r ];
                }
                $res = self::renew( $s, $who );
            }
            return is_wp_error( $res ) ? $res : self::view( self::get( $id ), true ) + [ 'result' => $res ];
        } finally {
            self::release( $id );
        }
    }

    /** "Send pay link": the open renewal's link again (or a new renewal when none is open). */
    public static function send_link( int $id, string $who ) {
        $s = self::get( $id );
        if ( ! $s ) return new WP_Error( 'missing', 'This subscription doesn\'t exist.' );
        $open = wc_get_order( (int) $s['last_order'] );
        if ( ! $open || (int) $open->get_meta( self::ORDER_META ) !== $id || $open->is_paid() || ! $open->has_status( [ 'pending', 'failed', 'on-hold' ] ) ) {
            return new WP_Error( 'none', 'There is no payment waiting. Use Charge now to start the next one today.' );
        }
        self::mail( 'sub_payment_due', $s, $open );
        self::event( $id, 'link', 'Pay link sent by the store', $open->get_id(), $who );
        return self::view( self::get( $id ), true ) + [ 'pay_url' => self::pay_url( $open ) ];
    }

    public static function set_next_date( int $id, string $date, string $who ) {
        $s = self::get( $id );
        if ( ! $s || ! in_array( $s['status'], [ 'trial', 'active' ], true ) ) return new WP_Error( 'state', 'The next charge date can be changed only while the subscription runs.' );
        $ts = strtotime( $date . ' 09:00:00 ' . wp_timezone_string() );
        if ( ! $ts || $ts < time() + 3600 || $ts > time() + 3 * YEAR_IN_SECONDS ) return new WP_Error( 'date', 'Choose a date from tomorrow on.' );
        $set = [ 'next_date' => gmdate( 'Y-m-d H:i:s', $ts ), 'reminded' => null, 'anchor' => (int) gmdate( 'j', $ts ) ];
        if ( $s['status'] === 'trial' ) $set['trial_end'] = $set['next_date'];
        self::update( $id, $set );
        self::event( $id, 'date', sprintf( 'Next charge moved to %s', self::date_text( $set['next_date'] ) ), 0, $who );
        return self::view( self::get( $id ), true );
    }

    /* ---------------- course access ---------------- */

    /** Openly Courses: the first order's access rows follow the subscription (Qwoo_Courses::order_access). */
    private static function set_access( ?array $s, bool $on ): void {
        if ( ! $s || ! class_exists( 'Qwoo_Courses' ) || ! method_exists( 'Qwoo_Courses', 'order_access' ) ) return;
        Qwoo_Courses::order_access( (int) $s['origin_order'], (int) $s['product_id'], $on );
    }

    /* ---------------- emails ---------------- */

    /** The storefront's pay page for an order (no backend links in emails). */
    public static function pay_url( WC_Order $order ): string {
        $front = class_exists( 'Qwoo_Technical_Settings' ) ? rtrim( (string) Qwoo_Technical_Settings::get_primary_frontend_domain(), '/' ) : '';
        if ( $front === '' ) return '';
        return $front . '/pay/' . $order->get_id() . '?key=' . rawurlencode( $order->get_order_key() );
    }

    public static function email_args( array $s, ?WC_Order $order ): array {
        $u = $s['user_id'] ? get_userdata( (int) $s['user_id'] ) : null;
        return [
            'first_name'    => $u ? (string) ( $u->first_name ?: $u->display_name ) : '',
            'product_name'  => (string) $s['name'],
            'sub_amount'    => self::money( $order ? $order->get_total() : $s['amount'] ),
            'sub_period'    => self::period_text( (int) $s['every'], (string) $s['unit'] ),
            'sub_next_date' => self::date_text( $s['status'] === 'cancelled' ? ( $s['ends_at'] ?: $s['next_date'] ) : $s['next_date'] ),
            'sub_ends_at'   => self::date_text( $s['ends_at'] ?: '' ),
            'sub_next_try'  => self::next_try_text( $s ),
            'sub_refund'    => '',
            'sub_cancel_note' => '',
            'pay_url'       => $order ? self::pay_url( $order ) : '',
        ];
    }

    /**
     * The "Payment failed" email's sentence about what happens next: the next try (a saved card), the next email
     * (pay by link), or, after the last one, the day it's paused or cancelled.
     */
    private static function next_try_text( array $s ): string {
        if ( $s['status'] !== 'due' || ! $s['retry_at'] ) return '';
        $date    = self::date_text( $s['retry_at'] );
        $retries = self::settings()['retries'];
        if ( (int) $s['retry'] >= count( $retries ) ) {
            return self::settings()['after'] === 'cancel'
                ? sprintf( self::l( 'If it isn\'t paid by %s, the subscription will be cancelled.', 'אם התשלום לא יעבור עד %s, המנוי יבוטל.' ), $date )
                : sprintf( self::l( 'If it isn\'t paid by %s, the subscription will be paused.', 'אם התשלום לא יעבור עד %s, המנוי יושהה.' ), $date );
        }
        return $s['auto'] !== ''
            ? sprintf( self::l( 'We\'ll try again on %s.', 'ננסה שוב ב־%s.' ), $date )
            : sprintf( self::l( 'We\'ll email you again on %s.', 'נשלח מייל נוסף ב־%s.' ), $date );
    }

    private static function mail( string $id, ?array $s, ?WC_Order $order, array $extra = [] ): void {
        if ( ! $s || ! class_exists( 'Qwoo_Store_Emails' ) ) return;
        $to = (string) $s['email'];
        if ( $s['user_id'] ) {
            $u = get_userdata( (int) $s['user_id'] );
            if ( $u && is_email( $u->user_email ) ) $to = $to !== '' ? $to : (string) $u->user_email;
        }
        if ( ! is_email( $to ) ) return;
        // The subject: the owner's own, else the email's ready-made title (Qwoo_Store_Emails::copy_for).
        Qwoo_Store_Emails::send_own( $id, $to, Qwoo_Store_Emails::default_subject( $id ), array_merge( self::email_args( $s, $order ), $extra ), $order );
    }

    /* ---------------- views ---------------- */

    /** A subscription as the dashboard (full) or the shopper sees it. */
    public static function view( array $s, bool $full = false ): array {
        $order = (int) $s['last_order'] ? wc_get_order( (int) $s['last_order'] ) : null;
        $open  = $order && (int) $order->get_meta( self::ORDER_META ) === (int) $s['id'] && ! $order->is_paid() && $order->has_status( [ 'pending', 'failed', 'on-hold' ] ) ? $order : null;
        $pid   = (int) ( $s['variation_id'] ?: $s['product_id'] );
        $p     = $pid ? wc_get_product( $pid ) : null;
        $img   = $p && $p->get_image_id() ? wp_get_attachment_image_url( (int) $p->get_image_id(), 'woocommerce_thumbnail' ) : '';
        $out   = [
            'id'          => (int) $s['id'],
            'status'      => (string) $s['status'],
            'name'        => (string) $s['name'],
            'image'       => $img ?: '',
            'product_id'  => (int) $s['product_id'],
            'amount'      => wc_format_decimal( $s['amount'], wc_get_price_decimals() ),
            'amount_text' => self::money( $s['amount'] ),
            'currency'    => (string) $s['currency'],
            'every'       => (int) $s['every'],
            'unit'        => (string) $s['unit'],
            'period_text' => self::period_text( (int) $s['every'], (string) $s['unit'] ),
            'payments_total' => (int) $s['payments_total'],
            'payments_made'  => (int) $s['payments_made'],
            'next_date'   => in_array( $s['status'], [ 'trial', 'active' ], true ) ? self::iso( $s['next_date'] ) : '',
            'next_text'   => in_array( $s['status'], [ 'trial', 'active' ], true ) ? self::date_text( $s['next_date'] ) : '',
            'ends_at'     => self::iso( $s['ends_at'] ),
            'ends_text'   => self::date_text( $s['ends_at'] ),
            'trial_end'   => self::iso( $s['trial_end'] ),
            'access'      => (bool) (int) $s['access'],
            'can_cancel'  => in_array( $s['status'], [ 'trial', 'active', 'due', 'paused' ], true ) && ( $full || self::shopper_can_cancel( $s ) ),
            // Cancelling now refunds the unused part and closes access at once (Israel, yearly or longer).
            'cancel_refund' => $s['status'] === 'active' && self::is_il() && self::is_yearly( (int) $s['every'], (string) $s['unit'] ),
            'contact'     => self::shopper_can_cancel( $s ) ? '' : self::store_email(),
            'method'      => (string) ( $s['method_title'] ?: $s['method'] ),
            'auto'        => $s['auto'] !== '',
            'card'        => (string) $s['card'],
            'pay_url'     => $open ? self::pay_url( $open ) : '',
            'due_amount'  => $open ? self::money( $open->get_total() ) : '',
            'due_since'   => $open && $open->get_date_created() ? $open->get_date_created()->date( 'c' ) : '',
            'created'     => self::iso( $s['created'] ),
        ];
        if ( $full ) {
            global $wpdb;
            $u = $s['user_id'] ? get_userdata( (int) $s['user_id'] ) : null;
            $out += [
                'customer'     => $u ? trim( $u->first_name . ' ' . $u->last_name ) ?: $u->display_name : '',
                'email'        => (string) $s['email'],
                'user_id'      => (int) $s['user_id'],
                'origin_order' => (int) $s['origin_order'],
                'open_order'   => $open ? $open->get_id() : 0,
                'retry'        => (int) $s['retry'],
                'retry_at'     => self::iso( $s['retry_at'] ),
                'cancel_ok'    => self::shopper_can_cancel( $s ),
                'events'       => array_map( static fn( $e ) => [ 'type' => $e['type'], 'note' => $e['note'], 'order_id' => (int) $e['order_id'], 'who' => $e['who'], 'at' => self::iso( $e['created'] ) ],
                    (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::events_table() . ' WHERE sub_id = %d ORDER BY id DESC LIMIT 100', (int) $s['id'] ), ARRAY_A ) ),
                'orders'       => self::orders_of( $s ),
            ];
        }
        return $out;
    }

    private static function orders_of( array $s ): array {
        $ids   = wc_get_orders( [ 'limit' => 50, 'return' => 'ids', 'meta_key' => self::ORDER_META, 'meta_value' => (int) $s['id'], 'orderby' => 'date', 'order' => 'DESC' ] );
        $ids[] = (int) $s['origin_order'];
        $out   = [];
        foreach ( array_unique( array_map( 'intval', (array) $ids ) ) as $oid ) {
            $o = wc_get_order( $oid );
            if ( $o ) $out[] = [ 'id' => $o->get_id(), 'number' => $o->get_order_number(), 'status' => $o->get_status(), 'total' => self::money( $o->get_total() ), 'date' => $o->get_date_created() ? $o->get_date_created()->date( 'c' ) : '', 'first' => $oid === (int) $s['origin_order'] ];
        }
        return $out;
    }

    /* ---------------- the dashboard ---------------- */

    /** Sales → Subscriptions and Settings → Subscriptions: one signed action, "subscriptions", with these ops. */
    public static function dashboard( array $params ) {
        if ( ! self::tables_ok() ) return new WP_Error( 'db', 'Subscriptions aren\'t ready on this store yet. Try again in a minute.' );
        $op  = (string) ( $params['op'] ?? '' );
        $p   = is_array( $params['params'] ?? null ) ? $params['params'] : [];
        $id  = absint( $p['id'] ?? 0 );
        $who = strpos( (string) ( $p['reason'] ?? '' ), 'AI: ' ) === 0 ? 'ai' : 'owner';
        switch ( $op ) {
            case 'list':          return self::d_list( $p );
            case 'get':
                $s = self::get( $id );
                return $s ? self::view( $s, true ) : new WP_Error( 'missing', 'This subscription doesn\'t exist.' );
            case 'charge':        return self::charge_now( $id, $who );
            case 'send_link':     return self::send_link( $id, $who );
            case 'pause':         return self::pause( $id, $who );
            case 'resume':        return self::resume( $id, $who );
            case 'cancel':        return self::cancel( $id, $who, ! empty( $p['now'] ) );
            case 'set_date':      return self::set_next_date( $id, (string) ( $p['date'] ?? '' ), $who );
            case 'settings':      return self::settings_state();
            case 'settings_save': return self::save_settings( $p );
            case 'terms_preview': return self::terms_state() + [ 'html' => self::terms_html() ];
            case 'terms_add':     return self::terms_add();
            case 'tick':          return self::tick( 20 );
        }
        return new WP_Error( 'op', 'Unknown operation.' );
    }

    /* ---------------- the store's terms page: a subscriptions section (Legal 2026-12-12, section 4) ---------------- */

    private static function terms_he(): bool {
        return ( class_exists( 'Qwoo_Store_Language' ) ? Qwoo_Store_Language::get() : ( class_exists( 'Qwoo_I18n' ) ? Qwoo_I18n::default_code() : 'en' ) ) === 'he';
    }

    /** What shows the section is already on the page: its heading. */
    private static function terms_marker(): string {
        return self::terms_he() ? '<h2>מנויים</h2>' : '<h2>Subscriptions</h2>';
    }

    /** The section in the store's language, filled from its settings (email, pause / cancel, Israel's yearly refund, reminders). */
    public static function terms_html(): string {
        $he    = self::terms_he();
        $set   = self::settings();
        $il    = self::is_il();
        $email = self::store_email();
        $mail  = $email !== '' ? '<a href="mailto:' . esc_attr( $email ) . '">' . esc_html( $email ) . '</a>' : '';
        $year  = $set['remind_days'] > 0;
        $trial = $set['remind_trial'];
        if ( $he ) {
            $stop   = 'התשלומים נפסקים תוך 3 ימי עסקים לכל היותר' . ( $il ? '. הזמן ששולם כבר נשאר פתוח עד שהוא נגמר, והחלק שלא נוצל מתשלום שנתי מוחזר.' : ', והזמן ששולם כבר נשאר פתוח עד שהוא נגמר.' );
            $cancel = 'אפשר לבטל בכל זמן בחשבון שלי ← מנויים' . ( $mail !== '' ? ', או בפנייה אלינו ב־' . $mail : '' ) . '. ' . $stop;
            $after  = $set['after'] === 'cancel' ? 'מבוטל' : 'מושהה עד לתשלום';
            $remind = $year && $trial ? 'נשלח תזכורת לפני סוף תקופת ניסיון ולפני חידוש שנתי.' : ( $year ? 'נשלח תזכורת לפני חידוש שנתי.' : ( $trial ? 'נשלח תזכורת לפני סוף תקופת ניסיון.' : '' ) );
            $items  = [
                'חלק מהמוצרים נמכרים כמנוי. המחיר, תדירות התשלום, תקופת ניסיון או דמי הצטרפות, ומועד החיוב הראשון מוצגים לפני ההזמנה.',
                'כל חידוש מחויב במחיר שבו הצטרפת, בכרטיס השמור או בקישור לתשלום שנשלח במייל. שינוי מחיר במנוי קיים טעון הסכמה.',
                $cancel,
                'אם תשלום נכשל, ננסה שוב ונשלח מייל בכל פעם. אחרי הניסיון האחרון המנוי ' . $after . '.',
                $remind,
                'אין בכך כדי לגרוע מזכויות לפי חוק הגנת הצרכן.',
            ];
        } else {
            $stop   = 'Payments stop within 3 business days at most' . ( $il ? '. Time you already paid for stays open until it ends, and the unused part of a yearly payment is refunded.' : ', and time you already paid for stays open until it ends.' );
            $cancel = 'You can cancel any time in My account → Subscriptions' . ( $mail !== '' ? ', or by writing to us at ' . $mail : '' ) . '. ' . $stop;
            $after  = $set['after'] === 'cancel' ? 'cancelled' : 'paused until you pay';
            $remind = $year && $trial ? 'We remind you before a free trial ends and before a yearly renewal.' : ( $year ? 'We remind you before a yearly renewal.' : ( $trial ? 'We remind you before a free trial ends.' : '' ) );
            $items  = [
                'Some products are sold as subscriptions. The price, how often you pay, any free trial or sign-up fee, and the date of the first charge are shown before you order.',
                'Each renewal is charged at the price you subscribed at, either to your saved card or by a payment link we email you. A price change for an existing subscription needs your OK.',
                $cancel,
                'If a payment fails, we try again and email you each time. After the last try the subscription is ' . $after . '.',
                $remind,
                'This doesn\'t limit any rights you have under consumer law.',
            ];
        }
        $li = '';
        foreach ( array_filter( $items ) as $item ) {
            // Only the email link is HTML; the rest is plain text.
            $li .= '<li>' . ( strpos( $item, '<a href="mailto:' ) !== false ? $item : esc_html( $item ) ) . '</li>';
        }
        return self::terms_marker() . '<ul>' . $li . '</ul>';
    }

    /** Settings → Subscriptions → "Your terms page": { page: { title, slug, status } | null, added }. */
    public static function terms_state(): array {
        $info = class_exists( 'Shop_Settings_Builder' ) && method_exists( 'Shop_Settings_Builder', 'role_page_info' ) ? Shop_Settings_Builder::role_page_info( 'terms', self::terms_marker() ) : null;
        return [
            'page'  => $info ? [ 'title' => $info['title'], 'slug' => $info['slug'], 'status' => $info['status'] ] : null,
            'added' => $info ? (bool) $info['has'] : false,
        ];
    }

    private static function terms_add() {
        if ( ! class_exists( 'Shop_Settings_Builder' ) || ! method_exists( 'Shop_Settings_Builder', 'append_role_section' ) ) return new WP_Error( 'builder', 'The Store builder isn\'t ready on this store.' );
        $res = Shop_Settings_Builder::append_role_section( 'terms', self::terms_html(), self::terms_marker() );
        if ( is_wp_error( $res ) ) return $res;
        return self::terms_state() + [ 'result' => $res ];
    }

    private static function d_list( array $p ): array {
        global $wpdb;
        $t      = self::table();
        $status = (string) ( $p['status'] ?? '' );
        $where  = [ '1=1' ];
        if ( $status === 'failed' ) $where[] = "status IN ('due','paused')";
        elseif ( $status === 'running' ) $where[] = "status IN ('trial','active','due')";
        elseif ( in_array( $status, self::STATUSES, true ) ) $where[] = $wpdb->prepare( 'status = %s', $status );
        if ( ! empty( $p['product'] ) ) $where[] = $wpdb->prepare( 'product_id = %d', absint( $p['product'] ) );
        if ( ! empty( $p['user'] ) ) $where[] = $wpdb->prepare( 'user_id = %d', absint( $p['user'] ) );
        $q = trim( (string) ( $p['q'] ?? '' ) );
        if ( $q !== '' ) $where[] = $wpdb->prepare( '(email LIKE %s OR name LIKE %s OR id = %d)', '%' . $wpdb->esc_like( $q ) . '%', '%' . $wpdb->esc_like( $q ) . '%', (int) $q );
        $page  = max( 1, (int) ( $p['page'] ?? 1 ) );
        $per   = 50;
        $sql   = implode( ' AND ', $where );
        $rows  = (array) $wpdb->get_results( "SELECT * FROM $t WHERE $sql ORDER BY id DESC LIMIT " . ( ( $page - 1 ) * $per ) . ", $per", ARRAY_A );
        $total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $t WHERE $sql" );
        $counts = [];
        foreach ( (array) $wpdb->get_results( "SELECT status, COUNT(*) n FROM $t GROUP BY status", ARRAY_A ) as $r ) $counts[ $r['status'] ] = (int) $r['n'];
        // Money every month from running subscriptions (a yearly one counts a twelfth, a weekly one 52/12).
        $monthly = 0.0;
        foreach ( (array) $wpdb->get_results( "SELECT amount, every, unit FROM $t WHERE status IN ('active','due')", ARRAY_A ) as $r ) {
            $per_month = [ 'day' => 365 / 12, 'week' => 52 / 12, 'month' => 1, 'year' => 1 / 12 ][ $r['unit'] ] ?? 1;
            $monthly  += (float) $r['amount'] * $per_month / max( 1, (int) $r['every'] );
        }
        $items = array_map( static function ( $s ) {
            $v = self::view( $s, false );
            $u = $s['user_id'] ? get_userdata( (int) $s['user_id'] ) : null;
            return $v + [ 'customer' => $u ? ( trim( $u->first_name . ' ' . $u->last_name ) ?: $u->display_name ) : '', 'email' => (string) $s['email'], 'retry' => (int) $s['retry'] ];
        }, $rows );
        return [ 'items' => $items, 'total' => $total, 'page' => $page, 'pages' => max( 1, (int) ceil( $total / $per ) ), 'counts' => (object) $counts, 'monthly' => self::money( $monthly ), 'currency' => get_woocommerce_currency() ];
    }

    /* ---------------- shopper routes ---------------- */

    public static function routes() {
        register_rest_route( 'qwoo/v1', '/my-subscriptions', [ 'methods' => 'GET', 'callback' => [ __CLASS__, 'rest_mine' ], 'permission_callback' => 'qwoo_require_login' ] );
        register_rest_route( 'qwoo/v1', '/my-subscriptions/cancel', [ 'methods' => 'POST', 'callback' => [ __CLASS__, 'rest_cancel' ], 'permission_callback' => 'qwoo_require_login' ] );
        // The pay page (/pay/<order>?key=…): the order key proves it's the shopper's (also signed out).
        register_rest_route( 'qwoo/v1', '/pay-order', [
            [ 'methods' => 'GET', 'callback' => [ 'Qwoo_Sub_Pay', 'rest_order' ], 'permission_callback' => '__return_true' ],
            [ 'methods' => 'POST', 'callback' => [ 'Qwoo_Sub_Pay', 'rest_pay' ], 'permission_callback' => '__return_true' ],
        ] );
        register_rest_route( 'qwoo/v1', '/pay-order/stripe-done', [ 'methods' => 'POST', 'callback' => [ 'Qwoo_Sub_Pay', 'rest_stripe_done' ], 'permission_callback' => '__return_true' ] );
    }

    private static function no_cache( $data ) {
        $r = rest_ensure_response( $data );
        $r->header( 'Cache-Control', 'no-store, private' );
        return $r;
    }

    public static function rest_mine() {
        if ( ! self::tables_ok() ) return self::no_cache( [ 'subscriptions' => [] ] );
        global $wpdb;
        $rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE user_id = %d ORDER BY id DESC LIMIT 50', get_current_user_id() ), ARRAY_A );
        return self::no_cache( [ 'subscriptions' => array_map( static fn( $s ) => self::view( $s, false ), $rows ) ] );
    }

    /** Cancelling is as easy as joining: one press, from My account (when the plan lets the shopper cancel). */
    public static function rest_cancel( WP_REST_Request $r ) {
        $s = self::get( absint( $r->get_param( 'id' ) ) );
        if ( ! $s || (int) $s['user_id'] !== get_current_user_id() ) return new WP_Error( 'missing', Qwoo_I18n::t( 'Not found.' ), [ 'status' => 404 ] );
        if ( ! self::shopper_can_cancel( $s ) ) {
            $mail = self::store_email();
            return new WP_Error( 'cancel', $mail !== '' ? sprintf( self::l( 'To cancel this subscription, contact us at %s.', 'לביטול המנוי אפשר לפנות אלינו ב־%s.' ), $mail ) : self::l( 'To cancel this subscription, contact the store.', 'כדי לבטל את המנוי הזה, אפשר לפנות לחנות.' ), [ 'status' => 403 ] );
        }
        $out = self::cancel( (int) $s['id'], 'shopper' );
        return is_wp_error( $out ) ? $out : self::no_cache( self::view( self::get( (int) $s['id'] ), false ) + ( isset( $out['refund'] ) ? [ 'refund' => $out['refund'] ] : [] ) );
    }

    /* ---------------- AI (yallaflow-ai through the dashboard action) and the customer page ---------------- */

    /** A customer's subscriptions (the customer page, the AI's get_customer). */
    public static function for_user( int $user_id ): array {
        if ( ! $user_id || ! self::tables_ok() ) return [];
        global $wpdb;
        $rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE user_id = %d ORDER BY id DESC LIMIT 20', $user_id ), ARRAY_A );
        return array_map( static fn( $s ) => self::view( $s, false ), $rows );
    }

    /** Whether the store has any subscription at all (the platform's clock skips stores with none). */
    public static function any(): bool {
        if ( ! self::tables_ok() ) return false;
        global $wpdb;
        return (bool) $wpdb->get_var( 'SELECT id FROM ' . self::table() . ' LIMIT 1' );
    }
}

Qwoo_Subscriptions::init();
