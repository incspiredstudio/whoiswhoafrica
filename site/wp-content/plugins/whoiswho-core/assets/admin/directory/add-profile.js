/**
 * Add profile screen (issue 798, REQ-209): choose the photo or logo from the media library, and switch between Person and
 * Organisation in place (REQ-004, REQ-005). Each kind's own fields sit in a fieldset; the one not chosen is disabled and hidden,
 * so its controls are not submitted. Without JavaScript the server renders the chosen kind the same way.
 *
 * Opens the WordPress media modal limited to images, writes the chosen attachment id into the hidden image field and shows a
 * preview and the file name. Remove clears them. The server checks the file type and licence either way.
 */
( function () {
	'use strict';

	function parts( button ) {
		var form = button.closest( 'form' );
		if ( ! form ) {
			return null;
		}
		return {
			input: form.querySelector( 'input[name="image_id"]' ),
			label: form.querySelector( '.wiw-add-image-name' ),
			slot: form.querySelector( '.wiw-image-preview-slot' ),
		};
	}

	function pick( button ) {
		var found = parts( button );
		if ( ! found || ! found.input || ! window.wp || ! window.wp.media ) {
			return;
		}
		var frame = window.wp.media( {
			title: button.textContent,
			library: { type: [ 'image/jpeg', 'image/png', 'image/webp' ] },
			button: { text: button.textContent },
			multiple: false,
		} );
		frame.on( 'select', function () {
			var attachment = frame.state().get( 'selection' ).first().toJSON();
			found.input.value = attachment.id;
			if ( found.label ) {
				found.label.textContent = attachment.filename || attachment.title;
			}
			if ( found.slot ) {
				var sizes = attachment.sizes || {};
				var thumb = sizes.thumbnail || sizes.medium || sizes.full || { url: attachment.url };
				var img = document.createElement( 'img' );
				img.className = 'wiw-image-preview';
				img.src = thumb.url;
				img.alt = '';
				found.slot.replaceChildren( img );
			}
		} );
		frame.open();
	}

	function clear( button ) {
		var found = parts( button );
		if ( ! found || ! found.input ) {
			return;
		}
		found.input.value = '';
		if ( found.label ) {
			found.label.textContent = 'Nothing chosen';
		}
		if ( found.slot ) {
			found.slot.replaceChildren();
		}
	}

	document.addEventListener( 'click', function ( event ) {
		var target = event.target;
		if ( ! ( target instanceof Element ) ) {
			return;
		}
		var choose = target.closest( '.wiw-add-image-pick' );
		if ( choose ) {
			event.preventDefault();
			pick( choose );
			return;
		}
		var drop = target.closest( '.wiw-add-image-clear' );
		if ( drop ) {
			event.preventDefault();
			clear( drop );
		}
	} );

	function showKind( form, kind ) {
		form.querySelectorAll( 'fieldset[data-wiw-kind]' ).forEach( function ( set ) {
			var on = set.getAttribute( 'data-wiw-kind' ) === kind;
			set.disabled = ! on;
			set.hidden = ! on;
		} );
	}

	document.addEventListener( 'change', function ( event ) {
		var target = event.target;
		if ( target instanceof HTMLInputElement && 'wiw_kind' === target.name && target.form ) {
			showKind( target.form, target.value );
		}
	} );

	document.querySelectorAll( 'input[name="wiw_kind"]:checked' ).forEach( function ( radio ) {
		if ( radio.form ) {
			showKind( radio.form, radio.value );
		}
	} );
}() );
