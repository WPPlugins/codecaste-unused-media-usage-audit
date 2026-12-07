<?php
/**
 * "More Plugins" tab.
 *
 * @package MediaCleanupScout
 */

namespace MediaCleanupScout\Admin;

// Prevent direct file access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="wrap uic-wrap">
	<header class="uic-header">
		<div class="uic-logo-area">
			<span class="dashicons dashicons-trash uic-logo-icon"></span>
			<h1 class="uic-main-heading">
				<?php esc_html_e( 'Unused Media Usage Audit by CodeCaste', 'codecaste-unused-media-usage-audit' ); ?>
			</h1>
		</div>
	</header>

	<?php Suggested_Plugins::render_tabs( 'plugins' ); ?>

	<?php Suggested_Plugins::render(); ?>
</div>
