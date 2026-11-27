/**
 * Smart Payment Recovery admin screen.
 *
 * Left and Right arrow keys move focus between the tab links. Tabs are plain links, so
 * Enter or Space on the focused link opens it as usual. Nothing here reads or writes page data.
 */
( function () {
	'use strict';

	var nav = document.querySelector( '.wcspr-admin .wcspr-tabs' );

	if ( ! nav ) {
		return;
	}

	nav.addEventListener( 'keydown', function ( event ) {
		var key = event.key;

		if ( 'ArrowLeft' !== key && 'ArrowRight' !== key ) {
			return;
		}

		var links = Array.prototype.slice.call( nav.querySelectorAll( 'a.nav-tab' ) );
		var index = links.indexOf( document.activeElement );

		if ( index < 0 ) {
			return;
		}

		var step = 'ArrowRight' === key ? 1 : -1;
		var next = links[ ( index + step + links.length ) % links.length ];

		event.preventDefault();
		next.focus();
	} );
}() );
