<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * The emails a store sends by itself (dashboard → Emails): on or off, who gets
 * them, the subject, and the design. WooCommerce still decides when each one
 * goes out; this only changes what it sends.
 *
 *   qwoo_store_emails = { id: { on?, to?: [], copy?: [], subject?, preheader?, design? } }
 *   qwoo_email_style  = { logo, title, button, bg, font, footer }
 *
 * An email without its own design uses a ready-made one in the store style. If
 * making a design ever fails, WooCommerce's own template goes out instead: an
 * order email always reaches the customer.
 */
class Qwoo_Store_Emails {

    const OPTION = 'qwoo_store_emails';
    const STYLE  = 'qwoo_email_style';
    const REPLY  = 'qwoo_email_reply_to';
    const MAX_TO = 10;

    /** The HTML waiting for store-email-template.php and for the send. */
    public static $rendered = '';
    private static $final   = null;

    /** kind: what the email is about, which decides its blocks, details and button targets. */
    /** The kinds of email a website has too; the rest are about products, orders and what's sold. */
    const WEBSITE_KINDS = [ 'booking', 'care' ];

    public static function catalog(): array {
        $all = [
            'customer_processing_order' => [ 'name' => 'Order confirmation', 'when' => 'When a payment goes through', 'group' => 'customer', 'kind' => 'order', 'wc' => true ],
            'customer_on_hold_order'    => [ 'name' => 'Order on hold', 'when' => 'When an order waits for payment, like a bank transfer', 'group' => 'customer', 'kind' => 'order', 'wc' => true ],
            'customer_completed_order'  => [ 'name' => 'Order completed', 'when' => 'When you mark an order as completed', 'group' => 'customer', 'kind' => 'order', 'wc' => true ],
            'customer_refunded_order'   => [ 'name' => 'Order refunded', 'when' => 'When you refund an order, fully or partly', 'group' => 'customer', 'kind' => 'order', 'wc' => true ],
            'customer_cancelled_order'  => [ 'name' => 'Order cancelled', 'when' => 'When an order is cancelled', 'group' => 'customer', 'kind' => 'order', 'wc' => true ],
            'customer_failed_order'     => [ 'name' => 'Payment failed', 'when' => 'When a customer\'s payment fails', 'group' => 'customer', 'kind' => 'order', 'wc' => true ],
            'customer_note'             => [ 'name' => 'Note from you', 'when' => 'When you add a note for the customer on an order', 'group' => 'customer', 'kind' => 'order', 'wc' => true ],
            'customer_invoice'          => [ 'name' => 'Order details', 'when' => 'When you send it yourself from an order', 'group' => 'customer', 'kind' => 'order', 'wc' => true ],
            'customer_new_account'      => [ 'name' => 'New account', 'when' => 'When someone creates an account', 'group' => 'customer', 'kind' => 'account', 'wc' => true ],
            'customer_reset_password'   => [ 'name' => 'Password reset', 'when' => 'When someone asks for a new password', 'group' => 'customer', 'kind' => 'account', 'wc' => true, 'lock' => true ],
            'back_in_stock'             => [ 'name' => 'Back in stock', 'when' => 'When a product someone asked about returns', 'group' => 'customer', 'kind' => 'stock' ],
            'review_request'            => [ 'name' => 'Review request', 'when' => 'After an order is completed', 'group' => 'customer', 'kind' => 'review' ],
            'gift_card'                 => [ 'name' => 'Gift card', 'when' => 'On the day a gift card is sent to its recipient', 'group' => 'customer', 'kind' => 'gift', 'lock' => true ],
            // Cashback (Qwoo_Cashback): to the shopper when credit reaches their account.
            'credit_added'              => [ 'name' => 'Credit added', 'when' => 'When cashback or credit you add reaches a customer\'s account', 'group' => 'customer', 'kind' => 'credit' ],
            // Subscriptions (Qwoo_Subscriptions): renewals, failed payments, reminders, cancellations.
            'sub_payment_due'           => [ 'name' => 'Subscription payment due', 'when' => 'When a renewal is due and the shopper pays by link', 'group' => 'customer', 'kind' => 'subscription' ],
            'sub_payment_failed'        => [ 'name' => 'Subscription payment failed', 'when' => 'When a renewal payment doesn\'t go through (on every retry)', 'group' => 'customer', 'kind' => 'subscription' ],
            'sub_renewal_reminder'      => [ 'name' => 'Renewal reminder', 'when' => 'Before a yearly subscription renews', 'group' => 'customer', 'kind' => 'subscription' ],
            'sub_trial_ending'          => [ 'name' => 'Free trial ending', 'when' => '3 days before a free trial ends', 'group' => 'customer', 'kind' => 'subscription' ],
            'sub_renewed'               => [ 'name' => 'Subscription renewed', 'when' => 'After each paid renewal (a receipt)', 'group' => 'customer', 'kind' => 'subscription' ],
            'sub_cancelled'             => [ 'name' => 'Subscription cancelled', 'when' => 'When a subscription is cancelled', 'group' => 'customer', 'kind' => 'subscription' ],
            'sub_paused'                => [ 'name' => 'Subscription paused', 'when' => 'When the last retry of a payment fails and the subscription is paused', 'group' => 'customer', 'kind' => 'subscription' ],
            // Openly Courses (Qwoo_Courses): access to a course, and the owner's answer to a student's question.
            'course_ready'              => [ 'name' => 'Your course is ready', 'when' => 'When someone gets a course (bought, or added by you), with a link to choose a password for a new account', 'group' => 'customer', 'kind' => 'course' ],
            'course_answer'             => [ 'name' => 'Answer to a question', 'when' => 'When you answer a student\'s question under a lesson', 'group' => 'customer', 'kind' => 'course' ],
            'gift_card_bounced'         => [ 'name' => 'Gift card not delivered', 'when' => 'When a gift card\'s email can\'t be delivered (to the buyer)', 'group' => 'customer', 'kind' => 'gift_notice' ],
            'booking_confirmed'         => [ 'name' => 'Booking confirmed', 'when' => 'When someone books a time (or pays for it)', 'group' => 'customer', 'kind' => 'booking' ],
            'booking_reminder'          => [ 'name' => 'Booking reminder', 'when' => 'Before a booking (Appointments → Settings → Reminders)', 'group' => 'customer', 'kind' => 'booking' ],
            'booking_moved'             => [ 'name' => 'Booking moved', 'when' => 'When a booking moves to another time', 'group' => 'customer', 'kind' => 'booking' ],
            'booking_cancelled'         => [ 'name' => 'Booking cancelled', 'when' => 'When a booking is cancelled', 'group' => 'customer', 'kind' => 'booking' ],
            'booking_requested'         => [ 'name' => 'Booking request received', 'when' => 'When someone asks for a time you approve yourself', 'group' => 'customer', 'kind' => 'booking' ],
            'booking_confirm_request'   => [ 'name' => 'Are you coming?', 'when' => 'Before a booking, when its service asks the customer to confirm', 'group' => 'customer', 'kind' => 'booking' ],
            'booking_waitlist'          => [ 'name' => 'On the waitlist', 'when' => 'When someone joins the waitlist for a full time', 'group' => 'customer', 'kind' => 'booking' ],
            'booking_waitlist_offer'    => [ 'name' => 'A place opened up', 'when' => 'When a place frees up for someone on the waitlist', 'group' => 'customer', 'kind' => 'booking' ],
            'booking_package'           => [ 'name' => 'Your package', 'when' => 'When someone buys a package (or you sell one and choose to email it)', 'group' => 'customer', 'kind' => 'booking' ],
            // Phase 6b: messages that bring customers back (Appointments → Settings → Bring customers back).
            'booking_again'             => [ 'name' => 'Time to book again', 'when' => 'Some weeks after a visit (Appointments → Settings)', 'group' => 'customer', 'kind' => 'care' ],
            'booking_birthday'          => [ 'name' => 'Birthday greeting', 'when' => 'On a customer\'s birthday (Appointments → Settings)', 'group' => 'customer', 'kind' => 'care' ],
            'booking_winback'           => [ 'name' => 'We miss you', 'when' => 'When a customer hasn\'t visited for some months (Appointments → Settings)', 'group' => 'customer', 'kind' => 'care' ],
            'booking_review'            => [ 'name' => 'Review request after a visit', 'when' => 'A few hours after a visit (Appointments → Settings)', 'group' => 'customer', 'kind' => 'care' ],
            'booking_declined'          => [ 'name' => 'Booking request declined', 'when' => 'When you decline a request, or don\'t answer in time', 'group' => 'customer', 'kind' => 'booking' ],
            'booking_new'               => [ 'name' => 'New booking', 'when' => 'When someone books or moves a time', 'group' => 'team', 'kind' => 'booking' ],
            'booking_request'           => [ 'name' => 'Booking request waiting for you', 'when' => 'When someone asks for a time you approve yourself', 'group' => 'team', 'kind' => 'booking' ],
            'booking_unconfirmed'       => [ 'name' => 'Booking not confirmed', 'when' => 'When a customer doesn\'t answer "Are you coming?" in time', 'group' => 'team', 'kind' => 'booking' ],
            'booking_cancelled_team'    => [ 'name' => 'Booking cancelled by the customer', 'when' => 'When a customer cancels a booking', 'group' => 'team', 'kind' => 'booking' ],
            'new_order'                 => [ 'name' => 'New order', 'when' => 'When someone places an order', 'group' => 'team', 'kind' => 'order', 'wc' => true ],
            'cancelled_order'           => [ 'name' => 'Cancelled order', 'when' => 'When an order is cancelled', 'group' => 'team', 'kind' => 'order', 'wc' => true ],
            'failed_order'              => [ 'name' => 'Failed payment', 'when' => 'When a payment fails', 'group' => 'team', 'kind' => 'order', 'wc' => true ],
            'low_stock'                 => [ 'name' => 'Low stock', 'when' => 'When a product is running low', 'group' => 'team', 'kind' => 'stock' ],
            'no_stock'                  => [ 'name' => 'Out of stock', 'when' => 'When a product sells out', 'group' => 'team', 'kind' => 'stock' ],
        ];
        return QWOO_HAS_SHOP ? $all : array_filter( $all, static fn( $d ) => in_array( $d['kind'], self::WEBSITE_KINDS, true ) );
    }

    public static function init() {
        add_filter( 'wc_get_template', [ __CLASS__, 'swap_template' ], 20, 5 );
        add_filter( 'woocommerce_mail_content', [ __CLASS__, 'final_content' ], 99 );
        add_filter( 'woocommerce_email_headers', [ __CLASS__, 'headers' ], 20, 3 );
        foreach ( self::catalog() as $id => $def ) {
            if ( empty( $def['wc'] ) ) continue;
            add_filter( 'woocommerce_email_enabled_' . $id, static fn( $on ) => self::enabled( $id, (bool) $on ), 20 );
            add_filter( 'woocommerce_email_recipient_' . $id, static fn( $to ) => self::recipients( $id, $to ), 20 );
            add_filter( 'woocommerce_email_subject_' . $id, static fn( $subject, $object = null, $email = null ) => self::subject( $id, (string) $subject, $object, $email ), 5, 3 );
        }
        foreach ( [ 'low_stock', 'no_stock' ] as $id ) {
            add_filter( 'pre_option_woocommerce_notify_' . $id, static function ( $v ) use ( $id ) {
                $on = self::saved( $id )['on'] ?? null;
                return $on === null ? $v : ( $on ? 'yes' : 'no' );
            } );
            add_filter( 'woocommerce_email_recipient_' . $id, static fn( $to ) => self::recipients( $id, $to ), 20 );
            add_filter( 'woocommerce_email_subject_' . $id, static fn( $subject, $product = null ) => self::stock_subject( $id, (string) $subject, $product ), 5, 2 );
            add_filter( 'woocommerce_email_content_' . $id, static fn( $text, $product = null ) => self::stock_content( $id, (string) $text, $product ), 20, 2 );
        }
    }

    private static function l( string $en, string $he ): string {
        return class_exists( 'Qwoo_I18n' ) && Qwoo_I18n::default_code() === 'he' ? $he : $en;
    }

    /* ---------------- what's saved ---------------- */

    private static function all(): array {
        $saved = get_option( self::OPTION, [] );
        return is_array( $saved ) ? $saved : [];
    }

    public static function saved( string $id ): array {
        return (array) ( self::all()[ $id ] ?? [] );
    }

    private static function put( string $id, array $data ): void {
        $all = self::all();
        $all[ $id ] = array_merge( (array) ( $all[ $id ] ?? [] ), $data );
        update_option( self::OPTION, $all, false );
    }

    private static function emails_list( $raw ): array {
        $out = [];
        foreach ( array_slice( (array) $raw, 0, self::MAX_TO ) as $address ) {
            $address = sanitize_email( (string) $address );
            if ( is_email( $address ) && ! in_array( $address, $out, true ) ) $out[] = $address;
        }
        return $out;
    }

    /** "Email for new orders" in Settings changes the first recipient here too. */
    public static function primary_changed( string $email ): void {
        $to = (array) ( self::saved( 'new_order' )['to'] ?? [] );
        if ( ! $to ) return;
        $to[0] = $email;
        self::put( 'new_order', [ 'to' => self::emails_list( $to ) ] );
    }

    /* ---------------- the store style ---------------- */

    public static function style(): array {
        $saved    = get_option( self::STYLE, [] );
        $saved    = is_array( $saved ) ? array_filter( $saved, static fn( $v ) => $v !== '' ) : [];
        $options  = (array) get_option( 'shop_builder_options', [] );
        $branding = (array) ( $options['branding'] ?? [] );
        $colors   = (array) ( $branding['global_colors'] ?? [] );
        $address  = trim( get_option( 'woocommerce_store_address' ) . ' ' . get_option( 'woocommerce_store_city' ) );
        $own      = self::store_logo();
        // A logo picked in Emails → Style that is really the store's own logo (or its PNG copy) follows the store's.
        if ( isset( $saved['logo'] ) && in_array( $saved['logo'], array_filter( [ $own['url'], $own['svg'] ] ), true ) ) unset( $saved['logo'] );
        $out = array_merge( [
            'logo'   => $own['url'],
            'title'  => sanitize_hex_color( (string) ( $colors['text'] ?? '' ) ) ?: '#1d1b2e',
            'button' => sanitize_hex_color( (string) ( $colors['secondary'] ?? '' ) ) ?: '#1d1b2e',
            'bg'     => '#f4f4f7',
            'font'   => '',
            'footer' => trim( html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES ) . ( $address !== '' ? ', ' . $address : '' ) ),
        ], $saved );
        // White / black versions of the store's logo (an email logo block's "Colour"): only for the store's own logo.
        $out['logo_tones'] = $out['logo'] === $own['url'] ? $own['tones'] : (object) [];
        return $out;
    }

    /* ---------------- the store logo for emails (2026-11-29) ---------------- */

    const EMAIL_LOGO = 'qwoo_email_logo';

    /**
     * The store's logo as emails show it. Gmail and Outlook show no SVG, and this server can't read SVG (GD), so
     * for an SVG logo the dashboard draws PNG copies in the owner's browser (as is, white, black: like the app icon,
     * src/lib/auto-icon.js) and sends them with save_email_logo(). url = the picture emails use ('' = none, an
     * SVG with no copy yet: the store name shows instead); svg = the SVG's own address; tones = { white, black }.
     */
    public static function store_logo(): array {
        $b       = (array) ( ( (array) get_option( 'shop_builder_options', [] ) )['branding'] ?? [] );
        $logo_id = (int) ( $b['logo_id'] ?? 0 );
        $url     = $logo_id ? (string) wp_get_attachment_url( $logo_id ) : '';
        $out     = [ 'url' => $url, 'svg' => '', 'tones' => (object) [] ];
        if ( ! $logo_id || get_post_mime_type( $logo_id ) !== 'image/svg+xml' ) return $out;
        $out['svg'] = $url;
        $copies     = (array) get_option( self::EMAIL_LOGO, [] );
        if ( (int) ( $copies['logo'] ?? 0 ) !== $logo_id ) return $out;
        $png   = static fn( $id ) => (int) $id && get_post_mime_type( (int) $id ) === 'image/png' ? (string) wp_get_attachment_url( (int) $id ) : '';
        $tones = array_filter( [ 'white' => $png( $copies['white'] ?? 0 ), 'black' => $png( $copies['black'] ?? 0 ) ] );
        $plain = $png( $copies['plain'] ?? 0 );
        return [ 'url' => $plain !== '' ? $plain : $url, 'svg' => $url, 'tones' => $tones ? $tones : (object) [] ];
    }

    /** The SVG logo that still waits for its email copies (the dashboard draws them), or 0. */
    public static function email_logo_wanted(): int {
        $b       = (array) ( ( (array) get_option( 'shop_builder_options', [] ) )['branding'] ?? [] );
        $logo_id = (int) ( $b['logo_id'] ?? 0 );
        if ( ! $logo_id || get_post_mime_type( $logo_id ) !== 'image/svg+xml' ) return 0;
        $copies = (array) get_option( self::EMAIL_LOGO, [] );
        return (int) ( $copies['logo'] ?? 0 ) === $logo_id && ! empty( $copies['plain'] ) ? 0 : $logo_id;
    }

    /** The dashboard drew the PNG copies of the SVG logo $logo_id: as is (plain), white, black (media ids). */
    public static function save_email_logo( int $logo_id, array $ids ) {
        $b = (array) ( ( (array) get_option( 'shop_builder_options', [] ) )['branding'] ?? [] );
        if ( ! $logo_id || (int) ( $b['logo_id'] ?? 0 ) !== $logo_id ) return new WP_Error( 'changed', 'The logo changed. Reload the page and try again.' );
        $out = [ 'logo' => $logo_id ];
        foreach ( [ 'plain', 'white', 'black' ] as $key ) {
            $id = (int) ( $ids[ $key ] ?? 0 );
            if ( ! $id || get_post_type( $id ) !== 'attachment' || get_post_mime_type( $id ) !== 'image/png' ) {
                return new WP_Error( 'png', 'The email logo must be PNG pictures.' );
            }
            $out[ $key ] = $id;
        }
        // The copies of an earlier logo aren't needed any more (they were made by the dashboard, not the owner).
        $old = (array) get_option( self::EMAIL_LOGO, [] );
        foreach ( [ 'plain', 'white', 'black' ] as $key ) {
            $id = (int) ( $old[ $key ] ?? 0 );
            if ( $id && ! in_array( $id, $out, true ) && get_post_meta( $id, '_qwoo_email_logo', true ) ) wp_delete_attachment( $id, true );
        }
        foreach ( [ 'plain', 'white', 'black' ] as $key ) update_post_meta( $out[ $key ], '_qwoo_email_logo', 1 );
        update_option( self::EMAIL_LOGO, $out, false );
        return [ 'saved' => true, 'logo' => self::store_logo()['url'] ];
    }

    public static function save_style( array $in ): array {
        update_option( self::STYLE, [
            'logo'   => esc_url_raw( (string) ( $in['logo'] ?? '' ), [ 'http', 'https' ] ),
            'title'  => sanitize_hex_color( (string) ( $in['title'] ?? '' ) ) ?: '',
            'button' => sanitize_hex_color( (string) ( $in['button'] ?? '' ) ) ?: '',
            'bg'     => sanitize_hex_color( (string) ( $in['bg'] ?? '' ) ) ?: '',
            'font'   => isset( Qwoo_Email_Render::FONTS[ $in['font'] ?? '' ] ) ? (string) ( $in['font'] ?? '' ) : '',
            'footer' => mb_substr( sanitize_textarea_field( (string) ( $in['footer'] ?? '' ) ), 0, 300 ),
        ], false );
        return self::style();
    }

    /* ---------------- ready-made designs ---------------- */

    private static function row( array $block, array $r = [] ): array {
        return [ 'layout' => '1', 'r' => $r, 'cols' => [ [ $block ] ] ];
    }

    private static function b( string $type, array $data = [] ): array {
        return [ 'id' => 'b' . bin2hex( random_bytes( 4 ) ), 'type' => $type, 'data' => $data ];
    }

    /** The email's ready-made design, in the store style. */
    public static function default_design( string $id ): array {
        $st      = self::style();
        $def     = self::catalog()[ $id ] ?? [ 'kind' => 'order', 'group' => 'customer' ];
        $title   = static fn( $text ) => self::row( self::b( 'heading', [ 'text' => $text, 'size' => 26, 'color' => $st['title'], 'padV' => 16 ] ) );
        $text    = static fn( $text ) => self::row( self::b( 'text', [ 'html' => '<p>' . esc_html( $text ) . '</p>', 'size' => 15, 'padV' => 4 ] ) );
        $button  = static fn( $label, $to ) => self::row( self::b( 'button', [ 'label' => $label, 'to' => $to, 'padV' => 14, 'align' => 'center' ] ) );
        $line    = self::row( self::b( 'divider', [ 'padV' => 12 ] ) );
        $copy    = self::copy_for( $id );
        $rows    = [ self::row( self::b( 'logo', [ 'width' => 150, 'align' => 'center', 'padV' => 22 ] ) ), $title( $copy['title'] ) ];
        if ( ( $copy['text'] ?? '' ) !== '' ) $rows[] = $text( $copy['text'] );
        if ( $def['kind'] === 'order' ) {
            if ( $id === 'customer_note' ) {
                $rows[] = self::row( self::b( 'text', [ 'html' => '<p><b>{customer_note}</b></p>', 'size' => 15, 'padV' => 8 ] ) );
            }
            $rows[] = self::row( self::b( 'order_button', [ 'label' => $def['group'] === 'team' ? self::l( 'Open the order', 'פתיחת ההזמנה' ) : self::l( 'View your order', 'צפייה בהזמנה' ), 'padV' => 14, 'align' => 'center' ] ) );
            $rows[] = $line;
            $rows[] = self::row( self::b( 'order_info', [ 'padV' => 4 ] ) );
            $rows[] = self::row( self::b( 'order_items', [ 'images' => true, 'padV' => 8 ] ) );
            $rows[] = self::row( self::b( 'order_totals', [ 'padV' => 4 ] ) );
            $rows[] = self::row( self::b( 'downloads', [ 'padV' => 6 ] ) );
            $rows[] = self::row( self::b( 'addresses', [ 'which' => 'both', 'padV' => 14 ] ) );
        } elseif ( $id === 'customer_reset_password' ) {
            $rows[] = $button( self::l( 'Choose a new password', 'בחירת סיסמה חדשה' ), 'reset' );
            $rows[] = $text( self::l( 'If you didn\'t ask for this, you can ignore this email. Your password stays as it is.', 'אם לא ביקשת זאת, אפשר להתעלם מהמייל. הסיסמה שלך נשארת כמו שהיא.' ) );
        } elseif ( $id === 'customer_new_account' ) {
            $rows[] = $button( self::l( 'Go to your account', 'לחשבון שלך' ), 'account' );
        } elseif ( $id === 'review_request' ) {
            $rows[] = self::row( self::b( 'review_links', [ 'padV' => 8 ] ) );
        } elseif ( $id === 'gift_card' ) {
            // The logo and the card's own header, no title of its own.
            $rows = [
                self::row( self::b( 'logo', [ 'width' => 150, 'align' => 'center', 'padV' => 22 ] ) ),
                self::row( self::b( 'gift_header', [ 'padV' => 4 ] ) ),
                self::row( self::b( 'gift_card', [ 'padV' => 14 ] ) ),
                self::row( self::b( 'gift_message', [ 'padV' => 10 ] ) ),
                self::row( self::b( 'gift_button', [ 'label' => self::l( 'Shop with your gift card', 'לקנייה עם כרטיס המתנה' ), 'padV' => 14 ] ) ),
                $text( self::l( 'Use the code at checkout. You can spend it over several orders, and the balance stays on the card.', 'משתמשים בקוד בתשלום. אפשר לנצל אותו בכמה הזמנות, והיתרה נשארת בכרטיס.' ) ),
            ];
        } elseif ( $id === 'gift_card_bounced' ) {
            $rows[] = $button( self::l( 'Go to the store', 'לחנות' ), 'shop' );
        } elseif ( $def['kind'] === 'credit' ) {
            $rows[] = $text( self::l( 'Your credit now: {credit_balance}. It\'s valid until {credit_expiry}, and it\'s used at checkout when you\'re signed in.', 'הקרדיט שלך עכשיו: {credit_balance}. הוא בתוקף עד {credit_expiry}, ומשמש בקופה כשמחוברים לחשבון.' ) );
            $rows[] = $button( self::l( 'Shop with your credit', 'לקנייה עם הקרדיט' ), 'shop' );
        } elseif ( $def['kind'] === 'subscription' ) {
            if ( $id === 'sub_payment_due' ) {
                $rows[] = $button( self::l( 'Pay now', 'לתשלום עכשיו' ), 'pay' );
                $rows[] = $text( self::l( 'Don\'t want it any more? Cancel in My account → Subscriptions.', 'לא צריך יותר? אפשר לבטל בחשבון שלי ← מנויים.' ) );
            } elseif ( in_array( $id, [ 'sub_payment_failed', 'sub_paused' ], true ) ) {
                $rows[] = $button( self::l( 'Pay now', 'לתשלום עכשיו' ), 'pay' );
                $rows[] = $text( self::l( 'You can also pay, or cancel, from My account → Subscriptions.', 'אפשר גם לשלם, או לבטל, מהחשבון שלי ← מנויים.' ) );
            } else {
                $rows[] = $button( self::l( 'My subscriptions', 'המנויים שלי' ), 'account' );
            }
        } elseif ( $id === 'course_ready' ) {
            $rows[] = $button( self::l( 'Start learning', 'להתחלת הלימוד' ), 'course' );
            // Only for an account made with this purchase: the password link (a button with no address isn't drawn).
            $rows[] = self::row( self::b( 'text', [ 'html' => '<p>' . esc_html( self::l( 'We made an account for you with this email. Choose your password here:', 'פתחנו לך חשבון עם המייל הזה. בוחרים סיסמה כאן:' ) ) . '</p>', 'size' => 15, 'padV' => 4, 'showIf' => 'new_account' ] ) );
            $rows[] = $button( self::l( 'Choose your password', 'בחירת סיסמה' ), 'reset' );
            $rows[] = $text( self::l( 'All your courses are in My account → My courses.', 'כל הקורסים שלך נמצאים בחשבון שלי ← הקורסים שלי.' ) );
            $rows[] = $button( self::l( 'My courses', 'הקורסים שלי' ), 'courses' );
        } elseif ( $id === 'course_answer' ) {
            $rows[] = self::row( self::b( 'text', [ 'html' => '<p>"{question}"</p><p><b>{answer}</b></p>', 'size' => 15, 'padV' => 8 ] ) );
            $rows[] = $button( self::l( 'See it in the lesson', 'לצפייה בשיעור' ), 'lesson' );
        } elseif ( $def['kind'] === 'care' ) {
            // The owner's text (Appointments → Settings), filled in for the customer, and the link.
            $rows[] = $text( '{care_text}' );
            $rows[] = $button( '{care_button}', 'booking' );
        } elseif ( $def['kind'] === 'booking' ) {
            $ended  = in_array( $id, [ 'booking_cancelled', 'booking_declined' ], true );
            $extra  = in_array( $id, [ 'booking_waitlist', 'booking_waitlist_offer', 'booking_package' ], true );
            $rows[] = self::row( self::b( 'booking_details', [ 'padV' => 12, 'calendar' => $def['group'] === 'customer' && ! $ended && ! $extra && $id !== 'booking_requested' ] ) );
            if ( $id === 'booking_waitlist_offer' ) {
                $rows[] = $button( self::l( 'Book this time', 'לקביעת התור' ), 'booking' );
                $rows[] = $text( self::l( 'Not for you any more? Just ignore this email: the place goes to the next person.', 'כבר לא מתאים? אפשר להתעלם מהמייל: המקום יעבור לאדם הבא.' ) );
            } elseif ( $id === 'booking_waitlist' ) {
                $rows[] = $button( self::l( 'See other free times', 'לזמנים פנויים אחרים' ), 'booking' );
            } elseif ( $id === 'booking_package' ) {
                $rows[] = $button( self::l( 'Book with your package', 'לקביעת תור עם החבילה' ), 'booking' );
            } elseif ( $id === 'booking_request' ) {
                $rows[] = $button( self::l( 'Approve or decline', 'אישור או דחייה' ), 'booking' );
            } elseif ( $def['group'] === 'team' ) {
                $rows[] = $button( self::l( 'Open the booking', 'פתיחת התור' ), 'booking' );
            } elseif ( $id === 'booking_requested' ) {
                $rows[] = $button( self::l( 'See or withdraw my request', 'צפייה בבקשה או ביטול שלה' ), 'booking' );
            } elseif ( $id === 'booking_confirm_request' ) {
                $rows[] = $button( self::l( 'Yes, I\'m coming / I can\'t make it', 'כן, אני מגיע/ה / לא אוכל להגיע' ), 'booking' );
            } elseif ( ! $ended ) {
                $rows[] = $text( self::l( 'Need a change? You can move or cancel your booking from this link.', 'צריך שינוי? אפשר להזיז או לבטל את התור מהקישור הזה.' ) );
                $rows[] = $button( self::l( 'Move or cancel', 'הזזה או ביטול' ), 'booking' );
            } else {
                $rows[] = $button( self::l( 'Book another time', 'קביעת זמן אחר' ), 'shop' );
            }
        } elseif ( $id === 'back_in_stock' ) {
            $rows[] = $button( self::l( 'View {product_name}', 'לצפייה ב{product_name}' ), 'product' );
        } else {
            $rows[] = $button( self::l( 'Open your products', 'פתיחת המוצרים' ), 'product' );
        }
        $rows[] = self::row( self::b( 'footer', [ 'text' => $st['footer'], 'padV' => 16 ] ), [ 'bg' => $st['bg'] ] );
        return Qwoo_Email_Render::clean( [
            'settings' => [ 'bg' => $st['bg'], 'color' => '#1d1b2e', 'link' => $st['button'], 'button_bg' => $st['button'], 'button_color' => '#ffffff', 'font' => $st['font'] ],
            'rows'     => $rows,
        ] );
    }

    private static function copy_for( string $id ): array {
        switch ( $id ) {
            case 'customer_processing_order': return [ 'title' => self::l( 'Thanks for your order, {first_name}', 'תודה על ההזמנה, {first_name}' ), 'text' => self::l( 'We\'ve got order #{order_number} and we\'re getting it ready.', 'קיבלנו את הזמנה {order_number} ואנחנו מכינים אותה.' ) ];
            case 'customer_on_hold_order':    return [ 'title' => self::l( 'We got your order, {first_name}', 'קיבלנו את ההזמנה, {first_name}' ), 'text' => self::l( 'Order #{order_number} is waiting for payment. We\'ll start on it as soon as the payment arrives.', 'הזמנה {order_number} ממתינה לתשלום. נתחיל לטפל בה ברגע שהתשלום יגיע.' ) ];
            case 'customer_completed_order':  return [ 'title' => self::l( 'Your order is complete, {first_name}', 'ההזמנה שלך הושלמה, {first_name}' ), 'text' => self::l( 'Order #{order_number} is done. Thanks for shopping with us.', 'הזמנה {order_number} הושלמה. תודה שקניתם אצלנו.' ) ];
            case 'customer_refunded_order':   return [ 'title' => self::l( 'Your refund, {first_name}', 'הזיכוי שלך, {first_name}' ), 'text' => self::l( 'We refunded order #{order_number}. Here are the details.', 'החזרנו את התשלום על הזמנה {order_number}. הנה הפרטים.' ) ];
            case 'customer_cancelled_order':  return [ 'title' => self::l( 'Your order was cancelled', 'ההזמנה שלך בוטלה' ), 'text' => self::l( 'Order #{order_number} was cancelled.', 'הזמנה {order_number} בוטלה.' ) ];
            case 'customer_failed_order':     return [ 'title' => self::l( 'Your payment didn\'t go through', 'התשלום לא עבר' ), 'text' => self::l( 'We couldn\'t complete the payment for order #{order_number}.', 'לא הצלחנו להשלים את התשלום על הזמנה {order_number}.' ) ];
            case 'customer_note':             return [ 'title' => self::l( 'A note about your order', 'הערה על ההזמנה שלך' ), 'text' => self::l( 'We added a note to order #{order_number}:', 'הוספנו הערה להזמנה {order_number}:' ) ];
            case 'customer_invoice':          return [ 'title' => self::l( 'Your order details', 'פרטי ההזמנה שלך' ), 'text' => self::l( 'Here are the details of order #{order_number}.', 'הנה הפרטים של הזמנה {order_number}.' ) ];
            case 'customer_new_account':      return [ 'title' => self::l( 'Welcome to {store_name}', 'ברוכים הבאים ל{store_name}' ), 'text' => self::l( 'Your account is ready. You can see your orders and details there.', 'החשבון שלך מוכן. אפשר לראות בו את ההזמנות והפרטים שלך.' ) ];
            case 'customer_reset_password':   return [ 'title' => self::l( 'Reset your password', 'איפוס סיסמה' ), 'text' => self::l( 'Someone asked for a new password for your account at {store_name}.', 'התקבלה בקשה לסיסמה חדשה לחשבון שלך ב{store_name}.' ) ];
            case 'back_in_stock':             return [ 'title' => self::l( 'It\'s back', 'זה חזר למלאי' ), 'text' => self::l( 'Good news: {product_name} is back in stock at {store_name}. Get it before it\'s gone again.', 'חדשות טובות: {product_name} חזר למלאי ב{store_name}. כדאי למהר לפני שייגמר שוב.' ) ];
            case 'review_request':            return [ 'title' => self::l( 'How was your order?', 'איך הייתה ההזמנה?' ), 'text' => self::l( 'Thank you for your order from {store_name}. We\'d love to hear what you think. It only takes a minute:', 'תודה על ההזמנה מ{store_name}. נשמח לשמוע מה דעתך. זה לוקח רק דקה:' ) ];
            case 'gift_card':                 return [ 'title' => self::l( '{sender_name} sent you a {store_name} gift card', '{sender_name} שלחו לך כרטיס מתנה מ{store_name}' ), 'text' => '' ];
            case 'sub_payment_due':           return [ 'title' => self::l( 'Your {product_name} subscription renews on {sub_next_date}', 'המנוי שלך ל{product_name} מתחדש ב־{sub_next_date}' ), 'text' => self::l( 'Hi {first_name}, your {product_name} subscription renews on {sub_next_date}: {sub_amount}. Pay with the button below to keep it.', 'היי {first_name}, המנוי שלך ל{product_name} מתחדש ב־{sub_next_date}: {sub_amount}. לתשלום ולהמשך המנוי אפשר ללחוץ על הכפתור למטה.' ) ];
            case 'sub_payment_failed':        return [ 'title' => self::l( 'Your {product_name} payment didn\'t go through', 'התשלום על {product_name} לא עבר' ), 'text' => self::l( 'Hi {first_name}, we couldn\'t take the {sub_amount} payment for your {product_name} subscription. {sub_next_try} To pay now or update your card, use the button below.', 'היי {first_name}, לא הצלחנו לגבות {sub_amount} עבור המנוי ל{product_name}. {sub_next_try} לתשלום עכשיו או לעדכון הכרטיס אפשר ללחוץ על הכפתור למטה.' ) ];
            case 'sub_renewal_reminder':      return [ 'title' => self::l( 'Your {product_name} subscription renews on {sub_next_date}', 'המנוי ל{product_name} מתחדש ב־{sub_next_date}' ), 'text' => self::l( 'Hi {first_name}, your {product_name} subscription renews on {sub_next_date}. From then you\'ll pay {sub_amount} {sub_period}. To cancel before that: My account → Subscriptions.', 'היי {first_name}, המנוי ל{product_name} מתחדש ב־{sub_next_date}. מאז התשלום הוא {sub_amount} {sub_period}. לביטול לפני כן: החשבון שלי ← מנויים.' ) ];
            case 'sub_trial_ending':          return [ 'title' => self::l( 'Your {product_name} trial ends on {sub_next_date}', 'תקופת הניסיון ל{product_name} מסתיימת ב־{sub_next_date}' ), 'text' => self::l( 'Hi {first_name}, your {product_name} trial ends on {sub_next_date}. From then you\'ll pay {sub_amount} {sub_period}. To cancel before that: My account → Subscriptions.', 'היי {first_name}, תקופת הניסיון ל{product_name} מסתיימת ב־{sub_next_date}. מאז התשלום הוא {sub_amount} {sub_period}. לביטול לפני כן: החשבון שלי ← מנויים.' ) ];
            case 'sub_renewed':               return [ 'title' => self::l( 'Your {product_name} subscription renewed', 'המנוי {product_name} חודש' ), 'text' => self::l( 'Hi {first_name}, we received {sub_amount} for {product_name}. The next charge is on {sub_next_date}.', 'היי {first_name}, קיבלנו {sub_amount} על {product_name}. החיוב הבא ב־{sub_next_date}.' ) ];
            case 'sub_cancelled':             return [ 'title' => self::l( 'Your {product_name} subscription is cancelled', 'המנוי ל{product_name} בוטל' ), 'text' => self::l( 'Hi {first_name}, your {product_name} subscription is cancelled. No more payments will be charged. {sub_cancel_note}', 'היי {first_name}, המנוי ל{product_name} בוטל. לא ייגבו יותר תשלומים. {sub_cancel_note}' ) ];
            case 'sub_paused':                return [ 'title' => self::l( 'Your {product_name} subscription is paused', 'המנוי ל{product_name} הושהה' ), 'text' => self::l( 'Hi {first_name}, your {product_name} subscription is paused because the payment didn\'t go through. Pay {sub_amount} with the button below and it starts again.', 'היי {first_name}, המנוי ל{product_name} הושהה כי התשלום לא עבר. אחרי תשלום של {sub_amount} בכפתור למטה הוא חוזר לפעול.' ) ];
            case 'course_ready':              return [ 'title' => self::l( 'Your course is ready: {course_name}', 'הקורס שלך מוכן: {course_name}' ), 'text' => self::l( 'Hi {first_name}, you can start learning now.', 'היי {first_name}, אפשר להתחיל ללמוד עכשיו.' ) ];
            case 'course_answer':             return [ 'title' => self::l( 'An answer to your question: {course_name}', 'תשובה לשאלה שלך: {course_name}' ), 'text' => self::l( 'Hi {first_name}, your question got an answer.', 'היי {first_name}, יש תשובה לשאלה שלך.' ) ];
            case 'credit_added':              return [ 'title' => self::l( 'You have {credit_amount} credit', 'קיבלת {credit_amount} קרדיט' ), 'text' => self::l( 'Hi {first_name}, {credit_amount} credit was added to your account at {store_name}.', 'היי {first_name}, {credit_amount} קרדיט נוסף לחשבון שלך ב{store_name}.' ) ];
            case 'gift_card_bounced':         return [ 'title' => self::l( 'We couldn\'t deliver your gift card', 'לא הצלחנו למסור את כרטיס המתנה שלך' ), 'text' => self::l( 'Hi {first_name}, the gift card for {recipient_name} couldn\'t be delivered to {recipient_email}. Reply to this email with the right address and we\'ll send it again.', 'היי {first_name}, לא הצלחנו למסור את כרטיס המתנה של {recipient_name} לכתובת {recipient_email}. אפשר להשיב למייל הזה עם הכתובת הנכונה ונשלח אותו שוב.' ) ];
            case 'booking_confirmed':         return [ 'title' => self::l( 'See you soon, {first_name}', 'נתראה בקרוב, {first_name}' ), 'text' => self::l( 'Your booking for {service_name} is confirmed.', 'התור שלך ל{service_name} נקבע.' ) ];
            case 'booking_reminder':          return [ 'title' => self::l( 'See you {booking_date}', 'נתראה {booking_date}' ), 'text' => self::l( 'A reminder of your booking for {service_name} at {booking_time}.', 'תזכורת לתור שלך ל{service_name} בשעה {booking_time}.' ) ];
            case 'booking_moved':             return [ 'title' => self::l( 'Your booking moved', 'התור שלך הוזז' ), 'text' => self::l( 'Your booking for {service_name} is now on {booking_date} at {booking_time}.', 'התור שלך ל{service_name} עכשיו ב{booking_date} בשעה {booking_time}.' ) ];
            case 'booking_cancelled':         return [ 'title' => self::l( 'Your booking was cancelled', 'התור שלך בוטל' ), 'text' => self::l( 'Your booking for {service_name} on {booking_date} at {booking_time} was cancelled.', 'התור שלך ל{service_name} ב{booking_date} בשעה {booking_time} בוטל.' ) ];
            case 'booking_new':               return [ 'title' => self::l( 'New booking: {customer_name}', 'תור חדש: {customer_name}' ), 'text' => self::l( '{service_name} on {booking_date} at {booking_time}.', '{service_name} ב{booking_date} בשעה {booking_time}.' ) ];
            case 'booking_requested':         return [ 'title' => self::l( 'We got your request, {first_name}', 'קיבלנו את הבקשה שלך, {first_name}' ), 'text' => self::l( 'You asked for {service_name} on {booking_date} at {booking_time}. We\'re keeping the time for you and will confirm it soon.', 'ביקשת {service_name} ב{booking_date} בשעה {booking_time}. אנחנו שומרים לך את הזמן ונאשר בקרוב.' ) ];
            case 'booking_waitlist':          return [ 'title' => self::l( 'You\'re on the waitlist, {first_name}', 'נרשמת לרשימת ההמתנה, {first_name}' ), 'text' => self::l( 'We\'ll let you know as soon as a place opens up for {service_name} on {booking_date}.', 'נודיע לך ברגע שיתפנה מקום ל{service_name} ב{booking_date}.' ) ];
            case 'booking_waitlist_offer':    return [ 'title' => self::l( 'A place opened up, {first_name}', 'התפנה מקום, {first_name}' ), 'text' => self::l( 'There\'s a free place for {service_name} on {booking_date}. Book it before it goes.', 'יש מקום פנוי ל{service_name} ב{booking_date}. כדאי לקבוע לפני שייתפס.' ) ];
            case 'booking_package':           return [ 'title' => self::l( 'Your package is ready, {first_name}', 'החבילה שלך מוכנה, {first_name}' ), 'text' => self::l( 'Here are your package details. Use the code when you book, and the session is already paid.', 'הנה פרטי החבילה שלך. משתמשים בקוד בזמן קביעת התור, והכניסה כבר משולמת.' ) ];
            case 'booking_again':             return [ 'title' => self::l( 'Time for your next {service_name}?', 'הגיע הזמן ל{service_name} הבא?' ), 'text' => '' ];
            case 'booking_birthday':          return [ 'title' => self::l( 'Happy birthday, {first_name}!', 'יום הולדת שמח, {first_name}!' ), 'text' => '' ];
            case 'booking_winback':           return [ 'title' => self::l( 'We miss you, {first_name}', 'מתגעגעים אלייך, {first_name}' ), 'text' => '' ];
            case 'booking_review':            return [ 'title' => self::l( 'How was your visit?', 'איך היה הביקור?' ), 'text' => '' ];
            case 'booking_declined':          return [ 'title' => self::l( 'We can\'t make that time', 'לא נוכל להגיע לזמן הזה' ), 'text' => self::l( 'Sorry, {first_name}: we couldn\'t confirm {service_name} on {booking_date} at {booking_time}. If you paid, the payment is on its way back. You\'re welcome to pick another time.', 'מצטערים, {first_name}: לא יכולנו לאשר {service_name} ב{booking_date} בשעה {booking_time}. אם שילמת, התשלום בדרך חזרה. אפשר לבחור זמן אחר.' ) ];
            case 'booking_request':           return [ 'title' => self::l( 'Waiting for you: {customer_name}', 'מחכה לאישורך: {customer_name}' ), 'text' => self::l( '{service_name} on {booking_date} at {booking_time}. The time is held until you approve or decline.', '{service_name} ב{booking_date} בשעה {booking_time}. הזמן שמור עד שתאשר/י או תדחה/י.' ) ];
            case 'booking_confirm_request':   return [ 'title' => self::l( 'Are you coming, {first_name}?', 'מגיעים, {first_name}?' ), 'text' => self::l( 'Your booking for {service_name} is on {booking_date} at {booking_time}. Please let us know if you\'re coming: it takes one tap.', 'התור שלך ל{service_name} ב{booking_date} בשעה {booking_time}. נשמח לדעת אם מגיעים: זה לוקח לחיצה אחת.' ) ];
            case 'booking_unconfirmed':       return [ 'title' => self::l( '{customer_name} didn\'t confirm', '{customer_name} לא אישר/ה הגעה' ), 'text' => self::l( 'No answer for {service_name} on {booking_date} at {booking_time}. Check the booking: it may be worth a call.', 'אין תשובה לגבי {service_name} ב{booking_date} בשעה {booking_time}. כדאי לבדוק את התור, אולי להתקשר.' ) ];
            case 'booking_cancelled_team':    return [ 'title' => self::l( '{customer_name} cancelled', '{customer_name} ביטל/ה' ), 'text' => self::l( 'The booking for {service_name} on {booking_date} at {booking_time} was cancelled by the customer. The time is free again.', 'התור ל{service_name} ב{booking_date} בשעה {booking_time} בוטל על ידי הלקוח. הזמן פנוי שוב.' ) ];
            case 'new_order':                 return [ 'title' => self::l( 'New order #{order_number}', 'הזמנה חדשה {order_number}' ), 'text' => self::l( 'You have a new order from {first_name} {last_name}.', 'יש לך הזמנה חדשה מ{first_name} {last_name}.' ) ];
            case 'cancelled_order':           return [ 'title' => self::l( 'Order #{order_number} was cancelled', 'הזמנה {order_number} בוטלה' ), 'text' => self::l( 'The order from {first_name} {last_name} was cancelled.', 'ההזמנה של {first_name} {last_name} בוטלה.' ) ];
            case 'failed_order':              return [ 'title' => self::l( 'Payment failed on order #{order_number}', 'התשלום נכשל בהזמנה {order_number}' ), 'text' => self::l( 'The payment from {first_name} {last_name} failed.', 'התשלום של {first_name} {last_name} נכשל.' ) ];
            case 'low_stock':                 return [ 'title' => self::l( '{product_name} is running low', '{product_name} עומד להיגמר' ), 'text' => self::l( '{stock} left in stock.', 'נשארו במלאי: {stock}.' ) ];
            case 'no_stock':                  return [ 'title' => self::l( '{product_name} sold out', '{product_name} אזל מהמלאי' ), 'text' => self::l( 'It\'s out of stock now.', 'הוא אזל מהמלאי עכשיו.' ) ];
        }
        return [ 'title' => '{store_name}', 'text' => '' ];
    }

    /** The email's ready-made subject (its title), with {tokens} still in it. */
    public static function default_subject( string $id ): string {
        return self::copy_for( $id )['title'];
    }

    public static function design_for( string $id ): array {
        $saved = self::saved( $id )['design'] ?? null;
        return is_array( $saved ) ? $saved : self::default_design( $id );
    }

    /* ---------------- WooCommerce's emails ---------------- */

    private static function enabled( string $id, bool $on ): bool {
        if ( ! empty( self::catalog()[ $id ]['lock'] ) ) return $on;
        $saved = self::saved( $id );
        return array_key_exists( 'on', $saved ) ? (bool) $saved['on'] : $on;
    }

    private static function recipients( string $id, $to ) {
        $list = (array) ( self::saved( $id )['to'] ?? [] );
        return ( self::catalog()[ $id ]['group'] ?? '' ) === 'team' && $list ? implode( ',', $list ) : $to;
    }

    private static function subject( string $id, string $subject, $object, $email ): string {
        $mine = trim( (string) ( self::saved( $id )['subject'] ?? '' ) );
        // No subject of the owner's: our ready-made one in the store's language, not WooCommerce's English one (owner,
        // 2026-12-13: Hebrew stores' order emails had English subjects). A missing first name leaves no ", " behind.
        if ( $mine === '' ) {
            $mine = self::copy_for( $id )['title'];
            if ( $mine === '{store_name}' ) return $subject;
        }
        $tokens = self::tokens( $object instanceof WC_Order ? $object : null, is_object( $email ) ? $email : null, [] );
        if ( ( $tokens['{first_name}'] ?? '' ) === '' ) $mine = (string) preg_replace( '/[,،]?[ \x{00A0}]*\{first_name\}/u', '', $mine );
        return trim( strtr( $mine, $tokens ) );
    }

    public static function headers( $headers, $id = '', $object = null ) {
        $headers = (string) $headers;
        $saved   = self::saved( (string) $id );
        $def     = self::catalog()[ (string) $id ] ?? null;
        if ( ! $def ) return $headers;
        if ( $def['group'] === 'customer' && ! empty( $saved['copy'] ) ) {
            $headers .= 'Bcc: ' . implode( ',', (array) $saved['copy'] ) . "\r\n";
        }
        $reply = (string) get_option( self::REPLY, '' );
        if ( $def['group'] === 'customer' && is_email( $reply ) && stripos( $headers, 'reply-to' ) === false ) {
            $headers .= 'Reply-To: ' . $reply . "\r\n";
        }
        if ( in_array( $id, [ 'low_stock', 'no_stock' ], true ) && stripos( $headers, 'content-type' ) === false ) {
            $headers .= "Content-Type: text/html; charset=UTF-8\r\n";
        }
        return $headers;
    }

    /** Where an email's buttons go. */
    private static function urls( ?WC_Order $order, $email, array $args, bool $admin ): array {
        $front = '';
        if ( $order && function_exists( 'qwoo_email_frontend_url' ) ) $front = (string) qwoo_email_frontend_url( $order );
        if ( $front === '' && class_exists( 'Qwoo_Technical_Settings' ) ) $front = (string) Qwoo_Technical_Settings::get_primary_frontend_domain();
        $front = rtrim( $front, '/' );
        $urls  = [ 'shop' => $front . '/', 'account' => $front . '/my-account' ];
        if ( $order ) {
            $urls['order'] = $urls['account'];
            // No 'pay': WooCommerce's pay page lives on the backend and the storefront has none, so a
            // button with that target isn't drawn (user, 2026-11-12: no email links to the backend).
            if ( $admin ) {
                // The owner's emails open the order in the dashboard; without a platform address, no button.
                $platform = get_option( 'qwoo_platform_connection', [] );
                $base     = is_array( $platform ) ? rtrim( (string) ( $platform['platform_url'] ?? '' ), '/' ) : '';
                $urls['order'] = $base !== '' ? $base . '/app/orders/' . $order->get_id() : '';
            }
        }
        // Choosing a password happens on the storefront's /reset-password (it takes the same key).
        $reset = static fn( $key, $login ) => $front !== '' && (string) $key !== '' && (string) $login !== '' ? $front . '/reset-password?key=' . rawurlencode( (string) $key ) . '&login=' . rawurlencode( (string) $login ) : '';
        if ( isset( $args['reset_key'], $args['user_login'] ) ) {
            $urls['reset'] = $reset( $args['reset_key'], $args['user_login'] );
        }
        // A new account that still has to choose a password: WooCommerce's link carries the key and the login.
        if ( is_object( $email ) && ! empty( $email->set_password_url ) ) {
            $query = [];
            parse_str( (string) wp_parse_url( (string) $email->set_password_url, PHP_URL_QUERY ), $query );
            $set = $reset( $query['key'] ?? '', rawurldecode( (string) ( $query['login'] ?? '' ) ) );
            if ( $set !== '' ) $urls['account'] = $set;
        }
        if ( ! empty( $args['product_url'] ) ) $urls['product'] = (string) $args['product_url'];
        // Openly Courses: the course, My account → My courses, the lesson with the answer.
        foreach ( [ 'course' => 'course_url', 'courses' => 'courses_url', 'lesson' => 'lesson_url' ] as $to => $key ) {
            if ( ! empty( $args[ $key ] ) ) $urls[ $to ] = (string) $args[ $key ];
        }
        // Subscriptions: the storefront's pay page for the renewal order (/pay/<order>?key=…).
        if ( ! empty( $args['pay_url'] ) ) $urls['pay'] = (string) $args['pay_url'];
        // Appointments: the shopper's manage link (the owner's: the booking in the dashboard), "Add to Google Calendar".
        if ( isset( $args['booking_url'] ) ) {
            $urls['booking']  = ! empty( $args['team'] ) ? (string) ( $args['owner_url'] ?? '' ) : (string) $args['booking_url'];
            $urls['calendar'] = ! empty( $args['team'] ) ? '' : (string) ( $args['calendar_url'] ?? '' );
        }
        return $urls;
    }

    /** @shop-only the order's date: only with an order. */
    private static function tokens( ?WC_Order $order, $email, array $args ): array {
        $name  = '';
        $last  = '';
        if ( $order ) {
            $name = $order->get_billing_first_name();
            $last = $order->get_billing_last_name();
        } elseif ( is_object( $email ) && isset( $email->object ) && $email->object instanceof WP_User ) {
            $name = (string) ( $email->object->first_name ?: $email->object->display_name );
            $last = (string) $email->object->last_name;
        }
        $out = [
            '{first_name}'    => $name,
            '{last_name}'     => $last,
            '{store_name}'    => html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
            '{site_title}'    => html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
            '{customer_note}' => (string) ( $args['customer_note'] ?? '' ),
            '{user_login}'    => (string) ( $args['user_login'] ?? '' ),
            '{product_name}'  => (string) ( $args['product_name'] ?? '' ),
            '{stock}'         => (string) ( $args['stock'] ?? '' ),
            '{recipient_name}'  => (string) ( $args['recipient_name'] ?? '' ),
            '{recipient_email}' => (string) ( $args['recipient_email'] ?? '' ),
            '{sender_name}'     => (string) ( $args['sender_name'] ?? '' ),
            '{gift_amount}'     => (string) ( $args['gift_amount'] ?? '' ),
            '{service_name}'    => (string) ( $args['service_name'] ?? '' ),
            '{booking_date}'    => (string) ( $args['booking_date'] ?? '' ),
            '{booking_time}'    => (string) ( $args['booking_time'] ?? '' ),
            '{booking_place}'   => (string) ( $args['booking_place'] ?? '' ),
            '{customer_name}'   => (string) ( $args['customer_name'] ?? '' ),
            '{care_text}'       => (string) ( $args['care_text'] ?? '' ),
            '{care_button}'     => (string) ( $args['care_button'] ?? '' ),
            '{credit_amount}'   => (string) ( $args['credit_amount'] ?? '' ),
            '{credit_balance}'  => (string) ( $args['credit_balance'] ?? '' ),
            '{credit_expiry}'   => (string) ( $args['credit_expiry'] ?? '' ),
            '{sub_amount}'      => (string) ( $args['sub_amount'] ?? '' ),
            '{sub_period}'      => (string) ( $args['sub_period'] ?? '' ),
            '{sub_next_date}'   => (string) ( $args['sub_next_date'] ?? '' ),
            '{sub_next_try}'    => (string) ( $args['sub_next_try'] ?? '' ),
            '{sub_refund}'      => (string) ( $args['sub_refund'] ?? '' ),
            '{sub_ends_at}'     => (string) ( $args['sub_ends_at'] ?? '' ),
            '{sub_cancel_note}' => (string) ( $args['sub_cancel_note'] ?? '' ),
            '{course_name}'     => (string) ( $args['course_name'] ?? '' ),
            '{question}'        => (string) ( $args['question'] ?? '' ),
            '{answer}'          => (string) ( $args['answer'] ?? '' ),
        ];
        if ( ! $order && isset( $args['first_name'] ) ) $out['{first_name}'] = (string) $args['first_name'];
        if ( $order ) {
            $out['{order_number}'] = (string) $order->get_order_number();
            $out['{order_total}']  = html_entity_decode( wp_strip_all_tags( $order->get_formatted_order_total() ), ENT_QUOTES );
            $out['{order_date}']   = $order->get_date_created() ? wc_format_datetime( $order->get_date_created() ) : '';
            // Couriers (Qwoo_Couriers): the shipment / tracking number, when the order has one.
            $out['{tracking_number}'] = (string) $order->get_meta( '_qwoo_tracking_number' );
        }
        return $out;
    }

    private static function context( string $id, ?WC_Order $order, $email, array $args ): array {
        $def   = self::catalog()[ $id ] ?? [ 'group' => 'customer' ];
        $admin = $def['group'] === 'team';
        return [
            'preheader'    => (string) ( self::saved( $id )['preheader'] ?? '' ),
            'logo'         => self::style()['logo'],
            'logo_tones'   => self::style()['logo_tones'],
            'tokens'       => self::tokens( $order, $email, $args ),
            'urls'         => self::urls( $order, $email, $args, $admin ),
            'order'        => $order,
            'email'        => $email,
            'admin'        => $admin,
            'note'         => (string) ( $args['customer_note'] ?? '' ),
            'review_links' => (array) ( $args['review_links'] ?? [] ),
            'booking'      => is_array( $args['booking'] ?? null ) ? $args['booking'] : null,
            'new_account'  => ! empty( $args['new_account'] ),
            // Come-back messages: the customer can stop them (their booking page asks once more).
            'footer'       => is_array( $args['ad_footer'] ?? null ) ? self::ad_footer( $args['ad_footer'] ) : ( ! empty( $args['optout_url'] ) ? '<a href="' . esc_url( (string) $args['optout_url'] ) . '" style="color:#77748b;">' . esc_html( self::l( 'Don\'t want these messages? Stop them', 'לא רוצים לקבל הודעות כאלה? אפשר להפסיק' ) ) . '</a>' : '' ),
        ];
    }

    /** The bottom of an ad (Openly_Bk::news_footer): who sent it, why it came, the stop link. */
    private static function ad_footer( array $f ): string {
        return esc_html( (string) ( $f['line'] ?? '' ) ) . '<br>' . esc_html( (string) ( $f['why'] ?? '' ) )
            . '<br><a href="' . esc_url( (string) ( $f['url'] ?? '' ) ) . '" style="color:#77748b;">' . esc_html( (string) ( $f['label'] ?? '' ) ) . '</a>';
    }

    /** Used by wc_get_template: our design in place of WooCommerce's template file. */
    public static function swap_template( $template, $name, $args, $path = '', $default = '' ) {
        $email = is_array( $args ) ? ( $args['email'] ?? null ) : null;
        if ( ! $email instanceof WC_Email || $name !== $email->template_html || ! isset( self::catalog()[ $email->id ] ) ) return $template;
        try {
            $order = ( $args['order'] ?? null ) instanceof WC_Order ? $args['order'] : ( $email->object instanceof WC_Order ? $email->object : null );
            self::$rendered = Qwoo_Email_Render::html( self::design_for( $email->id ), self::context( $email->id, $order, $email, (array) $args ) );
            self::$final    = self::$rendered;
            return QWOO_PATH . 'includes/store-email-template.php';
        } catch ( \Throwable $e ) {
            error_log( '[qwoo email] ' . $email->id . ': ' . $e->getMessage() ); // phpcs:ignore
            self::$final = null;
            return $template;
        }
    }

    /** WooCommerce's styling step changes tables: what goes out is exactly what we made. */
    public static function final_content( $content ) {
        if ( self::$final === null ) return $content;
        $out = self::$final;
        self::$final = null;
        return $out;
    }

    /* ---------------- low and out of stock (WooCommerce sends these as plain text) ---------------- */

    private static function stock_args( $product ): array {
        if ( ! $product instanceof WC_Product ) return [];
        $front = class_exists( 'Qwoo_Technical_Settings' ) ? rtrim( (string) Qwoo_Technical_Settings::get_primary_frontend_domain(), '/' ) : '';
        $platform = get_option( 'qwoo_platform_connection', [] );
        $base  = is_array( $platform ) ? rtrim( (string) ( $platform['platform_url'] ?? '' ), '/' ) : '';
        return [ 'product_name' => html_entity_decode( $product->get_name(), ENT_QUOTES ), 'stock' => (string) $product->get_stock_quantity(), 'product_url' => $base !== '' ? $base . '/app/products/' . $product->get_id() : $front . '/' ];
    }

    private static function stock_subject( string $id, string $subject, $product ): string {
        $mine = trim( (string) ( self::saved( $id )['subject'] ?? '' ) );
        return $mine === '' ? $subject : strtr( $mine, self::tokens( null, null, self::stock_args( $product ) ) );
    }

    private static function stock_content( string $id, string $text, $product ): string {
        try {
            return Qwoo_Email_Render::html( self::design_for( $id ), self::context( $id, null, null, self::stock_args( $product ) ) );
        } catch ( \Throwable $e ) {
            error_log( '[qwoo email] ' . $id . ': ' . $e->getMessage() ); // phpcs:ignore
            return nl2br( esc_html( $text ) );
        }
    }

    /* ---------------- emails the store sends itself ---------------- */

    /** An email of the store's own (gift cards): its design with these details; $extra goes into the design's ctx (gift). */
    public static function render_own( string $id, array $args, array $extra = [] ): string {
        return Qwoo_Email_Render::html( self::design_for( $id ), array_merge( self::context( $id, null, null, $args ), $extra ) );
    }

    /** The owner's subject for the email, or $default, with the details filled in. */
    public static function own_subject( string $id, array $args, string $default ): string {
        $mine = trim( (string) ( self::saved( $id )['subject'] ?? '' ) );
        return strtr( $mine !== '' ? $mine : $default, self::tokens( null, null, $args ) );
    }

    public static function is_on( string $id ): bool {
        if ( $id === 'review_request' && class_exists( 'Qwoo_Reviews' ) ) return ! empty( Qwoo_Reviews::settings()['request'] );
        $saved = self::saved( $id );
        return array_key_exists( 'on', $saved ) ? (bool) $saved['on'] : true;
    }

    /**
     * Back in stock and review requests. True or false: sent or not. Null: the
     * design failed, the caller sends its plain version.
     */
    public static function send_own( string $id, string $to, string $default_subject, array $args, ?WC_Order $order = null, bool $force = false, array $attachments = [] ) {
        // $force: the owner sends it by hand from an order, also when the automatic one is off.
        if ( ! $force && ! self::is_on( $id ) ) return false;
        try {
            $html    = Qwoo_Email_Render::html( self::design_for( $id ), self::context( $id, $order, null, $args ) );
            $mine    = trim( (string) ( self::saved( $id )['subject'] ?? '' ) );
            $subject = strtr( $mine !== '' ? $mine : $default_subject, self::tokens( $order, null, $args ) );
            // An ad says so first, also with the owner's own subject line.
            $ad = (string) ( $args['subject_prefix'] ?? '' );
            if ( $ad !== '' && strpos( $subject, trim( $ad ) ) !== 0 ) $subject = $ad . $subject;
            self::$final = $html;
            $sent = qwoo_send_html( $to, $subject, $html, self::headers( "Content-Type: text/html\r\n", $id ), $attachments );
            self::$final = null;
            return $sent;
        } catch ( \Throwable $e ) {
            error_log( '[qwoo email] ' . $id . ': ' . $e->getMessage() ); // phpcs:ignore
            return null;
        }
    }

    /* ---------------- the dashboard ---------------- */

    private static function wc_emails(): array {
        $out = [];
        foreach ( function_exists( 'WC' ) ? WC()->mailer()->get_emails() : [] as $email ) {
            $out[ $email->id ] = $email;
        }
        return $out;
    }

    public static function overview(): array {
        $wc   = self::wc_emails(); // our own method, empty without WooCommerce
        $list = [];
        foreach ( self::catalog() as $id => $def ) {
            if ( ! empty( $def['wc'] ) && ! isset( $wc[ $id ] ) ) continue; // an older WooCommerce doesn't have it
            $mail  = $wc[ $id ] ?? null;
            $saved = self::saved( $id );
            if ( $mail ) {
                $on      = $mail->is_enabled();
                $subject = self::copy_for( $id )['title'] !== '{store_name}' ? self::default_subject( $id ) : (string) $mail->get_default_subject();
                $to      = $def['group'] === 'team' ? array_values( array_filter( array_map( 'trim', explode( ',', (string) ( $mail->recipient ?: get_option( 'admin_email' ) ) ) ) ) ) : [];
            } else {
                $on      = in_array( $id, [ 'low_stock', 'no_stock' ], true ) ? get_option( 'woocommerce_notify_' . $id, 'yes' ) === 'yes' : self::is_on( $id );
                $subject = $def['kind'] === 'booking' ? Qwoo_Appointments::default_subject( $id ) : ( $id === 'back_in_stock' ? self::l( '{product_name} is back in stock', '{product_name} חזר למלאי' ) : ( $id === 'review_request' ? self::l( 'How was your order from {store_name}?', 'איך הייתה ההזמנה מ{store_name}?' ) : self::copy_for( $id )['title'] ) );
                $to      = $def['group'] === 'team' ? array_values( array_filter( array_map( 'trim', explode( ',', (string) ( $def['kind'] === 'booking' ? ( Qwoo_Appointments::settings()['notify_to'] ?: get_option( 'admin_email' ) ) : get_option( 'woocommerce_stock_email_recipient', get_option( 'admin_email' ) ) ) ) ) ) ) : [];
            }
            $list[] = [
                'id'        => $id,
                'name'      => $def['name'],
                'when'      => $def['when'],
                'group'     => $def['group'],
                // Its topic: the dashboard's Store emails groups (Orders, Openly Bookings…); without it every email sat in Other.
                'kind'      => (string) ( $def['kind'] ?? 'order' ),
                'lock'      => ! empty( $def['lock'] ),
                'on'        => $on,
                'custom'    => is_array( $saved['design'] ?? null ),
                'subject'   => (string) ( $saved['subject'] ?? '' ),
                'default_subject' => $subject,
                'preheader' => (string) ( $saved['preheader'] ?? '' ),
                'to'        => (array) ( $saved['to'] ?? $to ),
                'copy'      => (array) ( $saved['copy'] ?? [] ),
            ];
        }
        return [
            'emails' => $list,
            'style'  => self::style(),
            'sender' => [
                'from_name'  => html_entity_decode( (string) get_option( 'woocommerce_email_from_name' ), ENT_QUOTES ),
                'from_email' => (string) get_option( 'woocommerce_email_from_address' ),
                'reply_to'   => (string) get_option( self::REPLY, '' ),
            ],
        ];
    }

    /** What the designer needs for one email. */
    public static function get( string $id ) {
        $def = self::catalog()[ $id ] ?? null;
        if ( ! $def ) return new WP_Error( 'missing', 'That email doesn\'t exist.' );
        $tokens = [ 'first_name', 'store_name' ];
        $blocks = [];
        $targets = [ 'shop', 'account' ];
        switch ( $def['kind'] ) {
            case 'order':
                $tokens  = [ 'first_name', 'last_name', 'order_number', 'order_total', 'order_date', 'store_name' ];
                if ( $id === 'customer_note' ) $tokens[] = 'customer_note';
                $blocks  = [ 'order_items', 'order_totals', 'order_info', 'addresses', 'order_button', 'downloads' ];
                $targets = [ 'shop', 'account' ];
                break;
            case 'account':
                $tokens = [ 'first_name', 'last_name', 'user_login', 'store_name' ];
                if ( $id === 'customer_reset_password' ) $targets[] = 'reset';
                break;
            case 'stock':
                $tokens = [ 'product_name', 'store_name' ];
                if ( $id !== 'back_in_stock' ) $tokens[] = 'stock';
                $targets[] = 'product';
                break;
            case 'review':
                $tokens = [ 'first_name', 'last_name', 'store_name' ];
                $blocks = [ 'review_links' ];
                break;
            case 'gift':
                $tokens = [ 'recipient_name', 'sender_name', 'gift_amount', 'store_name' ];
                $blocks = [ 'gift_header', 'gift_card', 'gift_message', 'gift_button' ];
                $targets = [ 'shop' ];
                break;
            case 'credit':
                $tokens = [ 'first_name', 'credit_amount', 'credit_balance', 'credit_expiry', 'store_name' ];
                break;
            case 'subscription':
                $tokens  = [ 'first_name', 'product_name', 'sub_amount', 'sub_period', 'sub_next_date', 'store_name' ];
                if ( $id === 'sub_payment_failed' ) $tokens[] = 'sub_next_try';
                if ( $id === 'sub_cancelled' ) array_push( $tokens, 'sub_cancel_note', 'sub_refund', 'sub_ends_at' );
                $targets = [ 'shop', 'account', 'pay' ];
                break;
            case 'course':
                $tokens  = [ 'first_name', 'course_name', 'store_name' ];
                $targets = [ 'shop', 'account', 'course', 'courses' ];
                if ( $id === 'course_ready' ) $targets[] = 'reset';
                if ( $id === 'course_answer' ) {
                    array_push( $tokens, 'question', 'answer' );
                    $targets[] = 'lesson';
                }
                break;
            case 'gift_notice':
                $tokens = [ 'first_name', 'recipient_name', 'recipient_email', 'store_name' ];
                $targets = [ 'shop' ];
                break;
            case 'booking':
                $tokens  = [ 'first_name', 'customer_name', 'service_name', 'booking_date', 'booking_time', 'booking_place', 'store_name' ];
                $blocks  = [ 'booking_details' ];
                $targets = $def['group'] === 'team' ? [ 'booking' ] : [ 'shop', 'account', 'booking', 'calendar' ];
                break;
        }
        $saved = self::saved( $id );
        return [
            'id'      => $id,
            'name'    => $def['name'],
            'custom'  => is_array( $saved['design'] ?? null ),
            'design'  => self::design_for( $id ),
            'tokens'  => $tokens,
            'blocks'  => $blocks,
            'targets' => $targets,
            'logo'    => self::style()['logo'],
            'logo_tones' => self::style()['logo_tones'],
            // An SVG logo with no PNG copies for emails yet: the dashboard draws them.
            'email_logo_from' => self::email_logo_wanted() ?: null,
        ];
    }

    public static function save_settings( array $in ) {
        $id  = (string) ( $in['id'] ?? '' );
        $def = self::catalog()[ $id ] ?? null;
        if ( ! $def ) return new WP_Error( 'missing', 'That email doesn\'t exist.' );
        $data = [
            'subject'   => mb_substr( sanitize_text_field( (string) ( $in['subject'] ?? '' ) ), 0, 190 ),
            'preheader' => mb_substr( sanitize_text_field( (string) ( $in['preheader'] ?? '' ) ), 0, 190 ),
        ];
        if ( $def['group'] === 'team' ) {
            $to = self::emails_list( $in['to'] ?? [] );
            if ( ! $to ) return new WP_Error( 'to', 'Add at least one address, or turn this email off.' );
            $data['to'] = $to;
        } else {
            $data['copy'] = self::emails_list( $in['copy'] ?? [] );
        }
        if ( empty( $def['lock'] ) && array_key_exists( 'on', $in ) ) {
            $on = ! empty( $in['on'] );
            $data['on'] = $on;
            if ( $id === 'review_request' && class_exists( 'Qwoo_Reviews' ) ) Qwoo_Reviews::save_settings( array_merge( Qwoo_Reviews::settings(), [ 'request' => $on ] ) );
        }
        self::put( $id, $data );
        return self::overview();
    }

    public static function save_design( array $in ) {
        $id = (string) ( $in['id'] ?? '' );
        if ( ! isset( self::catalog()[ $id ] ) ) return new WP_Error( 'missing', 'That email doesn\'t exist.' );
        $design = Qwoo_Email_Render::clean( $in['design'] ?? [] );
        if ( ! Qwoo_Email_Render::has_content( $design ) ) return new WP_Error( 'empty', 'The email is empty.' );
        self::put( $id, [ 'design' => $design ] );
        return self::get( $id );
    }

    public static function reset_design( string $id ) {
        $all = self::all();
        unset( $all[ $id ]['design'] );
        update_option( self::OPTION, $all, false );
        return self::get( $id );
    }

    /* Blocks the owner saved, for any email. */

    public static function saved_blocks(): array {
        $list = get_option( 'qwoo_email_saved_blocks', [] );
        return is_array( $list ) ? array_values( $list ) : [];
    }

    public static function save_block( array $in ) {
        $block = Qwoo_Email_Render::clean_block( $in['block'] ?? [] );
        if ( ! $block ) return new WP_Error( 'block', 'That block can\'t be saved.' );
        $list = self::saved_blocks();
        if ( count( $list ) >= 30 ) return new WP_Error( 'max', 'You can keep up to 30 saved blocks. Delete one first.' );
        array_unshift( $list, [ 'id' => 'sb' . bin2hex( random_bytes( 5 ) ), 'name' => mb_substr( sanitize_text_field( (string) ( $in['name'] ?? '' ) ), 0, 80 ), 'block' => $block ] );
        update_option( 'qwoo_email_saved_blocks', $list, false );
        return [ 'blocks' => $list ];
    }

    public static function delete_block( string $id ): array {
        $list = array_values( array_filter( self::saved_blocks(), static fn( $b ) => $b['id'] !== $id ) );
        update_option( 'qwoo_email_saved_blocks', $list, false );
        return [ 'blocks' => $list ];
    }

    public static function save_sender( array $in ) {
        $from = sanitize_email( (string) ( $in['from_email'] ?? '' ) );
        $name = mb_substr( sanitize_text_field( (string) ( $in['from_name'] ?? '' ) ), 0, 100 );
        if ( ! is_email( $from ) ) return new WP_Error( 'from', 'Enter a valid sender email.' );
        if ( $name === '' ) return new WP_Error( 'name', 'Enter the sender name for customer emails.' );
        $reply = sanitize_email( (string) ( $in['reply_to'] ?? '' ) );
        update_option( 'woocommerce_email_from_name', $name );
        update_option( 'woocommerce_email_from_address', $from );
        update_option( self::REPLY, is_email( $reply ) ? $reply : '', false );
        return self::overview();
    }

    /** An order to show: the latest real one, or an example that's never saved. @shop-only only for the order and review emails, which a website doesn't have (catalog). */
    private static function sample_order(): WC_Order {
        $latest = qwoo_orders( [ 'limit' => 1, 'type' => 'shop_order', 'status' => array_keys( qwoo_order_statuses() ), 'orderby' => 'date', 'order' => 'DESC' ] );
        if ( $latest ) return $latest[0];
        $order = new WC_Order();
        $order->set_billing_first_name( 'Dana' );
        $order->set_billing_last_name( 'Levi' );
        $order->set_billing_address_1( '8 Rothschild Blvd' );
        $order->set_billing_city( 'Tel Aviv' );
        $order->set_shipping_address_1( '8 Rothschild Blvd' );
        $order->set_shipping_city( 'Tel Aviv' );
        $order->set_date_created( time() );
        $item = new WC_Order_Item_Product();
        $item->set_name( 'Example product' );
        $item->set_quantity( 1 );
        $item->set_subtotal( 100 );
        $item->set_total( 100 );
        $order->add_item( $item );
        $order->set_total( 100 );
        return $order;
    }

    /** The email as it would go out, with an example order or person. */
    public static function sample_html( string $id, array $design ): string {
        $home  = class_exists( 'Qwoo_Email_Marketing' ) ? Qwoo_Email_Marketing::front_home() : home_url( '/' ); // sample links go to the storefront, never the backend
        $def   = self::catalog()[ $id ] ?? [ 'kind' => 'order' ];
        $order = QWOO_HAS_SHOP && in_array( $def['kind'], [ 'order', 'review' ], true ) ? self::sample_order() : null;
        $args  = [
            'customer_note' => self::l( 'Your order ships tomorrow morning.', 'ההזמנה תישלח מחר בבוקר.' ),
            'user_login'    => 'dana',
            'product_name'  => self::l( 'Example product', 'מוצר לדוגמה' ),
            'stock'         => '2',
            'review_links'  => [ [ 'label' => self::l( 'Review Example product', 'כתיבת ביקורת' ), 'url' => $home ] ],
            'product_url'   => $home,
        ];
        if ( in_array( $def['kind'], [ 'gift', 'gift_notice' ], true ) ) {
            $args += [ 'recipient_name' => 'Noa', 'recipient_email' => 'noa@example.com', 'sender_name' => self::l( 'Dana and Yoni', 'דנה ויוני' ), 'gift_amount' => html_entity_decode( wp_strip_all_tags( qwoo_price( 200 ) ), ENT_QUOTES ) ];
        }
        if ( $def['kind'] === 'credit' ) {
            $args += [ 'first_name' => 'Dana', 'credit_amount' => html_entity_decode( wp_strip_all_tags( qwoo_price( 42.9 ) ), ENT_QUOTES ), 'credit_balance' => html_entity_decode( wp_strip_all_tags( qwoo_price( 64.5 ) ), ENT_QUOTES ), 'credit_expiry' => wp_date( get_option( 'date_format' ), strtotime( '+12 months' ) ) ];
        }
        if ( $def['kind'] === 'subscription' ) {
            $soon  = wp_date( get_option( 'date_format' ), strtotime( '+7 days' ) );
            $args += [ 'first_name' => 'Dana', 'product_name' => self::l( 'Monthly coffee box', 'קופסת קפה חודשית' ), 'sub_amount' => html_entity_decode( wp_strip_all_tags( qwoo_price( 99 ) ), ENT_QUOTES ), 'sub_period' => self::l( 'a month', 'לחודש' ), 'sub_next_date' => $soon, 'pay_url' => $home,
                'sub_next_try' => sprintf( self::l( 'We\'ll try again on %s.', 'ננסה שוב ב־%s.' ), $soon ), 'sub_ends_at' => $soon, 'sub_refund' => '',
                'sub_cancel_note' => sprintf( self::l( 'You can use it until %s.', 'אפשר להמשיך להשתמש בו עד %s.' ), $soon ) ];
        }
        if ( $def['kind'] === 'course' ) {
            $args += [ 'first_name' => 'Dana', 'course_name' => self::l( 'Sourdough at home', 'מחמצת בבית' ), 'course_url' => $home, 'courses_url' => $home, 'lesson_url' => $home,
                'new_account' => true, 'reset_key' => 'sample', 'user_login' => 'dana',
                'question' => self::l( 'How long should the dough rest?', 'כמה זמן הבצק צריך לנוח?' ), 'answer' => self::l( 'About 12 hours in the fridge, then an hour at room temperature.', 'בערך 12 שעות במקרר, ואז שעה בטמפרטורת החדר.' ) ];
        }
        if ( $def['kind'] === 'booking' ) {
            $when  = strtotime( '+2 days 10:00' );
            $args += [
                'first_name' => 'Dana', 'customer_name' => 'Dana Levi', 'service_name' => self::l( 'Cut & blow-dry', 'תספורת ופן' ),
                'booking_date' => wp_date( 'l, j F Y', $when ), 'booking_time' => wp_date( 'H:i', $when ), 'booking_place' => self::l( '12 Herzl St', 'הרצל 12' ),
                'booking_url' => $home, 'calendar_url' => $home, 'owner_url' => $home, 'team' => ( $def['group'] ?? '' ) === 'team',
                'booking' => [
                    'rows' => [
                        [ 'k' => self::l( 'Service', 'שירות' ), 'v' => self::l( 'Cut & blow-dry', 'תספורת ופן' ) ],
                        [ 'k' => self::l( 'When', 'מתי' ), 'v' => wp_date( 'l, j F Y', $when ) . ' · ' . wp_date( 'H:i', $when ) . ' (' . self::l( '60 minutes', '60 דקות' ) . ')' ],
                        [ 'k' => self::l( 'Where', 'איפה' ), 'v' => self::l( '12 Herzl St', 'הרצל 12' ) ],
                    ],
                    'google' => $home, 'outlook' => $home, 'manage' => $home,
                    'labels' => [ 'google' => 'Google', 'outlook' => 'Outlook', 'manage' => self::l( 'Move or cancel', 'הזזה או ביטול' ) ],
                ],
            ];
        }
        if ( $def['kind'] === 'care' && class_exists( 'Qwoo_Appointments' ) ) {
            $k = substr( $id, 8 );
            $args += [
                'first_name' => 'Dana', 'service_name' => self::l( 'Cut & blow-dry', 'תספורת ופן' ), 'booking_url' => $home, 'optout_url' => $home,
                'care_text' => trim( preg_replace( '/[\s:]*\{link\}[\s:]*/u', ' ', strtr( (string) ( Qwoo_Appointments::settings()['care']['texts'][ $k ] ?? '' ), [ '{first_name}' => 'Dana', '{service}' => self::l( 'Cut & blow-dry', 'תספורת ופן' ), '{store}' => html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ] ) ) ),
                'care_button' => $k === 'review' ? self::l( 'Leave a review', 'לכתיבת ביקורת' ) : self::l( 'Book a time', 'לקביעת תור' ),
            ];
        }
        $ctx = self::context( $id, $order, null, $args );
        $ctx['urls'] += [ 'reset' => $home, 'order' => $home ];
        if ( ! $order ) $ctx['tokens']['{first_name}'] = 'Dana';
        if ( $def['kind'] === 'gift' && class_exists( 'Qwoo_Gift_Cards' ) ) {
            $d = Qwoo_Gift_Cards::default_designs()[0];
            $ctx['gift'] = [
                'title' => $d['title'], 'mark' => $d['mark'], 'color' => Qwoo_Gift_Cards::COLORS[0], 'image' => '',
                'amount' => $args['gift_amount'], 'code' => 'K7QX-9DMP-3RTA-H2WN',
                'expiry' => sprintf( self::l( 'Valid until %s', 'בתוקף עד %s' ), wp_date( get_option( 'date_format' ), strtotime( '+5 years' ) ) ),
                'to' => 'Noa', 'from' => $args['sender_name'], 'message' => self::l( 'Happy birthday! Pick something lovely for yourself.', 'יום הולדת שמח! תבחרי לך משהו יפה.' ), 'shop' => $home,
            ];
        }
        return Qwoo_Email_Render::html( $design, $ctx );
    }

    public static function test( array $in ) {
        $id = (string) ( $in['id'] ?? '' );
        $to = sanitize_email( (string) ( $in['to'] ?? '' ) );
        if ( ! isset( self::catalog()[ $id ] ) ) return new WP_Error( 'missing', 'That email doesn\'t exist.' );
        if ( ! is_email( $to ) ) return new WP_Error( 'email', 'Enter a valid email address.' );
        $design = is_array( $in['design'] ?? null ) ? Qwoo_Email_Render::clean( $in['design'] ) : self::design_for( $id );
        $list   = array_column( self::overview()['emails'], null, 'id' );
        $row    = $list[ $id ] ?? [];
        $tokens = [ '{first_name}' => 'Dana', '{last_name}' => 'Levi', '{order_number}' => '1042', '{store_name}' => html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES ), '{product_name}' => self::l( 'Example product', 'מוצר לדוגמה' ), '{order_total}' => '', '{order_date}' => '', '{stock}' => '2', '{user_login}' => 'dana', '{customer_note}' => '', '{site_title}' => html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES ), '{order_date_short}' => '', '{recipient_name}' => 'Noa', '{recipient_email}' => 'noa@example.com', '{sender_name}' => self::l( 'Dana and Yoni', 'דנה ויוני' ), '{gift_amount}' => html_entity_decode( wp_strip_all_tags( qwoo_price( 200 ) ), ENT_QUOTES ),
            '{service_name}' => self::l( 'Cut & blow-dry', 'תספורת ופן' ), '{booking_date}' => wp_date( 'l, j F Y', strtotime( '+2 days' ) ), '{booking_time}' => '10:00', '{booking_place}' => self::l( '12 Herzl St', 'הרצל 12' ), '{customer_name}' => 'Dana Levi', '{course_name}' => self::l( 'Sourdough at home', 'מחמצת בבית' ), '{sub_next_date}' => wp_date( get_option( 'date_format' ), strtotime( '+7 days' ) ) ];
        $subject = strtr( (string) ( ( $row['subject'] ?? '' ) ?: ( $row['default_subject'] ?? '' ) ), $tokens );
        $sent = wp_mail( $to, '[Test] ' . $subject, self::sample_html( $id, $design ), [ 'Content-Type: text/html; charset=UTF-8' ] );
        return $sent ? [ 'ok' => true ] : new WP_Error( 'mail', 'The test couldn\'t be sent.' );
    }
}

Qwoo_Store_Emails::init();
