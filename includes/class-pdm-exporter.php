<?php
/**
 * Database exporter.
 *
 * Produces a .sql dump in the protected backup directory using memory-safe
 * batched reads (so it survives large tables without exhausting memory).
 *
 * The dump begins with a metadata header (as SQL comments) recording the
 * source site URL, home URL, absolute path, table prefix and charset. The
 * importer reads this header to perform an automatic, serialization-safe
 * find & replace on the destination site — no manual entry required.
 *
 * @package PortableDbMigrator
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PDM_Exporter {

	/** @var wpdb */
	protected $wpdb;

	/** Rows per SELECT batch. */
	const READ_BATCH = 500;

	/** Max rows per INSERT statement (keeps statements under max_allowed_packet). */
	const INSERT_ROWS = 50;

	public function __construct() {
		global $wpdb;
		$this->wpdb = $wpdb;
	}

	/**
	 * Run the export.
	 *
	 * @return string|WP_Error Absolute path to the dump, or error.
	 */
	public function export() {
		@set_time_limit( 0 ); // phpcs:ignore
		wp_raise_memory_limit( 'admin' );

		$dir = PDM_Filesystem::ensure_backup_dir();
		if ( is_wp_error( $dir ) ) {
			return $dir;
		}

		$filename = $this->generate_filename();
		$path     = $dir . $filename;

		$fh = @fopen( $path, 'wb' ); // phpcs:ignore
		if ( ! $fh ) {
			return new WP_Error( 'pdm_open', __( 'Could not open the dump file for writing.', 'portable-db-migrator' ) );
		}

		$prefix = $this->wpdb->base_prefix;

		fwrite( $fh, $this->header( $prefix ) );

		$tables = $this->wpdb->get_col( 'SHOW TABLES' );
		foreach ( (array) $tables as $table ) {
			if ( 0 !== strpos( $table, $prefix ) ) {
				continue; // Only this install's tables.
			}
			$this->dump_table( $fh, $table );
		}

		fwrite( $fh, "\nSET FOREIGN_KEY_CHECKS=1;\n" );
		fclose( $fh );

		// Compress to a single .zip when possible (falls back to plain .sql).
		$final = $this->maybe_zip( $path );

		// Enforce "only one dump at a time": remove every other dump.
		PDM_Filesystem::purge_dumps( $final );

		return $final;
	}

	/**
	 * Compress the .sql into a .zip and remove the raw .sql.
	 *
	 * @param string $sql_path Path to the generated .sql file.
	 * @return string Path to the .zip, or the original .sql if zipping fails.
	 */
	protected function maybe_zip( $sql_path ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return $sql_path;
		}

		$zip_path = preg_replace( '/\.sql$/', '.zip', $sql_path );
		$zip      = new ZipArchive();

		if ( true !== $zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			return $sql_path;
		}

		$zip->addFile( $sql_path, basename( $sql_path ) );
		$zip->close();

		@unlink( $sql_path ); // phpcs:ignore

		return $zip_path;
	}

	/**
	 * Build the metadata + preamble header.
	 *
	 * @param string $prefix Table prefix.
	 * @return string
	 */
	protected function header( $prefix ) {
		$charset = $this->wpdb->charset ? $this->wpdb->charset : 'utf8mb4';

		$meta = array(
			'generator' => 'Portable DB Migrator ' . PDM_VERSION,
			'siteurl'   => get_option( 'siteurl' ),
			'home'      => get_option( 'home' ),
			'abspath'   => untrailingslashit( str_replace( '\\', '/', ABSPATH ) ),
			'prefix'    => $prefix,
			'charset'   => $charset,
			'wp'        => get_bloginfo( 'version' ),
		);

		$h  = "-- Portable DB Migrator dump\n";
		foreach ( $meta as $k => $v ) {
			$h .= '-- @pdm ' . $k . ': ' . str_replace( array( "\r", "\n" ), '', (string) $v ) . "\n";
		}
		$h .= "-- ----------------------------------------------------------\n";
		$h .= "SET NAMES " . $charset . ";\n";
		$h .= "SET FOREIGN_KEY_CHECKS=0;\n\n";

		return $h;
	}

	/**
	 * Dump one table: structure + data.
	 *
	 * @param resource $fh    Open file handle.
	 * @param string   $table Table name.
	 */
	protected function dump_table( $fh, $table ) {
		fwrite( $fh, "\n-- Table: $table\n" );
		fwrite( $fh, "DROP TABLE IF EXISTS `$table`;\n" );

		$create = $this->wpdb->get_row( "SHOW CREATE TABLE `$table`", ARRAY_N );
		if ( isset( $create[1] ) ) {
			fwrite( $fh, $create[1] . ";\n" );
		}

		$where  = $this->where_clause( $table );
		$offset = 0;
		$buffer = array();

		do {
			// phpcs:ignore WordPress.DB.PreparedSQL
			$rows = $this->wpdb->get_results( "SELECT * FROM `$table` $where LIMIT $offset, " . self::READ_BATCH, ARRAY_A );
			$got  = is_array( $rows ) ? count( $rows ) : 0;

			foreach ( (array) $rows as $row ) {
				$buffer[] = $this->row_to_values( $row );
				if ( count( $buffer ) >= self::INSERT_ROWS ) {
					$this->flush_insert( $fh, $table, $row, $buffer );
					$buffer = array();
				}
			}

			$offset += self::READ_BATCH;
		} while ( $got === self::READ_BATCH );

		if ( ! empty( $buffer ) ) {
			// $row holds the last fetched row; safe for the column list.
			$this->flush_insert( $fh, $table, $row, $buffer );
		}
	}

	/**
	 * Write a multi-row INSERT statement.
	 *
	 * @param resource $fh         File handle.
	 * @param string   $table      Table name.
	 * @param array    $sample_row One associative row (for column names).
	 * @param array    $value_sets Pre-rendered "( ... )" value tuples.
	 */
	protected function flush_insert( $fh, $table, $sample_row, $value_sets ) {
		if ( empty( $value_sets ) || ! is_array( $sample_row ) ) {
			return;
		}
		$cols = '`' . implode( '`, `', array_keys( $sample_row ) ) . '`';
		fwrite( $fh, "INSERT INTO `$table` ($cols) VALUES\n" );
		fwrite( $fh, implode( ",\n", $value_sets ) . ";\n" );
	}

	/**
	 * Render a row as a single "( v1, v2, ... )" SQL tuple.
	 *
	 * @param array $row Associative row.
	 * @return string
	 */
	protected function row_to_values( $row ) {
		$vals = array();
		foreach ( $row as $value ) {
			if ( null === $value ) {
				$vals[] = 'NULL';
			} else {
				$vals[] = "'" . $this->wpdb->_real_escape( $value ) . "'";
			}
		}
		return '(' . implode( ', ', $vals ) . ')';
	}

	/**
	 * Per-table WHERE clause. Transients are cache and are skipped.
	 *
	 * @param string $table Table name.
	 * @return string
	 */
	protected function where_clause( $table ) {
		$prefix = $this->wpdb->base_prefix;

		if ( $table === $prefix . 'options' ) {
			return "WHERE option_name NOT LIKE '\\_transient\\_%' AND option_name NOT LIKE '\\_site\\_transient\\_%'";
		}

		return '';
	}

	/**
	 * Build a safe, unguessable dump filename.
	 *
	 * @return string
	 */
	protected function generate_filename() {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		$host = preg_replace( '/[^a-z0-9.-]/i', '-', (string) $host );
		$date = gmdate( 'Ymd-His' );
		$rand = substr( md5( wp_generate_password( 24, false ) ), 0, 12 );

		return sprintf( 'pdm-%s-%s-%s.sql', $host, $date, $rand );
	}
}
