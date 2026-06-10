<?php
/**
 * Serialization-safe search & replace.
 *
 * WordPress stores a lot of data as PHP-serialized strings (widgets, theme
 * mods, plugin options...). A serialized string records the byte length of
 * each value, e.g.  s:19:"http://old-site.com".  A naive str_replace on the
 * URL leaves that length wrong and silently corrupts the data.
 *
 * This class walks every text column of every table, unserializes values when
 * needed, runs the replacements at the leaf level and re-serializes — so the
 * length prefixes stay correct.
 *
 * The recursive algorithm follows the well-known approach used by WP-CLI and
 * interconnect/it's Search-Replace-DB.
 *
 * @package PortableDbMigrator
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PDM_Replacer {

	/** @var wpdb */
	protected $wpdb;

	/** @var array List of [from, to] string pairs. */
	protected $pairs;

	/** @var int Rows scanned. */
	public $rows_scanned = 0;

	/** @var int Cells changed. */
	public $cells_changed = 0;

	/**
	 * @param array $pairs Array of array( 'from' => ..., 'to' => ... ).
	 */
	public function __construct( array $pairs ) {
		global $wpdb;
		$this->wpdb = $wpdb;

		// Drop empty / no-op pairs and longest-first to avoid partial overlaps.
		$this->pairs = array_values(
			array_filter(
				$pairs,
				static function ( $p ) {
					return isset( $p['from'], $p['to'] ) && '' !== $p['from'] && $p['from'] !== $p['to'];
				}
			)
		);

		usort(
			$this->pairs,
			static function ( $a, $b ) {
				return strlen( $b['from'] ) <=> strlen( $a['from'] );
			}
		);
	}

	/**
	 * Run the replacement across all tables with the given prefix.
	 *
	 * @param string $prefix Table prefix to scope tables to.
	 */
	public function run( $prefix ) {
		if ( empty( $this->pairs ) ) {
			return;
		}

		$tables = $this->wpdb->get_col( 'SHOW TABLES' );

		foreach ( (array) $tables as $table ) {
			if ( 0 !== strpos( $table, $prefix ) ) {
				continue;
			}
			$this->process_table( $table );
		}
	}

	/**
	 * Process a single table cell-by-cell using its primary key for updates.
	 *
	 * @param string $table Table name.
	 */
	protected function process_table( $table ) {
		$columns     = $this->wpdb->get_results( "SHOW COLUMNS FROM `$table`", ARRAY_A );
		$primary_key = null;
		$text_cols   = array();

		foreach ( $columns as $col ) {
			if ( 'PRI' === $col['Key'] && null === $primary_key ) {
				$primary_key = $col['Field'];
			}
			if ( $this->is_text_column( $col['Type'] ) ) {
				$text_cols[] = $col['Field'];
			}
		}

		if ( empty( $text_cols ) ) {
			return;
		}

		$offset = 0;
		$batch  = 1000;

		do {
			// phpcs:ignore WordPress.DB.PreparedSQL
			$rows = $this->wpdb->get_results( "SELECT * FROM `$table` LIMIT $offset, $batch", ARRAY_A );
			$got  = is_array( $rows ) ? count( $rows ) : 0;

			foreach ( (array) $rows as $row ) {
				$this->rows_scanned++;
				$update = array();

				foreach ( $text_cols as $col ) {
					if ( ! isset( $row[ $col ] ) || null === $row[ $col ] ) {
						continue;
					}
					$original = $row[ $col ];
					$replaced = $this->replace_recursive( $original );

					if ( $replaced !== $original ) {
						$update[ $col ] = $replaced;
					}
				}

				if ( empty( $update ) ) {
					continue;
				}

				if ( $primary_key && isset( $row[ $primary_key ] ) ) {
					$this->wpdb->update( $table, $update, array( $primary_key => $row[ $primary_key ] ) );
					$this->cells_changed += count( $update );
				}
				// No primary key: we skip the update to avoid touching the wrong
				// rows. Such tables are rare for text data in core WordPress.
			}

			$offset += $batch;
		} while ( $got === $batch );
	}

	/**
	 * Recursively replace within (possibly serialized) data.
	 *
	 * @param mixed $data       Value to process.
	 * @param bool  $serialised Whether to re-serialize the result.
	 * @return mixed
	 */
	protected function replace_recursive( $data, $serialised = false ) {
		try {
			if ( is_string( $data ) && '' !== $data && is_serialized( $data ) ) {
				$unserialized = @unserialize( $data ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
				if ( false !== $unserialized || 'b:0;' === $data ) {
					$data = $this->replace_recursive( $unserialized, true );
				} else {
					$data = $this->str_replace_all( $data );
				}
			} elseif ( is_array( $data ) ) {
				$tmp = array();
				foreach ( $data as $key => $value ) {
					$tmp[ $key ] = $this->replace_recursive( $value, false );
				}
				$data = $tmp;
			} elseif ( is_object( $data ) ) {
				// __PHP_Incomplete_Class cannot be safely re-serialized.
				if ( $data instanceof __PHP_Incomplete_Class ) {
					return $serialised ? serialize( $data ) : $data; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
				}
				$clone = clone $data;
				foreach ( get_object_vars( $clone ) as $key => $value ) {
					$clone->$key = $this->replace_recursive( $value, false );
				}
				$data = $clone;
			} elseif ( is_string( $data ) ) {
				$data = $this->str_replace_all( $data );
			}

			if ( $serialised ) {
				return serialize( $data ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
			}
		} catch ( Exception $e ) {
			// Leave the value untouched on any failure.
			return $data;
		}

		return $data;
	}

	/**
	 * Apply every replacement pair to a plain string.
	 *
	 * @param string $str Input.
	 * @return string
	 */
	protected function str_replace_all( $str ) {
		foreach ( $this->pairs as $p ) {
			$str = str_replace( $p['from'], $p['to'], $str );
		}
		return $str;
	}

	/**
	 * Whether a column type can hold text we should scan.
	 *
	 * @param string $type SQL column type.
	 * @return bool
	 */
	protected function is_text_column( $type ) {
		$type = strtolower( $type );
		foreach ( array( 'char', 'text', 'blob', 'enum', 'set', 'json' ) as $needle ) {
			if ( false !== strpos( $type, $needle ) ) {
				return true;
			}
		}
		return false;
	}
}
