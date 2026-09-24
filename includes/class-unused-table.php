<?php
/**
 * Unused Images Database Table Manager.
 *
 * @package MediaCleanupScout
 */

namespace MediaCleanupScout;

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Unused_Table
 *
 * Provides CRUD operations for the {prefix}mcs_unused_images table.
 *
 * WordPress remains the source of truth for actual attachment data
 * (filename, URL, dimensions, MIME type, etc.). This table only stores
 * the index of which attachment IDs are classified as unused, plus scan
 * timestamps for observability.
 */
class Unused_Table {

	/**
	 * Get the fully qualified table name.
	 *
	 * @return string
	 */
	public static function get_table_name() {
		global $wpdb;
		return $wpdb->prefix . 'mcs_unused_images';
	}

	/**
	 * Insert or update a record marking an attachment as unused.
	 * Safe to call multiple times — will update the timestamp if already present.
	 *
	 * @param int $attachment_id WordPress attachment post ID.
	 * @return bool True on success, false on failure.
	 */
	public static function upsert_unused( $attachment_id ) {
		global $wpdb;
		$attachment_id = (int) $attachment_id;

		if ( $attachment_id <= 0 ) {
			return false;
		}

		// Verify it is a real attachment before indexing it.
		$post = get_post( $attachment_id );
		if ( ! $post || 'attachment' !== $post->post_type ) {
			return false;
		}

		$table = self::get_table_name();
		$now   = current_time( 'mysql', true );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$existing = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE attachment_id = %d", $attachment_id ) );

		if ( $existing ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$result = $wpdb->update(
				$table,
				array(
					'status'          => 'unused',
					'last_scanned_at' => $now,
					'updated_at'      => $now,
				),
				array( 'attachment_id' => $attachment_id ),
				array( '%s', '%s', '%s' ),
				array( '%d' )
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$result = $wpdb->insert(
				$table,
				array(
					'attachment_id'   => $attachment_id,
					'status'          => 'unused',
					'last_scanned_at' => $now,
					'created_at'      => $now,
					'updated_at'      => $now,
				),
				array( '%d', '%s', '%s', '%s', '%s' )
			);
		}

		return false !== $result;
	}

	/**
	 * Remove an attachment from the unused images table.
	 * Called when an image becomes referenced (i.e., it is now in use).
	 *
	 * @param int $attachment_id WordPress attachment post ID.
	 * @return bool True if a row was deleted (or did not exist), false on DB error.
	 */
	public static function remove_unused( $attachment_id ) {
		global $wpdb;
		$attachment_id = (int) $attachment_id;

		if ( $attachment_id <= 0 ) {
			return false;
		}

		$table = self::get_table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$result = $wpdb->delete(
			$table,
			array( 'attachment_id' => $attachment_id ),
			array( '%d' )
		);

		return false !== $result;
	}

	/**
	 * Get a paginated list of unused attachment IDs.
	 *
	 * @param int    $limit   Number of records to return.
	 * @param int    $offset  Offset for pagination.
	 * @param string $orderby Column to order by ('date' or default 'last_scanned_at').
	 * @param string $order   Order direction ('ASC' or 'DESC').
	 * @return int[] Array of attachment IDs.
	 */
	public static function get_unused_ids( $limit = 20, $offset = 0, $orderby = 'date', $order = 'DESC', $m = 0, $search = '' ) {
		global $wpdb;
		$table = self::get_table_name();

		$order_sql = 'DESC' === strtoupper( $order ) ? 'DESC' : 'ASC';

		$where = "u.status = 'unused'";
		$join  = '';
		if ( ! empty( $m ) ) {
			$year  = substr( $m, 0, 4 );
			$month = substr( $m, 4, 2 );
			$where .= $wpdb->prepare( ' AND YEAR(p.post_date) = %d AND MONTH(p.post_date) = %d', $year, $month );
		}

		if ( ! empty( $search ) ) {
			$like   = '%' . $wpdb->esc_like( $search ) . '%';
			$join  .= " LEFT JOIN {$wpdb->postmeta} pm ON u.attachment_id = pm.post_id AND pm.meta_key = '_wp_attached_file'";
			$where .= $wpdb->prepare( ' AND (p.post_title LIKE %s OR p.post_name LIKE %s OR p.post_mime_type LIKE %s OR pm.meta_value LIKE %s OR u.attachment_id = %d)', $like, $like, $like, $like, (int) $search );
		}

		if ( 'date' === $orderby || ! empty( $m ) || ! empty( $search ) ) {
			// Join with wp_posts to sort or filter by post_date (upload date).
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$rows = $wpdb->get_col( $wpdb->prepare( "SELECT u.attachment_id FROM {$table} u JOIN {$wpdb->posts} p ON u.attachment_id = p.ID {$join} WHERE {$where} ORDER BY p.post_date {$order_sql} LIMIT %d OFFSET %d", (int) $limit, (int) $offset ) );
		} else {
			// Sort by scan time.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$rows = $wpdb->get_col( $wpdb->prepare( "SELECT u.attachment_id FROM {$table} u WHERE {$where} ORDER BY u.last_scanned_at {$order_sql} LIMIT %d OFFSET %d", (int) $limit, (int) $offset ) );
		}

		return array_map( 'intval', $rows );
	}

	/**
	 * Get the total count of unused attachments.
	 *
	 * @param int $m Year-month filter (YYYYMM).
	 * @return int
	 */
	public static function get_total_count( $m = 0, $search = '' ) {
		global $wpdb;
		$table = self::get_table_name();
		
		$where = "u.status = 'unused'";
		$join  = '';
		if ( ! empty( $m ) ) {
			$year  = substr( $m, 0, 4 );
			$month = substr( $m, 4, 2 );
			$where .= $wpdb->prepare( ' AND YEAR(p.post_date) = %d AND MONTH(p.post_date) = %d', $year, $month );
		}

		if ( ! empty( $search ) ) {
			$like   = '%' . $wpdb->esc_like( $search ) . '%';
			$join  .= " LEFT JOIN {$wpdb->postmeta} pm ON u.attachment_id = pm.post_id AND pm.meta_key = '_wp_attached_file'";
			$where .= $wpdb->prepare( ' AND (p.post_title LIKE %s OR p.post_name LIKE %s OR p.post_mime_type LIKE %s OR pm.meta_value LIKE %s OR u.attachment_id = %d)', $like, $like, $like, $like, (int) $search );
		}

		if ( ! empty( $m ) || ! empty( $search ) ) {
			// Join needed for date or search filtering
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			return (int) $wpdb->get_var( "SELECT COUNT(u.attachment_id) FROM {$table} u JOIN {$wpdb->posts} p ON u.attachment_id = p.ID {$join} WHERE {$where}" );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return (int) $wpdb->get_var( "SELECT COUNT(u.attachment_id) FROM {$table} u WHERE {$where}" );
	}

	/**
	 * Check if a given attachment is currently recorded as unused.
	 *
	 * @param int $attachment_id WordPress attachment post ID.
	 * @return bool
	 */
	public static function exists( $attachment_id ) {
		global $wpdb;
		$table = self::get_table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$found = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE attachment_id = %d", (int) $attachment_id ) );

		return ! empty( $found );
	}

	/**
	 * Delete all rows from the unused images table.
	 *
	 * Attempts a TRUNCATE TABLE for speed. On managed/shared hosts where the DB
	 * user lacks the TRUNCATE privilege, falls back to a DELETE FROM statement.
	 *
	 * @return void
	 */
	public static function clear() {
		global $wpdb;
		$table = self::get_table_name();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$wpdb->query( "TRUNCATE TABLE {$table}" );

		if ( ! empty( $wpdb->last_error ) ) {
			Logger::log(
				sprintf(
					/* translators: %s: database error message */
					__( 'TRUNCATE on unused images table failed; falling back to DELETE FROM. DB error: %s', 'codecaste-unused-media-usage-audit' ),
					$wpdb->last_error
				),
				'warning'
			);

			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$result = $wpdb->query( "DELETE FROM {$table}" );

			if ( false === $result ) {
				Logger::log(
					sprintf(
						/* translators: %s: database error message */
						__( 'DELETE FROM unused images table also failed. DB error: %s', 'codecaste-unused-media-usage-audit' ),
						$wpdb->last_error
					),
					'error'
				);
			}
		}
	}

	/**
	 * Remove rows where the referenced WordPress attachment no longer exists.
	 * Keeps the table consistent after media is deleted outside the plugin.
	 *
	 * @return int Number of orphaned rows removed.
	 */
	public static function purge_deleted_attachments() {
		global $wpdb;
		$table = self::get_table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$all_ids = $wpdb->get_col( "SELECT attachment_id FROM {$table}" );

		$removed = 0;
		foreach ( $all_ids as $id ) {
			$id   = (int) $id;
			$post = get_post( $id );
			if ( ! $post || 'attachment' !== $post->post_type ) {
				self::remove_unused( $id );
				++$removed;
			}
		}

		return $removed;
	}

	/**
	 * Migrate data from the legacy codecaste_mcs_unused_ids WordPress option.
	 * Called once after table creation on existing installs.
	 *
	 * @return void
	 */
	public static function migrate_from_option() {
		$ids = get_option( 'codecaste_mcs_unused_ids', array() );
		if ( ! is_array( $ids ) || empty( $ids ) ) {
			return;
		}

		foreach ( $ids as $id ) {
			$id = (int) $id;
			if ( $id > 0 ) {
				self::upsert_unused( $id );
			}
		}
	}
}
