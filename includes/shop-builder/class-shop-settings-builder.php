<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Shop Builder — split into this folder to keep any single file readable.
 * Everything still behaves as ONE class (Shop_Settings_Builder): constants
 * live on the Shop_Builder_Constants base class it extends, and every method
 * lives in a trait grouped by concern, `use`'d below.
 *
 * File map (all in this folder):
 *   class-sb-constants.php        Field schema (BLOCK_SCHEMA, SECTION_STYLE_FIELDS, ...) + shared constants
 *   trait-sb-color-helpers.php    Global color palette + render_color_field()
 *   trait-sb-contact.php          Contact Button (hrefs, sanitizing, REST payload)
 *   trait-sb-sanitizers.php       Schema-driven sanitizing + public JSON output
 *   trait-sb-migration.php        Schema migrations (v1 -> v2 -> v3), run once on admin_init
 *   trait-sb-forms.php            Form block submissions (REST endpoint + Form Entries post type)
 *   trait-sb-ajax.php             wp_ajax_* callbacks (search, icons, save draft)
 *   trait-sb-rest.php             Frontend preview-URL builder
 *   trait-sb-github-push.php      "Push to Live Website" GitHub batch commit
 *   trait-sb-history.php          Saved versions (restore) + section templates
 *   trait-sb-template-import.php  Starter-template import from published files (platform stores)
 *   trait-sb-platform.php         The builder for the platform's owner dashboard (Design section)
 *   trait-sb-package.php          The Store builder's part of a store export / import file
 *   trait-sb-shop-templates.php   The shop pages as block-built templates (old slot pages converted)
 *   trait-sb-loops.php            Card designs (loop templates) for products, categories, posts, reviews
 *   trait-sb-admin-fields.php     Builder mount points + data the JS builder needs
 *   trait-sb-admin-page.php       Menu, enqueue, and settings_page_html()
 */

require_once __DIR__ . '/class-sb-constants.php';
require_once __DIR__ . '/trait-sb-color-helpers.php';
require_once __DIR__ . '/trait-sb-contact.php';
require_once __DIR__ . '/trait-sb-sanitizers.php';
require_once __DIR__ . '/trait-sb-migration.php';
require_once __DIR__ . '/trait-sb-forms.php';
require_once __DIR__ . '/trait-sb-ajax.php';
require_once __DIR__ . '/trait-sb-rest.php';
require_once __DIR__ . '/trait-sb-github-push.php';
require_once __DIR__ . '/trait-sb-history.php';
require_once __DIR__ . '/trait-sb-template-import.php';
require_once __DIR__ . '/trait-sb-platform.php';
require_once __DIR__ . '/trait-sb-pages.php';
require_once __DIR__ . '/trait-sb-menus.php';
require_once __DIR__ . '/trait-sb-layouts.php';
require_once __DIR__ . '/trait-sb-store-pages.php';
require_once __DIR__ . '/trait-sb-languages.php';
require_once __DIR__ . '/trait-sb-package.php';
require_once __DIR__ . '/trait-sb-loops.php';
require_once __DIR__ . '/trait-sb-popups.php';
require_once __DIR__ . '/trait-sb-shop-templates.php';
require_once __DIR__ . '/trait-sb-admin-fields.php';
require_once __DIR__ . '/trait-sb-admin-page.php';

class Shop_Settings_Builder extends Shop_Builder_Constants {

    use SB_Color_Helpers;
    use SB_Contact;
    use SB_Sanitizers;
    use SB_Migration;
    use SB_Forms;
    use SB_Ajax;
    use SB_Rest;
    use SB_Github_Push;
    use SB_History;
    use SB_Template_Import;
    use SB_Platform;
    use SB_Pages;
    use SB_Menus;
    use SB_Layouts;
    use SB_Store_Pages;
    use SB_Languages;
    use SB_Package;
    use SB_Loops;
    use SB_Popups;
    use SB_Shop_Templates;
    use SB_Admin_Fields;
    use SB_Admin_Page;

    /** @var self|null The instance created below (hooks are registered once). */
    private static $instance = null;

    public static function instance() {
        return self::$instance ?? new self();
    }

    /**
     * The installed app's bar colour (pwa theme_color) follows the store's main colour (secondary) while it was
     * the same as it, and its background (background_color) the page colour (primary): run 5 (2026-11-29) kept the
     * starter's #1d1b2e after the AI design set the store's own colours. A colour the owner chose apart stays.
     */
    public static function app_colors_follow( $new, $old ) {
        if ( ! is_array( $new ) || ! is_array( $old ) ) {
            return $new;
        }
        $was  = (array) ( $old['branding']['global_colors'] ?? [] );
        $now  = (array) ( $new['branding']['global_colors'] ?? [] );
        $same = static fn( $a, $b ) => strtolower( trim( (string) $a ) ) === strtolower( trim( (string) $b ) );
        foreach ( [ 'theme_color' => 'secondary', 'background_color' => 'primary' ] as $field => $key ) {
            $color = (string) ( $now[ $key ] ?? '' );
            if ( $color === '' || ! sanitize_hex_color( $color ) || $same( $color, $was[ $key ] ?? '' ) ) {
                continue;
            }
            $app_old = (string) ( $old['pwa'][ $field ] ?? '' );
            $app_new = (string) ( $new['pwa'][ $field ] ?? '' );
            // Untouched by this save and following the old colour (or never set): follow the new one.
            if ( $same( $app_new, $app_old ) && ( $app_old === '' || $same( $app_old, $was[ $key ] ?? '' ) ) ) {
                $new['pwa']           = (array) ( $new['pwa'] ?? [] );
                $new['pwa'][ $field ] = $color;
            }
        }
        return $new;
    }

    public function __construct() {
        self::$instance = $this;
        add_filter( 'pre_update_option_shop_builder_options', [ __CLASS__, 'app_colors_follow' ], 10, 2 );
        add_action( 'wp_loaded', [ __CLASS__, 'maybe_remake_icons' ], 99 );
        add_action( 'admin_menu',            [ $this, 'add_admin_menu' ] );
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );
        // Priority 5: must run BEFORE register_shop_settings() (default
        // priority 10, also on admin_init) so any settings page render or
        // save this request already sees current-schema data.
        add_action( 'admin_init',            [ $this, 'maybe_migrate_sections' ], 5 );
        add_action( 'admin_init',            [ __CLASS__, 'upgrade_default_alignment' ], 6 );
        add_action( 'admin_init',            [ __CLASS__, 'upgrade_margin_sides' ], 6 );
        add_action( 'admin_init',            [ __CLASS__, 'upgrade_announcement' ], 6 );
        add_action( 'admin_init',            [ __CLASS__, 'ensure_store_pages' ], 6 );
        add_action( 'admin_init',            [ __CLASS__, 'upgrade_shop_templates' ], 7 );
        add_action( 'admin_init',            [ $this, 'register_shop_settings' ] );
        add_action( 'init',                  [ $this, 'register_form_entry_post_type' ] );
        add_action( 'rest_api_init',         [ $this, 'register_form_submit_endpoint' ] );
        add_action( 'wp_ajax_save_shop_builder_draft',      [ $this, 'ajax_save_settings' ] );
        add_action( 'wp_ajax_push_to_github',               [ $this, 'handle_github_push' ] );
        add_action( 'wp_ajax_shop_builder_product_search',  [ $this, 'add_featured_products_search_ajax' ] );
        add_action( 'wp_ajax_shop_builder_category_search', [ $this, 'ajax_category_search' ] );
        add_action( 'wp_ajax_shop_builder_tag_search',      [ $this, 'ajax_tag_search' ] );
        add_action( 'wp_ajax_shop_builder_generate_icons',  [ $this, 'ajax_generate_and_sync_icons' ] );
        add_action( 'wp_ajax_shop_builder_list_revisions',  [ $this, 'ajax_list_revisions' ] );
        add_action( 'wp_ajax_shop_builder_get_revision',    [ $this, 'ajax_get_revision' ] );
        add_action( 'wp_ajax_shop_builder_save_template',   [ $this, 'ajax_save_template' ] );
        add_action( 'wp_ajax_shop_builder_get_template',    [ $this, 'ajax_get_template' ] );
        add_action( 'wp_ajax_shop_builder_delete_template', [ $this, 'ajax_delete_template' ] );
        add_filter( 'manage_' . self::FORM_ENTRY_POST_TYPE . '_posts_columns',       [ $this, 'form_entry_columns' ] );
        add_action( 'manage_' . self::FORM_ENTRY_POST_TYPE . '_posts_custom_column', [ $this, 'form_entry_column_content' ], 10, 2 );
    }
}

new Shop_Settings_Builder();
