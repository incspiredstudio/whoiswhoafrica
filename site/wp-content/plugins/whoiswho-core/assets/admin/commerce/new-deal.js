/**
 * New sponsored story (REQ-269): "Existing customer" or "New customer" shows only that block, and the hidden block's fields are not
 * sent. Without the script both blocks show and the server reads the chosen one.
 */
( function () {
	'use strict';

	var radios = document.querySelectorAll( '[data-wiw-customer-mode]' );
	if ( 0 === radios.length ) {
		return;
	}

	function show() {
		var chosen = document.querySelector( '[data-wiw-customer-mode]:checked' );
		var mode = chosen ? chosen.value : 'existing';
		document.querySelectorAll( '[data-wiw-customer-block]' ).forEach( function ( block ) {
			var on = block.getAttribute( 'data-wiw-customer-block' ) === mode;
			block.hidden = ! on;
			block.querySelectorAll( 'input, select, textarea' ).forEach( function ( field ) {
				field.disabled = ! on;
			} );
		} );
	}

	radios.forEach( function ( radio ) {
		radio.addEventListener( 'change', show );
	} );
	show();
}() );
