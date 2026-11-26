<?php
/**
 * Plugin Name: BaseOS Connect
 * Description: Kết nối website với Base OS trong một lần bấm — bài duyệt xong tự đăng lên WordPress.
 * Version: 1.0.0
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Author: BaseOS
 * Text Domain: baseos-connector
 * Plugin URI: https://baseos.net/connect
 */

if (! defined('ABSPATH')) {
    exit;
}

define('BASEOS_CONNECTOR_VERSION', '1.0.0');
define('BASEOS_CONNECTOR_FILE', __FILE__);
define('BASEOS_CONNECTOR_DIR', plugin_dir_path(__FILE__));

if (file_exists(BASEOS_CONNECTOR_DIR.'baseos-config.php')) {
    require_once BASEOS_CONNECTOR_DIR.'baseos-config.php';
}

require_once BASEOS_CONNECTOR_DIR.'includes/class-baseos-crypto.php';
require_once BASEOS_CONNECTOR_DIR.'includes/class-baseos-signer.php';
require_once BASEOS_CONNECTOR_DIR.'includes/class-baseos-idempotency.php';
require_once BASEOS_CONNECTOR_DIR.'includes/class-baseos-repository.php';
require_once BASEOS_CONNECTOR_DIR.'includes/class-baseos-rest.php';
require_once BASEOS_CONNECTOR_DIR.'includes/class-baseos-admin.php';
require_once BASEOS_CONNECTOR_DIR.'includes/class-baseos-events.php';

register_activation_hook(__FILE__, static function () {
    BaseOS_Idempotency::install();
    BaseOS_Admin::activate();
});

add_action('plugins_loaded', static function () {
    BaseOS_REST::init();
    BaseOS_Admin::init();
    BaseOS_Events::init();
});
