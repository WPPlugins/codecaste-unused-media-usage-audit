<?php
/**
 * Scanner Interface definition.
 *
 * @package MediaCleanupScout
 */

namespace MediaCleanupScout\Scanners;

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Interface Interface_Scanner
 *
 * Contract for reference extractor implementations.
 */
interface Interface_Scanner {

	/**
	 * Scans the provided data for image references (IDs or URLs).
	 *
	 * Returns an array of reference arrays:
	 * [
	 *     [
	 *         'ref_value'   => '123' or 'http://example.com/wp-content/uploads/...',
	 *         'ref_type'    => 'id' | 'url',
	 *         'source_type' => 'post' | 'postmeta' | 'option',
	 *         'source_id'   => string|int,
	 *         'meta_key'    => string|null
	 *     ]
	 * ]
	 *
	 * @param mixed $data The raw input data to extract references from (e.g. post object, meta rows, options).
	 * @return array The list of extracted image references.
	 */
	public function scan( $data );
}
