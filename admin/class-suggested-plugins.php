<?php
/**
 * Suggested plugins card(s) shown on the dashboard.
 *
 * To suggest another plugin later, add one more entry to get_suggestions().
 *
 * @package MediaCleanupScout
 */

namespace MediaCleanupScout\Admin;

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Suggested_Plugins
 */
class Suggested_Plugins {

	/**
	 * Plugins to suggest. 'slug' must be the WordPress.org plugin slug.
	 *
	 * @return array[]
	 */
	public static function get_suggestions() {
		return array(
			array(
				'slug'        => 'codecaste-media-and-safe-svg-file-upload-rules',
				'name'        => __( 'CodeCaste Media and Safe SVG File Upload Rules', 'codecaste-unused-media-usage-audit' ),
				'description' => __( 'Keep your media library clean from the start. Control which file types can be uploaded, set size limits, and allow SVG uploads safely with automatic cleaning.', 'codecaste-unused-media-usage-audit' ),
				'icon'        => 'https://ps.w.org/codecaste-media-and-safe-svg-file-upload-rules/assets/icon-256x256.png',
				'learn_more'  => 'https://wordpress.org/plugins/codecaste-media-and-safe-svg-file-upload-rules/',
			),
		);
	}

	/**
	 * Find the installed plugin file (e.g. "slug/slug.php") for a WordPress.org slug.
	 *
	 * @param string $slug Plugin slug.
	 * @return string Plugin basename, or '' if not installed.
	 */
	public static function get_installed_file( $slug ) {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		foreach ( array_keys( get_plugins() ) as $plugin_file ) {
			if ( 0 === strpos( $plugin_file, $slug . '/' ) ) {
				return $plugin_file;
			}
		}
		return '';
	}


	/**
	 * Page URL for a tab.
	 *
	 * @param string $tab 'unused' or 'plugins'.
	 * @return string
	 */
	public static function tab_url( $tab ) {
		$url = admin_url( 'upload.php?page=codecaste-unused-media-usage-audit' );
		return 'plugins' === $tab ? add_query_arg( 'tab', 'plugins', $url ) : $url;
	}

	/**
	 * Render the tab navigation shown at the top of the plugin page.
	 *
	 * @param string $active Active tab: 'unused' or 'plugins'.
	 */
	public static function render_tabs( $active ) {
		?>
		<h2 class="nav-tab-wrapper uic-tabs">
			<a href="<?php echo esc_url( self::tab_url( 'unused' ) ); ?>" class="nav-tab <?php echo 'unused' === $active ? 'nav-tab-active' : ''; ?>">
				<?php esc_html_e( 'Unused Media', 'codecaste-unused-media-usage-audit' ); ?>
			</a>
			<a href="<?php echo esc_url( self::tab_url( 'plugins' ) ); ?>" class="nav-tab <?php echo 'plugins' === $active ? 'nav-tab-active' : ''; ?>">
				<?php esc_html_e( 'More Plugins', 'codecaste-unused-media-usage-audit' ); ?>
			</a>
		</h2>
		<?php
	}

	/**
	 * Render the suggestions section.
	 */
	public static function render() {
		$suggestions = self::get_suggestions();
		if ( empty( $suggestions ) ) {
			return;
		}
		$can_install  = current_user_can( 'install_plugins' );
		$can_activate = current_user_can( 'activate_plugins' );
		?>
		<div class="uic-suggested-section">
			<p class="uic-suggested-intro"><?php esc_html_e( 'Other free plugins from CodeCaste that work well with Unused Media Usage Audit.', 'codecaste-unused-media-usage-audit' ); ?></p>
			<div class="uic-suggested-grid">
				<?php
				foreach ( $suggestions as $plugin ) :
					$installed_file = self::get_installed_file( $plugin['slug'] );
					$is_active      = '' !== $installed_file && is_plugin_active( $installed_file );
					?>
					<div class="uic-suggested-card" data-slug="<?php echo esc_attr( $plugin['slug'] ); ?>">
						<div class="uic-suggested-logo">
							<img src="<?php echo esc_url( $plugin['icon'] ); ?>" alt="<?php echo esc_attr( $plugin['name'] ); ?>" width="128" height="128" loading="lazy" />
						</div>
						<h3><?php echo esc_html( $plugin['name'] ); ?></h3>
						<p><?php echo esc_html( $plugin['description'] ); ?></p>
						<div class="uic-suggested-actions">
							<?php if ( $is_active ) : ?>
								<span class="uic-suggested-active"><?php esc_html_e( 'Active', 'codecaste-unused-media-usage-audit' ); ?></span>
							<?php elseif ( '' !== $installed_file && $can_activate ) : ?>
								<a class="button button-primary uic-suggested-btn" href="<?php echo esc_url( wp_nonce_url( self_admin_url( 'plugins.php?action=activate&plugin=' . rawurlencode( $installed_file ) ), 'activate-plugin_' . $installed_file ) ); ?>">
									<?php esc_html_e( 'Activate plugin', 'codecaste-unused-media-usage-audit' ); ?>
								</a>
							<?php elseif ( '' === $installed_file && $can_install ) : ?>
								<button type="button" class="button button-primary uic-suggested-btn uic-install-plugin" data-slug="<?php echo esc_attr( $plugin['slug'] ); ?>">
									<?php esc_html_e( 'Install plugin now', 'codecaste-unused-media-usage-audit' ); ?>
								</button>
							<?php endif; ?>
							<a class="uic-suggested-learn" href="<?php echo esc_url( $plugin['learn_more'] ); ?>" target="_blank" rel="noopener noreferrer">
								<?php esc_html_e( 'Learn More', 'codecaste-unused-media-usage-audit' ); ?>
							</a>
						</div>
					</div>
				<?php endforeach; ?>
			</div>
		</div>
		<?php
	}
}
