<?php
/**
 * Options Scanner.
 *
 * @package MediaCleanupScout
 */

namespace MediaCleanupScout\Scanners;

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Options
 *
 * Scans wp_options table for image references.
 */
class Options implements Interface_Scanner {

	/**
	 * Scan the options data for image references.
	 *
	 * @param mixed $data Array of options (each should have option_name and option_value).
	 * @return array Extracted references.
	 */
	public function scan( $data ) {
		if ( empty( $data ) || ! is_array( $data ) ) {
			return array();
		}

		$references = array();

		$escaped_base_path = \MediaCleanupScout\Utils::get_escaped_upload_base_path();

		foreach ( $data as $option ) {
			$option_name  = isset( $option->option_name ) ? $option->option_name : '';
			$option_value = isset( $option->option_value ) ? $option->option_value : '';

			if ( empty( $option_name ) || empty( $option_value ) ) {
				continue;
			}

			$this->extract_references_from_value( $option_value, $option_name, $escaped_base_path, $references );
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
	 * Recursively extract attachment IDs and URLs from an option value.
	 *
	 * @param mixed  $value             The option value to inspect.
	 * @param string $option_name       The option name.
	 * @param string $escaped_base_path The escaped upload folder base path.
	 * @param array  $references        Passed by reference to aggregate results.
	 */
	private function extract_references_from_value( $value, $option_name, $escaped_base_path, &$references ) {
		if ( empty( $value ) ) {
			return;
		}

		// Handle serialized values.
		if ( is_serialized( $value ) ) {
			// maybe_unserialize() is WordPress's safe unserializer — no @ silencer needed.
			$unserialized = maybe_unserialize( $value );
			if ( $unserialized !== $value ) {
				$this->extract_references_from_value( $unserialized, $option_name, $escaped_base_path, $references );
			}
			return;
		}

		// Handle JSON strings (e.g. raw JSON strings from page builders, custom widgets, theme options).
		if ( is_string( $value ) && ( strpos( $value, '{' ) === 0 || strpos( $value, '[' ) === 0 ) ) {
			$json_decoded = json_decode( $value, true );
			if ( json_last_error() === JSON_ERROR_NONE ) {
				$this->extract_references_from_value( $json_decoded, $option_name, $escaped_base_path, $references );
				return;
			}
		}

		// Handle arrays/objects.
		if ( is_array( $value ) || is_object( $value ) ) {
			foreach ( (array) $value as $sub_key => $sub_value ) {
				$this->extract_references_from_value( $sub_value, $option_name . '[' . $sub_key . ']', $escaped_base_path, $references );
			}
			return;
		}

		// Handle single scalars.
		if ( is_scalar( $value ) ) {
			$value_str = (string) $value;

			// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- PHP array keys, not DB queries.
			// 1. Is it a clean integer? (e.g., custom_logo = 125, site_icon = 45)
			if ( ctype_digit( $value_str ) ) {
				if ( \MediaCleanupScout\Utils::is_media_meta_key( $option_name ) ) {
					$int_val = (int) $value_str;
					if ( $int_val > 0 ) {
						$references[] = array(
							'ref_value'   => $value_str,
							'ref_type'    => 'id',
							'source_type' => 'option',
							'source_id'   => $option_name,
							'meta_key'    => null,
						);
					}
				}
				return;
			}

			// 2. Is it a URL to the uploads folder?
			$url_pattern = '/(?:https?:\/\/[^\s"\'<>]+)?' . $escaped_base_path . '[^\s"\'<>]+/i';
			if ( preg_match( $url_pattern, $value_str, $url_match ) ) {
				// Reconstruct the matched URL segment to support HTML wrapper scenarios.
				$clean_url    = strtok( $url_match[0], '?#' );
				$references[] = array(
					'ref_value'   => $clean_url,
					'ref_type'    => 'url',
					'source_type' => 'option',
					'source_id'   => $option_name,
					'meta_key'    => null,
				);
			}
			// phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_key
		}
	}

}
