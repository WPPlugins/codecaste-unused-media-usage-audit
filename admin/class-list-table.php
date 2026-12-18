<?php
/**
 * Custom WordPress List Table for Unused Images.
 *
 * @package MediaCleanupScout
 */

namespace MediaCleanupScout\Admin;

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Class List_Table
 *
 * Renders the unused images list using native WP_List_Table capabilities.
 * Clicking a thumbnail or image title opens the WordPress Media attachment
 * edit page in the SAME browser tab (not a new tab).
 */
class List_Table extends \WP_List_Table {

	/**
	 * List_Table constructor.
	 */
	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'unused_image',
				'plural'   => 'unused_images',
				'ajax'     => false,
			)
		);
	}

	/**
	 * Define columns for the table.
	 *
	 * @return array
	 */
	public function get_columns() {
		return array(
			'cb'         => '<input type="checkbox" />',
			'title'      => esc_html__( 'File', 'codecaste-unused-media-usage-audit' ),
			'location'   => esc_html__( 'Location', 'codecaste-unused-media-usage-audit' ),
			'mime_type'  => esc_html__( 'Type', 'codecaste-unused-media-usage-audit' ),
			'dimensions' => esc_html__( 'Dimensions', 'codecaste-unused-media-usage-audit' ),
			'size'       => esc_html__( 'File Size', 'codecaste-unused-media-usage-audit' ),
			'date'       => esc_html__( 'Upload Date', 'codecaste-unused-media-usage-audit' ),
			'actions'    => esc_html__( 'Action', 'codecaste-unused-media-usage-audit' ),
		);
	}

	/**
	 * Define columns that can be sorted.
	 *
	 * @return array
	 */
	protected function get_sortable_columns() {
		return array(
			'date' => array( 'date', false ),
		);
	}

	/**
	 * Define the primary column for responsive views.
	 * This triggers the native WordPress mobile toggle UI.
	 *
	 * @return string
	 */
	protected function get_primary_column_name() {
		return 'title';
	}

	/**
	 * Column: Checkbox
	 *
	 * @param array $item The item data.
	 * @return string HTML checkbox.
	 */
	protected function column_cb( $item ) {
		return sprintf(
			'<input type="checkbox" name="attachments[]" value="%d" />',
			(int) $item['id']
		);
	}

	/**
	 * Column: Title (Filename + Thumbnail + Action links)
	 *
	 * Matches native WordPress Media Library layout.
	 *
	 * @param array $item The item data.
	 * @return string HTML content.
	 */
	protected function column_title( $item ) {
		$attachment_id = (int) $item['id'];
		$edit_url      = admin_url( 'upload.php?item=' . $attachment_id );

		$mime_type = $item['mime_type'] ?? '';
		$file_type = self::get_file_type_group( $mime_type );

		if ( 'IMAGE' === $file_type && ! empty( $item['thumb'] ) ) {
			$img = sprintf(
				'<img src="%s" alt="%s" class="uic-table-thumb" style="max-width:60px; max-height:60px; object-fit: cover;" />',
				esc_url( $item['thumb'] ),
				esc_attr( $item['title'] ?? $item['filename'] )
			);
		} else {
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
			$img = sprintf(
				'<div class="uic-file-placeholder uic-placeholder-%s" style="width:60px; height:60px; display:flex; flex-direction:column; align-items:center; justify-content:center; background:#f0f0f1; border:1px solid #dcdcde; border-radius:4px; color:#50575e; float:left; margin-right:10px;">
					<span class="dashicons %s" style="font-size:24px; width:24px; height:24px; margin-bottom:2px; display:inline-block; line-height:1;"></span>
					<span style="font-size:9px; font-weight:bold; letter-spacing:0.5px; line-height:1;">%s</span>
				</div>',
				strtolower( $file_type ),
				$icon_class,
				esc_html( $file_type )
			);
		}

		if ( 'IMAGE' === $file_type && ! empty( $item['thumb'] ) ) {
			$media_icon = sprintf( '<span class="media-icon image-icon" style="float:left; margin-right:10px;">%s</span>', $img );
		} else {
			$media_icon = $img;
		}
		return sprintf(
			'<div class="uic-file-cell"><strong class="uic-file-thumb">%3$s</strong><p class="filename" style="margin:4px 0 0;"><span class="uic-meta-id">ID: %2$d</span><br><a href="%1$s" class="uic-open-media" data-id="%2$d">%4$s</a></p></div>',
			esc_url( $edit_url ),
			$attachment_id,
			$media_icon,
			esc_html( $item['filename'] )
		);
	}

	/**
	 * Column: Location (where this image is used or sourced from).
	 *
	 * @param array $item The item data.
	 * @return string HTML location link or label.
	 */
	protected function column_location( $item ) {
		$attachment_id = (int) $item['id'];
		return \MediaCleanupScout\Utils::get_image_location_html( $attachment_id );
	}

	/**
	 * Column: MIME Type
	 *
	 * @param array $item The item data.
	 * @return string HTML badge.
	 */
	protected function column_mime_type( $item ) {
		$mime = ! empty( $item['mime_type'] ) ? $item['mime_type'] : '';
		// Show only the subtype (e.g. "jpeg" from "image/jpeg").
		$parts = explode( '/', $mime );
		$label = ! empty( $parts[1] ) ? strtoupper( $parts[1] ) : strtoupper( $mime );

		return sprintf(
			'<span class="uic-mime-badge">%s</span>',
			esc_html( $label )
		);
	}

	/**
	 * Column: Dimensions
	 *
	 * @param array $item The item data.
	 * @return string
	 */
	protected function column_dimensions( $item ) {
		return esc_html( $item['dimensions'] );
	}

	/**
	 * Column: Size
	 *
	 * @param array $item The item data.
	 * @return string
	 */
	protected function column_size( $item ) {
		return esc_html( $item['size'] );
	}

	/**
	 * Column: Date
	 *
	 * @param array $item The item data.
	 * @return string
	 */
	protected function column_date( $item ) {
		return esc_html( $item['date'] );
	}

	/**
	 * Column: Action (Delete button).
	 *
	 * @param array $item The item data.
	 * @return string HTML action button.
	 */
	protected function column_actions( $item ) {
		$attachment_id = (int) $item['id'];
		$delete_nonce  = wp_create_nonce( 'codecaste_mcs_delete_image_' . $attachment_id );

		return sprintf(
			'<button type="button" class="button uic-delete-btn uic-delete-single" data-id="%d" data-nonce="%s" title="%s"><span class="dashicons dashicons-trash" aria-hidden="true"></span><span>%s</span></button>',
			$attachment_id,
			esc_attr( $delete_nonce ),
			esc_attr__( 'Delete Permanently', 'codecaste-unused-media-usage-audit' ),
			esc_html__( 'Delete', 'codecaste-unused-media-usage-audit' )
		);
	}

	/**
	 * Define bulk actions.
	 *
	 * @return array
	 */
	protected function get_bulk_actions() {
		return array(
			'bulk_delete' => esc_html__( 'Delete Permanently', 'codecaste-unused-media-usage-audit' ),
		);
	}

	/**
	 * Build a clear, context-aware empty state message for list and grid views.
	 *
	 * @return string Escaped plain text message.
	 */
	public static function get_no_items_message() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$search = isset( $_REQUEST['s'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['s'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$month = isset( $_REQUEST['m'] ) ? (int) $_REQUEST['m'] : 0;

		if ( '' !== $search ) {
			global $wpdb;
			$like = '%' . $wpdb->esc_like( $search ) . '%';
			$stem = pathinfo( $search, PATHINFO_FILENAME );
			$stem_like = ( '' !== $stem && $stem !== $search ) ? '%' . $wpdb->esc_like( $stem ) . '%' : $like;

			// Check if the searched media exists in the Media Library (which means it is in use).
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$in_use_match = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT p.ID
					FROM {$wpdb->posts} p
					LEFT JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = '_wp_attached_file'
					WHERE p.post_type = 'attachment'
					AND (p.post_title LIKE %s OR p.post_name LIKE %s OR p.post_mime_type LIKE %s OR p.guid LIKE %s OR pm.meta_value LIKE %s OR p.post_title LIKE %s OR pm.meta_value LIKE %s OR p.ID = %d)
					LIMIT 1",
					$like,
					$like,
					$like,
					$like,
					$like,
					$stem_like,
					$stem_like,
					(int) $search
				)
			);

			if ( $in_use_match ) {
				return __( 'This image is currently being used on your website, so it cannot be marked as unused media.', 'codecaste-unused-media-usage-audit' );
			}

			return sprintf(
				/* translators: %s: search query */
				__( 'No unused media matched "%s".', 'codecaste-unused-media-usage-audit' ),
				$search
			);
		}

		if ( $month > 0 ) {
			return __( 'No unused media found for the selected date.', 'codecaste-unused-media-usage-audit' );
		}

		return __( 'No unused media found. Your media library is clean!', 'codecaste-unused-media-usage-audit' );
	}

	/**
	 * Displayed when there are no items in the table.
	 */
	public function no_items() {
		echo esc_html( self::get_no_items_message() );
	}

	/**
	 * Extra controls to be displayed between bulk actions and pagination.
	 *
	 * @param string $which "top" or "bottom".
	 */
	protected function extra_tablenav( $which ) {
		if ( 'top' === $which ) {
			echo '<div class="alignleft actions">';
			$this->months_dropdown( 'attachment' );
			submit_button( esc_html__( 'Filter', 'codecaste-unused-media-usage-audit' ), '', 'filter_action', false, array( 'id' => 'post-query-submit' ) );
			echo '</div>';
		}
	}

	/**
	 * Publicly expose the native months dropdown so it can be used in the Grid View.
	 */
	public function display_months_dropdown() {
		$this->months_dropdown( 'attachment' );
	}

	/**
	 * Group MIME types into user-friendly file type groups.
	 *
	 * @param string $mime_type MIME type string.
	 * @return string File type group name.
	 */
	public static function get_file_type_group( $mime_type ) {
		if ( empty( $mime_type ) ) {
			return 'FILE';
		}
		if ( strpos( $mime_type, 'image/' ) === 0 ) {
			return 'IMAGE';
		}
		if ( strpos( $mime_type, 'video/' ) === 0 ) {
			return 'VIDEO';
		}
		if ( strpos( $mime_type, 'audio/' ) === 0 ) {
			return 'AUDIO';
		}
		if ( 'application/pdf' === $mime_type ) {
			return 'PDF';
		}
		$zip_mimes = array(
			'application/zip',
			'application/x-zip-compressed',
			'application/x-tar',
			'application/x-rar-compressed',
			'application/x-7z-compressed',
			'application/x-gzip',
		);
		if ( in_array( $mime_type, $zip_mimes, true ) || strpos( $mime_type, 'zip' ) !== false || strpos( $mime_type, 'rar' ) !== false || strpos( $mime_type, 'tar' ) !== false || strpos( $mime_type, '7z' ) !== false ) {
			return 'ZIP';
		}
		$doc_mimes = array(
			'application/msword',
			'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
			'application/vnd.ms-excel',
			'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
			'application/vnd.ms-powerpoint',
			'application/vnd.openxmlformats-officedocument.presentationml.presentation',
			'application/vnd.oasis.opendocument.text',
			'application/vnd.oasis.opendocument.spreadsheet',
		);
		if ( in_array( $mime_type, $doc_mimes, true ) || strpos( $mime_type, 'text/' ) === 0 ) {
			return 'DOC';
		}
		return 'FILE';
	}

	/**
	 * Meta key used to remember the per-page choice for each user.
	 */
	const PER_PAGE_META_KEY = 'codecaste_mcs_per_page';

	/**
	 * Allowed "items per page" choices.
	 *
	 * @return int[]
	 */
	public static function get_per_page_options() {
		$options = array( 10, 20, 35, 50, 100, 200 );
		/**
		 * Filter the per-page choices shown in the dashboard.
		 *
		 * @param int[] $options Allowed values.
		 */
		$options = apply_filters( 'codecaste_mcs_per_page_options', $options );
		return array_values( array_unique( array_filter( array_map( 'absint', (array) $options ) ) ) );
	}

	/**
	 * Resolve the items-per-page value.
	 *
	 * Priority: explicit request value (saved for the user) > saved user value >
	 * default (20 for list view, 35 for grid view).
	 *
	 * @param string $mode View mode ('list' or 'grid').
	 * @return int
	 */
	public static function get_per_page( $mode = 'list' ) {
		$allowed = self::get_per_page_options();
		$user_id = get_current_user_id();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_REQUEST['per_page'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$requested = absint( wp_unslash( $_REQUEST['per_page'] ) );
			if ( in_array( $requested, $allowed, true ) ) {
				if ( $user_id && (int) get_user_meta( $user_id, self::PER_PAGE_META_KEY, true ) !== $requested ) {
					update_user_meta( $user_id, self::PER_PAGE_META_KEY, $requested );
				}
				return $requested;
			}
		}

		if ( $user_id ) {
			$saved = (int) get_user_meta( $user_id, self::PER_PAGE_META_KEY, true );
			if ( $saved > 0 && in_array( $saved, $allowed, true ) ) {
				return $saved;
			}
		}

		// Grid view shows 7 columns on standard screens. 5 rows * 7 columns = 35 items.
		return ( 'grid' === $mode ) ? 35 : 20;
	}

	/**
	 * Prepare the items for the table.
	 */
	public function prepare_items() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$mode = isset( $_REQUEST['mode'] ) ? sanitize_key( wp_unslash( $_REQUEST['mode'] ) ) : 'list';

		$per_page = max( 1, self::get_per_page( $mode ) );

		$columns  = $this->get_columns();
		$hidden   = array();
		$sortable = $this->get_sortable_columns();

		$this->_column_headers = array( $columns, $hidden, $sortable );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$orderby = isset( $_GET['orderby'] ) ? sanitize_text_field( wp_unslash( $_GET['orderby'] ) ) : 'date';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$order   = isset( $_GET['order'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_GET['order'] ) ) ) : 'DESC';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$m       = isset( $_REQUEST['m'] ) ? (int) $_REQUEST['m'] : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$search  = isset( $_REQUEST['s'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['s'] ) ) : '';

		$total_items = \MediaCleanupScout\Attachment_Manager::get_total_unused_count( $m, $search );
		$total_pages = (int) ceil( $total_items / $per_page );

		$this->set_pagination_args(
			array(
				'total_items' => $total_items,
				'per_page'    => $per_page,
				'total_pages' => $total_pages,
			)
		);

		// get_pagenum() clamps to total_pages once the args above are set, so
		// deleting the last item of the last page lands on the new last page.
		$current_page = $this->get_pagenum();
		$offset       = ( $current_page - 1 ) * $per_page;

		$this->items = \MediaCleanupScout\Attachment_Manager::get_unused_attachments( $per_page, $offset, $orderby, $order, $m, $search );
	}
}
