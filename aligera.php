<?php
/**
 * Plugin Name: Aligera
 * Description: Comprime, redimensiona y convierte las imágenes a WebP y AVIF en tu servidor. Encuentra fotos repetidas o sin uso y las guarda en una papelera recuperable.
 * Version: 1.0.3
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Author: Aligera
 * Text Domain: aligera
 * License: GPL-2.0-or-later
 */

if (!defined('ABSPATH')) {
	exit;
}

define('ALIGERA_VERSION', '1.0.3');
define('ALIGERA_FILE', __FILE__);
define('ALIGERA_DIR', plugin_dir_path(__FILE__));
define('ALIGERA_URL', plugin_dir_url(__FILE__));

require_once ALIGERA_DIR . 'includes/class-formats.php';
require_once ALIGERA_DIR . 'includes/class-files.php';
require_once ALIGERA_DIR . 'includes/class-settings.php';
require_once ALIGERA_DIR . 'includes/class-engine.php';
require_once ALIGERA_DIR . 'includes/class-backup.php';
require_once ALIGERA_DIR . 'includes/class-locks.php';
require_once ALIGERA_DIR . 'includes/class-stats.php';
require_once ALIGERA_DIR . 'includes/class-optimizer.php';
require_once ALIGERA_DIR . 'includes/class-delivery.php';
require_once ALIGERA_DIR . 'includes/class-scanner.php';
require_once ALIGERA_DIR . 'includes/class-quarantine.php';
require_once ALIGERA_DIR . 'admin/class-ajax.php';
require_once ALIGERA_DIR . 'admin/class-admin.php';
require_once ALIGERA_DIR . 'includes/class-plugin.php';

register_activation_hook(__FILE__, array('Aligera_Plugin', 'activate'));
add_action('plugins_loaded', array('Aligera_Plugin', 'init'));
