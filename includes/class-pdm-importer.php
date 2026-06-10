<?php
/**
 * Database importer.
 *
 * Streams the .sql dump in chunks (memory-safe), splitting it into statements
 * with a quote-aware tokenizer, then:
 *
 *   1. Rewrites the source table prefix to the destination prefix (table
 *      identifiers only — never data).
 *   2. Executes each statement.
 *   3. Runs a serialization-safe find & replace for the source -> destination
 *      site URL, home URL and absolute path (read from the dump's metadata).
 *   4. Fixes prefix-dependent option / usermeta keys so user roles survive.
 *
 * @package PortableDbMigrator
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PDM_Importer {

	/** @var wpdb */
	protected $wpdb;

	/** Bytes read per chunk. */
	const CHUNK = 1048576; // 1 MB.

	/** @var int Statements executed. */
	public $statements = 0;

	/** @var array Errors encountered (string messages). */
	public $errors = array();

	/** @var array Parsed @pdm metadata from the dump header. */
	public $meta = array();

	public function __construct() {
		global $wpdb;
		$this->wpdb = $wpdb;
	}

	/**
	 * Import a dump file (.sql or .zip).
	 *
	 * @param string $path           Absolute path to the .sql or .zip file.
	 * @param bool   $rewrite_guids  Whether to also rewrite post GUIDs.
	 * @return true|WP_Error
	 */
	public function import( $path, $rewrite_guids = false ) {
		if ( ! is_readable( $path ) ) {
			return new WP_Error( 'pdm_unreadable', __( 'The dump file could not be read.', 'portable-db-migrator' ) );
		}

		// A .zip is unpacked to a temporary .sql we delete afterwards.
		$resolved = $this->resolve_sql_path( $path );
		if ( is_wp_error( $resolved ) ) {
			return $resolved;
		}

		$result = $this->run_import( $resolved['path'], $rewrite_guids );

		if ( $resolved['cleanup'] && file_exists( $resolved['path'] ) ) {
			@unlink( $resolved['path'] ); // phpcs:ignore
		}

		return $result;
	}

	/**
	 * If $path is a .zip, extract the contained .sql to a temp file.
	 *
	 * @param string $path Dump path.
	 * @return array|WP_Error array( 'path' => sql_path, 'cleanup' => bool ).
	 */
	protected function resolve_sql_path( $path ) {
		if ( '.zip' !== strtolower( substr( $path, -4 ) ) ) {
			return array(
				'path'    => $path,
				'cleanup' => false,
			);
		}

		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'pdm_zip', __( 'This server cannot read .zip files (ZipArchive is missing). Please upload an uncompressed .sql file.', 'portable-db-migrator' ) );
		}

		$zip = new ZipArchive();
		if ( true !== $zip->open( $path ) ) {
			return new WP_Error( 'pdm_zip', __( 'Could not open the .zip archive.', 'portable-db-migrator' ) );
		}

		$entry = '';
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$name = $zip->getNameIndex( $i );
			if ( '.sql' === strtolower( substr( $name, -4 ) ) ) {
				$entry = $name;
				break;
			}
		}

		if ( '' === $entry ) {
			$zip->close();
			return new WP_Error( 'pdm_zip', __( 'No .sql file was found inside the archive.', 'portable-db-migrator' ) );
		}

		$tmp = trailingslashit( get_temp_dir() ) . 'pdm-import-' . wp_generate_password( 10, false ) . '.sql';
		$src = $zip->getStream( $entry );
		$dst = $src ? @fopen( $tmp, 'wb' ) : false; // phpcs:ignore

		if ( ! $src || ! $dst ) {
			if ( $src ) {
				fclose( $src );
			}
			$zip->close();
			return new WP_Error( 'pdm_zip', __( 'Could not extract the .sql file from the archive.', 'portable-db-migrator' ) );
		}

		stream_copy_to_stream( $src, $dst );
		fclose( $dst );
		fclose( $src );
		$zip->close();

		return array(
			'path'    => $tmp,
			'cleanup' => true,
		);
	}

	/**
	 * Import an uncompressed .sql file.
	 *
	 * @param string $path          Absolute path to the .sql file.
	 * @param bool   $rewrite_guids Whether to also rewrite post GUIDs.
	 * @return true|WP_Error
	 */
	protected function run_import( $path, $rewrite_guids = false ) {
		@set_time_limit( 0 ); // phpcs:ignore
		wp_raise_memory_limit( 'admin' );

		$this->meta = $this->read_meta( $path );

		$source_prefix = isset( $this->meta['prefix'] ) ? $this->meta['prefix'] : $this->wpdb->base_prefix;
		$target_prefix = $this->wpdb->base_prefix;

		$fh = @fopen( $path, 'rb' ); // phpcs:ignore
		if ( ! $fh ) {
			return new WP_Error( 'pdm_open', __( 'Could not open the dump file.', 'portable-db-migrator' ) );
		}

		$this->wpdb->query( 'SET FOREIGN_KEY_CHECKS=0' );

		$this->stream_statements(
			$fh,
			function ( $statement ) use ( $source_prefix, $target_prefix ) {
				$statement = $this->strip_comment_lines( $statement );
				if ( '' === trim( $statement ) ) {
					return;
				}

				if ( $source_prefix !== $target_prefix ) {
					$statement = $this->rewrite_prefix( $statement, $source_prefix, $target_prefix );
				}

				$result = $this->wpdb->query( $statement );
				if ( false === $result ) {
					$this->errors[] = $this->wpdb->last_error;
				} else {
					$this->statements++;
				}
			}
		);

		fclose( $fh );

		$this->wpdb->query( 'SET FOREIGN_KEY_CHECKS=1' );

		// Post-import rewrites on the freshly imported data.
		$this->fix_prefix_keys( $source_prefix, $target_prefix );
		$this->rewrite_urls_and_paths( $target_prefix, $rewrite_guids );

		// Flush caches so the running site sees the new data.
		wp_cache_flush();

		if ( ! empty( $this->errors ) ) {
			return new WP_Error(
				'pdm_import_errors',
				sprintf(
					/* translators: %d: number of SQL errors. */
					_n( 'Import finished with %d SQL error.', 'Import finished with %d SQL errors.', count( $this->errors ), 'portable-db-migrator' ),
					count( $this->errors )
				),
				$this->errors
			);
		}

		return true;
	}

	/**
	 * Read the @pdm metadata comment lines from the top of the dump.
	 *
	 * @param string $path File path.
	 * @return array
	 */
	protected function read_meta( $path ) {
		$meta = array();
		$fh   = @fopen( $path, 'rb' ); // phpcs:ignore
		if ( ! $fh ) {
			return $meta;
		}

		$lines = 0;
		while ( ( $line = fgets( $fh ) ) !== false && $lines < 50 ) {
			$lines++;
			if ( preg_match( '/^--\s*@pdm\s+([a-z_]+):\s*(.*)$/i', $line, $m ) ) {
				$meta[ strtolower( $m[1] ) ] = trim( $m[2] );
			} elseif ( 0 !== strpos( ltrim( $line ), '--' ) && '' !== trim( $line ) ) {
				break; // Reached real SQL; stop scanning.
			}
		}
		fclose( $fh );

		return $meta;
	}

	/**
	 * Stream the file and invoke $cb for each complete SQL statement.
	 *
	 * Quote-aware: ';' inside '...' or "..." string literals does not end a
	 * statement. Handles backslash escapes and doubled-quote escapes.
	 *
	 * @param resource $fh File handle.
	 * @param callable $cb Receives each statement string (without trailing ';').
	 */
	protected function stream_statements( $fh, callable $cb ) {
		$buffer    = '';
		$in_string = false;
		$quote     = '';
		$escaped   = false;

		while ( ! feof( $fh ) ) {
			$chunk = fread( $fh, self::CHUNK );
			if ( false === $chunk || '' === $chunk ) {
				break;
			}

			$len = strlen( $chunk );
			for ( $i = 0; $i < $len; $i++ ) {
				$ch = $chunk[ $i ];

				if ( $in_string ) {
					$buffer .= $ch;
					if ( $escaped ) {
						$escaped = false;
						continue;
					}
					if ( '\\' === $ch ) {
						$escaped = true;
						continue;
					}
					if ( $ch === $quote ) {
						// Doubled quote ('' or "") is an escaped quote, stay in string.
						$next = ( $i + 1 < $len ) ? $chunk[ $i + 1 ] : '';
						if ( $next === $quote ) {
							$buffer .= $next;
							$i++;
							continue;
						}
						$in_string = false;
						$quote     = '';
					}
					continue;
				}

				if ( "'" === $ch || '"' === $ch || '`' === $ch ) {
					$in_string = true;
					$quote     = $ch;
					$buffer   .= $ch;
					continue;
				}

				if ( ';' === $ch ) {
					call_user_func( $cb, $buffer );
					$buffer = '';
					continue;
				}

				$buffer .= $ch;
			}
		}

		if ( '' !== trim( $buffer ) ) {
			call_user_func( $cb, $buffer );
		}
	}

	/**
	 * Remove leading "--" comment lines from a statement.
	 *
	 * @param string $statement Statement.
	 * @return string
	 */
	protected function strip_comment_lines( $statement ) {
		$lines = preg_split( '/\r\n|\r|\n/', $statement );
		$kept  = array();
		foreach ( $lines as $line ) {
			if ( 0 === strpos( ltrim( $line ), '--' ) ) {
				continue;
			}
			$kept[] = $line;
		}
		return trim( implode( "\n", $kept ) );
	}

	/**
	 * Rewrite the table-name prefix in a DDL/DML statement.
	 *
	 * Only the first back-ticked identifier following the leading keyword is
	 * touched, so data containing the old prefix is never altered.
	 *
	 * @param string $statement     SQL statement.
	 * @param string $source_prefix Old prefix.
	 * @param string $target_prefix New prefix.
	 * @return string
	 */
	protected function rewrite_prefix( $statement, $source_prefix, $target_prefix ) {
		$pattern = '/^(\s*(?:DROP TABLE IF EXISTS|DROP TABLE|CREATE TABLE|INSERT INTO|REPLACE INTO|ALTER TABLE|TRUNCATE TABLE|LOCK TABLES)\s+`)'
			. preg_quote( $source_prefix, '/' ) . '/i';

		return preg_replace_callback(
			$pattern,
			static function ( $m ) use ( $target_prefix ) {
				return $m[1] . $target_prefix;
			},
			$statement,
			1
		);
	}

	/**
	 * Fix option/usermeta keys that embed the table prefix (e.g. user roles).
	 *
	 * @param string $source_prefix Old prefix.
	 * @param string $target_prefix New prefix.
	 */
	protected function fix_prefix_keys( $source_prefix, $target_prefix ) {
		if ( $source_prefix === $target_prefix ) {
			return;
		}

		$options  = $target_prefix . 'options';
		$usermeta = $target_prefix . 'usermeta';

		// wp_user_roles option.
		$this->wpdb->query(
			$this->wpdb->prepare(
				"UPDATE `$options` SET option_name = %s WHERE option_name = %s",
				$target_prefix . 'user_roles',
				$source_prefix . 'user_roles'
			)
		);

		// usermeta keys that start with the prefix (capabilities, user_level,
		// user-settings, dashboard_quick_press_last_post_id, ...).
		$this->wpdb->query(
			$this->wpdb->prepare(
				"UPDATE `$usermeta` SET meta_key = CONCAT(%s, SUBSTRING(meta_key, %d)) WHERE meta_key LIKE %s",
				$target_prefix,
				strlen( $source_prefix ) + 1,
				$this->wpdb->esc_like( $source_prefix ) . '%'
			)
		);
	}

	/**
	 * Run the serialization-safe URL/path replacement.
	 *
	 * @param string $target_prefix Destination table prefix.
	 * @param bool   $rewrite_guids Whether to also rewrite GUIDs.
	 */
	protected function rewrite_urls_and_paths( $target_prefix, $rewrite_guids ) {
		$src_site = isset( $this->meta['siteurl'] ) ? untrailingslashit( $this->meta['siteurl'] ) : '';
		$src_home = isset( $this->meta['home'] ) ? untrailingslashit( $this->meta['home'] ) : '';
		$src_path = isset( $this->meta['abspath'] ) ? untrailingslashit( str_replace( '\\', '/', $this->meta['abspath'] ) ) : '';

		$dst_site = untrailingslashit( site_url() );
		$dst_home = untrailingslashit( home_url() );
		$dst_path = untrailingslashit( str_replace( '\\', '/', ABSPATH ) );

		$pairs = array();

		if ( $src_home && $src_home !== $dst_home ) {
			$pairs[] = array( 'from' => $src_home, 'to' => $dst_home );
			$pairs[] = array( 'from' => $this->swap_scheme( $src_home ), 'to' => $dst_home );
		}
		if ( $src_site && $src_site !== $dst_site ) {
			$pairs[] = array( 'from' => $src_site, 'to' => $dst_site );
			$pairs[] = array( 'from' => $this->swap_scheme( $src_site ), 'to' => $dst_site );
		}
		if ( $src_path && $src_path !== $dst_path ) {
			$pairs[] = array( 'from' => $src_path, 'to' => $dst_path );
		}

		if ( empty( $pairs ) ) {
			return;
		}

		$replacer = new PDM_Replacer( $pairs );
		$replacer->run( $target_prefix );

		// GUIDs are intentionally left alone by default (they are permanent
		// feed identifiers). Only rewrite when the user opts in.
		if ( $rewrite_guids && $src_home && $src_home !== $dst_home ) {
			$posts = $target_prefix . 'posts';
			$this->wpdb->query(
				$this->wpdb->prepare(
					"UPDATE `$posts` SET guid = REPLACE(guid, %s, %s)",
					$src_home,
					$dst_home
				)
			);
		}
	}

	/**
	 * Swap http <-> https on a URL.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	protected function swap_scheme( $url ) {
		if ( 0 === strpos( $url, 'https://' ) ) {
			return 'http://' . substr( $url, 8 );
		}
		if ( 0 === strpos( $url, 'http://' ) ) {
			return 'https://' . substr( $url, 7 );
		}
		return $url;
	}
}
