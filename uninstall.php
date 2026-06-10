<?php
/**
 * Uninstall handler.
 *
 * Removes the protected backup directory and all dumps inside it. Runs only
 * when the user deletes the plugin from the WordPress admin.
 *
 * @package PortableDbMigrator
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$uploads = wp_upload_dir();
$dir     = trailingslashit( $uploads['basedir'] ) . 'pdm-backups';

if ( is_dir( $dir ) ) {
	$files = glob( $dir . '/*' );
	if ( is_array( $files ) ) {
		foreach ( $files as $file ) {
			if ( is_file( $file ) ) {
				@unlink( $file ); // phpcs:ignore
			}
		}
	}
	@rmdir( $dir ); // phpcs:ignore
}
