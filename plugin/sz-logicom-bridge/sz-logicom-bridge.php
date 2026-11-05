<?php
/**
 * Plugin Name: Social-Zeal Logicom Bridge — Test Preview
 * Plugin URI: https://social-zeal.gr
 * Description: Ανεξάρτητη γέφυρα Logicom με Demo/Staging, παραγωγή XML και ιστορικό. Αποκλειστικά για δοκιμές.
 * Version: 0.1.0-preview.1
 * Requires at least: 6.2
 * Requires PHP: 8.3
 * Author: SOCIAL-ZEAL.GR
 * Author URI: https://social-zeal.gr
 * License: GPL-2.0-or-later
 * Text Domain: sz-logicom-bridge
 * Update URI: false
 */
defined('ABSPATH') || exit;
define('SZ_LOGICOM_FILE', __FILE__);
define('SZ_LOGICOM_VERSION', '0.1.0-preview.1');
require_once __DIR__ . '/includes/shared-admin.php';
require_once __DIR__ . '/includes/license.php';
require_once __DIR__ . '/includes/vault.php';
require_once __DIR__ . '/includes/catalog.php';
require_once __DIR__ . '/includes/api.php';
require_once __DIR__ . '/includes/bridge.php';
require_once __DIR__ . '/includes/admin.php';
register_activation_hook(__FILE__, array('SZ_Logicom_Bridge', 'activate'));
register_deactivation_hook(__FILE__, array('SZ_Logicom_Bridge', 'deactivate'));
SZ_Logicom_Bridge::boot();
SZ_Logicom_Admin::boot();
