=== Unused Media Usage Audit by CodeCaste ===
Contributors: codecaste
Tags: unused media, media library, media cleaner, cleanup, images
Requires at least: 5.6
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.3.6
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Find potentially unused WordPress media and review files for cleanup. Scans posts, custom fields, ACF, SCF, Elementor, WooCommerce and themes.

== Description ==

Find potentially unused media in your WordPress Media Library with **Unused Media Usage Audit by CodeCaste**.

WordPress websites can accumulate images, documents, and other media attachments over time. Some files may no longer be referenced by published content, custom fields, page builders, themes, or other website data. This plugin helps you audit your WordPress media library by scanning supported reference sources and listing attachments for which no supported reference was found.

Use it to find potentially unused images, review media usage, and manage WordPress media cleanup from your dashboard. The plugin does not automatically delete files. You choose which attachments to remove after reviewing the results.

### Find potentially unused WordPress media

The plugin builds a reference index from supported WordPress data sources, then classifies attachments as **In Use** or **Potentially Unused**.

Supported sources include:

* Post content, blocks, shortcodes, lazy-load data, and responsive image `srcset` references.
* Post metadata and supported custom-field data, including ACF and SCF.
* Elementor data.
* WooCommerce product images and product galleries.
* WordPress options, widgets, term metadata, and user metadata.
* Active theme and applicable parent-theme PHP, CSS, JavaScript, HTML, and JSON files.
* Eligible custom database tables containing detectable local uploads-path references.
* Additional reference sources registered by developers.

### Review and manage media before cleanup

* View scan status, logs, scan duration, and media results in the dashboard.
* Search and filter potentially unused media attachments.
* Switch between list and grid views.
* Open attachment details and view files in the WordPress Media Library.
* Delete individual attachments or selected attachments.
* Delete attachments matching the current filters.
* Run a final reference check before deletion.

WordPress's standard attachment deletion API is used for Media Library attachments. Theme-based attachment cleanup follows the plugin's supported theme-asset handling.

### Background scanning

After activation, the plugin starts an initial background scan. Full scans run in batches to process supported reference sources. You can also run a full scan manually or perform targeted re-scans after site changes.

Open **Media -> Unused Media** to view scan status and manage the results. If you run two or more CodeCaste plugins, the page moves into a shared **CodeCaste** menu instead (see below). If WP-Cron is unreliable, configure a server cron job to execute `wp-cron.php` or keep the dashboard open during scanning.

### One combined CodeCaste menu

When two or more CodeCaste plugins are active on the same site, their admin menus are combined into a single **CodeCaste** menu in the sidebar instead of each plugin adding its own item. Unused Media Usage Audit moves from **Media -> Unused Media** into that menu automatically, and joins the existing CodeCaste menu if another CodeCaste plugin already created it.

Prefer the normal menu locations? Turn on the **Separate Menus** switch at the bottom of the plugin page (hover the "!" icon next to it for a short explanation). It needs two or more active CodeCaste plugins to have any effect. With only one CodeCaste plugin active, nothing changes and the page stays under **Media**.

### Important safety information

The plugin reports **Potentially Unused** media. This does not guarantee that a file is unused or safe to delete. Dynamic URLs, external services, CDN or offloaded media, unsupported data formats, and custom integrations may contain references that an automated scan cannot detect.

Review each file before deleting it and create a complete website backup first, especially on sites using custom themes, page builders, CDN services, offloaded media, or third-party integrations.

== Installation ==

1. Upload the plugin to the `/wp-content/plugins/` directory, or install it through the WordPress Plugins screen.
2. Activate **Unused Media Usage Audit by CodeCaste** from the Plugins screen.
3. Open **Media -> Unused Media**. If two or more CodeCaste plugins are active, open **CodeCaste -> Unused Media** instead.
4. Allow the initial background scan to complete, then review the results.

== How It Works ==

The plugin scans supported WordPress data sources, indexes detected media references, and compares those references with Media Library attachments. Attachments with detected references are classified as **In Use**. Attachments without a detected supported reference are classified as **Potentially Unused**.

Use **Run Full Scan** to rebuild the reference index. Targeted re-scans can also run after supported site changes.

Background scanning relies on scheduled WordPress tasks. If WP-Cron is disabled or unreliable, configure a server cron job for `wp-cron.php` or keep the dashboard open during scanning.

== Results ==

The dashboard includes scan status, logs, scan time, search, filtering, list and grid views, attachment details, and Media Library links.

You can delete individual attachments, selected attachments, or attachments matching the current filters. A final reference check runs before deletion, but no automated scan can guarantee detection of every possible reference.

== Frequently Asked Questions ==

= How does Unused Media Usage Audit find potentially unused media? =
The plugin scans supported WordPress data sources, builds a reference index, and compares detected references with Media Library attachments. Attachments without a detected supported reference are listed as **Potentially Unused** for review.

= Does the plugin automatically delete unused media? =
No. Scanning does not automatically delete files. You review the results and choose whether to delete individual attachments, selected attachments, or attachments matching the current filters.

= Are files marked Potentially Unused guaranteed to be safe to delete? =
No. The status means that the plugin did not find a supported reference during the scan. Dynamic or unsupported references may not be detected. Review files carefully and create a complete website backup before deleting attachments.

= Does it support Advanced Custom Fields (ACF) and Secure Custom Fields (SCF)? =
Yes. The plugin scans supported media references stored in ACF and SCF data.

= Does it support Elementor and WooCommerce? =
Yes. The plugin scans supported Elementor data and WooCommerce product images and product galleries.

= Does it scan WordPress theme files? =
Yes. It checks the active theme and applicable parent theme PHP, CSS, JavaScript, HTML, and JSON files for supported media references. Theme-file matching includes detectable literal uploads-path references and supported theme asset references.

= Can it scan custom database tables? =
The plugin can scan eligible custom database tables when detectable local uploads-path references are present. Developers can also register additional reference sources using the `media_cleanup_scout_additional_reference_sources` filter.

= Why can a file that is still being used appear as Potentially Unused? =
Some sites generate media URLs dynamically or store references in external services, CDN or offloaded media systems, unsupported database formats, plugin source files, or custom integrations. These references may not be detected by the plugin.

= Why is Unused Media under a "CodeCaste" menu instead of Media? =
When two or more CodeCaste plugins are active, all of them are grouped under one CodeCaste menu to keep the sidebar tidy. Turn on **Separate Menus** at the bottom of the plugin page to move each plugin back to its normal location. With only one CodeCaste plugin active, Unused Media stays under **Media**.

= Does the plugin scan again after I update my website? =
You can run a full scan to rebuild the reference index or run targeted re-scans after supported site changes. A full scan also starts automatically after plugin activation.

= What should I do if background scanning does not progress? =
Background scanning relies on WP-Cron. Check that scheduled WordPress tasks can run. If WP-Cron is disabled or unreliable, configure a server cron job to execute `wp-cron.php` or keep the plugin dashboard open during scanning.

== Limitations ==

Detection is not guaranteed for:

* Dynamically generated URLs and references.
* External APIs or remote services.
* Some CDN or offloaded media configurations.
* Plugin source files and unsupported filesystem locations.
* Unsupported custom database formats.
* Some numeric attachment IDs.
* WordPress Multisite, which is not currently verified.

Always review files before deleting them, especially on sites using CDNs, offloaded media, custom themes, page builders, or third-party integrations.

== Developer Extension ==

Developers can add custom reference scanners using the `media_cleanup_scout_additional_reference_sources` filter.

== Data ==

The plugin stores its scan index, results, logs, settings, and scan state in plugin-managed data.

Deactivation clears scan data and scheduled jobs. Uninstalling removes plugin-managed data and settings, including the Separate Menus preference.

== Screenshots ==

1. Dashboard showing scan status, media counts, and potentially unused files ready for review.

== Changelog ==

= 1.3.6 =
* New dashboard layout: combined "Total Media | Unused Media" and "Total Space | Space to Free" cards, with disk-space totals for your media library and for unused files.
* "Run Full Scan" moved next to the page title; the status box now appears only while a scan is running or has failed.
* "Last successful scan" now shows the date and time and updates live.
* Delete is now a button in its own Action column in the results list.
* Clearer empty-state messages for searches, date filters, and a clean library.
* "More Plugins" tab now switches instantly without reloading the page.
* WordPress and third-party admin notices now display above the plugin screen.
* Disk-space totals are now cached and update instantly when you delete media or when scan results change, so large libraries load faster.
* Total Media, Unused Media, Total Space and Space to Free now update immediately after deleting files, with a brief highlight on the changed value.
* New: when two or more CodeCaste plugins are active, their menus are combined into one shared "CodeCaste" menu, and Unused Media moves into it from Media. It joins the folder if another CodeCaste plugin already created it.
* New "Separate Menus" switch on the plugin page to go back to normal menu locations.
* The "Separate Menus" switch is now at the bottom of the plugin page, with a "!" help icon that explains what it does.
* Fixed: images referenced by meta keys such as "_ccst_screenshot_id" (any key ending in "id" or "ids", plus keys containing "screenshot", "snapshot", "poster", "hero", "featured" or "header") are no longer listed as unused.
* Fixed: the "Loading..." message no longer stays on screen after deleting an image.
* Fixed: the plugin page now keeps its styling and scripts when it sits inside a "Code Caste" menu created by another CodeCaste plugin.
* Removed unused code and styles left over from earlier dashboard layouts.
* Tested up to WordPress 7.2.

= 1.3.5 =
* Theme images are now matched by file name against theme code, so images printed via get_template_directory_uri() or get_stylesheet_directory_uri() are no longer reported as unused.
* Theme assets are re-checked against theme code before deletion.
* Dashboard moved to Media -> Unused Media.
* Added items-per-page selector (saved per user) and AJAX-only pagination.
* Added a "More Plugins" tab with one-click install/activate for CodeCaste Media and Safe SVG File Upload Rules.

= 1.3.4 =
* Clearer delete failure messages in the dashboard.
* More precise live reference checks to reduce false blocks from image optimizer meta (e.g. Smush).
* Safer matching for attachment IDs and file URLs in post content.

= 1.3.2 =
* Scan theme HTML and JSON files for media references (block themes / theme.json).
* Delete physical theme asset files when removing theme-based attachments so they do not reappear after rescan.

= 1.3.1 =
* Updated plugin URI, version, and documentation.

= 1.3.0 =
* Rebranded to **Unused Media Usage Audit by CodeCaste**.
* Updated slug/text domain and internal prefixes.
* Fresh scan/settings state after upgrade.

= 1.2.3 =
* Improved WordPress.org compliance and settings migration.
* Moved dashboard to **Tools -> Unused Media**.

= 1.2.2 =
* Added scan-recency and WP-Cron notices.
* Added WooCommerce gallery change detection.

= 1.2.0 =
* Improved security, performance, concurrency, and scan coverage.
* Added custom scanner support and cleanup improvements.

= 1.1.0 =
* Initial public release.
