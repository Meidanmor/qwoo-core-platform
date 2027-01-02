<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * All constants shared across the Shop Builder trait files. Split out into
 * its own base class (rather than a trait) because class constants can only
 * live on a class/interface on the PHP versions this plugin targets — every
 * other Shop Builder file is a trait that gets `use`'d onto
 * Shop_Settings_Builder, which extends this class so `self::WHATEVER`
 * resolves the same way everywhere.
 *
 * Nothing in here should ever need WordPress functions at load time — it's
 * pure data. See class-shop-settings-builder.php for the require order.
 *
 * ---------------------------------------------------------------------
 * SCHEMA V3 — one field schema drives everything
 * ---------------------------------------------------------------------
 * A page's `sections[]` is a list of styled containers; each container
 * holds an ordered `blocks[]` of typed content atoms (BLOCK_SCHEMA) and a
 * `section` block is itself a nested container. That part is unchanged
 * from v2.
 *
 * What v3 changes is that every field — container style, block content,
 * block style, repeater items — is described ONCE, in the field-spec
 * format below, and that single description drives:
 *   - the wp-admin builder UI (localized to JS, rendered by sb-builder-fields.js),
 *   - server-side sanitizing (sanitize_fields() in trait-sb-sanitizers.php),
 *   - the public JSON output (output_fields(): image IDs -> {url,width,height},
 *     responsive values fully resolved, private fields stripped).
 * So adding a field is a one-line change here plus reading it in the Vue
 * component — no PHP template, JS template, or sanitizer case to keep in sync.
 *
 * Field spec keys:
 *   type        text | textarea | rich_text | html | url | email | number |
 *               length | color | select | toggle | image | products |
 *               categories | icon | sides | devices | anchor | hidden | repeater
 *   label       Admin label.
 *   tab         Which tab of the row it appears on (content / style / layout / advanced).
 *   group       Optional sub-heading inside the tab.
 *   default     Default value (for a responsive field: the desktop value, or
 *               a full [desktop, tablet, mobile] array).
 *   responsive  true = value is [desktop, tablet, mobile]. An empty tablet/
 *               mobile value means "inherit from the next larger device".
 *   options     select: [value => label]
 *   min/max     number bounds
 *   show_if     [sibling_field => value | [values]] — only shown (and only
 *               meaningful) when the sibling matches.
 *   hide_if     [sibling_field => value | [values]] — hidden when the sibling matches.
 *   accept      image: 'svg' = SVG files only (other images are refused).
 *   private     Never leaves WordPress (stripped from preview + GitHub JSON).
 *   fields      repeater: item field specs
 *   max_items   repeater: cap
 *   require     repeater: an item missing this field is dropped on save
 *   title_field repeater: which item field labels the collapsed item row
 */
abstract class Shop_Builder_Constants {

    const SCHEMA_VERSION = 3;

    /** Post type storing Form block submissions (see trait-sb-forms.php). */
    const FORM_ENTRY_POST_TYPE = 'qwoo_form_entry';

    /** Device keys for responsive values, largest first (inheritance order). */
    const DEVICES = [ 'desktop', 'tablet', 'mobile' ];

    /**
     * Breakpoints, mirrored in the frontend CSS (src/css/app.css):
     * desktop >= 1024px, tablet 768–1023px, mobile <= 767px.
     */
    const BREAKPOINTS = [ 'tablet_max' => 1023, 'mobile_max' => 767 ];

    /**
     * Site-wide color palette, editable on the Branding tab. Any color field
     * anywhere in Shop Builder can store "global:{key}" instead of a literal
     * hex value — the frontend maps it to the matching CSS var at render
     * time, so changing a global color updates every section instantly.
     */
    const GLOBAL_COLOR_KEYS = [
            'primary'   => [ 'label' => 'Primary',   'var' => '--q-primary' ],
            'secondary' => [ 'label' => 'Secondary', 'var' => '--q-secondary' ],
            'accent'    => [ 'label' => 'Accent',    'var' => '--q-accent' ],
            'text'      => [ 'label' => 'Text',      'var' => '--q-text' ],
    ];

    /* ------------------------------------------------------------------
       Shared option lists
       ------------------------------------------------------------------ */

    /**
     * 'default' follows the page's language: the start of the line (left in
     * English, right in Hebrew). Left and right are always that side.
     */
    const ALIGN_OPTIONS = [ 'default' => 'Default', 'left' => 'Left', 'center' => 'Center', 'right' => 'Right' ];

    // Shown under cart buttons' text: what products with no price get is a store setting, not the block's.
    const ZERO_PRICE_LINK = [ 'href' => '#/products/settings', 'label' => 'Products with no price: choose what they show instead (Products → Product settings)' ];
    const BACK_FORM_LINK  = [ 'href' => '#/notifications/settings', 'label' => 'Turn the form on or off (Notifications → Settings)' ];

    const FLEX_DIRECTION_OPTIONS = [
            'column'         => 'Vertical (stacked)',
            'row'            => 'Horizontal (side by side)',
            'column-reverse' => 'Vertical, reversed',
            'row-reverse'    => 'Horizontal, reversed',
    ];

    const JUSTIFY_OPTIONS = [
            'flex-start'    => 'Start',
            'center'        => 'Center',
            'flex-end'      => 'End',
            'space-between' => 'Space between',
            'space-around'  => 'Space around',
            'space-evenly'  => 'Space evenly',
    ];

    const ALIGN_ITEMS_OPTIONS = [
            'stretch'    => 'Stretch',
            'flex-start' => 'Start',
            'center'     => 'Center',
            'flex-end'   => 'End',
    ];

    const FONT_WEIGHT_OPTIONS = [
            ''    => 'Default',
            '300' => 'Light (300)',
            '400' => 'Regular (400)',
            '500' => 'Medium (500)',
            '600' => 'Semi-bold (600)',
            '700' => 'Bold (700)',
            '800' => 'Extra-bold (800)',
    ];

    const BG_POSITION_OPTIONS = [
            'center center' => 'Center',
            'center top'    => 'Top',
            'center bottom' => 'Bottom',
            'left center'   => 'Left',
            'right center'  => 'Right',
            'left top'      => 'Top left',
            'right top'     => 'Top right',
            'left bottom'   => 'Bottom left',
            'right bottom'  => 'Bottom right',
            'custom'        => 'Custom',
    ];

    /**
     * Padding presets per device (px, vertical — horizontal is always the
     * 16px page gutter). Shown in the admin labels; the actual values live in
     * the frontend CSS (.sb-pad-*) and must match these.
     */
    const SECTION_PADDING_PRESETS = [
            'small'  => [ 'desktop' => 90,  'tablet' => 60,  'mobile' => 24 ],
            'medium' => [ 'desktop' => 120, 'tablet' => 80,  'mobile' => 48 ],
            'large'  => [ 'desktop' => 150, 'tablet' => 110, 'mobile' => 80 ],
    ];

    /**
     * Product tags on an image ("shop the look"): the owner places products on
     * the photo; the storefront shows an animated dot there that opens the
     * product's name and price (ProductTags.vue). `image_field` /
     * `mobile_image_field` name the sibling image fields the dashboard shows
     * for placing them. Values: sanitize_product_tags().
     */
    const PRODUCT_TAGS_FIELD = [ 'type' => 'product_tags', 'label' => 'Product Tags', 'max_items' => 6,
            'help' => 'Point at products in the photo: shoppers see a small dot that opens the product\'s name and price.' ];

    /**
     * Background fields shared by containers (SECTION_STYLE_FIELDS) and
     * every block (BLOCK_COMMON_FIELDS). Rendered by buildBackground() in
     * the frontend's useSectionStyle.js.
     *
     * Video backgrounds play muted and looped behind the content; the
     * poster image shows while the video loads, for visitors who prefer
     * reduced motion, and (optionally) on phones instead of the video.
     * Uploaded videos stay on WordPress (see github_image_resolver()).
     */
    const BACKGROUND_FIELDS = [
            'bg_type' => [ 'type' => 'select', 'label' => 'Background', 'tab' => 'style', 'group' => 'Background',
                    'options' => [ 'none' => 'None', 'color' => 'Color', 'gradient' => 'Gradient', 'image' => 'Image', 'slideshow' => 'Slideshow (several images)', 'video' => 'Video' ], 'default' => 'none' ],
            'bg_color' => [ 'type' => 'color', 'label' => 'Background Color', 'tab' => 'style', 'group' => 'Background', 'responsive' => true, 'screens' => true, 'show_if' => [ 'bg_type' => 'color' ] ],
            'bg_gradient_color1' => [ 'type' => 'color', 'label' => 'Gradient Start', 'tab' => 'style', 'group' => 'Background', 'responsive' => true, 'screens' => true, 'show_if' => [ 'bg_type' => 'gradient' ] ],
            'bg_gradient_color2' => [ 'type' => 'color', 'label' => 'Gradient End', 'tab' => 'style', 'group' => 'Background', 'responsive' => true, 'screens' => true, 'show_if' => [ 'bg_type' => 'gradient' ] ],
            'bg_gradient_angle' => [ 'type' => 'number', 'label' => 'Gradient Angle (°)', 'tab' => 'style', 'group' => 'Background', 'responsive' => true, 'screens' => true, 'min' => 0, 'max' => 360, 'default' => 180,
                    'show_if' => [ 'bg_type' => 'gradient' ] ],
            'bg_image' => [ 'type' => 'image', 'label' => 'Background Image', 'tab' => 'style', 'group' => 'Background', 'responsive' => true, 'show_if' => [ 'bg_type' => 'image' ],
                    'help' => 'Pick another image for tablets or phones, or leave it empty to use the bigger screen\'s image.' ],
            'bg_tags' => self::PRODUCT_TAGS_FIELD + [ 'tab' => 'style', 'group' => 'Background', 'image_field' => 'bg_image', 'show_if' => [ 'bg_type' => 'image' ] ],
            // Slideshow: images that change by themselves behind the content (SectionBgSlides.vue).
            'bg_slides' => [ 'type' => 'repeater', 'label' => 'Slideshow Images', 'tab' => 'style', 'group' => 'Background', 'max_items' => 8,
                    'require' => 'image', 'item_label' => 'Image', 'add_label' => '+ Add Image', 'show_if' => [ 'bg_type' => 'slideshow' ],
                    'fields' => [
                            'image'        => [ 'type' => 'image', 'label' => 'Image' ],
                            'mobile_image' => [ 'type' => 'image', 'label' => 'Phone Image (optional)' ],
                            'tags'         => self::PRODUCT_TAGS_FIELD + [ 'image_field' => 'image', 'mobile_image_field' => 'mobile_image' ],
                    ] ],
            'bg_slide_seconds' => [ 'type' => 'number', 'label' => 'Seconds Per Image', 'tab' => 'style', 'group' => 'Background', 'min' => 2, 'max' => 30, 'default' => 6,
                    'show_if' => [ 'bg_type' => 'slideshow' ] ],
            'bg_slide_effect' => [ 'type' => 'select', 'label' => 'Change Effect', 'tab' => 'style', 'group' => 'Background', 'default' => 'zoom',
                    'options' => [ 'fade' => 'Fade', 'zoom' => 'Fade with a slow zoom' ], 'show_if' => [ 'bg_type' => 'slideshow' ] ],
            'bg_slide_counter' => [ 'type' => 'toggle', 'label' => 'Show a counter (01 / 03) and a progress line', 'tab' => 'style', 'group' => 'Background',
                    'show_if' => [ 'bg_type' => 'slideshow' ] ],
            'bg_slide_arrows' => [ 'type' => 'toggle', 'label' => 'Show arrows to change the image', 'tab' => 'style', 'group' => 'Background',
                    'show_if' => [ 'bg_type' => 'slideshow' ] ],
            'bg_slide_controls_side' => [ 'type' => 'select', 'label' => 'Counter and Arrows Position', 'tab' => 'style', 'group' => 'Background', 'default' => 'right',
                    'options' => [ 'right' => 'Bottom right', 'left' => 'Bottom left' ], 'show_if' => [ 'bg_type' => 'slideshow' ] ],
            'bg_video_source' => [ 'type' => 'select', 'label' => 'Video Source', 'tab' => 'style', 'group' => 'Background', 'show_if' => [ 'bg_type' => 'video' ],
                    'options' => [ 'upload' => 'Upload (media library)', 'youtube' => 'YouTube', 'vimeo' => 'Vimeo' ], 'default' => 'upload' ],
            'bg_video' => [ 'type' => 'video', 'label' => 'Background Video', 'tab' => 'style', 'group' => 'Background',
                    'show_if' => [ 'bg_type' => 'video', 'bg_video_source' => 'upload' ],
                    'help' => 'A short, compressed MP4 (a few MB) works best. It plays muted and loops.' ],
            'bg_video_link' => [ 'type' => 'url', 'label' => 'Video Link', 'tab' => 'style', 'group' => 'Background',
                    'show_if' => [ 'bg_type' => 'video', 'bg_video_source' => [ 'youtube', 'vimeo' ] ],
                    'placeholder' => 'https://www.youtube.com/watch?v=…',
                    'url_hosts' => [ 'field' => 'bg_video_source', 'map' => [ 'youtube' => 'youtube', 'vimeo' => 'vimeo' ] ],
                    'help' => 'Plays muted, looped and without controls. Uploads look cleanest — YouTube may briefly show its title when the video starts.' ],
            'bg_video_poster' => [ 'type' => 'image', 'label' => 'Poster Image', 'tab' => 'style', 'group' => 'Background', 'show_if' => [ 'bg_type' => 'video' ],
                    'help' => 'Shown while the video loads, and to visitors who turned off animations.' ],
            'bg_video_mobile_poster' => [ 'type' => 'toggle', 'label' => 'Show the poster instead of the video on mobile (saves data)', 'tab' => 'style', 'group' => 'Background',
                    'show_if' => [ 'bg_type' => 'video' ] ],
            // An upright film for phones (2026-12-30): the wide one loses most of its sides there.
            'bg_video_phone' => [ 'type' => 'video', 'label' => 'Another Video For Phones', 'tab' => 'style', 'group' => 'Background',
                    'show_if' => [ 'bg_type' => 'video', 'bg_video_source' => 'upload' ],
                    'help' => 'Optional: an upright version (9:16) for phones.' ],
            'bg_video_phone_poster' => [ 'type' => 'image', 'label' => 'Poster Image For Phones', 'tab' => 'style', 'group' => 'Background', 'show_if' => [ 'bg_type' => 'video', 'bg_video_source' => 'upload' ],
                    'help' => 'The first picture of the phone video.' ],
            'bg_image_size' => [ 'type' => 'select', 'label' => 'Image Size', 'tab' => 'style', 'group' => 'Background', 'responsive' => true,
                    'options' => [ 'cover' => 'Cover', 'contain' => 'Contain', 'auto' => 'Original size' ], 'default' => 'cover', 'show_if' => [ 'bg_type' => 'image' ] ],
            'bg_image_position' => [ 'type' => 'select', 'label' => 'Image / Video Position', 'tab' => 'style', 'group' => 'Background', 'responsive' => true,
                    'options' => self::BG_POSITION_OPTIONS, 'default' => 'center center', 'show_if' => [ 'bg_type' => [ 'image', 'slideshow', 'video' ] ] ],
            'bg_pos_x' => [ 'type' => 'length', 'label' => 'Horizontal Position', 'tab' => 'style', 'group' => 'Background', 'responsive' => true, 'allow_negative' => true,
                    'placeholder' => 'e.g. 30% or 120px', 'show_if' => [ 'bg_type' => [ 'image', 'slideshow', 'video' ], 'bg_image_position' => 'custom' ],
                    'help' => 'From the left edge. 0% = left, 50% = center, 100% = right.' ],
            'bg_pos_y' => [ 'type' => 'length', 'label' => 'Vertical Position', 'tab' => 'style', 'group' => 'Background', 'responsive' => true, 'allow_negative' => true,
                    'placeholder' => 'e.g. 70% or 40px', 'show_if' => [ 'bg_type' => [ 'image', 'slideshow', 'video' ], 'bg_image_position' => 'custom' ],
                    'help' => 'From the top edge. 0% = top, 50% = center, 100% = bottom.' ],
            'bg_fixed' => [ 'type' => 'toggle', 'label' => 'Fixed (parallax) on desktop', 'tab' => 'style', 'group' => 'Background', 'show_if' => [ 'bg_type' => 'image' ] ],
            'bg_overlay_color' => [ 'type' => 'color', 'label' => 'Overlay Color', 'tab' => 'style', 'group' => 'Background', 'responsive' => true, 'screens' => true, 'show_if' => [ 'bg_type' => [ 'image', 'slideshow', 'video' ] ] ],
            'bg_overlay_opacity' => [ 'type' => 'number', 'label' => 'Overlay Opacity (%)', 'tab' => 'style', 'group' => 'Background', 'responsive' => true, 'screens' => true, 'min' => 0, 'max' => 100, 'default' => 50,
                    'show_if' => [ 'bg_type' => [ 'image', 'slideshow', 'video' ] ] ],
    ];

    /* ------------------------------------------------------------------
       Loop templates (trait-sb-loops.php): the owner's own card designs
       for products, categories, blog posts and reviews, built from
       sections with that kind's blocks (pages 'loop_{type}').
       ------------------------------------------------------------------ */
    const LOOP_TYPES = [
            'product'  => 'Products',
            'category' => 'Categories',
            'post'     => 'Blog posts',
            'review'   => 'Reviews',
    ];
    const MAX_LOOPS = 30;

    /** Popups a store can hold (trait-sb-popups.php). */
    const MAX_POPUPS = 20;

    /**
     * A popup's settings (Store builder → Popups), shown in groups in the dashboard.
     * Type 'targets' = kinds of pages (CHROME_TARGETS) and own page ids; 'date' = YYYY-MM-DD.
     */
    const POPUP_SETTINGS_FIELDS = [
            'trigger' => [ 'type' => 'select', 'label' => 'Opens', 'group' => 'When it opens', 'default' => 'manual',
                    'options' => [ 'manual' => 'Only when a button or link opens it', 'load' => 'As the page opens', 'delay' => 'After some seconds',
                            'scroll' => 'After scrolling part of the page', 'exit' => 'When the visitor is about to leave (computers)', 'pages' => 'After visiting a few pages' ],
                    'help' => 'Any link can open a popup: choose "Open a popup" in its link field. At most one popup opens by itself on each page.' ],
            'delay'  => [ 'type' => 'number', 'label' => 'Seconds', 'group' => 'When it opens', 'min' => 1, 'max' => 120, 'default' => 5, 'show_if' => [ 'trigger' => 'delay' ] ],
            'scroll' => [ 'type' => 'number', 'label' => 'Scrolled (%)', 'group' => 'When it opens', 'min' => 5, 'max' => 100, 'default' => 50, 'show_if' => [ 'trigger' => 'scroll' ] ],
            'pages'  => [ 'type' => 'number', 'label' => 'Pages Visited', 'group' => 'When it opens', 'min' => 2, 'max' => 20, 'default' => 3, 'show_if' => [ 'trigger' => 'pages' ] ],

            'where'   => [ 'type' => 'select', 'label' => 'Show On', 'group' => 'Where', 'default' => 'all',
                    'options' => [ 'all' => 'Every page', 'chosen' => 'Chosen pages' ], 'show_if' => [ 'trigger' => [ 'load', 'delay', 'scroll', 'exit', 'pages' ] ] ],
            'targets' => [ 'type' => 'targets', 'label' => 'Pages', 'group' => 'Where', 'show_if' => [ 'where' => 'chosen', 'trigger' => [ 'load', 'delay', 'scroll', 'exit', 'pages' ] ] ],
            'exclude' => [ 'type' => 'targets', 'label' => 'Never On', 'group' => 'Where', 'show_if' => [ 'trigger' => [ 'load', 'delay', 'scroll', 'exit', 'pages' ] ],
                    'help' => 'E.g. never on the checkout.' ],

            'audience' => [ 'type' => 'select', 'label' => 'Show To', 'group' => 'Who', 'default' => 'all',
                    'options' => [ 'all' => 'Everyone', 'guests' => 'Visitors who aren\'t signed in', 'customers' => 'Signed-in customers', 'saved' => 'People in an audience', 'not_saved' => 'Everyone except an audience' ] ],
            'audience_id' => [ 'type' => 'audience', 'label' => 'Audience', 'group' => 'Who', 'default' => '',
                    'show_if' => [ 'audience' => [ 'saved', 'not_saved' ] ],
                    'help' => 'Marketing → Audiences. Only visitors who allowed Analytics cookies can be in an audience.' ],
            'hide_on'  => [ 'type' => 'devices', 'label' => 'Not On', 'group' => 'Who' ],
            'frequency' => [ 'type' => 'select', 'label' => 'How Often', 'group' => 'How often', 'default' => 'session',
                    'options' => [ 'always' => 'Every time', 'session' => 'Once per visit', 'days' => 'Once every few days', 'once' => 'Once, then never again' ],
                    'show_if' => [ 'trigger' => [ 'load', 'delay', 'scroll', 'exit', 'pages' ] ] ],
            'days'       => [ 'type' => 'number', 'label' => 'Days', 'group' => 'How often', 'min' => 1, 'max' => 365, 'default' => 7, 'show_if' => [ 'frequency' => 'days' ] ],
            'start_date' => [ 'type' => 'date', 'label' => 'From', 'group' => 'How often', 'help' => 'Empty: from now on.' ],
            'end_date'   => [ 'type' => 'date', 'label' => 'Until', 'group' => 'How often', 'help' => 'Empty: no end. The popup stops showing after this day.' ],

            'position'    => [ 'type' => 'select', 'label' => 'Position', 'group' => 'Look', 'default' => 'center',
                    'options' => [ 'center' => 'Middle of the screen', 'top' => 'Top', 'bottom' => 'Bottom', 'left' => 'Left side', 'right' => 'Right side' ] ],
            'full_screen' => [ 'type' => 'toggle', 'label' => 'Cover the whole screen', 'group' => 'Look' ],
            'width'       => [ 'type' => 'length', 'label' => 'Width', 'group' => 'Look', 'responsive' => true, 'placeholder' => '560px' ],
            'max_width'   => [ 'type' => 'length', 'label' => 'Max Width', 'group' => 'Look', 'responsive' => true, 'placeholder' => '100%', 'help' => 'The popup never gets wider than this, e.g. 90vw on phones.' ],
            'radius'      => [ 'type' => 'length', 'label' => 'Corner Radius', 'group' => 'Look', 'placeholder' => '16px' ],
            'bg'          => [ 'type' => 'color', 'label' => 'Background', 'group' => 'Look' ],
            'backdrop'    => [ 'type' => 'select', 'label' => 'Behind the Popup', 'group' => 'Look', 'default' => 'dim',
                    'options' => [ 'dim' => 'Dim the page', 'none' => 'Nothing: the page stays usable' ] ],
            'backdrop_color' => [ 'type' => 'color', 'label' => 'Dim Color', 'group' => 'Look', 'show_if' => [ 'backdrop' => 'dim' ] ],
            'animation'   => [ 'type' => 'select', 'label' => 'Animation', 'group' => 'Look', 'default' => 'auto',
                    'options' => [ 'auto' => 'Fits the position', 'fade' => 'Fade', 'scale' => 'Grow', 'slide' => 'Slide in', 'none' => 'None' ] ],
            'show_close'    => [ 'type' => 'toggle', 'label' => 'Show a close button', 'group' => 'Closing', 'default' => true ],
            'close_color'   => [ 'type' => 'color', 'label' => 'Close Button Color', 'group' => 'Closing', 'show_if' => [ 'show_close' => true ] ],
            'close_outside' => [ 'type' => 'toggle', 'label' => 'Close when clicking outside it', 'group' => 'Closing', 'default' => true ],
            'close_esc'     => [ 'type' => 'toggle', 'label' => 'Close with the Esc key', 'group' => 'Closing', 'default' => true ],
    ];

    /** Text-style parts for a card's texts. */
    const LOOP_TEXT_PARTS = [ 'font', 'size', 'weight', 'line_height', 'color', 'spacing', 'case' ];

    /** Shared by the card blocks that show a text (name, summary, date…). */
    const LOOP_TEXT_FIELDS = [
            'tag' => [ 'type' => 'select', 'label' => 'HTML Tag', 'tab' => 'content', 'default' => 'p',
                    'options' => [ 'h2' => 'Heading 2', 'h3' => 'Heading 3', 'h4' => 'Heading 4', 'p' => 'Paragraph', 'div' => 'Plain' ],
                    'help' => 'For search engines and screen readers; the look comes from the Style tab.' ],
            'max_lines' => [ 'type' => 'number', 'label' => 'Cut after this many lines', 'tab' => 'content', 'min' => 0, 'max' => 6, 'default' => 0,
                    'help' => '0 shows all of it.' ],
            'align' => [ 'type' => 'select', 'label' => 'Alignment', 'tab' => 'style', 'group' => 'Layout', 'responsive' => true, 'default' => 'default', 'options' => self::ALIGN_OPTIONS ],
    ];

    /** Stars (a product's rating, a review's stars). */
    const LOOP_STARS_FIELDS = [
            'star_color' => [ 'type' => 'color', 'label' => 'Star Color', 'tab' => 'style', 'group' => 'Stars' ],
            'star_size' => [ 'type' => 'length', 'label' => 'Star Size', 'tab' => 'style', 'group' => 'Stars', 'responsive' => true, 'placeholder' => 'e.g. 14px' ],
            'align' => [ 'type' => 'select', 'label' => 'Alignment', 'tab' => 'style', 'group' => 'Stars', 'responsive' => true, 'default' => 'default', 'options' => self::ALIGN_OPTIONS ],
    ];

    /** The image of a product, category or post card. */
    const LOOP_IMAGE_FIELDS = [
            'display' => [ 'type' => 'select', 'label' => 'Show the Image', 'tab' => 'content', 'default' => 'inline',
                    'options' => [ 'inline' => 'In the card', 'background' => 'Behind the whole card' ],
                    'help' => '"Behind the whole card" puts the other blocks over the image (e.g. a name at the bottom).' ],
            'aspect_ratio' => [ 'type' => 'select', 'label' => 'Shape', 'tab' => 'style', 'group' => 'Image', 'responsive' => true, 'default' => '1/1',
                    'options' => [ 'auto' => 'Original', '1/1' => 'Square (1:1)', '4/5' => 'Portrait (4:5)', '3/4' => 'Portrait (3:4)', '2/3' => 'Portrait (2:3)',
                            '4/3' => 'Landscape (4:3)', '3/2' => 'Landscape (3:2)', '16/9' => 'Wide (16:9)', 'fill' => 'Fill the card\'s height' ],
                    'help' => 'With "Behind the whole card" this is the card\'s shape. "Fill the card\'s height" stretches the image when the card is taller than its content.' ],
            'image_height' => [ 'type' => 'length', 'label' => 'Fixed Height', 'tab' => 'style', 'group' => 'Image', 'responsive' => true,
                    'placeholder' => 'e.g. 320px', 'help' => 'Takes the place of the shape.' ],
            'object_fit' => [ 'type' => 'select', 'label' => 'Fit', 'tab' => 'style', 'group' => 'Image', 'default' => 'cover',
                    'options' => [ 'cover' => 'Cover (crop to fill)', 'contain' => 'Contain (show the whole image)' ] ],
            'image_radius' => [ 'type' => 'length', 'label' => 'Corner Radius', 'tab' => 'style', 'group' => 'Image', 'responsive' => true, 'placeholder' => 'e.g. 8px' ],
            'image_border' => [ 'type' => 'length', 'label' => 'Border Width', 'tab' => 'style', 'group' => 'Image', 'placeholder' => 'e.g. 1px' ],
            'image_border_color' => [ 'type' => 'color', 'label' => 'Border Color', 'tab' => 'style', 'group' => 'Image' ],
            'hover_effect' => [ 'type' => 'select', 'label' => 'When the Mouse Is Over the Card', 'tab' => 'style', 'group' => 'Image', 'default' => 'none',
                    'options' => [ 'none' => 'Nothing', 'zoom' => 'Zoom in', 'darken' => 'Darken', 'swap' => 'Show the second photo (products)' ] ],
            'overlay_color' => [ 'type' => 'color', 'label' => 'Shade Color', 'tab' => 'style', 'group' => 'Shade' ],
            'overlay_style' => [ 'type' => 'select', 'label' => 'Shade', 'tab' => 'style', 'group' => 'Shade', 'default' => 'none',
                    'options' => [ 'none' => 'None', 'full' => 'Even', 'bottom' => 'Darker at the bottom', 'top' => 'Darker at the top' ],
                    'help' => 'Helps text over the image stand out.' ],
            'overlay_opacity' => [ 'type' => 'number', 'label' => 'Shade Strength (%)', 'tab' => 'style', 'group' => 'Shade', 'min' => 0, 'max' => 100, 'default' => 40,
                    'show_if' => [ 'overlay_style' => [ 'full', 'bottom', 'top' ] ] ],
    ];

    /**
     * A border, shared by containers and every block: a width per side (only
     * the bottom for a line under the box), a style and a colour. Rendered by
     * setBorderVars() in the frontend's useSectionStyle.js.
     */
    const BORDER_FIELDS = [
            'border_width' => [ 'type' => 'sides', 'label' => 'Border Width', 'tab' => 'style', 'group' => 'Border', 'responsive' => true,
                    'help' => 'Each side on its own, e.g. 1px. Only the bottom draws a line under the box.' ],
            'border_style' => [ 'type' => 'select', 'label' => 'Border Style', 'tab' => 'style', 'group' => 'Border', 'default' => 'solid',
                    'options' => [ 'solid' => 'Solid', 'dashed' => 'Dashed', 'dotted' => 'Dotted', 'double' => 'Double' ] ],
            'border_color' => [ 'type' => 'color', 'label' => 'Border Color', 'tab' => 'style', 'group' => 'Border', 'responsive' => true, 'screens' => true ],
    ];

    /**
     * Box shadow, full control, shared by containers and every block.
     * Rendered by buildShadow() in the frontend's useSectionStyle.js.
     */
    const SHADOW_FIELDS = [
            'shadow' => [ 'type' => 'toggle', 'label' => 'Add a shadow', 'tab' => 'style', 'group' => 'Shadow', 'responsive' => true, 'screens' => true ],
            'shadow_x' => [ 'type' => 'length', 'label' => 'Horizontal Offset', 'tab' => 'style', 'group' => 'Shadow', 'responsive' => true, 'screens' => true, 'allow_negative' => true,
                    'default' => '0px', 'show_if' => [ 'shadow' => true ] ],
            'shadow_y' => [ 'type' => 'length', 'label' => 'Vertical Offset', 'tab' => 'style', 'group' => 'Shadow', 'responsive' => true, 'screens' => true, 'allow_negative' => true,
                    'default' => '8px', 'show_if' => [ 'shadow' => true ] ],
            'shadow_blur' => [ 'type' => 'length', 'label' => 'Blur', 'tab' => 'style', 'group' => 'Shadow', 'responsive' => true, 'screens' => true,
                    'default' => '24px', 'show_if' => [ 'shadow' => true ] ],
            'shadow_spread' => [ 'type' => 'length', 'label' => 'Spread', 'tab' => 'style', 'group' => 'Shadow', 'responsive' => true, 'screens' => true, 'allow_negative' => true,
                    'default' => '0px', 'show_if' => [ 'shadow' => true ] ],
            'shadow_color' => [ 'type' => 'color', 'label' => 'Shadow Color', 'tab' => 'style', 'group' => 'Shadow', 'responsive' => true, 'screens' => true,
                    'default' => '#0000001f', 'show_if' => [ 'shadow' => true ],
                    'help' => 'Pick a colour with some transparency for a soft shadow.' ],
            'shadow_inset' => [ 'type' => 'toggle', 'label' => 'Inside the box (inset)', 'tab' => 'style', 'group' => 'Shadow', 'responsive' => true, 'screens' => true, 'show_if' => [ 'shadow' => true ] ],
    ];

    /** Entrance animations of sections and blocks (aura src/utils/entrance.js, app.css). */
    const ENTRANCE_OPTIONS = [
            'none' => 'None', 'fade_up' => 'Fade in and rise', 'fade' => 'Fade in', 'zoom_in' => 'Grow in', 'reveal' => 'Reveal from the bottom',
            'slide_start' => 'Slide in from the start side', 'slide_end' => 'Slide in from the end side', 'blur_in' => 'Come into focus',
            'flip' => 'Flip up', 'words' => 'Words one by one (headings; other blocks fade in)',
            // Follows the scroll both ways (2026-12-23, aura entrance.js + scroll-scene.js): no delay of its own.
            'light_up' => 'Words light up as you scroll (headings and text)',
    ];

    /**
     * Scroll scenes (2026-11-22, plans/scroll-scenes.md): a top-level section that stays on screen while the
     * page scrolls, and either moves its row sideways or plays a story with its blocks. Only top-level
     * sections (`top_only`; the dashboard leaves it out of nested ones, aura ignores it there). Rendered by
     * aura's SectionTemplate + src/utils/scroll-scene.js (sticky pin, own engine, no animation library).
     * Visitors who turned animations off, and phones set to "A normal section", get the normal section.
     */
    const SCENE_FIELDS = [
            'scene_mode' => [ 'type' => 'select', 'label' => 'When Scrolling', 'tab' => 'layout', 'group' => 'When scrolling', 'top_only' => true, 'default' => 'none',
                    // Not in the header, footer, drawers, popups or card designs (they don't scroll as a page).
                    'not_pages' => [ 'header', 'footer', 'drawer_', 'popup', 'loop_' ],
                    'options' => [ 'none' => 'Normally', 'sideways' => 'Move sideways', 'story' => 'Play a story', 'under' => 'The next section slides over it', 'grow' => 'Opens to the full screen' ],
                    'help' => 'Move sideways: the section stays on screen while its blocks slide across as a row, then the page goes on. Play a story: the section stays on screen while scrolling shows, moves and hides its blocks (Advanced → Scroll story on each block). The next section slides over it: good for the first section. Opens to the full screen: it comes in as a rounded card and grows to the edges; for a section with a picture, video or color.' ],
            'scene_length' => [ 'type' => 'number', 'label' => 'Length (Screens Of Scrolling)', 'tab' => 'layout', 'group' => 'When scrolling', 'min' => 1, 'max' => 24, 'default' => 3,
                    'show_if' => [ 'scene_mode' => 'story' ], 'help' => 'About one screen per step reads well. 2 to 4 for most stories.' ],
            'scene_steps' => [ 'type' => 'number', 'label' => 'Steps', 'tab' => 'layout', 'group' => 'When scrolling', 'min' => 1, 'max' => 16, 'default' => 4,
                    'show_if' => [ 'scene_mode' => 'story' ],
                    'help' => 'Splits the story into equal parts for the progress dots, "Settle on a step" and the story strip. With 4 steps, step 2 is 25% to 50%.' ],
            'scene_speed' => [ 'type' => 'select', 'label' => 'Speed', 'tab' => 'layout', 'group' => 'When scrolling', 'default' => 'normal',
                    'options' => [ 'slow' => 'Slow', 'normal' => 'Normal', 'fast' => 'Fast' ], 'show_if' => [ 'scene_mode' => [ 'sideways', 'story' ] ],
                    'help' => 'For a story: how fast it carries on from step to step.' ],
            'scene_card_width' => [ 'type' => 'length', 'label' => 'Card Width For Grids', 'tab' => 'layout', 'group' => 'When scrolling', 'responsive' => true,
                    'placeholder' => '300px', 'show_if' => [ 'scene_mode' => 'sideways' ],
                    'help' => 'Product Grid, Category Grid, Blog Posts and Testimonials put their cards in the row at this width. Other blocks use their own Block Width.' ],
            'scene_progress' => [ 'type' => 'select', 'label' => 'Progress', 'tab' => 'layout', 'group' => 'When scrolling', 'default' => 'none',
                    'options' => [ 'none' => 'None', 'line' => 'A line at the bottom', 'dots' => 'Dots, one per step', 'chapters' => 'Chapters with names', 'choices' => 'A question and names to choose from' ], 'show_if' => [ 'scene_mode' => [ 'sideways', 'story' ] ],
                    'help' => 'Dots, chapters and choices: stories only. Choices: the title stays on the screen with one name per step under it, and a tap on a name goes to its step.' ],
            'scene_chapters' => [ 'type' => 'textarea', 'label' => 'Chapter Names', 'tab' => 'layout', 'group' => 'When scrolling', 'default' => '', 'show_if' => [ 'scene_progress' => [ 'chapters', 'choices' ] ],
                    'help' => 'One line per step. A line with only - is a step without a name. Chapters: a line that starts with # is a group title over the names after it. Choices: a colour after | is the colour of the words at that step, for example "Filter | #1c130c".' ],
            'scene_title' => [ 'type' => 'text', 'label' => 'Title Over The Names', 'tab' => 'layout', 'group' => 'When scrolling', 'default' => '', 'show_if' => [ 'scene_progress' => [ 'chapters', 'choices' ] ] ],
            'scene_title_size' => [ 'type' => 'length', 'label' => 'Title Size', 'tab' => 'layout', 'group' => 'When scrolling', 'responsive' => true, 'placeholder' => '5.2vw', 'show_if' => [ 'scene_progress' => 'choices' ] ],
            'scene_skip' => [ 'type' => 'text', 'label' => 'Skip Button Text', 'tab' => 'layout', 'group' => 'When scrolling', 'default' => '', 'show_if' => [ 'scene_mode' => 'story' ],
                    'help' => 'A small button that comes in soon after the story starts and takes the shopper past it, for example "Skip to the shop". Empty: no button.' ],
            'scene_progress_color' => [ 'type' => 'color', 'label' => 'Progress Color', 'tab' => 'layout', 'group' => 'When scrolling', 'show_if' => [ 'scene_progress' => [ 'line', 'dots', 'chapters', 'choices' ] ] ],
            'scene_bg_motion' => [ 'type' => 'select', 'label' => 'Background While Scrolling', 'tab' => 'layout', 'group' => 'When scrolling', 'default' => 'none',
                    'options' => [ 'none' => 'Stays still', 'zoom_in' => 'Zoom in', 'zoom_out' => 'Zoom out', 'move_up' => 'Move up', 'move_down' => 'Move down', 'move_side' => 'Move sideways', 'blur_in' => 'Comes into focus', 'darken' => 'Gets darker' ],
                    'show_if' => [ 'scene_mode' => [ 'sideways', 'story' ] ], 'help' => 'For a picture, video or slideshow background.' ],
            'scene_video' => [ 'type' => 'toggle', 'label' => 'Play The Background Video With The Scroll', 'tab' => 'layout', 'group' => 'When scrolling',
                    'show_if' => [ 'scene_mode' => 'story' ],
                    'help' => 'An uploaded background video moves forward and back with the scroll instead of looping. Short videos (under 10 seconds) work best; iPhones play backwards less smoothly.' ],
            'scene_snap' => [ 'type' => 'toggle', 'label' => 'Settle On A Step', 'tab' => 'layout', 'group' => 'When scrolling', 'show_if' => [ 'scene_mode' => 'story' ],
                    'help' => 'When scrolling stops between two steps, the page glides to the nearest one.' ],
            'scene_carry' => [ 'type' => 'toggle', 'label' => 'Carry On By Itself', 'tab' => 'layout', 'group' => 'When scrolling', 'show_if' => [ 'scene_mode' => 'story' ],
                    'help' => 'One scroll takes the shopper to the next step, like chapters of a film. Each step rests at its start: with 4 steps at 0%, 25%, 50% and 75%.' ],
            // The same by default (owner, 2026-11-22): scenes are there for their effect, and most shoppers are on phones.
            'scene_phone' => [ 'type' => 'select', 'label' => 'On Phones', 'tab' => 'layout', 'group' => 'When scrolling', 'default' => 'same',
                    'options' => [ 'same' => 'The same', 'simple' => 'Simpler (sideways: a swipe row; a story: shorter)', 'off' => 'A normal section' ],
                    'show_if' => [ 'scene_mode' => [ 'sideways', 'story' ] ] ],
    ];

    /**
     * What a block or nested section does inside a scene (Advanced → Scroll story / In a moving row). `in_scene`:
     * the dashboard shows them only inside a top-level section with that scene. Times are % of the story (0-100).
     */
    const SCENE_ITEM_FIELDS = [
            'sc_from' => [ 'type' => 'number', 'label' => 'Shows From (%)', 'tab' => 'advanced', 'group' => 'Scroll story', 'in_scene' => 'story', 'min' => 0, 'max' => 99, 'default' => 0,
                    'help' => '0 = the start of the story, 100 = the end. With 4 steps: step 1 is 0-25, step 2 is 25-50… A block from 0 is there from the start.' ],
            'sc_to' => [ 'type' => 'number', 'label' => 'Until (%)', 'tab' => 'advanced', 'group' => 'Scroll story', 'in_scene' => 'story', 'min' => 1, 'max' => 100, 'default' => 100,
                    'help' => '100: it stays to the end.' ],
            'sc_play' => [ 'type' => 'select', 'label' => 'Plays', 'tab' => 'advanced', 'group' => 'Scroll story', 'in_scene' => 'story', 'default' => 'scroll',
                    'options' => [ 'scroll' => 'With the scroll', 'time' => 'By itself, once its time comes', 'box' => 'Together with the box around it' ],
                    'help' => 'By itself: it comes in at its own pace the moment the story reaches Shows From, and leaves at Until. Together with the box: for blocks inside a section that plays by itself.' ],
            'sc_delay' => [ 'type' => 'number', 'label' => 'Wait First (Milliseconds)', 'tab' => 'advanced', 'group' => 'Scroll story', 'in_scene' => 'story', 'min' => 0, 'max' => 10000, 'default' => 0,
                    'show_if' => [ 'sc_play' => [ 'time', 'box' ] ], 'help' => 'Small steps between blocks (100, 200…) make them follow each other.' ],
            'sc_in' => [ 'type' => 'select', 'label' => 'Comes In', 'tab' => 'advanced', 'group' => 'Scroll story', 'in_scene' => 'story', 'default' => 'fade',
                    'options' => [ 'none' => 'Appears at once', 'fade' => 'Fade', 'rise' => 'Rise', 'drop' => 'Drop', 'from_start' => 'From the start side', 'from_end' => 'From the end side',
                            'grow' => 'Grow', 'shrink' => 'Shrink into place', 'blur' => 'Come into focus', 'turn' => 'Turn', 'flip' => 'Flip up', 'wipe_up' => 'Wipe up', 'wipe_side' => 'Wipe from the side',
                            'words' => 'Word by word (only by itself)', 'letters' => 'Letter by letter (only by itself)' ] ],
            'sc_out' => [ 'type' => 'select', 'label' => 'Goes Out', 'tab' => 'advanced', 'group' => 'Scroll story', 'in_scene' => 'story', 'default' => 'same',
                    'options' => [ 'same' => 'The way it came in', 'none' => 'Disappears at once', 'fade' => 'Fade', 'rise' => 'Rise away', 'drop' => 'Drop away', 'to_start' => 'To the start side', 'to_end' => 'To the end side',
                            'grow' => 'Grow away', 'shrink' => 'Shrink away', 'blur' => 'Blur away', 'wipe_up' => 'Wipe up', 'wipe_side' => 'Wipe to the side' ],
                    'help' => 'Only when Until is less than 100.' ],
            'sc_while' => [ 'type' => 'select', 'label' => 'While Shown', 'tab' => 'advanced', 'group' => 'Scroll story', 'in_scene' => 'story', 'default' => 'none',
                    'options' => [ 'none' => 'Stays still', 'drift_up' => 'Drifts up', 'drift_down' => 'Drifts down', 'drift_side' => 'Drifts sideways', 'grow' => 'Slowly grows',
                            'shrink' => 'Slowly shrinks', 'zoom_out' => 'Zooms out from close', 'turn' => 'Slowly turns', 'open' => 'Opens from a small circle to the full screen', 'draw' => 'Draws itself from the side', 'custom' => 'My own movement' ] ],
            'sc_open_at' => [ 'type' => 'anchor', 'label' => 'Open From (Anchor ID)', 'tab' => 'advanced', 'group' => 'Scroll story', 'in_scene' => 'story', 'show_if' => [ 'sc_while' => 'open' ],
                    'help' => 'The anchor ID of a small block in this story, for example an empty round box beside a word: the picture starts there. Empty: the middle.' ],
            'sc_move_x' => [ 'type' => 'number', 'label' => 'Move Sideways (px)', 'tab' => 'advanced', 'group' => 'Scroll story', 'in_scene' => 'story', 'min' => -1200, 'max' => 1200, 'default' => 0,
                    'show_if' => [ 'sc_while' => 'custom' ], 'help' => 'From where it is at its start to its end. Positive: towards the end side.' ],
            'sc_move_y' => [ 'type' => 'number', 'label' => 'Move Down (px)', 'tab' => 'advanced', 'group' => 'Scroll story', 'in_scene' => 'story', 'min' => -1200, 'max' => 1200, 'default' => 0,
                    'show_if' => [ 'sc_while' => 'custom' ], 'help' => 'Negative: up.' ],
            'sc_scale_from' => [ 'type' => 'number', 'label' => 'Size At Its Start (%)', 'tab' => 'advanced', 'group' => 'Scroll story', 'in_scene' => 'story', 'min' => 10, 'max' => 400, 'default' => 100,
                    'show_if' => [ 'sc_while' => 'custom' ] ],
            'sc_scale' => [ 'type' => 'number', 'label' => 'Size At Its End (%)', 'tab' => 'advanced', 'group' => 'Scroll story', 'in_scene' => 'story', 'min' => 10, 'max' => 400, 'default' => 100,
                    'show_if' => [ 'sc_while' => 'custom' ] ],
            'sc_rotate' => [ 'type' => 'number', 'label' => 'Turn (degrees)', 'tab' => 'advanced', 'group' => 'Scroll story', 'in_scene' => 'story', 'min' => -720, 'max' => 720, 'default' => 0,
                    'show_if' => [ 'sc_while' => 'custom' ] ],
            'sc_fade_to' => [ 'type' => 'number', 'label' => 'See-through At Its End (%)', 'tab' => 'advanced', 'group' => 'Scroll story', 'in_scene' => 'story', 'min' => 0, 'max' => 100, 'default' => 0,
                    'show_if' => [ 'sc_while' => 'custom' ], 'help' => '0: fully visible. 70: mostly faded, e.g. a picture behind new text.' ],
            'sc_ease' => [ 'type' => 'select', 'label' => 'Feel', 'tab' => 'advanced', 'group' => 'Scroll story', 'in_scene' => 'story', 'default' => 'smooth',
                    'options' => [ 'smooth' => 'Smooth', 'soft' => 'Soft landing', 'steady' => 'Steady', 'bouncy' => 'Bouncy' ] ],
            'sc_count' => [ 'type' => 'toggle', 'label' => 'Count Numbers Up', 'tab' => 'advanced', 'group' => 'Scroll story', 'in_scene' => 'story',
                    'help' => 'Numbers in its text count up from 0 as it comes in (e.g. "1,200 happy customers").' ],
            'sc_speed' => [ 'type' => 'select', 'label' => 'Moves', 'tab' => 'advanced', 'group' => 'In a moving row', 'in_scene' => 'sideways', 'default' => 'normal',
                    'options' => [ 'normal' => 'With the row', 'slower' => 'A little slower (depth)', 'faster' => 'A little faster (depth)', 'fixed' => 'Stays in place' ],
                    'help' => 'Stays in place: e.g. a title above the row that doesn\'t move.' ],
            'sc_row_cards' => [ 'type' => 'select', 'label' => 'In The Row', 'tab' => 'advanced', 'group' => 'In a moving row', 'in_scene' => 'sideways', 'default' => 'cards',
                    'options' => [ 'cards' => 'Its cards join the row', 'one' => 'As one item' ],
                    'help' => 'For Product Grid, Category Grid, Blog Posts and Testimonials.' ],
    ];

    /**
     * "Position": a section or block that stays in view while the page scrolls
     * (CSS sticky), shared by containers and every block (Advanced tab). It
     * only stays inside its parent: a top-level section for the whole page.
     * Rendered by setStickyVars() in the frontend's useSectionStyle.js.
     * `position` is per screen size (an earlier build had one value plus a
     * "Not Sticky On" devices field, `sticky_off`: fold_old_sticky()).
     */
    const POSITION_FIELDS = [
            'position' => [ 'type' => 'select', 'label' => 'Position', 'tab' => 'advanced', 'group' => 'Position', 'responsive' => true, 'default' => 'static',
                    'options' => [ 'static' => 'Normal', 'sticky' => 'Sticky (stays in view while scrolling)', 'absolute' => 'Absolute (placed freely inside its parent section)' ],
                    // A top-level section has no parent section to be placed in (NodeRow leaves the choice out; aura's rule is on .sb-block only).
                    'nested_only_options' => [ 'absolute' ],
                    'help' => 'Per screen size: e.g. sticky on phones only. A sticky item stays in view only while its parent section is on screen. To keep it for a whole list, put it in the same section (or column) as the list. An absolute item leaves the normal flow and sits over its parent section, at the distances below.' ],
            // Sticky to the top (default) or to the bottom of the screen (e.g. buttons that stay at the bottom of a list).
            'sticky_edge' => [ 'type' => 'select', 'label' => 'Stick To', 'tab' => 'advanced', 'group' => 'Position', 'default' => 'top',
                    'options' => [ 'top' => 'The top', 'bottom' => 'The bottom' ], 'show_if' => [ 'position' => 'sticky' ],
                    'help' => 'The bottom: it stays at the bottom of the screen (or of a drawer) while what is above it scrolls.' ],
            'sticky_top' => [ 'type' => 'length', 'label' => 'Distance From the Top', 'tab' => 'advanced', 'group' => 'Position', 'responsive' => true,
                    'placeholder' => '0px', 'show_if' => [ 'position' => 'sticky' ], 'hide_if' => [ 'sticky_edge' => 'bottom' ] ],
            'sticky_bottom' => [ 'type' => 'length', 'label' => 'Distance From the Bottom', 'tab' => 'advanced', 'group' => 'Position', 'responsive' => true,
                    'placeholder' => '0px', 'show_if' => [ 'position' => 'sticky', 'sticky_edge' => 'bottom' ] ],
            'sticky_below_header' => [ 'type' => 'toggle', 'label' => 'Stay below the header', 'tab' => 'advanced', 'group' => 'Position', 'default' => true,
                    'show_if' => [ 'position' => 'sticky' ], 'hide_if' => [ 'sticky_edge' => 'bottom' ], 'help' => 'Adds the height of a header that stays on screen, so it never hides under it.' ],
            // Absolute: start / end, not left / right, so a design flips with the language (setAbsoluteVars() in aura).
            'pos_top' => [ 'type' => 'length', 'label' => 'From the Top', 'tab' => 'advanced', 'group' => 'Position', 'responsive' => true, 'allow_negative' => true,
                    'placeholder' => 'e.g. 20px or 10%', 'show_if' => [ 'position' => 'absolute' ], 'help' => 'Leave a side empty if the item isn\'t placed from it. A negative value moves it outside the section.' ],
            'pos_bottom' => [ 'type' => 'length', 'label' => 'From the Bottom', 'tab' => 'advanced', 'group' => 'Position', 'responsive' => true, 'allow_negative' => true,
                    'placeholder' => 'e.g. 20px or 10%', 'show_if' => [ 'position' => 'absolute' ] ],
            'pos_start' => [ 'type' => 'length', 'label' => 'From the Start', 'tab' => 'advanced', 'group' => 'Position', 'responsive' => true, 'allow_negative' => true,
                    'placeholder' => 'e.g. 20px or 10%', 'show_if' => [ 'position' => 'absolute' ], 'help' => 'The start is the left side in English and the right side in Hebrew.' ],
            'pos_end' => [ 'type' => 'length', 'label' => 'From the End', 'tab' => 'advanced', 'group' => 'Position', 'responsive' => true, 'allow_negative' => true,
                    'placeholder' => 'e.g. 20px or 10%', 'show_if' => [ 'position' => 'absolute' ] ],
            'pos_z' => [ 'type' => 'number', 'label' => 'Layer', 'tab' => 'advanced', 'group' => 'Position', 'min' => 0, 'max' => 100, 'default' => 5,
                    'show_if' => [ 'position' => 'absolute' ], 'help' => 'A higher number sits on top of a lower one.' ],
    ];

    /**
     * "Order": a block's or nested section's place in its parent section
     * (CSS flex order) per screen size, without moving it in the saved list;
     * e.g. the photo above the text on phones only. Empty on tablet / phone =
     * the bigger size's. `nested_only`: the dashboard leaves it out of
     * top-level sections (the page isn't a flex box; drag those instead).
     * Rendered by setOrderVars() in the frontend's useSectionStyle.js.
     */
    const ORDER_FIELDS = [
            'order' => [ 'type' => 'number', 'label' => 'Order', 'tab' => 'advanced', 'group' => 'Order', 'responsive' => true, 'nested_only' => true,
                    'min' => -99, 'max' => 99, 'default' => 0,
                    'help' => 'Items with a lower number come first; 0 keeps the order of the list. Per screen size: e.g. -1 on phones puts it first there only.' ],
    ];

    /**
     * "Show To": everyone, visitors who aren't signed in, or signed-in
     * customers (sections and blocks, Advanced tab). The storefront marks
     * the page once it knows (html.qa-in / html.qa-out) and CSS shows the
     * right items, so the server's page and the browser's stay the same.
     * A look only: never for anything secret (it's in the page's code).
     */
    const AUDIENCE_FIELDS = [
            'audience' => [ 'type' => 'select', 'label' => 'Show To', 'tab' => 'advanced', 'group' => 'Visibility', 'default' => 'all',
                    'options' => [ 'all' => 'Everyone', 'guests' => 'Visitors who aren\'t signed in', 'customers' => 'Signed-in customers', 'in' => 'People in an audience', 'out' => 'Everyone except an audience' ],
                    'help' => 'E.g. a sign-in form for visitors and a "Welcome back" banner for customers. Only hides it from view: don\'t use it for anything secret.' ],
            // Marketing → Audiences (Pro and Plus). Search engines and visitors who said no to Analytics cookies see the "Everyone" version.
            'audience_id' => [ 'type' => 'audience', 'label' => 'Audience', 'tab' => 'advanced', 'group' => 'Visibility', 'default' => '',
                    'show_if' => [ 'audience' => [ 'in', 'out' ] ],
                    'help' => 'Shows a moment after the page opens, once the store knows the visitor. Put two versions one after the other: one for the audience, one for everyone except it.' ],
    ];

    /**
     * "Count clicks as an event": one of the owner's events (Analytics →
     * Events) counts when a shopper clicks this section or block (a Form
     * block: when it is sent). The storefront marks the element with the
     * event's id (class sb-ev-{id}) and one listener on the page does the rest.
     */
    const EVENT_FIELDS = [
            'click_event' => [ 'type' => 'event', 'label' => 'Count Clicks As An Event', 'tab' => 'advanced', 'group' => 'Events', 'default' => '',
                    'help' => 'Analytics → Events. Make an event that starts with "A button or block you choose", then pick it here. On a Form block it counts when the form is sent.' ],
    ];

    /* ------------------------------------------------------------------
       Container (section) style fields — top-level sections AND nested
       `section` blocks share this exact list.
       ------------------------------------------------------------------ */
    const SECTION_STYLE_FIELDS = [
            // --- Layout tab ---
            'width_mode' => [ 'type' => 'select', 'label' => 'Content Width', 'tab' => 'layout', 'group' => 'Size',
                    'options' => [ 'full' => 'Full width', 'contained' => 'Contained (1200px)', 'custom' => 'Custom' ], 'default' => 'contained' ],
            'width' => [ 'type' => 'length', 'label' => 'Custom Width', 'tab' => 'layout', 'group' => 'Size', 'responsive' => true,
                    'placeholder' => 'e.g. 800px or 50%', 'show_if' => [ 'width_mode' => 'custom' ] ],
            'min_height' => [ 'type' => 'length', 'label' => 'Min Height', 'tab' => 'layout', 'group' => 'Size', 'responsive' => true,
                    'placeholder' => 'e.g. 400px or 60vh' ],

            'direction' => [ 'type' => 'select', 'label' => 'Block Direction', 'tab' => 'layout', 'group' => 'Arrange blocks', 'responsive' => true,
                    'options' => self::FLEX_DIRECTION_OPTIONS, 'default' => 'column' ],
            'wrap' => [ 'type' => 'select', 'label' => 'Wrap', 'tab' => 'layout', 'group' => 'Arrange blocks', 'responsive' => true,
                    'options' => [ 'nowrap' => 'No wrap', 'wrap' => 'Wrap onto new lines' ], 'default' => 'nowrap' ],
            'justify' => [ 'type' => 'select', 'label' => 'Justify', 'tab' => 'layout', 'group' => 'Arrange blocks', 'responsive' => true,
                    'options' => self::JUSTIFY_OPTIONS, 'default' => 'flex-start' ],
            'align_items' => [ 'type' => 'select', 'label' => 'Align Items', 'tab' => 'layout', 'group' => 'Arrange blocks', 'responsive' => true,
                    'options' => self::ALIGN_ITEMS_OPTIONS, 'default' => 'stretch' ],
            'align_content' => [ 'type' => 'select', 'label' => 'Align Lines (when wrapping)', 'tab' => 'layout', 'group' => 'Arrange blocks',
                    'options' => [ 'normal' => 'Default', 'flex-start' => 'Start', 'center' => 'Center', 'flex-end' => 'End', 'space-between' => 'Space between', 'space-around' => 'Space around', 'stretch' => 'Stretch' ],
                    'default' => 'normal' ],
            'gap' => [ 'type' => 'length', 'label' => 'Gap Between Blocks', 'tab' => 'layout', 'group' => 'Arrange blocks', 'responsive' => true,
                    'placeholder' => 'e.g. 24px' ],

    ] + self::SCENE_FIELDS + [

            // --- Style tab ---
            'padding_preset' => [ 'type' => 'select', 'label' => 'Padding', 'tab' => 'style', 'group' => 'Spacing',
                    'options' => [ 'none' => 'None', 'small' => 'Small (90 / 60 / 24px)', 'medium' => 'Medium (120 / 80 / 48px)', 'large' => 'Large (150 / 110 / 80px)', 'custom' => 'Custom' ],
                    'default' => 'medium' ],
            'padding' => [ 'type' => 'sides', 'label' => 'Custom Padding', 'tab' => 'style', 'group' => 'Spacing', 'responsive' => true,
                    'show_if' => [ 'padding_preset' => 'custom' ] ],
            // Was "Space Above" / "Space Below" (margin_top / margin_bottom) until 2026-10: fold_old_margins().
            'margin' => [ 'type' => 'sides', 'label' => 'Margin', 'tab' => 'style', 'group' => 'Spacing', 'responsive' => true, 'allow_negative' => true,
                    'help' => 'Space outside the section. A negative value pulls it closer to its neighbour.' ],

    ] + self::BACKGROUND_FIELDS + [

            // Moving backgrounds (2026-11-22): any section with a picture or video background (aura src/utils/scroll-scene.js).
            'bg_depth' => [ 'type' => 'select', 'label' => 'Depth While Scrolling', 'tab' => 'style', 'group' => 'Background', 'default' => 'none',
                    'options' => [ 'none' => 'Off', 'gentle' => 'Gentle', 'strong' => 'Strong' ], 'show_if' => [ 'bg_type' => [ 'image', 'video', 'slideshow' ] ],
                    'help' => 'The background moves slower than the page, so the section feels deep. On phones Strong moves a little less than on computers.' ],
            'bg_zoom' => [ 'type' => 'select', 'label' => 'Slow Zoom', 'tab' => 'style', 'group' => 'Background', 'default' => 'none',
                    'options' => [ 'none' => 'Off', 'in' => 'Zoom in slowly', 'out' => 'Zoom out slowly', 'in_fast' => 'Zoom in faster', 'out_fast' => 'Zoom out faster' ], 'show_if' => [ 'bg_type' => [ 'image', 'video' ] ],
                    'help' => 'The background grows (or shrinks) and back: slowly over about 20 seconds, faster over about 9. Never for visitors who turned animations off.' ],

            'text_color' => [ 'type' => 'color', 'label' => 'Default Text Color', 'tab' => 'style', 'group' => 'Colors & Border', 'responsive' => true, 'screens' => true ],
            'border_radius' => [ 'type' => 'length', 'corners' => true, 'label' => 'Corner Radius', 'tab' => 'style', 'group' => 'Colors & Border', 'responsive' => true, 'screens' => true, 'placeholder' => 'e.g. 12px' ],

    ] + self::BORDER_FIELDS + self::SHADOW_FIELDS + [

            // The whole section as one link (buttons and links inside it keep working).
            'link_url' => [ 'type' => 'url', 'label' => 'Make the whole section a link', 'tab' => 'style', 'group' => 'Link & hover',
                    'placeholder' => '/products or https://...', 'help' => 'Leave empty for no link. Buttons and links inside the section still work.' ],
            'link_new_tab' => [ 'type' => 'toggle', 'label' => 'Open the link in a new tab', 'tab' => 'style', 'group' => 'Link & hover' ],
            'link_label' => [ 'type' => 'text', 'label' => 'Link description (for screen readers)', 'tab' => 'style', 'group' => 'Link & hover',
                    'placeholder' => 'e.g. Shop necklaces' ],
            'hover_effect' => [ 'type' => 'select', 'label' => 'Hover Effect', 'tab' => 'style', 'group' => 'Link & hover', 'default' => 'none',
                    'options' => [ 'none' => 'None', 'zoom' => 'Zoom the background', 'darken' => 'Darken', 'lift' => 'Lift', 'tilt' => 'Tilt toward the mouse' ],
                    'help' => 'Plays when the mouse is over the section, and on phones while a finger touches it. Tilt: computers only (good for cards in a card design).' ],

    ] + self::POSITION_FIELDS + self::ORDER_FIELDS + [

            // --- Advanced tab ---
            // A drawer built from blocks: this section stays at the bottom of the drawer, the rest scrolls above it.
            'drawer_pin' => [ 'type' => 'toggle', 'label' => 'Keep at the bottom of the drawer', 'tab' => 'advanced', 'group' => 'Position', 'default' => false,
                    'pages' => [ 'drawer_menu', 'drawer_cart', 'drawer_wishlist' ],
                    'help' => 'For a section placed straight in the drawer (not inside another one): it stays at the bottom, e.g. the total and the checkout button, while the rest scrolls.' ],
            // A header that floats over the first section: this row slides open once that section (or its scroll story) is over.
            'header_late' => [ 'type' => 'toggle', 'label' => 'Show after the opening', 'tab' => 'advanced', 'group' => 'Position', 'default' => false,
                    'pages' => [ 'header' ],
                    'help' => 'For a header that floats over the first section: this row stays hidden over the opening picture, film or scroll story and slides in when the header turns solid. Other headers always show it.' ],
            'overflow' => [ 'type' => 'select', 'label' => 'Overflow', 'tab' => 'advanced', 'group' => 'Position', 'responsive' => true, 'default' => 'visible',
                    'options' => [ 'visible' => 'Show everything', 'hidden' => 'Cut off what sticks out', 'scroll' => 'Swipe sideways' ],
                    'help' => '"Cut off": for items placed partly outside the section; sticky items inside it keep working. "Swipe sideways": a row (Direction: Row) with more items than fit is swiped, on one line.' ],
            'hide_on' => [ 'type' => 'devices', 'label' => 'Hide On', 'tab' => 'advanced' ],
    ] + self::AUDIENCE_FIELDS + self::EVENT_FIELDS + [
            'anchor_id' => [ 'type' => 'anchor', 'label' => 'Anchor ID', 'tab' => 'advanced',
                    'help' => 'Lets a button link to this section with #your-id.' ],
            // Entrance animation of the whole section (blocks have their own: BLOCK_COMMON_FIELDS).
            'animation' => [ 'type' => 'select', 'label' => 'Entrance Animation', 'tab' => 'advanced', 'group' => 'Animation', 'default' => 'none',
                    'options' => self::ENTRANCE_OPTIONS,
                    'help' => 'Plays once when the section scrolls into view. Not for the page\'s first section, and never for visitors who turned animations off.' ],
            'animation_delay' => [ 'type' => 'number', 'label' => 'Delay (milliseconds)', 'tab' => 'advanced', 'group' => 'Animation', 'min' => 0, 'max' => 1500, 'default' => 0,
                    'show_if' => [ 'animation' => [ 'fade_up', 'fade', 'zoom_in', 'reveal', 'slide_start', 'slide_end', 'blur_in', 'flip', 'words' ] ] ],
            // An inner section whose blocks run past without an end (aura app.css .sb-flow): columns of pictures and quotes.
            'flow' => [ 'type' => 'select', 'label' => 'Its Blocks Move By', 'tab' => 'advanced', 'group' => 'Animation', 'default' => 'none', 'nested_only' => true,
                    'options' => [ 'none' => 'No', 'up' => 'Upward, without an end', 'down' => 'Downward, without an end' ],
                    'help' => 'For an inner section with a Minimum Height: its blocks run by in an endless column. It stops while the mouse is over it, and for visitors who turned animations off.' ],
            'flow_seconds' => [ 'type' => 'number', 'label' => 'One Round Takes (Seconds)', 'tab' => 'advanced', 'group' => 'Animation', 'min' => 8, 'max' => 300, 'default' => 40, 'show_if' => [ 'flow' => [ 'up', 'down' ] ] ],
            // A container inside a story (or the story section itself): its blocks on top of each other, e.g. texts that swap in one place.
            'sc_layers' => [ 'type' => 'toggle', 'label' => 'Put Its Blocks On Top Of Each Other', 'tab' => 'advanced', 'group' => 'Scroll story', 'in_scene' => 'story', 'scene_self' => true,
                    'help' => 'For blocks that take turns in one place, like texts or pictures that swap during the story. Each block keeps its own alignment; place one freely with Position → Absolute.' ],
    ] + self::SCENE_ITEM_FIELDS;

    /**
     * Wrapper fields every non-section block gets. `tab => style` ones
     * (box + background) are appended to the block's Style tab; the rest
     * form its Advanced tab: spacing around it, its width inside a
     * horizontal container, visibility per device, and an anchor.
     */
    const BLOCK_COMMON_FIELDS = [
            'box_padding' => [ 'type' => 'sides', 'label' => 'Inner Padding', 'tab' => 'style', 'group' => 'Box', 'responsive' => true,
                    'help' => 'Space between the block\'s edge (or background) and its content.' ],
            'box_radius' => [ 'type' => 'length', 'label' => 'Corner Radius', 'tab' => 'style', 'group' => 'Box', 'responsive' => true, 'screens' => true, 'placeholder' => 'e.g. 12px' ],
    ] + self::BORDER_FIELDS + self::SHADOW_FIELDS + self::BACKGROUND_FIELDS + [
            'margin' => [ 'type' => 'sides', 'label' => 'Margin', 'tab' => 'advanced', 'group' => 'Spacing', 'responsive' => true, 'allow_negative' => true,
                    'help' => 'Space outside the block. A negative value pulls it closer to its neighbour.' ],
            'width' => [ 'type' => 'length', 'label' => 'Block Width', 'tab' => 'advanced', 'group' => 'Size', 'responsive' => true,
                    'placeholder' => 'auto, 50%, 320px',
                    'help' => 'Mostly useful when the parent section arranges blocks horizontally.' ],
            'max_width' => [ 'type' => 'length', 'label' => 'Max Width', 'tab' => 'advanced', 'group' => 'Size', 'responsive' => true, 'placeholder' => 'e.g. 640px' ],
            'hide_on' => [ 'type' => 'devices', 'label' => 'Hide On', 'tab' => 'advanced', 'group' => 'Visibility' ],
    ] + self::AUDIENCE_FIELDS + self::EVENT_FIELDS + [
            'anchor_id' => [ 'type' => 'anchor', 'label' => 'Anchor ID', 'tab' => 'advanced', 'group' => 'Visibility' ],
            // Entrance animation: this block, once, when it scrolls into view (sections: SECTION_STYLE_FIELDS).
            'animation' => [ 'type' => 'select', 'label' => 'Entrance Animation', 'tab' => 'advanced', 'group' => 'Animation', 'default' => 'none',
                    'options' => self::ENTRANCE_OPTIONS,
                    'help' => 'Plays once when the block scrolls into view. Not in the page\'s first section, and never for visitors who turned animations off.' ],
            'animation_delay' => [ 'type' => 'number', 'label' => 'Delay (milliseconds)', 'tab' => 'advanced', 'group' => 'Animation', 'min' => 0, 'max' => 1500, 'default' => 0,
                    'show_if' => [ 'animation' => [ 'fade_up', 'fade', 'zoom_in', 'reveal', 'slide_start', 'slide_end', 'blur_in', 'flip', 'words' ] ] ],
    ] + self::POSITION_FIELDS + self::ORDER_FIELDS + self::SCENE_ITEM_FIELDS;

    /**
     * Allowed icon keys for Advantages cards. Each entry carries the Material
     * Icons ligature name — mirrored in the frontend's AdvantagesSection.vue
     * iconMap, which MUST be kept in sync with this list.
     */
    const ADVANTAGE_ICONS = [
            'shipping'  => [ 'label' => 'Shipping / Delivery',  'icon' => 'local_shipping' ],
            'organic'   => [ 'label' => 'Organic / Eco',        'icon' => 'spa' ],
            'guarantee' => [ 'label' => 'Guarantee / Warranty', 'icon' => 'verified_user' ],
            'returns'   => [ 'label' => 'Easy Returns',         'icon' => 'assignment_return' ],
            'support'   => [ 'label' => 'Customer Support',     'icon' => 'headset_mic' ],
            'quality'   => [ 'label' => 'Quality',              'icon' => 'grade' ],
    ];

    /**
     * General-purpose icons (Icon List block). Same format as
     * ADVANTAGE_ICONS; mirrored in the frontend's src/utils/builder-icons.js,
     * which MUST contain every key listed here.
     */
    const GENERAL_ICONS = [
            'check'        => [ 'label' => 'Check',         'icon' => 'check' ],
            'check_circle' => [ 'label' => 'Check circle',  'icon' => 'check_circle' ],
            'star'         => [ 'label' => 'Star',          'icon' => 'star' ],
            'person'       => [ 'label' => 'Person',        'icon' => 'person' ],
            'favorite'     => [ 'label' => 'Heart',         'icon' => 'favorite' ],
            'shipping'     => [ 'label' => 'Shipping',      'icon' => 'local_shipping' ],
            'verified'     => [ 'label' => 'Verified',      'icon' => 'verified' ],
            'lock'         => [ 'label' => 'Secure',        'icon' => 'lock' ],
            'support'      => [ 'label' => 'Support',       'icon' => 'support_agent' ],
            'phone'        => [ 'label' => 'Phone',         'icon' => 'phone' ],
            'email'        => [ 'label' => 'Email',         'icon' => 'email' ],
            'location'     => [ 'label' => 'Location',      'icon' => 'location_on' ],
            'schedule'     => [ 'label' => 'Clock',         'icon' => 'schedule' ],
            'bolt'         => [ 'label' => 'Fast',          'icon' => 'bolt' ],
            'spa'          => [ 'label' => 'Natural',       'icon' => 'spa' ],
            'recycling'    => [ 'label' => 'Recycling',     'icon' => 'recycling' ],
            'gift'         => [ 'label' => 'Gift',          'icon' => 'card_giftcard' ],
            'loyalty'      => [ 'label' => 'Loyalty',       'icon' => 'loyalty' ],
            'sell'         => [ 'label' => 'Tag / Sale',    'icon' => 'sell' ],
            'payments'     => [ 'label' => 'Payments',      'icon' => 'payments' ],
            'card'         => [ 'label' => 'Credit card',   'icon' => 'credit_card' ],
            'returns'      => [ 'label' => 'Returns',       'icon' => 'autorenew' ],
            'thumb_up'     => [ 'label' => 'Thumbs up',     'icon' => 'thumb_up' ],
            'award'        => [ 'label' => 'Award',         'icon' => 'emoji_events' ],
            'inventory'    => [ 'label' => 'Stock',         'icon' => 'inventory' ],
            'bag'          => [ 'label' => 'Shopping bag',  'icon' => 'shopping_bag' ],
            'info'         => [ 'label' => 'Info',          'icon' => 'info' ],
            'help'         => [ 'label' => 'Help',          'icon' => 'help' ],
            'arrow'        => [ 'label' => 'Arrow',         'icon' => 'arrow_forward' ],
            'globe'        => [ 'label' => 'Worldwide',     'icon' => 'public' ],
    ];

    /**
     * Icons for the header widgets' buttons (Mini Cart, Mini Wishlist, the Menu's
     * phone button). Same format; mirrored in the frontend's src/utils/builder-icons.js.
     */
    const CART_ICONS = [
            'cart'         => [ 'label' => 'Cart',          'icon' => 'shopping_cart' ],
            'cart_outline' => [ 'label' => 'Cart outline',  'icon' => 'shopping_cart' ],
            'bag'          => [ 'label' => 'Bag',           'icon' => 'shopping_bag' ],
            'bag_outline'  => [ 'label' => 'Bag outline',   'icon' => 'shopping_bag' ],
            'basket'       => [ 'label' => 'Basket',        'icon' => 'shopping_basket' ],
            'tote'         => [ 'label' => 'Tote',          'icon' => 'local_mall' ],
            'bag_thin'     => [ 'label' => 'Bag, thin lines', 'icon' => 'shopping_bag' ],
    ];
    const WISHLIST_ICONS = [
            'heart_outline' => [ 'label' => 'Heart outline', 'icon' => 'favorite_border' ],
            'heart'         => [ 'label' => 'Heart',         'icon' => 'favorite' ],
            'bookmark'      => [ 'label' => 'Bookmark',      'icon' => 'bookmark_border' ],
            'star'          => [ 'label' => 'Star',          'icon' => 'star_border' ],
    ];
    const MENU_ICONS = [
            'menu'      => [ 'label' => 'Three lines',  'icon' => 'menu' ],
            'menu_open' => [ 'label' => 'Lines with arrow', 'icon' => 'menu_open' ],
            'short'     => [ 'label' => 'Short lines',  'icon' => 'segment' ],
            'dots'      => [ 'label' => 'Dots',         'icon' => 'more_vert' ],
            'grid'      => [ 'label' => 'Grid',         'icon' => 'apps' ],
            'thin'      => [ 'label' => 'Three thin lines', 'icon' => 'menu' ],
    ];

    const SEARCH_ICONS = [
            'search'        => [ 'label' => 'Magnifier',        'icon' => 'search' ],
            'manage_search' => [ 'label' => 'Magnifier & lines', 'icon' => 'manage_search' ],
            'travel'        => [ 'label' => 'Globe',            'icon' => 'travel_explore' ],
    ];

    /** The Sort block's dropdown arrow ('none': no arrow). */
    const DROPDOWN_ICONS = [
            'arrow_drop_down' => [ 'label' => 'Triangle',    'icon' => 'arrow_drop_down' ],
            'expand_more'     => [ 'label' => 'Chevron',     'icon' => 'expand_more' ],
            'unfold_more'     => [ 'label' => 'Up and down', 'icon' => 'unfold_more' ],
            'none'            => [ 'label' => 'No icon',     'icon' => '' ],
    ];

    /** The Filters Button block's icons ('none': text only). */
    const FILTER_ICONS = [
            'filter_list' => [ 'label' => 'Lines',    'icon' => 'filter_list' ],
            'tune'        => [ 'label' => 'Sliders',  'icon' => 'tune' ],
            'filter_alt'  => [ 'label' => 'Funnel',   'icon' => 'filter_alt' ],
            'none'        => [ 'label' => 'No icon',  'icon' => '' ],
    ];

    /** The Sort block's button icons ('none': text only). */
    const SORT_ICONS = [
            'sort'      => [ 'label' => 'Lines',   'icon' => 'sort' ],
            'swap_vert' => [ 'label' => 'Arrows',  'icon' => 'swap_vert' ],
            'tune'      => [ 'label' => 'Sliders', 'icon' => 'tune' ],
            'none'      => [ 'label' => 'No icon', 'icon' => '' ],
    ];

    /** Icon sets selectable by an `icon` field's `icon_set` key. */
    // Payment Icons block (keys match aura's src/utils/payment-icons.js).
    const PAYMENT_ICONS = [
            'visa' => 'Visa', 'mastercard' => 'Mastercard', 'amex' => 'American Express', 'diners' => 'Diners', 'isracard' => 'Isracard',
            'bit' => 'Bit', 'apple_pay' => 'Apple Pay', 'google_pay' => 'Google Pay', 'paypal' => 'PayPal',
    ];

    /** The Account widget's icons (header). */
    const ACCOUNT_ICONS = [
            'person_outline' => [ 'label' => 'Person outline', 'icon' => 'person_outline' ],
            'person'         => [ 'label' => 'Person',         'icon' => 'person' ],
            'account_circle' => [ 'label' => 'Person in a circle', 'icon' => 'account_circle' ],
            'login'          => [ 'label' => 'Sign in arrow',  'icon' => 'login' ],
            'person_thin'    => [ 'label' => 'Person, thin lines', 'icon' => 'person_outline' ],
    ];

    const ICON_SETS = [
            'account'   => self::ACCOUNT_ICONS,
            'advantage' => self::ADVANTAGE_ICONS,
            'general'   => self::GENERAL_ICONS,
            'cart'      => self::CART_ICONS,
            'wishlist'  => self::WISHLIST_ICONS,
            'menu'      => self::MENU_ICONS,
            'search'    => self::SEARCH_ICONS,
            'filter'    => self::FILTER_ICONS,
            'dropdown'  => self::DROPDOWN_ICONS,
            'sort'      => self::SORT_ICONS,
    ];

    /** Whether a header widget's drawer opens by swiping in from an edge of the screen (phones). */
    const SWIPE_OPTIONS = [ 'auto' => 'Automatic', 'none' => 'No', 'left' => 'From the left edge', 'right' => 'From the right edge' ];

    /**
     * A header widget's drawer (Menu, Mini Cart, Mini Wishlist): the standard one, or
     * sections the owner builds from blocks, kept in the widget's own `blocks`.
     */
    const DRAWER_CONTENT_OPTIONS = [ 'standard' => 'Standard', 'blocks' => 'Built from blocks', 'same' => 'Same as another widget' ];

    /** The most tabs a Tabs block with blocks holds, and the most sections in a drawer. */
    const MAX_HELD_SECTIONS = 10;

    /** Social Links networks — mirrored in the frontend's src/utils/builder-icons.js. */
    const SOCIAL_NETWORKS = [
            'facebook'  => 'Facebook',
            'instagram' => 'Instagram',
            'tiktok'    => 'TikTok',
            'x'         => 'X (Twitter)',
            'youtube'   => 'YouTube',
            'linkedin'  => 'LinkedIn',
            'pinterest' => 'Pinterest',
            'threads'   => 'Threads',
            'snapchat'  => 'Snapchat',
            'whatsapp'  => 'WhatsApp',
            'telegram'  => 'Telegram',
            'email'     => 'Email',
            'phone'     => 'Phone',
            'website'   => 'Website',
    ];

    /** Product Grid / Carousel product queries (resolved by the frontend via the Store API). */
    const PRODUCT_QUERY_TYPES = [
            'newest'       => 'Newest products',
            'on_sale'      => 'On sale',
            'featured'     => 'Featured (WooCommerce "featured" star)',
            'best_selling' => 'Best selling',
            'top_rated'    => 'Top rated',
            'category'     => 'From categories',
            'tag'          => 'With tags',
            'manual'       => 'Hand-picked products',
            // The cart's products' cross-sells (WooCommerce → product → Linked products), read
            // from the shopper's cart: for the cart drawer and the cart page.
            'cart'         => 'Suggestions for the cart',
            // The last 20 products the shopper viewed, kept in their browser (the page's own product left out).
            'recent'       => 'Recently viewed',
            'for_you'      => 'For you (from what the visitor viewed and bought)',
            // On the product page: others from the product's first category, else the newest
            // (what the Related Products block showed). On other pages: the newest.
            'related'      => 'Related to this page\'s product',
    ];

    /**
     * Product lists that show "Suggestions for the cart" or "Recently viewed" (Product Grid,
     * Cart Suggestions; the Carousel's copy also needs source = products): what shows when there are none.
     */
    const PRODUCT_LIST_EXTRAS = [
                'cart_fallback' => [ 'type' => 'select', 'label' => 'When There Are None', 'tab' => 'content', 'default' => 'newest',
                        'options' => [ 'newest' => 'The newest products', 'manual' => 'Products you choose', 'none' => 'Nothing' ],
                        'show_if' => [ 'query_type' => 'cart' ],
                        'help' => 'When the cart\'s products have no "Bought together" products (Products → a product → Bought together).' ],
                'empty_action' => [ 'type' => 'select', 'label' => 'Before Any Product Was Viewed', 'tab' => 'content', 'default' => 'hide_section',
                        'options' => [ 'hide_section' => 'Hide the section it is in', 'hide_block' => 'Hide only this block', 'message' => 'Show a message' ],
                        'show_if' => [ 'query_type' => [ 'recent', 'for_you' ] ],
                        'help' => 'Hiding the section hides its heading too. On a product page, the product being viewed never shows in the list.' ],
                'empty_text' => [ 'type' => 'text', 'label' => 'Message', 'tab' => 'content', 'default' => '', 'placeholder' => 'e.g. Products you view will show here',
                        'show_if' => [ 'query_type' => [ 'recent', 'for_you' ], 'empty_action' => 'message' ] ],
                'for_you_fallback' => [ 'type' => 'select', 'label' => 'When There Is Not Enough Interest Yet', 'tab' => 'content', 'default' => 'best_selling',
                        'options' => [ 'best_selling' => 'Best selling products', 'newest' => 'Newest products', 'none' => 'Nothing' ],
                        'show_if' => [ 'query_type' => 'for_you' ],
                        'help' => 'Uses what the visitor viewed, carted and bought (Marketing → Audiences on), or the products viewed in this browser.' ],
    ];
    const CAROUSEL_LIST_EXTRAS = [
                'cart_fallback' => [ 'type' => 'select', 'label' => 'When There Are None', 'tab' => 'content', 'default' => 'newest',
                        'options' => [ 'newest' => 'The newest products', 'manual' => 'Products you choose', 'none' => 'Nothing' ],
                        'show_if' => [ 'source' => 'products', 'query_type' => 'cart' ],
                        'help' => 'When the cart\'s products have no "Bought together" products (Products → a product → Bought together).' ],
                'empty_action' => [ 'type' => 'select', 'label' => 'Before Any Product Was Viewed', 'tab' => 'content', 'default' => 'hide_section',
                        'options' => [ 'hide_section' => 'Hide the section it is in', 'hide_block' => 'Hide only this block', 'message' => 'Show a message' ],
                        'show_if' => [ 'source' => 'products', 'query_type' => [ 'recent', 'for_you' ] ],
                        'help' => 'Hiding the section hides its heading too. On a product page, the product being viewed never shows in the list.' ],
                'empty_text' => [ 'type' => 'text', 'label' => 'Message', 'tab' => 'content', 'default' => '', 'placeholder' => 'e.g. Products you view will show here',
                        'show_if' => [ 'source' => 'products', 'query_type' => [ 'recent', 'for_you' ], 'empty_action' => 'message' ] ],
                'for_you_fallback' => [ 'type' => 'select', 'label' => 'When There Is Not Enough Interest Yet', 'tab' => 'content', 'default' => 'best_selling',
                        'options' => [ 'best_selling' => 'Best selling products', 'newest' => 'Newest products', 'none' => 'Nothing' ],
                        'show_if' => [ 'source' => 'products', 'query_type' => 'for_you' ],
                        'help' => 'Uses what the visitor viewed, carted and bought (Marketing → Audiences on), or the products viewed in this browser.' ],
    ];

    /** Field types a custom form can ask for (form block, form_type = custom). */
    const FORM_FIELD_TYPES = [
            'text'       => 'Text',
            'email'      => 'Email',
            'tel'        => 'Phone',
            'number'     => 'Number',
            'url'        => 'Website / URL',
            'date'       => 'Date',
            'textarea'   => 'Paragraph',
            'select'     => 'Dropdown',
            'radio'      => 'Radio buttons',
            'checkboxes' => 'Checkboxes (multiple)',
            'checkbox'   => 'Single checkbox (e.g. consent)',
    ];

    /** Form field types that need an `options` list. */
    /** The HTML block's code: at most this many bytes (a bigger tool lives on its own site and is shown by its address). */
    const HTML_BLOCK_MAX_BYTES = 102400;

    const FORM_FIELD_TYPES_WITH_OPTIONS = [ 'select', 'radio', 'checkboxes' ];

    /** Shared by the checkout blocks: a title and the card look. */
    const CHECKOUT_CARD_FIELDS = [
        'show_title' => [ 'type' => 'toggle', 'label' => 'Show the title', 'tab' => 'content', 'default' => true ],
        'card'       => [ 'type' => 'toggle', 'label' => 'In a card', 'tab' => 'style', 'default' => true,
                'help' => 'On: a thin border, padding and rounded corners, which the Style tab\'s Box, Border and Margin change. Off: none of them.' ],
        'ts:title'   => [ 'type' => 'text_style', 'label' => 'Title', 'default_font' => 'headings' ],
    ];
    /**
     * Which step a checkout block shows in when the checkout is in steps (`checkout.steps`).
     * Automatic: Details (sign in, contact, delivery or pickup, address, note), Delivery (the
     * delivery options), Payment (billing address, coupon, payment); the title, items, totals,
     * Order Summary and Place Order (Continue in the first steps) show in every step.
     */
    const CHECKOUT_STEP_FIELD = [];
    /**
     * The old per-block Step field's automatic choice (2026-11-11: the steps are containers in
     * the Checkout Steps block now). Used when a saved checkout is converted
     * (SB_Shop_Templates::checkout_steps_as_containers).
     */
    const CHECKOUT_AUTO_STEP = [
            'checkout_login' => 1, 'checkout_contact' => 1, 'checkout_delivery_mode' => 1, 'checkout_shipping_address' => 1, 'checkout_note' => 1,
            'checkout_shipping' => 2,
            'checkout_billing_address' => 3, 'checkout_coupon' => 3, 'checkout_payment' => 3,
    ];
    /** The most steps a Checkout Steps block holds. */
    const MAX_CHECKOUT_STEPS = 5;
    /** The cart page's Items and Totals: the same card, no title. */
    const CART_CARD_FIELD = [
        'card' => self::CHECKOUT_CARD_FIELDS['card'],
    ];
    /** The look of the checkout's input fields (contact, addresses, coupon). */
    const CHECKOUT_FIELD_LOOK = [
        'field_look' => [ 'type' => 'select', 'label' => 'Fields', 'tab' => 'style', 'default' => 'filled',
                'options' => [ 'filled' => 'Filled', 'outlined' => 'Outlined', 'standard' => 'Underlined', 'borderless' => 'Plain' ] ],
                'field_radius' => [ 'type' => 'length', 'label' => 'Field Corner Radius', 'tab' => 'style', 'placeholder' => 'e.g. 14px' ],
    ];

    /**
     * The Sign In / Sign Up forms (any page, popups, the header). Social
     * buttons show only when the store has that provider's public key
     * (published in branding.json `account`).
     */
    const AUTH_FORM_FIELDS = [
        'show_social' => [ 'type' => 'toggle', 'label' => 'Sign in with Google', 'tab' => 'content', 'default' => true,
                'help' => 'Shown only once Google sign-in is set up for your store.' ],
        'after'       => [ 'type' => 'select', 'label' => 'Afterwards', 'tab' => 'content', 'group' => 'After signing in', 'default' => 'stay',
                'options' => [ 'stay' => 'Stay on this page', 'account' => 'Go to My account', 'page' => 'Go to another page' ] ],
        'redirect_url' => [ 'type' => 'url', 'label' => 'Page', 'tab' => 'content', 'group' => 'After signing in', 'placeholder' => '/products',
                'show_if' => [ 'after' => 'page' ] ],
        'when_signed_in' => [ 'type' => 'select', 'label' => 'For Customers Already Signed In', 'tab' => 'content', 'default' => 'note',
                'options' => [ 'note' => 'Show "You\'re signed in"', 'hide' => 'Show nothing' ] ],
        'button_label' => [ 'type' => 'text', 'label' => 'Button Text', 'tab' => 'content', 'default' => '' ],
        'button_bg'    => [ 'type' => 'color', 'label' => 'Button Color', 'tab' => 'style', 'default' => '' ],
        'button_text'  => [ 'type' => 'color', 'label' => 'Button Text Color', 'tab' => 'style', 'default' => '' ],
    ];

    /** Where an account block shows on the My account page (the Account Menu switches parts). */
    const ACCOUNT_PART_FIELD = [
        'show_on' => [ 'type' => 'select', 'label' => 'Show On', 'tab' => 'content', 'default' => 'own',
                'options' => [ 'own' => 'Its own part of My account', 'always' => 'Every part of My account' ],
                'help' => 'The Account Menu opens one part at a time (Dashboard, My Orders, Account Details).' ],
    ];

    /** The Customer blocks: one detail of the signed-in shopper each, with the owner's words around it. */
    const CUSTOMER_FIELDS = [
        'before'     => [ 'type' => 'text', 'label' => 'Text Before', 'tab' => 'content', 'default' => '', 'placeholder' => 'e.g. Hello,' ],
        'after'      => [ 'type' => 'text', 'label' => 'Text After', 'tab' => 'content', 'default' => '', 'placeholder' => 'e.g. !' ],
        'guest_text' => [ 'type' => 'text', 'label' => 'Text For Visitors', 'tab' => 'content', 'group' => 'When there is nothing to show', 'default' => '', 'placeholder' => 'e.g. Welcome',
                'help' => 'For people who aren\'t signed in. Empty: they don\'t see this block.' ],
        'empty_text' => [ 'type' => 'text', 'label' => 'Text When It Is Missing', 'tab' => 'content', 'group' => 'When there is nothing to show', 'default' => '', 'placeholder' => 'e.g. Hello',
                'help' => 'For customers who haven\'t given this detail. Empty: they don\'t see this block.' ],
        'link_url'   => [ 'type' => 'url', 'label' => 'Link (optional)', 'tab' => 'content', 'default' => '', 'placeholder' => '/my-account' ],
        'tag'        => [ 'type' => 'select', 'label' => 'HTML Tag', 'tab' => 'content', 'default' => 'div',
                'options' => [ 'div' => 'Plain text', 'p' => 'Paragraph', 'h1' => 'H1', 'h2' => 'H2', 'h3' => 'H3', 'h4' => 'H4' ] ],
        'alignment'  => [ 'type' => 'select', 'label' => 'Alignment', 'tab' => 'style', 'responsive' => true, 'options' => self::ALIGN_OPTIONS, 'default' => 'default' ],
        'ts:text'    => [ 'type' => 'text_style', 'label' => 'Text' ],
        'ts:value'   => [ 'type' => 'text_style', 'label' => 'The Detail Itself', 'parts' => [ 'font', 'size', 'weight', 'color' ], 'gradient' => false ],
    ];

    /**
     * Whitelisted content-block types. `fields` describes the block's `data`
     * object (content + style tabs); BLOCK_COMMON_FIELDS describe its `style`
     * object. `section` is special-cased: no data, its `style` uses
     * SECTION_STYLE_FIELDS and it has its own `blocks[]`.
     *
     * Adding a block type = an entry here + a Vue component registered in the
     * frontend's SectionTemplate.vue `blockComponents` map.
     */
    const BLOCK_SCHEMA = [

            'section' => [
                    'label'  => 'Section (nested)',
                    'category' => 'layout',
                    'icon'   => 'columns',
                    'fields' => [],
            ],

            'heading' => [
                    'label'  => 'Heading',
                    'category' => 'basic',
                    'icon'   => 'heading',
                    'summary' => 'title',
                    'fields' => [
                            'title'    => [ 'type' => 'rich_text', 'label' => 'Title', 'tab' => 'content',
                                    'help' => 'To make words bold, write <strong>word</strong>. Also works: <em>, <span>, <br>.' ],
                            'subtitle' => [ 'type' => 'text', 'label' => 'Subtitle (optional)', 'tab' => 'content' ],
                            'tag'      => [ 'type' => 'select', 'label' => 'HTML Tag / Size', 'tab' => 'content', 'default' => 'h2',
                                    'options' => [ 'h1' => 'H1 — page title (use once per page)', 'h2' => 'H2 — large', 'h3' => 'H3 — medium', 'h4' => 'H4 — small', 'h5' => 'H5', 'h6' => 'H6' ] ],
                            'alignment' => [ 'type' => 'select', 'label' => 'Alignment', 'tab' => 'content', 'responsive' => true,
                                    'options' => self::ALIGN_OPTIONS, 'default' => 'default' ],
                            'ts:title' => [ 'type' => 'text_style', 'label' => 'Title', 'default_font' => 'headings', 'keys' => [ 'size' => 'font_size', 'weight' => 'font_weight' ], 'placeholders' => [ 'size' => 'e.g. 48px or 3rem' ] ],
                            // Gradient Text (owner, 2026-11-30): two or three colours; the fallback colour shows where a browser can't draw it.
                            'title_gradient'          => [ 'type' => 'toggle', 'label' => 'Gradient Text', 'tab' => 'style', 'group' => 'Title', 'text_style' => 'title', 'subgroup' => 'Gradient' ],
                            'title_gradient_from'     => [ 'type' => 'color', 'label' => 'Gradient Start', 'tab' => 'style', 'group' => 'Title', 'text_style' => 'title', 'subgroup' => 'Gradient', 'show_if' => [ 'title_gradient' => true ] ],
                            'title_gradient_mid'      => [ 'type' => 'color', 'label' => 'Gradient Middle (optional)', 'tab' => 'style', 'group' => 'Title', 'text_style' => 'title', 'subgroup' => 'Gradient', 'show_if' => [ 'title_gradient' => true ] ],
                            'title_gradient_to'       => [ 'type' => 'color', 'label' => 'Gradient End', 'tab' => 'style', 'group' => 'Title', 'text_style' => 'title', 'subgroup' => 'Gradient', 'show_if' => [ 'title_gradient' => true ] ],
                            'title_gradient_angle'    => [ 'type' => 'number', 'label' => 'Gradient Angle (°)', 'tab' => 'style', 'group' => 'Title', 'text_style' => 'title', 'subgroup' => 'Gradient', 'min' => 0, 'max' => 360, 'default' => 90, 'show_if' => [ 'title_gradient' => true ] ],
                            'title_gradient_fallback' => [ 'type' => 'color', 'label' => 'Fallback Color (older browsers)', 'tab' => 'style', 'group' => 'Title', 'text_style' => 'title', 'subgroup' => 'Gradient', 'show_if' => [ 'title_gradient' => true ],
                                    'help' => 'Shown where a browser can\'t draw gradient text, and in the accessibility tool\'s high contrast. Empty: the start color.' ],
                            'ts:subtitle' => [ 'type' => 'text_style', 'label' => 'Subtitle' ],
                    ],
            ],

            'text_block' => [
                    'label'  => 'Text',
                    'category' => 'basic',
                    'icon'   => 'editor-paragraph',
                    'summary' => 'text',
                    'fields' => [
                            'text'       => [ 'type' => 'html', 'label' => 'Text', 'tab' => 'content' ],
                            'alignment'  => [ 'type' => 'select', 'label' => 'Alignment', 'tab' => 'content', 'responsive' => true,
                                    'options' => self::ALIGN_OPTIONS, 'default' => 'default' ],
                            'ts:text' => [ 'type' => 'text_style', 'label' => 'Text', 'parts' => [ 'font', 'size', 'weight', 'line_height', 'color', 'spacing', 'case' ], 'keys' => [ 'font' => 'font', 'size' => 'font_size', 'weight' => 'font_weight', 'line_height' => 'line_height', 'color' => 'text_color' ] ],
                            // Gradient Text (owner, 2026-11-30): two or three colours; the fallback colour shows where a browser can't draw it.
                            'text_gradient'          => [ 'type' => 'toggle', 'label' => 'Gradient Text', 'tab' => 'style', 'group' => 'Text', 'text_style' => 'text', 'subgroup' => 'Gradient' ],
                            'text_gradient_from'     => [ 'type' => 'color', 'label' => 'Gradient Start', 'tab' => 'style', 'group' => 'Text', 'text_style' => 'text', 'subgroup' => 'Gradient', 'show_if' => [ 'text_gradient' => true ] ],
                            'text_gradient_mid'      => [ 'type' => 'color', 'label' => 'Gradient Middle (optional)', 'tab' => 'style', 'group' => 'Text', 'text_style' => 'text', 'subgroup' => 'Gradient', 'show_if' => [ 'text_gradient' => true ] ],
                            'text_gradient_to'       => [ 'type' => 'color', 'label' => 'Gradient End', 'tab' => 'style', 'group' => 'Text', 'text_style' => 'text', 'subgroup' => 'Gradient', 'show_if' => [ 'text_gradient' => true ] ],
                            'text_gradient_angle'    => [ 'type' => 'number', 'label' => 'Gradient Angle (°)', 'tab' => 'style', 'group' => 'Text', 'text_style' => 'text', 'subgroup' => 'Gradient', 'min' => 0, 'max' => 360, 'default' => 90, 'show_if' => [ 'text_gradient' => true ] ],
                            'text_gradient_fallback' => [ 'type' => 'color', 'label' => 'Fallback Color (older browsers)', 'tab' => 'style', 'group' => 'Text', 'text_style' => 'text', 'subgroup' => 'Gradient', 'show_if' => [ 'text_gradient' => true ],
                                    'help' => 'Shown where a browser can\'t draw gradient text, and in the accessibility tool\'s high contrast. Empty: the start color.' ],
                    ],
            ],

            // A discount code from Marketing → Discounts: its amount and end date show by themselves, it hides once it ends.
            // For one audience only: Advanced → Show To. (Type key kept from Codex's "Personalized Offer".)
            'personalized_offer' => [
                    'label' => 'Coupon',
                    'category' => 'shop',
                    'icon' => 'local_offer',
                    'summary' => 'coupon_code',
                    // Three parts (owner, 2026-11-26): the code (tap to copy), a copy button and an apply button, each with
                    // its own look; the buttons can be hidden. New blocks start with the code and the copy button only;
                    // saved blocks keep their title, text, amount and end date lines.
                    'start' => [ 'data' => [ 'title' => '', 'show_amount' => false, 'show_end' => false, 'apply' => false, 'code_look' => 'box', 'layout' => 'column', 'copy_style' => 'filled', 'copy_full' => true ] ],
                    'fields' => [
                            'coupon_code' => [ 'type' => 'coupon', 'label' => 'Discount Code', 'tab' => 'content', 'default' => '',
                                    'help' => 'Marketing → Discounts. To show it to one audience only: Advanced → Show To. A code can also go inside any heading or text: the "Code to copy" button there.' ],
                            'code_copy' => [ 'type' => 'toggle', 'label' => 'Tap the code to copy it', 'tab' => 'content', 'group' => 'The Code', 'default' => true ],
                            'code_hint' => [ 'type' => 'text', 'label' => 'Line Above The Code', 'tab' => 'content', 'group' => 'The Code', 'default' => '', 'placeholder' => 'e.g. Your code (empty: none)' ],
                            'show_copy' => [ 'type' => 'toggle', 'label' => 'Copy Button', 'tab' => 'content', 'group' => 'Buttons', 'default' => true ],
                            'button_label' => [ 'type' => 'text', 'label' => 'Copy Button Text', 'tab' => 'content', 'group' => 'Buttons', 'default' => 'Copy code', 'show_if' => [ 'show_copy' => true ] ],
                            'apply' => [ 'type' => 'toggle', 'label' => 'Apply To Cart Button', 'tab' => 'content', 'group' => 'Buttons', 'default' => true ],
                            'apply_label' => [ 'type' => 'text', 'label' => 'Apply Button Text', 'tab' => 'content', 'group' => 'Buttons', 'default' => 'Apply to my cart', 'show_if' => [ 'apply' => true ] ],
                            'title' => [ 'type' => 'text', 'label' => 'Title', 'tab' => 'content', 'group' => 'More Text', 'default' => 'A special offer for you' ],
                            'description' => [ 'type' => 'textarea', 'label' => 'Text', 'tab' => 'content', 'group' => 'More Text', 'default' => '' ],
                            'show_amount' => [ 'type' => 'toggle', 'label' => 'Show the discount (e.g. 10% off)', 'tab' => 'content', 'group' => 'More Text', 'default' => true ],
                            'show_end' => [ 'type' => 'toggle', 'label' => 'Show the end date', 'tab' => 'content', 'group' => 'More Text', 'default' => true ],
                            'layout' => [ 'type' => 'select', 'label' => 'Layout', 'tab' => 'style', 'default' => 'stack', 'options' => [ 'column' => 'One under the other', 'stack' => 'Text above, code and buttons in a row', 'row' => 'All side by side' ] ],
                            'alignment' => [ 'type' => 'select', 'label' => 'Alignment', 'tab' => 'style', 'options' => self::ALIGN_OPTIONS, 'default' => 'center' ],
                            'text_color' => [ 'type' => 'color', 'label' => 'Text Color', 'tab' => 'style' ],
                            'background' => [ 'type' => 'color', 'label' => 'Background', 'tab' => 'style' ],
                            'code_look' => [ 'type' => 'select', 'label' => 'Look', 'tab' => 'style', 'group' => 'The Code', 'default' => 'box',
                                    'options' => [ 'box' => 'Big, in a dashed box', 'tag' => 'Tag', 'plain' => 'Text with a dashed underline' ] ],
                            'code_border' => [ 'type' => 'color', 'label' => 'Border Color', 'tab' => 'style', 'group' => 'The Code' ],
                            'code_bg' => [ 'type' => 'color', 'label' => 'Background', 'tab' => 'style', 'group' => 'The Code' ],
                            'code_radius' => [ 'type' => 'length', 'label' => 'Corner Radius', 'tab' => 'style', 'group' => 'The Code', 'placeholder' => 'e.g. 12px' ],
                            'code_full' => [ 'type' => 'toggle', 'label' => 'Full width', 'tab' => 'style', 'group' => 'The Code', 'default' => false ],
                            'copy_style' => [ 'type' => 'select', 'label' => 'Style', 'tab' => 'style', 'group' => 'Copy Button', 'default' => 'outline',
                                    'options' => [ 'filled' => 'Filled', 'outline' => 'Outline', 'text' => 'Text only' ] ],
                            'button_color' => [ 'type' => 'color', 'label' => 'Color', 'tab' => 'style', 'group' => 'Copy Button', 'help' => 'Also the apply button\'s colour while that one has none.' ],
                            'copy_text_color' => [ 'type' => 'color', 'label' => 'Text Color', 'tab' => 'style', 'group' => 'Copy Button' ],
                            'copy_radius' => [ 'type' => 'length', 'label' => 'Corner Radius', 'tab' => 'style', 'group' => 'Copy Button', 'placeholder' => 'e.g. 999px for a pill' ],
                            'copy_full' => [ 'type' => 'toggle', 'label' => 'Full width', 'tab' => 'style', 'group' => 'Copy Button', 'default' => false ],
                            'apply_style' => [ 'type' => 'select', 'label' => 'Style', 'tab' => 'style', 'group' => 'Apply Button', 'default' => 'filled',
                                    'options' => [ 'filled' => 'Filled', 'outline' => 'Outline', 'text' => 'Text only' ] ],
                            'apply_color' => [ 'type' => 'color', 'label' => 'Color', 'tab' => 'style', 'group' => 'Apply Button' ],
                            'apply_text_color' => [ 'type' => 'color', 'label' => 'Text Color', 'tab' => 'style', 'group' => 'Apply Button' ],
                            'apply_radius' => [ 'type' => 'length', 'label' => 'Corner Radius', 'tab' => 'style', 'group' => 'Apply Button', 'placeholder' => 'e.g. 999px for a pill' ],
                            'apply_full' => [ 'type' => 'toggle', 'label' => 'Full width', 'tab' => 'style', 'group' => 'Apply Button', 'default' => false ],
                            'ts:code' => [ 'type' => 'text_style', 'label' => 'Code', 'parts' => [ 'font', 'size', 'weight', 'color', 'spacing', 'case' ] ],
                            'ts:title' => [ 'type' => 'text_style', 'label' => 'Title' ],
                            'ts:text' => [ 'type' => 'text_style', 'label' => 'Text' ],
                    ],
            ],

            // Appointments (Qwoo_Appointments): shoppers pick a service, a day and a time, then book or pay.
            'booking' => [
                    'label' => 'Booking',
                    'category' => 'shop',
                    'icon' => 'event',
                    'summary' => 'title',
                    'fields' => [
                            'service_id' => [ 'type' => 'service', 'label' => 'Service', 'tab' => 'content', 'default' => '',
                                    'help' => 'Appointments → Services. "All services": shoppers choose one first.' ],
                            'category' => [ 'type' => 'text', 'label' => 'Only This Group', 'tab' => 'content', 'default' => '', 'show_if' => [ 'service_id' => '' ],
                                    'help' => 'Empty: every service. Or a group name from your services, like "Hair".' ],
                            'title' => [ 'type' => 'text', 'label' => 'Title', 'tab' => 'content', 'default' => 'Book a time' ],
                            'show_description' => [ 'type' => 'toggle', 'label' => 'Show the service\'s description', 'tab' => 'content', 'default' => true ],
                            'show_prices' => [ 'type' => 'toggle', 'label' => 'Show prices', 'tab' => 'content', 'default' => true ],
                            'show_length' => [ 'type' => 'toggle', 'label' => 'Show how long it takes', 'tab' => 'content', 'default' => true ],
                            'button_text' => [ 'type' => 'text', 'label' => 'Book Button', 'tab' => 'content', 'default' => 'Book', 'placeholder' => 'Book' ],
                            'done_text' => [ 'type' => 'textarea', 'label' => 'Text After Booking', 'tab' => 'content', 'default' => '',
                                    'help' => 'Empty: the text from Appointments → Settings.' ],
                            'layout' => [ 'type' => 'select', 'label' => 'Calendar And Times', 'tab' => 'style', 'default' => 'side', 'responsive' => true,
                                    'options' => [ 'side' => 'Side by side', 'stack' => 'Times under the calendar' ] ],
                            // owner, 2026-11-26: a real month calendar on phones too, or a row of days everywhere.
                            'days_look' => [ 'type' => 'select', 'label' => 'Days', 'tab' => 'style', 'default' => 'auto',
                                    'options' => [ 'auto' => 'Calendar on computers, a row on phones', 'calendar' => 'Always a month calendar', 'row' => 'Always a row of days' ] ],
                            'taken_look' => [ 'type' => 'select', 'label' => 'Days And Times You Can\'t Book', 'tab' => 'style', 'default' => 'hide',
                                    'options' => [ 'hide' => 'Hide them', 'grey' => 'Show them in grey' ],
                                    'help' => 'Hide: only free times show (days with none stay faint in the month). Grey: taken times and closed days show in grey and can\'t be chosen.' ],
                            'taken_bg' => [ 'type' => 'color', 'label' => 'Grey Background', 'tab' => 'style', 'show_if' => [ 'taken_look' => 'grey' ] ],
                            'accent' => [ 'type' => 'color', 'label' => 'Chosen Day And Time', 'tab' => 'style', 'default' => 'global:secondary' ],
                            'card_bg' => [ 'type' => 'color', 'label' => 'Card Background', 'tab' => 'style' ],
                            'border_color' => [ 'type' => 'color', 'label' => 'Lines', 'tab' => 'style' ],
                            'ts:title' => [ 'type' => 'text_style', 'label' => 'Title' ],
                            'ts:text' => [ 'type' => 'text_style', 'label' => 'Text' ],
                    ],
            ],

            'image_block' => [
                    'label'  => 'Image(s)',
                    'category' => 'basic',
                    'icon'   => 'format-image',
                    'fields' => [
                            'images' => [ 'type' => 'repeater', 'label' => 'Images', 'tab' => 'content', 'max_items' => 12,
                                    'require' => 'image', 'title_field' => 'alt', 'item_label' => 'Image', 'add_label' => '+ Add Image',
                                    'fields' => [
                                            'image'    => [ 'type' => 'image', 'label' => 'Image' ],
                                            'alt'      => [ 'type' => 'text', 'label' => 'Alt Text', 'help' => 'Describe the image for screen readers and SEO.' ],
                                            'caption'  => [ 'type' => 'text', 'label' => 'Caption (optional)' ],
                                            'link_url' => [ 'type' => 'url', 'label' => 'Link URL (optional)', 'placeholder' => '/products or https://...' ],
                                            'aria_label' => [ 'type' => 'text', 'label' => 'Screen Reader Label (optional)', 'placeholder' => 'e.g. Shop necklaces', 'help' => 'What screen readers say for this link. Empty: its own text.' ],
                                            'new_tab'  => [ 'type' => 'toggle', 'label' => 'Open link in a new tab' ],
                                            'hover_image' => [ 'type' => 'image', 'label' => 'Second image (optional)',
                                                    'help' => 'Shown on hover when the Hover Effect is "Show the second image".' ],
                                            'solid_image' => [ 'type' => 'image', 'label' => 'Image on the solid header (optional)',
                                                    'help' => 'Header only: a fixed header that turns solid when the page scrolls shows this one instead (e.g. a dark logo).' ],
                                            'tags' => self::PRODUCT_TAGS_FIELD + [ 'image_field' => 'image' ],
                                    ],
                            ],
                            'hover_effect' => [ 'type' => 'select', 'label' => 'Hover Effect', 'tab' => 'style', 'group' => 'Hover', 'default' => 'none',
                                    'options' => [ 'none' => 'None', 'zoom' => 'Zoom in', 'darken' => 'Darken', 'swap' => 'Show the second image' ],
                                    'help' => 'Plays when the mouse is over an image, and on phones while a finger touches it.' ],
                            'layout'  => [ 'type' => 'select', 'label' => 'Layout', 'tab' => 'content', 'responsive' => true, 'default' => 'row',
                                    'options' => [ 'row' => 'Row (side by side)', 'grid' => 'Grid', 'stacked' => 'Stacked' ] ],
                            'columns' => [ 'type' => 'number', 'label' => 'Grid Columns', 'tab' => 'content', 'responsive' => true, 'min' => 1, 'max' => 6,
                                    'default' => [ 'desktop' => 3, 'tablet' => 2, 'mobile' => 1 ], 'show_if' => [ 'layout' => 'grid' ] ],
                            'gap'     => [ 'type' => 'length', 'label' => 'Gap Between Images', 'tab' => 'content', 'responsive' => true, 'placeholder' => '16px' ],

                            'image_width'  => [ 'type' => 'length', 'label' => 'Image Width', 'tab' => 'style', 'group' => 'Size', 'responsive' => true,
                                    'placeholder' => 'auto, 300px or 100%' ],
                            'image_max_width' => [ 'type' => 'length', 'label' => 'Image Max Width', 'tab' => 'style', 'group' => 'Size', 'responsive' => true, 'placeholder' => '100%' ],
                            'image_height' => [ 'type' => 'length', 'label' => 'Image Height', 'tab' => 'style', 'group' => 'Size', 'responsive' => true,
                                    'placeholder' => 'auto, 240px or 40vh' ],
                            'fill_height' => [ 'type' => 'select', 'label' => 'Match the Row Height', 'tab' => 'style', 'group' => 'Size', 'responsive' => true, 'default' => 'no',
                                    'options' => [ 'no' => 'No', 'yes' => 'Yes' ],
                                    'help' => 'The image takes the height of the row it sits in (set by the blocks beside it) and is cropped to fit. Where blocks stack, as on phones, it uses Image Height, else 240px.' ],
                            'aspect_ratio' => [ 'type' => 'select', 'label' => 'Aspect Ratio', 'tab' => 'style', 'group' => 'Size', 'responsive' => true, 'default' => 'auto',
                                    'options' => [ 'auto' => 'Original', '1/1' => 'Square (1:1)', '4/3' => '4:3', '3/2' => '3:2', '16/9' => '16:9', '3/4' => 'Portrait (3:4)', '2/3' => 'Portrait (2:3)' ],
                                    'help' => 'Ignored when a fixed Image Height is set.' ],
                            'object_fit'   => [ 'type' => 'select', 'label' => 'Fit', 'tab' => 'style', 'group' => 'Size', 'default' => 'cover',
                                    'options' => [ 'cover' => 'Cover (crop to fill)', 'contain' => 'Contain (show whole image)', 'fill' => 'Stretch', 'none' => 'None' ],
                                    'help' => 'How the image fills its box when both a width and a height/ratio are set.' ],
                            'alignment'    => [ 'type' => 'select', 'label' => 'Alignment', 'tab' => 'style', 'group' => 'Size', 'responsive' => true,
                                    'options' => self::ALIGN_OPTIONS, 'default' => 'center' ],
                            'border_radius' => [ 'type' => 'length', 'label' => 'Corner Radius', 'tab' => 'style', 'group' => 'Border', 'placeholder' => 'e.g. 8px' ],
                            'rotate' => [ 'type' => 'number', 'label' => 'Rotate (degrees)', 'tab' => 'style', 'group' => 'Size', 'responsive' => true, 'min' => -45, 'max' => 45, 'default' => 0,
                                    'help' => 'Tilts the images a little, e.g. 2 or -3. 0: straight.' ],
                            'svg_inline' => [ 'type' => 'toggle', 'label' => 'Draw SVG images as code', 'tab' => 'style', 'group' => 'SVG',
                                    'help' => 'SVG images become part of the page, so they can take a colour. Other images stay as they are.' ],
                            'svg_color' => [ 'type' => 'color', 'label' => 'Recolour SVG', 'tab' => 'style', 'group' => 'SVG', 'show_if' => [ 'svg_inline' => true ],
                                    'help' => 'Leave empty to keep the SVG\'s own colours.' ],
                            'svg_replay' => [ 'type' => 'select', 'label' => 'Play A Moving SVG Again', 'tab' => 'style', 'group' => 'SVG', 'default' => '', 'hide_if' => [ 'svg_inline' => true ],
                                    'options' => [ '' => 'No, only when the page opens', 'hover' => 'When pointed at', 'scroll' => 'When pointed at, and now and then while scrolling' ],
                                    'help' => 'For an SVG with movement in it, like a logo that swings. It stays still for people who turned off animations.' ],
                            'ts:caption' => [ 'type' => 'text_style', 'label' => 'Captions' ],
                    ],
            ],

            'button' => [
                    'label'  => 'Button',
                    'category' => 'basic',
                    'icon'   => 'button',
                    'summary' => 'text',
                    'fields' => [
                            'text'      => [ 'type' => 'text', 'label' => 'Button Text', 'tab' => 'content' ],
                            'click_action' => [ 'type' => 'select', 'label' => 'When Clicked', 'tab' => 'content', 'default' => 'link',
                                    'options' => [ 'link' => 'Open the link', 'add_to_cart' => 'Add a product to the cart', 'buy_now' => 'Add a product and go to checkout',
                                            'wishlist_to_cart' => 'Add the whole wishlist to the cart', 'close_drawer' => 'Close the drawer it\'s in',
                                            'checkout' => 'Go to checkout', 'cart_page' => 'Go to the cart page' ],
                                    'help' => '"Add the whole wishlist": hidden while the wishlist is empty. "Close the drawer": for a button inside a drawer, e.g. "Continue shopping". "Go to checkout" and "Go to the cart page": hidden while the cart is empty, and {total} in the text becomes the cart total.' ],
                            'product_current' => [ 'type' => 'toggle', 'label' => 'Use this page\'s product', 'tab' => 'content', 'default' => false, 'pages' => [ 'product' ],
                                    'show_if' => [ 'click_action' => [ 'add_to_cart', 'buy_now' ] ],
                                    'help' => 'On the product page: the product being viewed, with the options the shopper chose.' ],
                            'product_ids' => [ 'type' => 'products', 'label' => 'Product', 'tab' => 'content', 'max_items' => 1, 'show_if' => [ 'click_action' => [ 'add_to_cart', 'buy_now' ] ],
                                    'hide_if' => [ 'product_current' => true ],
                                    'help' => 'A product with options (sizes, colours) opens its page instead.' ],
                            'url'       => [ 'type' => 'url', 'label' => 'Link', 'tab' => 'content', 'placeholder' => '/products, #section-id or https://...', 'show_if' => [ 'click_action' => 'link' ] ],
                            'aria_label' => [ 'type' => 'text', 'label' => 'Screen Reader Label', 'tab' => 'advanced', 'group' => 'Accessibility', 'placeholder' => 'e.g. Shop necklaces', 'help' => 'What screen readers say for this link or button. Empty: its own text. In a Loop Template, {name} becomes the item\'s name.' ],
                            'new_tab'   => [ 'type' => 'toggle', 'label' => 'Open in a new tab', 'tab' => 'content', 'show_if' => [ 'click_action' => 'link' ] ],
                            'alignment' => [ 'type' => 'select', 'label' => 'Alignment', 'tab' => 'content', 'responsive' => true,
                                    'options' => self::ALIGN_OPTIONS + [ 'stretch' => 'Full width' ], 'default' => 'default' ],
                            'style'     => [ 'type' => 'select', 'label' => 'Style', 'tab' => 'style', 'group' => 'Button', 'subgroup' => 'Appearance', 'default' => 'primary',
                                    'options' => [ 'primary' => 'Primary (filled)', 'secondary' => 'Secondary (filled)', 'outline' => 'Outline', 'flat' => 'Text only', 'link' => 'Underlined link' ] ],
                            'size'      => [ 'type' => 'select', 'label' => 'Size', 'tab' => 'style', 'group' => 'Button', 'subgroup' => 'Appearance', 'default' => 'md',
                                    'options' => [ 'sm' => 'Small', 'md' => 'Medium', 'lg' => 'Large' ] ],
                            'btn_padding' => [ 'type' => 'sides', 'label' => 'Button Padding', 'tab' => 'style', 'group' => 'Button', 'subgroup' => 'Shape', 'responsive' => true,
                                    'help' => 'Space inside the button around its text. Replaces the size\'s padding where set (0 works too).' ],
                            'border_radius' => [ 'type' => 'length', 'corners' => true, 'help' => 'One size, or four for the corners in turn: 24px 4px 24px 4px.', 'label' => 'Corner Radius', 'tab' => 'style', 'group' => 'Button', 'subgroup' => 'Shape', 'placeholder' => 'e.g. 999px for a pill' ],
                            'bg_color'   => [ 'type' => 'color', 'label' => 'Background Color', 'tab' => 'style', 'group' => 'Button', 'subgroup' => 'Colors' ],
                            'bg_color2' => [ 'type' => 'color', 'label' => 'Second Background Color', 'tab' => 'style', 'group' => 'Button', 'subgroup' => 'Colors',
                                    'help' => 'Set it for a gradient from the first colour to this one.' ],
                            'gradient_angle' => [ 'type' => 'number', 'label' => 'Gradient Angle (°)', 'tab' => 'style', 'group' => 'Button', 'subgroup' => 'Colors', 'min' => 0, 'max' => 360, 'default' => 90 ],
                            'show_icon'  => [ 'type' => 'toggle', 'label' => 'Show an icon', 'tab' => 'content' ],
                            'icon'       => [ 'type' => 'icon', 'label' => 'Icon', 'tab' => 'content', 'icon_set' => 'general', 'default' => 'phone', 'show_if' => [ 'show_icon' => true ] ],
                            'custom_icon' => [ 'type' => 'image', 'accept' => 'svg', 'label' => 'Your Own Icon (SVG)', 'tab' => 'content', 'show_if' => [ 'icon' => 'custom' ] ],
                            'icon_position' => [ 'type' => 'select', 'label' => 'Icon Position', 'tab' => 'content', 'default' => 'start', 'show_if' => [ 'show_icon' => true ],
                                    'options' => [ 'start' => 'Before the text', 'end' => 'After the text' ] ],
                            'glass'      => [ 'type' => 'toggle', 'label' => 'Frosted glass', 'tab' => 'style', 'group' => 'Button', 'subgroup' => 'Colors', 'default' => false,
                                    'help' => 'For a see-through button over a picture or a film: blurs what is behind it and adds a thin line around it.' ],
                            'icon_edge'  => [ 'type' => 'toggle', 'label' => 'Icon at the button\'s edge', 'tab' => 'content', 'default' => false, 'show_if' => [ 'show_icon' => true ],
                                    'help' => 'For a wide button: the text stays in the middle and the icon sits at the end of the button.' ],
                            'icon_size'  => [ 'type' => 'length', 'label' => 'Icon Size', 'tab' => 'style', 'group' => 'Icon', 'placeholder' => '1.4em', 'show_if' => [ 'show_icon' => true ] ],
                            'icon_gap'   => [ 'type' => 'length', 'label' => 'Space Between Icon and Text', 'tab' => 'style', 'group' => 'Icon', 'responsive' => true, 'placeholder' => '12px', 'show_if' => [ 'show_icon' => true ] ],
                            'icon_align' => [ 'type' => 'select', 'label' => 'Icon Alignment', 'tab' => 'style', 'group' => 'Icon', 'responsive' => true, 'default' => '', 'show_if' => [ 'show_icon' => true ],
                                    'options' => [ '' => 'Default', 'start' => 'Top of the text', 'center' => 'Middle of the text', 'end' => 'Bottom of the text' ],
                                    'help' => 'Where the icon sits next to the text.' ],
                            'icon_offset' => [ 'type' => 'length', 'label' => 'Icon Offset', 'tab' => 'style', 'group' => 'Icon', 'responsive' => true, 'allow_negative' => true, 'placeholder' => '0px', 'show_if' => [ 'show_icon' => true ],
                                    'help' => 'Moves the icon up (minus) or down, e.g. -2px.' ],
                            'icon_color' => [ 'type' => 'color', 'label' => 'Icon Color', 'tab' => 'style', 'group' => 'Icon', 'show_if' => [ 'show_icon' => true ], 'help' => 'Empty: the text colour.' ],
                            'ts:label' => [ 'type' => 'text_style', 'label' => 'Button Text', 'default_font' => 'buttons', 'keys' => [ 'font' => 'font', 'size' => 'text_size', 'weight' => 'font_weight', 'color' => 'text_color' ] ],
                    ],
            ],

            // The owner's own HTML / CSS / JavaScript, or a tool from another site (owner, 2026-11-23, approved prototype
            // https://claude.ai/artifact/UCvQfa2ZvJDPu5qY1umTYt). The storefront never puts it in the page: it runs in a
            // sealed frame on its own address (aura HtmlBlock.vue + the openly-frames shell). AI apps add it only when the
            // owner asked for code or an outside tool and our blocks can't do it, and only after the owner's OK (yallaflow-ai).
            'html_block' => [
                    'label'    => 'HTML',
                    'category' => 'interactive',
                    'icon'     => 'code',
                    'fields'   => [
                            'source' => [ 'type' => 'select', 'label' => 'What To Show', 'tab' => 'content', 'default' => 'code',
                                    'options' => [ 'code' => 'Code', 'url' => 'A tool from another site (its address)' ] ],
                            'code'   => [ 'type' => 'code', 'label' => 'The Code', 'tab' => 'content', 'default' => '', 'max_bytes' => self::HTML_BLOCK_MAX_BYTES,
                                    'show_if' => [ 'source' => 'code' ],
                                    'help' => 'HTML, CSS and JavaScript. It runs in a closed box: it works, but it can\'t see the cart, the shopper\'s account or the rest of the page. If it breaks, only this block breaks.' ],
                            'url'    => [ 'type' => 'url', 'label' => 'Address Of The Tool', 'tab' => 'content', 'placeholder' => 'https://…',
                                    'show_if' => [ 'source' => 'url' ],
                                    'help' => 'A page the tool lets you embed (booking calendars, forms, maps…). If the site doesn\'t allow embedding, the box stays empty.' ],
                            'title'  => [ 'type' => 'text', 'label' => 'Name For Screen Readers', 'tab' => 'content', 'placeholder' => 'e.g. Coffee amount calculator',
                                    'help' => 'What screen readers say for this box.' ],
                            'height_mode' => [ 'type' => 'select', 'label' => 'Height', 'tab' => 'style', 'group' => 'Size', 'default' => 'auto', 'show_if' => [ 'source' => 'code' ],
                                    'options' => [ 'auto' => 'Fits the content', 'fixed' => 'Fixed height' ] ],
                            'height' => [ 'type' => 'length', 'label' => 'Fixed Height', 'tab' => 'style', 'group' => 'Size', 'responsive' => true, 'default' => '480px',
                                    'help' => 'Used with "Fixed height", and always for a tool from another site.' ],
                            'max_width' => [ 'type' => 'length', 'label' => 'Max Width', 'tab' => 'style', 'group' => 'Size', 'responsive' => true, 'placeholder' => 'e.g. 960px' ],
                            'use_theme' => [ 'type' => 'toggle', 'label' => 'Use the store\'s fonts and colours', 'tab' => 'style', 'group' => 'Look', 'default' => true, 'show_if' => [ 'source' => 'code' ],
                                    'help' => 'The code gets --store-font, --store-headings-font, --store-text, --store-primary and --store-secondary.' ],
                            'transparent' => [ 'type' => 'toggle', 'label' => 'Transparent background', 'tab' => 'style', 'group' => 'Look', 'default' => true, 'show_if' => [ 'source' => 'code' ] ],
                            'allow_forms'  => [ 'type' => 'toggle', 'label' => 'Allow forms', 'tab' => 'advanced', 'group' => 'What The Code May Do', 'default' => true,
                                    'help' => 'The code can send a form to its own service (a newsletter sign-up at another provider, say).' ],
                            'allow_popups' => [ 'type' => 'toggle', 'label' => 'Allow opening new windows', 'tab' => 'advanced', 'group' => 'What The Code May Do',
                                    'help' => 'For tools that open a payment or sign-in in a window of their own.' ],
                            'links_here'   => [ 'type' => 'toggle', 'label' => 'Links in the code open in this window', 'tab' => 'advanced', 'group' => 'What The Code May Do',
                                    'help' => 'Off: links open in a new tab.' ],
                    ],
            ],

            'spacer' => [
                    'label'  => 'Spacer',
                    'category' => 'layout',
                    'icon'   => 'image-flip-vertical',
                    'fields' => [
                            'height' => [ 'type' => 'length', 'label' => 'Height', 'tab' => 'content', 'responsive' => true, 'default' => '48px' ],
                    ],
            ],

            'form' => [
                    'label'  => 'Form',
                    'category' => 'interactive',
                    'icon'   => 'feedback',
                    'summary' => 'form_type',
                    'start'  => [ 'data' => [ 'to_inbox' => true ] ],
                    'fields' => [
                            'form_type' => [ 'type' => 'select', 'label' => 'Form Type', 'tab' => 'content', 'default' => 'newsletter',
                                    'options' => [ 'newsletter' => 'Newsletter signup', 'contact' => 'Contact form', 'custom' => 'Custom fields' ] ],
                            'collect_name' => [ 'type' => 'toggle', 'label' => 'Also ask for a name', 'tab' => 'content', 'show_if' => [ 'form_type' => 'newsletter' ] ],
                            'fields' => [ 'type' => 'repeater', 'label' => 'Fields', 'tab' => 'content', 'max_items' => 20,
                                    'require' => 'label', 'title_field' => 'label', 'item_label' => 'Field', 'add_label' => '+ Add Field',
                                    'show_if' => [ 'form_type' => 'custom' ],
                                    'fields' => [
                                            'key'         => [ 'type' => 'hidden' ],
                                            'label'       => [ 'type' => 'text', 'label' => 'Label' ],
                                            'field_type'  => [ 'type' => 'select', 'label' => 'Type', 'options' => self::FORM_FIELD_TYPES, 'default' => 'text' ],
                                            'placeholder' => [ 'type' => 'text', 'label' => 'Placeholder', 'show_if' => [ 'field_type' => [ 'text', 'email', 'tel', 'number', 'url', 'textarea' ] ] ],
                                            'options'     => [ 'type' => 'textarea', 'label' => 'Options (one per line)', 'show_if' => [ 'field_type' => self::FORM_FIELD_TYPES_WITH_OPTIONS ] ],
                                            'required'    => [ 'type' => 'toggle', 'label' => 'Required' ],
                                            'width'       => [ 'type' => 'select', 'label' => 'Width', 'options' => [ 'full' => 'Full row', 'half' => 'Half row (desktop/tablet)' ], 'default' => 'full' ],
                                    ],
                            ],
                            'recipient_email' => [ 'type' => 'email', 'label' => 'Send Submissions To', 'tab' => 'content', 'private' => true,
                                    'help' => 'Leave empty to use the site admin email. Never published to the storefront.',
                                    'show_if' => [ 'form_type' => [ 'contact', 'custom' ] ] ],
                            'email_subject' => [ 'type' => 'text', 'label' => 'Email Subject', 'tab' => 'content', 'private' => true, 'default' => 'New form submission',
                                    'show_if' => [ 'form_type' => [ 'contact', 'custom' ] ] ],
                            // On: a message becomes a conversation in the dashboard's Inbox (Qwoo_Inbox) instead of a plain email.
                            // Off on forms saved before it (they keep emailing); new forms start with it on (`start`).
                            'to_inbox' => [ 'type' => 'toggle', 'label' => 'Collect In Your Inbox', 'tab' => 'content', 'private' => true,
                                    'help' => 'Messages arrive in Customers → Inbox in your dashboard, where you answer them, instead of a plain email. The form needs an Email field.',
                                    'show_if' => [ 'form_type' => [ 'contact', 'custom' ] ] ],
                            'submit_text' => [ 'type' => 'text', 'label' => 'Submit Button Text', 'tab' => 'content', 'default' => 'Submit' ],
                            'success_message' => [ 'type' => 'text', 'label' => 'Success Message', 'tab' => 'content', 'default' => 'Thanks! We got your message.' ],

                            'field_style'  => [ 'type' => 'select', 'label' => 'Input Style', 'tab' => 'style', 'group' => 'Form', 'subgroup' => 'Layout', 'default' => 'outlined',
                                    'options' => [ 'outlined' => 'Outlined', 'filled' => 'Filled', 'standard' => 'Underlined' ] ],
                            'layout'       => [ 'type' => 'select', 'label' => 'Layout', 'tab' => 'style', 'group' => 'Form', 'subgroup' => 'Layout', 'responsive' => true, 'default' => 'stacked',
                                    'options' => [ 'stacked' => 'Stacked', 'inline' => 'Inline (fields + button on one row)' ] ],
                            'button_style' => [ 'type' => 'select', 'label' => 'Button Style', 'tab' => 'style', 'group' => 'Button', 'default' => 'primary',
                                    'options' => [ 'primary' => 'Primary (filled)', 'secondary' => 'Secondary (filled)', 'outline' => 'Outline' ] ],
                            'button_size'  => [ 'type' => 'select', 'label' => 'Button Size', 'tab' => 'style', 'group' => 'Button', 'default' => 'md',
                                    'options' => [ 'sm' => 'Small', 'md' => 'Medium', 'lg' => 'Large' ] ],
                            'button_align' => [ 'type' => 'select', 'label' => 'Button Alignment', 'tab' => 'style', 'group' => 'Button', 'responsive' => true,
                                    'options' => self::ALIGN_OPTIONS + [ 'stretch' => 'Full width' ], 'default' => 'default' ],
                            'max_width'    => [ 'type' => 'length', 'label' => 'Form Max Width', 'tab' => 'style', 'group' => 'Form', 'subgroup' => 'Layout', 'responsive' => true, 'placeholder' => 'e.g. 560px' ],
                            'accent_color'      => [ 'type' => 'color', 'label' => 'Accent Color', 'tab' => 'style', 'group' => 'Form', 'subgroup' => 'Colors', 'default' => 'global:secondary',
                                    'help' => 'Focused input borders, checked boxes/radios and the default button fill.' ],
                            'button_bg_color'   => [ 'type' => 'color', 'label' => 'Button Background', 'tab' => 'style', 'group' => 'Button' ],
                            'button_bg_color2' => [ 'type' => 'color', 'label' => 'Second Button Background', 'tab' => 'style', 'group' => 'Button',
                                    'help' => 'Set it for a gradient from the first colour to this one.' ],
                            'ts:label' => [ 'type' => 'text_style', 'label' => 'Labels', 'parts' => [ 'font', 'size', 'weight', 'line_height', 'color' ], 'gradient' => false ],
                            'ts:input' => [ 'type' => 'text_style', 'label' => 'Input Text', 'parts' => [ 'font', 'size', 'line_height', 'color' ], 'gradient' => false ],
                            'ts:button' => [ 'type' => 'text_style', 'label' => 'Button Text', 'default_font' => 'buttons', 'keys' => [ 'size' => 'button_text_size', 'color' => 'button_text_color' ] ],
                            'ts:message' => [ 'type' => 'text_style', 'label' => 'Thank-You Message', 'parts' => [ 'font', 'size', 'line_height', 'color' ] ],
                    ],
            ],

            /* ---- Data-driven widgets (fetch/render their own items) ---- */

            'featured_products' => [
                    'label'  => 'Featured Products',
                    'category' => 'shop',
                    'icon'   => 'products',
                    'fields' => [
                            'product_ids'    => [ 'type' => 'products', 'label' => 'Products', 'tab' => 'content' ],
                            'exclude_current' => [ 'type' => 'toggle', 'label' => 'Leave out this page\'s product', 'tab' => 'content', 'default' => true, 'pages' => [ 'product' ],
                                    'help' => 'On the product page: the product being viewed isn\'t shown in this list.' ],
                            'card_template' => [ 'type' => 'loop_template', 'loop' => 'product', 'label' => 'Loop Template', 'tab' => 'content', 'default' => '' ],
                            'items_per_view' => [ 'type' => 'number', 'label' => 'Products Per Slide', 'tab' => 'content', 'responsive' => true, 'min' => 1, 'max' => 6,
                                    'default' => [ 'desktop' => 3, 'tablet' => 2, 'mobile' => 1 ] ],
                    ],
            ],
            /* ---- Dynamic blocks: only on their template page ('pages'), showing that page's content ---- */

            /* ---- Loop template blocks: only in a card template of their kind (LOOP_TYPES), showing that card's item ---- */
            'lp_image' => [
                    'label' => 'Product Image', 'category' => 'dynamic', 'pages' => [ 'loop_product' ], 'icon' => 'format-image',
                    'fields' => self::LOOP_IMAGE_FIELDS + [
                            'show_badge' => [ 'type' => 'toggle', 'label' => 'Show the Sale / Sold out label', 'tab' => 'content', 'default' => true ],
                            // Marketing → Deals: the deal's own text on the product ("1+1"), under the Sale label.
                            'deal_badge' => [ 'type' => 'toggle', 'label' => 'Show Deal Labels', 'tab' => 'content', 'default' => true ],
                            'badge_position' => [ 'type' => 'select', 'label' => 'Label Position', 'tab' => 'content', 'default' => 'top-start', 'show_if' => [ 'show_badge' => true ],
                                    'options' => [ 'top-start' => 'Top, start', 'top-end' => 'Top, end', 'bottom-start' => 'Bottom, start', 'bottom-end' => 'Bottom, end' ] ],
                            'badge_text' => [ 'type' => 'select', 'label' => 'Sale Label Shows', 'tab' => 'content', 'default' => 'sale', 'show_if' => [ 'show_badge' => true ],
                                    'options' => [ 'sale' => 'The word "Sale"', 'percent' => 'The discount in percent' ] ],
                            'badge_format' => [ 'type' => 'text', 'label' => 'Percent Label Text', 'tab' => 'content', 'default' => '', 'placeholder' => '{percent}% off',
                                    'show_if' => [ 'badge_text' => 'percent' ], 'help' => '{percent} becomes the number.' ],
                            'badge_bg' => [ 'type' => 'color', 'label' => 'Label Color', 'tab' => 'style', 'group' => 'Label', 'show_if' => [ 'show_badge' => true ] ],
                            'badge_bg2' => [ 'type' => 'color', 'label' => 'Second Label Color', 'tab' => 'style', 'group' => 'Label',
                                    'help' => 'Set it for a gradient from the first colour to this one.' ],
                            'badge_color' => [ 'type' => 'color', 'label' => 'Label Text Color', 'tab' => 'style', 'group' => 'Label', 'show_if' => [ 'show_badge' => true ] ],
                            'badge_radius' => [ 'type' => 'length', 'label' => 'Label Corner Radius', 'tab' => 'style', 'group' => 'Label', 'placeholder' => '4px', 'show_if' => [ 'show_badge' => true ] ],
                            'show_wishlist' => [ 'type' => 'toggle', 'label' => 'Show the wishlist heart', 'tab' => 'content' ],
                            'show_share' => [ 'type' => 'toggle', 'label' => 'Show a share button', 'tab' => 'content',
                                    'help' => 'Opens the phone\'s share menu; on computers it copies the product\'s link.' ],
                            'icons_style' => [ 'type' => 'select', 'label' => 'Heart and Share Look', 'tab' => 'style', 'group' => 'Label', 'default' => 'plain',
                                    'options' => [ 'plain' => 'Plain icons', 'outline' => 'Round outlined buttons' ] ],
                            'icons_color' => [ 'type' => 'color', 'label' => 'Heart and Share Color', 'tab' => 'style', 'group' => 'Label' ],
                    ],
            ],
            'lp_title' => [
                    'label' => 'Product Name', 'category' => 'dynamic', 'pages' => [ 'loop_product' ], 'icon' => 'title',
                    'fields' => self::LOOP_TEXT_FIELDS + [ 'ts:text' => [ 'type' => 'text_style', 'label' => 'Name', 'default_font' => 'headings', 'parts' => self::LOOP_TEXT_PARTS ] ],
            ],
            'lp_price' => [
                    'label' => 'Product Price', 'category' => 'dynamic', 'pages' => [ 'loop_product' ], 'icon' => 'products',
                    'fields' => [
                            'variable_price' => [ 'type' => 'select', 'label' => 'Products With Options Show', 'tab' => 'content', 'default' => 'range',
                                    'options' => [ 'range' => 'The lowest and highest price', 'from' => '"From" and the lowest price', 'lowest' => 'The lowest price only' ] ],
                            'show_old' => [ 'type' => 'toggle', 'label' => 'Show the old price when on sale', 'tab' => 'content', 'default' => true ],
                            'align' => [ 'type' => 'select', 'label' => 'Alignment', 'tab' => 'style', 'group' => 'Layout', 'responsive' => true, 'default' => 'default', 'options' => self::ALIGN_OPTIONS ],
                            'ts:price' => [ 'type' => 'text_style', 'label' => 'Price' ],
                            'ts:old' => [ 'type' => 'text_style', 'label' => 'Old Price', 'parts' => [ 'font', 'size', 'line_height', 'color' ] ],
                            'old_place' => [ 'type' => 'select', 'label' => 'Old Price Place', 'tab' => 'style', 'group' => 'Old price', 'default' => 'auto', 'options' => [ 'auto' => 'As the language reads (after in Hebrew)', 'before' => 'Before the price', 'after' => 'After the price' ], 'show_if' => [ 'show_old' => true ] ],
                            'old_gap'   => [ 'type' => 'length', 'label' => 'Space Between The Prices', 'tab' => 'style', 'group' => 'Old price', 'placeholder' => 'e.g. 6px', 'show_if' => [ 'show_old' => true ] ],
                    ],
            ],
            'lp_excerpt' => [
                    'label' => 'Product Short Description', 'category' => 'dynamic', 'pages' => [ 'loop_product' ], 'icon' => 'article',
                    'fields' => self::LOOP_TEXT_FIELDS + [ 'ts:text' => [ 'type' => 'text_style', 'label' => 'Text', 'parts' => self::LOOP_TEXT_PARTS ] ],
            ],
            'lp_category' => [
                    'label' => 'Product Category', 'category' => 'dynamic', 'pages' => [ 'loop_product' ], 'icon' => 'category',
                    'fields' => self::LOOP_TEXT_FIELDS + [ 'ts:text' => [ 'type' => 'text_style', 'label' => 'Text', 'parts' => self::LOOP_TEXT_PARTS ] ],
            ],
            'lp_attribute' => [
                    'label' => 'Product Detail', 'category' => 'dynamic', 'pages' => [ 'loop_product' ], 'icon' => 'tag', 'summary' => 'attribute',
                    'fields' => [
                            'attribute' => [ 'type' => 'details', 'label' => 'Details', 'tab' => 'content',
                                    'help' => 'Each detail shows as its own chip, in this order. A product without a detail just skips it.' ],
                            'direction' => [ 'type' => 'select', 'label' => 'Chips', 'tab' => 'content', 'responsive' => true, 'default' => 'row',
                                    'options' => [ 'row' => 'Side by side', 'column' => 'One under the other' ] ],
                            'show_name' => [ 'type' => 'toggle', 'label' => 'Show the name before the value', 'tab' => 'content', 'default' => true ],
                            'separator' => [ 'type' => 'text', 'label' => 'Between Name and Value', 'tab' => 'content', 'default' => ': ', 'show_if' => [ 'show_name' => true ] ],
                            'chip_bg' => [ 'type' => 'color', 'label' => 'Background', 'tab' => 'style', 'group' => 'Chip' ],
                            'chip_border' => [ 'type' => 'color', 'label' => 'Border Color', 'tab' => 'style', 'group' => 'Chip' ],
                            'chip_radius' => [ 'type' => 'length', 'label' => 'Corner Radius', 'tab' => 'style', 'group' => 'Chip', 'placeholder' => '999px' ],
                            'chip_padding' => [ 'type' => 'length', 'label' => 'Padding', 'tab' => 'style', 'group' => 'Chip', 'placeholder' => '2px 10px' ],
                            'chip_gap' => [ 'type' => 'length', 'label' => 'Space Between Chips', 'tab' => 'style', 'group' => 'Chip', 'responsive' => true, 'placeholder' => '6px' ],
                            'align' => [ 'type' => 'select', 'label' => 'Alignment', 'tab' => 'style', 'group' => 'Chip', 'responsive' => true, 'default' => 'default', 'options' => self::ALIGN_OPTIONS ],
                            'ts:text' => [ 'type' => 'text_style', 'label' => 'Text', 'parts' => self::LOOP_TEXT_PARTS ],
                    ],
            ],
            'lp_rating' => [
                    'label' => 'Product Rating', 'category' => 'dynamic', 'pages' => [ 'loop_product' ], 'icon' => 'star',
                    'fields' => [
                            'show_count' => [ 'type' => 'toggle', 'label' => 'Show the number of reviews', 'tab' => 'content', 'default' => true ],
                    ] + self::LOOP_STARS_FIELDS,
            ],
            'lp_cart' => [
                    'label' => 'Add to Cart Button', 'category' => 'dynamic', 'pages' => [ 'loop_product' ], 'icon' => 'cart',
                    'fields' => [
                            'text' => [ 'type' => 'text', 'label' => 'Button Text', 'tab' => 'content', 'default' => 'Add to cart', 'settings_link' => self::ZERO_PRICE_LINK ],
                            'action' => [ 'type' => 'select', 'label' => 'When Clicked', 'tab' => 'content', 'default' => 'add',
                                    'options' => [ 'add' => 'Add to the cart', 'buy_now' => 'Add and go to checkout ("Buy now")' ] ],
                            'options_text' => [ 'type' => 'text', 'label' => 'Text for products with options', 'tab' => 'content', 'default' => 'Choose options',
                                    'help' => 'Shown on products with options to choose, like sizes or colours.' ],
                            // Per screen size (2026-11-11). Cards saved before it: the popup.
                            'options_action' => [ 'type' => 'select', 'label' => 'Products With Options', 'tab' => 'content', 'default' => 'popup', 'responsive' => true,
                                    'options' => [ 'popup' => 'Choose in a popup', 'page' => 'Open the product page' ],
                                    'help' => 'The popup shows the product\'s photos and options, so shoppers add it without leaving the list: a sheet from the bottom on phones, a window on computers. Gift cards always open their page.' ],
                            'aria_label' => [ 'type' => 'text', 'label' => 'Screen Reader Label', 'tab' => 'advanced', 'group' => 'Accessibility', 'placeholder' => 'e.g. Shop necklaces', 'help' => 'What screen readers say for this link or button. Empty: its own text. In a Loop Template, {name} becomes the item\'s name.' ],
                            'button_style' => [ 'type' => 'select', 'label' => 'Style', 'tab' => 'style', 'group' => 'Button', 'default' => 'primary',
                                    'options' => [ 'primary' => 'Filled (main colour)', 'secondary' => 'Filled (second colour)', 'outline' => 'Outline', 'link' => 'Text link' ] ],
                            'icon' => [ 'type' => 'select', 'label' => 'Icon', 'tab' => 'content', 'default' => 'none',
                                    'options' => [ 'none' => 'No icon', 'add' => 'Plus', 'bag' => 'Bag', 'cart' => 'Cart' ] ],
                            'icon_only' => [ 'type' => 'toggle', 'label' => 'Icon only (round button)', 'tab' => 'content', 'hide_if' => [ 'icon' => 'none' ],
                                    'help' => 'The text is kept for screen readers.' ],
                            'icon_position' => [ 'type' => 'select', 'label' => 'Icon Position', 'tab' => 'content', 'default' => 'start', 'hide_if' => [ 'icon' => 'none' ],
                                    'options' => [ 'start' => 'Before the text', 'end' => 'After the text' ] ],
                            'full_width' => [ 'type' => 'toggle', 'label' => 'Full width', 'tab' => 'style', 'group' => 'Button' ],
                            'radius' => [ 'type' => 'length', 'label' => 'Corner Radius', 'tab' => 'style', 'group' => 'Button', 'placeholder' => 'e.g. 4px' ],
                            'round_size' => [ 'type' => 'length', 'label' => 'Round Button Size', 'tab' => 'style', 'group' => 'Button', 'placeholder' => '44px', 'show_if' => [ 'icon_only' => true ] ],
                            'icon_size' => [ 'type' => 'length', 'label' => 'Icon Size', 'tab' => 'style', 'group' => 'Button', 'placeholder' => '20px', 'hide_if' => [ 'icon' => 'none' ] ],
                            'icon_gap' => [ 'type' => 'length', 'label' => 'Space Between Icon and Text', 'tab' => 'style', 'group' => 'Button', 'responsive' => true, 'placeholder' => '8px', 'hide_if' => [ 'icon' => 'none' ] ],
                            'icon_align' => [ 'type' => 'select', 'label' => 'Icon Alignment', 'tab' => 'style', 'group' => 'Button', 'responsive' => true, 'default' => '', 'hide_if' => [ 'icon' => 'none' ],
                                    'options' => [ '' => 'Default', 'start' => 'Top of the text', 'center' => 'Middle of the text', 'end' => 'Bottom of the text' ],
                                    'help' => 'Where the icon sits next to the text.' ],
                            'icon_offset' => [ 'type' => 'length', 'label' => 'Icon Offset', 'tab' => 'style', 'group' => 'Button', 'responsive' => true, 'allow_negative' => true, 'placeholder' => '0px', 'hide_if' => [ 'icon' => 'none' ],
                                    'help' => 'Moves the icon up (minus) or down, e.g. -2px.' ],
                            'btn_bg' => [ 'type' => 'color', 'label' => 'Button Color', 'tab' => 'style', 'group' => 'Button', 'help' => 'Empty: the style\'s colour.' ],
                            'btn_bg2' => [ 'type' => 'color', 'label' => 'Second Button Color', 'tab' => 'style', 'group' => 'Button',
                                    'help' => 'Set it for a gradient from the first colour to this one.' ],
                            'gradient_angle' => [ 'type' => 'number', 'label' => 'Gradient Angle (°)', 'tab' => 'style', 'group' => 'Button', 'min' => 0, 'max' => 360, 'default' => 90 ],
                            'btn_border' => [ 'type' => 'color', 'label' => 'Outline Color', 'tab' => 'style', 'group' => 'Button', 'show_if' => [ 'button_style' => 'outline' ] ],
                            'align' => [ 'type' => 'select', 'label' => 'Alignment', 'tab' => 'style', 'group' => 'Button', 'responsive' => true, 'default' => 'default', 'options' => self::ALIGN_OPTIONS ],
                            'ts:label' => [ 'type' => 'text_style', 'label' => 'Button Text', 'default_font' => 'buttons' ],
                    ],
            ],

            'lc_image' => [
                    'label' => 'Category Image', 'category' => 'dynamic', 'pages' => [ 'loop_category' ], 'icon' => 'format-image',
                    'fields' => self::LOOP_IMAGE_FIELDS,
            ],
            'lc_name' => [
                    'label' => 'Category Name', 'category' => 'dynamic', 'pages' => [ 'loop_category' ], 'icon' => 'title',
                    'fields' => self::LOOP_TEXT_FIELDS + [ 'ts:text' => [ 'type' => 'text_style', 'label' => 'Name', 'default_font' => 'headings', 'parts' => self::LOOP_TEXT_PARTS ] ],
            ],
            'lc_count' => [
                    'label' => 'Number of Products', 'category' => 'dynamic', 'pages' => [ 'loop_category' ], 'icon' => 'products',
                    'fields' => [
                            'format' => [ 'type' => 'text', 'label' => 'Text', 'tab' => 'content', 'default' => '{count} products', 'help' => '{count} becomes the number.' ],
                    ] + self::LOOP_TEXT_FIELDS + [ 'ts:text' => [ 'type' => 'text_style', 'label' => 'Text', 'parts' => self::LOOP_TEXT_PARTS ] ],
            ],
            'lc_description' => [
                    'label' => 'Category Description', 'category' => 'dynamic', 'pages' => [ 'loop_category' ], 'icon' => 'article',
                    'fields' => self::LOOP_TEXT_FIELDS + [ 'ts:text' => [ 'type' => 'text_style', 'label' => 'Text', 'parts' => self::LOOP_TEXT_PARTS ] ],
            ],

            'lpo_image' => [
                    'label' => 'Post Cover Image', 'category' => 'dynamic', 'pages' => [ 'loop_post' ], 'icon' => 'format-image',
                    'fields' => self::LOOP_IMAGE_FIELDS,
            ],
            'lpo_title' => [
                    'label' => 'Post Title', 'category' => 'dynamic', 'pages' => [ 'loop_post' ], 'icon' => 'title',
                    'fields' => self::LOOP_TEXT_FIELDS + [ 'ts:text' => [ 'type' => 'text_style', 'label' => 'Title', 'default_font' => 'headings', 'parts' => self::LOOP_TEXT_PARTS ] ],
            ],
            'lpo_date' => [
                    'label' => 'Post Date', 'category' => 'dynamic', 'pages' => [ 'loop_post' ], 'icon' => 'event',
                    'fields' => self::LOOP_TEXT_FIELDS + [ 'ts:text' => [ 'type' => 'text_style', 'label' => 'Text', 'parts' => self::LOOP_TEXT_PARTS ] ],
            ],
            'lpo_excerpt' => [
                    'label' => 'Post Summary', 'category' => 'dynamic', 'pages' => [ 'loop_post' ], 'icon' => 'article',
                    'fields' => self::LOOP_TEXT_FIELDS + [ 'ts:text' => [ 'type' => 'text_style', 'label' => 'Text', 'parts' => self::LOOP_TEXT_PARTS ] ],
            ],
            'lpo_category' => [
                    'label' => 'Post Category', 'category' => 'dynamic', 'pages' => [ 'loop_post' ], 'icon' => 'category',
                    'fields' => self::LOOP_TEXT_FIELDS + [ 'ts:text' => [ 'type' => 'text_style', 'label' => 'Text', 'parts' => self::LOOP_TEXT_PARTS ] ],
            ],

            'lr_stars' => [
                    'label' => 'Review Stars', 'category' => 'dynamic', 'pages' => [ 'loop_review' ], 'icon' => 'star',
                    'fields' => self::LOOP_STARS_FIELDS,
            ],
            'lr_text' => [
                    'label' => 'Review Text', 'category' => 'dynamic', 'pages' => [ 'loop_review' ], 'icon' => 'format-quote',
                    'fields' => [
                            'quotes' => [ 'type' => 'toggle', 'label' => 'Add quotation marks', 'tab' => 'content' ],
                    ] + self::LOOP_TEXT_FIELDS + [ 'ts:text' => [ 'type' => 'text_style', 'label' => 'Text', 'parts' => self::LOOP_TEXT_PARTS ] ],
            ],
            'lr_name' => [
                    'label' => 'Reviewer Name', 'category' => 'dynamic', 'pages' => [ 'loop_review' ], 'icon' => 'title',
                    'fields' => self::LOOP_TEXT_FIELDS + [ 'ts:text' => [ 'type' => 'text_style', 'label' => 'Name', 'parts' => self::LOOP_TEXT_PARTS ] ],
            ],
            'lr_verified' => [
                    'label' => 'Verified Buyer Label', 'category' => 'dynamic', 'pages' => [ 'loop_review' ], 'icon' => 'check',
                    'fields' => [
                            'text' => [ 'type' => 'text', 'label' => 'Text', 'tab' => 'content', 'default' => 'Verified buyer',
                                    'help' => 'Shows only on reviews marked "Verified buyer".' ],
                    ] + self::LOOP_TEXT_FIELDS + [ 'ts:text' => [ 'type' => 'text_style', 'label' => 'Text', 'parts' => self::LOOP_TEXT_PARTS ] ],
            ],
            'lr_product' => [
                    'label' => 'Reviewed Product Link', 'category' => 'dynamic', 'pages' => [ 'loop_review' ], 'icon' => 'products',
                    'fields' => [
                            'suffix' => [ 'type' => 'text', 'label' => 'Text after the name', 'tab' => 'content', 'default' => ' ↗' ],
                    ] + self::LOOP_TEXT_FIELDS + [ 'ts:text' => [ 'type' => 'text_style', 'label' => 'Text', 'parts' => self::LOOP_TEXT_PARTS ] ],
            ],


            'post_title' => [
                    'label'  => 'Post Title',
                    'category' => 'dynamic',
                    'pages'  => [ 'blog_post' ],
                    'icon'   => 'title',
                    'fields' => [
                            'tag'   => [ 'type' => 'select', 'label' => 'Heading Level', 'tab' => 'content', 'default' => 'h1',
                                    'options' => [ 'h1' => 'H1 (recommended)', 'h2' => 'H2' ] ],
                            'align' => [ 'type' => 'select', 'label' => 'Alignment', 'tab' => 'style', 'default' => 'default', 'options' => self::ALIGN_OPTIONS ],
                            'ts:title' => [ 'type' => 'text_style', 'label' => 'Title', 'default_font' => 'headings' ],
                    ],
            ],
            'post_meta' => [
                    'label'  => 'Post Date & Categories',
                    'category' => 'dynamic',
                    'pages'  => [ 'blog_post' ],
                    'icon'   => 'event',
                    'fields' => [
                            'show_date'       => [ 'type' => 'toggle', 'label' => 'Show the date', 'tab' => 'content', 'default' => true ],
                            'show_categories' => [ 'type' => 'toggle', 'label' => 'Show the categories', 'tab' => 'content', 'default' => true ],
                            'align'           => [ 'type' => 'select', 'label' => 'Alignment', 'tab' => 'style', 'default' => 'default', 'options' => self::ALIGN_OPTIONS ],
                            'ts:meta' => [ 'type' => 'text_style', 'label' => 'Text', 'parts' => [ 'font', 'size', 'line_height', 'color', 'spacing', 'case' ] ],
                    ],
            ],
            'post_featured_image' => [
                    'label'  => 'Post Cover Image',
                    'category' => 'dynamic',
                    'pages'  => [ 'blog_post' ],
                    'icon'   => 'image',
                    'fields' => [
                            'ratio'   => [ 'type' => 'select', 'label' => 'Shape', 'tab' => 'content', 'default' => '',
                                    'options' => [ '' => 'As uploaded', '16/9' => 'Wide (16:9)', '4/3' => '4:3', '1/1' => 'Square' ] ],
                            'rounded' => [ 'type' => 'toggle', 'label' => 'Rounded corners', 'tab' => 'style', 'default' => true ],
                    ],
            ],
            'post_content' => [
                    'label'  => 'Post Content',
                    'category' => 'dynamic',
                    'pages'  => [ 'blog_post' ],
                    'icon'   => 'notes',
                    'fields' => [],
            ],
            'post_more' => [
                    'label'  => 'More Posts To Read',
                    'category' => 'dynamic',
                    'pages'  => [ 'blog_post' ],
                    'icon'   => 'article',
                    'fields' => [
                            'title' => [ 'type' => 'text', 'label' => 'Heading', 'tab' => 'content', 'default' => 'More to read' ],
                            'count' => [ 'type' => 'number', 'label' => 'Posts', 'tab' => 'content', 'min' => 1, 'max' => 3, 'default' => 3 ],
                            'ts:heading' => [ 'type' => 'text_style', 'label' => 'Heading', 'default_font' => 'headings' ],
                            'ts:card_title' => [ 'type' => 'text_style', 'label' => 'Post Titles', 'default_font' => 'headings' ],
                    ],
            ],
            'post_back' => [
                    'label'  => 'Back To Blog Link',
                    'category' => 'dynamic',
                    'pages'  => [ 'blog_post' ],
                    'icon'   => 'arrow-back',
                    'fields' => [
                            'label' => [ 'type' => 'text', 'label' => 'Text', 'tab' => 'content', 'default' => '← Blog' ],
                            'ts:link' => [ 'type' => 'text_style', 'label' => 'Link Text' ],
                    ],
            ],
            'post_author' => [
                    'label'  => 'Post Author',
                    'category' => 'dynamic',
                    'pages'  => [ 'blog_post' ],
                    'icon'   => 'person',
                    'fields' => [
                            'prefix'     => [ 'type' => 'text', 'label' => 'Text before the name', 'tab' => 'content', 'default' => '', 'placeholder' => 'Written by' ],
                            'show_image' => [ 'type' => 'toggle', 'label' => 'Show the photo', 'tab' => 'content', 'default' => true ],
                            'show_bio'   => [ 'type' => 'toggle', 'label' => 'Show the bio', 'tab' => 'content', 'default' => false ],
                            'show_date'  => [ 'type' => 'toggle', 'label' => 'Show the date', 'tab' => 'content', 'default' => false ],
                            'link'       => [ 'type' => 'toggle', 'label' => 'Link to the author\'s page', 'tab' => 'content', 'default' => true,
                                    'help' => 'Only while author profiles are on (Blog → Authors).' ],
                            'image_size' => [ 'type' => 'number', 'label' => 'Photo Size (px)', 'tab' => 'style', 'min' => 16, 'max' => 200, 'default' => 44, 'responsive' => true ],
                            'align'      => [ 'type' => 'select', 'label' => 'Alignment', 'tab' => 'style', 'default' => 'default', 'options' => self::ALIGN_OPTIONS ],
                            'ts:name' => [ 'type' => 'text_style', 'label' => 'Name' ],
                            'ts:meta' => [ 'type' => 'text_style', 'label' => 'Bio and date', 'parts' => [ 'font', 'size', 'line_height', 'color', 'spacing', 'case' ] ],
                    ],
            ],
            'author_profile' => [
                    'label'  => 'Author Profile',
                    'category' => 'dynamic',
                    'pages'  => [ 'blog_author' ],
                    'icon'   => 'person',
                    'fields' => [
                            'show_image' => [ 'type' => 'toggle', 'label' => 'Show the photo', 'tab' => 'content', 'default' => true ],
                            'show_name'  => [ 'type' => 'toggle', 'label' => 'Show the name', 'tab' => 'content', 'default' => true ],
                            'show_bio'   => [ 'type' => 'toggle', 'label' => 'Show the bio', 'tab' => 'content', 'default' => true ],
                            'show_count' => [ 'type' => 'toggle', 'label' => 'Show the number of posts', 'tab' => 'content', 'default' => true ],
                            'layout'     => [ 'type' => 'select', 'label' => 'Layout', 'tab' => 'style', 'default' => 'row', 'responsive' => true,
                                    'options' => [ 'row' => 'Photo beside the text', 'column' => 'Photo above the text' ] ],
                            'image_size' => [ 'type' => 'number', 'label' => 'Photo Size (px)', 'tab' => 'style', 'min' => 32, 'max' => 400, 'default' => 120, 'responsive' => true ],
                            'align'      => [ 'type' => 'select', 'label' => 'Alignment', 'tab' => 'style', 'default' => 'default', 'options' => self::ALIGN_OPTIONS ],
                            'ts:name' => [ 'type' => 'text_style', 'label' => 'Name', 'default_font' => 'headings' ],
                            'ts:bio' => [ 'type' => 'text_style', 'label' => 'Bio', 'parts' => [ 'font', 'size', 'line_height', 'color', 'spacing', 'case' ] ],
                    ],
            ],
            'authors_list' => [
                    'label'  => 'Authors Grid',
                    'category' => 'dynamic',
                    'pages'  => [ 'blog_authors' ],
                    'icon'   => 'grid',
                    'fields' => [
                            'title'      => [ 'type' => 'text', 'label' => 'Heading', 'tab' => 'content', 'default' => '', 'placeholder' => 'Authors' ],
                            'columns'    => [ 'type' => 'number', 'label' => 'Authors Per Row', 'tab' => 'content', 'responsive' => true, 'min' => 1, 'max' => 6,
                                    'default' => [ 'desktop' => 3, 'tablet' => 2, 'mobile' => 1 ] ],
                            'show_image' => [ 'type' => 'toggle', 'label' => 'Show the photos', 'tab' => 'content', 'default' => true ],
                            'show_bio'   => [ 'type' => 'toggle', 'label' => 'Show the bios', 'tab' => 'content', 'default' => true ],
                            'show_count' => [ 'type' => 'toggle', 'label' => 'Show the number of posts', 'tab' => 'content', 'default' => true ],
                            'image_size' => [ 'type' => 'number', 'label' => 'Photo Size (px)', 'tab' => 'style', 'min' => 32, 'max' => 300, 'default' => 96, 'responsive' => true ],
                            'align'      => [ 'type' => 'select', 'label' => 'Alignment', 'tab' => 'style', 'default' => 'center', 'options' => self::ALIGN_OPTIONS ],
                            'ts:heading' => [ 'type' => 'text_style', 'label' => 'Heading', 'default_font' => 'headings' ],
                            'ts:name' => [ 'type' => 'text_style', 'label' => 'Names', 'default_font' => 'headings' ],
                            'ts:bio' => [ 'type' => 'text_style', 'label' => 'Bios', 'parts' => [ 'font', 'size', 'line_height', 'color', 'spacing', 'case' ] ],
                    ],
            ],
            'blog_title' => [
                    'label'  => 'Blog Title',
                    'category' => 'dynamic',
                    'pages'  => [ 'blog', 'blog_author' ],
                    'icon'   => 'title',
                    'fields' => [
                            'title'            => [ 'type' => 'text', 'label' => 'Title on /blog', 'tab' => 'content', 'default' => 'Blog',
                                    'help' => 'A category page shows the category\'s name, an author\'s page the author\'s name.' ],
                            'show_description' => [ 'type' => 'toggle', 'label' => 'Show the category\'s description', 'tab' => 'content', 'default' => true ],
                            'align'            => [ 'type' => 'select', 'label' => 'Alignment', 'tab' => 'style', 'default' => 'default', 'options' => self::ALIGN_OPTIONS ],
                            'ts:title' => [ 'type' => 'text_style', 'label' => 'Title', 'default_font' => 'headings' ],
                            'ts:desc' => [ 'type' => 'text_style', 'label' => 'Description', 'parts' => [ 'font', 'size', 'line_height', 'color', 'spacing', 'case' ] ],
                    ],
            ],
            'blog_categories' => [
                    'label'  => 'Blog Category Links',
                    'category' => 'dynamic',
                    'pages'  => [ 'blog', 'blog_author' ],
                    'icon'   => 'category',
                    'fields' => [
                            'all_label' => [ 'type' => 'text', 'label' => 'Label for all posts', 'tab' => 'content', 'default' => 'All' ],
                            'ts:link' => [ 'type' => 'text_style', 'label' => 'Links', 'parts' => [ 'font', 'size', 'weight', 'line_height' ] ],
                    ],
            ],
            'blog_posts' => [
                    'label'  => 'Blog Posts Grid',
                    'category' => 'dynamic',
                    'pages'  => [ 'blog', 'blog_author' ],
                    'icon'   => 'grid',
                    'fields' => [
                            'per_page'     => [ 'type' => 'number', 'label' => 'Posts per page', 'tab' => 'content', 'min' => 1, 'max' => 24, 'default' => 9 ],
                            'card_template' => [ 'type' => 'loop_template', 'loop' => 'post', 'label' => 'Loop Template', 'tab' => 'content', 'default' => '' ],
                            'columns'      => [ 'type' => 'number', 'label' => 'Posts Per Row', 'tab' => 'content', 'responsive' => true, 'min' => 1, 'max' => 4,
                                    'default' => [ 'desktop' => 3, 'tablet' => 2, 'mobile' => 1 ] ],
                            'show_excerpt' => [ 'type' => 'toggle', 'label' => 'Show the summary', 'tab' => 'content', 'default' => true ],
                            'show_date'    => [ 'type' => 'toggle', 'label' => 'Show the date', 'tab' => 'content', 'default' => true ],
                            'show_image'   => [ 'type' => 'toggle', 'label' => 'Show the cover image', 'tab' => 'content', 'default' => true ],
                            'ts:card_title' => [ 'type' => 'text_style', 'label' => 'Post Titles', 'default_font' => 'headings' ],
                            'ts:excerpt' => [ 'type' => 'text_style', 'label' => 'Summaries', 'parts' => [ 'font', 'size', 'line_height', 'color', 'spacing', 'case' ] ],
                    ],
            ],

            /* ---- Shop pages (SHOP_TEMPLATE_PAGES): what the page shows. Empty texts = the built-in one in the page's language. ---- */

            'product_breadcrumbs' => [
                    'label' => 'Breadcrumbs', 'category' => 'dynamic', 'pages' => [ 'product' ], 'icon' => 'arrow-forward',
                    'fields' => [
                            'ts:link' => [ 'type' => 'text_style', 'label' => 'Text', 'parts' => [ 'font', 'size', 'weight', 'color', 'spacing', 'case' ] ],
                    ],
            ],
            'product_gallery' => [
                    'label' => 'Product Photos', 'category' => 'dynamic', 'pages' => [ 'product' ], 'icon' => 'format-image',
                    'fields' => [
                            // 'max' is how the block always worked: photos keep their shape, never taller than the height.
                            'height_mode' => [ 'type' => 'select', 'label' => 'Photo Height', 'tab' => 'content', 'default' => 'max',
                                    'options' => [ 'max' => 'Up to a height', 'fixed' => 'The same height for every photo', 'min' => 'At least a height', 'auto' => 'Each photo\'s own height' ] ],
                            'max_height' => [ 'type' => 'length', 'label' => 'Height', 'tab' => 'content', 'responsive' => true, 'units' => [ 'px', 'vh' ],
                                    'default' => [ 'desktop' => '400px' ], 'placeholder' => '400px', 'hide_if' => [ 'height_mode' => 'auto' ] ],
                            'fit'        => [ 'type' => 'select', 'label' => 'Photos In The Box', 'tab' => 'content', 'default' => 'contain',
                                    'options' => [ 'contain' => 'Whole photo', 'cover' => 'Fill the box (cropped)' ], 'show_if' => [ 'height_mode' => [ 'fixed', 'min' ] ] ],
                            'show_arrows' => [ 'type' => 'toggle', 'label' => 'Arrows', 'tab' => 'content', 'default' => true ],
                            'show_dots'   => [ 'type' => 'toggle', 'label' => 'Dots', 'tab' => 'content', 'default' => true,
                                    'help' => 'Turn off when the page has a Product Thumbnails block.' ],
                            'zoom'       => [ 'type' => 'toggle', 'label' => 'Open photos full screen on click', 'tab' => 'content', 'default' => true ],
                            // A product with a 3D model (product.model_3d): a "View in 3D" button over the photos opens it (aura Model3dViewer).
                            'view_3d'    => [ 'type' => 'toggle', 'label' => 'View in 3D button (products with a 3D model)', 'tab' => 'content', 'default' => true ],
                            'view_3d_ar' => [ 'type' => 'toggle', 'label' => 'See it in your room (AR) on phones', 'tab' => 'content', 'default' => false, 'show_if' => [ 'view_3d' => true ] ],
                            'photo_bg'   => [ 'type' => 'color', 'label' => 'Background Behind Photos', 'tab' => 'style', 'default' => '' ],
                            'rounded'    => [ 'type' => 'toggle', 'label' => 'Rounded corners', 'tab' => 'style', 'default' => false ],
                    ],
            ],
            'product_thumbnails' => [
                    'label' => 'Product Thumbnails', 'category' => 'dynamic', 'pages' => [ 'product' ], 'icon' => 'format-image',
                    'fields' => [
                            'direction' => [ 'type' => 'select', 'label' => 'Direction', 'tab' => 'content', 'responsive' => true, 'default' => 'row',
                                    'options' => [ 'row' => 'In a row', 'column' => 'In a column' ],
                                    'help' => 'Put the block above, below or beside the Product Photos block (a column next to it).' ],
                            'size'      => [ 'type' => 'length', 'label' => 'Thumbnail Size', 'tab' => 'style', 'group' => 'Thumbnails', 'subgroup' => 'Size and layout', 'responsive' => true, 'units' => [ 'px' ], 'placeholder' => '72px' ],
                            'ratio'     => [ 'type' => 'select', 'label' => 'Shape', 'tab' => 'style', 'group' => 'Thumbnails', 'subgroup' => 'Size and layout', 'default' => 'square',
                                    'options' => [ 'square' => 'Square', 'portrait' => 'Tall (3:4)', 'landscape' => 'Wide (4:3)' ] ],
                            'fit'       => [ 'type' => 'select', 'label' => 'Photos In The Thumbnail', 'tab' => 'style', 'group' => 'Thumbnails', 'subgroup' => 'Size and layout', 'default' => 'cover',
                                    'options' => [ 'cover' => 'Fill (cropped)', 'contain' => 'Whole photo' ] ],
                            'gap'       => [ 'type' => 'length', 'label' => 'Space Between', 'tab' => 'style', 'group' => 'Thumbnails', 'subgroup' => 'Size and layout', 'responsive' => true, 'units' => [ 'px' ], 'placeholder' => '8px' ],
                            'align'     => [ 'type' => 'select', 'label' => 'Alignment', 'tab' => 'style', 'group' => 'Thumbnails', 'subgroup' => 'Size and layout', 'default' => 'default', 'options' => self::ALIGN_OPTIONS ],
                            'radius'    => [ 'type' => 'length', 'label' => 'Corner Radius', 'tab' => 'style', 'group' => 'Thumbnails', 'subgroup' => 'Look', 'placeholder' => '8px' ],
                            'bg'        => [ 'type' => 'color', 'label' => 'Background', 'tab' => 'style', 'group' => 'Thumbnails', 'subgroup' => 'Look', 'default' => '' ],
                            'border_color' => [ 'type' => 'color', 'label' => 'Border Color', 'tab' => 'style', 'group' => 'Thumbnails', 'subgroup' => 'Look', 'default' => '' ],
                            'active_color' => [ 'type' => 'color', 'label' => 'Chosen Thumbnail Border', 'tab' => 'style', 'group' => 'Chosen thumbnail', 'default' => 'global:secondary' ],
                            'active_width' => [ 'type' => 'length', 'label' => 'Chosen Border Width', 'tab' => 'style', 'group' => 'Chosen thumbnail', 'units' => [ 'px' ], 'placeholder' => '2px' ],
                            'dim'       => [ 'type' => 'toggle', 'label' => 'Fade the other thumbnails', 'tab' => 'style', 'group' => 'Chosen thumbnail', 'default' => true ],
                            'max_visible' => [ 'type' => 'number', 'label' => 'Thumbnails Before Scrolling', 'tab' => 'content', 'min' => 0, 'max' => 20, 'default' => 0,
                                    'help' => '0 = all of them, wrapping onto more lines. Any other number: that many, then they scroll.' ],
                    ],
            ],
            'product_title' => [
                    'label' => 'Product Name', 'category' => 'dynamic', 'pages' => [ 'product' ], 'icon' => 'title',
                    'fields' => [
                            'tag'   => [ 'type' => 'select', 'label' => 'Heading Level', 'tab' => 'content', 'default' => 'h1', 'options' => [ 'h1' => 'H1 (recommended)', 'h2' => 'H2' ] ],
                            'align' => [ 'type' => 'select', 'label' => 'Alignment', 'tab' => 'style', 'default' => 'default', 'options' => self::ALIGN_OPTIONS ],
                            'ts:title' => [ 'type' => 'text_style', 'label' => 'Name', 'default_font' => 'headings' ],
                    ],
            ],
            'product_rating' => [
                    'label' => 'Product Rating', 'category' => 'dynamic', 'pages' => [ 'product' ], 'icon' => 'star',
                    'fields' => [
                            'show_count' => [ 'type' => 'toggle', 'label' => 'Show the number of reviews', 'tab' => 'content', 'default' => true ],
                            'star_color' => [ 'type' => 'color', 'label' => 'Star Color', 'tab' => 'style', 'default' => '' ],
                            'ts:text'    => [ 'type' => 'text_style', 'label' => 'Text', 'parts' => [ 'font', 'size', 'color' ] ],
                    ],
            ],
            'product_categories' => [
                    'label' => 'Product Categories', 'category' => 'dynamic', 'pages' => [ 'product' ], 'icon' => 'category',
                    'fields' => [
                            'display'  => [ 'type' => 'select', 'label' => 'Show As', 'tab' => 'content', 'default' => 'chips', 'options' => [ 'chips' => 'Labels', 'links' => 'Links' ] ],
                            'chip_bg'  => [ 'type' => 'color', 'label' => 'Label Color', 'tab' => 'style', 'default' => '', 'show_if' => [ 'display' => 'chips' ] ],
                            'ts:text'  => [ 'type' => 'text_style', 'label' => 'Text', 'parts' => [ 'font', 'size', 'weight', 'color', 'spacing', 'case' ] ],
                    ],
            ],
            'product_price' => [
                    'label' => 'Product Price', 'category' => 'dynamic', 'pages' => [ 'product' ], 'icon' => 'products',
                    'fields' => [
                            'align'    => [ 'type' => 'select', 'label' => 'Alignment', 'tab' => 'style', 'default' => 'default', 'options' => self::ALIGN_OPTIONS ],
                            'ts:price' => [ 'type' => 'text_style', 'label' => 'Price' ],
                            'old_place' => [ 'type' => 'select', 'label' => 'Old Price Place', 'tab' => 'style', 'group' => 'Old price', 'default' => 'auto', 'options' => [ 'auto' => 'As the language reads (after in Hebrew)', 'before' => 'Before the price', 'after' => 'After the price' ] ],
                            'old_gap'   => [ 'type' => 'length', 'label' => 'Space Between The Prices', 'tab' => 'style', 'group' => 'Old price', 'placeholder' => 'e.g. 6px' ],
                            'deal_badge'    => [ 'type' => 'toggle', 'label' => 'Show Deal Labels', 'tab' => 'content', 'default' => true ],
                            'cashback'      => [ 'type' => 'toggle', 'label' => 'Show The Cashback For This Price', 'tab' => 'content', 'default' => false,
                                    'help' => 'Marketing → Cashback on: "You\'ll get ₪X back as credit", worked out from the price (and the chosen option). Shoppers who aren\'t signed in get a sign-in link.' ],
                            'cashback_text' => [ 'type' => 'text', 'label' => 'Cashback Text', 'tab' => 'content', 'default' => '', 'show_if' => [ 'cashback' => true ],
                                    'help' => 'Empty = the built-in text. {amount} = the credit.' ],
                            'ts:cashback'   => [ 'type' => 'text_style', 'label' => 'Cashback Text', 'parts' => [ 'font', 'size', 'weight', 'color' ], 'show_if' => [ 'cashback' => true ] ],
                            'cashback_link' => [ 'type' => 'url', 'label' => 'Sign-in Link', 'tab' => 'content', 'default' => '', 'placeholder' => '/my-account',
                                    'help' => 'Where "Sign in or create an account" goes for shoppers who aren\'t signed in. Empty = My account. A popup link (#popup:…) opens that popup.',
                                    'show_if' => [ 'cashback' => true ] ],
                    ],
            ],
            'product_description' => [
                    'label' => 'Product Description', 'category' => 'dynamic', 'pages' => [ 'product' ], 'icon' => 'article',
                    'fields' => [
                            'source'  => [ 'type' => 'select', 'label' => 'Show', 'tab' => 'content', 'default' => 'full', 'options' => [ 'full' => 'The description', 'short' => 'The short description' ] ],
                            'ts:text' => [ 'type' => 'text_style', 'label' => 'Text', 'parts' => [ 'font', 'size', 'line_height', 'color', 'spacing' ] ],
                    ],
            ],
            'product_stock' => [
                    'label' => 'Stock Note', 'category' => 'dynamic', 'pages' => [ 'product' ], 'icon' => 'info',
                    'fields' => [
                            'low_at'    => [ 'type' => 'number', 'label' => 'Say "only a few left" below', 'tab' => 'content', 'min' => 0, 'max' => 1000, 'default' => 10,
                                    'help' => '0 = never. Shown when the product keeps count of its stock.' ],
                            'low_color' => [ 'type' => 'color', 'label' => 'Low Stock Color', 'tab' => 'style', 'default' => '' ],
                            'ts:text'   => [ 'type' => 'text_style', 'label' => 'Text', 'parts' => [ 'font', 'size', 'weight', 'color' ] ],
                    ],
            ],
            'product_add_to_cart' => [
                    'label' => 'Add To Cart', 'category' => 'dynamic', 'pages' => [ 'product' ], 'icon' => 'cart',
                    'fields' => [
                            'choice_style'        => [ 'type' => 'select', 'label' => 'Product Options As', 'tab' => 'content', 'default' => 'select',
                                    'options' => [ 'select' => 'A list to choose from', 'buttons' => 'Buttons', 'cards' => 'Cards (one per line)' ],
                                    'help' => 'For products with options (sizes, colours).' ],
                            'swatch_look'         => [ 'type' => 'select', 'label' => 'Values With A Colour As', 'tab' => 'content', 'default' => 'dots',
                                    'options' => [ 'dots' => 'Circles', 'named' => 'Circles with names', 'chips' => 'Buttons with a colour dot' ],
                                    'help' => 'Option values you gave a colour in Products → Attributes show as colour swatches.' ],
                            'same_price_text'     => [ 'type' => 'text', 'label' => 'Text On Options That Don\'t Change The Price', 'tab' => 'content', 'default' => '', 'placeholder' => 'e.g. No extra charge',
                                    'help' => 'Options that change the price show it. Options that don\'t (like a coffee type when only the weight changes the price) show this text. Empty: nothing.',
                                    'hide_if' => [ 'choice_style' => 'select' ] ],
                            'choice_color'        => [ 'type' => 'color', 'label' => 'Chosen Option Color', 'tab' => 'style', 'group' => 'Options', 'default' => '', 'hide_if' => [ 'choice_style' => 'select' ] ],
                            'choice_radius'       => [ 'type' => 'length', 'label' => 'Option Corner Radius', 'tab' => 'style', 'group' => 'Options', 'placeholder' => '12px', 'hide_if' => [ 'choice_style' => 'select' ] ],
                            'show_quantity'       => [ 'type' => 'toggle', 'label' => 'Show the quantity', 'tab' => 'content', 'default' => true ],
                            // 2026-12-14: same box as the cart rows. Empty = rounded frame, 44px.
                            'qty_look'            => [ 'type' => 'select', 'label' => 'Quantity Box', 'tab' => 'style', 'group' => 'Quantity', 'default' => 'round', 'options' => [ 'round' => 'Rounded frame', 'square' => 'Square frame', 'filled' => 'Filled', 'plain' => 'No frame' ], 'show_if' => [ 'show_quantity' => true ] ],
                            'qty_color'           => [ 'type' => 'color', 'label' => 'Quantity Box Color', 'tab' => 'style', 'group' => 'Quantity', 'default' => '', 'show_if' => [ 'show_quantity' => true ] ],
                            'qty_height'          => [ 'type' => 'length', 'label' => 'Quantity Box Height', 'tab' => 'style', 'group' => 'Quantity', 'placeholder' => 'e.g. 44px', 'show_if' => [ 'show_quantity' => true ] ],
                            'button_label'        => [ 'type' => 'text', 'label' => 'Button Text', 'tab' => 'content', 'default' => '', 'placeholder' => 'Add to Cart', 'settings_link' => self::ZERO_PRICE_LINK ],
                            'icon'                => [ 'type' => 'select', 'label' => 'Icon', 'tab' => 'content', 'default' => 'none',
                                    'options' => [ 'none' => 'No icon', 'add' => 'Plus', 'bag' => 'Bag', 'cart' => 'Cart' ] ],
                            'icon_position'       => [ 'type' => 'select', 'label' => 'Icon Position', 'tab' => 'content', 'default' => 'start', 'hide_if' => [ 'icon' => 'none' ],
                                    'options' => [ 'start' => 'Before the text', 'end' => 'After the text' ] ],
                            'icon_size'           => [ 'type' => 'length', 'label' => 'Icon Size', 'tab' => 'style', 'group' => 'Icon', 'placeholder' => '20px', 'hide_if' => [ 'icon' => 'none' ] ],
                            'icon_gap'            => [ 'type' => 'length', 'label' => 'Space Between Icon and Text', 'tab' => 'style', 'group' => 'Icon', 'responsive' => true, 'placeholder' => '12px', 'hide_if' => [ 'icon' => 'none' ] ],
                            'icon_align' => [ 'type' => 'select', 'label' => 'Icon Alignment', 'tab' => 'style', 'group' => 'Icon', 'responsive' => true, 'default' => '', 'hide_if' => [ 'icon' => 'none' ],
                                    'options' => [ '' => 'Default', 'start' => 'Top of the text', 'center' => 'Middle of the text', 'end' => 'Bottom of the text' ],
                                    'help' => 'Where the icon sits next to the text.' ],
                            'icon_offset' => [ 'type' => 'length', 'label' => 'Icon Offset', 'tab' => 'style', 'group' => 'Icon', 'responsive' => true, 'allow_negative' => true, 'placeholder' => '0px', 'hide_if' => [ 'icon' => 'none' ],
                                    'help' => 'Moves the icon up (minus) or down, e.g. -2px.' ],
                            'show_quick_checkout' => [ 'type' => 'toggle', 'label' => 'Show a "Quick Checkout" button', 'tab' => 'content', 'default' => true ],
                            'quick_label'         => [ 'type' => 'text', 'label' => 'Quick Checkout Text', 'tab' => 'content', 'default' => '', 'placeholder' => 'Quick Checkout',
                                    'show_if' => [ 'show_quick_checkout' => true ] ],
                            'full_width'          => [ 'type' => 'toggle', 'label' => 'Full-width buttons', 'tab' => 'style', 'group' => 'Add to cart button', 'subgroup' => 'Layout', 'default' => false ],
                            'buttons_layout'      => [ 'type' => 'select', 'label' => 'Buttons', 'tab' => 'style', 'group' => 'Add to cart button', 'subgroup' => 'Layout', 'default' => 'auto',
                                    'options' => [ 'auto' => 'Side by side, their own width', 'equal' => 'Side by side, equal width', 'stack' => 'One under the other' ] ],
                            'button_radius'       => [ 'type' => 'length', 'label' => 'Button Corner Radius', 'tab' => 'style', 'group' => 'Add to cart button', 'subgroup' => 'Shape', 'placeholder' => 'e.g. 999px' ],
                            'btn_padding'         => [ 'type' => 'sides', 'label' => 'Button Padding', 'tab' => 'style', 'group' => 'Add to cart button', 'subgroup' => 'Shape', 'responsive' => true ],
                            'button_bg'           => [ 'type' => 'color', 'label' => 'Button Color', 'tab' => 'style', 'group' => 'Add to cart button', 'subgroup' => 'Colors', 'default' => '' ],
                            'button_bg2'          => [ 'type' => 'color', 'label' => 'Second Button Color', 'tab' => 'style', 'group' => 'Add to cart button', 'subgroup' => 'Colors', 'help' => 'Set it for a gradient.' ],
                            'button_style'        => [ 'type' => 'select', 'label' => 'Add To Cart Style', 'tab' => 'style', 'group' => 'Add to cart button', 'subgroup' => 'Colors', 'default' => 'filled',
                                    'options' => [ 'filled' => 'Filled', 'outline' => 'Outline' ] ],
                            'button_text'         => [ 'type' => 'color', 'label' => 'Button Text Color', 'tab' => 'style', 'group' => 'Add to cart button', 'subgroup' => 'Colors', 'default' => '' ],
                            'quick_bg'            => [ 'type' => 'color', 'label' => 'Quick Checkout Color', 'tab' => 'style', 'group' => 'Quick checkout button', 'default' => '', 'show_if' => [ 'show_quick_checkout' => true ] ],
                            'quick_text'          => [ 'type' => 'color', 'label' => 'Quick Checkout Text Color', 'tab' => 'style', 'group' => 'Quick checkout button', 'default' => '', 'show_if' => [ 'show_quick_checkout' => true ] ],
                            'quick_bg2'           => [ 'type' => 'color', 'label' => 'Second Quick Checkout Color', 'tab' => 'style', 'group' => 'Quick checkout button', 'show_if' => [ 'show_quick_checkout' => true ], 'help' => 'Set it for a gradient.' ],
                            'gradient_angle'      => [ 'type' => 'number', 'label' => 'Gradient Angle (°)', 'tab' => 'style', 'group' => 'Add to cart button', 'subgroup' => 'Colors', 'min' => 0, 'max' => 360, 'default' => 90 ],
                            'ts:button'           => [ 'type' => 'text_style', 'label' => 'Button Text', 'default_font' => 'buttons', 'parts' => [ 'font', 'size', 'weight', 'spacing', 'case' ] ],
                    ],
            ],
            // Sold-out products: "Notify me when it's back" (push, else email). Without this block on the
            // page, Add To Cart shows the same form with its built-in look.
            'product_back_in_stock' => [
                    'label' => 'Back In Stock Form', 'category' => 'dynamic', 'pages' => [ 'product' ], 'icon' => 'bell',
                    'fields' => [
                            'title'        => [ 'type' => 'text', 'label' => 'Heading', 'tab' => 'content', 'default' => '', 'placeholder' => 'Sold out for now',
                                    'help' => 'Shown only when the product is sold out.', 'settings_link' => self::BACK_FORM_LINK ],
                            'text'         => [ 'type' => 'text', 'label' => 'Text', 'tab' => 'content', 'default' => '', 'placeholder' => 'We\'ll let you know the moment it\'s back.' ],
                            'button_label' => [ 'type' => 'text', 'label' => 'Button Text', 'tab' => 'content', 'default' => '', 'placeholder' => 'Notify me when it\'s back' ],
                            'done_text'    => [ 'type' => 'text', 'label' => 'Text After Signing Up', 'tab' => 'content', 'default' => '', 'placeholder' => 'Done! We\'ll let you know when it\'s back.' ],
                            'email_title'  => [ 'type' => 'text', 'label' => 'Email Option Heading', 'tab' => 'content', 'default' => '', 'placeholder' => 'Or get an email instead',
                                    'help' => 'Shown only when notifications can\'t work on the shopper\'s device.' ],
                            'email_button' => [ 'type' => 'text', 'label' => 'Email Button Text', 'tab' => 'content', 'default' => '', 'placeholder' => 'Email me' ],
                            'align'        => [ 'type' => 'select', 'label' => 'Alignment', 'tab' => 'style', 'group' => 'Layout', 'responsive' => true, 'default' => 'default', 'options' => self::ALIGN_OPTIONS ],
                            'full_width'   => [ 'type' => 'toggle', 'label' => 'Full-width button', 'tab' => 'style', 'group' => 'Button', 'subgroup' => 'Layout', 'default' => true ],
                            'button_style' => [ 'type' => 'select', 'label' => 'Button Style', 'tab' => 'style', 'group' => 'Button', 'subgroup' => 'Colors', 'default' => 'outline',
                                    'options' => [ 'filled' => 'Filled', 'outline' => 'Outline' ] ],
                            'button_bg'    => [ 'type' => 'color', 'label' => 'Button Color', 'tab' => 'style', 'group' => 'Button', 'subgroup' => 'Colors', 'default' => '' ],
                            'button_text'  => [ 'type' => 'color', 'label' => 'Button Text Color', 'tab' => 'style', 'group' => 'Button', 'subgroup' => 'Colors', 'default' => '', 'show_if' => [ 'button_style' => 'filled' ] ],
                            'button_radius' => [ 'type' => 'length', 'label' => 'Button Corner Radius', 'tab' => 'style', 'group' => 'Button', 'subgroup' => 'Shape', 'placeholder' => 'e.g. 999px' ],
                            'btn_padding'  => [ 'type' => 'sides', 'label' => 'Button Padding', 'tab' => 'style', 'group' => 'Button', 'subgroup' => 'Shape', 'responsive' => true ],
                            'field_look'   => self::CHECKOUT_FIELD_LOOK['field_look'],
                            'error_color'  => [ 'type' => 'color', 'label' => 'Message Color', 'tab' => 'style', 'group' => 'Message', 'default' => '',
                                    'help' => 'For "notifications are blocked".' ],
                            'gap'          => [ 'type' => 'length', 'label' => 'Space Between Parts', 'tab' => 'style', 'group' => 'Layout', 'responsive' => true, 'placeholder' => '12px' ],
                            'ts:title'     => [ 'type' => 'text_style', 'label' => 'Heading', 'default_font' => 'headings', 'parts' => [ 'font', 'size', 'weight', 'color' ] ],
                            'ts:text'      => [ 'type' => 'text_style', 'label' => 'Text', 'parts' => [ 'font', 'size', 'line_height', 'color' ] ],
                            'ts:button'    => [ 'type' => 'text_style', 'label' => 'Button Text', 'default_font' => 'buttons', 'parts' => [ 'font', 'size', 'weight', 'spacing', 'case' ] ],
                    ],
            ],
            'product_sticky_cart' => [
                    'label' => 'Floating Add To Cart', 'category' => 'dynamic', 'pages' => [ 'product' ], 'icon' => 'cart',
                    'fields' => [
                            'show_on'       => [ 'type' => 'select', 'label' => 'Show On', 'tab' => 'content', 'default' => 'mobile',
                                    'options' => [ 'mobile' => 'Phones only', 'tablet' => 'Phones and tablets', 'all' => 'Every screen size' ] ],
                            'position'      => [ 'type' => 'select', 'label' => 'Position', 'tab' => 'content', 'default' => 'bottom',
                                    'options' => [ 'bottom' => 'Bottom of the screen', 'top' => 'Top of the screen (under the header)' ],
                                    'help' => 'It appears once the page\'s own Add To Cart is scrolled past.' ],
                            'show_image'    => [ 'type' => 'toggle', 'label' => 'Show the photo', 'tab' => 'content', 'default' => true ],
                            'show_name'     => [ 'type' => 'toggle', 'label' => 'Show the name', 'tab' => 'content', 'default' => true ],
                            'show_price'    => [ 'type' => 'toggle', 'label' => 'Show the price', 'tab' => 'content', 'default' => true ],
                            'button_action' => [ 'type' => 'select', 'label' => 'When Clicked', 'tab' => 'content', 'default' => 'add_to_cart',
                                    'options' => [ 'add_to_cart' => 'Add to the cart', 'buy_now' => 'Add and go to checkout' ] ],
                            'button_label'  => [ 'type' => 'text', 'label' => 'Button Text', 'tab' => 'content', 'default' => '', 'placeholder' => 'Add to Cart' ],
                            'choose_label'  => [ 'type' => 'text', 'label' => 'Button Text Before Options Are Chosen', 'tab' => 'content', 'default' => '', 'placeholder' => 'Choose options',
                                    'help' => 'For products with options (sizes, colours): the button scrolls up to them.' ],
                            'bar_bg'        => [ 'type' => 'color', 'label' => 'Bar Background', 'tab' => 'style', 'group' => 'Bar', 'subgroup' => 'Colors', 'default' => '' ],
                            'bar_text'      => [ 'type' => 'color', 'label' => 'Bar Text Color', 'tab' => 'style', 'group' => 'Bar', 'subgroup' => 'Colors', 'default' => '' ],
                            'bar_padding'   => [ 'type' => 'sides', 'label' => 'Bar Padding', 'tab' => 'style', 'group' => 'Bar', 'subgroup' => 'Shape', 'responsive' => true ],
                            'edge_gap'      => [ 'type' => 'length', 'label' => 'Space From the Screen Edge', 'tab' => 'style', 'group' => 'Bar', 'subgroup' => 'Shape', 'placeholder' => '0px',
                                    'help' => 'More than 0 makes it a floating card.' ],
                            'bar_radius'    => [ 'type' => 'length', 'label' => 'Bar Corner Radius', 'tab' => 'style', 'group' => 'Bar', 'subgroup' => 'Shape', 'placeholder' => '0px' ],
                            'bar_shadow'    => [ 'type' => 'toggle', 'label' => 'Shadow', 'tab' => 'style', 'group' => 'Bar', 'subgroup' => 'Shape', 'default' => true ],
                            'image_size'    => [ 'type' => 'length', 'label' => 'Photo Size', 'tab' => 'style', 'group' => 'Photo', 'placeholder' => '44px', 'show_if' => [ 'show_image' => true ] ],
                            'image_radius'  => [ 'type' => 'length', 'label' => 'Photo Corner Radius', 'tab' => 'style', 'group' => 'Photo', 'placeholder' => '6px', 'show_if' => [ 'show_image' => true ] ],
                            'button_bg'     => [ 'type' => 'color', 'label' => 'Button Color', 'tab' => 'style', 'group' => 'Button', 'subgroup' => 'Colors', 'default' => '' ],
                            'button_bg2'    => [ 'type' => 'color', 'label' => 'Second Button Color', 'tab' => 'style', 'group' => 'Button', 'subgroup' => 'Colors', 'help' => 'Set it for a gradient.' ],
                            'gradient_angle' => [ 'type' => 'number', 'label' => 'Gradient Angle (°)', 'tab' => 'style', 'group' => 'Button', 'subgroup' => 'Colors', 'min' => 0, 'max' => 360, 'default' => 90 ],
                            'button_text'   => [ 'type' => 'color', 'label' => 'Button Text Color', 'tab' => 'style', 'group' => 'Button', 'subgroup' => 'Colors', 'default' => '' ],
                            'button_radius' => [ 'type' => 'length', 'label' => 'Button Corner Radius', 'tab' => 'style', 'group' => 'Button', 'subgroup' => 'Shape', 'placeholder' => 'e.g. 999px' ],
                            'btn_padding'   => [ 'type' => 'sides', 'label' => 'Button Padding', 'tab' => 'style', 'group' => 'Button', 'subgroup' => 'Shape', 'responsive' => true ],
                            'ts:name'       => [ 'type' => 'text_style', 'label' => 'Name', 'parts' => [ 'font', 'size', 'weight', 'color' ], 'show_if' => [ 'show_name' => true ] ],
                            'ts:price'      => [ 'type' => 'text_style', 'label' => 'Price', 'parts' => [ 'font', 'size', 'weight', 'color' ], 'show_if' => [ 'show_price' => true ] ],
                            'ts:button'     => [ 'type' => 'text_style', 'label' => 'Button Text', 'default_font' => 'buttons', 'parts' => [ 'font', 'size', 'weight', 'spacing', 'case' ] ],
                    ],
            ],
            'product_attributes' => [
                    'label' => 'Product Details', 'category' => 'dynamic', 'pages' => [ 'product' ], 'icon' => 'list',
                    'fields' => [
                            'show_options' => [ 'type' => 'toggle', 'label' => 'Include the options shoppers choose (e.g. size)', 'tab' => 'content', 'default' => false ],
                            'layout'   => [ 'type' => 'select', 'label' => 'Layout', 'tab' => 'content', 'default' => 'rows',
                                    'options' => [ 'rows' => 'Name and value side by side', 'stacked' => 'Name above the value', 'cards' => 'Cards in a grid', 'table' => 'A table' ] ],
                            'only'     => [ 'type' => 'details', 'label' => 'Show Only These Details', 'tab' => 'content',
                                    'help' => 'Empty: all of them. Shown in this order.' ],
                            'title'    => [ 'type' => 'text', 'label' => 'Heading', 'tab' => 'content', 'placeholder' => 'e.g. Specifications' ],
                            'columns'  => [ 'type' => 'number', 'label' => 'Cards Per Row', 'tab' => 'style', 'group' => 'Layout', 'responsive' => true, 'min' => 1, 'max' => 6, 'default' => 2, 'show_if' => [ 'layout' => 'cards' ] ],
                            'card_bg'  => [ 'type' => 'color', 'label' => 'Card / Row Background', 'tab' => 'style', 'group' => 'Cards', 'show_if' => [ 'layout' => [ 'cards', 'table' ] ] ],
                            'stripe_bg' => [ 'type' => 'color', 'label' => 'Every Other Row', 'tab' => 'style', 'group' => 'Cards', 'show_if' => [ 'layout' => 'table' ] ],
                            'card_border' => [ 'type' => 'color', 'label' => 'Card / Table Border', 'tab' => 'style', 'group' => 'Cards', 'show_if' => [ 'layout' => [ 'cards', 'table' ] ] ],
                            'card_radius' => [ 'type' => 'length', 'label' => 'Corner Radius', 'tab' => 'style', 'group' => 'Cards', 'placeholder' => '12px', 'show_if' => [ 'layout' => [ 'cards', 'table' ] ] ],
                            'ts:title' => [ 'type' => 'text_style', 'label' => 'Heading', 'default_font' => 'headings', 'parts' => [ 'font', 'size', 'weight', 'color' ] ],
                            'dividers' => [ 'type' => 'toggle', 'label' => 'Lines between them', 'tab' => 'style', 'group' => 'Lines', 'default' => true ],
                            'divider_color' => [ 'type' => 'color', 'label' => 'Line Color', 'tab' => 'style', 'group' => 'Lines', 'default' => '', 'show_if' => [ 'dividers' => true ] ],
                            'gap'      => [ 'type' => 'length', 'label' => 'Space Between Rows', 'tab' => 'style', 'group' => 'Layout', 'responsive' => true, 'placeholder' => '10px' ],
                            'ts:name'  => [ 'type' => 'text_style', 'label' => 'Names', 'parts' => [ 'font', 'size', 'weight', 'color' ] ],
                            'ts:value' => [ 'type' => 'text_style', 'label' => 'Values', 'parts' => [ 'font', 'size', 'weight', 'color' ] ],
                    ],
            ],
            'product_wishlist' => [
                    'label' => 'Wishlist Button', 'category' => 'dynamic', 'pages' => [ 'product' ], 'icon' => 'heart',
                    'fields' => [
                            'add_label'    => [ 'type' => 'text', 'label' => 'Text', 'tab' => 'content', 'default' => '', 'placeholder' => 'Add to wishlist' ],
                            'remove_label' => [ 'type' => 'text', 'label' => 'Text when saved', 'tab' => 'content', 'default' => '', 'placeholder' => 'Remove from wishlist' ],
                            'ts:text'      => [ 'type' => 'text_style', 'label' => 'Text', 'parts' => [ 'font', 'size', 'weight', 'color', 'spacing', 'case' ] ],
                    ],
            ],
            'product_sku' => [
                    'label' => 'Product SKU', 'category' => 'dynamic', 'pages' => [ 'product' ], 'icon' => 'tag',
                    'fields' => [
                            'label'   => [ 'type' => 'text', 'label' => 'Text before it', 'tab' => 'content', 'default' => '', 'placeholder' => 'SKU:' ],
                            'ts:text' => [ 'type' => 'text_style', 'label' => 'Text', 'parts' => [ 'font', 'size', 'color', 'spacing', 'case' ] ],
                    ],
            ],
            'product_share' => [
                    'label' => 'Share Buttons', 'category' => 'dynamic', 'pages' => [ 'product' ], 'icon' => 'share',
                    'fields' => [
                            'label'    => [ 'type' => 'text', 'label' => 'Text before them', 'tab' => 'content', 'default' => '', 'placeholder' => 'Share:' ],
                            'whatsapp' => [ 'type' => 'toggle', 'label' => 'WhatsApp', 'tab' => 'content', 'default' => true ],
                            'facebook' => [ 'type' => 'toggle', 'label' => 'Facebook', 'tab' => 'content', 'default' => true ],
                            'x'        => [ 'type' => 'toggle', 'label' => 'X (Twitter)', 'tab' => 'content', 'default' => false ],
                            'pinterest' => [ 'type' => 'toggle', 'label' => 'Pinterest', 'tab' => 'content', 'default' => false ],
                            'copy'     => [ 'type' => 'toggle', 'label' => 'Copy the link', 'tab' => 'content', 'default' => true ],
                            'icon_color' => [ 'type' => 'color', 'label' => 'Icon Color', 'tab' => 'style', 'default' => '' ],
                            'ts:text'  => [ 'type' => 'text_style', 'label' => 'Text', 'parts' => [ 'font', 'size', 'color' ] ],
                    ],
            ],
            'product_reviews' => [
                    'label' => 'Product Reviews', 'category' => 'dynamic', 'pages' => [ 'product' ], 'icon' => 'format-quote',
                    // 2026-11-26: the block's title, star and bar colours (it had no options).
                    'fields' => [
                            'title'      => [ 'type' => 'text', 'label' => 'Title', 'tab' => 'content', 'default' => 'Reviews', 'help' => 'Empty: no title.' ],
                            'star_color' => [ 'type' => 'color', 'label' => 'Stars', 'tab' => 'style' ],
                            'bar_color'  => [ 'type' => 'color', 'label' => 'Rating Bars', 'tab' => 'style' ],
                            'ts:title'   => [ 'type' => 'text_style', 'label' => 'Title', 'default_font' => 'headings' ],
                    ],
            ],
            // Replaced (2026-11-11) by the Carousel / Product Grid with "Related to this page's product":
            // saved ones become a Heading + one of those (SB_Shop_Templates::related_as_carousel).
            // Kept so older lists still read.
            'product_related' => [
                    'label' => 'Related Products', 'category' => 'dynamic', 'pages' => [], 'legacy' => true, 'icon' => 'products',
                    'fields' => [
                            'title'     => [ 'type' => 'text', 'label' => 'Heading', 'tab' => 'content', 'default' => '', 'placeholder' => 'Related Products' ],
                            'card_template' => [ 'type' => 'loop_template', 'loop' => 'product', 'label' => 'Loop Template', 'tab' => 'content', 'default' => '' ],
                    ],
            ],

            'product_faq' => [
                    'label' => 'Product Questions', 'category' => 'dynamic', 'pages' => [ 'product' ], 'icon' => 'help',
                    'fields' => [
                            'title'          => [ 'type' => 'text', 'label' => 'Heading', 'tab' => 'content', 'placeholder' => 'e.g. Questions and answers' ],
                            'extra'          => [ 'type' => 'repeater', 'label' => 'Questions For Every Product', 'tab' => 'content', 'max_items' => 10,
                                    'require' => 'question', 'title_field' => 'question', 'item_label' => 'Question', 'add_label' => '+ Add Question',
                                    'help' => 'Shown after the product\'s own questions (Products → a product → Questions and answers).',
                                    'fields' => [
                                            'question' => [ 'type' => 'text', 'label' => 'Question' ],
                                            'answer'   => [ 'type' => 'html', 'label' => 'Answer' ],
                                    ],
                            ],
                            'first_open'     => [ 'type' => 'toggle', 'label' => 'Open the first question by default', 'tab' => 'content' ],
                            'allow_multiple' => [ 'type' => 'toggle', 'label' => 'Allow several open at once', 'tab' => 'content' ],
                            'add_schema'     => [ 'type' => 'toggle', 'label' => 'Add FAQ structured data (Google rich results)', 'tab' => 'content', 'default' => true ],
                            'icon_style'     => [ 'type' => 'select', 'label' => 'Toggle Icon', 'tab' => 'style', 'group' => 'Toggle icon', 'default' => 'chevron',
                                    'options' => [ 'chevron' => 'Chevron', 'plus' => 'Plus / minus' ] ],
                            'style'          => [ 'type' => 'select', 'label' => 'Style', 'tab' => 'style', 'group' => 'Cards', 'default' => 'lines',
                                    'options' => [ 'lines' => 'Divider lines', 'boxed' => 'Boxed cards' ] ],
                            'accent_color'   => [ 'type' => 'color', 'label' => 'Icon / Divider Color', 'tab' => 'style', 'group' => 'Toggle icon' ],
                            'item_bg'        => [ 'type' => 'color', 'label' => 'Card Background', 'tab' => 'style', 'group' => 'Cards', 'show_if' => [ 'style' => 'boxed' ] ],
                            'item_radius'    => [ 'type' => 'length', 'label' => 'Card Corner Radius', 'tab' => 'style', 'group' => 'Cards', 'placeholder' => '8px', 'show_if' => [ 'style' => 'boxed' ] ],
                            'ts:title'    => [ 'type' => 'text_style', 'label' => 'Heading', 'default_font' => 'headings', 'parts' => [ 'font', 'size', 'weight', 'color' ] ],
                            'ts:question' => [ 'type' => 'text_style', 'label' => 'Questions' ],
                            'ts:answer'   => [ 'type' => 'text_style', 'label' => 'Answers', 'parts' => [ 'font', 'size', 'line_height', 'color' ] ],
                    ],
            ],
            'product_together' => [
                    'label' => 'Bought Together', 'category' => 'dynamic', 'pages' => [ 'product' ], 'icon' => 'cart',
                    'fields' => [
                            'title'       => [ 'type' => 'text', 'label' => 'Heading', 'tab' => 'content', 'placeholder' => 'e.g. Often bought together',
                                    'help' => 'Choose the products in Products → a product → Bought together. Hidden when a product has none.' ],
                            'text'        => [ 'type' => 'text', 'label' => 'Text Under the Heading', 'tab' => 'content' ],
                            'include_main' => [ 'type' => 'toggle', 'label' => 'Include this product in the bundle', 'tab' => 'content', 'default' => true ],
                            'button_label' => [ 'type' => 'text', 'label' => 'Button Text', 'tab' => 'content', 'placeholder' => 'Add all to cart' ],
                            'total_label' => [ 'type' => 'text', 'label' => 'Total Text', 'tab' => 'content', 'placeholder' => 'Total' ],
                            'box_bg'      => [ 'type' => 'color', 'label' => 'Item Background', 'tab' => 'style', 'group' => 'Items' ],
                            'box_border'  => [ 'type' => 'color', 'label' => 'Item Border', 'tab' => 'style', 'group' => 'Items' ],
                            'box_radius'  => [ 'type' => 'length', 'label' => 'Item Corner Radius', 'tab' => 'style', 'group' => 'Items', 'placeholder' => '12px' ],
                            'check_color' => [ 'type' => 'color', 'label' => 'Checkbox Color', 'tab' => 'style', 'group' => 'Checkbox' ],
                            'button_bg'   => [ 'type' => 'color', 'label' => 'Button Color', 'tab' => 'style', 'group' => 'Button' ],
                            'button_bg2'  => [ 'type' => 'color', 'label' => 'Second Button Color', 'tab' => 'style', 'group' => 'Button', 'help' => 'Set it for a gradient.' ],
                            'button_text' => [ 'type' => 'color', 'label' => 'Button Text Color', 'tab' => 'style', 'group' => 'Button' ],
                            'button_radius' => [ 'type' => 'length', 'label' => 'Button Corner Radius', 'tab' => 'style', 'group' => 'Button', 'placeholder' => 'e.g. 999px' ],
                            'ts:title' => [ 'type' => 'text_style', 'label' => 'Heading', 'default_font' => 'headings', 'parts' => [ 'font', 'size', 'weight', 'color' ] ],
                            'ts:name'  => [ 'type' => 'text_style', 'label' => 'Product Names', 'parts' => [ 'font', 'size', 'weight', 'color' ] ],
                            'ts:price' => [ 'type' => 'text_style', 'label' => 'Prices', 'parts' => [ 'font', 'size', 'weight', 'color' ] ],
                    ],
            ],
            'archive_breadcrumbs' => [
                    'label' => 'Breadcrumbs', 'category' => 'dynamic', 'pages' => [ 'shop', 'category' ], 'icon' => 'arrow-forward',
                    'fields' => [
                            'ts:link' => [ 'type' => 'text_style', 'label' => 'Text', 'parts' => [ 'font', 'size', 'weight', 'color', 'spacing', 'case' ] ],
                    ],
            ],
            'archive_title' => [
                    'label' => 'Page Title', 'category' => 'dynamic', 'pages' => [ 'shop', 'category' ], 'icon' => 'title',
                    'fields' => [
                            'title'            => [ 'type' => 'text', 'label' => 'Title on All products', 'tab' => 'content', 'default' => '', 'placeholder' => 'Products',
                                    'help' => 'A category page shows the category\'s name.' ],
                            'show_description' => [ 'type' => 'toggle', 'label' => 'Show the category\'s description', 'tab' => 'content', 'default' => false ],
                            'tag'              => [ 'type' => 'select', 'label' => 'Heading Level', 'tab' => 'content', 'default' => 'h1', 'options' => [ 'h1' => 'H1 (recommended)', 'h2' => 'H2' ] ],
                            'align'            => [ 'type' => 'select', 'label' => 'Alignment', 'tab' => 'style', 'default' => 'default', 'options' => self::ALIGN_OPTIONS ],
                            'ts:title' => [ 'type' => 'text_style', 'label' => 'Title', 'default_font' => 'headings' ],
                            'ts:desc'  => [ 'type' => 'text_style', 'label' => 'Description', 'parts' => [ 'font', 'size', 'line_height', 'color', 'spacing', 'case' ] ],
                    ],
            ],
            'archive_filters' => [
                    'label' => 'Filters', 'category' => 'dynamic', 'pages' => [ 'shop', 'category' ], 'icon' => 'filter',
                    // `start`: what a newly added block begins with (the dashboard's Add block, the default
                    // shop template, the AI). Saved blocks keep their own values; the field defaults stay.
                    'start' => [
                            'data'  => [ 'show_search' => false, 'show_categories' => true, 'show_price' => true, 'show_attributes' => true, 'show_stock' => true, 'show_counts' => true,
                                    'heading_size' => [ 'desktop' => '18px' ], 'heading_weight' => '700' ],
                            'style' => [
                                    'box_padding'  => [ 'desktop' => [ 'top' => '20px', 'right' => '20px', 'bottom' => '20px', 'left' => '20px' ], 'mobile' => [ 'top' => '0', 'right' => '0', 'bottom' => '0', 'left' => '0' ] ],
                                    'box_radius'   => [ 'desktop' => '18px', 'mobile' => '0px' ],
                                    'border_width' => [ 'desktop' => [ 'top' => '1px', 'right' => '1px', 'bottom' => '1px', 'left' => '1px' ], 'mobile' => [ 'top' => '0', 'right' => '0', 'bottom' => '0', 'left' => '0' ] ],
                                    'border_style' => 'solid',
                                    'border_color' => [ 'desktop' => '#0000001f' ],
                                    'width'        => [ 'desktop' => '250px', 'mobile' => '100%' ],
                                    'position'     => [ 'desktop' => 'sticky', 'mobile' => 'static' ],
                                    'sticky_edge'  => 'top',
                                    'sticky_top'   => [ 'desktop' => '24px' ],
                                    'sticky_below_header' => true,
                            ],
                    ],
                    'fields' => [
                            'title'           => [ 'type' => 'text', 'label' => 'Heading', 'tab' => 'content', 'default' => '', 'placeholder' => 'Filters',
                                    'help' => 'On phones the filters open from a "Filters" button: the Sort block\'s, or a Filters Button block placed anywhere.' ],
                            'show_search'     => [ 'type' => 'toggle', 'label' => 'Search box', 'tab' => 'content', 'default' => true ],
                            'show_categories' => [ 'type' => 'toggle', 'label' => 'Categories (All products only)', 'tab' => 'content', 'default' => true ],
                            'show_price'      => [ 'type' => 'toggle', 'label' => 'Price', 'tab' => 'content', 'default' => true ],
                            'show_attributes' => [ 'type' => 'toggle', 'label' => 'Product attributes (e.g. taste, size)', 'tab' => 'content', 'default' => false,
                                    'help' => 'One list per attribute set in Products → Attributes, with the values your products use.' ],
                            'attributes_style' => [ 'type' => 'select', 'label' => 'Attribute Values As', 'tab' => 'content', 'default' => 'checkbox', 'show_if' => [ 'show_attributes' => true ],
                                    'options' => [ 'checkbox' => 'Checkboxes', 'chips' => 'Chips' ] ],
                            'attributes_only' => [ 'type' => 'details', 'global_only' => true, 'label' => 'Filter By These Details', 'tab' => 'content', 'show_if' => [ 'show_attributes' => true ],
                                    'help' => 'Empty: all of them. Shown in this order. Only shared details (Products → Attributes) can filter.' ],
                            'show_stock'      => [ 'type' => 'toggle', 'label' => '"In stock only" switch', 'tab' => 'content', 'default' => false ],
                            'show_counts'     => [ 'type' => 'toggle', 'label' => 'Show how many products each choice has', 'tab' => 'content', 'default' => false,
                                    'help' => 'For example Blue (4), for attributes and categories. The numbers follow the other filters the shopper chose. Choices with no products in the list are always hidden.' ],
                            'ts:heading' => [ 'type' => 'text_style', 'label' => 'Heading', 'parts' => [ 'font', 'size', 'weight', 'color' ] ],
                    ],
            ],
            'archive_count' => [
                    'label' => 'Number of Products', 'category' => 'dynamic', 'pages' => [ 'shop', 'category' ], 'icon' => 'products',
                    'start' => [ 'data' => [ 'text_size' => [ 'desktop' => '15px' ] ], 'style' => [ 'hide_on' => [ 'mobile' => true ] ] ],
                    'fields' => [
                            'ts:text' => [ 'type' => 'text_style', 'label' => 'Text', 'parts' => [ 'font', 'size', 'weight', 'color' ] ],
                    ],
            ],
            'archive_sort' => [
                    'label' => 'Sort', 'category' => 'dynamic', 'pages' => [ 'shop', 'category' ], 'icon' => 'sort',
                    // Its "Filters" button (phones) hides by itself when the page has a Filters Button block.
                    // Every look field is empty by default: the dropdown looks as it always did.
                    // Show As is per screen size (an older single value is the computer's, smaller screens inherit).
                    // "Button" looks like the Filters Button block (sbt_* fields) and opens the choices:
                    // a menu on computers, a sheet from the bottom on phones.
                    // `start`: a new block begins as one outline pill button (see Filters above).
                    'start' => [ 'data' => [ 'display' => [ 'desktop' => 'button' ], 'sbt_show_text' => true, 'sbt_icon' => 'sort', 'sbt_icon_position' => 'start',
                            'sbt_style' => 'outline', 'sbt_size' => 'md', 'sbt_radius' => '999px', 'sbl_size' => [ 'desktop' => '15px' ], 'sbl_weight' => '700' ] ],
                    'fields' => [
                            'display'     => [ 'type' => 'select', 'label' => 'Show As', 'tab' => 'content', 'default' => 'dropdown', 'responsive' => true,
                                    'options' => [ 'dropdown' => 'Dropdown list', 'buttons' => 'Buttons', 'button' => 'One button (like Filters)' ] ],
                            'sbt_show_text' => [ 'type' => 'toggle', 'label' => 'Show text', 'tab' => 'content', 'group' => 'Sort button', 'default' => true,
                                    'show_if' => [ 'display' => 'button' ], 'help' => 'Turn off for an icon-only button.' ],
                            'sbt_text'      => [ 'type' => 'text', 'label' => 'Button Text', 'tab' => 'content', 'group' => 'Sort button', 'default' => '', 'placeholder' => 'Sort',
                                    'show_if' => [ 'display' => 'button', 'sbt_show_text' => true ] ],
                            'sbt_icon'      => [ 'type' => 'icon', 'label' => 'Icon', 'tab' => 'content', 'group' => 'Sort button', 'icon_set' => 'sort', 'default' => 'sort',
                                    'show_if' => [ 'display' => 'button' ] ],
                            'sbt_icon_position' => [ 'type' => 'select', 'label' => 'Icon Position', 'tab' => 'content', 'group' => 'Sort button', 'default' => 'start',
                                    'options' => [ 'start' => 'Before the text', 'end' => 'After the text' ], 'show_if' => [ 'display' => 'button' ], 'hide_if' => [ 'sbt_icon' => 'none' ] ],
                            'show_label'  => [ 'type' => 'toggle', 'label' => 'Show the label', 'tab' => 'content', 'default' => true ],
                            'label_text'  => [ 'type' => 'text', 'label' => 'Label', 'tab' => 'content', 'default' => '', 'placeholder' => 'Sort by',
                                    'show_if' => [ 'show_label' => true ] ],
                            'alignment'   => [ 'type' => 'select', 'label' => 'Alignment', 'tab' => 'content', 'responsive' => true,
                                    'options' => self::ALIGN_OPTIONS + [ 'stretch' => 'Full width' ], 'default' => 'default' ],

                            'sbt_style'     => [ 'type' => 'select', 'label' => 'Style', 'tab' => 'style', 'group' => 'Sort button', 'default' => 'secondary',
                                    'options' => [ 'primary' => 'Primary (filled)', 'secondary' => 'Secondary (filled)', 'outline' => 'Outline', 'flat' => 'Text only', 'link' => 'Underlined link' ],
                                    'show_if' => [ 'display' => 'button' ] ],
                            'sbt_size'      => [ 'type' => 'select', 'label' => 'Size', 'tab' => 'style', 'group' => 'Sort button', 'default' => 'md',
                                    'options' => [ 'sm' => 'Small', 'md' => 'Medium', 'lg' => 'Large' ], 'show_if' => [ 'display' => 'button' ] ],
                            'sbt_padding'   => [ 'type' => 'sides', 'label' => 'Button Padding', 'tab' => 'style', 'group' => 'Sort button', 'responsive' => true,
                                    'show_if' => [ 'display' => 'button' ], 'help' => 'Space inside the button around its text. Replaces the size\'s padding where set (0 works too).' ],
                            'sbt_radius'    => [ 'type' => 'length', 'label' => 'Corner Radius', 'tab' => 'style', 'group' => 'Sort button', 'placeholder' => 'e.g. 999px for a pill',
                                    'show_if' => [ 'display' => 'button' ] ],
                            'sbt_bg'        => [ 'type' => 'color', 'label' => 'Background Color', 'tab' => 'style', 'group' => 'Sort button', 'show_if' => [ 'display' => 'button' ] ],
                            'sbt_icon_size' => [ 'type' => 'length', 'label' => 'Icon Size', 'tab' => 'style', 'group' => 'Sort button', 'placeholder' => '20px',
                                    'show_if' => [ 'display' => 'button' ], 'hide_if' => [ 'sbt_icon' => 'none' ] ],
                            'sbt_icon_gap'  => [ 'type' => 'length', 'label' => 'Space Between Icon and Text', 'tab' => 'style', 'group' => 'Sort button', 'responsive' => true, 'placeholder' => '12px',
                                    'show_if' => [ 'display' => 'button' ], 'hide_if' => [ 'sbt_icon' => 'none' ] ],
                            'sbt_icon_color' => [ 'type' => 'color', 'label' => 'Icon Color', 'tab' => 'style', 'group' => 'Sort button',
                                    'show_if' => [ 'display' => 'button' ], 'hide_if' => [ 'sbt_icon' => 'none' ], 'help' => 'Empty: the text colour.' ],
                            'ts:sbl'        => [ 'type' => 'text_style', 'label' => 'Sort Button Text', 'default_font' => 'buttons', 'show_if' => [ 'display' => 'button' ] ],

                            'field_look'   => [ 'type' => 'select', 'label' => 'Look', 'tab' => 'style', 'group' => 'Box', 'default' => 'filled',
                                    'options' => [ 'filled' => 'Filled', 'outlined' => 'Outlined', 'underlined' => 'Underlined', 'plain' => 'Plain' ],
                                    'show_if' => [ 'display' => 'dropdown' ] ],
                            'field_width'  => [ 'type' => 'length', 'label' => 'Width', 'tab' => 'style', 'group' => 'Box', 'responsive' => true, 'placeholder' => '160px',
                                    'show_if' => [ 'display' => 'dropdown' ], 'help' => 'Ignored when the alignment is "Full width".' ],
                            'field_height' => [ 'type' => 'length', 'label' => 'Height', 'tab' => 'style', 'group' => 'Box', 'responsive' => true, 'placeholder' => '56px',
                                    'show_if' => [ 'display' => 'dropdown' ] ],
                            'field_padding_x' => [ 'type' => 'length', 'label' => 'Side Padding', 'tab' => 'style', 'group' => 'Box', 'responsive' => true, 'placeholder' => '12px',
                                    'show_if' => [ 'display' => 'dropdown' ] ],
                            'field_bg'     => [ 'type' => 'color', 'label' => 'Background Color', 'tab' => 'style', 'group' => 'Box', 'show_if' => [ 'display' => 'dropdown' ] ],
                            'field_border_color' => [ 'type' => 'color', 'label' => 'Border Color', 'tab' => 'style', 'group' => 'Box', 'show_if' => [ 'display' => 'dropdown' ],
                                    'help' => 'The outline, or the line under an underlined box.' ],
                            'field_border_width' => [ 'type' => 'length', 'label' => 'Border Width', 'tab' => 'style', 'group' => 'Box', 'placeholder' => '1px',
                                    'show_if' => [ 'display' => 'dropdown' ] ],
                            'field_radius' => [ 'type' => 'length', 'label' => 'Corner Radius', 'tab' => 'style', 'group' => 'Box', 'placeholder' => '4px',
                                    'show_if' => [ 'display' => 'dropdown' ] ],
                            'ts:label'     => [ 'type' => 'text_style', 'label' => 'Label', 'show_if' => [ 'show_label' => true ] ],
                            'ts:value'     => [ 'type' => 'text_style', 'label' => 'Chosen Option', 'show_if' => [ 'display' => 'dropdown' ], 'gradient' => false ],

                            'arrow_icon'   => [ 'type' => 'icon', 'label' => 'Arrow', 'tab' => 'style', 'group' => 'Arrow', 'icon_set' => 'dropdown', 'default' => 'arrow_drop_down',
                                    'show_if' => [ 'display' => 'dropdown' ] ],
                            'arrow_size'   => [ 'type' => 'length', 'label' => 'Arrow Size', 'tab' => 'style', 'group' => 'Arrow', 'placeholder' => '24px',
                                    'show_if' => [ 'display' => 'dropdown' ], 'hide_if' => [ 'arrow_icon' => 'none' ] ],
                            'arrow_color'  => [ 'type' => 'color', 'label' => 'Arrow Color', 'tab' => 'style', 'group' => 'Arrow',
                                    'show_if' => [ 'display' => 'dropdown' ], 'hide_if' => [ 'arrow_icon' => 'none' ] ],

                            'list_bg'          => [ 'type' => 'color', 'label' => 'Background Color', 'tab' => 'style', 'group' => 'Open list', 'show_if' => [ 'display' => [ 'dropdown', 'button' ] ] ],
                            'list_text'        => [ 'type' => 'color', 'label' => 'Text Color', 'tab' => 'style', 'group' => 'Open list', 'show_if' => [ 'display' => [ 'dropdown', 'button' ] ] ],
                            'list_hover_bg'    => [ 'type' => 'color', 'label' => 'Hover Background', 'tab' => 'style', 'group' => 'Open list', 'show_if' => [ 'display' => [ 'dropdown', 'button' ] ] ],
                            'list_active_text' => [ 'type' => 'color', 'label' => 'Chosen Option Color', 'tab' => 'style', 'group' => 'Open list', 'show_if' => [ 'display' => [ 'dropdown', 'button' ] ] ],
                            'list_radius'      => [ 'type' => 'length', 'label' => 'Corner Radius', 'tab' => 'style', 'group' => 'Open list', 'placeholder' => '4px',
                                    'show_if' => [ 'display' => [ 'dropdown', 'button' ] ] ],

                            'btn_gap'           => [ 'type' => 'length', 'label' => 'Gap Between Buttons', 'tab' => 'style', 'group' => 'Buttons', 'responsive' => true, 'placeholder' => '8px',
                                    'show_if' => [ 'display' => 'buttons' ] ],
                            'btn_padding'       => [ 'type' => 'sides', 'label' => 'Button Padding', 'tab' => 'style', 'group' => 'Buttons', 'responsive' => true,
                                    'show_if' => [ 'display' => 'buttons' ] ],
                            'btn_radius'        => [ 'type' => 'length', 'label' => 'Corner Radius', 'tab' => 'style', 'group' => 'Buttons', 'placeholder' => '999px',
                                    'show_if' => [ 'display' => 'buttons' ] ],
                            'btn_border_width'  => [ 'type' => 'length', 'label' => 'Border Width', 'tab' => 'style', 'group' => 'Buttons', 'placeholder' => '1px',
                                    'show_if' => [ 'display' => 'buttons' ] ],
                            'btn_bg'            => [ 'type' => 'color', 'label' => 'Background Color', 'tab' => 'style', 'group' => 'Buttons', 'show_if' => [ 'display' => 'buttons' ] ],
                            'btn_text'          => [ 'type' => 'color', 'label' => 'Text Color', 'tab' => 'style', 'group' => 'Buttons', 'show_if' => [ 'display' => 'buttons' ] ],
                            'btn_border'        => [ 'type' => 'color', 'label' => 'Border Color', 'tab' => 'style', 'group' => 'Buttons', 'show_if' => [ 'display' => 'buttons' ] ],
                            'btn_active_bg'     => [ 'type' => 'color', 'label' => 'Chosen Background', 'tab' => 'style', 'group' => 'Buttons', 'show_if' => [ 'display' => 'buttons' ] ],
                            'btn_active_text'   => [ 'type' => 'color', 'label' => 'Chosen Text Color', 'tab' => 'style', 'group' => 'Buttons', 'show_if' => [ 'display' => 'buttons' ] ],
                            'btn_active_border' => [ 'type' => 'color', 'label' => 'Chosen Border Color', 'tab' => 'style', 'group' => 'Buttons', 'show_if' => [ 'display' => 'buttons' ] ],
                            'ts:btn'            => [ 'type' => 'text_style', 'label' => 'Button Text', 'default_font' => 'buttons', 'show_if' => [ 'display' => 'buttons' ] ],

                            'filters_bg'   => [ 'type' => 'color', 'label' => 'Background Color', 'tab' => 'style', 'group' => 'Filters button (phones)',
                                    'help' => 'The button that opens the filters on phones. Hidden when the page has a Filters Button block.' ],
                            'filters_text' => [ 'type' => 'color', 'label' => 'Text Color', 'tab' => 'style', 'group' => 'Filters button (phones)' ],
                    ],
            ],
            'archive_filters_button' => [
                    'label' => 'Filters Button', 'category' => 'dynamic', 'pages' => [ 'shop', 'category' ], 'icon' => 'filter', 'summary' => 'text',
                    'start' => [ 'data' => [ 'icon' => 'tune', 'style' => 'outline', 'size' => 'md', 'border_radius' => '999px', 'text_size' => [ 'desktop' => '15px' ], 'font_weight' => '700' ] ],
                    'fields' => [
                            'show_text'     => [ 'type' => 'toggle', 'label' => 'Show text', 'tab' => 'content', 'default' => true,
                                    'help' => 'Turn off for an icon-only button. Shown on phones only, where the filters open as a drawer.' ],
                            'text'          => [ 'type' => 'text', 'label' => 'Button Text', 'tab' => 'content', 'default' => '', 'placeholder' => 'Filters',
                                    'show_if' => [ 'show_text' => true ] ],
                            'icon'          => [ 'type' => 'icon', 'label' => 'Icon', 'tab' => 'content', 'icon_set' => 'filter', 'default' => 'filter_list' ],
                            'icon_position' => [ 'type' => 'select', 'label' => 'Icon Position', 'tab' => 'content', 'default' => 'start',
                                    'options' => [ 'start' => 'Before the text', 'end' => 'After the text' ], 'hide_if' => [ 'icon' => 'none' ] ],
                            'alignment'     => [ 'type' => 'select', 'label' => 'Alignment', 'tab' => 'content', 'responsive' => true,
                                    'options' => self::ALIGN_OPTIONS + [ 'stretch' => 'Full width' ], 'default' => 'default' ],
                            'style'         => [ 'type' => 'select', 'label' => 'Style', 'tab' => 'style', 'group' => 'Button', 'subgroup' => 'Appearance', 'default' => 'secondary',
                                    'options' => [ 'primary' => 'Primary (filled)', 'secondary' => 'Secondary (filled)', 'outline' => 'Outline', 'flat' => 'Text only', 'link' => 'Underlined link' ] ],
                            'size'          => [ 'type' => 'select', 'label' => 'Size', 'tab' => 'style', 'group' => 'Button', 'subgroup' => 'Appearance', 'default' => 'md',
                                    'options' => [ 'sm' => 'Small', 'md' => 'Medium', 'lg' => 'Large' ] ],
                            'btn_padding'   => [ 'type' => 'sides', 'label' => 'Button Padding', 'tab' => 'style', 'group' => 'Button', 'subgroup' => 'Shape', 'responsive' => true,
                                    'help' => 'Space inside the button around its text. Replaces the size\'s padding where set (0 works too).' ],
                            'border_radius' => [ 'type' => 'length', 'label' => 'Corner Radius', 'tab' => 'style', 'group' => 'Button', 'subgroup' => 'Shape', 'placeholder' => 'e.g. 999px for a pill' ],
                            'bg_color'      => [ 'type' => 'color', 'label' => 'Background Color', 'tab' => 'style', 'group' => 'Button', 'subgroup' => 'Colors' ],
                            'icon_size'     => [ 'type' => 'length', 'label' => 'Icon Size', 'tab' => 'style', 'group' => 'Icon', 'placeholder' => '20px', 'hide_if' => [ 'icon' => 'none' ] ],
                            'icon_gap'      => [ 'type' => 'length', 'label' => 'Space Between Icon and Text', 'tab' => 'style', 'group' => 'Icon', 'responsive' => true, 'placeholder' => '12px', 'hide_if' => [ 'icon' => 'none' ] ],
                            'icon_align' => [ 'type' => 'select', 'label' => 'Icon Alignment', 'tab' => 'style', 'group' => 'Icon', 'responsive' => true, 'default' => '', 'hide_if' => [ 'icon' => 'none' ],
                                    'options' => [ '' => 'Default', 'start' => 'Top of the text', 'center' => 'Middle of the text', 'end' => 'Bottom of the text' ],
                                    'help' => 'Where the icon sits next to the text.' ],
                            'icon_offset' => [ 'type' => 'length', 'label' => 'Icon Offset', 'tab' => 'style', 'group' => 'Icon', 'responsive' => true, 'allow_negative' => true, 'placeholder' => '0px', 'hide_if' => [ 'icon' => 'none' ],
                                    'help' => 'Moves the icon up (minus) or down, e.g. -2px.' ],
                            'icon_color'    => [ 'type' => 'color', 'label' => 'Icon Color', 'tab' => 'style', 'group' => 'Icon', 'hide_if' => [ 'icon' => 'none' ],
                                    'help' => 'Empty: the text colour.' ],
                            'ts:label' => [ 'type' => 'text_style', 'label' => 'Button Text', 'default_font' => 'buttons', 'keys' => [ 'font' => 'font', 'size' => 'text_size', 'weight' => 'font_weight', 'color' => 'text_color' ] ],
                    ],
            ],
            'archive_products' => [
                    'label' => 'Products Grid', 'category' => 'dynamic', 'pages' => [ 'shop', 'category' ], 'icon' => 'grid',
                    'fields' => [
                            // Query: which products. "This page's products" works on every page (all products on the shop page,
                            // the category's on a category page); the others replace the page's own list. Leave out comes on top.
                            'query_source' => [ 'type' => 'select', 'label' => 'Show', 'tab' => 'content', 'group' => 'Query', 'default' => 'current',
                                    'options' => [ 'current' => "This page's products", 'products' => 'Chosen products', 'categories' => 'Products in chosen categories', 'tags' => 'Products with chosen tags', 'on_sale' => 'Products on sale', 'featured' => 'Featured products' ],
                                    'help' => "This page's products: every product on the shop page, the category's products on a category page. Shoppers' filters work inside what is shown." ],
                            'query_product_ids'  => [ 'type' => 'products', 'label' => 'Products', 'tab' => 'content', 'group' => 'Query', 'show_if' => [ 'query_source' => 'products' ] ],
                            'query_category_ids' => [ 'type' => 'categories', 'label' => 'Categories', 'tab' => 'content', 'group' => 'Query', 'show_if' => [ 'query_source' => 'categories' ] ],
                            'query_tag_ids'      => [ 'type' => 'tags', 'label' => 'Tags', 'tab' => 'content', 'group' => 'Query', 'show_if' => [ 'query_source' => 'tags' ] ],
                            'exclude_product_ids'  => [ 'type' => 'products', 'label' => 'Leave Out Products', 'tab' => 'content', 'group' => 'Query' ],
                            'exclude_category_ids' => [ 'type' => 'categories', 'label' => 'Leave Out Categories', 'tab' => 'content', 'group' => 'Query',
                                    'help' => "Products in these categories (or their sub categories) aren't shown, even when they are in another category too." ],
                            'exclude_tag_ids'      => [ 'type' => 'tags', 'label' => 'Leave Out Tags', 'tab' => 'content', 'group' => 'Query' ],
                            'hide_out_of_stock'    => [ 'type' => 'toggle', 'label' => 'Hide out-of-stock products', 'tab' => 'content', 'group' => 'Query', 'default' => false ],
                            'card_template' => [ 'type' => 'loop_template', 'loop' => 'product', 'label' => 'Loop Template', 'tab' => 'content', 'default' => '',
                                    'help' => 'Empty: the one chosen for product cards in Loop templates.' ],
                            'empty_text'    => [ 'type' => 'text', 'label' => 'Text when nothing is found', 'tab' => 'content', 'default' => '', 'placeholder' => 'No products found' ],
                            'columns'       => [ 'type' => 'number', 'label' => 'Products Per Row', 'tab' => 'content', 'responsive' => true, 'min' => 1, 'max' => 6,
                                    'default' => [ 'desktop' => 3, 'tablet' => 2, 'mobile' => 2 ] ],
                            'gap'           => [ 'type' => 'length', 'label' => 'Gap Between Products', 'tab' => 'style', 'group' => 'Layout', 'responsive' => true, 'placeholder' => '16px' ],
                            // Pagination (it used to be its own "Page Numbers" block: shop_page_as_template() moves it here).
                            'per_page'      => [ 'type' => 'number', 'label' => 'Products Per Page', 'tab' => 'content', 'group' => 'Pagination', 'min' => 1, 'max' => 48, 'default' => 6 ],
                            'pagination'    => [ 'type' => 'select', 'label' => 'More Products', 'tab' => 'content', 'group' => 'Pagination', 'default' => 'numbers',
                                    'options' => [ 'numbers' => 'Page numbers', 'button' => 'A "Load more" button', 'scroll' => 'Load while scrolling', 'none' => 'None (first page only)' ] ],
                            'show_progress' => [ 'type' => 'toggle', 'label' => 'Show "Showing 12 of 66"', 'tab' => 'content', 'group' => 'Pagination', 'default' => true,
                                    'show_if' => [ 'pagination' => [ 'button', 'scroll' ] ] ],
                            'more_text'     => [ 'type' => 'text', 'label' => 'Button Text', 'tab' => 'content', 'group' => 'Pagination', 'default' => '', 'placeholder' => 'Load more',
                                    'show_if' => [ 'pagination' => 'button' ] ],
                            'more_bg'       => [ 'type' => 'color', 'label' => 'Button Color', 'tab' => 'style', 'group' => 'Load more button', 'default' => '', 'show_if' => [ 'pagination' => 'button' ] ],
                            'more_color'    => [ 'type' => 'color', 'label' => 'Button Text Color', 'tab' => 'style', 'group' => 'Load more button', 'default' => '', 'show_if' => [ 'pagination' => 'button' ] ],
                            'more_border'   => [ 'type' => 'color', 'label' => 'Button Frame Color', 'tab' => 'style', 'group' => 'Load more button', 'default' => '', 'show_if' => [ 'pagination' => 'button' ] ],
                            'more_radius'   => [ 'type' => 'length', 'label' => 'Button Corner Radius', 'tab' => 'style', 'group' => 'Load more button', 'placeholder' => 'e.g. 999px', 'show_if' => [ 'pagination' => 'button' ] ],
                            'promo'         => [ 'type' => 'toggle', 'label' => 'Show a promo card among the products', 'tab' => 'content', 'group' => 'Promo card', 'default' => false,
                                    'help' => 'Shown on the first page only.' ],
                            'promo_position' => [ 'type' => 'number', 'label' => 'Comes After Product', 'tab' => 'content', 'group' => 'Promo card', 'min' => 0, 'max' => 24, 'default' => 2, 'show_if' => [ 'promo' => true ] ],
                            'promo_title'   => [ 'type' => 'text', 'label' => 'Title', 'tab' => 'content', 'group' => 'Promo card', 'show_if' => [ 'promo' => true ] ],
                            'promo_text'    => [ 'type' => 'textarea', 'label' => 'Text', 'tab' => 'content', 'group' => 'Promo card', 'show_if' => [ 'promo' => true ] ],
                            'promo_button'  => [ 'type' => 'text', 'label' => 'Button Text', 'tab' => 'content', 'group' => 'Promo card', 'show_if' => [ 'promo' => true ] ],
                            'promo_url'     => [ 'type' => 'url', 'label' => 'Link', 'tab' => 'content', 'group' => 'Promo card', 'placeholder' => '/products or https://...', 'show_if' => [ 'promo' => true ] ],
                            'promo_image'   => [ 'type' => 'image', 'label' => 'Background Image (optional)', 'tab' => 'content', 'group' => 'Promo card', 'show_if' => [ 'promo' => true ] ],
                            'promo_bg'      => [ 'type' => 'color', 'label' => 'Background Color', 'tab' => 'style', 'group' => 'Promo card', 'default' => 'global:secondary', 'show_if' => [ 'promo' => true ] ],
                            'promo_title_color' => [ 'type' => 'color', 'label' => 'Title Color', 'tab' => 'style', 'group' => 'Promo card', 'default' => '', 'show_if' => [ 'promo' => true ] ],
                            'promo_text_color'  => [ 'type' => 'color', 'label' => 'Text Color', 'tab' => 'style', 'group' => 'Promo card', 'default' => '', 'show_if' => [ 'promo' => true ] ],
                            'promo_button_bg'   => [ 'type' => 'color', 'label' => 'Button Color', 'tab' => 'style', 'group' => 'Promo card', 'default' => 'global:primary', 'show_if' => [ 'promo' => true ] ],
                            'promo_button_color' => [ 'type' => 'color', 'label' => 'Button Text Color', 'tab' => 'style', 'group' => 'Promo card', 'default' => '', 'show_if' => [ 'promo' => true ] ],
                            'promo_radius'  => [ 'type' => 'length', 'label' => 'Corner Radius', 'tab' => 'style', 'group' => 'Promo card', 'placeholder' => 'e.g. 16px', 'show_if' => [ 'promo' => true ] ],
                    ],
            ],
            // No 'archive_pagination' ("Page Numbers") any more: Products Grid → Pagination.

            'cart_title' => [
                    'label' => 'Cart Title', 'category' => 'dynamic', 'pages' => [ 'cart' ], 'icon' => 'title',
                    'fields' => [
                            'title' => [ 'type' => 'text', 'label' => 'Title', 'tab' => 'content', 'default' => '', 'placeholder' => 'Your Cart' ],
                            // 2026-12-21 (owner): H1 by default, so the cart page has a main heading. Saved blocks keep their own 'h2'.
                            'tag'   => [ 'type' => 'select', 'label' => 'Heading Level', 'tab' => 'content', 'default' => 'h1', 'options' => [ 'h1' => 'H1', 'h2' => 'H2' ] ],
                            'align' => [ 'type' => 'select', 'label' => 'Alignment', 'tab' => 'style', 'default' => 'default', 'options' => self::ALIGN_OPTIONS ],
                            'ts:title' => [ 'type' => 'text_style', 'label' => 'Title', 'default_font' => 'headings' ],
                    ],
            ],
            'cart_items' => [
                    'label' => 'Cart Items', 'category' => 'dynamic', 'pages' => [ 'cart', 'drawer_cart' ], 'icon' => 'cart',
                    'fields' => [
                            'empty_text' => [ 'type' => 'text', 'label' => 'Text when the cart is empty', 'tab' => 'content', 'default' => '', 'placeholder' => 'Your cart is empty.' ],
                            'link_text'  => [ 'type' => 'text', 'label' => 'Link to the shop', 'tab' => 'content', 'default' => '', 'placeholder' => 'Go to shop' ],
                            'border_color' => [ 'type' => 'color', 'label' => 'Frame Color', 'tab' => 'style', 'default' => '' ],
                            // 2026-12-14 (approved prototype): the rows' look. Empty = the built-in look (picture 84px, corners 12px).
                            'ts:item_name'  => [ 'type' => 'text_style', 'label' => 'Product Name', 'parts' => [ 'font', 'size', 'weight', 'color' ] ],
                            'ts:item_price' => [ 'type' => 'text_style', 'label' => 'Price', 'parts' => [ 'font', 'size', 'weight', 'color' ] ],
                            'image_size'    => [ 'type' => 'length', 'label' => 'Picture Size', 'tab' => 'style', 'group' => 'Rows', 'placeholder' => 'e.g. 84px' ],
                            'image_radius'  => [ 'type' => 'length', 'label' => 'Picture Corner Radius', 'tab' => 'style', 'group' => 'Rows', 'placeholder' => 'e.g. 12px' ],
                            'qty_look'      => [ 'type' => 'select', 'label' => 'Quantity Box', 'tab' => 'style', 'group' => 'Rows', 'default' => 'round', 'options' => [ 'round' => 'Rounded frame', 'square' => 'Square frame', 'filled' => 'Filled', 'plain' => 'No frame' ] ],
                            'qty_color'     => [ 'type' => 'color', 'label' => 'Quantity Box Color', 'tab' => 'style', 'group' => 'Rows', 'default' => '' ],
                            'remove_look'   => [ 'type' => 'select', 'label' => 'Remove Button', 'tab' => 'style', 'group' => 'Rows', 'default' => 'both', 'options' => [ 'both' => 'Icon and word', 'icon' => 'Icon only', 'text' => 'Word only' ] ],
                            'divider'       => [ 'type' => 'toggle', 'label' => 'Line Between Products', 'tab' => 'style', 'group' => 'Rows', 'default' => true ],
                            'divider_color' => [ 'type' => 'color', 'label' => 'Line Color', 'tab' => 'style', 'group' => 'Rows', 'default' => '', 'show_if' => [ 'divider' => true ] ],
                    ] + self::CART_CARD_FIELD,
            ],
            'cart_totals' => [
                    'label' => 'Cart Totals', 'category' => 'dynamic', 'pages' => [ 'cart', 'drawer_cart' ], 'icon' => 'products',
                    'fields' => [
                            // Older designs only (merge_cart_coupons() turns it into a Coupon Box block above).
                            'show_coupon'   => [ 'type' => 'toggle', 'label' => 'Coupon box', 'tab' => 'content', 'default' => false, 'show_if' => [ 'show_coupon' => true ],
                                    'help' => 'Add the Coupon Box block instead: it has its own title, look and button.' ],
                            'show_shipping' => [ 'type' => 'toggle', 'label' => 'Shipping choice', 'tab' => 'content', 'default' => true ],
                            'line_subtotal' => [ 'type' => 'toggle', 'label' => 'Products subtotal', 'tab' => 'content', 'group' => 'Lines before the total', 'default' => false ],
                            'line_shipping' => [ 'type' => 'toggle', 'label' => 'Shipping price', 'tab' => 'content', 'group' => 'Lines before the total', 'default' => false, 'help' => 'Only once a shipping price is known.' ],
                            'button_label'  => [ 'type' => 'text', 'label' => 'Button Text', 'tab' => 'content', 'default' => '', 'placeholder' => 'Checkout' ],
                            'view_cart'     => [ 'type' => 'toggle', 'label' => 'A "View cart" button too', 'tab' => 'content', 'default' => false,
                                    'help' => 'Next to Checkout. Handy in the cart drawer.' ],
                            'button_bg'     => [ 'type' => 'color', 'label' => 'Button Color', 'tab' => 'style', 'default' => '' ],
                            'button_text'   => [ 'type' => 'color', 'label' => 'Button Text Color', 'tab' => 'style', 'default' => '' ],
                            'button_radius' => [ 'type' => 'length', 'label' => 'Button Corner Radius', 'tab' => 'style', 'placeholder' => 'e.g. 999px' ],
                            'cashback'      => [ 'type' => 'toggle', 'label' => 'Show What This Order Gives Back', 'tab' => 'content', 'group' => 'Cashback', 'default' => false,
                                    'help' => 'Marketing → Cashback on: "You\'ll get ₪X back as credit", worked out from the products in the cart. Shoppers who aren\'t signed in get a sign-in link. Off = the note from Marketing → Cashback.' ],
                            'cashback_text' => [ 'type' => 'text', 'label' => 'Cashback Text', 'tab' => 'content', 'group' => 'Cashback', 'default' => '', 'show_if' => [ 'cashback' => true ],
                                    'help' => 'Empty = the built-in text. {amount} = the credit.' ],
                            'ts:cashback'   => [ 'type' => 'text_style', 'label' => 'Cashback Text', 'parts' => [ 'font', 'size', 'weight', 'color' ], 'show_if' => [ 'cashback' => true ] ],
                            'cashback_link' => [ 'type' => 'url', 'label' => 'Sign-in Link', 'tab' => 'content', 'group' => 'Cashback', 'default' => '', 'placeholder' => '/my-account',
                                    'help' => 'Where "Sign in or create an account" goes for shoppers who aren\'t signed in. Empty = My account. A popup link (#popup:…) opens that popup.',
                                    'show_if' => [ 'cashback' => true ] ],
                    ] + self::CART_CARD_FIELD,
            ],

            // Cart Totals in parts, for placing each one on its own (e.g. the buttons pinned to the
            // bottom of the cart drawer). The buttons are Button blocks: "Go to checkout" / "Go to the cart page"
            // (the dashboard offers them as "Checkout Button" / "Cart Page Button"); the coupon is the Coupon Box.
            // Replaced by the Coupon Box (checkout_coupon), which works on the cart page and in the cart
            // drawer too: saved ones become one (merge_cart_coupons). Kept so older lists still read.
            'cart_coupon' => [
                    'label' => 'Cart Coupon', 'category' => 'dynamic', 'pages' => [], 'legacy' => true, 'icon' => 'products',
                    'fields' => [
                            'show_title'  => [ 'type' => 'toggle', 'label' => 'Show a title', 'tab' => 'content', 'default' => true ],
                            'title'       => [ 'type' => 'text', 'label' => 'Title', 'tab' => 'content', 'default' => '', 'placeholder' => 'Coupon', 'show_if' => [ 'show_title' => true ] ],
                            'button_label' => [ 'type' => 'text', 'label' => 'Button Text', 'tab' => 'content', 'default' => '', 'placeholder' => 'Apply' ],
                            'folded'      => [ 'type' => 'toggle', 'label' => 'Folded until clicked', 'tab' => 'content', 'default' => false,
                                    'help' => 'Shows "Have a coupon?" and opens the field on a click. Saves room in a drawer.' ],
                            'button_bg'   => [ 'type' => 'color', 'label' => 'Button Color', 'tab' => 'style', 'default' => '' ],
                            'button_text' => [ 'type' => 'color', 'label' => 'Button Text Color', 'tab' => 'style', 'default' => '' ],
                    ] + self::CHECKOUT_FIELD_LOOK + self::CART_CARD_FIELD,
            ],
            'cart_shipping' => [
                    'label' => 'Cart Shipping', 'category' => 'dynamic', 'pages' => [ 'cart', 'drawer_cart' ], 'icon' => 'shipping',
                    'fields' => [
                            'show_title' => [ 'type' => 'toggle', 'label' => 'Show a title', 'tab' => 'content', 'default' => true ],
                            'title'      => [ 'type' => 'text', 'label' => 'Title', 'tab' => 'content', 'default' => '', 'placeholder' => 'Shipping', 'show_if' => [ 'show_title' => true ] ],
                            'empty_text' => [ 'type' => 'text', 'label' => 'Text before an address is known', 'tab' => 'content', 'default' => '', 'placeholder' => 'Enter your address at checkout to see shipping options' ],
                    ] + self::CART_CARD_FIELD,
            ],
            'cart_summary' => [
                    'label' => 'Cart Summary', 'category' => 'dynamic', 'pages' => [ 'cart', 'drawer_cart' ], 'icon' => 'products',
                    'fields' => [
                            'show_subtotal' => [ 'type' => 'toggle', 'label' => 'Products subtotal', 'tab' => 'content', 'group' => 'Lines', 'default' => false ],
                            'show_discount' => [ 'type' => 'toggle', 'label' => 'Discount', 'tab' => 'content', 'group' => 'Lines', 'default' => true, 'help' => 'Only while a coupon is used.' ],
                            'show_shipping' => [ 'type' => 'toggle', 'label' => 'Shipping', 'tab' => 'content', 'group' => 'Lines', 'default' => false, 'help' => 'Only once a shipping price is known.' ],
                            'show_giftcards' => [ 'type' => 'toggle', 'label' => 'Gift cards', 'tab' => 'content', 'group' => 'Lines', 'default' => true ],
                            'total_label'   => [ 'type' => 'text', 'label' => 'Total Text', 'tab' => 'content', 'default' => '', 'placeholder' => 'Total' ],
                            'note'          => [ 'type' => 'text', 'label' => 'Note Under the Total', 'tab' => 'content', 'default' => '', 'placeholder' => 'e.g. Shipping and taxes are worked out at checkout' ],
                            'layout'        => [ 'type' => 'select', 'label' => 'Lines', 'tab' => 'style', 'default' => 'spread',
                                    'options' => [ 'spread' => 'Name at the start, amount at the end', 'together' => 'Name and amount together' ] ],
                            'ts:lines'      => [ 'type' => 'text_style', 'label' => 'Lines' ],
                            'ts:total'      => [ 'type' => 'text_style', 'label' => 'Total', 'default_font' => 'headings' ],
                            'ts:note'       => [ 'type' => 'text_style', 'label' => 'Note' ],
                            // The same cashback line as Cart Totals (the cart drawer's summary, store 78).
                            'cashback'      => [ 'type' => 'toggle', 'label' => 'Show What This Order Gives Back', 'tab' => 'content', 'group' => 'Cashback', 'default' => false,
                                    'help' => 'Marketing → Cashback on: "You\'ll get ₪X back as credit", worked out from the products in the cart. Shoppers who aren\'t signed in get a sign-in link. Off = the note from Marketing → Cashback.' ],
                            'cashback_text' => [ 'type' => 'text', 'label' => 'Cashback Text', 'tab' => 'content', 'group' => 'Cashback', 'default' => '', 'show_if' => [ 'cashback' => true ],
                                    'help' => 'Empty = the built-in text. {amount} = the credit.' ],
                            'ts:cashback'   => [ 'type' => 'text_style', 'label' => 'Cashback Text', 'parts' => [ 'font', 'size', 'weight', 'color' ], 'show_if' => [ 'cashback' => true ] ],
                            'cashback_link' => [ 'type' => 'url', 'label' => 'Sign-in Link', 'tab' => 'content', 'group' => 'Cashback', 'default' => '', 'placeholder' => '/my-account',
                                    'help' => 'Where "Sign in or create an account" goes for shoppers who aren\'t signed in. Empty = My account. A popup link (#popup:…) opens that popup.',
                                    'show_if' => [ 'cashback' => true ] ],
                    ] + self::CART_CARD_FIELD,
            ],

            // A small row of products for the cart drawer: bought together with the cart's products
            // (newest products when there are none), or the shopper's recently viewed products.
            'cart_suggestions' => [
                    'label' => 'Cart Suggestions', 'category' => 'shop', 'icon' => 'products',
                    'fields' => [
                            'show_title'   => [ 'type' => 'toggle', 'label' => 'Show a title', 'tab' => 'content', 'default' => true ],
                            'title'        => [ 'type' => 'text', 'label' => 'Title', 'tab' => 'content', 'default' => '', 'placeholder' => 'You may also like', 'show_if' => [ 'show_title' => true ] ],
                            'query_type'   => [ 'type' => 'select', 'label' => 'Show', 'tab' => 'content', 'default' => 'cart',
                                    'options' => [ 'cart' => 'Bought together with the cart\'s products', 'recent' => 'Recently viewed', 'for_you' => 'For you (based on products viewed)' ] ],
                            'product_ids'  => [ 'type' => 'products', 'label' => 'Products', 'tab' => 'content', 'show_if' => [ 'query_type' => 'cart', 'cart_fallback' => 'manual' ] ],
                            'limit'        => [ 'type' => 'number', 'label' => 'Number of Products', 'tab' => 'content', 'min' => 1, 'max' => 12, 'default' => 6 ],
                            'hide_out_of_stock' => [ 'type' => 'toggle', 'label' => 'Hide out-of-stock products', 'tab' => 'content', 'default' => true ],
                            'exclude_current' => [ 'type' => 'toggle', 'label' => 'Leave out this page\'s product', 'tab' => 'content', 'default' => true, 'pages' => [ 'product' ] ],
                    ] + self::PRODUCT_LIST_EXTRAS + [
                            // What each card shows, and how the cards are laid out (2026-11-11). Products already in the cart are never shown.
                            'arrange'      => [ 'type' => 'select', 'label' => 'Arrange As', 'tab' => 'content', 'group' => 'Cards', 'default' => 'row',
                                    'options' => [ 'row' => 'A row that scrolls sideways', 'list' => 'A list, one under the other' ] ],
                            'card_layout'  => [ 'type' => 'select', 'label' => 'Card Layout', 'tab' => 'content', 'group' => 'Cards', 'default' => 'side',
                                    'options' => [ 'side' => 'Image beside the text', 'stack' => 'Image on top' ] ],
                            'card_click'   => [ 'type' => 'select', 'label' => 'Tapping A Card', 'tab' => 'content', 'group' => 'Cards', 'default' => 'add',
                                    'options' => [ 'add' => 'Adds it to the cart', 'product' => 'Opens the product page' ],
                                    'help' => 'Products with options open a popup to choose them. On the checkout a card always adds.' ],
                            'show_image'   => [ 'type' => 'toggle', 'label' => 'Show the image', 'tab' => 'content', 'group' => 'Cards', 'default' => true ],
                            'show_price'   => [ 'type' => 'toggle', 'label' => 'Show the price', 'tab' => 'content', 'group' => 'Cards', 'default' => true ],
                            'show_add'     => [ 'type' => 'toggle', 'label' => 'Show the add button', 'tab' => 'content', 'group' => 'Cards', 'default' => true,
                                    'help' => 'Products with options open a popup to choose them.' ],
                            'add_style'    => [ 'type' => 'select', 'label' => 'Add Button', 'tab' => 'content', 'group' => 'Cards', 'default' => 'icon',
                                    'options' => [ 'icon' => 'Round plus icon', 'text' => 'Button with text' ], 'show_if' => [ 'show_add' => true ] ],
                            'add_text'     => [ 'type' => 'text', 'label' => 'Add Button Text', 'tab' => 'content', 'group' => 'Cards', 'default' => '', 'placeholder' => 'Add',
                                    'show_if' => [ 'show_add' => true, 'add_style' => 'text' ] ],
                            'card_gap'     => [ 'type' => 'length', 'label' => 'Space Between Cards', 'tab' => 'style', 'group' => 'Cards', 'placeholder' => '8px' ],
                            'card_padding' => [ 'type' => 'length', 'label' => 'Card Padding', 'tab' => 'style', 'group' => 'Cards', 'placeholder' => '8px' ],
                            'card_border'  => [ 'type' => 'color', 'label' => 'Card Border Color', 'tab' => 'style', 'group' => 'Cards' ],
                            'image_radius' => [ 'type' => 'length', 'label' => 'Image Corner Radius', 'tab' => 'style', 'group' => 'Cards', 'placeholder' => '6px' ],
                            'button_radius' => [ 'type' => 'length', 'label' => 'Add Button Corner Radius', 'tab' => 'style', 'group' => 'Cards', 'placeholder' => '999px', 'show_if' => [ 'add_style' => 'text' ] ],
                            'card_width'   => [ 'type' => 'length', 'label' => 'Card Width', 'tab' => 'style', 'group' => 'Cards', 'placeholder' => '240px' ],
                            'image_size'   => [ 'type' => 'length', 'label' => 'Image Size', 'tab' => 'style', 'group' => 'Cards', 'placeholder' => '56px' ],
                            'card_bg'      => [ 'type' => 'color', 'label' => 'Card Background', 'tab' => 'style', 'group' => 'Cards' ],
                            'card_radius'  => [ 'type' => 'length', 'label' => 'Card Corner Radius', 'tab' => 'style', 'group' => 'Cards', 'placeholder' => '8px' ],
                            'button_bg'    => [ 'type' => 'color', 'label' => 'Add Button Color', 'tab' => 'style', 'group' => 'Cards' ],
                            'button_color' => [ 'type' => 'color', 'label' => 'Add Button Icon Color', 'tab' => 'style', 'group' => 'Cards' ],
                            'ts:title'     => [ 'type' => 'text_style', 'label' => 'Title', 'default_font' => 'headings' ],
                            'ts:name'      => [ 'type' => 'text_style', 'label' => 'Product Name' ],
                            'ts:price'     => [ 'type' => 'text_style', 'label' => 'Price' ],
                    ],
            ],

            // How far the shopper's cart is from free shipping. Works on any page (the cart
            // drawer, the cart page, a product page…). The automatic amount comes with the
            // cart from the store (Qwoo_Cart_Extras: the free shipping minimum of the
            // shopper's shipping zone).
            'free_shipping_bar' => [
                    'label' => 'Free Shipping Bar', 'category' => 'shop', 'icon' => 'shipping',
                    'fields' => [
                            'amount'      => [ 'type' => 'text', 'label' => 'Free Shipping From', 'tab' => 'content', 'default' => '', 'placeholder' => 'Automatic',
                                    'help' => 'Empty: the minimum in your free shipping settings (Settings → Shipping). Type an amount (e.g. 200) to use another one.' ],
                            'text_before' => [ 'type' => 'text', 'label' => 'Text Before Free Shipping', 'tab' => 'content', 'default' => 'Add {amount} more for free shipping',
                                    'help' => '{amount} becomes what is still missing.' ],
                            'text_done'   => [ 'type' => 'text', 'label' => 'Text Once Reached', 'tab' => 'content', 'default' => 'You get free shipping!' ],
                            'hide_when_empty' => [ 'type' => 'toggle', 'label' => 'Hide while the cart is empty', 'tab' => 'content', 'default' => true ],
                            'align'       => [ 'type' => 'select', 'label' => 'Text Alignment', 'tab' => 'style', 'group' => 'Text', 'default' => 'default', 'options' => self::ALIGN_OPTIONS ],
                            'bar_color'   => [ 'type' => 'color', 'label' => 'Bar Color', 'tab' => 'style', 'group' => 'Bar', 'default' => 'global:secondary' ],
                            'track_color' => [ 'type' => 'color', 'label' => 'Track Color', 'tab' => 'style', 'group' => 'Bar', 'help' => 'The empty part of the bar. Empty: a light grey.' ],
                            'bar_height'  => [ 'type' => 'length', 'label' => 'Bar Height', 'tab' => 'style', 'group' => 'Bar', 'placeholder' => '6px' ],
                            'bar_radius'  => [ 'type' => 'length', 'label' => 'Bar Corner Radius', 'tab' => 'style', 'group' => 'Bar', 'placeholder' => '99px' ],
                            'ts:text'     => [ 'type' => 'text_style', 'label' => 'Text' ],
                    ],
            ],

            // The shopper's wishlist (saved in the browser): for the wishlist drawer, or any page.
            'wishlist_items' => [
                    'label' => 'Wishlist Items', 'category' => 'shop', 'icon' => 'heart',
                    'fields' => [
                            'empty_text'  => [ 'type' => 'text', 'label' => 'Text when the wishlist is empty', 'tab' => 'content', 'default' => '', 'placeholder' => 'Your wishlist is empty.' ],
                            'show_add'    => [ 'type' => 'toggle', 'label' => 'An "Add to cart" button on each item', 'tab' => 'content', 'default' => true ],
                            'add_label'   => [ 'type' => 'text', 'label' => 'Button Text', 'tab' => 'content', 'default' => '', 'placeholder' => 'Add to Cart', 'show_if' => [ 'show_add' => true ] ],
                            'show_price'  => [ 'type' => 'toggle', 'label' => 'Show the price', 'tab' => 'content', 'default' => true ],
                            'image_size'  => [ 'type' => 'length', 'label' => 'Image Size', 'tab' => 'style', 'group' => 'Items', 'placeholder' => '70px' ],
                            'divider_color' => [ 'type' => 'color', 'label' => 'Line Between Items', 'tab' => 'style', 'group' => 'Items', 'help' => 'Empty: no line.' ],
                            'ts:name'     => [ 'type' => 'text_style', 'label' => 'Product Names' ],
                    ],
            ],

            'checkout_title' => [
                    'label' => 'Checkout Title', 'category' => 'dynamic', 'pages' => [ 'checkout' ], 'icon' => 'title',
                    'fields' => [
                            'title' => [ 'type' => 'text', 'label' => 'Title', 'tab' => 'content', 'default' => '', 'placeholder' => 'Checkout' ],
                            'align' => [ 'type' => 'select', 'label' => 'Alignment', 'tab' => 'style', 'default' => 'default', 'options' => self::ALIGN_OPTIONS ],
                            'ts:title' => [ 'type' => 'text_style', 'label' => 'Title', 'default_font' => 'headings' ],
                    ],
            ],
            'checkout_login' => [
                    'label' => 'Sign-in Box', 'category' => 'dynamic', 'pages' => [ 'checkout' ], 'icon' => 'person',
                    'fields' => [
                            'label' => [ 'type' => 'text', 'label' => 'Text', 'tab' => 'content', 'default' => '', 'placeholder' => 'Have an account?' ],
                    ] + self::CHECKOUT_STEP_FIELD + [
                    ],
            ],
            // The first checkout blocks held several parts each; they're split into the blocks
            // below (split_checkout_blocks). Kept so older lists still read: never offered ('pages' empty).
            'checkout_details' => [
                    'label' => 'Customer Details', 'category' => 'dynamic', 'pages' => [], 'legacy' => true, 'icon' => 'person',
                    'fields' => [
                            'show_coupon' => [ 'type' => 'toggle', 'label' => 'Coupon box', 'tab' => 'content', 'default' => true ],
                    ],
            ],
            'checkout_summary' => [
                    'label' => 'Order Summary', 'category' => 'dynamic', 'pages' => [], 'legacy' => true, 'icon' => 'cart',
                    'fields' => [
                            'show_items' => [ 'type' => 'toggle', 'label' => 'The cart\'s items', 'tab' => 'content', 'default' => true ],
                    ],
            ],
            'checkout_contact' => [
                    'label' => 'Contact Details', 'category' => 'dynamic', 'pages' => [ 'checkout' ], 'icon' => 'person',
                    'fields' => [ 'title' => [ 'type' => 'text', 'label' => 'Title', 'tab' => 'content', 'default' => '', 'placeholder' => 'Personal Details' ],
                            // The guests' "Create an account" box right under these fields, instead of next to Place Order.
                            'show_signup' => [ 'type' => 'toggle', 'label' => 'Show "Create an account" here', 'tab' => 'content', 'default' => false,
                                    'help' => 'For shoppers who aren\'t signed in, while Settings → Sign-in lets them sign up at checkout. It then leaves the Place Order block.' ],
                            // The "send me offers" box (while the store offers it) here too, instead of next to Place Order.
                            'show_marketing' => [ 'type' => 'toggle', 'label' => 'Show the offers by email checkbox here', 'tab' => 'content', 'default' => false,
                                    'help' => 'While the store asks shoppers at checkout whether they want offers by email. It then leaves the Place Order block.' ] ] + self::CHECKOUT_CARD_FIELDS + self::CHECKOUT_FIELD_LOOK + self::CHECKOUT_STEP_FIELD,
            ],
            'checkout_shipping_address' => [
                    'label' => 'Shipping Address', 'category' => 'dynamic', 'pages' => [ 'checkout' ], 'icon' => 'person',
                    'fields' => [ 'title' => [ 'type' => 'text', 'label' => 'Title', 'tab' => 'content', 'default' => '', 'placeholder' => 'Shipping Address' ] ] + self::CHECKOUT_CARD_FIELDS + self::CHECKOUT_FIELD_LOOK + self::CHECKOUT_STEP_FIELD,
            ],
            'checkout_billing_address' => [
                    'label' => 'Billing Address', 'category' => 'dynamic', 'pages' => [ 'checkout' ], 'icon' => 'card',
                    'fields' => [ 'title' => [ 'type' => 'text', 'label' => 'Title', 'tab' => 'content', 'default' => '', 'placeholder' => 'Billing Address' ] ] + self::CHECKOUT_CARD_FIELDS + self::CHECKOUT_FIELD_LOOK + self::CHECKOUT_STEP_FIELD + [
                            'checkbox_label' => [ 'type' => 'text', 'label' => 'Checkbox Text', 'tab' => 'content', 'default' => '', 'placeholder' => 'Different billing address?' ],
                    ],
            ],
            'checkout_coupon' => [
                    'label' => 'Coupon Box', 'category' => 'dynamic', 'pages' => [ 'checkout', 'cart', 'drawer_cart' ], 'icon' => 'tag',
                    'fields' => [ 'title' => [ 'type' => 'text', 'label' => 'Title', 'tab' => 'content', 'default' => '', 'placeholder' => 'Coupon', 'show_if' => [ 'show_title' => true ] ] ] + self::CHECKOUT_CARD_FIELDS + self::CHECKOUT_FIELD_LOOK + self::CHECKOUT_STEP_FIELD + [
                            'button_label' => [ 'type' => 'text', 'label' => 'Button Text', 'tab' => 'content', 'default' => '', 'placeholder' => 'Apply' ],
                            'folded'       => [ 'type' => 'toggle', 'label' => 'Folded until clicked', 'tab' => 'content', 'default' => false,
                                    'help' => 'Shows "Have a coupon?" and opens the field on a click. Saves room in a drawer.' ],
                            'folded_text'  => [ 'type' => 'text', 'label' => 'Text to open it', 'tab' => 'content', 'default' => '', 'placeholder' => 'Have a coupon?', 'show_if' => [ 'folded' => true ] ],
                            'button_bg'    => [ 'type' => 'color', 'label' => 'Button Color', 'tab' => 'style', 'default' => '' ],
                            'button_text'  => [ 'type' => 'color', 'label' => 'Button Text Color', 'tab' => 'style', 'default' => '' ],
                            'button_radius' => [ 'type' => 'length', 'label' => 'Button Corner Radius', 'tab' => 'style', 'placeholder' => 'e.g. 999px' ],
                    ],
            ],
            // The customer's note for the order (WooCommerce's order note): the owner sees it on the order.
            'checkout_note' => [
                    'label' => 'Order Note', 'category' => 'dynamic', 'pages' => [ 'checkout' ], 'icon' => 'text',
                    'fields' => [ 'title' => [ 'type' => 'text', 'label' => 'Title', 'tab' => 'content', 'default' => '', 'placeholder' => 'Order Note' ] ] + self::CHECKOUT_CARD_FIELDS + self::CHECKOUT_FIELD_LOOK + self::CHECKOUT_STEP_FIELD + [
                            'field_label' => [ 'type' => 'text', 'label' => 'Text in the Field', 'tab' => 'content', 'default' => '', 'placeholder' => 'Notes about your order, e.g. delivery instructions' ],
                    ],
            ],
            'checkout_items' => [
                    'label' => 'Cart Items', 'category' => 'dynamic', 'pages' => [ 'checkout' ], 'icon' => 'cart',
                    'fields' => [ 'title' => [ 'type' => 'text', 'label' => 'Title', 'tab' => 'content', 'default' => '', 'placeholder' => 'Your Cart' ] ] + self::CHECKOUT_CARD_FIELDS + self::CHECKOUT_STEP_FIELD + [
                            'image_size' => [ 'type' => 'length', 'label' => 'Photo Size', 'tab' => 'style', 'units' => [ 'px' ], 'placeholder' => '100px' ],
                            'ts:item'    => [ 'type' => 'text_style', 'label' => 'Items', 'parts' => [ 'font', 'size', 'weight', 'color' ] ],
                    ],
            ],
            'checkout_shipping' => [
                    'label' => 'Delivery Options', 'category' => 'dynamic', 'pages' => [ 'checkout' ], 'icon' => 'cart',
                    'fields' => [ 'title' => [ 'type' => 'text', 'label' => 'Title', 'tab' => 'content', 'default' => '', 'placeholder' => 'Choose Shipping Method' ] ] + self::CHECKOUT_CARD_FIELDS + self::CHECKOUT_STEP_FIELD + [
                            'choice_color' => [ 'type' => 'color', 'label' => 'Chosen Option Color', 'tab' => 'style', 'default' => '' ],
                            'ts:option'    => [ 'type' => 'text_style', 'label' => 'Options', 'parts' => [ 'font', 'size', 'weight', 'color' ] ],
                    ],
            ],
            'checkout_payment' => [
                    'label' => 'Payment Options', 'category' => 'dynamic', 'pages' => [ 'checkout' ], 'icon' => 'card',
                    'fields' => [ 'title' => [ 'type' => 'text', 'label' => 'Title', 'tab' => 'content', 'default' => '', 'placeholder' => 'Payment Method' ] ] + self::CHECKOUT_CARD_FIELDS + self::CHECKOUT_STEP_FIELD + [
                            'choice_color' => [ 'type' => 'color', 'label' => 'Chosen Option Color', 'tab' => 'style', 'default' => '' ],
                            'ts:option'    => [ 'type' => 'text_style', 'label' => 'Options', 'parts' => [ 'font', 'size', 'weight', 'color' ] ],
                    ],
            ],
            'checkout_totals' => [
                    'label' => 'Order Totals', 'category' => 'dynamic', 'pages' => [ 'checkout' ], 'icon' => 'products',
                    'fields' => [ 'title' => [ 'type' => 'text', 'label' => 'Title', 'tab' => 'content', 'default' => '', 'placeholder' => 'Order Summary' ] ] + self::CHECKOUT_CARD_FIELDS + self::CHECKOUT_STEP_FIELD + [
                            'show_discount' => [ 'type' => 'toggle', 'label' => 'Show the discount', 'tab' => 'content', 'default' => true ],
                            'ts:total'      => [ 'type' => 'text_style', 'label' => 'Total', 'default_font' => 'headings' ],
                    ],
            ],
            // A folding "Order summary": the items, a coupon box and the totals under a header with the
            // total. Open or closed when the page opens, set for computers and phones apart.
            'checkout_order_summary' => [
                    'label' => 'Order Summary', 'category' => 'dynamic', 'pages' => [ 'checkout' ], 'icon' => 'cart',
                    'fields' => [
                            'title'        => [ 'type' => 'text', 'label' => 'Title', 'tab' => 'content', 'default' => '', 'placeholder' => 'Order summary' ],
                            'show_total'   => [ 'type' => 'toggle', 'label' => 'The total next to the title', 'tab' => 'content', 'default' => true ],
                            'show_items'   => [ 'type' => 'toggle', 'label' => 'The cart\'s items', 'tab' => 'content', 'group' => 'Inside', 'default' => true ],
                            'show_coupon'  => [ 'type' => 'toggle', 'label' => 'Coupon box', 'tab' => 'content', 'group' => 'Inside', 'default' => false ],
                            'show_lines'   => [ 'type' => 'toggle', 'label' => 'Subtotal, shipping and discount', 'tab' => 'content', 'group' => 'Inside', 'default' => true ],
                            'show_grand'   => [ 'type' => 'toggle', 'label' => 'The total', 'tab' => 'content', 'group' => 'Inside', 'default' => true ],
                            'open_desktop' => [ 'type' => 'toggle', 'label' => 'Open on computers and tablets', 'tab' => 'content', 'group' => 'When the page opens', 'default' => true ],
                            'open_mobile'  => [ 'type' => 'toggle', 'label' => 'Open on phones', 'tab' => 'content', 'group' => 'When the page opens', 'default' => false ],
                            'card'         => self::CHECKOUT_CARD_FIELDS['card'],
                            'image_size'   => [ 'type' => 'length', 'label' => 'Photo Size', 'tab' => 'style', 'units' => [ 'px' ], 'placeholder' => '64px' ],
                            'ts:title'     => self::CHECKOUT_CARD_FIELDS['ts:title'],
                            'ts:item'      => [ 'type' => 'text_style', 'label' => 'Items', 'parts' => [ 'font', 'size', 'weight', 'color' ] ],
                            'ts:total'     => [ 'type' => 'text_style', 'label' => 'Total', 'default_font' => 'headings' ],
                            'cashback'      => [ 'type' => 'toggle', 'label' => 'Show What This Order Gives Back', 'tab' => 'content', 'group' => 'Cashback', 'default' => false,
                                    'help' => 'Marketing → Cashback on: "You\'ll get ₪X back as credit", worked out from the products in the cart. Shoppers who aren\'t signed in get a sign-in link. Off = the note from Marketing → Cashback.' ],
                            'cashback_text' => [ 'type' => 'text', 'label' => 'Cashback Text', 'tab' => 'content', 'group' => 'Cashback', 'default' => '', 'show_if' => [ 'cashback' => true ],
                                    'help' => 'Empty = the built-in text. {amount} = the credit.' ],
                            'ts:cashback'   => [ 'type' => 'text_style', 'label' => 'Cashback Text', 'parts' => [ 'font', 'size', 'weight', 'color' ], 'show_if' => [ 'cashback' => true ] ],
                            'cashback_link' => [ 'type' => 'url', 'label' => 'Sign-in Link', 'tab' => 'content', 'group' => 'Cashback', 'default' => '', 'placeholder' => '/my-account',
                                    'help' => 'Where "Sign in or create an account" goes for shoppers who aren\'t signed in. Empty = My account. A popup link (#popup:…) opens that popup.',
                                    'show_if' => [ 'cashback' => true ] ],
                    ] + self::CHECKOUT_FIELD_LOOK + self::CHECKOUT_STEP_FIELD,
            ],
            // Delivery or pickup: Pickup uses the store's local pickup methods (Settings → Shipping)
            // and needs no address. Hidden when the store has no pickup, or nothing needs shipping.
            'checkout_delivery_mode' => [
                    'label' => 'Delivery or Pickup', 'category' => 'dynamic', 'pages' => [ 'checkout' ], 'icon' => 'shipping',
                    'fields' => [
                            'title'          => [ 'type' => 'text', 'label' => 'Title', 'tab' => 'content', 'default' => '', 'placeholder' => 'How would you like to get your order?' ],
                            'delivery_label' => [ 'type' => 'text', 'label' => 'Delivery Text', 'tab' => 'content', 'default' => '', 'placeholder' => 'Delivery' ],
                            'pickup_label'   => [ 'type' => 'text', 'label' => 'Pickup Text', 'tab' => 'content', 'default' => '', 'placeholder' => 'Pickup' ],
                            'choice_color'   => [ 'type' => 'color', 'label' => 'Chosen Option Color', 'tab' => 'style', 'default' => '' ],
                            'ts:option'      => [ 'type' => 'text_style', 'label' => 'Options', 'parts' => [ 'font', 'size', 'weight', 'color' ] ],
                    ] + self::CHECKOUT_CARD_FIELDS + self::CHECKOUT_STEP_FIELD,
            ],
            // The checkout's steps (2026-11-11): each step is an inner section in the block's own
            // `blocks` (its label is the step's title; empty: Details / Delivery / Payment / Step N),
            // holding that step's blocks. The block draws the steps bar above the step shown. Blocks
            // outside it show on every step. With "Checkout in steps" off (Settings → Checkout) the
            // steps show one under the other, no bar. See holds_blocks().
            'checkout_steps' => [
                    'label' => 'Checkout Steps', 'category' => 'dynamic', 'pages' => [ 'checkout' ], 'icon' => 'products',
                    'holds' => 'steps',
                    'fields' => [
                            'show_bar'       => [ 'type' => 'toggle', 'label' => 'Show the steps bar', 'tab' => 'content', 'default' => true,
                                    'help' => 'The row of step names above the step. Used when the checkout is in steps (Settings → Checkout).' ],
                            'bar_gap'        => [ 'type' => 'length', 'label' => 'Space Under the Bar', 'tab' => 'style', 'responsive' => true, 'placeholder' => '16px' ],
                            'active_color'   => [ 'type' => 'color', 'label' => 'Current Step Color', 'tab' => 'style', 'default' => '' ],
                            'ts:steps'       => [ 'type' => 'text_style', 'label' => 'Steps', 'parts' => [ 'font', 'size', 'weight' ] ],
                    ],
            ],
            'checkout_place_order' => [
                    'label' => 'Place Order', 'category' => 'dynamic', 'pages' => [ 'checkout' ], 'icon' => 'check',
                    'fields' => [
                            'show_total'   => [ 'type' => 'toggle', 'label' => 'Show the total above the button', 'tab' => 'content', 'default' => true,
                                    'help' => 'Turn off when the page has an Order Totals block.' ],
                            'card'         => [ 'type' => 'toggle', 'label' => 'In a card', 'tab' => 'style', 'default' => true ],
                            'button_label' => [ 'type' => 'text', 'label' => 'Button Text', 'tab' => 'content', 'default' => '', 'placeholder' => 'Place Order' ],
                            'continue_label' => [ 'type' => 'text', 'label' => 'Button Text Before the Last Step', 'tab' => 'content', 'default' => '', 'placeholder' => 'Continue', 'help' => 'When the checkout is in steps.' ],
                            // The terms: shown while the store has a published Terms or Privacy page and the checkout asks for them.
                            'terms_look'   => [ 'type' => 'select', 'label' => 'Agreeing To The Terms', 'tab' => 'content', 'group' => 'Terms', 'default' => 'checkbox',
                                    'options' => [ 'checkbox' => 'A box to tick', 'line' => 'A line under the button, no box' ],
                                    'help' => 'With a line, placing the order counts as agreeing (it is still recorded on the order). Shown while your store has a published Terms or Privacy page.' ],
                            'terms_text'   => [ 'type' => 'text', 'label' => 'Terms Text', 'tab' => 'content', 'group' => 'Terms', 'default' => '',
                                    'placeholder' => 'I have read and agree to the {terms} and the {privacy} of this store.',
                                    'help' => 'Write {terms} and {privacy} where the links go. Leave empty for the built-in text.' ],
                            'terms_open'   => [ 'type' => 'select', 'label' => 'Open The Pages In', 'tab' => 'content', 'group' => 'Terms', 'default' => 'popup',
                                    'options' => [ 'popup' => 'A popup on the checkout', 'tab' => 'A new tab' ] ],
                            'full_width'   => [ 'type' => 'toggle', 'label' => 'Full-width button', 'tab' => 'style', 'default' => false ],
                            'button_bg'    => [ 'type' => 'color', 'label' => 'Button Color', 'tab' => 'style', 'default' => '' ],
                            'button_text'  => [ 'type' => 'color', 'label' => 'Button Text Color', 'tab' => 'style', 'default' => '' ],
                            'button_radius' => [ 'type' => 'length', 'label' => 'Button Corner Radius', 'tab' => 'style', 'placeholder' => 'e.g. 999px' ],
                            'button_height' => [ 'type' => 'length', 'label' => 'Button Height', 'tab' => 'style', 'placeholder' => 'e.g. 54px' ],
                    ],
            ],

            /* ---- Customer: one detail of the signed-in shopper per block, on any page, header, footer, popup or drawer
               (owner, 2026-12-27). The browser fills it in after the session check: never in the server's page. ---- */
            'customer_first_name' => [ 'label' => 'Customer First Name', 'category' => 'customer', 'kinds' => [ 'store' ], 'icon' => 'person', 'fields' => self::CUSTOMER_FIELDS ],
            'customer_last_name' => [ 'label' => 'Customer Last Name', 'category' => 'customer', 'kinds' => [ 'store' ], 'icon' => 'person', 'fields' => self::CUSTOMER_FIELDS ],
            'customer_full_name' => [ 'label' => 'Customer Full Name', 'category' => 'customer', 'kinds' => [ 'store' ], 'icon' => 'person', 'fields' => self::CUSTOMER_FIELDS ],
            'customer_initials' => [ 'label' => 'Customer Initials', 'category' => 'customer', 'kinds' => [ 'store' ], 'icon' => 'person',
                    'fields' => [
                            'show_guest' => [ 'type' => 'toggle', 'label' => 'Show a person icon to visitors', 'tab' => 'content', 'default' => false,
                                    'help' => 'For people who aren\'t signed in. Off: they don\'t see this block.' ],
                            'link_url'   => [ 'type' => 'url', 'label' => 'Link (optional)', 'tab' => 'content', 'default' => '', 'placeholder' => '/my-account' ],
                            'alignment'  => [ 'type' => 'select', 'label' => 'Alignment', 'tab' => 'style', 'responsive' => true, 'options' => self::ALIGN_OPTIONS, 'default' => 'default' ],
                            'size'       => [ 'type' => 'length', 'label' => 'Circle Size', 'tab' => 'style', 'responsive' => true, 'placeholder' => '44px' ],
                            'circle_bg'  => [ 'type' => 'color', 'label' => 'Circle Color', 'tab' => 'style' ],
                            'radius'     => [ 'type' => 'length', 'label' => 'Corner Radius', 'tab' => 'style', 'placeholder' => '50%' ],
                            'ts:letters' => [ 'type' => 'text_style', 'label' => 'Letters', 'parts' => [ 'font', 'size', 'weight', 'color' ], 'gradient' => false ],
                    ],
            ],
            'customer_email' => [ 'label' => 'Customer Email', 'category' => 'customer', 'kinds' => [ 'store' ], 'icon' => 'email', 'fields' => self::CUSTOMER_FIELDS ],
            'customer_phone' => [ 'label' => 'Customer Phone', 'category' => 'customer', 'kinds' => [ 'store' ], 'icon' => 'phone', 'fields' => self::CUSTOMER_FIELDS ],
            'customer_city' => [ 'label' => 'Customer City', 'category' => 'customer', 'kinds' => [ 'store' ], 'icon' => 'location', 'fields' => self::CUSTOMER_FIELDS ],
            'customer_orders' => [ 'label' => 'Customer Orders Count', 'category' => 'customer', 'kinds' => [ 'store' ], 'icon' => 'cart', 'fields' => self::CUSTOMER_FIELDS ],
            'customer_credit' => [ 'label' => 'Customer Store Credit', 'category' => 'customer', 'kinds' => [ 'store' ], 'icon' => 'cart', 'fields' => self::CUSTOMER_FIELDS ],
            'customer_since' => [ 'label' => 'Customer Since', 'category' => 'customer', 'kinds' => [ 'store' ], 'icon' => 'person', 'fields' => [
                            'date_format' => [ 'type' => 'select', 'label' => 'Date', 'tab' => 'content', 'default' => 'month',
                                    'options' => [ 'month' => 'Month and year', 'year' => 'Year only', 'full' => 'The full date' ] ],
                    ] + self::CUSTOMER_FIELDS ],

            /* ---- Signing in: the forms go on any page; the account blocks belong to My account. ---- */
            'login_form' => [
                    'label' => 'Sign In Form', 'category' => 'interactive', 'icon' => 'person',
                    'fields' => [ 'title' => [ 'type' => 'text', 'label' => 'Title', 'tab' => 'content', 'default' => '', 'placeholder' => 'Sign in' ] ]
                            + self::CHECKOUT_CARD_FIELDS + self::AUTH_FORM_FIELDS + self::CHECKOUT_FIELD_LOOK + [
                            'show_remember' => [ 'type' => 'toggle', 'label' => 'Show "Remember me"', 'tab' => 'content', 'default' => true ],
                            'show_forgot'   => [ 'type' => 'toggle', 'label' => 'Show "Forgot password?"', 'tab' => 'content', 'default' => true ],
                    ],
            ],
            'signup_form' => [
                    'label' => 'Sign Up Form', 'category' => 'interactive', 'icon' => 'person',
                    'fields' => [ 'title' => [ 'type' => 'text', 'label' => 'Title', 'tab' => 'content', 'default' => '', 'placeholder' => 'Create an account',
                            'help' => 'Shows nothing while sign-up is off (Store builder → My account).' ] ]
                            + self::CHECKOUT_CARD_FIELDS + self::AUTH_FORM_FIELDS + self::CHECKOUT_FIELD_LOOK,
            ],
            'account_title' => [
                    'label' => 'Account Title', 'category' => 'dynamic', 'pages' => [ 'account' ], 'icon' => 'title',
                    'fields' => [
                            'title' => [ 'type' => 'text', 'label' => 'Title', 'tab' => 'content', 'default' => '', 'placeholder' => 'My account' ],
                            'tag'   => [ 'type' => 'select', 'label' => 'Heading Level', 'tab' => 'content', 'default' => 'h1', 'options' => [ 'h1' => 'H1', 'h2' => 'H2' ] ],
                            'align' => [ 'type' => 'select', 'label' => 'Alignment', 'tab' => 'style', 'default' => 'default', 'options' => self::ALIGN_OPTIONS ],
                            'ts:title' => [ 'type' => 'text_style', 'label' => 'Title', 'default_font' => 'headings' ],
                    ],
            ],
            'account_menu' => [
                    'label' => 'Account Menu', 'category' => 'dynamic', 'pages' => [ 'account' ], 'icon' => 'menu',
                    'fields' => [
                            'layout' => [ 'type' => 'select', 'label' => 'Show As', 'tab' => 'content', 'responsive' => true,
                                    'default' => [ 'desktop' => 'list', 'tablet' => 'list', 'mobile' => 'tabs' ],
                                    'options' => [ 'list' => 'A list down the side', 'tabs' => 'Tabs in a row' ] ],
                            'show_dashboard' => [ 'type' => 'toggle', 'label' => 'Dashboard', 'tab' => 'content', 'group' => 'Links', 'default' => true ],
                            'dashboard_label' => [ 'type' => 'text', 'label' => 'Dashboard Text', 'tab' => 'content', 'group' => 'Links', 'placeholder' => 'Dashboard', 'show_if' => [ 'show_dashboard' => true ] ],
                            'show_orders'    => [ 'type' => 'toggle', 'label' => 'My Orders', 'tab' => 'content', 'group' => 'Links', 'default' => true ],
                            'orders_label'   => [ 'type' => 'text', 'label' => 'My Orders Text', 'tab' => 'content', 'group' => 'Links', 'placeholder' => 'My Orders', 'show_if' => [ 'show_orders' => true ] ],
                            'show_details'   => [ 'type' => 'toggle', 'label' => 'Account Details', 'tab' => 'content', 'group' => 'Links', 'default' => true ],
                            'details_label'  => [ 'type' => 'text', 'label' => 'Account Details Text', 'tab' => 'content', 'group' => 'Links', 'placeholder' => 'Account Details', 'show_if' => [ 'show_details' => true ] ],
                            'show_logout'    => [ 'type' => 'toggle', 'label' => 'Sign out', 'tab' => 'content', 'group' => 'Links', 'default' => true ],
                            'logout_label'   => [ 'type' => 'text', 'label' => 'Sign Out Text', 'tab' => 'content', 'group' => 'Links', 'placeholder' => 'Sign out', 'show_if' => [ 'show_logout' => true ] ],
                            'gap'          => [ 'type' => 'length', 'label' => 'Space Between Links', 'tab' => 'style', 'group' => 'Links', 'subgroup' => 'Spacing', 'responsive' => true, 'placeholder' => '4px' ],
                            'link_padding' => [ 'type' => 'sides', 'label' => 'Link Padding', 'tab' => 'style', 'group' => 'Links', 'subgroup' => 'Spacing', 'responsive' => true ],
                            'link_radius'  => [ 'type' => 'length', 'label' => 'Link Corner Radius', 'tab' => 'style', 'group' => 'Links', 'subgroup' => 'Spacing', 'placeholder' => '8px' ],
                            'active_color' => [ 'type' => 'color', 'label' => 'Current Part Text Color', 'tab' => 'style', 'group' => 'Links', 'subgroup' => 'Colors' ],
                            'active_bg'    => [ 'type' => 'color', 'label' => 'Current Part Background', 'tab' => 'style', 'group' => 'Links', 'subgroup' => 'Colors' ],
                            'hover_bg'     => [ 'type' => 'color', 'label' => 'Hover Background', 'tab' => 'style', 'group' => 'Links', 'subgroup' => 'Colors' ],
                            'ts:link' => [ 'type' => 'text_style', 'label' => 'Links' ],
                    ],
            ],
            'account_welcome' => [
                    'label' => 'Account Welcome', 'category' => 'dynamic', 'pages' => [ 'account' ], 'icon' => 'person',
                    'fields' => [
                            'title' => [ 'type' => 'text', 'label' => 'Title', 'tab' => 'content', 'default' => '', 'placeholder' => 'Hello, {name}',
                                    'help' => '{name} becomes the customer\'s first name.' ],
                            'text'  => [ 'type' => 'textarea', 'label' => 'Text', 'tab' => 'content', 'default' => '', 'placeholder' => 'From here you can see your orders and change your details.' ],
                            'show_links' => [ 'type' => 'toggle', 'label' => 'Show shortcuts to the other parts', 'tab' => 'content', 'default' => true ],
                            'show_on' => [ 'type' => 'select', 'label' => 'Show On', 'tab' => 'content', 'default' => 'own',
                                    'options' => [ 'own' => 'The Dashboard part only', 'always' => 'Every part of My account' ] ],
                            'ts:title' => [ 'type' => 'text_style', 'label' => 'Title', 'default_font' => 'headings' ],
                            'ts:text'  => [ 'type' => 'text_style', 'label' => 'Text' ],
                    ],
            ],
            'account_orders' => [
                    'label' => 'Account Orders', 'category' => 'dynamic', 'pages' => [ 'account' ], 'icon' => 'cart',
                    'fields' => [ 'title' => [ 'type' => 'text', 'label' => 'Title', 'tab' => 'content', 'default' => '', 'placeholder' => 'My Orders' ] ]
                            + self::CHECKOUT_CARD_FIELDS + self::ACCOUNT_PART_FIELD + [
                            'empty_text' => [ 'type' => 'text', 'label' => 'Text When There Are No Orders', 'tab' => 'content', 'default' => '', 'placeholder' => 'No orders yet.' ],
                    ],
            ],
            'account_details' => [
                    'label' => 'Account Details', 'category' => 'dynamic', 'pages' => [ 'account' ], 'icon' => 'person',
                    'fields' => [ 'title' => [ 'type' => 'text', 'label' => 'Title', 'tab' => 'content', 'default' => '', 'placeholder' => 'Account Details' ] ]
                            + self::CHECKOUT_CARD_FIELDS + self::ACCOUNT_PART_FIELD + self::CHECKOUT_FIELD_LOOK + [
                            'show_delete' => [ 'type' => 'toggle', 'label' => 'Let customers delete their account', 'tab' => 'content', 'default' => true,
                                    'help' => 'They confirm it by email. Privacy laws usually require offering it.' ],
                            'show_addresses' => [ 'type' => 'toggle', 'label' => 'Show saved addresses', 'tab' => 'content', 'default' => true,
                                    'help' => 'Customers add, change and delete the addresses they pick from at checkout.' ],
                            'button_bg'   => [ 'type' => 'color', 'label' => 'Button Color', 'tab' => 'style', 'default' => '' ],
                            'button_text' => [ 'type' => 'color', 'label' => 'Button Text Color', 'tab' => 'style', 'default' => '' ],
                    ],
            ],
            'account_logout' => [
                    'label' => 'Sign Out Button', 'category' => 'dynamic', 'pages' => [ 'account' ], 'icon' => 'button',
                    'fields' => [
                            'button_label' => [ 'type' => 'text', 'label' => 'Button Text', 'tab' => 'content', 'default' => '', 'placeholder' => 'Sign out' ],
                            'style'        => [ 'type' => 'select', 'label' => 'Style', 'tab' => 'style', 'default' => 'outline',
                                    'options' => [ 'filled' => 'Filled', 'outline' => 'Outline', 'link' => 'Underlined link' ] ],
                            'button_bg'    => [ 'type' => 'color', 'label' => 'Button Color', 'tab' => 'style', 'default' => '' ],
                            'button_text'  => [ 'type' => 'color', 'label' => 'Button Text Color', 'tab' => 'style', 'default' => '' ],
                    ],
            ],

            /* ---- The booking page (/booking/<id>?k=key, Appointments): Store builder → Shop pages → Booking page. ----
               Empty texts = the built-in one in the page's language. The defaults draw the page as it was before
               it became a Store builder page (2026-11-28); cancelling, refunds and free times follow Appointments. */
            'booking_details' => [
                    'label' => 'Booking Details', 'category' => 'dynamic', 'pages' => [ 'booking' ], 'icon' => 'event',
                    'fields' => [
                            'show_coming'  => [ 'type' => 'toggle', 'label' => 'Yes, I\'m coming', 'tab' => 'content', 'group' => 'Buttons', 'default' => true,
                                    'help' => 'Only for a service that asks the customer to confirm, before the booking.' ],
                            'coming_label' => [ 'type' => 'text', 'label' => 'Yes, I\'m Coming Text', 'tab' => 'content', 'group' => 'Buttons', 'default' => '', 'placeholder' => 'Yes, I\'m coming', 'show_if' => [ 'show_coming' => true ] ],
                            'show_move'    => [ 'type' => 'toggle', 'label' => 'Move to another time', 'tab' => 'content', 'group' => 'Buttons', 'default' => true,
                                    'help' => 'Follows how long before a booking it can be changed (Appointments → Settings).' ],
                            'move_label'   => [ 'type' => 'text', 'label' => 'Move Text', 'tab' => 'content', 'group' => 'Buttons', 'default' => '', 'placeholder' => 'Move to another time', 'show_if' => [ 'show_move' => true ] ],
                            'show_cancel'  => [ 'type' => 'toggle', 'label' => 'Cancel booking', 'tab' => 'content', 'group' => 'Buttons', 'default' => true ],
                            'cancel_label' => [ 'type' => 'text', 'label' => 'Cancel Text', 'tab' => 'content', 'group' => 'Buttons', 'default' => '', 'placeholder' => 'Cancel booking', 'show_if' => [ 'show_cancel' => true ] ],
                            'show_again'   => [ 'type' => 'toggle', 'label' => 'Book again', 'tab' => 'content', 'group' => 'Buttons', 'default' => false,
                                    'help' => 'On a cancelled or past booking.' ],
                            'again_label'  => [ 'type' => 'text', 'label' => 'Book Again Text', 'tab' => 'content', 'group' => 'Buttons', 'default' => '', 'placeholder' => 'Book again', 'show_if' => [ 'show_again' => true ] ],
                            'again_url'    => [ 'type' => 'url', 'label' => 'Book Again Link', 'tab' => 'content', 'group' => 'Buttons', 'default' => '', 'show_if' => [ 'show_again' => true ],
                                    'help' => 'Empty: the service\'s own product page, when it\'s also shown as a product (otherwise the button is hidden).' ],
                            'show_store'   => [ 'type' => 'toggle', 'label' => 'Go to the store', 'tab' => 'content', 'group' => 'Buttons', 'default' => true ],
                            'store_label'  => [ 'type' => 'text', 'label' => 'Go To The Store Text', 'tab' => 'content', 'group' => 'Buttons', 'default' => '', 'placeholder' => 'Go to the store', 'show_if' => [ 'show_store' => true ] ],
                            'show_map'      => [ 'type' => 'toggle', 'label' => 'Address and map', 'tab' => 'content', 'group' => 'What It Shows', 'default' => false,
                                    'help' => 'An "Open in Maps" link under the address, for bookings at a place.' ],
                            'show_calendar' => [ 'type' => 'toggle', 'label' => 'Add to calendar', 'tab' => 'content', 'group' => 'What It Shows', 'default' => true ],
                            'show_contact'  => [ 'type' => 'toggle', 'label' => 'Contact line', 'tab' => 'content', 'group' => 'What It Shows', 'default' => false,
                                    'help' => 'The phone and email from your store\'s contact details.' ],
                            'show_staff'    => [ 'type' => 'toggle', 'label' => 'Staff name', 'tab' => 'content', 'group' => 'What It Shows', 'default' => true ],
                            'show_price'    => [ 'type' => 'toggle', 'label' => 'Price and payment', 'tab' => 'content', 'group' => 'What It Shows', 'default' => true ],
                            'card'   => [ 'type' => 'toggle', 'label' => 'In a card', 'tab' => 'style', 'default' => false,
                                    'help' => 'A thin border, padding and rounded corners around the booking.' ],
                            'wide'   => [ 'type' => 'toggle', 'label' => 'Wider', 'tab' => 'style', 'default' => false ],
                            'accent' => [ 'type' => 'color', 'label' => 'Chosen Day And Time', 'tab' => 'style', 'default' => '' ],
                            'ts:title' => [ 'type' => 'text_style', 'label' => 'Title', 'default_font' => 'headings' ],
                            'ts:text'  => [ 'type' => 'text_style', 'label' => 'Text' ],
                    ],
            ],
            'booking_message' => [
                    'label' => 'Message For This Service', 'category' => 'dynamic', 'pages' => [ 'booking' ], 'icon' => 'text',
                    'fields' => [
                            'show_title' => [ 'type' => 'toggle', 'label' => 'Show the title', 'tab' => 'content', 'default' => true,
                                    'help' => 'Shows each service\'s own message (Appointments → Services → a service → Message on the booking page). Hidden when the service has none.' ],
                            'title' => [ 'type' => 'text', 'label' => 'Title', 'tab' => 'content', 'default' => '', 'placeholder' => 'Before you come', 'show_if' => [ 'show_title' => true ] ],
                            'look'  => [ 'type' => 'select', 'label' => 'Look', 'tab' => 'style', 'default' => 'note',
                                    'options' => [ 'note' => 'A coloured note', 'plain' => 'Plain text' ] ],
                            'note_bg' => [ 'type' => 'color', 'label' => 'Note Color', 'tab' => 'style', 'default' => '', 'show_if' => [ 'look' => 'note' ] ],
                            'ts:title' => [ 'type' => 'text_style', 'label' => 'Title', 'default_font' => 'headings' ],
                            'ts:text'  => [ 'type' => 'text_style', 'label' => 'Text' ],
                    ],
            ],

            /* ---- The thank-you page (order received, /thank-you): Store builder → Shop pages → Thank-you page. ---- */
            'thankyou_order' => [
                    'label' => 'Order Details', 'category' => 'dynamic', 'pages' => [ 'thank_you' ], 'icon' => 'cart',
                    'fields' => [
                            'title'         => [ 'type' => 'text', 'label' => 'Title', 'tab' => 'content', 'default' => '', 'placeholder' => 'Thank you!' ],
                            'show_greeting' => [ 'type' => 'toggle', 'label' => 'Show the line under the title', 'tab' => 'content', 'default' => true ],
                            'greeting'      => [ 'type' => 'textarea', 'label' => 'Line Under The Title', 'tab' => 'content', 'default' => '', 'show_if' => [ 'show_greeting' => true ],
                                    'placeholder' => 'Hey {first_name}. Your order is being processed and will get to you soon! Please check your email inbox at {email} for more details.',
                                    'help' => '{first_name} becomes the customer\'s first name, {email} their email.' ],
                            'show_summary'  => [ 'type' => 'toggle', 'label' => 'Order summary (amounts, delivery, pickup)', 'tab' => 'content', 'default' => true ],
                            'show_items'    => [ 'type' => 'toggle', 'label' => 'Products', 'tab' => 'content', 'default' => true ],
                            'show_images'   => [ 'type' => 'toggle', 'label' => 'Product photos', 'tab' => 'content', 'default' => true, 'show_if' => [ 'show_items' => true ] ],
                            'show_continue' => [ 'type' => 'toggle', 'label' => 'Continue shopping button', 'tab' => 'content', 'default' => true ],
                            'continue_label' => [ 'type' => 'text', 'label' => 'Button Text', 'tab' => 'content', 'default' => '', 'placeholder' => 'Continue shopping', 'show_if' => [ 'show_continue' => true ] ],
                            'continue_url'  => [ 'type' => 'url', 'label' => 'Button Link', 'tab' => 'content', 'default' => '', 'placeholder' => '/products', 'show_if' => [ 'show_continue' => true ] ],
                            'boxed'         => [ 'type' => 'toggle', 'label' => 'Details in cards', 'tab' => 'style', 'default' => true ],
                            'ts:title' => [ 'type' => 'text_style', 'label' => 'Title', 'default_font' => 'headings' ],
                            'ts:text'  => [ 'type' => 'text_style', 'label' => 'Text' ],
                    ],
            ],

            'latest_posts' => [
                    'label'  => 'Latest Blog Posts',
                    'category' => 'shop',
                    'icon'   => 'article',
                    'fields' => [
                            'count'        => [ 'type' => 'number', 'label' => 'Posts', 'tab' => 'content', 'min' => 1, 'max' => 12, 'default' => 3 ],
                            'card_template' => [ 'type' => 'loop_template', 'loop' => 'post', 'label' => 'Loop Template', 'tab' => 'content', 'default' => '' ],
                            'columns'      => [ 'type' => 'number', 'label' => 'Posts Per Row', 'tab' => 'content', 'responsive' => true, 'min' => 1, 'max' => 4,
                                    'default' => [ 'desktop' => 3, 'tablet' => 2, 'mobile' => 1 ] ],
                            'show_excerpt' => [ 'type' => 'toggle', 'label' => 'Show the summary', 'tab' => 'content', 'default' => true ],
                            'show_date'    => [ 'type' => 'toggle', 'label' => 'Show the date', 'tab' => 'content', 'default' => true ],
                            'button_label' => [ 'type' => 'text', 'label' => 'Link to the blog', 'tab' => 'content', 'default' => 'All posts',
                                    'help' => 'Leave empty for no link.' ],
                            'ts:card_title' => [ 'type' => 'text_style', 'label' => 'Post Titles', 'default_font' => 'headings' ],
                            'ts:excerpt' => [ 'type' => 'text_style', 'label' => 'Summaries', 'parts' => [ 'font', 'size', 'line_height', 'color', 'spacing', 'case' ] ],
                    ],
            ],
            'category_grid' => [
                    'label'  => 'Category Grid',
                    'category' => 'shop',
                    'icon'   => 'category',
                    'fields' => [
                            'category_ids' => [ 'type' => 'categories', 'label' => 'Categories', 'tab' => 'content',
                                    'help' => 'Leave empty to show all top-level categories (that have products).' ],
                            'card_template' => [ 'type' => 'loop_template', 'loop' => 'category', 'label' => 'Loop Template', 'tab' => 'content', 'default' => '' ],
                            'columns' => [ 'type' => 'number', 'label' => 'Categories Per Row', 'tab' => 'content', 'responsive' => true, 'min' => 1, 'max' => 6,
                                    'default' => [ 'desktop' => 4, 'tablet' => 2, 'mobile' => 2 ] ],
                            'gap' => [ 'type' => 'length', 'label' => 'Gap Between Categories', 'tab' => 'style', 'group' => 'Layout', 'responsive' => true, 'placeholder' => '16px' ],
                    ],
            ],
            'testimonials' => [
                    'label'  => 'Testimonials',
                    'category' => 'trust',
                    'icon'   => 'format-quote',
                    'fields' => [
                            'display_style'  => [ 'type' => 'select', 'label' => 'Display Style', 'tab' => 'content', 'default' => 'grid',
                                    'options' => [ 'grid' => 'Grid', 'carousel' => 'Carousel' ] ],
                            'card_template' => [ 'type' => 'loop_template', 'loop' => 'review', 'label' => 'Loop Template', 'tab' => 'content', 'default' => '' ],

                            'items_per_view' => [ 'type' => 'number', 'label' => 'Items Per Row / Slide', 'tab' => 'content', 'responsive' => true, 'min' => 1, 'max' => 6,
                                    'default' => [ 'desktop' => 3, 'tablet' => 2, 'mobile' => 1 ] ],
                            'items' => [ 'type' => 'repeater', 'label' => 'Testimonials', 'tab' => 'content', 'max_items' => 20,
                                    'title_field' => 'name', 'item_label' => 'Testimonial', 'add_label' => '+ Add Testimonial',
                                    'fields' => [
                                            'name'        => [ 'type' => 'text', 'label' => 'Name and Title' ],
                                            'rating'      => [ 'type' => 'select', 'label' => 'Rating', 'default' => '5',
                                                    'options' => [ '5' => '★★★★★', '4' => '★★★★', '3' => '★★★', '2' => '★★', '1' => '★' ] ],
                                            'review_text' => [ 'type' => 'textarea', 'label' => 'Review Text' ],
                                            'verified'    => [ 'type' => 'toggle', 'label' => 'Verified buyer', 'help' => 'For loop templates with a "Verified buyer" label.' ],
                                            'product_label' => [ 'type' => 'text', 'label' => 'Product (optional)', 'placeholder' => 'e.g. Noa hoops' ],
                                            'product_url' => [ 'type' => 'url', 'label' => 'Product Link (optional)', 'placeholder' => '/product/noa-hoops' ],
                                    ],
                            ],
                            'star_color' => [ 'type' => 'color', 'label' => 'Star Color', 'tab' => 'style', 'group' => 'Stars' ],
                            'ts:name' => [ 'type' => 'text_style', 'label' => 'Names', 'default_font' => 'headings' ],
                            'ts:review' => [ 'type' => 'text_style', 'label' => 'Reviews', 'parts' => [ 'font', 'size', 'line_height', 'color', 'spacing', 'case' ] ],
                    ],
            ],
            'advantages' => [
                    'label'  => 'Advantages / Trust Badges',
                    'category' => 'trust',
                    'icon'   => 'awards',
                    'fields' => [
                            'items' => [ 'type' => 'repeater', 'label' => 'Cards', 'tab' => 'content', 'max_items' => 8,
                                    'title_field' => 'title', 'item_label' => 'Card', 'add_label' => '+ Add Card',
                                    'fields' => [
                                            'icon'        => [ 'type' => 'icon', 'label' => 'Icon', 'icon_set' => 'advantage', 'default' => 'shipping' ],
                                            'custom_icon' => [ 'type' => 'image', 'label' => 'Custom Icon', 'show_if' => [ 'icon' => 'custom' ] ],
                                            'title'       => [ 'type' => 'text', 'label' => 'Title' ],
                                            'text'        => [ 'type' => 'textarea', 'label' => 'Description' ],
                                    ],
                            ],
                            'cols' => [ 'type' => 'number', 'label' => 'Cards Per Row', 'tab' => 'style', 'group' => 'Cards', 'subgroup' => 'Layout', 'responsive' => true, 'min' => 1, 'max' => 8, 'placeholder' => '3' ],
                            'cards_gap' => [ 'type' => 'length', 'label' => 'Gap Between Cards', 'tab' => 'style', 'group' => 'Cards', 'subgroup' => 'Layout', 'responsive' => true, 'placeholder' => '24px' ],
                            'card_align' => [ 'type' => 'select', 'label' => 'Alignment', 'tab' => 'style', 'group' => 'Cards', 'subgroup' => 'Layout', 'responsive' => true, 'options' => self::ALIGN_OPTIONS, 'default' => 'default' ],
                            'card_bg' => [ 'type' => 'color', 'label' => 'Background', 'tab' => 'style', 'group' => 'Cards', 'subgroup' => 'Card box' ],
                            'card_radius' => [ 'type' => 'length', 'label' => 'Corner Radius', 'tab' => 'style', 'group' => 'Cards', 'subgroup' => 'Card box', 'placeholder' => '0px' ],
                            'card_padding' => [ 'type' => 'sides', 'label' => 'Inner Padding', 'tab' => 'style', 'group' => 'Cards', 'subgroup' => 'Card box', 'responsive' => true ],
                            'card_border_width' => [ 'type' => 'length', 'label' => 'Border Width', 'tab' => 'style', 'group' => 'Cards', 'subgroup' => 'Border', 'placeholder' => '0px' ],
                            'card_border_color' => [ 'type' => 'color', 'label' => 'Border Color', 'tab' => 'style', 'group' => 'Cards', 'subgroup' => 'Border' ],
                            'icon_size' => [ 'type' => 'length', 'label' => 'Size', 'tab' => 'style', 'group' => 'Icon', 'subgroup' => 'Size', 'responsive' => true, 'placeholder' => '40px' ],
                            'icon_color' => [ 'type' => 'color', 'label' => 'Color', 'tab' => 'style', 'group' => 'Icon', 'subgroup' => 'Colors' ],
                            'icon_hover' => [ 'type' => 'color', 'label' => 'Color on Hover', 'tab' => 'style', 'group' => 'Icon', 'subgroup' => 'Colors' ],
                            'icon_bg' => [ 'type' => 'color', 'label' => 'Background', 'tab' => 'style', 'group' => 'Icon', 'subgroup' => 'Icon background' ],
                            'icon_padding' => [ 'type' => 'length', 'label' => 'Padding', 'tab' => 'style', 'group' => 'Icon', 'subgroup' => 'Icon background', 'placeholder' => '0px' ],
                            'icon_radius' => [ 'type' => 'length', 'label' => 'Corner Radius', 'tab' => 'style', 'group' => 'Icon', 'subgroup' => 'Icon background', 'placeholder' => '0px' ],
                            'icon_gap' => [ 'type' => 'length', 'label' => 'Space Below', 'tab' => 'style', 'group' => 'Icon', 'subgroup' => 'Spacing', 'responsive' => true, 'placeholder' => '22px' ],
                            'ts:title' => [ 'type' => 'text_style', 'label' => 'Title' ],
                            'title_gap' => [ 'type' => 'length', 'label' => 'Space Below', 'tab' => 'style', 'group' => 'Title', 'subgroup' => 'Spacing', 'responsive' => true, 'placeholder' => '18px' ],
                            'ts:desc' => [ 'type' => 'text_style', 'label' => 'Description', 'parts' => [ 'font', 'size', 'line_height', 'color', 'spacing', 'case' ] ],
                            'mobile_divider' => [ 'type' => 'toggle', 'label' => 'Line between cards on phones', 'tab' => 'style', 'group' => 'Line between cards', 'default' => true ],
                            'line_color' => [ 'type' => 'color', 'label' => 'Line Color', 'tab' => 'style', 'group' => 'Line between cards', 'show_if' => [ 'mobile_divider' => true ] ],
                            'text_color' => [ 'type' => 'color', 'label' => 'Text Color', 'tab' => 'style', 'group' => 'Text color', 'help' => 'Titles and descriptions, unless they have their own color.' ],
                    ],
            ],

            /* ---- Media ---- */

            // A 3D model (2026-12-07, plans/3d-sections.md, approved prototype plans/3d-sections-proto): Google's
            // model-viewer in aura (Model3dBlock.vue), loaded only near the screen; the server draws the still picture.
            // Turn and look (spin, zoom, points to tap) or a scroll story (the camera moves between saved angles, a text
            // per angle in one of five looks). Angles and points are taken in the live preview, never typed:
            // model_view = { theta, phi, radius, tx, ty, tz, fov }, model_spot = { p: [x,y,z], n: [x,y,z] } (model-viewer units).
            // A product's own model: product meta _qwoo_model_3d, read by the storefront as product.model_3d { url, poster }.
            'model_3d' => [
                    'label'    => '3D Model',
                    'category' => 'interactive',
                    'icon'     => 'view-in-ar',
                    'summary'  => 'mode',
                    // A new one: the model turns slowly, the arrow-to-the-part look (owner, 2026-12-07).
                    'start'    => [ 'data' => [ 'auto_rotate' => true, 'text_look' => 'arrow' ] ],
                    'fields'   => [
                            'source'      => [ 'type' => 'select', 'label' => 'Which Model', 'tab' => 'content', 'default' => 'product',
                                    'options' => [ 'product' => 'This page\'s product (its 3D model)', 'file' => 'A 3D file from Media (.glb)' ],
                                    'help' => 'A product gets its model in Products → the product → 3D model. On pages that aren\'t a product page, choose a file.' ],
                            'model_file'  => [ 'type' => 'model', 'label' => '3D File', 'tab' => 'content', 'show_if' => [ 'source' => 'file' ] ],
                            'poster'      => [ 'type' => 'image', 'label' => 'Still Picture (optional)', 'tab' => 'content',
                                    'help' => 'Shown until the model loads. Empty: the product\'s own still picture.' ],
                            'alt'         => [ 'type' => 'text', 'label' => 'Name For Screen Readers', 'tab' => 'content', 'placeholder' => 'e.g. Green ceramic mug' ],
                            'mode'        => [ 'type' => 'select', 'label' => 'How It Moves', 'tab' => 'content', 'default' => 'turn',
                                    'options' => [ 'turn' => 'Turn and look', 'hand' => 'Turned by hand, with labels', 'story' => 'Scroll story', 'travel' => 'Travels through its section' ],
                                    'help' => 'Turn and look: shoppers spin and zoom it. Turned by hand, with labels: a finger or the mouse turns it, and small texts hold on to its parts (Points On The Model). Scroll story: the page waits while the model turns to each angle, with a text for each. Travels through its section: the page scrolls as usual, and the model stays on screen and moves from side to side next to your own blocks. Put one inner section for each angle in the same section: angle 1 goes with the first inner section, and so on.' ],
                            'auto_rotate' => [ 'type' => 'toggle', 'label' => 'Slow turn', 'tab' => 'content', 'show_if' => [ 'mode' => [ 'turn', 'hand' ] ] ],
                            // "Turned by hand, with labels" (aura Model3dStage.vue, 2026-12-30).
                            'start_view'  => [ 'type' => 'model_view', 'label' => 'Its First Angle', 'tab' => 'content', 'show_if' => [ 'mode' => 'hand' ] ],
                            'opens'       => [ 'type' => 'toggle', 'label' => 'Plays Its Movement When It Arrives', 'tab' => 'content', 'default' => false, 'show_if' => [ 'mode' => 'hand' ],
                                    'help' => 'For a model that comes apart or opens: it opens when it comes into view, and a tap closes and opens it.' ],
                            'open_share'  => [ 'type' => 'number', 'label' => 'How Much Of The Movement (%)', 'tab' => 'content', 'min' => 1, 'max' => 100, 'default' => 100, 'show_if' => [ 'mode' => 'hand', 'opens' => true ],
                                    'help' => 'Less than 100 for a model whose movement also closes again.' ],
                            'label_look'  => [ 'type' => 'select', 'label' => 'Labels Look', 'tab' => 'content', 'default' => 'lines', 'show_if' => [ 'mode' => 'hand' ],
                                    'options' => [ 'lines' => 'Thin lines to the parts', 'signs' => 'Small signs that move with it' ] ],
                            'turn_hint'   => [ 'type' => 'text', 'label' => 'Hint', 'tab' => 'content', 'placeholder' => 'e.g. Drag to turn', 'show_if' => [ 'mode' => 'hand' ] ],
                            'ring'        => [ 'type' => 'select', 'label' => 'Rings', 'tab' => 'style', 'group' => 'Look', 'default' => '', 'show_if' => [ 'mode' => 'hand' ],
                                    'options' => [ '' => 'None', 'floor' => 'On the floor under it', 'around' => 'Around it' ] ],
                            'size_phone'  => [ 'type' => 'number', 'label' => 'Size On Phones (%)', 'tab' => 'style', 'group' => 'Size', 'min' => 50, 'max' => 200, 'default' => 100, 'show_if' => [ 'mode' => 'hand' ] ],
                            'ar'          => [ 'type' => 'toggle', 'label' => 'See it in your room (AR) on phones', 'tab' => 'content', 'default' => false,
                                    'help' => 'A button that places the model in the shopper\'s room through the phone\'s camera.' ],
                            'points'      => [ 'type' => 'repeater', 'label' => 'Points On The Model', 'tab' => 'content', 'max_items' => 8, 'show_if' => [ 'mode' => [ 'turn', 'hand' ] ],
                                    'require' => 'title', 'title_field' => 'title', 'item_label' => 'Point', 'add_label' => '+ Add Point',
                                    'help' => 'A dot on a part of the model. Tapping it turns the model to it and shows its text.',
                                    'fields' => [
                                            'spot'  => [ 'type' => 'model_spot', 'label' => 'Place On The Model' ],
                                            'part'  => [ 'type' => 'text', 'label' => 'Or The Name Of A Part (with labels)', 'help' => 'The part\'s name in the 3D file: the label moves with it. Most models need only the place.' ],
                                            'kicker' => [ 'type' => 'text', 'label' => 'Small Line Above (with labels)' ],
                                            'title' => [ 'type' => 'text', 'label' => 'Title', 'placeholder' => 'e.g. A handle that stays cool' ],
                                            'body'  => [ 'type' => 'textarea', 'label' => 'Text' ],
                                            'view'  => [ 'type' => 'model_view', 'label' => 'Close-Up (optional)',
                                                    'help' => 'How close and from where this part shows when its dot is tapped. Turn and zoom the model in the preview, then save. Empty: the model only turns to the dot.' ],
                                    ] ],
                            'angles'      => [ 'type' => 'repeater', 'label' => 'Angles', 'tab' => 'content', 'max_items' => 8, 'show_if' => [ 'mode' => [ 'story', 'travel' ] ],
                                    'title_field' => 'title', 'item_label' => 'Angle', 'add_label' => '+ Add Angle',
                                    'help' => 'The camera moves from angle to angle as the page scrolls.',
                                    'fields' => [
                                            'view'    => [ 'type' => 'model_view', 'label' => 'The Angle' ],
                                            'zoom'    => [ 'type' => 'select', 'label' => 'Zoom', 'default' => '',
                                                    'options' => [ '' => 'As saved', 'closer' => 'A little closer', 'close' => 'Close up', 'further' => 'A little further' ] ],
                                            'kicker'  => [ 'type' => 'text', 'label' => 'Small Line Above', 'placeholder' => 'e.g. 01 · The glaze' ],
                                            'title'   => [ 'type' => 'text', 'label' => 'Title', 'placeholder' => 'e.g. Hand-glazed, matte sage' ],
                                            'body'    => [ 'type' => 'textarea', 'label' => 'Text' ],
                                            'spot'    => [ 'type' => 'model_spot', 'label' => 'Where The Arrow Points (optional)',
                                                    'help' => 'For the "Arrow to the part" look. Without it, the text shows as a side card.' ],
                                            'bg'      => [ 'type' => 'color', 'label' => 'Background At This Angle' ],
                                            'light'   => [ 'type' => 'select', 'label' => 'Light', 'default' => '',
                                                    'options' => [ '' => 'Same as before', 'day' => 'Daylight', 'warm' => 'Warm', 'studio' => 'Studio' ] ],
                                            'variant' => [ 'type' => 'text', 'label' => 'Color Version Of The Model (optional)',
                                                    'help' => 'Only for models made with color versions: the version\'s name. Most models have none.' ],
                                            // Travels through its section only (aura Model3dBlock.vue): where the model stands at this stop.
                                            'side'    => [ 'type' => 'select', 'label' => 'Stands At (travelling)', 'default' => 'center',
                                                    'options' => [ 'center' => 'The middle', 'start' => 'The start side', 'end' => 'The end side' ], 'help' => 'Phones: always the middle, a little higher, with the text under it.' ],
                                            'size'    => [ 'type' => 'number', 'label' => 'Size (%, travelling)', 'min' => 40, 'max' => 250, 'default' => 100 ],
                                            'size_phone' => [ 'type' => 'number', 'label' => 'Size On Phones (%, travelling)', 'min' => 50, 'max' => 200, 'default' => 100, 'help' => 'On top of the size: 120 is a fifth bigger on phones only.' ],
                                            'raise'   => [ 'type' => 'number', 'label' => 'Higher Or Lower (%, travelling)', 'min' => -50, 'max' => 50, 'default' => 0, 'help' => 'Positive: higher.' ],
                                    ] ],
                            'pace'        => [ 'type' => 'select', 'label' => 'Scroll For Each Angle', 'tab' => 'content', 'default' => 'normal', 'show_if' => [ 'mode' => 'story' ],
                                    'options' => [ 'short' => 'Short', 'normal' => 'Normal', 'long' => 'Long' ] ],
                            // A model with its own movement (a machine that works, a cup that fills): the scroll plays it on and back.
                            'scrub'       => [ 'type' => 'toggle', 'label' => 'Its Movement Follows The Scroll', 'tab' => 'content', 'default' => false, 'show_if' => [ 'mode' => [ 'story', 'travel' ] ],
                                    'help' => 'For a model that moves by itself: scrolling down plays its movement, scrolling up plays it back. Each angle shows at its part of the movement.' ],
                            'layer'       => [ 'type' => 'select', 'label' => 'In Front Or Behind', 'tab' => 'content', 'default' => 'between', 'show_if' => [ 'mode' => 'travel' ],
                                    'options' => [ 'between' => 'In front of big words, behind the texts', 'behind' => 'Behind everything', 'front' => 'In front of everything' ],
                                    'help' => 'Big words: blocks placed straight in the section, not in an inner section. The model stands in front of them.' ],
                            'lean'        => [ 'type' => 'toggle', 'label' => 'Leans toward the mouse', 'tab' => 'content', 'default' => true, 'show_if' => [ 'mode' => 'travel' ], 'help' => 'Computers only.' ],
                            'text_look'   => [ 'type' => 'select', 'label' => 'Text Look', 'tab' => 'content', 'default' => 'arrow', 'show_if' => [ 'mode' => [ 'turn', 'story' ] ],
                                    'options' => [ 'arrow' => 'Arrow to the part', 'card' => 'Side card', 'big' => 'Big words', 'steps' => 'Steps list', 'caption' => 'Short caption' ],
                                    'help' => 'On phones the text shows under the model.' ],

                            'height'      => [ 'type' => 'length', 'label' => 'Height', 'tab' => 'style', 'group' => 'Size', 'responsive' => true, 'default' => '560px',
                                    'placeholder' => '560px', 'show_if' => [ 'mode' => [ 'turn', 'hand' ] ],
                                    'help' => 'A scroll story always fills the screen.' ],
                            'max_width'   => [ 'type' => 'length', 'label' => 'Max Width', 'tab' => 'style', 'group' => 'Size', 'responsive' => true, 'placeholder' => 'e.g. 960px' ],
                            'bg'          => [ 'type' => 'color', 'label' => 'Background', 'tab' => 'style', 'group' => 'Look' ],
                            'radius'      => [ 'type' => 'length', 'label' => 'Corner Radius', 'tab' => 'style', 'group' => 'Look', 'placeholder' => 'e.g. 16px' ],
                            'light'       => [ 'type' => 'select', 'label' => 'Light', 'tab' => 'style', 'group' => 'Look', 'default' => 'day',
                                    'options' => [ 'day' => 'Daylight', 'warm' => 'Warm', 'studio' => 'Studio' ] ],
                            'shadow'      => [ 'type' => 'toggle', 'label' => 'Shadow under the model', 'tab' => 'style', 'group' => 'Look', 'default' => true ],
                            'reflection'  => [ 'type' => 'toggle', 'label' => 'Reflection on the floor', 'tab' => 'style', 'group' => 'Look', 'default' => false, 'help' => 'Looks best on a dark background. Not shown in Firefox.' ],
                            'accent'      => [ 'type' => 'color', 'label' => 'Dot And Line Color', 'tab' => 'style', 'group' => 'Text', 'default' => 'global:secondary' ],
                            'card_bg'     => [ 'type' => 'color', 'label' => 'Text Card Background', 'tab' => 'style', 'group' => 'Text' ],
                            'ts:kicker'   => [ 'type' => 'text_style', 'label' => 'Small Line Above' ],
                            'ts:title'    => [ 'type' => 'text_style', 'label' => 'Title', 'default_font' => 'headings' ],
                            'ts:body'     => [ 'type' => 'text_style', 'label' => 'Text' ],
                    ],
            ],

            'video' => [
                    'label'    => 'Video / Embed',
                    'category' => 'basic',
                    'fields'   => [
                            'source'     => [ 'type' => 'select', 'label' => 'Source', 'tab' => 'content', 'default' => 'youtube',
                                    'options' => [ 'youtube' => 'YouTube', 'vimeo' => 'Vimeo', 'file' => 'Upload (media library)', 'url' => 'Video file URL (.mp4 / .webm)' ] ],
                            'url'        => [ 'type' => 'url', 'label' => 'Video Link', 'tab' => 'content', 'placeholder' => 'https://www.youtube.com/watch?v=…',
                                    'show_if' => [ 'source' => [ 'youtube', 'vimeo', 'url' ] ],
                                    // YouTube/Vimeo links must point at those sites; a file URL
                                    // must be on this WordPress site or the storefront (the
                                    // storefront's CSP only loads media from those).
                                    'url_hosts' => [ 'field' => 'source', 'map' => [ 'youtube' => 'youtube', 'vimeo' => 'vimeo', 'url' => 'own' ] ],
                                    'help' => 'For "Video file URL": a file on this WordPress site or your storefront.' ],
                            'video_file' => [ 'type' => 'video', 'label' => 'Video File', 'tab' => 'content', 'show_if' => [ 'source' => 'file' ],
                                    'help' => 'Served from WordPress (videos are too large for the frontend repository).' ],
                            'poster'     => [ 'type' => 'image', 'label' => 'Cover Image (optional)', 'tab' => 'content',
                                    'help' => 'Shown until the visitor presses play. YouTube uses its own thumbnail when empty.' ],
                            'title'      => [ 'type' => 'text', 'label' => 'Accessible Title', 'tab' => 'content', 'placeholder' => 'e.g. How our products are made' ],
                            'autoplay'   => [ 'type' => 'toggle', 'label' => 'Autoplay (muted)', 'tab' => 'content' ],
                            'loop'       => [ 'type' => 'toggle', 'label' => 'Loop', 'tab' => 'content' ],
                            'controls'   => [ 'type' => 'toggle', 'label' => 'Show player controls', 'tab' => 'content', 'default' => true ],
                            // 2026-12-14 (owner via Marketing, ByLee box opening): the scroll sets the video's time, like the 3D Model's
                            // "Its Movement Follows The Scroll". Smooth only with a video that has a keyframe every frame or few (-g 1..5).
                            'scroll_play'    => [ 'type' => 'toggle', 'label' => 'The Video Follows The Scroll', 'tab' => 'content', 'default' => false,
                                    'show_if' => [ 'source' => [ 'file', 'url' ] ],
                                    'help' => 'The video stays on screen while the page scrolls: scrolling down plays it, scrolling up plays it back. No sound, no controls. Best with short videos (under 15 seconds).' ],
                            'scroll_length'  => [ 'type' => 'select', 'label' => 'Scroll For The Whole Video', 'tab' => 'content', 'default' => 'normal',
                                    'show_if' => [ 'scroll_play' => true ],
                                    'options' => [ 'short' => 'Short (2 screens)', 'normal' => 'Normal (3.5 screens)', 'long' => 'Long (6 screens)' ] ],
                            'scroll_fit'     => [ 'type' => 'select', 'label' => 'Video Size', 'tab' => 'content', 'responsive' => true, 'default' => 'contain',
                                    'show_if' => [ 'scroll_play' => true ],
                                    'options' => [ 'contain' => 'The whole video', 'cover' => 'Fill the screen (cropped)' ],
                                    'help' => 'On phones a wide video is a thin strip: "Fill the screen" crops it to the whole screen.' ],
                            // 2026-12-15 (owner via Marketing, ByLee praline): one MP4, colours over black on top, the mask right below (aura alpha-video.js).
                            'video_alpha'    => [ 'type' => 'toggle', 'label' => 'The Video Has A Transparent Background', 'tab' => 'content', 'default' => false,
                                    'show_if' => [ 'scroll_play' => true ],
                                    'help' => 'The section\'s background shows behind it. Only for a video prepared for this: the picture on top and its black and white mask right below, in one MP4. Add a transparent Cover Image: it shows until the video loads.' ],
                            'captions'       => [ 'type' => 'repeater', 'label' => 'Texts Along The Video', 'tab' => 'content', 'max_items' => 8,
                                    'show_if' => [ 'scroll_play' => true ], 'title_field' => 'title', 'item_label' => 'Text', 'add_label' => '+ Add Text',
                                    'help' => 'Each text shows in turn, for an equal part of the scroll.',
                                    'fields' => [
                                            'kicker' => [ 'type' => 'text', 'label' => 'Small Line Above', 'placeholder' => 'e.g. 01 · The box' ],
                                            'title'  => [ 'type' => 'text', 'label' => 'Title', 'placeholder' => 'e.g. Wrapped by hand' ],
                                            'body'   => [ 'type' => 'textarea', 'label' => 'Text' ],
                                    ] ],
                            'caption_look'   => [ 'type' => 'select', 'label' => 'Text Look', 'tab' => 'content', 'default' => 'card',
                                    'show_if' => [ 'scroll_play' => true ],
                                    'options' => [ 'card' => 'Side card', 'caption' => 'Short caption', 'big' => 'Big words over the video' ] ],
                            'scroll_line'    => [ 'type' => 'toggle', 'label' => 'Progress Line', 'tab' => 'content', 'default' => false,
                                    'show_if' => [ 'scroll_play' => true ],
                                    'help' => 'The line fills as the visitor scrolls through the video. It stays in one place, under the text.' ],

                            'aspect_ratio' => [ 'type' => 'select', 'label' => 'Aspect Ratio', 'tab' => 'style', 'group' => 'Size', 'responsive' => true, 'default' => '16/9',
                                    'options' => [ '16/9' => '16:9 (widescreen)', '4/3' => '4:3', '1/1' => 'Square', '3/4' => '3:4 (upright)', '9/16' => '9:16 (vertical / reels)', '21/9' => '21:9 (cinema)' ] ],
                            'max_width'    => [ 'type' => 'length', 'label' => 'Max Width', 'tab' => 'style', 'group' => 'Size', 'responsive' => true, 'placeholder' => 'e.g. 960px' ],
                            'alignment'    => [ 'type' => 'select', 'label' => 'Alignment', 'tab' => 'style', 'group' => 'Size', 'responsive' => true,
                                    'options' => self::ALIGN_OPTIONS, 'default' => 'center' ],
                            'border_radius' => [ 'type' => 'length', 'label' => 'Corner Radius', 'tab' => 'style', 'group' => 'Size', 'placeholder' => 'e.g. 12px' ],
                            'caption_bg'    => [ 'type' => 'color', 'label' => 'Text Card Background', 'tab' => 'style', 'group' => 'Texts Along The Video', 'show_if' => [ 'scroll_play' => true ] ],
                            'scroll_line_color' => [ 'type' => 'color', 'label' => 'Line Color', 'tab' => 'style', 'group' => 'Progress Line', 'show_if' => [ 'scroll_line' => true ],
                                    'help' => 'Empty: the text color.' ],
                            'scroll_line_track' => [ 'type' => 'color', 'label' => 'Line Background', 'tab' => 'style', 'group' => 'Progress Line', 'show_if' => [ 'scroll_line' => true ],
                                    'help' => 'Empty: a light shade of the line color.' ],
                            'ts:kicker'     => [ 'type' => 'text_style', 'label' => 'Small Line Above', 'show_if' => [ 'scroll_play' => true ] ],
                            'ts:title'      => [ 'type' => 'text_style', 'label' => 'Title', 'default_font' => 'headings', 'show_if' => [ 'scroll_play' => true ] ],
                            'ts:body'       => [ 'type' => 'text_style', 'label' => 'Text', 'show_if' => [ 'scroll_play' => true ] ],
                    ],
            ],

            'icon' => [
                    'label'    => 'Icon',
                    'category' => 'basic',
                    'icon'     => 'star-filled',
                    'fields'   => [
                            'icon'        => [ 'type' => 'icon', 'label' => 'Icon', 'tab' => 'content', 'icon_set' => 'general', 'default' => 'star' ],
                            'custom_icon' => [ 'type' => 'image', 'accept' => 'svg', 'label' => 'Your Own Icon (SVG)', 'tab' => 'content', 'show_if' => [ 'icon' => 'custom' ],
                                    'help' => 'SVG files only. It\'s drawn as code, so it stays sharp and can take the Icon Color.' ],
                            'recolor'     => [ 'type' => 'toggle', 'label' => 'Give your SVG the Icon Color', 'tab' => 'content', 'show_if' => [ 'icon' => 'custom' ] ],
                            'link_url'    => [ 'type' => 'url', 'label' => 'Link (optional)', 'tab' => 'content', 'placeholder' => '/products or https://…' ],
                            'new_tab'     => [ 'type' => 'toggle', 'label' => 'Open in a new tab', 'tab' => 'content' ],
                            'label'       => [ 'type' => 'text', 'label' => 'Name for screen readers', 'tab' => 'content',
                                    'help' => 'What the icon means or where the link goes, e.g. "Instagram". Leave empty for a decoration.' ],
                            'alignment'   => [ 'type' => 'select', 'label' => 'Alignment', 'tab' => 'content', 'responsive' => true,
                                    'options' => self::ALIGN_OPTIONS, 'default' => 'default' ],

                            'size'        => [ 'type' => 'length', 'label' => 'Icon Size', 'tab' => 'style', 'group' => 'Icon', 'responsive' => true, 'default' => '32px',
                                    'hide_if' => [ 'icon' => 'custom' ] ],
                            // Your own SVG: width and height apart. One left empty follows the SVG's proportions; both empty = 32px wide.
                            'icon_width'  => [ 'type' => 'length', 'label' => 'Icon Width', 'tab' => 'style', 'group' => 'Icon', 'responsive' => true, 'default' => '',
                                    'placeholder' => '32px', 'show_if' => [ 'icon' => 'custom' ] ],
                            'icon_height' => [ 'type' => 'length', 'label' => 'Icon Height', 'tab' => 'style', 'group' => 'Icon', 'responsive' => true, 'default' => '',
                                    'placeholder' => 'auto', 'show_if' => [ 'icon' => 'custom' ],
                                    'help' => 'Leave Width or Height empty to keep the SVG\'s proportions.' ],
                            'color'       => [ 'type' => 'color', 'label' => 'Icon Color', 'tab' => 'style', 'group' => 'Icon', 'default' => 'global:secondary' ],
                            'hover_color' => [ 'type' => 'color', 'label' => 'Color on Hover', 'tab' => 'style', 'group' => 'Icon' ],
                    ],
            ],

            // The store's logo (aura LogoBlock.vue), 2026-11-29: reads the live Branding logo, so a logo set later
            // (Branding, Home → Your logo, the assistant) shows by itself with no edit or publish of the header.
            // With no logo picture yet, "Logo picture" and "Picture and name" show the store name as text.
            'logo' => [
                    'label'    => 'Logo',
                    'category' => 'basic',
                    'icon'     => 'star-filled',
                    // A new one: the logo picture, the name in the bold look until there is one.
                    'start'    => [ 'data' => [ 'show' => 'icon', 'look' => 'bold', 'image_height' => [ 'desktop' => '40px', 'tablet' => '', 'mobile' => '32px' ] ] ],
                    'fields'   => [
                            'show'       => [ 'type' => 'select', 'label' => 'Show', 'tab' => 'content', 'default' => 'icon',
                                    'options' => [ 'icon' => 'Logo picture', 'text' => 'The name as text', 'icon_text' => 'Logo picture and name' ],
                                    'help' => 'The logo picture is the one in Store builder → Branding. Until there is one, the store name shows as text.' ],
                            'text'       => [ 'type' => 'text', 'label' => 'Name Text', 'tab' => 'content', 'placeholder' => 'The store name',
                                    'help' => 'Empty: your store name, and it follows when the name changes.' ],
                            'look'       => [ 'type' => 'select', 'label' => 'Name Look', 'tab' => 'content', 'default' => '',
                                    'options' => [ '' => 'Plain', 'bold' => 'Bold, in the main colour', 'classic' => 'Classic', 'badge' => 'With the first letter in a circle', 'wide' => 'Spaced capitals' ],
                                    'help' => 'A starting look for the name. The Name settings on the Style tab change any part of it.' ],
                            'link_home'  => [ 'type' => 'toggle', 'label' => 'Link to the home page', 'tab' => 'content', 'default' => true ],
                            'alignment'  => [ 'type' => 'select', 'label' => 'Alignment', 'tab' => 'content', 'responsive' => true,
                                    'options' => self::ALIGN_OPTIONS, 'default' => 'default' ],

                            'image_height' => [ 'type' => 'length', 'label' => 'Picture Height', 'tab' => 'style', 'group' => 'Picture', 'responsive' => true, 'placeholder' => '40px',
                                    'hide_if' => [ 'show' => 'text' ] ],
                            'image_max_width' => [ 'type' => 'length', 'label' => 'Picture Max Width', 'tab' => 'style', 'group' => 'Picture', 'responsive' => true, 'placeholder' => '240px',
                                    'hide_if' => [ 'show' => 'text' ], 'help' => 'A wide logo stops here and keeps its proportions.' ],
                            'gap'        => [ 'type' => 'length', 'label' => 'Space Between Picture And Name', 'tab' => 'style', 'group' => 'Picture', 'responsive' => true, 'placeholder' => '10px' ],
                            'badge_bg'   => [ 'type' => 'color', 'label' => 'Circle Color', 'tab' => 'style', 'group' => 'Letter Circle', 'show_if' => [ 'look' => 'badge' ],
                                    'help' => 'Empty: the store\'s main colour.' ],
                            'badge_color' => [ 'type' => 'color', 'label' => 'Letter Color', 'tab' => 'style', 'group' => 'Letter Circle', 'show_if' => [ 'look' => 'badge' ],
                                    'help' => 'Empty: whatever reads on the circle.' ],
                            'ts:name'    => [ 'type' => 'text_style', 'label' => 'Name', 'default_font' => 'headings', 'parts' => [ 'font', 'size', 'weight', 'color', 'spacing', 'case' ],
                                    'placeholders' => [ 'size' => 'e.g. 24px' ] ],
                    ],
            ],

            'icon_list' => [
                    'label'    => 'Icon List',
                    'category' => 'basic',
                    'fields'   => [
                            'items' => [ 'type' => 'repeater', 'label' => 'Items', 'tab' => 'content', 'max_items' => 30,
                                    'title_field' => 'text', 'item_label' => 'Item', 'add_label' => '+ Add Item',
                                    'fields' => [
                                            'icon'        => [ 'type' => 'icon', 'label' => 'Icon', 'icon_set' => 'general', 'default' => 'check' ],
                                            'custom_icon' => [ 'type' => 'image', 'label' => 'Custom Icon', 'show_if' => [ 'icon' => 'custom' ] ],
                                            'text'        => [ 'type' => 'text', 'label' => 'Text (optional)' ],
                                            'link_url'    => [ 'type' => 'url', 'label' => 'Link (optional)', 'placeholder' => '/shipping or https://…' ],
                                            'aria_label' => [ 'type' => 'text', 'label' => 'Screen Reader Label (optional)', 'placeholder' => 'e.g. Shop necklaces', 'help' => 'What screen readers say for this link. Empty: its own text.' ],
                                            'label'       => [ 'type' => 'text', 'label' => 'Name for screen readers',
                                                    'help' => 'For an icon without text, e.g. "Instagram".' ],
                                    ],
                            ],
                            'layout'    => [ 'type' => 'select', 'label' => 'Layout', 'tab' => 'content', 'responsive' => true, 'default' => 'vertical',
                                    'options' => [ 'vertical' => 'Vertical list', 'horizontal' => 'Horizontal (inline)' ] ],
                            'alignment' => [ 'type' => 'select', 'label' => 'Alignment', 'tab' => 'content', 'responsive' => true,
                                    'options' => self::ALIGN_OPTIONS, 'default' => 'default' ],

                            'icon_size'  => [ 'type' => 'length', 'label' => 'Icon Size', 'tab' => 'style', 'group' => 'Icon', 'responsive' => true, 'default' => '20px' ],
                            'gap'        => [ 'type' => 'length', 'label' => 'Space Between Items', 'tab' => 'style', 'group' => 'List', 'responsive' => true, 'placeholder' => '12px' ],
                            'divider'    => [ 'type' => 'toggle', 'label' => 'Divider between items', 'tab' => 'style', 'group' => 'List' ],
                            'icon_color' => [ 'type' => 'color', 'label' => 'Icon Color', 'tab' => 'style', 'group' => 'Icon', 'default' => 'global:secondary' ],
                            'svg_recolor' => [ 'type' => 'toggle', 'label' => 'Give your own SVG icons the Icon Color', 'tab' => 'style', 'group' => 'Icon' ],
                            'ts:text' => [ 'type' => 'text_style', 'label' => 'Text', 'keys' => [ 'size' => 'font_size' ] ],
                    ],
            ],

            // A moving line of short texts (a marquee / ticker). Rendered by RunningTextBlock.vue.
            'running_text' => [
                    'label'    => 'Running Text',
                    'category' => 'basic',
                    'summary'  => 'items',
                    'fields'   => [
                            'items' => [ 'type' => 'repeater', 'label' => 'Texts', 'tab' => 'content', 'max_items' => 12,
                                    'require' => 'text', 'title_field' => 'text', 'item_label' => 'Text', 'add_label' => '+ Add Text',
                                    'fields' => [
                                            'text'     => [ 'type' => 'text', 'label' => 'Text' ],
                                            'link_url' => [ 'type' => 'url', 'label' => 'Link (optional)', 'placeholder' => '/products or https://…' ],
                                            'aria_label' => [ 'type' => 'text', 'label' => 'Screen Reader Label (optional)', 'placeholder' => 'e.g. Shop necklaces', 'help' => 'What screen readers say for this link. Empty: its own text.' ],
                                    ],
                            ],
                            'direction' => [ 'type' => 'select', 'label' => 'Movement', 'tab' => 'content', 'default' => 'left',
                                    'options' => [ 'left' => 'Sideways, to the left', 'right' => 'Sideways, to the right', 'up' => 'Upward, one text at a time' ] ],
                            'speed' => [ 'type' => 'number', 'label' => 'Speed (pixels per second)', 'tab' => 'content', 'min' => 10, 'max' => 300, 'default' => 40,
                                    'show_if' => [ 'direction' => [ 'left', 'right' ] ] ],
                            'seconds' => [ 'type' => 'number', 'label' => 'Seconds per text', 'tab' => 'content', 'min' => 1, 'max' => 30, 'default' => 3,
                                    'show_if' => [ 'direction' => 'up' ] ],
                            'separator' => [ 'type' => 'text', 'label' => 'Separator', 'tab' => 'content', 'default' => '—',
                                    'placeholder' => '—, •, ✦ or leave empty', 'show_if' => [ 'direction' => [ 'left', 'right' ] ] ],
                            'pause_on_hover' => [ 'type' => 'toggle', 'label' => 'Pause while the mouse is over it', 'tab' => 'content', 'default' => true ],
                            'alignment' => [ 'type' => 'select', 'label' => 'Alignment', 'tab' => 'content', 'options' => self::ALIGN_OPTIONS, 'default' => 'center',
                                    'show_if' => [ 'direction' => 'up' ] ],

                            'gap' => [ 'type' => 'length', 'label' => 'Space Between Texts', 'tab' => 'style', 'group' => 'Layout', 'responsive' => true, 'placeholder' => '32px' ],
                            'padding_y' => [ 'type' => 'length', 'label' => 'Space Above and Below', 'tab' => 'style', 'group' => 'Layout', 'responsive' => true, 'placeholder' => '12px' ],
                            'lines' => [ 'type' => 'toggle', 'label' => 'Thin lines above and below', 'tab' => 'style', 'group' => 'Layout' ],
                            'line_color' => [ 'type' => 'color', 'label' => 'Line Color', 'tab' => 'style', 'group' => 'Layout', 'show_if' => [ 'lines' => true ] ],
                            'uppercase' => [ 'type' => 'toggle', 'label' => 'Capital letters', 'tab' => 'style', 'group' => 'Layout' ],
                            'letter_spacing' => [ 'type' => 'length', 'label' => 'Letter Spacing', 'tab' => 'style', 'group' => 'Layout', 'placeholder' => 'e.g. 0.1em' ],
                            'separator_color' => [ 'type' => 'color', 'label' => 'Separator Color', 'tab' => 'style', 'group' => 'Layout' ],
                            'ts:text' => [ 'type' => 'text_style', 'label' => 'Text' ],
                    ],
            ],

            /* ---- Interactive ---- */

            'timeline' => [
                    'label'    => 'Steps / Timeline',
                    'category' => 'basic',
                    'icon'     => 'list',
                    'summary'  => 'items',
                    'fields'   => [
                            'items' => [ 'type' => 'repeater', 'label' => 'Steps', 'tab' => 'content', 'max_items' => 12,
                                    'require' => 'title', 'title_field' => 'title', 'item_label' => 'Step', 'add_label' => '+ Add Step',
                                    'fields' => [
                                            'title' => [ 'type' => 'text', 'label' => 'Title' ],
                                            'text'  => [ 'type' => 'html', 'label' => 'Text' ],
                                            'icon'  => [ 'type' => 'icon', 'label' => 'Icon (marker "Icon")', 'icon_set' => 'general', 'default' => 'check' ],
                                    ],
                            ],
                            'layout'   => [ 'type' => 'select', 'label' => 'Layout', 'tab' => 'content', 'responsive' => true, 'default' => 'alternate',
                                    'options' => [ 'alternate' => 'Line in the middle, steps on both sides', 'start' => 'Line at the start', 'horizontal' => 'In a row, line above' ] ],
                            'marker'   => [ 'type' => 'select', 'label' => 'Marker', 'tab' => 'content', 'default' => 'number',
                                    'options' => [ 'number' => 'Step number', 'check' => 'Check mark', 'icon' => 'Each step\'s icon', 'dot' => 'A dot' ] ],
                            'number_titles' => [ 'type' => 'toggle', 'label' => 'Number the titles ("1. ")', 'tab' => 'content' ],
                            'interaction' => [ 'type' => 'select', 'label' => 'Interaction', 'tab' => 'content', 'default' => 'none',
                                    'options' => [ 'none' => 'None', 'scroll' => 'The line fills as visitors scroll', 'click' => 'Visitors click a step', 'auto' => 'Plays by itself (stops when clicked)' ],
                                    'help' => 'Steps after the current one are dimmed and the line fills up to it.' ],
                            'step_seconds' => [ 'type' => 'number', 'label' => 'Seconds Per Step', 'tab' => 'content', 'min' => 2, 'max' => 20, 'default' => 5,
                                    'show_if' => [ 'interaction' => 'auto' ] ],
                            'collapse'    => [ 'type' => 'toggle', 'label' => 'Show only the current step\'s text', 'tab' => 'content', 'default' => false,
                                    'show_if' => [ 'interaction' => [ 'click', 'auto' ] ] ],
                            'active_line_color' => [ 'type' => 'color', 'label' => 'Filled Line Color', 'tab' => 'style', 'group' => 'Interaction',
                                    'help' => 'Empty = the marker color.', 'show_if' => [ 'interaction' => [ 'scroll', 'click', 'auto' ] ] ],
                            'idle_marker_color' => [ 'type' => 'color', 'label' => 'Later Steps\' Marker Color', 'tab' => 'style', 'group' => 'Interaction',
                                    'show_if' => [ 'interaction' => [ 'scroll', 'click', 'auto' ] ] ],
                            'dim_opacity' => [ 'type' => 'number', 'label' => 'Later Steps\' Opacity (%)', 'tab' => 'style', 'group' => 'Interaction', 'min' => 0, 'max' => 100, 'default' => 45,
                                    'show_if' => [ 'interaction' => [ 'scroll', 'click', 'auto' ] ] ],
                            'marker_size' => [ 'type' => 'length', 'label' => 'Marker Size', 'tab' => 'style', 'group' => 'Line & marker', 'placeholder' => '40px' ],
                            'marker_bg'   => [ 'type' => 'color', 'label' => 'Marker Color', 'tab' => 'style', 'group' => 'Line & marker', 'default' => 'global:secondary' ],
                            'marker_bg2'  => [ 'type' => 'color', 'label' => 'Second Marker Color', 'tab' => 'style', 'group' => 'Line & marker', 'help' => 'Set it for a gradient.' ],
                            'marker_color' => [ 'type' => 'color', 'label' => 'Marker Text / Icon Color', 'tab' => 'style', 'group' => 'Line & marker', 'default' => '#FFFFFF' ],
                            'line_color'  => [ 'type' => 'color', 'label' => 'Line Color', 'tab' => 'style', 'group' => 'Line & marker' ],
                            'line_width'  => [ 'type' => 'length', 'label' => 'Line Width', 'tab' => 'style', 'group' => 'Line & marker', 'placeholder' => '2px' ],
                            'gap'         => [ 'type' => 'length', 'label' => 'Space Between Steps', 'tab' => 'style', 'group' => 'Cards', 'responsive' => true, 'placeholder' => '32px' ],
                            'card'        => [ 'type' => 'toggle', 'label' => 'Steps in cards', 'tab' => 'style', 'group' => 'Cards', 'default' => true ],
                            'card_bg'     => [ 'type' => 'color', 'label' => 'Card Background', 'tab' => 'style', 'group' => 'Cards', 'show_if' => [ 'card' => true ] ],
                            'card_radius' => [ 'type' => 'length', 'label' => 'Card Corner Radius', 'tab' => 'style', 'group' => 'Cards', 'placeholder' => '16px', 'show_if' => [ 'card' => true ] ],
                            'card_shadow' => [ 'type' => 'toggle', 'label' => 'Soft shadow under the cards', 'tab' => 'style', 'group' => 'Cards', 'default' => true, 'show_if' => [ 'card' => true ] ],
                            'card_padding' => [ 'type' => 'length', 'label' => 'Card Padding', 'tab' => 'style', 'group' => 'Cards', 'placeholder' => '24px', 'show_if' => [ 'card' => true ] ],
                            'ts:title' => [ 'type' => 'text_style', 'label' => 'Titles', 'default_font' => 'headings' ],
                            'ts:text'  => [ 'type' => 'text_style', 'label' => 'Texts', 'parts' => [ 'font', 'size', 'line_height', 'color' ] ],
                    ],
            ],

            'payment_icons' => [
                    'label'    => 'Payment Icons',
                    'category' => 'basic',
                    'icon'     => 'card',
                    'fields'   => [
                            'items' => [ 'type' => 'repeater', 'label' => 'Icons', 'tab' => 'content', 'max_items' => 12, 'title_field' => 'icon', 'item_label' => 'Icon', 'add_label' => '+ Add Icon',
                                    'fields' => [ 'icon' => [ 'type' => 'select', 'label' => 'Payment', 'options' => self::PAYMENT_ICONS, 'default' => 'visa' ] ] ],
                            'look'  => [ 'type' => 'select', 'label' => 'Look', 'tab' => 'style', 'default' => 'color',
                                    'options' => [ 'color' => 'In colour, on white cards', 'mono' => 'One colour' ] ],
                            'mono_color' => [ 'type' => 'color', 'label' => 'Icon Color', 'tab' => 'style', 'show_if' => [ 'look' => 'mono' ] ],
                            'height' => [ 'type' => 'length', 'label' => 'Icon Height', 'tab' => 'style', 'responsive' => true, 'placeholder' => '26px' ],
                            'gap'    => [ 'type' => 'length', 'label' => 'Space Between', 'tab' => 'style', 'responsive' => true, 'placeholder' => '8px' ],
                            'alignment' => [ 'type' => 'select', 'label' => 'Alignment', 'tab' => 'content', 'responsive' => true, 'options' => self::ALIGN_OPTIONS, 'default' => 'default' ],
                    ],
            ],

            'faq' => [
                    'label'    => 'FAQ / Accordion',
                    'category' => 'interactive',
                    'fields'   => [
                            'items' => [ 'type' => 'repeater', 'label' => 'Questions', 'tab' => 'content', 'max_items' => 40,
                                    'require' => 'question', 'title_field' => 'question', 'item_label' => 'Question', 'add_label' => '+ Add Question',
                                    'fields' => [
                                            'question' => [ 'type' => 'text', 'label' => 'Question' ],
                                            'answer'   => [ 'type' => 'html', 'label' => 'Answer' ],
                                    ],
                            ],
                            'first_open'     => [ 'type' => 'toggle', 'label' => 'Open the first question by default', 'tab' => 'content' ],
                            'allow_multiple' => [ 'type' => 'toggle', 'label' => 'Allow several open at once', 'tab' => 'content' ],
                            'add_schema'     => [ 'type' => 'toggle', 'label' => 'Add FAQ structured data (Google rich results)', 'tab' => 'content', 'default' => true,
                                    'help' => 'Use it once per page, only for real questions and answers.' ],

                            'icon_style'     => [ 'type' => 'select', 'label' => 'Toggle Icon', 'tab' => 'style', 'group' => 'Toggle icon', 'default' => 'chevron',
                                    'options' => [ 'chevron' => 'Chevron', 'plus' => 'Plus / minus' ] ],
                            'style'          => [ 'type' => 'select', 'label' => 'Style', 'tab' => 'style', 'group' => 'Cards', 'default' => 'lines',
                                    'options' => [ 'lines' => 'Divider lines', 'boxed' => 'Boxed cards' ] ],
                            'accent_color'   => [ 'type' => 'color', 'label' => 'Icon / Divider Color', 'tab' => 'style', 'group' => 'Toggle icon' ],
                            'item_bg'        => [ 'type' => 'color', 'label' => 'Card Background', 'tab' => 'style', 'group' => 'Cards', 'show_if' => [ 'style' => 'boxed' ] ],
                            'item_border'    => [ 'type' => 'color', 'label' => 'Card Border', 'tab' => 'style', 'group' => 'Cards', 'show_if' => [ 'style' => 'boxed' ] ],
                            'item_radius'    => [ 'type' => 'length', 'label' => 'Card Corner Radius', 'tab' => 'style', 'group' => 'Cards', 'placeholder' => '8px', 'show_if' => [ 'style' => 'boxed' ] ],
                            'ts:question' => [ 'type' => 'text_style', 'label' => 'Questions' ],
                            'ts:answer' => [ 'type' => 'text_style', 'label' => 'Answers', 'parts' => [ 'font', 'size', 'line_height', 'color', 'spacing', 'case' ] ],
                    ],
            ],

            // `holds` 'tabs': with "Blocks" content, each tab is an inner section in the
            // block's own `blocks` (its label is the tab's title). See holds_blocks().
            'tabs' => [
                    'label'    => 'Tabs',
                    'category' => 'interactive',
                    'holds'    => 'tabs',
                    'fields'   => [
                            'content_type' => [ 'type' => 'select', 'label' => 'Tab Content', 'tab' => 'content', 'default' => 'text',
                                    'options' => [ 'text' => 'Text', 'blocks' => 'Blocks (build each tab from blocks)' ],
                                    'help' => 'Blocks: each tab holds any blocks, e.g. a menu, products or images.' ],
                            'items' => [ 'type' => 'repeater', 'label' => 'Tabs', 'tab' => 'content', 'max_items' => 10, 'show_if' => [ 'content_type' => 'text' ],
                                    'require' => 'title', 'title_field' => 'title', 'item_label' => 'Tab', 'add_label' => '+ Add Tab',
                                    'fields' => [
                                            'title'   => [ 'type' => 'text', 'label' => 'Tab Title' ],
                                            'content' => [ 'type' => 'html', 'label' => 'Content' ],
                                    ],
                            ],
                            'tab_info' => [ 'type' => 'repeater', 'label' => 'Tab Pictures And Groups', 'tab' => 'content', 'max_items' => 10,
                                    'require' => 'tab', 'title_field' => 'tab', 'item_label' => 'Tab', 'add_label' => '+ Add Tab Picture',
                                    'help' => 'For the looks Small pictures and Pictures that open. Groups add buttons that show only some of the tabs.',
                                    'fields' => [
                                            'tab'   => [ 'type' => 'text', 'label' => 'Tab Name (exactly as the tab)' ],
                                            'image' => [ 'type' => 'image', 'label' => 'Picture Or Icon' ],
                                            'group' => [ 'type' => 'text', 'label' => 'Group (optional)' ],
                                    ],
                            ],
                            'all_label' => [ 'type' => 'text', 'label' => 'Name Of The "All" Group', 'tab' => 'content' ],
                            'mobile_display' => [ 'type' => 'select', 'label' => 'On Mobile', 'tab' => 'content', 'default' => 'accordion',
                                    'options' => [ 'accordion' => 'Show as an accordion', 'tabs' => 'Keep tabs (scrollable)' ] ],
                            'phone_first'    => [ 'type' => 'number', 'label' => 'Shown At First On Mobile (0 = all)', 'tab' => 'content', 'min' => 0, 'max' => 9, 'default' => 0, 'show_if' => [ 'mobile_display' => 'accordion' ], 'hide_if' => [ 'style' => 'strips' ],
                                    'help' => 'A button under them shows the rest.' ],
                            'phone_more'     => [ 'type' => 'text', 'label' => 'Button Text', 'tab' => 'content', 'placeholder' => 'e.g. 4 more questions', 'show_if' => [ 'mobile_display' => 'accordion' ], 'hide_if' => [ 'style' => 'strips' ] ],
                            'phone_closed'   => [ 'type' => 'toggle', 'label' => 'All Closed At First', 'tab' => 'content', 'default' => false, 'show_if' => [ 'mobile_display' => 'accordion' ], 'hide_if' => [ 'style' => 'strips' ] ],

                            'style'        => [ 'type' => 'select', 'label' => 'Tab Style', 'tab' => 'style', 'group' => 'Tabs', 'default' => 'underline',
                                    'options' => [ 'underline' => 'Underline', 'pills' => 'Pills', 'boxed' => 'Boxed', 'pictures' => 'Small pictures', 'strips' => 'Pictures that open' ],
                                    'help' => 'Pictures that open: tall pictures side by side, the chosen one opens wide; give each tab built from blocks a background picture. On phones they are cards to swipe.' ],
                            // 2026-12-30: tabs under or beside their content, a moving change, groups of tabs.
                            'tabs_place'   => [ 'type' => 'select', 'label' => 'Tabs Place', 'tab' => 'style', 'group' => 'Tabs', 'default' => 'above', 'hide_if' => [ 'style' => 'strips' ],
                                    'options' => [ 'above' => 'Above the content', 'below' => 'Under the content', 'side' => 'A list beside the content' ] ],
                            'change'       => [ 'type' => 'select', 'label' => 'Change Effect', 'tab' => 'style', 'group' => 'Tabs', 'default' => 'none', 'hide_if' => [ 'style' => 'strips' ],
                                    'options' => [ 'none' => 'At once', 'fade' => 'Fade, texts rise in', 'slide' => 'Pictures ride in from the side' ],
                                    'help' => 'With an effect all tabs keep one height, so the page never jumps.' ],
                            'numbers'      => [ 'type' => 'toggle', 'label' => 'Numbers (01, 02…)', 'tab' => 'style', 'group' => 'Tabs' ],
                            'phone_mark'   => [ 'type' => 'select', 'label' => 'Accordion Mark', 'tab' => 'style', 'group' => 'Tabs', 'default' => 'arrow', 'show_if' => [ 'mobile_display' => 'accordion' ], 'hide_if' => [ 'style' => 'strips' ],
                                    'options' => [ 'arrow' => 'Small arrow', 'plus' => 'Round button with +' ] ],
                            'arrows'       => [ 'type' => 'toggle', 'label' => 'Arrows, and a swipe on phones', 'tab' => 'style', 'group' => 'Tabs', 'hide_if' => [ 'style' => 'strips' ] ],
                            'strip_height' => [ 'type' => 'length', 'label' => 'Pictures Height', 'tab' => 'style', 'group' => 'Tabs', 'responsive' => true, 'default' => '600px', 'show_if' => [ 'style' => 'strips' ] ],
                            'seconds'      => [ 'type' => 'number', 'label' => 'Next By Itself After (Seconds, 0 = Never)', 'tab' => 'style', 'group' => 'Tabs', 'min' => 0, 'max' => 30, 'default' => 0, 'show_if' => [ 'style' => 'strips' ],
                                    'help' => 'Computers only. It waits while the mouse is over the pictures.' ],
                            'alignment'    => [ 'type' => 'select', 'label' => 'Tab Alignment', 'tab' => 'style', 'group' => 'Tabs', 'responsive' => true,
                                    'options' => self::ALIGN_OPTIONS + [ 'stretch' => 'Full width' ], 'default' => 'default' ],
                            'active_color' => [ 'type' => 'color', 'label' => 'Active Tab Color', 'tab' => 'style', 'group' => 'Tabs', 'default' => 'global:secondary' ],
                            'ts:tab' => [ 'type' => 'text_style', 'label' => 'Tab Titles', 'keys' => [ 'color' => 'text_color' ] ],
                            'ts:content' => [ 'type' => 'text_style', 'label' => 'Content', 'parts' => [ 'font', 'size', 'line_height', 'color', 'spacing', 'case' ] ],
                    ],
            ],

            'countdown' => [
                    'label'    => 'Countdown',
                    'category' => 'interactive',
                    'fields'   => [
                            'end_at'          => [ 'type' => 'datetime', 'label' => 'Ends At', 'tab' => 'content',
                                    'help' => 'In the store\'s timezone (Settings → General in WordPress).' ],
                            'show_days'       => [ 'type' => 'toggle', 'label' => 'Show days', 'tab' => 'content', 'default' => true ],
                            'show_seconds'    => [ 'type' => 'toggle', 'label' => 'Show seconds', 'tab' => 'content', 'default' => true ],
                            'show_labels'     => [ 'type' => 'toggle', 'label' => 'Show labels', 'tab' => 'content', 'default' => true ],
                            'label_days'      => [ 'type' => 'text', 'label' => 'Days Label', 'tab' => 'content', 'default' => 'Days', 'show_if' => [ 'show_labels' => true ] ],
                            'label_hours'     => [ 'type' => 'text', 'label' => 'Hours Label', 'tab' => 'content', 'default' => 'Hours', 'show_if' => [ 'show_labels' => true ] ],
                            'label_minutes'   => [ 'type' => 'text', 'label' => 'Minutes Label', 'tab' => 'content', 'default' => 'Minutes', 'show_if' => [ 'show_labels' => true ] ],
                            'label_seconds'   => [ 'type' => 'text', 'label' => 'Seconds Label', 'tab' => 'content', 'default' => 'Seconds', 'show_if' => [ 'show_labels' => true ] ],
                            'expired_action'  => [ 'type' => 'select', 'label' => 'When It Ends', 'tab' => 'content', 'default' => 'message',
                                    'options' => [ 'message' => 'Show a message', 'zero' => 'Keep showing 00:00:00', 'hide' => 'Hide the block' ] ],
                            'expired_message' => [ 'type' => 'text', 'label' => 'Ended Message', 'tab' => 'content', 'default' => 'This offer has ended.',
                                    'show_if' => [ 'expired_action' => 'message' ] ],

                            'style'        => [ 'type' => 'select', 'label' => 'Style', 'tab' => 'style', 'group' => 'Boxes', 'default' => 'boxes',
                                    'options' => [ 'boxes' => 'Boxes', 'plain' => 'Plain numbers' ] ],
                            'alignment'    => [ 'type' => 'select', 'label' => 'Alignment', 'tab' => 'style', 'group' => 'Boxes', 'responsive' => true,
                                    'options' => self::ALIGN_OPTIONS, 'default' => 'center' ],
                            'box_bg'       => [ 'type' => 'color', 'label' => 'Box Background', 'tab' => 'style', 'group' => 'Boxes', 'show_if' => [ 'style' => 'boxes' ] ],
                            'ts:number' => [ 'type' => 'text_style', 'label' => 'Numbers', 'defaults' => [ 'size' => [ 'desktop' => '40px', 'tablet' => '', 'mobile' => '28px' ] ] ],
                            'ts:label' => [ 'type' => 'text_style', 'label' => 'Labels & Message' ],
                    ],
            ],

            /* ---- Shop ---- */

            'product_grid' => [
                    'label'    => 'Product Grid',
                    'category' => 'shop',
                    'fields'   => [
                            'query_type'   => [ 'type' => 'select', 'label' => 'Show', 'tab' => 'content', 'default' => 'newest', 'options' => self::PRODUCT_QUERY_TYPES ],
                            'category_ids' => [ 'type' => 'categories', 'label' => 'Categories', 'tab' => 'content', 'show_if' => [ 'query_type' => 'category' ] ],
                            'tag_ids'      => [ 'type' => 'tags', 'label' => 'Tags', 'tab' => 'content', 'show_if' => [ 'query_type' => 'tag' ] ],
                            'product_ids'  => [ 'type' => 'products', 'label' => 'Products', 'tab' => 'content', 'show_if' => [ 'query_type' => [ 'manual', 'cart' ] ],
                                    'hide_if' => [ 'query_type' => 'cart', 'cart_fallback' => [ 'newest', 'none' ] ],
                                    'help' => 'With "Suggestions for the cart": shown when the cart\'s products have no "Bought together" products.' ],
                            'exclude_current' => [ 'type' => 'toggle', 'label' => 'Leave out this page\'s product', 'tab' => 'content', 'default' => true, 'pages' => [ 'product' ],
                                    'help' => 'On the product page: the product being viewed isn\'t shown in this list.' ],
                            'limit'        => [ 'type' => 'number', 'label' => 'Number of Products', 'tab' => 'content', 'min' => 1, 'max' => 24, 'default' => 8,
                                    'show_if' => [ 'query_type' => [ 'newest', 'on_sale', 'featured', 'best_selling', 'top_rated', 'category', 'tag', 'cart', 'recent', 'related' ] ] ],
                            'hide_out_of_stock' => [ 'type' => 'toggle', 'label' => 'Hide out-of-stock products', 'tab' => 'content' ],
                    ] + self::PRODUCT_LIST_EXTRAS + [
                            'columns'      => [ 'type' => 'number', 'label' => 'Columns', 'tab' => 'content', 'responsive' => true, 'min' => 1, 'max' => 6,
                                    'default' => [ 'desktop' => 4, 'tablet' => 3, 'mobile' => 2 ] ],
                            // Fewer products than columns (3 products, 4 columns): the empty column stayed, so the
                            // products couldn't be centred (owner, 2026-11-19). Default keeps saved grids as they are.
                            'short_row' => [ 'type' => 'select', 'label' => 'Fewer Products Than Columns', 'tab' => 'content', 'default' => 'start',
                                    'options' => [ 'start' => 'Keep the empty columns', 'center' => 'Center the products', 'end' => 'Products at the end' ],
                                    'help' => 'When there are fewer products than columns, the products keep their width and move to the center or the end.' ],
                            'card_template' => [ 'type' => 'loop_template', 'loop' => 'product', 'label' => 'Loop Template', 'tab' => 'content', 'default' => '' ],

                            'show_view_all' => [ 'type' => 'toggle', 'label' => 'Show a "View all" button', 'tab' => 'content' ],
                            'view_all_text' => [ 'type' => 'text', 'label' => 'Button Text', 'tab' => 'content', 'default' => 'View all', 'show_if' => [ 'show_view_all' => true ] ],
                            'view_all_url'  => [ 'type' => 'url', 'label' => 'Button Link', 'tab' => 'content', 'default' => '/products', 'show_if' => [ 'show_view_all' => true ] ],
                            // 2026-11-26: the "View all" button's look (empty: an outline in the text colour, as before).
                            'view_all_style' => [ 'type' => 'select', 'label' => 'View All Button Style', 'tab' => 'style', 'group' => 'View all button', 'default' => 'outline', 'options' => [ 'outline' => 'Outline', 'filled' => 'Filled', 'text' => 'Text only' ], 'show_if' => [ 'show_view_all' => true ] ],
                            'view_all_bg'    => [ 'type' => 'color', 'label' => 'View All Button Color', 'tab' => 'style', 'group' => 'View all button', 'help' => 'The fill (Filled) or the line and text (Outline, Text only).', 'show_if' => [ 'show_view_all' => true ] ],
                            'view_all_color' => [ 'type' => 'color', 'label' => 'View All Button Text Color', 'tab' => 'style', 'group' => 'View all button', 'show_if' => [ 'show_view_all' => true, 'view_all_style' => 'filled' ] ],
                            'view_all_radius' => [ 'type' => 'length', 'label' => 'View All Button Corners', 'tab' => 'style', 'group' => 'View all button', 'placeholder' => '4px', 'show_if' => [ 'show_view_all' => true ] ],
                            'ts:view_all'    => [ 'type' => 'text_style', 'label' => 'View All Button Text Style', 'parts' => [ 'font', 'size', 'weight' ], 'default_font' => 'buttons', 'show_if' => [ 'show_view_all' => true ] ],
                            'aria_label' => [ 'type' => 'text', 'label' => 'Screen Reader Label', 'tab' => 'advanced', 'group' => 'Accessibility', 'placeholder' => 'e.g. Shop necklaces', 'help' => 'What screen readers say for this link or button. Empty: its own text. In a Loop Template, {name} becomes the item\'s name.' ],

                            'gap' => [ 'type' => 'length', 'label' => 'Gap Between Products', 'tab' => 'style', 'group' => 'Layout', 'responsive' => true, 'placeholder' => '16px' ],
                    ],
            ],

            // Several products that go in the cart with one button, their options chosen ahead (2027-01-01, Noir Roast "How do you make your coffee?").
            // A thing filmed from all sides that the shopper turns by hand, with parts to choose from (2027-01-02, aura TurnPickBlock.vue):
            // made for choosing an apartment in a building. `outlines` comes with the film: where each part is in every picture.
            'turn_pick' => [
                    'label'    => 'Turn And Choose',
                    'category' => 'interactive',
                    'icon'     => 'threesixty',
                    'fields'   => [
                            'film'        => [ 'type' => 'video', 'label' => 'The Turn (film)', 'tab' => 'content',
                                    'help' => 'A short film that goes round the thing from one side to the other (MP4, H.264, a key frame every 5 pictures). Shoppers turn it with a finger or the mouse.' ],
                            'film_phone'  => [ 'type' => 'video', 'label' => 'A Smaller Film For Phones (optional)', 'tab' => 'content', 'help' => 'The same turn in a smaller size: it opens faster on phones.' ],
                            'poster'      => [ 'type' => 'image', 'label' => 'Still Picture', 'tab' => 'content', 'help' => 'Shown until the film is ready: its picture at the start place.' ],
                            'start'       => [ 'type' => 'number', 'label' => 'Starts At (% of the turn)', 'tab' => 'content', 'min' => 0, 'max' => 100, 'default' => 0 ],
                            'hint'        => [ 'type' => 'text', 'label' => 'Hint', 'tab' => 'content', 'placeholder' => 'e.g. Drag to turn, tap to choose' ],
                            'areas'       => [ 'type' => 'repeater', 'label' => 'Parts To Choose From', 'tab' => 'content', 'max_items' => 30,
                                    'require' => 'title', 'title_field' => 'title', 'item_label' => 'Part', 'add_label' => '+ Add Part',
                                    'fields' => [
                                            'title'       => [ 'type' => 'text', 'label' => 'Name', 'placeholder' => 'e.g. Apartment 7' ],
                                            'note'        => [ 'type' => 'text', 'label' => 'Small Line', 'placeholder' => 'e.g. Second floor, faces the park' ],
                                            'group'       => [ 'type' => 'text', 'label' => 'Group (optional)', 'help' => 'Parts with the same group share a filter button above the list, e.g. Penthouses.' ],
                                            'facts'       => [ 'type' => 'textarea', 'label' => 'Facts', 'placeholder' => "Area: 180 m²\nTerraces: 130 m²", 'help' => 'One in each line, with a colon between the name and the number.' ],
                                            'body'        => [ 'type' => 'textarea', 'label' => 'Text' ],
                                            'image'       => [ 'type' => 'image', 'label' => 'Picture (optional)', 'help' => 'E.g. the floor plan.' ],
                                            'button_text' => [ 'type' => 'text', 'label' => 'Button Text' ],
                                            'button_url'  => [ 'type' => 'url', 'label' => 'Button Link' ],
                                            'taken'       => [ 'type' => 'toggle', 'label' => 'Taken', 'default' => false ],
                                            'key'         => [ 'type' => 'text', 'label' => 'Its Name In The Outlines', 'help' => 'Connects it to its place on the picture.' ],
                                            'at'          => [ 'type' => 'number', 'label' => 'Shows Best At (% of the turn)', 'min' => 0, 'max' => 100, 'default' => 0 ],
                                    ] ],
                            'outlines'    => [ 'type' => 'code', 'label' => 'Outlines', 'tab' => 'content', 'help' => 'Comes with the film: where each part is in every picture. Without it, parts are chosen from the list only.' ],
                            'all_label'   => [ 'type' => 'text', 'label' => 'Filter Button For Everything', 'tab' => 'content', 'placeholder' => 'All' ],
                            'panel'       => [ 'type' => 'select', 'label' => 'The List Stands', 'tab' => 'style', 'group' => 'Layout', 'default' => 'side', 'options' => [ 'side' => 'Beside the picture', 'below' => 'Under the picture' ], 'help' => 'Phones and tablets: always under it.' ],
                            'height'      => [ 'type' => 'length', 'label' => 'Picture Height', 'tab' => 'style', 'group' => 'Layout', 'responsive' => true, 'placeholder' => '720px' ],
                            'panel_width' => [ 'type' => 'length', 'label' => 'List Width', 'tab' => 'style', 'group' => 'Layout', 'responsive' => true, 'placeholder' => '400px', 'show_if' => [ 'panel' => 'side' ] ],
                            'panel_padding' => [ 'type' => 'length', 'corners' => true, 'label' => 'Space Around The List', 'tab' => 'style', 'group' => 'Layout', 'responsive' => true, 'placeholder' => '32px' ],
                            'accent'      => [ 'type' => 'color', 'label' => 'Light Of The Chosen Part', 'tab' => 'style', 'group' => 'Colors' ],
                            'panel_bg'    => [ 'type' => 'color', 'label' => 'List Background', 'tab' => 'style', 'group' => 'Colors' ],
                            'stage_bg'    => [ 'type' => 'color', 'label' => 'Background Behind The Picture', 'tab' => 'style', 'group' => 'Colors' ],
                            'line_color'  => [ 'type' => 'color', 'label' => 'Line Color', 'tab' => 'style', 'group' => 'Colors' ],
                            'button_bg'   => [ 'type' => 'color', 'label' => 'Button Background', 'tab' => 'style', 'group' => 'Colors' ],
                            'button_text_color' => [ 'type' => 'color', 'label' => 'Button Text Color', 'tab' => 'style', 'group' => 'Colors' ],
                            'button_radius' => [ 'type' => 'length', 'corners' => true, 'label' => 'Button Corners', 'tab' => 'style', 'group' => 'Colors', 'placeholder' => '0px' ],
                            'ts:title'    => [ 'type' => 'text_style', 'label' => 'Names', 'default_font' => 'headings' ],
                            'ts:note'     => [ 'type' => 'text_style', 'label' => 'Small Lines' ],
                            'ts:fact'     => [ 'type' => 'text_style', 'label' => 'Numbers', 'default_font' => 'headings' ],
                            'ts:body'     => [ 'type' => 'text_style', 'label' => 'Text' ],
                            'ts:button'   => [ 'type' => 'text_style', 'label' => 'Button Text', 'default_font' => 'buttons' ],
                    ],
            ],

            'product_set' => [
                    'label'    => 'Product Set',
                    'category' => 'shop',
                    'fields'   => [
                            'items' => [ 'type' => 'repeater', 'label' => 'Products In The Set', 'tab' => 'content', 'max_items' => 8,
                                    'require' => 'product_ids', 'title_field' => 'label', 'item_label' => 'Product', 'add_label' => '+ Add Product',
                                    'fields' => [
                                            'product_ids' => [ 'type' => 'products', 'label' => 'Product', 'max_items' => 1 ],
                                            'options'     => [ 'type' => 'text', 'label' => 'Its Options', 'placeholder' => 'e.g. 250 g, For filter',
                                                    'help' => 'For a product with options: the names of the choices that go in the cart, with commas between them. Empty: its first combination.' ],
                                            'label'       => [ 'type' => 'text', 'label' => 'Name In The List (optional)', 'help' => 'Empty: the product\'s name.' ],
                                            'quantity'    => [ 'type' => 'number', 'label' => 'Quantity', 'min' => 1, 'max' => 20, 'default' => 1 ],
                                    ],
                                    'help' => 'Prices and stock come from the products themselves. A product that is out of stock stays in the list, and the button adds the others.' ],
                            'button_text'  => [ 'type' => 'text', 'label' => 'Button Text', 'tab' => 'content', 'placeholder' => 'Add the set to the cart',
                                    'help' => '{total} becomes the price of the whole set.' ],
                            'show_options' => [ 'type' => 'toggle', 'label' => 'Show the chosen options', 'tab' => 'content', 'default' => true ],
                            'show_photos'  => [ 'type' => 'toggle', 'label' => 'Show small photos', 'tab' => 'content', 'default' => false ],
                            'show_total'   => [ 'type' => 'toggle', 'label' => 'Show a total line', 'tab' => 'content', 'default' => false ],
                            'total_label'  => [ 'type' => 'text', 'label' => 'Total Text', 'tab' => 'content', 'placeholder' => 'Total', 'show_if' => [ 'show_total' => true ] ],
                            'alignment'    => [ 'type' => 'select', 'label' => 'Button Alignment', 'tab' => 'style', 'group' => 'Button', 'responsive' => true,
                                    'options' => [ 'stretch' => 'Full width' ] + self::ALIGN_OPTIONS, 'default' => 'stretch' ],
                            'style'        => [ 'type' => 'select', 'label' => 'Style', 'tab' => 'style', 'group' => 'Button', 'default' => 'primary',
                                    'options' => [ 'primary' => 'Primary (filled)', 'secondary' => 'Secondary (filled)', 'outline' => 'Outline' ] ],
                            'bg_color'     => [ 'type' => 'color', 'label' => 'Background Color', 'tab' => 'style', 'group' => 'Button' ],
                            'border_radius' => [ 'type' => 'length', 'label' => 'Corner Radius', 'tab' => 'style', 'group' => 'Button', 'placeholder' => 'e.g. 999px for a pill' ],
                            'btn_padding'  => [ 'type' => 'sides', 'label' => 'Button Padding', 'tab' => 'style', 'group' => 'Button', 'responsive' => true ],
                            'ts:button'    => [ 'type' => 'text_style', 'label' => 'Button Text', 'default_font' => 'buttons', 'keys' => [ 'font' => 'font', 'size' => 'text_size', 'weight' => 'font_weight', 'color' => 'text_color' ] ],
                            'line_color'   => [ 'type' => 'color', 'label' => 'Line Color', 'tab' => 'style', 'group' => 'List' ],
                            'row_gap'      => [ 'type' => 'length', 'label' => 'Space Above And Below Each Line', 'tab' => 'style', 'group' => 'List', 'responsive' => true, 'placeholder' => '12px' ],
                            'ts:item'      => [ 'type' => 'text_style', 'label' => 'Product Names' ],
                            'ts:note'      => [ 'type' => 'text_style', 'label' => 'Chosen Options' ],
                            'ts:price'     => [ 'type' => 'text_style', 'label' => 'Prices' ],
                    ],
            ],

            'carousel' => [
                    'label'    => 'Carousel / Slider',
                    'category' => 'shop',
                    'fields'   => [
                            'source' => [ 'type' => 'select', 'label' => 'Slides From', 'tab' => 'content', 'default' => 'slides',
                                    'options' => [ 'slides' => 'Hero slides (image + text + button)', 'images' => 'Images', 'logos' => 'Logos / brands', 'products' => 'Products', 'categories' => 'Categories' ] ],

                            'slides' => [ 'type' => 'repeater', 'label' => 'Slides', 'tab' => 'content', 'max_items' => 10,
                                    'require' => 'image', 'title_field' => 'title', 'item_label' => 'Slide', 'add_label' => '+ Add Slide',
                                    'show_if' => [ 'source' => 'slides' ],
                                    'fields' => [
                                            'image'           => [ 'type' => 'image', 'label' => 'Image' ],
                                            'mobile_image'    => [ 'type' => 'image', 'label' => 'Mobile Image (optional)' ],
                                            'alt'             => [ 'type' => 'text', 'label' => 'Alt Text' ],
                                            'title'           => [ 'type' => 'rich_text', 'label' => 'Title' ],
                                            'text'            => [ 'type' => 'textarea', 'label' => 'Text' ],
                                            'button_text'     => [ 'type' => 'text', 'label' => 'Button Text' ],
                                            'button_url'      => [ 'type' => 'url', 'label' => 'Button Link', 'placeholder' => '/products' ],
                                            'aria_label' => [ 'type' => 'text', 'label' => 'Screen Reader Label (optional)', 'placeholder' => 'e.g. Shop necklaces', 'help' => 'What screen readers say for this link. Empty: its own text.' ],
                                            'content_align'   => [ 'type' => 'select', 'label' => 'Text Position', 'default' => 'center',
                                                    'options' => [ 'left' => 'Left', 'center' => 'Center', 'right' => 'Right' ] ],
                                            'text_color'      => [ 'type' => 'color', 'label' => 'Text Color', 'default' => '#ffffff' ],
                                            'overlay_color'   => [ 'type' => 'color', 'label' => 'Overlay Color', 'default' => '#000000' ],
                                            'overlay_opacity' => [ 'type' => 'number', 'label' => 'Overlay Opacity (%)', 'min' => 0, 'max' => 90, 'default' => 30 ],
                                            'tags'            => self::PRODUCT_TAGS_FIELD + [ 'image_field' => 'image', 'mobile_image_field' => 'mobile_image' ],
                                    ],
                            ],

                            'images' => [ 'type' => 'repeater', 'label' => 'Images', 'tab' => 'content', 'max_items' => 40,
                                    'require' => 'image', 'title_field' => 'alt', 'item_label' => 'Image', 'add_label' => '+ Add Image',
                                    'show_if' => [ 'source' => [ 'images', 'logos' ] ],
                                    'fields' => [
                                            'image'    => [ 'type' => 'image', 'label' => 'Image' ],
                                            'alt'      => [ 'type' => 'text', 'label' => 'Alt Text / Brand Name' ],
                                            'link_url' => [ 'type' => 'url', 'label' => 'Link (optional)' ],
                                            'aria_label' => [ 'type' => 'text', 'label' => 'Screen Reader Label (optional)', 'placeholder' => 'e.g. Shop necklaces', 'help' => 'What screen readers say for this link. Empty: its own text.' ],
                                            'new_tab'  => [ 'type' => 'toggle', 'label' => 'Open link in a new tab' ],
                                    ],
                            ],

                            'query_type'   => [ 'type' => 'select', 'label' => 'Products To Show', 'tab' => 'content', 'default' => 'newest', 'options' => self::PRODUCT_QUERY_TYPES,
                                    'show_if' => [ 'source' => 'products' ] ],
                            'category_ids' => [ 'type' => 'categories', 'label' => 'Product Categories', 'tab' => 'content',
                                    'show_if' => [ 'source' => 'products', 'query_type' => 'category' ] ],
                            'slide_category_ids' => [ 'type' => 'categories', 'label' => 'Categories To Show', 'tab' => 'content',
                                    'show_if' => [ 'source' => 'categories' ],
                                    'help' => 'Leave empty to show all top-level categories (that have products).' ],
                            'tag_ids'      => [ 'type' => 'tags', 'label' => 'Tags', 'tab' => 'content', 'show_if' => [ 'source' => 'products', 'query_type' => 'tag' ] ],
                            'product_ids'  => [ 'type' => 'products', 'label' => 'Products', 'tab' => 'content', 'show_if' => [ 'source' => 'products', 'query_type' => [ 'manual', 'cart' ] ],
                                    'hide_if' => [ 'query_type' => 'cart', 'cart_fallback' => [ 'newest', 'none' ] ],
                                    'help' => 'With "Suggestions for the cart": shown when the cart\'s products have no "Bought together" products.' ],
                            'exclude_current' => [ 'type' => 'toggle', 'label' => 'Leave out this page\'s product', 'tab' => 'content', 'default' => true, 'pages' => [ 'product' ], 'show_if' => [ 'source' => 'products' ],
                                    'help' => 'On the product page: the product being viewed isn\'t shown in this list.' ],
                            'limit'        => [ 'type' => 'number', 'label' => 'Number of Products', 'tab' => 'content', 'min' => 1, 'max' => 24, 'default' => 8,
                                    'show_if' => [ 'source' => 'products', 'query_type' => [ 'newest', 'on_sale', 'featured', 'best_selling', 'top_rated', 'category', 'tag', 'cart', 'recent', 'for_you', 'related' ] ] ],
                            'hide_out_of_stock' => [ 'type' => 'toggle', 'label' => 'Hide out-of-stock products', 'tab' => 'content', 'show_if' => [ 'source' => 'products' ] ],
                    ] + self::CAROUSEL_LIST_EXTRAS + [
                            'card_template' => [ 'type' => 'loop_template', 'loop' => 'product', 'label' => 'Loop Template', 'tab' => 'content', 'default' => '',
                                    'show_if' => [ 'source' => 'products' ] ],
                            'category_card_template' => [ 'type' => 'loop_template', 'loop' => 'category', 'label' => 'Loop Template', 'tab' => 'content', 'default' => '',
                                    'show_if' => [ 'source' => 'categories' ] ],

                            'row_style' => [ 'type' => 'select', 'label' => 'Carousel Style', 'tab' => 'content', 'responsive' => true, 'default' => 'whole',
                                    'options' => [ 'whole' => 'Whole items only', 'peek' => 'Show part of the next item', 'center' => 'Centred, with parts of both sides' ],
                                    'help' => 'A part of the next item tells visitors there is more to swipe.',
                                    'show_if' => [ 'source' => [ 'images', 'logos', 'products', 'categories' ] ] ],
                            'items_per_view' => [ 'type' => 'number', 'label' => 'Items Per Slide', 'tab' => 'content', 'responsive' => true, 'min' => 1, 'max' => 8,
                                    'default' => [ 'desktop' => 4, 'tablet' => 3, 'mobile' => 2 ], 'show_if' => [ 'source' => [ 'images', 'logos', 'products', 'categories' ] ] ],
                            'autoplay'         => [ 'type' => 'toggle', 'label' => 'Autoplay', 'tab' => 'content' ],
                            'autoplay_seconds' => [ 'type' => 'number', 'label' => 'Seconds Per Slide', 'tab' => 'content', 'min' => 2, 'max' => 30, 'default' => 5,
                                    'show_if' => [ 'autoplay' => true ] ],
                            'loop'   => [ 'type' => 'toggle', 'label' => 'Loop back to the start', 'tab' => 'content', 'default' => true ],
                            'arrows' => [ 'type' => 'toggle', 'label' => 'Show arrows', 'tab' => 'content', 'default' => true ],
                            'arrows_show' => [ 'type' => 'select', 'label' => 'Arrows to Show', 'tab' => 'content', 'responsive' => true, 'default' => 'both',
                                    'options' => [ 'both' => 'Both arrows', 'next' => 'Only the "next" arrow', 'prev' => 'Only the "previous" arrow' ],
                                    'show_if' => [ 'arrows' => true ] ],
                            'arrows_mobile' => [ 'type' => 'toggle', 'label' => 'Show arrows on phones', 'tab' => 'content', 'default' => true,
                                    'show_if' => [ 'arrows' => true, 'source' => [ 'images', 'logos', 'products', 'categories' ] ] ],
                            'dots'   => [ 'type' => 'toggle', 'label' => 'Show dots', 'tab' => 'content', 'default' => true ],
                            'dots_position' => [ 'type' => 'select', 'label' => 'Dots Position', 'tab' => 'content', 'default' => 'below',
                                    'options' => [ 'below' => 'Below the row', 'custom' => 'Custom position' ],
                                    'help' => 'Custom: set the place on the Style tab (Dots).',
                                    'show_if' => [ 'dots' => true, 'source' => [ 'images', 'logos', 'products', 'categories' ] ] ],
                            'dots_look' => [ 'type' => 'select', 'label' => 'Dots Look', 'tab' => 'content', 'default' => 'circles',
                                    'options' => [ 'circles' => 'Circles', 'lines' => 'Thin lines (the shown one fills while it plays)' ],
                                    'show_if' => [ 'dots' => true, 'source' => 'slides' ] ],
                            'dots_place' => [ 'type' => 'select', 'label' => 'Lines Place', 'tab' => 'content', 'default' => 'inside',
                                    'options' => [ 'inside' => 'On the photo, at the bottom', 'below' => 'Under the photo' ],
                                    'help' => 'Their colour: Arrows / Dots Color on the Style tab.',
                                    'show_if' => [ 'dots' => true, 'dots_look' => 'lines', 'source' => 'slides' ] ],
                            'counter' => [ 'type' => 'toggle', 'label' => 'Show a counter (01 / 03) and a progress line', 'tab' => 'content',
                                    'show_if' => [ 'source' => 'slides' ] ],
                            'slide_transition' => [ 'type' => 'select', 'label' => 'Change Effect', 'tab' => 'content', 'default' => 'slide',
                                    'options' => [ 'slide' => 'Slide', 'fade' => 'Fade' ], 'show_if' => [ 'source' => 'slides' ] ],
                            'slow_zoom' => [ 'type' => 'toggle', 'label' => 'Slow zoom on each slide', 'tab' => 'content', 'show_if' => [ 'source' => 'slides' ] ],
                            'content_motion' => [ 'type' => 'select', 'label' => 'Slide Text Comes In', 'tab' => 'content', 'default' => 'none',
                                    'options' => [ 'none' => 'At once', 'rise' => 'Rising, one after another', 'fade' => 'Fading in, one after another', 'from_side' => 'From the side, one after another' ],
                                    'help' => 'Plays each time a slide is shown. Shoppers who turned off motion on their device see the text at once.',
                                    'show_if' => [ 'source' => 'slides' ] ],

                            'slide_height'  => [ 'type' => 'length', 'label' => 'Slide Height', 'tab' => 'style', 'group' => 'Size', 'responsive' => true,
                                    'default' => [ 'desktop' => '560px', 'tablet' => '440px', 'mobile' => '380px' ], 'show_if' => [ 'source' => 'slides' ] ],
                            'image_height'  => [ 'type' => 'length', 'label' => 'Image Height', 'tab' => 'style', 'group' => 'Size', 'responsive' => true,
                                    'placeholder' => 'e.g. 60px for logos', 'show_if' => [ 'source' => [ 'images', 'logos' ] ] ],
                            'gap'           => [ 'type' => 'length', 'label' => 'Gap Between Items', 'tab' => 'style', 'group' => 'Size', 'responsive' => true,
                                    'placeholder' => '16px', 'show_if' => [ 'source' => [ 'images', 'logos', 'products', 'categories' ] ] ],
                            'grayscale'     => [ 'type' => 'toggle', 'label' => 'Grayscale logos (color on hover)', 'tab' => 'style', 'group' => 'Size',
                                    'show_if' => [ 'source' => 'logos' ] ],
                            'bleed_mobile'  => [ 'type' => 'toggle', 'label' => 'Run to the screen edge on phones', 'tab' => 'style', 'group' => 'Size',
                                    'show_if' => [ 'source' => [ 'images', 'logos', 'products', 'categories' ] ] ],
                            'arrows_position' => [ 'type' => 'select', 'label' => 'Arrow Position', 'tab' => 'style', 'group' => 'Arrows', 'default' => 'sides',
                                    'options' => [ 'sides' => 'At both sides', 'top_end' => 'Together, above at the end', 'bottom_end' => 'Together, below at the end', 'bottom_center' => 'Together, below in the middle', 'custom' => 'Custom position' ],
                                    'help' => 'Custom: place each arrow on its own (Previous Arrow and Next Arrow below).',
                                    'show_if' => [ 'arrows' => true, 'source' => [ 'images', 'logos', 'products', 'categories' ] ] ],
                            'arrow_style'   => [ 'type' => 'select', 'label' => 'Arrow Look', 'tab' => 'style', 'group' => 'Arrows', 'default' => 'plain',
                                    'options' => [ 'plain' => 'Plain', 'outline' => 'Round, outlined', 'filled' => 'Round, filled', 'square' => 'Square, outlined' ],
                                    'show_if' => [ 'arrows' => true, 'source' => [ 'images', 'logos', 'products', 'categories' ] ] ],
                            'arrow_size'    => [ 'type' => 'length', 'label' => 'Arrow Size', 'tab' => 'style', 'group' => 'Arrows', 'placeholder' => 'e.g. 40px',
                                    'show_if' => [ 'arrows' => true, 'source' => [ 'images', 'logos', 'products', 'categories' ] ] ],
                            'arrow_color'   => [ 'type' => 'color', 'label' => 'Arrow Icon Color', 'tab' => 'style', 'group' => 'Arrows',
                                    'help' => 'Empty: Arrows / Dots Color (white on round, filled arrows).', 'show_if' => [ 'arrows' => true ] ],
                            'arrow_bg'      => [ 'type' => 'color', 'label' => 'Arrow Background', 'tab' => 'style', 'group' => 'Arrows',
                                    'show_if' => [ 'arrows' => true, 'source' => [ 'images', 'logos', 'products', 'categories' ] ] ],
                            'arrow_border_color' => [ 'type' => 'color', 'label' => 'Arrow Border Color', 'tab' => 'style', 'group' => 'Arrows',
                                    'show_if' => [ 'arrows' => true, 'arrow_style' => [ 'outline', 'square' ], 'source' => [ 'images', 'logos', 'products', 'categories' ] ] ],
                            'arrow_hover_color' => [ 'type' => 'color', 'label' => 'Arrow Icon Color on Hover', 'tab' => 'style', 'group' => 'Arrows',
                                    'show_if' => [ 'arrows' => true, 'source' => [ 'images', 'logos', 'products', 'categories' ] ] ],
                            'arrow_hover_bg' => [ 'type' => 'color', 'label' => 'Arrow Background on Hover', 'tab' => 'style', 'group' => 'Arrows',
                                    'show_if' => [ 'arrows' => true, 'source' => [ 'images', 'logos', 'products', 'categories' ] ] ],
                            'arrow_hover_border_color' => [ 'type' => 'color', 'label' => 'Arrow Border Color on Hover', 'tab' => 'style', 'group' => 'Arrows',
                                    'show_if' => [ 'arrows' => true, 'arrow_style' => [ 'outline', 'square' ], 'source' => [ 'images', 'logos', 'products', 'categories' ] ] ],
                            'prev_from_y' => [ 'type' => 'select', 'label' => 'Start From (top / bottom)', 'tab' => 'style', 'group' => 'Previous Arrow', 'responsive' => true, 'default' => 'middle',
                                    'options' => [ 'top' => 'Top', 'middle' => 'Middle', 'bottom' => 'Bottom' ], 'show_if' => [ 'arrows' => true, 'arrows_position' => 'custom', 'arrows_show' => [ 'both', 'prev' ], 'source' => [ 'images', 'logos', 'products', 'categories' ] ] ],
                            'prev_from_x' => [ 'type' => 'select', 'label' => 'Start From (left / right)', 'tab' => 'style', 'group' => 'Previous Arrow', 'responsive' => true, 'default' => 'left',
                                    'options' => [ 'left' => 'Left', 'center' => 'Middle', 'right' => 'Right' ], 'help' => 'Left and right as seen on the screen, in every language.', 'show_if' => [ 'arrows' => true, 'arrows_position' => 'custom', 'arrows_show' => [ 'both', 'prev' ], 'source' => [ 'images', 'logos', 'products', 'categories' ] ] ],
                            'prev_y' => [ 'type' => 'length', 'label' => 'Vertical Distance', 'tab' => 'style', 'group' => 'Previous Arrow', 'responsive' => true, 'allow_negative' => true, 'units' => [ '%', 'px', 'vw' ],
                                    'help' => 'From the edge you chose. A negative value moves it outward.', 'show_if' => [ 'arrows' => true, 'arrows_position' => 'custom', 'arrows_show' => [ 'both', 'prev' ], 'source' => [ 'images', 'logos', 'products', 'categories' ] ] ],
                            'prev_x' => [ 'type' => 'length', 'label' => 'Horizontal Distance', 'tab' => 'style', 'group' => 'Previous Arrow', 'responsive' => true, 'allow_negative' => true, 'units' => [ '%', 'px', 'vw' ],
                                    'help' => 'From the edge you chose. A negative value moves it outward.', 'show_if' => [ 'arrows' => true, 'arrows_position' => 'custom', 'arrows_show' => [ 'both', 'prev' ], 'source' => [ 'images', 'logos', 'products', 'categories' ] ] ],
                            'next_from_y' => [ 'type' => 'select', 'label' => 'Start From (top / bottom)', 'tab' => 'style', 'group' => 'Next Arrow', 'responsive' => true, 'default' => 'middle',
                                    'options' => [ 'top' => 'Top', 'middle' => 'Middle', 'bottom' => 'Bottom' ], 'show_if' => [ 'arrows' => true, 'arrows_position' => 'custom', 'arrows_show' => [ 'both', 'next' ], 'source' => [ 'images', 'logos', 'products', 'categories' ] ] ],
                            'next_from_x' => [ 'type' => 'select', 'label' => 'Start From (left / right)', 'tab' => 'style', 'group' => 'Next Arrow', 'responsive' => true, 'default' => 'right',
                                    'options' => [ 'left' => 'Left', 'center' => 'Middle', 'right' => 'Right' ], 'help' => 'Left and right as seen on the screen, in every language.', 'show_if' => [ 'arrows' => true, 'arrows_position' => 'custom', 'arrows_show' => [ 'both', 'next' ], 'source' => [ 'images', 'logos', 'products', 'categories' ] ] ],
                            'next_y' => [ 'type' => 'length', 'label' => 'Vertical Distance', 'tab' => 'style', 'group' => 'Next Arrow', 'responsive' => true, 'allow_negative' => true, 'units' => [ '%', 'px', 'vw' ],
                                    'help' => 'From the edge you chose. A negative value moves it outward.', 'show_if' => [ 'arrows' => true, 'arrows_position' => 'custom', 'arrows_show' => [ 'both', 'next' ], 'source' => [ 'images', 'logos', 'products', 'categories' ] ] ],
                            'next_x' => [ 'type' => 'length', 'label' => 'Horizontal Distance', 'tab' => 'style', 'group' => 'Next Arrow', 'responsive' => true, 'allow_negative' => true, 'units' => [ '%', 'px', 'vw' ],
                                    'help' => 'From the edge you chose. A negative value moves it outward.', 'show_if' => [ 'arrows' => true, 'arrows_position' => 'custom', 'arrows_show' => [ 'both', 'next' ], 'source' => [ 'images', 'logos', 'products', 'categories' ] ] ],
                            'dots_from_y' => [ 'type' => 'select', 'label' => 'Start From (top / bottom)', 'tab' => 'style', 'group' => 'Dots', 'responsive' => true, 'default' => 'bottom',
                                    'options' => [ 'top' => 'Top', 'middle' => 'Middle', 'bottom' => 'Bottom' ], 'show_if' => [ 'dots' => true, 'dots_position' => 'custom', 'source' => [ 'images', 'logos', 'products', 'categories' ] ] ],
                            'dots_from_x' => [ 'type' => 'select', 'label' => 'Start From (left / right)', 'tab' => 'style', 'group' => 'Dots', 'responsive' => true, 'default' => 'center',
                                    'options' => [ 'left' => 'Left', 'center' => 'Middle', 'right' => 'Right' ], 'help' => 'Left and right as seen on the screen, in every language.', 'show_if' => [ 'dots' => true, 'dots_position' => 'custom', 'source' => [ 'images', 'logos', 'products', 'categories' ] ] ],
                            'dots_y' => [ 'type' => 'length', 'label' => 'Vertical Distance', 'tab' => 'style', 'group' => 'Dots', 'responsive' => true, 'allow_negative' => true, 'units' => [ '%', 'px', 'vw' ], 'default' => '16px',
                                    'help' => 'From the edge you chose. A negative value moves it outward.', 'show_if' => [ 'dots' => true, 'dots_position' => 'custom', 'source' => [ 'images', 'logos', 'products', 'categories' ] ] ],
                            'dots_x' => [ 'type' => 'length', 'label' => 'Horizontal Distance', 'tab' => 'style', 'group' => 'Dots', 'responsive' => true, 'allow_negative' => true, 'units' => [ '%', 'px', 'vw' ],
                                    'help' => 'From the edge you chose. A negative value moves it outward.', 'show_if' => [ 'dots' => true, 'dots_position' => 'custom', 'source' => [ 'images', 'logos', 'products', 'categories' ] ] ],
                            'border_radius' => [ 'type' => 'length', 'label' => 'Corner Radius', 'tab' => 'style', 'group' => 'Size', 'placeholder' => 'e.g. 12px' ],
                            'button_style'  => [ 'type' => 'select', 'label' => 'Slide Button Style', 'tab' => 'style', 'group' => 'Slide button', 'default' => 'light',
                                    'options' => [ 'light' => 'Light (white)', 'secondary' => 'Secondary color', 'outline' => 'Outline' ], 'show_if' => [ 'source' => 'slides' ] ],
                            'control_color' => [ 'type' => 'color', 'label' => 'Arrows / Dots Color', 'tab' => 'style', 'group' => 'Arrows', 'default' => 'global:secondary' ],
                            'button_size'   => [ 'type' => 'select', 'label' => 'Slide Button Size', 'tab' => 'style', 'group' => 'Slide button', 'default' => 'lg',
                                    'options' => [ 'sm' => 'Small', 'md' => 'Medium', 'lg' => 'Large' ], 'show_if' => [ 'source' => 'slides' ] ],
                            // 2026-11-26: the slide button's own colours and corners (empty: the style's look as before).
                            'button_bg'     => [ 'type' => 'color', 'label' => 'Slide Button Background', 'tab' => 'style', 'group' => 'Slide button', 'show_if' => [ 'source' => 'slides' ] ],
                            'button_text_color' => [ 'type' => 'color', 'label' => 'Slide Button Text Color', 'tab' => 'style', 'group' => 'Slide button', 'show_if' => [ 'source' => 'slides' ] ],
                            'button_radius' => [ 'type' => 'length', 'label' => 'Slide Button Corners', 'tab' => 'style', 'group' => 'Slide button', 'placeholder' => '4px', 'show_if' => [ 'source' => 'slides' ] ],
                            'ts:title' => [ 'type' => 'text_style', 'label' => 'Slide Titles', 'parts' => [ 'font', 'size', 'weight', 'line_height' ], 'default_font' => 'headings', 'show_if' => [ 'source' => 'slides' ] ],
                            'ts:text' => [ 'type' => 'text_style', 'label' => 'Slide Text', 'parts' => [ 'font', 'size', 'weight', 'line_height' ], 'show_if' => [ 'source' => 'slides' ] ],
                            'ts:button' => [ 'type' => 'text_style', 'label' => 'Slide Button Text', 'parts' => [ 'font', 'size', 'weight', 'line_height' ], 'default_font' => 'buttons', 'keys' => [ 'size' => 'button_text_size' ], 'show_if' => [ 'source' => 'slides' ] ],
                    ],
            ],

            /* ---- Trust & social ---- */

            // The owner's own posts as a grid: no approval from any network, nothing loads from them.
            'social_feed' => [
                    'label'    => 'Photo Gallery with Product Tags',
                    'category' => 'trust',
                    'fields'   => [
                            'handle'       => [ 'type' => 'text', 'label' => 'Your Name There', 'tab' => 'content', 'placeholder' => '@yourshop' ],
                            'profile_url'  => [ 'type' => 'url', 'label' => 'Profile Link', 'tab' => 'content', 'placeholder' => 'https://instagram.com/yourshop' ],
                            'button_label' => [ 'type' => 'text', 'label' => 'Button Text', 'tab' => 'content', 'placeholder' => 'Follow us' ],
                            'images' => [ 'type' => 'repeater', 'label' => 'Photos', 'tab' => 'content', 'max_items' => 12,
                                    'require' => 'image', 'title_field' => 'alt', 'item_label' => 'Photo', 'add_label' => '+ Add Photo',
                                    'fields' => [
                                            'image'    => [ 'type' => 'image', 'label' => 'Image' ],
                                            'alt'      => [ 'type' => 'text', 'label' => 'Alt Text', 'help' => 'Describe the image for screen readers and SEO.' ],
                                            'link_url' => [ 'type' => 'url', 'label' => 'Link to the Post or a Product', 'placeholder' => 'https://instagram.com/p/… or /product/…' ],
                                            'new_tab'  => [ 'type' => 'toggle', 'label' => 'Open link in a new tab' ],
                                            'tags'     => self::PRODUCT_TAGS_FIELD + [ 'image_field' => 'image' ],
                                    ],
                            ],
                            'columns' => [ 'type' => 'number', 'label' => 'Columns', 'tab' => 'content', 'responsive' => true, 'min' => 1, 'max' => 6, 'default' => [ 'desktop' => 4, 'tablet' => 3, 'mobile' => 2 ] ],
                            'gap'     => [ 'type' => 'length', 'label' => 'Gap Between Photos', 'tab' => 'content', 'responsive' => true, 'placeholder' => '8px' ],
                    ],
            ],

            // Real posts by their address. Their code loads only after a tap (SocialEmbedBlock.vue).
            'social_embed' => [
                    'label'    => 'Instagram / TikTok Posts',
                    'category' => 'trust',
                    'fields'   => [
                            'items' => [ 'type' => 'repeater', 'label' => 'Posts', 'tab' => 'content', 'max_items' => 9,
                                    'require' => 'url', 'title_field' => 'url', 'item_label' => 'Post', 'add_label' => '+ Add Post',
                                    'fields' => [
                                            'url'   => [ 'type' => 'url', 'label' => 'Address of the Post', 'placeholder' => 'https://www.instagram.com/p/… or https://www.tiktok.com/@you/video/…' ],
                                            'cover' => [ 'type' => 'image', 'label' => 'Cover Image (optional)', 'help' => 'Shown until the visitor taps. It keeps the page fast.' ],
                                    ],
                            ],
                            'columns' => [ 'type' => 'number', 'label' => 'Columns', 'tab' => 'content', 'responsive' => true, 'min' => 1, 'max' => 4, 'default' => [ 'desktop' => 3, 'tablet' => 2, 'mobile' => 1 ] ],
                            'gap'     => [ 'type' => 'length', 'label' => 'Gap Between Posts', 'tab' => 'content', 'responsive' => true, 'placeholder' => '16px' ],
                    ],
            ],

            // TikTok's own profile embed (SocialProfileBlock.vue).
            'social_profile' => [
                    'label'    => 'TikTok Profile',
                    'category' => 'trust',
                    'fields'   => [
                            'handle'      => [ 'type' => 'text', 'label' => 'TikTok Username', 'tab' => 'content', 'placeholder' => '@yourshop', 'help' => 'A public account. TikTok decides how it looks and which videos it shows.' ],
                            'tap_to_load' => [ 'type' => 'toggle', 'label' => 'Load only after a tap', 'tab' => 'content', 'help' => 'Nothing from TikTok loads, and it sets no cookies, until the visitor taps.' ],
                    ],
            ],

            // How to reach the business (2026-12-02, Openly Bookings phase 2): address with an "Open in Maps" link,
            // phone, WhatsApp, email and opening hours. Each row shows only when it has a value. Rendered by ContactCardBlock.vue.
            'contact_card' => [
                    'label'    => 'Contact Card',
                    'category' => 'trust',
                    'icon'     => 'phone',
                    'summary'  => 'title',
                    'fields'   => [
                            'title'    => [ 'type' => 'text', 'label' => 'Title', 'tab' => 'content', 'default' => '', 'placeholder' => 'Visit us' ],
                            'address'  => [ 'type' => 'text', 'label' => 'Address', 'tab' => 'content', 'default' => '', 'placeholder' => '12 Main St, Tel Aviv' ],
                            'map_link' => [ 'type' => 'toggle', 'label' => 'Open in Maps link', 'tab' => 'content', 'default' => true,
                                    'help' => 'Opens the address in the visitor\'s maps app.' ],
                            'phone'    => [ 'type' => 'text', 'label' => 'Phone', 'tab' => 'content', 'default' => '', 'placeholder' => '050-1234567' ],
                            'whatsapp' => [ 'type' => 'text', 'label' => 'WhatsApp', 'tab' => 'content', 'default' => '', 'placeholder' => '972501234567',
                                    'help' => 'The number with its country code. Opens a WhatsApp chat.' ],
                            'email'    => [ 'type' => 'email', 'label' => 'Email', 'tab' => 'content', 'default' => '' ],
                            'hours'    => [ 'type' => 'textarea', 'label' => 'Opening Hours', 'tab' => 'content', 'default' => '', 'placeholder' => "Sun-Thu 9:00-19:00\nFri 9:00-13:00",
                                    'help' => 'One line for each row.' ],
                            'layout'    => [ 'type' => 'select', 'label' => 'Layout', 'tab' => 'content', 'responsive' => true, 'default' => 'list',
                                    'options' => [ 'list' => 'One under the other', 'columns' => 'Side by side' ] ],
                            'alignment' => [ 'type' => 'select', 'label' => 'Alignment', 'tab' => 'content', 'responsive' => true,
                                    'options' => self::ALIGN_OPTIONS, 'default' => 'default' ],
                            'show_icons' => [ 'type' => 'toggle', 'label' => 'Show icons', 'tab' => 'style', 'group' => 'Icons', 'default' => true ],
                            'icon_color' => [ 'type' => 'color', 'label' => 'Icon Color', 'tab' => 'style', 'group' => 'Icons', 'default' => 'global:secondary', 'show_if' => [ 'show_icons' => true ] ],
                            'card'       => [ 'type' => 'toggle', 'label' => 'In a card', 'tab' => 'style', 'group' => 'Card', 'default' => false ],
                            'card_bg'    => [ 'type' => 'color', 'label' => 'Card Background', 'tab' => 'style', 'group' => 'Card', 'show_if' => [ 'card' => true ] ],
                            'gap'        => [ 'type' => 'length', 'label' => 'Space Between Rows', 'tab' => 'style', 'responsive' => true, 'placeholder' => '12px' ],
                            'ts:title' => [ 'type' => 'text_style', 'label' => 'Title', 'default_font' => 'headings' ],
                            'ts:text'  => [ 'type' => 'text_style', 'label' => 'Text' ],
                    ],
            ],

            // Openly Courses (2026-12-11): a course's modules and lessons on its sales page (the product page of a
            // product that gives access to it). aura CourseOutlineBlock reads /qwoo/v1/courses/outline in the browser.
            'course_outline' => [
                    'label'    => 'Course Outline',
                    'category' => 'shop',
                    'icon'     => 'school',
                    'summary'  => 'title',
                    'fields'   => [
                            'title'        => [ 'type' => 'text', 'label' => 'Title', 'tab' => 'content', 'default' => '', 'placeholder' => 'What\'s inside' ],
                            'course'       => [ 'type' => 'text', 'label' => 'Course Address', 'tab' => 'content', 'default' => '', 'placeholder' => 'my-course',
                                    'help' => 'Empty: the course this product page\'s product gives access to. Or type a course\'s address (Openly Courses → the course → Address).' ],
                            'open'         => [ 'type' => 'select', 'label' => 'Modules Open At Start', 'tab' => 'content', 'default' => 'first',
                                    'options' => [ 'first' => 'The first one', 'all' => 'All of them', 'none' => 'None' ] ],
                            'show_stats'   => [ 'type' => 'toggle', 'label' => 'Show Modules And Lessons Count', 'tab' => 'content', 'default' => true ],
                            'show_minutes' => [ 'type' => 'toggle', 'label' => 'Show Lesson Length', 'tab' => 'content', 'default' => true ],
                            'free_label'   => [ 'type' => 'text', 'label' => 'Free Preview Label', 'tab' => 'content', 'default' => '', 'placeholder' => 'Free preview' ],
                            'card'         => [ 'type' => 'toggle', 'label' => 'In a card', 'tab' => 'style', 'group' => 'Card', 'default' => false ],
                            'card_bg'      => [ 'type' => 'color', 'label' => 'Card Background', 'tab' => 'style', 'group' => 'Card', 'show_if' => [ 'card' => true ] ],
                            'line_color'   => [ 'type' => 'color', 'label' => 'Line Color', 'tab' => 'style' ],
                            'accent_color' => [ 'type' => 'color', 'label' => 'Accent Color', 'tab' => 'style', 'default' => 'global:secondary',
                                    'help' => 'The "Free preview" label and the Start learning button.' ],
                            'ts:title'  => [ 'type' => 'text_style', 'label' => 'Title', 'default_font' => 'headings' ],
                            'ts:module' => [ 'type' => 'text_style', 'label' => 'Module Names' ],
                            'ts:lesson' => [ 'type' => 'text_style', 'label' => 'Lessons' ],
                            'ts:meta'   => [ 'type' => 'text_style', 'label' => 'Count Line' ],
                    ],
            ],

            // Openly Bookings booking page parts (2026-12-03, design round). 'kinds' => [ 'bookings' ]: only a bookings
            // business's builder offers them (BlockPicker, the AI). Their live parts (services, hours, next free time,
            // staff, contact) come from the business in the booking app (aura src/components/blocks/bk/*).
            'bk_hero' => [
                    'label'    => 'Booking Page Opening',
                    'category' => 'booking',
                    'kinds'    => [ 'bookings' ],
                    'icon'     => 'event',
                    'summary'  => 'title',
                    'fields'   => [
                            'layout'   => [ 'type' => 'select', 'label' => 'Look', 'tab' => 'content', 'default' => 'split',
                                    'options' => [ 'split' => 'Words beside the picture', 'arch' => 'Picture above, words centred', 'cover' => 'Words over a full picture', 'plain' => 'Words only' ] ],
                            'size'     => [ 'type' => 'select', 'label' => 'Height', 'tab' => 'content', 'default' => 'tall',
                                    'options' => [ 'tall' => 'Tall', 'compact' => 'Compact (the booking form comes sooner)' ] ],
                            'eyebrow'  => [ 'type' => 'text', 'label' => 'Small Line Above', 'tab' => 'content', 'default' => '', 'placeholder' => 'Nails · Brows · Lashes' ],
                            'title'    => [ 'type' => 'text', 'label' => 'Title', 'tab' => 'content', 'default' => '', 'placeholder' => 'Empty: the business name' ],
                            'text'     => [ 'type' => 'textarea', 'label' => 'Text', 'tab' => 'content', 'default' => '' ],
                            'image'    => [ 'type' => 'image', 'label' => 'Picture', 'tab' => 'content',
                                    'help' => 'Empty: a calm colour area (only you see "Your photo here", in the editor).' ],
                            'show_open' => [ 'type' => 'toggle', 'label' => 'Show "Open now"', 'tab' => 'content', 'default' => true ],
                            'show_next' => [ 'type' => 'toggle', 'label' => 'Show the next free time', 'tab' => 'content', 'default' => true,
                                    'help' => 'Off: customers don\'t see when you\'re free until they pick a service.' ],
                            'button_text' => [ 'type' => 'text', 'label' => 'Book Button', 'tab' => 'content', 'default' => 'Book now', 'placeholder' => 'Book now' ],
                            'second'   => [ 'type' => 'select', 'label' => 'Second Button', 'tab' => 'content', 'default' => 'whatsapp',
                                    'options' => [ 'whatsapp' => 'WhatsApp (when the business has a number)', 'phone' => 'Call (when the business has a phone)', 'none' => 'None' ] ],
                            'second_text' => [ 'type' => 'text', 'label' => 'Second Button Text', 'tab' => 'content', 'default' => '', 'show_if' => [ 'second' => [ 'whatsapp', 'phone' ] ] ],
                            'tone'     => [ 'type' => 'color', 'label' => 'Colour Area', 'tab' => 'style', 'default' => 'global:secondary',
                                    'help' => 'The picture area\'s colour while there is no picture.' ],
                            'ts:title' => [ 'type' => 'text_style', 'label' => 'Title', 'default_font' => 'headings' ],
                            'ts:text'  => [ 'type' => 'text_style', 'label' => 'Text' ],
                    ],
            ],
            'bk_services' => [
                    'label'    => 'Services And Prices',
                    'category' => 'booking',
                    'kinds'    => [ 'bookings' ],
                    'icon'     => 'list',
                    'summary'  => 'title',
                    'fields'   => [
                            'title'     => [ 'type' => 'text', 'label' => 'Title', 'tab' => 'content', 'default' => 'Services and prices' ],
                            'show_groups' => [ 'type' => 'toggle', 'label' => 'Group buttons (when services have groups)', 'tab' => 'content', 'default' => true ],
                            'show_description' => [ 'type' => 'toggle', 'label' => 'Show the description', 'tab' => 'content', 'default' => true ],
                            'show_length' => [ 'type' => 'toggle', 'label' => 'Show how long it takes', 'tab' => 'content', 'default' => true ],
                            'show_deposit' => [ 'type' => 'toggle', 'label' => 'Show the deposit', 'tab' => 'content', 'default' => true ],
                            'show_pictures' => [ 'type' => 'toggle', 'label' => 'Picture area', 'tab' => 'content', 'default' => true ],
                            'button_text' => [ 'type' => 'text', 'label' => 'Choose Button', 'tab' => 'content', 'default' => 'Book', 'placeholder' => 'Book' ],
                            'columns'   => [ 'type' => 'select', 'label' => 'Columns On Computers', 'tab' => 'style', 'default' => '2', 'options' => [ '1' => 'One', '2' => 'Two' ] ],
                            'tone'      => [ 'type' => 'color', 'label' => 'Picture Area Colour', 'tab' => 'style', 'default' => 'global:secondary' ],
                            'card_bg'   => [ 'type' => 'color', 'label' => 'Card Background', 'tab' => 'style' ],
                            'ts:title'  => [ 'type' => 'text_style', 'label' => 'Title', 'default_font' => 'headings' ],
                            'ts:text'   => [ 'type' => 'text_style', 'label' => 'Text' ],
                    ],
            ],
            'bk_hours' => [
                    'label'    => 'Opening Hours',
                    'category' => 'booking',
                    'kinds'    => [ 'bookings' ],
                    'icon'     => 'clock',
                    'summary'  => 'title',
                    'fields'   => [
                            'title'     => [ 'type' => 'text', 'label' => 'Title', 'tab' => 'content', 'default' => 'Opening hours',
                                    'help' => 'The days and times come from Calendar → Hours.' ],
                            'show_today' => [ 'type' => 'toggle', 'label' => 'Mark today', 'tab' => 'content', 'default' => true ],
                            'card'      => [ 'type' => 'toggle', 'label' => 'In a card', 'tab' => 'style', 'default' => true ],
                            'card_bg'   => [ 'type' => 'color', 'label' => 'Card Background', 'tab' => 'style', 'show_if' => [ 'card' => true ] ],
                            'ts:title'  => [ 'type' => 'text_style', 'label' => 'Title', 'default_font' => 'headings' ],
                            'ts:text'   => [ 'type' => 'text_style', 'label' => 'Text' ],
                    ],
            ],
            'bk_location' => [
                    'label'    => 'Location And Contact',
                    'category' => 'booking',
                    'kinds'    => [ 'bookings' ],
                    'icon'     => 'place',
                    'summary'  => 'title',
                    'fields'   => [
                            'title'     => [ 'type' => 'text', 'label' => 'Title', 'tab' => 'content', 'default' => '',
                                    'help' => 'The address, phone and WhatsApp come from Settings → Business details.' ],
                            'note'      => [ 'type' => 'text', 'label' => 'How To Find Us', 'tab' => 'content', 'default' => '', 'placeholder' => 'Second floor · parking on the street' ],
                            'show_map'  => [ 'type' => 'toggle', 'label' => 'Map drawing', 'tab' => 'content', 'default' => true ],
                            'show_email' => [ 'type' => 'toggle', 'label' => 'Email button', 'tab' => 'content', 'default' => false ],
                            'instagram' => [ 'type' => 'url', 'label' => 'Instagram Link (optional)', 'tab' => 'content', 'default' => '', 'placeholder' => 'https://instagram.com/…' ],
                            'card'      => [ 'type' => 'toggle', 'label' => 'In a card', 'tab' => 'style', 'default' => true ],
                            'card_bg'   => [ 'type' => 'color', 'label' => 'Card Background', 'tab' => 'style', 'show_if' => [ 'card' => true ] ],
                            'ts:title'  => [ 'type' => 'text_style', 'label' => 'Title', 'default_font' => 'headings' ],
                            'ts:text'   => [ 'type' => 'text_style', 'label' => 'Text' ],
                    ],
            ],
            'bk_policy' => [
                    'label'    => 'Cancellation Policy',
                    'category' => 'booking',
                    'kinds'    => [ 'bookings' ],
                    'icon'     => 'policy',
                    'summary'  => 'title',
                    'fields'   => [
                            'title'     => [ 'type' => 'text', 'label' => 'Title', 'tab' => 'content', 'default' => 'Cancellations' ],
                            'show_rules' => [ 'type' => 'toggle', 'label' => 'Your booking rules', 'tab' => 'content', 'default' => true,
                                    'help' => 'Written from Calendar → Settings (how long before customers can cancel, refunds, missed bookings).' ],
                            'extra'     => [ 'type' => 'textarea', 'label' => 'Your Own Lines', 'tab' => 'content', 'default' => '', 'help' => 'One line for each point.' ],
                            'card'      => [ 'type' => 'toggle', 'label' => 'In a card', 'tab' => 'style', 'default' => true ],
                            'card_bg'   => [ 'type' => 'color', 'label' => 'Card Background', 'tab' => 'style', 'show_if' => [ 'card' => true ] ],
                            'ts:title'  => [ 'type' => 'text_style', 'label' => 'Title', 'default_font' => 'headings' ],
                            'ts:text'   => [ 'type' => 'text_style', 'label' => 'Text' ],
                    ],
            ],
            'bk_team' => [
                    'label'    => 'Team',
                    'category' => 'booking',
                    'kinds'    => [ 'bookings' ],
                    'icon'     => 'group',
                    'summary'  => 'title',
                    'fields'   => [
                            'title'     => [ 'type' => 'text', 'label' => 'Title', 'tab' => 'content', 'default' => 'Our team',
                                    'help' => 'The people come from Calendar → Staff (name, photo, a few words).' ],
                            'show_bio'  => [ 'type' => 'toggle', 'label' => 'Show their words', 'tab' => 'content', 'default' => true ],
                            'tone'      => [ 'type' => 'color', 'label' => 'Picture Area Colour', 'tab' => 'style', 'default' => 'global:secondary' ],
                            'card_bg'   => [ 'type' => 'color', 'label' => 'Card Background', 'tab' => 'style' ],
                            'ts:title'  => [ 'type' => 'text_style', 'label' => 'Title', 'default_font' => 'headings' ],
                            'ts:text'   => [ 'type' => 'text_style', 'label' => 'Text' ],
                    ],
            ],
            'bk_gallery' => [
                    'label'    => 'Photo Gallery',
                    'category' => 'booking',
                    'kinds'    => [ 'bookings' ],
                    'icon'     => 'collections',
                    'summary'  => 'title',
                    'fields'   => [
                            'title'     => [ 'type' => 'text', 'label' => 'Title', 'tab' => 'content', 'default' => '' ],
                            'images'    => [ 'type' => 'repeater', 'label' => 'Pictures', 'tab' => 'content', 'max_items' => 12, 'require' => 'image', 'title_field' => 'alt', 'item_label' => 'Picture', 'add_label' => '+ Add Picture',
                                    'fields' => [
                                            'image' => [ 'type' => 'image', 'label' => 'Picture' ],
                                            'alt'   => [ 'type' => 'text', 'label' => 'Alt Text' ],
                                    ],
                            ],
                            'places'    => [ 'type' => 'number', 'label' => 'Colour Areas While There Are No Pictures', 'tab' => 'content', 'min' => 0, 'max' => 8, 'default' => 5 ],
                            'link_text' => [ 'type' => 'text', 'label' => 'Link Text', 'tab' => 'content', 'default' => '' ],
                            'link_url'  => [ 'type' => 'url', 'label' => 'Link', 'tab' => 'content', 'default' => '', 'placeholder' => 'https://instagram.com/…' ],
                            'tone'      => [ 'type' => 'color', 'label' => 'Colour Area', 'tab' => 'style', 'default' => 'global:secondary' ],
                            'ts:title'  => [ 'type' => 'text_style', 'label' => 'Title', 'default_font' => 'headings' ],
                    ],
            ],
            'bk_book_bar' => [
                    'label'    => 'Book Bar',
                    'category' => 'booking',
                    'kinds'    => [ 'bookings' ],
                    'icon'     => 'touch_app',
                    'summary'  => 'button_text',
                    'fields'   => [
                            'button_text' => [ 'type' => 'text', 'label' => 'Button', 'tab' => 'content', 'default' => 'Book now', 'placeholder' => 'Book now',
                                    'help' => 'A bar that stays at the bottom of the screen on phones and goes to the booking form.' ],
                            'show_next' => [ 'type' => 'toggle', 'label' => 'Show the next free time', 'tab' => 'content', 'default' => true ],
                            'second'    => [ 'type' => 'select', 'label' => 'Small Button', 'tab' => 'content', 'default' => 'whatsapp',
                                    'options' => [ 'whatsapp' => 'WhatsApp (when the business has a number)', 'phone' => 'Call (when the business has a phone)', 'none' => 'None' ] ],
                            'where'     => [ 'type' => 'select', 'label' => 'Show On', 'tab' => 'content', 'default' => 'phones', 'options' => [ 'phones' => 'Phones only', 'all' => 'Every screen' ] ],
                    ],
            ],

            // Joining the business's news and offers by email (2026-12-10): the customer confirms from a link.
            'bk_news' => [
                    'label'    => 'News Sign-up',
                    'category' => 'booking',
                    'kinds'    => [ 'bookings' ],
                    'icon'     => 'mail',
                    'summary'  => 'title',
                    'fields'   => [
                            'title'     => [ 'type' => 'text', 'label' => 'Title', 'tab' => 'content', 'default' => 'Be the first to know',
                                    'help' => 'By email only: the customer gets a link to confirm. The sentence under the button is written for you, and it can\'t be changed.' ],
                            'text'      => [ 'type' => 'textarea', 'label' => 'Text', 'tab' => 'content', 'default' => '' ],
                            'button_bg' => [ 'type' => 'color', 'label' => 'Button Background', 'tab' => 'style' ],
                            'card'      => [ 'type' => 'toggle', 'label' => 'In a card', 'tab' => 'style', 'default' => true ],
                            'card_bg'   => [ 'type' => 'color', 'label' => 'Card Background', 'tab' => 'style', 'show_if' => [ 'card' => true ] ],
                            'ts:title'  => [ 'type' => 'text_style', 'label' => 'Title', 'default_font' => 'headings' ],
                            'ts:text'   => [ 'type' => 'text_style', 'label' => 'Text' ],
                    ],
            ],

            'social_links' => [
                    'label'    => 'Social Links',
                    'category' => 'trust',
                    'fields'   => [
                            'items' => [ 'type' => 'repeater', 'label' => 'Links', 'tab' => 'content', 'max_items' => 14,
                                    'require' => 'url', 'title_field' => 'network', 'item_label' => 'Link', 'add_label' => '+ Add Link',
                                    'fields' => [
                                            'network' => [ 'type' => 'select', 'label' => 'Network', 'options' => self::SOCIAL_NETWORKS, 'default' => 'instagram' ],
                                            'url'     => [ 'type' => 'text', 'label' => 'Profile Link / Number / Email',
                                                    'placeholder' => 'https://instagram.com/yourshop',
                                                    'help' => 'Email: just the address. Phone / WhatsApp: the number with country code.' ],
                                            'label'   => [ 'type' => 'text', 'label' => 'Label (optional)', 'placeholder' => 'Defaults to the network name' ],
                                    ],
                            ],
                            'display'   => [ 'type' => 'select', 'label' => 'Show', 'tab' => 'content', 'default' => 'icon',
                                    'options' => [ 'icon' => 'Icons only', 'icon_label' => 'Icons + labels' ] ],
                            'new_tab'   => [ 'type' => 'toggle', 'label' => 'Open links in a new tab', 'tab' => 'content', 'default' => true ],
                            'alignment' => [ 'type' => 'select', 'label' => 'Alignment', 'tab' => 'content', 'responsive' => true,
                                    'options' => self::ALIGN_OPTIONS, 'default' => 'default' ],

                            'shape'      => [ 'type' => 'select', 'label' => 'Icon Shape', 'tab' => 'style', 'group' => 'Icons', 'subgroup' => 'Shape', 'default' => 'circle',
                                    'options' => [ 'none' => 'No background', 'circle' => 'Circle', 'rounded' => 'Rounded square', 'square' => 'Square' ] ],
                            'icon_size'  => [ 'type' => 'length', 'label' => 'Icon Size', 'tab' => 'style', 'group' => 'Icons', 'subgroup' => 'Shape', 'responsive' => true, 'default' => '18px' ],
                            'gap'        => [ 'type' => 'length', 'label' => 'Space Between', 'tab' => 'style', 'group' => 'Icons', 'subgroup' => 'Shape', 'responsive' => true, 'placeholder' => '10px' ],
                            'color_mode' => [ 'type' => 'select', 'label' => 'Colors', 'tab' => 'style', 'group' => 'Icons', 'subgroup' => 'Colors', 'default' => 'custom',
                                    'options' => [ 'custom' => 'My colors (below)', 'brand' => 'Each network\'s brand color' ] ],
                            'icon_color' => [ 'type' => 'color', 'label' => 'Icon Color', 'tab' => 'style', 'group' => 'Icons', 'subgroup' => 'Colors', 'show_if' => [ 'color_mode' => 'custom' ] ],
                            'bg_color'   => [ 'type' => 'color', 'label' => 'Shape Color', 'tab' => 'style', 'group' => 'Icons', 'subgroup' => 'Colors', 'default' => 'global:secondary',
                                    'show_if' => [ 'color_mode' => 'custom' ] ],
                            'ts:label' => [ 'type' => 'text_style', 'label' => 'Labels', 'show_if' => [ 'display' => 'icon_label' ] ],
                    ],
            ],

            // `holds` 'drawer': with "Built from blocks", the drawer's sections are the
            // block's own `blocks` (Store builder → the widget → Edit the drawer).
            'menu_widget' => [
                    'label'    => 'Menu',
                    'category' => 'basic',
                    'holds'    => 'drawer',
                    'drawer'   => 'menu',
                    // New ones start with a drawer built from blocks (the dashboard adds the starting sections).
                    'start'    => [ 'data' => [ 'drawer_content' => 'blocks' ] ],
                    'fields'   => [
                            'menu_id' => [
                                    'type'    => 'menu',
                                    'label'   => 'Menu',
                                    'tab'     => 'content',
                                    'default' => '',
                                    'help'    => 'Choose which menu to display.',
                            ],
                            'layout' => [
                                    'type'        => 'select',
                                    'label'       => 'Layout',
                                    'tab'         => 'content',
                                    'responsive'  => true,
                                    'options'     => [
                                            'horizontal' => 'Horizontal (Navbar)',
                                            'vertical'   => 'Vertical (List)',
                                            'folding'    => 'Folding list (sub-items open on tap)',
                                    ],
                                    'default'     => 'horizontal',
                                    'help'        => 'Folding list: like the phone menu, for a drawer or a side column.',
                            ],
                            'alignment' => [
                                    'type'        => 'select',
                                    'label'       => 'Alignment',
                                    'tab'         => 'content',
                                    'responsive'  => true,
                                    'options'     => self::ALIGN_OPTIONS,
                                    'default'     => 'default',
                            ],
                            'gap' => [
                                    'type'        => 'length',
                                    'label'       => 'Space Between Links',
                                    'tab'         => 'content',
                                    'responsive'  => true,
                                    'placeholder' => '16px',
                            ],
                            'enable_mobile_menu' => [
                                    'type'    => 'toggle',
                                    'label'   => 'Enable Mobile Hamburger Button',
                                    'tab'     => 'content',
                                    'default' => true,
                            ],
                            'mobile_menu_breakpoint' => [
                                    'type'    => 'select',
                                    'label'   => 'Show Hamburger Under',
                                    'tab'     => 'content',
                                    'options' => [
                                            '991'    => 'Tablet & Mobile (under 992px)',
                                            '767'    => 'Mobile only (under 768px)',
                                            'custom' => 'Custom width',
                                            'none'   => 'Never (always show full menu)',
                                    ],
                                    'default' => '991',
                                    'show_if' => [ 'enable_mobile_menu' => true ],
                            ],
                            'mobile_menu_custom_breakpoint' => [
                                    'type'        => 'number',
                                    'label'       => 'Custom Breakpoint (px)',
                                    'tab'         => 'content',
                                    'min'         => 320,
                                    'max'         => 2400,
                                    'default'     => 990,
                                    'show_if'     => [ 'enable_mobile_menu' => true, 'mobile_menu_breakpoint' => 'custom' ],
                            ],
                            'icon'        => [ 'type' => 'icon', 'label' => 'Icon', 'tab' => 'content', 'icon_set' => 'menu', 'default' => 'menu', 'show_if' => [ 'enable_mobile_menu' => true ] ],
                            'custom_icon' => [ 'type' => 'image', 'label' => 'Your Icon', 'tab' => 'content', 'show_if' => [ 'icon' => 'custom' ] + [ 'enable_mobile_menu' => true ],
                                    'help' => 'A small square image or SVG. It keeps its own colors.' ],
                            'label'       => [ 'type' => 'text', 'label' => 'Text Next to the Icon', 'tab' => 'content', 'placeholder' => 'e.g. Menu', 'show_if' => [ 'enable_mobile_menu' => true ],
                                    'help' => 'Optional. Leave empty to show only the icon.' ],
                            'drawer_content' => [ 'type' => 'select', 'label' => 'Drawer Content', 'tab' => 'content', 'group' => 'Drawer', 'default' => 'standard', 'show_if' => [ 'enable_mobile_menu' => true ],
                                    'options' => self::DRAWER_CONTENT_OPTIONS, 'drawer_edit' => true,
                                    'help' => 'Built from blocks: tabs, menus, buttons, images… "Edit the drawer" opens it.' ],
                            'drawer_source' => [ 'type' => 'text', 'label' => 'Use the Drawer Of', 'tab' => 'content', 'group' => 'Drawer', 'default' => '', 'drawer_source' => true,
                                    'show_if' => [ 'enable_mobile_menu' => true, 'drawer_content' => 'same' ],
                                    'help' => 'Opens the same drawer as that widget: its content, title, width and colours. Handy for a desktop widget and a phone widget.' ],
                            'drawer_title' => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'text', 'label' => 'Drawer Title', 'tab' => 'content', 'group' => 'Drawer', 'default' => 'Menu', 'show_if' => [ 'enable_mobile_menu' => true ],
                                    'help' => 'Leave empty for no title.' ],
                            'drawer_width' => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'length', 'label' => 'Drawer Width', 'tab' => 'style', 'group' => 'Drawer', 'placeholder' => '300px', 'show_if' => [ 'enable_mobile_menu' => true ],
                                    'help' => 'Never wider than the screen.' ],
                            'drawer_bg'    => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'color', 'label' => 'Drawer Background', 'tab' => 'style', 'group' => 'Drawer', 'show_if' => [ 'enable_mobile_menu' => true ] ],
                            'drawer_text_color' => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'color', 'label' => 'Drawer Text Color', 'tab' => 'style', 'group' => 'Drawer', 'show_if' => [ 'enable_mobile_menu' => true ] ],
                            // The drawer's own look (aura: useDrawers.js drawerLook()). The title row fields are for a drawer built from blocks.
                            'drawer_padding' => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'sides', 'label' => 'Drawer Padding', 'tab' => 'style', 'group' => 'Drawer', 'show_if' => [ 'enable_mobile_menu' => true ],
                                    'help' => 'The space around the drawer\'s content. Leave every side empty for the usual space. Once one side is filled in, the empty sides are 0.' ],
                            'drawer_head_padding' => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'sides', 'label' => 'Title Row Padding', 'tab' => 'style', 'group' => 'Drawer', 'show_if' => [ 'enable_mobile_menu' => true, 'drawer_content' => 'blocks' ],
                                    'help' => 'The space around the title and the close button. Leave every side empty for the usual space.' ],
                            'ts:drawer_head' => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'text_style', 'label' => 'Drawer Title', 'default_font' => 'text', 'show_if' => [ 'enable_mobile_menu' => true, 'drawer_content' => 'blocks' ] ],
                            'drawer_close' => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'toggle', 'label' => 'Show the Close Button', 'tab' => 'style', 'group' => 'Drawer', 'default' => true, 'show_if' => [ 'enable_mobile_menu' => true, 'drawer_content' => 'blocks' ],
                                    'help' => 'Off: shoppers close the drawer by tapping outside it, swiping, or a button of yours ("Close the drawer it\'s in"). With no title either, the title row is gone.' ],
                            'drawer_close_size' => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'length', 'label' => 'Close Button Size', 'tab' => 'style', 'group' => 'Drawer', 'placeholder' => '24px', 'show_if' => [ 'enable_mobile_menu' => true, 'drawer_content' => 'blocks', 'drawer_close' => true ] ],
                            'drawer_close_color' => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'color', 'label' => 'Close Button Color', 'tab' => 'style', 'group' => 'Drawer', 'show_if' => [ 'enable_mobile_menu' => true, 'drawer_content' => 'blocks', 'drawer_close' => true ] ],
                            // owner, 2026-11-26: the close button's icon, place and box, and the title row's background, line and shadow.
                            'drawer_close_icon' => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'select', 'label' => 'Close Button Icon', 'tab' => 'style', 'group' => 'Drawer', 'default' => 'close', 'options' => [ 'close' => 'X', 'close_thin' => 'Thin X', 'close_circle' => 'X in a circle', 'back' => 'Arrow back' ], 'show_if' => [ 'enable_mobile_menu' => true, 'drawer_content' => 'blocks', 'drawer_close' => true ] ],
                            'drawer_close_side' => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'select', 'label' => 'Close Button Place', 'tab' => 'style', 'group' => 'Drawer', 'default' => 'end', 'options' => [ 'end' => 'After the title', 'start' => 'Before the title' ], 'show_if' => [ 'enable_mobile_menu' => true, 'drawer_content' => 'blocks', 'drawer_close' => true ] ],
                            'drawer_close_bg' => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'color', 'label' => 'Close Button Background', 'tab' => 'style', 'group' => 'Drawer', 'show_if' => [ 'enable_mobile_menu' => true, 'drawer_content' => 'blocks', 'drawer_close' => true ] ],
                            'drawer_close_pad' => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'length', 'label' => 'Close Button Padding', 'tab' => 'style', 'group' => 'Drawer', 'placeholder' => '0px', 'show_if' => [ 'enable_mobile_menu' => true, 'drawer_content' => 'blocks', 'drawer_close' => true ] ],
                            'drawer_close_radius' => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'length', 'label' => 'Close Button Corners', 'tab' => 'style', 'group' => 'Drawer', 'placeholder' => '50%', 'show_if' => [ 'enable_mobile_menu' => true, 'drawer_content' => 'blocks', 'drawer_close' => true ] ],
                            'drawer_head_bg' => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'color', 'label' => 'Title Row Background', 'tab' => 'style', 'group' => 'Drawer', 'help' => 'Empty: the drawer\'s background.', 'show_if' => [ 'enable_mobile_menu' => true, 'drawer_content' => 'blocks' ] ],
                            'drawer_head_line' => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'color', 'label' => 'Title Row Bottom Line', 'tab' => 'style', 'group' => 'Drawer', 'help' => 'Empty: no line.', 'show_if' => [ 'enable_mobile_menu' => true, 'drawer_content' => 'blocks' ] ],
                            'drawer_head_shadow' => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'select', 'label' => 'Title Row Shadow', 'tab' => 'style', 'group' => 'Drawer', 'default' => 'soft', 'options' => [ 'soft' => 'Soft', 'none' => 'None', 'strong' => 'Strong' ], 'show_if' => [ 'enable_mobile_menu' => true, 'drawer_content' => 'blocks' ] ],
                            'drawer_show_languages' => [ 'type' => 'toggle', 'label' => 'Show the language switcher in the drawer', 'tab' => 'content', 'group' => 'Drawer', 'default' => true, 'show_if' => [ 'enable_mobile_menu' => true, 'drawer_content' => 'standard' ] ],
                            'drawer_show_notifications' => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'toggle', 'label' => 'Offer push notifications in the drawer', 'tab' => 'content', 'group' => 'Drawer', 'default' => true, 'show_if' => [ 'enable_mobile_menu' => true ],
                                    'help' => 'The ready-made box. In a drawer built from blocks, a Push Notifications block takes its place (with its own look).' ],
                            'swipe'        => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'select', 'label' => 'Open by Swiping (Phones)', 'tab' => 'content', 'group' => 'Drawer', 'default' => 'auto',
                                    'options' => self::SWIPE_OPTIONS, 'show_if' => [ 'enable_mobile_menu' => true ], 'swipe' => true,
                                    'help' => 'Automatic: the menu from the start side of the screen (left in English, right in Hebrew), the cart and wishlist from the other side. One drawer per edge: the first in the header wins.' ],

                            /* Style tab */
                            'ts:link' => [
                                    'type'         => 'text_style',
                                    'label'        => 'Menu Links',
                                    'parts'        => [ 'font', 'size', 'weight', 'line_height', 'color' ],
                                    'default_font' => 'text',
                            ],
                            'icon_size'   => [ 'type' => 'length', 'label' => 'Icon Size', 'tab' => 'style', 'group' => 'Phone Button', 'responsive' => true, 'placeholder' => '24px', 'show_if' => [ 'enable_mobile_menu' => true ] ],
                            'icon_color'  => [ 'type' => 'color', 'label' => 'Icon Color', 'tab' => 'style', 'group' => 'Phone Button', 'show_if' => [ 'enable_mobile_menu' => true ] ],
                            'ts:label' => [ 'type' => 'text_style', 'label' => 'Phone Button Text', 'show_if' => [ 'enable_mobile_menu' => true ] ],
                            'link_hover_color' => [
                                    'type'    => 'color',
                                    'label'   => 'Link Hover Color',
                                    'tab'     => 'style',
                                    'group'   => 'Colors',
                                    'default' => 'global:primary',
                            ],
                            // The link of the page the visitor is on (empty: the link colour, underlined).
                            'active_link_color' => [ 'type' => 'color', 'label' => 'Current Page Link Color', 'tab' => 'style', 'group' => 'Colors' ],
                            'active_link_bg'    => [ 'type' => 'color', 'label' => 'Current Page Link Background', 'tab' => 'style', 'group' => 'Colors' ],
                            // Each link as a box (aura MenuWidget.vue): in the vertical and folding lists it fills the whole row.
                            'link_bg'       => [ 'type' => 'color', 'label' => 'Link Background', 'tab' => 'style', 'group' => 'Colors' ],
                            'link_hover_bg' => [ 'type' => 'color', 'label' => 'Link Hover Background', 'tab' => 'style', 'group' => 'Colors' ],
                            'link_padding'  => [ 'type' => 'sides', 'label' => 'Link Padding', 'tab' => 'style', 'group' => 'Links', 'responsive' => true,
                                    'help' => 'The space inside each link, around its text. In a vertical or folding list the link is the whole row.' ],
                            'link_radius'   => [ 'type' => 'length', 'label' => 'Link Corner Radius', 'tab' => 'style', 'group' => 'Links', 'placeholder' => '0px' ],
                            // The standard drawer's menu (Drawer Content: Standard): its own look, apart from the header's links.
                            'drawer_link_padding' => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'sides', 'label' => 'Link Padding', 'tab' => 'style', 'group' => 'Drawer Links', 'responsive' => true,
                                    'show_if' => [ 'enable_mobile_menu' => true, 'drawer_content' => 'standard' ],
                                    'help' => 'The space inside each menu row of the phone drawer.' ],
                            'drawer_link_bg'      => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'color', 'label' => 'Link Background', 'tab' => 'style', 'group' => 'Drawer Links', 'show_if' => [ 'enable_mobile_menu' => true, 'drawer_content' => 'standard' ] ],
                            'drawer_active_color' => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'color', 'label' => 'Current Page Link Color', 'tab' => 'style', 'group' => 'Drawer Links', 'show_if' => [ 'enable_mobile_menu' => true, 'drawer_content' => 'standard' ],
                                    'help' => 'Empty: the store\'s main colour.' ],
                            'drawer_active_bg'    => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'color', 'label' => 'Current Page Link Background', 'tab' => 'style', 'group' => 'Drawer Links', 'show_if' => [ 'enable_mobile_menu' => true, 'drawer_content' => 'standard' ],
                                    'help' => 'Empty: the store\'s second colour.' ],
                            'drawer_link_radius'  => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'length', 'label' => 'Link Corner Radius', 'tab' => 'style', 'group' => 'Drawer Links', 'placeholder' => '0px', 'show_if' => [ 'enable_mobile_menu' => true, 'drawer_content' => 'standard' ] ],
                            'dropdown_bg_color' => [
                                    'type'    => 'color',
                                    'label'   => 'Dropdown Background',
                                    'tab'     => 'style',
                                    'group'   => 'Colors',
                                    'show_if' => [ 'layout' => 'horizontal' ],
                            ],
                    ],
            ],
        // Push notifications (aura PushNotificationsBlock.vue): a box or a button that asks the shopper to turn
        // them on. Shows only where it can work (push set up, a browser that has it, not answered yet); the
        // Store builder preview always shows it. Replaces the menu drawer's own box in drawers built from blocks.
        'push_notifications' => [
            'label'    => 'Push Notifications',
            'category' => 'interactive',
            'icon'     => 'bell',
            'summary'  => 'title',
            'fields'   => [
                            'layout'      => [ 'type' => 'select', 'label' => 'Look', 'tab' => 'content', 'default' => 'card',
                                    'options' => [ 'card' => 'A box with text and a button', 'button' => 'Only a button' ] ],
                            'title'       => [ 'type' => 'text', 'label' => 'Title', 'tab' => 'content', 'placeholder' => 'Get notifications', 'show_if' => [ 'layout' => 'card' ],
                                    'help' => 'Empty: "Get notifications", in the store\'s language.' ],
                            'text'        => [ 'type' => 'textarea', 'label' => 'Text', 'tab' => 'content', 'placeholder' => 'New products, offers and updates on your orders.', 'show_if' => [ 'layout' => 'card' ],
                                    'help' => 'Empty: "New products, offers and updates on your orders." Leave it short.' ],
                            'button_label' => [ 'type' => 'text', 'label' => 'Button Text', 'tab' => 'content', 'placeholder' => 'Turn on' ],
                            'show_icon'   => [ 'type' => 'toggle', 'label' => 'Show a bell', 'tab' => 'content', 'default' => true ],
                            'card_bg'     => [ 'type' => 'color', 'label' => 'Background', 'tab' => 'style', 'group' => 'Box', 'show_if' => [ 'layout' => 'card' ],
                                    'help' => 'Empty: a light tint of the text colour, so it suits any background.' ],
                            'card_border' => [ 'type' => 'color', 'label' => 'Border Color', 'tab' => 'style', 'group' => 'Box', 'show_if' => [ 'layout' => 'card' ] ],
                            'card_radius' => [ 'type' => 'length', 'label' => 'Corner Radius', 'tab' => 'style', 'group' => 'Box', 'placeholder' => '12px', 'show_if' => [ 'layout' => 'card' ] ],
                            'card_padding' => [ 'type' => 'length', 'label' => 'Padding', 'tab' => 'style', 'group' => 'Box', 'placeholder' => '16px', 'show_if' => [ 'layout' => 'card' ] ],
                            'icon_color'  => [ 'type' => 'color', 'label' => 'Bell Color', 'tab' => 'style', 'group' => 'Box', 'show_if' => [ 'show_icon' => true ] ],
                            'ts:title'    => [ 'type' => 'text_style', 'label' => 'Title', 'default_font' => 'headings', 'show_if' => [ 'layout' => 'card' ] ],
                            'ts:text'     => [ 'type' => 'text_style', 'label' => 'Text', 'show_if' => [ 'layout' => 'card' ] ],
                            'button_style' => [ 'type' => 'select', 'label' => 'Button Style', 'tab' => 'style', 'group' => 'Button', 'default' => 'filled',
                                    'options' => [ 'filled' => 'Filled', 'outline' => 'Outline', 'text' => 'Text only' ] ],
                            'button_bg'   => [ 'type' => 'color', 'label' => 'Button Color', 'tab' => 'style', 'group' => 'Button',
                                    'help' => 'Empty: the store\'s second colour.' ],
                            'button_text' => [ 'type' => 'color', 'label' => 'Button Text Color', 'tab' => 'style', 'group' => 'Button',
                                    'help' => 'Empty: whatever reads on the button colour.' ],
                            'button_radius' => [ 'type' => 'length', 'label' => 'Button Corner Radius', 'tab' => 'style', 'group' => 'Button', 'placeholder' => '8px' ],
                            'button_full' => [ 'type' => 'toggle', 'label' => 'Full width button', 'tab' => 'style', 'group' => 'Button' ],
                            'ts:button'   => [ 'type' => 'text_style', 'label' => 'Button Text', 'default_font' => 'buttons', 'parts' => [ 'font', 'size', 'weight', 'spacing', 'case' ] ],
            ],
        ],
        'language_switcher' => [
            'label'    => 'Language Switcher',
            'category' => 'basic',
            'fields'   => [
                            'display'   => [ 'type' => 'select', 'label' => 'Show', 'tab' => 'content', 'default' => 'flag',
                                    'options' => [ 'flag' => 'Flag only', 'flag_name' => 'Flag and name', 'name' => 'Name only' ] ],
                            'flag_size' => [ 'type' => 'length', 'label' => 'Flag Width', 'tab' => 'style', 'group' => 'Size', 'responsive' => true, 'placeholder' => '22px',
                                    'show_if' => [ 'display' => [ 'flag', 'flag_name' ] ] ],
                            'gap'       => [ 'type' => 'length', 'label' => 'Space Between Languages', 'tab' => 'style', 'group' => 'Size', 'responsive' => true, 'placeholder' => '14px' ],
                            'ts:name'   => [ 'type' => 'text_style', 'label' => 'Language Names', 'show_if' => [ 'display' => [ 'flag_name', 'name' ] ] ],
            ],
        ],
        'mini_cart' => [
            'label'    => 'Mini Cart',
            'category' => 'basic',
            'holds'    => 'drawer',
            'drawer'   => 'cart',
            // New ones start with a drawer built from blocks (the dashboard adds the starting sections).
            'start'    => [ 'data' => [ 'drawer_content' => 'blocks' ] ],
            'fields'   => [
                            'icon'        => [ 'type' => 'icon', 'label' => 'Icon', 'tab' => 'content', 'icon_set' => 'cart', 'default' => 'cart' ],
                            'custom_icon' => [ 'type' => 'image', 'label' => 'Your Icon', 'tab' => 'content', 'show_if' => [ 'icon' => 'custom' ],
                                    'help' => 'A small square image or SVG. It keeps its own colors.' ],
                            'label'       => [ 'type' => 'text', 'label' => 'Text Next to the Icon', 'tab' => 'content', 'placeholder' => 'e.g. Cart',
                                    'help' => 'Optional. Leave empty to show only the icon.' ],
                            'show_total'      => [ 'type' => 'toggle', 'label' => 'Show the cart total', 'tab' => 'content' ],
                            'click_action'    => [ 'type' => 'select', 'label' => 'When Clicked', 'tab' => 'content', 'default' => 'drawer',
                                    'options' => [ 'drawer' => 'Open the cart drawer', 'page' => 'Go to the cart page' ] ],
                            'hide_when_empty' => [ 'type' => 'toggle', 'label' => 'Hide while the cart is empty', 'tab' => 'content' ],
                            // The button and its drawer, on the cart and checkout pages (they show the cart themselves).
                            'hide_on_cart_pages' => [ 'type' => 'toggle', 'label' => 'Hide on the cart and checkout pages', 'tab' => 'content' ],
                            'drawer_content' => [ 'type' => 'select', 'label' => 'Drawer Content', 'tab' => 'content', 'group' => 'Drawer', 'default' => 'standard', 'show_if' => [ 'click_action' => 'drawer' ],
                                    'options' => self::DRAWER_CONTENT_OPTIONS, 'drawer_edit' => true,
                                    'help' => 'Built from blocks: the cart items, a free shipping bar, suggestions, totals… "Edit the drawer" opens it.' ],
                            'drawer_source' => [ 'type' => 'text', 'label' => 'Use the Drawer Of', 'tab' => 'content', 'group' => 'Drawer', 'default' => '', 'drawer_source' => true,
                                    'show_if' => [ 'click_action' => 'drawer', 'drawer_content' => 'same' ],
                                    'help' => 'Opens the same drawer as that widget: its content, title, width and colours. Handy for a desktop widget and a phone widget.' ],
                            'drawer_title' => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'text', 'label' => 'Drawer Title', 'tab' => 'content', 'group' => 'Drawer', 'default' => 'Cart', 'show_if' => [ 'click_action' => 'drawer' ],
                                    'help' => 'Leave empty for no title.' ],
                            'drawer_width' => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'length', 'label' => 'Drawer Width', 'tab' => 'style', 'group' => 'Drawer', 'placeholder' => '300px', 'show_if' => [ 'click_action' => 'drawer' ],
                                    'help' => 'Never wider than the screen.' ],
                            'swipe'        => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'select', 'label' => 'Open by Swiping (Phones)', 'tab' => 'content', 'group' => 'Drawer', 'default' => 'auto',
                                    'options' => self::SWIPE_OPTIONS, 'show_if' => [ 'click_action' => 'drawer' ], 'swipe' => true,
                                    'help' => 'Automatic: the menu from the start side of the screen (left in English, right in Hebrew), the cart and wishlist from the other side. One drawer per edge: the first in the header wins.' ],
                            'drawer_bg'    => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'color', 'label' => 'Drawer Background', 'tab' => 'style', 'group' => 'Drawer', 'show_if' => [ 'click_action' => 'drawer' ] ],
                            'drawer_text_color' => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'color', 'label' => 'Drawer Text Color', 'tab' => 'style', 'group' => 'Drawer', 'show_if' => [ 'click_action' => 'drawer' ] ],
                            // The drawer's own look (aura: useDrawers.js drawerLook()). The title row fields are for a drawer built from blocks.
                            'drawer_padding' => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'sides', 'label' => 'Drawer Padding', 'tab' => 'style', 'group' => 'Drawer', 'show_if' => [ 'click_action' => 'drawer' ],
                                    'help' => 'The space around the drawer\'s content. Leave every side empty for the usual space. Once one side is filled in, the empty sides are 0.' ],
                            'drawer_head_padding' => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'sides', 'label' => 'Title Row Padding', 'tab' => 'style', 'group' => 'Drawer', 'show_if' => [ 'click_action' => 'drawer', 'drawer_content' => 'blocks' ],
                                    'help' => 'The space around the title and the close button. Leave every side empty for the usual space.' ],
                            'ts:drawer_head' => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'text_style', 'label' => 'Drawer Title', 'default_font' => 'text', 'show_if' => [ 'click_action' => 'drawer', 'drawer_content' => 'blocks' ] ],
                            'drawer_close' => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'toggle', 'label' => 'Show the Close Button', 'tab' => 'style', 'group' => 'Drawer', 'default' => true, 'show_if' => [ 'click_action' => 'drawer', 'drawer_content' => 'blocks' ],
                                    'help' => 'Off: shoppers close the drawer by tapping outside it, swiping, or a button of yours ("Close the drawer it\'s in"). With no title either, the title row is gone.' ],
                            'drawer_close_size' => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'length', 'label' => 'Close Button Size', 'tab' => 'style', 'group' => 'Drawer', 'placeholder' => '24px', 'show_if' => [ 'click_action' => 'drawer', 'drawer_content' => 'blocks', 'drawer_close' => true ] ],
                            'drawer_close_color' => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'color', 'label' => 'Close Button Color', 'tab' => 'style', 'group' => 'Drawer', 'show_if' => [ 'click_action' => 'drawer', 'drawer_content' => 'blocks', 'drawer_close' => true ] ],
                            // owner, 2026-11-26: the close button's icon, place and box, and the title row's background, line and shadow.
                            'drawer_close_icon' => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'select', 'label' => 'Close Button Icon', 'tab' => 'style', 'group' => 'Drawer', 'default' => 'close', 'options' => [ 'close' => 'X', 'close_thin' => 'Thin X', 'close_circle' => 'X in a circle', 'back' => 'Arrow back' ], 'show_if' => [ 'click_action' => 'drawer', 'drawer_content' => 'blocks', 'drawer_close' => true ] ],
                            'drawer_close_side' => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'select', 'label' => 'Close Button Place', 'tab' => 'style', 'group' => 'Drawer', 'default' => 'end', 'options' => [ 'end' => 'After the title', 'start' => 'Before the title' ], 'show_if' => [ 'click_action' => 'drawer', 'drawer_content' => 'blocks', 'drawer_close' => true ] ],
                            'drawer_close_bg' => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'color', 'label' => 'Close Button Background', 'tab' => 'style', 'group' => 'Drawer', 'show_if' => [ 'click_action' => 'drawer', 'drawer_content' => 'blocks', 'drawer_close' => true ] ],
                            'drawer_close_pad' => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'length', 'label' => 'Close Button Padding', 'tab' => 'style', 'group' => 'Drawer', 'placeholder' => '0px', 'show_if' => [ 'click_action' => 'drawer', 'drawer_content' => 'blocks', 'drawer_close' => true ] ],
                            'drawer_close_radius' => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'length', 'label' => 'Close Button Corners', 'tab' => 'style', 'group' => 'Drawer', 'placeholder' => '50%', 'show_if' => [ 'click_action' => 'drawer', 'drawer_content' => 'blocks', 'drawer_close' => true ] ],
                            'drawer_head_bg' => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'color', 'label' => 'Title Row Background', 'tab' => 'style', 'group' => 'Drawer', 'help' => 'Empty: the drawer\'s background.', 'show_if' => [ 'click_action' => 'drawer', 'drawer_content' => 'blocks' ] ],
                            'drawer_head_line' => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'color', 'label' => 'Title Row Bottom Line', 'tab' => 'style', 'group' => 'Drawer', 'help' => 'Empty: no line.', 'show_if' => [ 'click_action' => 'drawer', 'drawer_content' => 'blocks' ] ],
                            'drawer_head_shadow' => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'select', 'label' => 'Title Row Shadow', 'tab' => 'style', 'group' => 'Drawer', 'default' => 'soft', 'options' => [ 'soft' => 'Soft', 'none' => 'None', 'strong' => 'Strong' ], 'show_if' => [ 'click_action' => 'drawer', 'drawer_content' => 'blocks' ] ],
                            'icon_size'   => [ 'type' => 'length', 'label' => 'Icon Size', 'tab' => 'style', 'group' => 'Icon', 'responsive' => true, 'placeholder' => '24px' ],
                            'icon_color'  => [ 'type' => 'color', 'label' => 'Icon Color', 'tab' => 'style', 'group' => 'Icon' ],
                            'badge_position' => [ 'type' => 'select', 'label' => 'Count Position', 'tab' => 'style', 'group' => 'Count', 'default' => 'icon',
                                    'options' => [ 'icon' => 'On the icon (top corner)', 'beside' => 'Next to the icon' ] ],
                            'badge_bg'    => [ 'type' => 'color', 'label' => 'Count Background', 'tab' => 'style', 'group' => 'Count' ],
                            'badge_color' => [ 'type' => 'color', 'label' => 'Count Text Color', 'tab' => 'style', 'group' => 'Count' ],
                            'ts:label' => [ 'type' => 'text_style', 'label' => 'Text & Total' ],
            ],
        ],
        'search' => [
            'label'    => 'Search',
            'category' => 'basic',
            'fields'   => [
                            'display'     => [ 'type' => 'select', 'label' => 'Show as', 'tab' => 'content', 'default' => 'icon',
                                    'options' => [ 'icon' => 'An icon that opens a search box', 'field' => 'A search field' ] ],
                            'icon'        => [ 'type' => 'icon', 'label' => 'Icon', 'tab' => 'content', 'icon_set' => 'search', 'default' => 'search' ],
                            'custom_icon' => [ 'type' => 'image', 'label' => 'Your Icon', 'tab' => 'content', 'show_if' => [ 'icon' => 'custom' ],
                                    'help' => 'A small square image or SVG. It keeps its own colors.' ],
                            'label'       => [ 'type' => 'text', 'label' => 'Text Next to the Icon', 'tab' => 'content', 'placeholder' => 'e.g. Search',
                                    'show_if' => [ 'display' => 'icon' ], 'help' => 'Optional. Leave empty to show only the icon.' ],
                            'placeholder' => [ 'type' => 'text', 'label' => 'Text in the Empty Field', 'tab' => 'content', 'default' => 'Search…' ],
                            'show_products'   => [ 'type' => 'toggle', 'label' => 'Products', 'tab' => 'content', 'group' => 'Results while typing', 'default' => true ],
                            'show_categories' => [ 'type' => 'toggle', 'label' => 'Product categories', 'tab' => 'content', 'group' => 'Results while typing' ],
                            'show_posts'      => [ 'type' => 'toggle', 'label' => 'Blog posts', 'tab' => 'content', 'group' => 'Results while typing' ],
                            'max_results'     => [ 'type' => 'number', 'label' => 'How many of each', 'tab' => 'content', 'group' => 'Results while typing', 'default' => 5, 'min' => 1, 'max' => 10,
                                    'help' => 'Enter, or "See all results", opens the search page with the same kinds of results.' ],
                            'field_width' => [ 'type' => 'length', 'label' => 'Field Width', 'tab' => 'style', 'group' => 'Field', 'responsive' => true, 'placeholder' => '220px',
                                    'show_if' => [ 'display' => 'field' ] ],
                            'field_bg'    => [ 'type' => 'color', 'label' => 'Field Background', 'tab' => 'style', 'group' => 'Field' ],
                            'field_text'  => [ 'type' => 'color', 'label' => 'Field Text Color', 'tab' => 'style', 'group' => 'Field' ],
                            'field_border' => [ 'type' => 'color', 'label' => 'Field Border Color', 'tab' => 'style', 'group' => 'Field' ],
                            'field_radius' => [ 'type' => 'length', 'label' => 'Field Corner Radius', 'tab' => 'style', 'group' => 'Field', 'placeholder' => '99px' ],
                            'icon_size'   => [ 'type' => 'length', 'label' => 'Icon Size', 'tab' => 'style', 'group' => 'Icon', 'responsive' => true, 'placeholder' => '24px' ],
                            'icon_color'  => [ 'type' => 'color', 'label' => 'Icon Color', 'tab' => 'style', 'group' => 'Icon' ],
                            'panel_bg'    => [ 'type' => 'color', 'label' => 'Results Background', 'tab' => 'style', 'group' => 'Results' ],
                            'panel_text'  => [ 'type' => 'color', 'label' => 'Results Text Color', 'tab' => 'style', 'group' => 'Results' ],
                            'ts:label' => [ 'type' => 'text_style', 'label' => 'Text', 'show_if' => [ 'display' => 'icon' ] ],
            ],
        ],

        'mini_wishlist' => [
            'label'    => 'Mini Wishlist',
            'category' => 'basic',
            'holds'    => 'drawer',
            'drawer'   => 'wishlist',
            // New ones start with a drawer built from blocks (the dashboard adds the starting sections).
            'start'    => [ 'data' => [ 'drawer_content' => 'blocks' ] ],
            'fields'   => [
                            'icon'        => [ 'type' => 'icon', 'label' => 'Icon', 'tab' => 'content', 'icon_set' => 'wishlist', 'default' => 'heart_outline' ],
                            'custom_icon' => [ 'type' => 'image', 'label' => 'Your Icon', 'tab' => 'content', 'show_if' => [ 'icon' => 'custom' ],
                                    'help' => 'A small square image or SVG. It keeps its own colors.' ],
                            'label'       => [ 'type' => 'text', 'label' => 'Text Next to the Icon', 'tab' => 'content', 'placeholder' => 'e.g. Wishlist',
                                    'help' => 'Optional. Leave empty to show only the icon.' ],
                            'hide_when_empty' => [ 'type' => 'toggle', 'label' => 'Hide while the wishlist is empty', 'tab' => 'content' ],
                            'drawer_content' => [ 'type' => 'select', 'label' => 'Drawer Content', 'tab' => 'content', 'group' => 'Drawer', 'default' => 'standard',
                                    'options' => self::DRAWER_CONTENT_OPTIONS, 'drawer_edit' => true,
                                    'help' => 'Built from blocks: the wishlist, an "Add all to cart" button, suggestions… "Edit the drawer" opens it.' ],
                            'drawer_source' => [ 'type' => 'text', 'label' => 'Use the Drawer Of', 'tab' => 'content', 'group' => 'Drawer', 'default' => '', 'drawer_source' => true,
                                    'show_if' => [ 'drawer_content' => 'same' ],
                                    'help' => 'Opens the same drawer as that widget: its content, title, width and colours. Handy for a desktop widget and a phone widget.' ],
                            'drawer_title' => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'text', 'label' => 'Drawer Title', 'tab' => 'content', 'group' => 'Drawer', 'default' => 'Wishlist',
                                    'help' => 'Leave empty for no title.' ],
                            'drawer_width' => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'length', 'label' => 'Drawer Width', 'tab' => 'style', 'group' => 'Drawer', 'placeholder' => '300px',
                                    'help' => 'Never wider than the screen.' ],
                            'swipe'        => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'select', 'label' => 'Open by Swiping (Phones)', 'tab' => 'content', 'group' => 'Drawer', 'default' => 'none',
                                    'options' => self::SWIPE_OPTIONS, 'swipe' => true,
                                    'help' => 'Automatic: the menu from the start side of the screen (left in English, right in Hebrew), the cart and wishlist from the other side. One drawer per edge: the first in the header wins.' ],
                            'drawer_bg'    => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'color', 'label' => 'Drawer Background', 'tab' => 'style', 'group' => 'Drawer' ],
                            'drawer_text_color' => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'color', 'label' => 'Drawer Text Color', 'tab' => 'style', 'group' => 'Drawer' ],
                            // The drawer's own look (aura: useDrawers.js drawerLook()). The title row fields are for a drawer built from blocks.
                            'drawer_padding' => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'sides', 'label' => 'Drawer Padding', 'tab' => 'style', 'group' => 'Drawer',
                                    'help' => 'The space around the drawer\'s content. Leave every side empty for the usual space. Once one side is filled in, the empty sides are 0.' ],
                            'drawer_head_padding' => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'sides', 'label' => 'Title Row Padding', 'tab' => 'style', 'group' => 'Drawer', 'show_if' => [ 'drawer_content' => 'blocks' ],
                                    'help' => 'The space around the title and the close button. Leave every side empty for the usual space.' ],
                            'ts:drawer_head' => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'text_style', 'label' => 'Drawer Title', 'default_font' => 'text', 'show_if' => [ 'drawer_content' => 'blocks' ] ],
                            'drawer_close' => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'toggle', 'label' => 'Show the Close Button', 'tab' => 'style', 'group' => 'Drawer', 'default' => true, 'show_if' => [ 'drawer_content' => 'blocks' ],
                                    'help' => 'Off: shoppers close the drawer by tapping outside it, swiping, or a button of yours ("Close the drawer it\'s in"). With no title either, the title row is gone.' ],
                            'drawer_close_size' => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'length', 'label' => 'Close Button Size', 'tab' => 'style', 'group' => 'Drawer', 'placeholder' => '24px', 'show_if' => [ 'drawer_content' => 'blocks', 'drawer_close' => true ] ],
                            'drawer_close_color' => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'color', 'label' => 'Close Button Color', 'tab' => 'style', 'group' => 'Drawer', 'show_if' => [ 'drawer_content' => 'blocks', 'drawer_close' => true ] ],
                            // owner, 2026-11-26: the close button's icon, place and box, and the title row's background, line and shadow.
                            'drawer_close_icon' => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'select', 'label' => 'Close Button Icon', 'tab' => 'style', 'group' => 'Drawer', 'default' => 'close', 'options' => [ 'close' => 'X', 'close_thin' => 'Thin X', 'close_circle' => 'X in a circle', 'back' => 'Arrow back' ], 'show_if' => [ 'drawer_content' => 'blocks', 'drawer_close' => true ] ],
                            'drawer_close_side' => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'select', 'label' => 'Close Button Place', 'tab' => 'style', 'group' => 'Drawer', 'default' => 'end', 'options' => [ 'end' => 'After the title', 'start' => 'Before the title' ], 'show_if' => [ 'drawer_content' => 'blocks', 'drawer_close' => true ] ],
                            'drawer_close_bg' => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'color', 'label' => 'Close Button Background', 'tab' => 'style', 'group' => 'Drawer', 'show_if' => [ 'drawer_content' => 'blocks', 'drawer_close' => true ] ],
                            'drawer_close_pad' => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'length', 'label' => 'Close Button Padding', 'tab' => 'style', 'group' => 'Drawer', 'placeholder' => '0px', 'show_if' => [ 'drawer_content' => 'blocks', 'drawer_close' => true ] ],
                            'drawer_close_radius' => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'length', 'label' => 'Close Button Corners', 'tab' => 'style', 'group' => 'Drawer', 'placeholder' => '50%', 'show_if' => [ 'drawer_content' => 'blocks', 'drawer_close' => true ] ],
                            'drawer_head_bg' => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'color', 'label' => 'Title Row Background', 'tab' => 'style', 'group' => 'Drawer', 'help' => 'Empty: the drawer\'s background.', 'show_if' => [ 'drawer_content' => 'blocks' ] ],
                            'drawer_head_line' => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'color', 'label' => 'Title Row Bottom Line', 'tab' => 'style', 'group' => 'Drawer', 'help' => 'Empty: no line.', 'show_if' => [ 'drawer_content' => 'blocks' ] ],
                            'drawer_head_shadow' => [ 'hide_if' => [ 'drawer_content' => 'same' ], 'type' => 'select', 'label' => 'Title Row Shadow', 'tab' => 'style', 'group' => 'Drawer', 'default' => 'soft', 'options' => [ 'soft' => 'Soft', 'none' => 'None', 'strong' => 'Strong' ], 'show_if' => [ 'drawer_content' => 'blocks' ] ],
                            'icon_size'   => [ 'type' => 'length', 'label' => 'Icon Size', 'tab' => 'style', 'group' => 'Icon', 'responsive' => true, 'placeholder' => '24px' ],
                            'icon_color'  => [ 'type' => 'color', 'label' => 'Icon Color', 'tab' => 'style', 'group' => 'Icon' ],
                            'badge_position' => [ 'type' => 'select', 'label' => 'Count Position', 'tab' => 'style', 'group' => 'Count', 'default' => 'icon',
                                    'options' => [ 'icon' => 'On the icon (top corner)', 'beside' => 'Next to the icon' ] ],
                            'badge_bg'    => [ 'type' => 'color', 'label' => 'Count Background', 'tab' => 'style', 'group' => 'Count' ],
                            'badge_color' => [ 'type' => 'color', 'label' => 'Count Text Color', 'tab' => 'style', 'group' => 'Count' ],
                            'ts:label' => [ 'type' => 'text_style', 'label' => 'Text' ],
            ],
        ],

        // The header's account button: a menu of shortcuts for signed-in customers,
        // the sign-in page (or another page) for visitors.
        'account_widget' => [
            'label'    => 'Account',
            'category' => 'basic',
            'icon'     => 'person',
            'fields'   => [
                            'icon'        => [ 'type' => 'icon', 'label' => 'Icon', 'tab' => 'content', 'icon_set' => 'account', 'default' => 'person_outline' ],
                            'custom_icon' => [ 'type' => 'image', 'label' => 'Your Icon', 'tab' => 'content', 'show_if' => [ 'icon' => 'custom' ],
                                    'help' => 'A small square image or SVG. It keeps its own colors.' ],
                            'label'       => [ 'type' => 'text', 'label' => 'Text Next to the Icon', 'tab' => 'content', 'placeholder' => 'e.g. Sign in',
                                    'help' => 'Optional, for visitors. Leave empty to show only the icon.' ],
                            'signed_in_look' => [ 'type' => 'select', 'label' => 'For Signed-in Customers', 'tab' => 'content', 'default' => 'icon',
                                    'options' => [ 'icon' => 'The icon (and the text)', 'initials' => 'Their initials in a circle', 'name' => 'The icon and their first name' ] ],
                            'guest_url'   => [ 'type' => 'url', 'label' => 'Visitors Go To', 'tab' => 'content', 'group' => 'When Clicked', 'placeholder' => '/my-account',
                                    'help' => 'Empty: the My account page, where they sign in. Or choose a popup, like a Sign in popup (Store builder → Popups).' ],
                            'show_menu'   => [ 'type' => 'toggle', 'label' => 'Customers get a menu', 'tab' => 'content', 'group' => 'When Clicked', 'default' => true,
                                    'help' => 'Off: the button opens My account.' ],
                            'menu_account' => [ 'type' => 'toggle', 'label' => 'My account', 'tab' => 'content', 'group' => 'Menu', 'default' => true, 'show_if' => [ 'show_menu' => true ] ],
                            'menu_orders'  => [ 'type' => 'toggle', 'label' => 'My Orders', 'tab' => 'content', 'group' => 'Menu', 'default' => true, 'show_if' => [ 'show_menu' => true ] ],
                            'menu_details' => [ 'type' => 'toggle', 'label' => 'Account Details', 'tab' => 'content', 'group' => 'Menu', 'default' => true, 'show_if' => [ 'show_menu' => true ] ],
                            'menu_logout'  => [ 'type' => 'toggle', 'label' => 'Sign out', 'tab' => 'content', 'group' => 'Menu', 'default' => true, 'show_if' => [ 'show_menu' => true ] ],
                            'show_greeting' => [ 'type' => 'toggle', 'label' => 'Show "Hello, name" at the top', 'tab' => 'content', 'group' => 'Menu', 'default' => true, 'show_if' => [ 'show_menu' => true ] ],
                            'icon_size'   => [ 'type' => 'length', 'label' => 'Icon Size', 'tab' => 'style', 'group' => 'Icon', 'responsive' => true, 'placeholder' => '24px' ],
                            'icon_color'  => [ 'type' => 'color', 'label' => 'Icon Color', 'tab' => 'style', 'group' => 'Icon' ],
                            'initials_bg'    => [ 'type' => 'color', 'label' => 'Initials Background', 'tab' => 'style', 'group' => 'Icon', 'show_if' => [ 'signed_in_look' => 'initials' ] ],
                            'initials_color' => [ 'type' => 'color', 'label' => 'Initials Color', 'tab' => 'style', 'group' => 'Icon', 'show_if' => [ 'signed_in_look' => 'initials' ] ],
                            'menu_bg'     => [ 'type' => 'color', 'label' => 'Menu Background', 'tab' => 'style', 'group' => 'Menu', 'show_if' => [ 'show_menu' => true ] ],
                            'menu_text'   => [ 'type' => 'color', 'label' => 'Menu Text Color', 'tab' => 'style', 'group' => 'Menu', 'show_if' => [ 'show_menu' => true ] ],
                            'menu_radius' => [ 'type' => 'length', 'label' => 'Menu Corner Radius', 'tab' => 'style', 'group' => 'Menu', 'placeholder' => '8px', 'show_if' => [ 'show_menu' => true ] ],
                            'ts:label' => [ 'type' => 'text_style', 'label' => 'Text' ],
                            'ts:item'  => [ 'type' => 'text_style', 'label' => 'Menu Links', 'show_if' => [ 'show_menu' => true ] ],
            ],
        ],
    ];

    /**
     * Location slots shared by any WooCommerce archive-style page (Shop and
     * Category), since they render the exact same frontend layout.
     */
    const ARCHIVE_SECTION_LOCATIONS = [
            'before_breadcrumbs'   => 'Before Breadcrumbs',
            'after_breadcrumbs'    => 'After Breadcrumbs',
            'before_filters'       => 'Before Filters',
            'before_products_grid' => 'Before Products Grid',
            'after_products_grid'  => 'After Products Grid',
            'after_pagination'     => 'After Pagination',
    ];

    /** Single Product page hook slots (mirrors WooCommerce's own hook names). */
    const PRODUCT_SECTION_LOCATIONS = [
            'before_breadcrumbs'      => 'Before Breadcrumbs',
            'after_breadcrumbs'       => 'After Breadcrumbs',
            'before_product_images'   => 'Before Product Images',
            'after_product_images'    => 'After Product Images',
            'before_add_to_cart_form' => 'Before Add to Cart Form',
            'after_add_to_cart_form'  => 'After Add to Cart Form',
            'after_product_summary'   => 'After Product Summary',
            'before_related_products' => 'Before Related Products',
            'after_related_products'  => 'After Related Products',
    ];

    /** Cart page slots. */
    const CART_SECTION_LOCATIONS = [
            'before_cart'        => 'Before Cart',
            'before_cart_items'  => 'Before Cart Items',
            'after_cart_items'   => 'After Cart Items',
            'before_cart_totals' => 'Before Cart Totals',
            'after_cart_totals'  => 'After Cart Totals',
            'after_cart'         => 'After Cart',
    ];

    /** Checkout page slots. */
    const CHECKOUT_SECTION_LOCATIONS = [
            'before_checkout'         => 'Before Checkout',
            'before_customer_details' => 'Before Customer Details',
            'after_customer_details'  => 'After Customer Details',
            'before_order_review'     => 'Before Order Summary',
            'before_place_order'      => 'Before Place Order',
            'after_checkout'          => 'After Checkout',
    ];

    /**
     * The shop pages' old slots: only read when converting an older page into a
     * template (trait-sb-shop-templates.php). 'home'
     * is deliberately absent — its sections are a single flat, order-only list.
     */
    const PAGE_SECTION_LOCATIONS = [
            'shop'     => self::ARCHIVE_SECTION_LOCATIONS,
            'category' => self::ARCHIVE_SECTION_LOCATIONS,
            'product'  => self::PRODUCT_SECTION_LOCATIONS,
            'cart'     => self::CART_SECTION_LOCATIONS,
            'checkout' => self::CHECKOUT_SECTION_LOCATIONS,
    ];

    /**
     * Template pages: built entirely from sections (like the homepage), with
     * dynamic blocks for what the page shows ("Post title", "Posts grid"…).
     */
    const TEMPLATE_PAGES = [ 'blog', 'blog_post', 'blog_author', 'blog_authors', 'shop', 'category', 'product', 'cart', 'checkout', 'account', 'booking', 'thank_you' ];

    /** Shown in the Store builder only while author profiles are on (Qwoo_Blog_Authors). */
    const AUTHOR_TEMPLATE_PAGES = [ 'blog_author', 'blog_authors' ];

    /**
     * The shop pages, block-built since the slots (PAGE_SECTION_LOCATIONS) were
     * replaced: their published config says `template: 1` (trait-sb-shop-templates.php).
     */
    const SHOP_TEMPLATE_PAGES = [ 'shop', 'category', 'product', 'cart', 'checkout', 'account', 'booking', 'thank_you' ];

    /** Shown in the Store builder only while Appointments is on (Qwoo_Appointments::active()). */
    const BOOKING_TEMPLATE_PAGES = [ 'booking' ];

    /**
     * Pages that can have extra layouts, each used where its conditions
     * match (the first match wins; otherwise the page's default layout):
     * page => the condition kinds it takes.
     */
    const LAYOUT_PAGES = [
            'product'   => [ 'products', 'categories' ],
            // Product archives: the All products page and every category page are one page (`shop`);
            // archive = [ 'main' (the All products page), 'categories' (every category page) ].
            // The category page's own layouts moved here (merge_archive_layouts()).
            'shop'      => [ 'archive', 'categories' ],
            'blog'      => [ 'blog_categories' ],
            'blog_post' => [ 'blog_categories' ],
            // The booking page: a layout for chosen services or staff (the booking's service_id / staff_id).
            'booking'   => [ 'services', 'staff' ],
            // Header and footer templates: the main one, plus others shown on chosen pages.
            'header'    => [ 'targets' ],
            'footer'    => [ 'targets' ],
    ];
    const MAX_LAYOUTS = 20;

    /**
     * Where a header or footer template can show (conditions.targets): these
     * kinds of pages, or one of the owner's pages by id (pg_…). 'pages' = all
     * the owner's pages except the homepage.
     */
    const CHROME_TARGETS = [ 'home', 'pages', 'shop', 'category', 'product', 'cart', 'checkout', 'blog', 'blog_post', 'search', 'account' ];

    /** Max container depth (top-level section = 1). */
    const MAX_NESTING_DEPTH = 6;

    /** Max top-level sections per page / blocks per container (sanity caps). */
    const MAX_SECTIONS = 60;
    const MAX_BLOCKS   = 40;

    /** Saved versions of the builder (one per Save that changed something) and section templates. */
    const REVISIONS_OPTION = 'shop_builder_revisions';
    const MAX_REVISIONS    = 20;
    const REVISION_PREFIX  = 'shop_builder_rev_';
    const TEMPLATES_OPTION = 'shop_builder_templates';
    const MAX_TEMPLATES    = 50;

    /** Inline-only HTML for short rich-text fields (headings, hero title, footer). */
    const RICH_TEXT_ALLOWED_TAGS = [
            // data-c / data-g / data-ga: coloured and gradient words (text_colors()); data-copy …: codes to copy (copy_codes()).
            'span'   => [ 'class' => [], 'style' => [], 'data-copy' => [], 'data-look' => [], 'data-end' => [], 'data-ends' => [], 'data-ok' => [], 'data-c' => [], 'data-g' => [], 'data-ga' => [] ],
            'strong' => [],
            'em'     => [],
            'b'      => [],
            'i'      => [],
            'u'      => [],
            'br'     => [],
    ];

    /** HTML allowed in the Text block's editor: paragraphs, lists and links. */
    const HTML_ALLOWED_TAGS = [
            'p'      => [ 'style' => [] ],
            'br'     => [],
            'span'   => [ 'style' => [], 'data-copy' => [], 'data-look' => [], 'data-end' => [], 'data-ends' => [], 'data-ok' => [], 'data-c' => [], 'data-g' => [], 'data-ga' => [] ],
            'strong' => [],
            'em'     => [],
            'b'      => [],
            'i'      => [],
            'u'      => [],
            's'      => [],
            'del'    => [],
            'a'      => [ 'href' => [], 'target' => [], 'rel' => [], 'title' => [] ],
            'ul'     => [],
            'ol'     => [],
            'li'     => [],
            'blockquote' => [],
            'h2'     => [], 'h3' => [], 'h4' => [], 'h5' => [], 'h6' => [],
            'hr'     => [],
    ];

    const CONTACT_METHOD_TYPES = [ 'whatsapp', 'phone', 'email', 'telegram', 'custom' ];

    /**
     * The parts of a text style ('ts:{prefix}' => [ 'type' => 'text_style' … ] in
     * BLOCK_SCHEMA). Each becomes a plain field, '{prefix}_{part}' unless the
     * entry's `keys` names an older field ('size' => 'question_size').
     */
    const TEXT_STYLE_PARTS = [
            'font'        => [ 'type' => 'font', 'label' => 'Font', 'subgroup' => 'Font' ],
            'size'        => [ 'type' => 'length', 'label' => 'Size', 'subgroup' => 'Size', 'responsive' => true, 'placeholder' => 'e.g. 18px' ],
            'weight'      => [ 'type' => 'select', 'label' => 'Weight', 'subgroup' => 'Font', 'options' => self::FONT_WEIGHT_OPTIONS, 'default' => '' ],
            'line_height' => [ 'type' => 'length', 'label' => 'Line Height', 'subgroup' => 'Size', 'responsive' => true, 'unitless' => true, 'placeholder' => 'e.g. 1.6' ],
            'color'       => [ 'type' => 'color', 'label' => 'Color', 'subgroup' => 'Color' ],
            'spacing'     => [ 'type' => 'length', 'label' => 'Letter Spacing', 'subgroup' => 'Size', 'responsive' => true, 'allow_negative' => true, 'placeholder' => 'e.g. 0.1em or 2px' ],
            'case'        => [ 'type' => 'select', 'label' => 'Letter Case', 'subgroup' => 'Font', 'default' => '',
                    'options' => [ '' => 'As typed', 'uppercase' => 'UPPERCASE', 'lowercase' => 'lowercase', 'capitalize' => 'Capitalize Words' ] ],
    ];
    /**
     * Gradient Text on every text style that has a Color (owner, 2026-12-14: "every block with text"): the same
     * fields the Heading block got on 2026-11-30, named {gradient}, {gradient}_from … ({gradient} = "{prefix}_gradient"
     * or keys['gradient']). A text style drawn inside a field or a dropdown says 'gradient' => false.
     */
    const TEXT_GRADIENT_PARTS = [
            ''          => [ 'type' => 'toggle', 'label' => 'Gradient Text', 'subgroup' => 'Gradient' ],
            '_from'     => [ 'type' => 'color', 'label' => 'Gradient Start', 'subgroup' => 'Gradient' ],
            '_mid'      => [ 'type' => 'color', 'label' => 'Gradient Middle (optional)', 'subgroup' => 'Gradient' ],
            '_to'       => [ 'type' => 'color', 'label' => 'Gradient End', 'subgroup' => 'Gradient' ],
            '_angle'    => [ 'type' => 'number', 'label' => 'Gradient Angle (°)', 'subgroup' => 'Gradient', 'min' => 0, 'max' => 360, 'default' => 90 ],
            '_fallback' => [ 'type' => 'color', 'label' => 'Fallback Color (older browsers)', 'subgroup' => 'Gradient',
                    'help' => 'Shown where a browser can\'t draw gradient text, and in the accessibility tool\'s high contrast. Empty: the start color.' ],
    ];
    /** The parts a text style gets when it doesn't list its own. */
    const TEXT_STYLE_DEFAULT_PARTS = [ 'font', 'size', 'weight', 'line_height', 'color', 'spacing', 'case' ];

    private static $block_schema = null;

    /** Carousel fields that choose which products: Related Products finds its own. */
    const RELATED_SKIP_FIELDS = [ 'source', 'slides', 'images', 'query_type', 'category_ids', 'slide_category_ids', 'tag_ids', 'product_ids',
            'limit', 'hide_out_of_stock', 'exclude_current', 'card_template', 'category_card_template' ];
    /** Carousel fields that also shape the grid. */
    const RELATED_SHARED_FIELDS = [ 'items_per_view', 'gap' ];

    /**
     * Related Products (product page): its own fields, then every Carousel
     * option that applies to products (so a new carousel option comes along by
     * itself), shown when "Show As" is Carousel. Items Per Slide and the gap
     * also set the grid.
     */
    private static function related_fields( array $own, array $carousel ) {
        $fields = [
                'title'      => $own['title'],
                'show_title' => [ 'type' => 'toggle', 'label' => 'Show the heading', 'tab' => 'content', 'default' => true ],
                'title_align' => [ 'type' => 'select', 'label' => 'Heading Alignment', 'tab' => 'style', 'group' => 'Heading', 'responsive' => true, 'default' => 'center',
                        'options' => self::ALIGN_OPTIONS, 'show_if' => [ 'show_title' => true ] ],
                'ts:title'   => [ 'type' => 'text_style', 'label' => 'Heading', 'default_font' => 'headings', 'show_if' => [ 'show_title' => true ] ],
                'display'    => [ 'type' => 'select', 'label' => 'Show As', 'tab' => 'content', 'default' => 'carousel',
                        'options' => [ 'carousel' => 'Carousel', 'grid' => 'Grid' ] ],
                'limit'      => [ 'type' => 'number', 'label' => 'Number of Products', 'tab' => 'content', 'min' => 1, 'max' => 24, 'default' => 8 ],
                'hide_out_of_stock' => [ 'type' => 'toggle', 'label' => 'Hide out-of-stock products', 'tab' => 'content' ],
                'card_template' => $own['card_template'],
        ];
        foreach ( $carousel as $key => $spec ) {
            if ( in_array( $key, self::RELATED_SKIP_FIELDS, true ) || strpos( $key, 'ts:' ) === 0 ) continue;
            $show = $spec['show_if'] ?? [];
            if ( isset( $show['source'] ) ) {
                if ( ! in_array( 'products', (array) $show['source'], true ) ) continue;
                unset( $show['source'] );
            }
            if ( $key === 'items_per_view' ) $spec['label'] = 'Products Per Row / Slide';
            if ( ! in_array( $key, self::RELATED_SHARED_FIELDS, true ) ) $show['display'] = 'carousel';
            if ( $show ) $spec['show_if'] = $show; else unset( $spec['show_if'] );
            $fields[ $key ] = $spec;
        }
        return $fields;
    }

    /**
     * BLOCK_SCHEMA with every text style turned into its fields (Font, Size,
     * Weight, Line Height, Color), grouped under the text's name on the Style
     * tab. Everything that reads block fields goes through this.
     */
    public static function block_schema() {
        if ( self::$block_schema !== null ) return self::$block_schema;
        $schema = self::BLOCK_SCHEMA;
        if ( isset( $schema['product_related'], $schema['carousel'] ) ) {
            $schema['product_related']['fields'] = self::related_fields( $schema['product_related']['fields'], $schema['carousel']['fields'] );
        }
        foreach ( $schema as &$block ) {
            $fields = [];
            foreach ( (array) ( $block['fields'] ?? [] ) as $key => $spec ) {
                if ( ( $spec['type'] ?? '' ) !== 'text_style' ) {
                    $fields[ $key ] = $spec;
                    continue;
                }
                $prefix = substr( $key, 3 );
                foreach ( $spec['parts'] ?? self::TEXT_STYLE_DEFAULT_PARTS as $part ) {
                    $field = self::TEXT_STYLE_PARTS[ $part ] + [ 'tab' => 'style', 'group' => $spec['label'] ];
                    $field['group'] = $spec['label'];
                    // The dashboard folds a text's settings under its name.
                    $field['text_style'] = $prefix;
                    if ( $part === 'font' ) $field['default_font'] = $spec['default_font'] ?? 'text';
                    if ( isset( $spec['defaults'][ $part ] ) ) $field['default'] = $spec['defaults'][ $part ];
                    if ( isset( $spec['placeholders'][ $part ] ) ) $field['placeholder'] = $spec['placeholders'][ $part ];
                    if ( isset( $spec['show_if'] ) ) $field['show_if'] = $spec['show_if'];
                    if ( isset( $spec['hide_if'] ) ) $field['hide_if'] = $spec['hide_if'];
                    $name = $spec['keys'][ $part ] ?? "{$prefix}_{$part}";
                    // A part never replaces a field of its own name (give it another in `keys`).
                    if ( isset( $block['fields'][ $name ] ) || isset( $fields[ $name ] ) ) {
                        error_log( "Qwoo: text style {$key} would replace the field {$name}; skipped." );
                        continue;
                    }
                    $fields[ $name ] = $field;
                }
                $parts = $spec['parts'] ?? self::TEXT_STYLE_DEFAULT_PARTS;
                if ( in_array( 'color', $parts, true ) && ( $spec['gradient'] ?? true ) !== false ) {
                    $base = $spec['keys']['gradient'] ?? "{$prefix}_gradient";
                    foreach ( self::TEXT_GRADIENT_PARTS as $suffix => $part ) {
                        $name = $base . $suffix;
                        // The Heading and Text blocks define these fields themselves.
                        if ( isset( $block['fields'][ $name ] ) || isset( $fields[ $name ] ) ) continue;
                        $field = $part + [ 'tab' => 'style', 'group' => $spec['label'], 'text_style' => $prefix ];
                        $show  = (array) ( $spec['show_if'] ?? [] );
                        if ( $suffix !== '' ) $show[ $base ] = true;
                        if ( $show ) $field['show_if'] = $show;
                        if ( isset( $spec['hide_if'] ) ) $field['hide_if'] = $spec['hide_if'];
                        $fields[ $name ] = $field;
                    }
                }
            }
            $block['fields'] = $fields;
        }
        unset( $block );
        return self::$block_schema = $schema;
    }

    /** Returns the schema entry (label + fields) for a block type, or null. */
    public static function get_type_schema( $type ) {
        return self::block_schema()[ $type ] ?? null;
    }

    /**
     * Whether a block (not a section) keeps inner sections in its own `blocks`:
     * the Tabs block (one per tab) and the header widgets' drawers. Every walker
     * that goes into a section's blocks goes into these too.
     */
    public static function holds_blocks( $type ) {
        return $type !== 'section' && ! empty( self::get_type_schema( (string) $type )['holds'] );
    }

    /**
     * Whether a holding block's inner sections are in use (published): a Tabs
     * block with "Blocks" content, a drawer "Built from blocks". They're kept while
     * off, so switching back loses nothing.
     */
    public static function held_blocks_used( $type, array $data ) {
        $holds = (string) ( self::get_type_schema( (string) $type )['holds'] ?? '' );
        if ( $holds === 'tabs' ) return ( $data['content_type'] ?? 'text' ) === 'blocks';
        if ( $holds === 'drawer' ) return ( $data['drawer_content'] ?? 'standard' ) === 'blocks';
        if ( $holds === 'steps' ) return true;
        return false;
    }
}
