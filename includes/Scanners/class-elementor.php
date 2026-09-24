<?php
/**
 * Elementor JSON Data Scanner.
 *
 * @package MediaCleanupScout
 */

namespace MediaCleanupScout\Scanners;

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Elementor
 *
 * Scans Elementor's JSON structured postmeta (_elementor_data) for image references.
 */
class Elementor implements Interface_Scanner {

	/**
	 * Scan Elementor postmeta value.
	 *
	 * Expects $data to be an associative array:
	 * [
	 *     'post_id'    => int,
	 *     'meta_value' => string (JSON encoded Elementor data)
	 * ]
	 *
	 * @param mixed $data The Elementor meta details.
	 * @return array Extracted references.
	 */
	public function scan( $data ) {
		if ( empty( $data ) || ! is_array( $data ) ) {
			return array();
		}

		$post_id    = isset( $data['post_id'] ) ? (int) $data['post_id'] : 0;
		$meta_value = isset( $data['meta_value'] ) ? $data['meta_value'] : '';

		if ( empty( $post_id ) || empty( $meta_value ) ) {
			return array();
		}

		// Decode the Elementor JSON layout tree.
		$elements = json_decode( $meta_value, true );
		if ( ! is_array( $elements ) ) {
			return array();
		}

		$references = array();
		$this->traverse_elementor_tree( $elements, $post_id, $references );

		return $references;
	}

	/**
	 * Recursively walk the Elementor layout tree and collect references.
	 *
	 * @param array $tree       Nested element arrays.
	 * @param int   $post_id    The originating Post ID.
	 * @param array $references Passed by reference to collect references.
	 */
	private function traverse_elementor_tree( array $tree, $post_id, &$references ) {
		// Detect standard Elementor media settings structure:
		// e.g. "image": { "id": 125, "url": "..." }.
		// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- PHP array keys, not DB queries.
		if ( isset( $tree['id'] ) && isset( $tree['url'] ) ) {
			if ( is_numeric( $tree['id'] ) ) {
				$references[] = array(
					'ref_value'   => (string) $tree['id'],
					'ref_type'    => 'id',
					'source_type' => 'elementor',
					'source_id'   => $post_id,
					'meta_key'    => '_elementor_data',
				);
			}

			if ( is_string( $tree['url'] ) && ! empty( $tree['url'] ) ) {
				// Filter query strings or hashes.
				$clean_url    = strtok( $tree['url'], '?#' );
				$references[] = array(
					'ref_value'   => $clean_url,
					'ref_type'    => 'url',
					'source_type' => 'elementor',
					'source_id'   => $post_id,
					'meta_key'    => '_elementor_data',
				);
			}
		}

		foreach ( $tree as $key => $value ) {
			// Extract any other numeric 'id' parameters in settings.
			// Elementor layout elements have alpha-numeric hashes as IDs, so we ignore non-numeric ones.
			if ( 'id' === $key && is_numeric( $value ) ) {
				$references[] = array(
					'ref_value'   => (string) $value,
					'ref_type'    => 'id',
					'source_type' => 'elementor',
					'source_id'   => $post_id,
					'meta_key'    => '_elementor_data_id',
				);
			}

			// Extract any loose upload urls in settings string keys.
			if ( is_string( $value ) && strpos( $value, '/wp-content/uploads/' ) !== false ) {
				$clean_url    = strtok( $value, '?#' );
				$references[] = array(
					'ref_value'   => $clean_url,
					'ref_type'    => 'url',
					'source_type' => 'elementor',
					'source_id'   => $post_id,
					'meta_key'    => '_elementor_data_url',
				);
			}
			// phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_key

			// Recurse down arrays.
			if ( is_array( $value ) ) {
				$this->traverse_elementor_tree( $value, $post_id, $references );
			}
		}
	}
}
