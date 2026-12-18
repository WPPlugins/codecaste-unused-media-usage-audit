<?php
/**
 * Unused Media Usage Audit by CodeCaste Uninstall.
 *
 * This file is runs when the plugin is uninstalled.
 * It removes all database tables and options created by the plugin.
 * It MUST NEVER delete WordPress Media.
 *
 * @package MediaCleanupScout
 */

// If uninstall not called from WordPress, exit.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

// 1. Drop the custom reference index and unused images tables.
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
$media_cleanup_scout_ref_table = $wpdb->prefix . 'mcs_references';
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
$media_cleanup_scout_img_table = $wpdb->prefix . 'mcs_unused_images';

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange
$wpdb->query( 'DROP TABLE IF EXISTS ' . esc_sql( $media_cleanup_scout_ref_table ) );
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange
$wpdb->query( 'DROP TABLE IF EXISTS ' . esc_sql( $media_cleanup_scout_img_table ) );

// 2. Delete plugin options.
delete_option( 'codecaste_mcs_scan_status' );
delete_option( 'codecaste_mcs_version' );
delete_option( 'codecaste_mcs_scan_logs' );
delete_option( 'codecaste_mcs_unused_ids' );
delete_option( 'codecaste_mcs_temp_unused' );
delete_option( 'codecaste_mcs_initial_scan_completed' );
delete_option( 'codecaste_mcs_last_auto_scan' );
delete_option( 'codecaste_mcs_ungroup_menus' );

// 3. Delete transients.
delete_transient( 'codecaste_mcs_full_rescan_queued' );
delete_transient( 'codecaste_mcs_resume_scan_queued' );
delete_transient( 'codecaste_mcs_activated' );
delete_transient( 'codecaste_mcs_storage_stats' );
delete_transient( 'codecaste_mcs_codecaste_plugins' );

// 4. Clear all plugin cron hooks.
wp_clear_scheduled_hook( 'codecaste_mcs_process_post_scan' );
wp_clear_scheduled_hook( 'codecaste_mcs_full_rescan' );
wp_clear_scheduled_hook( 'codecaste_mcs_process_term_scan' );
wp_clear_scheduled_hook( 'codecaste_mcs_process_user_scan' );
wp_clear_scheduled_hook( 'codecaste_mcs_resume_scan' );
wp_clear_scheduled_hook( 'codecaste_mcs_recalculate_attachments' );

// 5. Safety net: clean up pre-1.2.3 legacy uic_* option/transient/cron names
// in case this site was deactivated before the migration ever ran.
delete_option( 'uic_scan_status' );
delete_option( 'uic_version' );
delete_option( 'uic_scan_logs' );
delete_option( 'uic_unused_ids' );
delete_option( 'uic_temp_unused' );
delete_option( 'uic_initial_scan_completed' );
delete_option( 'uic_last_auto_scan' );
delete_transient( 'uic_full_rescan_queued' );
delete_transient( 'uic_resume_scan_queued' );
delete_transient( 'uic_activated' );
delete_transient( 'uic_scan_lock' );
wp_clear_scheduled_hook( 'wp_uic_process_post_scan' );
wp_clear_scheduled_hook( 'wp_uic_full_rescan' );
wp_clear_scheduled_hook( 'wp_uic_process_term_scan' );
wp_clear_scheduled_hook( 'wp_uic_process_user_scan' );
wp_clear_scheduled_hook( 'wp_uic_resume_scan' );
wp_clear_scheduled_hook( 'wp_uic_recalculate_attachments' );

