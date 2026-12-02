<?php
/**
 * Openly pay core: the payment providers' APIs with no WooCommerce and no orders (Openly Bookings phase 3).
 *
 *   Openly_Pay                 the provider list + what every provider answers (see its doc)
 *   Openly_Pay_Grow            Grow (Meshulam) Light API: createPaymentProcess / getPaymentProcessInfo / approveTransaction / refundTransaction
 *   Openly_Pay_Cardcom         Cardcom API v11: LowProfile/Create / LowProfile/GetLpResult / Transactions/RefundByTransactionId
 *
 * A store's Qwoo_Grow / Qwoo_Cardcom (WooCommerce orders) and the platform's QP_Bk_Pay (bookings) both call these.
 * The source is qwoo-core-platform lib/booking-core/pay; the platform's copy is written by
 * qwoo-dev/tools/sync-booking-core.mjs. Never edit the copy.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! class_exists( 'Openly_Pay', false ) ) require_once __DIR__ . '/class-openly-pay.php';
if ( ! class_exists( 'Openly_Pay_Grow', false ) ) require_once __DIR__ . '/class-openly-pay-grow.php';
if ( ! class_exists( 'Openly_Pay_Cardcom', false ) ) require_once __DIR__ . '/class-openly-pay-cardcom.php';
