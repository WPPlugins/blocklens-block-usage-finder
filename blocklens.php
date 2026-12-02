<?php
/**
 * Plugin Name:       BlockLens – Block Usage Finder
 * Description:       See which blocks your content uses, how often, and exactly where — including blocks whose plugin is no longer active. No external requests, no tracking.
 * Version:           0.1.1
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Author:            Unkel Ventures
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       blocklens-block-usage-finder
 *
 * @package BlockLens
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'BLOCKLENS_VERSION', '0.1.1' );
define( 'BLOCKLENS_DB_VERSION', '1' );
define( 'BLOCKLENS_FILE', __FILE__ );
define( 'BLOCKLENS_DIR', plugin_dir_path( __FILE__ ) );
define( 'BLOCKLENS_URL', plugin_dir_url( __FILE__ ) );

require_once BLOCKLENS_DIR . 'includes/class-blocklens-index.php';
require_once BLOCKLENS_DIR . 'includes/class-blocklens-scanner.php';
require_once BLOCKLENS_DIR . 'includes/class-blocklens-admin.php';

register_activation_hook( __FILE__, array( 'BlockLens_Index', 'install' ) );

add_action( 'plugins_loaded', 'blocklens_bootstrap' );

/**
 * Boots the plugin.
 */
function blocklens_bootstrap() {
	if ( get_option( 'blocklens_db_version' ) !== BLOCKLENS_DB_VERSION ) {
		BlockLens_Index::install();
	}

	$scanner = new BlockLens_Scanner();
	$scanner->register_hooks();

	if ( is_admin() ) {
		$admin = new BlockLens_Admin( $scanner );
		$admin->register_hooks();
	}
}
