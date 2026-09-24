<?php
/**
 * Plugin Name:       Unused Media Usage Audit by CodeCaste
 * Plugin URI:        https://www.codecaste.com/product/codecaste-unused-media-usage-audit/
 * Description:       Safely identifies potentially unused images in the WordPress Media Library by scanning posts, meta, ACF, WooCommerce, Elementor, and widgets to compile a reference index.
 * Version:           1.3.1
 * Author:            Code Caste
 * Author URI:        https://codecaste.com
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       codecaste-unused-media-usage-audit
 * Domain Path:       /languages
 * Requires at least: 5.6
 * Requires PHP:      7.4
 *
 * @package           MediaCleanupScout
 */

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Define plugin constants.
define( 'MEDIA_CLEANUP_SCOUT_VERSION', '1.3.1' );
define( 'MEDIA_CLEANUP_SCOUT_PLUGIN_FILE', __FILE__ );
define( 'MEDIA_CLEANUP_SCOUT_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'MEDIA_CLEANUP_SCOUT_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

/**
 * Autoload classes based on namespace MediaCleanupScout.
 *
 * Maps MediaCleanupScout\Class_Name to includes/class-class-name.php
 * Maps MediaCleanupScout\Scanners\Class_Name to includes/Scanners/class-class-name.php
 * Maps MediaCleanupScout\Admin\Class_Name to admin/class-class-name.php
 *
 * @param string $class_name The class name to load.
 */
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
$media_cleanup_scout_autoloader = function ( $class_name ) {
	// Only load classes within our namespace.
	if ( strpos( $class_name, 'MediaCleanupScout\\' ) !== 0 ) {
		return;
	}

	// Remove namespace prefix.
	$relative_class = substr( $class_name, strlen( 'MediaCleanupScout\\' ) );

	// Split by namespace separators.
	$parts = explode( '\\', $relative_class );

	// Determine directory and file name.
	$file_name = 'class-' . str_replace( '_', '-', strtolower( array_pop( $parts ) ) ) . '.php';

	$sub_path = '';
	if ( ! empty( $parts ) ) {
		// Map namespace parts to subdirectories.
		// e.g. "Scanners" -> "includes/Scanners".
		// e.g. "Admin" -> "admin".
		$first_part = strtolower( $parts[0] );
		if ( 'admin' === $first_part ) {
			$sub_path = 'admin/';
			array_shift( $parts );
		} elseif ( 'scanners' === $first_part ) {
			$sub_path = 'includes/Scanners/';
			array_shift( $parts );
		}

		// Add any remaining namespace paths.
		if ( ! empty( $parts ) ) {
			$sub_path .= implode( '/', array_map( 'strtolower', $parts ) ) . '/';
		}
	}

	// If no specific folder namespace was matched, look in "includes".
	if ( empty( $sub_path ) ) {
		$sub_path = 'includes/';
	}

	$file_path = MEDIA_CLEANUP_SCOUT_PLUGIN_DIR . $sub_path . $file_name;

	if ( file_exists( $file_path ) ) {
		require_once $file_path;
	}
};
spl_autoload_register( $media_cleanup_scout_autoloader );

/**
 * Activation Hook.
 */
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
$media_cleanup_scout_activate = function () {
	// Initialize database tables.
	if ( class_exists( 'MediaCleanupScout\Database' ) ) {
		\MediaCleanupScout\Database::activate();
	}

	// Clear any stale scan state so a fresh scan starts from scratch.
	delete_option( 'codecaste_mcs_scan_status' );
	delete_option( 'codecaste_mcs_unused_ids' );
	delete_option( 'codecaste_mcs_temp_unused' );
	delete_option( 'codecaste_mcs_initial_scan_completed' );
	delete_transient( 'codecaste_mcs_full_rescan_queued' );

	// Immediately initialise the scan state so the dashboard shows progress
	// as soon as the admin opens the plugin page.
	if ( class_exists( 'MediaCleanupScout\Scan_Manager' ) ) {
		\MediaCleanupScout\Scan_Manager::start_scan();
	}

	// Also queue a WP-Cron job to drive the scan to completion in the background.
	// Without this, the scan only progresses while an admin has the plugin's
	// dashboard page open in a browser tab (the JS-driven AJAX batch loop).
	// On a fresh install where nobody keeps that tab open, the reference index
	// never finishes building and the "unused" results end up wrong/incomplete.
	// Scheduling the full-rescan cron event here makes the initial scan
	// self-sufficient, regardless of whether the dashboard is ever opened.
	if ( class_exists( 'MediaCleanupScout\Auto_Scan' ) ) {
		\MediaCleanupScout\Auto_Scan::schedule_full_rescan();
	}

	// Set a flag so the Plugin class can redirect to the plugin page on first load.
	set_transient( 'codecaste_mcs_activated', true, 60 );
};
register_activation_hook( __FILE__, $media_cleanup_scout_activate );

/**
 * Deactivation Hook.
 */
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
$media_cleanup_scout_deactivate = function () {
	// Cancel background WP-Cron events.
	wp_clear_scheduled_hook( 'codecaste_mcs_process_post_scan' );
	wp_clear_scheduled_hook( 'codecaste_mcs_full_rescan' );
	wp_clear_scheduled_hook( 'codecaste_mcs_process_term_scan' );
	wp_clear_scheduled_hook( 'codecaste_mcs_process_user_scan' );
	wp_clear_scheduled_hook( 'codecaste_mcs_resume_scan' );
	wp_clear_scheduled_hook( 'codecaste_mcs_recalculate_attachments' );
	
	// Clean up transient scan state.
	if ( class_exists( 'MediaCleanupScout\\Scan_Manager' ) ) {
		\MediaCleanupScout\Scan_Manager::deactivate();
	}

	// Uninstall database tables and clear settings so reactivation starts fresh.
	if ( class_exists( 'MediaCleanupScout\\Database' ) ) {
		\MediaCleanupScout\Database::uninstall();
	}
};
register_deactivation_hook( __FILE__, $media_cleanup_scout_deactivate );

/**
 * Run the core plugin.
 */
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
$media_cleanup_scout_run = function () {
	if ( class_exists( 'MediaCleanupScout\Plugin' ) ) {
		\MediaCleanupScout\Plugin::get_instance();
	}
};
add_action( 'plugins_loaded', $media_cleanup_scout_run );
