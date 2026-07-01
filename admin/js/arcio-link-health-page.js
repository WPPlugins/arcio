jQuery( function ( $ ) {
	$( '.arcio-analyze-single' ).on( 'click', function () {
		var btn    = $( this );
		var postId = btn.data( 'post-id' );

		btn.prop( 'disabled', true ).text( arcioLinkHealthData.i18n.analyzing );

		$.post(
			arcioData.ajaxUrl,
			{
				action:   'arcio_start_analysis',
				nonce:    arcioData.nonces.analyze,
				post_ids: [ postId ],
			},
			function ( response ) {
				if ( response.success ) {
					btn.text( arcioLinkHealthData.i18n.queued );
				} else {
					btn.prop( 'disabled', false ).text( arcioLinkHealthData.i18n.analyze );
					alert( response.data.message || arcioLinkHealthData.i18n.errorStarting );
				}
			}
		);
	} );
} );
