<?php
/**
 * Admin Panel Page & AJAX Controllers.
 *
 * @package MediaCleanupScout
 */

namespace MediaCleanupScout\Admin;

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Admin
 *
 * Handles admin menu creation, enqueuing assets, and AJAX API registration.
 * Manual scan start/cancel has been removed — scanning is now automatic via WP-Cron.
 */
class Admin {

	/**
	 * Singleton instance of the class.
	 *
	 * @var Admin|null
	 */
	private static $instance = null;

	/**
	 * Registered admin hook suffix.
	 *
	 * @var string
	 */
	private $hook_suffix = '';

	/**
	 * Get the singleton instance.
	 *
	 * @return Admin
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Admin constructor.
	 */
	private function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu_page' ) );
		// Runs after other plugins have added their menus, so CodeCaste plugins can share one folder.
		add_action( 'admin_menu', array( Menu_Folder::class, 'group_menus' ), 100000 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );

		// Register AJAX callbacks.
		add_action( 'wp_ajax_codecaste_mcs_delete_image', array( $this, 'ajax_delete_image' ) );
		add_action( 'wp_ajax_codecaste_mcs_bulk_delete', array( $this, 'ajax_bulk_delete' ) );
		add_action( 'wp_ajax_codecaste_mcs_get_stats', array( $this, 'ajax_get_stats' ) );
		add_action( 'wp_ajax_codecaste_mcs_trigger_rescan', array( $this, 'ajax_trigger_rescan' ) );
		add_action( 'wp_ajax_codecaste_mcs_resume_scan', array( $this, 'ajax_resume_scan' ) );
		add_action( 'wp_ajax_codecaste_mcs_run_scan_batch', array( $this, 'ajax_run_scan_batch' ) );
		add_action( 'wp_ajax_codecaste_mcs_get_unused_files', array( $this, 'ajax_get_unused_files' ) );
		add_action( 'wp_ajax_codecaste_mcs_delete_all_unused', array( $this, 'ajax_delete_all_unused' ) );
		add_action( 'wp_ajax_codecaste_mcs_dismiss_cron_notice', array( $this, 'ajax_dismiss_cron_notice' ) );
		add_action( 'wp_ajax_codecaste_mcs_toggle_menu_folder', array( $this, 'ajax_toggle_menu_folder' ) );
	}

	/**
	 * Register the admin menu page.
	 *
	 * Registered as a submenu of the Media menu (Media -> Unused Media) rather
	 * than a top-level admin menu item, per WordPress.org review guidance that
	 * utility plugins like this one should not use a prominent top-level menu.
	 */
	public function register_menu_page() {
		$this->hook_suffix = add_media_page(
			esc_html__( 'Unused Media Usage Audit', 'codecaste-unused-media-usage-audit' ),
			esc_html__( 'Unused Media', 'codecaste-unused-media-usage-audit' ),
			'manage_options',
			'codecaste-unused-media-usage-audit',
			array( $this, 'render_dashboard_page' )
		);
	}

	/**
	 * Enqueue assets only on the plugin page.
	 *
	 * @param string $hook The current admin page hook.
	 */
	public function enqueue_assets( $hook ) {
		// The page hook changes when the page is moved into the shared CodeCaste menu folder.
		$grouped_hook = Menu_Folder::get_page_hook();

		// Match by page slug as well: when the shared "Code Caste" menu was created by another
		// CodeCaste plugin, its hook prefix can differ from the predicted one, which would leave
		// this page without its CSS/JS. The slug is the same wherever the page lives in the menu.
		global $plugin_page;
		$is_our_page = ( $hook === $this->hook_suffix )
			|| ( '' !== $grouped_hook && $hook === $grouped_hook )
			|| ( ! empty( $plugin_page ) && Menu_Folder::PAGE_SLUG === $plugin_page );

		if ( ! $is_our_page ) {
			return;
		}

		// Enqueue styles.
		wp_enqueue_style(
			'codecaste-mcs-admin-css',
			MEDIA_CLEANUP_SCOUT_PLUGIN_URL . 'assets/css/admin.css',
			array(),
			(string) filemtime( MEDIA_CLEANUP_SCOUT_PLUGIN_DIR . 'assets/css/admin.css' )
		);

		// Enqueue WordPress media scripts.
		wp_enqueue_media();

		// Enqueue javascript.
		// 'media-views' and 'media-grid' ensure wp.media (Backbone frame + models + EditAttachments modal) is available.
		wp_enqueue_script(
			'codecaste-mcs-admin-js',
			MEDIA_CLEANUP_SCOUT_PLUGIN_URL . 'assets/js/admin.js',
			array( 'jquery', 'media-views', 'media-grid', 'updates' ),
			(string) filemtime( MEDIA_CLEANUP_SCOUT_PLUGIN_DIR . 'assets/js/admin.js' ),
			true
		);

		// Localize values for JS.
		wp_localize_script(
			'codecaste-mcs-admin-js',
			'codecaste_mcs_vars',
			array(
				'ajax_url'           => admin_url( 'admin-ajax.php' ),
				'upload_url'         => admin_url( 'upload.php' ),
				'rescan_nonce'       => wp_create_nonce( 'codecaste_mcs_rescan_nonce' ),
				'bulk_delete_nonce'  => wp_create_nonce( 'codecaste_mcs_bulk_delete_nonce' ),
				'confirm_single'     => esc_html__( 'Are you sure you want to permanently delete this media attachment?', 'codecaste-unused-media-usage-audit' ),
				'confirm_bulk'       => esc_html__( 'Are you sure you want to permanently delete the selected attachments?', 'codecaste-unused-media-usage-audit' ),
				/* translators: %d: number of matching files */
				'confirm_delete_all' => esc_html__( 'Delete all %d matching unused files? This action cannot be undone.', 'codecaste-unused-media-usage-audit' ),
				'select_none'        => esc_html__( 'Please select at least one image to delete.', 'codecaste-unused-media-usage-audit' ),
				'deleting_text'      => esc_html__( 'Deleting...', 'codecaste-unused-media-usage-audit' ),
				'rescan_text'        => esc_html__( 'Queuing full rescan...', 'codecaste-unused-media-usage-audit' ),
				'rescan_done_text'   => esc_html__( 'Full rescan queued. Results will update automatically.', 'codecaste-unused-media-usage-audit' ),
				'run_full_scan_text' => esc_html__( 'Run Full Scan', 'codecaste-unused-media-usage-audit' ),
				'text_bulk_select'   => esc_html__( 'Bulk select', 'codecaste-unused-media-usage-audit' ),
				'text_cancel'        => esc_html__( 'Cancel', 'codecaste-unused-media-usage-audit' ),
				'plugin_installing'  => esc_html__( 'Installing...', 'codecaste-unused-media-usage-audit' ),
				'plugin_activate'    => esc_html__( 'Activate plugin', 'codecaste-unused-media-usage-audit' ),
				'plugin_failed'      => esc_html__( 'Install failed. Try again or install from Plugins > Add New.', 'codecaste-unused-media-usage-audit' ),
				'scan_status'        => \MediaCleanupScout\Scan_Manager::get_status()['status'] ?? 'idle',
			)
		);
	}

	/**
	 * AJAX: Switch between the shared "CodeCaste" menu folder and separate menus.
	 */
	public function ajax_toggle_menu_folder() {
		check_ajax_referer( 'codecaste_mcs_rescan_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Permission denied.', 'codecaste-unused-media-usage-audit' ) ), 403 );
		}

		if ( ! Menu_Folder::has_multiple_plugins() ) {
			update_option( Menu_Folder::OPTION_UNGROUP, false );
			wp_send_json_error( array( 'message' => esc_html__( 'This option requires more than one active CodeCaste plugin.', 'codecaste-unused-media-usage-audit' ) ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified above.
		$ungroup = ! empty( $_POST['ungroup'] ) && '0' !== sanitize_text_field( wp_unslash( $_POST['ungroup'] ) );
		update_option( Menu_Folder::OPTION_UNGROUP, $ungroup );

		// After the switch the page lives under Media (separate) or inside the CodeCaste folder (grouped).
		wp_send_json_success(
			array(
				'redirect' => Menu_Folder::get_page_url( ! $ungroup ),
			)
		);
	}

	/**
	 * Render the primary admin dashboard template.
	 */
	public function render_dashboard_page() {
		// Capability check.
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'codecaste-unused-media-usage-audit' ) );
		}

		// Instantiate list table.
		$list_table = new List_Table();
		$list_table->prepare_items();

		$status         = \MediaCleanupScout\Scan_Manager::get_status();
		$last_auto_scan = get_option( 'codecaste_mcs_last_auto_scan', 0 );

		// Load view file.
		$view_path = MEDIA_CLEANUP_SCOUT_PLUGIN_DIR . 'admin/views/dashboard-view.php';
		if ( file_exists( $view_path ) ) {
			require_once $view_path;
		}
	}

	/**
	 * AJAX: Delete Single Image.
	 */
	public function ajax_delete_image() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Permission denied.', 'codecaste-unused-media-usage-audit' ) ), 403 );
		}

		$attachment_id = isset( $_POST['id'] ) ? (int) $_POST['id'] : 0;

		// Dynamic action-specific nonce validation.
		check_ajax_referer( 'codecaste_mcs_delete_image_' . $attachment_id, 'nonce' );

		if ( empty( $attachment_id ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Invalid attachment ID.', 'codecaste-unused-media-usage-audit' ) ) );
		}

		$success = \MediaCleanupScout\Attachment_Manager::delete_attachment( $attachment_id );

		if ( $success ) {
			wp_send_json_success( array( 'message' => esc_html__( 'Attachment deleted successfully.', 'codecaste-unused-media-usage-audit' ) ) );
		} else {
			$reason = \MediaCleanupScout\Attachment_Manager::$last_error;
			wp_send_json_error( array( 'message' => '' !== $reason ? $reason : esc_html__( 'Failed to delete attachment. Check the activity log for details.', 'codecaste-unused-media-usage-audit' ) ) );
		}
	}

	/**
	 * AJAX: Delete Multiple Images in Bulk.
	 */
	public function ajax_bulk_delete() {
		check_ajax_referer( 'codecaste_mcs_bulk_delete_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Permission denied.', 'codecaste-unused-media-usage-audit' ) ), 403 );
		}

		$ids = isset( $_POST['ids'] ) ? array_map( 'intval', (array) $_POST['ids'] ) : array();

		if ( empty( $ids ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'No attachment IDs provided.', 'codecaste-unused-media-usage-audit' ) ) );
		}

		$success_count = 0;
		$fail_count    = 0;

		foreach ( $ids as $id ) {
			if ( \MediaCleanupScout\Attachment_Manager::delete_attachment( $id ) ) {
				++$success_count;
			} else {
				++$fail_count;
			}
		}

		wp_send_json_success(
			array(
				'message'       => sprintf(
					/* translators: 1: success count, 2: fail count */
					esc_html__( 'Bulk deletion complete. Successfully deleted: %1$d, Failed: %2$d.', 'codecaste-unused-media-usage-audit' ),
					$success_count,
					$fail_count
				),
				'success_count' => $success_count,
				'fail_count'    => $fail_count,
			)
		);
	}

	/**
	 * AJAX: Get current stats for dashboard auto-refresh.
	 *
	 * Used to update counters without a full page refresh after save/publish.
	 */
	public function ajax_get_stats() {
		check_ajax_referer( 'codecaste_mcs_rescan_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Permission denied.', 'codecaste-unused-media-usage-audit' ) ), 403 );
		}

		$total         = \MediaCleanupScout\Attachment_Manager::get_total_image_count();
		$unused_count  = \MediaCleanupScout\Unused_Table::get_total_count();
		$storage_bytes = \MediaCleanupScout\Unused_Table::get_unused_storage_bytes();
		$storage_label = $storage_bytes > 0 ? size_format( $storage_bytes, 1 ) : '0 B';

		$total_bytes   = \MediaCleanupScout\Unused_Table::get_total_storage_bytes();
		$total_label   = $total_bytes > 0 ? size_format( $total_bytes, 1 ) : '0 B';

		$scan_status   = \MediaCleanupScout\Scan_Manager::get_status();
		$last_auto_scan = (int) get_option( 'codecaste_mcs_last_auto_scan', 0 );
		$last_scan_ts   = max( $last_auto_scan, (int) ( $scan_status['last_scan_time'] ?? 0 ) );

		wp_send_json_success(
			array(
				'total_images'             => $total,
				'unused_images'            => $unused_count,
				'unused_storage_formatted' => $storage_label,
				'total_storage_formatted'  => $total_label,
				'scan_status'              => $scan_status['status'] ?? 'idle',
				'last_auto_scan'           => $last_auto_scan,
				'last_scan_label'          => $last_scan_ts > 0 ? sprintf(
					/* translators: %s is the formatted date and time */
					__( 'Last successful scan: %s', 'codecaste-unused-media-usage-audit' ),
					wp_date( get_option( 'date_format' ) . ', ' . get_option( 'time_format' ), $last_scan_ts )
				) : '',
				'last_scan_error'          => $scan_status['last_error'] ?? '',
			)
		);
	}

	/**
	 * AJAX: Run one scan batch synchronously and return status.
	 *
	 * Called by the dashboard JS when the scan is in 'running' state so sites
	 * without reliable WP-Cron can still complete an initial full scan via the
	 * browser while the admin has the plugin page open.
	 */
	public function ajax_run_scan_batch() {
		check_ajax_referer( 'codecaste_mcs_rescan_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Permission denied.', 'codecaste-unused-media-usage-audit' ) ), 403 );
		}

		$status = \MediaCleanupScout\Scan_Manager::get_status();

		if ( 'running' !== $status['status'] ) {
			wp_send_json_success( array( 'status' => $status['status'], 'done' => true ) );
			return;
		}

		$status = \MediaCleanupScout\Scan_Manager::run_batch();

		// When scan completes, mark initial scan done and update timestamps.
		if ( 'completed' === $status['status'] ) {
			update_option( 'codecaste_mcs_last_auto_scan', time(), false );
			update_option( 'codecaste_mcs_initial_scan_completed', true, false );
		}

		wp_send_json_success(
			array(
				'status'        => $status['status'],
				'done'          => ( 'running' !== $status['status'] ),
				'current_step'  => $status['current_step'] ?? 0,
				'total_steps'   => $status['total_steps'] ?? 0,
				'current_phase' => $status['current_phase'] ?? '',
				'last_error'    => $status['last_error'] ?? '',
			)
		);
	}

	/**
	 * AJAX: Trigger a full library rescan in the background.
	 * For admin maintenance use — normal scanning is automatic.
	 */
	public function ajax_trigger_rescan() {
		check_ajax_referer( 'codecaste_mcs_rescan_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Permission denied.', 'codecaste-unused-media-usage-audit' ) ), 403 );
		}

		\MediaCleanupScout\Scan_Manager::start_scan();
		\MediaCleanupScout\Auto_Scan::schedule_full_rescan();

		wp_send_json_success(
			array( 'message' => esc_html__( 'Full rescan has been queued. Results will update automatically.', 'codecaste-unused-media-usage-audit' ) )
		);
	}

	/**
	 * AJAX: Trigger resuming of a failed background scan.
	 */
	public function ajax_resume_scan() {
		check_ajax_referer( 'codecaste_mcs_rescan_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Permission denied.', 'codecaste-unused-media-usage-audit' ) ), 403 );
		}

		\MediaCleanupScout\Auto_Scan::schedule_resume_scan();

		wp_send_json_success(
			array( 'message' => esc_html__( 'Scan resume has been queued. Results will update automatically.', 'codecaste-unused-media-usage-audit' ) )
		);
	}

	/**
	 * AJAX: Get unused files HTML (table or grid) and pagination.
	 */
	public function ajax_get_unused_files() {
		check_ajax_referer( 'codecaste_mcs_rescan_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Permission denied.', 'codecaste-unused-media-usage-audit' ) ), 403 );
		}

		// Set up query parameters on $_REQUEST / $_GET so List_Table reads them.
		if ( isset( $_POST['s'] ) ) {
			$_REQUEST['s'] = sanitize_text_field( wp_unslash( $_POST['s'] ) );
		}
		if ( isset( $_POST['m'] ) ) {
			$_REQUEST['m'] = sanitize_text_field( wp_unslash( $_POST['m'] ) );
		}
		if ( isset( $_POST['mode'] ) ) {
			$_GET['mode'] = sanitize_text_field( wp_unslash( $_POST['mode'] ) );
		}
		if ( isset( $_POST['paged'] ) ) {
			$_GET['paged'] = (int) $_POST['paged'];
		}
		if ( isset( $_POST['orderby'] ) ) {
			$_GET['orderby'] = sanitize_text_field( wp_unslash( $_POST['orderby'] ) );
		}
		if ( isset( $_POST['order'] ) ) {
			$_GET['order'] = sanitize_text_field( wp_unslash( $_POST['order'] ) );
		}

		// Instantiate list table.
		$list_table = new List_Table();
		$list_table->prepare_items();

		$mode = isset( $_GET['mode'] ) ? sanitize_key( wp_unslash( $_GET['mode'] ) ) : 'list';
		$unused_count = $list_table->get_pagination_arg( 'total_items' );

		// Capture the content.
		ob_start();
		if ( 'grid' === $mode ) {
			$items = $list_table->items;
			if ( empty( $items ) ) {
				echo '<p>' . esc_html( \MediaCleanupScout\Admin\List_Table::get_no_items_message() ) . '</p>';
			} else {
				?>
				<!-- Grid View Filter Bar -->
				<div class="uic-grid-filters" style="margin-bottom: 15px; display: flex; align-items: center; gap: 10px; flex-wrap: wrap;">
					<div class="alignleft actions bulkactions" style="display:flex; gap:5px; align-items:center; margin-right: 10px;">
						<select name="action" id="bulk-action-selector-top">
							<option value="-1"><?php esc_html_e( 'Bulk actions', 'codecaste-unused-media-usage-audit' ); ?></option>
							<option value="bulk_delete"><?php esc_html_e( 'Delete Permanently', 'codecaste-unused-media-usage-audit' ); ?></option>
						</select>
						<input type="submit" id="doaction" class="button action" value="<?php esc_attr_e( 'Apply', 'codecaste-unused-media-usage-audit' ); ?>">
					</div>
					<div class="uic-date-filter"><?php $list_table->display_months_dropdown(); ?></div>
					<button type="button" class="button media-button select-mode-toggle-button uic-bulk-select-btn" id="uic-bulk-select-btn"><?php esc_html_e( 'Bulk select', 'codecaste-unused-media-usage-audit' ); ?></button>
				</div>
				<?php
				echo '<ul class="uic-attachments-grid">';
				foreach ( $items as $item ) {
					$mime_type = $item['mime_type'] ?? '';
					$file_type = \MediaCleanupScout\Admin\List_Table::get_file_type_group( $mime_type );
					$id        = (int) $item['id'];
					?>
					<li class="uic-attachment-item attachment" data-id="<?php echo esc_attr( $id ); ?>">
						<!-- Checkbox input (hidden, toggled by check button or JS) -->
						<input type="checkbox" name="attachments[]" value="<?php echo esc_attr( $id ); ?>" class="uic-grid-checkbox" style="display:none;" />
						
						<!-- Native WordPress Media Grid Checkmark Button -->
						<button type="button" class="check" tabindex="0" aria-label="<?php esc_attr_e( 'Select item', 'codecaste-unused-media-usage-audit' ); ?>">
							<span class="media-modal-icon"></span>
							<span class="screen-reader-text"><?php esc_html_e( 'Select item', 'codecaste-unused-media-usage-audit' ); ?></span>
						</button>

						<div class="uic-attachment-preview uic-open-media" data-id="<?php echo esc_attr( $id ); ?>" tabindex="0" role="button">
							<div class="uic-thumbnail">
								<div class="uic-centered">
									<?php if ( 'IMAGE' === $file_type && ! empty( $item['thumb'] ) ) : ?>
										<img src="<?php echo esc_url( $item['thumb'] ); ?>" alt="<?php echo esc_attr( $item['filename'] ); ?>" />
									<?php else : ?>
										<?php
										$icon_class = 'dashicons-admin-media';
										if ( 'PDF' === $file_type ) {
											$icon_class = 'dashicons-document';
										} elseif ( 'VIDEO' === $file_type ) {
											$icon_class = 'dashicons-video-alt3';
										} elseif ( 'AUDIO' === $file_type ) {
											$icon_class = 'dashicons-audio';
										} elseif ( 'DOC' === $file_type ) {
											$icon_class = 'dashicons-doc';
										} elseif ( 'ZIP' === $file_type ) {
											$icon_class = 'dashicons-archive';
										}
										?>
										<div class="uic-file-placeholder uic-placeholder-<?php echo esc_attr( strtolower( $file_type ) ); ?>" style="width:100%; height:100%; display:flex; flex-direction:column; align-items:center; justify-content:center; background:#f0f0f1; border:1px solid #dcdcde; border-radius:4px; color:#50575e;">
											<span class="dashicons <?php echo esc_attr( $icon_class ); ?>" style="font-size:32px; width:32px; height:32px; margin-bottom:4px;"></span>
											<span style="font-size:10px; font-weight:bold; letter-spacing:0.5px;"><?php echo esc_html( $file_type ); ?></span>
										</div>
									<?php endif; ?>
								</div>
							</div>
							<div class="uic-grid-location-tag">
								<?php
								$location_raw = wp_strip_all_tags( \MediaCleanupScout\Utils::get_image_location_html( $id ) );
								if ( empty( $location_raw ) || '(Unattached)' === $location_raw ) {
									echo esc_html__( 'Media Library', 'codecaste-unused-media-usage-audit' );
								} else {
									echo esc_html( $location_raw );
								}
								?>
							</div>
						</div>
					</li>
					<?php
				}
				echo '</ul>';
				?>
				<div class="uic-grid-pagination" style="margin-top: 20px;">
					<?php $list_table->pagination( 'bottom' ); ?>
				</div>
				<?php
			}
		} else {
			$list_table->display();
		}
		$html = ob_get_clean();

		// Result count string.
		if ( ! empty( $_REQUEST['s'] ) ) {
			if ( $unused_count === 1 ) {
				$count_text = __( '1 unused file found', 'codecaste-unused-media-usage-audit' );
			} else {
				/* translators: %d: unused count */
				$count_text = sprintf( __( '%d unused files found', 'codecaste-unused-media-usage-audit' ), $unused_count );
			}
		} else {
			if ( $unused_count === 1 ) {
				$count_text = __( '1 unused file', 'codecaste-unused-media-usage-audit' );
			} else {
				/* translators: %d: unused count */
				$count_text = sprintf( __( '%d unused files', 'codecaste-unused-media-usage-audit' ), $unused_count );
			}
		}

		wp_send_json_success( array(
			'html'       => $html,
			'count'      => $unused_count,
			'count_text' => $count_text,
		) );
	}

	/**
	 * AJAX: Delete all unused files matching the current search/filters.
	 */
	public function ajax_delete_all_unused() {
		check_ajax_referer( 'codecaste_mcs_rescan_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Permission denied.', 'codecaste-unused-media-usage-audit' ) ), 403 );
		}

		$search = isset( $_POST['s'] ) ? sanitize_text_field( wp_unslash( $_POST['s'] ) ) : '';
		$m      = isset( $_POST['m'] ) ? (int) $_POST['m'] : 0;

		// Fetch ALL matching unused attachment IDs (max limit 100,000 for safety).
		$unused_ids = \MediaCleanupScout\Unused_Table::get_unused_ids( 100000, 0, 'date', 'DESC', $m, $search );

		if ( empty( $unused_ids ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'No matching files to delete.', 'codecaste-unused-media-usage-audit' ) ) );
		}

		$success_count = 0;
		$fail_count    = 0;

		foreach ( $unused_ids as $id ) {
			if ( \MediaCleanupScout\Attachment_Manager::delete_attachment( $id ) ) {
				++$success_count;
			} else {
				++$fail_count;
			}
		}

		wp_send_json_success(
			array(
				'message'       => sprintf(
					/* translators: 1: success count, 2: fail count */
					esc_html__( 'Successfully deleted: %1$d, Failed: %2$d.', 'codecaste-unused-media-usage-audit' ),
					$success_count,
					$fail_count
				),
				'success_count' => $success_count,
				'fail_count'    => $fail_count,
			)
		);
	}

	/**
	 * AJAX: Dismiss the WP-Cron health alert notice.
	 */
	public function ajax_dismiss_cron_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Permission denied.', 'codecaste-unused-media-usage-audit' ) ), 403 );
		}

		check_ajax_referer( 'codecaste_mcs_rescan_nonce', 'nonce' );

		update_user_meta( get_current_user_id(), 'codecaste_mcs_cron_notice_dismissed', 1 );

		wp_send_json_success();
	}
}
