<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * The shop's part of the store dashboard: products, categories, orders, payments, shipping, taxes,
 * courses, subscriptions, moving a store in and store files. Everything a website has too lives in
 * Qwoo_Platform_Dashboard_Base (includes/class-platform-dashboard.php); without the shop part that
 * file makes an empty Qwoo_Platform_Dashboard, so the name is the same everywhere.
 */
class Qwoo_Platform_Dashboard extends Qwoo_Platform_Dashboard_Base {

    use Qwoo_Platform_Payments;
    use Qwoo_Platform_Coupons;
    use Qwoo_Platform_Product_Tools;
    use Qwoo_Platform_Reviews;
    use Qwoo_Platform_Migration;
    use Qwoo_Platform_Package;
    use Qwoo_Platform_Attributes;
    use Qwoo_Platform_Couriers;
    use Qwoo_Platform_Exports_Shop;

    /** action => method, on top of the base's list. */
    const ACTIONS = parent::ACTIONS + [
        // Openly Courses (Qwoo_Courses::dashboard): list, get, save, delete, students, enroll, access.
        'courses'         => 'action_courses',
        // Subscriptions (Qwoo_Subscriptions::dashboard): list, get, charge, send_link, pause, resume, cancel, set_date, settings, settings_save.
        'subscriptions'      => 'action_subscriptions',
        // The platform's workers clock: run what's due, answer the next due time.
        'subscriptions_tick' => 'action_subscriptions_tick',
        'products_list'   => 'action_products_list',
        'product_get'     => 'action_product_get',
        'product_save'    => 'action_product_save',
        'product_quick'   => 'action_product_quick',
        // A product's 3D model (Qwoo_Model_3d): set or removed on its own, right after the browser uploaded it.
        'product_model_3d' => 'action_product_model_3d',
        'product_delete'  => 'action_product_delete',
        // Sample products (the AI's prompt setup): { dry: true } → { count }; {} → { deleted, pictures }.
        'samples_delete'  => 'action_samples_delete',
        'product_duplicate'     => 'action_product_duplicate',
        'products_bulk'         => 'action_products_bulk',
        'products_export'       => 'action_products_export',
        // Data exports (trait-platform-exports.php): one page of CSV rows each.
        'orders_export'         => 'action_orders_export',
        'reviews_export'        => 'action_reviews_export',
        'gift_cards_export'     => 'action_gift_cards_export',
        'products_import_check' => 'action_products_import_check',
        'products_import_run'   => 'action_products_import_run',
        'reviews_list'          => 'action_reviews_list',
        'reviews_pending'       => 'action_reviews_pending',
        'review_moderate'       => 'action_review_moderate',
        'review_reply'          => 'action_review_reply',
        'reviews_settings'      => 'action_reviews_settings',
        'categories_list' => 'action_categories_list',
        'category_create' => 'action_category_create',
        'category_get'    => 'action_category_get',
        'category_save'   => 'action_category_save',
        'category_delete' => 'action_category_delete',
        'attributes_list'  => 'action_attributes_list',
        'attribute_create' => 'action_attribute_create',
        'attribute_get'    => 'action_attribute_get',
        'attribute_save'   => 'action_attribute_save',
        'attribute_delete' => 'action_attribute_delete',
        'options_tidy'     => 'action_options_tidy',
        'orders_list'     => 'action_orders_list',
        'order_get'       => 'action_order_get',
        'order_status'    => 'action_order_status',
        'order_note'      => 'action_order_note',
        'order_refund'    => 'action_order_refund',
        'order_email'     => 'action_order_email',
        'order_auto_cancel' => 'action_order_auto_cancel',
        'order_ship'          => 'action_order_ship',
        'order_label'         => 'action_order_label',
        'order_field_file'    => 'action_order_field_file',
        'order_ship_cancel'   => 'action_order_ship_cancel',
        'order_tracking_save' => 'action_order_tracking_save',
        'couriers_get'        => 'action_couriers_get',
        'couriers_save'       => 'action_couriers_save',
        'couriers_test'       => 'action_couriers_test',
        'couriers_disconnect' => 'action_couriers_disconnect',
        'tax_rate_save'   => 'action_tax_rate_save',
        'tax_rate_delete' => 'action_tax_rate_delete',
        'shipping_get'    => 'action_shipping_get',
        'zone_save'       => 'action_zone_save',
        'zone_delete'     => 'action_zone_delete',
        'method_save'     => 'action_method_save',
        'method_delete'   => 'action_method_delete',
        'methods_order'   => 'action_methods_order',
        'payments_get'         => 'action_payments_get',
        'payment_save'          => 'action_payment_save',
        'grow_save'             => 'action_grow_save',
        'cardcom_save'          => 'action_cardcom_save',
        'payplus_save'          => 'action_payplus_save',
        'paypal_save'           => 'action_paypal_save',
        'stripe_install'        => 'action_stripe_install',
        'stripe_connect_start'  => 'action_stripe_connect_start',
        'stripe_connect_finish' => 'action_stripe_connect_finish',
        'stripe_keys'           => 'action_stripe_keys',
        'stripe_settings'       => 'action_stripe_settings',
        'stripe_disconnect'     => 'action_stripe_disconnect',
        'coupons_list'          => 'action_coupons_list',
        'coupon_get'            => 'action_coupon_get',
        'coupon_save'           => 'action_coupon_save',
        'coupon_delete'         => 'action_coupon_delete',
        'coupons_enable'        => 'action_coupons_enable',
        'migrate_status'        => 'action_migrate_status',
        'migrate_check'         => 'action_migrate_check',
        'migrate_start'         => 'action_migrate_start',
        'migrate_run'           => 'action_migrate_run',
        'migrate_cancel'        => 'action_migrate_cancel',
        'migrate_forget'        => 'action_migrate_forget',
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
    ];

    public static function init() {
        parent::init();
        add_action( 'rest_api_init', [ __CLASS__, 'run_scheduled_sales' ] );
    }

    public static function register_routes() {
        parent::register_routes();
        // The storefront's checkout (public values only; the proxy secret still applies).
        register_rest_route( 'qwoo/v1', '/payment-config', [
            'methods'             => 'GET',
            'callback'            => [ __CLASS__, 'rest_payment_config' ],
            'permission_callback' => '__return_true',
        ] );
    }

    /**
     * Published products (and their variants) that are out of stock or at the
     * store's low stock amount: { count, items: [ { id (the product to open), name, quantity } ] }, 5 at most.
     */
    protected static function low_stock() {
        global $wpdb;
        $low  = max( 0, (int) get_option( 'woocommerce_notify_low_stock_amount', 2 ) );
        $from = "FROM {$wpdb->wc_product_meta_lookup} l JOIN {$wpdb->posts} p ON p.ID = l.product_id
            WHERE p.post_status = 'publish' AND p.post_type IN ('product', 'product_variation')
            AND ( l.stock_status = 'outofstock' OR ( l.stock_quantity IS NOT NULL AND l.stock_quantity <= %d ) )";
        $count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) $from", $low ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $ids   = $count ? $wpdb->get_col( $wpdb->prepare( "SELECT l.product_id $from ORDER BY l.stock_quantity IS NULL, l.stock_quantity ASC LIMIT 5", $low ) ) : []; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $items = [];
        foreach ( $ids as $id ) {
            $product = wc_get_product( (int) $id );
            if ( ! $product ) continue;
            $items[] = [
                'id'       => $product->get_parent_id() ?: $product->get_id(),
                'name'     => html_entity_decode( wp_strip_all_tags( $product->get_name() ), ENT_QUOTES ),
                'quantity' => $product->get_stock_status() === 'outofstock' ? 0 : $product->get_stock_quantity(),
            ];
        }
        return [ 'count' => $count, 'items' => $items ];
    }

    /** A page of products (20), newest first: { items, total, pages, page }. */
    /**
     * { page, search, filter: '' | publish | draft | outofstock | onsale,
     * category (id, with its subcategories), sort: a PRODUCT_SORTS key }.
     * 20 a page.
     */
    protected static function action_products_list( array $params ) {
        $page     = max( 1, min( 1000, (int) ( $params['page'] ?? 1 ) ) );
        $search   = mb_substr( sanitize_text_field( (string) ( $params['search'] ?? '' ) ), 0, 100 );
        $filter   = (string) ( $params['filter'] ?? '' );
        // "<status>--kind_<type>": a status chip and a product type together (2026-12-12).
        $kind_f   = '';
        foreach ( explode( '--', $filter ) as $part ) {
            if ( str_starts_with( $part, 'kind_' ) ) $kind_f = $part;
        }
        $filter   = (string) ( array_values( array_filter( explode( '--', $filter ), static fn( $x ) => ! str_starts_with( $x, 'kind_' ) ) )[0] ?? '' );
        $sort     = array_key_exists( (string) ( $params['sort'] ?? '' ), self::PRODUCT_SORTS ) ? (string) $params['sort'] : 'newest';
        $category = absint( $params['category'] ?? 0 );

        $args = [
            'post_type'      => 'product',
            'post_status'    => in_array( $filter, self::PRODUCT_STATUSES, true ) ? $filter : [ 'publish', 'draft', 'pending', 'private' ],
            'posts_per_page' => 20,
            'paged'          => $page,
            'orderby'        => self::PRODUCT_SORTS[ $sort ][0] ?? 'date',
            'order'          => self::PRODUCT_SORTS[ $sort ][1] ?? 'DESC',
            'fields'         => 'ids',
        ];
        if ( $search !== '' ) {
            $args['s'] = $search;
        }
        // The hidden products behind paid appointments aren't the owner's products (Appointments → Services). Services
        // shown in the shop ("Also show it as a product") are listed, marked as bookings (2026-12-12).
        $appt_hidden = class_exists( 'Qwoo_Appointments' ) ? Qwoo_Appointments::hidden_product_ids() : [];
        if ( $appt_hidden ) {
            $args['post__not_in'] = $appt_hidden;
        }
        // What kind of product (the list's type filter): gift cards, courses, bookings, subscriptions.
        $kind = $kind_f !== '' ? substr( $kind_f, 5 ) : '';
        if ( $kind !== '' ) {
            $ids = self::product_kind_ids( $kind );
            $args['post__in'] = array_merge( [ 0 ], array_values( array_diff( $ids, $appt_hidden ) ) );
        }
        if ( $filter === 'outofstock' ) {
            $args['meta_query'] = [ [ 'key' => '_stock_status', 'value' => 'outofstock' ] ];
        }
        if ( $filter === 'onsale' ) {
            // With a product type too: only that type's products on sale.
            $sale             = wc_get_product_ids_on_sale();
            $args['post__in'] = array_merge( [ 0 ], isset( $args['post__in'] ) ? array_values( array_intersect( $args['post__in'], $sale ) ) : $sale );
        }
        if ( $category ) {
            $args['tax_query'] = [ [ 'taxonomy' => 'product_cat', 'field' => 'term_id', 'terms' => $category, 'include_children' => true ] ];
        }
        $order = self::PRODUCT_SORTS[ $sort ] === null ? static function ( $clauses ) use ( $sort ) {
            return self::list_order( $clauses, $sort );
        } : null;
        if ( $order ) {
            add_filter( 'posts_clauses', $order );
        }
        $query = new WP_Query( $args );
        if ( $order ) {
            remove_filter( 'posts_clauses', $order );
        }
        $items = [];
        foreach ( $query->posts as $id ) {
            $product = wc_get_product( $id );
            if ( $product ) {
                $items[] = self::product_summary( $product );
            }
        }
        return [
            'items'    => $items,
            'total'    => (int) $query->found_posts,
            'pages'    => (int) $query->max_num_pages,
            'page'     => $page,
            'currency' => get_woocommerce_currency(),
        ];
    }

    /**
     * Price and stock orders, from WooCommerce's product lookup table (kept
     * for every product, drafts too): products without a price or tracked
     * quantity come last.
     */
    protected static function list_order( array $clauses, $sort ) {
        global $wpdb;
        $clauses['join'] .= " LEFT JOIN {$wpdb->wc_product_meta_lookup} qwoo_lookup ON qwoo_lookup.product_id = {$wpdb->posts}.ID";
        $orders           = [
            'price'      => 'qwoo_lookup.min_price IS NULL, qwoo_lookup.min_price ASC',
            'price_desc' => 'qwoo_lookup.max_price IS NULL, qwoo_lookup.max_price DESC',
            // Out of stock first, then the lowest tracked quantities.
            'stock'      => "qwoo_lookup.stock_status = 'outofstock' DESC, qwoo_lookup.stock_quantity IS NULL, qwoo_lookup.stock_quantity ASC",
            'best_selling' => 'COALESCE(qwoo_lookup.total_sales, 0) DESC',
        ];
        $clauses['orderby'] = $orders[ $sort ] . ", {$wpdb->posts}.ID DESC";
        return $clauses;
    }

    /**
     * { id, price?, quantity? }: the products list's quick edit, for simple
     * products. price is the regular price (not while a sale price is set);
     * quantity only when the product counts its stock. Answers the list row.
     */
    /** { id, model_3d: { id, poster_id, made_by } | null }: a product's 3D model alone (Qwoo_Model_3d) → { model_3d }. */
    protected static function action_product_model_3d( array $params ) {
        $product = self::find_product( $params['id'] ?? 0 );
        if ( is_wp_error( $product ) ) {
            return $product;
        }
        $ok = Qwoo_Model_3d::set( $product->get_id(), $params['model_3d'] ?? null );
        if ( $ok !== true ) {
            return self::bad( (string) $ok );
        }
        wc_delete_product_transients( $product->get_id() );
        return [ 'model_3d' => Qwoo_Model_3d::get( $product->get_id() ) ];
    }

    protected static function action_product_quick( array $params ) {
        $product = self::find_product( $params['id'] ?? 0 );
        if ( is_wp_error( $product ) ) {
            return $product;
        }
        if ( ! $product->is_type( 'simple' ) ) {
            return self::bad( 'Change this product\'s price and stock in its editor.' );
        }
        if ( array_key_exists( 'price', $params ) ) {
            $price = self::price( $params['price'] );
            if ( $price === null || $price === '' ) {
                return self::bad( 'The price must be a number, like 25 or 9.90.' );
            }
            if ( (string) $product->get_sale_price() !== '' ) {
                return self::bad( 'This product is on sale: change its prices in its editor.' );
            }
            $product->set_regular_price( $price );
        }
        if ( array_key_exists( 'quantity', $params ) ) {
            if ( ! $product->managing_stock() ) {
                return self::bad( 'This product doesn\'t count its stock.' );
            }
            $quantity = trim( (string) $params['quantity'] );
            if ( ! preg_match( '/^-?\d{1,7}$/', $quantity ) ) {
                return self::bad( 'The stock must be a whole number.' );
            }
            $product->set_stock_quantity( (int) $quantity );
        }
        $product->save();
        return self::product_summary( wc_get_product( $product->get_id() ) );
    }

    protected static function action_product_get( array $params ) {
        $product = self::find_product( $params['id'] ?? 0 );
        return is_wp_error( $product ) ? $product : self::product_full( $product );
    }

    /**
     * Creates (no id) or updates a product from params.fields:
     * type (simple | variable), name, status, description_html (formatted:
     * DESCRIPTION_TAGS) or description (plain text; both left alone when
     * missing), sku, category_ids, image_ids (the first is the main photo),
     * sale_from / sale_to (YYYY-MM-DD, a scheduled sale; left alone when
     * missing), and for simple products regular_price, sale_price,
     * manage_stock, stock_quantity, stock_status.
     *
     * Products with options (type variable) take attributes and variations
     * instead of prices and stock (see variable_plan). Everything is checked
     * before anything changes, so a refused save leaves the product as it was.
     */
    protected static function action_product_save( array $params ) {
        $f       = is_array( $params['fields'] ?? null ) ? $params['fields'] : [];
        $type    = ( $f['type'] ?? 'simple' ) === 'variable' ? 'variable' : 'simple';
        // A gift card is a simple product with its own settings (Qwoo_Gift_Cards).
        $gift    = null;
        $rules   = null;
        if ( ( $f['type'] ?? '' ) === 'giftcard' ) {
            $gift = Qwoo_Gift_Cards::clean_settings( $f['giftcard'] ?? [] );
            if ( is_wp_error( $gift ) ) {
                return self::bad( $gift->get_error_message() );
            }
            $rules = is_array( $f['giftcard_rules'] ?? null ) ? Qwoo_Gift_Cards::clean_rules( $f['giftcard_rules'] ) : null;
            $f['regular_price'] = (string) ( $gift['amounts'] ? min( $gift['amounts'] ) : $gift['min'] );
            $f['sale_price']    = '';
            $f['manage_stock']  = false;
            $f['sale_from']     = '';
            $f['sale_to']       = '';
        }
        $id      = absint( $params['id'] ?? 0 );
        $product = null;
        if ( $id ) {
            $product = self::find_product( $id );
            if ( is_wp_error( $product ) ) {
                return $product;
            }
            if ( ! $product->is_type( self::EDITABLE_TYPES ) ) {
                return self::bad( 'This kind of product can\'t be edited here yet.' );
            }
        }

        $common = self::common_fields( $f );
        if ( is_wp_error( $common ) ) {
            return $common;
        }
        $dates = self::sale_dates( $f );
        if ( $dates === false ) {
            return self::bad( 'Pick the sale dates from the calendar.' );
        }
        if ( $dates && $dates['from'] !== '' && $dates['to'] !== '' && $dates['to'] < $dates['from'] ) {
            return self::bad( 'The sale must end after it starts.' );
        }
        if ( $dates && $dates['to'] !== '' && $dates['to'] < current_time( 'Y-m-d' ) ) {
            return self::bad( 'The sale\'s end date has passed. Change it or clear it.' );
        }
        $scheduled = $dates && ( $dates['from'] !== '' || $dates['to'] !== '' );
        if ( $type === 'variable' ) {
            $plan = self::variable_plan( $product, $f, $common['status'], $common['sku'] );
            if ( is_wp_error( $plan ) ) {
                return $plan;
            }
            if ( $scheduled && ! array_filter( $plan['variations'], static fn( $v ) => $v['stock']['sale'] !== '' ) ) {
                return self::bad( 'Add a sale price to at least one variant to schedule the sale.' );
            }
            $plan['dates'] = $dates;
            $details       = self::details_plan( $f, array_keys( $plan['attributes'] ) );
        } else {
            $stock = self::stock_fields( $f );
            if ( is_wp_error( $stock ) ) {
                return $stock;
            }
            if ( $scheduled && $stock['sale'] === '' ) {
                return self::bad( 'Add a sale price to schedule the sale.' );
            }
            $details = self::details_plan( $f );
        }
        if ( is_wp_error( $details ) ) {
            return $details;
        }

        try {
            if ( $type === 'variable' ) {
                if ( ! $product || ! $product->is_type( 'variable' ) ) {
                    $product = self::change_type( $id, 'variable' );
                }
                self::apply_common( $product, $common );
                if ( $details !== null ) {
                    $plan['details'] = self::build_details( $details );
                }
                $product->set_attributes( self::build_attributes( $plan ) );
                $defaults = [];
                foreach ( $plan['defaults'] as $attr_lower => $option_lower ) {
                    $defaults[ $plan['attributes'][ $attr_lower ]['key'] ] = $plan['attributes'][ $attr_lower ]['values'][ $option_lower ][1];
                }
                $product->set_default_attributes( $defaults );
                // Prices and stock are on the combinations.
                $product->set_regular_price( '' );
                $product->set_sale_price( '' );
                $product->set_manage_stock( false );
                $product->save();
                self::save_variations( $product, $plan );
                WC_Product_Variable::sync( $product->get_id() );
            } else {
                if ( $product && $product->is_type( 'variable' ) ) {
                    $product = self::change_type( $id, 'simple' );
                    $product->set_attributes( [] );
                } elseif ( ! $product ) {
                    $product = new WC_Product_Simple();
                }
                self::apply_common( $product, $common );
                if ( $details !== null ) {
                    $product->set_attributes( self::build_details( $details ) );
                }
                self::apply_stock( $product, $stock );
                self::apply_sale_dates( $product, $dates );
                $product->save();
            }
        } catch ( WC_Data_Exception $e ) {
            return self::bad( $e->getMessage() );
        }
        if ( $common['seo'] !== null ) {
            Qwoo_Seo::save( $product->get_id(), 'post', $common['seo'] );
        }
        Qwoo_Translations::save( 'product', $product->get_id(), ( is_array( $params['fields'] ?? null ) ? ( $params['fields']['translations'] ?? null ) : null ) );
        // Questions and answers, bought-together products (only when sent).
        Qwoo_Product_Extras::save( $product, $f );
        // Questions for the shopper (only when sent; Qwoo_Product_Fields).
        Qwoo_Product_Fields::save_product( $product, $f );
        // Its 3D model (only when sent; Qwoo_Model_3d).
        Qwoo_Model_3d::save( $product, $f );
        // The courses it opens (only when sent; Qwoo_Courses).
        Qwoo_Courses::save_product( wc_get_product( $product->get_id() ), $f );
        // How it's sold: one payment or a subscription, per variation for products with options (only when sent).
        Qwoo_Subscriptions::save_product( wc_get_product( $product->get_id() ), $f );
        // A sample product (the AI's prompt setup): only when sent.
        if ( array_key_exists( 'sample', $f ) ) {
            Qwoo_Sample_Products::set( $product->get_id(), filter_var( $f['sample'], FILTER_VALIDATE_BOOLEAN ) );
        }
        // Made a gift card, or no longer one (only when the editor said what it is: options always do).
        if ( $gift !== null || isset( $f['type'] ) ) {
            Qwoo_Gift_Cards::save_product( wc_get_product( $product->get_id() ), $gift, $rules );
        }
        wc_delete_product_transients( $product->get_id() );
        return self::product_full( wc_get_product( $product->get_id() ) );
    }

    /** Name, status, SKU, description, photos and categories: checked, not yet applied. */
    protected static function common_fields( array $f ) {
        $name = trim( sanitize_text_field( (string) ( $f['name'] ?? '' ) ) );
        if ( $name === '' || mb_strlen( $name ) > 200 ) {
            return self::bad( 'Give the product a name (up to 200 characters).' );
        }
        $sku = wc_clean( (string) ( $f['sku'] ?? '' ) );
        if ( mb_strlen( $sku ) > 100 ) {
            return self::bad( 'The SKU can be up to 100 characters.' );
        }
        // The address (/product/<slug>): left alone when missing.
        $slug = null;
        if ( array_key_exists( 'slug', $f ) ) {
            $slug = self::clean_slug( (string) $f['slug'] );
        }
        // Search engine listing: left alone when missing.
        $seo = null;
        if ( array_key_exists( 'seo', $f ) ) {
            $seo = Qwoo_Seo::clean_input( $f['seo'] );
            if ( is_wp_error( $seo ) ) {
                return $seo;
            }
        }
        $description = null;
        if ( array_key_exists( 'description_html', $f ) ) {
            $html = (string) $f['description_html'];
            if ( mb_strlen( $html ) > 40000 ) {
                return self::bad( 'The description is too long. Shorten it a little.' );
            }
            $description = [ 'html' => self::clean_description( $html ) ];
        } elseif ( array_key_exists( 'description', $f ) ) {
            $description = (string) $f['description'];
            if ( mb_strlen( $description ) > 20000 ) {
                return self::bad( 'The description is too long (20,000 characters at most).' );
            }
        }
        // The short description (shown by the Product Description block set to "short"): left alone when missing.
        $short = null;
        if ( array_key_exists( 'short_description_html', $f ) ) {
            $short = (string) $f['short_description_html'];
            if ( mb_strlen( $short ) > 5000 ) {
                return self::bad( 'The short description is too long. Shorten it a little.' );
            }
            $short = self::clean_description( $short );
        }
        // Weight and size, in the store's units (Settings): left alone when missing.
        $shipping = null;
        if ( is_array( $f['shipping'] ?? null ) ) {
            $shipping = [];
            foreach ( [ 'weight', 'length', 'width', 'height' ] as $key ) {
                $value = trim( str_replace( ',', '.', (string) ( $f['shipping'][ $key ] ?? '' ) ) );
                if ( $value !== '' && ! preg_match( '/^\d{1,6}(\.\d{1,4})?$/', $value ) ) {
                    return self::bad( 'Weight and size must be numbers, like 0.25.' );
                }
                $shipping[ $key ] = $value === '' ? '' : wc_format_decimal( $value );
            }
        }
        $images = array_values( array_unique( array_map( 'absint', (array) ( $f['image_ids'] ?? [] ) ) ) );
        if ( count( $images ) > self::MAX_GALLERY + 1 ) {
            return self::bad( 'A product can have up to ' . ( self::MAX_GALLERY + 1 ) . ' photos.' );
        }
        // Photos (and SVGs) and videos, in the owner's order.
        foreach ( $images as $image ) {
            if ( ! Qwoo_Media_Support::is_image( $image ) && ! Qwoo_Media_Support::is_video( $image ) ) {
                return self::bad( 'One of the photos is missing. Upload it again.' );
            }
        }
        $categories = array_values( array_filter( array_unique( array_map( 'absint', (array) ( $f['category_ids'] ?? [] ) ) ) ) );
        // Every product is in a category: without one, the store's default ("Uncategorized").
        if ( ! $categories && (int) get_option( 'default_product_cat' ) ) {
            $categories = [ (int) get_option( 'default_product_cat' ) ];
        }
        foreach ( $categories as $category ) {
            $term = get_term( $category, 'product_cat' );
            if ( ! $term || is_wp_error( $term ) ) {
                return self::bad( 'One of the categories doesn\'t exist any more.' );
            }
        }
        return [
            'name'        => $name,
            'status'      => in_array( $f['status'] ?? '', self::PRODUCT_STATUSES, true ) ? $f['status'] : 'draft',
            'sku'         => $sku,
            'description' => $description,
            'short'       => $short,
            'images'      => $images,
            'categories'  => $categories,
            'slug'        => $slug,
            'seo'         => $seo,
            'shipping'    => $shipping,
        ];
    }

    protected static function apply_common( WC_Product $product, array $c ) {
        $product->set_name( $c['name'] );
        $product->set_status( $c['status'] );
        $product->set_sku( $c['sku'] ); // throws for an SKU another product has
        if ( is_array( $c['description'] ) ) {
            $product->set_description( $c['description']['html'] );
        } elseif ( $c['description'] !== null ) {
            $product->set_description( self::from_text( $c['description'] ) );
        }
        if ( ( $c['short'] ?? null ) !== null ) {
            $product->set_short_description( $c['short'] );
        }
        $product->set_category_ids( $c['categories'] );
        if ( $c['slug'] ) {
            // WordPress keeps the old one (_wp_old_slug): the old address redirects.
            $product->set_slug( $c['slug'] );
        } elseif ( (string) $product->get_slug() === '' ) {
            // A new product with no address of its own: made from the name without marks like "·" (gchlim run 3).
            $auto = self::clean_slug( (string) $product->get_name() );
            if ( $auto !== '' ) {
                $product->set_slug( $auto );
            }
        }
        if ( $c['shipping'] !== null ) {
            $product->set_weight( $c['shipping']['weight'] );
            $product->set_length( $c['shipping']['length'] );
            $product->set_width( $c['shipping']['width'] );
            $product->set_height( $c['shipping']['height'] );
        }
        // WooCommerce keeps the photos: the first photo is the main one, even if a video was put first.
        $photos = array_values( array_filter( $c['images'], [ 'Qwoo_Media_Support', 'is_image' ] ) );
        $product->set_image_id( $photos[0] ?? 0 );
        $product->set_gallery_image_ids( array_slice( $photos, 1 ) );
        if ( count( $photos ) < count( $c['images'] ) ) {
            $order = $photos ? array_merge( [ $photos[0] ], array_values( array_diff( $c['images'], [ $photos[0] ] ) ) ) : $c['images'];
            $product->update_meta_data( Qwoo_Media_Support::GALLERY_META, implode( ',', $order ) );
        } else {
            $product->delete_meta_data( Qwoo_Media_Support::GALLERY_META );
        }
    }

    /**
     * Prices and stock of a simple product or of one combination:
     * regular_price, sale_price, manage_stock, stock_quantity, stock_status.
     * $label names the combination in messages.
     */
    protected static function stock_fields( array $f, $label = '' ) {
        $of      = $label === '' ? '' : " ($label)";
        $regular = self::price( $f['regular_price'] ?? '' );
        $sale    = self::price( $f['sale_price'] ?? '' );
        if ( $regular === null || $sale === null ) {
            return self::bad( "Prices must be numbers, like 24.90$of." );
        }
        if ( $sale !== '' && ( $regular === '' || (float) $sale >= (float) $regular ) ) {
            return self::bad( "The sale price must be lower than the regular price$of." );
        }
        $manage   = ! empty( $f['manage_stock'] );
        $quantity = $manage ? filter_var( $f['stock_quantity'] ?? null, FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => -999999, 'max_range' => 9999999 ] ] ) : null;
        if ( $manage && $quantity === false ) {
            return self::bad( "Stock must be a whole number$of." );
        }
        return [
            'regular'  => $regular,
            'sale'     => $sale,
            'manage'   => $manage,
            'quantity' => $quantity,
            'status'   => ( $f['stock_status'] ?? '' ) === 'outofstock' ? 'outofstock' : 'instock',
        ];
    }

    protected static function apply_stock( WC_Product $product, array $s ) {
        $product->set_regular_price( $s['regular'] );
        $product->set_sale_price( $s['sale'] );
        $product->set_manage_stock( $s['manage'] );
        if ( $s['manage'] ) {
            $product->set_stock_quantity( $s['quantity'] );
        } else {
            $product->set_stock_status( $s['status'] );
        }
    }

    /**
     * Switches an existing product between simple and variable (a new
     * product just starts as the right class). Going back to simple deletes
     * the combinations.
     */
    protected static function change_type( $id, $type ) {
        if ( ! $id ) {
            return $type === 'variable' ? new WC_Product_Variable() : new WC_Product_Simple();
        }
        if ( $type === 'simple' ) {
            $old = wc_get_product( $id );
            foreach ( $old ? $old->get_children() : [] as $child ) {
                $variation = wc_get_product( $child );
                if ( $variation ) {
                    $variation->delete( true );
                }
            }
        }
        wp_set_object_terms( $id, $type, 'product_type' );
        WC_Cache_Helper::invalidate_cache_group( 'product_' . $id ); // the cached product type
        return $type === 'variable' ? new WC_Product_Variable( $id ) : new WC_Product_Simple( $id );
    }

    /**
     * Checks the options and combinations of a product with options:
     *
     *   attributes  [ { name: "Size", options: [ "S", "M" ] } ] (in order)
     *   variations  [ { id (existing combinations only), options: { "Size": "S" },
     *                   regular_price, sale_price, manage_stock, stock_quantity,
     *                   stock_status, sku, image_id, enabled } ]
     *
     * Options always live in the store's shared attributes (pa_…), so the
     * shop's filters see them: the attribute with the option's name, or a new
     * one made on save. An option the product kept for itself (older saves,
     * wp-admin) moves to the shared list on this save, its combinations with
     * it. Attributes the product has that aren't options (only shown as
     * details) are kept as they are.
     *
     *   attributes[].visible     also listed in the product's details (default yes)
     *   default_choices          { "Size": "M" }: chosen when the product page
     *                            opens; not sent = kept as they are
     */
    protected static function variable_plan( $product, array $f, $status, $parent_sku = '' ) {
        $existing = $product ? $product->get_attributes() : [];
        $input    = array_values( array_filter( (array) ( $f['attributes'] ?? [] ), 'is_array' ) );
        if ( ! $input ) {
            return self::bad( 'Add at least one option, like Size or Color.' );
        }
        if ( count( $input ) > self::MAX_ATTRIBUTES ) {
            return self::bad( 'A product can have up to ' . self::MAX_ATTRIBUTES . ' options.' );
        }

        // lower-case name => { name, key, taxonomy, values: [ lower-case choice => [ name, stored value ] ] }
        $attributes = [];
        foreach ( $input as $a ) {
            $name = trim( sanitize_text_field( (string) ( $a['name'] ?? '' ) ) );
            if ( $name === '' || mb_strlen( $name ) > 50 ) {
                return self::bad( 'Give each option a name, like Size (up to 50 characters).' );
            }
            $lower = mb_strtolower( $name );
            if ( isset( $attributes[ $lower ] ) ) {
                return self::bad( "\"$name\" is there twice." );
            }
            $taxonomy = '';
            foreach ( $existing as $attr ) {
                if ( $attr->is_taxonomy() && mb_strtolower( self::attr_label( $attr ) ) === $lower ) {
                    $taxonomy = $attr->get_name();
                }
            }
            if ( $taxonomy === '' ) {
                $shared = self::attr_by_label( $name );
                if ( $shared ) {
                    $taxonomy = self::attr_registered( $shared->attribute_name );
                }
            }
            // The shared values there are now: lower-case name => slug.
            $known = [];
            if ( $taxonomy !== '' ) {
                foreach ( self::attr_terms( $taxonomy ) as $term ) {
                    $known[ mb_strtolower( html_entity_decode( $term->name, ENT_QUOTES ) ) ] = $term->slug;
                }
            }
            $values = [];
            foreach ( (array) ( $a['options'] ?? [] ) as $option ) {
                $option = trim( sanitize_text_field( is_scalar( $option ) ? (string) $option : '' ) );
                if ( $option === '' ) {
                    continue;
                }
                if ( mb_strlen( $option ) > 100 ) {
                    return self::bad( "Choices can be up to 100 characters ($name)." );
                }
                if ( strpos( $option, WC_DELIMITER ) !== false ) {
                    return self::bad( 'Choices can\'t contain "' . WC_DELIMITER . "\" ($name)." );
                }
                $key = mb_strtolower( $option );
                if ( isset( $values[ $key ] ) ) {
                    continue;
                }
                // The shared value's slug; null = a new value (or a new attribute), added when saving.
                $values[ $key ] = [ $option, $known[ $key ] ?? null ];
            }
            if ( ! $values ) {
                return self::bad( "Add at least one choice to \"$name\"." );
            }
            if ( count( $values ) > self::MAX_OPTIONS ) {
                return self::bad( "\"$name\" can have up to " . self::MAX_OPTIONS . ' choices.' );
            }
            $attributes[ $lower ] = [
                'name'     => $name,
                'key'      => $taxonomy !== '' ? $taxonomy : sanitize_title( $name ),
                'taxonomy' => $taxonomy,
                'values'   => $values,
                'visible'  => ! array_key_exists( 'visible', $a ) || ! empty( $a['visible'] ),
            ];
        }

        $details = [];
        foreach ( $existing as $key => $attr ) {
            // Sent with the save: checked against the options in details_plan.
            if ( ! $attr->get_variation() && ! array_key_exists( 'details', $f ) ) {
                $label = mb_strtolower( self::attr_label( $attr ) );
                if ( isset( $attributes[ $label ] ) ) {
                    return self::bad( "\"{$attributes[ $label ]['name']}\" is already a product detail. Use another name." );
                }
                $details[ $key ] = $attr;
            }
        }

        $children = $product && $product->is_type( 'variable' ) ? array_map( 'intval', $product->get_children() ) : [];
        $input    = array_values( array_filter( (array) ( $f['variations'] ?? [] ), 'is_array' ) );
        if ( ! $input ) {
            return self::bad( 'There are no variants to sell. Add choices to the options.' );
        }
        if ( count( $input ) > self::MAX_VARIATIONS ) {
            return self::bad( 'A product can have up to ' . self::MAX_VARIATIONS . ' variants. Use fewer choices.' );
        }

        $variations = [];
        $seen       = [];
        $skus       = $parent_sku === '' ? [] : [ $parent_sku => true ];
        $sold       = 0;
        foreach ( $input as $v ) {
            $vid = absint( $v['id'] ?? 0 );
            if ( $vid && ! in_array( $vid, $children, true ) ) {
                return self::bad( 'One of the variants doesn\'t exist any more. Reload the product and try again.' );
            }
            $chosen = is_array( $v['options'] ?? null ) ? $v['options'] : [];
            $picked = []; // lower-case option name => lower-case choice ('' = any)
            foreach ( $chosen as $attr_name => $option ) {
                $attr_lower = mb_strtolower( trim( (string) $attr_name ) );
                if ( ! isset( $attributes[ $attr_lower ] ) ) {
                    return self::bad( 'A variant uses an option that isn\'t on the product. Reload the product and try again.' );
                }
                $option_lower = mb_strtolower( trim( is_scalar( $option ) ? (string) $option : '' ) );
                if ( $option_lower !== '' && ! isset( $attributes[ $attr_lower ]['values'][ $option_lower ] ) ) {
                    return self::bad( '"' . sanitize_text_field( (string) $option ) . "\" isn't one of the choices of \"{$attributes[ $attr_lower ]['name']}\"." );
                }
                $picked[ $attr_lower ] = $option_lower;
            }
            $labels = [];
            foreach ( $attributes as $attr_lower => $a ) {
                $picked += [ $attr_lower => '' ];
                $labels[] = $picked[ $attr_lower ] === '' ? 'Any ' . $a['name'] : $a['values'][ $picked[ $attr_lower ] ][0];
            }
            ksort( $picked );
            $label = implode( ' / ', $labels );
            $sig   = wp_json_encode( $picked );
            if ( isset( $seen[ $sig ] ) ) {
                return self::bad( "\"$label\" is there twice." );
            }
            $seen[ $sig ] = true;

            $stock = self::stock_fields( $v, $label );
            if ( is_wp_error( $stock ) ) {
                return $stock;
            }
            $enabled = ! array_key_exists( 'enabled', $v ) || ! empty( $v['enabled'] );
            $sold += $enabled ? 1 : 0;
            $sku   = wc_clean( (string) ( $v['sku'] ?? '' ) );
            if ( mb_strlen( $sku ) > 100 ) {
                return self::bad( "The SKU can be up to 100 characters ($label)." );
            }
            if ( $sku !== '' ) {
                if ( isset( $skus[ $sku ] ) || ! wc_product_has_unique_sku( $vid, $sku ) ) {
                    return self::bad( "The SKU \"$sku\" is already used ($label)." );
                }
                $skus[ $sku ] = true;
            }
            $image = absint( $v['image_id'] ?? 0 );
            if ( $image && ! Qwoo_Media_Support::is_image( $image ) ) {
                return self::bad( "The photo of \"$label\" is missing. Choose it again." );
            }
            $variations[] = [ 'id' => $vid, 'picked' => $picked, 'label' => $label, 'stock' => $stock, 'enabled' => $enabled, 'sku' => $sku, 'image' => $image ];
        }
        if ( $status === 'publish' && ! $sold ) {
            return self::bad( 'Turn on at least one variant before publishing the product.' );
        }
        // Choices made when the product page opens. Not sent: the product's own stay (by name, so they survive a move to the shared list).
        $given    = array_key_exists( 'default_choices', $f ) ? (array) $f['default_choices'] : ( $product ? self::default_choices( $product ) : [] );
        $defaults = [];
        foreach ( $given as $attr_name => $option ) {
            $attr_lower   = mb_strtolower( trim( (string) $attr_name ) );
            $option_lower = mb_strtolower( trim( is_scalar( $option ) ? (string) $option : '' ) );
            if ( $option_lower !== '' && isset( $attributes[ $attr_lower ]['values'][ $option_lower ] ) ) {
                $defaults[ $attr_lower ] = $option_lower;
            }
        }
        return [ 'attributes' => $attributes, 'details' => $details, 'variations' => $variations, 'children' => $children, 'defaults' => $defaults ];
    }

    /** The choices made when the product page opens, by name: { "Size": "M" }. */
    protected static function default_choices( WC_Product $p ) {
        $out = [];
        if ( ! $p->is_type( 'variable' ) ) {
            return $out;
        }
        $defaults = (array) $p->get_default_attributes( 'edit' );
        foreach ( $p->get_attributes() as $key => $attr ) {
            $stored = (string) ( $defaults[ $key ] ?? '' );
            if ( ! $attr->get_variation() || $stored === '' ) {
                continue;
            }
            if ( $attr->is_taxonomy() ) {
                $term = get_term_by( 'slug', $stored, $attr->get_name() );
                if ( $term ) {
                    $out[ self::attr_label( $attr ) ] = html_entity_decode( $term->name, ENT_QUOTES );
                }
            } else {
                foreach ( $attr->get_options() as $option ) {
                    if ( $option === $stored || sanitize_title( $option ) === sanitize_title( $stored ) ) {
                        $out[ $attr->get_name() ] = $option;
                    }
                }
            }
        }
        return $out;
    }

    /** The product's attributes from a plan: its options (in order), then its other details. */
    protected static function build_attributes( array &$plan ) {
        $list     = [];
        $position = 0;
        foreach ( $plan['attributes'] as &$a ) {
            $attr = new WC_Product_Attribute();
            $attr->set_position( $position++ );
            $attr->set_visible( $a['visible'] ?? true );
            $attr->set_variation( true );
            // A name the store's list doesn't have yet: added to it now.
            $made = 0;
            if ( $a['taxonomy'] === '' ) {
                $made = self::attr_create( $a['name'] );
                if ( is_wp_error( $made ) ) {
                    throw new WC_Data_Exception( 'qwoo_attribute', $made->get_error_message() );
                }
                $a['taxonomy'] = self::attr_registered( wc_get_attribute( $made )->slug );
                $a['key']      = $a['taxonomy'];
            }
            $ids = [];
            foreach ( $a['values'] as &$value ) {
                if ( $value[1] === null ) {
                    $term = self::attr_term( $a['taxonomy'], $value[0] );
                    if ( is_wp_error( $term ) ) {
                        throw new WC_Data_Exception( 'qwoo_term', "\"{$value[0]}\" couldn't be added to \"{$a['name']}\"." );
                    }
                    $value[1] = get_term( $term, $a['taxonomy'] )->slug;
                    $ids[]    = (int) $term;
                } else {
                    $ids[] = (int) get_term_by( 'slug', $value[1], $a['taxonomy'] )->term_id;
                }
            }
            unset( $value );
            $attr->set_id( $made ?: wc_attribute_taxonomy_id_by_name( $a['taxonomy'] ) );
            $attr->set_name( $a['taxonomy'] );
            $attr->set_options( $ids );
            $list[] = $attr;
        }
        unset( $a );
        foreach ( $plan['details'] as $attr ) {
            $attr->set_position( $position++ );
            $list[] = $attr;
        }
        return $list;
    }

    /** Saves the combinations of a plan and deletes the ones that are gone. */
    protected static function save_variations( WC_Product_Variable $product, array $plan ) {
        $keep = array_filter( array_column( $plan['variations'], 'id' ) );
        foreach ( array_diff( $plan['children'], $keep ) as $gone ) {
            $variation = wc_get_product( $gone );
            if ( $variation ) {
                $variation->delete( true );
            }
        }
        foreach ( $plan['variations'] as $order => $v ) {
            $variation = new WC_Product_Variation( $v['id'] );
            $variation->set_parent_id( $product->get_id() );
            $values = [];
            foreach ( $v['picked'] as $attr_lower => $option_lower ) {
                $a                   = $plan['attributes'][ $attr_lower ];
                $values[ $a['key'] ] = $option_lower === '' ? '' : $a['values'][ $option_lower ][1];
            }
            $variation->set_attributes( $values );
            $variation->set_status( $v['enabled'] ? 'publish' : 'private' );
            $variation->set_menu_order( $order );
            $variation->set_image_id( $v['image'] );
            self::apply_stock( $variation, $v['stock'] );
            self::apply_sale_dates( $variation, $plan['dates'] ?? null );
            try {
                $variation->set_sku( $v['sku'] );
                $variation->save();
            } catch ( WC_Data_Exception $e ) {
                throw new WC_Data_Exception( $e->getErrorCode(), $e->getMessage() . " ({$v['label']})" );
            }
        }
    }

    /** Moves a product to the trash (restorable from wp-admin for 30 days). */
    protected static function action_product_delete( array $params ) {
        $product = self::find_product( $params['id'] ?? 0 );
        if ( is_wp_error( $product ) ) {
            return $product;
        }
        // WooCommerce sets the product's id to 0 once it's deleted: the answer said { deleted: 0 } (2026-11-29).
        $id = (int) $product->get_id();
        $product->delete( false );
        return [ 'deleted' => $id ];
    }

    /**
     * Sample products (Qwoo_Sample_Products): { dry: true } → { count }; without dry, deletes
     * every one for good, with its pictures when nothing else uses them → { deleted, pictures }.
     */
    protected static function action_samples_delete( array $params ) {
        if ( ! empty( $params['dry'] ) ) {
            return [ 'count' => count( Qwoo_Sample_Products::ids() ) ];
        }
        return Qwoo_Sample_Products::delete_all( static fn( $id ) => self::media_uses( (int) $id ) );
    }

    protected static function action_categories_list() {
        $default = (int) get_option( 'default_product_cat' );
        $terms   = get_terms( [ 'taxonomy' => 'product_cat', 'hide_empty' => false, 'orderby' => 'name', 'number' => 500 ] );
        $out     = [];
        foreach ( is_wp_error( $terms ) ? [] : $terms as $term ) {
            $out[] = [ 'id' => (int) $term->term_id, 'name' => html_entity_decode( $term->name, ENT_QUOTES ), 'slug' => urldecode( $term->slug ), 'parent' => (int) $term->parent, 'count' => (int) $term->count, 'default' => (int) $term->term_id === $default ];
        }
        return [ 'items' => $out ];
    }

    protected static function find_category( $id ) {
        $term = get_term( absint( $id ), 'product_cat' );
        if ( ! $term || is_wp_error( $term ) ) {
            return self::error( 'qwoo_dashboard_not_found', 'This category doesn\'t exist any more.', 404 );
        }
        return $term;
    }

    protected static function category_full( WP_Term $term ) {
        $image = absint( get_term_meta( $term->term_id, 'thumbnail_id', true ) );
        return [
            'id'           => (int) $term->term_id,
            'name'         => html_entity_decode( $term->name, ENT_QUOTES ),
            'slug'         => urldecode( $term->slug ),
            'description'  => self::to_text( $term->description ),
            'count'        => (int) $term->count,
            'parent'       => (int) $term->parent,
            'default'      => (int) $term->term_id === (int) get_option( 'default_product_cat' ),
            'image_id'     => $image,
            'image'        => self::image_url( $image, 'medium' ),
            'url'          => Qwoo_Seo::url( '/product-category/' . $term->slug ),
            'seo'          => Qwoo_Seo::for_editor( (int) $term->term_id, 'term' ),
            'seo_defaults' => Qwoo_Seo::term_defaults( $term ),
            'translations' => Qwoo_Translations::for_dashboard( 'term', (int) $term->term_id, true ),
            // Questions every product in this category asks the shopper (Qwoo_Product_Fields).
            'custom_fields' => Qwoo_Product_Fields::for_dashboard( Qwoo_Product_Fields::category_fields( (int) $term->term_id ) ),
        ];
    }

    protected static function action_category_get( array $params ) {
        $term = self::find_category( $params['id'] ?? 0 );
        return is_wp_error( $term ) ? $term : self::category_full( $term );
    }

    /**
     * Updates a category from params.fields: name, slug, description (plain
     * text), image_id (its photo) and seo (search engine listing). A changed
     * slug keeps the old address working (it redirects).
     */
    protected static function action_category_save( array $params ) {
        $term = self::find_category( $params['id'] ?? 0 );
        if ( is_wp_error( $term ) ) {
            return $term;
        }
        $f    = is_array( $params['fields'] ?? null ) ? $params['fields'] : [];
        $name = trim( sanitize_text_field( (string) ( $f['name'] ?? '' ) ) );
        if ( $name === '' || mb_strlen( $name ) > 100 ) {
            return self::bad( 'Give the category a name (up to 100 characters).' );
        }
        $description = (string) ( $f['description'] ?? '' );
        if ( mb_strlen( $description ) > 5000 ) {
            return self::bad( 'The description is too long (5,000 characters at most).' );
        }
        $slug  = sanitize_title( mb_substr( (string) ( $f['slug'] ?? '' ), 0, 190 ) ) ?: $term->slug;
        $other = get_term_by( 'slug', $slug, 'product_cat' );
        if ( $other && (int) $other->term_id !== (int) $term->term_id ) {
            return self::bad( 'Another category already uses this address. Choose a different one.' );
        }
        $image = absint( $f['image_id'] ?? 0 );
        if ( $image && ! Qwoo_Media_Support::is_image( $image ) ) {
            return self::bad( 'The photo is missing. Upload it again.' );
        }
        $seo = Qwoo_Seo::clean_input( $f['seo'] ?? [] );
        if ( is_wp_error( $seo ) ) {
            return $seo;
        }
        $parent = self::category_parent( $f['parent'] ?? 0, (int) $term->term_id );
        if ( is_wp_error( $parent ) ) {
            return $parent;
        }

        $old    = $term->slug;
        $result = wp_update_term( $term->term_id, 'product_cat', [
            'name'        => $name,
            'slug'        => $slug,
            'parent'      => $parent,
            'description' => self::from_text( $description ),
        ] );
        if ( is_wp_error( $result ) ) {
            return self::bad( $result->get_error_message() );
        }
        $term = get_term( $term->term_id, 'product_cat' );
        if ( $term->slug !== $old ) {
            Qwoo_Seo::remember_term_slug( (int) $term->term_id, $old );
        }
        $image ? update_term_meta( $term->term_id, 'thumbnail_id', $image ) : delete_term_meta( $term->term_id, 'thumbnail_id' );
        Qwoo_Seo::save( (int) $term->term_id, 'term', $seo );
        Qwoo_Translations::save( 'term', (int) $term->term_id, ( is_array( $params['fields'] ?? null ) ? ( $params['fields']['translations'] ?? null ) : null ), true );
        if ( array_key_exists( 'custom_fields', $f ) ) {
            Qwoo_Product_Fields::save_category( (int) $term->term_id, $f['custom_fields'] );
        }
        return self::category_full( $term );
    }

    /** Deletes a category; its products without another category move to the default one. */
    protected static function action_category_delete( array $params ) {
        $term = self::find_category( $params['id'] ?? 0 );
        if ( is_wp_error( $term ) ) {
            return $term;
        }
        $default = (int) get_option( 'default_product_cat' );
        if ( (int) $term->term_id === $default ) {
            return self::bad( 'This is the default category: products without another category are in it. It can\'t be deleted.' );
        }
        $products = get_objects_in_term( $term->term_id, 'product_cat' );
        $result   = wp_delete_term( $term->term_id, 'product_cat' );
        if ( ! $result || is_wp_error( $result ) ) {
            return self::bad( 'The category couldn\'t be deleted. Please try again.' );
        }
        foreach ( is_wp_error( $products ) ? [] : $products as $id ) {
            if ( $default && ! wp_get_object_terms( (int) $id, 'product_cat', [ 'fields' => 'ids' ] ) ) {
                wp_set_object_terms( (int) $id, [ $default ], 'product_cat' );
            }
        }
        return [ 'deleted' => (int) $term->term_id ];
    }

    /** { name } → the new (or existing, same name) category. */
    protected static function action_category_create( array $params ) {
        $name = trim( sanitize_text_field( (string) ( $params['name'] ?? '' ) ) );
        if ( $name === '' || mb_strlen( $name ) > 100 ) {
            return self::bad( 'Give the category a name (up to 100 characters).' );
        }
        $parent = self::category_parent( $params['parent'] ?? 0, 0 );
        if ( is_wp_error( $parent ) ) {
            return $parent;
        }
        $existing = term_exists( $name, 'product_cat', $parent );
        $result   = $existing ?: wp_insert_term( $name, 'product_cat', [ 'parent' => $parent ] );
        if ( is_wp_error( $result ) ) {
            return self::bad( $result->get_error_message() );
        }
        $term = get_term( (int) $result['term_id'], 'product_cat' );
        return [ 'id' => (int) $result['term_id'], 'name' => $name, 'slug' => urldecode( (string) ( $term->slug ?? '' ) ), 'parent' => $parent, 'count' => 0, 'default' => false ];
    }

    /**
     * A category's parent: 0 (top level) or an existing category that isn't
     * the category itself or one of its own subcategories. WP_Error otherwise.
     */
    protected static function category_parent( $value, int $term_id ) {
        $parent = absint( $value );
        if ( ! $parent ) {
            return 0;
        }
        $term = get_term( $parent, 'product_cat' );
        if ( ! $term || is_wp_error( $term ) ) {
            return self::bad( 'The parent category doesn\'t exist any more.' );
        }
        if ( $term_id && ( $parent === $term_id || in_array( $term_id, get_ancestors( $parent, 'product_cat', 'taxonomy' ), true ) ) ) {
            return self::bad( 'A category can\'t be inside itself or one of its own subcategories.' );
        }
        return $parent;
    }

    /** A page of orders (20), newest first, plus how many wait in each status. */
    protected static function action_orders_list( array $params ) {
        $page   = max( 1, min( 1000, (int) ( $params['page'] ?? 1 ) ) );
        $filter = in_array( $params['filter'] ?? '', self::ORDER_FILTERS, true ) ? $params['filter'] : '';
        $search = mb_substr( sanitize_text_field( (string) ( $params['search'] ?? '' ) ), 0, 100 );
        $all    = array_map( static fn( $s ) => substr( $s, 3 ), array_keys( wc_get_order_statuses() ) );
        $status = $filter !== '' ? [ $filter ] : $all;

        if ( $search !== '' ) {
            // Order number, customer name, email, address… (WooCommerce's own order search).
            $ids    = array_map( 'intval', wc_order_search( $search ) );
            $orders = [];
            foreach ( $ids as $id ) {
                $order = wc_get_order( $id );
                if ( $order && $order->get_type() === 'shop_order' && in_array( $order->get_status(), $status, true ) ) {
                    $orders[] = $order;
                }
            }
            usort( $orders, static fn( $a, $b ) => $b->get_id() <=> $a->get_id() );
            $total  = count( $orders );
            $orders = array_slice( $orders, ( $page - 1 ) * 20, 20 );
            $pages  = (int) ceil( $total / 20 );
        } else {
            $result = wc_get_orders( [
                'type'     => 'shop_order',
                'status'   => $status,
                'limit'    => 20,
                'page'     => $page,
                'paginate' => true,
                'orderby'  => 'date',
                'order'    => 'DESC',
            ] );
            $orders = $result->orders;
            $total  = (int) $result->total;
            $pages  = (int) $result->max_num_pages;
        }

        $counts = [];
        foreach ( [ 'processing', 'on-hold', 'pending' ] as $s ) {
            $counts[ $s ] = (int) wc_orders_count( $s );
        }
        return [
            'items'  => array_map( [ __CLASS__, 'order_summary' ], $orders ),
            'total'  => $total,
            'pages'  => $pages,
            'page'   => $page,
            'counts' => $counts,
        ];
    }

    protected static function action_order_get( array $params ) {
        $order = self::find_order( $params['id'] ?? 0 );
        return is_wp_error( $order ) ? $order : self::order_full( $order );
    }

    /** { id, status }: only the moves in ORDER_MOVES. WooCommerce emails the customer as usual. */
    protected static function action_order_status( array $params ) {
        $order = self::find_order( $params['id'] ?? 0 );
        if ( is_wp_error( $order ) ) {
            return $order;
        }
        $to = (string) ( $params['status'] ?? '' );
        if ( ! in_array( $to, self::ORDER_MOVES[ $order->get_status() ] ?? [], true ) ) {
            return self::bad( 'This order can\'t be changed to that status.' );
        }
        $order->update_status( $to, 'Changed from the store dashboard.' );
        return self::order_full( wc_get_order( $order->get_id() ) );
    }

    /** { id, note, customer }: a private note, or a note emailed to the customer. */
    protected static function action_order_note( array $params ) {
        $order = self::find_order( $params['id'] ?? 0 );
        if ( is_wp_error( $order ) ) {
            return $order;
        }
        $note = trim( sanitize_textarea_field( (string) ( $params['note'] ?? '' ) ) );
        if ( $note === '' || mb_strlen( $note ) > 2000 ) {
            return self::bad( 'Write a note (up to 2,000 characters).' );
        }
        $order->add_order_note( esc_html( $note ), ! empty( $params['customer'] ) ? 1 : 0 );
        return self::order_full( wc_get_order( $order->get_id() ) );
    }

    /**
     * { id, amount, reason, gateway, restock }. With gateway, the payment
     * provider refunds the customer (when it supports refunds); otherwise
     * the refund is only recorded and the owner returns the money. Items go
     * back into stock only with a full refund.
     */
    protected static function action_order_refund( array $params ) {
        $order = self::find_order( $params['id'] ?? 0 );
        if ( is_wp_error( $order ) ) {
            return $order;
        }
        $left   = (float) $order->get_total() - (float) $order->get_total_refunded();
        $amount = self::price( $params['amount'] ?? '' );
        if ( $amount === null || $amount === '' || (float) $amount <= 0 ) {
            return self::bad( 'Enter the amount to refund.' );
        }
        if ( (float) $amount > round( $left, wc_get_price_decimals() ) + 0.00001 ) {
            return self::bad( 'That\'s more than what\'s left to refund (' . wc_format_decimal( $left, wc_get_price_decimals() ) . ').' );
        }
        $gateway = ! empty( $params['gateway'] );
        if ( $gateway && ! self::can_refund_online( $order ) ) {
            return self::bad( 'This payment method can\'t refund automatically. Record the refund and return the money yourself.' );
        }
        $full  = abs( (float) $amount - $left ) < 0.00001;
        $items = [];
        if ( $full && ! empty( $params['restock'] ) ) {
            foreach ( $order->get_items() as $item_id => $item ) {
                $items[ $item_id ] = [ 'qty' => $item->get_quantity(), 'refund_total' => 0 ];
            }
        }
        $refund = wc_create_refund( [
            'order_id'       => $order->get_id(),
            'amount'         => $amount,
            'reason'         => mb_substr( sanitize_text_field( (string) ( $params['reason'] ?? '' ) ), 0, 200 ),
            'refund_payment' => $gateway,
            'restock_items'  => (bool) $items,
            'line_items'     => $items,
        ] );
        if ( is_wp_error( $refund ) ) {
            return self::bad( 'The refund didn\'t go through: ' . $refund->get_error_message() );
        }
        return self::order_full( wc_get_order( $order->get_id() ) );
    }

    /** Openly Courses: { op, params } (Qwoo_Courses::dashboard). */
    protected static function action_courses( array $params ) {
        $r = Qwoo_Courses::dashboard( $params );
        return is_wp_error( $r ) ? self::bad( $r->get_error_message() ) : $r;
    }

    protected static function action_subscriptions( array $params ) {
        $r = Qwoo_Subscriptions::dashboard( $params );
        return is_wp_error( $r ) ? self::bad( $r->get_error_message() ) : $r;
    }

    protected static function action_subscriptions_tick( array $params ) {
        return Qwoo_Subscriptions::tick( max( 5, min( 40, (int) ( $params['budget'] ?? 25 ) ) ) );
    }

    /** { id?, country, state, rate, name, shipping } in the standard tax class. */
    protected static function action_tax_rate_save( array $params ) {
        $country = strtoupper( substr( sanitize_text_field( (string) ( $params['country'] ?? '' ) ), 0, 2 ) );
        $state   = strtoupper( substr( sanitize_text_field( (string) ( $params['state'] ?? '' ) ), 0, 10 ) );
        $rate    = trim( (string) ( $params['rate'] ?? '' ) );
        if ( $country !== '' && ! isset( WC()->countries->get_countries()[ $country ] ) ) {
            return self::bad( 'Choose a country (or "Everywhere").' );
        }
        if ( ! preg_match( '/^\d{1,3}(\.\d{1,4})?$/', $rate ) || (float) $rate > 100 ) {
            return self::bad( 'The rate must be a percentage between 0 and 100, like 17 or 7.5.' );
        }
        $body = [
            'country'  => $country,
            'state'    => $state,
            'rate'     => $rate,
            'name'     => mb_substr( trim( sanitize_text_field( (string) ( $params['name'] ?? '' ) ) ), 0, 50 ) ?: 'Tax',
            'shipping' => ! empty( $params['shipping'] ),
            'class'    => 'standard',
        ];
        $id     = absint( $params['id'] ?? 0 );
        $result = $id ? self::wc_rest( 'PUT', "/wc/v3/taxes/$id", $body ) : self::wc_rest( 'POST', '/wc/v3/taxes', $body );
        return is_wp_error( $result ) ? $result : [ 'rates' => self::tax_rates() ];
    }

    protected static function action_tax_rate_delete( array $params ) {
        $id     = absint( $params['id'] ?? 0 );
        $result = $id ? self::wc_rest( 'DELETE', "/wc/v3/taxes/$id", [ 'force' => true ] ) : self::bad( 'Unknown tax rate.' );
        return is_wp_error( $result ) ? $result : [ 'rates' => self::tax_rates() ];
    }

    /** Zones (in order, "everywhere else" last) with their countries and methods. */
    protected static function action_shipping_get() {
        $zones = [];
        foreach ( array_merge( array_column( WC_Shipping_Zones::get_zones(), 'id' ), [ 0 ] ) as $zone_id ) {
            $zone      = new WC_Shipping_Zone( (int) $zone_id );
            $countries = [];
            $other     = 0;
            foreach ( $zone->get_zone_locations() as $location ) {
                if ( $location->type === 'country' ) {
                    $countries[] = $location->code;
                } else {
                    $other++; // states, postcodes, continents: kept as they are
                }
            }
            $methods = [];
            foreach ( $zone->get_shipping_methods( false ) as $method ) {
                $methods[] = [
                    'instance_id' => (int) $method->instance_id,
                    'method_id'   => $method->id,
                    'title'       => html_entity_decode( (string) $method->get_title(), ENT_QUOTES ),
                    'enabled'     => $method->is_enabled(),
                    'cost'        => (string) $method->get_instance_option( 'cost', '' ),
                    'min_amount'  => (string) $method->get_instance_option( 'min_amount', '' ),
                    'requires'    => (string) $method->get_instance_option( 'requires', '' ),
                    // Our own rules, applied by Qwoo_Cart_Extras::package_rates.
                    'free_from'   => (string) $method->get_instance_option( 'qwoo_free_from', '' ),
                    // Discount for signed-in shoppers: percent off, from this cart amount (Qwoo_Cart_Extras::package_rates).
                    'member_pct'  => (string) $method->get_instance_option( 'qwoo_member_pct', '' ),
                    'member_min'  => (string) $method->get_instance_option( 'qwoo_member_min', '' ),
                    'pickup_address' => $method->id === 'local_pickup' ? (string) $method->get_instance_option( 'qwoo_pickup_address', '' ) : '',
                    'hide'        => array_values( array_map( 'intval', array_filter( explode( ',', (string) $method->get_instance_option( 'qwoo_hide', '' ) ) ) ) ),
                    'editable'    => in_array( $method->id, self::SHIPPING_METHODS, true ),
                ];
            }
            $zones[] = [
                'id'        => $zone->get_id(),
                'name'      => $zone->get_id() ? html_entity_decode( $zone->get_zone_name(), ENT_QUOTES ) : 'Everywhere else',
                'countries' => $countries,
                'other'     => $other,
                'methods'   => $methods,
            ];
        }
        return [
            'zones'     => $zones,
            'countries' => array_map( static fn( $n ) => html_entity_decode( $n, ENT_QUOTES ), WC()->countries->get_countries() ),
            'currency'  => get_woocommerce_currency(),
            // The store's country: the shipping starter offers it first.
            'base_country' => (string) WC()->countries->get_base_country(),
        ];
    }

    /** { id?, name, countries[] }. Regions other than whole countries are kept. */
    protected static function action_zone_save( array $params ) {
        $name = mb_substr( trim( sanitize_text_field( (string) ( $params['name'] ?? '' ) ) ), 0, 100 );
        if ( $name === '' ) {
            return self::bad( 'Give the shipping zone a name, like "Domestic".' );
        }
        $all       = WC()->countries->get_countries();
        $countries = array_values( array_unique( array_filter(
            array_map( static fn( $c ) => strtoupper( substr( (string) $c, 0, 2 ) ), (array) ( $params['countries'] ?? [] ) ),
            static fn( $c ) => isset( $all[ $c ] )
        ) ) );
        if ( ! $countries ) {
            return self::bad( 'Choose at least one country for this zone.' );
        }
        $id = absint( $params['id'] ?? 0 );
        if ( $id && ! self::zone_exists( $id ) ) {
            return self::error( 'qwoo_dashboard_not_found', 'This shipping zone doesn\'t exist any more.', 404 );
        }
        $zone = new WC_Shipping_Zone( $id ?: null );
        $zone->set_zone_name( $name );
        $zone->clear_locations( [ 'country' ] ); // states, postcodes… stay
        foreach ( $countries as $code ) {
            $zone->add_location( $code, 'country' );
        }
        $zone->save();
        return self::action_shipping_get();
    }

    protected static function action_zone_delete( array $params ) {
        $id = absint( $params['id'] ?? 0 );
        if ( ! $id || ! self::zone_exists( $id ) ) {
            return self::bad( 'This zone can\'t be deleted.' );
        }
        ( new WC_Shipping_Zone( $id ) )->delete();
        return self::action_shipping_get();
    }

    /**
     * { zone_id, instance_id?, method_id, title, enabled, cost, min_amount,
     * requires }. requires (free shipping) is WooCommerce's: '' (everyone),
     * min_amount, coupon (a free-shipping discount code), either or both.
     * free_from (Flat rate, Local pickup): the method is free once the cart
     * reaches it. hide (Free shipping): instance ids of the zone's other
     * methods hidden while it is offered. Both: Qwoo_Cart_Extras::package_rates.
     */
    protected static function action_method_save( array $params ) {
        $zone_id = absint( $params['zone_id'] ?? 0 );
        if ( $zone_id && ! self::zone_exists( $zone_id ) ) {
            return self::error( 'qwoo_dashboard_not_found', 'This shipping zone doesn\'t exist any more.', 404 );
        }
        $zone        = new WC_Shipping_Zone( $zone_id );
        $instance_id = absint( $params['instance_id'] ?? 0 );
        if ( $instance_id ) {
            $method = self::zone_method( $zone, $instance_id );
            if ( ! $method ) {
                return self::error( 'qwoo_dashboard_not_found', 'This shipping method doesn\'t exist any more.', 404 );
            }
            $type = $method->id;
        } else {
            $type = (string) ( $params['method_id'] ?? '' );
        }
        if ( ! in_array( $type, self::SHIPPING_METHODS, true ) ) {
            return self::bad( 'This shipping method can\'t be edited here.' );
        }

        $settings = [ 'title' => mb_substr( trim( sanitize_text_field( (string) ( $params['title'] ?? '' ) ) ), 0, 100 ) ];
        if ( $settings['title'] === '' ) {
            return self::bad( 'Give the method a name customers will see, like "Standard delivery".' );
        }
        if ( $type === 'flat_rate' || $type === 'local_pickup' || isset( Qwoo_Couriers::METHODS[ $type ] ) ) {
            $cost = self::price( $params['cost'] ?? '' );
            if ( $cost === null ) {
                return self::bad( 'The cost must be a number, like 25 or 9.90.' );
            }
            $settings['cost'] = $cost;
            if ( array_key_exists( 'free_from', $params ) ) { // older callers keep what's saved
                $from = self::price( $params['free_from'] );
                if ( $from === null ) {
                    return self::bad( 'The "free from" amount must be a number, like 300.' );
                }
                $settings['qwoo_free_from'] = ( $from !== '' && (float) $from > 0 ) ? $from : '';
            }
            // Signed-in shoppers' discount: saved only when sent (older callers keep what's saved).
            if ( array_key_exists( 'member_pct', $params ) ) {
                $pct = trim( (string) $params['member_pct'] );
                if ( $pct !== '' && ( ! is_numeric( $pct ) || (float) $pct < 0 || (float) $pct > 100 ) ) {
                    return self::bad( 'The discount for signed-in shoppers must be a percent from 1 to 100.' );
                }
                $settings['qwoo_member_pct'] = ( $pct !== '' && (float) $pct > 0 ) ? (string) round( (float) $pct, 2 ) : '';
            }
            if ( array_key_exists( 'member_min', $params ) ) {
                $min = self::price( $params['member_min'] );
                if ( $min === null ) {
                    return self::bad( 'The minimum order for the signed-in discount must be a number, like 150.' );
                }
                $settings['qwoo_member_min'] = ( $min !== '' && (float) $min > 0 ) ? $min : '';
            }
        }
        // Local pickup: where to collect the order (shown at checkout and in order emails).
        if ( $type === 'local_pickup' && array_key_exists( 'pickup_address', $params ) ) {
            $settings['qwoo_pickup_address'] = mb_substr( trim( sanitize_textarea_field( (string) $params['pickup_address'] ) ), 0, 300 );
        }
        if ( $type === 'free_shipping' ) {
            $min = self::price( $params['min_amount'] ?? '' );
            if ( $min === null ) {
                return self::bad( 'The minimum order must be a number.' );
            }
            $has_min  = $min !== '' && (float) $min > 0;
            $requires = (string) ( $params['requires'] ?? ( $has_min ? 'min_amount' : '' ) );
            if ( ! in_array( $requires, [ '', 'min_amount', 'coupon', 'either', 'both' ], true ) ) {
                return self::bad( 'Choose who gets free shipping.' );
            }
            if ( $requires !== '' && $requires !== 'coupon' && ! $has_min ) {
                return self::bad( 'Enter the minimum order for free shipping.' );
            }
            $settings['requires']   = $requires;
            $settings['min_amount'] = $min;
            if ( array_key_exists( 'hide', $params ) ) { // older callers keep what's saved
                $others = [];
                foreach ( $zone->get_shipping_methods( false ) as $other ) {
                    if ( (int) $other->instance_id !== $instance_id && $other->id !== 'free_shipping' ) {
                        $others[] = (int) $other->instance_id;
                    }
                }
                $hide = array_intersect( array_map( 'intval', (array) $params['hide'] ), $others );
                $settings['qwoo_hide'] = implode( ',', array_unique( $hide ) );
            }
        }

        if ( ! $instance_id ) {
            $instance_id = $zone->add_shipping_method( $type );
            if ( ! $instance_id ) {
                return self::bad( 'The shipping method couldn\'t be added.' );
            }
        }
        $method = self::zone_method( new WC_Shipping_Zone( $zone_id ), $instance_id );
        $method->init_instance_settings();
        update_option( $method->get_instance_option_key(), array_merge( (array) $method->instance_settings, $settings ), 'yes' );

        global $wpdb;
        $enabled = ! array_key_exists( 'enabled', $params ) || ! empty( $params['enabled'] );
        if ( $wpdb->update( "{$wpdb->prefix}woocommerce_shipping_zone_methods", [ 'is_enabled' => (int) $enabled ], [ 'instance_id' => $instance_id ] ) ) {
            do_action( 'woocommerce_shipping_zone_method_status_toggled', $instance_id, $type, $zone_id, (int) $enabled );
        }
        WC_Cache_Helper::get_transient_version( 'shipping', true );
        return self::action_shipping_get();
    }

    protected static function action_method_delete( array $params ) {
        $zone_id     = absint( $params['zone_id'] ?? 0 );
        $instance_id = absint( $params['instance_id'] ?? 0 );
        if ( $zone_id && ! self::zone_exists( $zone_id ) ) {
            return self::bad( 'This shipping zone doesn\'t exist any more.' );
        }
        $zone = new WC_Shipping_Zone( $zone_id );
        if ( ! self::zone_method( $zone, $instance_id ) ) {
            return self::bad( 'This shipping method doesn\'t exist any more.' );
        }
        $zone->delete_shipping_method( $instance_id );
        return self::action_shipping_get();
    }

    /** { zone_id, order: [ instance ids ] }: the order customers see the zone's methods in at checkout. */
    protected static function action_methods_order( array $params ) {
        global $wpdb;
        $zone_id = absint( $params['zone_id'] ?? 0 );
        if ( $zone_id && ! self::zone_exists( $zone_id ) ) {
            return self::error( 'qwoo_dashboard_not_found', 'This shipping zone doesn\'t exist any more.', 404 );
        }
        $zone = new WC_Shipping_Zone( $zone_id );
        $have = array_values( array_map( static fn( $m ) => (int) $m->instance_id, $zone->get_shipping_methods( false ) ) );
        $want = array_values( array_unique( array_map( 'absint', array_slice( (array) ( $params['order'] ?? [] ), 0, 100 ) ) ) );
        // Methods the list doesn't name keep their place after the named ones.
        $order = array_merge( array_values( array_intersect( $want, $have ) ), array_values( array_diff( $have, $want ) ) );
        foreach ( $order as $i => $instance_id ) {
            $wpdb->update( "{$wpdb->prefix}woocommerce_shipping_zone_methods", [ 'method_order' => $i + 1 ], [ 'instance_id' => $instance_id, 'zone_id' => $zone_id ] );
        }
        WC_Cache_Helper::get_transient_version( 'shipping', true );
        return self::action_shipping_get();
    }

    /** The emails the owner can send from this order now, and the automatic ones still waiting for it. */
    protected static function order_emails( WC_Order $o ): array {
        $status  = $o->get_status();
        $reviews = class_exists( 'Qwoo_Reviews' );
        $auto    = [];
        if ( $reviews && Qwoo_Reviews::waiting( $o->get_id() ) ) {
            $auto[] = [ 'key' => 'review', 'type' => 'review', 'name' => '', 'next' => 'email', 'at' => Qwoo_Reviews::waiting( $o->get_id() ) ];
        }
        if ( class_exists( 'Qwoo_Automations' ) ) {
            $auto = array_merge( $auto, Qwoo_Automations::waiting_for_order( (int) $o->get_id() ) );
        }
        return [
            'kinds' => [
                'confirm'   => ! in_array( $status, [ 'cancelled', 'failed' ], true ),
                'details'   => true,
                'completed' => $status === 'completed',
                'review'    => $status === 'completed' && $reviews && ! empty( Qwoo_Reviews::settings()['enabled'] ),
                'own'       => true,
            ],
            'auto'        => $auto,
            'review_sent' => $reviews ? (int) $o->get_meta( Qwoo_Reviews::SENT_META ) : 0,
        ];
    }

    /** For one send: this address, turned on, and (the owner's own message) this subject. Returns what puts it back. */
    protected static function mail_override( string $wc_id, string $to, string $subject ): callable {
        $recipient = static fn() => $to;
        $enabled   = static fn() => true;
        $title     = static fn( $old ) => $subject !== '' ? $subject : $old;
        add_filter( 'woocommerce_email_recipient_' . $wc_id, $recipient, 99 );
        add_filter( 'woocommerce_email_enabled_' . $wc_id, $enabled, 99 );
        add_filter( 'woocommerce_email_subject_' . $wc_id, $title, 99 );
        return static function () use ( $wc_id, $recipient, $enabled, $title ) {
            remove_filter( 'woocommerce_email_recipient_' . $wc_id, $recipient, 99 );
            remove_filter( 'woocommerce_email_enabled_' . $wc_id, $enabled, 99 );
            remove_filter( 'woocommerce_email_subject_' . $wc_id, $title, 99 );
        };
    }

    /** Stops one waiting automatic email of this order: 'review', or an automation's run ('run12'). */
    protected static function order_auto_stop( WC_Order $order, string $key ): void {
        if ( $key === 'review' && class_exists( 'Qwoo_Reviews' ) ) {
            Qwoo_Reviews::cancel_waiting( $order->get_id() );
        } elseif ( preg_match( '/^run(\d+)$/', $key, $m ) && class_exists( 'Qwoo_Automations' ) ) {
            Qwoo_Automations::stop_run( (int) $m[1], (int) $order->get_id() );
        }
    }

    /**
     * { id, kind, to?, copy_to?, subject?, message?, cancel[]? }. kind: confirm
     * (the order confirmation again), details (items and totals; no Pay
     * button: emails never link to the backend), completed, review (a review request now), own (the owner's
     * message, kept as a customer note). cancel: waiting automatic emails to
     * stop for this order. Each send is written into the order's notes.
     */
    protected static function action_order_email( array $params ) {
        $order = self::find_order( $params['id'] ?? 0 );
        if ( is_wp_error( $order ) ) {
            return $order;
        }
        $kind = (string) ( $params['kind'] ?? '' );
        if ( empty( self::order_emails( $order )['kinds'][ $kind ] ) ) {
            return self::bad( 'This email can\'t be sent for this order now.' );
        }
        $to = trim( (string) ( $params['to'] ?? '' ) );
        if ( $to === '' ) {
            $to = (string) $order->get_billing_email();
        }
        if ( ! is_email( $to ) ) {
            return self::bad( 'Enter a valid email address.' );
        }
        $copy = trim( (string) ( $params['copy_to'] ?? '' ) );
        $list = $to . ( is_email( $copy ) && strtolower( $copy ) !== strtolower( $to ) ? ',' . $copy : '' );

        foreach ( array_slice( (array) ( $params['cancel'] ?? [] ), 0, 20 ) as $key ) {
            self::order_auto_stop( $order, (string) $key );
        }

        $names = [ 'confirm' => 'Order confirmation', 'details' => 'Order details', 'completed' => 'Order completed', 'review' => 'Review request' ];
        if ( $kind === 'review' ) {
            if ( ! Qwoo_Reviews::send_now( $order->get_id(), $list ) ) {
                return self::bad( 'The review request wasn\'t sent. Every product in this order may already have a review.' );
            }
        } elseif ( $kind === 'own' ) {
            $message = trim( sanitize_textarea_field( (string) ( $params['message'] ?? '' ) ) );
            $subject = mb_substr( trim( sanitize_text_field( (string) ( $params['subject'] ?? '' ) ) ), 0, 150 );
            if ( $message === '' || mb_strlen( $message ) > 2000 ) {
                return self::bad( 'Write a message (up to 2,000 characters).' );
            }
            // A note for the customer: WooCommerce emails it, and it stays on the order.
            $undo = self::mail_override( 'customer_note', $list, $subject );
            $order->add_order_note( esc_html( $message ), 1 );
            $undo();
        } else {
            $wc_id = [ 'confirm' => $order->get_status() === 'on-hold' ? 'customer_on_hold_order' : 'customer_processing_order', 'details' => 'customer_invoice', 'completed' => 'customer_completed_order' ][ $kind ];
            $mail  = null;
            foreach ( WC()->mailer()->get_emails() as $email ) {
                if ( $email->id === $wc_id ) {
                    $mail = $email;
                }
            }
            if ( ! $mail ) {
                return self::bad( 'This email isn\'t available on your store.' );
            }
            $undo = self::mail_override( $wc_id, $list, '' );
            $mail->trigger( $order->get_id(), $order );
            $undo();
        }
        if ( $kind !== 'own' ) {
            $order->add_order_note( Qwoo_I18n::t( 'Email sent from the dashboard: {name}, to {to}', [ 'name' => Qwoo_I18n::t( $names[ $kind ] ), 'to' => str_replace( ',', ', ', $list ) ] ) );
        }
        return self::order_full( wc_get_order( $order->get_id() ) );
    }

    /** { id, key }: stops one waiting automatic email of this order. */
    protected static function action_order_auto_cancel( array $params ) {
        $order = self::find_order( $params['id'] ?? 0 );
        if ( is_wp_error( $order ) ) {
            return $order;
        }
        self::order_auto_stop( $order, (string) ( $params['key'] ?? '' ) );
        return self::order_full( wc_get_order( $order->get_id() ) );
    }

    protected static function zone_exists( $id ) {
        foreach ( WC_Shipping_Zones::get_zones() as $zone ) {
            if ( (int) $zone['id'] === (int) $id ) {
                return true;
            }
        }
        return false;
    }

    protected static function zone_method( WC_Shipping_Zone $zone, $instance_id ) {
        foreach ( $zone->get_shipping_methods( false ) as $method ) {
            if ( (int) $method->instance_id === (int) $instance_id ) {
                return $method;
            }
        }
        return null;
    }

    protected static function tax_rates() {
        $rates = [];
        foreach ( WC_Tax::get_rates_for_tax_class( '' ) as $r ) {
            $rates[] = [
                'id'       => (int) $r->tax_rate_id,
                'country'  => (string) $r->tax_rate_country,
                'state'    => (string) $r->tax_rate_state,
                'rate'     => rtrim( rtrim( (string) $r->tax_rate, '0' ), '.' ) ?: '0',
                'name'     => (string) $r->tax_rate_name,
                'shipping' => (bool) $r->tax_rate_shipping,
            ];
        }
        return $rates;
    }

    /**
     * Saves WooCommerce settings through its own settings API (which checks
     * each value: known currencies, countries, units…). $groups:
     * [ group => [ setting id => value ] ].
     */
    protected static function wc_settings( array $groups ) {
        foreach ( $groups as $group => $values ) {
            $update = [];
            foreach ( $values as $id => $value ) {
                $update[] = [ 'id' => $id, 'value' => $value ];
            }
            $result = self::wc_rest( 'POST', "/wc/v3/settings/$group/batch", [ 'update' => $update ] );
            if ( is_wp_error( $result ) ) {
                return $result;
            }
            foreach ( (array) ( $result['update'] ?? [] ) as $item ) {
                if ( ! empty( $item['error'] ) ) {
                    return self::bad( 'This setting couldn\'t be saved: ' . ( $item['error']['message'] ?? $item['id'] ?? '' ) );
                }
            }
        }
        return true;
    }

    /**
     * Calls a WooCommerce REST route inside this request, as the site's
     * administrator. Only used with the fixed routes in this class: the
     * dashboard's own checks happen before, WooCommerce's validation here.
     */
    protected static function wc_rest( $method, $route, array $body = [] ) {
        $admins = get_users( [ 'role' => 'administrator', 'number' => 1, 'orderby' => 'ID', 'fields' => 'ID' ] );
        if ( ! $admins ) {
            return self::error( 'qwoo_dashboard_no_admin', 'This store has no administrator account.', 500 );
        }
        $previous = get_current_user_id();
        wp_set_current_user( (int) $admins[0] );
        try {
            $request = new WP_REST_Request( $method, $route );
            if ( $method === 'GET' || $method === 'DELETE' ) {
                $request->set_query_params( $body );
            } else {
                $request->set_header( 'Content-Type', 'application/json' );
                $request->set_body( wp_json_encode( $body ) );
            }
            $response = rest_do_request( $request );
        } finally {
            wp_set_current_user( $previous );
        }
        $data = rest_get_server()->response_to_data( $response, false );
        if ( $response->is_error() ) {
            $message = is_array( $data ) && ! empty( $data['message'] ) ? wp_strip_all_tags( $data['message'] ) : 'WooCommerce refused this change.';
            return self::bad( $message );
        }
        return $data;
    }

    protected static function find_order( $id ) {
        $order = absint( $id ) ? wc_get_order( absint( $id ) ) : false;
        if ( ! $order || $order->get_type() !== 'shop_order' || $order->get_status() === 'checkout-draft' ) {
            return self::error( 'qwoo_dashboard_not_found', 'This order doesn\'t exist.', 404 );
        }
        return $order;
    }

    protected static function can_refund_online( WC_Order $order ) {
        $gateways = WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : [];
        $gateway  = $gateways[ $order->get_payment_method() ] ?? null;
        return $gateway && $gateway->supports( 'refunds' ) && $gateway->can_refund_order( $order );
    }

    protected static function order_summary( WC_Order $o ) {
        $created = $o->get_date_created();
        return [
            'id'       => $o->get_id(),
            'number'   => (string) $o->get_order_number(),
            'date'     => $created ? $created->getTimestamp() : null,
            'status'   => $o->get_status(),
            'label'    => wc_get_order_status_name( $o->get_status() ),
            'total'    => (float) $o->get_total(),
            'refunded' => (float) $o->get_total_refunded(),
            'currency' => $o->get_currency(),
            'customer' => trim( $o->get_billing_first_name() . ' ' . $o->get_billing_last_name() ),
            'items'    => $o->get_item_count(),
            // Courier shipment or a typed tracking number (Qwoo_Couriers).
            'shipment' => Qwoo_Couriers::summary( $o ),
        ];
    }

    protected static function order_full( WC_Order $o ) {
        $items = [];
        foreach ( $o->get_items() as $item ) {
            /** @var WC_Order_Item_Product $item */
            $product = $item->get_product();
            $meta    = [];
            foreach ( $item->get_all_formatted_meta_data() as $m ) {
                $meta[] = wp_strip_all_tags( $m->display_key ) . ': ' . wp_strip_all_tags( $m->display_value );
            }
            $items[] = [
                'name'     => html_entity_decode( $item->get_name(), ENT_QUOTES ),
                'qty'      => (int) $item->get_quantity(),
                'total'    => (float) $item->get_total() + (float) $item->get_total_tax(),
                'sku'      => $product ? $product->get_sku() : '',
                'image'    => $product ? self::image_url( $product->get_image_id(), 'woocommerce_thumbnail' ) : '',
                'product'  => $product ? ( $product->get_parent_id() ?: $product->get_id() ) : 0,
                'meta'     => $meta,
                // The shopper's answers to the product's questions (files open through order_field_file).
                'item_id'  => (int) $item->get_id(),
                'fields'   => Qwoo_Product_Fields::for_order_item( $item ),
            ];
        }
        $notes = [];
        foreach ( wc_get_order_notes( [ 'order_id' => $o->get_id() ] ) as $note ) {
            $notes[] = [
                'id'       => (int) $note->id,
                'text'     => html_entity_decode( wp_strip_all_tags( $note->content ), ENT_QUOTES ),
                'customer' => (bool) $note->customer_note,
                'date'     => $note->date_created ? $note->date_created->getTimestamp() : null,
            ];
        }
        $refunds = [];
        foreach ( $o->get_refunds() as $refund ) {
            $date      = $refund->get_date_created();
            $refunds[] = [ 'amount' => (float) $refund->get_amount(), 'reason' => $refund->get_reason(), 'date' => $date ? $date->getTimestamp() : null ];
        }
        $address = static function ( array $fields ) {
            $text = WC()->countries->get_formatted_address( $fields, "\n" );
            return trim( html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES ) );
        };
        $paid = $o->get_date_paid();
        return self::order_summary( $o ) + [
            'moves'        => array_map( static fn( $s ) => [ 'status' => $s, 'label' => wc_get_order_status_name( $s ) ], self::ORDER_MOVES[ $o->get_status() ] ?? [] ),
            'subtotal'     => (float) $o->get_subtotal(),
            'shipping'     => (float) $o->get_shipping_total() + (float) $o->get_shipping_tax(),
            'discount'     => (float) $o->get_discount_total(),
            // Deals that applied by themselves (Qwoo_Deals): part of the discount above.
            'deals'        => class_exists( 'Qwoo_Deals' ) ? Qwoo_Deals::for_order( $o ) : [],
            'tax'          => (float) $o->get_total_tax(),
            'payment'      => $o->get_payment_method_title(),
            'paid'         => $paid ? $paid->getTimestamp() : null,
            // Cash on delivery: WooCommerce counts it as paid once it's processing, but the money comes later.
            'on_delivery'  => $o->get_payment_method() === 'cod',
            'online_refund' => self::can_refund_online( $o ),
            'shipping_via' => $o->get_shipping_method(),
            'email'        => $o->get_billing_email(),
            // The Customers screen: by email (an account with it is found from there), else the account.
            'customer_key' => $o->get_billing_email() !== '' ? 'g' . $o->get_id() : ( $o->get_customer_id() ? 'u' . $o->get_customer_id() : '' ),
            'phone'        => $o->get_billing_phone(),
            'billing'      => $address( $o->get_address( 'billing' ) ),
            'ship_to'      => $o->has_shipping_address() ? $address( $o->get_address( 'shipping' ) ) : '',
            'customer_note' => $o->get_customer_note(),
            'line_items'   => $items,
            'notes'        => $notes,
            'refunds'      => $refunds,
            // Cards that paid for this order, and cards bought in it.
            'gift_cards'   => Qwoo_Gift_Cards::for_order( $o ),
            // What can be emailed from this order now, and the automatic emails still waiting for it.
            'emails'       => self::order_emails( $o ),
            // The shipping card: send to a courier, label, tracking (Qwoo_Couriers).
            'shipping_info' => Qwoo_Couriers::order_view( $o ),
        ];
    }

    /** { id, item, field }: a file the shopper added to an order line, for the owner only: { name, mime, data (base64) }. */
    protected static function action_order_field_file( array $params ) {
        $order = self::find_order( $params['id'] ?? 0 );
        if ( is_wp_error( $order ) ) {
            return $order;
        }
        $file = Qwoo_Product_Fields::order_file( $order, absint( $params['item'] ?? 0 ), (string) ( $params['field'] ?? '' ) );
        return is_wp_error( $file ) ? self::bad( $file->get_error_message() ) : $file;
    }

    protected static function find_product( $id ) {
        $id      = absint( $id );
        $product = $id && get_post_type( $id ) === 'product' ? wc_get_product( $id ) : null;
        if ( ! $product || ! in_array( $product->get_status(), [ 'publish', 'draft', 'pending', 'private' ], true ) ) {
            return self::error( 'qwoo_dashboard_not_found', 'This product doesn\'t exist any more.', 404 );
        }
        return $product;
    }

    protected static function product_summary( WC_Product $p ) {
        $variable = $p->is_type( 'variable' );
        return [
            'id'           => $p->get_id(),
            'name'         => html_entity_decode( $p->get_name(), ENT_QUOTES ),
            'status'       => $p->get_status(),
            'type'         => $p->get_type(),
            'price'        => (string) $p->get_price(),
            'price_max'    => $variable ? (string) $p->get_variation_price( 'max' ) : (string) $p->get_price(),
            // Before the sale (a range for products with options), when on sale.
            'on_sale'      => $p->is_on_sale(),
            'regular_min'  => $variable ? (string) $p->get_variation_regular_price( 'min' ) : (string) $p->get_regular_price(),
            'regular_max'  => $variable ? (string) $p->get_variation_regular_price( 'max' ) : (string) $p->get_regular_price(),
            'regular'      => (string) $p->get_regular_price(),
            'sale'         => (string) $p->get_sale_price(),
            'stock'        => $p->get_stock_status(),
            'quantity'     => $p->managing_stock() ? $p->get_stock_quantity() : null,
            'combinations' => $variable ? count( $p->get_children() ) : 0,
            'image'        => self::image_url( $p->get_image_id(), 'woocommerce_thumbnail' ),
            'created'      => $p->get_date_created() ? $p->get_date_created()->getTimestamp() : null,
            // WooCommerce's own count (paid orders; cancelled ones taken off).
            'sold'         => (int) $p->get_total_sales(),
            // A sample product (the AI's prompt setup): shown, never sold.
            'sample'       => Qwoo_Sample_Products::is_sample( $p ),
            // What it is beyond a plain product (badges in the list): giftcard, course, booking (+ service id), subscription.
            'kinds'        => self::product_kinds( $p ),
            'service_id'   => (int) $p->get_meta( '_qwoo_appt_service' ),
        ];
    }

    /** A product's kinds for the list's badges. Other features add theirs through the qwoo_product_kinds filter. */
    protected static function product_kinds( WC_Product $p ): array {
        $kinds = [];
        if ( class_exists( 'Qwoo_Gift_Cards' ) && Qwoo_Gift_Cards::is_gift( $p ) ) $kinds[] = 'giftcard';
        if ( class_exists( 'Qwoo_Courses' ) && array_filter( (array) get_post_meta( $p->get_id(), Qwoo_Courses::PRODUCT ) ) ) $kinds[] = 'course';
        if ( $p->get_meta( '_qwoo_appt_service' ) || $p->get_meta( '_qwoo_appt_package' ) ) $kinds[] = 'booking';
        return array_values( array_unique( (array) apply_filters( 'qwoo_product_kinds', $kinds, $p ) ) );
    }

    /** Product ids of one kind (the list's type filter). Other features answer theirs through qwoo_product_kind_ids. */
    protected static function product_kind_ids( string $kind ): array {
        global $wpdb;
        $meta = [
            'giftcard' => [ class_exists( 'Qwoo_Gift_Cards' ) ? Qwoo_Gift_Cards::META : '' ],
            'course'   => [ class_exists( 'Qwoo_Courses' ) ? Qwoo_Courses::PRODUCT : '' ],
            'booking'  => [ '_qwoo_appt_service', '_qwoo_appt_package' ],
        ];
        $ids = [];
        foreach ( array_filter( $meta[ $kind ] ?? [] ) as $key ) {
            $ids = array_merge( $ids, array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
                "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value <> '' AND meta_value <> '0'", $key
            ) ) ) );
        }
        return array_values( array_unique( array_map( 'intval', (array) apply_filters( 'qwoo_product_kind_ids', $ids, $kind ) ) ) );
    }

    /**
     * The options of a product with options, as the editor uses them:
     * attributes [ { name, options: [ choice names ], shared } ] and
     * variations [ { id, options: { name: choice name ('' = any) }, regular,
     * sale, sku, manage_stock, quantity, stock, image_id, enabled } ].
     */
    protected static function product_options( WC_Product $p ) {
        if ( ! $p->is_type( 'variable' ) ) {
            return [ 'attributes' => [], 'variations' => [], 'default_choices' => (object) [] ];
        }
        $attributes = [];
        $lookup     = []; // attribute key => [ name, [ stored value (sanitized) => choice name ] ]
        foreach ( $p->get_attributes() as $key => $attr ) {
            if ( ! $attr->get_variation() ) {
                continue;
            }
            $choices = [];
            if ( $attr->is_taxonomy() ) {
                $name = self::attr_label( $attr );
                foreach ( $attr->get_terms() ?: [] as $term ) {
                    $choices[ $term->slug ] = html_entity_decode( $term->name, ENT_QUOTES );
                }
            } else {
                $name = $attr->get_name();
                foreach ( $attr->get_options() as $option ) {
                    $choices[ sanitize_title( $option ) ] = $option;
                }
            }
            $attributes[]   = [ 'name' => $name, 'options' => array_values( $choices ), 'shared' => $attr->is_taxonomy(), 'visible' => (bool) $attr->get_visible() ];
            $lookup[ $key ] = [ $name, $choices ];
        }
        $variations = [];
        foreach ( $p->get_children() as $child ) {
            $v = wc_get_product( $child );
            if ( ! $v ) {
                continue;
            }
            $options = [];
            foreach ( $lookup as $key => [ $name, $choices ] ) {
                $stored           = (string) ( $v->get_attributes( 'edit' )[ $key ] ?? '' );
                $options[ $name ] = $stored === '' ? '' : ( $choices[ $stored ] ?? $choices[ sanitize_title( $stored ) ] ?? $stored );
            }
            $variations[] = [
                'id'           => $v->get_id(),
                'options'      => $options,
                'regular'      => (string) $v->get_regular_price( 'edit' ),
                'sale'         => (string) $v->get_sale_price( 'edit' ),
                'sku'          => (string) $v->get_sku( 'edit' ),
                'manage_stock' => $v->get_manage_stock( 'edit' ) === true,
                'quantity'     => $v->get_manage_stock( 'edit' ) === true ? $v->get_stock_quantity() : null,
                'stock'        => $v->get_stock_status( 'edit' ),
                'image_id'     => (int) $v->get_image_id( 'edit' ),
                'image'        => self::image_url( $v->get_image_id( 'edit' ), 'woocommerce_thumbnail' ),
                'enabled'      => $v->get_status( 'edit' ) === 'publish',
            ];
        }
        return [ 'attributes' => $attributes, 'variations' => $variations, 'default_choices' => (object) self::default_choices( $p ) ];
    }

    protected static function product_full( WC_Product $p ) {
        // Photos and videos in the owner's order: { id, url, kind: image | svg | video }.
        $images = [];
        foreach ( array_merge( [ $p->get_image_id() ], $p->get_gallery_image_ids() ) as $id ) {
            $url = self::image_url( $id, 'woocommerce_thumbnail' );
            if ( $url !== '' ) {
                $images[] = [ 'id' => (int) $id, 'url' => $url, 'kind' => Qwoo_Media_Support::kind( $id ) ];
            }
        }
        foreach ( Qwoo_Media_Support::product_videos( $p ) as $video ) {
            array_splice( $images, min( $video['position'], count( $images ) ), 0, [ [ 'id' => $video['id'], 'url' => $video['src'], 'kind' => 'video' ] ] );
        }
        $description = (string) $p->get_description();
        return self::product_summary( $p ) + self::product_options( $p ) + [ 'details' => self::product_details( $p ) ] + self::sale_dates_of( $p ) + Qwoo_Product_Extras::for_editor( $p ) + Qwoo_Product_Fields::for_editor( $p ) + Qwoo_Model_3d::for_editor( $p ) + Qwoo_Courses::for_editor( $p ) + Qwoo_Subscriptions::for_editor( $p ) + [
            'editable'     => $p->is_type( self::EDITABLE_TYPES ),
            // A gift card's settings, rules and cards sold; null for other products.
            'giftcard'     => Qwoo_Gift_Cards::for_editor( $p ),
            // For the formatted editor: what it can show (anything else is dropped when saving).
            'description_html' => self::clean_description( wpautop( $description ) ),
            'short_description_html' => self::clean_description( wpautop( (string) $p->get_short_description() ) ),
            'sku'        => $p->get_sku(),
            'manage_stock' => $p->managing_stock(),
            'categories'   => array_map( 'intval', $p->get_category_ids() ),
            'images'       => $images,
            'description'  => self::to_text( $description ),
            // Formatting beyond paragraphs (lists, bold…) would be lost if
            // the owner edits the text in an older dashboard; it says so.
            'formatted'    => (bool) preg_match( '/<(?!\/?(p|br)\b)[a-z]/i', $description ),
            // Formatting the editor can't keep (tables, images, colors…): it warns before it's lost.
            'formatting_lost' => self::formatting_lost( $description ),
            'currency'     => get_woocommerce_currency(),
            'decimals'     => wc_get_price_decimals(),
            // The address on the storefront, shown decoded ("טבעת-זהב").
            'slug'         => urldecode( (string) get_post_field( 'post_name', $p->get_id() ) ),
            // Drafts get their address when first published.
            'url'          => get_post_field( 'post_name', $p->get_id() ) !== '' ? Qwoo_Seo::url( '/product/' . get_post_field( 'post_name', $p->get_id() ) ) : '',
            'seo'          => Qwoo_Seo::for_editor( $p->get_id(), 'post' ),
            'seo_defaults' => Qwoo_Seo::product_defaults( $p ),
            'translations' => Qwoo_Translations::for_dashboard( 'product', $p->get_id() ),
            'shipping'     => [
                'weight' => (string) $p->get_weight( 'edit' ),
                'length' => (string) $p->get_length( 'edit' ),
                'width'  => (string) $p->get_width( 'edit' ),
                'height' => (string) $p->get_height( 'edit' ),
            ],
            'weight_unit'    => (string) get_option( 'woocommerce_weight_unit', 'kg' ),
            'dimension_unit' => (string) get_option( 'woocommerce_dimension_unit', 'cm' ),
        ];
    }

    /** Whether a description has tags or attributes the formatted editor drops. */
    protected static function formatting_lost( $description ) {
        $description = (string) $description;
        if ( ! preg_match( '/<[a-z]/i', $description ) ) {
            return false;
        }
        $plain = static fn( $html ) => preg_replace( '/\s+/', '', wp_strip_all_tags( $html ) );
        $kept  = wp_kses( wpautop( $description ), self::DESCRIPTION_TAGS, [ 'http', 'https', 'mailto', 'tel' ] );
        // Tags with attributes (style, class…) or other tags (img, table…) are gone; the text stays.
        return (bool) preg_match( '/<(?!\/?(p|br|strong|b|em|i|h3|h4|ul|ol|li|a)[\s>\/])[a-z]/i', $description )
            || (bool) preg_match( '/<(p|strong|b|em|i|h3|h4|ul|ol|li)\s[^>]*>/i', $description )
            || $plain( $kept ) !== $plain( wpautop( $description ) );
    }
}

Qwoo_Platform_Dashboard::init();
