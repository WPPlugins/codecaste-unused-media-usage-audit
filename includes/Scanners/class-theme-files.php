<?php
/**
 * Theme Files Scanner.
 *
 * @package MediaCleanupScout
 */

namespace MediaCleanupScout\Scanners;

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Theme_Files
 *
 * Scans active theme directory for hardcoded image/attachment references and indexes static theme image assets.
 */
class Theme_Files implements Interface_Scanner {

	/**
	 * Scan theme files for media references and index static theme image assets.
	 *
	 * @param mixed $data Unused here.
	 * @return array Extracted references.
	 */
	public function scan( $data = null ) {
		$references = array();

		// First, discover and auto-register any unindexed static image assets inside active theme directories.
		self::index_theme_image_assets();

		// Get upload directory base path.
		$escaped_base_path = \MediaCleanupScout\Utils::get_escaped_upload_base_path();

		// Determine paths to scan.
		$theme_paths = array();
		
		// Active theme (or child theme).
		$stylesheet_dir = get_stylesheet_directory();
		if ( ! empty( $stylesheet_dir ) && file_exists( $stylesheet_dir ) ) {
			$theme_paths[] = $stylesheet_dir;
		}

		// Parent theme (if active is a child theme).
		$template_dir = get_template_directory();
		if ( ! empty( $template_dir ) && file_exists( $template_dir ) && $template_dir !== $stylesheet_dir ) {
			$theme_paths[] = $template_dir;
		}

		// All real image files in the theme(s), so code references can be matched to them.
		$theme_assets = self::get_theme_image_files();

		foreach ( $theme_paths as $theme_path ) {
			$this->scan_directory_recursive( $theme_path, $escaped_base_path, $references, $theme_assets );
		}

		return $references;
	}


	/**
	 * List every static image inside the active theme directories.
	 *
	 * @return array[] Each item: 'rel' (path relative to ABSPATH, e.g. wp-content/themes/x/img/a.png),
	 *                 'name' (lower-case file name).
	 */
	public static function get_theme_image_files() {
		$theme_paths    = array_unique( array_filter( array( get_stylesheet_directory(), get_template_directory() ) ) );
		$image_ext      = array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'avif' );
		$skip_folders   = array( 'node_modules', '.git', 'vendor', 'bower_components' );
		$abspath        = str_replace( '\\', '/', ABSPATH );
		$assets         = array();

		foreach ( $theme_paths as $theme_path ) {
			if ( ! is_dir( $theme_path ) ) {
				continue;
			}
			try {
				$it = new \RecursiveIteratorIterator(
					new \RecursiveDirectoryIterator( $theme_path, \RecursiveDirectoryIterator::SKIP_DOTS ),
					\RecursiveIteratorIterator::SELF_FIRST
				);
				foreach ( $it as $f ) {
					if ( ! $f->isFile() ) {
						continue;
					}
					$full = str_replace( '\\', '/', $f->getPathname() );
					$sub  = str_replace( str_replace( '\\', '/', $theme_path ), '', $full );
					foreach ( $skip_folders as $folder ) {
						if ( false !== strpos( $sub, '/' . $folder . '/' ) ) {
							continue 2;
						}
					}
					if ( ! in_array( strtolower( $f->getExtension() ), $image_ext, true ) ) {
						continue;
					}
					$assets[] = array(
						'rel'  => ltrim( str_replace( $abspath, '', $full ), '/' ),
						'name' => strtolower( $f->getFilename() ),
					);
				}
			} catch ( \Exception $e ) {
				continue;
			}
		}
		return $assets;
	}


	/**
	 * Live check: does any theme code file (php/css/js/html/json) mention this theme image's file name?
	 *
	 * @param string $rel_path Attachment path relative to ABSPATH (wp-content/themes/...).
	 * @return string Name of the first theme file that references it, or '' if none does.
	 */
	public static function find_code_reference( $rel_path ) {
		$name = strtolower( basename( (string) $rel_path ) );
		if ( '' === $name ) {
			return '';
		}
		$theme_paths  = array_unique( array_filter( array( get_stylesheet_directory(), get_template_directory() ) ) );
		$skip_folders = array( 'node_modules', '.git', 'vendor', 'bower_components' );

		foreach ( $theme_paths as $theme_path ) {
			if ( ! is_dir( $theme_path ) ) {
				continue;
			}
			try {
				$it = new \RecursiveIteratorIterator(
					new \RecursiveDirectoryIterator( $theme_path, \RecursiveDirectoryIterator::SKIP_DOTS ),
					\RecursiveIteratorIterator::SELF_FIRST
				);
				foreach ( $it as $f ) {
					if ( ! $f->isFile() || ! in_array( strtolower( $f->getExtension() ), array( 'php', 'css', 'js', 'html', 'json' ), true ) ) {
						continue;
					}
					$path = str_replace( '\\', '/', $f->getPathname() );
					foreach ( $skip_folders as $folder ) {
						if ( false !== strpos( $path, '/' . $folder . '/' ) ) {
							continue 2;
						}
					}
					if ( $f->getSize() > 1024 * 1024 ) {
						continue;
					}
					if ( false !== strpos( strtolower( (string) file_get_contents( $f->getPathname() ) ), $name ) ) {
						return $f->getFilename();
					}
				}
			} catch ( \Exception $e ) {
				continue;
			}
		}
		return '';
	}

	/**
	 * Discover and register unindexed static image files located in active theme directories.
	 *
	 * @return void
	 */
	public static function index_theme_image_assets() {
		global $wpdb;

		$theme_paths = array();
		$stylesheet_dir = get_stylesheet_directory();
		if ( ! empty( $stylesheet_dir ) && file_exists( $stylesheet_dir ) ) {
			$theme_paths[] = $stylesheet_dir;
		}
		$template_dir = get_template_directory();
		if ( ! empty( $template_dir ) && file_exists( $template_dir ) && $template_dir !== $stylesheet_dir ) {
			$theme_paths[] = $template_dir;
		}

		$image_extensions = array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'avif' );
		$skip_folders     = array( 'node_modules', '.git', 'vendor', 'bower_components' );

		foreach ( $theme_paths as $theme_path ) {
			try {
				$iterator = new \RecursiveIteratorIterator(
					new \RecursiveDirectoryIterator( $theme_path, \RecursiveDirectoryIterator::SKIP_DOTS ),
					\RecursiveIteratorIterator::SELF_FIRST
				);

				foreach ( $iterator as $file_info ) {
					$sub_path = str_replace( $theme_path, '', $file_info->getPathname() );
					$skip     = false;
					foreach ( $skip_folders as $folder ) {
						if ( strpos( $sub_path, '/' . $folder . '/' ) !== false || strpos( $sub_path, '\\' . $folder . '\\' ) !== false || strpos( $sub_path, '/' . $folder ) === 0 || strpos( $sub_path, '\\' . $folder ) === 0 ) {
							$skip = true;
							break;
						}
					}
					if ( $skip ) {
						continue;
					}

					if ( $file_info->isFile() ) {
						$ext = strtolower( $file_info->getExtension() );
						if ( in_array( $ext, $image_extensions, true ) ) {
							$file_path = $file_info->getPathname();
							$rel_path  = str_replace( ABSPATH, '', $file_path );
							$rel_path  = str_replace( '\\', '/', $rel_path );
							$rel_path  = ltrim( $rel_path, '/' );

							// Check if attachment already exists in wp_posts for this relative file path.
							// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
							$existing_id = $wpdb->get_var(
								$wpdb->prepare(
									"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s LIMIT 1",
									$rel_path
								)
							);

							if ( ! $existing_id ) {
								$filename  = basename( $file_path );
								$file_type = wp_check_filetype( $file_path, null );
								$attachment = array(
									'post_mime_type' => $file_type['type'] ? $file_type['type'] : 'image/jpeg',
									'post_title'     => $filename,
									'post_content'   => '',
									'post_status'    => 'inherit',
									'guid'           => site_url( '/' . $rel_path ),
								);
								$attach_id = wp_insert_attachment( $attachment, $file_path );
								if ( ! is_wp_error( $attach_id ) && $attach_id > 0 ) {
									update_post_meta( $attach_id, '_wp_attached_file', $rel_path );
									$imagesize = @getimagesize( $file_path );
									if ( is_array( $imagesize ) ) {
										$attach_data = array(
											'width'  => (int) $imagesize[0],
											'height' => (int) $imagesize[1],
											'file'   => $rel_path,
										);
										wp_update_attachment_metadata( $attach_id, $attach_data );
									}
								}
							}
						}
					}
				}
			} catch ( \Exception $e ) {
				if ( class_exists( 'MediaCleanupScout\Logger' ) ) {
					\MediaCleanupScout\Logger::log( 'Theme Files Scanner: error indexing theme image assets: ' . $e->getMessage(), 'warning' );
				}
			}
		}
	}

	/**
	 * Recursively scan a directory for PHP, CSS, and JS files.
	 *
	 * @param string $dir               The directory to scan.
	 * @param string $escaped_base_path The escaped uploads folder base path.
	 * @param array  $references        Accumulator for references.
	 */
	private function scan_directory_recursive( $dir, $escaped_base_path, &$references, $theme_assets = array() ) {
		if ( ! is_dir( $dir ) ) {
			return;
		}

		$skip_folders = array( 'node_modules', '.git', 'vendor', 'bower_components' );

		try {
			$iterator = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $dir, \RecursiveDirectoryIterator::SKIP_DOTS ),
				\RecursiveIteratorIterator::SELF_FIRST
			);

			foreach ( $iterator as $file_info ) {
				$sub_path = str_replace( $dir, '', $file_info->getPathname() );
				$skip     = false;
				foreach ( $skip_folders as $folder ) {
					if ( strpos( $sub_path, '/' . $folder . '/' ) !== false || strpos( $sub_path, '\\' . $folder . '\\' ) !== false || strpos( $sub_path, '/' . $folder ) === 0 || strpos( $sub_path, '\\' . $folder ) === 0 ) {
						$skip = true;
						break;
					}
				}

				if ( $skip ) {
					continue;
				}

				if ( $file_info->isFile() ) {
					$ext = strtolower( $file_info->getExtension() );
					// html: block theme templates/parts (e.g. templates/*.html, parts/*.html).
					// json: theme.json (e.g. background images, duotone presets).
					if ( in_array( $ext, array( 'php', 'css', 'js', 'html', 'json' ), true ) ) {
						$this->scan_file_content( $file_info->getPathname(), $escaped_base_path, $references, $theme_assets );
					}
				}
			}
		} catch ( \Exception $e ) {
			if ( class_exists( 'MediaCleanupScout\Logger' ) ) {
				\MediaCleanupScout\Logger::log( 'Theme Files Scanner: error traversing directory: ' . $e->getMessage(), 'warning' );
			}
		}
	}

	/**
	 * Scan individual file content for references.
	 *
	 * @param string $file_path         Path to the file.
	 * @param string $escaped_base_path The escaped uploads folder base path.
	 * @param array  $references        Accumulator for references.
	 */
	private function scan_file_content( $file_path, $escaped_base_path, &$references, $theme_assets = array() ) {
		// Limit to files under 1MB to prevent memory issues.
		if ( filesize( $file_path ) > 1024 * 1024 ) {
			return;
		}

		$content = file_get_contents( $file_path );
		if ( empty( $content ) ) {
			return;
		}

		// Find references matching the uploads path.
		if ( ! empty( $escaped_base_path ) && preg_match_all( '/' . $escaped_base_path . '([^\s"\'>]+)/i', $content, $matches ) ) {
			foreach ( $matches[0] as $match ) {
				$clean_url = strtok( $match, '?#' );
				$clean_url = rtrim( $clean_url, '\');},' );
				
				// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- PHP array keys, not DB queries.
				$references[] = array(
					'ref_value'   => $clean_url,
					'ref_type'    => 'url',
					'source_type' => 'theme_file',
					'source_id'   => 0,
					'meta_key'    => basename( $file_path ),
				);
				// phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			}
		}

		// Match theme images by file name. Theme code usually builds the URL in PHP, e.g.
		// get_template_directory_uri() . '/img/logo.png', so only '/img/logo.png' is visible in
		// the source and a plain path comparison against 'wp-content/themes/x/img/logo.png' fails.
		// If the file name appears in the code, the image is treated as used (conservative).
		if ( ! empty( $theme_assets ) ) {
			$content_lc = strtolower( $content );
			foreach ( $theme_assets as $asset ) {
				if ( false !== strpos( $content_lc, $asset['name'] ) ) {
					// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					$references[] = array(
						'ref_value'   => $asset['rel'],
						'ref_type'    => 'url',
						'source_type' => 'theme_file',
						'source_id'   => 0,
						'meta_key'    => basename( $file_path ),
					);
					// phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				}
			}
		}
	}
}

