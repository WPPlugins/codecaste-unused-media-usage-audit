<?php
/**
 * Custom Tables Scanner.
 *
 * @package MediaCleanupScout
 */

namespace MediaCleanupScout\Scanners;

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Custom_Tables
 *
 * Scans custom/non-core database tables for media references.
 */
class Custom_Tables implements Interface_Scanner {

	/**
	 * Scan custom database tables for media references.
	 *
	 * @param mixed $data Unused here.
	 * @return array Extracted references.
	 */
	public function scan( $data = null ) {
		global $wpdb;
		$references = array();

		$escaped_base_path = \MediaCleanupScout\Utils::get_escaped_upload_base_path();
		if ( empty( $escaped_base_path ) ) {
			return $references;
		}

		// Core WordPress tables and our plugin tables to skip.
		$core_tables = array(
			'posts',
			'postmeta',
			'options',
			'users',
			'usermeta',
			'terms',
			'term_taxonomy',
			'term_relationships',
			'termmeta',
			'comments',
			'commentmeta',
			'links',
			'uic_unused', // Our plugin tables
			'uic_reference_index',
			'uic_logs',
		);

		// Normalize prefix.
		$prefix = $wpdb->prefix;

		// Get all tables in the database with the current WP prefix.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$all_tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $prefix ) . '%' ) );

		if ( empty( $all_tables ) ) {
			return $references;
		}

		// Utility, security, backup, and cache tables to skip scanning.
		$skip_prefixes = array(
			'wf',               // Wordfence security tables
			'actionscheduler_', // Action Scheduler background runner
			'litespeed_',       // LiteSpeed Cache tables
			'wpfm_',            // WP File Manager backups/logs
			'cky_',             // CookieYes consent logs
			'wpl_',             // WP Cookie Law logs
			'clarity_',         // Microsoft Clarity analytics
			'uic_',             // Plugin's own tables
		);

		$custom_tables = array();
		foreach ( $all_tables as $table ) {
			// Strip prefix.
			$table_no_prefix = substr( $table, strlen( $prefix ) );
			if ( in_array( $table_no_prefix, $core_tables, true ) ) {
				continue;
			}

			// Check if table starts with any of the excluded prefixes.
			$skip = false;
			foreach ( $skip_prefixes as $skip_prefix ) {
				if ( 0 === strpos( $table_no_prefix, $skip_prefix ) ) {
					$skip = true;
					break;
				}
			}

			if ( $skip ) {
				continue;
			}

			$custom_tables[] = $table;
		}

		if ( empty( $custom_tables ) ) {
			return $references;
		}

		foreach ( $custom_tables as $table ) {
			$this->scan_custom_table( $table, $escaped_base_path, $references );
		}

		return $references;
	}

	/**
	 * Scan varchar and text columns of a custom table.
	 *
	 * @param string $table             The full table name.
	 * @param string $escaped_base_path The escaped uploads folder base path.
	 * @param array  $references        Accumulator for references.
	 */
	private function scan_custom_table( $table, $escaped_base_path, &$references ) {
		global $wpdb;

		// Escape table and column names to ensure security and appease Plugin Check.
		$escaped_table = esc_sql( $table );

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$columns = $wpdb->get_results( "SHOW COLUMNS FROM `{$escaped_table}`" );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( empty( $columns ) ) {
			return;
		}

		foreach ( $columns as $col ) {
			$col_name = $col->Field;
			$col_type = strtolower( $col->Type );

			// Only scan text and character columns.
			if ( strpos( $col_type, 'varchar' ) === false && strpos( $col_type, 'text' ) === false && strpos( $col_type, 'char' ) === false ) {
				continue;
			}

			$escaped_col = esc_sql( $col_name );

			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT `{$escaped_col}` FROM `{$escaped_table}` WHERE `{$escaped_col}` LIKE %s",
					'%/uploads/%'
				)
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

			if ( empty( $rows ) ) {
				continue;
			}

			foreach ( $rows as $row ) {
				$val = $row->$col_name;
				if ( empty( $val ) ) {
					continue;
				}

				// Check if the value is serialized or JSON.
				$this->extract_references_from_value( $val, $table, $col_name, $escaped_base_path, $references );
			}
		}
	}

	/**
	 * Extract references from a value.
	 *
	 * @param mixed  $value             The column value.
	 * @param string $table             The table name.
	 * @param string $column            The column name.
	 * @param string $escaped_base_path The escaped base path.
	 * @param array  $references        Accumulator.
	 */
	private function extract_references_from_value( $value, $table, $column, $escaped_base_path, &$references ) {
		if ( empty( $value ) ) {
			return;
		}

		// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- PHP array keys, not DB queries.

		// Handle serialized data.
		if ( is_serialized( $value ) ) {
			$unserialized = maybe_unserialize( $value );
			if ( $unserialized !== $value ) {
				$this->extract_references_from_value( $unserialized, $table, $column, $escaped_base_path, $references );
			}
			return;
		}

		// Handle JSON strings.
		if ( is_string( $value ) && ( strpos( $value, '{' ) === 0 || strpos( $value, '[' ) === 0 ) ) {
			$json_decoded = json_decode( $value, true );
			if ( json_last_error() === JSON_ERROR_NONE ) {
				$this->extract_references_from_value( $json_decoded, $table, $column, $escaped_base_path, $references );
				return;
			}
		}

		// Handle arrays.
		if ( is_array( $value ) || is_object( $value ) ) {
			foreach ( (array) $value as $sub_key => $sub_value ) {
				$this->extract_references_from_value( $sub_value, $table, $column . '[' . $sub_key . ']', $escaped_base_path, $references );
			}
			return;
		}

		// Handle scalar string/number values.
		if ( is_scalar( $value ) ) {
			$value_str = (string) $value;

			// 1. Is it a clean integer?
			if ( ctype_digit( $value_str ) ) {
				if ( \MediaCleanupScout\Utils::is_media_meta_key( $column ) ) {
					$int_val = (int) $value_str;
					if ( $int_val > 0 ) {
						$references[] = array(
							'ref_value'   => $value_str,
							'ref_type'    => 'id',
							'source_type' => 'custom_table',
							'source_id'   => 0,
							'meta_key'    => $table . '.' . $column,
						);
					}
				}
				return;
			}

			// 2. Is it a comma-separated list of IDs?
			if ( preg_match( '/^\d+(?:\s*,\s*\d+)+$/', $value_str ) ) {
				if ( \MediaCleanupScout\Utils::is_media_meta_key( $column ) ) {
					$ids = array_map( 'trim', explode( ',', $value_str ) );
					foreach ( $ids as $id ) {
						if ( ! empty( $id ) ) {
							$int_val = (int) $id;
							if ( $int_val > 0 ) {
								$references[] = array(
									'ref_value'   => $id,
									'ref_type'    => 'id',
									'source_type' => 'custom_table',
									'source_id'   => 0,
									'meta_key'    => $table . '.' . $column,
								);
							}
						}
					}
				}
				return;
			}

			// 3. Is it a URL?
			$url_pattern = '/(?:https?:\/\/[^\s"\'<>]+)?' . $escaped_base_path . '[^\s"\'<>]+/i';
			if ( preg_match( $url_pattern, $value_str, $url_match ) ) {
				// Reconstruct the matched URL segment to support HTML wrapper scenarios.
				$clean_url    = strtok( $url_match[0], '?#' );
				$references[] = array(
					'ref_value'   => $clean_url,
					'ref_type'    => 'url',
					'source_type' => 'custom_table',
					'source_id'   => 0,
					'meta_key'    => $table . '.' . $column,
				);
			}
		}
		// phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_key
	}
}
