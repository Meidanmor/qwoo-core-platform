<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * The shop's part of a store file (Qwoo_Store_Package_Base has the rest): products with their options,
 * categories and tags, discount codes, shipping, taxes and Openly Courses.
 */
class Qwoo_Store_Package extends Qwoo_Store_Package_Base {

    const PARTS         = [ 'builder', 'products', 'blog', 'coupons', 'settings', 'appointments', 'marketing', 'courses' ];

    /** WooCommerce settings that come along (the move's list without the shop's own address). */
    const SETTINGS = [
        'woocommerce_default_country', 'woocommerce_currency', 'woocommerce_currency_pos', 'qwoo_currency_show', 'woocommerce_price_thousand_sep',
        'woocommerce_price_decimal_sep', 'woocommerce_price_num_decimals', 'woocommerce_weight_unit', 'woocommerce_dimension_unit',
        'woocommerce_allowed_countries', 'woocommerce_all_except_countries', 'woocommerce_specific_allowed_countries',
        'woocommerce_ship_to_countries', 'woocommerce_specific_ship_to_countries', 'woocommerce_default_customer_address',
        'woocommerce_calc_taxes', 'woocommerce_prices_include_tax', 'woocommerce_tax_based_on', 'woocommerce_shipping_tax_class',
        'woocommerce_tax_round_at_subtotal', 'woocommerce_tax_display_shop', 'woocommerce_tax_display_cart', 'woocommerce_tax_total_display',
        'woocommerce_enable_coupons', 'woocommerce_calc_discounts_sequentially', 'woocommerce_manage_stock', 'woocommerce_hold_stock_minutes',
        'woocommerce_notify_low_stock', 'woocommerce_notify_no_stock', 'woocommerce_notify_low_stock_amount', 'woocommerce_notify_no_stock_amount',
        'woocommerce_hide_out_of_stock_items', 'woocommerce_stock_format', 'woocommerce_enable_guest_checkout',
        'woocommerce_enable_checkout_login_reminder', 'woocommerce_enable_signup_and_login_from_checkout',
        'woocommerce_enable_myaccount_registration', 'woocommerce_enable_shipping_calc', 'woocommerce_shipping_cost_requires_address',
        'woocommerce_ship_to_destination',
    ];

    /** Export steps per part, in order (settings first: the import needs the languages before the rest). */
    const STEPS = [
        'settings' => [ 'settings' ],
        'products' => [ 'attributes', 'product_cat', 'product_tag', 'products' ],
        'coupons'  => [ 'coupons' ],
        'blog'     => [ 'post_categories', 'posts' ],
        'appointments' => [ 'appointments' ],
        'marketing'    => [ 'marketing' ],
        'courses'      => [ 'courses' ],
        'builder'  => [ 'builder' ],
    ];

    const PRODUCT_STATUSES = [ 'publish', 'draft', 'pending', 'private' ];

    protected static function date( $date ) {
        return $date instanceof WC_DateTime ? $date->getTimestamp() : null;
    }

    protected static function ex_shop_settings(): array {
        $zones = [];
        $all   = WC_Shipping_Zones::get_zones();
        $rest  = new WC_Shipping_Zone( 0 );
        $all[] = [ 'zone_id' => 0, 'zone_name' => $rest->get_zone_name(), 'zone_order' => 0, 'zone_locations' => $rest->get_zone_locations(), 'shipping_methods' => $rest->get_shipping_methods() ];
        foreach ( $all as $z ) {
            $methods = [];
            foreach ( (array) $z['shipping_methods'] as $m ) {
                $methods[] = [ 'method_id' => $m->id, 'enabled' => $m->enabled === 'yes', 'order' => (int) $m->method_order, 'title' => (string) $m->title, 'settings' => (array) $m->instance_settings ];
            }
            $zones[] = [
                'id'        => (int) $z['zone_id'],
                'name'      => (string) $z['zone_name'],
                'order'     => (int) $z['zone_order'],
                'locations' => array_map( static fn( $l ) => [ 'code' => (string) $l->code, 'type' => (string) $l->type ], (array) $z['zone_locations'] ),
                'methods'   => $methods,
            ];
        }
        $classes = [];
        foreach ( WC()->shipping()->get_shipping_classes() as $c ) {
            $classes[] = [ 'id' => (int) $c->term_id, 'name' => $c->name, 'slug' => $c->slug, 'description' => $c->description ];
        }
        global $wpdb;
        $rates = [];
        foreach ( $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}woocommerce_tax_rates ORDER BY tax_rate_order, tax_rate_id", ARRAY_A ) as $r ) {
            $locations = $wpdb->get_results( $wpdb->prepare( "SELECT location_code, location_type FROM {$wpdb->prefix}woocommerce_tax_rate_locations WHERE tax_rate_id = %d", $r['tax_rate_id'] ), ARRAY_A );
            $pick      = static fn( $type ) => array_values( array_map( static fn( $l ) => $l['location_code'], array_filter( $locations, static fn( $l ) => $l['location_type'] === $type ) ) );
            $rates[]   = [
                'id' => (int) $r['tax_rate_id'], 'country' => (string) $r['tax_rate_country'], 'state' => (string) $r['tax_rate_state'],
                'rate' => (string) $r['tax_rate'], 'name' => (string) $r['tax_rate_name'], 'priority' => (int) $r['tax_rate_priority'],
                'compound' => (bool) $r['tax_rate_compound'], 'shipping' => (bool) $r['tax_rate_shipping'], 'order' => (int) $r['tax_rate_order'],
                'class' => (string) $r['tax_rate_class'], 'postcodes' => $pick( 'postcode' ), 'cities' => $pick( 'city' ),
            ];
        }
        $tax_classes = [];
        foreach ( WC_Tax::get_tax_classes() as $name ) {
            $tax_classes[] = [ 'name' => $name, 'slug' => sanitize_title( $name ) ];
        }
        return [ 'zones' => $zones, 'shipping_classes' => $classes, 'tax_classes' => $tax_classes, 'tax_rates' => $rates ];
    }

    protected static function ex_attributes() {
        $items = [];
        foreach ( wc_get_attribute_taxonomies() as $a ) {
            $taxonomy = wc_attribute_taxonomy_name( $a->attribute_name );
            $terms    = get_terms( [ 'taxonomy' => $taxonomy, 'hide_empty' => false, 'orderby' => 'menu_order' ] );
            $items[]  = [
                'id' => (int) $a->attribute_id, 'name' => (string) $a->attribute_label, 'slug' => (string) $a->attribute_name,
                'type' => (string) $a->attribute_type, 'order_by' => (string) $a->attribute_orderby,
                // Names in the extra languages: the option's own ({ lang: { name } }) and each value's (term meta).
                'i18n' => (object) array_map( static fn( $n ) => [ 'name' => (string) $n ], Qwoo_Translations::attr_names( (int) $a->attribute_id ) ),
                'terms' => is_wp_error( $terms ) ? [] : array_map( static fn( $t ) => [ 'id' => (int) $t->term_id, 'name' => $t->name, 'slug' => $t->slug, 'description' => $t->description, 'order' => (int) get_term_meta( $t->term_id, 'order', true ), 'i18n' => (object) Qwoo_Translations::get( (int) $t->term_id, true ), 'swatch' => self::swatch( (int) $t->term_id ) ], $terms ),
            ];
        }
        self::put( 'attributes.json', [ 'items' => $items, 'next' => null ] );
        self::$ex['counts']['attributes'] = count( $items );
        return true;
    }

    /** A value's colour swatch for the file (Qwoo_Swatches): colours, and its picture as a media reference. */
    protected static function swatch( int $term_id ) {
        $v = Qwoo_Swatches::get( $term_id );
        if ( ! empty( $v['img'] ) ) $v['img'] = self::image( (int) $v['img'] );
        return $v ?: null;
    }

    protected static function ex_product_cat() {
        return self::terms_step( 'product_cat', 'product_cat' );
    }

    protected static function ex_product_tag() {
        return self::terms_step( 'product_tag', 'product_tag' );
    }

    protected static function stock_fields( WC_Product $p ) {
        return [
            'sku' => $p->get_sku( 'edit' ), 'regular_price' => $p->get_regular_price( 'edit' ), 'sale_price' => $p->get_sale_price( 'edit' ),
            'date_on_sale_from' => self::date( $p->get_date_on_sale_from( 'edit' ) ), 'date_on_sale_to' => self::date( $p->get_date_on_sale_to( 'edit' ) ),
            'tax_status' => $p->get_tax_status( 'edit' ), 'tax_class' => $p->get_tax_class( 'edit' ), 'manage_stock' => $p->get_manage_stock( 'edit' ),
            'stock_quantity' => $p->get_stock_quantity( 'edit' ), 'stock_status' => $p->get_stock_status( 'edit' ), 'backorders' => $p->get_backorders( 'edit' ),
            'low_stock_amount' => $p->get_low_stock_amount( 'edit' ), 'weight' => $p->get_weight( 'edit' ), 'length' => $p->get_length( 'edit' ),
            'width' => $p->get_width( 'edit' ), 'height' => $p->get_height( 'edit' ), 'shipping_class' => $p->get_shipping_class(),
            'virtual' => $p->get_virtual( 'edit' ), 'downloadable' => $p->get_downloadable( 'edit' ),
        ];
    }

    protected static function product_attributes( WC_Product $p ) {
        $out = [];
        foreach ( $p->get_attributes() as $key => $a ) {
            if ( ! $a instanceof WC_Product_Attribute ) continue;
            $options = $a->is_taxonomy()
                ? array_map( static fn( $t ) => [ 'slug' => $t->slug, 'name' => $t->name ], $a->get_terms() ?: [] )
                : array_map( static fn( $o ) => [ 'slug' => $o, 'name' => $o ], $a->get_options() );
            $out[] = [
                'key' => (string) $key, 'name' => $a->is_taxonomy() ? wc_attribute_label( $a->get_name() ) : $a->get_name(),
                'taxonomy' => $a->is_taxonomy() ? substr( $a->get_name(), 3 ) : '', 'options' => array_values( $options ),
                'visible' => $a->get_visible(), 'variation' => $a->get_variation(), 'position' => $a->get_position(),
            ];
        }
        return $out;
    }

    protected static function ex_products() {
        return self::paged( 'products', static fn( $after, $limit ) => self::post_ids( 'product', self::PRODUCT_STATUSES, $after, $limit ), static function ( $id ) {
            $p = wc_get_product( $id );
            if ( ! $p ) return null;
            // A service's product is made again by its service (the Appointments part).
            if ( class_exists( 'Qwoo_Appointments' ) && in_array( $id, Qwoo_Appointments::product_ids(), true ) ) return null;
            $gallery = array_values( array_filter( array_map( [ __CLASS__, 'image' ], $p->get_gallery_image_ids( 'edit' ) ) ) );
            // The gallery's full order with videos (Qwoo_Media_Support), when it has any.
            $order = array_filter( array_map( 'absint', explode( ',', (string) $p->get_meta( Qwoo_Media_Support::GALLERY_META ) ) ) );
            $item = [
                'id' => $id, 'type' => $p->get_type(), 'name' => $p->get_name( 'edit' ), 'slug' => $p->get_slug( 'edit' ),
                'status' => $p->get_status( 'edit' ), 'featured' => $p->get_featured( 'edit' ), 'catalog_visibility' => $p->get_catalog_visibility( 'edit' ),
                'description' => self::text_images( $p->get_description( 'edit' ) ), 'short_description' => self::text_images( $p->get_short_description( 'edit' ) ),
                'sold_individually' => $p->get_sold_individually( 'edit' ), 'reviews_allowed' => $p->get_reviews_allowed( 'edit' ),
                'purchase_note' => $p->get_purchase_note( 'edit' ), 'menu_order' => $p->get_menu_order( 'edit' ),
                'date_created' => self::date( $p->get_date_created( 'edit' ) ),
                'categories' => array_map( 'intval', $p->get_category_ids( 'edit' ) ), 'tags' => array_map( 'intval', $p->get_tag_ids( 'edit' ) ),
                'upsells' => array_map( 'intval', $p->get_upsell_ids( 'edit' ) ), 'cross_sells' => array_map( 'intval', $p->get_cross_sell_ids( 'edit' ) ),
                'attributes' => self::product_attributes( $p ), 'default_attributes' => (array) $p->get_default_attributes( 'edit' ),
                'image' => self::image( $p->get_image_id( 'edit' ) ), 'gallery' => $gallery,
                'seo' => self::seo( $id, 'post' ), 'i18n' => Qwoo_Translations::get( $id ),
                'faq' => Qwoo_Product_Extras::faq( $id ),
                // Questions for the shopper (Qwoo_Product_Fields), with the category ones it turned off.
                'custom_fields' => class_exists( 'Qwoo_Product_Fields' ) ? Qwoo_Product_Fields::export_product( $id ) : null,
                // Its 3D model (Qwoo_Model_3d): the .glb and its poster ride along as media.
                'model_3d' => class_exists( 'Qwoo_Model_3d' ) ? Qwoo_Model_3d::export_product( $id, static fn( $m ) => self::image( $m ) ) : null,
                // How it's sold: a subscription plan (Qwoo_Subscriptions), or null for one payment.
                'subscription' => class_exists( 'Qwoo_Subscriptions' ) ? Qwoo_Subscriptions::export_meta( $id ) : null,
                'media_order' => $order ? array_values( array_filter( array_map( [ __CLASS__, 'image' ], $order ) ) ) : [],
            ] + self::stock_fields( $p );
            if ( class_exists( 'Qwoo_Gift_Cards' ) && Qwoo_Gift_Cards::is_gift( $p ) ) {
                $gift = (array) Qwoo_Gift_Cards::settings( $p );
                $gift['images'] = array_values( array_filter( array_map( [ __CLASS__, 'image' ], (array) ( $gift['images'] ?? [] ) ) ) );
                $item['giftcard'] = $gift;
            }
            if ( $p->is_type( 'variable' ) ) {
                $item['variations'] = [];
                foreach ( $p->get_children() as $vid ) {
                    $v = wc_get_product( $vid );
                    if ( ! $v instanceof WC_Product_Variation ) continue;
                    $item['variations'][] = [
                        'id' => (int) $vid, 'status' => $v->get_status( 'edit' ), 'attributes' => (array) $v->get_attributes( 'edit' ),
                        'description' => $v->get_description( 'edit' ), 'menu_order' => $v->get_menu_order( 'edit' ), 'image' => self::image( $v->get_image_id( 'edit' ) ),
                        'subscription' => class_exists( 'Qwoo_Subscriptions' ) ? Qwoo_Subscriptions::export_meta( (int) $vid ) : null,
                    ] + self::stock_fields( $v );
                }
            }
            return $item;
        }, 20 );
    }

    protected static function ex_coupons() {
        return self::paged( 'coupons', static fn( $after, $limit ) => self::post_ids( 'shop_coupon', [ 'publish', 'draft', 'pending', 'future' ], $after, $limit ), static function ( $id ) {
            $c = new WC_Coupon( $id );
            if ( ! $c->get_id() ) return null;
            // Who used it and how often are customers' data: a copy starts unused.
            return [
                'id' => $id, 'code' => $c->get_code( 'edit' ), 'status' => get_post_status( $id ), 'description' => $c->get_description( 'edit' ),
                'discount_type' => $c->get_discount_type( 'edit' ), 'amount' => $c->get_amount( 'edit' ),
                'date_expires' => self::date( $c->get_date_expires( 'edit' ) ), 'date_created' => self::date( $c->get_date_created( 'edit' ) ),
                'usage_count' => 0, 'individual_use' => $c->get_individual_use( 'edit' ),
                'product_ids' => array_map( 'intval', $c->get_product_ids( 'edit' ) ), 'excluded_product_ids' => array_map( 'intval', $c->get_excluded_product_ids( 'edit' ) ),
                'usage_limit' => $c->get_usage_limit( 'edit' ), 'usage_limit_per_user' => $c->get_usage_limit_per_user( 'edit' ),
                'limit_usage_to_x_items' => $c->get_limit_usage_to_x_items( 'edit' ), 'free_shipping' => $c->get_free_shipping( 'edit' ),
                'product_categories' => array_map( 'intval', $c->get_product_categories( 'edit' ) ),
                'excluded_product_categories' => array_map( 'intval', $c->get_excluded_product_categories( 'edit' ) ),
                'exclude_sale_items' => $c->get_exclude_sale_items( 'edit' ), 'minimum_amount' => $c->get_minimum_amount( 'edit' ),
                'maximum_amount' => $c->get_maximum_amount( 'edit' ), 'email_restrictions' => [], 'used_by' => [],
            ];
        } );
    }

    /**
     * Openly Courses: every course (drafts too) with its lessons, quizzes, picture, video files and lesson files,
     * and which products give access to which course. Never who bought them or their progress.
     */
    protected static function ex_courses() {
        $out = [ 'courses' => [], 'products' => [] ];
        if ( class_exists( 'Qwoo_Courses' ) ) {
            foreach ( Qwoo_Courses::for_package() as $c ) {
                $d = $c['data'];
                $d['image'] = $d['image'] ? self::image( $d['image'] ) : null;
                foreach ( $d['modules'] as &$m ) {
                    foreach ( $m['lessons'] as &$l ) {
                        $l['files'] = array_values( array_filter( array_map( [ __CLASS__, 'image' ], $l['files'] ) ) );
                        if ( $l['video']['source'] === 'media' && $l['video']['value'] ) $l['video']['value'] = self::image( $l['video']['value'] );
                    }
                    unset( $l );
                }
                unset( $m );
                $out['courses'][] = [ 'id' => $c['id'], 'title' => $c['title'], 'slug' => $c['slug'], 'status' => $c['status'], 'data' => $d ];
            }
            $out['products'] = Qwoo_Courses::product_links();
        }
        self::put( 'courses.json', $out );
        self::$ex['counts']['courses'] = count( $out['courses'] );
        return true;
    }
}
