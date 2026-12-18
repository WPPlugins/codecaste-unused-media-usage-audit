<?php
/**
 * Media Attachment Queries and Deletion Handler.
 *
 * @package MediaCleanupScout
 */

namespace MediaCleanupScout;

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Attachment_Manager
 *
 * Manages classification operations and secure deletion of media library items.
 */
class Attachment_Manager {

	/**
	 * Human-readable reason for the most recent failed delete_attachment() call.
	 *
	 * @var string
	 */
	public static $last_error = '';

	/**
	 * Get list of potentially unused attachments with pagination details.
	 *
	 * @param int $limit  Max records to return.
	 * @param int $offset Offset position.
	 * @return array List of attachments with formatted metadata.
	 */
	public static function get_unused_attachments( $limit = 20, $offset = 0, $orderby = 'date', $order = 'DESC', $m = 0, $search = '' ) {
		$unused_ids = Unused_Table::get_unused_ids( $limit, $offset, $orderby, $order, $m, $search );
		if ( empty( $unused_ids ) ) {
			return array();
		}

		$results = array();
		foreach ( $unused_ids as $id ) {
			$details = self::get_attachment_details( $id );
			if ( $details ) {
				$results[] = $details;
			}
		}

		return $results;
	}

	/**
	 * Get total count of potentially unused attachments.
	 *
	 * @return int
	 */
	public static function get_total_unused_count( $m = 0, $search = '' ) {
		return Unused_Table::get_total_count( $m, $search );
	}

	/**
	 * Count all image attachments in the media library (excluding trash).
	 *
	 * Uses WP_Query instead of direct database access.
	 *
	 * @return int
	 */
	public static function get_total_image_count() {
		$query = new \WP_Query(
			array(
				'post_type'              => 'attachment',
				'post_status'            => array( 'inherit', 'private', 'publish', 'future', 'pending', 'draft' ),
				'posts_per_page'         => 1,
				'fields'                 => 'ids',
				'no_found_rows'          => false,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);

		return (int) $query->found_posts;
	}

	/**
	 * Retrieve standard dimensions and size details for an attachment.
	 *
	 * @param int $attachment_id The media post ID.
	 * @return array|null Details array or null if invalid attachment.
	 */
	public static function get_attachment_details( $attachment_id ) {
		$post = get_post( $attachment_id );
		if ( ! $post || 'attachment' !== $post->post_type ) {
			return null;
		}

		$meta = wp_get_attachment_metadata( $attachment_id );
		$file = get_attached_file( $attachment_id );

		// Dimensions.
		$width      = isset( $meta['width'] ) ? $meta['width'] : '';
		$height     = isset( $meta['height'] ) ? $meta['height'] : '';
		$dimensions = ( ! empty( $width ) && ! empty( $height ) ) ? sprintf( '%d &times; %d', $width, $height ) : __( 'Unknown', 'codecaste-unused-media-usage-audit' );

		// File Size.
		$size_formatted = __( 'Unknown', 'codecaste-unused-media-usage-audit' );
		$resolved_file = Unused_Table::resolve_attachment_path( $attachment_id );
		if ( $resolved_file ) {
			$size_bytes = filesize( $resolved_file );
			if ( $size_bytes > 0 ) {
				$size_formatted = size_format( $size_bytes );
			}
		}

		// Format date.
		$date = get_the_date( get_option( 'date_format' ), $post );

		// File name.
		$filename = $file ? basename( $file ) : __( 'Unknown', 'codecaste-unused-media-usage-audit' );

		// Check if this is a theme asset file outside uploads directory.
		$attached_file  = get_post_meta( $attachment_id, '_wp_attached_file', true );
		$is_theme_asset = ! empty( $attached_file ) && ( 0 === strpos( $attached_file, 'wp-content/themes/' ) || 0 === strpos( $attached_file, 'themes/' ) );

		if ( $is_theme_asset ) {
			$full_url  = site_url( '/' . ltrim( $attached_file, '/' ) );
			$thumb     = $full_url;
			$file_url  = $full_url;
		} else {
			$thumb_url = wp_get_attachment_image_src( $attachment_id, 'thumbnail' );
			$thumb     = $thumb_url ? $thumb_url[0] : '';
			$file_url  = wp_get_attachment_url( $attachment_id );
		}

		// Mime type.
		$mime_type = $post->post_mime_type;

		return array(
			'id'         => (int) $attachment_id,
			'title'      => $post->post_title,
			'filename'   => $filename,
			'url'        => $file_url,
			'thumb'      => $thumb,
			'dimensions' => $dimensions,
			'size'       => $size_formatted,
			'date'       => $date,
			'mime_type'  => $mime_type,
		);
	}

	/**
	 * Safely delete an attachment after double-verifying its unused status.
	 *
	 * @param int $attachment_id The attachment ID to delete.
	 * @return bool True if successfully deleted, false on failure.
	 */
	public static function delete_attachment( $attachment_id ) {
		$attachment_id = (int) $attachment_id;

		// 1. Verify user capability.
		if ( ! current_user_can( 'manage_options' ) ) {
			/* translators: %d: attachment ID */
			self::$last_error = sprintf( __( 'Failed to delete attachment %d: Permission Denied.', 'codecaste-unused-media-usage-audit' ), $attachment_id );
			Logger::log( self::$last_error, 'error' );
			return false;
		}

		// 2. Verify attachment exists.
		$post = get_post( $attachment_id );
		if ( ! $post || 'attachment' !== $post->post_type ) {
			/* translators: %d: attachment ID */
			self::$last_error = sprintf( __( 'Failed to delete attachment %d: Attachment not found.', 'codecaste-unused-media-usage-audit' ), $attachment_id );
			Logger::log( self::$last_error, 'error' );
			return false;
		}

		// 3. Live re-check in reference table and real-time database query to ensure it is not referenced.
		self::$last_error = '';
		$file_path        = get_post_meta( $attachment_id, '_wp_attached_file', true );
		$reason           = '';
		if ( Reference_Index::is_referenced( $attachment_id, $post->guid, $file_path ) ) {
			$reason = __( 'found in the scan reference index', 'codecaste-unused-media-usage-audit' );
		} else {
			$reason = self::check_live_references( $attachment_id );
		}
		if ( '' !== $reason ) {
			/* translators: 1: attachment ID, 2: reason */
			$msg = sprintf( __( 'Aborted deletion of attachment %1$d: still referenced (%2$s).', 'codecaste-unused-media-usage-audit' ), $attachment_id, $reason );
			Logger::log( $msg, 'warning' );
			self::$last_error = $msg;
			// Remove from unused list to prevent showing up again.
			self::remove_from_unused_list( $attachment_id );
			return false;
		}

		// 4. Perform deletion.
		// Set second parameter to false to move to trash if trash is enabled for media (WordPress default).
		// Note: Most media configurations delete immediately, but this honors the WP config safely.

		// If this is a theme asset, resolve the real file path first (must stay inside the themes folder).
		// wp_delete_attachment() only knows about wp-content/uploads/, so a theme file is never removed
		// by it and the next scan will re-import the same image with a new attachment ID.
		$theme_file = '';
		if ( ! empty( $file_path ) && 0 === strpos( $file_path, 'wp-content/themes/' ) ) {
			$real        = realpath( ABSPATH . ltrim( $file_path, '/' ) );
			$themes_root = trailingslashit( wp_normalize_path( get_theme_root() ) );
			if ( $real && 0 === strpos( wp_normalize_path( $real ), $themes_root ) ) {
				$theme_file = $real;
			}
		}

		$result = wp_delete_attachment( $attachment_id, false );

		if ( ! empty( $result ) ) {
			// WordPress does not remove theme files itself, so delete the physical file too.
			if ( $theme_file && file_exists( $theme_file ) ) {
				wp_delete_file( $theme_file );
				/* translators: %s: file path */
				Logger::log( sprintf( __( 'Deleted physical theme asset file: %s.', 'codecaste-unused-media-usage-audit' ), $theme_file ), 'info' );
			}

			/* translators: 1: attachment ID, 2: file name */
			Logger::log( sprintf( __( 'Successfully deleted attachment %1$d: %2$s.', 'codecaste-unused-media-usage-audit' ), $attachment_id, basename( $file_path ) ), 'info' );
			// Remove from both legacy option and new table.
			self::remove_from_unused_list( $attachment_id );
			Unused_Table::remove_unused( $attachment_id );
			return true;
		} else {
			/* translators: %d: attachment ID */
			self::$last_error = sprintf( __( 'Failed to delete attachment %d: WordPress could not delete it (wp_delete_attachment failed).', 'codecaste-unused-media-usage-audit' ), $attachment_id );
			Logger::log( self::$last_error, 'error' );
			return false;
		}
	}

	/**
	 * Verify live database references for a single attachment.
	 *
	 * Uses precise matching only (exact IDs, serialized IDs, block/class ID markers and
	 * URL boundaries) so unrelated numbers or similar file names cannot block deletion.
	 *
	 * @param int $attachment_id The attachment ID.
	 * @return string Empty string if unused, otherwise a short description of what references it.
	 */
	public static function check_live_references( $attachment_id ) {
		global $wpdb;
		$attachment_id = (int) $attachment_id;
		$id_str        = (string) $attachment_id;

		// 0. Theme assets: refuse if any theme code file still mentions the image file name.
		$theme_rel = get_post_meta( $attachment_id, '_wp_attached_file', true );
		if ( ! empty( $theme_rel ) && 0 === strpos( $theme_rel, 'wp-content/themes/' ) ) {
			$code_file = \MediaCleanupScout\Scanners\Theme_Files::find_code_reference( $theme_rel );
			if ( '' !== $code_file ) {
				/* translators: %s: theme file name */
				return sprintf( __( 'used in theme file %s', 'codecaste-unused-media-usage-audit' ), $code_file );
			}
		}

		// 1. Posts that use this attachment as their parent (non-attachment posts).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$parent_id = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_parent = %d AND post_type != 'attachment' LIMIT 1", $attachment_id )
		);
		if ( $parent_id > 0 ) {
			/* translators: %d: post ID */
			return sprintf( __( 'post_parent of post #%d', 'codecaste-unused-media-usage-audit' ), $parent_id );
		}

		// 2. Post meta: exact ID, serialized integer/string ID, or ID inside a comma list.
		// Meta stored on other attachments is ignored (image optimisers such as Smush, EWWW, ShortPixel
		// and Imagify keep byte counts and stats there, which can coincidentally equal an ID).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		$meta_row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT pm.post_id, pm.meta_key FROM {$wpdb->postmeta} pm
				INNER JOIN {$wpdb->posts} pp ON pp.ID = pm.post_id
				WHERE ( pm.meta_value = %s OR pm.meta_value LIKE %s OR pm.meta_value LIKE %s OR FIND_IN_SET( %s, pm.meta_value ) > 0 )
				AND pp.post_type NOT IN ('attachment', 'revision')
				AND pm.meta_key NOT IN ('_wp_attached_file', '_wp_attachment_metadata', '_wp_old_slug', '_edit_lock', '_edit_last')
				AND pm.meta_key NOT LIKE %s
				AND pm.meta_key NOT LIKE %s
				AND pm.meta_key NOT LIKE %s
				AND pm.post_id != %d
				LIMIT 1",
				$id_str,
				'%i:' . $attachment_id . ';%',
				'%s:' . strlen( $id_str ) . ':"' . $attachment_id . '";%',
				$id_str,
				'\\_wp\\_attachment%',
				'%smush%',
				'%smpro%',
				$attachment_id
			)
		);
		if ( $meta_row ) {
			/* translators: 1: meta key, 2: post ID */
			return sprintf( __( 'post meta "%1$s" on post #%2$d', 'codecaste-unused-media-usage-audit' ), $meta_row->meta_key, $meta_row->post_id );
		}

		// 3. Post content: URL (with boundary) or explicit block/class/shortcode ID markers.
		$guid      = $wpdb->get_var( $wpdb->prepare( "SELECT guid FROM {$wpdb->posts} WHERE ID = %d", $attachment_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$file_path = get_post_meta( $attachment_id, '_wp_attached_file', true );
		if ( empty( $file_path ) && ! empty( $guid ) ) {
			$file_path = basename( $guid );
		}

		$url_regex = '';
		$like      = '';
		if ( ! empty( $file_path ) ) {
			$file_path = \MediaCleanupScout\Utils::strip_image_size_suffix( $file_path );
			$info      = pathinfo( $file_path );
			$base_path = ( '.' !== $info['dirname'] ) ? $info['dirname'] . '/' . $info['filename'] : $info['filename'];
			$like      = '%' . $wpdb->esc_like( $base_path ) . '%';
			// base path must be followed by an extension, -scaled, or a -WxH size suffix, not by another word.
			$url_regex = '#' . preg_quote( $base_path, '#' ) . '(-scaled)?(-\d+x\d+)?\.[A-Za-z0-9]+#i';
		}
		$id_regex = '#"id"\s*:\s*' . $attachment_id . '(?!\d)|wp-image-' . $attachment_id . '(?!\d)|\[gallery[^\]]*ids="[^"]*(?<!\d)' . $attachment_id . '(?!\d)|"ids"\s*:\s*\[[^\]]*(?<!\d)' . $attachment_id . '(?!\d)#';

		$candidates = array();
		if ( '' !== $like ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$candidates = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT ID, post_content FROM {$wpdb->posts} WHERE post_type NOT IN ('attachment','revision') AND post_status != 'trash' AND ( post_content LIKE %s OR post_content LIKE %s ) LIMIT 300",
					$like,
					'%' . $wpdb->esc_like( $id_str ) . '%'
				)
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$candidates = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT ID, post_content FROM {$wpdb->posts} WHERE post_type NOT IN ('attachment','revision') AND post_status != 'trash' AND post_content LIKE %s LIMIT 300",
					'%' . $wpdb->esc_like( $id_str ) . '%'
				)
			);
		}
		foreach ( (array) $candidates as $row ) {
			if ( '' !== $url_regex && preg_match( $url_regex, $row->post_content ) ) {
				/* translators: %d: post ID */
				return sprintf( __( 'file URL used in content of post #%d', 'codecaste-unused-media-usage-audit' ), $row->ID );
			}
			if ( preg_match( $id_regex, $row->post_content ) ) {
				/* translators: %d: post ID */
				return sprintf( __( 'attachment ID used in content of post #%d', 'codecaste-unused-media-usage-audit' ), $row->ID );
			}
		}

		// 4. Options: site identity, header/background and widget / theme mod settings.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$option_name = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options}
				WHERE ( option_value = %s OR option_value LIKE %s OR option_value LIKE %s )
				AND ( option_name IN ('custom_logo', 'site_icon', 'header_image', 'background_image') OR option_name LIKE %s OR option_name LIKE %s )
				LIMIT 1",
				$id_str,
				'%;i:' . $attachment_id . ';%',
				'%:"' . $attachment_id . '"%',
				'widget\\_%',
				'theme\\_mods\\_%'
			)
		);
		if ( $option_name ) {
			/* translators: %s: option name */
			return sprintf( __( 'option "%s"', 'codecaste-unused-media-usage-audit' ), $option_name );
		}

		return '';
	}

	/**
	 * Helper to remove an ID from the unused list option.
	 *
	 * @param int $attachment_id The media ID.
	 */
	private static function remove_from_unused_list( $attachment_id ) {
		$unused_ids = get_option( 'codecaste_mcs_unused_ids', array() );
		if ( is_array( $unused_ids ) ) {
			$key = array_search( (int) $attachment_id, $unused_ids, true );
			if ( false !== $key ) {
				unset( $unused_ids[ $key ] );
				// Re-index array.
				$unused_ids = array_values( $unused_ids );
				// autoload=false: only read during scans / admin pages.
				update_option( 'codecaste_mcs_unused_ids', $unused_ids, false );

				// Synchronize status statistics.
				$status = Scan_Manager::get_status();
				if ( 'completed' === $status['status'] ) {
					$status['stats']['unused_images'] = count( $unused_ids );
					// Assume it's now deleted (not in use). If they re-scan it won't show.
					Scan_Manager::save_status( $status );
				}
			}
		}
	}
}
