<?php
/**
 * Plugin Name: [nx] KiotViet – Stock sync (SKU)
 * Description: One-way KiotViet → WooCommerce stock QUANTITY sync, matched by SKU. Never touches name, price, category, images or publish status. Webhook + scheduled poll + change log + rollback.
 * Version: 1.3.0
 * Author: Phúc Thái Tech
 * Text Domain: nx-kv-stock
 */

defined('ABSPATH') || exit;

define('NX_KVS_VERSION', '1.3.0');
define('NX_KVS_PATH', plugin_dir_path(__FILE__));

require_once NX_KVS_PATH . 'includes/class-config.php';
require_once NX_KVS_PATH . 'includes/class-api.php';
require_once NX_KVS_PATH . 'includes/class-sync.php';
require_once NX_KVS_PATH . 'includes/class-convert.php';
require_once NX_KVS_PATH . 'includes/class-webhook.php';
require_once NX_KVS_PATH . 'includes/class-admin.php';

register_activation_hook(__FILE__, ['NX_KVS_Sync', 'install']);

add_action('plugins_loaded', static function () {
    if (!class_exists('WooCommerce')) {
        return;
    }
    NX_KVS_Webhook::register();
    NX_KVS_Admin::register();
    NX_KVS_Sync::register();
});

if (defined('WP_CLI') && WP_CLI) {
    require_once NX_KVS_PATH . 'includes/class-cli.php';
}
