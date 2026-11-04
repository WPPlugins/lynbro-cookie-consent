/**
 * Lynbro shared admin behaviour.
 *
 * Canonical source: plugins/_shared/lynbro-core/. One job only: ask before a
 * destructive submit. The message is an attribute rather than a string in here
 * so it arrives already translated, and the handler is a real script rather
 * than an onsubmit="" attribute so nothing plugin-authored sits in the markup.
 */
( function () {
	'use strict';

	document.addEventListener(
		'submit',
		function ( event ) {
			var form = event.target;

			if ( ! form || ! form.getAttribute ) {
				return;
			}

			var message = form.getAttribute( 'data-lynbro-confirm' );

			if ( message && ! window.confirm( message ) ) {
				event.preventDefault();
			}
		},
		true
	);
}() );
