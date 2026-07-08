jQuery( function ( $ ) {

	var allPosts   = arcioProcessPageData.allPosts;
	var quota      = arcioProcessPageData.quota;
	var isPremium  = quota.is_premium;
	var remaining  = isPremium ? Infinity : parseInt( quota.remaining, 10 );
	var currentFilter = 'all';

	// Only ever link to http(s) URLs — rejects javascript: and other schemes.
	function safeHttpUrl( url ) {
		return ( typeof url === 'string' && /^https?:\/\//i.test( url ) ) ? url : '';
	}

	// ── Filter tabs ──────────────────────────────────────────────────────────
	$( '.arcio-filter-btn' ).on( 'click', function () {
		$( '.arcio-filter-btn' ).removeClass( 'is-active' );
		$( this ).addClass( 'is-active' );
		currentFilter = $( this ).data( 'filter' );
		applyFilter();
	} );

	function applyFilter() {
		$( '.arcio-post-row' ).each( function () {
			var status = $( this ).data( 'status' );
			var show   = ( currentFilter === 'all' ) ||
			             ( currentFilter === 'unprocessed' && status !== 'done' ) ||
			             ( currentFilter === 'done' && status === 'done' );
			$( this ).toggle( show );
		} );
		updateSelectAllState();
	}

	// ── Select all ───────────────────────────────────────────────────────────
	$( '#arcio-select-all' ).on( 'change', function () {
		var checked = $( this ).is( ':checked' );
		$( '.arcio-post-row:visible .arcio-post-checkbox:not(:disabled)' ).prop( 'checked', checked );
		updateActionBar();
	} );

	$( document ).on( 'change', '.arcio-post-checkbox', function () {
		updateSelectAllState();
		updateActionBar();
	} );

	function updateSelectAllState() {
		var visible   = $( '.arcio-post-row:visible .arcio-post-checkbox:not(:disabled)' );
		var checked   = visible.filter( ':checked' );
		var allCheck  = $( '#arcio-select-all' );
		allCheck.prop( 'indeterminate', checked.length > 0 && checked.length < visible.length );
		allCheck.prop( 'checked', visible.length > 0 && checked.length === visible.length );
	}

	function getSelectedIds() {
		return $( '.arcio-post-checkbox:checked' ).map( function () {
			return parseInt( $( this ).val(), 10 );
		} ).get();
	}

	function updateActionBar() {
		var ids         = getSelectedIds();
		var count       = ids.length;
		var btn         = $( '#arcio-process-btn' );
		var summary     = $( '#arcio-selected-summary' );
		var statusText  = $( '#arcio-process-status' );
		if ( count === 0 ) {
			summary.hide();
			btn.prop( 'disabled', quota.limit_reached );
			btn.text( arcioProcessPageData.i18n.processSelectedPosts );
			statusText.text( '' );
			return;
		}

		summary.show().text(
			count + ' ' + arcioProcessPageData.i18n.postsSelected
		);

		if ( ! isPremium && count > remaining ) {
			btn.text( arcioProcessPageData.i18n.processSelectedPosts );
			btn.prop( 'disabled', remaining === 0 );
			statusText.html(
				'<span style="color:#996800">⚠ ' +
				arcioProcessPageData.i18n.only + ' ' + remaining + ' ' +
				arcioProcessPageData.i18n.ofThe + ' ' + count + ' ' +
				arcioProcessPageData.i18n.selectedPostsWillBeProcessed +
				( safeHttpUrl( quota.upgrade_url ) ? ' ' + $('<a>').attr('href', safeHttpUrl( quota.upgrade_url )).text(arcioProcessPageData.i18n.upgradeForUnlimited)[0].outerHTML : '' ) +
				'</span>'
			);
		} else {
			btn.text(
				arcioProcessPageData.i18n.process + ' ' + count +
				' ' + arcioProcessPageData.i18n.posts
			);
			btn.prop( 'disabled', false );
			statusText.text( '' );
		}
	}

	// ── Run pipeline ─────────────────────────────────────────────────────────
	var totalSuggestions = 0;
	var processedCount   = 0;

	$( '#arcio-process-btn' ).on( 'click', function () {
		var ids = getSelectedIds();
		if ( ! ids.length ) {
			alert( arcioProcessPageData.i18n.selectAtLeastOne );
			return;
		}

		// Cap to remaining quota for free users.
		if ( ! isPremium && ids.length > remaining ) {
			ids = ids.slice( 0, remaining );
		}

		startProcessing( ids );
	} );

	$( '#arcio-process-again' ).on( 'click', function () {
		$( '#arcio-process-results' ).hide();
		$( '.arcio-post-checkbox' ).prop( 'checked', false );
		updateActionBar();
		updateSelectAllState();
		window.scrollTo( { top: 0, behavior: 'smooth' } );
	} );

	function startProcessing( ids ) {
		totalSuggestions = 0;
		processedCount   = 0;

		$( '#arcio-process-btn' ).prop( 'disabled', true );
		$( '.arcio-post-checkbox' ).prop( 'disabled', true );
		$( '#arcio-process-progress' ).show();
		$( '#arcio-process-results' ).hide();
		$( '#arcio-process-bar' ).css( 'width', '0%' );
		$( '#stage-index, #stage-analyze' ).removeClass( 'is-active is-complete' );

		var total = ids.length;

		function processNext( queue ) {
			if ( ! queue.length ) {
				onAllDone( total );
				return;
			}

			var postId = queue.shift();
			var row    = $( '[data-post-id="' + postId + '"]' );

			row.addClass( 'is-processing' );
			$( '#result-' + postId ).html( '<span class="arcio-pill arcio-pill-processing">' + arcioProcessPageData.i18n.processing + '</span>' );

			// Stage 1 visual.
			$( '#stage-index' ).addClass( 'is-active' ).removeClass( 'is-complete' );
			$( '#stage-analyze' ).removeClass( 'is-active is-complete' );
			$( '#arcio-process-progress-text' ).text(
				arcioProcessPageData.i18n.processingPost + ' ' +
				( processedCount + 1 ) + ' ' + arcioProcessPageData.i18n.of + ' ' + total + '…'
			);

			$.post(
				arcioData.ajaxUrl,
				{
					action:   'arcio_process_single_post',
					nonce:    arcioData.nonces.process,
					post_id:  postId,
				},
				function ( response ) {
					processedCount++;
					var pct = Math.round( ( processedCount / total ) * 100 );
					$( '#arcio-process-bar' ).css( 'width', pct + '%' );

					if ( response.success ) {
						var data = response.data;

						// Animate stages.
						if ( data.indexed ) {
							$( '#stage-index' ).addClass( 'is-complete' ).removeClass( 'is-active' );
						} else {
							$( '#stage-index' ).addClass( 'is-complete' ).removeClass( 'is-active' );
						}
						$( '#stage-analyze' ).addClass( 'is-complete' ).removeClass( 'is-active' );

						totalSuggestions += ( data.suggestions || 0 );
						row.removeClass( 'is-processing' ).addClass( 'is-done' );
						row.data( 'status', 'done' );
						var suggText = data.suggestions
							? data.suggestions + ' ' + arcioProcessPageData.i18n.suggestions
							: arcioProcessPageData.i18n.noNewSuggestions;
						$( '#result-' + postId ).html(
							'<span style="color:#00a32a;font-size:12px">&#10003; ' + suggText + '</span>'
						);

						// Update quota display if free user.
						if ( ! isPremium && data.quota ) {
							remaining = data.quota.is_premium ? Infinity : parseInt( data.quota.remaining, 10 );
							updateQuotaBar( data.quota );
						}

					} else {
						var errData = response.data || {};
						row.removeClass( 'is-processing' ).addClass( 'is-error' );
						var msg = errData.message || arcioProcessPageData.i18n.error;
						$( '#result-' + postId ).empty().append(
							$( '<span>' )
								.css( { color: '#d63638', 'font-size': '12px' } )
								.attr( 'title', msg )
								.text( '✗ ' + arcioProcessPageData.i18n.failed )
						);

						if ( errData.limit_reached ) {
							onLimitReached( errData.upgrade_url );
							return; // Stop processing.
						}
					}

					processNext( queue );
				}
			).fail( function () {
				processedCount++;
				row.removeClass( 'is-processing' ).addClass( 'is-error' );
				$( '#result-' + postId ).html( '<span style="color:#d63638;font-size:12px">&#10007; ' + arcioProcessPageData.i18n.requestFailed + '</span>' );
				processNext( queue );
			} );
		}

		processNext( ids.slice() );
	}

	function onAllDone( total ) {
		$( '#arcio-process-progress' ).hide();
		$( '#arcio-process-results' ).show();

		var summary = total + ' ' + arcioProcessPageData.i18n.postsProcessed;
		if ( totalSuggestions > 0 ) {
			summary += ' &mdash; <strong>' + totalSuggestions + ' ' + arcioProcessPageData.i18n.newLinkSuggestions + '</strong>';
		} else {
			summary += ' &mdash; ' + arcioProcessPageData.i18n.noLinkSuggestions;
		}
		$( '#arcio-results-summary' ).html( summary );

		// Show upgrade nudge only if posts were processed and user is free.
		if ( ! isPremium && totalSuggestions > 0 ) {
			$( '#arcio-post-run-nudge' ).show();
		}

		$( '#arcio-process-btn' ).prop( 'disabled', false );
		$( '.arcio-post-checkbox:not([disabled])' ).prop( 'disabled', false );
		window.scrollTo( { top: $( '#arcio-process-results' ).offset().top - 40, behavior: 'smooth' } );
	}

	function onLimitReached( upgradeUrl ) {
		$( '#arcio-process-progress' ).hide();
		$( '#arcio-process-results' ).show();

		var msg = arcioProcessPageData.i18n.monthlyLimitReached;
		var safeUpgradeUrl = safeHttpUrl( upgradeUrl );
		if ( safeUpgradeUrl ) {
			msg += ' ' + $('<a>').attr('href', safeUpgradeUrl).text(arcioProcessPageData.i18n.upgradeToProUnlimited)[0].outerHTML;
		}
		$( '#arcio-results-summary' ).html( msg );
		$( '#arcio-process-btn' ).prop( 'disabled', true );
	}

	function updateQuotaBar( q ) {
		var bar = $( '#arcio-quota-bar' );
		if ( ! bar.length ) return;

		var used    = parseInt( q.used, 10 );
		var limit   = parseInt( q.limit, 10 );
		var pct     = Math.min( 100, Math.round( ( used / limit ) * 100 ) );

		bar.find( '.arcio-quota-fill' ).css( 'width', pct + '%' );
		bar.find( '.arcio-quota-count' ).text(
			( limit - used ) + ' ' + arcioProcessPageData.i18n.of + ' ' + limit +
			' ' + arcioProcessPageData.i18n.freePostsRemainingThisMonth
		);
	}

} );
