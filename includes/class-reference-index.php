<?php
/**
 * Reference Index Database Handler.
 *
 * @package MediaCleanupScout
 */

namespace MediaCleanupScout;

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Reference_Index
 *
 * Provides database operations for storing and querying extracted image references.
 */
class Reference_Index {

	/**
	 * Clear all entries in the reference index.
	 *
	 * Attempts a TRUNCATE TABLE for speed. On managed/shared hosts where the DB
	 * user lacks the TRUNCATE privilege, falls back to a DELETE FROM statement so
	 * the operation always completes successfully.
	 *
	 * @return bool
	 */
	public static function clear_index() {
		global $wpdb;
		$table_name = Database::get_table_name();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
		$wpdb->query( 'TRUNCATE TABLE ' . esc_sql( $table_name ) );

		if ( ! empty( $wpdb->last_error ) ) {
			// Log the privilege failure and fall back to a DML-only DELETE.
			Logger::log(
				sprintf(
					/* translators: %s: database error message */
					__( 'TRUNCATE failed (likely restricted privileges); falling back to DELETE FROM. DB error: %s', 'codecaste-unused-media-usage-audit' ),
					$wpdb->last_error
				),
				'warning'
			);

			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$result = $wpdb->query( 'DELETE FROM ' . esc_sql( $table_name ) );

			if ( false === $result ) {
				Logger::log(
					sprintf(
						/* translators: %s: database error message */
						__( 'DELETE FROM reference index also failed. DB error: %s', 'codecaste-unused-media-usage-audit' ),
						$wpdb->last_error
					),
					'error'
				);
				return false;
			}
		}

		return true;
	}

	/**
	 * Insert a collection of image references in a single batch query.
	 *
	 * @param array $references Array of associative arrays containing:
	 *                          - ref_value (string)
	 *                          - ref_type (string: 'id'|'url')
	 *                          - source_type (string)
	 *                          - source_id (string|int)
	 *                          - meta_key (string|null).
	 * @return int|bool Number of rows inserted, or false on error.
	 */
	public static function add_references( array $references ) {
		if ( empty( $references ) ) {
			return 0;
		}

		global $wpdb;
		$table_name = Database::get_table_name();

		$values       = array();
		$placeholders = array();

		foreach ( $references as $ref ) {
			// Basic sanitization/normalization.
			$ref_value   = sanitize_text_field( $ref['ref_value'] );
			$ref_type    = sanitize_key( $ref['ref_type'] );
			$source_type = sanitize_key( $ref['source_type'] );
			$source_id   = sanitize_text_field( $ref['source_id'] );
			$meta_key    = isset( $ref['meta_key'] ) ? sanitize_text_field( $ref['meta_key'] ) : null;

			// Do not index empty values.
			if ( empty( $ref_value ) ) {
				continue;
			}

			if ( 'url' === $ref_type ) {
				$ref_value = \MediaCleanupScout\Utils::get_clean_base_identifier( $ref_value );
			}

			$placeholders[] = '( %s, %s, %s, %s, %s )';
			$values[]       = $ref_value;
			$values[]       = $ref_type;
			$values[]       = $source_type;
			$values[]       = $source_id;
			$values[]       = $meta_key;
		}

		if ( empty( $placeholders ) ) {
			return 0;
		}

		$query = "INSERT INTO {$table_name} ( ref_value, ref_type, source_type, source_id, meta_key ) VALUES " . implode( ', ', $placeholders );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$result = $wpdb->query( $wpdb->prepare( $query, $values ) );

		return $result;
	}

	/**
	 * Check if a specific attachment ID or file URL/name exists in the reference index.
	 *
	 * @param string|int $attachment_id The attachment ID.
	 * @param string     $url           The attachment URL.
	 * @param string     $file_path     The attachment file path (relative to uploads).
	 * @return bool True if a reference exists, false otherwise.
	 */
	public static function is_referenced( $attachment_id, $url = '', $file_path = '' ) {
		global $wpdb;
		$table_name = Database::get_table_name();

		$conditions = array( '( ref_type = \'id\' AND ref_value = %s )' );
		$params     = array( (string) $attachment_id );

		if ( ! empty( $url ) ) {
			$clean_url = \MediaCleanupScout\Utils::get_clean_base_identifier( $url );
			$conditions[] = '( ref_type = \'url\' AND ref_value = %s )';
			$params[]     = $clean_url;
		}

		if ( ! empty( $file_path ) ) {
			$clean_file = \MediaCleanupScout\Utils::get_clean_base_identifier( $file_path );
			$conditions[] = '( ref_type = \'url\' AND ref_value = %s )';
			$params[]     = $clean_file;
		}

		$query = "SELECT COUNT(*) FROM {$table_name} WHERE " . implode( ' OR ', $conditions );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$count = $wpdb->get_var( $wpdb->prepare( $query, $params ) );

		if ( null === $count && ! empty( $wpdb->last_error ) ) {
			Logger::log( 'Reference lookup failed: ' . $wpdb->last_error, 'error' );
		}

		return (int) $count > 0;
	}

	/**
	 * Get all attachment IDs that were contributed to the index by a specific post.
	 *
	 * Used by scan_single_post() to determine which attachment IDs were previously
	 * referenced by the post before its references are cleared and re-scanned.
	 *
	 * @param int|string $source_id   The source identifier.
	 * @param string     $source_type The source type group.
	 * @return int[] Array of attachment IDs (ref_type = 'id') from this post.
	 */
	public static function get_attachment_ids_for_source( $source_id, $source_type = 'post' ) {
		global $wpdb;
		$table_name = Database::get_table_name();
		$source_id  = sanitize_text_field( (string) $source_id );

		$source_types = array( 'post', 'postmeta', 'elementor' );
		if ( 'termmeta' === $source_type ) {
			$source_types = array( 'termmeta' );
		} elseif ( 'usermeta' === $source_type ) {
			$source_types = array( 'usermeta' );
		} elseif ( 'option' === $source_type ) {
			$source_types = array( 'option' );
		}

		$types_placeholder = implode( ',', array_fill( 0, count( $source_types ), '%s' ) );
		$params            = array_merge( array( $source_id ), $source_types );
		$query             = "SELECT DISTINCT ref_value, ref_type FROM {$table_name} WHERE source_id = %s AND source_type IN ({$types_placeholder})";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$rows = $wpdb->get_results( $wpdb->prepare( $query, $params ) );

		$attachment_ids = array();
		if ( ! empty( $rows ) ) {
			foreach ( $rows as $row ) {
				if ( 'id' === $row->ref_type && is_numeric( $row->ref_value ) ) {
					$attachment_ids[] = (int) $row->ref_value;
				} elseif ( 'url' === $row->ref_type && ! empty( $row->ref_value ) ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$found_id = $wpdb->get_var(
						$wpdb->prepare(
							"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value LIKE %s LIMIT 1",
							'%' . $wpdb->esc_like( $row->ref_value ) . '%'
						)
					);
					if ( $found_id ) {
						$attachment_ids[] = (int) $found_id;
					}
				}
			}
		}

		return array_unique( array_filter( $attachment_ids ) );
	}

	/**
	 * Remove all reference index entries contributed by a specific post.
	 *
	 * Called before re-scanning a post so stale references are replaced
	 * with fresh ones from the new content.
	 *
	 * @param int|string $source_id   The source identifier.
	 * @param string     $source_type The source type group.
	 * @return bool True on success.
	 */
	public static function clear_source_references( $source_id, $source_type = 'post' ) {
		global $wpdb;
		$table_name = Database::get_table_name();
		$source_id  = sanitize_text_field( (string) $source_id );

		$source_types = array( 'post', 'postmeta', 'elementor' );
		if ( 'termmeta' === $source_type ) {
			$source_types = array( 'termmeta' );
		} elseif ( 'usermeta' === $source_type ) {
			$source_types = array( 'usermeta' );
		} elseif ( 'option' === $source_type ) {
			$source_types = array( 'option' );
		}

		$types_placeholder = implode( ',', array_fill( 0, count( $source_types ), '%s' ) );
		$params            = array_merge( array( $source_id ), $source_types );
		$query             = "DELETE FROM {$table_name} WHERE source_id = %s AND source_type IN ({$types_placeholder})";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$result = $wpdb->query( $wpdb->prepare( $query, $params ) );

		return false !== $result;
	}

	/**
	 * Remove all references pointing to a specific attachment.
	 * Called when an attachment is permanently deleted from WordPress.
	 *
	 * @param int    $attachment_id The attachment ID.
	 * @param string $url           The attachment URL (optional).
	 * @param string $file_path     The attachment relative file path (optional).
	 * @return bool True on success.
	 */
	public static function clear_attachment_references( $attachment_id, $url = '', $file_path = '' ) {
		global $wpdb;
		$table_name = Database::get_table_name();

		$conditions = array( "(ref_type = 'id' AND ref_value = %s)" );
		$params     = array( (string) $attachment_id );

		if ( ! empty( $url ) ) {
			$clean_url = \MediaCleanupScout\Utils::get_clean_base_identifier( $url );
			$conditions[] = "(ref_type = 'url' AND ref_value = %s)";
			$params[]     = $clean_url;
		}

		if ( ! empty( $file_path ) ) {
			$clean_file = \MediaCleanupScout\Utils::get_clean_base_identifier( $file_path );
			$conditions[] = "(ref_type = 'url' AND ref_value = %s)";
			$params[]     = $clean_file;
		}

		$query = "DELETE FROM {$table_name} WHERE " . implode( ' OR ', $conditions );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$result = $wpdb->query( $wpdb->prepare( $query, $params ) );

		return false !== $result;
	}
}
