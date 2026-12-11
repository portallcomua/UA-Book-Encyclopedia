<?php
/**
 * Plugin Name: UA Book Encyclopedia
 * Plugin URI: https://github.com/portallcomua/UA-Book-Encyclopedia
 * Description: Книжкова енциклопедія BookMarket: автоматичні сторінки книг з оголошень, описи, переказ сюжету, крилаті фрази з поясненням, екранізації з /films/, перелінковка та пошук. Працює без платних API; ключ AI — для вищої якості.
 * Version: 1.3.8
 * Update URI: https://github.com/portallcomua/UA-Book-Encyclopedia
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Author: UAServer
 * Author URI: https://uaserver.pp.ua/
 * License: GPLv2 or later
 * Text Domain: ua-book-encyclopedia
 * Domain Path: /languages
 */
if (!defined('ABSPATH')) { exit; }

define('UABE_VERSION', '1.3.8');
define('UABE_FILE', __FILE__);
define('UABE_PATH', plugin_dir_path(__FILE__));
define('UABE_URL', plugin_dir_url(__FILE__));
if (!defined('UABE_EDITION')) { define('UABE_EDITION', 'pro'); }
if (!defined('UABE_REPO')) { define('UABE_REPO', 'portallcomua/UA-Book-Encyclopedia'); }

require_once UABE_PATH . 'includes/class-uabe-ai.php';
require_once UABE_PATH . 'includes/class-uabe-sources.php';
require_once UABE_PATH . 'includes/class-uabe-render.php';
require_once UABE_PATH . 'includes/class-uabe-admin.php';
require_once UABE_PATH . 'includes/class-uabe-core.php';
if (UABE_EDITION !== 'wporg') {
    if (file_exists(UABE_PATH . 'includes/class-uabe-paybox.php')) { require_once UABE_PATH . 'includes/class-uabe-paybox.php'; }
    if (file_exists(UABE_PATH . 'includes/class-uabe-updater.php')) { require_once UABE_PATH . 'includes/class-uabe-updater.php'; }
}
add_action('plugins_loaded', array('UABE_Core', 'init'), 10);
if (UABE_EDITION !== 'wporg') {
    // These modules were loaded but their init() methods were never registered: without
    // this hook WordPress cannot discover GitHub updates and Pay Box cannot register its service.
    if (class_exists('UABE_PayBox')) { add_action('plugins_loaded', array('UABE_PayBox', 'init'), 30); }
    if (class_exists('UABE_Updater')) { add_action('plugins_loaded', array('UABE_Updater', 'init'), 30); }
}
register_activation_hook(__FILE__, array('UABE_Core', 'activate'));
register_deactivation_hook(__FILE__, array('UABE_Core', 'deactivate'));
