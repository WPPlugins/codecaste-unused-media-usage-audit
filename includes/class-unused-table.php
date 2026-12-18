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

			// A newly indexed unused file adds to the "space to free" total.
			if ( $result ) {
				self::adjust_storage_cache( $attachment_id, 0, 1 );
			}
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

		// A removed unused row (deleted, or now in use) lowers "space to free".
		if ( $result ) {
			self::adjust_storage_cache( $attachment_id, 0, -1 );
		}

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
		self::reset_unused_storage_cache();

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

	/**
	 * Transient key holding the cached storage totals.
	 */
	const STORAGE_CACHE_KEY = 'codecaste_mcs_storage_stats';

	/**
	 * How long the storage totals stay cached (seconds). The cache is also kept
	 * up to date incrementally as files are added, deleted or (un)marked unused,
	 * so this is only a safety net against drift.
	 */
	const STORAGE_CACHE_TTL = HOUR_IN_SECONDS;

	/**
	 * Get cached disk-usage totals for the media library.
	 *
	 * File sizes are read from disk only on a cache miss, in a single pass over
	 * all attachments (unused files are a subset of that pass).
	 *
	 * @return array{total:int,unused:int} Totals in bytes.
	 */
	public static function get_storage_stats() {
		$cached = get_transient( self::STORAGE_CACHE_KEY );
		if ( is_array( $cached ) && isset( $cached['total'], $cached['unused'] ) ) {
			return array(
				'total'  => (int) $cached['total'],
				'unused' => (int) $cached['unused'],
			);
		}

		global $wpdb;
		$table = self::get_table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$all_ids = $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment'" );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$unused_ids = array_flip( array_map( 'intval', (array) $wpdb->get_col( "SELECT attachment_id FROM {$table} WHERE status = 'unused'" ) ) );

		$total_bytes  = 0;
		$unused_bytes = 0;

		foreach ( (array) $all_ids as $id ) {
			$id   = (int) $id;
			$file = self::resolve_attachment_path( $id );
			if ( ! $file ) {
				continue;
			}
			$size = filesize( $file );
			if ( false === $size ) {
				continue;
			}
			$total_bytes += (int) $size;
			if ( isset( $unused_ids[ $id ] ) ) {
				$unused_bytes += (int) $size;
			}
		}

		$stats = array(
			'total'  => $total_bytes,
			'unused' => $unused_bytes,
		);

		set_transient( self::STORAGE_CACHE_KEY, $stats, self::STORAGE_CACHE_TTL );

		return $stats;
	}

	/**
	 * Calculate total disk space (in bytes) used by all unused attachments.
	 *
	 * @return int Total size in bytes.
	 */
	public static function get_unused_storage_bytes() {
		$stats = self::get_storage_stats();
		return $stats['unused'];
	}

	/**
	 * Calculate total disk space (in bytes) used by all media attachments.
	 *
	 * @return int Total size in bytes.
	 */
	public static function get_total_storage_bytes() {
		$stats = self::get_storage_stats();
		return $stats['total'];
	}

	/**
	 * Discard the cached storage totals so they are recalculated on next use.
	 *
	 * Safe to use as a WordPress action or filter callback: it returns its
	 * first argument unchanged.
	 *
	 * @param mixed $passthrough Optional value to hand back (filter usage).
	 * @return mixed The value passed in.
	 */
	public static function flush_storage_cache( $passthrough = null ) {
		delete_transient( self::STORAGE_CACHE_KEY );
		return $passthrough;
	}

	/**
	 * Resolve an attachment's real file path on disk.
	 *
	 * Normal uploads resolve through get_attached_file(). Theme assets are
	 * stored relative to the site root / wp-content (not /uploads/), so they
	 * need an extra lookup.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string|false Absolute path, or false if the file is missing.
	 */
	public static function resolve_attachment_path( $attachment_id ) {
		$attachment_id = (int) $attachment_id;
		$file          = get_attached_file( $attachment_id );
		if ( $file && file_exists( $file ) ) {
			return $file;
		}

		$rel = get_post_meta( $attachment_id, '_wp_attached_file', true );
		if ( ! $rel ) {
			return false;
		}
		$rel = ltrim( $rel, '/' );

		$candidates = array();
		if ( 0 === strpos( $rel, 'wp-content/' ) ) {
			$candidates[] = ABSPATH . $rel;
			$candidates[] = dirname( WP_CONTENT_DIR ) . '/' . $rel;
		} elseif ( 0 === strpos( $rel, 'themes/' ) ) {
			$candidates[] = WP_CONTENT_DIR . '/' . $rel;
		}

		foreach ( $candidates as $candidate ) {
			if ( file_exists( $candidate ) ) {
				return $candidate;
			}
		}

		return false;
	}

	/**
	 * Size in bytes of an attachment's original file (0 if missing).
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return int
	 */
	private static function get_attachment_file_size( $attachment_id ) {
		$file = self::resolve_attachment_path( (int) $attachment_id );
		if ( ! $file ) {
			return 0;
		}
		$size = filesize( $file );
		return false === $size ? 0 : (int) $size;
	}

	/**
	 * Update the cached totals by one attachment's file size, so the dashboard
	 * reflects a change instantly without re-reading every file on disk.
	 * Does nothing when no cache exists (the next read recalculates anyway).
	 *
	 * @param int $attachment_id Attachment ID.
	 * @param int $total_sign    +1 / -1 / 0: change to the total-space figure.
	 * @param int $unused_sign   +1 / -1 / 0: change to the space-to-free figure.
	 * @return void
	 */
	public static function adjust_storage_cache( $attachment_id, $total_sign, $unused_sign ) {
		$cached = get_transient( self::STORAGE_CACHE_KEY );
		if ( ! is_array( $cached ) || ! isset( $cached['total'], $cached['unused'] ) ) {
			return;
		}

		$size = self::get_attachment_file_size( $attachment_id );
		if ( $size <= 0 ) {
			return;
		}

		set_transient(
			self::STORAGE_CACHE_KEY,
			array(
				'total'  => max( 0, (int) $cached['total'] + ( $total_sign * $size ) ),
				'unused' => max( 0, (int) $cached['unused'] + ( $unused_sign * $size ) ),
			),
			self::STORAGE_CACHE_TTL
		);
	}

	/**
	 * Hook: a new attachment was uploaded.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return void
	 */
	public static function on_attachment_added( $attachment_id ) {
		self::adjust_storage_cache( $attachment_id, 1, 0 );
	}

	/**
	 * Hook: an attachment is about to be deleted (its file still exists here).
	 * Only the total is adjusted; the unused figure is adjusted by
	 * remove_unused() when the attachment's unused row is removed.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return void
	 */
	public static function on_attachment_deleting( $attachment_id ) {
		self::adjust_storage_cache( $attachment_id, -1, 0 );
	}

	/**
	 * Set the cached "space to free" figure to zero (the unused index was cleared).
	 *
	 * @return void
	 */
	private static function reset_unused_storage_cache() {
		$cached = get_transient( self::STORAGE_CACHE_KEY );
		if ( is_array( $cached ) && isset( $cached['total'] ) ) {
			set_transient(
				self::STORAGE_CACHE_KEY,
				array(
					'total'  => (int) $cached['total'],
					'unused' => 0,
				),
				self::STORAGE_CACHE_TTL
			);
		}
	}
}
