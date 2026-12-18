// phpcs:ignoreFile
/**
 * Unused Media Usage Audit by CodeCaste JavaScript Actions.
 *
 * Handles:
 *  - AJAX search and live filtering (debounced)
 *  - Intercepting pagination and sorting clicks via AJAX
 *  - Single media file deletion
 *  - Bulk media file deletion
 *  - Delete All matching results with confirmation
 *  - Auto-refresh stats in background without full-page reloads
 */
jQuery(document).ready(function($) {

	// -------------------------------------------------------------------------
	// Search and Filter State Variables
	// -------------------------------------------------------------------------
	let currentSearch = '';
	let currentMonth = '';
	let currentPage = 1;
	let currentOrderBy = 'date';
	let currentOrder = 'DESC';
	let currentPerPage = parseInt($('#uic-per-page-select').val(), 10) || 0;
	let activeRequest = null;

	// -------------------------------------------------------------------------
	// AJAX Fetch Unused Files List / Grid
	// -------------------------------------------------------------------------
	function fetchUnusedFiles(maintainPage = false, silent = false) {
		if (!maintainPage) {
			currentPage = 1;
		}

		// Abort any active request to prevent race conditions.
		if (activeRequest) {
			activeRequest.abort();
		}

		const $container = $('#uic-results-container');
		if (!silent) {
			$container.css('opacity', '0.5');

			// Render a simple loading indicator.
			if (!$('#uic-ajax-spinner').length) {
				$container.before('<div id="uic-ajax-spinner" style="margin: 10px 0; font-weight: bold; color: #2271b1;"><span class="spinner is-active" style="float: none; margin: 0 8px 0 0; vertical-align: middle;"></span>Loading...</div>');
			} else {
				$('#uic-ajax-spinner').show();
			}
		}

		const mode = $('#uic-results-form input[name="mode"]').val() || 'list';

		activeRequest = $.ajax({
			url: codecaste_mcs_vars.ajax_url,
			type: 'POST',
			dataType: 'json',
			data: {
				action: 'codecaste_mcs_get_unused_files',
				nonce: codecaste_mcs_vars.rescan_nonce,
				s: currentSearch,
				m: currentMonth,
				mode: mode,
				paged: currentPage,
				per_page: currentPerPage,
				orderby: currentOrderBy,
				order: currentOrder
			},
			success: function(resp) {
				activeRequest = null;
				// Always clear the loading state: a silent refresh may have aborted
				// a visible one, and the visible one never gets to hide its spinner.
				$('#uic-ajax-spinner').hide();
				$container.css('opacity', '1');

				if (resp && resp.success) {
					const data = resp.data || {};
					$container.html(data.html);

					// Update counts and count badges.
					$('#uic-results-count').text(data.count_text);
					$('#uic-stat-unused').text(data.count);

					const badge = $('.uic-count-badge');
					if (badge.length) {
						if (data.count > 0) {
							badge.text(data.count).show();
						} else {
							badge.hide();
						}
					}

					// Keep background auto-refresh in sync.
					initialStats.unused = data.count;

					// Update Delete All button state.
					const $deleteAllBtn = $('#uic-btn-delete-all');
					if (data.count > 0) {
						$deleteAllBtn.prop('disabled', false).css({
							'cursor': 'pointer',
							'opacity': '1'
						});
					} else {
						$deleteAllBtn.prop('disabled', true).css({
							'cursor': 'not-allowed',
							'opacity': '0.5'
						});
					}
				} else {
					$container.html('<div class="notice notice-error"><p>' + (resp.data ? resp.data.message : 'Unable to load unused files. Please try again.') + '</p></div>');
				}
			},
			error: function(xhr, status, err) {
				if (status === 'abort') {
					return;
				}
				activeRequest = null;
				$('#uic-ajax-spinner').hide();
				$container.css('opacity', '1');
				$container.html('<div class="notice notice-error"><p>Unable to load unused files. Please try again.</p></div>');
			}
		});
	}

	// Initialize Delete All button state on page load.
	const initialCount = parseInt($('#uic-stat-unused').text(), 10) || 0;
	if (initialCount > 0) {
		$('#uic-btn-delete-all').prop('disabled', false).css({
			'cursor': 'pointer',
			'opacity': '1'
		});
	}

	// -------------------------------------------------------------------------
	// Event Listeners: Live Search, Debouncing, and Clear
	// -------------------------------------------------------------------------
	let searchTimeout = null;
	$(document).on('input', '#uic-search-input', function() {
		const val = $(this).val().trim();
		currentSearch = val;

		if (val.length > 0) {
			$('#uic-search-clear').show();
		} else {
			$('#uic-search-clear').hide();
		}

		clearTimeout(searchTimeout);
		searchTimeout = setTimeout(function() {
			searchTimeout = null;
			fetchUnusedFiles();
		}, 350);
	});

	$(document).on('click', '#uic-search-clear', function() {
		$('#uic-search-input').val('');
		currentSearch = '';
		$(this).hide();
		fetchUnusedFiles();
	});

	// -------------------------------------------------------------------------
	// Event Listeners: Date Filtering, Pagination, and Sorting Headers
	// -------------------------------------------------------------------------
	$(document).on('click', '#post-query-submit', function(e) {
		e.preventDefault();
		currentMonth = $('#filter-by-date').val() || '';
		fetchUnusedFiles();
	});

	// Month dropdown (list + grid view) — filter via AJAX, never submit the form.
	$(document).on('change', '#uic-results-container #filter-by-date', function(e) {
		e.preventDefault();
		currentMonth = $(this).val() || '';
		fetchUnusedFiles();
	});

	// Items-per-page selector (saved per user on the server).
	$(document).on('change', '#uic-per-page-select', function() {
		currentPerPage = parseInt($(this).val(), 10) || 0;
		fetchUnusedFiles(); // Back to page 1 with the new page size.
	});

	$(document).on('click', '#uic-results-container th.sortable a, #uic-results-container th.sorted a', function(e) {
		e.preventDefault();
		const href = $(this).attr('href') || '';
		const urlParams = new URLSearchParams(href.split('?')[1]);
		currentOrderBy = urlParams.get('orderby') || 'date';
		currentOrder = urlParams.get('order') || 'DESC';
		fetchUnusedFiles();
	});

	function getParamFromHref(href, key) {
		try {
			return new URL(href, window.location.href).searchParams.get(key);
		} catch (err) {
			return null;
		}
	}

	function goToPage(page) {
		currentPage = Math.max(1, parseInt(page, 10) || 1);
		fetchUnusedFiles(true);
		const $panel = $('#uic-results-panel');
		if ($panel.length) {
			$('html, body').animate({ scrollTop: Math.max(0, $panel.offset().top - 60) }, 150);
		}
	}

	// First / previous / next / last links — AJAX only, no page reload.
	$(document).on('click', '#uic-results-container .tablenav-pages a', function(e) {
		e.preventDefault();
		goToPage(getParamFromHref($(this).attr('href') || '', 'paged') || 1);
	});

	// "Go to page" number box: Enter must not submit the form (full reload).
	$(document).on('keydown', '#uic-results-container input.current-page', function(e) {
		if (e.key === 'Enter' || e.which === 13) {
			e.preventDefault();
			e.stopPropagation();
			goToPage($(this).val());
		}
	});

	// -------------------------------------------------------------------------
	// Drive full scan batches from the browser when WP-Cron is unreliable.
	// -------------------------------------------------------------------------
	const $scanProgress = $('#uic-scan-progress');

	function runOneScanBatch() {
		$.ajax({
			url: codecaste_mcs_vars.ajax_url,
			type: 'POST',
			dataType: 'json',
			data: { 
				action: 'codecaste_mcs_run_scan_batch',
				nonce: codecaste_mcs_vars.rescan_nonce
			},
			success: function(resp) {
				if (!resp || !resp.success) return;
				const data = resp.data || {};

				if ($scanProgress.length && data.total_steps > 0) {
					const pct = Math.round((data.current_step / data.total_steps) * 100);
					$scanProgress.text(pct + '%  (' + data.current_phase + ')');
				}

				if (data.done) {
					window.location.reload();
				} else {
					setTimeout(runOneScanBatch, 200);
				}
			},
			error: function() {
				setTimeout(runOneScanBatch, 3000);
			}
		});
	}

	if (typeof codecaste_mcs_vars !== 'undefined' && codecaste_mcs_vars.scan_status === 'running') {
		// While a scan is running, no button is shown (see dashboard-view.php) —
		// this browser tab quietly drives batches to completion on its own.
		runOneScanBatch();
	}

	// -------------------------------------------------------------------------
	// Auto-refresh dashboard counters (in sync with background scans)
	// -------------------------------------------------------------------------
	const $statTotal  = $('#uic-stat-total-images');
	const $statUnused = $('#uic-stat-unused');

	let initialStats = {
		total: 0,
		unused: 0
	};

	if ($statTotal.length && $statUnused.length) {
		initialStats = {
			total: parseInt($statTotal.text(), 10) || 0,
			unused: parseInt($statUnused.text(), 10) || 0
		};

		// Polling cadence: fast while a scan (full or background/auto) is
		// actively running, slower while idle. Idle polling is what catches
		// a background auto-scan that WP-Cron/shutdown kicked off after the
		// user saved a post/page in another tab — previously nothing polled
		// unless a *full* rescan was in progress, so those updates only
		// appeared after a manual page reload.
		const POLL_INTERVAL_RUNNING = 2000;
		const POLL_INTERVAL_IDLE    = 8000;

		let statsPollTimer = null;
		let isPolling       = false;

		function scheduleNextPoll( delay ) {
			if ( statsPollTimer ) {
				clearTimeout( statsPollTimer );
			}
			// Don't poll a hidden/background tab — resume via the
			// visibilitychange handler below when it becomes active again.
			if ( document.hidden ) {
				return;
			}
			statsPollTimer = setTimeout( refreshDashboardStats, delay );
		}

		let refreshQueued = false;

		function setStat( $el, value ) {
			const text = String( value );
			if ( ! $el.length || $el.text() === text ) {
				return;
			}
			$el.text( text ).removeClass( 'uic-stat-flash' );
			// Force reflow so the highlight animation restarts.
			void $el[0].offsetWidth;
			$el.addClass( 'uic-stat-flash' );
		}

		function refreshDashboardStats() {
			if ( isPolling ) {
				// A request is already in flight (it may predate the change that
				// triggered this call), so run once more as soon as it finishes.
				refreshQueued = true;
				return;
			}
			isPolling = true;

			$.ajax({
				url: codecaste_mcs_vars.ajax_url,
				type: 'POST',
				dataType: 'json',
				data: {
					action: 'codecaste_mcs_get_stats',
					nonce: codecaste_mcs_vars.rescan_nonce
				},
				success: function(resp) {
					if (!resp || !resp.success) return;
					const data = resp.data || {};
					const nextStats = {
						total: parseInt(data.total_images, 10) || 0,
						unused: parseInt(data.unused_images, 10) || 0
					};

					// Refresh the grid list dynamically instead of reloading page.
					if (
						nextStats.total !== initialStats.total ||
						nextStats.unused !== initialStats.unused
					) {
						initialStats.total = nextStats.total;
						initialStats.unused = nextStats.unused;
						
						const isSearchFocused = $('#uic-search-input').is(':focus');
						const isSearchPending = searchTimeout !== null;
						if (!isSearchFocused && !isSearchPending) {
							fetchUnusedFiles(true, true);
						}
					}

					if (typeof data.last_scan_label === 'string' && data.last_scan_label) {
						$('#uic-last-scan-recency').text(data.last_scan_label);
					}
					setStat($statTotal, nextStats.total);
					setStat($statUnused, nextStats.unused);
					$('#uic-heading-count').text(nextStats.unused);
					if (typeof data.total_storage_formatted === 'string') {
						setStat($('#uic-stat-total-storage'), data.total_storage_formatted);
					}
					if (typeof data.unused_storage_formatted === 'string') {
						setStat($('#uic-stat-storage'), data.unused_storage_formatted);
					}
					// Keep polling for as long as the dashboard is open. Speed
					// up while any scan (full rescan OR a background
					// per-post/attachment/term/user auto-scan) is active, and
					// settle back to the idle cadence once things are quiet.
					const stillRunning = data.scan_status === 'running';
					scheduleNextPoll( stillRunning ? POLL_INTERVAL_RUNNING : POLL_INTERVAL_IDLE );
				},
				error: function() {
					// Keep trying at the idle cadence even after a transient error.
					scheduleNextPoll( POLL_INTERVAL_IDLE );
				},
				complete: function() {
					isPolling = false;
					if ( refreshQueued ) {
						refreshQueued = false;
						refreshDashboardStats();
					}
				}
			});
		}

		// Kick off polling immediately on page load — not only when a full
		// rescan is already flagged as running — so edits made to a post,
		// attachment, term, or user in another tab (which trigger a
		// background auto-scan) are picked up without a manual refresh.
		const initialDelay = ( typeof codecaste_mcs_vars !== 'undefined' && codecaste_mcs_vars.scan_status === 'running' )
			? POLL_INTERVAL_RUNNING
			: POLL_INTERVAL_IDLE;
		scheduleNextPoll( initialDelay );

		// When the admin comes back to this tab (e.g. after editing a post
		// elsewhere), refresh right away instead of waiting for the next
		// scheduled tick.
		document.addEventListener( 'visibilitychange', function() {
			if ( ! document.hidden ) {
				refreshDashboardStats();
			}
		} );

		// Refresh the counters and storage figures immediately after a delete
		// (single, bulk or Delete All) instead of waiting for the next poll.
		$( document ).on( 'uic:refresh-stats', function() {
			refreshDashboardStats();
		} );
	}

	// -------------------------------------------------------------------------
	// Full Rescan Maintenance Trigger
	// -------------------------------------------------------------------------
	$('#uic-btn-trigger-rescan').on('click', function(e) {
		e.preventDefault();
		const btn = $(this);

		// Prevent a double-click / repeat submit from firing a second trigger
		// while the first request is still in flight.
		if (btn.prop('disabled')) {
			return;
		}
		btn.prop('disabled', true);

		// Immediately swap the button out for a plain, non-clickable "running"
		// indicator rather than just relabeling it. There is nothing useful for
		// the user to click once a scan has been queued — presenting a button
		// here (even a disabled-looking one) invites another trigger, which is
		// exactly what previously caused two scans to run concurrently and
		// produce different, incorrect counts. The full status area (with the
		// server-rendered spinner text) takes over once the page reloads.
		btn.replaceWith(
			$('<span/>', { 'class': 'uic-scan-running-indicator', id: 'uic-btn-trigger-rescan-pending' })
				.css({ display: 'inline-flex', alignItems: 'center', gap: '8px', fontWeight: 600, color: '#2271b1' })
				.append($('<span/>', { 'class': 'spinner is-active' }).css({ float: 'none', margin: 0 }))
				.append($('<span/>').text(codecaste_mcs_vars.rescan_text || 'Full scan running…'))
		);

		$.ajax({
			url: codecaste_mcs_vars.ajax_url,
			type: 'POST',
			data: {
				action: 'codecaste_mcs_trigger_rescan',
				nonce: codecaste_mcs_vars.rescan_nonce
			},
			success: function(response) {
				const statusEl = $('#uic-rescan-status');
				if (response.success) {
					statusEl.text(response.data.message).show();
					setTimeout(function() {
						window.location.reload();
					}, 1500);
				} else {
					// Scan failed to queue — restore the real button so the user can retry,
					// instead of leaving a permanent "running" indicator for a scan that never started.
					statusEl.text(response.data ? response.data.message : 'Error queuing rescan.').show();
					$('#uic-btn-trigger-rescan-pending').replaceWith(
						$('<button/>', { type: 'button', 'class': 'button button-primary', id: 'uic-btn-trigger-rescan' })
							.text(codecaste_mcs_vars.run_full_scan_text || 'Run Full Scan')
					);
				}
			},
			error: function() {
				$('#uic-rescan-status').text('Connection error. Please try again.').show();
				$('#uic-btn-trigger-rescan-pending').replaceWith(
					$('<button/>', { type: 'button', 'class': 'button button-primary', id: 'uic-btn-trigger-rescan' })
						.text(codecaste_mcs_vars.run_full_scan_text || 'Run Full Scan')
				);
			}
		});
	});

	// -------------------------------------------------------------------------
	// Resume Failed Scan
	// -------------------------------------------------------------------------
	$('#uic-btn-resume-scan').on('click', function(e) {
		e.preventDefault();
		const btn = $(this);

		btn.prop('disabled', true).text('Resuming...');

		$.ajax({
			url: codecaste_mcs_vars.ajax_url,
			type: 'POST',
			data: {
				action: 'codecaste_mcs_resume_scan',
				nonce: codecaste_mcs_vars.rescan_nonce
			},
			success: function(response) {
				const statusEl = $('#uic-rescan-status');
				if (response.success) {
					statusEl.text(response.data.message).show();
					setTimeout(function() {
						window.location.reload();
					}, 1500);
				} else {
					btn.prop('disabled', false).text('Resume Scan');
					statusEl.text(response.data ? response.data.message : 'Error resuming scan.').show();
				}
			},
			error: function() {
				btn.prop('disabled', false).text('Resume Scan');
				$('#uic-rescan-status').text('Connection error. Please try again.').show();
			}
		});
	});

	// -------------------------------------------------------------------------
	// Delete Single Attachment
	// -------------------------------------------------------------------------
	$(document).on('click', '.uic-delete-single', function(e) {
		e.preventDefault();
		const link = $(this);
		const attachmentId = link.attr('data-id');
		const nonce = link.attr('data-nonce');
		const row = link.closest('tr');

		if (!confirm(codecaste_mcs_vars.confirm_single)) {
			return;
		}

		const originalHtml = link.html();
		link.prop('disabled', true).addClass('disabled').text(codecaste_mcs_vars.deleting_text);

		$.ajax({
			url: codecaste_mcs_vars.ajax_url,
			type: 'POST',
			data: {
				action: 'codecaste_mcs_delete_image',
				id: attachmentId,
				nonce: nonce
			},
			success: function(response) {
				if (response.success) {
					if (row.length) {
						$(document).trigger('uic:refresh-stats');
						row.css('background-color', '#ffe3e3').fadeOut(500, function() {
							row.remove();
							fetchUnusedFiles(true);
						});
					} else {
						$(document).trigger('uic:refresh-stats');
						fetchUnusedFiles(true);
					}
				} else {
					link.prop('disabled', false).removeClass('disabled').html(originalHtml);
					alert(response.data ? response.data.message : 'Deletion failed.');
				}
			},
			error: function() {
				link.prop('disabled', false).removeClass('disabled').html(originalHtml);
				alert('A connection error occurred during deletion.');
			}
		});
	});

	// -------------------------------------------------------------------------
	// Bulk Delete Action
	// -------------------------------------------------------------------------
	$('#uic-results-form').on('submit', function(e) {
		const form = $(this);
		const topAction = form.find('select[name="action"]').val();
		const bottomAction = form.find('select[name="action2"]').val();
		const action = (topAction && topAction !== '-1') ? topAction : bottomAction;

		// Never let this form do a normal submit (full page reload).
		e.preventDefault();

		if (action === 'bulk_delete') {

			const checked = form.find('input[name="attachments[]"]:checked');
			if (checked.length === 0) {
				alert(codecaste_mcs_vars.select_none);
				return;
			}

			if (!confirm(codecaste_mcs_vars.confirm_bulk)) {
				return;
			}

			const ids = [];
			checked.each(function() {
				ids.push($(this).val());
			});

			form.find('input[type="submit"]').prop('disabled', true);

			$.ajax({
				url: codecaste_mcs_vars.ajax_url,
				type: 'POST',
				data: {
					action: 'codecaste_mcs_bulk_delete',
					ids: ids,
					nonce: codecaste_mcs_vars.bulk_delete_nonce
				},
				success: function(response) {
					if (response.success) {
						$(document).trigger('uic:refresh-stats');
						alert(response.data.message);
						fetchUnusedFiles(true);
					} else {
						form.find('input[type="submit"]').prop('disabled', false);
						alert(response.data ? response.data.message : 'Bulk deletion failed.');
					}
				},
				error: function() {
					form.find('input[type="submit"]').prop('disabled', false);
					alert('A connection error occurred during bulk deletion.');
				}
			});
		}
	});

	// -------------------------------------------------------------------------
	// Delete All Action (Respects active search/filters)
	// -------------------------------------------------------------------------
	$(document).on('click', '#uic-btn-delete-all', function(e) {
		e.preventDefault();
		const count = parseInt($('#uic-stat-unused').text(), 10) || 0;
		if (count <= 0) return;

		const confirmMsg = codecaste_mcs_vars.confirm_delete_all.replace('%d', count);
		if (!confirm(confirmMsg)) {
			return;
		}

		const btn = $(this);
		btn.prop('disabled', true).text('Deleting...');

		$.ajax({
			url: codecaste_mcs_vars.ajax_url,
			type: 'POST',
			dataType: 'json',
			data: {
				action: 'codecaste_mcs_delete_all_unused',
				nonce: codecaste_mcs_vars.rescan_nonce,
				s: currentSearch,
				m: currentMonth
			},
			success: function(resp) {
				btn.prop('disabled', false).text('Delete All');
				if (resp && resp.success) {
					$(document).trigger('uic:refresh-stats');
					alert(resp.data.message);
					fetchUnusedFiles();
				} else {
					alert(resp.data ? resp.data.message : 'Delete All failed.');
				}
			},
			error: function() {
				btn.prop('disabled', false).text('Delete All');
				alert('A connection error occurred during Delete All.');
			}
		});
	});

	// -------------------------------------------------------------------------
	// Prevent checkbox click from triggering parent preview details navigation
	// -------------------------------------------------------------------------
	$(document).on('click', '.uic-grid-checkbox', function(e) {
		e.stopPropagation();
	});

	// -------------------------------------------------------------------------
	// Bulk Select Toggle (Native WordPress Media Library Grid Mode)
	// -------------------------------------------------------------------------
	$(document).on('click', '#uic-bulk-select-btn', function(e) {
		e.preventDefault();
		const $btn = $(this);
		const $grid = $('.uic-attachments-grid');
		const isSelectMode = $grid.hasClass('uic-select-mode');

		if (isSelectMode) {
			$grid.removeClass('uic-select-mode');
			$btn.text(codecaste_mcs_vars.text_bulk_select || 'Bulk select');
			$grid.find('.uic-attachment-item').removeClass('selected');
			$grid.find('.uic-grid-checkbox').prop('checked', false).trigger('change');
		} else {
			$grid.addClass('uic-select-mode');
			$btn.text(codecaste_mcs_vars.text_cancel || 'Cancel');
		}
	});

	// -------------------------------------------------------------------------
	// Open Native WordPress Attachment Details Modal Overlay
	// -------------------------------------------------------------------------
	$(document).on('click', '.uic-open-media', function(e) {
		e.preventDefault();

		const $grid = $('.uic-attachments-grid');
		if ($grid.hasClass('uic-select-mode')) {
			const $item = $(this).closest('.uic-attachment-item');
			const $checkbox = $item.find('.uic-grid-checkbox');
			const isChecked = ! $checkbox.prop('checked');
			$checkbox.prop('checked', isChecked).trigger('change');
			$item.toggleClass('selected', isChecked);
			return;
		}

		const attachmentId = parseInt($(this).attr('data-id'), 10);
		if (!attachmentId) {
			return;
		}

		const fallbackUrl = (typeof codecaste_mcs_vars !== 'undefined' && codecaste_mcs_vars.upload_url ? codecaste_mcs_vars.upload_url : 'upload.php') + '?item=' + attachmentId;

		if (typeof wp === 'undefined' || !wp.media || !wp.media.view || !wp.media.view.MediaFrame || !wp.media.view.MediaFrame.EditAttachments) {
			window.open(fallbackUrl, '_blank');
			return;
		}

		try {
			// Fetch the attachment details from WP database.
			const attachment = wp.media.attachment(attachmentId);
			attachment.fetch({
				success: function() {
					try {
						// Seed the attachments collection with our single model.
						const library = new wp.media.model.Attachments([attachment]);

						// Create a mock router to prevent Backbone navigation errors.
						const dummyRouter = _.extend({}, Backbone.Events, {
							baseUrl: function(url) {
								return '';
							},
							navigate: function(url, options) {
								// Do nothing.
							}
						});

						// Create a mock controller context for the edit frame.
						const mockController = {
							gridRouter: dummyRouter,
							browserView: {
								toolbar: {
									get: function(prop) {
										return {
											$el: {
												val: function() {
													return '';
												}
											}
										};
									}
								}
							}
						};

						// Instantiate the edit attachment details frame natively.
						const frame = new wp.media.view.MediaFrame.EditAttachments({
							model: attachment,
							library: library,
							controller: mockController
						});

						// Open the frame.
						frame.open();
					} catch (innerError) {
						console.error('Failed to open EditAttachments frame:', innerError);
						window.open(fallbackUrl, '_blank');
					}
				},
				error: function() {
					window.open(fallbackUrl, '_blank');
				}
			});
		} catch (outerError) {
			console.error('Failed to fetch attachment or instantiate frame:', outerError);
			window.open(fallbackUrl, '_blank');
		}
	});

	// -------------------------------------------------------------------------
	// Grid Checkmark Button Click Handler
	// -------------------------------------------------------------------------
	$(document).on('click', '.uic-attachment-item .check', function(e) {
		e.stopPropagation();
		e.preventDefault();
		const $item = $(this).closest('.uic-attachment-item');
		const $checkbox = $item.find('.uic-grid-checkbox');
		const isChecked = ! $checkbox.prop('checked');
		$checkbox.prop('checked', isChecked).trigger('change');
		$item.toggleClass('selected', isChecked);
	});

	// -------------------------------------------------------------------------
	// Dismiss Cron notice
	// -------------------------------------------------------------------------
	$(document).on('click', '.uic-cron-notice .notice-dismiss', function() {
		$.ajax({
			url: codecaste_mcs_vars.ajax_url,
			type: 'POST',
			data: {
				action: 'codecaste_mcs_dismiss_cron_notice',
				nonce: codecaste_mcs_vars.rescan_nonce
			}
		});
	});

	// Suggested plugins: install from WordPress.org without leaving the page.
	$(document).on('click', '.uic-install-plugin', function(e) {
		e.preventDefault();
		const $btn = $(this);
		const slug = $btn.data('slug');
		if (!slug || $btn.prop('disabled') || typeof wp === 'undefined' || !wp.updates) {
			return;
		}
		const origText = $btn.text();
		$btn.prop('disabled', true).text(codecaste_mcs_vars.plugin_installing);

		wp.updates.installPlugin({
			slug: slug,
			success: function(response) {
				if (response && response.activateUrl) {
					$btn.replaceWith(
						$('<a/>', {
							'class': 'button button-primary uic-suggested-btn',
							href: response.activateUrl,
							text: codecaste_mcs_vars.plugin_activate
						})
					);
				} else {
					$btn.prop('disabled', false).text(origText);
				}
			},
			error: function() {
				$btn.prop('disabled', false).text(origText);
				$btn.closest('.uic-suggested-card').find('.uic-suggested-error').remove();
				$('<p class="uic-suggested-error"/>').text(codecaste_mcs_vars.plugin_failed).insertAfter($btn.closest('.uic-suggested-actions'));
			}
		});
	});


});


// -------------------------------------------------------------------------
// Instant tab switching (no page reload)
// -------------------------------------------------------------------------
jQuery(function($) {
	const $tabs = $('.uic-tabs .nav-tab[data-uic-tab]');
	if (!$tabs.length || !$('#uic-panel-plugins').length) {
		return;
	}

	function showTab(tab) {
		$tabs.removeClass('nav-tab-active').filter('[data-uic-tab="' + tab + '"]').addClass('nav-tab-active');
		$('.uic-unused-only').toggleClass('uic-tab-hidden', tab !== 'unused');
		$('#uic-panel-plugins').toggleClass('uic-tab-hidden', tab !== 'plugins');
	}

	const initialTab = new URLSearchParams(window.location.search).get('tab') === 'plugins' ? 'plugins' : 'unused';
	showTab(initialTab);

	$tabs.on('click', function(e) {
		// Let ctrl/cmd/middle-click open in a new tab as usual.
		if (e.ctrlKey || e.metaKey || e.shiftKey || e.which === 2) {
			return;
		}
		e.preventDefault();
		const tab = $(this).data('uic-tab');
		showTab(tab);
		if (window.history && history.replaceState) {
			history.replaceState(null, '', this.href);
		}
	});
});


// -------------------------------------------------------------------------
// "Separate Menus" switch (CodeCaste menu folder)
// -------------------------------------------------------------------------
jQuery(function($) {
	$(document).on('change', '#uic-toggle-menu-folder', function() {
		const $box = $(this);
		if (typeof codecaste_mcs_vars === 'undefined') {
			return;
		}
		$box.prop('disabled', true);
		$.ajax({
			url: codecaste_mcs_vars.ajax_url,
			type: 'POST',
			dataType: 'json',
			data: {
				action: 'codecaste_mcs_toggle_menu_folder',
				nonce: codecaste_mcs_vars.rescan_nonce,
				ungroup: $box.is(':checked') ? '1' : '0'
			},
			success: function(resp) {
				if (resp && resp.success && resp.data && resp.data.redirect) {
					// Reload on the page's new location so the sidebar menu updates.
					window.location.href = resp.data.redirect;
					return;
				}
				$box.prop('checked', !$box.is(':checked')).prop('disabled', false);
				alert(resp && resp.data && resp.data.message ? resp.data.message : 'Unable to change the menu setting.');
			},
			error: function() {
				$box.prop('checked', !$box.is(':checked')).prop('disabled', false);
				alert('A connection error occurred.');
			}
		});
	});
});
