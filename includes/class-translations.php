<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Translations of store data into the extra languages (premium addon):
 * one product, category or post, with its texts per language in meta
 * "_qwoo_i18n" ({ lang: { field: text } }). Price, stock and SKU stay one.
 *
 * When the storefront asks in an extra language (header X-Qwoo-Lang,
 * Qwoo_Store_Language::request_lang()), WooCommerce's getters and terms give
 * the translated texts, so the Store API, the cart, SEO and emails sent in
 * that request follow without changes. A missing translation shows the main
 * language's text.
 *
 * Product attributes: a value is a term (pa_* taxonomy), so it uses the term
 * meta like a category. An attribute's own name lives in WooCommerce's table,
 * so its translations are in the option "qwoo_attr_i18n" ({ id: { lang: name } }),
 * shown through wc_attribute_label() and the Store API's attribute routes
 * (never through WooCommerce's label cache, which isn't per language).
 */
class Qwoo_Translations {

    const META = '_qwoo_i18n';
    const ATTR_OPTION = 'qwoo_attr_i18n';

    /** Fields per kind, with their sanitizer (text / html). */
    const FIELDS = [
        'product'  => [ 'name' => 'text', 'short_description' => 'html', 'description' => 'html', 'seo_title' => 'text', 'seo_description' => 'text' ],
        'term'     => [ 'name' => 'text', 'description' => 'html', 'seo_title' => 'text', 'seo_description' => 'text' ],
        'post'     => [ 'title' => 'text', 'content' => 'html', 'excerpt' => 'text', 'seo_title' => 'text', 'seo_description' => 'text' ],
    ];

    public static function init() {
        add_action( 'rest_api_init', [ __CLASS__, 'maybe_hook' ], 5 );
        // In every language (also the main one): a cart line added on a page in another language names the option there.
        add_filter( 'rest_request_before_callbacks', [ __CLASS__, 'cart_option_keys' ], 5, 3 );
    }

    /**
     * Adding to the cart: the storefront names a shared option by what the shopper saw ("Size" on /en/, "מידה" on
     * the main pages), and the Store API only knows the name in the request's language. A cart kept in the browser
     * can be sent again from a page in another language, so a name in any of the store's languages becomes the
     * option's own key (attribute_pa_x), which every language accepts.
     */
    public static function cart_option_keys( $response, $handler, $request ) {
        if ( ! $request instanceof WP_REST_Request || ! preg_match( '#^/wc/store(/v\d+)?/cart/add-item$#', $request->get_route() ) ) {
            return $response;
        }
        $given = $request['variation'];
        if ( ! is_array( $given ) || ! $given || ! function_exists( 'wc_get_attribute_taxonomies' ) ) {
            return $response;
        }
        $keys = [];
        foreach ( wc_get_attribute_taxonomies() as $tax ) {
            $key = 'attribute_pa_' . $tax->attribute_name;
            $keys[ mb_strtolower( (string) $tax->attribute_label ) ] = $key;
            foreach ( self::attr_names( (int) $tax->attribute_id ) as $name ) {
                $keys[ mb_strtolower( (string) $name ) ] ??= $key;
            }
        }
        $changed = false;
        foreach ( $given as $i => $row ) {
            $name = is_array( $row ) && is_scalar( $row['attribute'] ?? null ) ? mb_strtolower( trim( (string) $row['attribute'] ) ) : '';
            if ( $name !== '' && isset( $keys[ $name ] ) && strpos( $name, 'attribute_' ) !== 0 ) {
                $given[ $i ]['attribute'] = $keys[ $name ];
                $changed                  = true;
            }
        }
        if ( $changed ) {
            $request['variation'] = $given;
        }
        return $response;
    }

    /** Hooks the getters only for a storefront request in an extra language. */
    public static function maybe_hook() {
        $uri = (string) ( $_SERVER['REQUEST_URI'] ?? '' );
        if ( strpos( $uri, '/qwoo/v1/platform' ) !== false || Qwoo_Store_Language::request_lang() === '' ) {
            return;
        }
        // WordPress' and WooCommerce's own messages (cart, checkout) in that language too.
        switch_to_locale( Qwoo_Store_Language::LANGS[ Qwoo_Store_Language::request_lang() ] );
        foreach ( [ 'name', 'description', 'short_description' ] as $field ) {
            add_filter( "woocommerce_product_get_{$field}", static fn( $value, $product ) => self::product_text( $product, $field, $value ), 20, 2 );
        }
        add_filter( 'woocommerce_product_variation_get_name', [ __CLASS__, 'variation_name' ], 20, 2 );
        add_filter( 'get_term', [ __CLASS__, 'term' ], 20, 2 );
        add_filter( 'get_terms', static fn( $terms ) => is_array( $terms ) ? array_map( static fn( $t ) => $t instanceof WP_Term ? self::term( $t, $t->taxonomy ) : $t, $terms ) : $terms, 20 );
        // Product attribute names (options on the product page, details, cart lines, order lines, emails).
        add_filter( 'woocommerce_attribute_label', [ __CLASS__, 'attr_label' ], 20, 2 );
        add_filter( 'rest_request_after_callbacks', [ __CLASS__, 'attr_rest' ], 20, 3 );
    }

    /* ---------------- reading ---------------- */

    /** { lang: { field: text } } of a product / post (or term with $is_term). */
    public static function get( $id, $is_term = false ) {
        $raw = $is_term ? get_term_meta( (int) $id, self::META, true ) : get_post_meta( (int) $id, self::META, true );
        return is_array( $raw ) ? $raw : [];
    }

    /** One field in a language ('' when not translated). */
    public static function field( $id, $lang, $field, $is_term = false ) {
        return (string) ( self::get( $id, $is_term )[ $lang ][ $field ] ?? '' );
    }

    private static function product_text( $product, $field, $value ) {
        $lang = Qwoo_Store_Language::request_lang();
        $text = $lang !== '' && $product instanceof WC_Product ? self::field( $product->get_id(), $lang, $field ) : '';
        return $text !== '' ? $text : $value;
    }

    /** "Shirt - S" with the parent's translated name and translated option values ("חולצה - קטן"). */
    public static function variation_name( $value, $variation ) {
        $lang   = Qwoo_Store_Language::request_lang();
        $parent = $variation instanceof WC_Product_Variation ? (int) $variation->get_parent_id() : 0;
        $main   = $parent ? (string) get_post_field( 'post_title', $parent ) : '';
        if ( $main === '' || strpos( (string) $value, $main ) !== 0 ) {
            return $value;
        }
        $name   = self::field( $parent, $lang, 'name' );
        $suffix = substr( (string) $value, strlen( $main ) );
        if ( strpos( $suffix, ' - ' ) === 0 ) {
            $parts = array_map( 'trim', explode( ',', substr( $suffix, 3 ) ) );
            foreach ( $variation->get_attributes() as $taxonomy => $slug ) {
                if ( strpos( (string) $taxonomy, 'pa_' ) !== 0 || $slug === '' ) {
                    continue;
                }
                $id = (int) self::raw_term_id( $taxonomy, $slug );
                $tr = $id ? self::field( $id, $lang, 'name', true ) : '';
                if ( $tr === '' ) {
                    continue;
                }
                $was = self::raw_term_name( $id );
                foreach ( $parts as $i => $part ) {
                    if ( $was !== '' && $part === $was ) {
                        $parts[ $i ] = $tr;
                    }
                }
            }
            $suffix = ' - ' . implode( ', ', $parts );
        }
        return ( $name !== '' ? $name : $main ) . $suffix;
    }

    /** A term's id and main-language name straight from the table (get_term is translated in these requests). */
    private static function raw_term_id( $taxonomy, $slug ) {
        global $wpdb;
        return $wpdb->get_var( $wpdb->prepare( "SELECT t.term_id FROM {$wpdb->terms} t JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id WHERE tt.taxonomy = %s AND t.slug = %s LIMIT 1", $taxonomy, $slug ) );
    }

    private static function raw_term_name( $id ) {
        global $wpdb;
        return html_entity_decode( (string) $wpdb->get_var( $wpdb->prepare( "SELECT name FROM {$wpdb->terms} WHERE term_id = %d", $id ) ), ENT_QUOTES );
    }

    /* ---------------- product attribute names ---------------- */

    /** { lang: name } of a shared attribute. */
    public static function attr_names( $id ) {
        $all = get_option( self::ATTR_OPTION, [] );
        return is_array( $all ) && is_array( $all[ (int) $id ] ?? null ) ? $all[ (int) $id ] : [];
    }

    /** wc_attribute_label() in the shopper's language (shared attributes only; a product's own stays as typed). @shop-only a WooCommerce filter calls it. */
    public static function attr_label( $label, $name ) {
        if ( ! is_string( $name ) || strpos( $name, 'pa_' ) !== 0 ) {
            return $label;
        }
        $id = (int) wc_attribute_taxonomy_id_by_name( $name );
        $tr = $id ? (string) ( self::attr_names( $id )[ Qwoo_Store_Language::request_lang() ] ?? '' ) : '';
        return $tr !== '' ? $tr : $label;
    }

    /** The Store API's attribute list and attribute (the Filters block's names) in the shopper's language. */
    public static function attr_rest( $response, $handler, $request ) {
        if ( ! ( $response instanceof WP_REST_Response ) || ! ( $request instanceof WP_REST_Request ) ) {
            return $response;
        }
        if ( ! preg_match( '#^/wc/store(/v\d+)?/products/attributes(/\d+)?$#', (string) $request->get_route() ) ) {
            return $response;
        }
        $lang = Qwoo_Store_Language::request_lang();
        $data = $response->get_data();
        $one  = is_array( $data ) && isset( $data['id'] );
        $list = $one ? [ $data ] : ( is_array( $data ) ? $data : [] );
        foreach ( $list as $i => $item ) {
            $tr = is_array( $item ) && isset( $item['id'] ) ? (string) ( self::attr_names( (int) $item['id'] )[ $lang ] ?? '' ) : '';
            if ( $tr !== '' ) {
                $list[ $i ]['name'] = $tr;
            }
        }
        $response->set_data( $one ? $list[0] : $list );
        return $response;
    }

    /**
     * Saves an attribute's name per language ({ lang: name }; null = leave as is). Languages not sent are kept;
     * a language sent empty is removed.
     */
    public static function save_attr_names( $id, $input ) {
        if ( ! is_array( $input ) || ! Qwoo_Store_Language::allowed() ) {
            return;
        }
        $all  = get_option( self::ATTR_OPTION, [] );
        $all  = is_array( $all ) ? $all : [];
        $mine = self::attr_names( $id );
        foreach ( Qwoo_Store_Language::extra() as $lang ) {
            if ( ! array_key_exists( $lang, $input ) ) {
                continue;
            }
            $value = is_array( $input[ $lang ] ) ? ( $input[ $lang ]['name'] ?? '' ) : $input[ $lang ];
            $value = is_scalar( $value ) ? mb_substr( trim( sanitize_text_field( (string) $value ) ), 0, 50 ) : '';
            if ( $value !== '' ) {
                $mine[ $lang ] = $value;
            } else {
                unset( $mine[ $lang ] );
            }
        }
        if ( $mine ) {
            $all[ (int) $id ] = $mine;
        } else {
            unset( $all[ (int) $id ] );
        }
        update_option( self::ATTR_OPTION, $all, false );
    }

    /** An attribute removed: its names go too. */
    public static function forget_attr( $id ) {
        $all = get_option( self::ATTR_OPTION, [] );
        if ( is_array( $all ) && isset( $all[ (int) $id ] ) ) {
            unset( $all[ (int) $id ] );
            update_option( self::ATTR_OPTION, $all, false );
        }
    }

    /** What the dashboard edits: { lang: { name } } for the store's extra languages. */
    public static function attr_for_dashboard( $id ) {
        $mine = self::attr_names( $id );
        $out  = [];
        foreach ( Qwoo_Store_Language::extra() as $lang ) {
            $out[ $lang ] = [ 'name' => (string) ( $mine[ $lang ] ?? '' ) ];
        }
        return (object) $out;
    }

    /** A value's translations for the dashboard: { lang: { name } }. */
    public static function value_for_dashboard( $term_id ) {
        $all = self::get( $term_id, true );
        $out = [];
        foreach ( Qwoo_Store_Language::extra() as $lang ) {
            $out[ $lang ] = [ 'name' => (string) ( $all[ $lang ]['name'] ?? '' ) ];
        }
        return (object) $out;
    }

    /** Saves a value's names per language ({ lang: { name } } or { lang: name }), keeping anything else of that language. */
    public static function save_value( $term_id, $input ) {
        if ( ! is_array( $input ) || ! Qwoo_Store_Language::allowed() ) {
            return;
        }
        $all = self::get( $term_id, true );
        foreach ( Qwoo_Store_Language::extra() as $lang ) {
            if ( ! array_key_exists( $lang, $input ) ) {
                continue;
            }
            $value = is_array( $input[ $lang ] ) ? ( $input[ $lang ]['name'] ?? '' ) : $input[ $lang ];
            $value = is_scalar( $value ) ? mb_substr( trim( sanitize_text_field( (string) $value ) ), 0, 100 ) : '';
            if ( $value !== '' ) {
                $all[ $lang ]['name'] = $value;
            } else {
                unset( $all[ $lang ]['name'] );
                if ( empty( $all[ $lang ] ) ) {
                    unset( $all[ $lang ] );
                }
            }
        }
        $all ? update_term_meta( (int) $term_id, self::META, $all ) : delete_term_meta( (int) $term_id, self::META );
    }

    public static function term( $term, $taxonomy ) {
        if ( ! ( $term instanceof WP_Term ) || ! ( in_array( $taxonomy, [ 'product_cat', 'product_tag', 'category' ], true ) || strpos( (string) $taxonomy, 'pa_' ) === 0 ) ) {
            return $term;
        }
        $tr = self::get( $term->term_id, true )[ Qwoo_Store_Language::request_lang() ] ?? [];
        if ( ! empty( $tr['name'] ) ) {
            $term->name = (string) $tr['name'];
        }
        if ( ! empty( $tr['description'] ) ) {
            $term->description = (string) $tr['description'];
        }
        return $term;
    }

    /* ---------------- saving (dashboard) ---------------- */

    /**
     * Cleans { lang: { field: value } } for a kind: only the store's extra
     * languages and the kind's fields. Empty fields are dropped.
     */
    public static function clean( $kind, $input ) {
        $out    = [];
        $fields = self::FIELDS[ $kind ] ?? [];
        foreach ( (array) $input as $lang => $values ) {
            if ( ! in_array( $lang, Qwoo_Store_Language::extra(), true ) || ! is_array( $values ) ) {
                continue;
            }
            foreach ( $fields as $field => $type ) {
                $value = $values[ $field ] ?? '';
                if ( ! is_scalar( $value ) ) {
                    continue;
                }
                $value = $type === 'html'
                    ? trim( wp_kses_post( (string) $value ) )
                    : mb_substr( trim( sanitize_text_field( (string) $value ) ), 0, $field === 'seo_description' ? 320 : 200 );
                if ( $value !== '' ) {
                    $out[ $lang ][ $field ] = $value;
                }
            }
        }
        return $out;
    }

    /** Saves a translation set (null = leave as is). Languages not sent are kept. */
    public static function save( $kind, $id, $input, $is_term = false ) {
        if ( $input === null || ! Qwoo_Store_Language::allowed() ) {
            return;
        }
        $clean = self::clean( $kind, $input );
        $all   = self::get( $id, $is_term );
        foreach ( Qwoo_Store_Language::extra() as $lang ) {
            if ( array_key_exists( $lang, (array) $input ) ) {
                if ( isset( $clean[ $lang ] ) ) {
                    $all[ $lang ] = $clean[ $lang ];
                } else {
                    unset( $all[ $lang ] );
                }
            }
        }
        if ( $is_term ) {
            $all ? update_term_meta( (int) $id, self::META, $all ) : delete_term_meta( (int) $id, self::META );
        } else {
            $all ? update_post_meta( (int) $id, self::META, $all ) : delete_post_meta( (int) $id, self::META );
        }
    }

    /** What the dashboard edits: { lang: { field: value } } for the store's extra languages. */
    public static function for_dashboard( $kind, $id, $is_term = false ) {
        $all = self::get( $id, $is_term );
        $out = [];
        foreach ( Qwoo_Store_Language::extra() as $lang ) {
            foreach ( array_keys( self::FIELDS[ $kind ] ) as $field ) {
                $out[ $lang ][ $field ] = (string) ( $all[ $lang ][ $field ] ?? '' );
            }
        }
        return (object) $out;
    }
}
