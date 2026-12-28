<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Starter-template import ("reverse setup"): turns a template's published
 * files back into Shop Builder data, so a new store's builder starts with
 * exactly what the template shows. The files are read from this store's
 * content repo (which the platform created from the template).
 *
 * It reverses the push flow (handle_github_push() + output_sections()):
 *   - image/video payloads {url, width, height} become Media Library
 *     attachments (uploaded from the repo, or downloaded when the template
 *     links a file on another site, like videos) and the field gets the
 *     attachment id back;
 *   - ISO datetimes go back to "Y-m-dTH:i" in the store's timezone;
 *   - home hero_image and branding logo / app_icon become their *_id fields;
 *   - the result goes through sanitize_options(), like a normal save.
 *
 * Uploading images takes time, so the work is split into calls of a few
 * seconds: the platform calls import_template_step() until it answers
 * done. Progress is kept in the qwoo_template_import option.
 */
trait SB_Template_Import {

    private static $import_option = 'qwoo_template_import';

    /**
     * Runs the import for up to $budget seconds.
     *
     * @return array [ 'done' => bool, ... ] or [ 'error' => message ].
     */
    public static function import_template_step( $budget = 20.0 ) {
        // WebP copies of the starter's pictures: later, by the background batch (store setup speed, 2026-11-29).
        if ( class_exists( 'Qwoo_Webp' ) ) Qwoo_Webp::defer();
        $gh = Qwoo_Platform_Connection::github_settings();
        if ( ! $gh ) {
            return [ 'error' => 'No access to the content repository.' ];
        }

        $state = get_option( self::$import_option, [] );
        $state = is_array( $state ) ? $state : [];
        if ( ! empty( $state['done'] ) ) {
            return [ 'done' => true ] + (array) ( $state['summary'] ?? [] );
        }

        // 1. Read the template's page settings.
        if ( empty( $state['pages'] ) ) {
            $pages = [];
            foreach ( self::publishable_pages() as $slug ) {
                $raw = self::template_repo_file( $gh, "public/config/{$slug}.json" );
                if ( $raw === false ) {
                    return [ 'error' => "Could not read public/config/{$slug}.json from the content repository." ];
                }
                if ( $raw === null ) continue; // this template doesn't set that page
                $json = json_decode( $raw, true );
                if ( is_array( $json ) ) $pages[ $slug ] = $json;
            }
            if ( ! $pages ) {
                return [ 'error' => 'The content repository has no page settings (public/config/*.json).' ];
            }
            $state = [
                'pages'  => $pages,
                'images' => self::template_images( $pages ),
                'map'    => [],
                'failed' => [],
            ];
            update_option( self::$import_option, $state, false );
        }

        // 2. Media: one file at a time, saving progress after each.
        $deadline = microtime( true ) + $budget;
        foreach ( $state['images'] as $key => $source ) {
            if ( isset( $state['map'][ $key ] ) || isset( $state['failed'][ $key ] ) ) continue;
            if ( microtime( true ) > $deadline ) {
                return [ 'done' => false, 'imported' => count( $state['map'] ), 'total' => count( $state['images'] ) ];
            }
            $result = self::template_import_media( $gh, $source );
            if ( is_int( $result ) ) {
                $state['map'][ $key ] = $result;
            } else {
                $state['failed'][ $key ] = $result;
            }
            update_option( self::$import_option, $state, false );
        }

        // 3. Builder data, saved like a normal save.
        $input = [];
        foreach ( $state['pages'] as $slug => $page ) {
            $data = $page;
            if ( isset( $data['sections'] ) && is_array( $data['sections'] ) ) {
                $data['sections'] = self::reverse_sections( $data['sections'], $state['map'] );
            }
            if ( $slug === 'home' ) {
                $data['hero_image_id'] = self::mapped_id( $page['hero_image'] ?? '', 'public/homepage-hero/', $state['map'] );
                unset( $data['hero_image'] );
            }
            if ( $slug === 'branding' ) {
                $data['logo_id']     = self::mapped_id( $page['logo'] ?? '', 'public/branding/', $state['map'] );
                $data['app_icon_id'] = self::mapped_id( $page['app_icon'] ?? '', 'public/branding/', $state['map'] );
                unset( $data['logo'], $data['app_icon'] );
            }
            $input[ $slug ] = $data;
        }

        $clean = self::instance()->sanitize_options( $input );
        // Keep anything the template doesn't cover (e.g. the contact button).
        $final = array_merge( (array) get_option( 'shop_builder_options', [] ), $clean );
        update_option( 'shop_builder_options', $final );
        self::record_revision( $final );

        $summary = [
            'pages'  => array_keys( $state['pages'] ),
            'images' => count( $state['map'] ),
            'failed' => array_values( $state['failed'] ),
        ];
        update_option( self::$import_option, [ 'done' => true, 'summary' => $summary, 'map' => $state['map'] ], false );

        return [ 'done' => true ] + $summary;
    }

    /* ---------------- the owner's branding (platform signup) ---------------- */

    private static $branding_option = 'qwoo_platform_branding';

    /**
     * Applies what the owner chose when signing up, after the template
     * import: colors, logo and app icon (Branding tab), and the store name
     * and colors (PWA tab). Then pushes every page to the content repo, which
     * redeploys the storefront, and regenerates the app icons from the new
     * icon. Runs once; later calls answer done.
     *
     * @param array $input [
     *   'name'   => store name,
     *   'colors' => [ 'primary' => '#hex', 'secondary' => ..., 'accent' => ..., 'text' => ... ] (any subset),
     *   'logo'   => [ 'name' => file name, 'data' => base64 ] (optional),
     *   'icon'   => [ 'name' => file name, 'data' => base64 ] (optional, square PNG/JPG/WebP),
     *   'template' => [ 'names' => [ the template shop's names ], 'keep' => bool ] (a store copy template:
     *                 unless kept, its logo and shop name become the owner's),
     * ]
     * @return array [ 'done' => true, 'warnings' => [...] ] or [ 'error' => message ].
     */
    /**
     * From the setup form: the time zone (a new WordPress is on UTC), the business address, and
     * Israeli stores' week starting on Sunday. Every value is checked again here.
     */
    public static function apply_setup_settings( array $setup, string $lang = '' ): void {
        $country = strtoupper( (string) ( $setup['country'] ?? '' ) );
        if ( preg_match( '/^[A-Z]{2}$/', $country ) && ( ! QWOO_HAS_SHOP || function_exists( 'WC' ) ) && isset( qwoo_countries()[ $country ] ) ) {
            update_option( 'woocommerce_default_country', $country );
            if ( $country === 'IL' ) {
                update_option( 'woocommerce_currency', 'ILS' );
                update_option( 'woocommerce_weight_unit', 'kg' );
                update_option( 'woocommerce_dimension_unit', 'cm' );
            }
        }
        // An explicit currency (the prompt setup) wins over the country's.
        $currency = strtoupper( (string) ( $setup['currency'] ?? '' ) );
        if ( preg_match( '/^[A-Z]{3}$/', $currency ) && ( ! QWOO_HAS_SHOP || function_exists( 'get_woocommerce_currencies' ) ) && isset( qwoo_currencies()[ $currency ] ) ) {
            update_option( 'woocommerce_currency', $currency );
        }
        foreach ( [ 'address1' => 'woocommerce_store_address', 'city' => 'woocommerce_store_city', 'postcode' => 'woocommerce_store_postcode' ] as $key => $option ) {
            $value = mb_substr( trim( sanitize_text_field( (string) ( $setup[ $key ] ?? '' ) ) ), 0, 120 );
            if ( $value !== '' ) update_option( $option, $value );
        }
        $store_country = strtok( (string) get_option( 'woocommerce_default_country' ), ':' );
        // Time zone (a new WordPress is on UTC). A browser on UTC (or none) says nothing about the
        // business: then the country's zone when it has only one, else Israel's for a Hebrew store.
        $zone = (string) ( $setup['timezone'] ?? '' );
        if ( $zone === '' || $zone === 'UTC' || strpos( $zone, 'Etc/' ) === 0 || ! in_array( $zone, timezone_identifiers_list(), true ) ) {
            $zone = '';
            if ( is_string( $store_country ) && preg_match( '/^[A-Z]{2}$/', $store_country ) ) {
                $zones = DateTimeZone::listIdentifiers( DateTimeZone::PER_COUNTRY, $store_country );
                if ( is_array( $zones ) && count( $zones ) === 1 ) $zone = $zones[0];
            }
            if ( $zone === '' && $lang === 'he' ) $zone = 'Asia/Jerusalem';
        }
        if ( $zone !== '' ) {
            update_option( 'timezone_string', $zone );
            update_option( 'gmt_offset', '' );
        }
        // Weeks start on Sunday in Israel (WordPress' default is Monday).
        if ( $store_country === 'IL' || $zone === 'Asia/Jerusalem' || $lang === 'he' ) {
            update_option( 'start_of_week', 0 );
        }
        // Israeli / Hebrew stores: 24-hour times and day/month/year dates (WordPress' are "12:28 pm", "November 17, 2026").
        if ( $store_country === 'IL' || $lang === 'he' ) {
            update_option( 'time_format', 'H:i' );
            update_option( 'date_format', 'd/m/Y' );
        }
    }

    public static function apply_platform_branding( array $input ) {
        $state = get_option( self::$branding_option, [] );
        $state = is_array( $state ) ? $state : [];
        if ( ! empty( $state['done'] ) ) {
            return [ 'done' => true, 'warnings' => (array) ( $state['warnings'] ?? [] ) ];
        }
        // Stores made since platform 0.199.0 have no content repo of their own (they publish on
        // themselves, Qwoo_Site_Content). Nothing here needs one: the owner's files come in the request.
        $gh = Qwoo_Platform_Connection::github_settings() ?: [];

        // The store's language first: the pages made below are in it.
        if ( ! empty( $input['lang'] ) && class_exists( 'Qwoo_Store_Language' ) && empty( $state['lang_done'] ) ) {
            $set = Qwoo_Store_Language::set( (string) $input['lang'], false );
            if ( is_wp_error( $set ) && $set->get_error_code() !== 'qwoo_lang_partial' ) {
                return [ 'error' => $set->get_error_message() ];
            }
            // A Hebrew store sells in Israel: WooCommerce's own defaults are the USA, dollars, lbs and inches.
            if ( $input['lang'] === 'he' ) {
                update_option( 'woocommerce_default_country', 'IL' );
                update_option( 'woocommerce_currency', 'ILS' );
                update_option( 'woocommerce_weight_unit', 'kg' );
                update_option( 'woocommerce_dimension_unit', 'cm' );
            }
            $state['lang_done'] = true;
            $state['warnings']  = is_wp_error( $set ) ? [ $set->get_error_message() ] : [];
            update_option( self::$branding_option, $state, false );
        }

        // What the store sells (optional at signup): its tagline and the homepage's opening text.
        $description = mb_substr( trim( sanitize_textarea_field( (string) ( $input['description'] ?? '' ) ) ), 0, 300 );
        if ( $description !== '' ) {
            update_option( 'blogdescription', $description );
        }
        // Time zone (the owner's browser) and the business address (optional): before the legal pages, which use them.
        self::apply_setup_settings( (array) ( $input['setup'] ?? [] ), (string) ( $input['lang'] ?? '' ) );
        // How shoppers reach the store ("Start from a template" details, optional): the legal pages' email too.
        $contact = (array) ( $input['contact'] ?? [] );
        $contact_email = sanitize_email( (string) ( $contact['email'] ?? '' ) );
        $contact_phone = preg_replace( '/[^\d+]/', '', (string) ( $contact['phone'] ?? '' ) );
        if ( $contact_email !== '' || $contact_phone !== '' ) {
            update_option( 'qwoo_store_contact', [ 'email' => is_email( $contact_email ) ? $contact_email : '', 'phone' => (string) $contact_phone ], false );
        }
        // Home (from the template's homepage), privacy policy, terms, shipping & returns.
        self::ensure_store_pages( true, trim( (string) ( $input['name'] ?? '' ) ) );
        // Templates published before "Default" alignment existed say "left".
        self::upgrade_default_alignment( true );
        self::upgrade_margin_sides( true );
        self::upgrade_cart_title_h1( true );
        self::upgrade_announcement( true );
        // A template published before the shop pages were templates: its slots are placed.
        self::upgrade_shop_templates();

        $options  = (array) get_option( 'shop_builder_options', [] );
        $branding = (array) ( $options['branding'] ?? [] );
        $pwa      = (array) ( $options['pwa'] ?? [] );
        $warnings = [];

        // A Hebrew store's Text font has Hebrew letters (the default, Roboto, has none). Only when no font was chosen.
        if ( ( $input['lang'] ?? '' ) === 'he' && class_exists( 'Qwoo_Brand_Fonts' ) ) {
            $fonts = Qwoo_Brand_Fonts::sanitize( $branding['fonts'] ?? [] );
            if ( $fonts['text'] === '' && in_array( 'Heebo', Qwoo_Brand_Fonts::families(), true ) ) {
                $fonts['text']      = 'Heebo';
                $branding['fonts'] = $fonts;
            }
        }

        // 1. Files (kept in the state, so a retry doesn't upload them twice).
        foreach ( [ 'logo' => 'logo_id', 'icon' => 'app_icon_id' ] as $key => $field ) {
            if ( empty( $input[ $key ]['data'] ) ) continue;
            if ( empty( $state[ $field ] ) ) {
                $bytes = base64_decode( (string) $input[ $key ]['data'], true );
                $name  = sanitize_file_name( (string) ( $input[ $key ]['name'] ?? $key ) );
                $id    = $bytes ? self::template_import_media( $gh, [ 'bytes' => $bytes, 'name' => $name ] ) : 'empty file';
                if ( ! is_int( $id ) ) {
                    $warnings[] = "The {$key} could not be added: {$id}";
                    continue;
                }
                $state[ $field ] = $id;
                update_option( self::$branding_option, $state, false );
            }
            $branding[ $field ] = $state[ $field ];
        }

        // 2. Colors and the app's name.
        $colors = (array) ( $branding['global_colors'] ?? [] );
        foreach ( (array) ( $input['colors'] ?? [] ) as $key => $value ) {
            if ( isset( self::GLOBAL_COLOR_KEYS[ $key ] ) && sanitize_hex_color( $value ) ) {
                $colors[ $key ] = $value;
            }
        }
        $branding['global_colors'] = $colors;

        $name = trim( (string) ( $input['name'] ?? '' ) );
        if ( $name !== '' ) {
            $pwa['name']       = $name;
            $pwa['short_name'] = mb_substr( $name, 0, 12 );
        }
        // The app's bar takes the main color ("secondary": "primary" is the page background).
        if ( ! empty( $input['colors']['secondary'] ) && sanitize_hex_color( $input['colors']['secondary'] ) ) {
            $pwa['theme_color'] = $input['colors']['secondary'];
        }
        $pwa['background_color'] = ! empty( $input['colors']['primary'] ) && sanitize_hex_color( $input['colors']['primary'] )
            ? $input['colors']['primary']
            : ( $pwa['background_color'] ?? '#ffffff' );

        $clean = self::instance()->sanitize_options( [ 'branding' => $branding, 'pwa' => $pwa ] );
        $final = array_merge( $options, $clean );
        // A store copy template: its logo and shop name become the owner's (unless the owner kept them).
        $template = (array) ( $input['template'] ?? [] );
        if ( $template && empty( $template['keep'] ) && $name !== '' ) {
            self::template_brand_swap( $final, (array) ( $template['names'] ?? [] ), (int) ( $options['branding']['logo_id'] ?? 0 ), (int) ( $state['logo_id'] ?? 0 ), $name );
        }
        // A template's own logo and app icon are its name and look, never the new store's (2026-11-29: the install
        // prompt of a new store showed the houseplants template's icon). Without the owner's own, none: the store
        // makes its own (the AI design draws a logo and makes an icon) or the owner adds one.
        if ( $template && empty( $template['keep'] ) ) {
            foreach ( [ 'logo_id', 'app_icon_id' ] as $field ) {
                if ( empty( $state[ $field ] ) ) {
                    $final['branding'][ $field ] = 0;
                }
            }
        }
        // A new store's app icon, while it has no icon or logo of its own: the name's first letter on the main
        // colour (2026-11-29, platform_sync_icons). Made again when the name or the colour changes.
        $final['branding']['letter_icon'] = true;
        // The cookie banner is on in every store (Qwoo_Custom_Code, on unless turned off); a new store's
        // Home asks the owner to check its text and look once (2026-11-30). add_option: never again once seen.
        add_option( 'qwoo_cookie_review', 'waiting', '', false );
        // The legal pages and the accessibility statement in the footer menu; the blog too when the store has posts
        // or the platform's catalogue will add some (run 5, 2026-12-01: posts were made but nothing linked /blog).
        self::ensure_footer_links( $final, ! empty( $input['blog'] ) );
        // "My account" buttons that show an icon but never chose one took the default phone icon (2026-12-01).
        self::account_button_icons( $final );
        // The owner's contact details and social links replace the template's (only what the owner gave).
        if ( $contact ) {
            self::apply_contact_details( $final, $contact );
        }
        // Templates made before the header was built from blocks have none. Only the owner's
        // own logo goes in it (the template's logo isn't theirs); without one, the store's name.
        self::ensure_default_header( $final, (int) ( $state['logo_id'] ?? 0 ), $name );
        // A "Sign in" popup the header's Account widget opens (stores without popups).
        self::ensure_default_popups( $final );
        update_option( 'shop_builder_options', $final );
        self::record_revision( $final );

        // 3. Live: push every page, then the app icons.
        $push = self::instance()->push_all_pages();
        if ( isset( $push['error'] ) ) {
            return [ 'error' => $push['error'] ];
        }
        // The owner's icon (or logo); without either, the template's icons are removed.
        $icon_warning = self::platform_sync_icons( $final );
        if ( $icon_warning !== '' ) {
            $warnings[] = $icon_warning;
        }

        update_option( self::$branding_option, [ 'done' => true, 'warnings' => $warnings ], false );
        return [ 'done' => true, 'warnings' => $warnings ];
    }

    /**
     * "Apply the setup details again" (platform wp-admin, a store's page): stores made with platform
     * 0.199.0 to 0.228.x skipped apply_platform_branding (no content repo). Same input, but only what
     * is still missing or at WordPress' / WooCommerce's default is filled; nothing the owner set is
     * changed. Never hides the store (Coming soon) and never swaps a template's names.
     *
     * @return array [ 'filled' => [ what ], 'kept' => [ what was left as it is ], 'warnings' => [...] ] or [ 'error' => message ].
     */
    public static function repair_platform_branding( array $input ) {
        $filled   = [];
        $kept     = [];
        $warnings = [];
        $lang     = (string) ( $input['lang'] ?? '' );
        $lang     = class_exists( 'Qwoo_Store_Language' ) && isset( Qwoo_Store_Language::LANGS[ $lang ] ) ? $lang : '';
        $setup    = (array) ( $input['setup'] ?? [] );
        $name     = trim( (string) ( $input['name'] ?? '' ) );
        $lang_set = false;

        // 1. Language: only when nobody ever chose one (the option is missing until set).
        if ( $lang !== '' ) {
            if ( get_option( Qwoo_Store_Language::OPTION, null ) === null && $lang !== Qwoo_Store_Language::get() ) {
                $set = Qwoo_Store_Language::set( $lang, false );
                if ( is_wp_error( $set ) && $set->get_error_code() !== 'qwoo_lang_partial' ) {
                    return [ 'error' => $set->get_error_message() ];
                }
                if ( is_wp_error( $set ) ) $warnings[] = $set->get_error_message();
                $lang_set = true;
                $filled[] = 'language (' . $lang . ')';
            } elseif ( Qwoo_Store_Language::get() !== $lang ) {
                $kept[] = 'language (the owner chose ' . Qwoo_Store_Language::get() . ')';
            }
        }

        // 2. Country, currency, units, time zone, week, time and date formats, address: only WordPress' and WooCommerce's defaults change.
        $country = strtoupper( (string) ( $setup['country'] ?? '' ) );
        if ( $country === '' && $lang === 'he' ) $country = 'IL';
        $default_country = in_array( (string) get_option( 'woocommerce_default_country', '' ), [ '', 'US', 'US:CA' ], true );
        if ( preg_match( '/^[A-Z]{2}$/', $country ) && ( ! QWOO_HAS_SHOP || function_exists( 'WC' ) ) && isset( qwoo_countries()[ $country ] ) ) {
            if ( $default_country ) {
                update_option( 'woocommerce_default_country', $country );
                $filled[] = 'country';
            } elseif ( strtok( (string) get_option( 'woocommerce_default_country' ), ':' ) !== $country ) {
                $kept[] = 'country';
            }
        }
        $currency = strtoupper( (string) ( $setup['currency'] ?? '' ) );
        if ( $currency === '' && $country === 'IL' ) $currency = 'ILS';
        if ( preg_match( '/^[A-Z]{3}$/', $currency ) && ( ! QWOO_HAS_SHOP || function_exists( 'get_woocommerce_currencies' ) ) && isset( qwoo_currencies()[ $currency ] ) ) {
            $now = (string) get_option( 'woocommerce_currency', 'USD' );
            if ( $now === 'USD' && $currency !== 'USD' ) {
                update_option( 'woocommerce_currency', $currency );
                $filled[] = 'currency';
            } elseif ( $now !== $currency ) {
                $kept[] = 'currency';
            }
        }
        if ( $country === 'IL' ) {
            if ( get_option( 'woocommerce_weight_unit', 'lbs' ) === 'lbs' ) update_option( 'woocommerce_weight_unit', 'kg' );
            if ( get_option( 'woocommerce_dimension_unit', 'in' ) === 'in' ) update_option( 'woocommerce_dimension_unit', 'cm' );
        }
        foreach ( [ 'address1' => 'woocommerce_store_address', 'city' => 'woocommerce_store_city', 'postcode' => 'woocommerce_store_postcode' ] as $key => $option ) {
            $value = mb_substr( trim( sanitize_text_field( (string) ( $setup[ $key ] ?? '' ) ) ), 0, 120 );
            if ( $value !== '' && (string) get_option( $option, '' ) === '' ) {
                update_option( $option, $value );
                $filled[] = 'business address';
            }
        }
        $zone_now = (string) get_option( 'timezone_string', '' );
        if ( $zone_now === '' || $zone_now === 'UTC' ) {
            $before = $zone_now;
            // The same choice as at setup (browser zone, else the country's only one, else Israel for Hebrew).
            $zone = (string) ( $setup['timezone'] ?? '' );
            if ( $zone === '' || $zone === 'UTC' || strpos( $zone, 'Etc/' ) === 0 || ! in_array( $zone, timezone_identifiers_list(), true ) ) {
                $zone  = '';
                $store_country = strtok( (string) get_option( 'woocommerce_default_country' ), ':' );
                if ( is_string( $store_country ) && preg_match( '/^[A-Z]{2}$/', $store_country ) ) {
                    $zones = DateTimeZone::listIdentifiers( DateTimeZone::PER_COUNTRY, $store_country );
                    if ( is_array( $zones ) && count( $zones ) === 1 ) $zone = $zones[0];
                }
                if ( $zone === '' && $lang === 'he' ) $zone = 'Asia/Jerusalem';
            }
            if ( $zone !== '' && (float) get_option( 'gmt_offset', 0 ) == 0 && $zone !== $before ) {
                update_option( 'timezone_string', $zone );
                update_option( 'gmt_offset', '' );
                $filled[] = 'time zone';
            }
        }
        $store_country = strtok( (string) get_option( 'woocommerce_default_country' ), ':' );
        $israel        = $store_country === 'IL' || get_option( 'timezone_string' ) === 'Asia/Jerusalem' || $lang === 'he';
        if ( $israel && (int) get_option( 'start_of_week', 1 ) === 1 ) {
            update_option( 'start_of_week', 0 );
        }
        if ( ( $store_country === 'IL' || $lang === 'he' ) ) {
            if ( get_option( 'time_format' ) === 'g:i a' ) update_option( 'time_format', 'H:i' );
            if ( get_option( 'date_format' ) === 'F j, Y' ) update_option( 'date_format', 'd/m/Y' );
        }

        // 3. Tagline and how shoppers reach the store.
        $description = mb_substr( trim( sanitize_textarea_field( (string) ( $input['description'] ?? '' ) ) ), 0, 300 );
        $tagline     = trim( (string) get_option( 'blogdescription', '' ) );
        if ( $description !== '' && ( $tagline === '' || $tagline === 'Just another WordPress site' ) ) {
            update_option( 'blogdescription', $description );
            $filled[] = 'tagline';
        }
        $contact = (array) ( $input['contact'] ?? [] );
        $c_email = sanitize_email( (string) ( $contact['email'] ?? '' ) );
        $c_phone = preg_replace( '/[^\d+]/', '', (string) ( $contact['phone'] ?? '' ) );
        if ( ( $c_email !== '' || $c_phone !== '' ) && get_option( 'qwoo_store_contact', null ) === null ) {
            update_option( 'qwoo_store_contact', [ 'email' => is_email( $c_email ) ? $c_email : '', 'phone' => (string) $c_phone ], false );
            $filled[] = 'contact details';
        }

        // 4. Store builder: home and legal pages (only missing ones, and only when they were never made), logo, app icon, font, app name, header, Sign in popup.
        $before_opts = (array) get_option( 'shop_builder_options', [] );
        $roles_now   = array_filter( array_map( static fn( $p ) => (string) ( $p['role'] ?? '' ), self::custom_pages_of( $before_opts ) ) );
        // Made before (still to read, or any of them there): the owner may have removed one on purpose.
        $legal_made  = get_option( self::$legal_review_option, null ) !== null || array_intersect( [ 'privacy', 'terms', 'returns' ], $roles_now );
        if ( self::ensure_store_pages( ! $legal_made, $name ) ) {
            $roles_after = array_filter( array_map( static fn( $p ) => (string) ( $p['role'] ?? '' ), self::custom_pages_of( (array) get_option( 'shop_builder_options', [] ) ) ) );
            $added       = array_values( array_diff( $roles_after, $roles_now ) );
            if ( $added ) $filled[] = 'pages: ' . implode( ', ', $added );
        } elseif ( $legal_made ) {
            $kept[] = 'legal pages (made before; any the owner removed stay removed)';
        }

        $options  = (array) get_option( 'shop_builder_options', [] );
        $branding = (array) ( $options['branding'] ?? [] );
        $pwa      = (array) ( $options['pwa'] ?? [] );
        $icons    = false;
        foreach ( [ 'logo' => 'logo_id', 'icon' => 'app_icon_id' ] as $key => $field ) {
            if ( empty( $input[ $key ]['data'] ) ) continue;
            if ( (int) ( $branding[ $field ] ?? 0 ) > 0 ) {
                $kept[] = $key . ' (the store has one)';
                continue;
            }
            $bytes = base64_decode( (string) $input[ $key ]['data'], true );
            $file  = sanitize_file_name( (string) ( $input[ $key ]['name'] ?? $key ) );
            $id    = $bytes ? self::template_import_media( [], [ 'bytes' => $bytes, 'name' => $file ] ) : 'empty file';
            if ( ! is_int( $id ) ) {
                $warnings[] = "The {$key} could not be added: {$id}";
                continue;
            }
            $branding[ $field ] = $id;
            $filled[] = $key;
            $icons    = true;
        }
        if ( $lang === 'he' && class_exists( 'Qwoo_Brand_Fonts' ) ) {
            $fonts = Qwoo_Brand_Fonts::sanitize( $branding['fonts'] ?? [] );
            if ( $fonts['text'] === '' && in_array( 'Heebo', Qwoo_Brand_Fonts::families(), true ) ) {
                $fonts['text']     = 'Heebo';
                $branding['fonts'] = $fonts;
                $filled[] = 'Hebrew font';
            }
        }
        $colors = (array) ( $branding['global_colors'] ?? [] );
        foreach ( (array) ( $input['colors'] ?? [] ) as $key => $value ) {
            if ( ! isset( self::GLOBAL_COLOR_KEYS[ $key ] ) || ! sanitize_hex_color( $value ) ) continue;
            if ( empty( $colors[ $key ] ) ) {
                $colors[ $key ] = $value;
                $filled[] = 'colour ' . $key;
            } elseif ( strtolower( (string) $colors[ $key ] ) !== strtolower( (string) $value ) ) {
                $kept[] = 'colours (already set in the Store builder)';
            }
        }
        $branding['global_colors'] = $colors;
        if ( $name !== '' && trim( (string) ( $pwa['name'] ?? '' ) ) === '' ) {
            $pwa['name']       = $name;
            $pwa['short_name'] = mb_substr( $name, 0, 12 );
            $filled[] = 'app name';
        }
        $clean = self::instance()->sanitize_options( [ 'branding' => $branding, 'pwa' => $pwa ] );
        $final = array_merge( $options, $clean );
        $had_header = ! empty( $final['header']['sections'] );
        $had_popups = ! empty( $final['popups'] );
        self::ensure_default_header( $final, (int) ( $branding['logo_id'] ?? 0 ), $name );
        self::ensure_default_popups( $final );
        if ( ! $had_header && ! empty( $final['header']['sections'] ) ) $filled[] = 'header';
        if ( ! $had_popups && ! empty( $final['popups'] ) ) $filled[] = 'Sign in popup';

        $builder = wp_json_encode( $final ) !== wp_json_encode( $before_opts );
        if ( $builder ) {
            update_option( 'shop_builder_options', $final );
            self::record_revision( $final );
        }

        // 5. Live: the whole Store builder when it changed (it carries languages.json), else only the language file.
        if ( $builder ) {
            $push = self::instance()->push_all_pages();
            if ( isset( $push['error'] ) ) {
                return [ 'error' => 'Saved, but publishing failed: ' . wp_strip_all_tags( (string) $push['error'] ) ];
            }
            if ( $icons ) {
                $icon_warning = self::platform_sync_icons( $final );
                if ( $icon_warning !== '' ) $warnings[] = $icon_warning;
            }
        } elseif ( $lang_set && function_exists( 'aps_commit_to_github' ) ) {
            if ( aps_commit_to_github( Qwoo_Store_Language::config_json(), 'public/config/languages.json', 'Store language: ' . $lang ) === false ) {
                $warnings[] = 'The storefront couldn\'t be updated. Publish from the Store builder to try again.';
            }
        }

        // The first setup counts as done now: a late "Apply branding" call won't run over the owner's store.
        $state = get_option( self::$branding_option, [] );
        if ( ! is_array( $state ) || empty( $state['done'] ) ) {
            update_option( self::$branding_option, [ 'done' => true, 'warnings' => $warnings, 'repaired' => time() ], false );
        }
        return [ 'filled' => array_values( array_unique( $filled ) ), 'kept' => array_values( array_unique( $kept ) ), 'warnings' => $warnings, 'published' => $builder || $lang_set ];
    }

    /**
     * "Start from a template" (platform 0.197.0): the owner's social links go into every Social Links block
     * (header, footer, pages, popups, drawers), and their phone / email into the contact button's WhatsApp,
     * phone and email methods. Nothing changes where the owner gave nothing.
     */
    private static function apply_contact_details( array &$options, array $contact ) {
        $items = [];
        foreach ( (array) ( $contact['social'] ?? [] ) as $s ) {
            $url = esc_url_raw( (string) ( $s['url'] ?? '' ), [ 'https', 'http' ] );
            $net = (string) ( $s['network'] ?? '' );
            if ( $url !== '' && in_array( $net, [ 'instagram', 'facebook', 'tiktok' ], true ) ) {
                $items[] = [ 'network' => $net, 'url' => $url, 'label' => '' ];
            }
        }
        if ( $items ) {
            $walk = static function ( &$node ) use ( &$walk, $items ) {
                if ( ! is_array( $node ) ) return;
                if ( ( $node['type'] ?? '' ) === 'social_links' && isset( $node['data'] ) && is_array( $node['data'] ) ) {
                    $node['data']['items'] = $items;
                }
                foreach ( $node as &$child ) {
                    if ( is_array( $child ) ) $walk( $child );
                }
            };
            $walk( $options );
        }

        $email = sanitize_email( (string) ( $contact['email'] ?? '' ) );
        $phone = preg_replace( '/[^\d+]/', '', (string) ( $contact['phone'] ?? '' ) );
        if ( ( $email === '' && $phone === '' ) || empty( $options['contact']['methods'] ) || ! is_array( $options['contact']['methods'] ) ) {
            return;
        }
        // WhatsApp wants the number with its country code and no "+": a local Israeli 05… becomes 9725….
        $country = strtok( (string) get_option( 'woocommerce_default_country' ), ':' );
        $wa      = ltrim( (string) $phone, '+' );
        if ( strpos( (string) $phone, '+' ) !== 0 && strpos( $wa, '0' ) === 0 && $country === 'IL' ) {
            $wa = '972' . substr( $wa, 1 );
        }
        foreach ( $options['contact']['methods'] as &$m ) {
            if ( ! is_array( $m ) ) continue;
            $type = (string) ( $m['type'] ?? '' );
            if ( $type === 'whatsapp' && $wa !== '' ) $m['value'] = $wa;
            elseif ( $type === 'phone' && $phone !== '' ) $m['value'] = (string) $phone;
            elseif ( $type === 'email' && $email !== '' ) $m['value'] = $email;
        }
        unset( $m );
    }

    /* ---------------- a store copy template's brand ---------------- */

    /**
     * Swaps a store copy template's logo and shop name for the owner's.
     *  - Header and footer (and their templates): a block showing the template's
     *    logo shows the owner's logo instead. Without one, it goes when a text
     *    beside it already names the shop, else it becomes the store's name as a
     *    linked text. With the owner's logo, a text beside it that only names
     *    the shop goes (the logo says it).
     *  - Every Store builder text naming the template's shop names the store.
     */
    private static function template_brand_swap( array &$options, array $names, $old_logo, $new_logo, $name ) {
        $names = array_values( array_unique( array_filter( array_map( static fn( $n ) => trim( (string) $n ), $names ), static fn( $n ) => $n !== '' && mb_strlen( $n ) <= 60 ) ) );
        // Longest first: "Lumi Jewelry" before "Lumi".
        usort( $names, static fn( $a, $b ) => mb_strlen( $b ) - mb_strlen( $a ) );

        // The template's logo picture and its name written out (header and footer) become one Logo block
        // (2026-11-29): it shows the store's own logo once there is one, and the store name until then.
        if ( $old_logo > 0 || $names ) {
            foreach ( [ 'header', 'footer' ] as $area ) {
                if ( ! empty( $options[ $area ]['sections'] ) ) {
                    $options[ $area ]['sections'] = self::brand_swap_blocks( (array) $options[ $area ]['sections'], $names, $old_logo );
                }
                foreach ( (array) ( $options[ $area ]['layouts'] ?? [] ) as $i => $layout ) {
                    if ( ! empty( $layout['sections'] ) ) {
                        $options[ $area ]['layouts'][ $i ]['sections'] = self::brand_swap_blocks( (array) $layout['sections'], $names, $old_logo );
                    }
                }
            }
        }
        if ( $old_logo > 0 && (int) ( $options['branding']['logo_id'] ?? 0 ) === $old_logo ) {
            $options['branding']['logo_id'] = $new_logo;
        }

        if ( $names ) {
            $options = self::brand_swap_texts( $options, $names, $name );
            $seo     = get_option( Qwoo_Seo::OPTION, [] );
            if ( is_array( $seo ) && $seo ) {
                update_option( Qwoo_Seo::OPTION, self::brand_swap_texts( $seo, $names, $name ) );
            }
        }
    }

    /**
     * A list of blocks (or sections), at any depth, where the template's logo picture and its name written
     * as a text or heading become one Logo block (in the first one's place; the others in that list go).
     */
    private static function brand_swap_blocks( array $blocks, array $names, $old_logo ) {
        $is_logo = static function ( $b ) use ( $old_logo ) {
            if ( $old_logo <= 0 ) return false;
            $type = (string) ( $b['type'] ?? '' );
            $data = (array) ( $b['data'] ?? [] );
            if ( $type === 'icon' ) return ( $data['icon'] ?? '' ) === 'custom' && (int) ( $data['custom_icon'] ?? 0 ) === $old_logo;
            if ( $type === 'image_block' ) {
                foreach ( (array) ( $data['images'] ?? [] ) as $img ) {
                    if ( (int) ( $img['image'] ?? 0 ) === $old_logo ) return true;
                }
            }
            return false;
        };
        $is_name = static function ( $b ) use ( $names ) {
            $type = (string) ( $b['type'] ?? '' );
            if ( ! in_array( $type, [ 'text_block', 'heading' ], true ) ) return false;
            $raw  = $type === 'heading' ? (string) ( $b['data']['title'] ?? '' ) : (string) ( $b['data']['text'] ?? '' );
            $text = trim( html_entity_decode( wp_strip_all_tags( $raw ), ENT_QUOTES ) );
            foreach ( $names as $n ) {
                if ( mb_strtolower( $text ) === mb_strtolower( $n ) ) return true;
            }
            return false;
        };

        $logo_at = null;
        $name_at = null;
        foreach ( $blocks as $i => $b ) {
            if ( ! is_array( $b ) ) continue;
            if ( $logo_at === null && $is_logo( $b ) ) $logo_at = $i;
            if ( $name_at === null && $is_name( $b ) ) $name_at = $i;
        }
        $first = $logo_at === null ? $name_at : ( $name_at === null ? $logo_at : min( $logo_at, $name_at ) );

        $out = [];
        foreach ( $blocks as $i => $b ) {
            if ( ! is_array( $b ) ) continue;
            if ( $first !== null && ( $is_logo( $b ) || $is_name( $b ) ) ) {
                if ( $i === $first ) {
                    $out[] = self::brand_logo_block( $b, $logo_at !== null ? $blocks[ $logo_at ] : null, $name_at !== null ? $blocks[ $name_at ] : null );
                }
                continue;
            }
            if ( isset( $b['blocks'] ) && is_array( $b['blocks'] ) ) {
                $b['blocks'] = self::brand_swap_blocks( $b['blocks'], $names, $old_logo );
            }
            $out[] = $b;
        }
        return $out;
    }

    /**
     * The Logo block in place of the template's logo and / or name: the picture's height and alignment, the
     * name's size, weight and colour, in the bold look and the heading font (as the templates start).
     */
    private static function brand_logo_block( array $first, $logo = null, $name_block = null ) {
        $extra = [];
        $src   = (array) ( ( $logo ?: $name_block ?: $first )['data'] ?? [] );
        if ( isset( $src['alignment'] ) ) $extra['alignment'] = $src['alignment'];
        if ( is_array( $logo ) ) {
            $extra['image_height'] = self::brand_logo_height( (array) ( $logo['data'] ?? [] ) );
        }
        if ( is_array( $name_block ) ) {
            $d       = (array) ( $name_block['data'] ?? [] );
            $heading = ( $name_block['type'] ?? '' ) === 'heading';
            $keys    = $heading
                ? [ 'size' => 'font_size', 'weight' => 'font_weight', 'color' => 'title_color', 'spacing' => 'title_spacing', 'case' => 'title_case' ]
                : [ 'size' => 'font_size', 'weight' => 'font_weight', 'color' => 'text_color', 'spacing' => 'text_spacing', 'case' => 'text_case' ];
            foreach ( $keys as $part => $key ) {
                $v   = $d[ $key ] ?? null;
                $set = is_array( $v ) ? (bool) array_filter( $v, static fn( $x ) => $x !== '' && $x !== null ) : ( $v !== '' && $v !== null );
                if ( $set ) $extra[ 'name_' . $part ] = $v;
            }
        }
        $new          = self::logo_block_start( $extra );
        $new['style'] = (array) ( $first['style'] ?? [] );
        $clean        = self::instance()->sanitize_blocks( [ $new ] );
        return $clean ? $clean[0] : $first;
    }

    /** The height the template's logo had, per screen size (40px when it can't tell). */
    private static function brand_logo_height( array $data ) {
        $out = [ 'desktop' => '40px', 'tablet' => '', 'mobile' => '' ];
        foreach ( [ 'icon_height', 'size', 'image_height' ] as $key ) {
            $v = $data[ $key ] ?? null;
            if ( is_array( $v ) && ! empty( $v['desktop'] ) ) {
                return array_merge( $out, array_intersect_key( $v, $out ) );
            }
        }
        return $out;
    }

    /**
     * Every text in $value with the template's shop names replaced by the
     * store's name. Addresses, ids, colours and code are left alone. A Hebrew
     * name keeps its one-letter prefixes (במרווה → ב + the store's name).
     */
    private static function brand_swap_texts( $value, array $names, $name, $key = '' ) {
        if ( is_array( $value ) ) {
            foreach ( $value as $k => $v ) {
                $value[ $k ] = self::brand_swap_texts( $v, $names, $name, is_string( $k ) ? $k : $key );
            }
            return $value;
        }
        if ( ! is_string( $value ) || $value === '' ) return $value;
        if ( preg_match( '/(^|_)(id|ids|url|link|href|slug|path|svg|code|icon|color|bg|font|class|type|key|src)$/', (string) $key ) ) return $value;
        if ( preg_match( '#^(https?:|/|global:|\#|pg_|sec_|blk_|lay_|lt_|pp_|menu_|mi_)#i', $value ) ) return $value;

        $html = strpos( $value, '<' ) !== false || strpos( $value, '&' ) !== false;
        foreach ( $names as $n ) {
            $pattern = '/(?<![\p{L}\p{N}])(' . ( preg_match( '/\p{Hebrew}/u', $n ) ? '[בהוכלמש]?' : '' ) . ')' . preg_quote( $n, '/' ) . '(?![\p{L}\p{N}])/u';
            $to      = $html ? esc_html( $name ) : $name;
            $swapped = preg_replace_callback( $pattern, static fn( $m ) => $m[1] . $to, $value );
            if ( is_string( $swapped ) ) $value = $swapped;
        }
        return $value;
    }

    /* ---------------- images in the template ---------------- */

    /**
     * Every file the template's pages use: [ key => source ]. A source is
     * [ 'repo' => 'public/...', 'name' => file ] or [ 'url' => https URL, 'name' => file ].
     * Keyed by the repo path / URL, so a file used twice is imported once.
     */
    private static function template_images( array $pages ) {
        $images = [];
        $add    = static function ( $source ) use ( &$images ) {
            if ( $source ) $images[ $source['repo'] ?? $source['url'] ] = $source;
        };

        $add( self::image_source( $pages['home']['hero_image'] ?? '', 'public/homepage-hero/' ) );
        $add( self::image_source( $pages['branding']['logo'] ?? '', 'public/branding/' ) );
        $add( self::image_source( $pages['branding']['app_icon'] ?? '', 'public/branding/' ) );

        // Section/block payloads: { url, width, height }.
        $walk = static function ( $value ) use ( &$walk, $add ) {
            if ( ! is_array( $value ) ) return;
            if ( self::is_media_payload( $value ) ) {
                $add( self::image_source( $value['url'], '' ) );
                // A per-screen image also carries its tablet and mobile images.
                $walk( $value['tablet'] ?? null );
                $walk( $value['mobile'] ?? null );
                return;
            }
            foreach ( $value as $child ) $walk( $child );
        };
        foreach ( $pages as $page ) {
            $walk( $page['sections'] ?? [] );
        }

        return $images;
    }

    private static function is_media_payload( $value ) {
        return is_array( $value ) && isset( $value['url'] ) && is_string( $value['url'] )
            && array_key_exists( 'width', $value ) && array_key_exists( 'height', $value );
    }

    /**
     * Where a published URL's file is.
     *  - "/sections/12-a.png"            -> repo public/sections/12-a.png
     *  - absolute URL with $folder given -> repo $folder + file name (hero, branding:
     *                                       the push stores those files there)
     *  - other https URL                 -> downloaded from that URL (e.g. videos)
     */
    private static function image_source( $url, $folder ) {
        if ( ! is_string( $url ) || $url === '' ) return null;

        $path = (string) wp_parse_url( $url, PHP_URL_PATH );
        $file = sanitize_file_name( wp_basename( $path ) );
        if ( $file === '' ) return null;

        if ( $folder !== '' ) {
            return [ 'repo' => $folder . $file, 'name' => $file ];
        }
        if ( $url[0] === '/' && strpos( $url, '//' ) !== 0 ) {
            $repo = 'public' . $path;
            if ( strpos( $repo, '..' ) !== false ) return null;
            // Section images are stored as "{attachment id}-{file name}".
            return [ 'repo' => $repo, 'name' => preg_replace( '/^\d+-/', '', $file ) ];
        }
        if ( stripos( $url, 'https://' ) === 0 ) {
            return [ 'url' => $url, 'name' => $file ];
        }
        return null;
    }

    private static function mapped_id( $url, $folder, array $map ) {
        $source = self::image_source( $url, $folder );
        return $source ? (int) ( $map[ $source['repo'] ?? $source['url'] ] ?? 0 ) : 0;
    }

    /**
     * Adds one file to the Media Library. $source is a repo file, a URL, or
     * [ 'bytes' => file contents, 'name' => file name ].
     *
     * @return int|string Attachment id, or a reason it failed.
     */
    private static function template_import_media( array $gh, array $source ) {
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';

        $name = $source['name'];
        if ( isset( $source['bytes'] ) ) {
            $tmp = wp_tempnam( $name );
            file_put_contents( $tmp, $source['bytes'] );
        } elseif ( isset( $source['repo'] ) ) {
            $bytes = self::template_repo_file( $gh, $source['repo'] );
            if ( ! is_string( $bytes ) || $bytes === '' ) {
                return "{$source['repo']}: not found in the content repository";
            }
            $tmp = wp_tempnam( $name );
            file_put_contents( $tmp, $bytes );
        } else {
            $tmp = download_url( $source['url'], 120 );
            if ( is_wp_error( $tmp ) ) {
                return "{$source['url']}: " . $tmp->get_error_message();
            }
        }

        $is_svg = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) ) === 'svg';
        if ( $is_svg ) {
            // Rebuilt from a whitelist: only the safe parts of the file are kept.
            $clean = Qwoo_Svg_Sanitizer::sanitize( (string) file_get_contents( $tmp ) );
            if ( $clean === null ) {
                @unlink( $tmp );
                return "{$name}: not a usable SVG file";
            }
            file_put_contents( $tmp, $clean );
        }

        // WordPress blocks SVG uploads by default; allow them for this file only.
        $mimes = static function ( $m ) { return $m + [ 'svg' => 'image/svg+xml' ]; };
        $check = static function ( $data, $file, $filename ) use ( $is_svg ) {
            return $is_svg ? [ 'ext' => 'svg', 'type' => 'image/svg+xml', 'proper_filename' => false ] : $data;
        };
        if ( $is_svg ) {
            add_filter( 'upload_mimes', $mimes );
            add_filter( 'wp_check_filetype_and_ext', $check, 10, 3 );
        }

        $id = media_handle_sideload( [ 'name' => $name, 'tmp_name' => $tmp ], 0 );

        if ( $is_svg ) {
            remove_filter( 'upload_mimes', $mimes );
            remove_filter( 'wp_check_filetype_and_ext', $check, 10 );
        }
        if ( is_wp_error( $id ) ) {
            @unlink( $tmp );
            return "{$name}: " . $id->get_error_message();
        }
        return (int) $id;
    }

    /**
     * A file from the content repo: its contents, null when it doesn't exist,
     * or false when GitHub couldn't be reached.
     */
    private static function template_repo_file( array $gh, $path ) {
        $url = 'https://api.github.com/repos/' . rawurlencode( $gh['owner'] ) . '/' . rawurlencode( $gh['repo'] )
            . '/contents/' . implode( '/', array_map( 'rawurlencode', explode( '/', $path ) ) )
            . '?ref=' . rawurlencode( $gh['branch'] );

        $response = wp_remote_get( $url, [
            'timeout' => 60,
            'headers' => [
                'Authorization' => 'token ' . $gh['token'],
                'Accept'        => 'application/vnd.github.raw',
                'User-Agent'    => 'qwoo-core',
            ],
        ] );
        if ( is_wp_error( $response ) ) {
            error_log( "Qwoo template import: {$path}: " . $response->get_error_message() );
            return false;
        }
        $code = (int) wp_remote_retrieve_response_code( $response );
        if ( $code === 404 ) return null;
        if ( $code !== 200 ) {
            error_log( "Qwoo template import: {$path} returned {$code}." );
            return false;
        }
        return (string) wp_remote_retrieve_body( $response );
    }

    /* ---------------- published shape -> stored shape ---------------- */

    private static function reverse_sections( array $sections, array $map ) {
        $out = [];
        foreach ( $sections as $section ) {
            if ( ! is_array( $section ) || empty( $section['id'] ) ) continue;
            $row = [
                'id'      => $section['id'],
                'enabled' => true,
                'style'   => self::reverse_fields( self::SECTION_STYLE_FIELDS, $section['style'] ?? [], $map ),
                'blocks'  => self::reverse_blocks( $section['blocks'] ?? [], $map ),
            ];
            if ( isset( $section['location'] ) ) $row['location'] = $section['location'];
            $out[] = $row;
        }
        return $out;
    }

    private static function reverse_blocks( $blocks, array $map ) {
        $out = [];
        foreach ( is_array( $blocks ) ? $blocks : [] as $block ) {
            if ( ! is_array( $block ) || empty( $block['id'] ) ) continue;
            $type = $block['type'] ?? '';
            if ( $type === 'section' ) {
                $row = [
                    'id'      => $block['id'],
                    'type'    => 'section',
                    'enabled' => true,
                    'style'   => self::reverse_fields( self::SECTION_STYLE_FIELDS, $block['style'] ?? [], $map ),
                    'blocks'  => self::reverse_blocks( $block['blocks'] ?? [], $map ),
                ];
                // A Tabs block's tab: its name is the tab's title.
                if ( isset( $block['label'] ) && is_string( $block['label'] ) ) $row['label'] = $block['label'];
                $out[] = $row;
                continue;
            }
            $schema = self::get_type_schema( $type );
            if ( ! $schema ) continue;
            $row = [
                'id'      => $block['id'],
                'type'    => $type,
                'enabled' => true,
                'style'   => self::reverse_fields( self::BLOCK_COMMON_FIELDS, $block['style'] ?? [], $map ),
                'data'    => self::reverse_fields( $schema['fields'], $block['data'] ?? [], $map ),
            ];
            // Tabs with blocks, a drawer built from blocks.
            if ( self::holds_blocks( $type ) && is_array( $block['blocks'] ?? null ) ) {
                $row['blocks'] = self::reverse_blocks( $block['blocks'], $map );
            }
            $out[] = $row;
        }
        return $out;
    }

    private static function reverse_fields( array $specs, $data, array $map ) {
        $out = [];
        $data = self::fold_old_margins( $specs, is_array( $data ) ? $data : [] );
        // Looks per screen size come back as { desktop, tablet, mobile } ('' = same as the bigger screen).
        $screens = is_array( $data['_screens'] ?? null ) ? $data['_screens'] : [];
        unset( $data['_screens'] );
        foreach ( $screens as $key => $v ) {
            if ( empty( $specs[ $key ]['screens'] ) || ! is_array( $v ) || ! array_key_exists( $key, $data ) ) continue;
            $d = $data[ $key ];
            $t = $v['tablet'] ?? $d;
            $m = $v['mobile'] ?? $t;
            $data[ $key ] = [ 'desktop' => $d, 'tablet' => $t === $d ? '' : $t, 'mobile' => $m === $t ? '' : $m ];
        }
        foreach ( $data as $key => $value ) {
            $spec = $specs[ $key ] ?? null;
            $type = $spec['type'] ?? '';

            if ( $type === 'repeater' ) {
                $items = [];
                foreach ( is_array( $value ) ? $value : [] as $item ) {
                    $items[] = self::reverse_fields( $spec['fields'] ?? [], $item, $map );
                }
                $out[ $key ] = $items;
            } elseif ( ( $type === 'image' || $type === 'video' ) && is_array( $value ) && ( array_key_exists( 'tablet', $value ) || array_key_exists( 'mobile', $value ) ) && array_key_exists( 'url', $value ) ) {
                // One image per screen size: { url, width, height (desktop), tablet, mobile }.
                $desktop     = self::payload_to_id( $value, $map );
                $tablet      = self::payload_to_id( $value['tablet'] ?? null, $map );
                $mobile      = self::payload_to_id( $value['mobile'] ?? null, $map );
                $out[ $key ] = [ 'desktop' => $desktop, 'tablet' => $tablet === $desktop ? '' : $tablet, 'mobile' => $mobile === ( $tablet ?: $desktop ) ? '' : $mobile ];
            } elseif ( $type === 'image' || $type === 'video' || $type === 'model' ) {
                $out[ $key ] = self::is_device_map( $value ) && ! self::is_media_payload( $value )
                    ? array_map( static function ( $v ) use ( $map ) { return self::payload_to_id( $v, $map ); }, $value )
                    : self::payload_to_id( $value, $map );
            } elseif ( $type === 'datetime' ) {
                $out[ $key ] = self::iso_to_local( $value );
            } else {
                $out[ $key ] = $value;
            }
        }
        return $out;
    }

    private static function payload_to_id( $value, array $map ) {
        if ( ! self::is_media_payload( $value ) ) return 0;
        $source = self::image_source( $value['url'], '' );
        return $source ? (int) ( $map[ $source['repo'] ?? $source['url'] ] ?? 0 ) : 0;
    }

    /** "2026-12-31T23:59:00+02:00" -> "2026-12-31T23:59" in the store's timezone. */
    private static function iso_to_local( $value ) {
        if ( ! is_string( $value ) || $value === '' ) return '';
        try {
            return ( new DateTimeImmutable( $value ) )->setTimezone( wp_timezone() )->format( 'Y-m-d\TH:i' );
        } catch ( Exception $e ) {
            return '';
        }
    }

    /**
     * A button that links to My account, has "Show an icon" on and no icon of its own (the starter's menu drawer
     * button, 2026-12-01) showed the field's default, a phone. It gets the person icon. Runs at setup only; any
     * icon the template or the owner chose stays.
     */
    public static function account_button_icons( array &$node ) {
        foreach ( $node as $key => &$value ) {
            if ( ! is_array( $value ) ) {
                continue;
            }
            if ( ( $value['type'] ?? '' ) === 'button' && is_array( $value['data'] ?? null ) ) {
                $d    = $value['data'];
                $url  = strtolower( (string) ( $d['url'] ?? '' ) );
                $text = mb_strtolower( wp_strip_all_tags( (string) ( $d['text'] ?? '' ) ) );
                $acct = strpos( $url, 'account' ) !== false || preg_match( '/my account|sign in|log in|החשבון|התחבר|כניסה/u', $text );
                // The starter template saved the field's default with the button ("icon": "phone", run 5), so a
                // phone counts as "never chosen" too: a phone never means My account.
                if ( ! empty( $d['show_icon'] ) && ( empty( $d['icon'] ) || $d['icon'] === 'phone' ) && $acct ) {
                    $value['data']['icon'] = 'person';
                }
            }
            self::account_button_icons( $value );
        }
        unset( $value );
    }
}
