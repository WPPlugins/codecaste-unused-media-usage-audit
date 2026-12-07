<?php
/**
 * Admin Dashboard UI Template.
 *
 * @package MediaCleanupScout
 */

namespace MediaCleanupScout\Admin;

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound

/**
 * Variables available from class-admin.php:
 *
 * @var \MediaCleanupScout\Admin\List_Table $list_table
 * @var array $status
 * @var int   $last_auto_scan Unix timestamp of last automatic scan (0 if never).
 */

$uic_total_images     = (int) $status['stats']['total_images'];
$uic_in_use_images    = (int) $status['stats']['in_use_images'];
$uic_unused_images    = (int) $status['stats']['unused_images'];
$codecaste_mcs_scan_status      = $status['status'] ?? 'idle';
$uic_scan_error       = $status['last_error'] ?? '';
$uic_initial_complete = get_option( 'codecaste_mcs_initial_scan_completed', false );
$uic_is_first_scan    = ( 'running' === $codecaste_mcs_scan_status && ! $uic_initial_complete );
?>

<?php if ( $uic_is_first_scan ) : ?>
<div id="uic-first-scan-overlay">
	<div class="uic-first-scan-box">
		<div class="uic-first-scan-icon">
			<span class="dashicons dashicons-search" style="font-size:48px; width:48px; height:48px; color:var(--uic-primary);"></span>
		</div>
		<h2><?php esc_html_e( 'Scanning Your Media Library…', 'codecaste-unused-media-usage-audit' ); ?></h2>
		<p><?php esc_html_e( 'Analysing all posts, pages, and meta for image references. This only happens once.', 'codecaste-unused-media-usage-audit' ); ?></p>

		<div class="uic-progress-bar-wrap">
			<div class="uic-progress-bar" id="uic-first-scan-bar"></div>
		</div>
		<p class="uic-progress-label" id="uic-first-scan-label"><?php esc_html_e( 'Starting…', 'codecaste-unused-media-usage-audit' ); ?></p>
	</div>
</div>
<?php endif; ?>

<div class="wrap uic-wrap">
	<?php
	$uic_cron_disabled = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
	$uic_show_cron_warning = $uic_cron_disabled;

	if ( $uic_show_cron_warning && ! get_user_meta( get_current_user_id(), 'codecaste_mcs_cron_notice_dismissed', true ) ) :
		?>
		<div class="notice notice-warning is-dismissible uic-cron-notice" style="margin: 20px 0; padding: 12px; border-left-width: 4px; position: relative;">
			<p style="margin: 0 0 4px 0;">
				<strong><?php esc_html_e( 'WP-Cron Health Alert:', 'codecaste-unused-media-usage-audit' ); ?></strong>
				<?php esc_html_e( 'Background scans may not run automatically on this host because WP-Cron appears to be disabled or no scan is scheduled. Please ensure a server-side cron job is configured for wp-cron.php, or use the manual "Run Scan" button.', 'codecaste-unused-media-usage-audit' ); ?>
			</p>
		</div>
		<?php
	endif;
	?>
	<header class="uic-header">
		<div class="uic-logo-area">
			<span class="dashicons dashicons-trash uic-logo-icon"></span>
			<h1 class="uic-main-heading">
				<?php esc_html_e( 'Unused Media Usage Audit by CodeCaste', 'codecaste-unused-media-usage-audit' ); ?>
			</h1>
		</div>
		<p class="uic-tagline">
			<?php esc_html_e( 'Automatically identifies media attachments with no references in your database.', 'codecaste-unused-media-usage-audit' ); ?>
		</p>
		<?php
		$uic_last_scan_timestamp = max( (int) get_option( 'codecaste_mcs_last_auto_scan', 0 ), (int) ($status['last_scan_time'] ?? 0) );
		if ( $uic_last_scan_timestamp > 0 ) :
			?>
			<p class="uic-last-scan-recency" style="margin: 5px 0 0 0; font-size: 13px; color: #646970; font-weight: 500;">
				<?php
				$uic_diff = human_time_diff( $uic_last_scan_timestamp, current_time( 'timestamp' ) );
				/* translators: %s is relative time diff */
				printf( esc_html__( 'Last scan: %s ago', 'codecaste-unused-media-usage-audit' ), esc_html( $uic_diff ) );
				?>
			</p>
		<?php endif; ?>
	</header>

	<?php \MediaCleanupScout\Admin\Suggested_Plugins::render_tabs( 'unused' ); ?>

	<!-- Scanner Status Panel -->
	<?php

	
	// Determine the user-friendly state
	$uic_alert_class = 'uic-alert-info';
	$uic_alert_color = '#2271b1'; // default blue
	
	if ( 'failed' === $codecaste_mcs_scan_status ) {
		$uic_alert_class = 'uic-alert-error';
		$uic_alert_color = '#d63638'; // red
	} elseif ( 'completed' === $codecaste_mcs_scan_status || 'idle' === $codecaste_mcs_scan_status ) {
		$uic_alert_class = 'uic-alert-success';
		$uic_alert_color = '#00a32a'; // green
	}
	?>
	<div class="uic-alert <?php echo esc_attr( $uic_alert_class ); ?>">
		<div class="uic-alert-content">
			<?php if ( 'failed' === $codecaste_mcs_scan_status ) : ?>
				<strong style="color: #d63638;"><?php esc_html_e( '⚠ Automatic Scan Needs Attention', 'codecaste-unused-media-usage-audit' ); ?></strong>
				<p style="margin: 5px 0 0; color: #646970;">
					<?php esc_html_e( 'The latest automatic image scan could not be completed.', 'codecaste-unused-media-usage-audit' ); ?>
					<br>
					<?php esc_html_e( 'The unused-image results may be out of date.', 'codecaste-unused-media-usage-audit' ); ?>
				</p>
			<?php elseif ( 'running' === $codecaste_mcs_scan_status ) : ?>
				<?php if ( ! $uic_initial_complete ) : ?>
					<strong style="color: #2271b1;"><?php esc_html_e( '⟳ Initial Scan in Progress', 'codecaste-unused-media-usage-audit' ); ?></strong>
					<p style="margin: 5px 0 0; color: #646970;">
						<?php esc_html_e( 'The plugin is indexing your media library. Keep this page open to speed it up.', 'codecaste-unused-media-usage-audit' ); ?>
						<br>
						<span id="uic-scan-progress" style="font-style:italic;"></span>
					</p>
				<?php else : ?>
					<strong style="color: #2271b1;"><?php esc_html_e( '⟳ Full Scan in Progress', 'codecaste-unused-media-usage-audit' ); ?></strong>
					<p style="margin: 5px 0 0; color: #646970;">
						<?php esc_html_e( 'The plugin is rebuilding the image usage index. Keep this page open to speed it up.', 'codecaste-unused-media-usage-audit' ); ?>
						<br>
						<span id="uic-scan-progress" style="font-style:italic;"></span>
					</p>
				<?php endif; ?>
			<?php else : ?>
				<strong style="color: #00a32a;"><?php esc_html_e( '✓ Automatic Scanning Active', 'codecaste-unused-media-usage-audit' ); ?></strong>
				<p style="margin: 5px 0 0; color: #646970;">
					<?php esc_html_e( 'Your image library is being checked automatically when content changes.', 'codecaste-unused-media-usage-audit' ); ?>
					<br>
					<?php
					if ( $last_auto_scan > 0 ) {
						/* translators: %s is the formatted date and time */
						echo esc_html( sprintf( __( 'Last successful scan: %s', 'codecaste-unused-media-usage-audit' ), wp_date( get_option( 'date_format' ) . ', ' . get_option( 'time_format' ), $last_auto_scan ) ) );
					}
					?>
				</p>
			<?php endif; ?>
		</div>
		
		<div class="uic-alert-actions">
			<?php if ( in_array( $codecaste_mcs_scan_status, array( 'failed', 'completed', 'idle' ), true ) ) : ?>
				<button type="button" class="button button-primary" id="uic-btn-trigger-rescan">
					<?php esc_html_e( 'Run Full Scan', 'codecaste-unused-media-usage-audit' ); ?>
				</button>
			<?php elseif ( 'running' === $codecaste_mcs_scan_status ) : ?>
				<!--
					No button is shown while a scan is running. The scan is already
					being driven automatically (by this open browser tab and/or
					WP-Cron in the background), so a clickable "Run" action here
					would only invite a duplicate trigger that could interrupt the
					scan in progress. A plain status indicator is the safest UI.
				-->
				<span class="uic-scan-running-indicator" style="display:inline-flex; align-items:center; gap:8px; font-weight:600; color:#2271b1;">
					<span class="spinner is-active" style="float:none; margin:0;"></span>
					<?php esc_html_e( 'Full scan running…', 'codecaste-unused-media-usage-audit' ); ?>
				</span>
			<?php endif; ?>
		</div>
	</div>
	<p class="uic-rescan-status" id="uic-rescan-status"></p>

	<!-- Stats Cards -->
	<div class="uic-stats-grid">

		<!-- Card: Total Images -->
		<div class="uic-card">
			<div class="uic-card-icon-wrapper">
				<span class="dashicons dashicons-admin-media"></span>
			</div>
			<div class="uic-card-content">
				<h3><?php esc_html_e( 'Total Media Images', 'codecaste-unused-media-usage-audit' ); ?></h3>
				<p class="uic-stat-val" id="uic-stat-total-images">
					<?php echo (int) $uic_total_images; ?>
				</p>
			</div>
		</div>

		<!-- Card: In Use -->
		<div class="uic-card">
			<div class="uic-card-icon-wrapper text-success">
				<span class="dashicons dashicons-yes-alt"></span>
			</div>
			<div class="uic-card-content">
				<h3><?php esc_html_e( 'Detected In Use', 'codecaste-unused-media-usage-audit' ); ?></h3>
				<p class="uic-stat-val text-success" id="uic-stat-in-use">
					<?php echo (int) $uic_in_use_images; ?>
				</p>
			</div>
		</div>

		<!-- Card: Potentially Unused -->
		<div class="uic-card">
			<div class="uic-card-icon-wrapper text-warning">
				<span class="dashicons dashicons-warning"></span>
			</div>
			<div class="uic-card-content">
				<h3><?php esc_html_e( 'Potentially Unused', 'codecaste-unused-media-usage-audit' ); ?></h3>
				<p class="uic-stat-val text-warning" id="uic-stat-unused">
					<?php echo (int) $uic_unused_images; ?>
				</p>
			</div>
		</div>

	</div><!-- .uic-stats-grid -->

	<!-- Recent Activity Log — surfaces Logger::get_logs() so scan events (or their
	     absence) can actually be seen, instead of only inferring them from the
	     stat counters and the "last successful scan" timestamp. -->
	<div class="uic-results-section" id="uic-activity-log-panel" style="margin-bottom: 20px;">
		<details>
			<summary style="cursor:pointer; font-size:14px; font-weight:600; padding:10px 0;">
				<?php esc_html_e( 'Recent Activity Log', 'codecaste-unused-media-usage-audit' ); ?>
			</summary>
			<?php
			$uic_recent_logs = array_slice( \MediaCleanupScout\Logger::get_logs(), 0, 30 );
			if ( empty( $uic_recent_logs ) ) :
				?>
				<p style="color:#646970;"><?php esc_html_e( 'No log entries yet.', 'codecaste-unused-media-usage-audit' ); ?></p>
				<?php
			else :
				?>
				<table class="widefat striped" style="max-width:900px;">
					<thead>
						<tr>
							<th style="width:160px;"><?php esc_html_e( 'Time', 'codecaste-unused-media-usage-audit' ); ?></th>
							<th style="width:80px;"><?php esc_html_e( 'Level', 'codecaste-unused-media-usage-audit' ); ?></th>
							<th><?php esc_html_e( 'Message', 'codecaste-unused-media-usage-audit' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $uic_recent_logs as $uic_log_entry ) : ?>
							<tr>
								<td><?php echo esc_html( $uic_log_entry['time'] ?? '' ); ?></td>
								<td><?php echo esc_html( $uic_log_entry['level'] ?? '' ); ?></td>
								<td><?php echo esc_html( $uic_log_entry['message'] ?? '' ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				<?php
			endif;
			?>
		</details>
	</div>

	<!-- Unused Images List Table / Grid — always visible -->
	<div class="uic-results-section" id="uic-results-panel">
		<?php
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$uic_mode = isset( $_GET['mode'] ) ? sanitize_text_field( wp_unslash( $_GET['mode'] ) ) : 'list';
		?>
		<div class="uic-results-header" style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px;">
			<h2 style="margin: 0;">
				<?php esc_html_e( 'Potentially Unused Media', 'codecaste-unused-media-usage-audit' ); ?>
				<?php if ( $uic_unused_images > 0 ) : ?>
					<span class="uic-count-badge"><?php echo (int) $uic_unused_images; ?></span>
				<?php endif; ?>
			</h2>

			<div class="view-switch uic-view-switch">
				<a href="<?php echo esc_url( add_query_arg( 'mode', 'list' ) ); ?>" class="view-list <?php echo 'list' === $uic_mode ? 'current' : ''; ?>" id="view-list">
					<span class="screen-reader-text"><?php esc_html_e( 'List view', 'codecaste-unused-media-usage-audit' ); ?></span>
				</a>
				<a href="<?php echo esc_url( add_query_arg( 'mode', 'grid' ) ); ?>" class="view-grid <?php echo 'grid' === $uic_mode ? 'current' : ''; ?>" id="view-grid">
					<span class="screen-reader-text"><?php esc_html_e( 'Grid view', 'codecaste-unused-media-usage-audit' ); ?></span>
				</a>
			</div>
		</div>

		<form id="uic-results-form" method="post">
			<?php
			// We keep the current view mode as a hidden input so searching doesn't reset it.
			?>
			<input type="hidden" name="page" value="codecaste-unused-media-usage-audit" />
			<input type="hidden" name="mode" value="<?php echo esc_attr( $uic_mode ); ?>" />

			<!-- Search controls bar aligned to the right, Delete All button removed -->
			<div class="uic-results-controls" style="display:flex; justify-content:flex-end; align-items:center; margin-bottom:15px; flex-wrap:wrap; gap:10px;">
				<div class="uic-per-page-wrapper" style="display:flex; align-items:center; gap:6px;">
					<label for="uic-per-page-select" style="font-size:13px; color:#50575e;"><?php esc_html_e( 'Items per page:', 'codecaste-unused-media-usage-audit' ); ?></label>
					<select id="uic-per-page-select" style="height:36px;">
						<?php
						$uic_per_page_current = (int) $list_table->get_pagination_arg( 'per_page' );
						foreach ( \MediaCleanupScout\Admin\List_Table::get_per_page_options() as $uic_pp ) :
							?>
							<option value="<?php echo esc_attr( $uic_pp ); ?>" <?php selected( $uic_per_page_current, $uic_pp ); ?>><?php echo esc_html( $uic_pp ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
				<div class="uic-search-wrapper" style="position:relative; width:300px; max-width:100%;">
					<input type="text" id="uic-search-input" placeholder="<?php esc_attr_e( 'Search unused files...', 'codecaste-unused-media-usage-audit' ); ?>" style="width:100%; padding-right:30px; height:36px; border-radius:4px; border:1px solid #8c8f94; box-sizing:border-box;" />
					<button type="button" id="uic-search-clear" style="position:absolute; right:10px; top:50%; transform:translateY(-50%); background:none; border:none; cursor:pointer; color:#a7aaad; font-size:18px; font-weight:bold; display:none; padding:0; line-height:1;">&times;</button>
				</div>
			</div>

			<!-- Dynamic result count -->
			<div id="uic-results-count" style="margin-bottom:12px; font-size:14px; font-weight:600; color:#50575e;">
				<?php
				$uic_total_unused = $list_table->get_pagination_arg( 'total_items' );
				if ( $uic_total_unused === 1 ) {
					esc_html_e( '1 unused file', 'codecaste-unused-media-usage-audit' );
				} else {
					/* translators: %d: total unused count */
					printf( esc_html( _n( '%d unused file', '%d unused files', $uic_total_unused, 'codecaste-unused-media-usage-audit' ) ), esc_html( $uic_total_unused ) );
				}
				?>
			</div>

			<div id="uic-results-container">
				<?php if ( 'grid' === $uic_mode ) : ?>
					<!-- Grid View Filter Bar -->
					<div class="uic-grid-filters" style="margin-bottom: 15px; display: flex; align-items: center; gap: 10px; flex-wrap: wrap;">
						<div class="alignleft actions bulkactions" style="display:flex; gap:5px; align-items:center; margin-right: 10px;">
							<select name="action" id="bulk-action-selector-top">
								<option value="-1"><?php esc_html_e( 'Bulk actions', 'codecaste-unused-media-usage-audit' ); ?></option>
								<option value="bulk_delete"><?php esc_html_e( 'Delete Permanently', 'codecaste-unused-media-usage-audit' ); ?></option>
							</select>
							<input type="submit" id="doaction" class="button action" value="<?php esc_attr_e( 'Apply', 'codecaste-unused-media-usage-audit' ); ?>">
						</div>
						<?php $list_table->display_months_dropdown(); ?>
						<button type="button" class="button media-button select-mode-toggle-button uic-bulk-select-btn" id="uic-bulk-select-btn"><?php esc_html_e( 'Bulk select', 'codecaste-unused-media-usage-audit' ); ?></button>
					</div>

					<?php
					$uic_items = $list_table->items;
					if ( empty( $uic_items ) ) {
						echo '<p>' . esc_html__( 'No unused files found. Great — your media library looks clean!', 'codecaste-unused-media-usage-audit' ) . '</p>';
					} else {
						echo '<ul class="uic-attachments-grid">';
						foreach ( $uic_items as $uic_item ) {
							$uic_mime_type = $uic_item['mime_type'] ?? '';
							$uic_file_type = \MediaCleanupScout\Admin\List_Table::get_file_type_group( $uic_mime_type );
							$uic_id        = (int) $uic_item['id'];
							?>
							<li class="uic-attachment-item attachment" data-id="<?php echo esc_attr( $uic_id ); ?>">
								<!-- Checkbox input (hidden, toggled by check button or JS) -->
								<input type="checkbox" name="attachments[]" value="<?php echo esc_attr( $uic_id ); ?>" class="uic-grid-checkbox" style="display:none;" />
								
								<!-- Native WordPress Media Grid Checkmark Button -->
								<button type="button" class="check" tabindex="0" aria-label="<?php esc_attr_e( 'Select item', 'codecaste-unused-media-usage-audit' ); ?>">
									<span class="media-modal-icon"></span>
									<span class="screen-reader-text"><?php esc_html_e( 'Select item', 'codecaste-unused-media-usage-audit' ); ?></span>
								</button>

								<div class="uic-attachment-preview uic-open-media" data-id="<?php echo esc_attr( $uic_id ); ?>" tabindex="0" role="button">
									<div class="uic-thumbnail">
										<div class="uic-centered">
											<?php if ( 'IMAGE' === $uic_file_type && ! empty( $uic_item['thumb'] ) ) : ?>
												<img src="<?php echo esc_url( $uic_item['thumb'] ); ?>" alt="<?php echo esc_attr( $uic_item['filename'] ); ?>" />
											<?php else : ?>
												<?php
												$icon_class = 'dashicons-admin-media';
												if ( 'PDF' === $uic_file_type ) {
													$icon_class = 'dashicons-document';
												} elseif ( 'VIDEO' === $uic_file_type ) {
													$icon_class = 'dashicons-video-alt3';
												} elseif ( 'AUDIO' === $uic_file_type ) {
													$icon_class = 'dashicons-audio';
												} elseif ( 'DOC' === $uic_file_type ) {
													$icon_class = 'dashicons-doc';
												} elseif ( 'ZIP' === $uic_file_type ) {
													$icon_class = 'dashicons-archive';
												}
												?>
												<div class="uic-file-placeholder uic-placeholder-<?php echo esc_attr( strtolower( $uic_file_type ) ); ?>" style="width:100%; height:100%; display:flex; flex-direction:column; align-items:center; justify-content:center; background:#f0f0f1; border:1px solid #dcdcde; border-radius:4px; color:#50575e;">
													<span class="dashicons <?php echo esc_attr( $icon_class ); ?>" style="font-size:32px; width:32px; height:32px; margin-bottom:4px;"></span>
													<span style="font-size:10px; font-weight:bold; letter-spacing:0.5px;"><?php echo esc_html( $uic_file_type ); ?></span>
												</div>
											<?php endif; ?>
										</div>
									</div>
									<div class="uic-grid-location-tag">
										<?php
										$uic_location_raw = wp_strip_all_tags( \MediaCleanupScout\Utils::get_image_location_html( $uic_id ) );
										if ( empty( $uic_location_raw ) || '(Unattached)' === $uic_location_raw ) {
											echo esc_html__( 'Media Library', 'codecaste-unused-media-usage-audit' );
										} else {
											echo esc_html( $uic_location_raw );
										}
										?>
									</div>
								</div>
							</li>
							<?php
						}
						echo '</ul>';
					}
					?>
					<div class="uic-grid-pagination" style="margin-top: 20px;">
						<?php $list_table->pagination( 'bottom' ); ?>
					</div>
				<?php else : ?>
					<?php $list_table->display(); ?>
				<?php endif; ?>
			</div>
		</form>
	</div>


</div><!-- .uic-wrap -->
