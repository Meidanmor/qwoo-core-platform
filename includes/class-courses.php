<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Openly Courses, round 1 (2026-12-11, plans/openly-courses.md).
 *
 * Courses are sold as ordinary products through the store's own cart and checkout:
 * a product says which courses it opens (product meta _qwoo_course, one row per course
 * id, and _qwoo_course_days: 0 = for good, else days from the purchase). A paid order
 * (processing / completed) gives the buyer access; a refund or a cancel takes it away.
 * A buyer with no account gets one (the order's email), with a set-password link in
 * the "your course is ready" email.
 *
 *   post type   qwoo_course       title, post_name (address), status draft | publish
 *   post meta   _qwoo_course      { summary, image, order: free | in_order, modules: [
 *                                   { id, title, drip_days, lessons: [ { id, title, kind: video | text,
 *                                     video: { source: youtube | vimeo | media | url, value }, body, files: [ media ids ],
 *                                     free, drip_days, minutes } ] } ] }
 *   table       qwoo_course_access    who may learn what (from an order or added by the owner)
 *   table       qwoo_course_progress  lessons done and where the video stopped
 *
 * Only while the platform's plan gives the store "courses" (Qwoo_Platform_Dashboard::has_feature):
 * the platform turns it on for its testers first (wp-admin → Settings → Openly Courses: off / test / live).
 * Lesson content is given out only here, after the checks: free preview lessons to anyone,
 * the rest to people with access, once open (days after joining, or after the previous lesson).
 */
class Qwoo_Courses {

    const TYPE        = 'qwoo_course';
    const META        = '_qwoo_course';
    const PRODUCT     = '_qwoo_course';       // one row per course id
    const DAYS        = '_qwoo_course_days';
    const DB_OPTION   = 'qwoo_courses_db';
    const DB_VERSION  = '1';
    const NS          = 'qwoo/v1';
    const MAX_MODULES = 60;
    const MAX_LESSONS = 500;
    const MAX_BODY    = 60000;
    const MAX_FILES   = 10;
    const SOURCES     = [ 'youtube', 'vimeo', 'media', 'url' ];

    public static function init() {
        add_action( 'init', [ __CLASS__, 'register' ] );
        add_action( 'init', [ __CLASS__, 'maybe_install' ], 20 );
        add_action( 'rest_api_init', [ __CLASS__, 'routes' ] );
        add_action( 'woocommerce_order_status_processing', [ __CLASS__, 'order_paid' ], 20 );
        add_action( 'woocommerce_order_status_completed', [ __CLASS__, 'order_paid' ], 20 );
        add_action( 'woocommerce_order_status_refunded', [ __CLASS__, 'order_undone' ], 20 );
        add_action( 'woocommerce_order_status_cancelled', [ __CLASS__, 'order_undone' ], 20 );
        add_filter( 'woocommerce_checkout_registration_required', [ __CLASS__, 'account_needed' ] );
    }

    public static function on(): bool {
        return class_exists( 'Qwoo_Platform_Dashboard' ) && Qwoo_Platform_Dashboard::has_feature( 'courses' );
    }

    private static function he(): bool {
        return class_exists( 'Qwoo_I18n' ) && Qwoo_I18n::default_code() === 'he';
    }

    private static function l( string $en, string $he ): string {
        return self::he() ? $he : $en;
    }

    public static function register() {
        register_post_type( self::TYPE, [
            'public'              => false,
            'publicly_queryable'  => false,
            'exclude_from_search' => true,
            'show_ui'             => false,
            'show_in_rest'        => false,
            'rewrite'             => false,
            'query_var'           => false,
            'supports'            => [ 'title' ],
            'label'               => 'Courses',
        ] );
    }

    private static function access_table(): string {
        global $wpdb;
        return $wpdb->prefix . 'qwoo_course_access';
    }

    private static function progress_table(): string {
        global $wpdb;
        return $wpdb->prefix . 'qwoo_course_progress';
    }

    public static function maybe_install() {
        if ( get_option( self::DB_OPTION ) === self::DB_VERSION ) return;
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();
        dbDelta( 'CREATE TABLE ' . self::access_table() . " (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        user_id BIGINT UNSIGNED NOT NULL,
        course_id BIGINT UNSIGNED NOT NULL,
        source VARCHAR(10) NOT NULL DEFAULT 'order',
        order_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
        product_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
        started DATETIME NOT NULL,
        expires DATETIME NULL,
        completed DATETIME NULL,
        status VARCHAR(10) NOT NULL DEFAULT 'active',
        PRIMARY KEY  (id),
        KEY user_course (user_id,course_id),
        KEY course (course_id),
        KEY order_id (order_id)
        ) $charset;" );
        dbDelta( 'CREATE TABLE ' . self::progress_table() . " (
        user_id BIGINT UNSIGNED NOT NULL,
        course_id BIGINT UNSIGNED NOT NULL,
        lesson_id VARCHAR(24) NOT NULL,
        done DATETIME NULL,
        pos INT UNSIGNED NOT NULL DEFAULT 0,
        updated DATETIME NOT NULL,
        PRIMARY KEY  (user_id,course_id,lesson_id),
        KEY course (course_id)
        ) $charset;" );
        update_option( self::DB_OPTION, self::DB_VERSION, false );
    }

    /* ---------------- the course itself ---------------- */

    private static function id_ok( $v ): string {
        $v = strtolower( (string) $v );
        return preg_match( '/^[a-z0-9_]{3,24}$/', $v ) ? $v : '';
    }

    private static function new_id( string $prefix ): string {
        return $prefix . '_' . strtolower( wp_generate_password( 10, false, false ) );
    }

    private static function text( $v, int $max ): string {
        return mb_substr( trim( sanitize_text_field( (string) $v ) ), 0, $max );
    }

    /** The saved structure, cleaned (never trusted as stored). */
    private static function data( int $id ): array {
        $d = get_post_meta( $id, self::META, true );
        return self::clean( is_array( $d ) ? $d : [] );
    }

    /** Cleans what the dashboard sent (or what was stored). Never fails: bad parts are dropped. */
    private static function clean( array $in ): array {
        $seen    = [];
        $count   = 0;
        $modules = [];
        foreach ( array_slice( (array) ( $in['modules'] ?? [] ), 0, self::MAX_MODULES ) as $m ) {
            if ( ! is_array( $m ) ) continue;
            $mid = self::id_ok( $m['id'] ?? '' );
            if ( $mid === '' || isset( $seen[ $mid ] ) ) $mid = self::new_id( 'm' );
            $seen[ $mid ] = true;
            $lessons = [];
            foreach ( (array) ( $m['lessons'] ?? [] ) as $l ) {
                if ( ! is_array( $l ) || $count >= self::MAX_LESSONS ) continue;
                $lid = self::id_ok( $l['id'] ?? '' );
                if ( $lid === '' || isset( $seen[ $lid ] ) ) $lid = self::new_id( 'l' );
                $seen[ $lid ] = true;
                $count++;
                $v      = is_array( $l['video'] ?? null ) ? $l['video'] : [];
                $source = in_array( $v['source'] ?? '', self::SOURCES, true ) ? $v['source'] : 'youtube';
                $value  = $source === 'media' ? absint( $v['value'] ?? 0 ) : esc_url_raw( trim( (string) ( $v['value'] ?? '' ) ), [ 'https' ] );
                $files  = array_values( array_unique( array_filter( array_map( 'absint', (array) ( $l['files'] ?? [] ) ) ) ) );
                $lessons[] = [
                    'id'        => $lid,
                    'title'     => self::text( $l['title'] ?? '', 150 ),
                    'kind'      => ( $l['kind'] ?? '' ) === 'text' ? 'text' : 'video',
                    'video'     => [ 'source' => $source, 'value' => $value ],
                    'body'      => mb_substr( wp_kses_post( (string) ( $l['body'] ?? '' ) ), 0, self::MAX_BODY ),
                    'files'     => array_slice( $files, 0, self::MAX_FILES ),
                    'free'      => ! empty( $l['free'] ),
                    'drip_days' => min( 3650, absint( $l['drip_days'] ?? 0 ) ),
                    'minutes'   => min( 1000, absint( $l['minutes'] ?? 0 ) ),
                ];
            }
            $modules[] = [
                'id'        => $mid,
                'title'     => self::text( $m['title'] ?? '', 150 ),
                'drip_days' => min( 3650, absint( $m['drip_days'] ?? 0 ) ),
                'lessons'   => $lessons,
            ];
        }
        $image = absint( $in['image'] ?? 0 );
        return [
            'summary' => mb_substr( sanitize_textarea_field( (string) ( $in['summary'] ?? '' ) ), 0, 1000 ),
            'image'   => $image && wp_attachment_is_image( $image ) ? $image : 0,
            'order'   => ( $in['order'] ?? '' ) === 'in_order' ? 'in_order' : 'free',
            'modules' => $modules,
        ];
    }

    private static function lessons_of( array $data ): array {
        $out = [];
        foreach ( $data['modules'] as $m ) {
            foreach ( $m['lessons'] as $l ) {
                $out[] = $l + [ 'module' => $m['id'], 'module_drip' => (int) $m['drip_days'] ];
            }
        }
        return $out;
    }

    private static function course( $id_or_slug ): ?WP_Post {
        if ( is_numeric( $id_or_slug ) ) {
            $p = get_post( (int) $id_or_slug );
        } else {
            $found = get_posts( [ 'post_type' => self::TYPE, 'name' => sanitize_title( (string) $id_or_slug ), 'post_status' => [ 'publish', 'draft' ], 'numberposts' => 1 ] );
            $p = $found[0] ?? null;
        }
        return $p instanceof WP_Post && $p->post_type === self::TYPE && in_array( $p->post_status, [ 'publish', 'draft' ], true ) ? $p : null;
    }

    private static function image_url( int $id, string $size = 'large' ): string {
        return $id ? (string) wp_get_attachment_image_url( $id, $size ) : '';
    }

    /** Products that open this course (published or not: the dashboard shows both). */
    private static function products_for( int $course_id, bool $published_only ): array {
        $ids = get_posts( [
            'post_type'   => 'product',
            'post_status' => $published_only ? [ 'publish' ] : [ 'publish', 'draft', 'private', 'pending' ],
            'numberposts' => 20,
            'fields'      => 'ids',
            'meta_query'  => [ [ 'key' => self::PRODUCT, 'value' => (string) $course_id ] ],
        ] );
        $out = [];
        foreach ( $ids as $pid ) {
            $p = wc_get_product( $pid );
            if ( ! $p ) continue;
            $out[] = [
                'id'     => (int) $pid,
                'name'   => $p->get_name(),
                'slug'   => $p->get_slug(),
                'status' => $p->get_status(),
                'price'  => html_entity_decode( wp_strip_all_tags( wc_price( (float) $p->get_price() ) ), ENT_QUOTES ),
                'days'   => (int) get_post_meta( $pid, self::DAYS, true ),
            ];
        }
        return $out;
    }

    /* ---------------- access ---------------- */

    private static function now(): string {
        return gmdate( 'Y-m-d H:i:s' );
    }

    /** The person's active access to a course: { started, expires } (earliest start, latest end), or null. */
    public static function access( int $user_id, int $course_id ): ?array {
        if ( ! $user_id ) return null;
        global $wpdb;
        $t   = self::access_table();
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT MIN(started) AS started, MAX(IFNULL(expires, '9999-12-31 00:00:00')) AS expires FROM $t WHERE user_id = %d AND course_id = %d AND status = 'active' AND (expires IS NULL OR expires > %s)",
            $user_id, $course_id, self::now()
        ), ARRAY_A );
        if ( ! $row || ! $row['started'] ) return null;
        return [ 'started' => $row['started'], 'expires' => strpos( (string) $row['expires'], '9999' ) === 0 ? null : $row['expires'] ];
    }

    /** Gives access (idempotent per order + product). Returns the row id. */
    private static function grant( int $user_id, int $course_id, string $source, int $order_id = 0, int $product_id = 0, int $days = 0 ): int {
        global $wpdb;
        $t = self::access_table();
        if ( $order_id ) {
            $have = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $t WHERE user_id = %d AND course_id = %d AND order_id = %d AND product_id = %d", $user_id, $course_id, $order_id, $product_id ) );
            if ( $have ) {
                $wpdb->update( $t, [ 'status' => 'active' ], [ 'id' => $have ] );
                return $have;
            }
        }
        $wpdb->insert( $t, [
            'user_id'    => $user_id,
            'course_id'  => $course_id,
            'source'     => $source === 'owner' ? 'owner' : 'order',
            'order_id'   => $order_id,
            'product_id' => $product_id,
            'started'    => self::now(),
            'expires'    => $days > 0 ? gmdate( 'Y-m-d H:i:s', time() + $days * DAY_IN_SECONDS ) : null,
            'status'     => 'active',
        ] );
        return (int) $wpdb->insert_id;
    }

    /** The courses a product opens: [ course ids ] and days (0 = for good). A variation uses its parent's. */
    private static function product_access( WC_Product $p ): array {
        $pid = $p->is_type( 'variation' ) ? $p->get_parent_id() : $p->get_id();
        return [
            'courses' => array_values( array_filter( array_map( 'absint', (array) get_post_meta( $pid, self::PRODUCT ) ) ) ),
            'days'    => (int) get_post_meta( $pid, self::DAYS, true ),
            'product' => $pid,
        ];
    }

    public static function order_paid( $order_id ) {
        if ( ! self::on() ) return;
        $order = wc_get_order( $order_id );
        if ( ! $order ) return;
        $give = [];
        foreach ( $order->get_items() as $item ) {
            $p = $item instanceof WC_Order_Item_Product ? $item->get_product() : null;
            if ( ! $p ) continue;
            $a = self::product_access( $p );
            foreach ( $a['courses'] as $cid ) {
                if ( self::course( $cid ) ) $give[] = [ $cid, $a['product'], $a['days'] ];
            }
        }
        if ( ! $give ) return;
        [ $user_id, $is_new ] = self::buyer( $order );
        if ( ! $user_id ) return;
        $first = [];
        foreach ( $give as [ $cid, $pid, $days ] ) {
            $had = self::access( $user_id, $cid ) !== null;
            self::grant( $user_id, $cid, 'order', $order->get_id(), $pid, $days );
            if ( ! $had ) $first[] = $cid;
        }
        if ( $first && ! $order->get_meta( '_qwoo_course_mail' ) ) {
            $order->update_meta_data( '_qwoo_course_mail', 1 );
            $order->save();
            self::welcome( $user_id, $first, $is_new );
        }
    }

    public static function order_undone( $order_id ) {
        global $wpdb;
        $wpdb->update( self::access_table(), [ 'status' => 'off' ], [ 'order_id' => absint( $order_id ), 'source' => 'order' ] );
    }

    /** The order's customer: its account, an account with its email, or a new account. [ user id, new? ] */
    private static function buyer( WC_Order $order ): array {
        $uid = (int) $order->get_customer_id();
        if ( $uid ) return [ $uid, false ];
        $email = sanitize_email( (string) $order->get_billing_email() );
        if ( $email === '' ) return [ 0, false ];
        $user = get_user_by( 'email', $email );
        $new  = false;
        if ( ! $user ) {
            $id = wc_create_new_customer( $email, '', wp_generate_password( 24 ), [ 'first_name' => $order->get_billing_first_name(), 'last_name' => $order->get_billing_last_name() ] );
            if ( is_wp_error( $id ) ) return [ 0, false ];
            $user = get_user_by( 'id', $id );
            $new  = true;
        }
        $order->set_customer_id( $user->ID );
        $order->save();
        return [ (int) $user->ID, $new ];
    }

    /** A course purchase needs an account (Store API and classic checkout). */
    public static function account_needed( $required ) {
        if ( $required || ! self::on() || ! function_exists( 'WC' ) || ! WC()->cart ) return $required;
        foreach ( WC()->cart->get_cart() as $line ) {
            $p = $line['data'] ?? null;
            if ( $p instanceof WC_Product && self::product_access( $p )['courses'] ) return true;
        }
        return $required;
    }

    private static function storefront(): string {
        $d = class_exists( 'Qwoo_Technical_Settings' ) ? (string) Qwoo_Technical_Settings::get_primary_frontend_domain() : '';
        return $d !== '' ? untrailingslashit( $d ) : untrailingslashit( home_url() );
    }

    /** "Your course is ready", with a set-password link for an account made now. */
    private static function welcome( int $user_id, array $course_ids, bool $is_new ) {
        $user = get_user_by( 'id', $user_id );
        if ( ! $user ) return;
        $site   = self::storefront();
        $titles = [];
        $lines  = [];
        foreach ( $course_ids as $cid ) {
            $c = self::course( $cid );
            if ( ! $c ) continue;
            $titles[] = $c->post_title;
            $lines[]  = '• ' . $c->post_title . ': ' . $site . '/learn/' . rawurlencode( $c->post_name );
        }
        if ( ! $lines ) return;
        $store = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
        $subject = count( $titles ) === 1
            ? self::l( 'Your course is ready: ', 'הקורס שלך מוכן: ' ) . $titles[0]
            : self::l( 'Your courses are ready', 'הקורסים שלך מוכנים' );
        $text = self::l( 'Hi', 'היי' ) . ( $user->first_name ? ' ' . $user->first_name : '' ) . ",\n\n"
            . self::l( 'You can start learning now:', 'אפשר להתחיל ללמוד עכשיו:' ) . "\n" . implode( "\n", $lines ) . "\n\n"
            . self::l( 'All your courses: ', 'כל הקורסים שלך: ' ) . $site . "/my-account/courses\n";
        if ( $is_new ) {
            $key = get_password_reset_key( $user );
            if ( ! is_wp_error( $key ) ) {
                $text .= "\n" . self::l( 'We made an account for you with this email. Choose your password here:', 'פתחנו לך חשבון עם המייל הזה. בוחרים סיסמה כאן:' ) . "\n"
                    . $site . '/reset-password?key=' . rawurlencode( $key ) . '&login=' . rawurlencode( $user->user_login ) . "\n";
            }
        }
        $text .= "\n" . $store;
        wp_mail( $user->user_email, $subject, $text );
    }

    /* ---------------- what a learner sees ---------------- */

    private static function days_since( string $gmt ): int {
        return (int) floor( max( 0, time() - strtotime( $gmt . ' UTC' ) ) / DAY_IN_SECONDS );
    }

    private static function progress_rows( int $user_id, int $course_id ): array {
        if ( ! $user_id ) return [];
        global $wpdb;
        $t    = self::progress_table();
        $rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT lesson_id, done, pos, updated FROM $t WHERE user_id = %d AND course_id = %d", $user_id, $course_id ), ARRAY_A );
        $out  = [];
        foreach ( $rows as $r ) $out[ $r['lesson_id'] ] = $r;
        return $out;
    }

    /**
     * Each lesson's state for this person: open (may watch now), done, and when it opens.
     * Free lessons are open to everyone.
     */
    private static function lesson_states( array $data, ?array $access, array $progress ): array {
        $days  = $access ? self::days_since( $access['started'] ) : 0;
        $prev  = true;
        $out   = [];
        foreach ( self::lessons_of( $data ) as $l ) {
            $wait  = max( $l['module_drip'], (int) $l['drip_days'] );
            $done  = ! empty( $progress[ $l['id'] ]['done'] );
            $open  = $l['free'] || ( $access && $days >= $wait && ( $data['order'] !== 'in_order' || $prev ) );
            $opens = $access && ! $l['free'] && $days < $wait ? gmdate( 'Y-m-d', strtotime( $access['started'] . ' UTC' ) + $wait * DAY_IN_SECONDS ) : null;
            $out[ $l['id'] ] = [ 'open' => $open, 'done' => $done, 'opens' => $opens, 'after_previous' => $access && ! $open && ! $opens ];
            $prev = $done;
        }
        return $out;
    }

    /** The outline (public): modules, lessons (titles only), and this person's access and progress. */
    public static function outline( WP_Post $c, int $user_id ): array {
        $data     = self::data( $c->ID );
        $access   = self::access( $user_id, $c->ID );
        $progress = self::progress_rows( $user_id, $c->ID );
        $states   = self::lesson_states( $data, $access, $progress );
        $total    = 0;
        $done     = 0;
        $minutes  = 0;
        $last     = null;
        $last_at  = '';
        $modules  = [];
        foreach ( $data['modules'] as $m ) {
            $lessons = [];
            foreach ( $m['lessons'] as $l ) {
                $s = $states[ $l['id'] ];
                $total++;
                $minutes += (int) $l['minutes'];
                if ( $s['done'] ) $done++;
                $u = (string) ( $progress[ $l['id'] ]['updated'] ?? '' );
                if ( $u !== '' && $u > $last_at ) { $last_at = $u; $last = $l['id']; }
                $lessons[] = [ 'id' => $l['id'], 'title' => $l['title'], 'kind' => $l['kind'], 'minutes' => (int) $l['minutes'], 'free' => (bool) $l['free'] ] + $s;
            }
            $modules[] = [ 'id' => $m['id'], 'title' => $m['title'], 'lessons' => $lessons ];
        }
        // Where to go on: the lesson after the last one touched, else the first open one not done.
        $next = null;
        foreach ( $modules as $m ) {
            foreach ( $m['lessons'] as $l ) {
                if ( $l['open'] && ! $l['done'] ) { $next = $l['id']; break 2; }
            }
        }
        return [
            'id'       => $c->ID,
            'slug'     => $c->post_name,
            'title'    => $c->post_title,
            'summary'  => $data['summary'],
            'image'    => self::image_url( (int) $data['image'] ),
            'order'    => $data['order'],
            'lessons'  => $total,
            'minutes'  => $minutes,
            'modules'  => $modules,
            'access'   => $access ? [ 'has' => true, 'expires' => $access['expires'] ? substr( $access['expires'], 0, 10 ) : null ] : [ 'has' => false, 'expires' => null ],
            'signed_in'=> $user_id > 0,
            'progress' => [ 'done' => $done, 'total' => $total, 'last' => $last, 'next' => $next ?: $last ],
            'products' => array_map( static fn( $p ) => [ 'id' => $p['id'], 'name' => $p['name'], 'slug' => $p['slug'], 'price' => $p['price'] ], self::products_for( $c->ID, true ) ),
        ];
    }

    /** A lesson's player address: YouTube / Vimeo embeds (no cookies), or a video file. */
    private static function video( array $v ): ?array {
        $value = $v['value'] ?? '';
        if ( $v['source'] === 'media' ) {
            $id = absint( $value );
            if ( ! $id || strpos( (string) get_post_mime_type( $id ), 'video/' ) !== 0 ) return null;
            $url = (string) wp_get_attachment_url( $id );
            return $url !== '' ? [ 'type' => 'file', 'src' => $url ] : null;
        }
        $url = (string) $value;
        if ( $url === '' ) return null;
        if ( preg_match( '~(?:youtube\.com/(?:watch\?(?:.*&)?v=|embed/|shorts/|live/)|youtu\.be/)([A-Za-z0-9_-]{6,20})~', $url, $m ) ) {
            return [ 'type' => 'embed', 'src' => 'https://www.youtube-nocookie.com/embed/' . $m[1] . '?rel=0&modestbranding=1' ];
        }
        if ( preg_match( '~vimeo\.com/(?:video/)?(\d{5,12})(?:/([a-f0-9]{6,20}))?~', $url, $m ) ) {
            return [ 'type' => 'embed', 'src' => 'https://player.vimeo.com/video/' . $m[1] . ( ! empty( $m[2] ) ? '?h=' . $m[2] : '' ) ];
        }
        if ( preg_match( '~\.(mp4|webm|m3u8)(\?|$)~i', $url ) ) {
            return [ 'type' => 'file', 'src' => $url ];
        }
        return null;
    }

    /* ---------------- storefront routes ---------------- */

    public static function routes() {
        if ( ! self::on() ) return;
        register_rest_route( self::NS, '/courses', [ 'methods' => 'GET', 'callback' => [ __CLASS__, 'rest_list' ], 'permission_callback' => '__return_true' ] );
        register_rest_route( self::NS, '/courses/outline', [ 'methods' => 'GET', 'callback' => [ __CLASS__, 'rest_outline' ], 'permission_callback' => '__return_true' ] );
        register_rest_route( self::NS, '/courses/lesson', [ 'methods' => 'GET', 'callback' => [ __CLASS__, 'rest_lesson' ], 'permission_callback' => '__return_true' ] );
        register_rest_route( self::NS, '/courses/progress', [ 'methods' => 'POST', 'callback' => [ __CLASS__, 'rest_progress' ], 'permission_callback' => 'qwoo_require_login' ] );
        register_rest_route( self::NS, '/my-courses', [ 'methods' => 'GET', 'callback' => [ __CLASS__, 'rest_mine' ], 'permission_callback' => 'qwoo_require_login' ] );
    }

    private static function no_store_cache( $data ) {
        $res = rest_ensure_response( $data );
        $res->header( 'Cache-Control', 'no-store, private' );
        return $res;
    }

    /** GET courses: the published courses (for lists and pickers). */
    public static function rest_list() {
        $posts = get_posts( [ 'post_type' => self::TYPE, 'post_status' => 'publish', 'numberposts' => 100, 'orderby' => 'menu_order date', 'order' => 'ASC' ] );
        return rest_ensure_response( array_map( static function ( $c ) {
            $d = self::data( $c->ID );
            return [ 'id' => $c->ID, 'slug' => $c->post_name, 'title' => $c->post_title, 'summary' => $d['summary'], 'image' => self::image_url( (int) $d['image'] ), 'lessons' => count( self::lessons_of( $d ) ) ];
        }, $posts ) );
    }

    /** The course for ?slug=, ?id= or ?product= (the first course that product opens). Published only. */
    private static function requested( WP_REST_Request $r ): ?WP_Post {
        if ( $r->get_param( 'product' ) ) {
            $p = wc_get_product( absint( $r->get_param( 'product' ) ) );
            $ids = $p ? self::product_access( $p )['courses'] : [];
            foreach ( $ids as $cid ) {
                $c = self::course( $cid );
                if ( $c && $c->post_status === 'publish' ) return $c;
            }
            return null;
        }
        $c = self::course( $r->get_param( 'id' ) ? absint( $r->get_param( 'id' ) ) : (string) $r->get_param( 'slug' ) );
        return $c && $c->post_status === 'publish' ? $c : null;
    }

    public static function rest_outline( WP_REST_Request $r ) {
        $c = self::requested( $r );
        if ( ! $c ) return new WP_Error( 'not_found', self::l( 'This course isn\'t available.', 'הקורס הזה לא זמין.' ), [ 'status' => 404 ] );
        return self::no_store_cache( self::outline( $c, get_current_user_id() ) );
    }

    /** GET courses/lesson?slug=&lesson=: the lesson's content, only when it's open to this person. */
    public static function rest_lesson( WP_REST_Request $r ) {
        $c = self::requested( $r );
        if ( ! $c ) return new WP_Error( 'not_found', self::l( 'This course isn\'t available.', 'הקורס הזה לא זמין.' ), [ 'status' => 404 ] );
        $lid  = self::id_ok( $r->get_param( 'lesson' ) );
        $uid  = get_current_user_id();
        $data = self::data( $c->ID );
        $all  = self::lessons_of( $data );
        $idx  = null;
        foreach ( $all as $i => $l ) {
            if ( $l['id'] === $lid ) { $idx = $i; break; }
        }
        if ( $idx === null ) return new WP_Error( 'not_found', self::l( 'This lesson isn\'t in the course.', 'השיעור הזה לא נמצא בקורס.' ), [ 'status' => 404 ] );
        $access   = self::access( $uid, $c->ID );
        $progress = self::progress_rows( $uid, $c->ID );
        $state    = self::lesson_states( $data, $access, $progress )[ $lid ];
        $l        = $all[ $idx ];
        $base     = [ 'id' => $l['id'], 'title' => $l['title'], 'kind' => $l['kind'], 'prev' => $all[ $idx - 1 ]['id'] ?? null, 'next' => $all[ $idx + 1 ]['id'] ?? null ] + $state;
        if ( ! $state['open'] ) {
            // Why not: not signed in, no access, or not open yet. No content.
            $why = ! $uid ? 'sign_in' : ( ! $access ? 'no_access' : ( $state['opens'] ? 'later' : 'after_previous' ) );
            return self::no_store_cache( $base + [ 'locked' => $why ] );
        }
        $files = [];
        foreach ( $l['files'] as $fid ) {
            $url = (string) wp_get_attachment_url( $fid );
            if ( $url === '' ) continue;
            $path    = (string) get_attached_file( $fid );
            $files[] = [ 'name' => get_the_title( $fid ) ?: basename( $url ), 'url' => $url, 'size' => $path !== '' && is_file( $path ) ? (int) filesize( $path ) : 0 ];
        }
        return self::no_store_cache( $base + [
            'locked' => '',
            'video'  => $l['kind'] === 'video' ? self::video( $l['video'] ) : null,
            'body'   => $l['body'],
            'files'  => $files,
            'pos'    => (int) ( $progress[ $lid ]['pos'] ?? 0 ),
        ] );
    }

    /** POST courses/progress { course, lesson, done?, pos? }: only for lessons open to this person. */
    public static function rest_progress( WP_REST_Request $r ) {
        $uid = get_current_user_id();
        $c   = self::course( absint( $r->get_param( 'course' ) ) );
        if ( ! $c || $c->post_status !== 'publish' ) return new WP_Error( 'not_found', 'Unknown course.', [ 'status' => 404 ] );
        $lid      = self::id_ok( $r->get_param( 'lesson' ) );
        $data     = self::data( $c->ID );
        $access   = self::access( $uid, $c->ID );
        $progress = self::progress_rows( $uid, $c->ID );
        $states   = self::lesson_states( $data, $access, $progress );
        if ( ! isset( $states[ $lid ] ) || ! $states[ $lid ]['open'] || ! $access ) {
            return new WP_Error( 'forbidden', 'This lesson isn\'t open to you.', [ 'status' => 403 ] );
        }
        global $wpdb;
        $t    = self::progress_table();
        $have = $progress[ $lid ] ?? null;
        $done = $r->has_param( 'done' ) ? ( filter_var( $r->get_param( 'done' ), FILTER_VALIDATE_BOOLEAN ) ? ( $have['done'] ?? null ?: self::now() ) : null ) : ( $have['done'] ?? null );
        $pos  = $r->has_param( 'pos' ) ? min( 86400, absint( $r->get_param( 'pos' ) ) ) : (int) ( $have['pos'] ?? 0 );
        $wpdb->replace( $t, [ 'user_id' => $uid, 'course_id' => $c->ID, 'lesson_id' => $lid, 'done' => $done, 'pos' => $pos, 'updated' => self::now() ] );
        // All lessons done: the course is finished (once).
        if ( $done ) {
            $count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $t WHERE user_id = %d AND course_id = %d AND done IS NOT NULL", $uid, $c->ID ) );
            if ( $count >= count( $states ) ) {
                $at = self::access_table();
                $n  = $wpdb->query( $wpdb->prepare( "UPDATE $at SET completed = %s WHERE user_id = %d AND course_id = %d AND completed IS NULL AND status = 'active'", self::now(), $uid, $c->ID ) );
                if ( $n ) do_action( 'qwoo_course_completed', $uid, $c->ID );
            }
        }
        return self::no_store_cache( self::outline( $c, $uid ) );
    }

    /** GET my-courses: the signed-in person's courses with progress. */
    public static function rest_mine() {
        global $wpdb;
        $uid = get_current_user_id();
        $t   = self::access_table();
        $ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT course_id FROM $t WHERE user_id = %d AND status = 'active' AND (expires IS NULL OR expires > %s)", $uid, self::now() ) ) );
        $out = [];
        foreach ( $ids as $cid ) {
            $c = self::course( $cid );
            if ( ! $c || $c->post_status !== 'publish' ) continue;
            $o     = self::outline( $c, $uid );
            $out[] = [ 'id' => $o['id'], 'slug' => $o['slug'], 'title' => $o['title'], 'image' => $o['image'], 'progress' => $o['progress'], 'expires' => $o['access']['expires'] ];
        }
        return self::no_store_cache( [ 'courses' => $out ] );
    }

    /* ---------------- products (the product editor's card) ---------------- */

    public static function for_editor( WC_Product $p ): array {
        if ( ! self::on() ) return [];
        $a = self::product_access( $p );
        return [ 'course_access' => [ 'courses' => $a['courses'], 'days' => $a['days'] ] ];
    }

    /** A product save: only when course_access was sent. */
    public static function save_product( WC_Product $p, array $f ) {
        if ( ! array_key_exists( 'course_access', $f ) || ! self::on() ) return;
        $in   = is_array( $f['course_access'] ) ? $f['course_access'] : [];
        $ids  = array_values( array_unique( array_filter( array_map( 'absint', (array) ( $in['courses'] ?? [] ) ), static fn( $id ) => self::course( $id ) !== null ) ) );
        $had  = (array) get_post_meta( $p->get_id(), self::PRODUCT );
        delete_post_meta( $p->get_id(), self::PRODUCT );
        foreach ( array_slice( $ids, 0, 20 ) as $id ) add_post_meta( $p->get_id(), self::PRODUCT, (string) $id );
        $days = min( 3650, absint( $in['days'] ?? 0 ) );
        if ( $ids && $days ) update_post_meta( $p->get_id(), self::DAYS, $days ); else delete_post_meta( $p->get_id(), self::DAYS );
        // A course alone needs no shipping: the first time a simple product gets a course, it becomes virtual.
        if ( $ids && ! $had && $p->is_type( 'simple' ) && ! $p->get_virtual() ) {
            $p->set_virtual( true );
            $p->save();
        }
    }

    /* ---------------- the dashboard ---------------- */

    /** Dashboard → Openly Courses: one signed action, "courses", with the operations below. */
    public static function dashboard( array $params ) {
        if ( ! self::on() ) return new WP_Error( 'plan', 'Openly Courses isn\'t on for this store.' );
        self::maybe_install();
        $op = (string) ( $params['op'] ?? '' );
        $p  = is_array( $params['params'] ?? null ) ? $params['params'] : [];
        switch ( $op ) {
            case 'list':     return self::d_list();
            case 'get':      return self::d_get( absint( $p['id'] ?? 0 ) );
            case 'save':     return self::d_save( $p );
            case 'delete':   return self::d_delete( absint( $p['id'] ?? 0 ) );
            case 'students': return self::d_students( $p );
            case 'enroll':   return self::d_enroll( $p );
            case 'access':   return self::d_access_set( absint( $p['id'] ?? 0 ), ! empty( $p['on'] ) );
        }
        return new WP_Error( 'op', 'Unknown operation.' );
    }

    private static function counts( int $course_id ): array {
        global $wpdb;
        $t = self::access_table();
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(DISTINCT user_id) AS students, COUNT(DISTINCT IF(completed IS NOT NULL, user_id, NULL)) AS finished FROM $t WHERE course_id = %d AND status = 'active' AND (expires IS NULL OR expires > %s)", $course_id, self::now() ), ARRAY_A );
        return [ 'students' => (int) ( $row['students'] ?? 0 ), 'finished' => (int) ( $row['finished'] ?? 0 ) ];
    }

    private static function d_list(): array {
        $posts = get_posts( [ 'post_type' => self::TYPE, 'post_status' => [ 'publish', 'draft' ], 'numberposts' => 200, 'orderby' => 'date', 'order' => 'DESC' ] );
        return [ 'courses' => array_map( static function ( $c ) {
            $d = self::data( $c->ID );
            return [
                'id'       => $c->ID,
                'title'    => $c->post_title,
                'slug'     => $c->post_name,
                'status'   => $c->post_status,
                'image'    => self::image_url( (int) $d['image'], 'thumbnail' ),
                'modules'  => count( $d['modules'] ),
                'lessons'  => count( self::lessons_of( $d ) ),
                'products' => array_map( static fn( $p ) => [ 'id' => $p['id'], 'name' => $p['name'] ], self::products_for( $c->ID, false ) ),
            ] + self::counts( $c->ID );
        }, $posts ), 'storefront' => self::storefront() ];
    }

    private static function d_get( int $id ) {
        $c = self::course( $id );
        if ( ! $c ) return new WP_Error( 'not_found', 'This course was deleted.' );
        $d = self::data( $id );
        // Names and addresses of the files and the video file, for the editor.
        $media = [];
        foreach ( self::lessons_of( $d ) as $l ) {
            foreach ( $l['files'] as $fid ) $media[ $fid ] = true;
            if ( $l['video']['source'] === 'media' && $l['video']['value'] ) $media[ (int) $l['video']['value'] ] = true;
        }
        $names = [];
        foreach ( array_keys( $media ) as $mid ) {
            $names[ $mid ] = [ 'name' => get_the_title( $mid ) ?: basename( (string) wp_get_attachment_url( $mid ) ), 'url' => (string) wp_get_attachment_url( $mid ) ];
        }
        return [
            'id'         => $c->ID,
            'title'      => $c->post_title,
            'slug'       => $c->post_name,
            'status'     => $c->post_status,
            'image_url'  => self::image_url( (int) $d['image'], 'medium' ),
            'media'      => (object) $names,
            'products'   => self::products_for( $c->ID, false ),
            'storefront' => self::storefront(),
        ] + $d + self::counts( $c->ID );
    }

    private static function d_save( array $p ) {
        $title = self::text( $p['title'] ?? '', 150 );
        if ( $title === '' ) return new WP_Error( 'title', self::l( 'Give the course a name.', 'צריך לתת לקורס שם.' ) );
        $id     = absint( $p['id'] ?? 0 );
        $status = ( $p['status'] ?? '' ) === 'publish' ? 'publish' : 'draft';
        $slug   = sanitize_title( (string) ( $p['slug'] ?? '' ) );
        $post   = [ 'post_type' => self::TYPE, 'post_title' => $title, 'post_status' => $status ];
        if ( $slug !== '' ) $post['post_name'] = $slug;
        if ( $id ) {
            if ( ! self::course( $id ) ) return new WP_Error( 'not_found', 'This course was deleted.' );
            $post['ID'] = $id;
            $r = wp_update_post( $post, true );
        } else {
            $r = wp_insert_post( $post, true );
        }
        if ( is_wp_error( $r ) ) return $r;
        $id = (int) $r;
        // A published course always has an address (drafts may not).
        if ( get_post_field( 'post_name', $id ) === '' ) {
            wp_update_post( [ 'ID' => $id, 'post_name' => wp_unique_post_slug( sanitize_title( $title ) ?: 'course-' . $id, $id, $status, self::TYPE, 0 ) ] );
        }
        update_post_meta( $id, self::META, self::clean( $p ) );
        return self::d_get( $id );
    }

    private static function d_delete( int $id ) {
        if ( ! self::course( $id ) ) return [ 'deleted' => true ];
        wp_trash_post( $id );
        foreach ( get_posts( [ 'post_type' => 'product', 'post_status' => 'any', 'numberposts' => 50, 'fields' => 'ids', 'meta_query' => [ [ 'key' => self::PRODUCT, 'value' => (string) $id ] ] ] ) as $pid ) {
            delete_post_meta( $pid, self::PRODUCT, (string) $id );
        }
        return [ 'deleted' => true ];
    }

    /** { course?, search?, page? }: who has access, with progress. */
    private static function d_students( array $p ): array {
        global $wpdb;
        $t      = self::access_table();
        $pt     = self::progress_table();
        $course = absint( $p['course'] ?? 0 );
        $page   = max( 1, absint( $p['page'] ?? 1 ) );
        $per    = 50;
        $where  = '1=1';
        $args   = [];
        if ( $course ) { $where .= ' AND a.course_id = %d'; $args[] = $course; }
        $search = trim( (string) ( $p['search'] ?? '' ) );
        if ( $search !== '' ) {
            $like   = '%' . $wpdb->esc_like( $search ) . '%';
            $where .= " AND (u.user_email LIKE %s OR u.display_name LIKE %s)";
            $args[] = $like;
            $args[] = $like;
        }
        $sql   = "SELECT a.*, u.user_email, u.display_name FROM $t a LEFT JOIN {$wpdb->users} u ON u.ID = a.user_id WHERE $where ORDER BY a.id DESC LIMIT %d OFFSET %d";
        $rows  = (array) $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $args, [ $per + 1, ( $page - 1 ) * $per ] ) ), ARRAY_A );
        $more  = count( $rows ) > $per;
        $rows  = array_slice( $rows, 0, $per );
        $cache = [];
        $items = [];
        foreach ( $rows as $r ) {
            $cid = (int) $r['course_id'];
            if ( ! isset( $cache[ $cid ] ) ) {
                $c = get_post( $cid );
                $cache[ $cid ] = [ 'title' => $c ? $c->post_title : '', 'total' => $c ? count( self::lessons_of( self::data( $cid ) ) ) : 0 ];
            }
            $prog = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(done) AS done, MAX(updated) AS last FROM $pt WHERE user_id = %d AND course_id = %d", (int) $r['user_id'], $cid ), ARRAY_A );
            $live = $r['status'] === 'active' && ( ! $r['expires'] || $r['expires'] > self::now() );
            $items[] = [
                'id'       => (int) $r['id'],
                'user_id'  => (int) $r['user_id'],
                'name'     => (string) $r['display_name'],
                'email'    => (string) $r['user_email'],
                'course'   => $cid,
                'course_title' => $cache[ $cid ]['title'],
                'source'   => $r['source'],
                'order_id' => (int) $r['order_id'],
                'started'  => $r['started'] . 'Z',
                'expires'  => $r['expires'] ? $r['expires'] . 'Z' : null,
                'completed'=> $r['completed'] ? $r['completed'] . 'Z' : null,
                'state'    => $r['status'] !== 'active' ? 'off' : ( $live ? 'active' : 'expired' ),
                'done'     => (int) ( $prog['done'] ?? 0 ),
                'total'    => $cache[ $cid ]['total'],
                'last'     => ! empty( $prog['last'] ) ? $prog['last'] . 'Z' : null,
            ];
        }
        return [ 'items' => $items, 'more' => $more, 'page' => $page ];
    }

    /** { email, name?, course, days? }: the owner gives someone access (an account is made when needed). */
    private static function d_enroll( array $p ) {
        $email = sanitize_email( (string) ( $p['email'] ?? '' ) );
        if ( ! is_email( $email ) ) return new WP_Error( 'email', self::l( 'Check the email address.', 'כדאי לבדוק את כתובת המייל.' ) );
        $c = self::course( absint( $p['course'] ?? 0 ) );
        if ( ! $c ) return new WP_Error( 'course', self::l( 'Choose a course.', 'צריך לבחור קורס.' ) );
        $user = get_user_by( 'email', $email );
        $new  = false;
        if ( ! $user ) {
            $name  = self::text( $p['name'] ?? '', 80 );
            $parts = preg_split( '/\s+/', $name, 2 );
            $id    = wc_create_new_customer( $email, '', wp_generate_password( 24 ), [ 'first_name' => $parts[0] ?? '', 'last_name' => $parts[1] ?? '' ] );
            if ( is_wp_error( $id ) ) return $id;
            $user = get_user_by( 'id', $id );
            $new  = true;
        }
        $had = self::access( (int) $user->ID, $c->ID ) !== null;
        self::grant( (int) $user->ID, $c->ID, 'owner', 0, 0, min( 3650, absint( $p['days'] ?? 0 ) ) );
        if ( ! $had && ! empty( $p['email_them'] ) ) self::welcome( (int) $user->ID, [ $c->ID ], $new );
        return [ 'ok' => true, 'new_account' => $new ];
    }

    private static function d_access_set( int $id, bool $on ) {
        global $wpdb;
        $wpdb->update( self::access_table(), [ 'status' => $on ? 'active' : 'off' ], [ 'id' => $id ] );
        return [ 'ok' => true ];
    }
}

Qwoo_Courses::init();
