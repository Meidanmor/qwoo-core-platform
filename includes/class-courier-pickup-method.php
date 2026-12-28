<?php
if ( ! defined( 'ABSPATH' ) ) exit;

// Moved to shop/ (2026-12-28). Only for a request that started on the version before the move and loads this file after
// the update. Can go one release later.
if ( QWOO_HAS_SHOP ) require_once QWOO_PATH . 'shop/class-courier-pickup-method.php';
