<?php
/**
 * Openly booking core: loads the port interface and the engine once (a store and the platform
 * each load their own copy). The source is qwoo-core-platform lib/booking-core; the platform's
 * copy (qwoo-platform/includes/booking-core) is written by qwoo-dev/tools/sync-booking-core.mjs
 * with VERSION + SHA256SUMS. Never edit the copy.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! interface_exists( 'Openly_Bk_Port', false ) ) require_once __DIR__ . '/interface-openly-bk-port.php';
if ( ! class_exists( 'Openly_Bk', false ) ) require_once __DIR__ . '/class-openly-bk.php';
