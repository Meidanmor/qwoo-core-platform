<?php
/**
 * Questions for the shopper (product custom fields).
 *
 * The owner adds questions to a product or to a category (a category's questions
 * apply to every product in it; a product can turn an inherited one off). Each
 * question is one of: text, long text, date, choice (dropdown or buttons),
 * checkbox, file (a photo or a PDF). Each can be required, has a label, help text,
 * a length / size limit and an optional extra price (a fixed amount; per option
 * for choices).
 *
 *   product meta  _qwoo_fields      { fields: [...], off: [ category field ids ] }
 *   term meta     qwoo_fields       [ ...fields ]
 *   cart line     qwoo_fields       { key, answers: [ { id, label, type, value, price, file? } ] }
 *   order line    _qwoo_fields      the answers (hidden) + one visible meta row per answer
 *
 * Answers are checked here against the questions the store has now; the extra
 * prices are added on the store (never from the browser). Two lines with different
 * answers are separate cart lines (the answers are part of the cart item data).
 *
 * Files: uploaded before the add (POST qwoo/v1/field-file), photos rebuilt as a
 * new image, PDFs refused when they carry active content; kept outside the media
 * library under random names that no address reaches (wp-content/qwoo-private,
 * denied to the web). Only the owner gets a file, through the dashboard (the
 * order_field_file action, signed by the platform). Files no order uses are
 * removed after a week; an order's files go with the order.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use Automattic\WooCommerce\StoreApi\Schemas\V1\CartItemSchema;
use Automattic\WooCommerce\StoreApi\Schemas\V1\ProductSchema;

class Qwoo_Product_Fields {

    const META        = '_qwoo_fields';
    const TERM_META   = 'qwoo_fields';
    const ITEM        = 'qwoo_fields';
    const ORDER_ITEM  = '_qwoo_fields';
    const TYPES       = [ 'text', 'textarea', 'date', 'choice', 'checkbox', 'file', 'qty' ];
    const QTY_OPTIONS = 60;     // "Choose with quantities": up to 60 choices
    const QTY_TOP     = 500;    // the highest total an owner can set
    const MAX_FIELDS  = 15;
    const MAX_OPTIONS = 30;
    const MAX_PRICE   = 100000;
    const TEXT_MAX    = [ 'text' => [ 100, 300 ], 'textarea' => [ 500, 2000 ] ]; // default, highest
    const FILE_MB     = 3;      // the highest an owner can choose (the storefront's request limit)
    const FILE_SIDE   = 3000;   // photos are rebuilt at most this size
    const DIR         = 'qwoo-private/fields';
    const KEEP_LOOSE  = 7 * DAY_IN_SECONDS;

    /** spl_object_id → [ base prices, prices set ]: the cart's products get extras once per calculation. */
    private static $based = [];

    public static function init() {
        add_action( 'init', [ __CLASS__, 'register_store_api' ] );
        add_action( 'rest_api_init', [ __CLASS__, 'routes' ] );
        add_filter( 'woocommerce_store_api_add_to_cart_data', [ __CLASS__, 'add_to_cart_data' ], 10, 2 );
        add_filter( 'woocommerce_add_to_cart_validation', [ __CLASS__, 'validate_add' ], 10, 6 );
        add_action( 'woocommerce_before_calculate_totals', [ __CLASS__, 'set_prices' ], 25 );
        add_filter( 'woocommerce_get_item_data', [ __CLASS__, 'item_data' ], 10, 2 );
        add_filter( 'woocommerce_product_has_options', [ __CLASS__, 'has_options' ], 10, 2 );
        add_action( 'woocommerce_checkout_create_order_line_item', [ __CLASS__, 'order_line' ], 10, 3 );
        add_action( 'woocommerce_before_delete_order', [ __CLASS__, 'order_deleted' ] );
        add_action( 'before_delete_post', [ __CLASS__, 'order_deleted' ] );
        add_action( 'qwoo_push_tick', [ __CLASS__, 'cleanup' ] );
    }

    private static function l( string $en, string $he ): string {
        return class_exists( 'Qwoo_I18n' ) && Qwoo_I18n::default_code() === 'he' ? $he : $en;
    }

    private static function money( $v ): float {
        $v = is_numeric( $v ) ? (float) $v : 0.0;
        return max( 0.0, min( (float) self::MAX_PRICE, round( $v, wc_get_price_decimals() ) ) );
    }

    /** Minor units, as the Store API gives prices ("1050" for 10.50). */
    private static function minor( float $v ): string {
        return (string) (int) round( $v * ( 10 ** wc_get_price_decimals() ) );
    }

    /** "₪10" as plain text (order meta, emails). */
    public static function price_text( float $v ): string {
        return trim( html_entity_decode( wp_strip_all_tags( wc_price( $v ) ), ENT_QUOTES, 'UTF-8' ) );
    }

    /* ---------------- the questions ---------------- */

    private static function new_id(): string {
        return 'f' . bin2hex( random_bytes( 4 ) );
    }

    /** One question, cleaned; null when it can't be kept (no label, unknown type, a choice with no options). */
    public static function clean_field( $f ): ?array {
        if ( ! is_array( $f ) ) return null;
        $type = (string) ( $f['type'] ?? '' );
        if ( ! in_array( $type, self::TYPES, true ) ) return null;
        $label = trim( mb_substr( sanitize_text_field( (string) ( $f['label'] ?? '' ) ), 0, 80 ) );
        if ( $label === '' ) return null;
        $id  = preg_match( '/^[a-z0-9]{4,16}$/', (string) ( $f['id'] ?? '' ) ) ? (string) $f['id'] : self::new_id();
        $out = [
            'id'       => $id,
            'type'     => $type,
            'label'    => $label,
            'help'     => trim( mb_substr( sanitize_text_field( (string) ( $f['help'] ?? '' ) ), 0, 200 ) ),
            'required' => ! empty( $f['required'] ) && $f['required'] !== 'false',
            'price'    => $type === 'choice' ? 0.0 : self::money( $f['price'] ?? 0 ),
        ];
        if ( isset( self::TEXT_MAX[ $type ] ) ) {
            [ $def, $top ] = self::TEXT_MAX[ $type ];
            $max        = (int) ( $f['max'] ?? 0 );
            $out['max'] = $max > 0 ? min( $max, $top ) : $def;
            $out['placeholder'] = trim( mb_substr( sanitize_text_field( (string) ( $f['placeholder'] ?? '' ) ), 0, 80 ) );
        }
        if ( $type === 'file' ) {
            $mb            = (float) ( $f['max'] ?? 0 );
            $out['max']    = $mb > 0 ? min( round( $mb, 1 ), (float) self::FILE_MB ) : (float) self::FILE_MB;
            $out['accept'] = in_array( $f['accept'] ?? '', [ 'image', 'pdf', 'both' ], true ) ? $f['accept'] : 'both';
        }
        if ( $type === 'qty' ) {
            $out['price'] = 0.0;
            $out['max']   = max( 1, min( self::QTY_TOP, (int) ( $f['max'] ?? 0 ) ?: 12 ) );
            $out['min']   = max( 0, min( $out['max'], (int) ( $f['min'] ?? 0 ) ) );
            $per          = (int) ( $f['per'] ?? 0 );
            $out['per']   = $per > 0 ? min( $per, $out['max'] ) : 0;
            $out['fill']  = ! isset( $f['fill'] ) || ( ! empty( $f['fill'] ) && $f['fill'] !== 'false' );
            $options      = [];
            $seen         = [];
            foreach ( array_slice( is_array( $f['options'] ?? null ) ? $f['options'] : [], 0, self::QTY_OPTIONS ) as $o ) {
                if ( is_string( $o ) ) $o = [ 'label' => $o ];
                if ( ! is_array( $o ) ) continue;
                $ol = trim( mb_substr( sanitize_text_field( (string) ( $o['label'] ?? '' ) ), 0, 80 ) );
                if ( $ol === '' || isset( $seen[ mb_strtolower( $ol ) ] ) ) continue;
                $seen[ mb_strtolower( $ol ) ] = true;
                $oid   = preg_match( '/^[a-z0-9]{2,16}$/', (string) ( $o['id'] ?? '' ) ) ? (string) $o['id'] : 'o' . bin2hex( random_bytes( 3 ) );
                $color = sanitize_hex_color( (string) ( $o['color'] ?? '' ) ) ?: '';
                $image = absint( $o['image'] ?? 0 );
                if ( $image && ! wp_attachment_is_image( $image ) ) $image = 0;
                $options[] = [ 'id' => $oid, 'label' => $ol, 'image' => $image, 'color' => $color, 'out' => ! empty( $o['out'] ) && $o['out'] !== 'false' ];
            }
            if ( ! $options ) return null;
            $out['options'] = $options;
            return $out;
        }
        if ( $type === 'choice' ) {
            $out['display'] = ( $f['display'] ?? '' ) === 'buttons' ? 'buttons' : 'dropdown';
            $options        = [];
            $seen           = [];
            foreach ( array_slice( is_array( $f['options'] ?? null ) ? $f['options'] : [], 0, self::MAX_OPTIONS ) as $o ) {
                if ( is_string( $o ) ) $o = [ 'label' => $o ];
                if ( ! is_array( $o ) ) continue;
                $ol = trim( mb_substr( sanitize_text_field( (string) ( $o['label'] ?? '' ) ), 0, 80 ) );
                if ( $ol === '' || isset( $seen[ mb_strtolower( $ol ) ] ) ) continue;
                $seen[ mb_strtolower( $ol ) ] = true;
                $oid = preg_match( '/^[a-z0-9]{2,16}$/', (string) ( $o['id'] ?? '' ) ) ? (string) $o['id'] : 'o' . bin2hex( random_bytes( 3 ) );
                $options[] = [ 'id' => $oid, 'label' => $ol, 'price' => self::money( $o['price'] ?? 0 ) ];
            }
            if ( ! $options ) return null;
            $out['options'] = $options;
        }
        return $out;
    }

    /** A list of questions, cleaned, in the owner's order (ids kept unique). */
    public static function clean_list( $list ): array {
        $out = [];
        $ids = [];
        foreach ( is_array( $list ) ? array_values( $list ) : [] as $f ) {
            $c = self::clean_field( $f );
            if ( ! $c ) continue;
            if ( isset( $ids[ $c['id'] ] ) ) $c['id'] = self::new_id();
            $ids[ $c['id'] ] = true;
            $out[] = $c;
            if ( count( $out ) >= self::MAX_FIELDS ) break;
        }
        return $out;
    }

    private static function product_id( $product ): int {
        if ( $product instanceof WC_Product ) return $product->get_parent_id() ?: $product->get_id();
        $id = (int) $product;
        $parent = $id ? (int) wp_get_post_parent_id( $id ) : 0;
        return $parent && get_post_type( $id ) === 'product_variation' ? $parent : $id;
    }

    /** The product's own: { fields, off }. */
    public static function own( $product ): array {
        $raw = get_post_meta( self::product_id( $product ), self::META, true );
        $raw = is_array( $raw ) ? $raw : [];
        return [
            'fields' => self::clean_list( $raw['fields'] ?? [] ),
            'off'    => array_values( array_filter( array_map( 'strval', (array) ( $raw['off'] ?? [] ) ), static fn( $id ) => preg_match( '/^[a-z0-9]{4,16}$/', $id ) ) ),
            'limits' => self::clean_limits( $raw['limits'] ?? [] ),
        ];
    }

    /** { field id: total } — this product's own "up to" for a category's Choose-with-quantities field. */
    public static function clean_limits( $in ): array {
        $out = [];
        foreach ( is_array( $in ) || is_object( $in ) ? (array) $in : [] as $id => $n ) {
            $n = (int) $n;
            if ( preg_match( '/^[a-z0-9]{4,16}$/', (string) $id ) && $n > 0 ) $out[ (string) $id ] = min( $n, self::QTY_TOP );
            if ( count( $out ) >= self::MAX_FIELDS ) break;
        }
        return $out;
    }

    public static function category_fields( int $term_id ): array {
        return self::clean_list( get_term_meta( $term_id, self::TERM_META, true ) );
    }

    /** [ { category: { id, name }, fields } ] for the product's categories that have questions. */
    public static function inherited( $product ): array {
        $out = [];
        foreach ( wp_get_post_terms( self::product_id( $product ), 'product_cat', [ 'fields' => 'all' ] ) ?: [] as $term ) {
            if ( ! $term instanceof WP_Term ) continue;
            $fields = self::category_fields( (int) $term->term_id );
            if ( $fields ) $out[] = [ 'category' => [ 'id' => (int) $term->term_id, 'name' => html_entity_decode( $term->name, ENT_QUOTES ) ], 'fields' => $fields ];
        }
        return $out;
    }

    /** What the shopper is asked: the product's own questions, then its categories' (minus the ones it turned off). */
    public static function effective( $product ): array {
        $pid = self::product_id( $product );
        if ( ! $pid || get_post_type( $pid ) !== 'product' ) return [];
        // Gift cards and services ask their own things.
        if ( class_exists( 'Qwoo_Gift_Cards' ) && Qwoo_Gift_Cards::is_gift( $pid ) ) return [];
        $own  = self::own( $pid );
        $list = $own['fields'];
        $ids  = array_fill_keys( array_column( $list, 'id' ), true );
        foreach ( self::inherited( $pid ) as $group ) {
            foreach ( $group['fields'] as $f ) {
                if ( isset( $ids[ $f['id'] ] ) || in_array( $f['id'], $own['off'], true ) ) continue;
                $ids[ $f['id'] ] = true;
                if ( $f['type'] === 'qty' && isset( $own['limits'][ $f['id'] ] ) ) {
                    $f['max'] = $own['limits'][ $f['id'] ];
                    $f['min'] = min( $f['min'], $f['max'] );
                    if ( $f['per'] ) $f['per'] = min( $f['per'], $f['max'] );
                }
                $list[]          = $f;
            }
        }
        return array_slice( $list, 0, self::MAX_FIELDS * 2 );
    }

    /** Products with a required question are chosen on their page / the options popup (cards don't add them). */
    public static function has_options( $has, $product = null ) {
        if ( $has || ! $product instanceof WC_Product ) return $has;
        foreach ( self::effective( $product ) as $f ) {
            if ( $f['required'] ) return true;
        }
        return $has;
    }

    /* ---------------- dashboard ---------------- */

    public static function for_editor( WC_Product $p ): array {
        $own = self::own( $p );
        return [
            'custom_fields'           => self::for_dashboard( $own['fields'] ),
            'custom_fields_off'       => $own['off'],
            'custom_fields_limits'    => (object) $own['limits'],
            'custom_fields_inherited' => self::inherited( $p ),
        ];
    }

    /** A list for the dashboard: choice pictures carry their small address too. */
    public static function for_dashboard( array $list ): array {
        foreach ( $list as &$f ) {
            if ( $f['type'] !== 'qty' ) continue;
            foreach ( $f['options'] as &$o ) $o['image_url'] = $o['image'] ? ( wp_get_attachment_image_url( $o['image'], 'thumbnail' ) ?: '' ) : '';
            unset( $o );
        }
        unset( $f );
        return $list;
    }

    /** A save from the dashboard: only the keys it sent change. */
    public static function save_product( WC_Product $p, array $f ): void {
        if ( ! array_key_exists( 'custom_fields', $f ) && ! array_key_exists( 'custom_fields_off', $f ) && ! array_key_exists( 'custom_fields_limits', $f ) ) return;
        $own = self::own( $p );
        if ( array_key_exists( 'custom_fields', $f ) ) $own['fields'] = self::clean_list( $f['custom_fields'] );
        if ( array_key_exists( 'custom_fields_off', $f ) ) {
            $own['off'] = array_values( array_unique( array_filter( array_map( 'strval', (array) $f['custom_fields_off'] ), static fn( $id ) => preg_match( '/^[a-z0-9]{4,16}$/', $id ) ) ) );
        }
        if ( array_key_exists( 'custom_fields_limits', $f ) ) $own['limits'] = self::clean_limits( $f['custom_fields_limits'] );
        self::write_own( $p->get_id(), $own );
    }

    public static function write_own( int $product_id, array $own ): void {
        $limits = $own['limits'] ?? [];
        if ( ! $own['fields'] && ! $own['off'] && ! $limits ) {
            delete_post_meta( $product_id, self::META );
        } else {
            update_post_meta( $product_id, self::META, [ 'fields' => $own['fields'], 'off' => array_values( $own['off'] ) ] + ( $limits ? [ 'limits' => $limits ] : [] ) );
        }
    }

    public static function save_category( int $term_id, $list ): void {
        $clean = self::clean_list( $list );
        $clean ? update_term_meta( $term_id, self::TERM_META, $clean ) : delete_term_meta( $term_id, self::TERM_META );
    }

    /* ---------------- Store API ---------------- */

    public static function register_store_api() {
        if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) return;
        woocommerce_store_api_register_endpoint_data( [
            'endpoint'        => ProductSchema::IDENTIFIER,
            'namespace'       => 'qwoo_fields',
            'data_callback'   => [ __CLASS__, 'product_data' ],
            'schema_callback' => static fn() => [],
        ] );
        woocommerce_store_api_register_endpoint_data( [
            'endpoint'        => CartItemSchema::IDENTIFIER,
            'namespace'       => 'qwoo_fields',
            'data_callback'   => [ __CLASS__, 'cart_item_ext' ],
            'schema_callback' => static fn() => [],
        ] );
    }

    /** The questions as the storefront draws them (prices in minor units); [] for products without any. */
    public static function product_data( $product ): array {
        $fields = $product instanceof WC_Product ? self::effective( $product ) : [];
        if ( ! $fields ) return [];
        return [ 'fields' => array_map( static function ( $f ) {
            $out = [
                'id' => $f['id'], 'type' => $f['type'], 'label' => $f['label'], 'help' => $f['help'],
                'required' => $f['required'], 'price' => self::minor( (float) $f['price'] ),
            ];
            if ( isset( $f['max'] ) ) $out['max'] = $f['max'];
            if ( isset( $f['placeholder'] ) ) $out['placeholder'] = $f['placeholder'];
            if ( isset( $f['accept'] ) ) $out['accept'] = $f['accept'];
            if ( isset( $f['display'] ) ) $out['display'] = $f['display'];
            if ( $f['type'] === 'qty' ) {
                $out['min']     = $f['min'];
                $out['per']     = $f['per'];
                $out['fill']    = $f['fill'];
                $out['options'] = array_map( static function ( $o ) {
                    $img = $o['image'] ? wp_get_attachment_image_url( $o['image'], 'thumbnail' ) : '';
                    return [ 'id' => $o['id'], 'label' => $o['label'], 'image' => $img ?: '', 'color' => $o['color'], 'out' => $o['out'] ];
                }, $f['options'] );
                return $out;
            }
            if ( isset( $f['options'] ) ) {
                $out['options'] = array_map( static fn( $o ) => [ 'id' => $o['id'], 'label' => $o['label'], 'price' => self::minor( (float) $o['price'] ) ], $f['options'] );
            }
            return $out;
        }, $fields ) ];
    }

    /**
     * The shopper's answers ({ field id: value }) checked against the product's
     * questions: { key, answers } (answers in the questions' order, empty optional
     * ones left out), or WP_Error with the first problem.
     */
    public static function clean_answers( WC_Product $product, $in ) {
        $fields = self::effective( $product );
        if ( ! $fields ) return [ 'key' => '', 'answers' => [] ];
        $in      = is_array( $in ) ? $in : [];
        $answers = [];
        foreach ( $fields as $f ) {
            $raw = $in[ $f['id'] ] ?? null;
            $a   = [ 'id' => $f['id'], 'label' => $f['label'], 'type' => $f['type'], 'value' => '', 'price' => 0.0 ];
            switch ( $f['type'] ) {
                case 'text':
                case 'textarea':
                    $v = is_scalar( $raw ) ? (string) $raw : '';
                    $v = trim( $f['type'] === 'text' ? sanitize_text_field( $v ) : sanitize_textarea_field( $v ) );
                    if ( mb_strlen( $v ) > (int) $f['max'] ) {
                        return new WP_Error( 'qwoo_fields', sprintf( self::l( '“%1$s” can be up to %2$d characters.', '„%1$s” יכול להיות עד %2$d תווים.' ), $f['label'], (int) $f['max'] ) );
                    }
                    $a['value'] = $v;
                    break;
                case 'date':
                    $v = is_scalar( $raw ) ? trim( (string) $raw ) : '';
                    if ( $v !== '' ) {
                        $d = DateTime::createFromFormat( '!Y-m-d', $v );
                        if ( ! $d || $d->format( 'Y-m-d' ) !== $v || $v < '1900-01-01' || $v > '2100-12-31' ) {
                            return new WP_Error( 'qwoo_fields', sprintf( self::l( 'Choose a date for “%s”.', 'צריך לבחור תאריך עבור „%s”.' ), $f['label'] ) );
                        }
                        $a['value'] = $v;
                        $a['shown'] = wp_date( get_option( 'date_format' ) ?: 'Y-m-d', $d->getTimestamp() + 12 * HOUR_IN_SECONDS, new DateTimeZone( 'UTC' ) );
                    }
                    break;
                case 'choice':
                    $v = is_scalar( $raw ) ? (string) $raw : '';
                    if ( $v !== '' ) {
                        $hit = null;
                        foreach ( $f['options'] as $o ) {
                            if ( $o['id'] === $v || mb_strtolower( $o['label'] ) === mb_strtolower( $v ) ) { $hit = $o; break; }
                        }
                        if ( ! $hit ) return new WP_Error( 'qwoo_fields', sprintf( self::l( 'Choose one of the options for “%s”.', 'צריך לבחור אחת מהאפשרויות עבור „%s”.' ), $f['label'] ) );
                        $a['value']  = $hit['label'];
                        $a['option'] = $hit['id'];
                        $a['price']  = (float) $hit['price'];
                    }
                    break;
                case 'qty':
                    $picked = self::clean_picks( $f, $raw );
                    if ( is_wp_error( $picked ) ) return $picked;
                    if ( $picked ) {
                        $a['picks'] = $picked;
                        $a['value'] = self::picks_text( $f, $picked );
                    }
                    break;
                case 'checkbox':
                    if ( $raw === true || $raw === 1 || in_array( (string) $raw, [ '1', 'true', 'yes', 'on' ], true ) ) {
                        $a['value'] = self::l( 'Yes', 'כן' );
                        $a['price'] = (float) $f['price'];
                    }
                    break;
                case 'file':
                    $v = is_scalar( $raw ) ? (string) $raw : '';
                    if ( $v !== '' ) {
                        $file = preg_match( '/^u:([a-f0-9]{32})$/', $v, $m ) ? self::file_info( $m[1] ) : null;
                        if ( ! $file || (int) $file['product'] !== self::product_id( $product ) || $file['field'] !== $f['id'] ) {
                            return new WP_Error( 'qwoo_fields', sprintf( self::l( 'Upload the file for “%s” again.', 'צריך להעלות שוב את הקובץ עבור „%s”.' ), $f['label'] ) );
                        }
                        $a['value'] = $file['name'];
                        $a['file']  = [ 'token' => $m[1], 'name' => $file['name'], 'mime' => $file['mime'], 'size' => (int) $file['size'] ];
                    }
                    break;
            }
            if ( $a['value'] === '' ) {
                if ( $f['required'] ) {
                    $msg = $f['type'] === 'checkbox'
                        ? sprintf( self::l( 'Tick “%s” to continue.', 'צריך לסמן את „%s” כדי להמשיך.' ), $f['label'] )
                        : ( $f['type'] === 'file'
                            ? sprintf( self::l( 'Upload a file for “%s”.', 'צריך להעלות קובץ עבור „%s”.' ), $f['label'] )
                            : sprintf( self::l( 'Fill in “%s”.', 'צריך למלא את „%s”.' ), $f['label'] ) );
                    return new WP_Error( 'qwoo_fields', $msg );
                }
                continue;
            }
            // Text answers and ticks cost the question's price once given.
            if ( in_array( $f['type'], [ 'text', 'textarea', 'date', 'file' ], true ) ) $a['price'] = (float) $f['price'];
            $answers[] = $a;
        }
        $sig = array_map( static fn( $a ) => [ $a['id'], $a['value'], $a['file']['token'] ?? '', $a['picks'] ?? [] ], $answers );
        // The storefront's own key for these answers (it matches its cart lines by it), else one made here.
        $key = is_string( $in['_key'] ?? null ) && preg_match( '/^[a-z0-9]{6,24}$/', $in['_key'] ) ? $in['_key'] : substr( md5( wp_json_encode( $sig ) ), 0, 12 );
        return [ 'key' => $answers ? $key : '', 'answers' => $answers ];
    }

    /**
     * A Choose-with-quantities answer ({ option id: count }, or "id:n,id:n") checked against the
     * field: [ option id => count ] in the owner's order, or WP_Error. Nothing chosen = [].
     */
    public static function clean_picks( array $f, $raw ) {
        if ( is_string( $raw ) && $raw !== '' ) {
            $parsed = [];
            foreach ( explode( ',', $raw ) as $pair ) {
                $bits = explode( ':', $pair );
                if ( count( $bits ) === 2 ) $parsed[ trim( $bits[0] ) ] = $bits[1];
            }
            $raw = $parsed;
        }
        $raw   = is_array( $raw ) ? $raw : [];
        $out   = [];
        $total = 0;
        foreach ( $f['options'] as $o ) {
            $n = $raw[ $o['id'] ] ?? 0;
            if ( ! is_scalar( $n ) || ! preg_match( '/^\d{1,4}$/', (string) $n ) ) $n = 0;
            $n = (int) $n;
            if ( $n <= 0 ) continue;
            if ( $o['out'] ) return new WP_Error( 'qwoo_fields', sprintf( self::l( '“%s” is sold out right now. Choose another.', '„%s” אזל כרגע. אפשר לבחור אחר.' ), $o['label'] ) );
            if ( $f['per'] && $n > $f['per'] ) return new WP_Error( 'qwoo_fields', sprintf( self::l( 'Up to %1$d of “%2$s”.', 'אפשר עד %1$d מ„%2$s”.' ), $f['per'], $o['label'] ) );
            $out[ $o['id'] ] = $n;
            $total          += $n;
        }
        $known = array_column( $f['options'], 'id' );
        foreach ( $raw as $id => $n ) {
            if ( is_scalar( $n ) && (int) $n > 0 && ! in_array( (string) $id, $known, true ) ) {
                return new WP_Error( 'qwoo_fields', sprintf( self::l( 'One of the choices for “%s” isn\'t there any more. Choose again.', 'אחת הבחירות עבור „%s” כבר לא קיימת. צריך לבחור שוב.' ), $f['label'] ) );
            }
        }
        if ( $total > $f['max'] ) return new WP_Error( 'qwoo_fields', sprintf( self::l( 'Up to %1$d in all for “%2$s”.', 'אפשר עד %1$d בסך הכול עבור „%2$s”.' ), $f['max'], $f['label'] ) );
        if ( $total && $f['min'] && $total < $f['min'] ) return new WP_Error( 'qwoo_fields', sprintf( self::l( 'Choose at least %1$d for “%2$s”.', 'צריך לבחור לפחות %1$d עבור „%2$s”.' ), $f['min'], $f['label'] ) );
        return $out;
    }

    /** "6 × Pistachio, 4 × Salted caramel" (+ "14 of the store's choice" when there is room left). */
    public static function picks_text( array $f, array $picks ): string {
        $names = array_column( $f['options'], 'label', 'id' );
        $parts = [];
        $total = 0;
        foreach ( $picks as $id => $n ) {
            $parts[] = $n . ' × ' . ( $names[ $id ] ?? $id );
            $total  += $n;
        }
        $text = implode( ', ', $parts );
        if ( $total < $f['max'] ) $text .= ' · ' . sprintf( self::l( '%d of the store\'s choice', '%d לבחירת החנות' ), $f['max'] - $total );
        return $text;
    }

    /** add-item with qwoo_fields: the answers go on the cart line; a required question left out stops the add. */
    public static function add_to_cart_data( $data, $request ) {
        $product = wc_get_product( (int) ( $data['id'] ?? 0 ) );
        if ( ! $product ) return $data;
        if ( ! self::effective( $product ) ) return $data;
        $clean = self::clean_answers( $product, $request['qwoo_fields'] ?? null );
        if ( is_wp_error( $clean ) ) {
            throw new RouteException( 'qwoo_fields_answers', esc_html( $clean->get_error_message() ), 400 );
        }
        if ( $clean['answers'] ) {
            $data['cart_item_data'][ self::ITEM ] = $clean;
        }
        return $data;
    }

    /** Other ways in (an old link, WooCommerce's own forms): a product with a required question needs its answers. */
    public static function validate_add( $ok, $product_id, $quantity, $variation_id = 0, $variations = [], $cart_item_data = [] ) {
        if ( ! $ok || ! empty( $cart_item_data[ self::ITEM ]['answers'] ) ) return $ok;
        foreach ( self::effective( (int) $product_id ) as $f ) {
            if ( $f['required'] ) {
                wc_add_notice( self::l( 'Answer this product\'s questions on its page.', 'צריך לענות על השאלות של המוצר בעמוד שלו.' ), 'error' );
                return false;
            }
        }
        return $ok;
    }

    private static function extra( array $answers ): float {
        $sum = 0.0;
        foreach ( $answers as $a ) $sum += (float) ( $a['price'] ?? 0 );
        return round( $sum, wc_get_price_decimals() );
    }

    /**
     * The answers' extra prices, added to the line's product (price, regular and sale price),
     * once per calculation: a price this class set earlier is taken back to its base first.
     */
    public static function set_prices( $cart ) {
        if ( ! $cart instanceof WC_Cart ) return;
        foreach ( $cart->get_cart() as $item ) {
            $answers = $item[ self::ITEM ]['answers'] ?? null;
            if ( ! is_array( $answers ) || ! isset( $item['data'] ) || ! $item['data'] instanceof WC_Product ) continue;
            $extra = self::extra( $answers );
            if ( $extra <= 0 ) continue;
            $p   = $item['data'];
            $oid = spl_object_id( $p );
            $now = [ 'price' => $p->get_price( 'edit' ), 'regular' => $p->get_regular_price( 'edit' ), 'sale' => $p->get_sale_price( 'edit' ) ];
            $was = self::$based[ $oid ] ?? null;
            $base = $was && $was['set'] === $now ? $was['base'] : $now;
            $add  = static fn( $v ) => $v === '' || $v === null ? $v : (string) round( (float) $v + $extra, wc_get_price_decimals() );
            $set  = [ 'price' => $add( $base['price'] === '' ? '0' : $base['price'] ), 'regular' => $add( $base['regular'] ), 'sale' => $add( $base['sale'] ) ];
            $p->set_price( $set['price'] );
            if ( $set['regular'] !== '' && $set['regular'] !== null ) $p->set_regular_price( $set['regular'] );
            if ( $set['sale'] !== '' && $set['sale'] !== null ) $p->set_sale_price( $set['sale'] );
            self::$based[ $oid ] = [ 'base' => $base, 'set' => [ 'price' => $p->get_price( 'edit' ), 'regular' => $p->get_regular_price( 'edit' ), 'sale' => $p->get_sale_price( 'edit' ) ] ];
        }
    }

    private static function shown( array $a ): string {
        $v = (string) ( $a['shown'] ?? $a['value'] );
        return (float) ( $a['price'] ?? 0 ) > 0 ? $v . ' (+' . self::price_text( (float) $a['price'] ) . ')' : $v;
    }

    /** WooCommerce's own cart (and anything that reads it): "Label: answer". */
    public static function item_data( $data, $item ) {
        foreach ( (array) ( $item[ self::ITEM ]['answers'] ?? [] ) as $a ) {
            $data[] = [ 'key' => $a['label'], 'value' => self::shown( $a ) ];
        }
        return $data;
    }

    /** The cart line's answers for the storefront (prices in minor units); the storefront matches lines by key. */
    public static function cart_item_ext( $item ): array {
        $f = is_array( $item ) ? ( $item[ self::ITEM ] ?? null ) : null;
        if ( ! is_array( $f ) || empty( $f['answers'] ) ) return [];
        return [
            'key'     => (string) $f['key'],
            'answers' => array_map( static fn( $a ) => [
                'id' => $a['id'], 'label' => $a['label'], 'type' => $a['type'], 'value' => (string) ( $a['shown'] ?? $a['value'] ),
                'raw' => $a['type'] === 'qty' ? (object) ( $a['picks'] ?? [] ) : ( $a['type'] === 'file' ? 'u:' . ( $a['file']['token'] ?? '' ) : ( $a['type'] === 'choice' ? (string) ( $a['option'] ?? '' ) : ( $a['type'] === 'checkbox' ? true : (string) $a['value'] ) ) ),
                'price' => self::minor( (float) ( $a['price'] ?? 0 ) ),
            ], $f['answers'] ),
        ];
    }

    /* ---------------- orders ---------------- */

    public static function order_line( $item, $cart_item_key, $values ) {
        $answers = $values[ self::ITEM ]['answers'] ?? null;
        if ( ! is_array( $answers ) || ! $answers ) return;
        $item->add_meta_data( self::ORDER_ITEM, $answers, true );
        foreach ( $answers as $a ) {
            $item->add_meta_data( $a['label'], self::shown( $a ) );
        }
    }

    /** An order line's answers for the dashboard: [ { id, label, value, price, file: { name, size, mime } | null } ]. */
    public static function for_order_item( $item ): array {
        $answers = $item instanceof WC_Order_Item_Product ? $item->get_meta( self::ORDER_ITEM ) : null;
        if ( ! is_array( $answers ) ) return [];
        return array_map( static fn( $a ) => [
            'id'    => (string) ( $a['id'] ?? '' ),
            'label' => (string) ( $a['label'] ?? '' ),
            'value' => (string) ( $a['shown'] ?? $a['value'] ?? '' ),
            'price' => (float) ( $a['price'] ?? 0 ),
            'file'  => ! empty( $a['file']['token'] ) ? [
                'name' => (string) $a['file']['name'], 'size' => (int) $a['file']['size'], 'mime' => (string) $a['file']['mime'],
                'kept' => is_file( self::path( (string) $a['file']['token'] ) ),
            ] : null,
        ], $answers );
    }

    /** "Label: answer · Label: answer" for exports. */
    public static function order_item_text( $item ): string {
        return implode( ' · ', array_map( static fn( $a ) => $a['label'] . ': ' . $a['value'] . ( $a['price'] > 0 ? ' (+' . self::price_text( $a['price'] ) . ')' : '' ), self::for_order_item( $item ) ) );
    }

    /** The owner's copy of a file on an order line: { name, mime, data (base64) } or WP_Error. */
    public static function order_file( WC_Order $order, int $item_id, string $field ) {
        $item = $order->get_item( $item_id );
        if ( ! $item instanceof WC_Order_Item_Product ) return new WP_Error( 'qwoo_fields', 'This order line isn\'t there any more.' );
        foreach ( (array) $item->get_meta( self::ORDER_ITEM ) as $a ) {
            if ( ( $a['id'] ?? '' ) !== $field || empty( $a['file']['token'] ) ) continue;
            $path = self::path( (string) $a['file']['token'] );
            if ( ! is_file( $path ) ) return new WP_Error( 'qwoo_fields', 'This file isn\'t kept any more.' );
            return [ 'name' => (string) $a['file']['name'], 'mime' => (string) $a['file']['mime'], 'data' => base64_encode( (string) file_get_contents( $path ) ) ];
        }
        return new WP_Error( 'qwoo_fields', 'This order line has no such file.' );
    }

    /** An order deleted for good: its files go too. */
    public static function order_deleted( $id ) {
        $type = get_post_type( (int) $id );
        if ( $type && ! in_array( $type, [ 'shop_order', 'shop_order_placehold' ], true ) ) return;
        $order = wc_get_order( (int) $id );
        if ( ! $order ) return;
        foreach ( $order->get_items() as $item ) {
            foreach ( (array) $item->get_meta( self::ORDER_ITEM ) as $a ) {
                if ( ! empty( $a['file']['token'] ) ) self::remove_file( (string) $a['file']['token'] );
            }
        }
    }

    /* ---------------- files ---------------- */

    public static function dir(): string {
        return trailingslashit( WP_CONTENT_DIR ) . self::DIR;
    }

    private static function path( string $token ): string {
        return self::dir() . '/' . preg_replace( '/[^a-f0-9]/', '', $token ) . '.bin';
    }

    private static function ensure_dir(): void {
        $dir = self::dir();
        if ( ! is_dir( $dir ) ) wp_mkdir_p( $dir );
        $base = dirname( $dir );
        foreach ( [ $base, $dir ] as $d ) {
            if ( ! is_file( $d . '/index.php' ) ) @file_put_contents( $d . '/index.php', "<?php\n// Silence.\n" ); // phpcs:ignore
            if ( ! is_file( $d . '/.htaccess' ) ) @file_put_contents( $d . '/.htaccess', "Require all denied\nDeny from all\n" ); // phpcs:ignore
            if ( ! is_file( $d . '/web.config' ) ) @file_put_contents( $d . '/web.config', '<?xml version="1.0"?><configuration><system.webServer><authorization><deny users="*" /></authorization></system.webServer></configuration>' ); // phpcs:ignore
        }
    }

    public static function file_info( string $token ): ?array {
        $json = self::dir() . '/' . preg_replace( '/[^a-f0-9]/', '', $token ) . '.json';
        if ( ! is_file( $json ) || ! is_file( self::path( $token ) ) ) return null;
        $info = json_decode( (string) file_get_contents( $json ), true );
        return is_array( $info ) ? $info : null;
    }

    private static function remove_file( string $token ): void {
        $token = preg_replace( '/[^a-f0-9]/', '', $token );
        @unlink( self::path( $token ) ); // phpcs:ignore
        @unlink( self::dir() . '/' . $token . '.json' ); // phpcs:ignore
    }

    public static function routes() {
        register_rest_route( 'qwoo/v1', '/field-file', [
            'methods'             => 'POST',
            'callback'            => [ __CLASS__, 'rest_upload' ],
            'permission_callback' => '__return_true',
        ] );
    }

    /** PDFs that run something when opened (scripts, launching programs, files inside) are refused. */
    public static function pdf_ok( string $bytes ): bool {
        if ( strncmp( $bytes, '%PDF-', 5 ) !== 0 ) return false;
        if ( strpos( substr( $bytes, -2048 ), '%%EOF' ) === false ) return false;
        return ! preg_match( '#/(JavaScript|JS|Launch|EmbeddedFiles?|RichMedia|XFA|SubmitForm|ImportData|GoToE)\b#', $bytes );
    }

    /**
     * A shopper's file for a question: { product, field, name, data: "data:<type>;base64,…" }.
     * Photos (JPG, PNG, WebP) are made again as a new image; PDFs are checked. → { file: "u:<token>", name, size }.
     */
    public static function rest_upload( WP_REST_Request $r ) {
        $limit = qwoo_rate_limit_check( 'field_file', 20, HOUR_IN_SECONDS );
        if ( is_wp_error( $limit ) ) return $limit;
        $err     = static fn( string $msg, int $status = 400 ) => new WP_Error( 'qwoo_field_file', $msg, [ 'status' => $status ] );
        $product = wc_get_product( (int) $r->get_param( 'product' ) );
        $field   = null;
        foreach ( $product ? self::effective( $product ) : [] as $f ) {
            if ( $f['id'] === (string) $r->get_param( 'field' ) && $f['type'] === 'file' ) $field = $f;
        }
        if ( ! $field ) return $err( self::l( 'Files can\'t be added here.', 'אי אפשר להוסיף כאן קובץ.' ), 403 );
        $data = (string) $r->get_param( 'data' );
        if ( ! preg_match( '#^data:(image/jpeg|image/png|image/webp|application/pdf);base64,([A-Za-z0-9+/=]+)$#', $data, $m ) ) {
            return $err( self::wrong_type( $field['accept'] ) );
        }
        $is_pdf = $m[1] === 'application/pdf';
        if ( ( $is_pdf && $field['accept'] === 'image' ) || ( ! $is_pdf && $field['accept'] === 'pdf' ) ) return $err( self::wrong_type( $field['accept'] ) );
        $bytes = base64_decode( $m[2], true );
        $max   = (int) round( (float) $field['max'] * 1048576 );
        if ( $bytes === false || $bytes === '' ) return $err( self::wrong_type( $field['accept'] ) );
        if ( strlen( $bytes ) > $max ) {
            return $err( sprintf( self::l( 'The file is too big. Up to %s MB.', 'הקובץ גדול מדי. עד %s MB.' ), rtrim( rtrim( number_format( (float) $field['max'], 1, '.', '' ), '0' ), '.' ) ) );
        }
        $name = sanitize_file_name( wp_basename( (string) $r->get_param( 'name' ) ) );
        $name = mb_substr( preg_replace( '/\.[^.]*$/', '', $name ) ?: 'file', 0, 60 );
        self::ensure_dir();
        $token = bin2hex( random_bytes( 16 ) );
        $path  = self::path( $token );
        if ( $is_pdf ) {
            if ( ! self::pdf_ok( $bytes ) ) return $err( self::l( 'This PDF can\'t be used. Save it again as a plain PDF and try again.', 'אי אפשר להשתמש בקובץ ה-PDF הזה. כדאי לשמור אותו שוב כ-PDF רגיל ולנסות שוב.' ) );
            file_put_contents( $path, $bytes );
            $mime = 'application/pdf';
            $name .= '.pdf';
        } else {
            $info = @getimagesizefromstring( $bytes ); // phpcs:ignore
            if ( ! $info || ! in_array( $info[2] ?? 0, [ IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP ], true ) || $info[0] < 10 || $info[1] < 10 || $info[0] * $info[1] > 60000000 ) {
                return $err( self::l( 'This file isn\'t a photo we can use.', 'אי אפשר להשתמש בקובץ הזה.' ) );
            }
            if ( ! function_exists( 'wp_tempnam' ) ) require_once ABSPATH . 'wp-admin/includes/file.php';
            $tmp = wp_tempnam( 'qwoo-field' );
            file_put_contents( $tmp, $bytes );
            $editor = wp_get_image_editor( $tmp );
            if ( is_wp_error( $editor ) ) {
                @unlink( $tmp ); // phpcs:ignore
                return $err( self::l( 'This file isn\'t a photo we can use.', 'אי אפשר להשתמש בקובץ הזה.' ) );
            }
            $editor->resize( self::FILE_SIDE, self::FILE_SIDE, false );
            $png  = ( $info[2] ?? 0 ) === IMAGETYPE_PNG;
            $mime = $png ? 'image/png' : 'image/jpeg';
            if ( ! $png ) $editor->set_quality( 90 );
            $saved = $editor->save( $tmp . ( $png ? '.png' : '.jpg' ), $mime );
            @unlink( $tmp ); // phpcs:ignore
            if ( is_wp_error( $saved ) || empty( $saved['path'] ) || ! @rename( $saved['path'], $path ) ) { // phpcs:ignore
                if ( ! is_wp_error( $saved ) && ! empty( $saved['path'] ) ) @unlink( $saved['path'] ); // phpcs:ignore
                return $err( self::l( 'The file couldn\'t be saved. Try again.', 'לא הצלחנו לשמור את הקובץ. כדאי לנסות שוב.' ), 500 );
            }
            $name .= $png ? '.png' : '.jpg';
        }
        $size = (int) filesize( $path );
        file_put_contents( self::dir() . '/' . $token . '.json', wp_json_encode( [
            'product' => self::product_id( $product ), 'field' => $field['id'], 'name' => $name, 'mime' => $mime, 'size' => $size, 'time' => time(),
        ] ) );
        return rest_ensure_response( [ 'file' => 'u:' . $token, 'name' => $name, 'size' => $size ] );
    }

    private static function wrong_type( string $accept ): string {
        if ( $accept === 'image' ) return self::l( 'Choose a JPG or PNG photo.', 'צריך לבחור תמונת JPG או PNG.' );
        if ( $accept === 'pdf' ) return self::l( 'Choose a PDF file.', 'צריך לבחור קובץ PDF.' );
        return self::l( 'Choose a photo (JPG or PNG) or a PDF.', 'צריך לבחור תמונה (JPG או PNG) או קובץ PDF.' );
    }

    /** Files no order line uses, a week after they were added (checked once a day, on the store's run). */
    public static function cleanup( $until = 0 ) {
        if ( get_transient( 'qwoo_fields_clean' ) ) return;
        set_transient( 'qwoo_fields_clean', 1, DAY_IN_SECONDS );
        self::clean_loose( time() - self::KEEP_LOOSE );
    }

    public static function clean_loose( int $before ): int {
        global $wpdb;
        $n = 0;
        foreach ( array_slice( glob( self::dir() . '/*.json' ) ?: [], 0, 500 ) as $json ) {
            $token = basename( $json, '.json' );
            $info  = json_decode( (string) file_get_contents( $json ), true );
            if ( (int) ( $info['time'] ?? 0 ) > $before ) continue;
            $used = $wpdb->get_var( $wpdb->prepare(
                "SELECT meta_id FROM {$wpdb->prefix}woocommerce_order_itemmeta WHERE meta_key = %s AND meta_value LIKE %s LIMIT 1",
                self::ORDER_ITEM, '%' . $wpdb->esc_like( $token ) . '%'
            ) );
            if ( $used ) continue;
            self::remove_file( $token );
            $n++;
        }
        return $n;
    }

    /* ---------------- store copy file ---------------- */

    /** For the store copy file: the product's own questions, or null. */
    public static function export_product( int $id ): ?array {
        $own = self::own( $id );
        return $own['fields'] || $own['off'] || $own['limits'] ? $own : null;
    }

    public static function import_product( int $id, $in ): void {
        if ( ! is_array( $in ) ) {
            delete_post_meta( $id, self::META );
            return;
        }
        self::write_own( $id, [
            'limits' => self::clean_limits( $in['limits'] ?? [] ),
            'fields' => self::clean_list( $in['fields'] ?? [] ),
            'off'    => array_values( array_filter( array_map( 'strval', (array) ( $in['off'] ?? [] ) ), static fn( $x ) => preg_match( '/^[a-z0-9]{4,16}$/', $x ) ) ),
        ] );
    }
}

Qwoo_Product_Fields::init();
