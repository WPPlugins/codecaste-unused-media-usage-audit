<?php
/**
 * Database Schema and Migrations Manager.
 *
 * @package MediaCleanupScout
 */

namespace MediaCleanupScout;

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Database
 *
 * Handles creation and drop of custom plugin tables.
 */
class Database {

	/**
	 * Get the custom reference index table name.
	 *
	 * @return string
	 */
	public static function get_table_name() {
		global $wpdb;
		return $wpdb->prefix . 'mcs_references';
	}

	/**
	 * Check whether the required plugin database tables exist.
	 *
	 * @return bool
	 */
	public static function table_exists() {
		global $wpdb;
		$ref_table = self::get_table_name();
		$img_table = $wpdb->prefix . 'mcs_unused_images';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$has_ref = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $ref_table ) ) === $ref_table;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$has_img = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $img_table ) ) === $img_table;
		return $has_ref && $has_img;
	}

	/**
	 * Migrate legacy `uic_*` options, transients, and user meta (used prior to
	 * the 1.2.3 naming-collision fix) to their new `codecaste_mcs_*`
	 * equivalents, so upgrading sites keep their scan history and settings.
	 *
	 * Safe to call on every request: once the legacy keys have been copied
	 * over and removed, `get_option( 'uic_version' )` returns false and this
	 * becomes a fast no-op.
	 *
	 * @return void
	 */
	public static function migrate_legacy_options() {
		// Cheap bail-out: only proceed if the legacy version option is still present.
		if ( false === get_option( 'uic_version', false ) ) {
			return;
		}

		$option_map = array(
			'uic_scan_status'             => 'codecaste_mcs_scan_status',
			'uic_version'                 => 'codecaste_mcs_version',
			'uic_scan_logs'                => 'codecaste_mcs_scan_logs',
			'uic_unused_ids'              => 'codecaste_mcs_unused_ids',
			'uic_temp_unused'             => 'codecaste_mcs_temp_unused',
			'uic_initial_scan_completed'  => 'codecaste_mcs_initial_scan_completed',
			'uic_last_auto_scan'          => 'codecaste_mcs_last_auto_scan',
		);

		foreach ( $option_map as $old_key => $new_key ) {
			// Only migrate if the new key hasn't already been populated.
			if ( false === get_option( $new_key, false ) ) {
				$old_value = get_option( $old_key, null );
				if ( null !== $old_value && false !== $old_value ) {
					update_option( $new_key, $old_value, false );
				}
			}
			delete_option( $old_key );
		}

		$transient_map = array(
			'uic_full_rescan_queued' => 'codecaste_mcs_full_rescan_queued',
			'uic_resume_scan_queued' => 'codecaste_mcs_resume_scan_queued',
			'uic_activated'          => 'codecaste_mcs_activated',
			'uic_scan_lock'          => 'codecaste_mcs_scan_lock',
		);

		foreach ( $transient_map as $old_key => $new_key ) {
			$old_value = get_transient( $old_key );
			if ( false !== $old_value ) {
				// Preserve remaining TTL isn't available via the API, so use a
				// short, safe default — these are all short-lived locks/flags.
				set_transient( $new_key, $old_value, 60 );
			}
			delete_transient( $old_key );
		}

		// Migrate the per-user "cron notice dismissed" preference.
		$users_with_old_meta = get_users(
			array(
				'meta_key'   => 'uic_cron_notice_dismissed', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'fields'     => 'ID',
				'number'     => 0,
			)
		);
		foreach ( $users_with_old_meta as $user_id ) {
			update_user_meta( $user_id, 'codecaste_mcs_cron_notice_dismissed', 1 );
			delete_user_meta( $user_id, 'uic_cron_notice_dismissed' );
		}
	}

	/**
	 * Run migrations on plugin activation.
	 * Safe to call on existing installs — dbDelta only creates/alters what is missing.
	 */
	public static function activate() {
		global $wpdb;

		$charset_collate = $wpdb->get_charset_collate();

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		// --- Table 1: mcs_references (existing) ---
		$references_table = self::get_table_name();

		// dbDelta formatting rules:
		//  - Two spaces between PRIMARY KEY and definition.
		//  - No quotes around table/column names.
		//  - Keywords uppercase; field types lowercase.
		$sql_references = "CREATE TABLE $references_table (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			ref_value varchar(255) NOT NULL,
			ref_type varchar(20) NOT NULL,
			source_type varchar(50) NOT NULL,
			source_id varchar(255) NOT NULL,
			meta_key varchar(255) DEFAULT NULL,
			PRIMARY KEY  (id),
			KEY ref_value (ref_value(191)),
			KEY ref_type (ref_type)
		) $charset_collate;";

		dbDelta( $sql_references );

		// --- Table 2: mcs_unused_images (new) ---
		$unused_table = $wpdb->prefix . 'mcs_unused_images';

		$sql_unused = "CREATE TABLE $unused_table (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			attachment_id bigint(20) unsigned NOT NULL,
			status varchar(20) NOT NULL DEFAULT 'unused',
			last_scanned_at datetime DEFAULT NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY attachment_id (attachment_id),
			KEY status (status),
			KEY last_scanned_at (last_scanned_at)
		) $charset_collate;";

		dbDelta( $sql_unused );

		// Set / update schema version.
		$installed_version = get_option( 'codecaste_mcs_version', '0' );
		if ( version_compare( $installed_version, MEDIA_CLEANUP_SCOUT_VERSION, '<' ) ) {
			// Existing dbDelta() calls always run here (safe/idempotent).
			// Add version-specific one-time migration steps below as needed, e.g.:
			// if ( version_compare( $installed_version, '1.2.0', '<' ) ) { ... }
			update_option( 'codecaste_mcs_version', MEDIA_CLEANUP_SCOUT_VERSION );
		}

		// One-time migration: populate unused table from legacy option if table was just created.
		if ( class_exists( 'MediaCleanupScout\\Unused_Table' ) ) {
			Unused_Table::migrate_from_option();
		}
	}

	/**
	 * Drop all custom tables and clean up options/transients.
	 */
	public static function uninstall() {
		global $wpdb;

		$ref_table = self::get_table_name();
		$img_table = $wpdb->prefix . 'mcs_unused_images';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange
		$wpdb->query( 'DROP TABLE IF EXISTS ' . esc_sql( $ref_table ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange
		$wpdb->query( 'DROP TABLE IF EXISTS ' . esc_sql( $img_table ) );

		// Delete plugin options.
		delete_option( 'codecaste_mcs_scan_status' );
		delete_option( 'codecaste_mcs_version' );
		delete_option( 'codecaste_mcs_scan_logs' );
		delete_option( 'codecaste_mcs_unused_ids' );
		delete_option( 'codecaste_mcs_temp_unused' );
		delete_option( 'codecaste_mcs_initial_scan_completed' );
		delete_option( 'codecaste_mcs_last_auto_scan' );

		// Delete transients.
		delete_transient( 'codecaste_mcs_full_rescan_queued' );
		delete_transient( 'codecaste_mcs_resume_scan_queued' );
		delete_transient( 'codecaste_mcs_activated' );
		delete_transient( 'codecaste_mcs_scan_lock' );
	}
}
