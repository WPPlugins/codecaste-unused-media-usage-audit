<?php
/**
 * Batch Scan Lifecycle and State Orchestrator.
 *
 * @package MediaCleanupScout
 */

namespace MediaCleanupScout;

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Scan_Manager
 *
 * Manages the multi-step background scan using a state machine stored in wp_options.
 */
class Scan_Manager {

	/**
	 * Default batch sizes.
	 */
	const BATCH_SIZE_POSTS          = 100;
	const BATCH_SIZE_POSTMETA       = 500;
	const BATCH_SIZE_ELEMENTOR      = 20;
	const BATCH_SIZE_TERMMETA       = 500;
	const BATCH_SIZE_USERMETA       = 500;
	const BATCH_SIZE_CLASSIFICATION = 500;

	/**
	 * Get the current scan status and metrics.
	 *
	 * @return array
	 */
	public static function get_status() {
		$status   = get_option( 'codecaste_mcs_scan_status', array() );
		$defaults = array(
			'status'         => 'idle',
			'current_phase'  => 'init',
			'total_steps'    => 0,
			'current_step'   => 0,
			'last_error'     => '',
			'last_scan_time' => 0,
			'stats'          => array(
				'total_images'  => 0,
				'in_use_images' => 0,
				'unused_images' => 0,
			),
			'batch_pointer'  => 0,
		);

		return wp_parse_args( $status, $defaults );
	}

	/**
	 * Save the active scan status.
	 *
	 * @param array $status The status data to save.
	 */
	public static function save_status( $status ) {
		// autoload=false: scan status is only read during active scan operations.
		update_option( 'codecaste_mcs_scan_status', $status, false );
	}

	/**
	 * Start or reset a scan job.
	 *
	 * Truncates references and calculates total steps.
	 *
	 * @return array Initialized scan status.
	 */
	public static function start_scan() {
		global $wpdb;

		// Re-entrancy guard: if a scan is already running, do NOT reset it.
		// Without this, a second trigger (e.g. the manual "Run Full Scan" button
		// firing while a WP-Cron driven scan is still in progress, or a duplicate
		// click) would truncate the reference index and reset progress out from
		// under the scan that is already running, producing incomplete/incorrect
		// results that differ from run to run depending purely on timing.
		$existing_status = self::get_status();
		if ( 'running' === ( $existing_status['status'] ?? '' ) ) {
			Logger::log( __( 'Scan start requested while a scan was already running. Ignored to avoid resetting progress.', 'codecaste-unused-media-usage-audit' ), 'warning' );
			return $existing_status;
		}

		// Ensure the table exists before we scan — heals installs where
		// the activation hook never ran (e.g. plugin copied in without activation).
		if ( ! Database::table_exists() ) {
			Database::activate();
			Logger::clear();
			Logger::log( __( 'Reference table was missing. Recreated it before scanning.', 'codecaste-unused-media-usage-audit' ), 'warning' );
		}

		// Clear existing references.
		Reference_Index::clear_index();
		Logger::clear();
		Logger::log( __( 'Starting scan. Cleared reference index database table.', 'codecaste-unused-media-usage-audit' ), 'info' );

		// Clear temporary storage options.
		delete_option( 'codecaste_mcs_temp_unused' );
		delete_option( 'codecaste_mcs_unused_ids' );

		// 1. Count total posts.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$posts_count = (int) $wpdb->get_var(
			"SELECT COUNT(ID) FROM {$wpdb->posts} 
			WHERE post_status IN ('publish', 'future', 'draft', 'pending', 'private', 'inherit') 
			AND post_type NOT IN ('attachment', 'revision')"
		);

		// 2. Count postmeta.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key
		$meta_count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(pm.meta_id) FROM {$wpdb->postmeta} pm
				INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				WHERE pm.meta_key NOT LIKE %s 
				AND pm.meta_key NOT LIKE %s 
				AND p.post_status NOT IN ('trash', 'auto-draft')
				AND p.post_type != 'revision'",
				'_edit%',
				'_elementor%'
			)
		);

		// 3. Count Elementor rows.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key
		$elementor_count = (int) $wpdb->get_var(
			"SELECT COUNT(pm.meta_id) FROM {$wpdb->postmeta} pm
			INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
			WHERE pm.meta_key = '_elementor_data'
			AND p.post_status NOT IN ('trash', 'auto-draft')
			AND p.post_type != 'revision'"
		);

		// 4. Count media attachments.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$attachments_count = (int) $wpdb->get_var(
			"SELECT COUNT(ID) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_status != 'trash'"
		);

		// Calculate total batches.
		$steps = (int) ceil( $posts_count / self::BATCH_SIZE_POSTS );
		$steps          += ceil( $meta_count / self::BATCH_SIZE_POSTMETA );
		$steps          += ceil( $elementor_count / self::BATCH_SIZE_ELEMENTOR );

		// Count termmeta rows.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$total_termmeta_rows = (int) $wpdb->get_var( "SELECT COUNT(meta_id) FROM {$wpdb->termmeta}" );
		$steps              += ceil( $total_termmeta_rows / self::BATCH_SIZE_TERMMETA );

		// Count usermeta rows.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$total_usermeta_rows = (int) $wpdb->get_var( "SELECT COUNT(umeta_id) FROM {$wpdb->usermeta}" );
		$steps              += ceil( $total_usermeta_rows / self::BATCH_SIZE_USERMETA );

		// Options is 1 step.
		$steps += 1; // Options processed in one go.
		// Custom sources is 1 step.
		$steps += 1;
		$classification_steps = (int) ceil( $attachments_count / self::BATCH_SIZE_CLASSIFICATION );

		$total_steps = $steps + $classification_steps;

		$status = array(
			'status'         => 'running',
			'current_phase'  => 'posts',
			'total_steps'    => $total_steps,
			'current_step'   => 0,
			'last_error'     => '',
			'last_scan_time' => 0,
			'stats'          => array(
				'total_images'  => $attachments_count,
				'in_use_images' => 0,
				'unused_images' => 0,
			),
			'batch_pointer'  => 0,
		);

		self::save_status( $status );
		/* translators: %d: total steps count */
		$init_format = __( 'Scan initialized. Total database batches to run: %d', 'codecaste-unused-media-usage-audit' );
		Logger::log( sprintf( $init_format, $total_steps ), 'info' );

		return $status;
	}

	/**
	 * Cancel the running scan.
	 */
	public static function cancel_scan() {
		$status           = self::get_status();
		$status['status'] = 'cancelled';
		self::save_status( $status );
		delete_option( 'codecaste_mcs_temp_unused' );
		Logger::log( __( 'Scan cancelled by administrator.', 'codecaste-unused-media-usage-audit' ), 'warning' );
	}

	/**
	 * Deactivate hook helper.
	 */
	public static function deactivate() {
		$status = self::get_status();
		if ( 'running' === $status['status'] ) {
			$status['status'] = 'cancelled';
			self::save_status( $status );
		}
		delete_option( 'codecaste_mcs_temp_unused' );
	}

	/**
	 * Run a single batch of the scan.
	 *
	 * Reads current state, runs corresponding queries, and moves to next step.
	 * A transient-based mutex (`codecaste_mcs_scan_lock`) prevents two concurrent callers
	 * (e.g. a browser AJAX call and a WP-Cron tick) from processing the same
	 * batch simultaneously, which would cause lost-update races and desync the
	 * step counter so the scan never reports "completed".
	 *
	 * @return array The updated scan status.
	 */
	public static function run_batch() {
		global $wpdb;

		$status = self::get_status();

		if ( 'running' !== $status['status'] ) {
			return $status;
		}

		// Concurrency lock: if another process is already running a batch, bail
		// immediately without processing. The TTL (30 s) is a safety net in case
		// a fatal error prevents the finally block from releasing the lock.
		if ( get_transient( 'codecaste_mcs_scan_lock' ) ) {
			return $status;
		}

		set_transient( 'codecaste_mcs_scan_lock', 1, 30 );

		try {

		$phase    = $status['current_phase'];
		$pointer  = (int) $status['batch_pointer'];
		$step     = (int) $status['current_step'];
		$inserted = 0;

		try {
			switch ( $phase ) {
				case 'posts':
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$posts = $wpdb->get_results(
						$wpdb->prepare(
							"SELECT ID, post_content FROM {$wpdb->posts} 
							WHERE post_status IN ('publish', 'future', 'draft', 'pending', 'private', 'inherit') 
							AND post_type NOT IN ('attachment', 'revision') 
							ORDER BY ID ASC LIMIT %d OFFSET %d",
							self::BATCH_SIZE_POSTS,
							$pointer
						)
					);

					if ( ! empty( $posts ) ) {
						$scanner    = new Scanners\Post_Content();
						$references = $scanner->scan( $posts );
						if ( ! empty( $references ) ) {
							$inserted = Reference_Index::add_references( $references );
						}
						$status['batch_pointer'] += self::BATCH_SIZE_POSTS;
						++$status['current_step'];
					} else {
						// Transition to postmeta phase.
						$status['current_phase'] = 'postmeta';
						$status['batch_pointer'] = 0;
						Logger::log( __( 'Completed scanning posts. Switched to scanning postmeta.', 'codecaste-unused-media-usage-audit' ), 'info' );
					}
					break;

				case 'postmeta':
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					$meta_rows = $wpdb->get_results(
						$wpdb->prepare(
							"SELECT pm.post_id, pm.meta_key, pm.meta_value FROM {$wpdb->postmeta} pm
							INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
							WHERE pm.meta_key NOT LIKE %s 
							AND pm.meta_key NOT LIKE %s 
							AND p.post_status NOT IN ('trash', 'auto-draft')
							AND p.post_type != 'revision'
							ORDER BY pm.meta_id ASC LIMIT %d OFFSET %d",
							'_edit%',
							'_elementor%',
							self::BATCH_SIZE_POSTMETA,
							$pointer
						)
					);

					if ( ! empty( $meta_rows ) ) {
						$scanner    = new Scanners\Post_Meta();
						$references = $scanner->scan( $meta_rows );
						if ( ! empty( $references ) ) {
							$inserted = Reference_Index::add_references( $references );
						}
						$status['batch_pointer'] += self::BATCH_SIZE_POSTMETA;
						++$status['current_step'];
					} else {
						// Transition to elementor phase.
						$status['current_phase'] = 'elementor';
						$status['batch_pointer'] = 0;
						Logger::log( __( 'Completed scanning postmeta. Switched to scanning Elementor widget JSON trees.', 'codecaste-unused-media-usage-audit' ), 'info' );
					}
					break;

				case 'elementor':
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					$elementor_rows = $wpdb->get_results(
						$wpdb->prepare(
							"SELECT pm.post_id, pm.meta_value FROM {$wpdb->postmeta} pm
							INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
							WHERE pm.meta_key = '_elementor_data' 
							AND p.post_status NOT IN ('trash', 'auto-draft')
							AND p.post_type != 'revision'
							ORDER BY pm.meta_id ASC LIMIT %d OFFSET %d",
							self::BATCH_SIZE_ELEMENTOR,
							$pointer
						)
					);

					if ( ! empty( $elementor_rows ) ) {
						$scanner    = new Scanners\Elementor();
						$references = array();
						foreach ( $elementor_rows as $row ) {
							$refs = $scanner->scan(
								array(
									'post_id'    => $row->post_id,
									'meta_value' => $row->meta_value, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- PHP array key, not a DB query.
								)
							);
							if ( ! empty( $refs ) ) {
								$references = array_merge( $references, $refs );
							}
						}
						if ( ! empty( $references ) ) {
							$inserted = Reference_Index::add_references( $references );
						}
						$status['batch_pointer'] += self::BATCH_SIZE_ELEMENTOR;
						++$status['current_step'];
					} else {
						// Transition to options phase.
						$status['current_phase'] = 'options';
						$status['batch_pointer'] = 0;
						Logger::log( __( 'Completed Elementor scanning. Switched to scanning options/settings.', 'codecaste-unused-media-usage-audit' ), 'info' );
					}
					break;

				case 'options':
					// Options are scanned in a single pass.
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$options_data = $wpdb->get_results(
						$wpdb->prepare(
							"SELECT option_name, option_value FROM {$wpdb->options}
							WHERE option_name IN ('custom_logo', 'site_icon', 'header_image', 'background_image')
							OR option_name LIKE %s
							OR option_name LIKE %s
							OR option_name LIKE %s",
							'widget\_%',
							'theme\_mods\_%',
							'options\_%'
						)
					);

					if ( ! empty( $options_data ) ) {
						$scanner    = new Scanners\Options();
						$references = $scanner->scan( $options_data );
						if ( ! empty( $references ) ) {
							$inserted = Reference_Index::add_references( $references );
						}
					}
					
					// Transition to termmeta phase.
					$status['current_phase'] = 'termmeta';
					$status['batch_pointer'] = 0;
					++$status['current_step'];
					Logger::log( __( 'Completed scanning options. Switched to scanning term meta.', 'codecaste-unused-media-usage-audit' ), 'info' );
					break;

				case 'termmeta':
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$termmeta_rows = $wpdb->get_results(
						$wpdb->prepare(
							"SELECT term_id, meta_key, meta_value FROM {$wpdb->termmeta} 
							ORDER BY meta_id ASC LIMIT %d OFFSET %d",
							self::BATCH_SIZE_TERMMETA,
							$pointer
						)
					);

					if ( ! empty( $termmeta_rows ) ) {
						$scanner    = new Scanners\Term_Meta();
						$references = $scanner->scan( $termmeta_rows );
						if ( ! empty( $references ) ) {
							$inserted = Reference_Index::add_references( $references );
						}
						$status['batch_pointer'] += self::BATCH_SIZE_TERMMETA;
						++$status['current_step'];
					} else {
						// Also scan term taxonomy description fields before leaving term phase.
						// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
						$term_desc_rows = $wpdb->get_results(
							"SELECT term_id, 'description' AS meta_key, description AS meta_value 
							FROM {$wpdb->term_taxonomy} 
							WHERE description IS NOT NULL AND description != ''"
						);
						if ( ! empty( $term_desc_rows ) ) {
							$scanner    = new Scanners\Term_Meta();
							$references = $scanner->scan( $term_desc_rows );
							if ( ! empty( $references ) ) {
								Reference_Index::add_references( $references );
							}
						}

						// Transition to usermeta phase.
						$status['current_phase'] = 'usermeta';
						$status['batch_pointer'] = 0;
						Logger::log( __( 'Completed scanning term meta. Switched to scanning user meta.', 'codecaste-unused-media-usage-audit' ), 'info' );
					}
					break;

				case 'usermeta':
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$usermeta_rows = $wpdb->get_results(
						$wpdb->prepare(
							"SELECT user_id, meta_key, meta_value FROM {$wpdb->usermeta} 
							ORDER BY umeta_id ASC LIMIT %d OFFSET %d",
							self::BATCH_SIZE_USERMETA,
							$pointer
						)
					);

					if ( ! empty( $usermeta_rows ) ) {
						$scanner    = new Scanners\User_Meta();
						$references = $scanner->scan( $usermeta_rows );
						if ( ! empty( $references ) ) {
							$inserted = Reference_Index::add_references( $references );
						}
						$status['batch_pointer'] += self::BATCH_SIZE_USERMETA;
						++$status['current_step'];
					} else {
						// Transition to custom_sources phase.
						$status['current_phase'] = 'custom_sources';
						$status['batch_pointer'] = 0;
						Logger::log( __( 'Completed scanning user meta. Switched to Custom Sources phase.', 'codecaste-unused-media-usage-audit' ), 'info' );
					}
					break;

				case 'custom_sources':
					/**
					 * Filters the list of additional reference scanners.
					 *
					 * Registered items can be callable function/method arrays or class instances
					 * implementing MediaCleanupScout\Scanners\Interface_Scanner.
					 *
					 * Usage Example:
					 * add_filter( 'media_cleanup_scout_additional_reference_sources', function( $scanners ) {
					 *     $scanners[] = new My_Custom_Scanner();
					 *     return $scanners;
					 * } );
					 *
					 * @since 1.2.0
					 *
					 * @param array $scanners Array of callable scanners or Interface_Scanner instances.
					 */
					$custom_scanners = apply_filters( 'media_cleanup_scout_additional_reference_sources', array() );
					if ( is_array( $custom_scanners ) && ! empty( $custom_scanners ) ) {
						foreach ( $custom_scanners as $scanner ) {
							$references = array();
							if ( $scanner instanceof Scanners\Interface_Scanner ) {
								$references = $scanner->scan( null );
							} elseif ( is_callable( $scanner ) ) {
								$references = call_user_func( $scanner, $phase, $pointer, 100 );
							}
							if ( ! empty( $references ) && is_array( $references ) ) {
								Reference_Index::add_references( $references );
							}
						}
					}

					// Transition to classification phase.
					$status['current_phase'] = 'classification';
					$status['batch_pointer'] = 0;
					++$status['current_step'];
					Logger::log( __( 'Completed scanning custom reference sources. Switched to Classification phase.', 'codecaste-unused-media-usage-audit' ), 'info' );
					break;

				case 'classification':
					// Grab a batch of attachments.
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$attachments = $wpdb->get_results(
						$wpdb->prepare(
							"SELECT ID, guid FROM {$wpdb->posts} 
							WHERE post_type = 'attachment' AND post_status != 'trash' 
							ORDER BY ID ASC LIMIT %d OFFSET %d",
							self::BATCH_SIZE_CLASSIFICATION,
							$pointer
						)
					);

					if ( ! empty( $attachments ) ) {
						foreach ( $attachments as $attachment ) {
							$attachment_id = $attachment->ID;

							// Get the local attachment file path.
							$file_path = get_post_meta( $attachment_id, '_wp_attached_file', true );

							// Verify reference.
							$is_used = Reference_Index::is_referenced( $attachment_id, $attachment->guid, $file_path );
							if ( $is_used ) {
								++$status['stats']['in_use_images'];
								Unused_Table::remove_unused( $attachment_id );
							} else {
								++$status['stats']['unused_images'];
								Unused_Table::upsert_unused( $attachment_id );
							}
						}

						$status['batch_pointer'] += self::BATCH_SIZE_CLASSIFICATION;
						++$status['current_step'];
					} else {
						// Classification complete. Store final results.
						$temp_unused = get_option( 'codecaste_mcs_temp_unused', array() );
						if ( is_array( $temp_unused ) && ! empty( $temp_unused ) ) {
							foreach ( $temp_unused as $att_id ) {
								Unused_Table::upsert_unused( $att_id );
							}
						}
						delete_option( 'codecaste_mcs_temp_unused' );
						delete_option( 'codecaste_mcs_unused_ids' );

						// Complete scan! Recalculate storage totals from disk.
						Unused_Table::flush_storage_cache();
						$status['status']         = 'completed';
						$status['current_phase']  = 'classification';
						$status['last_scan_time'] = time();
						$status['last_error']     = '';

						/* translators: 1: total images count, 2: in use images count, 3: unused images count */
						$format = __( 'Scan completed successfully. Total images: %1$d, In Use: %2$d, Unused: %3$d.', 'codecaste-unused-media-usage-audit' );
						Logger::log(
							sprintf(
								$format,
								$status['stats']['total_images'],
								$status['stats']['in_use_images'],
								$status['stats']['unused_images']
							),
							'info'
						);
					}
					break;

				default:
					$status['status']     = 'failed';
					$status['last_error'] = __( 'Unknown scan phase.', 'codecaste-unused-media-usage-audit' );
					Logger::log( $status['last_error'], 'error' );
					break;
			}
		} catch ( \Exception $e ) {
			$status['status']     = 'failed';
			$status['last_error'] = __( 'The full image scan could not be completed.', 'codecaste-unused-media-usage-audit' );
			/* translators: %s: error message details */
			$error_format = __( 'Scan batch failure: %s', 'codecaste-unused-media-usage-audit' );
			Logger::log( sprintf( $error_format, $e->getMessage() ), 'error' );
		}

		// Ensure we don't overshoot current_step beyond total_steps.
		if ( $status['current_step'] > $status['total_steps'] ) {
			$status['current_step'] = $status['total_steps'];
		}

		self::save_status( $status );

		} finally {
			// Always release the mutex, including on fatal errors / exceptions.
			delete_transient( 'codecaste_mcs_scan_lock' );
		}

		return $status;
	}

	/**
	 * Scan a single post and update the unused image index for affected attachments.
	 *
	 * Called by Auto_Scan::process_post_scan() via WP-Cron.
	 * Never runs during a normal page request.
	 *
	 * @param int $post_id The post to scan.
	 * @return void
	 */
	public static function scan_single_post( $post_id ) {
		global $wpdb;
		$post_id = (int) $post_id;

		if ( $post_id <= 0 ) {
			return;
		}

		if ( ! Database::table_exists() ) {
			Database::activate();
		}

		// Force a clean read. On "publish" the object cache for this post is
		// usually still empty, so get_post()/get_post_meta() fall through to
		// the DB and the scan sees the final saved state. On "update" the
		// cache is often still warm from the request that loaded the editor,
		// so without this flush the scan can evaluate stale content/meta
		// (e.g. a just-removed featured image) and miss the change. Clearing
		// the post cache (and the postmeta cache specifically) guarantees
		// every scan — whatever action triggered it — reads what was just
		// written to the database.
		clean_post_cache( $post_id );
		wp_cache_delete( $post_id, 'post_meta' );

		$post = get_post( $post_id );
		if ( ! $post ) {
			return;
		}

		// 1. Record which attachment IDs this post previously contributed.
		$previously_referenced = Reference_Index::get_attachment_ids_for_source( $post_id );

		// 2. Clear this post's reference index entries (other posts' entries are preserved).
		Reference_Index::clear_source_references( $post_id );

		// 3a. Scan post content (Gutenberg, Classic, shortcodes, inline URLs).
		$content_scanner = new Scanners\Post_Content();
		$content_refs    = $content_scanner->scan( array( $post ) );
		if ( ! empty( $content_refs ) ) {
			Reference_Index::add_references( $content_refs );
		}

		// 3b. Scan postmeta (featured image, ACF, gallery fields, serialized data).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$meta_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta}
				WHERE post_id = %d
				AND meta_key NOT LIKE %s
				AND meta_key NOT LIKE %s
				AND meta_key != %s",
				$post_id,
				'_edit%',
				'_wp_attachment%',
				'_elementor_data'
			)
		);
		if ( ! empty( $meta_rows ) ) {
			$meta_scanner = new Scanners\Post_Meta();
			$meta_refs    = $meta_scanner->scan( $meta_rows );
			if ( ! empty( $meta_refs ) ) {
				Reference_Index::add_references( $meta_refs );
			}
		}

		// 3c. Scan Elementor data if this post has it.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$elementor_row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT post_id, meta_value FROM {$wpdb->postmeta}
				WHERE post_id = %d AND meta_key = '_elementor_data'
				LIMIT 1",
				$post_id
			)
		);
		if ( $elementor_row && ! empty( $elementor_row->meta_value ) ) {
			$elementor_scanner = new Scanners\Elementor();
			// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			$el_refs = $elementor_scanner->scan(
				array(
					'post_id'    => (int) $elementor_row->post_id,
					'meta_value' => $elementor_row->meta_value, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- PHP array key.
				)
			);
			// phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			if ( ! empty( $el_refs ) ) {
				Reference_Index::add_references( $el_refs );
			}
		}

		// 4. Determine all attachment IDs affected by this save.
		$now_referenced = Reference_Index::get_attachment_ids_for_source( $post_id );
		$affected_ids   = array_unique( array_merge( $previously_referenced, $now_referenced ) );

		// 5. Recalculate unused status for each affected attachment.
		foreach ( $affected_ids as $attachment_id ) {
			$attachment_id = (int) $attachment_id;
			if ( $attachment_id <= 0 ) {
				continue;
			}

			// Same staleness guard as above, applied to the attachment side —
			// makes sure a just-removed/just-added reference is picked up
			// immediately rather than on the next unrelated save.
			clean_post_cache( $attachment_id );
			wp_cache_delete( $attachment_id, 'post_meta' );

			$attach_post = get_post( $attachment_id );
			if ( ! $attach_post || 'attachment' !== $attach_post->post_type ) {
				Unused_Table::remove_unused( $attachment_id );
				continue;
			}

			$file_path = get_post_meta( $attachment_id, '_wp_attached_file', true );
			$is_used   = Reference_Index::is_referenced( $attachment_id, $attach_post->guid, $file_path );

			if ( $is_used ) {
				Unused_Table::remove_unused( $attachment_id );
			} else {
				Unused_Table::upsert_unused( $attachment_id );
			}
		}

		// 6. Refresh summary stats.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$total        = (int) $wpdb->get_var( "SELECT COUNT(ID) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_status != 'trash'" );
		$unused_count = Unused_Table::get_total_count();

		$status                           = self::get_status();
		$status['stats']['total_images']  = $total;
		$status['stats']['unused_images'] = $unused_count;
		$status['stats']['in_use_images'] = max( 0, $total - $unused_count );
		$status['last_scan_time']         = time();
		self::save_status( $status );
	}

	public static function scan_single_term( $term_id ) {
		global $wpdb;
		$term_id = (int) $term_id;
		if ( $term_id <= 0 ) return;

		$previously_referenced = Reference_Index::get_attachment_ids_for_source( $term_id, 'termmeta' );
		Reference_Index::clear_source_references( $term_id, 'termmeta' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$meta_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT term_id, meta_key, meta_value FROM {$wpdb->termmeta} WHERE term_id = %d",
				$term_id
			)
		);
		if ( ! is_array( $meta_rows ) ) {
			$meta_rows = array();
		}

		// Also check term description field.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$term_desc = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT description FROM {$wpdb->term_taxonomy} WHERE term_id = %d AND description IS NOT NULL AND description != ''",
				$term_id
			)
		);
		if ( ! empty( $term_desc ) ) {
			// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Array keys for virtual row.
			$meta_rows[] = (object) array(
				'term_id'    => $term_id,
				'meta_key'   => 'description',
				'meta_value' => $term_desc,
			);
			// phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		}

		if ( ! empty( $meta_rows ) ) {
			$meta_scanner = new Scanners\Term_Meta();
			$meta_refs    = $meta_scanner->scan( $meta_rows );
			if ( ! empty( $meta_refs ) ) {
				Reference_Index::add_references( $meta_refs );
			}
		}

		$now_referenced = Reference_Index::get_attachment_ids_for_source( $term_id, 'termmeta' );
		$affected_ids   = array_unique( array_merge( $previously_referenced, $now_referenced ) );

		self::recalculate_attachments( $affected_ids );
	}

	public static function scan_single_user( $user_id ) {
		global $wpdb;
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) return;

		$previously_referenced = Reference_Index::get_attachment_ids_for_source( $user_id, 'usermeta' );
		Reference_Index::clear_source_references( $user_id, 'usermeta' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$meta_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT user_id, meta_key, meta_value FROM {$wpdb->usermeta} WHERE user_id = %d",
				$user_id
			)
		);
		if ( ! empty( $meta_rows ) ) {
			$meta_scanner = new Scanners\User_Meta();
			$meta_refs    = $meta_scanner->scan( $meta_rows );
			if ( ! empty( $meta_refs ) ) {
				Reference_Index::add_references( $meta_refs );
			}
		}

		$now_referenced = Reference_Index::get_attachment_ids_for_source( $user_id, 'usermeta' );
		$affected_ids   = array_unique( array_merge( $previously_referenced, $now_referenced ) );

		self::recalculate_attachments( $affected_ids );
	}

	public static function scan_single_option( $option_name ) {
		$option_name = sanitize_text_field( (string) $option_name );
		if ( '' === $option_name ) {
			return;
		}

		$previously_referenced = Reference_Index::get_attachment_ids_for_source( $option_name, 'option' );
		Reference_Index::clear_source_references( $option_name, 'option' );

		$option_value = get_option( $option_name, null );
		if ( null !== $option_value ) {
			$options_data = array(
				(object) array(
					'option_name'  => $option_name,
					'option_value' => $option_value,
				),
			);

			$scanner    = new Scanners\Options();
			$references = $scanner->scan( $options_data );
			if ( ! empty( $references ) ) {
				Reference_Index::add_references( $references );
			}
		}

		$now_referenced = Reference_Index::get_attachment_ids_for_source( $option_name, 'option' );
		$affected_ids   = array_unique( array_merge( $previously_referenced, $now_referenced ) );

		self::recalculate_attachments( $affected_ids );
	}

	private static function recalculate_attachments( $affected_ids ) {
		global $wpdb;
		foreach ( $affected_ids as $attachment_id ) {
			$attachment_id = (int) $attachment_id;
			if ( $attachment_id <= 0 ) continue;
			$attach_post = get_post( $attachment_id );
			if ( ! $attach_post || 'attachment' !== $attach_post->post_type ) {
				Unused_Table::remove_unused( $attachment_id );
				continue;
			}
			$file_path = get_post_meta( $attachment_id, '_wp_attached_file', true );
			$is_used   = Reference_Index::is_referenced( $attachment_id, $attach_post->guid, $file_path );
			if ( $is_used ) {
				Unused_Table::remove_unused( $attachment_id );
			} else {
				Unused_Table::upsert_unused( $attachment_id );
			}
		}
		$total        = \MediaCleanupScout\Attachment_Manager::get_total_image_count();
		$unused_count = Unused_Table::get_total_count();
		$status                           = self::get_status();
		$status['stats']['total_images']  = $total;
		$status['stats']['unused_images'] = $unused_count;
		$status['stats']['in_use_images'] = max( 0, $total - $unused_count );
		$status['last_scan_time']         = time();
		self::save_status( $status );
	}
}
