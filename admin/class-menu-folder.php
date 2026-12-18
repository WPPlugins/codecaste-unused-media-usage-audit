<?php
/**
 * CodeCaste menu folder.
 *
 * When two or more CodeCaste plugins are active, their admin menus are
 * combined under a single "CodeCaste" parent menu instead of each plugin
 * adding its own item to the sidebar. This plugin's page (normally found at
 * Media -> Unused Media) moves into that folder. The folder is shared with
 * other CodeCaste plugins: if another plugin already created it, this plugin
 * simply joins it.
 *
 * A "Separate Menus" switch on the plugin page turns the grouping off.
 *
 * @package MediaCleanupScout
 */

namespace MediaCleanupScout\Admin;

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Menu_Folder
 */
class Menu_Folder {

	/**
	 * Parent menu slug shared by all CodeCaste plugins.
	 */
	const PARENT_SLUG = 'codecaste-plugins';

	/**
	 * This plugin's page slug.
	 */
	const PAGE_SLUG = 'codecaste-unused-media-usage-audit';

	/**
	 * Option: true when the admin chose to show menus separately.
	 */
	const OPTION_UNGROUP = 'codecaste_mcs_ungroup_menus';

	/**
	 * Transient caching the detected CodeCaste plugin list.
	 */
	const CACHE_KEY = 'codecaste_mcs_codecaste_plugins';

	/**
	 * Whether this plugin's page was moved into the folder on this request.
	 *
	 * @var bool
	 */
	private static $grouped = false;

	/**
	 * Page hook of this plugin's page after it was moved into the folder.
	 *
	 * @var string
	 */
	private static $page_hook = '';

	/**
	 * Return all active plugins whose Author contains "CodeCaste" (ignoring spaces and case).
	 *
	 * The result is cached and only rebuilt when the list of active plugins changes,
	 * so plugin headers are not re-read on every admin request.
	 *
	 * @return array<string, array{name:string, dir:string}> Keyed by plugin file.
	 */
	public static function get_active_codecaste_plugins() {
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		sort( $active );
		$signature = md5( wp_json_encode( $active ) );

		$cached = get_transient( self::CACHE_KEY );
		if ( is_array( $cached ) && isset( $cached['signature'], $cached['plugins'] ) && $cached['signature'] === $signature ) {
			return (array) $cached['plugins'];
		}

		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$matched = array();
		foreach ( get_plugins() as $plugin_file => $plugin_data ) {
			if ( ! in_array( $plugin_file, $active, true ) ) {
				continue;
			}

			$author = isset( $plugin_data['Author'] ) ? wp_strip_all_tags( (string) $plugin_data['Author'] ) : '';
			if ( false === stripos( str_replace( ' ', '', $author ), 'codecaste' ) ) {
				continue;
			}

			$dir                     = dirname( $plugin_file );
			$matched[ $plugin_file ] = array(
				'name' => isset( $plugin_data['Name'] ) ? (string) $plugin_data['Name'] : $plugin_file,
				'dir'  => ( '.' === $dir ) ? '' : $dir,
			);
		}

		set_transient(
			self::CACHE_KEY,
			array(
				'signature' => $signature,
				'plugins'   => $matched,
			),
			12 * HOUR_IN_SECONDS
		);

		return $matched;
	}

	/**
	 * Whether more than one active CodeCaste plugin is installed.
	 *
	 * @return bool
	 */
	public static function has_multiple_plugins() {
		return count( self::get_active_codecaste_plugins() ) > 1;
	}

	/**
	 * Whether the admin chose to show the CodeCaste menus separately.
	 *
	 * @return bool
	 */
	public static function is_ungrouped() {
		return (bool) get_option( self::OPTION_UNGROUP, false );
	}

	/**
	 * Whether menus should be grouped under the CodeCaste folder.
	 *
	 * @return bool
	 */
	public static function should_group() {
		$group = self::has_multiple_plugins() && ! self::is_ungrouped();

		/**
		 * Filters whether CodeCaste plugin menus are grouped under one "CodeCaste" menu.
		 *
		 * @param bool $group Whether grouping is enabled.
		 */
		return (bool) apply_filters( 'codecaste_mcs_group_menus', $group );
	}

	/**
	 * Whether this plugin's page lives inside the CodeCaste folder on this request.
	 *
	 * @return bool
	 */
	public static function is_grouped() {
		return self::$grouped;
	}

	/**
	 * Page hook of this plugin's page when it lives inside the CodeCaste folder.
	 *
	 * @return string Empty string when the page is not grouped.
	 */
	public static function get_page_hook() {
		return self::$page_hook;
	}

	/**
	 * Admin URL of this plugin's page, wherever it currently lives in the menu.
	 *
	 * @param bool|null $grouped Force grouped (true) or Media (false) location; null = current.
	 * @return string
	 */
	public static function get_page_url( $grouped = null ) {
		if ( null === $grouped ) {
			$grouped = self::$grouped;
		}
		return admin_url( ( $grouped ? 'admin.php' : 'upload.php' ) . '?page=' . self::PAGE_SLUG );
	}

	/**
	 * Group CodeCaste menus under one "CodeCaste" folder (hooked late on admin_menu).
	 *
	 * @return void
	 */
	public static function group_menus() {
		if ( ! self::should_group() ) {
			return;
		}

		global $menu, $submenu, $_parent_pages, $_registered_pages, $admin_page_hooks;

		if ( ! is_array( $menu ) || ! is_array( $submenu ) || empty( $submenu['upload.php'] ) ) {
			return;
		}

		// Locate this plugin's Media submenu entry.
		$own_index = null;
		foreach ( $submenu['upload.php'] as $index => $sub_item ) {
			if ( isset( $sub_item[2] ) && self::PAGE_SLUG === $sub_item[2] ) {
				$own_index = $index;
				break;
			}
		}
		if ( null === $own_index ) {
			return;
		}

		// Did another CodeCaste plugin already create the folder?
		$parent_exists = isset( $admin_page_hooks[ self::PARENT_SLUG ] );
		if ( ! $parent_exists ) {
			foreach ( $menu as $item ) {
				if ( isset( $item[2] ) && self::PARENT_SLUG === $item[2] ) {
					$parent_exists = true;
					break;
				}
			}
		}

		$created_parent = false;
		if ( ! $parent_exists ) {
			$parent_title = __( 'CodeCaste', 'codecaste-unused-media-usage-audit' );
			add_menu_page(
				$parent_title,
				$parent_title,
				'read',
				self::PARENT_SLUG,
				'__return_empty_string',
				'dashicons-screenoptions',
				59
			);
			$created_parent = true;
		}

		$parent_prefix = isset( $admin_page_hooks[ self::PARENT_SLUG ] ) ? $admin_page_hooks[ self::PARENT_SLUG ] : sanitize_title( 'CodeCaste' );

		if ( ! isset( $submenu[ self::PARENT_SLUG ] ) || ! is_array( $submenu[ self::PARENT_SLUG ] ) ) {
			$submenu[ self::PARENT_SLUG ] = array();
		}

		// Only this plugin's own page is moved; other CodeCaste plugins control their own menus.

		// Move this plugin's page from Media into the folder.
		$own_item = $submenu['upload.php'][ $own_index ];
		unset( $submenu['upload.php'][ $own_index ] );

		$already_listed = false;
		foreach ( $submenu[ self::PARENT_SLUG ] as $sub_item ) {
			if ( isset( $sub_item[2] ) && self::PAGE_SLUG === $sub_item[2] ) {
				$already_listed = true;
				break;
			}
		}
		if ( ! $already_listed ) {
			$submenu[ self::PARENT_SLUG ][] = $own_item;
		}

		if ( is_array( $_parent_pages ) ) {
			$_parent_pages[ self::PAGE_SLUG ] = self::PARENT_SLUG;
		}

		$old_hook = 'media_page_' . self::PAGE_SLUG;
		$new_hook = $parent_prefix . '_page_' . self::PAGE_SLUG;
		if ( is_array( $_registered_pages ) ) {
			$_registered_pages[ $new_hook ] = true;
		}
		self::alias_hook( $old_hook, $new_hook );
		self::alias_hook( 'load-' . $old_hook, 'load-' . $new_hook );

		// Remove the auto-generated self-entry created by add_menu_page().
		if ( $created_parent ) {
			foreach ( $submenu[ self::PARENT_SLUG ] as $idx => $sub_item ) {
				if ( isset( $sub_item[2] ) && self::PARENT_SLUG === $sub_item[2] ) {
					unset( $submenu[ self::PARENT_SLUG ][ $idx ] );
				}
			}
		}
		$submenu[ self::PARENT_SLUG ] = array_values( $submenu[ self::PARENT_SLUG ] );

		self::$grouped   = true;
		self::$page_hook = $new_hook;

		// Keep the CodeCaste folder highlighted on any moved page.
		add_filter( 'parent_file', array( __CLASS__, 'filter_parent_file' ), 999 );
	}

	/**
	 * Keep the "CodeCaste" parent folder highlighted when visiting a grouped child screen.
	 *
	 * @param string $parent_file Current parent file.
	 * @return string
	 */
	public static function filter_parent_file( $parent_file ) {
		global $plugin_page, $submenu;
		if ( empty( $plugin_page ) || empty( $submenu[ self::PARENT_SLUG ] ) ) {
			return $parent_file;
		}
		foreach ( $submenu[ self::PARENT_SLUG ] as $sub_item ) {
			if ( isset( $sub_item[2] ) && $sub_item[2] === $plugin_page ) {
				return self::PARENT_SLUG;
			}
		}
		return $parent_file;
	}

	/**
	 * Copy registered callbacks from one hook name to another if needed.
	 *
	 * @param string $from_hook Source hook.
	 * @param string $to_hook   Target hook.
	 * @return void
	 */
	private static function alias_hook( $from_hook, $to_hook ) {
		global $wp_filter;
		if ( $from_hook === $to_hook || empty( $wp_filter[ $from_hook ] ) || ! empty( $wp_filter[ $to_hook ] ) ) {
			return;
		}
		$wp_filter[ $to_hook ] = $wp_filter[ $from_hook ]; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	}

	/**
	 * Check whether a top-level menu was registered by code inside one of the given plugin directories.
	 *
	 * @param string   $slug        Menu slug.
	 * @param string[] $plugin_dirs Normalized plugin directory paths (with trailing slash).
	 * @return bool
	 */
	private static function menu_belongs_to_dirs( $slug, array $plugin_dirs ) {
		global $wp_filter;

		$hook = 'toplevel_page_' . $slug;
		if ( empty( $wp_filter[ $hook ] ) || empty( $wp_filter[ $hook ]->callbacks ) ) {
			return false;
		}

		foreach ( $wp_filter[ $hook ]->callbacks as $callbacks ) {
			foreach ( $callbacks as $cb ) {
				$fn = isset( $cb['function'] ) ? $cb['function'] : null;
				if ( ! $fn ) {
					continue;
				}

				$file = '';
				try {
					if ( is_array( $fn ) && 2 === count( $fn ) ) {
						$ref  = new \ReflectionMethod( $fn[0], $fn[1] );
						$file = (string) $ref->getFileName();
					} elseif ( $fn instanceof \Closure || ( is_string( $fn ) && function_exists( $fn ) ) ) {
						$ref  = new \ReflectionFunction( $fn );
						$file = (string) $ref->getFileName();
					}
				} catch ( \ReflectionException $e ) {
					$file = '';
				}

				if ( '' === $file ) {
					continue;
				}

				$norm_file = wp_normalize_path( $file );
				foreach ( $plugin_dirs as $dir ) {
					if ( 0 === strpos( $norm_file, $dir ) ) {
						return true;
					}
				}
			}
		}

		return false;
	}
}
