<?php
/**
 * Post Content Scanner.
 *
 * @package MediaCleanupScout
 */

namespace MediaCleanupScout\Scanners;

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Post_Content
 *
 * Scans post_content fields for image references.
 */
class Post_Content implements Interface_Scanner {

	/**
	 * Shortcode attribute names that are known to carry media attachment IDs.
	 *
	 * This allowlist prevents false "in use" results from layout/presentation
	 * attributes whose numeric value happens to collide with a real attachment ID
	 * (e.g. `[gallery columns="5"]` must NOT treat "5" as attachment ID 5).
	 * Add new names here rather than reverting to "match any numeric attribute",
	 * which caused systematic false positives.
	 *
	 * @var string[]
	 */
	protected $allowed_id_attributes = array(
		'id',
		'ids',
		'attachment_id',
		'attachment',
		'image',
		'image_id',
		'gallery',
		'thumbnail_id',
		'logo',
	);

	/**
	 * Scan a post object or array of posts for references.
	 *
	 * @param mixed $data Expects a post object, or array of post objects.
	 * @return array Extracted references.
	 */
	public function scan( $data ) {
		if ( empty( $data ) ) {
			return array();
		}

		$posts      = is_array( $data ) ? $data : array( $data );
		$references = array();

		$escaped_base_path = \MediaCleanupScout\Utils::get_escaped_upload_base_path();
		$base_path          = \MediaCleanupScout\Utils::get_upload_base_path();

		foreach ( $posts as $post ) {
			if ( ! is_object( $post ) || empty( $post->post_content ) ) {
				continue;
			}

			$content = $post->post_content;
			$post_id = $post->ID;

			// Unescape JSON / unicode characters commonly present in Gutenberg / ACF block comment attributes
			// (e.g. \u003Cimg src=\u0022http:\/\/... \u0022).
			$normalized_content = preg_replace_callback( '/\\\\u([0-9a-fA-F]{4})/', function( $m ) {
				return mb_convert_encoding( pack( 'H*', $m[1] ), 'UTF-8', 'UCS-2BE' );
			}, $content );
			$normalized_content = str_replace( array( '\\/', '\\"' ), array( '/', '"' ), $normalized_content );

			// 1. Scan for standard and lazy-load image attributes referencing the upload directory.
			// Covers: src, href, data-src, data-lazy-src, data-lazy, srcset.
			$url_pattern = '/(?:src|href|data-src|data-lazy-src|data-lazy|srcset)=["\']([^"\']+' . $escaped_base_path . '[^"\']+)["\']/i';
			if ( preg_match_all( $url_pattern, $normalized_content, $url_matches ) ) {
				foreach ( $url_matches[1] as $raw_url_value ) {
					// srcset values are comma-separated "url descriptor" pairs — process each URL segment.
					$segments = strpos( $raw_url_value, ',' ) !== false
						? array_map( 'trim', explode( ',', $raw_url_value ) )
						: array( $raw_url_value );

					foreach ( $segments as $segment ) {
						// A srcset segment may be "url.jpg 2x" — grab the URL part only.
						$url = preg_split( '/\s+/', trim( $segment ) )[0];
						if ( empty( $url ) || strpos( $url, $base_path ) === false ) {
							continue;
						}
						// Normalize URL (strip queries/hashes).
						$clean_url = strtok( $url, '?#' );
						// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- PHP array keys, not DB queries.
						$references[] = array(
							'ref_value'   => $clean_url,
							'ref_type'    => 'url',
							'source_type' => 'post',
							'source_id'   => $post_id,
							'meta_key'    => 'post_content_url',
						);
						// phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					}
				}
			}

			// 2. Scan for Gutenberg block attribute IDs (including ACF Blocks, nested blocks, and galleries).
			if ( function_exists( 'parse_blocks' ) ) {
				$blocks    = parse_blocks( $content );
				$block_ids = array();
				$this->extract_block_attachment_ids( $blocks, $block_ids );
				foreach ( array_unique( $block_ids ) as $id ) {
					// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- PHP array keys, not DB queries.
					$references[] = array(
						'ref_value'   => (string) $id,
						'ref_type'    => 'id',
						'source_type' => 'post',
						'source_id'   => $post_id,
						'meta_key'    => 'gutenberg_block_id',
					);
					// phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				}
			}

			// 3. Scan for classic and custom Shortcode attributes.
			// Only attribute NAMES on the allowlist ($allowed_id_attributes) are treated as
			// potential attachment ID carriers. This prevents layout/numeric attributes
			// (columns, width, limit, etc.) from triggering false "in use" results.
			if ( preg_match_all( '/\[[a-zA-Z0-9_\-]+([^\]]*?)\]/i', $content, $shortcode_matches ) ) {
				foreach ( $shortcode_matches[1] as $attr_str ) {
					if ( empty( $attr_str ) ) {
						continue;
					}
					// Match attribute key and value (quoted or unquoted).
					if ( preg_match_all( '/(\w+)\s*=\s*(?:["\']([^"\']*)["\']|([^\s\'"]+))/i', $attr_str, $attr_matches ) ) {
						foreach ( $attr_matches[1] as $idx => $attr_key ) {
							$val       = ( '' !== $attr_matches[2][ $idx ] ) ? $attr_matches[2][ $idx ] : $attr_matches[3][ $idx ];
							$value_val = $val;
							if ( empty( $value_val ) ) {
								continue;
							}

							// Case A: Comma-separated list of IDs — only for allowlisted keys.
							if ( preg_match( '/^\d+(?:\s*,\s*\d+)+$/', $value_val ) ) {
								if ( in_array( strtolower( $attr_key ), $this->allowed_id_attributes, true ) ) {
									$ids = array_map( 'trim', explode( ',', $value_val ) );
									foreach ( $ids as $id ) {
										if ( is_numeric( $id ) ) {
											$int_val = (int) $id;
											if ( $int_val > 0 ) {
												// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- PHP array keys, not DB queries.
												$references[] = array(
													'ref_value'   => (string) $int_val,
													'ref_type'    => 'id',
													'source_type' => 'post',
													'source_id'   => $post_id,
													'meta_key'    => 'shortcode_attr_id',
												);
												// phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_key
											}
										}
									}
								}
								continue;
							}

							// Case B: Clean integer ID — only for allowlisted keys.
							if ( ctype_digit( $value_val ) ) {
								if ( in_array( strtolower( $attr_key ), $this->allowed_id_attributes, true ) ) {
									$int_val = (int) $value_val;
									if ( $int_val > 0 ) {
										// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- PHP array keys, not DB queries.
										$references[] = array(
											'ref_value'   => (string) $int_val,
											'ref_type'    => 'id',
											'source_type' => 'post',
											'source_id'   => $post_id,
											'meta_key'    => 'shortcode_attr_id',
										);
										// phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_key
									}
								}
								continue;
							}

							// Case C: URL reference to the uploads directory (any attribute name).
							if ( preg_match( '/' . $escaped_base_path . '([^\s"\'<>]+)/i', $value_val ) ) {
								$clean_url = strtok( $value_val, '?#' );
								// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- PHP array keys, not DB queries.
								$references[] = array(
									'ref_value'   => $clean_url,
									'ref_type'    => 'url',
									'source_type' => 'post',
									'source_id'   => $post_id,
									'meta_key'    => 'shortcode_attr_url',
								);
								// phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_key
							}
						}
					}
				}
			}

			// 4. Scan for wp-image-{ID} or attachment_{ID} CSS classes in HTML post_content.
			if ( preg_match_all( '/\b(?:wp-image|attachment)[-_](\d+)\b/i', $normalized_content, $wp_img_matches ) ) {
				foreach ( $wp_img_matches[1] as $img_id ) {
					$int_val = (int) $img_id;
					if ( $int_val > 0 ) {
						// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- PHP array keys, not DB queries.
						$references[] = array(
							'ref_value'   => (string) $int_val,
							'ref_type'    => 'id',
							'source_type' => 'post',
							'source_id'   => $post_id,
							'meta_key'    => 'wp_image_class_id',
						);
						// phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					}
				}
			}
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
	 * Recursively extract attachment IDs from parsed block array.
	 *
	 * @param array $blocks    Array of parsed blocks.
	 * @param array $found_ids Accumulated IDs.
	 */
	private function extract_block_attachment_ids( array $blocks, &$found_ids ) {
		foreach ( $blocks as $block ) {
			if ( ! empty( $block['attrs'] ) ) {
				$this->extract_ids_from_attrs( $block['attrs'], $found_ids );
			}
			if ( ! empty( $block['innerBlocks'] ) ) {
				$this->extract_block_attachment_ids( $block['innerBlocks'], $found_ids );
			}
		}
	}

	/**
	 * Helper to recursively search an attributes array for attachment IDs.
	 *
	 * @param array $attrs     Attributes array.
	 * @param array $found_ids Accumulated IDs.
	 * @param bool  $is_media_context Parent context key matches a media key.
	 */
	private function extract_ids_from_attrs( array $attrs, &$found_ids, $is_media_context = false ) {
		foreach ( $attrs as $key => $val ) {
			$current_media_context = $is_media_context;

			if ( ! is_numeric( $key ) ) {
				$key_lower = strtolower( (string) $key );
				if ( in_array( $key_lower, $this->allowed_id_attributes, true ) || \MediaCleanupScout\Utils::is_media_meta_key( $key ) ) {
					$current_media_context = true;
				} else {
					$current_media_context = false;
				}
			}

			if ( is_array( $val ) ) {
				$this->extract_ids_from_attrs( $val, $found_ids, $current_media_context );
			} elseif ( is_numeric( $val ) ) {
				if ( $current_media_context ) {
					$int_val = (int) $val;
					if ( $int_val > 0 ) {
						$found_ids[] = $int_val;
					}
				}
			}
		}
	}

}
