/* PuffinMail: remember the email typed at the classic checkout so an abandoned cart can be recovered. */
( function ( $, config ) {
	if ( ! config ) {
		return;
	}
	var last = '';
	var pattern = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;

	function capture() {
		var email = String( $( '#billing_email' ).val() || '' ).trim().toLowerCase();
		if ( email === last || ! pattern.test( email ) ) {
			return;
		}
		last = email;
		$.post( config.ajaxUrl, { action: 'puffinmail_capture_email', nonce: config.nonce, email: email } );
	}

	$( document.body ).on( 'change blur', '#billing_email', capture );
	$( capture );
} )( window.jQuery, window.puffinmailCheckout );
