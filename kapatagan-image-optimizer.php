<?php
/**
 * Plugin Name:       Kapatagan Image Optimizer
 * Plugin URI:        https://kapatagan.dev/projects/image-optimizer/
 * Description:       Makes images smaller on your own server, with WebP and AVIF copies and backups of the originals. Free; nothing leaves your site.
 * Version:           1.0.6
 * Requires at least: 6.5
 * Requires PHP:      8.0
 * Author:            Kapatagan
 * Author URI:        https://kapatagan.dev/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       kapatagan-image-optimizer
 * Domain Path:       /languages
 *
 * @package Kapatagan_Image_Optimizer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'KIMO_VERSION', '1.0.6' );
define( 'KIMO_DB_VERSION', '9' ); // 3: never-serve table (0.4.7). 4: verified move (0.4.9). 5: column check (0.4.10/0.4.11). 6: backups folder move (1.0.1). 7: rewrite pause (1.0.2). 8: rewrite rules require the original (1.0.3). 9: server rewrite removed (1.0.4).
define( 'KIMO_FILE', __FILE__ );
define( 'KIMO_DIR', plugin_dir_path( __FILE__ ) );
define( 'KIMO_URL', plugin_dir_url( __FILE__ ) );
define( 'KIMO_SLUG', 'kapatagan-image-optimizer' );

require_once KIMO_DIR . 'includes/class-kimo-lock.php';
require_once KIMO_DIR . 'includes/class-kimo-store.php';
require_once KIMO_DIR . 'includes/class-kimo-environment.php';
require_once KIMO_DIR . 'includes/class-kimo-benchmark.php';
require_once KIMO_DIR . 'includes/class-kimo-profile.php';
require_once KIMO_DIR . 'includes/class-kimo-inventory.php';
require_once KIMO_DIR . 'includes/class-kimo-space.php';
require_once KIMO_DIR . 'includes/class-kimo-codec.php';
require_once KIMO_DIR . 'includes/class-kimo-quality.php';
require_once KIMO_DIR . 'includes/class-kimo-optimizer.php';
require_once KIMO_DIR . 'includes/class-kimo-bulk.php';
require_once KIMO_DIR . 'includes/class-kimo-backups.php';
require_once KIMO_DIR . 'includes/class-kimo-delivery.php';
require_once KIMO_DIR . 'includes/class-kimo-plugin.php';

if ( is_admin() ) {
	require_once KIMO_DIR . 'includes/class-kimo-admin.php';
	require_once KIMO_DIR . 'includes/class-kimo-media.php';
}

register_activation_hook( __FILE__, array( 'KIMO_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'KIMO_Plugin', 'deactivate' ) );

KIMO_Plugin::init();
