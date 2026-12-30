<?php
/**
 * Plugin Name: QWoo Core
 * Description: Headless WooCommerce backend for QWoo
 * Version:     1.0.4
 * Author:      Meidan Mor
 * Plugin URI:  https://github.com/Meidanmor/qwoo-core
 * Requires Plugins: woocommerce
 * Requires PHP: 8.1
 * Requires at least: 6.5
 * Tested up to: 7.1
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: qwoo-core
 */

if ( ! defined( 'ABSPATH' ) ) exit;

// ── Hard guards (block activation) ──
register_activation_hook( __FILE__, 'qwoo_core_check_requirements' );

function qwoo_core_check_requirements() {
    if ( version_compare( PHP_VERSION, '8.1', '<' ) ) {
        deactivate_plugins( plugin_basename( __FILE__ ) );
        wp_die(
            'Qwoo Core requires <strong>PHP 8.1 or higher</strong>. ' .
            'Your server is running PHP ' . PHP_VERSION . '. Please upgrade PHP and try again.',
            'Plugin Activation Error',
            [ 'back_link' => true ]
        );
    }

    if ( ! extension_loaded( 'openssl' ) ) {
        deactivate_plugins( plugin_basename( __FILE__ ) );
        wp_die(
            'Qwoo Core requires the <strong>OpenSSL PHP extension</strong>, which is not enabled on your server. ' .
            'Please contact your host to enable it.',
            'Plugin Activation Error',
            [ 'back_link' => true ]
        );
    }
}

define( 'QWOO_PATH',            plugin_dir_path( __FILE__ ) );
define( 'QWOO_URL',             plugin_dir_url( __FILE__ ) );
//define( 'QWOO_VERSION',         '1.0.20' );
define( 'QWOO_VERSION',         time() );
define( 'QWOO_FIREBASE_SA_PATH', WP_CONTENT_DIR . '/private/firebase-service-account.json' );

/**
 * Get (or lazily generate) the secret used to authorize the external
 * cron hit on cron/abandoned-cart.php. Get-or-create rather than
 * activation-only, so existing installs pick one up automatically on
 * next load too — no re-activation required after an update.
 */
function qwoo_get_cron_secret() {
    $secret = get_option( 'qwoo_cron_secret' );
    if ( empty( $secret ) ) {
        $secret = wp_generate_password( 32, false );
        update_option( 'qwoo_cron_secret', $secret, false );
    }
    return $secret;
}

/**
 * Full, ready-to-paste URL for the external cron job — shown in the
 * admin settings screen so the user never has to construct or type
 * the secret themselves.
 */
function qwoo_get_cron_url() {
    return add_query_arg( 'secret', qwoo_get_cron_secret(), QWOO_URL . 'cron/abandoned-cart.php' );
}

// ── Core includes ──
require_once QWOO_PATH . 'includes/class-i18n.php';
require_once QWOO_PATH . 'includes/class-store-language.php';
require_once QWOO_PATH . 'includes/class-translations.php';
require_once QWOO_PATH . 'includes/class-swatches.php';
require_once QWOO_PATH . 'includes/class-attribute-order.php';
require_once QWOO_PATH . 'includes/security.php';
require_once QWOO_PATH . 'includes/rate-limiter.php';
require_once QWOO_PATH . 'includes/auth.php';
require_once QWOO_PATH . 'includes/rest-api.php';
require_once QWOO_PATH . 'includes/class-seo.php';
require_once QWOO_PATH . 'includes/woocommerce-headless.php';
require_once QWOO_PATH . 'includes/push-notifications.php';
require_once QWOO_PATH . 'includes/class-push.php';
require_once QWOO_PATH . 'includes/class-job-pulse.php';
require_once QWOO_PATH . 'includes/class-push-engine.php';
require_once QWOO_PATH . 'includes/class-analytics.php';
require_once QWOO_PATH . 'includes/class-webhooks.php';
require_once QWOO_PATH . 'includes/class-email-render.php';
require_once QWOO_PATH . 'includes/class-store-emails.php';
require_once QWOO_PATH . 'includes/class-email-marketing.php';
require_once QWOO_PATH . 'includes/class-gift-cards.php';
require_once QWOO_PATH . 'includes/class-product-list-rules.php';
require_once QWOO_PATH . 'includes/class-automations.php';
require_once QWOO_PATH . 'includes/class-personalization.php';
require_once QWOO_PATH . 'includes/class-product-feed.php';
require_once QWOO_PATH . 'includes/class-back-in-stock.php';
require_once QWOO_PATH . 'includes/class-file-trim.php';
require_once QWOO_PATH . 'includes/class-demo-store.php';
require_once QWOO_PATH . 'includes/admin-options.php';

// ── Admin settings ──
require_once QWOO_PATH . 'includes/class-technical-settings.php';
require_once QWOO_PATH . 'includes/class-svg-sanitizer.php';
require_once QWOO_PATH . 'includes/class-platform-connection.php';
require_once QWOO_PATH . 'includes/class-site-content.php';
require_once QWOO_PATH . 'includes/class-content-stamp.php';
require_once QWOO_PATH . 'includes/class-brand-fonts.php';
require_once QWOO_PATH . 'includes/trait-platform-growth.php';
require_once QWOO_PATH . 'includes/trait-platform-payments.php';
require_once QWOO_PATH . 'includes/class-grow.php';
require_once QWOO_PATH . 'includes/class-cardcom.php';
require_once QWOO_PATH . 'includes/class-payplus.php';
require_once QWOO_PATH . 'includes/class-paypal.php';
// Every payment page is followed until its answer is known (lost notices, two pages, cancelled orders, lost refunds).
require_once QWOO_PATH . 'includes/class-pay-watch.php';
require_once QWOO_PATH . 'includes/class-couriers.php';
require_once QWOO_PATH . 'includes/class-courier-hfd.php';
require_once QWOO_PATH . 'includes/class-courier-lionwheel.php';
require_once QWOO_PATH . 'includes/class-courier-israel-post.php';
require_once QWOO_PATH . 'includes/trait-platform-couriers.php';
require_once QWOO_PATH . 'includes/trait-platform-coupons.php';
require_once QWOO_PATH . 'includes/trait-platform-attributes.php';
require_once QWOO_PATH . 'includes/trait-platform-media.php';
require_once QWOO_PATH . 'includes/class-media-support.php';
require_once QWOO_PATH . 'includes/class-webp.php';
require_once QWOO_PATH . 'includes/trait-platform-product-tools.php';
require_once QWOO_PATH . 'includes/class-product-extras.php';
require_once QWOO_PATH . 'includes/class-product-fields.php';
require_once QWOO_PATH . 'includes/class-model-3d.php';
// Openly Courses (2026-12-11): courses sold as products, lessons, access, progress.
require_once QWOO_PATH . 'includes/class-courses.php';
// Subscriptions for any product (2026-12-12): plans per product / variation, renewals as orders, pay links.
require_once QWOO_PATH . 'includes/class-subscriptions.php';
// Deals (2026-12-14): price rules that apply in the cart by themselves (buy X get Y, steps, bundles, spend and get, free shipping).
require_once QWOO_PATH . 'includes/class-deals.php';
require_once QWOO_PATH . 'includes/class-zero-price.php';
require_once QWOO_PATH . 'includes/class-currency-show.php';
require_once QWOO_PATH . 'includes/class-sample-products.php';
require_once QWOO_PATH . 'includes/class-shop-mode.php';
require_once QWOO_PATH . 'includes/class-accessibility.php';
require_once QWOO_PATH . 'includes/class-floating-buttons.php';
require_once QWOO_PATH . 'includes/class-moved-customers.php';
require_once QWOO_PATH . 'includes/trait-platform-customers.php';
require_once QWOO_PATH . 'includes/trait-platform-reviews.php';
require_once QWOO_PATH . 'includes/trait-platform-exports.php';
require_once QWOO_PATH . 'includes/trait-platform-watch.php';
require_once QWOO_PATH . 'includes/class-owner-alerts.php';
require_once QWOO_PATH . 'includes/class-inbox.php';
require_once QWOO_PATH . 'includes/class-appointments.php';
require_once QWOO_PATH . 'includes/class-appointments-shop.php';
require_once QWOO_PATH . 'includes/class-events.php';
require_once QWOO_PATH . 'includes/class-reviews.php';
require_once QWOO_PATH . 'includes/trait-platform-blog.php';
require_once QWOO_PATH . 'includes/class-migration.php';
require_once QWOO_PATH . 'includes/trait-platform-migration.php';
require_once QWOO_PATH . 'includes/class-store-package.php';
require_once QWOO_PATH . 'includes/class-import-snapshot.php';
require_once QWOO_PATH . 'includes/class-import-lock.php';
require_once QWOO_PATH . 'includes/trait-platform-package.php';
require_once QWOO_PATH . 'includes/class-blog.php';
require_once QWOO_PATH . 'includes/class-blog-authors.php';
require_once QWOO_PATH . 'includes/class-checkout-extras.php';
require_once QWOO_PATH . 'includes/class-cart-extras.php';
require_once QWOO_PATH . 'includes/class-account-signup.php';
require_once QWOO_PATH . 'includes/class-social-login.php';
require_once QWOO_PATH . 'includes/class-store-visibility.php';
require_once QWOO_PATH . 'includes/class-store-suspension.php';
require_once QWOO_PATH . 'includes/class-gallery-demo.php';
require_once QWOO_PATH . 'includes/class-custom-code.php';
require_once QWOO_PATH . 'includes/class-consent-log.php';
require_once QWOO_PATH . 'includes/class-account-deletion.php';
require_once QWOO_PATH . 'includes/class-saved-addresses.php';
require_once QWOO_PATH . 'includes/class-platform-dashboard.php';
require_once QWOO_PATH . 'includes/class-platform-hardening.php';
require_once QWOO_PATH . 'includes/class-shop-settings.php';

// Instantiate technical settings (registers AJAX hooks etc.)
new Qwoo_Technical_Settings();
// The shopper's browser name, before WooCommerce or anything else reads it.
Qwoo_Technical_Settings::restore_client_user_agent();

// qwoo's messages and emails in the store's language.
Qwoo_I18n::init();
Qwoo_Translations::init();
Qwoo_Attribute_Order::init();
