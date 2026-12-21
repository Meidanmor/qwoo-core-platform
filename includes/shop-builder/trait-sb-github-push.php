<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * The "Push to Live Website" flow: staging every page's JSON plus any
 * section/branding/hero images into a single GitHub batch commit.
 */
trait SB_Github_Push {

    private static $push_page_labels = [
                'header'   => 'Header',
                'footer'   => 'Footer',
                'home'     => 'Homepage',
                'checkout' => 'Checkout',
                'branding' => 'Branding',
                'pwa'      => 'PWA Settings',
                'shop'     => 'Shop Archive',
                'category' => 'Category Archive',
                'product'  => 'Product Page',
                'cart'     => 'Cart',
                'blog'     => 'Blog',
                'blog_post' => 'Blog Post',
                'blog_author' => 'Author Page',
                'blog_authors' => 'Authors Page',
                'account'  => 'My Account',
                'booking'  => 'Booking Page',
                'thank_you' => 'Thank-you Page',
    ];


    /** Repo folder holding every image used inside sections/blocks. */
    private static $sections_image_dir = 'public/sections/';

    /**
     * Returns an image resolver (for output_sections()) that stages each
     * referenced attachment into public/sections/ in the batch and points the
     * public JSON at the frontend-relative copy ("/sections/{id}-{file}"), so
     * the storefront serves section images from its own deploy instead of
     * hot-linking WordPress.
     *
     * Every staged path is recorded in $kept_paths — after all pages are
     * processed, anything else under public/sections/ is no longer used by
     * any page and gets deleted in the same commit (see handle_github_push()).
     * Unchanged files cost nothing: aps_github_batch_put_file() skips blobs
     * that already match what's in the repo.
     */
    private function github_image_resolver( &$batch, $label, array &$path_to_label, array &$kept_paths ) {
        $cache = [];

        return function ( $attachment_id ) use ( &$batch, $label, &$path_to_label, &$kept_paths, &$cache ) {
            if ( array_key_exists( $attachment_id, $cache ) ) return $cache[ $attachment_id ];

            // Videos and 3D models stay on WordPress: they're far too large for the
            // frontend repository (GitHub rejects files over 100MB and every
            // push would re-upload them).
            if ( strpos( (string) get_post_mime_type( $attachment_id ), 'video/' ) === 0 || self::is_model_attachment( (int) $attachment_id ) ) {
                return $cache[ $attachment_id ] = self::attachment_payload( $attachment_id, wp_get_attachment_url( $attachment_id ) );
            }

            $file = get_attached_file( $attachment_id );
            if ( ! $file || ! file_exists( $file ) ) {
                error_log( "Qwoo: section image attachment {$attachment_id} missing on disk, falling back to its WordPress URL." );
                return $cache[ $attachment_id ] = self::attachment_payload( $attachment_id, wp_get_attachment_url( $attachment_id ) );
            }

            $filename  = sanitize_file_name( basename( $file ) );
            $repo_path = self::$sections_image_dir . "{$attachment_id}-{$filename}";

            if ( ! isset( $kept_paths[ $repo_path ] ) ) {
                $bytes = file_get_contents( $file );
                if ( $bytes === false ) {
                    error_log( "Qwoo: could not read section image {$attachment_id}, falling back to its WordPress URL." );
                    return $cache[ $attachment_id ] = self::attachment_payload( $attachment_id, wp_get_attachment_url( $attachment_id ) );
                }
                aps_github_batch_put_file( $batch, $repo_path, $bytes );
                $kept_paths[ $repo_path ]      = true;
                $path_to_label[ $repo_path ]   = "{$label} (section image)";
            }

            // "public/sections/x.png" is served by the frontend at "/sections/x.png".
            $public_url = '/' . substr( $repo_path, strlen( 'public/' ) );
            $payload    = self::attachment_payload( $attachment_id, $public_url );
            $srcset     = self::stage_section_image_sizes( $batch, $attachment_id, $file, $label, $path_to_label, $kept_paths );
            if ( $payload && $srcset ) $payload['srcset'] = $srcset;
            // Settings → General → Faster pictures: the WebP files next to them (Qwoo_Webp).
            if ( $payload && class_exists( 'Qwoo_Webp' ) ) {
                $payload = Qwoo_Webp::stage_payload( $batch, (int) $attachment_id, $payload, self::$sections_image_dir, $kept_paths, $path_to_label, (string) $label );
            }
            return $cache[ $attachment_id ] = $payload;
        };
    }

    /**
     * Stages WordPress's own smaller copies of a section image (made at
     * upload: 300, 600, 768, 1024, 1536…) next to it, so the storefront can
     * send phones a smaller file. Only copies with the original's shape
     * (cropped sizes like the 100×100 thumbnail would show a different
     * picture) and at least 300px wide; SVGs have none.
     *
     * @return array [ [ 'url' => '/sections/…', 'w' => width ], … ] smallest first, or [].
     */
    private static function stage_section_image_sizes( &$batch, $attachment_id, $file, $label, array &$path_to_label, array &$kept_paths ) {
        $meta = wp_get_attachment_metadata( $attachment_id );
        $full_w = (int) ( $meta['width'] ?? 0 );
        $full_h = (int) ( $meta['height'] ?? 0 );
        if ( $full_w < 1 || $full_h < 1 || empty( $meta['sizes'] ) || ! is_array( $meta['sizes'] ) ) return [];

        $mime = (string) get_post_mime_type( $attachment_id );
        $dir  = trailingslashit( dirname( $file ) );
        $out  = [];
        foreach ( $meta['sizes'] as $size ) {
            $w = (int) ( $size['width'] ?? 0 );
            $h = (int) ( $size['height'] ?? 0 );
            if ( $w < 300 || $w >= $full_w || $h < 1 || isset( $out[ $w ] ) || empty( $size['file'] ) ) continue;
            if ( ! empty( $size['mime-type'] ) && $size['mime-type'] !== $mime ) continue;
            // Same shape: the height WordPress would give this width when only scaling, give or take a pixel.
            if ( abs( $h - $full_h * $w / $full_w ) > 1.5 ) continue;

            $path = $dir . basename( $size['file'] );
            if ( ! file_exists( $path ) ) continue;
            $repo_path = self::$sections_image_dir . "{$attachment_id}-" . sanitize_file_name( basename( $size['file'] ) );
            if ( ! isset( $kept_paths[ $repo_path ] ) ) {
                $bytes = file_get_contents( $path );
                if ( $bytes === false ) continue;
                aps_github_batch_put_file( $batch, $repo_path, $bytes );
                $kept_paths[ $repo_path ]    = true;
                $path_to_label[ $repo_path ] = "{$label} (section image)";
            }
            $out[ $w ] = [ 'url' => '/' . substr( $repo_path, strlen( 'public/' ) ), 'w' => $w ];
        }
        ksort( $out );
        return array_values( $out );
    }

    /**
     * Stages deletion of every file under public/sections/ that no page
     * references anymore (replaced or removed images).
     */
    private static function delete_unused_section_images( &$batch, array $kept_paths, array &$path_to_label ) {
        foreach ( array_keys( $batch['existing'] ) as $path ) {
            if ( strpos( $path, self::$sections_image_dir ) !== 0 ) continue;
            if ( isset( $kept_paths[ $path ] ) ) continue;

            $batch['tree_updates'][] = [ 'path' => $path, 'mode' => '100644', 'type' => 'blob', 'sha' => null ];
            $batch['deleted'][]      = $path;
            $path_to_label[ $path ]  = 'Unused section images (removed)';
        }
    }

    public function handle_github_push() {
        check_ajax_referer( 'shop_builder_nonce', 'nonce' );

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( 'Unauthorized' );
        }

        $result = $this->push_all_pages();
        if ( isset( $result['error'] ) ) {
            wp_send_json_error( $result['error'] );
        }
        wp_send_json_success( $result );
    }

    /**
     * Pushes every page's settings (and their images) to the content repo in
     * one commit. Used by the "Push to Live Website" button and by the
     * platform after it applies a new store's branding.
     *
     * @return array [ 'summary', 'updated_labels', 'skipped_labels', 'failed_labels' ] or [ 'error' => message ].
     */
    public function push_all_pages() {
        // Saved "Left" alignments become "Default" before the first publish after the update.
        self::upgrade_default_alignment();
        self::upgrade_margin_sides();
        self::upgrade_cart_title_h1();
        self::upgrade_announcement();
        self::upgrade_shop_templates();
        $options       = get_option( 'shop_builder_options', [] );
        $allowed_pages = self::publishable_pages();


        $has_any_page_data = false;
        foreach ( $allowed_pages as $page_slug ) {
            if ( isset( $options[ $page_slug ] ) ) {
                $has_any_page_data = true;
                break;
            }
        }

        if ( ! $has_any_page_data ) {
            return [ 'error' => 'Nothing to push yet — click Save Draft first, then try again.' ];
        }

        $batch = aps_github_start_batch();
        // Published on the store itself (live within seconds), or to the content repo (a rebuild).
        $live  = is_array( $batch ) && ( $batch['store'] ?? '' ) === 'local';

        if ( ! $batch ) {
            if ( class_exists( 'Qwoo_Site_Content' ) && Qwoo_Site_Content::enabled() ) {
                return [ 'error' => Qwoo_Site_Content::$last_error ?: 'Publishing did not work. Try again in a minute.' ];
            }
            return [ 'error' => 'Failed to push to GitHub: could not reach the repository. '
                    . 'Double-check the GitHub Owner/Repo/Token in Technical Settings.' ];
        }

        // The store's language: the storefront's build reads it (unchanged files are skipped).
        if ( class_exists( 'Qwoo_Store_Language' ) ) {
            aps_github_batch_put_file( $batch, 'public/config/languages.json', Qwoo_Store_Language::config_json() );
        }

        // Maps a staged path back to the human label it belongs to, so the
        // single combined batch result can still be reported per-page.
        $path_to_label = [];
        // Every public/sections/ file referenced by any page in this push.
        $kept_section_images = [];

        // Pages of the main language that follow another language show its sections.
        $main_options = self::with_section_sync( $options, $options, class_exists( 'Qwoo_Store_Language' ) ? Qwoo_Store_Language::get() : 'en' );
        $this->stage_configs( $batch, $main_options, 'public/config/', $path_to_label, $kept_section_images );
        // Extra languages (premium addon): their own folders.
        $this->stage_languages( $batch, $options, $path_to_label, $kept_section_images );

        if ( ! empty( $batch['failed'] ) ) {
            return [ 'error' => 'Failed to push to GitHub: could not upload ' . implode( ', ', $batch['failed'] )
                    . '. Check the PHP error log for details.' ];
        }

        // Only clean up once every page staged successfully, so a partial
        // failure can never delete an image a page still points to.
        self::delete_unused_section_images( $batch, $kept_section_images, $path_to_label );

        $result = aps_github_finish_batch( $batch, 'Update shop config from WP' );

        if ( $result === false ) {
            return [ 'error' => $live
                    ? 'Publishing did not work. Try again in a minute.'
                    : 'Failed to push to GitHub — the commit could not be created. Check the PHP error log for details.' ];
        }

        $to_labels = function ( $paths ) use ( $path_to_label ) {
            $labels = array_map( function ( $p ) use ( $path_to_label ) {
                return $path_to_label[ $p ] ?? $p;
            }, $paths );
            return array_values( array_unique( $labels ) );
        };

        $updated_labels = $result === 'no_changes' ? [] : $to_labels( array_merge( $batch['updated'], $batch['deleted'] ) );
        $skipped_labels = array_values( array_diff(
                $to_labels( array_merge( $batch['skipped'], $result === 'no_changes' ? $batch['updated'] : [] ) ),
                $updated_labels
        ) );

        // The version now on the live site (Versions list shows it).
        self::mark_revision_pushed();
        self::remember_published_pages( $options, '' );
        foreach ( class_exists( 'Qwoo_Store_Language' ) ? Qwoo_Store_Language::live_extra() : [] as $lang ) {
            self::remember_published_pages( self::options_for_language( $options, $lang ), $lang );
        }

        if ( $result === 'no_changes' || ( empty( $updated_labels ) && empty( $skipped_labels ) ) ) {
            return [
                    'summary'        => 'Nothing changed — everything already up to date on GitHub.',
                    'updated_labels' => [],
                    'skipped_labels' => $skipped_labels,
                    'failed_labels'  => [],
                    'live'           => $live,
            ];
        }

        return [
                'summary'        => 'Updated: ' . count( $updated_labels ) . ', Skipped (no changes): ' . count( $skipped_labels ),
                'updated_labels' => $updated_labels,
                'skipped_labels' => $skipped_labels,
                'failed_labels'  => [],
                'live'           => $live,
        ];
    }

    /**
     * Stages one language's config files into the push: the page configs
     * (with menus), and its pages. $dir: 'public/config/' for the main
     * language, 'public/config/{lang}/' for an extra one; $only_keys limits
     * which page configs go there.
     */
    private function stage_configs( &$batch, array $options, $dir, array &$path_to_label, array &$kept_section_images, $only_keys = null, $label_prefix = '' ) {
        $allowed_pages = self::publishable_pages();
        $page_labels   = self::$push_page_labels;

        // Card designs first: blocks that chose one carry its sections (output_blocks()).
        $this->prepare_publish_loops( $batch, $options, $path_to_label, $kept_section_images );

        // The menus (Design → Menus): header.json "menu", footer.json "columns", and all menus in "menus".
        $menus = self::published_menus( $options );
        $options['header']            = is_array( $options['header'] ?? null ) ? $options['header'] : [];
        $options['header']['menu']    = $menus['header'];
        $options['header']['menus']   = $menus['menus'];
        unset( $options['header']['pages'] );

        $options['footer']            = is_array( $options['footer'] ?? null ) ? $options['footer'] : [];
        $options['footer']['columns'] = $menus['footer'];
        $options['footer']['menus']   = $menus['menus'];
        unset( $options['footer']['pages'] );

        // Stage config/menus.json for direct access
        $menus_path = "{$dir}menus.json";
        $menus_json = aps_normalize_json( json_encode( [
            'menus'      => $menus['menus'],
            'menus_list' => $menus['menus_list'],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
        aps_github_batch_put_file( $batch, $menus_path, $menus_json );
        $path_to_label[ $menus_path ] = $label_prefix . 'Menus';

        // checkout.json always goes out: it carries the legal pages the terms checkbox links to.
        $options['checkout'] = is_array( $options['checkout'] ?? null ) ? $options['checkout'] : [];
        // branding.json too: it carries the sign-in settings every form reads (`account`).
        $options['branding'] = is_array( $options['branding'] ?? null ) ? $options['branding'] : [];

        // The shop pages always go out, saying they're templates (an older storefront file
        // without `template` is the old slot shape). shop.json / category.json also carry the
        // product card (or its removal).
        foreach ( self::SHOP_TEMPLATE_PAGES as $page_slug ) {
            $options[ $page_slug ] = is_array( $options[ $page_slug ] ?? null ) ? $options[ $page_slug ] : [ 'sections' => self::default_template_sections( $page_slug ) ];
            $options[ $page_slug ]['template'] = 1;
        }
        // Product archives: one page in the Store builder, shop.json + category.json for the storefront.
        $options = self::compiled_archive_pages( $options );

        foreach ( $allowed_pages as $page_slug ) {
            if ( ! isset( $options[ $page_slug ] ) ) continue;
            if ( $only_keys !== null && ! in_array( $page_slug, $only_keys, true ) ) continue;

            $page_data = $options[ $page_slug ];
            $path      = "{$dir}{$page_slug}.json";
            $label     = $label_prefix . ( $page_labels[ $page_slug ] ?? ucfirst( $page_slug ) );
            $path_to_label[ $path ] = $label;

            if ( $page_slug === 'home' ) {
                $attachment_id = $page_data['hero_image_id'] ?? 0;
                unset( $page_data['hero_image_id'] );

                $attachment_path = $attachment_id ? get_attached_file( $attachment_id ) : '';

                if ( $attachment_path && file_exists( $attachment_path ) ) {
                    $image_folder = 'public/homepage-hero';
                    // Named after the attachment: a new image is a new address, so browsers can keep it for good.
                    $filename     = $attachment_id . '-' . sanitize_file_name( basename( $attachment_path ) );
                    $image_path   = "{$image_folder}/{$filename}";
                    $image_data   = file_get_contents( $attachment_path );

                    if ( $image_data !== false ) {
                        // Scoped to the whole folder: it only ever holds one
                        // hero image, so anything else in there is stale.
                        aps_github_batch_delete_stale_prefix( $batch, $image_folder . '/', $image_path );
                        aps_github_batch_put_file( $batch, $image_path, $image_data );
                        $path_to_label[ $image_path ] = "{$label} (hero image)";

                        $page_data['hero_image']      = wp_get_attachment_url( $attachment_id );
                        // Where the storefront serves its own copy (no need to look for it).
                        $page_data['hero_image_path'] = '/homepage-hero/' . $filename;
                    } else {
                        error_log( 'Qwoo: could not read hero image file, pushing home.json without it.' );
                    }
                } elseif ( $attachment_id ) {
                    error_log( 'Qwoo: hero image attachment missing on disk, pushing home.json without it.' );
                }
            }

            if ( $page_slug === 'branding' ) {
                $image_fields  = [ 'logo_id' => 'logo', 'app_icon_id' => 'app_icon' ];
                $branding_kept = [];

                foreach ( $image_fields as $id_field => $url_field ) {
                    $attachment_id = $page_data[ $id_field ] ?? 0;
                    unset( $page_data[ $id_field ] );
                    if ( empty( $attachment_id ) ) continue;

                    $attachment_path = get_attached_file( $attachment_id );
                    if ( ! $attachment_path || ! file_exists( $attachment_path ) ) {
                        error_log( "Qwoo: {$id_field} attachment missing on disk, skipping." );
                        continue;
                    }

                    $image_folder = 'public/branding';
                    // Named after the attachment: a new image is a new address, so browsers can keep it for good.
                    $filename     = $attachment_id . '-' . sanitize_file_name( basename( $attachment_path ) );
                    $image_path   = "{$image_folder}/{$filename}";
                    $image_data   = file_get_contents( $attachment_path );

                    if ( $image_data === false ) {
                        error_log( "Qwoo: could not read {$id_field} file, skipping." );
                        continue;
                    }

                    aps_github_batch_put_file( $batch, $image_path, $image_data );
                    $branding_kept[ $image_path ] = true;

                    $field_label = $url_field === 'app_icon' ? 'app icon' : $url_field;
                    $path_to_label[ $image_path ] = "{$label} ({$field_label})";

                    $page_data[ $url_field ]           = wp_get_attachment_url( $attachment_id );
                    $page_data[ $url_field . '_path' ] = '/branding/' . $filename;
                    // The logo's WebP file (Qwoo_Webp), kept in the folder with it.
                    if ( $url_field === 'logo' && class_exists( 'Qwoo_Webp' ) ) {
                        $page_data = Qwoo_Webp::branding_logo( $batch, $page_data, $branding_kept, $path_to_label );
                    }

                    // The logo's own size: the header gives it width/height so nothing jumps while it loads
                    // (SVGs too, see Qwoo_Media_Support).
                    if ( $url_field === 'logo' ) {
                        $src = wp_get_attachment_image_src( $attachment_id, 'full' );
                        if ( $src && (int) $src[1] > 0 && (int) $src[2] > 0 ) {
                            $page_data['logo_width']  = (int) $src[1];
                            $page_data['logo_height'] = (int) $src[2];
                        }
                    }
                }

                // Signing in, for every Sign In / Sign Up form and the Account widget (public values only).
                $page_data['account'] = Qwoo_Account_Signup::published();

                // Brand fonts: their files, served by the storefront itself.
                $fonts = Qwoo_Brand_Fonts::stage( $batch, (array) ( $page_data['fonts'] ?? [] ), $path_to_label, $label );
                unset( $page_data['fonts'] );
                if ( $fonts ) {
                    $page_data['fonts'] = $fonts;
                }

                // Logo and app icon share the folder: anything else in it was replaced or removed.
                foreach ( array_keys( $batch['existing'] ) as $old ) {
                    if ( strpos( $old, 'public/branding/' ) === 0 && ! isset( $branding_kept[ $old ] ) ) {
                        $batch['tree_updates'][] = [ 'path' => $old, 'mode' => '100644', 'type' => 'blob', 'sha' => null ];
                        $batch['deleted'][]      = $old;
                    }
                }
            }

            if ( isset( $page_data['sections'] ) ) {
                $resolver = $this->github_image_resolver( $batch, $label, $path_to_label, $kept_section_images );
                $page_data['sections'] = self::output_sections( (array) $page_data['sections'], $resolver );
            }
            if ( isset( $page_data['layouts'] ) ) {
                $resolver = $this->github_image_resolver( $batch, $label, $path_to_label, $kept_section_images );
                $page_data['layouts'] = self::published_layouts( (array) $page_data['layouts'], $resolver );
            }
            if ( $page_slug === 'shop' || $page_slug === 'category' ) {
                // The product card for these pages (Store builder → Card designs).
                unset( $page_data['product_card'] );
                $card = self::published_shop_card( $options );
                if ( $card !== null ) $page_data['product_card'] = $card;
            }
            if ( $page_slug === 'pwa' && is_array( $page_data ) ) {
                // The installed app's description and bar colour: the store's tagline and main colour when the
                // owner set none (run 5, 2026-11-29: the build's "Headless WooCommerce PWA" showed).
                if ( trim( (string) ( $page_data['description'] ?? '' ) ) === '' ) {
                    $tagline = trim( wp_strip_all_tags( (string) get_bloginfo( 'description' ) ) );
                    if ( $tagline !== '' ) $page_data['description'] = $tagline;
                }
                if ( trim( (string) ( $page_data['theme_color'] ?? '' ) ) === '' ) {
                    $page_data['theme_color'] = (string) ( self::get_global_colors()['secondary'] ?? '' );
                }
            }
            if ( $page_slug === 'checkout' ) {
                // The terms and privacy pages the checkbox links to (only published ones).
                $page_data += [ 'require_terms' => true, 'allow_signup' => true ];
                $page_data['legal'] = self::legal_page_paths( $options );
                $page_data['marketing_optin'] = Qwoo_Email_Marketing::checkout_optin();
            }

            $content = aps_normalize_json( json_encode( $page_data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
            aps_github_batch_put_file( $batch, $path, $content );
        }

        $this->stage_custom_pages( $batch, $options, $path_to_label, $kept_section_images, $dir );
        $this->stage_popups( $batch, $options, $dir, $path_to_label, $kept_section_images );
    }
}
