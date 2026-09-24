<?php
/**
 * Post Meta Scanner.
 *
 * @package MediaCleanupScout
 */

namespace MediaCleanupScout\Scanners;

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Post_Meta
 *
 * Scans postmeta table for image references.
 */
class Post_Meta implements Interface_Scanner {

	/**
	 * Scan meta rows for image references.
	 *
	 * @param mixed $data Array of meta rows (each row should have post_id, meta_key, meta_value).
	 * @return array Extracted references.
	 */
	public function scan( $data ) {
		if ( empty( $data ) || ! is_array( $data ) ) {
			return array();
		}

		$references = array();

		$escaped_base_path = \MediaCleanupScout\Utils::get_escaped_upload_base_path();

		// Skip keys that are known to never contain media references (performance helper).
		$skip_keys = array(
			'_edit_lock',
			'_edit_last',
			'_wp_page_template',
			'_wp_attachment_metadata',
			'_wp_attached_file',
			'_elementor_data', // Scanned separately by Elementor scanner.
			'_elementor_css',
			'_elementor_version',
			'_elementor_pro_version',
		);

		foreach ( $data as $row ) {
			// Validate row properties.
			$post_id    = isset( $row->post_id ) ? $row->post_id : 0;
			$meta_key   = isset( $row->meta_key ) ? $row->meta_key : '';
			$meta_value = isset( $row->meta_value ) ? $row->meta_value : '';

			if ( empty( $post_id ) || empty( $meta_key ) || empty( $meta_value ) ) {
				continue;
			}

			if ( in_array( $meta_key, $skip_keys, true ) ) {
				continue;
			}

			$this->extract_references_from_value( $meta_value, $post_id, $meta_key, $escaped_base_path, $references );
		}

		// Batch verify extracted IDs to avoid N+1 queries.
		$potential_ids = array();
		foreach ( $references as $ref ) {
			if ( 'id' === $ref['ref_type'] ) {
				$potential_ids[] = (int) $ref['ref_value'];
			}
		}

		if ( ! empty( $potential_ids ) ) {
			global $wpdb;
			$potential_ids = array_unique( $potential_ids );
			$ids_list      = implode( ',', array_map( 'intval', $potential_ids ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$valid_ids     = $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE ID IN ($ids_list) AND post_type = 'attachment' AND post_mime_type LIKE 'image/%' AND post_status != 'trash'" );
			$valid_ids     = array_map( 'intval', $valid_ids );

			$filtered_references = array();
			foreach ( $references as $ref ) {
				if ( 'id' === $ref['ref_type'] ) {
					if ( in_array( (int) $ref['ref_value'], $valid_ids, true ) ) {
						$filtered_references[] = $ref;
					}
				} else {
					$filtered_references[] = $ref;
				}
			}
			$references = $filtered_references;
		}

		return $references;
	}

	/**
	 * Recursively extract attachment IDs and URLs from a meta value.
	 *
	 * @param mixed  $value             The meta value to inspect.
	 * @param int    $post_id           The post ID.
	 * @param string $meta_key          The meta key.
	 * @param string $escaped_base_path The escaped upload folder base path.
	 * @param array  $references        Passed by reference to aggregate results.
	 */
	private function extract_references_from_value( $value, $post_id, $meta_key, $escaped_base_path, &$references ) {
		if ( empty( $value ) ) {
			return;
		}

		// Handle serialized data.
		if ( is_serialized( $value ) ) {
			// maybe_unserialize() is WordPress's safe unserializer — no @ silencer needed.
			$unserialized = maybe_unserialize( $value );
			if ( $unserialized !== $value ) {
				$this->extract_references_from_value( $unserialized, $post_id, $meta_key, $escaped_base_path, $references );
			}
			return;
		}

		// Handle JSON strings (e.g. raw JSON strings from Divi, Beaver Builder, etc.).
		if ( is_string( $value ) && ( strpos( $value, '{' ) === 0 || strpos( $value, '[' ) === 0 ) ) {
			$json_decoded = json_decode( $value, true );
			if ( json_last_error() === JSON_ERROR_NONE ) {
				$this->extract_references_from_value( $json_decoded, $post_id, $meta_key, $escaped_base_path, $references );
				return;
			}
		}

		// Handle arrays (e.g. from unserialized meta, ACF gallery arrays, repeater rows).
		if ( is_array( $value ) || is_object( $value ) ) {
			foreach ( (array) $value as $sub_key => $sub_value ) {
				$this->extract_references_from_value( $sub_value, $post_id, $meta_key . '[' . $sub_key . ']', $escaped_base_path, $references );
			}
			return;
		}

		// Handle single string/numeric values.
		if ( is_scalar( $value ) ) {
			$value_str = (string) $value;

			// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- PHP array keys, not DB queries.
			// 1. Is it a clean integer? (e.g. _thumbnail_id = 125, ACF image ID)
			if ( ctype_digit( $value_str ) ) {
				if ( \MediaCleanupScout\Utils::is_media_meta_key( $meta_key ) ) {
					$int_val = (int) $value_str;
					if ( $int_val > 0 ) {
						$references[] = array(
							'ref_value'   => $value_str,
							'ref_type'    => 'id',
							'source_type' => 'postmeta',
							'source_id'   => $post_id,
							'meta_key'    => $meta_key,
						);
					}
				}
				return;
			}

			// 2. Is it a WooCommerce product gallery style list of IDs? (e.g. "12,45,78")
			if ( preg_match( '/^\d+(?:\s*,\s*\d+)+$/', $value_str ) ) {
				if ( \MediaCleanupScout\Utils::is_media_meta_key( $meta_key ) ) {
					$ids = array_map( 'trim', explode( ',', $value_str ) );
					foreach ( $ids as $id ) {
						if ( ! empty( $id ) ) {
							$int_val = (int) $id;
							if ( $int_val > 0 ) {
								$references[] = array(
									'ref_value'   => $id,
									'ref_type'    => 'id',
									'source_type' => 'postmeta',
									'source_id'   => $post_id,
									'meta_key'    => $meta_key,
								);
							}
						}
					}
				}
				return;
			}

			// Normalize string by unescaping JSON/unicode characters (e.g. \u003Cimg, \u0022, \/wp-content\/uploads\/).
			$normalized_str = preg_replace_callback( '/\\\\u([0-9a-fA-F]{4})/', function( $m ) {
				return mb_convert_encoding( pack( 'H*', $m[1] ), 'UTF-8', 'UCS-2BE' );
			}, $value_str );
			$normalized_str = str_replace( array( '\\/', '\\"' ), array( '/', '"' ), $normalized_str );

			// 3. Scan for wp-image-{ID} or attachment_{ID} CSS classes in HTML string (e.g. class="wp-image-9510").
			if ( preg_match_all( '/\b(?:wp-image|attachment)[-_](\d+)\b/i', $normalized_str, $wp_img_matches ) ) {
				foreach ( $wp_img_matches[1] as $img_id ) {
					$int_val = (int) $img_id;
					if ( $int_val > 0 ) {
						$references[] = array(
							'ref_value'   => (string) $int_val,
							'ref_type'    => 'id',
							'source_type' => 'postmeta',
							'source_id'   => $post_id,
							'meta_key'    => $meta_key,
						);
					}
				}
			}

			// 4. Is it a URL to the uploads folder?
			// Matches both absolute and relative URLs (all occurrences via preg_match_all).
			$url_pattern = '/(?:https?:\/\/[^\s"\'<>]+)?' . $escaped_base_path . '[^\s"\'<>]+/i';
			if ( preg_match_all( $url_pattern, $normalized_str, $url_matches ) ) {
				foreach ( $url_matches[0] as $raw_matched_url ) {
					$clean_url = strtok( trim( $raw_matched_url, '"\'<>\\' ), '?#' );
					if ( ! empty( $clean_url ) ) {
						$references[] = array(
							'ref_value'   => $clean_url,
							'ref_type'    => 'url',
							'source_type' => 'postmeta',
							'source_id'   => $post_id,
							'meta_key'    => $meta_key,
						);
					}
				}
			}
			// phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_key
		}
	}

}
