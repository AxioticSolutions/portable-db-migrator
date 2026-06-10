<?php
/**
 * Filesystem helpers: create and protect the backup directory.
 *
 * Dumps contain everything in your database (password hashes, secret keys,
 * private content), so they must NEVER be directly downloadable over HTTP.
 * We store them inside wp-content/uploads/pdm-backups and lock that folder
 * down with .htaccess (Apache), web.config (IIS) and an index.php guard.
 * Files are only ever served back through an authenticated PHP handler.
 *
 * @package PortableDbMigrator
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PDM_Filesystem {

	/**
	 * Absolute path to the backup directory (with trailing slash).
	 *
	 * @return string
	 */
	public static function backup_dir() {
		$uploads = wp_upload_dir();
		return trailingslashit( $uploads['basedir'] ) . PDM_BACKUP_DIRNAME . '/';
	}

	/**
	 * Create the backup directory and write the protection files.
	 *
	 * @return string|WP_Error Path on success, WP_Error on failure.
	 */
	public static function ensure_backup_dir() {
		$dir = self::backup_dir();

		if ( ! wp_mkdir_p( $dir ) ) {
			return new WP_Error( 'pdm_mkdir', __( 'Could not create the backup directory.', 'portable-db-migrator' ) );
		}

		// Apache: deny all direct access.
		$htaccess = $dir . '.htaccess';
		if ( ! file_exists( $htaccess ) ) {
			$rules  = "# Portable DB Migrator - deny direct access to backups\n";
			$rules .= "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n";
			$rules .= "<IfModule !mod_authz_core.c>\n  Order allow,deny\n  Deny from all\n</IfModule>\n";
			@file_put_contents( $htaccess, $rules );
		}

		// IIS: deny all direct access.
		$webconfig = $dir . 'web.config';
		if ( ! file_exists( $webconfig ) ) {
			$xml  = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n";
			$xml .= "<configuration>\n  <system.webServer>\n    <authorization>\n";
			$xml .= "      <deny users=\"*\" />\n";
			$xml .= "    </authorization>\n  </system.webServer>\n</configuration>\n";
			@file_put_contents( $webconfig, $xml );
		}

		// Nginx and "no .htaccess" servers: a directory-listing / direct-hit guard.
		$index = $dir . 'index.php';
		if ( ! file_exists( $index ) ) {
			@file_put_contents( $index, "<?php\n// Silence is golden.\n" );
		}

		return $dir;
	}

	/**
	 * Glob every dump file (compressed or plain) in the backup dir.
	 *
	 * @return string[] Absolute paths.
	 */
	public static function dump_files() {
		$dir = self::backup_dir();
		return array_merge(
			(array) glob( $dir . '*.zip' ),
			(array) glob( $dir . '*.sql' )
		);
	}

	/**
	 * Delete every dump except (optionally) one to keep.
	 *
	 * Used to enforce the "only one dump at a time" policy. Protection files
	 * (.htaccess, web.config, index.php) are never touched.
	 *
	 * @param string $except Basename or path of the dump to preserve.
	 * @return int Number of files deleted.
	 */
	public static function purge_dumps( $except = '' ) {
		$keep    = '' !== $except ? basename( $except ) : '';
		$deleted = 0;

		foreach ( self::dump_files() as $file ) {
			if ( '' !== $keep && basename( $file ) === $keep ) {
				continue;
			}
			if ( @unlink( $file ) ) { // phpcs:ignore
				$deleted++;
			}
		}

		return $deleted;
	}

	/**
	 * List existing backup files, newest first.
	 *
	 * @return array[] Each: name, path, size, mtime.
	 */
	public static function list_backups() {
		$files = self::dump_files();
		$out   = array();

		if ( ! is_array( $files ) ) {
			return $out;
		}

		foreach ( $files as $path ) {
			$out[] = array(
				'name'  => basename( $path ),
				'path'  => $path,
				'size'  => filesize( $path ),
				'mtime' => filemtime( $path ),
			);
		}

		usort(
			$out,
			static function ( $a, $b ) {
				return $b['mtime'] <=> $a['mtime'];
			}
		);

		return $out;
	}

	/**
	 * Resolve a user-supplied file name to a safe path inside the backup dir.
	 *
	 * Prevents directory traversal: only a bare *.sql basename living directly
	 * inside the backup directory is ever returned.
	 *
	 * @param string $name Requested file name.
	 * @return string|false Absolute path or false if invalid/missing.
	 */
	public static function safe_path( $name ) {
		$name = basename( wp_unslash( $name ) );
		$ext  = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );

		if ( '' === $name || ! in_array( $ext, array( 'sql', 'zip' ), true ) ) {
			return false;
		}

		$dir  = self::backup_dir();
		$path = $dir . $name;

		// Make sure the resolved real path is genuinely inside the backup dir.
		$real_dir  = realpath( $dir );
		$real_path = realpath( $path );

		if ( false === $real_path || false === $real_dir ) {
			return false;
		}

		if ( 0 !== strpos( $real_path, $real_dir ) ) {
			return false;
		}

		return $real_path;
	}

	/**
	 * Human-readable file size.
	 *
	 * @param int $bytes Size in bytes.
	 * @return string
	 */
	public static function format_size( $bytes ) {
		return size_format( $bytes, 2 );
	}
}
