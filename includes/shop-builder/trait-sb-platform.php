<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * The Shop Builder for the platform's owner dashboard (the Design section
 * of /app/ on the platform). Qwoo_Platform_Dashboard calls these after it
 * has checked the platform's signed token; they reuse the builder's own
 * schema, sanitizing, versions, templates and publishing, so the dashboard
 * and wp-admin always store and publish exactly the same thing.
 */
trait SB_Platform {

    /** Options other than page sections that the dashboard edits. */
    private static $platform_option_groups = [ 'header', 'footer', 'home', 'checkout', 'account', 'branding', 'pwa', 'contact', 'floating' ];

    /**
     * Everything the Design screen needs: data, schema, display data and
     * preview URLs. $lang: an extra language's copy of the content (SB_Languages).
     */
    public static function platform_design_data( $lang = '' ) {
        $lang = class_exists( 'Qwoo_Store_Language' ) && in_array( $lang, Qwoo_Store_Language::extra(), true ) ? $lang : '';
        // An extra language's copy: built-in texts (block defaults, menu labels) in it.
        if ( $lang !== '' && class_exists( 'Qwoo_I18n' ) ) {
            return Qwoo_I18n::in_language( $lang, static fn() => self::design_data_in( $lang ) );
        }
        return self::design_data_in( '' );
    }

    private static function design_data_in( $lang ) {
        $all     = get_option( 'shop_builder_options', [] );
        $all     = is_array( $all ) ? $all : [];
        $options = self::options_for_language( $all, $lang );
        $refs    = [ 'media' => [], 'products' => [], 'categories' => [], 'tags' => [] ];

        $pages = [];
        foreach ( self::sectionable_pages() as $page_slug ) {
            $pages[ $page_slug ] = self::editor_sections( $options, $page_slug );
            self::collect_sections_refs( $pages[ $page_slug ], $refs );
        }
        $layouts = self::platform_layouts_data( $options, $pages, $refs );
        $loops   = self::platform_loops_data( $all, $pages, $refs );
        // Popups: shared by every language, edited in the main one.
        $popups  = self::platform_popups_data( $all, $pages, $refs );
        $custom_pages = self::platform_pages_data( $options, $refs );
        foreach ( [ $options['home']['hero_image_id'] ?? 0, $options['branding']['logo_id'] ?? 0, $options['branding']['app_icon_id'] ?? 0 ] as $id ) {
            if ( (int) $id ) $refs['media'][ (int) $id ] = true;
        }

        $tech     = get_option( 'qwoo_technical_settings', [] );
        $frontend = ! empty( $tech['frontend_domain'] ) ? untrailingslashit( $tech['frontend_domain'] ) : '';
        $origin   = '';
        if ( $frontend ) {
            $parts  = wp_parse_url( $frontend );
            $origin = isset( $parts['scheme'], $parts['host'] ) ? $parts['scheme'] . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) : '';
        }

        return [
            'options'       => self::platform_options( $options ),
            'pages'         => (object) $pages,
            'custom_pages'  => $custom_pages,
            'menus'         => self::platform_menus_data( $options ),
            'layouts'       => $layouts,
            'layout_pages'  => self::LAYOUT_PAGES,
            // Card designs: shared by every language, edited in the main one.
            'loops'         => $loops,
            'loops_default' => (object) ( $all['loops_default'] ?? [] ),
            'popups'        => $popups,
            'template_pages' => self::TEMPLATE_PAGES,
            // The author pages' templates show while author profiles are on (Blog → Authors).
            'author_pages'  => class_exists( 'Qwoo_Blog_Authors' ) && Qwoo_Blog_Authors::is_public(),
            // The booking page's template shows while Appointments is on (BOOKING_TEMPLATE_PAGES).
            'booking_page'  => class_exists( 'Qwoo_Appointments' ) && Qwoo_Appointments::active(),
            'blog_categories' => self::blog_category_labels(),
            'schema'        => [
                // New blocks start with texts ("View all"…) in the store's language.
                'blocks'           => self::localized_block_schema(),
                'section_style'    => self::SECTION_STYLE_FIELDS,
                'block_common'     => self::BLOCK_COMMON_FIELDS,
                'global_colors'    => self::GLOBAL_COLOR_KEYS,
                // Brand fonts: the built-in ones and the font names this store can publish.
                'fonts'            => [
                    'builtin'    => Qwoo_Brand_Fonts::BUILTIN,
                    'families'   => Qwoo_Brand_Fonts::families(),
                    'any'        => true, // any other Google font by name too (found by search)
                    'max_custom' => Qwoo_Brand_Fonts::MAX_CUSTOM,
                ],
                'icon_sets'        => self::ICON_SETS,
                // No slots any more: the shop pages are templates (an older dashboard reads this).
                'page_locations'   => (object) [],
                // Header sections can sit "Above header" (location 'above').
                'above_header'     => true,
                'loop_types'       => self::LOOP_TYPES,
                'max_loops'        => self::MAX_LOOPS,
                'popup_settings'   => self::popup_settings_schema(),
                // Marketing → Audiences: pickers for "Show To" (sections, blocks, popups) and the Coupon block's codes.
                'audiences'        => class_exists( 'Qwoo_Personalization' ) ? array_map( static fn( $a ) => [ 'id' => $a['id'], 'name' => $a['name'] ], Qwoo_Personalization::audiences() ) : [],
                'audiences_state'  => class_exists( 'Qwoo_Personalization' ) ? [ 'enabled' => Qwoo_Personalization::enabled(), 'allowed' => Qwoo_Personalization::plan_allows() ] : [ 'enabled' => false, 'allowed' => false ],
                'coupons'          => self::coupon_choices(),
                // Appointments → Services: the Booking block's picker.
                // The booking page's preview and its Services layouts use the rest (message, length, team).
                'services'         => class_exists( 'Qwoo_Appointments' ) ? array_map( static fn( $s ) => [ 'id' => (int) $s['id'], 'name' => $s['name'], 'status' => $s['status'],
                        'page_message' => (string) ( $s['page_message'] ?? '' ), 'duration' => (int) $s['duration'], 'price' => (float) $s['price'], 'pay' => (string) $s['pay'],
                        'staff' => array_map( 'intval', (array) $s['staff'] ), 'confirm' => ! empty( $s['confirm']['on'] ), 'place' => (string) ( $s['place']['type'] ?? 'business' ) ], Qwoo_Appointments::services() ) : [],
                'currency'         => function_exists( 'get_woocommerce_currency' ) ? qwoo_currency() : '',
                // Appointments → Staff: the booking page's Staff layouts.
                'staff'            => class_exists( 'Qwoo_Appointments' ) ? array_values( array_map( static fn( $p ) => [ 'id' => (int) $p['id'], 'name' => (string) $p['name'], 'status' => (string) $p['status'] ], Qwoo_Appointments::staff_list() ) ) : [],
                // Analytics → Events: the owner's own events that start with a click on a block.
                'events'           => class_exists( 'Qwoo_Events' ) ? array_values( array_map( static fn( $e ) => [ 'id' => $e['id'], 'name' => $e['name'], 'start' => (string) ( $e['start']['type'] ?? '' ) ], Qwoo_Events::own() ) ) : [],
                'max_popups'       => self::MAX_POPUPS,
                'chrome_targets'   => self::CHROME_TARGETS,
                'padding_presets'  => self::SECTION_PADDING_PRESETS,
                'contact_types'    => self::CONTACT_METHOD_TYPES,
                'max_depth'        => self::MAX_NESTING_DEPTH,
                'max_sections'     => self::MAX_SECTIONS,
                'max_blocks'       => self::MAX_BLOCKS,
            ],
            'global_colors' => self::get_global_colors(),
            // key: a hidden store's preview key, so the live preview opens the real store.
            'preview'       => [ 'urls' => self::build_preview_urls( $frontend ), 'origin' => $origin, 'key' => Qwoo_Store_Visibility::hidden() ? Qwoo_Store_Visibility::key() : '' ],
            'timezone'      => wp_timezone_string(),
            'templates'     => self::template_summaries(),
            // Which language this is, and what it has its own copy of yet.
            'language'      => [
                'main'        => class_exists( 'Qwoo_Store_Language' ) ? Qwoo_Store_Language::get() : 'en',
                'editing'     => $lang,
                'extra'       => class_exists( 'Qwoo_Store_Language' ) ? Qwoo_Store_Language::extra() : [],
                'prefixes'    => class_exists( 'Qwoo_Store_Language' ) ? (object) array_combine( Qwoo_Store_Language::extra(), array_map( [ 'Qwoo_Store_Language', 'prefix' ], Qwoo_Store_Language::extra() ) ) : (object) [],
                'translation' => $lang !== '' ? self::translation_status( $all, $lang ) : null,
                // Pages that always show another language's sections ({ key: language }).
                'sync'        => (object) self::section_sync_of( $all, $lang !== '' ? $lang : ( class_exists( 'Qwoo_Store_Language' ) ? Qwoo_Store_Language::get() : 'en' ) ),
            ],
        ] + self::refs_payload( $refs );
    }

    /** The non-section options, in the shape the forms edit (defaults filled in). */
    private static function platform_options( array $o ) {
        $ann = $o['header']['announcement'] ?? [];
        $out = [
            'header'   => [
                'announcement' => [
                    'enabled'    => ! empty( $ann['enabled'] ),
                    'text'       => (string) ( $ann['text'] ?? '' ),
                    'bg_color'   => (string) ( $ann['bg_color'] ?? '' ),
                    'text_color' => (string) ( $ann['text_color'] ?? '' ),
                ],
                'settings'     => [
                    'sticky'      => (bool) ( $o['header']['settings']['sticky'] ?? true ),
                    'sticky_mode' => ( $o['header']['settings']['sticky_mode'] ?? '' ) === 'fixed' ? 'fixed' : 'sticky',
                    'solid_bg'    => (string) ( $o['header']['settings']['solid_bg'] ?? '' ),
                    'solid_text'  => (string) ( $o['header']['settings']['solid_text'] ?? '' ),
                    'solid_match' => ! empty( $o['header']['settings']['solid_match'] ),
                    'over_ink'    => in_array( $o['header']['settings']['over_ink'] ?? '', [ 'auto', 'auto_light' ], true ) ? $o['header']['settings']['over_ink'] : '',
                    'sticky_top'  => (string) ( $o['header']['settings']['sticky_top'] ?? '' ),
                    'bg'          => (string) ( $o['header']['settings']['bg'] ?? '' ),
                    'padding'     => self::sanitize_header_padding( $o['header']['settings']['padding'] ?? [] ),
                ],
            ],
            'footer'   => [ 'footer_text' => (string) ( $o['footer']['footer_text'] ?? '' ) ],
            'home'     => [
                'hero_title'       => (string) ( $o['home']['hero_title'] ?? '' ),
                'hero_description' => (string) ( $o['home']['hero_description'] ?? '' ),
                'hero_btn'         => [
                    'text' => (string) ( $o['home']['hero_btn']['text'] ?? '' ),
                    'url'  => (string) ( $o['home']['hero_btn']['url'] ?? '' ),
                ],
                'hero_image_id'    => (int) ( $o['home']['hero_image_id'] ?? 0 ),
            ],
            'checkout' => [
                'require_terms'   => (bool) ( $o['checkout']['require_terms'] ?? true ),
                'allow_signup'    => (bool) ( $o['checkout']['allow_signup'] ?? true ),
                'steps'           => (bool) ( $o['checkout']['steps'] ?? false ),
                'hide_chrome'     => (bool) ( $o['checkout']['hide_chrome'] ?? false ),
            ],
            'account'  => [
                'allow_signup'    => (bool) ( $o['account']['allow_signup'] ?? true ),
            ],
            'branding' => [
                'global_colors' => self::get_global_colors(),
                'fonts'         => Qwoo_Brand_Fonts::get( $o ),
                'logo_id'       => (int) ( $o['branding']['logo_id'] ?? 0 ),
                'app_icon_id'   => (int) ( $o['branding']['app_icon_id'] ?? 0 ),
                'loading_bar'   => (string) ( $o['branding']['loading_bar'] ?? '' ),
                // Moving between pages (Branding): scroll, page animation, speed.
                'page_scroll'    => (string) ( $o['branding']['page_scroll'] ?? 'smooth' ),
                'page_animation' => (string) ( $o['branding']['page_animation'] ?? 'none' ),
                'page_speed'     => (string) ( $o['branding']['page_speed'] ?? 'normal' ),
                // Products with options (what the page opens with) moved to Products → Product settings
                // (Qwoo_Platform_Dashboard::product_start, 2026-11-17): not sent here, so the Branding card hides.
            ],
            'pwa'      => [
                'name'             => (string) ( $o['pwa']['name'] ?? '' ),
                'short_name'       => (string) ( $o['pwa']['short_name'] ?? '' ),
                'description'      => (string) ( $o['pwa']['description'] ?? '' ),
                'theme_color'      => (string) ( $o['pwa']['theme_color'] ?? '' ),
                'background_color' => (string) ( $o['pwa']['background_color'] ?? '' ),
            ],
            'contact'  => [
                'enabled' => ! empty( $o['contact']['enabled'] ),
                'methods' => array_values( array_map( static function ( $m ) {
                    return [
                        'type'    => (string) ( $m['type'] ?? 'whatsapp' ),
                        'value'   => (string) ( $m['value'] ?? '' ),
                        'label'   => (string) ( $m['label'] ?? '' ),
                        'icon'    => (string) ( $m['icon'] ?? '' ),
                        'enabled' => ! empty( $m['enabled'] ),
                    ];
                }, (array) ( $o['contact']['methods'] ?? [] ) ) ),
                'bubble'  => self::clean_contact_bubble( $o['contact']['bubble'] ?? [] ),
            ],
            // Store builder → Floating buttons (the defaults until saved).
            'floating' => class_exists( 'Qwoo_Floating_Buttons' ) ? Qwoo_Floating_Buttons::settings( $o ) : null,
        ];
        if ( isset( $o['header']['navigation'] ) ) {
            $out['header']['navigation'] = $o['header']['navigation'];
        }
        return $out;
    }

    /**
     * Saves the dashboard's draft: the option groups and every page's
     * sections go through sanitize_options(), exactly like Save Draft.
     */
    /** Published discount codes for the Coupon block: [ { code, info } ] (newest 200). */
    private static function coupon_choices(): array {
        $out = [];
        foreach ( get_posts( [ 'post_type' => 'shop_coupon', 'post_status' => 'publish', 'numberposts' => 200, 'orderby' => 'date', 'order' => 'DESC' ] ) as $post ) {
            $code = (string) $post->post_title;
            if ( $code !== '' ) $out[] = [ 'code' => $code, 'info' => self::coupon_info( $code ) ];
        }
        return $out;
    }

    public static function platform_save( array $options, array $pages, ?array $custom_pages = null, ?array $menus = null, ?array $layouts = null, ?array $sync = null, ?array $loops = null, ?array $loops_default = null, ?array $popups = null ) {
        $input = array_intersect_key( $options, array_flip( self::$platform_option_groups ) );
        // Card designs: [ { id, type, name, sections } ] and { product: id }.
        if ( $loops !== null ) {
            $input['loops'] = $loops;
        }
        if ( $loops_default !== null ) {
            $input['loops_default'] = $loops_default;
        }
        // Popups: [ { id, name, enabled, settings, sections } ].
        if ( $popups !== null ) {
            $input['popups'] = $popups;
        }
        if ( $custom_pages !== null ) {
            $input['custom_pages'] = $custom_pages;
        }
        if ( $menus !== null ) {
            $input['menus'] = $menus;
        }
        foreach ( self::sectionable_pages() as $page_slug ) {
            if ( isset( $pages[ $page_slug ] ) && is_array( $pages[ $page_slug ] ) ) {
                $input[ $page_slug ]             = is_array( $input[ $page_slug ] ?? null ) ? $input[ $page_slug ] : [];
                $input[ $page_slug ]['sections'] = $pages[ $page_slug ];
            }
        }
        // Layouts: { page: [ { id, name, conditions, sections } ] }.
        foreach ( array_keys( self::LAYOUT_PAGES ) as $page_slug ) {
            if ( $layouts !== null && isset( $layouts[ $page_slug ] ) && is_array( $layouts[ $page_slug ] ) ) {
                $input[ $page_slug ]            = is_array( $input[ $page_slug ] ?? null ) ? $input[ $page_slug ] : [];
                $input[ $page_slug ]['layouts'] = $layouts[ $page_slug ];
            }
        }
        $floating_before = isset( $input['floating'] ) && class_exists( 'Qwoo_Floating_Buttons' ) ? Qwoo_Floating_Buttons::settings() : null;
        self::instance()->save_input( $input );
        // Floating buttons go to the storefront through the live pointer: written when they change.
        if ( $floating_before !== null && $floating_before !== Qwoo_Floating_Buttons::settings() && class_exists( 'Qwoo_Site_Content' ) ) {
            Qwoo_Site_Content::write_pointer();
        }
        if ( $sync !== null ) {
            self::save_section_sync( class_exists( 'Qwoo_Store_Language' ) ? Qwoo_Store_Language::get() : 'en', $sync );
        }
        if ( QWOO_HAS_SHOP && isset( $input['checkout']['allow_signup'] ) ) {
            Qwoo_Checkout_Extras::sync_signup( ! empty( $input['checkout']['allow_signup'] ) );
        }
        if ( isset( $input['account']['allow_signup'] ) ) {
            Qwoo_Account_Signup::sync( ! empty( $input['account']['allow_signup'] ) );
        }
        return self::platform_design_data();
    }

    /**
     * "Publish": pushes every page to the content repo (which redeploys the
     * storefront), and regenerates the app icon set when the icon changed.
     */
    public static function platform_publish() {
        $result = self::instance()->push_all_pages();
        if ( isset( $result['error'] ) ) {
            return $result;
        }

        $warning = self::platform_sync_icons( (array) get_option( 'shop_builder_options', [] ) );
        if ( $warning !== '' ) {
            $result['warnings'][] = $warning;
        }
        update_option( 'qwoo_sb_published_hash', self::platform_options_hash(), false );
        // A live SVG logo with no app icon from it yet: the dashboard that published draws one now.
        $result['icon_from_logo'] = self::icon_from_logo_wanted() ?: null;
        // ...and the logo's PNG copies for emails (as is, white, black).
        $result['email_logo_from'] = class_exists( 'Qwoo_Store_Emails' ) ? ( Qwoo_Store_Emails::email_logo_wanted() ?: null ) : null;
        return $result;
    }

    /** A fingerprint of the saved Store builder (the dashboard's draft), to tell whether anything changed since a publish. */
    private static function platform_options_hash() {
        return md5( (string) wp_json_encode( get_option( 'shop_builder_options', [] ) ) );
    }

    /** Nothing was saved in the Store builder since the last publish through the platform (media_replace's republish). */
    public static function platform_unchanged_since_publish() {
        $saved = (string) get_option( 'qwoo_sb_published_hash', '' );
        return $saved !== '' && hash_equals( $saved, self::platform_options_hash() );
    }

    /**
     * The storefront's app icons and favicon: made from the app icon, or the
     * logo when there's no app icon. With neither, the icons are removed (a
     * new store's content starts with the template's icons), so the
     * storefront shows none. Only does work when the source changed.
     * Returns '' or a warning.
     */
    public static function platform_sync_icons( array $options ) {
        $b       = (array) ( $options['branding'] ?? [] );
        $icon_id = (int) ( $b['app_icon_id'] ?? 0 );
        $logo_id = (int) ( $b['logo_id'] ?? 0 );
        $svg     = $logo_id && get_post_mime_type( $logo_id ) === 'image/svg+xml';
        // The app icon follows the logo unless the owner gave the store an icon of their own (owner, 2026-11-29:
        // "it was updating the logo but not the app logo icon"). An icon made from an earlier logo
        // (app_icon_auto) gives way to a new logo.
        if ( self::own_app_icon( $b ) ) {
            $source = $icon_id;
        } elseif ( $logo_id && ! $svg ) {
            $source = $logo_id;
        } elseif ( $svg && $icon_id && $icon_id === (int) ( $b['app_icon_auto'] ?? 0 ) && $logo_id === (int) ( $b['app_icon_auto_logo'] ?? 0 ) ) {
            $source = $icon_id;
        } else {
            // An SVG logo can't become app icons here (GD can't read SVG): the dashboard draws a PNG from it in
            // the owner's browser (icon_from_logo on the Overview → design_app_icon_auto). Meanwhile the letter
            // icon (or none) stays.
            $source = 0;
        }
        if ( $svg && ! $source ) {
            update_option( 'qwoo_icon_from_logo_wanted', $logo_id, false );
        } else {
            delete_option( 'qwoo_icon_from_logo_wanted' );
        }
        require_once __DIR__ . '/../class-icon-generator.php';
        // A new store with no icon or logo of its own: the first letter of its name on its main colour.
        $letter = ! $source && ! empty( $options['branding']['letter_icon'] ) ? self::letter_icon_input( $options ) : null;
        $key    = $source ? (string) $source : ( $letter ? 'letter:' . md5( $letter['letter'] . '|' . $letter['bg'] ) : 'none' );
        // How the icons are drawn: a change here makes every store draw them again (maybe_remake_icons).
        if ( $key !== 'none' ) $key .= '|' . self::$icons_drawn;
        if ( (string) get_option( 'qwoo_platform_icons_from', '' ) === $key ) {
            return '';
        }
        $files = [];
        if ( $source || $letter ) {
            $icons = $source
                ? Qwoo_Icon_Generator::generate_from_attachment( $source )
                : Qwoo_Icon_Generator::generate_letter( $letter['letter'], $letter['bg'] );
            if ( is_wp_error( $icons ) ) {
                return 'App icons: ' . $icons->get_error_message();
            }
            $files = $icons['files'];
        }
        if ( Qwoo_Icon_Generator::sync_to_github( $files ) === false ) {
            return 'The app icons couldn\'t be published. Try again.';
        }
        update_option( 'qwoo_platform_icons_from', $key, false );
        return '';
    }

    /** Raise when the icon drawing changes. 2: the maskable / Apple icons use the icon's own edge colour, not white. */
    public static $icons_drawn = 2;

    /**
     * Once per store after an update that changed the icon drawing: the live icons are drawn again (only the
     * icon files are published, nothing else). Stores with no icons skip it.
     */
    public static function maybe_remake_icons() {
        if ( (int) get_option( 'qwoo_icons_drawn', 1 ) >= self::$icons_drawn ) return;
        // Marked first: a second request at the same moment doesn't start it again.
        update_option( 'qwoo_icons_drawn', self::$icons_drawn, true );
        $from = (string) get_option( 'qwoo_platform_icons_from', '' );
        if ( $from === '' || $from === 'none' ) return;
        try {
            $warning = self::platform_sync_icons( (array) get_option( 'shop_builder_options', [] ) );
            if ( $warning !== '' ) error_log( 'Qwoo app icons: ' . $warning );
        } catch ( \Throwable $e ) {
            error_log( 'Qwoo app icons: ' . $e->getMessage() );
        }
    }

    /**
     * The owner's own app icon: one set in Branding (or on Home), not one made by the store (the letter icon has
     * no id) or by the dashboard from the logo (app_icon_auto).
     */
    public static function own_app_icon( array $branding ) {
        $id = (int) ( $branding['app_icon_id'] ?? 0 );
        // An SVG can't be an app icon (phones take PNG): it doesn't count, the logo is used instead.
        return $id > 0 && $id !== (int) ( $branding['app_icon_auto'] ?? 0 ) && get_post_mime_type( $id ) !== 'image/svg+xml';
    }

    /**
     * The SVG logo that's live and still waits for an app icon made from it, or 0. The dashboard draws the PNG
     * (it can read SVG; this server can't) and sends it with platform_app_icon_auto().
     */
    public static function icon_from_logo_wanted() {
        $want = (int) get_option( 'qwoo_icon_from_logo_wanted', 0 );
        if ( ! $want ) return 0;
        $b = (array) ( ( (array) get_option( 'shop_builder_options', [] ) )['branding'] ?? [] );
        if ( (int) ( $b['logo_id'] ?? 0 ) !== $want || get_post_mime_type( $want ) !== 'image/svg+xml' || self::own_app_icon( $b ) ) return 0;
        return $want;
    }

    /**
     * The dashboard made a PNG app icon from the live SVG logo: it becomes the app icon (marked as made from the
     * logo, so a later logo replaces it and the owner's own icon never is) and the icons go live at once (the
     * logo is already live). Never replaces an icon the owner chose.
     */
    public static function platform_app_icon_auto( $icon_id, $logo_id ) {
        $options = (array) get_option( 'shop_builder_options', [] );
        $b       = (array) ( $options['branding'] ?? [] );
        if ( self::own_app_icon( $b ) ) return [ 'saved' => false, 'kept' => true ];
        if ( ! $logo_id || (int) ( $b['logo_id'] ?? 0 ) !== $logo_id ) return [ 'error' => 'The logo changed. Reload the page and try again.' ];
        if ( ! $icon_id || get_post_type( $icon_id ) !== 'attachment' || get_post_mime_type( $icon_id ) !== 'image/png' ) {
            return [ 'error' => 'The app icon must be a PNG picture.' ];
        }
        $same = self::platform_unchanged_since_publish();
        $options['branding']                       = $b;
        $options['branding']['app_icon_id']        = $icon_id;
        $options['branding']['app_icon_auto']      = $icon_id;
        $options['branding']['app_icon_auto_logo'] = $logo_id;
        update_option( 'shop_builder_options', $options );
        // Nothing else changed: the draft still equals what's live.
        if ( $same ) update_option( 'qwoo_sb_published_hash', self::platform_options_hash(), false );
        $warning = self::platform_sync_icons( (array) get_option( 'shop_builder_options', [] ) );
        return [ 'saved' => true, 'warning' => $warning ];
    }

    /**
     * The letter icon's letter and colour: the store name's first letter or digit (pwa name, else the site
     * name), upper case, on the main ("secondary") colour. Null when the name has no letter.
     */
    public static function letter_icon_input( array $options ) {
        $name = trim( (string) ( $options['pwa']['name'] ?? '' ) );
        if ( $name === '' ) $name = trim( html_entity_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) );
        if ( ! preg_match( '/[\p{L}\p{N}]/u', $name, $m ) ) return null;
        $bg = sanitize_hex_color( (string) ( $options['branding']['global_colors']['secondary'] ?? '' ) ) ?: '#222222';
        return [ 'letter' => mb_strtoupper( $m[0] ), 'bg' => $bg ];
    }

    /** Every Logo block of the header and the footer (and their layouts), by reference, at any depth. */
    private static function logo_blocks_walk( array &$options, callable $fn ) {
        $walk = static function ( array &$blocks ) use ( &$walk, $fn ) {
            foreach ( $blocks as &$b ) {
                if ( ! is_array( $b ) ) continue;
                if ( ( $b['type'] ?? '' ) === 'logo' ) $fn( $b );
                if ( isset( $b['blocks'] ) && is_array( $b['blocks'] ) ) $walk( $b['blocks'] );
            }
            unset( $b );
        };
        foreach ( [ 'header', 'footer' ] as $area ) {
            if ( isset( $options[ $area ]['sections'] ) && is_array( $options[ $area ]['sections'] ) ) $walk( $options[ $area ]['sections'] );
            foreach ( (array) ( $options[ $area ]['layouts'] ?? [] ) as $i => $layout ) {
                if ( isset( $options[ $area ]['layouts'][ $i ]['sections'] ) && is_array( $options[ $area ]['layouts'][ $i ]['sections'] ) ) {
                    $walk( $options[ $area ]['layouts'][ $i ]['sections'] );
                }
            }
        }
    }

    /** The name look of the header's first Logo block ('' plain, bold, classic, badge, wide), or null with none. */
    public static function logo_look( array $options ) {
        $look = null;
        self::logo_blocks_walk( $options, static function ( &$b ) use ( &$look ) {
            if ( $look === null ) $look = (string) ( $b['data']['look'] ?? '' );
        } );
        return $look;
    }

    /**
     * Home → Your logo (2026-11-29). "image": the logo (and the app icon made from it) into Branding;
     * "text": the name stays as text, every Logo block of the header and footer gets the chosen look.
     * Saved in the draft; the owner publishes.
     */
    public static function platform_logo_choice( $choice, $logo_id, $app_icon_id, $look ) {
        $options = (array) get_option( 'shop_builder_options', [] );
        $options['branding'] = (array) ( $options['branding'] ?? [] );
        $image = static fn( $id ) => $id > 0 && get_post_type( $id ) === 'attachment' && strpos( (string) get_post_mime_type( $id ), 'image/' ) === 0;
        if ( $choice === 'image' ) {
            if ( ! $image( $logo_id ) ) return [ 'error' => 'Choose a picture for your logo.' ];
            $options['branding']['logo_id'] = $logo_id;
            if ( $app_icon_id ) {
                if ( ! $image( $app_icon_id ) || get_post_mime_type( $app_icon_id ) === 'image/svg+xml' ) return [ 'error' => 'The app icon must be a PNG, JPG or WebP picture.' ];
                $options['branding']['app_icon_id'] = $app_icon_id;
            }
            $options['branding']['logo_choice'] = 'image';
        } elseif ( $choice === 'text' ) {
            if ( ! in_array( $look, [ '', 'bold', 'classic', 'badge', 'wide' ], true ) ) return [ 'error' => 'Unknown look.' ];
            self::logo_blocks_walk( $options, static function ( &$b ) use ( $look ) {
                $b['data']         = (array) ( $b['data'] ?? [] );
                $b['data']['look'] = $look;
            } );
            $options['branding']['logo_choice'] = 'text';
        } else {
            return [ 'error' => 'Unknown choice.' ];
        }
        update_option( 'shop_builder_options', $options );
        self::record_revision( $options );
        return [ 'saved' => true, 'choice' => $choice ];
    }

    /** Products, categories or tags for the pickers: [ { id, text, thumb } ]. */
    public static function platform_search( $kind, $term ) {
        $term = mb_substr( sanitize_text_field( (string) $term ), 0, 100 );
        $out  = [];
        if ( $kind === 'products' ) {
            foreach ( qwoo_products( [ 'limit' => 20, 'status' => 'publish', 's' => $term ] ) as $p ) {
                $out[] = [ 'id' => $p->get_id(), 'text' => html_entity_decode( $p->get_name(), ENT_QUOTES ), 'thumb' => (string) wp_get_attachment_image_url( $p->get_image_id(), 'thumbnail' ), 'href' => '/product/' . get_post_field( 'post_name', $p->get_id() ) ];
            }
        } elseif ( $kind === 'blog_categories' ) {
            $terms = get_terms( [ 'taxonomy' => 'category', 'hide_empty' => false, 'name__like' => $term, 'number' => 20, 'exclude' => [ (int) get_option( 'default_category' ) ] ] );
            foreach ( is_wp_error( $terms ) ? [] : $terms as $t ) {
                $out[] = [ 'id' => (int) $t->term_id, 'text' => html_entity_decode( $t->name, ENT_QUOTES ), 'thumb' => '', 'href' => '/blog/category/' . $t->slug ];
            }
        } elseif ( $kind === 'attributes' ) {
            return self::platform_details();
        } elseif ( $kind === 'categories' || $kind === 'tags' ) {
            $terms = get_terms( [ 'taxonomy' => $kind === 'tags' ? 'product_tag' : 'product_cat', 'hide_empty' => false, 'name__like' => $term, 'number' => 20 ] );
            foreach ( is_wp_error( $terms ) ? [] : $terms as $t ) {
                $thumb = $kind === 'categories' ? get_term_meta( $t->term_id, 'thumbnail_id', true ) : 0;
                $out[] = [ 'id' => (int) $t->term_id, 'text' => html_entity_decode( $t->name, ENT_QUOTES ), 'thumb' => $thumb ? (string) wp_get_attachment_image_url( $thumb, 'thumbnail' ) : '', 'href' => $kind === 'categories' ? '/product-category/' . $t->slug : '' ];
            }
        }
        return $out;
    }

    /**
     * Every product detail (attribute) the store has, for the Store builder's details picker:
     * [ { id, text, count, global, option, sample } ]. id = the taxonomy for shared ones
     * (pa_size), else the detail's own name; count = products that have it; option = some
     * product lets shoppers choose it; sample = a few values. Shared details no product
     * uses yet are listed too (count 0).
     */
    public static function platform_details() {
        if ( ! qwoo_shop_on() ) return [];
        global $wpdb;
        $found = [];
        $add   = function ( $key, $label, $global ) use ( &$found ) {
            if ( ! isset( $found[ $key ] ) ) {
                $found[ $key ] = [ 'id' => $key, 'text' => $label, 'count' => 0, 'global' => $global, 'option' => false, 'sample' => [] ];
            }
            return $key;
        };
        foreach ( wc_get_attribute_taxonomies() as $tax ) {
            $add( 'pa_' . $tax->attribute_name, html_entity_decode( $tax->attribute_label ?: $tax->attribute_name, ENT_QUOTES ), true );
        }
        // The products' own lists (shared and own details), newest first, up to 3,000 products.
        $rows = $wpdb->get_col(
            "SELECT pm.meta_value FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
             WHERE pm.meta_key = '_product_attributes' AND p.post_type = 'product' AND p.post_status IN ('publish','draft','pending','private','future')
             ORDER BY p.ID DESC LIMIT 3000"
        );
        foreach ( (array) $rows as $raw ) {
            $list = maybe_unserialize( $raw );
            if ( ! is_array( $list ) ) continue;
            foreach ( $list as $a ) {
                if ( ! is_array( $a ) || empty( $a['name'] ) ) continue;
                if ( ! empty( $a['is_taxonomy'] ) ) {
                    $key = (string) $a['name'];
                    if ( ! isset( $found[ $key ] ) ) $add( $key, wc_attribute_label( $key ), true );
                } else {
                    $label = trim( html_entity_decode( (string) $a['name'], ENT_QUOTES ) );
                    if ( $label === '' ) continue;
                    // Own details with the same name (any letter case) are one.
                    $key = $label;
                    foreach ( $found as $k => $f ) {
                        if ( ! $f['global'] && mb_strtolower( $k ) === mb_strtolower( $label ) ) { $key = $k; break; }
                    }
                    $add( $key, $label, false );
                    // Show the spelling with capitals ("Cable length") over an all-lowercase one.
                    if ( $found[ $key ]['text'] === mb_strtolower( $found[ $key ]['text'] ) && $label !== mb_strtolower( $label ) ) $found[ $key ]['text'] = $label;
                    foreach ( array_map( 'trim', explode( '|', (string) ( $a['value'] ?? '' ) ) ) as $v ) {
                        if ( $v !== '' && count( $found[ $key ]['sample'] ) < 3 && ! in_array( $v, $found[ $key ]['sample'], true ) ) $found[ $key ]['sample'][] = $v;
                    }
                }
                $found[ $key ]['count']++;
                if ( ! empty( $a['is_variation'] ) ) $found[ $key ]['option'] = true;
            }
        }
        foreach ( $found as $key => $f ) {
            if ( ! $f['global'] ) continue;
            $terms = get_terms( [ 'taxonomy' => $key, 'hide_empty' => false, 'number' => 3, 'orderby' => 'menu_order' ] );
            $found[ $key ]['sample'] = is_wp_error( $terms ) ? [] : array_map( function ( $t ) { return html_entity_decode( $t->name, ENT_QUOTES ); }, $terms );
        }
        $out = array_values( $found );
        usort( $out, function ( $a, $b ) { return $b['count'] <=> $a['count'] ?: strcasecmp( $a['text'], $b['text'] ); } );
        return array_slice( $out, 0, 300 );
    }

    /**
     * What each list filter shows (post_mime_type). image = every image, SVGs
     * too. Pickers ask for image / video / all / photo / svg, so they list
     * only what they can use (videos: MP4 and WebM). The Media screen asks
     * for library (everything), videos (MOV too), audio and file.
     */
    private static function media_kinds() {
        $files = Qwoo_Media_Support::file_mimes();
        return [
            'image'   => 'image',
            'video'   => [ 'video/mp4', 'video/webm' ],
            'all'     => [ 'image', 'video/mp4', 'video/webm' ],
            'photo'   => [ 'image/jpeg', 'image/png', 'image/webp', 'image/gif' ],
            'svg'     => 'image/svg+xml',
            // 3D models (.glb) for the 3D Model block's picker.
            'model'   => [ 'model/gltf-binary', 'application/octet-stream' ],
            'videos'  => 'video',
            'audio'   => 'audio',
            'file'    => $files,
            'library' => array_merge( [ 'image', 'video', 'audio' ], $files ),
        ];
    }

    /**
     * The Media Library, newest first, 30 a page: $kind is a media_kinds() key,
     * $month "2026-10" or ''. Every item has its kind (image, svg, video,
     * audio, file), mime and size; images also carry their alt text and the sizes the dashboard's editors
     * show: product (product photos, categories) and large (blog posts).
     * With $months, also the months that have files (newest first).
     */
    public static function platform_media( $kind, $page, $search, $month = '', $months = false ) {
        $kinds = self::media_kinds();
        $kind  = isset( $kinds[ $kind ] ) ? $kind : 'image';
        $args  = [
            'post_type'      => 'attachment',
            'post_status'    => 'inherit',
            'post_mime_type' => $kinds[ $kind ],
            'posts_per_page' => 30,
            'paged'          => max( 1, min( 1000, (int) $page ) ),
            's'              => mb_substr( sanitize_text_field( (string) $search ), 0, 100 ),
            'orderby'        => 'date',
            'order'          => 'DESC',
            'fields'         => 'ids',
        ];
        if ( preg_match( '/^(\d{4})-(\d{2})$/', (string) $month, $m ) ) {
            $args['m'] = $m[1] . $m[2];
        }
        // WooCommerce's own placeholder picture isn't one of the owner's.
        $placeholder = get_option( 'woocommerce_placeholder_image' );
        if ( is_numeric( $placeholder ) && (int) $placeholder > 0 ) {
            $args['post__not_in'] = [ (int) $placeholder ];
        }
        $query = new WP_Query( $args );
        $items = [];
        foreach ( $query->posts as $id ) {
            $payload = self::admin_media_payload( $id );
            if ( ! $payload ) continue;
            $item = [ 'id' => (int) $id, 'name' => get_the_title( $id ), 'kind' => Qwoo_Media_Support::kind( $id ), 'mime' => (string) get_post_mime_type( $id ), 'size' => self::media_file_size( $id ) ] + $payload;
            if ( in_array( $item['kind'], [ 'image', 'svg' ], true ) ) {
                $item['alt']     = (string) get_post_meta( $id, '_wp_attachment_image_alt', true );
                $item['large']   = wp_get_attachment_image_url( $id, 'large' ) ?: $payload['url'];
                $item['product'] = wp_get_attachment_image_url( $id, 'woocommerce_thumbnail' ) ?: $payload['thumb'];
            }
            // Made by the AI (image_upload ai): the dashboard's "AI picture" label.
            if ( get_post_meta( $id, '_qp_ai_picture', true ) === 'yes' ) $item['ai'] = true;
            $items[] = $item;
        }
        $out = [ 'items' => $items, 'pages' => (int) $query->max_num_pages ];
        if ( $months ) {
            global $wpdb;
            $files = Qwoo_Media_Support::file_mimes();
            $dates = $wpdb->get_col( $wpdb->prepare(
                "SELECT post_date FROM {$wpdb->posts} WHERE post_type = 'attachment' AND ( post_mime_type LIKE 'image/%' OR post_mime_type LIKE 'video/%' OR post_mime_type LIKE 'audio/%' OR post_mime_type IN ( " . implode( ',', array_fill( 0, count( $files ), '%s' ) ) . " ) ) ORDER BY post_date DESC LIMIT 5000",
                ...$files
            ) );
            $out['months'] = array_values( array_unique( array_map( static fn( $d ) => substr( (string) $d, 0, 7 ), $dates ) ) );
        }
        return $out;
    }

    /**
     * Attachment IDs the Store builder uses ({ id: true }): sections of every
     * page, layout and language copy, plus the logo, app icon, hero and
     * page share images. Versions don't count.
     */
    public static function platform_media_used_ids() {
        $refs = [ 'media' => [], 'products' => [], 'categories' => [], 'tags' => [] ];
        self::collect_media_anywhere( get_option( 'shop_builder_options', [] ), $refs );
        return $refs['media'];
    }

    private static function collect_media_anywhere( $value, array &$refs ) {
        if ( ! is_array( $value ) ) return;
        static $id_keys = [ 'logo_id', 'app_icon_id', 'hero_image_id', 'image_id', 'bg_image_id', 'custom_icon_id' ];
        foreach ( $value as $key => $item ) {
            if ( $key === 'sections' && is_array( $item ) ) {
                self::collect_sections_refs( array_values( $item ), $refs );
            } elseif ( is_string( $key ) && in_array( $key, $id_keys, true ) && is_numeric( $item ) ) {
                if ( (int) $item > 0 ) $refs['media'][ (int) $item ] = true;
            } else {
                self::collect_media_anywhere( $item, $refs );
            }
        }
    }

    /**
     * Display data for one uploaded attachment: url, thumb, width, height,
     * plus name, kind (image | svg | video | audio | file), mime and size.
     */
    public static function platform_media_item( $id ) {
        $payload = self::admin_media_payload( (int) $id );
        if ( ! $payload ) return $payload;
        return $payload + [
            'name' => get_the_title( (int) $id ),
            'kind' => Qwoo_Media_Support::kind( (int) $id ),
            'mime' => (string) get_post_mime_type( (int) $id ),
            'size' => self::media_file_size( (int) $id ),
        ] + ( get_post_meta( (int) $id, '_qp_ai_picture', true ) === 'yes' ? [ 'ai' => true ] : [] );
    }

    /** Bytes of the original file (0 when unknown). */
    private static function media_file_size( $id ) {
        $meta = wp_get_attachment_metadata( $id );
        if ( ! empty( $meta['filesize'] ) ) return (int) $meta['filesize'];
        $file = get_attached_file( $id );
        return $file && file_exists( $file ) ? (int) filesize( $file ) : 0;
    }

    /* ---------------- versions ---------------- */

    public static function platform_revisions() {
        $out = [];
        foreach ( self::get_revisions() as $rev ) {
            $counts = (array) ( $rev['counts'] ?? [] );
            $out[] = [ 'id' => $rev['id'], 'time' => (int) $rev['time'], 'user' => $rev['user'] ?? '', 'pushed' => ! empty( $rev['pushed'] ), 'counts' => $counts ];
        }
        return $out;
    }

    /** One version's pages (plus display data), or null. */
    public static function platform_revision( $id ) {
        foreach ( self::get_revisions() as $rev ) {
            if ( ( $rev['id'] ?? '' ) !== $id ) continue;
            $pages = self::revision_pages( (string) $id );
            if ( $pages === null ) return null;
            $refs  = [];
            foreach ( $pages as $sections ) self::collect_sections_refs( (array) $sections, $refs );
            return [ 'pages' => (object) $pages ] + self::refs_payload( $refs );
        }
        return null;
    }

    /* ---------------- section templates ---------------- */

    /** Saves a section as a named template; the template list, or an error string. */
    public static function platform_template_save( $name, $node ) {
        $name = mb_substr( sanitize_text_field( (string) $name ), 0, 80 );
        if ( $name === '' ) return 'Give the template a name.';
        if ( ! is_array( $node ) ) return 'The section couldn\'t be read.';
        unset( $node['type'], $node['location'] );
        $clean = self::instance()->sanitize_sections( [ $node ], 'home' );
        if ( ! $clean ) return 'The section couldn\'t be read.';
        $section = $clean[0];
        unset( $section['location'] );

        $list = self::get_templates();
        if ( count( $list ) >= self::MAX_TEMPLATES ) {
            return 'You already have ' . self::MAX_TEMPLATES . ' templates. Delete one first.';
        }
        array_unshift( $list, [ 'id' => self::new_id( 'tpl' ), 'name' => $name, 'time' => time(), 'user' => '', 'section' => $section ] );
        update_option( self::TEMPLATES_OPTION, $list, false );
        return self::template_summaries();
    }

    public static function platform_template( $id ) {
        foreach ( self::get_templates() as $t ) {
            if ( ( $t['id'] ?? '' ) !== $id ) continue;
            $refs = [];
            self::collect_sections_refs( [ $t['section'] ], $refs );
            return [ 'section' => $t['section'] ] + self::refs_payload( $refs );
        }
        return null;
    }

    public static function platform_template_delete( $id ) {
        $list = array_values( array_filter( self::get_templates(), static fn( $t ) => ( $t['id'] ?? '' ) !== $id ) );
        update_option( self::TEMPLATES_OPTION, $list, false );
        return self::template_summaries();
    }

    /** A version or template id as the builder creates them. */
    public static function platform_valid_id( $id ) {
        return is_string( $id ) && preg_match( '/^(rev|tpl)_[A-Za-z0-9]{6,20}$/', $id );
    }
}
