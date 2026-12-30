<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * The platform's store dashboard: owners manage this store from the
 * platform's app (/app/ on the platform site), never from wp-admin here.
 *
 * The owner's browser only talks to the platform. The platform calls
 * POST /qwoo/v1/platform/dashboard with { action, params } and a token
 * signed with its Ed25519 private key (header X-Qwoo-Platform-Token):
 *
 *   base64url(payload) "." base64url(signature)
 *
 * The signature covers "qwoo-dashboard-v1." + base64url(payload), and the
 * payload is JSON:
 *
 *   v    1
 *   kid  which platform key signed it
 *   aud  "store:<store id>@<this site's host>": a token is only valid here
 *   act  the action; must match the body's action
 *   sub  the platform user (the store owner)
 *   iat / exp  issued / expires (at most 2 minutes apart)
 *   jti  random id: each token works once
 *   bh   base64url(sha256(request body)): the token covers the exact body
 *
 * This store only keeps the platform's public key, so nothing here can
 * sign requests (for this store or any other). Only the actions in
 * ACTIONS can be run.
 *
 * The public key is set once through POST /qwoo/v1/platform/trust-key with
 * the publish key (Qwoo_Platform_Connection). Replacing it afterwards also
 * needs a token signed by the current key.
 */
class Qwoo_Platform_Dashboard_Base {

    use Qwoo_Platform_Media;
    use Qwoo_Platform_Customers;
    use Qwoo_Platform_Blog;
    use Qwoo_Platform_Growth;
    use Qwoo_Platform_Exports;
    use Qwoo_Platform_Watch;
    use Qwoo_Platform_Import;
    use Qwoo_Platform_Package;

    const KEY_OPTION  = 'qwoo_platform_dashboard_key';
    const TOKEN_HEADER = 'X-Qwoo-Platform-Token';
    const CONTEXT      = 'qwoo-dashboard-v1.';
    const MAX_LIFETIME = 120;
    const CLOCK_SKEW   = 30;
    const JTI_PREFIX   = '_qwoo_pd_jti_';

    /** action => method. Anything else is refused. */
    const ACTIONS = [
        // Store files: "Copy your store", starter designs (trait-platform-package.php, trait-platform-import.php).
        'migrate_status'        => 'action_migrate_status',
        'migrate_run'           => 'action_migrate_run',
        'package_status'         => 'action_package_status',
        'package_export_start'   => 'action_package_export_start',
        'package_export_step'    => 'action_package_export_step',
        'package_chunk'          => 'action_package_chunk',
        'package_export_discard' => 'action_package_export_discard',
        'package_upload'         => 'action_package_upload',
        'package_inspect'        => 'action_package_inspect',
        'package_import_start'   => 'action_package_import_start',
        'package_import_cancel'  => 'action_package_import_cancel',
        'package_import_revert'  => 'action_package_import_revert',
        'package_import_discard' => 'action_package_import_discard',
        'overview'        => 'action_overview',
        // The 15-minute job's sign of life and what is late (Qwoo_Job_Pulse), for the platform's hourly check.
        'job_pulse'       => 'action_job_pulse',
        'analytics'       => 'action_analytics',
        'growth'          => 'action_growth',
        'legal_reviewed'  => 'action_legal_reviewed',
        'a11y_read'       => 'action_a11y_read',
        'time_checked'    => 'action_time_checked',
        'customers_export'      => 'action_customers_export',
        'subscribers_export'    => 'action_subscribers_export',
        'bookings_export'       => 'action_bookings_export',
        'export_counts'         => 'action_export_counts',
        'customers_list'        => 'action_customers_list',
        'customer_get'          => 'action_customer_get',
        'customers_add'         => 'action_customers_add',
        'customers_add_undo'    => 'action_customers_add_undo',
        'customers_contacts'    => 'action_customers_contacts',
        'customer_save'         => 'action_customer_save',
        'customer_delete'       => 'action_customer_delete',
        'posts_list'            => 'action_posts_list',
        'post_get'              => 'action_post_get',
        'post_save'             => 'action_post_save',
        'post_delete'           => 'action_post_delete',
        'post_duplicate'        => 'action_post_duplicate',
        'blog_categories'       => 'action_blog_categories',
        'blog_category_save'    => 'action_blog_category_save',
        'blog_category_delete'  => 'action_blog_category_delete',
        'authors_list'          => 'action_authors_list',
        'author_get'            => 'action_author_get',
        'author_save'           => 'action_author_save',
        'author_delete'         => 'action_author_delete',
        'authors_settings'      => 'action_authors_settings',
        'authors_move'          => 'action_authors_move',
        'seo_get'         => 'action_seo_get',
        'seo_save'        => 'action_seo_save',
        'seo_audit'       => 'action_seo_audit',
        'image_upload'    => 'action_image_upload',
        'media_replace'   => 'action_media_replace',
        'usage'           => 'action_usage',
        'plugins_list'    => 'action_plugins_list',
        'settings_get'    => 'action_settings_get',
        'settings_save'   => 'action_settings_save',
        'store_language'  => 'action_store_language',
        'setup_repair'    => 'action_setup_repair',
        'languages_get'   => 'action_languages_get',
        'languages_save'  => 'action_languages_save',
        'plan_set'        => 'action_plan_set',
        'platform_url'    => 'action_platform_url',
        'activity'        => 'action_activity',
        'visibility_get'  => 'action_visibility_get',
        'visibility_save' => 'action_visibility_save',
        'suspension_set'  => 'action_suspension_set',
        'search_set'      => 'action_search_set',
        'gallery_set'     => 'action_gallery_set',
        'code_get'        => 'action_code_get',
        'code_save'       => 'action_code_save',
        'consent_stats'   => 'action_consent_stats',
        'social_get'      => 'action_social_get',
        'social_save'     => 'action_social_save',
        'push_get'        => 'action_push_get',
        'push_save'       => 'action_push_save',
        'push_send'       => 'action_push_send',
        'push_cancel'     => 'action_push_cancel',
        'push_test'       => 'action_push_test',
        'push_owner'      => 'action_push_owner',
        'states'          => 'action_states',
        'design_get'      => 'action_design_get',
        'design_save'     => 'action_design_save',
        'design_publish'  => 'action_design_publish',
        // Home → Your logo (2026-11-29): a logo + app icon, or "keep the name as text" with a look.
        'design_logo'     => 'action_design_logo',
        // The app icon the dashboard drew from a live SVG logo (2026-11-29).
        'design_app_icon_auto' => 'action_design_app_icon_auto',
        'design_email_logo'    => 'action_design_email_logo',
        'design_search'   => 'action_design_search',
        'design_page_template' => 'action_design_page_template',
        'design_media'    => 'action_design_media',
        'media_get'       => 'action_media_get',
        'media_save'      => 'action_media_save',
        'media_delete'    => 'action_media_delete',
        'design_versions' => 'action_design_versions',
        'design_version'  => 'action_design_version',
        'template_save'   => 'action_template_save',
        'template_get'    => 'action_template_get',
        'template_delete' => 'action_template_delete',
        'video_upload'    => 'action_video_upload',
        'file_upload'     => 'action_file_upload',
        'frontend_domain_set'   => 'action_frontend_domain_set',
        // Upgrade from Openly Bookings (the platform's import_bookings / switch steps): bookings with their ids.
        'appt_import'            => 'action_appt_import',
        // The platform's no-AI workers (stock, unanswered messages): reads only (trait-platform-watch.php).
        'worker_watch'           => 'action_worker_watch',
    ];

    /** { services, staff, bookings, slots, legacy, settings }: see Qwoo_Appt_Import. */
    protected static function action_appt_import( array $params ) {
        require_once QWOO_PATH . 'includes/class-appt-import.php';
        return Qwoo_Appt_Import::run( $params );
    }

    const MAX_VIDEO_BYTES = 20971520; // 20 MB
    const MAX_FILE_BYTES  = 20971520; // 20 MB: documents, archives, audio (GIFs: MAX_IMAGE_BYTES)

    /** Shipping methods the dashboard can add and edit. */
    const SHIPPING_METHODS = [ 'flat_rate', 'free_shipping', 'local_pickup', 'qwoo_hfd_pickup', 'qwoo_post_pickup' ];

    /** Order statuses the owner can move an order to, from each status. */
    const ORDER_MOVES = [
        'pending'    => [ 'processing', 'cancelled' ],
        'on-hold'    => [ 'processing', 'completed', 'cancelled' ],
        'processing' => [ 'completed', 'on-hold', 'cancelled' ],
        'completed'  => [ 'processing' ],
        'failed'     => [ 'cancelled' ],
    ];
    const ORDER_FILTERS = [ 'pending', 'processing', 'on-hold', 'completed', 'cancelled', 'refunded', 'failed' ];

    /** Product statuses the dashboard shows and sets. */
    const PRODUCT_STATUSES = [ 'publish', 'draft' ];
    const MAX_GALLERY      = 12;
    const EDITABLE_TYPES   = [ 'simple', 'variable' ];
    const MAX_ATTRIBUTES   = 5;   // options per product (Size, Color…)
    const MAX_OPTIONS      = 40;  // choices per option
    const MAX_VARIATIONS   = 150; // combinations per product
    const MAX_IMAGE_BYTES  = 8388608; // 8 MB
    const MAX_IMAGE_SIDE   = 2400;

    /** Formatting a product description can have: what the storefront shows. */
    const DESCRIPTION_TAGS = [
        'p'      => [],
        'br'     => [],
        'strong' => [],
        'b'      => [],
        'em'     => [],
        'i'      => [],
        'h3'     => [],
        'h4'     => [],
        'ul'     => [],
        'ol'     => [],
        'li'     => [],
        'a'      => [ 'href' => [], 'title' => [] ],
    ];

    /** The product list's orders: [ orderby, order ], or null for the ones from the lookup table (list_order). */
    const PRODUCT_SORTS = [
        'newest'     => [ 'date', 'DESC' ],
        'oldest'     => [ 'date', 'ASC' ],
        'name'       => [ 'title', 'ASC' ],
        'name_desc'  => [ 'title', 'DESC' ],
        'price'      => null,
        'price_desc' => null,
        'stock'      => null,
        'best_selling' => null,
    ];

    public static function init() {
        add_action( 'rest_api_init', [ static::class, 'register_routes' ] );
    }

    public static function register_routes() {
        // The 'qwoo' namespace also requires the proxy secret.
        register_rest_route( 'qwoo/v1', '/platform/dashboard', [
            'methods'             => 'POST',
            'callback'            => [ static::class, 'rest_dashboard' ],
            'permission_callback' => '__return_true', // checked in the callback: the token covers the body
        ] );
        register_rest_route( 'qwoo/v1', '/platform/trust-key', [
            'methods'             => 'POST',
            'callback'            => [ static::class, 'rest_trust_key' ],
            'permission_callback' => [ 'Qwoo_Platform_Connection', 'rest_authorized' ],
        ] );
    }

    /* ---------------- routes ---------------- */

    public static function rest_dashboard( WP_REST_Request $request ) {
        $body   = (string) $request->get_body();
        $data   = json_decode( $body, true );
        $action = is_array( $data ) ? (string) ( $data['action'] ?? '' ) : '';

        $claims = self::verify( (string) $request->get_header( 'x_qwoo_platform_token' ), $body, $action );
        if ( is_wp_error( $claims ) ) {
            return $claims;
        }
        if ( ! isset( static::ACTIONS[ $action ] ) ) {
            return self::error( 'qwoo_dashboard_action', 'Unknown action.', 400 );
        }
        if ( QWOO_HAS_SHOP && ! class_exists( 'WooCommerce' ) ) {
            return self::error( 'qwoo_dashboard_no_wc', 'WooCommerce is not active on this store.', 503 );
        }

        $params = is_array( $data['params'] ?? null ) ? $data['params'] : [];
        // If PHP crashes during the action, WordPress's "critical error" reply says why (for support).
        add_filter( 'wp_php_error_message', [ __CLASS__, 'crash_message' ], 10, 2 );
        add_filter( 'wp_php_error_args', [ __CLASS__, 'crash_args' ] );
        $result = call_user_func( [ static::class, static::ACTIONS[ $action ] ], $params, $claims );
        remove_filter( 'wp_php_error_message', [ __CLASS__, 'crash_message' ], 10 );
        remove_filter( 'wp_php_error_args', [ __CLASS__, 'crash_args' ] );
        if ( is_wp_error( $result ) ) {
            return $result;
        }
        $response = rest_ensure_response( $result );
        $response->header( 'Cache-Control', 'no-store' );
        return $response;
    }

    /**
     * A PHP crash during a signed dashboard call: a short reason instead of
     * WordPress's page text. Only the kind (memory, time, error), the file
     * name, line and the error text with folder paths taken out; it goes to
     * the platform only (shown to the owner's own browser as store_error).
     */
    public static function crash_message( $message, $error ) {
        if ( ! is_array( $error ) ) {
            return $message;
        }
        $text = (string) ( $error['message'] ?? '' );
        $kind = 'error';
        if ( stripos( $text, 'Allowed memory size' ) !== false || stripos( $text, 'Out of memory' ) !== false ) {
            $kind = 'memory';
        } elseif ( stripos( $text, 'Maximum execution time' ) !== false ) {
            $kind = 'time';
        }
        // No folder paths (they show the hosting account), only file names.
        $text = preg_replace( '#(?:[A-Za-z]:)?[\\/](?:[^\s:()\\/]+[\\/])+#', '', $text );
        $text = preg_replace( '/\s+/', ' ', strtok( $text, "\n" ) ?: '' );
        $where = basename( (string) ( $error['file'] ?? '' ) ) . ':' . (int) ( $error['line'] ?? 0 );
        return $kind . ' @ ' . $where . ' | ' . mb_substr( trim( (string) $text ), 0, 200 ) . ' | ' . round( memory_get_peak_usage( true ) / 1048576 ) . 'M of ' . ini_get( 'memory_limit' );
    }

    public static function crash_args( $args ) {
        $args['code'] = 'qwoo_dashboard_crash';
        return $args;
    }

    /** { kid, public_key } (base64). */
    public static function rest_trust_key( WP_REST_Request $request ) {
        $params = (array) $request->get_json_params();
        $kid    = (string) ( $params['kid'] ?? '' );
        $public = base64_decode( (string) ( $params['public_key'] ?? '' ), true );
        if ( ! preg_match( '/^[a-f0-9]{16}$/', $kid ) || $public === false || strlen( $public ) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES ) {
            return self::error( 'qwoo_dashboard_key', 'Invalid key.', 400 );
        }
        if ( $kid !== substr( hash( 'sha256', $public ), 0, 16 ) ) {
            return self::error( 'qwoo_dashboard_key', 'The key id does not match the key.', 400 );
        }

        $current = self::trusted_key();
        if ( $current && $current['kid'] !== $kid ) {
            // A new key must be vouched for by the one we have.
            $claims = self::verify( (string) $request->get_header( 'x_qwoo_platform_token' ), (string) $request->get_body(), 'trust_key' );
            if ( is_wp_error( $claims ) ) {
                return self::error( 'qwoo_dashboard_key_change', 'Replacing the platform key needs a token signed by the current key.', 403 );
            }
        }
        if ( ! $current || $current['kid'] !== $kid ) {
            update_option( self::KEY_OPTION, [ 'kid' => $kid, 'public' => base64_encode( $public ), 'since' => time() ], false );
        }
        return rest_ensure_response( [ 'kid' => $kid ] );
    }

    /* ---------------- token checks ---------------- */

    protected static function trusted_key() {
        $k = get_option( self::KEY_OPTION );
        if ( ! is_array( $k ) || empty( $k['kid'] ) || empty( $k['public'] ) ) {
            return null;
        }
        $public = base64_decode( (string) $k['public'], true );
        if ( $public === false || strlen( $public ) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES ) {
            return null;
        }
        return [ 'kid' => (string) $k['kid'], 'public' => $public ];
    }

    /** @return array|WP_Error The token's claims. */
    protected static function verify( $token, $body, $action ) {
        $connection = Qwoo_Platform_Connection::get();
        $key        = self::trusted_key();
        if ( ! $connection || ! $key ) {
            return self::error( 'qwoo_dashboard_no_key', 'This store has no platform key yet.', 412 );
        }

        $parts = explode( '.', $token );
        if ( count( $parts ) !== 2 || strlen( $token ) > 2048 ) {
            return self::denied();
        }
        $payload   = self::b64url_decode( $parts[0] );
        $signature = self::b64url_decode( $parts[1] );
        if ( $payload === null || $signature === null || strlen( $signature ) !== SODIUM_CRYPTO_SIGN_BYTES ) {
            return self::denied();
        }
        if ( ! sodium_crypto_sign_verify_detached( $signature, self::CONTEXT . $parts[0], $key['public'] ) ) {
            return self::denied();
        }

        $c   = json_decode( $payload, true );
        $now = time();
        $aud = 'store:' . (int) $connection['store_id'] . '@' . strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
        if (
            ! is_array( $c )
            || ( $c['v'] ?? null ) !== 1
            || ! hash_equals( $key['kid'], (string) ( $c['kid'] ?? '' ) )
            || ! hash_equals( $aud, (string) ( $c['aud'] ?? '' ) )
            || ! hash_equals( (string) $action, (string) ( $c['act'] ?? '' ) )
            || ! is_int( $c['iat'] ?? null ) || ! is_int( $c['exp'] ?? null )
            || $c['iat'] > $now + self::CLOCK_SKEW
            || $c['exp'] < $now - self::CLOCK_SKEW
            || $c['exp'] - $c['iat'] > self::MAX_LIFETIME
            || ! hash_equals( self::b64url( hash( 'sha256', $body, true ) ), (string) ( $c['bh'] ?? '' ) )
            || ! preg_match( '/^[a-f0-9]{32}$/', (string) ( $c['jti'] ?? '' ) )
        ) {
            return self::denied();
        }
        if ( ! self::use_jti( $c['jti'], $c['exp'] + self::CLOCK_SKEW ) ) {
            return self::denied();
        }
        return $c;
    }

    /**
     * Records a token id; false when it was used before. The options
     * table's unique option_name makes this atomic.
     */
    protected static function use_jti( $jti, $until ) {
        global $wpdb;
        $inserted = $wpdb->query( $wpdb->prepare(
            "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
            self::JTI_PREFIX . $jti,
            (string) $until
        ) );
        if ( wp_rand( 1, 50 ) === 1 ) {
            $wpdb->query( $wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) < %d",
                $wpdb->esc_like( self::JTI_PREFIX ) . '%',
                time()
            ) );
        }
        return $inserted === 1;
    }

    protected static function denied() {
        return self::error( 'qwoo_dashboard_denied', 'Not allowed.', 401 );
    }

    protected static function error( $code, $message, $status ) {
        return new WP_Error( $code, $message, [ 'status' => $status ] );
    }

    protected static function b64url( $raw ) {
        return rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' );
    }

    protected static function b64url_decode( $text ) {
        if ( ! preg_match( '/^[A-Za-z0-9_-]+$/', $text ) ) {
            return null;
        }
        $raw = base64_decode( strtr( $text, '-_', '+/' ), true );
        return $raw === false ? null : $raw;
    }

    /* ---------------- actions ---------------- */

    /** Sales, orders and products at a glance. */
    protected static function action_overview( array $params, array $claims ) {
        $tz      = wp_timezone();
        $start   = new DateTimeImmutable( 'today', $tz );
        $today   = $start->getTimestamp();
        $since   = $start->modify( '-29 days' )->getTimestamp();
        $counted = array_unique( array_merge( qwoo_paid_statuses(), [ 'on-hold' ] ) );

        // Calendar days in the store's time zone (not 86400-second steps, which drift over DST).
        $daily = [];
        for ( $i = 29; $i >= 0; $i-- ) {
            $daily[ $start->modify( "-{$i} days" )->format( 'Y-m-d' ) ] = 0.0;
        }
        $sales = [ 'total' => 0.0, 'orders' => 0, 'today' => 0.0, 'today_orders' => 0, 'prev_total' => 0.0, 'prev_orders' => 0 ];
        $prev  = $start->modify( '-59 days' )->getTimestamp(); // the 30 days before, for the Home trends

        $orders = qwoo_orders( [
            'type'         => 'shop_order',
            'status'       => $counted,
            'date_created' => '>=' . $prev,
            'limit'        => 4000,
        ] );
        foreach ( $orders as $order ) {
            $created = $order->get_date_created();
            if ( ! $created ) continue;
            $total = (float) $order->get_total() - (float) $order->get_total_refunded();
            if ( $created->getTimestamp() < $since ) {
                $sales['prev_total'] += $total;
                $sales['prev_orders']++;
                continue;
            }
            $day   = wp_date( 'Y-m-d', $created->getTimestamp(), $tz );
            if ( isset( $daily[ $day ] ) ) {
                $daily[ $day ] += $total;
            }
            $sales['total'] += $total;
            $sales['orders']++;
            if ( $created->getTimestamp() >= $today ) {
                $sales['today'] += $total;
                $sales['today_orders']++;
            }
        }

        $recent = [];
        foreach ( qwoo_orders( [ 'type' => 'shop_order', 'limit' => 6, 'orderby' => 'date', 'order' => 'DESC' ] ) as $order ) {
            $created  = $order->get_date_created();
            $recent[] = [
                'id'       => $order->get_id(),
                'number'   => (string) $order->get_order_number(),
                'date'     => $created ? $created->getTimestamp() : null,
                'status'   => $order->get_status(),
                'label'    => qwoo_order_status_name( $order->get_status() ),
                'total'    => (float) $order->get_total(),
                'currency' => $order->get_currency(),
                'customer' => trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
                'items'    => $order->get_item_count(),
            ];
        }

        $count = static function ( array $args ) {
            $r = qwoo_products( $args + [ 'limit' => 1, 'paginate' => true, 'return' => 'ids' ] );
            return (int) $r->total;
        };

        return [
            'store'    => [
                'title'    => get_bloginfo( 'name' ),
                'currency' => qwoo_currency(),
            ],
            'sales'    => array_map( static fn( $v ) => is_float( $v ) ? round( $v, 2 ) : $v, $sales ),
            'daily'    => array_map( static fn( $v ) => round( $v, 2 ), $daily ),
            'to_fulfil' => qwoo_orders_count( 'processing' ),
            // Paid orders ever (the Home's milestones: first order, 10th…).
            'orders_all' => array_sum( array_map( static fn( $s ) => qwoo_orders_count( $s ), [ 'processing', 'completed', 'on-hold' ] ) ),
            'low_stock'  => QWOO_HAS_SHOP ? static::low_stock() : [ 'count' => 0, 'items' => [] ],
            'products' => [
                'published'    => $count( [ 'status' => 'publish' ] ),
                'out_of_stock' => $count( [ 'status' => 'publish', 'stock_status' => 'outofstock' ] ),
            ],
            'recent'   => $recent,
            'launch'   => self::launch_steps(),
            'reviews'  => QWOO_HAS_SHOP ? static::action_reviews_pending() : [ 'pending' => 0, 'enabled' => false ],
            // Legal pages written and published at setup: the owner is asked to read them.
            'legal_review' => Shop_Settings_Builder::legal_review(),
            // Settings → Accessibility: no coordinator yet, pictures with no description.
            'a11y'         => class_exists( 'Qwoo_Accessibility' ) ? Qwoo_Accessibility::overview() : null,
            // "Add to home screen" is on but the store has no app icon (nor a logo to make one from):
            // the storefront asks no one, and Home tells the owner (2026-11-20).
            'app_icon_missing' => self::app_icon_missing(),
            // Home → "Your store shows a cookie banner" (new stores, 2026-11-30) until the owner opens or saves
            // Settings → Cookie banner. banner = whether it shows (the owner may have turned it off).
            'cookie_review'    => self::cookie_review(),
            // Home → "Your logo" (2026-11-29): stores made from now on, while they have no logo and the owner
            // hasn't chosen to keep the name as text. letter = the app icon's letter, for the card's picture.
            'logo_card'        => self::logo_card(),
            // A live SVG logo with no app icon made from it yet: the dashboard draws one (2026-11-29).
            'icon_from_logo'   => Shop_Settings_Builder::icon_from_logo_wanted() ?: null,
            // A live SVG logo with no PNG copies for emails yet (as is, white, black): the dashboard draws them.
            'email_logo_from'  => class_exists( 'Qwoo_Store_Emails' ) ? ( Qwoo_Store_Emails::email_logo_wanted() ?: null ) : null,
            // The store's clock: the Overview asks the owner to check it once.
            'time_check'   => get_option( 'qwoo_time_checked' ) ? null : [
                'zone'  => wp_timezone_string(),
                'unset' => (string) get_option( 'timezone_string' ) === '' && (float) get_option( 'gmt_offset' ) === 0.0,
                'now'   => wp_date( 'Y-m-d H:i' ),
                'week'  => (int) get_option( 'start_of_week', 1 ),
            ],
        ];
    }

    /**
     * Sales and order analysis for the store dashboard. This uses WooCommerce's
     * order objects so HPOS and the legacy order store are both supported.
     * Results are bounded to 5,000 orders to keep dashboard requests predictable.
     */
    protected static function action_analytics( array $params ) {
        return Qwoo_Analytics::report( $params );
    }

    /** The owner checked the store's time zone: the Overview stops asking. */
    protected static function action_time_checked( array $params ) {
        update_option( 'qwoo_time_checked', time(), false );
        return [ 'ok' => true ];
    }

    /** The owner read the statement's new wording: the Overview stops asking. */
    private static function action_a11y_read( array $params ) {
        if ( class_exists( 'Qwoo_Accessibility' ) ) Qwoo_Accessibility::wording_read();
        return [ 'ok' => true ];
    }

    /** The owner read the generated legal pages: the Overview stops asking. */
    protected static function action_legal_reviewed( array $params ) {
        delete_option( Shop_Settings_Builder::$legal_review_option );
        return [ 'ok' => true ];
    }

    /**
     * What a store needs before it's ready to sell (the Overview checklist):
     * a logo, a way to pay, a way to ship, its address, and its legal pages
     * (the roles of the published ones: privacy, terms, returns).
     * A website doesn't sell: payments and shipping are null there.
     */
    protected static function launch_steps() {
        $options = (array) get_option( 'shop_builder_options', [] );

        $payments = qwoo_shop_on() ? false : null;
        foreach ( qwoo_shop_on() && WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : [] as $gateway ) {
            if ( $gateway->enabled === 'yes' ) {
                $payments = true;
                break;
            }
        }

        $shipping = qwoo_shop_on() ? false : null;
        foreach ( qwoo_shop_on() ? array_merge( array_column( WC_Shipping_Zones::get_zones(), 'id' ), [ 0 ] ) : [] as $zone_id ) {
            if ( ( new WC_Shipping_Zone( (int) $zone_id ) )->get_shipping_methods( true ) ) {
                $shipping = true;
                break;
            }
        }

        $legal = array_filter( array_map( static fn( $page ) => (string) ( $page['role'] ?? '' ), Shop_Settings_Builder::published_pages( '' ) ) );

        return [
            'logo'     => (int) ( $options['branding']['logo_id'] ?? 0 ) > 0,
            'payments' => $payments,
            'shipping' => $shipping,
            'address'  => trim( (string) get_option( 'woocommerce_store_address' ) ) !== '' && trim( (string) get_option( 'woocommerce_store_city' ) ) !== '',
            'legal'    => array_values( array_unique( $legal ) ),
        ];
    }

    /* ---------------- SEO: store-wide ---------------- */

    protected static function seo_answer() {
        $s     = Qwoo_Seo::settings();
        $image = absint( $s['image_id'] );
        return [
            'home_title'          => (string) $s['home_title'],
            'home_description'    => (string) $s['home_description'],
            'title_pattern'       => (string) $s['title_pattern'],
            'image_id'            => $image,
            'image'               => self::image_url( $image, 'medium' ),
            'google_verification' => (string) $s['google_verification'],
            'store_name'          => Qwoo_Seo::store_name(),
            // The same name and description as Settings → General, editable here too.
            'general'             => [
                'name'        => html_entity_decode( (string) get_option( 'blogname' ), ENT_QUOTES ),
                'description' => html_entity_decode( (string) get_option( 'blogdescription' ), ENT_QUOTES ),
            ],
            'url'                 => Qwoo_Seo::url( '/' ),
            'defaults'            => Qwoo_Seo::home_defaults(),
        ];
    }

    protected static function action_seo_get() {
        return self::seo_answer();
    }

    /** The SEO check: what's missing or weak on each page (Qwoo_Seo::audit). */
    protected static function action_seo_audit() {
        return Qwoo_Seo::audit();
    }

    /**
     * Store-wide SEO: home_title, home_description, title_pattern (with
     * {title}, may have {store}), image_id (the default share image) and
     * google_verification (Search Console's code or its whole meta tag).
     */
    protected static function action_seo_save( array $params ) {
        $f    = is_array( $params['fields'] ?? null ) ? $params['fields'] : [];
        $home = Qwoo_Seo::clean_input( [
            'title'       => $f['home_title'] ?? '',
            'description' => $f['home_description'] ?? '',
            'image_id'    => $f['image_id'] ?? 0,
        ] );
        if ( is_wp_error( $home ) ) {
            return $home;
        }
        $pattern = trim( sanitize_text_field( (string) ( $f['title_pattern'] ?? '' ) ) ) ?: '{title} | {store}';
        if ( strpos( $pattern, '{title}' ) === false || mb_strlen( $pattern ) > 100 ) {
            return self::bad( 'The title pattern needs {title} (where the product or category name goes).' );
        }
        // Search Console gives a whole tag: <meta name="google-site-verification" content="…" />.
        $code = (string) ( $f['google_verification'] ?? '' );
        if ( preg_match( '/content=["\']([^"\']+)["\']/', $code, $m ) ) {
            $code = $m[1];
        }
        $code = trim( $code );
        if ( $code !== '' && ! preg_match( '/^[A-Za-z0-9_-]{10,100}$/', $code ) ) {
            return self::bad( 'That doesn\'t look like a Google verification code. Paste the code (or the whole tag) from Search Console.' );
        }
        if ( is_array( $f['general'] ?? null ) ) {
            $saved = self::save_general_settings( array_intersect_key( $f['general'], [ 'name' => 1, 'description' => 1 ] ) );
            if ( is_wp_error( $saved ) ) {
                return $saved;
            }
        }
        update_option( Qwoo_Seo::OPTION, [
            'home_title'          => $home['title'],
            'home_description'    => $home['description'],
            'title_pattern'       => $pattern,
            'image_id'            => $home['image_id'],
            'google_verification' => $code,
        ] );
        return self::seo_answer();
    }

    /**
     * { name, data (base64), ai?, alt? } → a Media Library image { id, url }. ai: a picture
     * made by the AI (attachment meta _qp_ai_picture, the dashboard's "AI picture" label);
     * alt: its alt text (up to 300 characters). The photo
     * is decoded and saved again (preferably with GD), which turns it upright
     * and drops everything else in the file: camera data, GPS location,
     * anything hidden. Large photos are scaled to MAX_IMAGE_SIDE.
     */
    protected static function action_image_upload( array $params ) {
        $bytes = base64_decode( (string) ( $params['data'] ?? '' ), true );
        if ( $bytes === false || $bytes === '' || strlen( $bytes ) > self::MAX_IMAGE_BYTES ) {
            return self::bad( 'Photos can be up to 8 MB.' );
        }
        $info  = @getimagesizefromstring( $bytes );
        $types = [ IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp' ];
        if ( ! $info && self::media_looks_like_svg( $bytes ) ) {
            return self::media_svg_upload( $bytes, (string) ( $params['name'] ?? '' ) );
        }
        if ( ! $info || ! isset( $types[ $info[2] ] ) ) {
            return self::bad( 'Use a JPG, PNG, WebP or SVG image.' );
        }
        if ( $info[0] * $info[1] > 40000000 ) {
            return self::bad( 'This photo is too large. Use one under 40 megapixels.' );
        }

        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';

        $ext  = $types[ $info[2] ];
        $base = substr( sanitize_file_name( pathinfo( (string) ( $params['name'] ?? '' ), PATHINFO_FILENAME ) ), 0, 60 ) ?: 'product';
        $tmp  = wp_tempnam( $base . '.' . $ext );
        file_put_contents( $tmp, $bytes );

        $gd_only = static fn() => [ 'WP_Image_Editor_GD' ];
        add_filter( 'wp_image_editors', $gd_only );
        $editor = wp_get_image_editor( $tmp, [ 'mime_type' => $info['mime'] ] );
        remove_filter( 'wp_image_editors', $gd_only );
        if ( is_wp_error( $editor ) ) {
            $editor = wp_get_image_editor( $tmp ); // no GD (or no WebP in GD): the site's default editor
        }
        if ( is_wp_error( $editor ) ) {
            @unlink( $tmp );
            return self::bad( 'This photo can\'t be read. Try another one.' );
        }
        $editor->maybe_exif_rotate();
        $editor->resize( self::MAX_IMAGE_SIDE, self::MAX_IMAGE_SIDE, false ); // a WP_Error when it's already smaller: fine
        $saved = $editor->save( $tmp . '-clean.' . $ext );
        @unlink( $tmp );
        if ( is_wp_error( $saved ) ) {
            return self::bad( 'This photo couldn\'t be saved. Try another one.' );
        }

        $id = media_handle_sideload( [ 'name' => $base . '.' . $ext, 'tmp_name' => $saved['path'] ], 0 );
        if ( is_wp_error( $id ) ) {
            @unlink( $saved['path'] );
            return self::bad( $id->get_error_message() );
        }
        self::image_marks( (int) $id, $params );
        // url: the product-size thumbnail; large: for blog posts; media: what the Design screen shows and previews.
        return [ 'id' => (int) $id, 'url' => self::image_url( $id, 'woocommerce_thumbnail' ), 'large' => self::image_url( $id, 'large' ), 'media' => Shop_Settings_Builder::platform_media_item( $id ) ];
    }

    /** image_upload's optional ai (bool) and alt (text). */
    protected static function image_marks( int $id, array $params ): void {
        if ( ! empty( $params['ai'] ) && filter_var( $params['ai'], FILTER_VALIDATE_BOOLEAN ) ) {
            update_post_meta( $id, '_qp_ai_picture', 'yes' );
        }
        $alt = trim( sanitize_text_field( (string) ( $params['alt'] ?? '' ) ) );
        if ( $alt !== '' ) {
            update_post_meta( $id, '_wp_attachment_image_alt', mb_substr( $alt, 0, 300 ) );
        }
    }

    /**
     * A new store's AI picture arrives after the design placed a placeholder for it (platform 0.233.0): the
     * picture moves into that media item (same id, so products, categories and Store builder blocks keep pointing
     * at it) under a new file name (a new address: images are cached for long by name). { id, name, data, ai,
     * alt, republish } → { id, url, published }. republish: the design was already published, so publish again,
     * only when nothing was saved in the Store builder since the last publish (never the owner's unpublished edits).
     */
    protected static function action_media_replace( array $params ) {
        $id = (int) ( $params['id'] ?? 0 );
        if ( ! $id || get_post_type( $id ) !== 'attachment' ) {
            return self::bad( 'No such picture.' );
        }
        $old_file = (string) get_attached_file( $id );
        $old_meta = wp_get_attachment_metadata( $id );
        $made     = self::action_image_upload( $params );
        if ( is_wp_error( $made ) || empty( $made['id'] ) ) {
            return $made;
        }
        $new  = (int) $made['id'];
        $file = (string) get_attached_file( $new );
        $meta = wp_get_attachment_metadata( $new );
        // The new item's file and sizes move to the old item; the old (placeholder) files go.
        update_attached_file( $id, $file );
        wp_update_post( [ 'ID' => $id, 'post_mime_type' => (string) get_post_mime_type( $new ), 'post_title' => (string) get_post_field( 'post_title', $new ) ] );
        wp_update_attachment_metadata( $id, is_array( $meta ) ? $meta : [] );
        foreach ( [ '_qp_ai_picture', '_wp_attachment_image_alt' ] as $key ) {
            $value = get_post_meta( $new, $key, true );
            if ( $value !== '' ) update_post_meta( $id, $key, $value );
        }
        foreach ( [ '_wp_attached_file', '_wp_attachment_metadata' ] as $key ) {
            delete_post_meta( $new, $key );
        }
        wp_delete_attachment( $new, true ); // its files now belong to $id
        if ( $old_file !== '' && $old_file !== $file && function_exists( 'wp_delete_attachment_files' ) ) {
            wp_delete_attachment_files( $id, is_array( $old_meta ) ? $old_meta : [], [], $old_file );
        }
        if ( class_exists( 'Qwoo_Content_Stamp' ) ) {
            Qwoo_Content_Stamp::touch( 'media' );
        }
        $published = false;
        if ( ! empty( $params['republish'] ) && Shop_Settings_Builder::platform_unchanged_since_publish() ) {
            $result    = Shop_Settings_Builder::platform_publish();
            $published = ! isset( $result['error'] );
        }
        return [ 'id' => $id, 'url' => self::image_url( $id, 'woocommerce_thumbnail' ), 'published' => $published ];
    }

    /* ---------------- orders ---------------- */

    /* ---------------- design (the Shop Builder) ---------------- */

    /** { lang }: an extra language's copy of the content ('' = the main language). */
    protected static function action_design_get( array $params = [] ) {
        // Stores from before the homepage was a page: their Homepage tab becomes the Home page.
        Shop_Settings_Builder::ensure_store_pages();
        Shop_Settings_Builder::upgrade_default_alignment();
        Shop_Settings_Builder::upgrade_margin_sides();
        Shop_Settings_Builder::upgrade_cart_title_h1();
        // The announcement bar becomes an "Above header" section.
        Shop_Settings_Builder::upgrade_announcement();
        // The shop pages' old slots become block-built templates.
        Shop_Settings_Builder::upgrade_shop_templates();
        return Shop_Settings_Builder::platform_design_data( self::design_lang( $params ) );
    }

    /** An extra language the store has ('' otherwise). */
    protected static function design_lang( array $params ) {
        $lang = sanitize_key( (string) ( $params['lang'] ?? '' ) );
        return $lang !== '' && in_array( $lang, Qwoo_Store_Language::extra(), true ) ? $lang : '';
    }

    /** { role: privacy | terms | returns }: a ready-made page, filled with the store's details. */
    protected static function action_design_page_template( array $params ) {
        $page = Shop_Settings_Builder::store_page_template( (string) ( $params['role'] ?? '' ) );
        return $page ?: self::bad( 'Unknown page.' );
    }

    /** { options, pages, custom_pages, menus }: sanitized by the Shop Builder itself, like Save Draft. */
    protected static function action_design_save( array $params ) {
        $options = is_array( $params['options'] ?? null ) ? $params['options'] : [];
        $pages   = is_array( $params['pages'] ?? null ) ? $params['pages'] : [];
        $custom  = is_array( $params['custom_pages'] ?? null ) ? self::to_arrays( $params['custom_pages'] ) : null;
        if ( $custom !== null ) {
            $problem = Shop_Settings_Builder::platform_check_pages( $custom );
            if ( $problem !== '' ) {
                return self::bad( $problem );
            }
        }
        $menus   = is_array( $params['menus'] ?? null ) ? self::to_arrays( $params['menus'] ) : null;
        $layouts = is_array( $params['layouts'] ?? null ) ? self::to_arrays( $params['layouts'] ) : null;
        // { key: language }: pages that always show another language's sections.
        $sync    = is_array( $params['sync'] ?? null ) ? self::to_arrays( $params['sync'] ) : null;
        $lang    = self::design_lang( $params );
        if ( $lang !== '' ) {
            return Shop_Settings_Builder::platform_save_language( $lang, self::to_arrays( $options ), self::to_arrays( $pages ), $custom, $menus, $layouts, $sync );
        }
        // Card designs (Store builder → Card designs): only saved from the main language.
        $loops         = is_array( $params['loops'] ?? null ) ? self::to_arrays( $params['loops'] ) : null;
        $loops_default = is_array( $params['loops_default'] ?? null ) ? self::to_arrays( $params['loops_default'] ) : null;
        // Popups (Store builder → Popups): main language too.
        $popups        = is_array( $params['popups'] ?? null ) ? self::to_arrays( $params['popups'] ) : null;
        return Shop_Settings_Builder::platform_save( self::to_arrays( $options ), self::to_arrays( $pages ), $custom, $menus, $layouts, $sync, $loops, $loops_default, $popups );
    }

    protected static function cookie_review() {
        if ( get_option( 'qwoo_cookie_review' ) !== 'waiting' || ! class_exists( 'Qwoo_Custom_Code' ) ) return null;
        $v = get_option( Qwoo_Custom_Code::OPTION, [] );
        $c = is_array( $v ) && is_array( $v['consent'] ?? null ) ? $v['consent'] : [];
        return [ 'banner' => ! array_key_exists( 'banner', $c ) || ! empty( $c['banner'] ) ];
    }

    protected static function app_icon_missing() {
        $install = class_exists( 'Qwoo_Push' ) ? (array) ( Qwoo_Push::settings()['install'] ?? [] ) : [];
        if ( empty( $install['on'] ) ) return false;
        $branding = (array) ( ( (array) get_option( 'shop_builder_options', [] ) )['branding'] ?? [] );
        // A new store's icon drawn from its first letter counts (made on the first publish).
        if ( ! empty( $branding['letter_icon'] ) && strpos( (string) get_option( 'qwoo_platform_icons_from', '' ), 'letter:' ) === 0 ) return false;
        return ! (int) ( $branding['app_icon_id'] ?? 0 ) && ! (int) ( $branding['logo_id'] ?? 0 );
    }

    /** Home → "Your logo": null, or what the card shows (the store name, its first letter, the main colour). */
    protected static function logo_card() {
        $o        = (array) get_option( 'shop_builder_options', [] );
        $branding = (array) ( $o['branding'] ?? [] );
        if ( empty( $branding['letter_icon'] ) || (int) ( $branding['logo_id'] ?? 0 ) || ( $branding['logo_choice'] ?? '' ) !== '' ) return null;
        $letter = Shop_Settings_Builder::letter_icon_input( $o );
        $name   = trim( (string) ( $o['pwa']['name'] ?? '' ) ) ?: trim( html_entity_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) );
        return [
            'name'   => $name,
            'letter' => $letter['letter'] ?? '',
            'color'  => $letter['bg'] ?? '',
            'icon'   => (int) ( $branding['app_icon_id'] ?? 0 ) > 0,
            'look'   => Shop_Settings_Builder::logo_look( $o ),
        ];
    }

    /**
     * Home → Your logo. choice "image": logo_id (and app_icon_id, made by the dashboard's icon maker) into
     * Branding; "text": keep the name as text, look = the Logo blocks' name look. Saved in the draft (the
     * owner publishes, like every Store builder change).
     */
    protected static function action_design_app_icon_auto( array $params ) {
        $result = Shop_Settings_Builder::platform_app_icon_auto( (int) ( $params['app_icon_id'] ?? 0 ), (int) ( $params['logo_id'] ?? 0 ) );
        return isset( $result['error'] ) ? self::bad( $result['error'] ) : $result;
    }

    /** The PNG copies of the SVG logo for emails (as is, white, black), drawn by the dashboard (2026-11-29). */
    protected static function action_design_email_logo( array $params ) {
        $result = Qwoo_Store_Emails::save_email_logo( (int) ( $params['logo_id'] ?? 0 ), [
            'plain' => (int) ( $params['plain'] ?? 0 ),
            'white' => (int) ( $params['white'] ?? 0 ),
            'black' => (int) ( $params['black'] ?? 0 ),
        ] );
        return is_wp_error( $result ) ? self::bad( $result->get_error_message() ) : $result;
    }

    protected static function action_design_logo( array $params ) {
        $result = Shop_Settings_Builder::platform_logo_choice(
            (string) ( $params['choice'] ?? '' ),
            (int) ( $params['logo_id'] ?? 0 ),
            (int) ( $params['app_icon_id'] ?? 0 ),
            (string) ( $params['look'] ?? '' )
        );
        return isset( $result['error'] ) ? self::bad( $result['error'] ) : $result;
    }

    protected static function action_design_publish() {
        $result = Shop_Settings_Builder::platform_publish();
        if ( isset( $result['error'] ) ) {
            $message = wp_strip_all_tags( (string) $result['error'] );
            // Messages written for wp-admin point at Technical Settings, which owners don't have.
            if ( stripos( $message, 'Technical Settings' ) !== false ) {
                $message = "Publishing couldn't reach your store's content. Try again in a minute; if it keeps failing, contact support.";
            }
            return self::bad( $message );
        }
        return [
            'summary'  => wp_strip_all_tags( (string) ( $result['summary'] ?? '' ) ),
            'warnings' => array_map( 'wp_strip_all_tags', array_map( 'strval', (array) ( $result['warnings'] ?? [] ) ) ),
            'failed'   => array_map( 'strval', (array) ( $result['failed_labels'] ?? [] ) ),
            // On the storefront right away (published on the store), or after a rebuild.
            'live'     => ! empty( $result['live'] ),
            'versions' => Shop_Settings_Builder::platform_revisions(),
        ];
    }

    /** { kind: products | categories | tags, term }. */
    protected static function action_design_search( array $params ) {
        $kind = (string) ( $params['kind'] ?? '' );
        if ( ! in_array( $kind, [ 'products', 'categories', 'tags', 'blog_categories', 'attributes' ], true ) ) {
            return self::bad( 'Unknown search.' );
        }
        return [ 'items' => Shop_Settings_Builder::platform_search( $kind, $params['term'] ?? '' ) ];
    }

    /** { kind: image | video | all | photo | svg, page, search, month: "2026-10", months: bool }: the Media Library. */
    protected static function action_design_media( array $params ) {
        return Shop_Settings_Builder::platform_media(
            (string) ( $params['kind'] ?? 'image' ),
            (int) ( $params['page'] ?? 1 ),
            (string) ( $params['search'] ?? '' ),
            (string) ( $params['month'] ?? '' ),
            ! empty( $params['months'] )
        );
    }

    protected static function action_design_versions() {
        return [ 'items' => Shop_Settings_Builder::platform_revisions() ];
    }

    protected static function action_design_version( array $params ) {
        $id      = (string) ( $params['id'] ?? '' );
        $version = Shop_Settings_Builder::platform_valid_id( $id ) ? Shop_Settings_Builder::platform_revision( $id ) : null;
        return $version ?? self::error( 'qwoo_dashboard_not_found', 'That version doesn\'t exist any more.', 404 );
    }

    /** { name, section }. */
    protected static function action_template_save( array $params ) {
        $result = Shop_Settings_Builder::platform_template_save( $params['name'] ?? '', is_array( $params['section'] ?? null ) ? self::to_arrays( $params['section'] ) : null );
        return is_string( $result ) ? self::bad( $result ) : [ 'items' => $result ];
    }

    protected static function action_template_get( array $params ) {
        $id       = (string) ( $params['id'] ?? '' );
        $template = Shop_Settings_Builder::platform_valid_id( $id ) ? Shop_Settings_Builder::platform_template( $id ) : null;
        return $template ?? self::error( 'qwoo_dashboard_not_found', 'That template doesn\'t exist any more.', 404 );
    }

    protected static function action_template_delete( array $params ) {
        $id = (string) ( $params['id'] ?? '' );
        if ( ! Shop_Settings_Builder::platform_valid_id( $id ) ) {
            return self::bad( 'Unknown template.' );
        }
        return [ 'items' => Shop_Settings_Builder::platform_template_delete( $id ) ];
    }

    /**
     * { name, data (base64) }: an MP4 or WebM for video blocks and
     * backgrounds, or a MOV (iPhone) for the Media Library only: pickers
     * list MP4 / WebM (Qwoo_Media_Support::kind()).
     */
    protected static function action_video_upload( array $params ) {
        $bytes = base64_decode( (string) ( $params['data'] ?? '' ), true );
        if ( $bytes === false || $bytes === '' || strlen( $bytes ) > self::MAX_VIDEO_BYTES ) {
            return self::bad( 'Videos can be up to 20 MB. Compress it and try again.' );
        }
        if ( ! class_exists( 'finfo' ) ) {
            return self::bad( 'Video uploads are not available on this server.' );
        }
        $mime  = ( new finfo( FILEINFO_MIME_TYPE ) )->buffer( $bytes );
        $types = [ 'video/mp4' => 'mp4', 'video/webm' => 'webm', 'video/quicktime' => 'mov' ];
        if ( ! isset( $types[ $mime ] ) ) {
            return self::bad( 'Use an MP4, WebM or MOV video.' );
        }
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';

        $base = substr( sanitize_file_name( pathinfo( (string) ( $params['name'] ?? '' ), PATHINFO_FILENAME ) ), 0, 60 ) ?: 'video';
        $tmp  = wp_tempnam( $base . '.' . $types[ $mime ] );
        file_put_contents( $tmp, $bytes );
        $id = media_handle_sideload( [ 'name' => $base . '.' . $types[ $mime ], 'tmp_name' => $tmp ], 0 );
        if ( is_wp_error( $id ) ) {
            @unlink( $tmp );
            return self::bad( $id->get_error_message() );
        }
        return [ 'id' => (int) $id ] + (array) Shop_Settings_Builder::platform_media_item( $id );
    }

    /**
     * { name, data (base64) }: a document, archive, text, audio file or GIF
     * for the Media Library (Qwoo_Media_Support::FILE_TYPES), checked by its
     * ending and its real content. Saved as it is (GIFs keep their
     * animation). WordPress takes only this one type for this upload.
     */
    protected static function action_file_upload( array $params ) {
        $bytes = base64_decode( (string) ( $params['data'] ?? '' ), true );
        if ( $bytes === false || $bytes === '' || strlen( $bytes ) > self::MAX_FILE_BYTES ) {
            return self::bad( 'Files can be up to 20 MB.' );
        }
        $name  = (string) ( $params['name'] ?? '' );
        $found = Qwoo_Media_Support::check_file( $name, $bytes );
        if ( ! is_array( $found ) ) {
            return self::bad( $found );
        }
        [ $ext, $mime ] = $found;
        if ( $ext === 'gif' ) {
            $info = @getimagesizefromstring( $bytes );
            if ( strlen( $bytes ) > self::MAX_IMAGE_BYTES ) {
                return self::bad( 'GIFs can be up to 8 MB.' );
            }
            if ( ! $info || $info[2] !== IMAGETYPE_GIF ) {
                return self::bad( 'This GIF can\'t be read. Try another one.' );
            }
            if ( $info[0] * $info[1] > 40000000 ) {
                return self::bad( 'This GIF is too large. Use one under 40 megapixels.' );
            }
        }

        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';

        $base = mb_substr( sanitize_file_name( pathinfo( $name, PATHINFO_FILENAME ) ), 0, 100 ) ?: 'file';
        $file = $base . '.' . $ext;
        $tmp  = wp_tempnam( $file );
        file_put_contents( $tmp, $bytes );

        // Only this type, only for this upload; already checked above, so WordPress's own guess is replaced.
        $allow = static fn() => [ $ext => $mime ];
        $check = static fn( $data, $path, $filename ) => strtolower( (string) pathinfo( (string) $filename, PATHINFO_EXTENSION ) ) === $ext
            ? [ 'ext' => $ext, 'type' => $mime, 'proper_filename' => false ]
            : $data;
        add_filter( 'upload_mimes', $allow, 999 );
        add_filter( 'wp_check_filetype_and_ext', $check, 999, 3 );
        $id = media_handle_sideload( [ 'name' => $file, 'tmp_name' => $tmp ], 0 );
        remove_filter( 'upload_mimes', $allow, 999 );
        remove_filter( 'wp_check_filetype_and_ext', $check, 999 );

        if ( is_wp_error( $id ) ) {
            @unlink( $tmp );
            return self::bad( $id->get_error_message() );
        }
        return [ 'id' => (int) $id ] + (array) Shop_Settings_Builder::platform_media_item( $id );
    }

    /** JSON objects arrive as arrays already; this also turns stdClass leftovers into arrays. */
    protected static function to_arrays( $value ) {
        return json_decode( wp_json_encode( $value ), true ) ?: [];
    }

    /* ---------------- settings ---------------- */

    /** General, store details, checkout & emails and tax options, plus the lists the forms need. */
    /** The plugins installed on this store's WordPress (platform wp-admin → a store → Installed plugins). */
    protected static function action_plugins_list() {
        if ( ! function_exists( 'get_plugins' ) ) require_once ABSPATH . 'wp-admin/includes/plugin.php';
        $active  = (array) get_option( 'active_plugins', [] );
        $updates = get_site_transient( 'update_plugins' );
        $out     = [];
        foreach ( get_plugins() as $file => $p ) {
            $out[] = [
                'file'    => (string) $file,
                'name'    => wp_strip_all_tags( (string) ( $p['Name'] ?? $file ) ),
                'version' => (string) ( $p['Version'] ?? '' ),
                'author'  => wp_strip_all_tags( (string) ( $p['Author'] ?? '' ) ),
                'active'  => in_array( $file, $active, true ),
                'update'  => is_object( $updates ) && isset( $updates->response[ $file ]->new_version ) ? (string) $updates->response[ $file ]->new_version : '',
            ];
        }
        $mu = [];
        foreach ( function_exists( 'get_mu_plugins' ) ? get_mu_plugins() : [] as $file => $p ) {
            $mu[] = [ 'file' => (string) $file, 'name' => wp_strip_all_tags( (string) ( $p['Name'] ?? $file ) ), 'version' => (string) ( $p['Version'] ?? '' ) ];
        }
        return [ 'plugins' => $out, 'mu' => $mu, 'wp' => get_bloginfo( 'version' ), 'php' => PHP_VERSION ];
    }

    protected static function action_settings_get() {
        [ $country, $state ] = array_pad( explode( ':', (string) get_option( 'woocommerce_default_country', '' ) ), 2, '' );
        $new_order = (array) get_option( 'woocommerce_new_order_settings', [] );
        $currencies = [];
        foreach ( qwoo_currencies() as $code => $name ) {
            $currencies[ $code ] = html_entity_decode( $name . ' (' . qwoo_currency_symbol( $code ) . ')', ENT_QUOTES );
        }
        return [
            'general'  => self::general_settings(),
            // Products with no price or 0 (Qwoo_Zero_Price).
            'zero_price' => QWOO_HAS_SHOP ? Qwoo_Zero_Price::for_dashboard() : null,
            // Products with options: what's chosen when the product page opens (was Store builder → Branding).
            'product_start' => self::product_start(),
            // Sell online + Shopper accounts (Qwoo_Shop_Mode).
            'shop_mode'  => class_exists( 'Qwoo_Shop_Mode' ) ? Qwoo_Shop_Mode::for_dashboard() : null,
            // Settings → General → Faster pictures (Qwoo_Webp).
            'webp' => class_exists( 'Qwoo_Webp' ) ? Qwoo_Webp::for_dashboard() : null,
            // Settings → Accessibility (Qwoo_Accessibility).
            'accessibility' => class_exists( 'Qwoo_Accessibility' ) ? Qwoo_Accessibility::for_dashboard() : null,
            'store'    => [
                'name'           => html_entity_decode( get_option( 'blogname' ), ENT_QUOTES ),
                'email'          => (string) ( $new_order['recipient'] ?? '' ) ?: (string) get_option( 'admin_email' ),
                'address1'       => (string) get_option( 'woocommerce_store_address' ),
                'address2'       => (string) get_option( 'woocommerce_store_address_2' ),
                'city'           => (string) get_option( 'woocommerce_store_city' ),
                'postcode'       => (string) get_option( 'woocommerce_store_postcode' ),
                'country'        => $country,
                'state'          => $state,
                'currency'       => qwoo_currency(),
                // The sign or the short name next to prices (Qwoo_Currency_Show).
                'currency_show'  => class_exists( 'Qwoo_Currency_Show' ) ? Qwoo_Currency_Show::get() : 'sign',
                'weight_unit'    => (string) get_option( 'woocommerce_weight_unit', 'kg' ),
                'dimension_unit' => (string) get_option( 'woocommerce_dimension_unit', 'cm' ),
                // What shoppers see (Qwoo_Store_Language).
                'language'       => class_exists( 'Qwoo_Store_Language' ) ? Qwoo_Store_Language::get() : 'en',
            ],
            'checkout' => [
                'guest_checkout'     => get_option( 'woocommerce_enable_guest_checkout' ) === 'yes',
                'signup_at_checkout' => get_option( 'woocommerce_enable_signup_and_login_from_checkout' ) === 'yes',
                'signup_on_account'  => get_option( 'woocommerce_enable_myaccount_registration' ) === 'yes',
                'from_name'          => html_entity_decode( (string) get_option( 'woocommerce_email_from_name' ), ENT_QUOTES ),
                'from_email'         => (string) get_option( 'woocommerce_email_from_address' ),
            ],
            'taxes'    => [
                'enabled'            => QWOO_HAS_SHOP && wc_tax_enabled(),
                'prices_include_tax' => QWOO_HAS_SHOP && wc_prices_include_tax(),
                'based_on'           => (string) get_option( 'woocommerce_tax_based_on', 'shipping' ),
                'rates'              => QWOO_HAS_SHOP ? static::tax_rates() : [],
            ],
            'lists'    => [
                'countries'       => array_map( static fn( $n ) => html_entity_decode( $n, ENT_QUOTES ), qwoo_countries() ),
                'states'          => self::states_of( $country ),
                'currencies'      => $currencies,
                'weight_units'    => [ 'kg', 'g', 'lbs', 'oz' ],
                'dimension_units' => [ 'm', 'cm', 'mm', 'in', 'yd' ],
            ],
        ];
    }

    /**
     * { lang }: the language shoppers see. Installs WordPress' and
     * WooCommerce's translations and rebuilds the storefront in it.
     * Answers { language, warning }.
     */
    protected static function action_store_language( array $params ) {
        $lang = (string) ( $params['lang'] ?? '' );
        if ( ! isset( Qwoo_Store_Language::LANGS[ $lang ] ) ) {
            return self::bad( 'Unknown language.' );
        }
        if ( $lang === Qwoo_Store_Language::get() ) {
            return [ 'language' => $lang, 'warning' => '' ];
        }
        $set = Qwoo_Store_Language::set( $lang );
        if ( is_wp_error( $set ) && $set->get_error_code() !== 'qwoo_lang_partial' ) {
            return self::bad( $set->get_error_message() );
        }
        return [ 'language' => Qwoo_Store_Language::get(), 'warning' => is_wp_error( $set ) ? $set->get_error_message() : '' ];
    }

    /**
     * Platform wp-admin "Apply the setup details again": the setup's language, country, logo, legal
     * pages… for a store whose setup skipped them (no content repo, platform 0.199.0 to 0.228.x).
     * Only fills what's missing (Shop_Settings_Builder::repair_platform_branding).
     */
    protected static function action_setup_repair( array $params ) {
        $result = Shop_Settings_Builder::repair_platform_branding( $params );
        if ( ! empty( $result['error'] ) ) {
            return self::bad( wp_strip_all_tags( (string) $result['error'] ) );
        }
        return $result;
    }

    /** The store's languages: main, extra (with address prefix and live), and whether the plan allows extra ones. */
    protected static function action_languages_get() {
        $s    = Qwoo_Store_Language::extra_settings();
        $rows = [];
        foreach ( $s['extra'] as $code ) {
            $rows[] = [ 'code' => $code, 'prefix' => Qwoo_Store_Language::prefix( $code ), 'live' => ! empty( $s['live'][ $code ] ) ];
        }
        return [
            'main'      => Qwoo_Store_Language::get(),
            'available' => array_keys( Qwoo_Store_Language::LANGS ),
            'allowed'   => Qwoo_Store_Language::allowed(),
            'extra'     => $rows,
        ];
    }

    /**
     * { extra: [ { code, prefix, live } ] }: saves the extra languages and
     * publishes languages.json (the storefront is rebuilt with them).
     */
    protected static function action_languages_save( array $params ) {
        $saved = Qwoo_Store_Language::save_extra( self::to_arrays( $params['extra'] ?? [] ) );
        if ( is_wp_error( $saved ) && $saved->get_error_code() !== 'qwoo_lang_partial' ) {
            return self::bad( $saved->get_error_message() );
        }
        $warning = is_wp_error( $saved ) ? $saved->get_error_message() : '';
        // The storefront learns about it with the next publish; publish now so it's live.
        $push = Shop_Settings_Builder::instance()->push_all_pages();
        if ( isset( $push['error'] ) ) {
            $warning = trim( $warning . ' The storefront couldn\'t be updated. Publish from the Store builder to try again.' );
        }
        return self::action_languages_get() + [ 'warning' => $warning ];
    }

    /** { plan, features }: from the platform, which decides them (plans and premium addons). */
    protected static function action_plan_set( array $params ) {
        $features = array_values( array_filter( array_map( 'sanitize_key', (array) ( $params['features'] ?? [] ) ) ) );
        update_option( 'qwoo_plan', [ 'plan' => sanitize_key( (string) ( $params['plan'] ?? 'basic' ) ), 'features' => $features ], false );
        return [ 'plan' => get_option( 'qwoo_plan' ) ];
    }

    /**
     * { url }: the platform moved to a new address (wp-admin → Stores → Tell all stores the new address).
     * Only from a signed platform call, only https. The old address is kept for a while
     * (Qwoo_Platform_Connection::platform_hosts) so payment returns made during the move still count.
     */
    protected static function action_platform_url( array $params ) {
        $url   = esc_url_raw( trim( (string) ( $params['url'] ?? '' ) ), [ 'https' ] );
        $parts = $url !== '' ? wp_parse_url( $url ) : false;
        if ( ! $parts || ( $parts['scheme'] ?? '' ) !== 'https' || empty( $parts['host'] ) || ! empty( $parts['user'] ) || ! empty( $parts['query'] ) ) {
            return self::error( 'qwoo_platform_url', 'That isn\'t a valid https address.', 400 );
        }
        $c = get_option( Qwoo_Platform_Connection::OPTION );
        if ( ! is_array( $c ) || empty( $c['platform_url'] ) ) {
            return self::error( 'qwoo_platform_url', 'This store isn\'t connected to a platform.', 409 );
        }
        $new = untrailingslashit( 'https://' . strtolower( $parts['host'] ) . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' ) . ( $parts['path'] ?? '' ) );
        $old = untrailingslashit( (string) $c['platform_url'] );
        if ( $new !== $old ) {
            $before            = array_values( array_diff( (array) ( $c['platform_old_urls'] ?? [] ), [ $new ] ) );
            $c['platform_old_urls'] = array_slice( array_values( array_unique( array_merge( [ $old ], $before ) ) ), 0, 3 );
            $c['platform_url'] = $new;
            update_option( Qwoo_Platform_Connection::OPTION, $c, false );
        }
        return [ 'platform_url' => $new, 'old' => $c['platform_old_urls'] ?? [] ];
    }

    /** { hidden, since, key }: Coming soon (Qwoo_Store_Visibility). */
    protected static function action_visibility_get( array $params ) {
        return Qwoo_Store_Visibility::dashboard_state();
    }

    /** { hidden?: bool, new_link?: bool }. */
    protected static function action_visibility_save( array $params ) {
        if ( array_key_exists( 'hidden', $params ) ) {
            Qwoo_Store_Visibility::set_hidden( ! empty( $params['hidden'] ) );
        }
        if ( ! empty( $params['new_link'] ) ) {
            Qwoo_Store_Visibility::new_key();
        }
        return Qwoo_Store_Visibility::dashboard_state();
    }

    /** { suspended: bool }: only the platform's wp-admin sends it (Qwoo_Store_Suspension). */
    protected static function action_suspension_set( array $params ) {
        Qwoo_Store_Suspension::set( ! empty( $params['suspended'] ) );
        return [ 'suspended' => Qwoo_Store_Suspension::suspended(), 'hidden' => Qwoo_Store_Visibility::hidden() ];
    }

    /**
     * { blocked: bool }: only the platform's wp-admin Stores list sends it (Hide from Google / Show to Google, 2026-12-13).
     * WordPress's "Discourage search engines" (Settings → Reading): the robots tag and the sitemap follow it
     * (Qwoo_SEO::store_indexable), live on the next page load, no storefront build. No value: only reads it.
     */
    protected static function action_search_set( array $params ) {
        if ( array_key_exists( 'blocked', $params ) ) {
            update_option( 'blog_public', empty( $params['blocked'] ) ? '1' : '0' );
        }
        return [ 'blocked' => (string) get_option( 'blog_public', '1' ) === '0' ];
    }

    /** { origin: 'https://…' | '' }: only the platform's wp-admin Templates list sends it (Qwoo_Gallery_Demo). */
    protected static function action_gallery_set( array $params ) {
        Qwoo_Gallery_Demo::set( (string) ( $params['origin'] ?? '' ) );
        return [ 'gallery' => Qwoo_Gallery_Demo::origin() ];
    }

    /** Tracking & code (Qwoo_Custom_Code). */
    protected static function action_code_get( array $params ) {
        return Qwoo_Custom_Code::dashboard_state();
    }

    /** See Qwoo_Custom_Code::save(); `by` (owner | ai) comes from the platform. */
    protected static function action_code_save( array $params ) {
        // The owner opened or saved Settings → Cookie banner: Home stops asking (AI apps' saves don't count).
        // { consent: { reviewed: true } } alone only marks it (the screen sends it when it opens).
        $consent = is_array( $params['consent'] ?? null ) ? $params['consent'] : null;
        if ( $consent !== null && ( $params['by'] ?? '' ) !== 'ai' && get_option( 'qwoo_cookie_review' ) === 'waiting' ) {
            update_option( 'qwoo_cookie_review', 'done', false );
        }
        if ( $consent !== null && array_keys( $consent ) === [ 'reviewed' ] ) {
            unset( $params['consent'] );
            if ( ! array_diff( array_keys( $params ), [ 'by' ] ) ) return Qwoo_Custom_Code::dashboard_state();
        }
        $out = Qwoo_Custom_Code::save( $params );
        return isset( $out['error'] ) ? new WP_Error( 'qwoo_code', $out['error'], [ 'status' => 400 ] ) : $out;
    }

    /** Settings → Cookie banner → Consents (Qwoo_Consent_Log): { days, page, find, export }. */
    protected static function action_consent_stats( array $params ) {
        return Qwoo_Consent_Log::stats( $params );
    }

    /** Settings → Sign-in (Qwoo_Social_Login). */
    protected static function action_social_get( array $params ) {
        return Qwoo_Social_Login::dashboard_state();
    }

    /** { google: { enabled?, client_id?, client_secret?, remove? } }. */
    protected static function action_social_save( array $params ) {
        $out = Qwoo_Social_Login::save( $params );
        return isset( $out['error'] ) ? new WP_Error( 'qwoo_social', $out['error'], [ 'status' => 400 ] ) : $out;
    }

    /* ---------------- push notifications (Qwoo_Push, Qwoo_Push_Engine) ---------------- */

    protected static function action_push_get( array $params ) {
        return Qwoo_Push::dashboard_state();
    }

    /** { ask?, quiet?, cap?, sender?, automations? (the whole list) }. */
    protected static function action_push_save( array $params ) {
        $out = Qwoo_Push::save( $params );
        return is_array( $out ) && isset( $out['error'] ) ? new WP_Error( 'qwoo_push', $out['error'], [ 'status' => 400 ] ) : Qwoo_Push::dashboard_state();
    }

    /** A one-off send: { texts, link, image, audience, send_at, dry, by }. */
    protected static function action_push_send( array $params ) {
        $out = Qwoo_Push::create_send( $params );
        return isset( $out['error'] ) ? new WP_Error( 'qwoo_push', $out['error'], [ 'status' => 400 ] ) : $out;
    }

    protected static function action_push_cancel( array $params ) {
        $out = Qwoo_Push::cancel_send( (string) ( $params['id'] ?? '' ) );
        return is_array( $out ) && isset( $out['error'] ) ? new WP_Error( 'qwoo_push', $out['error'], [ 'status' => 400 ] ) : Qwoo_Push::dashboard_state();
    }

    /** To the owner's own devices now: { automation, texts? } or { texts, link, image }. */
    protected static function action_push_test( array $params ) {
        $out = Qwoo_Push_Engine::send_test( $params );
        return isset( $out['error'] ) ? new WP_Error( 'qwoo_push', $out['error'], [ 'status' => 400 ] ) : $out;
    }

    /** { op: new_link | disconnect }: the owner's test devices. */
    protected static function action_push_owner( array $params ) {
        if ( ( $params['op'] ?? '' ) === 'disconnect' ) {
            Qwoo_Push_Engine::disconnect_owner_devices();
        } elseif ( ( $params['op'] ?? '' ) === 'new_link' ) {
            Qwoo_Push::new_owner_key();
            Qwoo_Push_Engine::disconnect_owner_devices();
        }
        return Qwoo_Push::dashboard_state();
    }

    protected static function action_job_pulse( array $params ) {
        $status = Qwoo_Job_Pulse::status();
        if ( ! empty( $params['kick'] ) ) Qwoo_Job_Pulse::kick();
        return $status;
    }

    /** Whether the platform's plan lets this store use a premium addon. */
    public static function has_feature( $feature ) {
        $plan = get_option( 'qwoo_plan', [] );
        return is_array( $plan ) && in_array( $feature, (array) ( $plan['features'] ?? [] ), true );
    }

    /**
     * The Free plan: "Made with Openly" on the storefront, no push notifications to
     * shoppers. Only when the platform said so (a store it never told keeps everything).
     */
    public static function is_free_plan(): bool {
        $plan = get_option( 'qwoo_plan', [] );
        return is_array( $plan ) && ( $plan['plan'] ?? '' ) === 'free';
    }

    /** { last_order }: the newest order's time (unix, 0 for none). The platform pauses Free stores nobody uses. */
    protected static function action_activity( array $params ) {
        $ids = function_exists( 'wc_get_orders' ) ? qwoo_orders( [ 'limit' => 1, 'orderby' => 'date', 'order' => 'DESC', 'return' => 'ids', 'type' => 'shop_order' ] ) : [];
        $order = $ids ? qwoo_order( (int) $ids[0] ) : null;
        $date = $order ? $order->get_date_created() : null;
        return [ 'last_order' => $date ? (int) $date->getTimestamp() : 0 ];
    }

    /** { section: general | store | checkout | taxes, values }. */
    const PRODUCT_START = 'qwoo_product_start';

    /**
     * Products with options: 'none' (the shopper picks) or 'first' (the first variant is chosen) when the
     * product page opens. Until the owner saves it on Product settings, the old Store builder value counts.
     */
    public static function product_start(): string {
        $own = get_option( self::PRODUCT_START, '' );
        if ( in_array( $own, [ 'none', 'first' ], true ) ) return $own;
        // First read: the owner's Store builder choice becomes the setting (later Branding saves can't change it).
        $branding = (array) ( ( (array) get_option( 'shop_builder_options', [] ) )['branding'] ?? [] );
        $start    = ( $branding['product_start'] ?? '' ) === 'first' ? 'first' : 'none';
        update_option( self::PRODUCT_START, $start, true );
        return $start;
    }

    protected static function action_settings_save( array $params ) {
        $v = is_array( $params['values'] ?? null ) ? $params['values'] : [];
        $text = static fn( $key, $max = 200 ) => mb_substr( trim( sanitize_text_field( (string) ( $v[ $key ] ?? '' ) ) ), 0, $max );
        $yes  = static fn( $key ) => ! empty( $v[ $key ] ) ? 'yes' : 'no';

        switch ( $params['section'] ?? '' ) {
            case 'general':
                $saved = self::save_general_settings( $v );
                if ( is_wp_error( $saved ) ) {
                    return $saved;
                }
                break;

            case 'shop_mode':
            case 'accounts':
                $saved = Qwoo_Shop_Mode::save( $v, $params['section'] === 'accounts' ? 'accounts' : 'shop' );
                if ( is_wp_error( $saved ) ) {
                    return $saved;
                }
                break;

            case 'webp':
                Qwoo_Webp::save( $v );
                break;

            case 'accessibility':
                $saved = Qwoo_Accessibility::save( $v );
                if ( is_wp_error( $saved ) ) {
                    return $saved;
                }
                break;

            case 'zero_price':
                if ( ! QWOO_HAS_SHOP ) return self::bad( 'Unknown settings section.' );
                $saved = Qwoo_Zero_Price::save( $v );
                if ( is_wp_error( $saved ) ) {
                    return $saved;
                }
                break;

            case 'money':
                if ( ! class_exists( 'Qwoo_Currency_Show' ) || ! Qwoo_Currency_Show::save( (string) ( $v['currency_show'] ?? '' ) ) ) {
                    return new WP_Error( 'qwoo_currency_show', 'Choose one of the options.' );
                }
                break;

            case 'product_start':
                $start = (string) ( $v['product_start'] ?? '' );
                if ( ! in_array( $start, [ 'none', 'first' ], true ) ) {
                    return new WP_Error( 'qwoo_product_start', 'Choose one of the options.' );
                }
                update_option( self::PRODUCT_START, $start, true );
                // The storefront reads it from the live pointer: no publish needed.
                if ( class_exists( 'Qwoo_Site_Content' ) ) Qwoo_Site_Content::write_pointer();
                break;

            case 'store':
                // Newer dashboards send the name with General; older ones send it here.
                $name    = array_key_exists( 'name', $v ) ? $text( 'name', 100 ) : null;
                $email   = sanitize_email( (string) ( $v['email'] ?? '' ) );
                $country = strtoupper( $text( 'country', 2 ) );
                $state   = strtoupper( $text( 'state', 10 ) );
                if ( $name === '' ) {
                    return self::bad( 'Enter your business name.' );
                }
                if ( ! is_email( $email ) ) {
                    return self::bad( 'Enter a valid email for new-order notifications.' );
                }
                if ( ! isset( qwoo_countries()[ $country ] ) ) {
                    return self::bad( 'Choose your country.' );
                }
                if ( ! isset( qwoo_currencies()[ strtoupper( $text( 'currency', 3 ) ) ] ) ) {
                    return self::bad( 'Choose a currency from the list.' );
                }
                $states = self::states_of( $country );
                if ( $states && ! isset( $states[ $state ] ) ) {
                    return self::bad( 'Choose your state or region.' );
                }
                $saved = self::store_options( [
                    'general'         => [
                        'woocommerce_store_address'   => $text( 'address1' ),
                        'woocommerce_store_address_2' => $text( 'address2' ),
                        'woocommerce_store_city'      => $text( 'city', 100 ),
                        'woocommerce_store_postcode'  => $text( 'postcode', 20 ),
                        'woocommerce_default_country' => $states ? "$country:$state" : $country,
                        'woocommerce_currency'        => strtoupper( $text( 'currency', 3 ) ),
                    ],
                    'products'        => [
                        'woocommerce_weight_unit'    => $text( 'weight_unit', 5 ),
                        'woocommerce_dimension_unit' => $text( 'dimension_unit', 5 ),
                    ],
                    'email_new_order' => [ 'recipient' => $email ],
                ] );
                if ( is_wp_error( $saved ) ) {
                    return $saved;
                }
                // Older dashboards don't send it: nothing changes then.
                if ( class_exists( 'Qwoo_Currency_Show' ) && isset( $v['currency_show'] ) ) Qwoo_Currency_Show::save( (string) $v['currency_show'] );
                if ( class_exists( 'Qwoo_Store_Emails' ) && is_email( (string) $email ) ) Qwoo_Store_Emails::primary_changed( (string) $email );
                if ( $name !== null ) {
                    update_option( 'blogname', $name );
                }
                break;

            case 'checkout':
                $from = sanitize_email( (string) ( $v['from_email'] ?? '' ) );
                if ( ! is_email( $from ) ) {
                    return self::bad( 'Enter a valid sender email.' );
                }
                if ( $text( 'from_name', 100 ) === '' ) {
                    return self::bad( 'Enter the sender name for customer emails.' );
                }
                $saved = self::store_options( [
                    'account' => [
                        'woocommerce_enable_guest_checkout'                 => $yes( 'guest_checkout' ),
                        'woocommerce_enable_signup_and_login_from_checkout' => $yes( 'signup_at_checkout' ),
                        'woocommerce_enable_myaccount_registration'         => $yes( 'signup_on_account' ),
                    ],
                    'email'   => [
                        'woocommerce_email_from_name'    => $text( 'from_name', 100 ),
                        'woocommerce_email_from_address' => $from,
                    ],
                ] );
                if ( is_wp_error( $saved ) ) {
                    return $saved;
                }
                break;

            case 'taxes':
                if ( ! QWOO_HAS_SHOP ) return self::bad( 'Unknown settings section.' );
                $saved = static::wc_settings( [ 'general' => [ 'woocommerce_calc_taxes' => $yes( 'enabled' ) ] ] );
                if ( is_wp_error( $saved ) ) {
                    return $saved;
                }
                // WooCommerce only offers its "tax" settings group while taxes are on, so these
                // two (checked here: yes/no and a fixed list) are saved directly.
                update_option( 'woocommerce_prices_include_tax', $yes( 'prices_include_tax' ) );
                update_option( 'woocommerce_tax_based_on', in_array( $v['based_on'] ?? '', [ 'shipping', 'billing', 'base' ], true ) ? $v['based_on'] : 'shipping' );
                break;

            default:
                return self::bad( 'Unknown settings section.' );
        }
        return self::action_settings_get();
    }

    /**
     * The store's own settings, in WooCommerce's groups: saved and checked by WooCommerce in a store, straight into
     * the same options on a website (so they're there if it opens a shop later). True or a WP_Error.
     */
    protected static function store_options( array $groups ) {
        if ( QWOO_HAS_SHOP ) return static::wc_settings( $groups );
        foreach ( $groups as $group => $values ) {
            if ( $group === 'email_new_order' ) {
                update_option( 'woocommerce_new_order_settings', $values + (array) get_option( 'woocommerce_new_order_settings', [] ) );
                continue;
            }
            foreach ( $values as $option => $value ) update_option( $option, $value );
        }
        return true;
    }

    /** Date and time formats the owner can pick (PHP date letters). */
    const DATE_FORMATS = [ 'F j, Y', 'j F Y', 'd/m/Y', 'm/d/Y', 'd.m.Y', 'Y-m-d' ];
    const TIME_FORMATS = [ 'g:i a', 'H:i' ];

    /**
     * General: { name, description, timezone, date_format, time_format, start_of_week }
     * plus lists { timezones: { id: label }, date_formats / time_formats: { format: example } }.
     * The time zone is a city (timezone_string), "UTC", or WordPress' fixed offset ("UTC+2").
     */
    protected static function general_settings(): array {
        $zone   = (string) get_option( 'timezone_string' );
        $offset = (float) get_option( 'gmt_offset' );
        if ( $zone === '' ) {
            $zone = $offset ? 'UTC' . ( $offset > 0 ? '+' : '' ) . rtrim( rtrim( number_format( $offset, 2, '.', '' ), '0' ), '.' ) : 'UTC';
        }
        $now   = time();
        $zones = [ 'UTC' => 'UTC' ];
        foreach ( timezone_identifiers_list() as $id ) {
            if ( $id === 'UTC' ) {
                continue;
            }
            $secs         = ( new DateTimeZone( $id ) )->getOffset( new DateTime( '@' . $now ) );
            $zones[ $id ] = str_replace( [ '_', '/' ], [ ' ', ' / ' ], $id ) . ' (UTC' . ( $secs < 0 ? '−' : '+' ) . gmdate( 'H:i', abs( $secs ) ) . ')';
        }
        if ( ! isset( $zones[ $zone ] ) ) {
            $zones[ $zone ] = $zone;
        }
        $date  = (string) get_option( 'date_format' ) ?: 'F j, Y';
        $time  = (string) get_option( 'time_format' ) ?: 'g:i a';
        $dates = [];
        foreach ( array_unique( array_merge( self::DATE_FORMATS, [ $date ] ) ) as $f ) {
            $dates[ $f ] = wp_date( $f, $now );
        }
        $times = [];
        foreach ( array_unique( array_merge( self::TIME_FORMATS, [ $time ] ) ) as $f ) {
            $times[ $f ] = wp_date( $f, $now );
        }
        return [
            'name'          => html_entity_decode( (string) get_option( 'blogname' ), ENT_QUOTES ),
            'description'   => html_entity_decode( (string) get_option( 'blogdescription' ), ENT_QUOTES ),
            'timezone'      => $zone,
            'date_format'   => $date,
            'time_format'   => $time,
            'start_of_week' => (int) get_option( 'start_of_week', 0 ),
            'lists'         => [ 'timezones' => $zones, 'date_formats' => $dates, 'time_formats' => $times ],
        ];
    }

    /** Saves the General fields that were sent (the SEO screen sends only name and description). */
    protected static function save_general_settings( array $v ) {
        $text = static fn( $key, $max ) => mb_substr( trim( sanitize_text_field( (string) ( $v[ $key ] ?? '' ) ) ), 0, $max );
        $set  = [];
        if ( array_key_exists( 'name', $v ) ) {
            if ( $text( 'name', 100 ) === '' ) {
                return self::bad( 'Enter your store name.' );
            }
            $set['blogname'] = $text( 'name', 100 );
        }
        if ( array_key_exists( 'description', $v ) ) {
            $set['blogdescription'] = $text( 'description', 200 );
        }
        if ( array_key_exists( 'timezone', $v ) ) {
            $zone = (string) $v['timezone'];
            if ( $zone === 'UTC' ) {
                $set['timezone_string'] = '';
                $set['gmt_offset']      = 0;
            } elseif ( preg_match( '/^UTC([+-]\d{1,2}(?:\.(?:25|5|75))?)$/', $zone, $m ) && abs( (float) $m[1] ) <= 14 ) {
                $set['timezone_string'] = '';
                $set['gmt_offset']      = (float) $m[1];
            } elseif ( in_array( $zone, timezone_identifiers_list(), true ) ) {
                $set['timezone_string'] = $zone;
            } else {
                return self::bad( 'Choose a time zone from the list.' );
            }
        }
        foreach ( [ 'date_format' => self::DATE_FORMATS, 'time_format' => self::TIME_FORMATS ] as $key => $choices ) {
            if ( array_key_exists( $key, $v ) ) {
                // The current one may be an older custom format: keeping it is fine.
                if ( ! in_array( $v[ $key ], $choices, true ) && $v[ $key ] !== get_option( $key ) ) {
                    return self::bad( 'Choose a format from the list.' );
                }
                $set[ $key ] = (string) $v[ $key ];
            }
        }
        if ( array_key_exists( 'start_of_week', $v ) ) {
            $day = $v['start_of_week'];
            if ( ! is_numeric( $day ) || (int) $day < 0 || (int) $day > 6 ) {
                return self::bad( 'Choose the first day of the week.' );
            }
            $set['start_of_week'] = (int) $day;
        }
        foreach ( $set as $option => $value ) {
            update_option( $option, $value );
        }
        return true;
    }

    protected static function action_states( array $params ) {
        return [ 'states' => self::states_of( strtoupper( substr( (string) ( $params['country'] ?? '' ), 0, 2 ) ) ) ];
    }

    /* ---------------- usage ---------------- */

    /** What the store holds and did this month, for the dashboard's Usage screen. Counts only: nothing here limits the store. */
    protected static function action_usage() {
        global $wpdb;
        $tz    = wp_timezone();
        $start = new DateTimeImmutable( 'first day of this month 00:00:00', $tz );
        $utc   = gmdate( 'Y-m-d H:i:s', $start->getTimestamp() );
        $old   = $wpdb->suppress_errors( true ); // a store without one of the tables just shows nothing for it

        $orders = qwoo_orders( [ 'type' => 'shop_order', 'status' => array_keys( qwoo_order_statuses() ), 'date_created' => '>=' . $start->getTimestamp(), 'limit' => 1, 'paginate' => true, 'return' => 'ids' ] );
        $subs   = class_exists( 'Qwoo_Email_Marketing' ) ? $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Qwoo_Email_Marketing::subs_table() . " WHERE status = 'sub'" ) : null;
        $push   = class_exists( 'Qwoo_Push_Engine' ) ? $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Qwoo_Push_Engine::log_table() . " WHERE status = 'sent' AND sent_at >= %s", $utc ) ) : null;
        $seen   = null;
        if ( class_exists( 'Qwoo_Personalization' ) && Qwoo_Personalization::enabled() ) {
            $seen = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Qwoo_Personalization::table() . ' WHERE updated_at >= %s', gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ) ) );
        }
        $wpdb->suppress_errors( $old );

        // The uploads folder is measured at most every 6 hours, and for 4 seconds at most.
        $files = get_transient( 'qwoo_usage_files' );
        if ( ! is_array( $files ) ) {
            $files = [ 'bytes' => 0, 'count' => 0, 'partial' => false ];
            $base  = (string) ( wp_upload_dir( null, false )['basedir'] ?? '' );
            $until = microtime( true ) + 4;
            if ( $base !== '' && is_dir( $base ) ) {
                try {
                    foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $base, FilesystemIterator::SKIP_DOTS ) ) as $file ) {
                        if ( $file->isFile() ) {
                            $files['bytes'] += $file->getSize();
                            $files['count']++;
                        }
                        if ( ( $files['count'] % 500 ) === 0 && microtime( true ) > $until ) {
                            $files['partial'] = true;
                            break;
                        }
                    }
                } catch ( \Throwable $e ) {
                    $files['partial'] = true;
                }
            }
            set_transient( 'qwoo_usage_files', $files, 6 * HOUR_IN_SECONDS );
        }

        return [
            'products'     => (int) ( wp_count_posts( 'product' )->publish ?? 0 ),
            'orders_month' => (int) $orders->total,
            'subscribers'  => $subs === null ? null : (int) $subs,
            'push_month'   => $push === null ? null : (int) $push,
            'visitors_30'  => $seen === null ? null : (int) $seen,
            'images'       => (int) ( wp_count_posts( 'attachment' )->inherit ?? 0 ),
            'files'        => $files,
        ];
    }

    /* ---------------- settings helpers ---------------- */

    protected static function states_of( $country ) {
        return array_map( static fn( $n ) => html_entity_decode( $n, ENT_QUOTES ), $country !== '' ? qwoo_states( $country ) : [] );
    }

    /* ---------------- storefront address ---------------- */

    /**
     * { url }: the storefront's address (the owner's own domain once it's
     * connected, or back to *.vercel.app). Used for email links, SEO
     * addresses and the Design preview.
     */
    protected static function action_frontend_domain_set( array $params ) {
        $url   = esc_url_raw( (string) ( $params['url'] ?? '' ), [ 'https' ] );
        $parts = wp_parse_url( $url );
        if ( ! $url || empty( $parts['host'] ) || ! empty( $parts['path'] ) && $parts['path'] !== '/' || isset( $parts['query'] ) || isset( $parts['user'] ) || isset( $parts['port'] ) ) {
            return self::bad( 'Invalid storefront address.' );
        }
        $settings                    = get_option( 'qwoo_technical_settings', [] );
        $settings                    = is_array( $settings ) ? $settings : [];
        $settings['frontend_domain'] = 'https://' . strtolower( $parts['host'] );
        update_option( 'qwoo_technical_settings', $settings );
        return [ 'frontend' => $settings['frontend_domain'] ];
    }

    /* ---------------- pictures and text ---------------- */

    protected static function image_url( $id, $size ) {
        $url = $id ? wp_get_attachment_image_url( (int) $id, $size ) : false;
        return $url ? (string) $url : '';
    }

    /** '' stays '', "24.9" → "24.9"; null when it isn't a price. */
    protected static function price( $value ) {
        $value = trim( (string) $value );
        if ( $value === '' ) {
            return '';
        }
        return preg_match( '/^\d{1,9}(\.\d{1,4})?$/', $value ) ? qwoo_decimal( $value ) : null;
    }

    /** The owner edits descriptions as plain text: paragraphs and line breaks. */
    protected static function to_text( $html ) {
        $text = preg_replace( [ '/<br\s*\/?>/i', '/<\/p>\s*/i' ], [ "\n", "\n\n" ], (string) $html );
        return trim( html_entity_decode( wp_strip_all_tags( $text, false ), ENT_QUOTES ) );
    }

    /** An address part from a slug or a name: marks like · • # | and other punctuation dropped, then WordPress's own cleaning. */
    protected static function clean_slug( string $text ): string {
        $text = preg_replace( '/[^\p{L}\p{N}\p{M}\s_%-]+/u', ' ', $text );
        $text = trim( preg_replace( '/\s+/u', ' ', (string) $text ) );
        return sanitize_title( mb_substr( $text, 0, 190 ) );
    }

    protected static function from_text( $text ) {
        $text = trim( str_replace( "\r\n", "\n", (string) $text ) );
        return $text === '' ? '' : wpautop( esc_html( $text ) );
    }

    /** A formatted description: DESCRIPTION_TAGS only, http(s)/mailto/tel links, no empty paragraphs. */
    protected static function clean_description( $html ) {
        $html = preg_replace( '#<(script|style)\b[^>]*>.*?</\1\s*>#is', '', (string) $html );
        $html = wp_kses( $html, self::DESCRIPTION_TAGS, [ 'http', 'https', 'mailto', 'tel' ] );
        $html = preg_replace( '#<p>(\s|&nbsp;|<br\s*/?>)*</p>#i', '', $html );
        return trim( $html );
    }

    protected static function bad( $message ) {
        return self::error( 'qwoo_dashboard_invalid', $message, 400 );
    }
}

// A store's Qwoo_Platform_Dashboard is in shop/class-platform-dashboard-shop.php; a website's is the base itself.
if ( ! QWOO_HAS_SHOP ) {
    class Qwoo_Platform_Dashboard extends Qwoo_Platform_Dashboard_Base {}
    Qwoo_Platform_Dashboard::init();
}
