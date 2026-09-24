<?php
/**
 * Unused Media Usage Audit by CodeCaste Event Logger.
 *
 * @package MediaCleanupScout
 */

namespace MediaCleanupScout;

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Logger
 *
 * Provides a lightweight logger to track scan events, errors, and deletions.
 */
class Logger {

	/**
	 * Maximum number of log entries to keep.
	 * Older entries are trimmed when this cap is exceeded.
	 *
	 * @var int
	 */
	const MAX_LOG_ENTRIES = 200;

	/**
	 * Log a message.
	 *
	 * Keeps only the last MAX_LOG_ENTRIES logs to prevent database bloat.
	 * The option is stored with autoload=false because it is only read
	 * in the admin log viewer, never on every page load.
	 *
	 * @param string $message The message to log.
	 * @param string $level   The log level (info, warning, error).
	 */
	public static function log( $message, $level = 'info' ) {
		$logs = get_option( 'codecaste_mcs_scan_logs', array() );
		if ( ! is_array( $logs ) ) {
			$logs = array();
		}

		$log_entry = array(
			'time'    => current_time( 'mysql' ),
			'level'   => strtoupper( sanitize_key( $level ) ),
			'message' => sanitize_text_field( $message ),
		);

		array_unshift( $logs, $log_entry );

		// Cap the array at MAX_LOG_ENTRIES so the option can't grow unbounded.
		if ( count( $logs ) > self::MAX_LOG_ENTRIES ) {
			$logs = array_slice( $logs, 0, self::MAX_LOG_ENTRIES );
		}

		// autoload=false: this option is only read in the admin log viewer.
		update_option( 'codecaste_mcs_scan_logs', $logs, false );
	}

	/**
	 * Retrieve all logs.
	 *
	 * @return array
	 */
	public static function get_logs() {
		$logs = get_option( 'codecaste_mcs_scan_logs', array() );
		return is_array( $logs ) ? $logs : array();
	}

	/**
	 * Clear all logs.
	 */
	public static function clear() {
		delete_option( 'codecaste_mcs_scan_logs' );
	}
}
