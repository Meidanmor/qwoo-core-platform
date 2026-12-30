<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Store export / import files ("Copy your store" in the dashboard's Settings).
 *
 * An export is one .zip the owner downloads and can bring into another store
 * (or keep as a copy). It holds the chosen parts:
 *   builder   Store builder: pages, menus, header & footer, branding, layouts,
 *             the extra languages' copies, saved section templates
 *   products  products (photos and videos, options, SEO, translations),
 *             product categories, tags and shared options
 *   blog      posts and blog categories
 *   coupons   discount codes (without who used them)
 *   settings  currency, units, shipping zones, taxes, reviews, SEO and
 *             language settings, Sell online, products with no price,
 *             gift card rules, Inbox settings and saved answers
 *   appointments  Appointments: hours, days off, rules, team (without their
 *             calendar connections) and services (no bookings)
 *   marketing store emails and their look, email designer blocks, automations
 *             with their emails, draft marketing emails, own events, audiences
 * Never: the store's name or addresses, payment keys, customers, orders,
 * bookings, subscribers, reviews (all customers' data), sending addresses,
 * webhooks, tracking codes or the owner's account.
 *
 * Inside the zip:
 *   manifest.json            { format, app, made, source, parts, counts, index }
 *   builder.json, settings.json, attributes.json
 *   data/{type}/{n}.json     items in the Openly Mover's shape (the import
 *                            runs through the same importer as a move), in
 *                            ID order: index[type] = [ { file, first, last } ]
 *   media.json               { id: { file, mime, name, alt, title } }
 *   media/{id}.{ext}         the photos and videos (as uploaded)
 *
 * Exports are built in steps (export_step(), ~20s each; the dashboard keeps
 * calling it: no cron) in a staging folder, zipped at the end, and handed
 * out in chunks through the platform (the store's own address is never
 * shown). Uploads come the same way, in chunks. Files live in
 * uploads/qwoo-package/ (closed to the web) and are removed after KEEP.
 *
 * This is the part a website without a store has too. Products, discount codes, shipping, taxes and
 * courses are in shop/class-store-package-shop.php. A website takes a store's file as well: only the
 * parts it knows come in (inspect).
 */
class Qwoo_Store_Package_Base {

    const FORMAT        = 1;
    const EXPORT_OPTION = 'qwoo_package_export';
    const IMPORT_OPTION = 'qwoo_package_import';
    const DIR           = 'qwoo-package';
    const CHUNK         = 5242880;      // 5 MB per download / upload piece
    const MAX_FILE      = 1073741824;   // 1 GB
    const MAX_MEDIA     = 20971520;     // 20 MB a file (the upload limits are lower)
    const PAGE          = 50;
    const KEEP          = 6 * HOUR_IN_SECONDS;
    const SECONDS       = 20;

    /** What this site can put in a file and take from one. A store has more (shop/class-store-package-shop.php). */
    const PARTS = [ 'builder', 'blog', 'settings', 'appointments', 'marketing' ];

    /** General options that come along (country and how prices are written: a booking can have a price). */
    const SETTINGS = [
        'woocommerce_default_country', 'woocommerce_currency', 'woocommerce_currency_pos', 'qwoo_currency_show', 'woocommerce_price_thousand_sep',
        'woocommerce_price_decimal_sep', 'woocommerce_price_num_decimals',
    ];

    /** Export steps per part, in order (settings first: the import needs the languages before the rest). */
    const STEPS = [
        'settings'     => [ 'settings' ],
        'blog'         => [ 'post_categories', 'posts' ],
        'appointments' => [ 'appointments' ],
        'marketing'    => [ 'marketing' ],
        'builder'      => [ 'builder' ],
    ];

    const LABELS = [
        'settings'        => 'Store settings',
        'attributes'      => 'Product options',
        'product_cat'     => 'Product categories',
        'product_tag'     => 'Product tags',
        'products'        => 'Products',
        'coupons'         => 'Discount codes',
        'post_categories' => 'Blog categories',
        'posts'           => 'Blog posts',
        'builder'         => 'Store builder',
        'appointments'    => 'Appointments',
        'marketing'       => 'Emails and marketing',
        'courses'         => 'Courses',
        'media'           => 'Photos and videos',
        'zip'             => 'Making the file',
    ];

    const POST_STATUSES    = [ 'publish', 'draft', 'pending', 'private', 'future' ];

    /** @var array The export's state while a step works. */
    protected static $ex = [];
    protected static $deadline = 0.0;

    /* ================================================================
       Files
       ================================================================ */

    /** The private folder (made on first use, closed to the web). */
    public static function dir() {
        $dir = wp_upload_dir( null, false )['basedir'] . '/' . self::DIR;
        if ( ! is_dir( $dir ) ) {
            wp_mkdir_p( $dir );
        }
        if ( ! file_exists( $dir . '/index.php' ) ) {
            file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" );
        }
        if ( ! file_exists( $dir . '/.htaccess' ) ) {
            file_put_contents( $dir . '/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n" );
        }
        return $dir;
    }

    protected static function valid_id( $id ) {
        return is_string( $id ) && preg_match( '/^[a-f0-9]{24}$/', $id );
    }

    protected static function rmdir_all( $dir ) {
        if ( ! is_dir( $dir ) ) return;
        $items = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
        foreach ( $items as $item ) {
            $item->isDir() ? @rmdir( $item->getPathname() ) : @unlink( $item->getPathname() );
        }
        @rmdir( $dir );
    }

    /** Removes old files (older than KEEP) that no running export or import uses. */
    public static function cleanup() {
        $dir    = static::dir();
        $export = (string) ( static::export_state()['id'] ?? '' );
        $import = (string) ( static::import_state()['id'] ?? '' );
        foreach ( (array) glob( $dir . '/*-*' ) as $path ) {
            $name = basename( (string) $path );
            if ( ! preg_match( '/^(ex|in)-([a-f0-9]{24})(\.zip)?$/', $name, $m ) ) continue;
            $age = time() - (int) @filemtime( $path );
            // The current import's file stays while it's used; the current export's for KEEP.
            $importing = ( static::import_state()['status'] ?? '' ) === 'importing';
            if ( ( $m[1] === 'in' && $m[2] === $import && ( $importing || $age < self::KEEP ) ) || ( $m[1] === 'ex' && $m[2] === $export && $age < self::KEEP ) ) {
                continue;
            }
            is_dir( $path ) ? static::rmdir_all( $path ) : @unlink( $path );
            if ( $m[1] === 'in' && $m[2] === $import ) delete_option( self::IMPORT_OPTION );
        }
    }

    /* ================================================================
       Export
       ================================================================ */

    public static function export_state() {
        $s = get_option( self::EXPORT_OPTION, [] );
        return is_array( $s ) ? $s : [];
    }

    protected static function export_save() {
        self::$ex['updated'] = time();
        update_option( self::EXPORT_OPTION, self::$ex, false );
    }

    protected static function export_steps( array $parts ) {
        $steps = [];
        foreach ( static::STEPS as $part => $list ) {
            if ( in_array( $part, $parts, true ) ) {
                $steps = array_merge( $steps, $list );
            }
        }
        return array_merge( $steps, [ 'media', 'zip' ] );
    }

    /** What the dashboard sees. */
    public static function export_public( ?array $s = null ) {
        $s = $s ?? static::export_state();
        if ( empty( $s['id'] ) ) {
            return [ 'status' => 'none' ];
        }
        $steps = static::export_steps( (array) $s['parts'] );
        $i     = min( (int) ( $s['step'] ?? 0 ), count( $steps ) - 1 );
        $ready = ( $s['status'] ?? '' ) === 'ready' && is_file( static::dir() . '/ex-' . $s['id'] . '.zip' );
        return [
            'status'   => $ready ? 'ready' : ( ( $s['status'] ?? '' ) === 'ready' ? 'none' : (string) $s['status'] ), // building | ready | failed
            'parts'    => array_values( (array) $s['parts'] ),
            'counts'   => (object) ( $s['counts'] ?? [] ),
            'step'     => self::LABELS[ $steps[ $i ] ] ?? '',
            'progress' => $ready ? 100 : (int) floor( 100 * $i / max( 1, count( $steps ) ) ),
            'size'     => (int) ( $s['size'] ?? 0 ),
            'chunks'   => (int) ceil( (int) ( $s['size'] ?? 0 ) / self::CHUNK ),
            'started'  => (int) ( $s['started'] ?? 0 ),
            'finished' => (int) ( $s['finished'] ?? 0 ),
            'error'    => (string) ( $s['error'] ?? '' ),
        ];
    }

    /** Starts a new export of $parts (a running one is answered as it is). */
    public static function export_start( array $parts ) {
        $parts = array_values( array_intersect( static::PARTS, array_map( 'strval', $parts ) ) );
        if ( ! $parts ) {
            return new WP_Error( 'qwoo_package_parts', 'Choose what to put in the file.', [ 'status' => 400 ] );
        }
        $s = static::export_state();
        if ( ( $s['status'] ?? '' ) === 'building' && time() - (int) ( $s['updated'] ?? 0 ) < 10 * MINUTE_IN_SECONDS ) {
            return static::export_public( $s );
        }
        static::export_discard();
        if ( ! class_exists( 'ZipArchive' ) ) {
            return new WP_Error( 'qwoo_package_zip', 'This server can\'t make zip files. Contact support.', [ 'status' => 500 ] );
        }
        $id = bin2hex( random_bytes( 12 ) );
        wp_mkdir_p( static::dir() . '/ex-' . $id . '/data' );
        self::$ex = [
            'id'       => $id,
            'parts'    => $parts,
            'status'   => 'building',
            'step'     => 0,
            'cursor'   => 0,
            'counts'   => [],
            'index'    => [],
            'media'    => [],
            'media_at' => 0,
            'meta'     => [],
            'started'  => time(),
            'finished' => 0,
            'size'     => 0,
            'error'    => '',
        ];
        static::export_save();
        return static::export_public( self::$ex );
    }

    /** Works for about SECONDS, then says how far the export is. */
    public static function export_step() {
        $s = static::export_state();
        if ( ( $s['status'] ?? '' ) !== 'building' ) {
            return static::export_public( $s );
        }
        $lock = 'qwoo_package_export_lock';
        if ( get_transient( $lock ) ) {
            return static::export_public( $s ) + [ 'busy' => true ];
        }
        set_transient( $lock, 1, 3 * MINUTE_IN_SECONDS );
        if ( function_exists( 'set_time_limit' ) ) {
            @set_time_limit( 180 );
        }
        wp_raise_memory_limit( 'admin' );
        self::$ex       = $s;
        self::$deadline = microtime( true ) + self::SECONDS;
        $steps          = static::export_steps( (array) $s['parts'] );
        try {
            while ( static::time_left() > 3 && isset( $steps[ (int) self::$ex['step'] ] ) ) {
                $method = 'ex_' . $steps[ (int) self::$ex['step'] ];
                if ( static::$method() ) {
                    self::$ex['step']++;
                    self::$ex['cursor'] = 0;
                }
                static::export_save();
            }
            if ( ! isset( $steps[ (int) self::$ex['step'] ] ) ) {
                self::$ex['status']   = 'ready';
                self::$ex['finished'] = time();
            }
        } catch ( Throwable $e ) {
            self::$ex['status'] = 'failed';
            self::$ex['error']  = 'The file couldn\'t be made: ' . mb_substr( wp_strip_all_tags( $e->getMessage() ), 0, 300 );
            static::rmdir_all( static::dir() . '/ex-' . self::$ex['id'] );
        } finally {
            static::export_save();
            delete_transient( $lock );
        }
        return static::export_public( self::$ex );
    }

    /** One piece of the finished file ($bytes long, at most CHUNK): { index, data (base64), size, done }. */
    public static function export_chunk( $index, $bytes = self::CHUNK ) {
        $bytes = max( 262144, min( self::CHUNK, (int) $bytes ) );
        $s    = static::export_state();
        $path = ! empty( $s['id'] ) ? static::dir() . '/ex-' . $s['id'] . '.zip' : '';
        if ( ( $s['status'] ?? '' ) !== 'ready' || $path === '' || ! is_file( $path ) ) {
            return new WP_Error( 'qwoo_package_gone', 'The file is gone. Make it again.', [ 'status' => 404 ] );
        }
        $size   = (int) filesize( $path );
        $offset = max( 0, (int) $index ) * $bytes;
        if ( $offset >= $size ) {
            return new WP_Error( 'qwoo_package_range', 'That part of the file doesn\'t exist.', [ 'status' => 416 ] );
        }
        $fh = fopen( $path, 'rb' );
        fseek( $fh, $offset );
        $data = (string) fread( $fh, $bytes );
        fclose( $fh );
        return [ 'index' => (int) $index, 'data' => base64_encode( $data ), 'size' => $size, 'done' => $offset + strlen( $data ) >= $size ];
    }

    public static function export_discard() {
        $s = static::export_state();
        if ( ! empty( $s['id'] ) && static::valid_id( $s['id'] ) ) {
            static::rmdir_all( static::dir() . '/ex-' . $s['id'] );
            @unlink( static::dir() . '/ex-' . $s['id'] . '.zip' );
        }
        delete_option( self::EXPORT_OPTION );
        return [ 'status' => 'none' ];
    }

    protected static function time_left() {
        return self::$deadline - microtime( true );
    }

    /* ---------------- writing ---------------- */

    protected static function staging() {
        return static::dir() . '/ex-' . self::$ex['id'];
    }

    protected static function put( $rel, $data ) {
        $path = static::staging() . '/' . $rel;
        wp_mkdir_p( dirname( $path ) );
        if ( file_put_contents( $path, wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) === false ) {
            throw new RuntimeException( 'The server\'s disk may be full.' );
        }
    }

    /** One page of items of $type (sorted by ID). */
    protected static function put_page( $type, array $items ) {
        if ( ! $items ) return;
        $n    = count( (array) ( self::$ex['index'][ $type ] ?? [] ) ) + 1;
        $file = sprintf( 'data/%s/%04d.json', $type, $n );
        static::put( $file, $items );
        self::$ex['index'][ $type ][] = [ 'file' => $file, 'first' => (int) $items[0]['id'], 'last' => (int) end( $items )['id'] ];
        self::$ex['counts'][ $type ]  = (int) ( self::$ex['counts'][ $type ] ?? 0 ) + count( $items );
    }

    /** Goes through IDs page by page ($ids( $after, $limit ), $item( $id ) → array|null). True when done. */
    protected static function paged( $type, callable $ids, callable $item, $limit = self::PAGE ) {
        while ( static::time_left() > 3 ) {
            $list  = $ids( (int) self::$ex['cursor'], $limit );
            $items = [];
            foreach ( $list as $id ) {
                $one = $item( (int) $id );
                if ( $one ) $items[] = $one;
            }
            static::put_page( $type, $items );
            if ( $list ) self::$ex['cursor'] = (int) end( $list );
            if ( count( $list ) < $limit ) return true;
            static::export_save();
        }
        return false;
    }

    /** A media file to bring along: its reference in the data ({ id, package, alt, title }), or null. */
    protected static function image( $id ) {
        $id = (int) $id;
        if ( ! $id || get_post_type( $id ) !== 'attachment' || ! get_attached_file( $id ) ) {
            return null;
        }
        self::$ex['media'][ $id ] = true;
        return [ 'id' => $id, 'package' => 1, 'alt' => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ), 'title' => get_the_title( $id ) ];
    }

    protected static function post_ids( $type, array $statuses, $after, $limit ) {
        global $wpdb;
        $in = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
        return array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status IN ($in) AND ID > %d ORDER BY ID ASC LIMIT %d",
            array_merge( [ $type ], $statuses, [ $after, $limit ] )
        ) ) );
    }

    protected static function term_ids( $taxonomy, $after, $limit ) {
        global $wpdb;
        return array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
            "SELECT t.term_id FROM {$wpdb->terms} t JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id WHERE tt.taxonomy = %s AND t.term_id > %d ORDER BY t.term_id ASC LIMIT %d",
            $taxonomy, $after, $limit
        ) ) );
    }

    /** This store's own SEO fields, in the importer's shape. */
    protected static function seo( $id, $kind ) {
        $c = Qwoo_Seo::custom( (int) $id, $kind );
        $out = array_filter( [
            'title'       => (string) ( $c['title'] ?? '' ),
            'description' => (string) ( $c['description'] ?? '' ),
            'keyphrase'   => (string) ( $c['keyphrase'] ?? '' ),
            'noindex'     => ! empty( $c['noindex'] ),
        ] );
        $image = ! empty( $c['image_id'] ) ? static::image( $c['image_id'] ) : null;
        if ( $image ) $out['image'] = $image;
        return $out;
    }

    /** Images in a text: their addresses become references to the file's media ("qwoo-pkg:ID"). */
    protected static function text_images( $html ) {
        return preg_replace_callback( '#(<img\b[^>]*\ssrc=["\'])([^"\']+)(["\'])#i', static function ( $m ) {
            $url = html_entity_decode( $m[2] );
            $id  = attachment_url_to_postid( $url ) ?: attachment_url_to_postid( preg_replace( '/-\d+x\d+(?=\.[a-z0-9]+$)/i', '', $url ) );
            return $id && static::image( $id ) ? $m[1] . 'qwoo-pkg:' . (int) $id . $m[3] : $m[0];
        }, (string) $html );
    }

    /* ---------------- steps ---------------- */

    /** Shipping and taxes for settings.json: only a store has them. */
    protected static function ex_shop_settings(): array {
        return [];
    }

    protected static function ex_settings() {
        $options = [];
        foreach ( static::SETTINGS as $name ) {
            $value = get_option( $name, null );
            if ( $value !== null ) $options[ $name ] = $value;
        }
        $seo = Qwoo_Seo::settings();
        $qwoo = class_exists( 'Qwoo_Reviews' ) ? [ 'reviews' => Qwoo_Reviews::settings() ] : [];
        $qwoo += [
            // Not Google's verification code: that belongs to this store's address.
            'seo'       => [
                'title_pattern'    => (string) $seo['title_pattern'],
                'home_title'       => (string) $seo['home_title'],
                'home_description' => (string) $seo['home_description'],
                'image'            => ! empty( $seo['image_id'] ) ? static::image( $seo['image_id'] ) : null,
            ],
            'language'  => Qwoo_Store_Language::get(),
            'languages' => Qwoo_Store_Language::extra_settings(),
        ];
        // The store's time zone by name (booking times, gift card send times, "today" numbers). Imported only where
        // the other store has none yet, so a template never moves a new store's own zone.
        $tz = (string) get_option( 'timezone_string' );
        if ( $tz !== '' && $tz !== 'UTC' ) $qwoo['timezone'] = $tz;
        if ( class_exists( 'Qwoo_Shop_Mode' ) ) $qwoo['shop_mode'] = Qwoo_Shop_Mode::settings();
        if ( class_exists( 'Qwoo_Zero_Price' ) ) $qwoo['zero_price'] = Qwoo_Zero_Price::settings();
        // Settings → Accessibility (the tool, the coordinator, the statement's own texts).
        if ( class_exists( 'Qwoo_Accessibility' ) ) $qwoo['accessibility'] = Qwoo_Accessibility::settings();
        if ( class_exists( 'Qwoo_Gift_Cards' ) ) $qwoo['giftcard_rules'] = Qwoo_Gift_Cards::rules();
        // Cashback settings (never the customers' balances).
        if ( class_exists( 'Qwoo_Cashback' ) ) $qwoo['cashback'] = Qwoo_Cashback::settings();
        // Marketing → Deals (never how often they were used). They arrive turned off in the other store.
        if ( class_exists( 'Qwoo_Deals' ) && Qwoo_Deals::export() ) $qwoo['deals'] = Qwoo_Deals::export();
        // Settings → Subscriptions (never the shoppers' subscriptions or saved cards).
        if ( class_exists( 'Qwoo_Subscriptions' ) ) $qwoo['subscriptions'] = Qwoo_Subscriptions::settings();
        // Settings → Cookie banner: look, texts and rules only (never tracking codes).
        if ( class_exists( 'Qwoo_Custom_Code' ) ) $qwoo['cookie_banner'] = Qwoo_Custom_Code::package_banner();
        if ( class_exists( 'Qwoo_Inbox' ) ) {
            // Not where the alerts go: that's this store's own address.
            $inbox = Qwoo_Inbox::settings();
            unset( $inbox['notify_to'], $inbox['help_allowed'] );
            $qwoo['inbox'] = $inbox;
        }
        static::put( 'settings.json', [ 'options' => $options ] + static::ex_shop_settings() + [ 'qwoo' => $qwoo ] );
        self::$ex['counts']['settings'] = 1;
        return true;
    }

    protected static function term_item( WP_Term $t ) {
        $item = [
            'id'          => (int) $t->term_id,
            'name'        => $t->name,
            'slug'        => $t->slug,
            'parent'      => (int) $t->parent,
            'description' => $t->description,
            'order'       => (int) get_term_meta( $t->term_id, 'order', true ),
            'seo'         => in_array( $t->taxonomy, [ 'product_cat', 'category' ], true ) ? static::seo( $t->term_id, 'term' ) : [],
            'i18n'        => Qwoo_Translations::get( $t->term_id, true ),
        ];
        $thumb = (int) get_term_meta( $t->term_id, 'thumbnail_id', true );
        if ( $thumb ) $item['image'] = static::image( $thumb );
        if ( $t->taxonomy === 'product_cat' && class_exists( 'Qwoo_Product_Fields' ) ) {
            $fields = Qwoo_Product_Fields::category_fields( (int) $t->term_id );
            if ( $fields ) $item['custom_fields'] = $fields;
        }
        return $item;
    }

    protected static function terms_step( $type, $taxonomy ) {
        $default = (int) get_option( 'default_category' );
        return static::paged( $type, static fn( $after, $limit ) => static::term_ids( $taxonomy, $after, $limit ), static function ( $id ) use ( $taxonomy, $default ) {
            $t = get_term( $id, $taxonomy );
            return $t instanceof WP_Term ? static::term_item( $t ) + ( $taxonomy === 'category' ? [ 'default' => $id === $default ] : [] ) : null;
        } );
    }

    protected static function ex_post_categories() {
        return static::terms_step( 'post_categories', 'category' );
    }

    protected static function ex_posts() {
        return static::paged( 'posts', static fn( $after, $limit ) => static::post_ids( 'post', self::POST_STATUSES, $after, $limit ), static function ( $id ) {
            $post = get_post( $id );
            if ( ! $post ) return null;
            return [
                'id' => $id, 'title' => $post->post_title, 'slug' => $post->post_name, 'status' => $post->post_status,
                'date' => $post->post_date, 'date_gmt' => $post->post_date_gmt, 'content' => static::text_images( $post->post_content ),
                'excerpt' => wp_strip_all_tags( $post->post_excerpt ), 'categories' => array_map( 'intval', wp_get_post_categories( $id ) ),
                'image' => static::image( get_post_thumbnail_id( $id ) ), 'seo' => static::seo( $id, 'post' ), 'i18n' => Qwoo_Translations::get( $id ),
            ];
        }, 20 );
    }

    /** Appointments: settings, team and services (never bookings: they're customers' data). */
    protected static function ex_appointments() {
        $out = [ 'settings' => null, 'staff' => [], 'services' => [] ];
        if ( class_exists( 'Qwoo_Appointments' ) ) {
            Qwoo_Appointments::maybe_install();
            $s = Qwoo_Appointments::settings();
            // The calendar feed key and where alerts go belong to this store.
            unset( $s['feed'], $s['notify_to'] );
            $out['settings'] = $s;
            foreach ( Qwoo_Appointments::staff_list() as $p ) {
                $out['staff'][] = [
                    'id' => (int) $p['id'], 'status' => (string) $p['status'], 'sort' => (int) $p['sort'],
                    'name' => (string) $p['name'], 'email' => (string) $p['email'], 'bio' => (string) $p['bio'],
                    'photo' => $p['photo'] ? static::image( $p['photo'] ) : null, 'color' => (string) $p['color'],
                    'hours' => $p['hours'], 'dates' => $p['dates'], 'notify' => ! empty( $p['notify'] ),
                    // Their own Google / Outlook connection stays with this store.
                    'calendar' => $p['calendar'] === 'none' ? 'none' : 'store',
                ];
            }
            foreach ( Qwoo_Appointments::services() as $svc ) {
                $row = $svc;
                unset( $row['product_id'] );
                $row['image'] = $svc['image'] ? static::image( $svc['image'] ) : null;
                $out['services'][] = $row;
            }
        }
        static::put( 'appointments.json', $out );
        self::$ex['counts']['services'] = count( $out['services'] );
        self::$ex['counts']['staff']    = count( $out['staff'] );
        return true;
    }

    /**
     * An email design for the file: photos of this store become references to the
     * file's media (data._media / _cover), so the importing store gets its own copies.
     */
    protected static function design_out( $value ) {
        if ( ! is_array( $value ) ) return $value;
        if ( isset( $value['type'], $value['data'] ) && is_string( $value['type'] ) && is_array( $value['data'] ) ) {
            $d    = $value['data'];
            $refs = [ 'image' => [ 'url' => '_media' ], 'logo' => [ 'url' => '_media' ], 'video' => [ 'cover' => '_cover' ] ][ $value['type'] ] ?? [];
            foreach ( $refs as $field => $ref ) {
                $img = ! empty( $d[ $field ] ) ? static::image( static::url_media( (string) $d[ $field ] ) ) : null;
                if ( $img ) $d[ $ref ] = $img;
            }
            $value['data'] = $d;
            return $value;
        }
        foreach ( $value as $k => $v ) {
            if ( is_array( $v ) ) $value[ $k ] = static::design_out( $v );
        }
        return $value;
    }

    /** This store's photo behind an address (also through the storefront's address), or 0. */
    protected static function url_media( string $url ) {
        if ( $url === '' ) return 0;
        $size  = '/-\d+x\d+(?=\.[a-z0-9]+$)/i';
        $tries = [ $url, preg_replace( $size, '', $url ) ];
        $at    = strpos( $url, '/wp-content/uploads/' );
        if ( $at !== false ) {
            // A sub-site's photo address has /sites/<id>/ after the uploads folder (multisite, 2026-12-02): the file's
            // own place in this store's uploads is what comes after it.
            $rel     = preg_replace( '#^sites/\d+/#', '', substr( $url, $at + strlen( '/wp-content/uploads/' ) ) );
            $own     = rtrim( wp_upload_dir( null, false )['baseurl'], '/' ) . '/' . $rel;
            $tries[] = $own;
            $tries[] = preg_replace( $size, '', $own );
        }
        foreach ( array_unique( $tries ) as $try ) {
            $id = attachment_url_to_postid( $try );
            if ( $id ) return (int) $id;
        }
        return 0;
    }

    /** Emails and marketing: store emails, automations and their emails, draft emails, events, audiences. */
    protected static function ex_marketing() {
        global $wpdb;
        $out = [];
        if ( class_exists( 'Qwoo_Store_Emails' ) ) {
            $emails = [];
            foreach ( (array) get_option( Qwoo_Store_Emails::OPTION, [] ) as $id => $row ) {
                if ( ! is_array( $row ) || ! isset( Qwoo_Store_Emails::catalog()[ $id ] ) ) continue;
                // Who gets the team emails stays this store's.
                $keep = array_intersect_key( $row, array_flip( [ 'subject', 'preheader', 'on', 'design' ] ) );
                if ( isset( $keep['design'] ) ) $keep['design'] = static::design_out( $keep['design'] );
                if ( $keep ) $emails[ $id ] = $keep;
            }
            $out['store_emails'] = $emails;
            $style = get_option( Qwoo_Store_Emails::STYLE, [] );
            if ( is_array( $style ) && $style ) {
                $logo = ! empty( $style['logo'] ) ? static::image( static::url_media( (string) $style['logo'] ) ) : null;
                if ( $logo ) $style['_logo'] = $logo;
                $out['email_style'] = $style;
            }
            $out['saved_blocks'] = array_map( static fn( $b ) => is_array( $b ) ? static::design_out( $b ) : $b, Qwoo_Store_Emails::saved_blocks() );
        }
        if ( class_exists( 'Qwoo_Email_Marketing' ) ) {
            $em = Qwoo_Email_Marketing::settings();
            // The sender name and reply address are this store's.
            $out['email_settings'] = array_intersect_key( $em, array_flip( [ 'ad_label', 'ad_word', 'optin_on', 'optin_text' ] ) );
            // The automations' emails, and emails not sent yet.
            $rows = (array) $wpdb->get_results( 'SELECT id, kind, name, subject, preheader, design, segment, audience_id, segment_days FROM ' . Qwoo_Email_Marketing::campaigns_table() . " WHERE kind = 'flow' OR ( kind = 'campaign' AND status = 'draft' ) ORDER BY id ASC LIMIT 300", ARRAY_A );
            $out['campaigns'] = [];
            foreach ( $rows as $row ) {
                $design = json_decode( (string) $row['design'], true );
                $row['id']     = (int) $row['id'];
                $row['design'] = static::design_out( is_array( $design ) ? $design : [] );
                $out['campaigns'][] = $row;
            }
            self::$ex['counts']['emails'] = count( $out['campaigns'] );
        }
        if ( class_exists( 'Qwoo_Automations' ) ) {
            $out['flows'] = array_values( array_filter( Qwoo_Automations::flows(), 'is_array' ) );
            self::$ex['counts']['automations'] = count( $out['flows'] );
        }
        if ( class_exists( 'Qwoo_Events' ) ) {
            $events = get_option( Qwoo_Events::OPTION, [] );
            $out['events'] = is_array( $events ) ? $events : [];
        }
        if ( class_exists( 'Qwoo_Personalization' ) ) {
            $out['audiences'] = Qwoo_Personalization::audiences();
            self::$ex['counts']['audiences'] = count( $out['audiences'] );
        }
        static::put( 'marketing.json', $out );
        return true;
    }

    protected static function ex_builder() {
        $data = Shop_Settings_Builder::package_builder_export();
        foreach ( (array) ( $data['refs']['media'] ?? [] ) as $id ) {
            static::image( $id );
        }
        static::put( 'builder.json', $data );
        self::$ex['counts']['pages'] = count( (array) ( $data['options']['custom_pages'] ?? [] ) );
        return true;
    }

    /** Copies the media files into the folder, a few at a time. */
    protected static function ex_media() {
        $ids = array_keys( (array) self::$ex['media'] );
        sort( $ids );
        $pos = (int) self::$ex['media_at'];
        while ( $pos < count( $ids ) && static::time_left() > 3 ) {
            $id   = (int) $ids[ $pos ];
            $path = (string) get_attached_file( $id );
            $size = $path !== '' && is_file( $path ) ? (int) filesize( $path ) : 0;
            $ext  = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
            if ( $size > 0 && $size <= self::MAX_MEDIA && preg_match( '/^(jpe?g|png|webp|gif|svg|mp4|webm|glb|pdf|zip|docx?|xlsx?|pptx?|od[tsp]|csv|txt)$/', $ext ) ) {
                $file = 'media/' . $id . '.' . $ext;
                wp_mkdir_p( static::staging() . '/media' );
                if ( ! copy( $path, static::staging() . '/' . $file ) ) {
                    throw new RuntimeException( 'The server\'s disk may be full.' );
                }
                self::$ex['meta'][ $id ] = [
                    'file'  => $file,
                    'mime'  => (string) get_post_mime_type( $id ),
                    'name'  => pathinfo( $path, PATHINFO_FILENAME ),
                    'alt'   => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ),
                    'title' => get_the_title( $id ),
                ];
            }
            $pos++;
            self::$ex['media_at'] = $pos;
            if ( $pos % 20 === 0 ) static::export_save();
        }
        self::$ex['counts']['media'] = count( (array) self::$ex['meta'] );
        return $pos >= count( $ids );
    }

    /** Puts everything into the zip (media stored as they are: they're compressed already). */
    protected static function ex_zip() {
        $dir = static::staging();
        static::put( 'media.json', (object) self::$ex['meta'] );
        $counts = (array) self::$ex['counts'];
        static::put( 'manifest.json', [
            'format' => self::FORMAT,
            'app'    => 'openly',
            'made'   => time(),
            'source' => [
                'name' => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
                // The store's description (its tagline), for "Store name and description" on the import (2026-11-20).
                'description' => wp_specialchars_decode( get_bloginfo( 'description' ), ENT_QUOTES ),
                'key'  => static::source_key(),
                'lang' => Qwoo_Store_Language::get(),
            ],
            'parts'  => array_values( (array) self::$ex['parts'] ),
            'counts' => (object) $counts,
            'index'  => (object) self::$ex['index'],
        ] + ( QWOO_HAS_SHOP ? [] : [ 'kind' => 'website' ] ) );
        $target = static::dir() . '/ex-' . self::$ex['id'] . '.zip';
        $zip    = new ZipArchive();
        if ( $zip->open( $target, ZipArchive::CREATE | ZipArchive::OVERWRITE ) !== true ) {
            throw new RuntimeException( 'The zip file couldn\'t be made.' );
        }
        $files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) );
        foreach ( $files as $file ) {
            $rel = str_replace( '\\', '/', substr( $file->getPathname(), strlen( $dir ) + 1 ) );
            $zip->addFile( $file->getPathname(), $rel );
            if ( strpos( $rel, 'media/' ) === 0 && method_exists( $zip, 'setCompressionName' ) ) {
                $zip->setCompressionName( $rel, ZipArchive::CM_STORE );
            }
        }
        if ( ! $zip->close() ) {
            throw new RuntimeException( 'The zip file couldn\'t be saved. The server\'s disk may be full.' );
        }
        static::rmdir_all( $dir );
        self::$ex['size'] = (int) filesize( $target );
        return true;
    }

    /** This store, as a source: the same in every file it makes (items keep "<key>:<id>" when imported). */
    public static function source_key() {
        return 'pk' . substr( md5( (string) wp_parse_url( home_url(), PHP_URL_HOST ) . '|' . wp_salt( 'auth' ) ), 0, 8 );
    }

    /* ================================================================
       Import: upload, check, read
       ================================================================ */

    public static function import_state() {
        $s = get_option( self::IMPORT_OPTION, [] );
        return is_array( $s ) ? $s : [];
    }

    protected static function import_path( array $s ) {
        return ! empty( $s['id'] ) && static::valid_id( $s['id'] ) ? static::dir() . '/in-' . $s['id'] . '.zip' : '';
    }

    /** What the dashboard sees about the uploaded file. */
    public static function import_public( ?array $s = null ) {
        $s = $s ?? static::import_state();
        if ( empty( $s['id'] ) ) {
            return [ 'status' => 'none' ];
        }
        return [
            'status'   => (string) $s['status'], // uploading | uploaded | checked | importing
            'received' => (int) ( $s['received'] ?? 0 ),
            'size'     => (int) ( $s['size'] ?? 0 ),
            'file'     => $s['file'] ?? null,
        ];
    }

    /**
     * One piece of an upload: { index (from 0), total, size (whole file), name, data (base64) }.
     * Piece 0 starts a new upload (a waiting one is dropped).
     */
    public static function upload( array $params ) {
        $index = max( 0, (int) ( $params['index'] ?? 0 ) );
        $total = max( 1, (int) ( $params['total'] ?? 1 ) );
        $size  = (int) ( $params['size'] ?? 0 );
        $bytes = base64_decode( (string) ( $params['data'] ?? '' ), true );
        if ( $bytes === false || $bytes === '' || strlen( $bytes ) > self::CHUNK ) {
            return new WP_Error( 'qwoo_package_piece', 'A piece of the file didn\'t arrive. Try again.', [ 'status' => 400 ] );
        }
        $s = static::import_state();
        if ( $index === 0 ) {
            if ( ( $s['status'] ?? '' ) === 'importing' ) {
                return new WP_Error( 'qwoo_package_busy', 'An import is running. Wait for it to finish first.', [ 'status' => 409 ] );
            }
            if ( $size <= 0 || $size > self::MAX_FILE ) {
                return new WP_Error( 'qwoo_package_size', 'The file can be up to 1 GB.', [ 'status' => 400 ] );
            }
            $free = function_exists( 'disk_free_space' ) ? @disk_free_space( static::dir() ) : false;
            if ( $free !== false && $free < $size * 3 ) {
                return new WP_Error( 'qwoo_package_disk', 'There isn\'t enough room on your store\'s server for this file. Contact support.', [ 'status' => 507 ] );
            }
            static::import_discard();
            static::cleanup();
            $s = [ 'id' => bin2hex( random_bytes( 12 ) ), 'status' => 'uploading', 'size' => $size, 'total' => $total, 'next' => 0, 'received' => 0, 'started' => time() ];
        }
        if ( ( $s['status'] ?? '' ) !== 'uploading' || $index !== (int) ( $s['next'] ?? -1 ) || $total !== (int) $s['total'] ) {
            return new WP_Error( 'qwoo_package_order', 'The upload got mixed up. Choose the file again.', [ 'status' => 409 ] );
        }
        $path = static::import_path( $s );
        if ( file_put_contents( $path, $bytes, FILE_APPEND ) === false ) {
            return new WP_Error( 'qwoo_package_disk', 'The file couldn\'t be saved on your store\'s server. Contact support.', [ 'status' => 507 ] );
        }
        $s['received'] += strlen( $bytes );
        $s['next']      = $index + 1;
        if ( $s['received'] > $s['size'] ) {
            static::import_discard();
            return new WP_Error( 'qwoo_package_size', 'The file is bigger than it said. Choose it again.', [ 'status' => 400 ] );
        }
        if ( $s['next'] >= $s['total'] ) {
            if ( $s['received'] !== $s['size'] ) {
                static::import_discard();
                return new WP_Error( 'qwoo_package_size', 'Part of the file is missing. Choose it again.', [ 'status' => 400 ] );
            }
            $s['status'] = 'uploaded';
        }
        update_option( self::IMPORT_OPTION, $s, false );
        return static::import_public( $s );
    }

    public static function import_discard() {
        $s = static::import_state();
        if ( ( $s['status'] ?? '' ) === 'importing' ) {
            return new WP_Error( 'qwoo_package_busy', 'An import is running. Stop it first.', [ 'status' => 409 ] );
        }
        $path = static::import_path( $s );
        if ( $path !== '' ) @unlink( $path );
        delete_option( self::IMPORT_OPTION );
        self::$zip = null;
        return [ 'status' => 'none' ];
    }

    /** @var ZipArchive|null The import file while reading. */
    protected static $zip = null;
    protected static $pages = [];

    protected static function zip() {
        if ( self::$zip ) return self::$zip;
        $path = static::import_path( static::import_state() );
        if ( $path === '' || ! is_file( $path ) ) {
            throw new RuntimeException( 'The uploaded file is gone. Upload it again.' );
        }
        $zip = new ZipArchive();
        if ( $zip->open( $path, ZipArchive::RDONLY ) !== true ) {
            throw new RuntimeException( 'This isn\'t a Openly store file.' );
        }
        return self::$zip = $zip;
    }

    /** A JSON entry of the file (null when missing). */
    protected static function json( $name, $max = 52428800 ) {
        $zip  = static::zip();
        $stat = $zip->statName( $name );
        if ( ! $stat ) return null;
        if ( (int) $stat['size'] > $max ) {
            throw new RuntimeException( 'Part of the file is too big: ' . $name );
        }
        $data = json_decode( (string) $zip->getFromName( $name ), true );
        return is_array( $data ) ? $data : null;
    }

    /**
     * Checks the uploaded file: only the entries a store file has, sizes in
     * reason, a manifest this store understands. Returns what it holds.
     */
    public static function inspect() {
        $s = static::import_state();
        if ( ! in_array( $s['status'] ?? '', [ 'uploaded', 'checked' ], true ) ) {
            return new WP_Error( 'qwoo_package_none', 'Upload the file first.', [ 'status' => 400 ] );
        }
        if ( ! class_exists( 'ZipArchive' ) ) {
            return new WP_Error( 'qwoo_package_zip', 'This server can\'t open zip files. Contact support.', [ 'status' => 500 ] );
        }
        try {
            $zip   = static::zip();
            $total = 0;
            for ( $i = 0; $i < $zip->numFiles; $i++ ) {
                $stat = $zip->statIndex( $i );
                $name = (string) ( $stat['name'] ?? '' );
                if ( ! preg_match( '#^(manifest|builder|settings|attributes|media|appointments|marketing|courses)\.json$|^data/[a-z_]{3,20}/\d{4}\.json$|^media/\d{1,12}\.(jpe?g|png|webp|gif|svg|mp4|webm|glb|pdf|zip|docx?|xlsx?|pptx?|od[tsp]|csv|txt)$#', $name ) ) {
                    throw new RuntimeException( 'This isn\'t a Openly store file (it has other files in it).' );
                }
                $total += (int) $stat['size'];
                if ( (int) $stat['size'] > self::MAX_FILE || $total > 3 * self::MAX_FILE ) {
                    throw new RuntimeException( 'This file is too big to bring in.' );
                }
            }
            $m = static::json( 'manifest.json', 5242880 );
            if ( ! $m || ! in_array( $m['app'] ?? '', [ 'openly', 'yallaflow' ], true ) ) {
                throw new RuntimeException( 'This isn\'t a Openly store file.' );
            }
            if ( (int) ( $m['format'] ?? 0 ) > self::FORMAT ) {
                throw new RuntimeException( 'This file was made by a newer version of Openly. Update your store first.' );
            }
            $key = (string) ( $m['source']['key'] ?? '' );
            if ( ! preg_match( '/^pk[a-f0-9]{8}$/', $key ) ) {
                throw new RuntimeException( 'This isn\'t a Openly store file.' );
            }
            if ( $key === static::source_key() ) {
                throw new RuntimeException( 'This file was made from this store. Bring it into another store.' );
            }
            $parts  = array_values( array_intersect( static::PARTS, (array) ( $m['parts'] ?? [] ) ) );
            $counts = [];
            foreach ( (array) ( $m['counts'] ?? [] ) as $k => $v ) {
                if ( is_scalar( $v ) ) $counts[ sanitize_key( $k ) ] = max( 0, (int) $v );
            }
            $s['file'] = [
                'name'   => mb_substr( sanitize_text_field( (string) ( $m['source']['name'] ?? '' ) ), 0, 100 ),
                // Files made before 2026-11-20 have no description: null (the store keeps its own).
                'description' => isset( $m['source']['description'] ) && is_string( $m['source']['description'] ) ? mb_substr( sanitize_text_field( $m['source']['description'] ), 0, 200 ) : null,
                'lang'   => sanitize_key( (string) ( $m['source']['lang'] ?? '' ) ),
                'made'   => (int) ( $m['made'] ?? 0 ),
                'parts'  => $parts,
                'counts' => $counts,
            ];
            $s['key']    = $key;
            $s['status'] = 'checked';
            update_option( self::IMPORT_OPTION, $s, false );
            return static::import_public( $s );
        } catch ( Throwable $e ) {
            static::import_discard();
            return new WP_Error( 'qwoo_package_bad', $e->getMessage(), [ 'status' => 400 ] );
        }
    }

    /** The import has begun / ended (the file stays until the end, then goes). */
    public static function import_mark( $status ) {
        $s = static::import_state();
        if ( empty( $s['id'] ) ) return;
        if ( $status === 'done' ) {
            self::$zip = null;
            $path = static::import_path( $s );
            if ( $path !== '' ) @unlink( $path );
            delete_option( self::IMPORT_OPTION );
            return;
        }
        $s['status'] = $status;
        update_option( self::IMPORT_OPTION, $s, false );
    }

    /**
     * A page of $type for the importer, like the Mover answers:
     * { items (ID > $after, at most $limit), next (cursor) | null }.
     * settings / attributes / builder: the whole entry.
     */
    public static function fetch( $type, $after = 0, $limit = 0 ) {
        try {
            if ( in_array( $type, [ 'settings', 'attributes', 'builder', 'appointments', 'marketing', 'courses' ], true ) ) {
                return static::json( $type . '.json' ) ?? new WP_Error( 'qwoo_package_part', 'The file has no ' . $type . '.', [ 'status' => 400 ] );
            }
            $index = (array) ( static::json( 'manifest.json', 5242880 )['index'][ $type ] ?? [] );
            $limit = $limit > 0 ? (int) $limit : self::PAGE;
            $items = [];
            $more  = false;
            foreach ( $index as $page ) {
                if ( (int) ( $page['last'] ?? 0 ) <= $after ) continue;
                $file = (string) ( $page['file'] ?? '' );
                if ( ! preg_match( '#^data/[a-z_]{3,20}/\d{4}\.json$#', $file ) ) continue;
                if ( ! isset( self::$pages[ $file ] ) ) {
                    self::$pages = [ $file => static::json( $file ) ?? [] ];
                }
                foreach ( self::$pages[ $file ] as $item ) {
                    if ( ! is_array( $item ) || (int) ( $item['id'] ?? 0 ) <= $after ) continue;
                    if ( count( $items ) >= $limit ) {
                        $more = true;
                        break 2;
                    }
                    $items[] = $item;
                }
            }
            return [ 'items' => $items, 'next' => $more && $items ? (int) end( $items )['id'] : null ];
        } catch ( Throwable $e ) {
            return new WP_Error( 'qwoo_package_read', $e->getMessage(), [ 'status' => 400 ] );
        }
    }

    /** A media file of the import: [ bytes, meta ] or null. */
    public static function media( $old_id ) {
        static $map = null;
        try {
            if ( $map === null ) $map = static::json( 'media.json' ) ?? [];
            $meta = $map[ (int) $old_id ] ?? $map[ (string) (int) $old_id ] ?? null;
            if ( ! is_array( $meta ) || ! preg_match( '#^media/\d{1,12}\.(jpe?g|png|webp|gif|svg|mp4|webm|glb|pdf|zip|docx?|xlsx?|pptx?|od[tsp]|csv|txt)$#', (string) ( $meta['file'] ?? '' ) ) ) {
                return null;
            }
            $stat = static::zip()->statName( $meta['file'] );
            if ( ! $stat || (int) $stat['size'] > self::MAX_MEDIA ) return null;
            $bytes = static::zip()->getFromName( $meta['file'] );
            return $bytes === false ? null : [ $bytes, $meta ];
        } catch ( Throwable $e ) {
            return null;
        }
    }
}

if ( ! QWOO_HAS_SHOP ) {
    class Qwoo_Store_Package extends Qwoo_Store_Package_Base {}
}
