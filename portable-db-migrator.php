<?php
/**
 * Plugin Name:       Portable DB Migrator
 * Plugin URI:        https://axioticsolutions.com/portable-db-migrator
 * Description:        Export your WordPress database to a protected backup file and import it into another site, with automatic, serialization-safe rewriting of URLs, file paths and table prefixes.
 * Version:           1.0.0
 * Requires at least: 5.6
 * Requires PHP:      7.2
 * Author:            Axiotic Solutions
 * Author URI:        https://axioticsolutions.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       portable-db-migrator
 *
 * @package PortableDbMigrator
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PDM_VERSION', '1.0.0' );
define( 'PDM_PLUGIN_FILE', __FILE__ );
define( 'PDM_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'PDM_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

/** Sub-directory (inside wp-content/uploads) where dumps are stored. */
define( 'PDM_BACKUP_DIRNAME', 'pdm-backups' );

/** Slug of the admin settings page. */
define( 'PDM_PAGE_SLUG', 'portable-db-migrator' );

require_once PDM_PLUGIN_DIR . 'includes/class-pdm-filesystem.php';
require_once PDM_PLUGIN_DIR . 'includes/class-pdm-replacer.php';
require_once PDM_PLUGIN_DIR . 'includes/class-pdm-exporter.php';
require_once PDM_PLUGIN_DIR . 'includes/class-pdm-importer.php';
require_once PDM_PLUGIN_DIR . 'includes/class-pdm-admin.php';

/**
 * On activation, make sure the protected backup directory exists.
 */
function pdm_activate() {
	PDM_Filesystem::ensure_backup_dir();
}
register_activation_hook( __FILE__, 'pdm_activate' );

/**
 * Load translations.
 */
function pdm_load_textdomain() {
	load_plugin_textdomain( 'portable-db-migrator', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
}
add_action( 'init', 'pdm_load_textdomain' );

/**
 * Boot the plugin.
 */
function pdm_init() {
	new PDM_Admin();
}
add_action( 'plugins_loaded', 'pdm_init' );
