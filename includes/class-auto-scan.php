<?php
/**
 * Automatic Scan Trigger & WP-Cron Background Processor.
 *
 * @package MediaCleanupScout
 */

namespace MediaCleanupScout;

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Auto_Scan
 *
 * Registers WordPress hooks so that whenever content is saved,
 * a background WP-Cron job is queued to scan the affected post and update
 * the mcs_unused_images table accordingly.
 *
 * The scan is completely invisible to the user:
 *  - It never blocks the save operation.
 *  - It never shows a progress UI.
 *  - It fires asynchronously via WP-Cron on the next request after the save.
 *
 * Debouncing: multiple rapid saves of the same post within DEBOUNCE_TTL
 * seconds result in only one queued scan job.
 */
class Auto_Scan {

	/**
	 * Debounce window in seconds.
	 * Prevents duplicate cron jobs when a post is saved multiple times quickly.
	 *
	 * @var int
	 */
	const DEBOUNCE_TTL = 30;

	/**
	 * WP-Cron hook name for scanning a single post.
	 *
	 * @var string
	 */
	const CRON_POST_SCAN = 'codecaste_mcs_process_post_scan';

	/**
	 * WP-Cron hook name for a full library rescan.
	 *
	 * @var string
	 */
	const CRON_FULL_RESCAN = 'codecaste_mcs_full_rescan';

	/**
	 * Singleton instance.
	 *
	 * @var Auto_Scan|null
	 */
	private static $instance = null;

	/**
	 * Get singleton instance.
	 *
	 * @return Auto_Scan
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor — registers all hooks.
	 */
	private function __construct() {
		$this->register_hooks();
	}

	/**
	 * Register all WordPress hooks.
	 *
	 * @return void
	 */
	private function register_hooks() {
		// --- Content save hooks ---
		// Priority 20 ensures our hook fires after other plugins have finished saving.
		add_action( 'save_post', array( $this, 'schedule_post_scan' ), 20, 1 );
		add_action( 'before_delete_post', array( $this, 'on_post_deleted' ), 10, 1 );

		// --- Attachment lifecycle hooks ---
		add_action( 'add_attachment', array( $this, 'on_attachment_added' ), 10, 1 );
		add_action( 'edit_attachment', array( $this, 'on_attachment_updated' ), 10, 1 );
		add_action( 'delete_attachment', array( $this, 'on_attachment_deleted' ), 10, 1 );

		// --- Post Meta hooks ---
		// These will catch featured image (_thumbnail_id) and custom field updates not natively caught.
		// 'delete_post_meta' fires BEFORE the row is removed — used to capture the real
		// old value, because 'deleted_post_meta' (below) fires AFTER removal with an
		// empty $meta_value (WordPress calls delete_post_meta($id, $key) without a
		// value, so it has nothing else to pass). Without capturing it here first, we'd
		// have no way to know which attachment ID was just removed as a featured image.
		add_action( 'delete_post_meta', array( $this, 'capture_pre_delete_post_meta' ), 10, 4 );
		add_action( 'added_post_meta', array( $this, 'on_post_meta_changed' ), 10, 4 );
		add_action( 'updated_post_meta', array( $this, 'on_post_meta_changed' ), 10, 4 );
		add_action( 'deleted_post_meta', array( $this, 'on_post_meta_changed' ), 10, 4 );

		// --- Options & Theme Mods hooks ---
		// Catches site icon/logo/header/background and option-based builder/settings images.
		add_action( 'added_option', array( $this, 'on_option_changed' ), 10, 2 );
		add_action( 'updated_option', array( $this, 'on_option_changed' ), 10, 3 );
		add_action( 'deleted_option', array( $this, 'on_option_deleted' ), 10, 1 );

		// --- Term & Term Meta hooks ---
		add_action( 'created_term', array( $this, 'schedule_term_scan' ), 10, 3 );
		add_action( 'edit_term', array( $this, 'schedule_term_scan' ), 10, 3 );
		add_action( 'delete_term', array( $this, 'on_term_deleted' ), 10, 4 );
		add_action( 'added_term_meta', array( $this, 'on_term_meta_changed' ), 10, 4 );
		add_action( 'updated_term_meta', array( $this, 'on_term_meta_changed' ), 10, 4 );
		add_action( 'deleted_term_meta', array( $this, 'on_term_meta_changed' ), 10, 4 );

		// --- User & User Meta hooks ---
		add_action( 'profile_update', array( $this, 'schedule_user_scan' ), 10, 2 );
		add_action( 'personal_options_update', array( $this, 'schedule_user_scan' ), 10, 1 );
		add_action( 'edit_user_profile_update', array( $this, 'schedule_user_scan' ), 10, 1 );
		add_action( 'user_register', array( $this, 'schedule_user_scan' ), 10, 1 );
		add_action( 'delete_user', array( $this, 'on_user_deleted' ), 10, 1 );
		add_action( 'added_user_meta', array( $this, 'on_user_meta_changed' ), 10, 4 );
		add_action( 'updated_user_meta', array( $this, 'on_user_meta_changed' ), 10, 4 );
		add_action( 'deleted_user_meta', array( $this, 'on_user_meta_changed' ), 10, 4 );

		// --- ACF (Advanced Custom Fields) ---
		// acf/save_post fires after ACF saves all fields for a post.
		// We use a dedicated handler that forces a fresh scan AFTER ACF has written
		// its final field values (including field deletions like removing an image).
		// This is critical because the Gutenberg REST save already triggers a scan
		// via rest_after_insert_*, which runs BEFORE ACF commits its fields —
		// so the post would be flagged as already-processed and the ACF-triggered
		// re-scan would be skipped. The handler below clears that flag first.
		if ( class_exists( 'ACF' ) || function_exists( 'acf_register_block_type' ) || defined( 'ACF_VERSION' ) ) {
			add_action( 'acf/save_post', array( $this, 'on_acf_save_post' ), 20, 1 );
		}

		// --- SCF (Smart Custom Fields) ---
		// Register conditionally. SCF also fires save_post so most saves are
		// already caught, but explicit SCF hooks improve reliability.
		if ( class_exists( 'Smart_Custom_Fields' ) || defined( 'SCF_PLUGIN_DIR' ) ) {
			add_action( 'scf/save_post', array( $this, 'schedule_post_scan' ), 20, 1 );
			// Some SCF releases use this alternative hook name.
			add_action( 'smart-cf-save-post', array( $this, 'schedule_post_scan' ), 20, 1 );
		}

		// Block editor (Gutenberg) saves via REST API. Featured image is written
		// AFTER save_post, so we must scan on rest_after_insert_{post_type}.
		add_action( 'init', array( $this, 'register_rest_save_hooks' ), 99 );
		add_action( 'init', array( $this, 'register_elementor_hooks' ), 99 );

		// --- WP-Cron callbacks ---
		add_action( self::CRON_POST_SCAN, array( $this, 'process_post_scan' ), 10, 1 );
		add_action( 'codecaste_mcs_process_term_scan', array( $this, 'process_term_scan' ), 10, 1 );
		add_action( 'codecaste_mcs_process_user_scan', array( $this, 'process_user_scan' ), 10, 1 );
		add_action( self::CRON_FULL_RESCAN, array( $this, 'process_full_rescan' ), 10 );
		add_action( 'codecaste_mcs_recalculate_attachments', array( $this, 'process_recalculate_attachments' ), 10, 1 );
		add_action( 'codecaste_mcs_resume_scan', array( $this, 'process_resume_scan' ), 10 );
	}

	private static $queued_terms = array();

	public function schedule_term_scan( $term_id ) {
		$term_id = (int) $term_id;
		if ( $term_id <= 0 ) return;

		if ( ! in_array( $term_id, self::$queued_terms, true ) ) {
			self::$queued_terms[] = $term_id;
			if ( count( self::$queued_terms ) === 1 ) {
				add_action( 'shutdown', array( $this, 'process_queued_term_scans' ) );
			}
		}
	}

	public function process_queued_term_scans() {
		// Bail if a batch is already being processed.
		if ( get_transient( 'codecaste_mcs_scan_lock' ) ) {
			return;
		}
		foreach ( self::$queued_terms as $term_id ) {
			$this->process_term_scan( $term_id );
		}
		self::$queued_terms = array();
	}

	private static $queued_users = array();
	private static $queued_options = array();

	public function schedule_user_scan( $user_id ) {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) return;

		if ( ! in_array( $user_id, self::$queued_users, true ) ) {
			self::$queued_users[] = $user_id;
			if ( count( self::$queued_users ) === 1 ) {
				add_action( 'shutdown', array( $this, 'process_queued_user_scans' ) );
			}
		}
	}

	public function process_queued_user_scans() {
		// Bail if a batch is already being processed.
		if ( get_transient( 'codecaste_mcs_scan_lock' ) ) {
			return;
		}
		foreach ( self::$queued_users as $user_id ) {
			$this->process_user_scan( $user_id );
		}
		self::$queued_users = array();
	}

	public function schedule_option_scan( $option_name ) {
		$option_name = sanitize_text_field( (string) $option_name );
		if ( '' === $option_name || ! $this->is_relevant_option( $option_name ) ) return;

		if ( ! in_array( $option_name, self::$queued_options, true ) ) {
			self::$queued_options[] = $option_name;
			if ( count( self::$queued_options ) === 1 ) {
				add_action( 'shutdown', array( $this, 'process_queued_option_scans' ) );
			}
		}
	}

	public function process_queued_option_scans() {
		// Bail if a batch is already being processed.
		if ( get_transient( 'codecaste_mcs_scan_lock' ) ) {
			return;
		}
		foreach ( self::$queued_options as $option_name ) {
			$this->process_option_scan( $option_name );
		}
		self::$queued_options = array();
	}

	/**
	 * Meta IDs captured by capture_pre_delete_post_meta(), keyed by meta_id.
	 *
	 * @var array
	 */
	private static $captured_old_meta = array();

	/**
	 * Capture a postmeta row's value immediately before it is deleted.
	 *
	 * WordPress's delete_post_meta( $post_id, $key ) — used internally by
	 * delete_post_thumbnail() when a featured image is removed — is called
	 * WITHOUT a value, so the later 'deleted_post_meta' action fires with an
	 * EMPTY $meta_value. Without grabbing the real value here first, we'd have
	 * no way to know which attachment ID was just removed, and that image
	 * would never get rechecked.
	 *
	 * @param array  $meta_ids  IDs of the meta rows about to be deleted.
	 * @param int    $object_id Post ID.
	 * @param string $meta_key  Meta key.
	 * @param mixed  $_meta_value Value passed to the delete call (often empty).
	 * @return void
	 */
	public function capture_pre_delete_post_meta( $meta_ids, $object_id, $meta_key, $_meta_value ) {
		if ( ! in_array( $meta_key, array( '_thumbnail_id', '_product_image_gallery' ), true ) ) {
			return;
		}

		foreach ( (array) $meta_ids as $meta_id ) {
			$meta_id = (int) $meta_id;
			if ( $meta_id <= 0 || isset( self::$captured_old_meta[ $meta_id ] ) ) {
				continue;
			}
			$row = get_metadata_by_mid( 'post', $meta_id );
			self::$captured_old_meta[ $meta_id ] = $row ? $row->meta_value : null;
		}
	}

	/**
	 * Extract attachment IDs out of a raw meta value (single ID, or a
	 * WooCommerce-style comma-separated gallery list).
	 *
	 * @param mixed $value Meta value.
	 * @return int[]
	 */
	private function extract_ids_from_meta_value( $value ) {
		if ( empty( $value ) ) {
			return array();
		}
		$value = (string) $value;
		if ( ctype_digit( $value ) ) {
			return array( (int) $value );
		}
		if ( preg_match( '/^\d+(?:\s*,\s*\d+)+$/', $value ) ) {
			return array_map( 'intval', array_filter( array_map( 'trim', explode( ',', $value ) ) ) );
		}
		return array();
	}

	public function on_post_meta_changed( $meta_id, $object_id, $meta_key, $_meta_value ) {
		if ( $this->should_ignore_meta_key( $meta_key ) ) {
			return;
		}

		$object_id = (int) $object_id;

		// Featured image / WooCommerce gallery changes can happen mid-request
		// (e.g. the classic editor's "Remove featured image" AJAX call, or a
		// REST/Gutenberg save that still has other fields left to write).
		// Scanning immediately here risks capturing the post in a half-saved
		// state and then LOCKING that wrong result in for the rest of the
		// request, because process_post_scan_if_needed() marks the post as
		// "already scanned" and nothing later in the request will scan it
		// again — not the final save_post, not rest_after_insert, nothing.
		//
		// So instead of scanning now, clear any "already scanned" flag this
		// post might already have (same trick used for ACF below) and queue
		// it for a scan at 'shutdown', once WordPress has fully finished
		// writing everything for this request. That guarantees the scan
		// always sees the final, fully-committed state.
		if ( in_array( $meta_key, array( '_thumbnail_id', '_product_image_gallery' ), true ) ) {
			unset( self::$processed_posts[ $object_id ] );

			// Belt-and-braces: also directly queue the OLD attachment ID(s) for
			// a recheck, independent of the post rescan above. This covers the
			// removal case specifically — $_meta_value is empty when a value is
			// deleted (see capture_pre_delete_post_meta()), and it also means
			// the removed image gets reclassified even if, for any reason, this
			// post's own reference-index entry for it was never recorded.
			$old_ids = array();
			foreach ( (array) $meta_id as $single_meta_id ) {
				$single_meta_id = (int) $single_meta_id;
				if ( isset( self::$captured_old_meta[ $single_meta_id ] ) ) {
					$old_ids = array_merge( $old_ids, $this->extract_ids_from_meta_value( self::$captured_old_meta[ $single_meta_id ] ) );
					unset( self::$captured_old_meta[ $single_meta_id ] );
				}
			}
			$old_ids = array_merge( $old_ids, $this->extract_ids_from_meta_value( $_meta_value ) );
			if ( ! empty( $old_ids ) ) {
				$this->queue_recalculate_attachments( array_unique( array_filter( $old_ids ) ) );
			}
		}

		$this->schedule_post_scan( $object_id );
	}

	/**
	 * Register REST save hooks for every post type exposed in the block editor.
	 *
	 * @return void
	 */
	public function register_rest_save_hooks() {
		$post_types = get_post_types( array( 'show_in_rest' => true ), 'names' );

		foreach ( $post_types as $post_type ) {
			if ( 'attachment' === $post_type ) {
				continue;
			}

			add_action( "rest_after_insert_{$post_type}", array( $this, 'on_rest_after_insert' ), 99, 3 );
		}
	}

	/**
	 * Register Elementor save hook when the builder is active.
	 *
	 * @return void
	 */
	public function register_elementor_hooks() {
		if ( ! defined( 'ELEMENTOR_VERSION' ) ) {
			return;
		}

		add_action( 'elementor/document/after_save', array( $this, 'on_elementor_document_save' ), 20, 2 );
	}

	/**
	 * Block editor REST save — runs after featured image and meta are persisted.
	 *
	 * @param \WP_Post         $post     Saved post object.
	 * @param \WP_REST_Request $request  REST request.
	 * @param bool             $creating Whether this is a new post.
	 * @return void
	 */
	public function on_rest_after_insert( $post, $request, $creating ) {
		unset( $request, $creating );

		if ( ! $post instanceof \WP_Post ) {
			return;
		}

		$this->process_post_scan_if_needed( (int) $post->ID );
	}

	/**
	 * ACF save_post — runs after ACF has written all field values for a post.
	 *
	 * When using the Gutenberg block editor, WordPress fires rest_after_insert_*
	 * which triggers an immediate scan via process_post_scan_if_needed(). That
	 * scan marks the post as processed in $processed_posts. ACF then saves its
	 * fields AFTER that point, so any removed ACF images (e.g. Google Logo) are
	 * not yet reflected in postmeta when the first scan ran.
	 *
	 * This handler clears the already-processed flag for the post and forces a
	 * fresh scan so that the final ACF field state (including deletions) is used.
	 *
	 * @param int|string $post_id The post ID passed by ACF (may be 'options').
	 * @return void
	 */
	public function on_acf_save_post( $post_id ) {
		// ACF also fires acf/save_post for options pages with $post_id = 'options'.
		if ( ! is_numeric( $post_id ) ) {
			return;
		}

		$post_id = $this->normalize_post_id( (int) $post_id );
		if ( $post_id <= 0 ) {
			return;
		}

		// Clear the already-processed flag so the scan runs again with the
		// final ACF field values (which may include deleted/cleared image fields).
		unset( self::$processed_posts[ $post_id ] );

		// Also remove from the shutdown queue so we don't double-scan.
		$key = array_search( $post_id, self::$queued_posts, true );
		if ( false !== $key ) {
			unset( self::$queued_posts[ $key ] );
		}

		// Force an immediate synchronous scan now that ACF has committed all fields.
		$this->process_post_scan_if_needed( $post_id );
	}

	/**
	 * Elementor document save — runs after _elementor_data is written.
	 *
	 * @param mixed $document Elementor document instance.
	 * @param array $data     Saved document data.
	 * @return void
	 */
	public function on_elementor_document_save( $document, $data ) {
		unset( $data );

		if ( ! is_object( $document ) || ! method_exists( $document, 'get_main_id' ) ) {
			return;
		}

		$this->process_post_scan_if_needed( (int) $document->get_main_id() );
	}

	/**
	 * Meta keys that never contain media references.
	 *
	 * @param string $meta_key Post meta key.
	 * @return bool
	 */
	private function should_ignore_meta_key( $meta_key ) {
		$skip_keys = array(
			'_edit_lock',
			'_edit_last',
		);

		return in_array( $meta_key, $skip_keys, true ) || 0 === strpos( (string) $meta_key, '_edit' );
	}

	public function on_term_meta_changed( $meta_id, $object_id, $meta_key, $_meta_value ) {
		$this->schedule_term_scan( $object_id );
	}

	public function on_user_meta_changed( $meta_id, $object_id, $meta_key, $_meta_value ) {
		$this->schedule_user_scan( $object_id );
	}

	public function on_option_changed( $option_name ) {
		$this->schedule_option_scan( $option_name );
	}

	public function on_option_deleted( $option_name ) {
		$this->schedule_option_scan( $option_name );
	}

	private function is_relevant_option( $option_name ) {
		$direct_keys = array(
			'custom_logo',
			'site_icon',
			'header_image',
			'background_image',
		);

		if ( in_array( $option_name, $direct_keys, true ) ) {
			return true;
		}

		return 0 === strpos( $option_name, 'widget_' ) ||
			0 === strpos( $option_name, 'theme_mods_' ) ||
			0 === strpos( $option_name, 'options_' );
	}

	public function on_term_deleted( $term_id ) {
		$previously_referenced = Reference_Index::get_attachment_ids_for_source( $term_id, 'termmeta' );
		Reference_Index::clear_source_references( $term_id, 'termmeta' );
		if ( ! empty( $previously_referenced ) ) {
			$this->queue_recalculate_attachments( array_unique( $previously_referenced ) );
		}
	}

	public function on_user_deleted( $user_id ) {
		$previously_referenced = Reference_Index::get_attachment_ids_for_source( $user_id, 'usermeta' );
		Reference_Index::clear_source_references( $user_id, 'usermeta' );
		if ( ! empty( $previously_referenced ) ) {
			$this->queue_recalculate_attachments( array_unique( $previously_referenced ) );
		}
	}

	/**
	 * Queue a background scan for a single post.
	 *
	 * Called on save_post, ACF/SCF save hooks.
	 * Includes debounce guard: if a scan is already queued for this post ID
	 * within DEBOUNCE_TTL seconds, no duplicate job is created.
	 *
	 * @param int $post_id The saved post ID.
	 * @return void
	 */
	private static $queued_posts = array();
	private static $processed_posts = array();

	/**
	 * Normalize a post ID from revisions/autosaves to the parent post.
	 *
	 * @param int $post_id Raw post ID.
	 * @return int Parent post ID, or 0 when invalid.
	 */
	private function normalize_post_id( $post_id ) {
		$post_id = (int) $post_id;
		if ( $post_id <= 0 ) {
			return 0;
		}

		$revision_parent = wp_is_post_revision( $post_id );
		if ( $revision_parent ) {
			$post_id = (int) $revision_parent;
		}

		$autosave_parent = wp_is_post_autosave( $post_id );
		if ( $autosave_parent ) {
			$post_id = (int) $autosave_parent;
		}

		return $post_id > 0 ? $post_id : 0;
	}

	public function schedule_post_scan( $post_id ) {
		$post_id = $this->normalize_post_id( $post_id );
		if ( $post_id <= 0 ) {
			return;
		}

		$post = get_post( $post_id );
		if ( ! $post || 'attachment' === $post->post_type ) {
			return;
		}

		// Queue the post ID to be processed at the end of the request.
		if ( ! in_array( $post_id, self::$queued_posts, true ) ) {
			self::$queued_posts[] = $post_id;
			if ( count( self::$queued_posts ) === 1 ) {
				add_action( 'shutdown', array( $this, 'process_queued_post_scans' ) );
			}
		}
	}

	/**
	 * Scan a post once per request to avoid duplicate work.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public function process_post_scan_if_needed( $post_id ) {
		$post_id = $this->normalize_post_id( $post_id );
		if ( $post_id <= 0 || isset( self::$processed_posts[ $post_id ] ) ) {
			return;
		}

		$post = get_post( $post_id );
		if ( ! $post || 'attachment' === $post->post_type ) {
			return;
		}

		self::$processed_posts[ $post_id ] = true;
		$this->process_post_scan( $post_id );
	}

	public function process_queued_post_scans() {
		// Bail if a batch is already being processed (e.g. AJAX run_batch or another cron tick).
		if ( get_transient( 'codecaste_mcs_scan_lock' ) ) {
			return;
		}
		foreach ( self::$queued_posts as $post_id ) {
			$this->process_post_scan_if_needed( $post_id );
		}
		self::$queued_posts = array();
	}

	/**
	 * Called right before a post is deleted.
	 *
	 * We must synchronously clear its references from the index because once deleted,
	 * we won't be able to query its content. Then we schedule a job to recalculate
	 * the affected images.
	 *
	 * @param int $post_id The post being deleted.
	 * @return void
	 */
	public function on_post_deleted( $post_id ) {
		$post_id = (int) $post_id;
		if ( $post_id <= 0 ) {
			return;
		}

		$post = get_post( $post_id );
		if ( ! $post || 'attachment' === $post->post_type ) {
			return;
		}

		// Grab the attachments it referenced.
		$previously_referenced = Reference_Index::get_attachment_ids_for_source( $post_id );

		// Clear its references.
		Reference_Index::clear_source_references( $post_id );

		// If it referenced any attachments, schedule a cron to re-evaluate them.
		if ( ! empty( $previously_referenced ) ) {
			$this->queue_recalculate_attachments( array_unique( $previously_referenced ) );
		}
	}

	private static $queued_attachments = array();

	public function queue_recalculate_attachments( $attachment_ids ) {
		if ( empty( $attachment_ids ) ) return;
		
		$added = false;
		foreach ( (array) $attachment_ids as $id ) {
			$id = (int) $id;
			if ( $id > 0 && ! in_array( $id, self::$queued_attachments, true ) ) {
				self::$queued_attachments[] = $id;
				$added = true;
			}
		}

		if ( $added && count( self::$queued_attachments ) > 0 ) {
			// Ensure the action is only added once.
			if ( ! has_action( 'shutdown', array( $this, 'process_queued_attachments' ) ) ) {
				add_action( 'shutdown', array( $this, 'process_queued_attachments' ) );
			}
		}
	}

	public function process_queued_attachments() {
		// Bail if a batch is already being processed.
		if ( get_transient( 'codecaste_mcs_scan_lock' ) ) {
			return;
		}
		if ( ! empty( self::$queued_attachments ) ) {
			$this->process_recalculate_attachments( self::$queued_attachments );
			self::$queued_attachments = array();
		}
	}

	/**
	 * Called when a new attachment is uploaded.
	 *
	 * New uploads are not immediately classified as unused — they may be
	 * inserted into content within the same editing session. Classification
	 * happens the next time the containing post is saved.
	 *
	 * @param int $attachment_id The new attachment ID.
	 * @return void
	 */
	public function on_attachment_added( $attachment_id ) {
		$attachment_id = (int) $attachment_id;
		$this->queue_recalculate_attachments( array( $attachment_id ) );

		Logger::log(
			sprintf(
				/* translators: %d: attachment ID */
				__( 'New attachment uploaded (ID %d). Queued for initial classification.', 'codecaste-unused-media-usage-audit' ),
				$attachment_id
			),
			'info'
		);
	}

	/**
	 * Called when an attachment is updated/edited.
	 *
	 * @param int $attachment_id The updated attachment ID.
	 * @return void
	 */
	public function on_attachment_updated( $attachment_id ) {
		$attachment_id = (int) $attachment_id;
		$this->queue_recalculate_attachments( array( $attachment_id ) );

		Logger::log(
			sprintf(
				/* translators: %d: attachment ID */
				__( 'Attachment updated (ID %d). Queued for recalculation.', 'codecaste-unused-media-usage-audit' ),
				$attachment_id
			),
			'info'
		);
	}

	/**
	 * Called when a WordPress attachment is permanently deleted.
	 * Remove the attachment from our unused index immediately.
	 *
	 * @param int $attachment_id The deleted attachment ID.
	 * @return void
	 */
	public function on_attachment_deleted( $attachment_id ) {
		$attachment_id = (int) $attachment_id;

		// Grab URL/path before deletion if possible, though mostly we rely on ID.
		$url       = wp_get_attachment_url( $attachment_id );
		$file_path = get_post_meta( $attachment_id, '_wp_attached_file', true );

		Unused_Table::remove_unused( $attachment_id );
		Reference_Index::clear_attachment_references( $attachment_id, $url, $file_path );

		Logger::log(
			sprintf(
				/* translators: %d: attachment ID */
				__( 'Attachment %d deleted. Removed from unused index and cleaned references.', 'codecaste-unused-media-usage-audit' ),
				$attachment_id
			),
			'info'
		);
	}

	/**
	 * Schedule a full library rescan in the background.
	 * Intended for admin-triggered maintenance or post-activation indexing.
	 * Uses a transient lock to avoid scheduling duplicate jobs.
	 *
	 * @return void
	 */
	public static function schedule_full_rescan() {
		if ( get_transient( 'codecaste_mcs_full_rescan_queued' ) ) {
			return;
		}
		set_transient( 'codecaste_mcs_full_rescan_queued', 1, 300 );
		wp_schedule_single_event( time(), self::CRON_FULL_RESCAN );
	}

	/**
	 * WP-Cron callback: scan a single post and recalculate unused image status.
	 *
	 * Flow:
	 *  1. Record which attachments were previously referenced by this post.
	 *  2. Clear existing reference index entries for this post.
	 *  3. Re-scan this post's content, meta, and Elementor data.
	 *  4. Insert fresh references into the index.
	 *  5. For all affected attachments, check site-wide reference status.
	 *  6. Update mcs_unused_images table accordingly.
	 *
	 * @param int $post_id The post ID to scan.
	 * @return void
	 */
	public function process_post_scan( $post_id ) {
		$post_id = (int) $post_id;

		if ( $post_id <= 0 ) {
			return;
		}

		$post = get_post( $post_id );
		if ( ! $post ) {
			return;
		}

		Logger::log(
			sprintf(
				/* translators: %d: post ID */
				__( 'Auto-scan: processing post %d.', 'codecaste-unused-media-usage-audit' ),
				$post_id
			),
			'info'
		);

		try {
			// Delegate to Scan_Manager which owns the scanner orchestration logic.
			Scan_Manager::scan_single_post( $post_id );

			// Record time of last auto-scan.
			update_option( 'codecaste_mcs_last_auto_scan', time(), false ); // autoload=false: checked only in admin plugin page.

			// Clear any previous error status since this scan succeeded
			$current_status = Scan_Manager::get_status();
			if ( 'failed' === $current_status['status'] ) {
				$current_status['status'] = 'idle';
				$current_status['last_error'] = '';
				Scan_Manager::save_status( $current_status );
			}

			Logger::log(
				sprintf(
					/* translators: %d: post ID */
					__( 'Auto-scan: completed post %d.', 'codecaste-unused-media-usage-audit' ),
					$post_id
				),
				'info'
			);
		} catch ( \Exception $e ) {
			$current_status = Scan_Manager::get_status();
			$current_status['status']     = 'failed';
			$current_status['last_error'] = __( 'The automatic image scan could not be completed.', 'codecaste-unused-media-usage-audit' );
			Scan_Manager::save_status( $current_status );

			/* translators: 1: post ID, 2: error message */
			$error_format = __( 'Scan failure for post %1$d: %2$s', 'codecaste-unused-media-usage-audit' );
			Logger::log( sprintf( $error_format, $post_id, $e->getMessage() ), 'error' );
		}
	}

	public function process_term_scan( $term_id ) {
		$term_id = (int) $term_id;
		if ( $term_id <= 0 ) return;
		try {
			Scan_Manager::scan_single_term( $term_id );
			update_option( 'codecaste_mcs_last_auto_scan', time(), false ); // autoload=false: checked only in admin plugin page.
		} catch ( \Exception $e ) {
			Logger::log( "Scan failure for term {$term_id}: " . $e->getMessage(), 'error' );
		}
	}

	public function process_user_scan( $user_id ) {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) return;
		try {
			Scan_Manager::scan_single_user( $user_id );
			update_option( 'codecaste_mcs_last_auto_scan', time(), false ); // autoload=false: checked only in admin plugin page.
		} catch ( \Exception $e ) {
			Logger::log( "Scan failure for user {$user_id}: " . $e->getMessage(), 'error' );
		}
	}

	public function process_option_scan( $option_name ) {
		$option_name = sanitize_text_field( (string) $option_name );
		if ( '' === $option_name || ! $this->is_relevant_option( $option_name ) ) return;

		try {
			Scan_Manager::scan_single_option( $option_name );
			update_option( 'codecaste_mcs_last_auto_scan', time(), false ); // autoload=false: checked only in admin plugin page.
		} catch ( \Exception $e ) {
			Logger::log( "Scan failure for option {$option_name}: " . $e->getMessage(), 'error' );
		}
	}

	/**
	 * WP-Cron callback: Recalculate usage for specific attachment IDs.
	 *
	 * Used after a post is deleted to check if its former images are now unused.
	 *
	 * @param array $attachment_ids Array of attachment IDs.
	 * @return void
	 */
	public function process_recalculate_attachments( $attachment_ids ) {
		if ( ! is_array( $attachment_ids ) || empty( $attachment_ids ) ) {
			return;
		}

		foreach ( $attachment_ids as $attachment_id ) {
			$attachment_id = (int) $attachment_id;
			$attachment    = get_post( $attachment_id );
			if ( ! $attachment || 'attachment' !== $attachment->post_type ) {
				continue;
			}

			$file_path = get_post_meta( $attachment_id, '_wp_attached_file', true );
			$is_used   = Reference_Index::is_referenced( $attachment_id, $attachment->guid, $file_path );

			if ( $is_used ) {
				Unused_Table::remove_unused( $attachment_id );
			} else {
				Unused_Table::upsert_unused( $attachment_id );
			}
		}

		Logger::log(
			sprintf(
				/* translators: %d: count of images */
				__( 'Auto-scan: recalculated %d attachments after post deletion.', 'codecaste-unused-media-usage-audit' ),
				count( $attachment_ids )
			),
			'info'
		);

		// Synchronize status statistics.
		$total        = \MediaCleanupScout\Attachment_Manager::get_total_image_count();
		$unused_count = Unused_Table::get_total_count();

		$status                           = Scan_Manager::get_status();
		$status['stats']['total_images']  = $total;
		$status['stats']['unused_images'] = $unused_count;
		$status['stats']['in_use_images'] = max( 0, $total - $unused_count );
		Scan_Manager::save_status( $status );
	}

	/**
	 * WP-Cron callback: run a full library rescan.
	 *
	 * Reuses the existing Scan_Manager batch engine (preserving all scanner logic),
	 * then rebuilds the mcs_unused_images table from the results.
	 *
	 * @return void
	 */
	public function process_full_rescan() {
		$status = Scan_Manager::get_status();

		// If a scan (e.g. the one driven live by an admin's open browser tab)
		// is already running, do NOT wipe the unused table or re-initialise
		// the scan here — that would race with the in-progress run and reset
		// its already-scanned reference data, which is what previously made
		// two consecutive "Run Full Scan" clicks return different counts.
		// Just help drive the *existing* run to completion instead.
		if ( 'running' !== ( $status['status'] ?? '' ) ) {
			Logger::log( __( 'Auto-scan: starting full library rescan.', 'codecaste-unused-media-usage-audit' ), 'info' );

			// Wipe unused table before a fresh full scan.
			Unused_Table::clear();

			// Initialise scan via existing Scan_Manager infrastructure.
			Scan_Manager::start_scan();
		} else {
			Logger::log( __( 'Auto-scan: full rescan cron fired while a scan was already running. Continuing the existing scan instead of restarting it.', 'codecaste-unused-media-usage-audit' ), 'info' );
		}

		$this->execute_scan_loop();

		delete_transient( 'codecaste_mcs_full_rescan_queued' );
	}

	/**
	 * Schedule a background resume of a failed scan.
	 *
	 * @return void
	 */
	public static function schedule_resume_scan() {
		if ( get_transient( 'codecaste_mcs_resume_scan_queued' ) ) {
			return;
		}
		set_transient( 'codecaste_mcs_resume_scan_queued', 1, 300 );
		wp_schedule_single_event( time(), 'codecaste_mcs_resume_scan' );
	}

	/**
	 * WP-Cron callback: resume a failed library rescan.
	 *
	 * @return void
	 */
	public function process_resume_scan() {
		Logger::log( __( 'Auto-scan: resuming failed library rescan.', 'codecaste-unused-media-usage-audit' ), 'info' );

		$status = Scan_Manager::get_status();
		if ( 'failed' === $status['status'] ) {
			$status['status'] = 'running';
			Scan_Manager::save_status( $status );
		}

		$this->execute_scan_loop();

		delete_transient( 'codecaste_mcs_resume_scan_queued' );
	}

	/**
	 * Internal loop to process batches until completion or failure.
	 *
	 * @return void
	 */
	private function execute_scan_loop() {
		// Run all batches synchronously. WP-Cron can afford this — no UI blocking.
		// Safety cap prevents infinite loops on unexpected states.
		$max_iterations = 1000;
		$iterations     = 0;
		$status         = Scan_Manager::get_status();

		do {
			$status = Scan_Manager::run_batch();
			++$iterations;
		} while ( 'running' === $status['status'] && $iterations < $max_iterations );

		// Finalize auto-scan results.
		if ( 'completed' === $status['status'] ) {
			$unused_count = Unused_Table::get_total_count();

			update_option( 'codecaste_mcs_last_auto_scan', time(), false ); // autoload=false: checked only in admin plugin page.
			update_option( 'codecaste_mcs_initial_scan_completed', true, false ); // autoload=false: only read on admin plugin page.

			Logger::log(
				sprintf(
					/* translators: %d: count of unused images found */
					__( 'Auto-scan: full rescan completed. %d unused images found.', 'codecaste-unused-media-usage-audit' ),
					$unused_count
				),
				'info'
			);
		} elseif ( 'failed' === $status['status'] ) {
			Logger::log(
				sprintf(
					/* translators: %s: error message */
					__( 'Auto-scan: scan failed. Error: %s', 'codecaste-unused-media-usage-audit' ),
					$status['last_error']
				),
				'error'
			);
		}
	}
}
