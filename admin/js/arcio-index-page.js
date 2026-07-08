jQuery( function ( $ ) {

	// ── Helpers ───────────────────────────────────────────────────────────────
	function setRowFresh( postId ) {
		var row = $( '#index-row-' + postId );
		if ( ! row.length ) return;
		row.find( 'td:nth-child(5)' ).html(
			'<span class="arcio-status-badge arcio-status-applied">' + arcioIndexPageData.i18n.fresh + '</span>'
		);
		row.find( 'td:nth-child(4)' ).text( arcioIndexPageData.i18n.justNow );
		row.find( '.arcio-reindex-btn' ).text( arcioIndexPageData.i18n.reindex ).prop( 'disabled', false );
	}

	function setRowError( postId, message ) {
		var row = $( '#index-row-' + postId );
		if ( ! row.length ) return;
		var label = arcioIndexPageData.i18n.error;
		var badge = $( '<span>' )
			.css( { color: '#d63638', cursor: 'default' } )
			.text( label + ' ⓘ' );
		if ( message ) {
			badge.attr( 'title', message );
		}
		row.find( 'td:nth-child(5)' ).empty().append( badge );
		row.find( '.arcio-reindex-btn' ).text( arcioIndexPageData.i18n.reindex ).prop( 'disabled', false );
	}

	function indexPost( postId, onDone ) {
		$.post(
			arcioData.ajaxUrl,
			{
				action:  'arcio_reindex_post',
				nonce:   arcioData.nonces.index,
				post_id: postId,
			},
			function ( response ) {
				if ( response.success ) {
					setRowFresh( postId );
				} else {
					setRowError( postId, response.data && response.data.message ? response.data.message : '' );
				}
				onDone( response.success );
			}
		).fail( function () {
			setRowError( postId );
			onDone( false );
		} );
	}

	// ── Confirmation dialog for Index Next 10 ────────────────────────────────
	function showIndexConfirm( postCount, onConfirm ) {
		var message =
			arcioIndexPageData.i18n.indexConfirmTitle + '\n' +
			'────────────────────────────\n' +
			arcioIndexPageData.i18n.postsToIndex + ' ' + postCount + '\n\n' +
			arcioIndexPageData.i18n.indexQuotaNote + '\n\n' +
			arcioIndexPageData.i18n.proceedWithIndexing;

		if ( window.confirm( message ) ) {
			onConfirm();
		}
	}

	// ── Batch "Index Next 10" ─────────────────────────────────────────────────
	$( '#arcio-index-next' ).on( 'click', function () {
		var btn = $( this );
		var needsIndexing = parseInt( $( '.arcio-post-index' ).data( 'needs-indexing' ), 10 ) || 10;
		var batchSize = Math.min( needsIndexing, 10 );

		showIndexConfirm( batchSize, function () {
			btn.prop( 'disabled', true );
			$( '#arcio-index-status' ).text( arcioIndexPageData.i18n.fetchingPosts );

			// Step 1: ask the server which posts need indexing.
			$.post(
				arcioData.ajaxUrl,
				{
					action: 'arcio_start_indexing',
					nonce:  arcioData.nonces.index,
				},
				function ( response ) {
					if ( ! response.success ) {
						$( '#arcio-index-status' ).text( response.data.message || arcioIndexPageData.i18n.errorDot );
						btn.prop( 'disabled', false );
						return;
					}

					var postIds   = response.data.post_ids.slice();
					var total     = postIds.length;
					var processed = 0;

					$( '#arcio-index-progress' ).show();
					$( '#index-progress-bar' ).css( 'width', '0%' );
					$( '#index-progress-text' ).text( '0 / ' + total + ' ' + arcioIndexPageData.i18n.postsIndexed );
					$( '#arcio-index-status' ).text( response.data.message );

					// Step 2: index each post one at a time so requests are visible
					// in the browser and timeouts are per-post, not per-batch.
					function indexNext() {
						if ( postIds.length === 0 ) {
							$( '#arcio-index-status' ).text( arcioIndexPageData.i18n.indexingComplete );
							btn.prop( 'disabled', false );
							return;
						}

						var postId = postIds.shift();
						$( '#arcio-index-status' ).text(
							arcioIndexPageData.i18n.indexingPost + ' ' + postId +
							' (' + ( processed + 1 ) + '/' + total + ')…'
						);

						indexPost( postId, function () {
							processed++;
							var pct = Math.round( ( processed / total ) * 100 );
							$( '#index-progress-bar' ).css( 'width', pct + '%' );
							$( '#index-progress-text' ).text(
								processed + ' / ' + total + ' ' + arcioIndexPageData.i18n.postsIndexed
							);
							indexNext();
						} );
					}

					indexNext();
				}
			);
		} );
	} );

	// ── Per-row re-index ──────────────────────────────────────────────────────
	$( document ).on( 'click', '.arcio-reindex-btn', function () {
		var btn    = $( this );
		var postId = btn.data( 'post-id' );
		var row    = $( '#index-row-' + postId );

		btn.prop( 'disabled', true ).text( arcioIndexPageData.i18n.indexing );
		row.find( 'td:nth-child(5)' ).html( '<span style="color:#646970">' + arcioIndexPageData.i18n.working + '</span>' );

		indexPost( postId, function () {} );
	} );

} );
