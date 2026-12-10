<?php
/**
 * Plugin Name: UA Book Encyclopedia
 * Plugin URI: https://github.com/portallcomua/UA-Book-Encyclopedia
 * Description: Книжкова енциклопедія BookMarket, автоматичне об'єднання оголошень, сторінки книг, екранізації та крилаті фрази.
 * Version: 1.1.3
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

define('UABE_VERSION', '1.1.3');
define('UABE_FILE', __FILE__);
define('UABE_PATH', plugin_dir_path(__FILE__));
define('UABE_URL', plugin_dir_url(__FILE__));
if (!defined('UABE_EDITION')) { define('UABE_EDITION', 'pro'); }
if (!defined('UABE_REPO')) { define('UABE_REPO', 'portallcomua/UA-Book-Encyclopedia'); }

require_once UABE_PATH . 'includes/class-uabe-core.php';
if (UABE_EDITION !== 'wporg') {
    require_once UABE_PATH . 'includes/class-uabe-paybox.php';
    require_once UABE_PATH . 'includes/class-uabe-updater.php';
}
add_action('plugins_loaded', array('UABE_Core', 'init'));
register_activation_hook(__FILE__, array('UABE_Core', 'activate'));
register_deactivation_hook(__FILE__, array('UABE_Core', 'deactivate'));
