<?php
/**
 * Core Plugin Orchestrator.
 *
 * @package MediaCleanupScout
 */

namespace MediaCleanupScout;

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Plugin
 *
 * Singleton that initializes and orchestrates all components of the plugin.
 */
class Plugin {

	/**
	 * Singleton instance of the class.
	 *
	 * @var Plugin|null
	 */
	private static $instance = null;

	/**
	 * Get the singleton instance.
	 *
	 * @return Plugin
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Plugin constructor.
	 */
	private function __construct() {
		$this->init();
	}

	/**
	 * Initialize plugin components and hooks.
	 */
	private function init() {
		// One-time migration of legacy uic_* options/transients/user meta to
		// their new codecaste_mcs_* names. Runs on every load (cheap no-op
		// once complete) because a plugin file update does not re-trigger the
		// activation hook the way (de)activating it manually would.
		if ( class_exists( 'MediaCleanupScout\\Database' ) ) {
			Database::migrate_legacy_options();
		}

		// Auto_Scan must be initialized on every request (including WP-Cron)
		// so that background scan cron callbacks are registered.
		Auto_Scan::get_instance();

		// Register additional custom reference scanners (Theme template/style files and third-party custom tables).
		add_filter( 'media_cleanup_scout_additional_reference_sources', array( $this, 'register_additional_scanners' ) );

		// Filter attachment URLs so theme assets outside uploads directory resolve to their true URL.
		add_filter( 'wp_get_attachment_url', array( $this, 'filter_attachment_url' ), 10, 2 );

		// Keep the cached disk-space totals accurate when media files change.
		add_action( 'add_attachment', array( 'MediaCleanupScout\\Unused_Table', 'on_attachment_added' ) );
		add_action( 'delete_attachment', array( 'MediaCleanupScout\\Unused_Table', 'on_attachment_deleting' ) );
		add_filter( 'update_attached_file', array( 'MediaCleanupScout\\Unused_Table', 'flush_storage_cache' ) );

		// Load administrative functionality only in the admin dashboard.
		if ( is_admin() ) {
			\MediaCleanupScout\Admin\Admin::get_instance();

			// After activation, redirect to the plugin page on the very next admin load.
			add_action( 'admin_init', array( $this, 'maybe_redirect_after_activation' ) );
		}
	}

	/**
	 * Filter attachment URL so theme assets outside wp-content/uploads resolve correctly.
	 *
	 * @param string $url     Original attachment URL.
	 * @param int    $post_id Attachment post ID.
	 * @return string Filtered attachment URL.
	 */
	public function filter_attachment_url( $url, $post_id ) {
		$file = get_post_meta( $post_id, '_wp_attached_file', true );
		if ( ! empty( $file ) && ( 0 === strpos( $file, 'wp-content/themes/' ) || 0 === strpos( $file, 'themes/' ) ) ) {
			return site_url( '/' . ltrim( $file, '/' ) );
		}
		return $url;
	}

	/**
	 * Register Theme Files and Custom Tables scanners as additional reference sources.
	 *
	 * @param array $scanners Already registered scanners.
	 * @return array Updated list of scanners.
	 */
	public function register_additional_scanners( $scanners ) {
		if ( ! is_array( $scanners ) ) {
			$scanners = array();
		}
		$scanners[] = new Scanners\Theme_Files();
		$scanners[] = new Scanners\Custom_Tables();
		return $scanners;
	}

	/**
	 * Redirect to the plugin dashboard immediately after activation.
	 *
	 * @return void
	 */
	public function maybe_redirect_after_activation() {
		if ( ! get_transient( 'codecaste_mcs_activated' ) ) {
			return;
		}

		// Only redirect for real browser requests, not AJAX/cron.
		if ( defined( 'DOING_AJAX' ) && DOING_AJAX ) {
			return;
		}
		if ( defined( 'DOING_CRON' ) && DOING_CRON ) {
			return;
		}
		// Avoid redirect loops.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['page'] ) && 'codecaste-unused-media-usage-audit' === $_GET['page'] ) {
			return;
		}

		delete_transient( 'codecaste_mcs_activated' );

		wp_safe_redirect( \MediaCleanupScout\Admin\Menu_Folder::get_page_url() );
		exit;
	}
}
