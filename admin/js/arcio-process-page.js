/* global arcioProcessPageData, arcioData */
jQuery( function ( $ ) {
	'use strict';

	const strings = arcioProcessPageData.i18n;
	const rows = $( '.arcio-post-row' );
	const checks = rows.find( '.arcio-post-checkbox' );
	const selectAll = $( '#arcio-select-all' );
	const button = $( '#arcio-process-btn' );
	const results = $( '#arcio-process-results' );
	const details = $( '#arcio-result-details' );
	const progress = $( '#arcio-process-progress' );
	let quota = arcioProcessPageData.quota;
	let filter = 'all';
	let busy = false;
	let retry = [];

	function rowFor( id ) {
		return $( '.arcio-post-row[data-post-id="' + id + '"]' );
	}

	function refresh() {
		const visible = rows.filter( function () {
			const done = this.dataset.status === 'done';
			return filter === 'all' || ( filter === 'done' ? done : ! done );
		} );
		rows.not( visible ).hide().find( ':checkbox' ).prop( 'checked', false );
		visible.show();
		const count = visible.find( ':checkbox:checked' ).length;
		const complete = rows.filter( '[data-status="done"]' ).length;
		const limit = quota.remaining <= 0;
		const disabled = busy || limit || ! arcioProcessPageData.connected;
		$( '[data-filter="done"] .arcio-filter-count' ).text( complete );
		$( '[data-filter="unprocessed"] .arcio-filter-count' ).text( rows.length - complete );
		$( '.arcio-filter-btn' ).prop( 'disabled', busy );
		checks.prop( 'disabled', disabled );
		selectAll.prop( {
			disabled: disabled || ! visible.length,
			checked: count > 0 && count === visible.length,
			indeterminate: count > 0 && count < visible.length
		} );
		$( '#arcio-selected-summary' ).toggle( count > 0 ).text( strings.selected + ' ' + count );
		button.prop( 'disabled', disabled || ! count );
		$( '#arcio-process-status' ).text( limit ? strings.capped :
			( count > quota.remaining ? strings.limited.replace( '%d', quota.remaining ) : '' ) );
		$( '.arcio-quota-count' ).toggleClass( 'arcio-quota-maxed', limit )
			.text( strings.balance.replace( '%1$d', quota.remaining ).replace( '%2$d', quota.limit ) );
		$( '.arcio-quota-fill' ).css( 'width', Math.min( 100, Math.round( 100 * quota.used / quota.limit ) ) + '%' );
	}

	$( '.arcio-filter-btn' ).on( 'click', function () {
		if ( busy ) { return; }
		filter = this.dataset.filter;
		$( '.arcio-filter-btn' ).removeClass( 'is-active' ).attr( 'aria-pressed', 'false' );
		$( this ).addClass( 'is-active' ).attr( 'aria-pressed', 'true' );
		refresh();
	} );

	selectAll.on( 'change', function () {
		checks.filter( function () {
			return ! this.disabled && $( this ).closest( '.arcio-post-row' ).css( 'display' ) !== 'none';
		} ).prop( 'checked', this.checked );
		refresh();
	} );
	checks.on( 'change', refresh );
	button.on( 'click', function () {
		run( checks.filter( ':checked' ).map( function () { return Number( this.value ); } ).get() );
	} );
	$( '#arcio-retry' ).on( 'click', function () {
		const ids = retry.slice();
		$( '[data-filter="all"]' ).trigger( 'click' );
		run( ids );
	} );
	$( '#arcio-process-again' ).on( 'click', function () {
		results.hide();
		checks.prop( 'checked', false );
		refresh();
		$( '.arcio-filter-btn.is-active' ).trigger( 'focus' );
	} );

	async function request( id, preparing ) {
		try {
			const response = await $.ajax( {
				url: arcioData.ajaxUrl,
				method: 'POST',
				dataType: 'json',
				data: {
					action: preparing ? 'arcio_reindex_post' : 'arcio_process_single_post',
					nonce: preparing ? arcioData.nonces.index : arcioData.nonces.process,
					only_if_stale: preparing ? 1 : 0,
					post_id: id
				}
			} );
			if ( response && response.data && typeof response.success === 'boolean' ) {
				return response;
			}
		} catch ( error ) {
			const response = error.responseJSON;
			if ( response && response.data && response.data.message ) {
				return { success: false, data: response.data };
			}
		}
		// The server may have finished even if a browser lost the response.
		// Do not automatically repeat an analysis with an unknown outcome.
		return { success: false, uncertain: true, data: { message: strings.request } };
	}

	function showResult( id, label, message, failed ) {
		const row = rowFor( id );
		row.removeClass( 'is-processing' ).toggleClass( 'is-error', failed );
		row.find( '.arcio-post-result-col' ).text( label );
		if ( message ) {
			const title = row.find( '.arcio-post-title a' ).text().trim();
			const item = $( '<li>' ).toggleClass( 'is-error', failed );
			item.append( $( '<strong>' ).text( title ), document.createTextNode( ' — ' + message ) );
			details.append( item );
		}
	}

	async function run( ids ) {
		if ( busy || ! arcioProcessPageData.connected || ! ids.length || quota.remaining <= 0 ) { return; }
		busy = true;
		retry = [];
		const ready = [];
		const indexed = new Set();
		let analyzed = 0;
		let suggestions = 0;
		let failed = 0;
		let deferred = 0;
		let stop = false;
		refresh();
		results.hide();
		details.empty();
		progress.show();
		$( '#arcio-process-bar' ).css( 'width', '0%' );
		$( '#stage-index, #stage-analyze' ).removeClass( 'is-complete is-active' );
		for ( const id of ids ) {
			rowFor( id ).removeClass( 'is-error is-done' ).find( '.arcio-post-result-col' ).empty();
		}

		try {
			// Prepare all selected destinations first, including when only one credit remains.
			for ( const preparing of [ true, false ] ) {
				const queue = preparing ? ids : ready;
				const stage = $( preparing ? '#stage-index' : '#stage-analyze' );
				const label = preparing ? strings.prepare : strings.analyze;
				stage.addClass( 'is-active' );
				for ( const [ index, id ] of queue.entries() ) {
					if ( stop || ( ! preparing && quota.remaining <= 0 ) ) {
						deferred += queue.length - index;
						break;
					}
					const row = rowFor( id );
					row.addClass( 'is-processing' );
					$( '#arcio-process-progress-text' ).text( label + ' · ' + ( index + 1 ) + ' / ' + queue.length );
					const response = await request( id, preparing );
					const data = response.data;
					if ( data.quota ) { quota = data.quota; }
					if ( data.indexed ) { indexed.add( id ); }
					if ( ! response.success ) {
						const capped = data.error_code === 'arcio_monthly_limit_reached';
						if ( capped ) {
							deferred++;
						} else {
							failed++;
							if ( ! response.uncertain ) { retry.push( id ); }
						}
						showResult( id, capped ? strings.deferred : strings.failed, data.message || strings.request, ! capped );
						stop = Boolean( response.uncertain || data.limit_reached || data.error_code === 'relay_rate_limited' );
					} else if ( preparing ) {
						ready.push( id );
						showResult( id, strings.ready, '', false );
					} else if ( data.analyzed ) {
						analyzed++;
						suggestions += Number( data.suggestions || 0 );
						row.attr( 'data-status', 'done' ).addClass( 'is-done' );
						row.find( '.arcio-pill' ).attr( 'class', 'arcio-pill arcio-pill-done' ).text( strings.done );
						showResult( id, strings.new + ' ' + data.suggestions, data.notice, false );
					} else {
						deferred++;
						showResult( id, strings.deferred, data.notice, false );
					}
					const percent = ( preparing ? 0 : 50 ) + 50 * ( index + 1 ) / queue.length;
					$( '#arcio-process-bar' ).css( 'width', Math.round( percent ) + '%' );
				}
				stage.removeClass( 'is-active' ).addClass( 'is-complete' );
			}
		} finally {
			progress.hide();
			checks.prop( 'checked', false );
			busy = false;
			refresh();
			$( '#arcio-results-summary' ).text( [
				strings.indexed + ' ' + indexed.size,
				strings.completed + ' ' + analyzed,
				strings.new + ' ' + suggestions,
				strings.failed + ' ' + failed,
				strings.deferred + ' ' + deferred
			].join( '  ·  ' ) );
			$( '#arcio-retry' ).toggle( retry.length > 0 && quota.remaining > 0 );
			$( '#arcio-post-run-nudge' ).toggle( suggestions > 0 && ! failed && quota.remaining <= 2 );
			results.show();
			$( '#arcio-results-title' ).trigger( 'focus' );
		}
	}

	refresh();
} );
