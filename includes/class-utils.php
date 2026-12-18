<?php
/**
 * Utility Helpers.
 *
 * @package MediaCleanupScout
 */

namespace MediaCleanupScout;

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Utils
 *
 * Provides statically cached helpers to avoid repeated expensive function calls
 * within a single processing cycle (e.g. batch scanning loops).
 */
class Utils {

	/**
	 * @var string Statically cached upload base path.
	 */
	private static $base_path = null;

	/**
	 * @var string Statically cached upload base path.
	 */
	private static $escaped_base_path = null;

	/**
	 * Get the raw (non-regex-escaped) upload directory base path.
	 * Use this for plain string comparisons (e.g. strpos()). For regex
	 * patterns, use get_escaped_upload_base_path() instead.
	 *
	 * Results are statically cached per PHP request.
	 *
	 * @return string Upload base path (e.g. '/wp-content/uploads/').
	 */
	public static function get_upload_base_path() {
		if ( null !== self::$base_path ) {
			return self::$base_path;
		}

		$upload_dir      = wp_get_upload_dir();
		$base_url        = $upload_dir['baseurl'];
		$base_path       = wp_parse_url( $base_url, PHP_URL_PATH );
		if ( empty( $base_path ) ) {
			$base_path = '/wp-content/uploads/';
		}
		self::$base_path = $base_path;

		return self::$base_path;
	}

	/**
	 * Get the safely escaped upload directory base path for regex matching.
	 * Results are statically cached per PHP request.
	 *
	 * @return string Escaped regex-safe path.
	 */
	public static function get_escaped_upload_base_path() {
		if ( null !== self::$escaped_base_path ) {
			return self::$escaped_base_path;
		}

		$upload_dir = wp_get_upload_dir();
		$base_url   = $upload_dir['baseurl'];
		$base_path  = wp_parse_url( $base_url, PHP_URL_PATH );
		if ( empty( $base_path ) ) {
			$base_path = '/wp-content/uploads/';
		}
		self::$escaped_base_path = preg_quote( $base_path, '/' );

		return self::$escaped_base_path;
	}

	/**
	 * @var string Statically cached upload base URL.
	 */
	private static $base_url = null;

	/**
	 * Get the upload directory base URL.
	 * Results are statically cached per PHP request.
	 *
	 * @return string Upload base URL.
	 */
	public static function get_upload_base_url() {
		if ( null !== self::$base_url ) {
			return self::$base_url;
		}

		$upload_dir     = wp_get_upload_dir();
		self::$base_url = $upload_dir['baseurl'];

		return self::$base_url;
	}

	/**
	 * @var array Statically cached ACF media field names.
	 */
	private static $acf_media_fields = null;

	/**
	 * Check if a given meta key or option name is likely to contain media/attachment IDs.
	 *
	 * Uses an allowlist of standard keys, keyword matching, a denylist to exclude
	 * dimension/count fields, and ACF field type inspection.
	 *
	 * @param string $key The metadata key or option name.
	 * @return bool True if it is likely a media key, false otherwise.
	 */
	public static function is_media_meta_key( $key ) {
		if ( empty( $key ) || ! is_string( $key ) ) {
			return false;
		}

		// Normalize key.
		$key_lower = strtolower( $key );

		// 1. Check direct standard allowlist.
		$allowlist = array(
			'_thumbnail_id',
			'_product_image_gallery',
			'_site_icon',
			'_site_logo',
			'site_logo',
			'custom_logo',
			'site_icon',
			'header_image',
			'background_image',
			'wp_user_avatar',
			'user_avatar',
			'simple_local_avatar',
			'basic_user_avatar',
			'local_avatar',
			'avatar',
			'avatar_id',
			'cupp_upload_meta',
			'metronet_post_thumbnail',
		);
		if ( in_array( $key_lower, $allowlist, true ) ) {
			return true;
		}

		// 2. Check direct denylist (e.g. dimensions, counts, layout options, views, etc.).
		$denylist_keywords = array(
			'width',
			'height',
			'size',
			'column',
			'count',
			'limit',
			'number',
			'order',
			'quantity',
			'stock',
			'price',
			'rate',
			'views',
			'percent',
			'status',
			'visibility',
			'position',
			'margin',
			'padding',
			'opacity',
			'index',
			'type',
			'version',
		);
		foreach ( $denylist_keywords as $keyword ) {
			if ( strpos( $key_lower, $keyword ) !== false ) {
				return false;
			}
		}

		// 3. Check positive keywords.
		$positive_keywords = array(
			'image',
			'img',
			'gallery',
			'file',
			'logo',
			'icon',
			'media',
			'avatar',
			'profile',
			'picture',
			'cover',
			'attachment',
			'thumb',
			'banner',
			'pdf',
			'photo',
			'slide',
			'pic',
			'graphic',
			'artwork',
			'portfolio',
			'background',
			'brand',
			'upload',
			'src',
			'screenshot',
			'snapshot',
			'poster',
			'hero',
			'featured',
			'header',
		);
		foreach ( $positive_keywords as $keyword ) {
			if ( strpos( $key_lower, $keyword ) !== false ) {
				return true;
			}
		}

		// 3b. Keys that end in "id" / "ids" (e.g. "_ccst_screenshot_id", "my_media_ids") normally hold object IDs.
		// The scanner later keeps only values that are real image attachments, so a wrong guess here
		// can only make an image look "used" (safe), never cause a wrongful deletion.
		if ( preg_match( '/(?:^|[_\-\[])ids?\]?$/', $key_lower ) ) {
			return true;
		}

		// 4. Inspect ACF fields if active or available in DB.
		if ( null === self::$acf_media_fields ) {
			self::$acf_media_fields = self::fetch_acf_media_fields();
		}

		if ( in_array( $key, self::$acf_media_fields, true ) ) {
			return true;
		}

		// Also check if it's a sub-key of a serialized array which matches.
		// e.g. "my_field[image]" or similar (sub-keys might contain positive keywords).
		if ( strpos( $key_lower, '[' ) !== false ) {
			// Extract sub-key name e.g. "image" from "my_field[image]"
			if ( preg_match_all( '/\[([^\]]+)\]/', $key_lower, $matches ) ) {
				foreach ( $matches[1] as $sub_key ) {
					// If subkey has a positive keyword and not a denylisted one
					$has_positive = false;
					foreach ( $positive_keywords as $keyword ) {
						if ( strpos( $sub_key, $keyword ) !== false ) {
							$has_positive = true;
							break;
						}
					}
					if ( $has_positive ) {
						$has_negative = false;
						foreach ( $denylist_keywords as $keyword ) {
							if ( strpos( $sub_key, $keyword ) !== false ) {
								$has_negative = true;
								break;
							}
						}
						if ( ! $has_negative ) {
							return true;
						}
					}
				}
			}
		}

		return false;
	}

	/**
	 * Fetch all ACF field names defined as image, file, or gallery.
	 *
	 * @return array Array of ACF field names.
	 */
	private static function fetch_acf_media_fields() {
		$field_names = array();

		// A. If ACF function is available, use it (handles DB + Local JSON files).
		if ( function_exists( 'acf_get_field_groups' ) ) {
			try {
				$groups = acf_get_field_groups();
				if ( is_array( $groups ) ) {
					foreach ( $groups as $group ) {
						$group_id = isset( $group['ID'] ) && $group['ID'] ? $group['ID'] : ( isset( $group['key'] ) ? $group['key'] : null );
						if ( $group_id ) {
							$fields = acf_get_fields( $group_id );
							if ( is_array( $fields ) ) {
								foreach ( $fields as $field ) {
									if ( isset( $field['type'], $field['name'] ) && in_array( $field['type'], array( 'image', 'file', 'gallery' ), true ) ) {
										$field_names[] = $field['name'];
									}
								}
							}
						}
					}
				}
			} catch ( \Exception $e ) {
				// Prevent crashes from third-party call.
			}
		}

		// B. Query database for acf-field posts (fallback and additional coverage).
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$acf_fields = $wpdb->get_results(
			"SELECT post_content FROM {$wpdb->posts} WHERE post_type = 'acf-field'"
		);
		if ( ! empty( $acf_fields ) ) {
			foreach ( $acf_fields as $field ) {
				$content = maybe_unserialize( $field->post_content );
				if ( is_array( $content ) && isset( $content['type'], $content['name'] ) ) {
					if ( in_array( $content['type'], array( 'image', 'file', 'gallery' ), true ) ) {
						$field_names[] = $content['name'];
					}
				}
			}
		}

		return array_unique( $field_names );
	}

	public static function strip_image_size_suffix( $value ) {
		if ( ! is_string( $value ) || empty( $value ) ) {
			return $value;
		}
		// Match -{digits}x{digits} right before a dot and extension.
		// e.g. -1024x576.png -> .png
		$value = preg_replace( '/-(\d+)x(\d+)(?=\.[a-zA-Z0-9]+$)/i', '', $value );
		// Match -scaled right before a dot and extension.
		// e.g. -scaled.jpg -> .jpg
		$value = preg_replace( '/-scaled(?=\.[a-zA-Z0-9]+$)/i', '', $value );
		return $value;
	}

	/**
	 * Get a clean base identifier for an image URL or file path by stripping
	 * the domain, upload base URL/path, size suffixes, and ALL image extensions.
	 *
	 * @param string $value URL or file path.
	 * @return string Cleaned base identifier (e.g. '2023/09/Donna-2').
	 */
	public static function get_clean_base_identifier( $value ) {
		if ( ! is_string( $value ) || empty( $value ) ) {
			return $value;
		}

		// Normalize directory separators.
		$relative = str_replace( '\\', '/', $value );

		// Strip absolute URL base if present.
		$base_url = self::get_upload_base_url();
		if ( ! empty( $base_url ) ) {
			$relative = str_replace( $base_url, '', $relative );
		}

		// Strip base path.
		$base_path         = self::get_upload_base_path();
		$base_path_trimmed = trim( $base_path, '/' );
		$relative          = ltrim( $relative, '/' );
		$relative          = str_replace( $base_path, '', '/' . $relative );
		$relative          = ltrim( $relative, '/' );
		if ( ! empty( $base_path_trimmed ) ) {
			$relative = str_replace( $base_path_trimmed, '', $relative );
		}
		$relative = ltrim( $relative, '/' );

		// Remove query parameters/hashes.
		$relative = strtok( $relative, '?#' );

		// Keep stripping common image extensions to handle double extensions (.jpg.webp, .png.webp, etc.).
		$extensions = array( '.jpg', '.jpeg', '.png', '.gif', '.webp', '.avif' );
		$changed    = true;
		while ( $changed ) {
			$changed = false;
			foreach ( $extensions as $ext ) {
				$len = strlen( $ext );
				if ( substr( strtolower( $relative ), -$len ) === $ext ) {
					$relative = substr( $relative, 0, -$len );
					$changed  = true;
				}
			}
		}

		// Strip size suffixes (e.g. -1024x768 or -scaled)
		$relative = $relative . '.tmp';
		$relative = self::strip_image_size_suffix( $relative );
		$relative = substr( $relative, 0, -4 ); // Remove .tmp

		return $relative;
	}

	/**
	 * Get dynamic HTML describing where an attachment is located/sourced from.
	 *
	 * Checks post_parent, reference index, and usermeta.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string HTML location description.
	 */
	public static function get_image_location_html( $attachment_id ) {
		$attachment_id = (int) $attachment_id;
		if ( $attachment_id <= 0 ) {
			return esc_html__( 'Media Library', 'codecaste-unused-media-usage-audit' );
		}

		$post = get_post( $attachment_id );
		if ( ! $post ) {
			return esc_html__( 'Media Library', 'codecaste-unused-media-usage-audit' );
		}

		$file_path = get_post_meta( $attachment_id, '_wp_attached_file', true );

		if ( ! empty( $file_path ) && ( 0 === strpos( $file_path, 'wp-content/themes/' ) || 0 === strpos( $file_path, 'themes/' ) ) ) {
			$theme_name = wp_get_theme()->get( 'Name' );
			$full_url   = wp_get_attachment_url( $attachment_id );
			if ( empty( $full_url ) ) {
				$full_url = site_url( '/' . ltrim( $file_path, '/' ) );
			}
			return sprintf(
				'<a href="%s" target="_blank" rel="noopener noreferrer" style="color:#2271b1; text-decoration:none;" title="%s">%s (%s)</a>',
				esc_url( $full_url ),
				esc_attr( $file_path ),
				esc_html__( 'Theme Asset', 'codecaste-unused-media-usage-audit' ),
				esc_html( $theme_name )
			);
		}

		$edit_url = get_edit_post_link( $attachment_id, 'raw' );
		if ( empty( $edit_url ) ) {
			$edit_url = admin_url( 'post.php?post=' . $attachment_id . '&action=edit' );
		}

		$file_url   = wp_get_attachment_url( $attachment_id );
		$target_url = ! empty( $edit_url ) ? $edit_url : $file_url;

		return sprintf(
			'<a href="%s" target="_blank" rel="noopener noreferrer" style="color:#2271b1; text-decoration:none;">%s</a>',
			esc_url( $target_url ),
			esc_html__( 'Media Library', 'codecaste-unused-media-usage-audit' )
		);
	}

}
