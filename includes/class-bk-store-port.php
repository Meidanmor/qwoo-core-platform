<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * The store's port for the shared booking core (Openly_Bk): this site is the one business.
 * Same tables (wp_qwoo_appt_*), same options, the whole table is the tenant ({T} = 1=1),
 * WooCommerce for money (deposits through the order, refunds, prices), store emails, the
 * platform connection for SMS / WhatsApp and calendars, the store's owner alerts and
 * automations. Manage-link keys use the same secrets as before, so links already sent work.
 */
class Qwoo_Bk_Store_Port implements Openly_Bk_Port {

    const TABLES = [ 'services' => 'qwoo_appt_services', 'bookings' => 'qwoo_appt_bookings', 'staff' => 'qwoo_appt_staff', 'slots' => 'qwoo_appt_slots', 'waitlist' => 'qwoo_appt_waitlist', 'packages' => 'qwoo_appt_packages', 'passes' => 'qwoo_appt_passes', 'forms' => 'qwoo_appt_forms', 'signed' => 'qwoo_appt_signed', 'people' => 'qwoo_appt_people' ];
    const KEYS   = [ 'settings' => 'qwoo_appt_settings', 'calendar' => 'qwoo_appt_calendar', 'busy_gen' => 'qwoo_appt_busy_gen' ];

    /* ---- data ---- */

    public function table( string $name ): string {
        global $wpdb;
        if ( ! isset( self::TABLES[ $name ] ) ) throw new InvalidArgumentException( 'Unknown booking table.' );
        return $wpdb->prefix . self::TABLES[ $name ];
    }

    public function t(): string {
        return '1=1';
    }

    public function insert( string $name, array $row ): int {
        global $wpdb;
        return $wpdb->insert( $this->table( $name ), $row ) ? (int) $wpdb->insert_id : 0;
    }

    public function insert_many( string $name, array $cols, array $formats, array $rows ): bool {
        global $wpdb;
        if ( ! $rows ) return true;
        $values = [];
        foreach ( $rows as $r ) $values[] = $wpdb->prepare( '(' . implode( ', ', $formats ) . ')', ...array_values( $r ) );
        return $wpdb->query( 'INSERT INTO ' . $this->table( $name ) . ' (' . implode( ', ', $cols ) . ') VALUES ' . implode( ',', $values ) ) !== false;
    }

    public function install(): void {
        if ( get_option( Qwoo_Appointments::DB_OPTION ) === Qwoo_Appointments::DB_VERSION ) return;
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();
        dbDelta( 'CREATE TABLE ' . $this->table( 'services' ) . " (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        status VARCHAR(10) NOT NULL DEFAULT 'active',
        sort INT NOT NULL DEFAULT 0,
        product_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
        data LONGTEXT NULL,
        created DATETIME NOT NULL,
        updated DATETIME NOT NULL,
        PRIMARY KEY  (id),
        KEY status (status)
        ) $charset;" );
        dbDelta( 'CREATE TABLE ' . $this->table( 'bookings' ) . " (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        service_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
        staff_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
        sess VARCHAR(40) NOT NULL DEFAULT '',
        start_utc DATETIME NOT NULL,
        end_utc DATETIME NOT NULL,
        seats SMALLINT UNSIGNED NOT NULL DEFAULT 1,
        status VARCHAR(10) NOT NULL DEFAULT 'held',
        hold_until DATETIME NULL,
        hold_token VARCHAR(64) NOT NULL DEFAULT '',
        ip_hash VARCHAR(40) NOT NULL DEFAULT '',
        customer_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
        name VARCHAR(190) NOT NULL DEFAULT '',
        email VARCHAR(190) NOT NULL DEFAULT '',
        phone VARCHAR(40) NOT NULL DEFAULT '',
        answers LONGTEXT NULL,
        place VARCHAR(255) NOT NULL DEFAULT '',
        price DECIMAL(14,4) NOT NULL DEFAULT 0,
        due_now DECIMAL(14,4) NOT NULL DEFAULT 0,
        currency VARCHAR(8) NOT NULL DEFAULT '',
        order_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
        lang VARCHAR(8) NOT NULL DEFAULT '',
        tz VARCHAR(64) NOT NULL DEFAULT '',
        moves TINYINT UNSIGNED NOT NULL DEFAULT 0,
        reminded TINYINT UNSIGNED NOT NULL DEFAULT 0,
        source VARCHAR(10) NOT NULL DEFAULT 'store',
        video VARCHAR(500) NOT NULL DEFAULT '',
        cal_event VARCHAR(255) NOT NULL DEFAULT '',
        cal_state VARCHAR(10) NOT NULL DEFAULT '',
        cal_tries TINYINT UNSIGNED NOT NULL DEFAULT 0,
        cal_flag VARCHAR(10) NOT NULL DEFAULT '',
        cal_note VARCHAR(120) NOT NULL DEFAULT '',
        confirm_state VARCHAR(10) NOT NULL DEFAULT '',
        confirm_at DATETIME NULL,
        note TEXT NULL,
        log LONGTEXT NULL,
        parts LONGTEXT NULL,
        series VARCHAR(20) NOT NULL DEFAULT '',
        pass_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
        care VARCHAR(10) NOT NULL DEFAULT '',
        created DATETIME NOT NULL,
        updated DATETIME NOT NULL,
        PRIMARY KEY  (id),
        KEY series (series),
        KEY start_utc (start_utc),
        KEY status_hold (status,hold_until),
        KEY email (email),
        KEY order_id (order_id),
        KEY customer_id (customer_id)
        ) $charset;" );
        dbDelta( 'CREATE TABLE ' . $this->table( 'staff' ) . " (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        status VARCHAR(10) NOT NULL DEFAULT 'active',
        sort INT NOT NULL DEFAULT 0,
        data LONGTEXT NULL,
        created DATETIME NOT NULL,
        updated DATETIME NOT NULL,
        PRIMARY KEY  (id)
        ) $charset;" );
        dbDelta( 'CREATE TABLE ' . $this->table( 'slots' ) . " (
        resource VARCHAR(40) NOT NULL,
        unit INT UNSIGNED NOT NULL,
        seat SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        booking_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
        sess VARCHAR(40) NOT NULL DEFAULT '',
        PRIMARY KEY  (resource,unit,seat),
        KEY booking_id (booking_id),
        KEY sess (sess)
        ) $charset;" );
        // Phase 6a: the waitlist, packages and the packages customers hold.
        dbDelta( 'CREATE TABLE ' . $this->table( 'waitlist' ) . " (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        service_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
        staff_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
        day VARCHAR(10) NOT NULL DEFAULT '',
        start_utc DATETIME NULL,
        seats SMALLINT UNSIGNED NOT NULL DEFAULT 1,
        parts LONGTEXT NULL,
        name VARCHAR(190) NOT NULL DEFAULT '',
        email VARCHAR(190) NOT NULL DEFAULT '',
        phone VARCHAR(40) NOT NULL DEFAULT '',
        lang VARCHAR(8) NOT NULL DEFAULT '',
        status VARCHAR(10) NOT NULL DEFAULT 'waiting',
        booking_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
        offered_at DATETIME NULL,
        created DATETIME NOT NULL,
        updated DATETIME NOT NULL,
        PRIMARY KEY  (id),
        KEY status_day (status,day),
        KEY email (email),
        KEY booking_id (booking_id)
        ) $charset;" );
        dbDelta( 'CREATE TABLE ' . $this->table( 'packages' ) . " (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        status VARCHAR(10) NOT NULL DEFAULT 'active',
        sort INT NOT NULL DEFAULT 0,
        data LONGTEXT NULL,
        created DATETIME NOT NULL,
        updated DATETIME NOT NULL,
        PRIMARY KEY  (id)
        ) $charset;" );
        dbDelta( 'CREATE TABLE ' . $this->table( 'passes' ) . " (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        package_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
        code VARCHAR(16) NOT NULL DEFAULT '',
        name VARCHAR(190) NOT NULL DEFAULT '',
        email VARCHAR(190) NOT NULL DEFAULT '',
        phone VARCHAR(40) NOT NULL DEFAULT '',
        customer_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
        total SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        used SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        expires_utc DATETIME NULL,
        status VARCHAR(10) NOT NULL DEFAULT 'active',
        price DECIMAL(14,4) NOT NULL DEFAULT 0,
        currency VARCHAR(8) NOT NULL DEFAULT '',
        source VARCHAR(10) NOT NULL DEFAULT 'owner',
        pay_ref BIGINT UNSIGNED NOT NULL DEFAULT 0,
        note TEXT NULL,
        log LONGTEXT NULL,
        created DATETIME NOT NULL,
        updated DATETIME NOT NULL,
        PRIMARY KEY  (id),
        KEY code (code),
        KEY email (email),
        KEY status (status)
        ) $charset;" );
        // Phase 6b: forms, the signed copies (owner-only), people (birthday, messages, no-shows forgiven).
        dbDelta( 'CREATE TABLE ' . $this->table( 'forms' ) . " (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        status VARCHAR(10) NOT NULL DEFAULT 'active',
        sort INT NOT NULL DEFAULT 0,
        data LONGTEXT NULL,
        created DATETIME NOT NULL,
        updated DATETIME NOT NULL,
        PRIMARY KEY  (id)
        ) $charset;" );
        dbDelta( 'CREATE TABLE ' . $this->table( 'signed' ) . " (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        form_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
        booking_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
        form_name VARCHAR(120) NOT NULL DEFAULT '',
        name VARCHAR(190) NOT NULL DEFAULT '',
        email VARCHAR(190) NOT NULL DEFAULT '',
        phone VARCHAR(40) NOT NULL DEFAULT '',
        answers LONGTEXT NULL,
        signature LONGTEXT NULL,
        lang VARCHAR(8) NOT NULL DEFAULT '',
        ip_hash VARCHAR(40) NOT NULL DEFAULT '',
        status VARCHAR(10) NOT NULL DEFAULT 'signed',
        expires_utc DATETIME NULL,
        created DATETIME NOT NULL,
        PRIMARY KEY  (id),
        KEY form_email (form_id,email),
        KEY booking_id (booking_id),
        KEY phone (phone)
        ) $charset;" );
        dbDelta( 'CREATE TABLE ' . $this->table( 'people' ) . " (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        email VARCHAR(190) NOT NULL DEFAULT '',
        phone VARCHAR(40) NOT NULL DEFAULT '',
        name VARCHAR(190) NOT NULL DEFAULT '',
        birthday VARCHAR(5) NOT NULL DEFAULT '',
        care_ok TINYINT UNSIGNED NOT NULL DEFAULT 0,
        optout TINYINT UNSIGNED NOT NULL DEFAULT 0,
        noshow_base INT UNSIGNED NOT NULL DEFAULT 0,
        news TINYINT UNSIGNED NOT NULL DEFAULT 0,
        news_at DATETIME NULL,
        news_log LONGTEXT NULL,
        sent LONGTEXT NULL,
        created DATETIME NOT NULL,
        updated DATETIME NOT NULL,
        PRIMARY KEY  (id),
        KEY email (email),
        KEY phone (phone),
        KEY birthday (birthday)
        ) $charset;" );
        update_option( Qwoo_Appointments::DB_OPTION, Qwoo_Appointments::DB_VERSION, false );
    }

    public function get( string $key ) {
        if ( $key === 'busy_gen' ) return (int) get_option( self::KEYS['busy_gen'], 0 );
        $v = get_option( self::KEYS[ $key ] ?? '', [] );
        return is_array( $v ) ? $v : [];
    }

    public function set( string $key, $value ): void {
        if ( isset( self::KEYS[ $key ] ) ) update_option( self::KEYS[ $key ], $value, false );
    }

    public function lock(): bool {
        for ( $i = 0; $i < 30; $i++ ) {
            if ( add_option( Qwoo_Appointments::LOCK, time(), '', false ) ) return true;
            if ( (int) get_option( Qwoo_Appointments::LOCK ) < time() - 20 ) {
                delete_option( Qwoo_Appointments::LOCK );
                continue;
            }
            usleep( 100000 );
        }
        return false;
    }

    public function unlock(): void {
        delete_option( Qwoo_Appointments::LOCK );
    }

    public function profile( string $key ) {
        switch ( $key ) {
            case 'tz':          return wp_timezone();
            case 'tz_name':     return wp_timezone_string();
            case 'tz_unset':    return in_array( (string) get_option( 'timezone_string' ), [ '', 'UTC' ], true ) && ! (float) get_option( 'gmt_offset' );
            case 'lang':        return class_exists( 'Qwoo_I18n' ) ? (string) Qwoo_I18n::default_code() : '';
            case 'name':        return (string) get_bloginfo( 'name' );
            case 'currency':    return function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '';
            case 'decimals':    return function_exists( 'wc_get_price_decimals' ) ? wc_get_price_decimals() : 2;
            case 'country':     return function_exists( 'WC' ) && WC()->countries ? WC()->countries->get_base_country() : '';
            case 'address':     return implode( ', ', array_filter( [ get_option( 'woocommerce_store_address' ), get_option( 'woocommerce_store_city' ) ] ) );
            case 'contact':
                $own   = (array) get_option( 'qwoo_store_contact', [] );
                $email = (string) ( $own['email'] ?? '' );
                return [ 'phone' => mb_substr( (string) ( $own['phone'] ?? '' ), 0, 40 ), 'email' => is_email( $email ) ? $email : '' ];
            case 'owner_email': return class_exists( 'Qwoo_Reviews' ) ? (string) Qwoo_Reviews::owner_email() : (string) get_option( 'admin_email' );
            case 'front':       return class_exists( 'Qwoo_Technical_Settings' ) ? rtrim( (string) Qwoo_Technical_Settings::get_primary_frontend_domain(), '/' ) : rtrim( home_url(), '/' );
            case 'owner_base':
                $platform = get_option( 'qwoo_platform_connection', [] );
                return is_array( $platform ) ? rtrim( (string) ( $platform['platform_url'] ?? '' ), '/' ) : '';
            case 'feed_base':   return $this->profile( 'front' ) . '/wp-json/qwoo/v1/appointments/feed';
            // Moved from Openly Bookings: the old manage-link secret and the newest booking it covers (Qwoo_Appt_Import).
            case 'legacy_manage':
                $legacy = get_option( 'qwoo_appt_legacy_secret', [] );
                return is_array( $legacy ) ? $legacy : [];
        }
        return null;
    }

    /** The plan includes it (or the store was never told a plan: everything on). */
    public function allows(): bool {
        $plan = get_option( 'qwoo_plan', null );
        if ( ! is_array( $plan ) ) return true;
        return class_exists( 'Qwoo_Platform_Dashboard' ) && Qwoo_Platform_Dashboard::has_feature( Qwoo_Appointments::FEATURE );
    }

    /** Basic 3, Pro (and the trial) 10, Plus no limit (user, 2026-11-16). */
    public function staff_limit(): int {
        $plan = get_option( 'qwoo_plan', null );
        if ( ! is_array( $plan ) ) return 0;
        return [ 'basic' => 3, 'free' => 3, 'pro' => 10, 'trial' => 10, 'plus' => 0 ][ (string) ( $plan['plan'] ?? '' ) ] ?? 10;
    }

    /* ---- messages ---- */

    public function can_mail(): bool {
        return class_exists( 'Qwoo_Store_Emails' );
    }

    public function mail_to( string $id ): array {
        return (array) ( Qwoo_Store_Emails::saved( $id )['to'] ?? [] );
    }

    /** How the last mail() went: '' = sent, failed, off (the owner turned this email off). Openly_Bk::send() reads it for the booking's history. */
    private $mail_result = '';

    public function mail_result(): string {
        return $this->mail_result;
    }

    public function mail( string $id, string $to, string $subject, array $args, array $files ): void {
        $this->mail_result = Qwoo_Store_Emails::is_on( $id ) ? 'failed' : 'off';
        $attach = [];
        foreach ( $files as $text ) {
            $file = trailingslashit( get_temp_dir() ) . 'booking-' . wp_generate_password( 12, false ) . '.ics';
            if ( @file_put_contents( $file, (string) $text ) !== false ) $attach[] = $file; // phpcs:ignore
        }
        try {
            if ( Qwoo_Store_Emails::send_own( $id, $to, $subject, $args, null, false, $attach ) === true ) $this->mail_result = '';
        } finally {
            foreach ( $attach as $file ) {
                if ( file_exists( $file ) ) @unlink( $file ); // phpcs:ignore
            }
        }
    }

    public function has_messages(): bool {
        return class_exists( 'Qwoo_Platform_Connection' ) && Qwoo_Platform_Connection::is_connected();
    }

    public function sms( array $payload ) {
        return Qwoo_Platform_Connection::post( 'messages', $payload, 20 );
    }

    public function has_calendar(): bool {
        return class_exists( 'Qwoo_Platform_Connection' );
    }

    public function calendar( array $payload, int $timeout ) {
        return Qwoo_Platform_Connection::post( 'calendar', $payload, $timeout );
    }

    public function alert( int $booking_id, string $name, string $text ): void {
        if ( class_exists( 'Qwoo_Owner_Alerts' ) && method_exists( 'Qwoo_Owner_Alerts', 'booking' ) ) {
            Qwoo_Owner_Alerts::booking( $booking_id, $name, $text );
        }
    }

    public function booking_event( array $b, string $status ): void {
        do_action( 'qwoo_booking_status', $b, $status );
    }

    public function settings_saved(): void {
        if ( class_exists( 'Qwoo_Custom_Code' ) && method_exists( 'Qwoo_Custom_Code', 'touch' ) ) Qwoo_Custom_Code::touch();
    }

    public function service_saved( array $svc ): void {
        Qwoo_Appointments::sync_product( $svc );
    }

    /* Phase 6a (optional port methods): a package's hidden product, bought through the cart. */
    public function package_saved( array $pkg ): void {
        Qwoo_Appointments::sync_package_product( $pkg );
    }

    public function package_deleted( int $id ): void {
        Qwoo_Appointments::forget_package_product( $id );
    }

    public function package_product( int $id ): int {
        $map = (array) get_option( Qwoo_Appointments::PKG_PRODUCTS, [] );
        $pid = (int) ( $map[ $id ] ?? 0 );
        return $pid && function_exists( 'wc_get_product' ) && ( $p = wc_get_product( $pid ) ) && $p->get_status() === 'publish' ? $pid : 0;
    }

    public function service_deleted( array $svc ): void {
        if ( $svc['product_id'] ) wp_trash_post( $svc['product_id'] );
        Qwoo_Appointments::forget_product( (int) $svc['product_id'] );
        update_option( Qwoo_Appointments::LISTED, array_values( array_diff( array_map( 'intval', (array) get_option( Qwoo_Appointments::LISTED, [] ) ), [ (int) $svc['product_id'] ] ) ), false );
    }

    /* ---- payments: the booking's WooCommerce order (phase 3 moves deposits to the shared pay core) ---- */

    public function pay( string $op, array $b, array $args = [] ) {
        $order = $b['order_id'] && function_exists( 'wc_get_order' ) ? wc_get_order( (int) $b['order_id'] ) : null;
        if ( ! $order || ! $order->is_paid() ) return false;
        if ( $op === 'paid' ) return true;
        if ( $op === 'note' ) {
            $order->add_order_note( (string) ( $args['text'] ?? '' ) );
            return true;
        }
        if ( $op !== 'refund' ) return false;
        // The booking's whole payment back: its own order lines.
        $amount = 0.0;
        foreach ( $order->get_items() as $item ) {
            if ( (int) $item->get_meta( '_qwoo_booking' ) === (int) $b['id'] ) $amount += (float) $item->get_total() + (float) $item->get_total_tax();
        }
        $amount = min( $amount, (float) $order->get_remaining_refund_amount() );
        if ( $amount <= 0 ) return false;
        $refund = wc_create_refund( [ 'order_id' => $order->get_id(), 'amount' => $amount, 'reason' => (string) ( $args['reason'] ?? '' ), 'refund_payment' => true ] );
        if ( is_wp_error( $refund ) ) {
            $order->add_order_note( sprintf( (string) ( $args['failed'] ?? '%s' ), $refund->get_error_message() ) );
            return false;
        }
        return true;
    }

    public function money( float $amount, string $currency ): string {
        return html_entity_decode( wp_strip_all_tags( wc_price( $amount, [ 'currency' => $currency ] ) ), ENT_QUOTES );
    }

    /* ---- the rest ---- */

    public function cache_get( string $key ) {
        return get_transient( 'qwoo_appt_' . $key );
    }

    public function cache_set( string $key, $value, int $ttl ): void {
        set_transient( 'qwoo_appt_' . $key, $value, $ttl );
    }

    public function limit( string $action, int $max, int $seconds ): bool {
        return function_exists( 'qwoo_rate_limit_check' ) && is_wp_error( qwoo_rate_limit_check( 'appt_' . $action, $max, $seconds ) );
    }

    public function secret( string $purpose ): string {
        switch ( $purpose ) {
            case 'manage': return wp_salt( 'auth' ) . 'qwoo-appt';
            case 'reply':  return wp_salt( 'auth' ) . 'qwoo-appt-wa';
            case 'ip':     return wp_salt( 'nonce' );
        }
        return wp_salt( 'auth' ) . 'qwoo-appt-' . $purpose;
    }

    public function client_ip(): string {
        return function_exists( 'qwoo_get_client_ip' ) ? (string) qwoo_get_client_ip() : '';
    }

    public function customer_id(): int {
        return get_current_user_id();
    }

    public function customer_by_email( string $email ): int {
        $user = get_user_by( 'email', $email );
        return $user ? (int) $user->ID : 0;
    }

    public function image_url( int $id, string $size ): string {
        return (string) wp_get_attachment_image_url( $id, $size );
    }

    public function is_image( int $id ): bool {
        return (bool) wp_attachment_is_image( $id );
    }

    public function categories(): array {
        return array_values( array_map( static fn( $t ) => [ 'id' => (int) $t->term_id, 'name' => html_entity_decode( $t->name, ENT_QUOTES ) ], (array) get_terms( [ 'taxonomy' => 'product_cat', 'hide_empty' => false, 'number' => 200 ] ) ) );
    }
}
