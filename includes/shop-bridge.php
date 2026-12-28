<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * The one place where the base (includes/) asks the shop or WooCommerce for something.
 *
 * The plugin has two parts: the base (includes/, lib/, cron/), which needs only WordPress and also runs websites
 * without a store, and the shop (shop/), which needs WooCommerce. With WooCommerce every function here is exactly
 * WooCommerce's own answer. A website: no orders and no products, and money and places from the store's options.
 *
 * A store whose WooCommerce is off for a moment (its own update) must NOT get those empty answers: orders, products,
 * amounts and emails fail there with an error, so a job is tried again later instead of finishing on "no orders".
 *
 * Rule for the base: never call wc_*, WC(), WC_* or a class of shop/ directly. Use these, or check qwoo_shop_on() /
 * class_exists() first. qwoo-dev/tools/split-check.mjs refuses anything else.
 */

/** The store is there: this plugin's shop part, and WooCommerce running. */
function qwoo_shop_on(): bool {
    return QWOO_HAS_SHOP && class_exists( 'WooCommerce', false );
}

// A website: WooCommerce's names for products and their categories exist but stay empty and hidden, so everything
// that looks products up (searches, links, the sitemap, audiences) finds none instead of an error.
if ( ! QWOO_HAS_SHOP ) {
    add_action( 'init', static function () {
        if ( class_exists( 'WooCommerce', false ) ) return;
        $hidden = [ 'public' => false, 'rewrite' => false, 'query_var' => false, 'show_in_rest' => false ];
        register_post_type( 'product', $hidden );
        register_taxonomy( 'product_cat', 'product', $hidden + [ 'hierarchical' => true ] );
        register_taxonomy( 'product_tag', 'product', $hidden );
    }, 5 );
}

/* ---------------- orders and products ---------------- */

/** wc_get_order(); false without WooCommerce. */
function qwoo_order( $id = false ) {
    return QWOO_HAS_SHOP || function_exists( 'wc_get_order' ) ? wc_get_order( $id ) : false;
}

/** wc_get_orders(); nothing without WooCommerce (the same shape: a list, or the paginated answer). */
function qwoo_orders( array $args ) {
    if ( QWOO_HAS_SHOP || function_exists( 'wc_get_orders' ) ) return wc_get_orders( $args );
    return empty( $args['paginate'] ) ? [] : (object) [ 'orders' => [], 'total' => 0, 'max_num_pages' => 0 ];
}

/** wc_get_product(); false without WooCommerce. */
function qwoo_product( $id = false ) {
    return QWOO_HAS_SHOP || function_exists( 'wc_get_product' ) ? wc_get_product( $id ) : false;
}

/** wc_get_products(); nothing without WooCommerce (the same shape). */
function qwoo_products( array $args ) {
    if ( QWOO_HAS_SHOP || function_exists( 'wc_get_products' ) ) return wc_get_products( $args );
    return empty( $args['paginate'] ) ? [] : (object) [ 'products' => [], 'total' => 0, 'max_num_pages' => 0 ];
}

/** How many orders have this status ("processing"). */
function qwoo_orders_count( $status ): int {
    return QWOO_HAS_SHOP || function_exists( 'wc_orders_count' ) ? (int) wc_orders_count( $status ) : 0;
}

/** Order statuses that count as paid, without "wc-". */
function qwoo_paid_statuses(): array {
    return QWOO_HAS_SHOP || function_exists( 'wc_get_is_paid_statuses' ) ? wc_get_is_paid_statuses() : [];
}

/** [ 'wc-processing' => 'Processing', … ]. */
function qwoo_order_statuses(): array {
    return QWOO_HAS_SHOP || function_exists( 'wc_get_order_statuses' ) ? wc_get_order_statuses() : [];
}

function qwoo_order_status_name( $status ): string {
    return QWOO_HAS_SHOP || function_exists( 'wc_get_order_status_name' ) ? (string) wc_get_order_status_name( $status ) : (string) $status;
}

/* ---------------- money ---------------- */

/** The store's currency (the option WooCommerce uses too, so opening a shop later keeps it). */
function qwoo_currency(): string {
    if ( function_exists( 'get_woocommerce_currency' ) ) return get_woocommerce_currency();
    return (string) get_option( 'woocommerce_currency', '' ) ?: 'USD';
}

/** [ code => name ]. */
function qwoo_currencies(): array {
    if ( function_exists( 'get_woocommerce_currencies' ) ) return get_woocommerce_currencies();
    return qwoo_places( 'currencies' );
}

function qwoo_currency_symbol( $code = '' ): string {
    if ( function_exists( 'get_woocommerce_currency_symbol' ) ) return get_woocommerce_currency_symbol( $code );
    $code = $code ?: qwoo_currency();
    return ( require QWOO_PATH . 'includes/data-places.php' )['currencies'][ $code ][2] ?? $code;
}

function qwoo_decimals(): int {
    return function_exists( 'wc_get_price_decimals' ) ? wc_get_price_decimals() : (int) get_option( 'woocommerce_price_num_decimals', 2 );
}

/** wc_format_decimal(): "1,234.50" → "1234.5". */
function qwoo_decimal( $number, $dp = false, $trim = false ) {
    if ( function_exists( 'wc_format_decimal' ) ) return wc_format_decimal( $number, $dp, $trim );
    $number = preg_replace( '/[^0-9.\-]/', '', str_replace( ',', '.', (string) $number ) );
    if ( $number === '' ) return '';
    if ( $dp !== false ) $number = number_format( (float) $number, $dp === '' ? qwoo_decimals() : (int) $dp, '.', '' );
    return $trim && strpos( $number, '.' ) !== false ? rtrim( rtrim( $number, '0' ), '.' ) : $number;
}

/** wc_price(): the amount as HTML, with the currency sign. */
function qwoo_price( $amount, array $args = [] ): string {
    if ( QWOO_HAS_SHOP || function_exists( 'wc_price' ) ) return wc_price( $amount, $args );
    $text = number_format( abs( (float) $amount ), qwoo_decimals() );
    return '<span class="amount">' . ( (float) $amount < 0 ? '-' : '' ) . '<bdi>' . esc_html( qwoo_currency_symbol( $args['currency'] ?? '' ) . $text ) . '</bdi></span>';
}

/* ---------------- email ---------------- */

/** An HTML email that is ready as it is. */
function qwoo_send_html( $to, string $subject, string $html, string $headers = "Content-Type: text/html\r\n", $attachments = [] ): bool {
    if ( QWOO_HAS_SHOP || function_exists( 'WC' ) ) return (bool) WC()->mailer()->send( $to, $subject, $html, $headers, $attachments );
    return (bool) wp_mail( $to, $subject, $html, $headers, $attachments );
}

/** A short email in the store's look: a heading and HTML text. */
function qwoo_send_simple( $to, string $subject, string $heading, string $html ): bool {
    if ( QWOO_HAS_SHOP || function_exists( 'WC' ) ) {
        $mailer = WC()->mailer();
        return (bool) $mailer->send( $to, $subject, $mailer->wrap_message( $heading, $html ) );
    }
    $rtl  = is_rtl();
    $page = '<div dir="' . ( $rtl ? 'rtl' : 'ltr' ) . '" style="background:#f6f6f8;padding:32px 12px;font-family:Arial,sans-serif;"><div style="max-width:560px;margin:0 auto;background:#ffffff;border-radius:12px;padding:32px;color:#1d1b2e;font-size:15px;line-height:1.6;text-align:' . ( $rtl ? 'right' : 'left' ) . ';">'
        . '<p style="margin:0 0 20px;font-size:13px;color:#6b6880;">' . esc_html( html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ) . '</p><h1 style="margin:0 0 16px;font-size:22px;line-height:1.3;">' . esc_html( $heading ) . '</h1>' . $html . '</div></div>';
    return qwoo_send_html( $to, $subject, $page );
}

// A website's emails come from the sender the owner set (in a store WooCommerce does the same with these options).
if ( ! QWOO_HAS_SHOP ) {
    add_filter( 'wp_mail_from', static function ( $from ) {
        $own = (string) get_option( 'woocommerce_email_from_address', '' );
        return is_email( $own ) ? $own : $from;
    } );
    add_filter( 'wp_mail_from_name', static fn() => html_entity_decode( (string) ( get_option( 'woocommerce_email_from_name' ) ?: get_bloginfo( 'name' ) ), ENT_QUOTES ) );
}

/* ---------------- places ---------------- */

/** [ code => name ] in the site's language. */
function qwoo_countries(): array {
    return function_exists( 'WC' ) && WC()->countries ? WC()->countries->get_countries() : qwoo_places( 'countries' );
}

/** [ code => name ] of a country's states; [] when it has none (always, without WooCommerce). */
function qwoo_states( $country ): array {
    return function_exists( 'WC' ) && WC()->countries ? (array) ( WC()->countries->get_states( $country ) ?: [] ) : [];
}

/** The country the business is in. */
function qwoo_base_country(): string {
    if ( function_exists( 'WC' ) && WC()->countries ) return (string) WC()->countries->get_base_country();
    return (string) strtok( (string) get_option( 'woocommerce_default_country', '' ), ':' );
}

/** An address as text, one line per part. */
function qwoo_formatted_address( array $a, string $separator = "\n" ): string {
    if ( function_exists( 'WC' ) && WC()->countries ) return (string) WC()->countries->get_formatted_address( $a, $separator );
    $lines = [ trim( ( $a['first_name'] ?? '' ) . ' ' . ( $a['last_name'] ?? '' ) ), $a['company'] ?? '', $a['address_1'] ?? '', $a['address_2'] ?? '', trim( ( $a['city'] ?? '' ) . ' ' . ( $a['postcode'] ?? '' ) ), qwoo_countries()[ $a['country'] ?? '' ] ?? '' ];
    return implode( $separator, array_filter( array_map( 'esc_html', $lines ), 'strlen' ) );
}

/** Names from data-places.php, in Hebrew on a Hebrew site. */
function qwoo_places( string $what ): array {
    static $lists = [];
    $he = strpos( determine_locale(), 'he' ) === 0;
    if ( ! isset( $lists[ $what ][ $he ] ) ) {
        $names = array_map( static fn( $n ) => $n[ $he ? 1 : 0 ], ( require QWOO_PATH . 'includes/data-places.php' )[ $what ] );
        asort( $names );
        $lists[ $what ][ $he ] = $names;
    }
    return $lists[ $what ][ $he ];
}
