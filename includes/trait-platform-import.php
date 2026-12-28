<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Bringing content in: what every import shares, on a store and on a website without one (used by
 * Qwoo_Platform_Dashboard_Base). The state (option Qwoo_Migration::OPTION) remembers the phase and the
 * last old ID done, so a run that stops halfway goes on where it was; every item carries its old ID
 * (Qwoo_Migration::META), so the same file or move again updates instead of adding copies.
 *
 *   migrate_status   how far it is
 *   migrate_run      works for about $mig_seconds; the platform calls it until done
 *
 * The source is a store file (trait-platform-package.php) or, on a store, an old site's Openly Mover
 * plugin (shop/trait-platform-migration.php, with the phases for products, orders and customers).
 */
trait Qwoo_Platform_Import {

    protected static $mig_seconds = 20;

    /** phase => [ label, part of: always | an option in 'what' ]. Run in this order. */
    protected static $mig_phases = [
        'settings'        => [ 'Store settings', 'always' ],
        'remove'          => [ 'Removing the products already here', 'remove_existing' ],
        'attributes'      => [ 'Product options', 'always' ],
        'product_cat'     => [ 'Product categories', 'always' ],
        'product_tag'     => [ 'Product tags', 'always' ],
        'products'        => [ 'Products', 'always' ],
        'links'           => [ 'Related products', 'always' ],
        'customers'       => [ 'Customers', 'always' ],
        'coupons'         => [ 'Discount codes', 'coupons' ],
        'orders'          => [ 'Orders', 'orders' ],
        'reviews'         => [ 'Reviews', 'reviews' ],
        'post_categories' => [ 'Blog categories', 'blog' ],
        'posts'           => [ 'Blog posts', 'blog' ],
        // Only when the source is a store file (trait-platform-package.php).
        'appointments'    => [ 'Appointments', 'appointments' ],
        'marketing'       => [ 'Emails and marketing', 'marketing' ],
        'courses'         => [ 'Courses', 'courses' ],
        'builder'         => [ 'Store builder', 'builder' ],
    ];

    /** @var array The move's state while a run works. */
    protected static $mig = [];

    protected static $mig_cache = [];

    protected static $mig_deadline = 0.0;

    protected static $mig_rated = [];

    protected static $mig_last_state = 'updated';

    /* ---------------- state ---------------- */

    protected static function mig_state() {
        $s = get_option( Qwoo_Migration::OPTION, [] );
        return is_array( $s ) ? $s : [];
    }

    protected static function mig_save() {
        self::$mig['updated'] = time();
        update_option( Qwoo_Migration::OPTION, self::$mig, false );
    }

    /** The phases this move runs, in order. */
    protected static function mig_run_phases( array $what ) {
        $out = [];
        // A store file: only the phases of the parts chosen.
        $package = in_array( 'package', $what, true );
        foreach ( self::$mig_phases as $key => [ $label, $part ] ) {
            // A website without a store has no products, orders or taxes to bring in.
            if ( ! method_exists( static::class, 'mig_phase_' . $key ) ) continue;
            if ( $package ) {
                $need = self::$mig_package_parts[ $key ] ?? '';
                if ( $need !== '' && in_array( $need, $what, true ) ) {
                    $out[] = $key;
                }
                continue;
            }
            if ( ! in_array( $part, [ 'builder', 'appointments', 'marketing', 'courses' ], true ) && ( $part === 'always' || in_array( $part, $what, true ) ) ) {
                $out[] = $key;
            }
        }
        return $out;
    }

    /** How many items a phase has, from the old site's counts. */
    protected static function mig_total( $phase, array $s ) {
        $c = (array) ( $s['summary']['counts'] ?? [] );
        switch ( $phase ) {
            case 'settings':
            case 'builder':
            case 'appointments':
            case 'marketing':
            case 'courses':
                return 1;
            case 'remove':
                return count( (array) ( $s['remove_ids'] ?? [] ) );
            case 'links':
                return (int) ( $c['products'] ?? 0 );
            default:
                return (int) ( $c[ $phase ] ?? 0 );
        }
    }

    /** What the dashboard sees (never the secret). */
    protected static function mig_public( ?array $s = null ) {
        $s = $s ?? static::mig_state();
        if ( empty( $s['source'] ) ) {
            return [ 'connected' => false, 'status' => 'none', 'existing_products' => static::mig_existing_count() ];
        }
        $what   = (array) ( $s['what'] ?? [] );
        $run    = static::mig_run_phases( $what );
        $phases = [];
        foreach ( $run as $i => $key ) {
            $done     = (array) ( $s['counts'][ $key ] ?? [] );
            $phases[] = [
                'key'     => $key,
                'label'   => $key === 'remove' && in_array( 'package', $what, true ) ? 'Removing what isn\'t in the file (to the trash)' : self::$mig_phases[ $key ][0],
                'total'   => static::mig_total( $key, $s ),
                'done'    => (int) ( $done['done'] ?? 0 ),
                'created' => (int) ( $done['created'] ?? 0 ),
                'updated' => (int) ( $done['updated'] ?? 0 ),
                'skipped' => (int) ( $done['skipped'] ?? 0 ),
                'state'   => $s['status'] === 'done' || $i < (int) ( $s['phase'] ?? 0 ) ? 'done' : ( $i === (int) ( $s['phase'] ?? 0 ) && $s['status'] === 'running' ? 'now' : 'waiting' ),
            ];
        }
        return [
            'kind'              => (string) ( $s['source']['kind'] ?? 'mover' ),
            'connected'         => ! empty( $s['secret'] ),
            'status'            => (string) ( $s['status'] ?? 'checked' ), // checked | running | done | cancelled | failed
            'source'            => array_intersect_key( (array) $s['source'], array_flip( [ 'name', 'url', 'host' ] ) ),
            'summary'           => $s['summary'] ?? null,
            'what'              => $what,
            'phases'            => $phases,
            'problems'          => array_values( (array) ( $s['problems'] ?? [] ) ),
            'error'             => (string) ( $s['error'] ?? '' ),
            'started'           => (int) ( $s['started'] ?? 0 ),
            'finished'          => (int) ( $s['finished'] ?? 0 ),
            'updated'           => (int) ( $s['updated'] ?? 0 ),
            'runs'              => (int) ( $s['runs'] ?? 0 ),
            'existing_products' => static::mig_existing_count(),
            'notes'             => array_values( (array) ( $s['notes'] ?? [] ) ),
        ];
    }

    /** Products in this store that didn't come from the old one. */
    protected static function mig_existing_count() {
        global $wpdb;
        return (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->posts} p WHERE p.post_type = 'product' AND p.post_status IN ('publish','draft','pending','private')
             AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = %s )",
            Qwoo_Migration::META
        ) );
    }

    protected static function mig_secret( array $s ) {
        return Qwoo_Migration::unseal( (string) ( $s['secret'] ?? '' ) );
    }

    /* ---------------- dashboard actions ---------------- */

    protected static function action_migrate_status( array $params ) {
        $s = static::mig_state();
        return ( $s['source']['kind'] ?? '' ) === 'package' && ( $s['status'] ?? '' ) !== 'running' ? static::mig_public( [] ) : static::mig_public( $s );
    }

    /** Works for about $mig_seconds, then answers how far the move is. */
    protected static function action_migrate_run( array $params ) {
        $s = static::mig_state();
        if ( ( $s['status'] ?? '' ) !== 'running' ) {
            return static::mig_public( $s );
        }
        $lock = 'qwoo_migration_lock';
        if ( get_transient( $lock ) ) {
            return static::mig_public( $s ) + [ 'busy' => true ];
        }
        set_transient( $lock, 1, 3 * MINUTE_IN_SECONDS );
        if ( function_exists( 'set_time_limit' ) ) {
            @set_time_limit( 180 );
        }
        wp_raise_memory_limit( 'admin' );

        // A new store's template: WebP copies are made later by the background batch, not with every picture.
        if ( ! empty( $s['package_template'] ) && class_exists( 'Qwoo_Webp' ) ) {
            Qwoo_Webp::defer();
        }
        self::$mig          = $s;
        self::$mig_deadline = microtime( true ) + max( 5, (int) self::$mig_seconds );
        self::$mig_rated    = [];
        static::mig_quiet();
        $phases = static::mig_run_phases( (array) ( $s['what'] ?? [] ) );
        try {
            while ( static::mig_time_left() > 2 && self::$mig['status'] === 'running' ) {
                $index = (int) ( self::$mig['phase'] ?? 0 );
                if ( ! isset( $phases[ $index ] ) ) {
                    static::mig_finish();
                    break;
                }
                $phase = $phases[ $index ];
                $method = 'mig_phase_' . $phase;
                $done   = call_user_func( [ static::class, $method ] );
                if ( is_wp_error( $done ) ) {
                    $data = (array) $done->get_error_data();
                    static::mig_save();
                    if ( ! empty( $data['retry'] ) ) {
                        // The old site didn't answer: the platform tries again in a while.
                        return $done;
                    }
                    self::$mig['status'] = 'failed';
                    self::$mig['error']  = $done->get_error_message();
                    break;
                }
                if ( $done ) {
                    self::$mig['phase']  = $index + 1;
                    self::$mig['cursor'] = 0;
                }
                static::mig_save();
            }
        } catch ( Throwable $e ) {
            self::$mig['status'] = 'failed';
            self::$mig['error']  = 'The move stopped: ' . mb_substr( wp_strip_all_tags( $e->getMessage() ), 0, 300 );
        } finally {
            if ( QWOO_HAS_SHOP ) {
                foreach ( array_keys( self::$mig_rated ) as $product_id ) {
                    WC_Comments::clear_transients( $product_id );
                }
            }
            // Someone may have pressed Stop meanwhile.
            if ( ( static::mig_state()['status'] ?? '' ) === 'cancelled' && self::$mig['status'] === 'running' ) {
                self::$mig['status'] = 'cancelled';
            }
            static::mig_save();
            delete_transient( $lock );
        }
        return static::mig_public( self::$mig );
    }

    protected static function mig_time_left() {
        return self::$mig_deadline - microtime( true );
    }

    /** Nothing goes out while a file comes in: no emails, no alerts (a store: shop/trait-platform-migration.php adds its own). */
    protected static function mig_quiet() {
        add_filter( 'pre_wp_mail', '__return_false', 999 );
        Qwoo_Owner_Alerts::mute();
    }

    protected static function mig_finish() {
        self::$mig['status']   = 'done';
        self::$mig['finished'] = time();
        // New orders are numbered after the old ones.
        $max = (int) ( self::$mig['max_number'] ?? 0 );
        if ( $max > 0 ) {
            global $wpdb;
            $current = (int) $wpdb->get_var( "SELECT MAX(ID) FROM {$wpdb->posts}" );
            if ( $max >= $current ) {
                // MySQL only (elsewhere the numbers just carry on from the IDs).
                $quiet = $wpdb->suppress_errors( true );
                $wpdb->query( $wpdb->prepare( "ALTER TABLE {$wpdb->posts} AUTO_INCREMENT = %d", $max + 1 ) );
                $wpdb->suppress_errors( $quiet );
            }
        }
        if ( QWOO_HAS_SHOP ) wc_delete_product_transients();
        if ( static::mig_is_package() ) {
            Qwoo_Store_Package::import_mark( 'done' );
            if ( QWOO_HAS_SHOP ) static::package_deals();
            if ( ! empty( self::$mig['package_publish'] ) ) static::package_go_live();
            // Finished: the copy kept for Cancel isn't needed any more.
            Qwoo_Import_Snapshot::drop();
        }
        // The old site's code stops working, and this store forgets it.
        $secret = static::mig_secret( self::$mig );
        if ( $secret !== '' ) {
            Qwoo_Migration::fetch( self::$mig['source']['endpoint'], $secret, 'done' );
        }
        unset( self::$mig['secret'] );
    }

    /* ---------------- helpers ---------------- */

    protected static function mig_ref( $old ) {
        return self::$mig['source']['key'] . ':' . (int) $old;
    }

    /** Asks the old site for the current phase's next page. */
    protected static function mig_fetch( $type, $limit = 0 ) {
        if ( static::mig_is_package() ) {
            return Qwoo_Store_Package::fetch( $type, (int) ( self::$mig['cursor'] ?? 0 ), $limit );
        }
        $secret = static::mig_secret( self::$mig );
        if ( $secret === '' ) {
            return new WP_Error( 'qwoo_migration_code', 'The connection to your old site was lost. Paste a new code to go on.', [ 'status' => 400 ] );
        }
        return Qwoo_Migration::fetch( self::$mig['source']['endpoint'], $secret, $type, (int) ( self::$mig['cursor'] ?? 0 ), $limit );
    }

    protected static function mig_count( $phase, $what ) {
        self::$mig['counts'][ $phase ][ $what ] = (int) ( self::$mig['counts'][ $phase ][ $what ] ?? 0 ) + 1;
        if ( $what !== 'done' ) {
            self::$mig['counts'][ $phase ]['done'] = (int) ( self::$mig['counts'][ $phase ]['done'] ?? 0 ) + 1;
        }
    }

    /** A problem for the owner (the same text once; 200 at most). */
    protected static function mig_problem( $text ) {
        $text = mb_substr( wp_strip_all_tags( (string) $text ), 0, 300 );
        $list = (array) ( self::$mig['problems'] ?? [] );
        if ( count( $list ) < 200 && ! in_array( $text, $list, true ) ) {
            $list[] = $text;
        }
        self::$mig['problems'] = $list;
    }

    protected static function mig_note( $text ) {
        $list = (array) ( self::$mig['notes'] ?? [] );
        if ( ! in_array( $text, $list, true ) ) {
            $list[] = $text;
        }
        self::$mig['notes'] = $list;
    }

    /**
     * Goes through the old site's pages of $type, one item at a time, until
     * the time is up. Returns true when the phase is done (or a WP_Error).
     */
    protected static function mig_pages( $type, $phase, callable $each, $limit = 0 ) {
        while ( static::mig_time_left() > 3 ) {
            $page = static::mig_fetch( $type, $limit );
            if ( is_wp_error( $page ) ) {
                return $page;
            }
            $items = (array) ( $page['items'] ?? [] );
            foreach ( $items as $item ) {
                if ( static::mig_time_left() < 3 ) {
                    return false; // this page again next time, from the cursor
                }
                if ( ! is_array( $item ) || empty( $item['id'] ) ) {
                    continue;
                }
                try {
                    $result = $each( $item );
                    static::mig_count( $phase, $result ?: 'skipped' );
                } catch ( Throwable $e ) {
                    static::mig_count( $phase, 'skipped' );
                    static::mig_problem( sprintf( '%s %d: %s', self::$mig_phases[ $phase ][0], (int) $item['id'], $e->getMessage() ) );
                }
                self::$mig['cursor'] = (int) $item['id'];
            }
            static::mig_save();
            if ( empty( $page['next'] ) ) {
                return true;
            }
            self::$mig['cursor'] = (int) $page['next'];
        }
        return false;
    }

    /** A post (of $types) brought in from the old ID, or 0. */
    protected static function mig_post( $types, $old ) {
        global $wpdb;
        $types = (array) $types;
        $ref   = static::mig_ref( $old );
        $key   = 'p:' . implode( ',', $types ) . ':' . $ref;
        if ( ! isset( self::$mig_cache[ $key ] ) ) {
            $in = implode( ',', array_fill( 0, count( $types ), '%s' ) );
            self::$mig_cache[ $key ] = (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT p.ID FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id
                 WHERE m.meta_key = %s AND m.meta_value = %s AND p.post_type IN ($in) AND p.post_status <> 'trash' LIMIT 1",
                array_merge( [ Qwoo_Migration::META, $ref ], $types )
            ) );
        }
        return self::$mig_cache[ $key ];
    }

    protected static function mig_term( $taxonomy, $old ) {
        global $wpdb;
        if ( ! $old ) {
            return 0;
        }
        $ref = static::mig_ref( $old );
        $key = 't:' . $taxonomy . ':' . $ref;
        if ( ! isset( self::$mig_cache[ $key ] ) ) {
            self::$mig_cache[ $key ] = (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT m.term_id FROM {$wpdb->termmeta} m JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = m.term_id
                 WHERE m.meta_key = %s AND m.meta_value = %s AND tt.taxonomy = %s LIMIT 1",
                Qwoo_Migration::META, $ref, $taxonomy
            ) );
        }
        return self::$mig_cache[ $key ];
    }

    /** The path of an old address, relative to the old site's home ('' when it isn't on it). */
    protected static function mig_old_path( $link ) {
        $link = (string) $link;
        if ( $link === '' ) {
            return '';
        }
        $home = (string) wp_parse_url( (string) ( self::$mig['summary']['site']['url'] ?? '' ), PHP_URL_PATH );
        $path = rawurldecode( (string) wp_parse_url( $link, PHP_URL_PATH ) );
        $home = trim( $home, '/' );
        $path = trim( $path, '/' );
        if ( $home !== '' ) {
            if ( strpos( $path . '/', $home . '/' ) !== 0 ) {
                return '';
            }
            $path = trim( substr( $path, strlen( $home ) ), '/' );
        }
        return mb_substr( $path, 0, 400 );
    }

    /** Remembers an old address when it differs from the storefront's ($new without slashes). */
    protected static function mig_remember_path( $kind, $id, $link, $new ) {
        $old    = static::mig_old_path( $link );
        $update = $kind === 'term' ? 'update_term_meta' : 'update_post_meta';
        $delete = $kind === 'term' ? 'delete_term_meta' : 'delete_post_meta';
        if ( $old !== '' && $old !== rawurldecode( $new ) ) {
            $update( $id, Qwoo_Migration::OLD_PATH, $old );
        } else {
            $delete( $id, Qwoo_Migration::OLD_PATH );
        }
    }

    /** The SEO fields from Yoast / Rank Math, as this store keeps them. */
    protected static function mig_seo( $id, $kind, $seo ) {
        $seo = is_array( $seo ) ? $seo : [];
        $c   = [
            'title'       => mb_substr( sanitize_text_field( (string) ( $seo['title'] ?? '' ) ), 0, Qwoo_Seo::MAX_TITLE ),
            'description' => mb_substr( sanitize_text_field( (string) ( $seo['description'] ?? '' ) ), 0, Qwoo_Seo::MAX_DESCRIPTION ),
            'image_id'    => ! empty( $seo['image'] ) ? static::mig_image( $seo['image'] ) : 0,
            'keyphrase'   => mb_substr( sanitize_text_field( (string) ( $seo['keyphrase'] ?? '' ) ), 0, 100 ),
            'noindex'     => ! empty( $seo['noindex'] ),
        ];
        if ( $c['title'] === '' && $c['description'] === '' && $c['keyphrase'] === '' && ! $c['noindex'] && ! $c['image_id'] ) {
            return;
        }
        Qwoo_Seo::save( (int) $id, $kind, $c );
    }

    /**
     * An image from the old site, in this store's media (once per address;
     * resized and cleaned like an upload). Returns its ID, or 0.
     */
    protected static function mig_image( $img ) {
        global $wpdb;
        if ( static::mig_is_package() ) {
            if ( is_string( $img ) && preg_match( '/^qwoo-pkg:(\d{1,12})$/', $img, $m ) ) {
                $img = [ 'id' => (int) $m[1], 'package' => 1 ];
            }
            return is_array( $img ) && ! empty( $img['package'] ) ? static::mig_package_media( $img ) : 0;
        }
        $url = is_array( $img ) ? (string) ( $img['url'] ?? '' ) : (string) $img;
        $url = esc_url_raw( $url, [ 'https', 'http' ] );
        if ( $url === '' ) {
            return 0;
        }
        $hash = md5( $url );
        $key  = 'img:' . $hash;
        if ( isset( self::$mig_cache[ $key ] ) ) {
            return self::$mig_cache[ $key ];
        }
        $id = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT m.post_id FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = %s AND m.meta_value = %s AND p.post_type = 'attachment' LIMIT 1",
            Qwoo_Migration::SRC_META, $hash
        ) );
        if ( ! $id ) {
            if ( strpos( $url, 'https://' ) !== 0 && ! Qwoo_Migration::allow_local() ) {
                static::mig_problem( 'An image wasn\'t copied because its address isn\'t https: ' . $url );
                return self::$mig_cache[ $key ] = 0;
            }
            $resp = Qwoo_Migration::http( 'GET', $url, [ 'timeout' => 30, 'limit_response_size' => self::MAX_IMAGE_BYTES + 1, 'redirection' => 2 ] );
            $code = is_wp_error( $resp ) ? 0 : (int) wp_remote_retrieve_response_code( $resp );
            $body = $code === 200 ? (string) wp_remote_retrieve_body( $resp ) : '';
            if ( $body === '' ) {
                static::mig_problem( 'An image couldn\'t be downloaded (' . ( is_wp_error( $resp ) ? $resp->get_error_message() : 'HTTP ' . $code ) . '): ' . $url );
                return self::$mig_cache[ $key ] = 0;
            }
            $name   = rawurldecode( pathinfo( (string) wp_parse_url( $url, PHP_URL_PATH ), PATHINFO_FILENAME ) );
            $upload = static::action_image_upload( [ 'data' => base64_encode( $body ), 'name' => $name ] );
            unset( $body );
            if ( is_wp_error( $upload ) ) {
                static::mig_problem( 'An image wasn\'t copied (' . $upload->get_error_message() . '): ' . $url );
                return self::$mig_cache[ $key ] = 0;
            }
            $id = (int) $upload['id'];
            update_post_meta( $id, Qwoo_Migration::SRC_META, $hash );
        }
        if ( is_array( $img ) ) {
            $alt = sanitize_text_field( (string) ( $img['alt'] ?? '' ) );
            if ( $alt !== '' ) {
                update_post_meta( $id, '_wp_attachment_image_alt', mb_substr( $alt, 0, 300 ) );
            }
            $title = sanitize_text_field( (string) ( $img['title'] ?? '' ) );
            if ( $title !== '' && get_the_title( $id ) !== $title ) {
                wp_update_post( [ 'ID' => $id, 'post_title' => mb_substr( $title, 0, 200 ) ] );
            }
        }
        return self::$mig_cache[ $key ] = $id;
    }

    protected static function mig_text( $value, $max = 200 ) {
        return mb_substr( sanitize_text_field( is_scalar( $value ) ? (string) $value : '' ), 0, $max );
    }

    /* ---------------- settings ---------------- */

    /** The general options a file may set here (a store's list is longer). */
    protected static function mig_setting_names(): array {
        return Qwoo_Store_Package::SETTINGS;
    }

    /** Shipping and taxes: only a store has them. */
    protected static function mig_shop_settings( array $data ) {}

    protected static function mig_phase_settings() {
        $data = static::mig_fetch( 'settings' );
        if ( is_wp_error( $data ) ) {
            return $data;
        }

        // WooCommerce's options (the same list as the Mover's).
        $old_currency = qwoo_currency();
        foreach ( (array) ( $data['options'] ?? [] ) as $name => $value ) {
            if ( ! in_array( $name, static::mig_setting_names(), true ) ) {
                continue;
            }
            if ( is_array( $value ) ) {
                $value = array_values( array_filter( array_map( static fn( $v ) => strtoupper( preg_replace( '/[^A-Za-z0-9:_-]/', '', (string) $v ) ), $value ) ) );
            } else {
                $value = sanitize_text_field( (string) $value );
            }
            update_option( $name, $value );
        }
        if ( qwoo_currency() !== $old_currency ) {
            static::mig_note( 'Your store\'s currency is now ' . qwoo_currency() . ( static::mig_is_package() ? ', like the file\'s store.' : ', like your old store.' ) );
        }

        static::mig_shop_settings( (array) $data );
        if ( static::mig_is_package() && is_array( $data['qwoo'] ?? null ) ) {
            static::mig_package_settings( $data['qwoo'] );
        }
        static::mig_count( 'settings', 'updated' );
        return true;
    }

    /* ---------------- what's already here, categories, blog ---------------- */

    protected static function mig_phase_remove() {
        $ids = array_values( (array) ( self::$mig['remove_ids'] ?? [] ) );
        $pos = (int) ( self::$mig['cursor'] ?? 0 );
        while ( $pos < count( $ids ) && static::mig_time_left() > 3 ) {
            $id   = (int) $ids[ $pos ];
            $type = get_post_type( $id );
            $product = QWOO_HAS_SHOP && $type === 'product' ? wc_get_product( $id ) : null;
            if ( $product && ( static::mig_is_package() || ! $product->get_meta( Qwoo_Migration::META ) ) ) {
                $product->delete( false ); // to the trash
                static::mig_count( 'remove', 'updated' );
            } elseif ( static::mig_is_package() && in_array( $type, [ 'post', 'shop_coupon' ], true ) && wp_trash_post( $id ) ) {
                static::mig_count( 'remove', 'updated' );
            } else {
                static::mig_count( 'remove', 'skipped' );
            }
            $pos++;
            self::$mig['cursor'] = $pos;
        }
        return $pos >= count( $ids );
    }

    /**
     * A term from the old site: updated when it came in before, else one with
     * the same slug is used, else it's added. Returns its ID here, or 0.
     */
    protected static function mig_term_item( $taxonomy, array $t, $with_extras = true ) {
        if ( static::mig_is_package() ) $t = static::mig_lang_item( 'term', $t );
        $old  = (int) ( $t['id'] ?? 0 );
        $name = trim( wp_specialchars_decode( static::mig_text( $t['name'] ?? '', 200 ), ENT_QUOTES ) );
        if ( ! $old || $name === '' ) {
            return 0;
        }
        $slug = sanitize_title( rawurldecode( (string) ( $t['slug'] ?? '' ) ) ) ?: sanitize_title( $name );
        $args = [ 'slug' => $slug, 'description' => wp_kses_post( (string) ( $t['description'] ?? '' ) ) ];
        $id   = static::mig_term( $taxonomy, $old );
        if ( ! $id && $taxonomy === 'category' && ! empty( $t['default'] ) ) {
            $id = (int) get_option( 'default_category' );
        }
        if ( ! $id ) {
            $same = get_term_by( 'slug', $slug, $taxonomy );
            $id   = $same ? (int) $same->term_id : 0;
        }
        if ( $id && get_term( $id, $taxonomy ) ) {
            $result = wp_update_term( $id, $taxonomy, [ 'name' => $name ] + $args );
            $state  = 'updated';
        } else {
            $result = wp_insert_term( $name, $taxonomy, $args );
            $state  = 'created';
            if ( is_wp_error( $result ) && $result->get_error_code() === 'term_exists' ) {
                $result = [ 'term_id' => (int) $result->get_error_data() ];
                $state  = 'updated';
            }
        }
        if ( is_wp_error( $result ) ) {
            throw new RuntimeException( $result->get_error_message() );
        }
        $id = (int) $result['term_id'];
        update_term_meta( $id, Qwoo_Migration::META, static::mig_ref( $old ) );
        self::$mig_cache[ 't:' . $taxonomy . ':' . static::mig_ref( $old ) ] = $id;
        if ( $with_extras ) {
            update_term_meta( $id, '_qwoo_mig_parent', (int) ( $t['parent'] ?? 0 ) );
            if ( isset( $t['order'] ) ) {
                update_term_meta( $id, 'order', (int) $t['order'] );
            }
            if ( $taxonomy === 'product_cat' && ! empty( $t['image'] ) ) {
                $image = static::mig_image( $t['image'] );
                if ( $image ) {
                    update_term_meta( $id, 'thumbnail_id', $image );
                }
            }
            $term = get_term( $id, $taxonomy );
            if ( $taxonomy === 'product_cat' ) {
                static::mig_remember_path( 'term', $id, $t['link'] ?? '', 'product-category/' . $term->slug );
                static::mig_seo( $id, 'term', $t['seo'] ?? [] );
                if ( static::mig_is_package() && class_exists( 'Qwoo_Product_Fields' ) ) Qwoo_Product_Fields::save_category( (int) $id, $t['custom_fields'] ?? [] );
            } elseif ( $taxonomy === 'category' ) {
                static::mig_remember_path( 'term', $id, $t['link'] ?? '', 'blog/category/' . $term->slug );
                if ( static::mig_is_package() ) static::mig_seo( $id, 'term', $t['seo'] ?? [] );
            }
            if ( in_array( $taxonomy, [ 'product_cat', 'product_tag', 'category' ], true ) ) {
                self::mig_save_i18n( 'term', $id, $t['i18n'] ?? [], true );
            }
        }
        self::$mig_last_state = $state;
        return $id;
    }

    /** Categories and tags, page by page; at the end every category gets its parent. */
    protected static function mig_terms_phase( $type, $taxonomy ) {
        $done = static::mig_pages( $type, $type, static function ( $t ) use ( $taxonomy ) {
            return static::mig_term_item( $taxonomy, $t ) ? self::$mig_last_state : 'skipped';
        } );
        if ( $done === true && is_taxonomy_hierarchical( $taxonomy ) ) {
            global $wpdb;
            $rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT m.term_id, m.meta_value FROM {$wpdb->termmeta} m JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = m.term_id WHERE m.meta_key = '_qwoo_mig_parent' AND tt.taxonomy = %s",
                $taxonomy
            ) );
            foreach ( $rows as $row ) {
                $parent = (int) $row->meta_value ? static::mig_term( $taxonomy, (int) $row->meta_value ) : 0;
                $term   = get_term( (int) $row->term_id, $taxonomy );
                if ( $term && (int) $term->parent !== $parent && $parent !== (int) $row->term_id ) {
                    wp_update_term( (int) $row->term_id, $taxonomy, [ 'parent' => $parent ] );
                }
            }
        }
        return $done;
    }

    protected static function mig_phase_post_categories() {
        return static::mig_terms_phase( 'post_categories', 'category' );
    }

    protected static function mig_phase_posts() {
        return static::mig_pages( 'posts', 'posts', [ static::class, 'mig_post_item' ], 10 );
    }

    /** Images in a post's text come into this store's media (the text keeps only those). */
    protected static function mig_content_images( $html ) {
        $html = (string) $html;
        // Downloaded first, then swapped in (no downloads from inside a regex callback).
        $ids = [];
        if ( preg_match_all( '#<img\b[^>]*\ssrc=["\']([^"\']+)["\']#i', $html, $all ) ) {
            foreach ( array_slice( array_unique( $all[1] ), 0, 40 ) as $src ) {
                $ids[ $src ] = static::mig_image( html_entity_decode( $src ) );
            }
        }
        return preg_replace_callback( '#<img\b[^>]*>#i', static function ( $m ) use ( $ids ) {
            if ( ! preg_match( '#\ssrc=["\']([^"\']+)["\']#i', $m[0], $src ) ) {
                return '';
            }
            $id = (int) ( $ids[ $src[1] ] ?? 0 );
            if ( ! $id ) {
                return '';
            }
            $alt = preg_match( '#\salt=["\']([^"\']*)["\']#i', $m[0], $a ) ? $a[1] : '';
            $img = wp_get_attachment_image_src( $id, 'large' );
            return $img ? sprintf( '<img src="%s" alt="%s" width="%d" height="%d">', esc_url( $img[0] ), esc_attr( html_entity_decode( $alt ) ), (int) $img[1], (int) $img[2] ) : '';
        }, $html );
    }

    protected static function mig_post_item( array $p ) {
        if ( static::mig_is_package() ) $p = static::mig_lang_item( 'post', $p );
        $title = trim( wp_specialchars_decode( static::mig_text( $p['title'] ?? '', 200 ), ENT_QUOTES ) );
        if ( $title === '' ) {
            return 'skipped';
        }
        $id      = static::mig_post( [ 'post' ], $p['id'] );
        $status  = in_array( $p['status'] ?? '', [ 'publish', 'future' ], true ) ? $p['status'] : 'draft';
        $content = Qwoo_Blog::clean_content( static::mig_content_images( (string) ( $p['content'] ?? '' ) ) );
        $cats    = array_values( array_filter( array_map( static fn( $old ) => static::mig_term( 'category', (int) $old ), (array) ( $p['categories'] ?? [] ) ) ) );
        $gmt     = preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) ( $p['date_gmt'] ?? '' ) ) && $p['date_gmt'] !== '0000-00-00 00:00:00' ? $p['date_gmt'] : '';
        $admins  = get_users( [ 'role' => 'administrator', 'number' => 1, 'orderby' => 'ID', 'fields' => 'ID' ] );
        $data    = [
            'post_type'     => 'post',
            'post_title'    => $title,
            'post_name'     => sanitize_title( rawurldecode( (string) ( $p['slug'] ?? '' ) ) ) ?: sanitize_title( $title ),
            'post_status'   => $status,
            'post_content'  => $content,
            'post_excerpt'  => mb_substr( sanitize_textarea_field( (string) ( $p['excerpt'] ?? '' ) ), 0, 300 ),
            'post_category' => $cats ?: [ (int) get_option( 'default_category' ) ],
            'post_author'   => (int) ( $admins[0] ?? 0 ),
        ];
        if ( $gmt !== '' ) {
            $data['post_date_gmt'] = $gmt;
            $data['post_date']     = get_date_from_gmt( $gmt );
            $data['edit_date']     = true;
        }
        if ( $id ) {
            $data['ID'] = $id;
            $result     = wp_update_post( wp_slash( $data ), true );
            $state      = 'updated';
        } else {
            $result = wp_insert_post( wp_slash( $data ), true );
            $state  = 'created';
        }
        if ( is_wp_error( $result ) ) {
            throw new RuntimeException( $result->get_error_message() );
        }
        $id = (int) $result;
        update_post_meta( $id, Qwoo_Migration::META, static::mig_ref( $p['id'] ) );
        $cover = ! empty( $p['image'] ) ? static::mig_image( $p['image'] ) : 0;
        $cover ? set_post_thumbnail( $id, $cover ) : delete_post_thumbnail( $id );
        static::mig_remember_path( 'post', $id, $p['link'] ?? '', 'blog/' . get_post_field( 'post_name', $id ) );
        static::mig_seo( $id, 'post', $p['seo'] ?? [] );
        self::mig_save_i18n( 'post', $id, $p['i18n'] ?? [] );
        return $state;
    }
}
