/**
 * Awards > Nominations (REQ-267, REQ-202, REQ-031). Progressive enhancement: the screen works without it.
 *
 *  - Add profile to nominations: the search box becomes a type-ahead combobox. It asks the server (admin AJAX, with its nonce)
 *    for at most ten profiles as you type, lists them in a listbox (up and down arrows, Enter, Escape, click), says how many
 *    matched in a live region, and shows the picked profile as a card with Change. It warns when the profile is not reviewed yet
 *    and, once a category is chosen too, when the profile is already nominated in it. With no match it offers Create profile.
 *  - Filters: choosing an award group narrows the category select to that group's categories.
 *  - Rows: the Nominated / Winner control and the Live switch save with one click without a reload; the answer, or the refusal
 *    (for example Live for a profile that is not reviewed), shows in the row. Without the answer the form posts as normal.
 */
( function () {
	'use strict';

	function post( url, fields ) {
		var body = new window.FormData();
		Object.keys( fields ).forEach( function ( key ) {
			body.append( key, fields[ key ] );
		} );
		return window
			.fetch( url, { method: 'POST', body: body, credentials: 'same-origin', headers: { Accept: 'application/json' } } )
			.then( function ( response ) {
				if ( ! response.ok ) {
					throw new Error( 'HTTP ' + response.status );
				}
				return response.json();
			} );
	}

	/* ------------------------------------------------------------ Type-ahead profile search. */

	function setupPicker( form ) {
		var box = form.querySelector( '[data-wiw-picker]' );
		var input = box ? box.querySelector( '[role="combobox"]' ) : null;
		var list = box ? box.querySelector( '[role="listbox"]' ) : null;
		var status = box ? box.querySelector( '[data-wiw-picker-status]' ) : null;
		if ( ! box || ! input || ! list || ! status ) {
			return;
		}
		var picked = form.querySelector( '[data-wiw-picked]' );
		var unreviewed = form.querySelector( '[data-wiw-unreviewed]' );
		var none = form.querySelector( '[data-wiw-none]' );
		var create = form.querySelector( '[data-wiw-create]' );
		var category = form.querySelector( '[data-wiw-category]' );
		var duplicate = form.querySelector( '[data-wiw-duplicate]' );
		var url = box.getAttribute( 'data-ajax-url' );
		var results = [];
		var active = -1;
		var timer = 0;
		var asked = 0;
		var pending = '';
		var shown = '';
		var combo = input && input.parentNode ? input.parentNode : box;

		box.querySelectorAll( '.wiw-awards-nojs' ).forEach( function ( button ) {
			button.hidden = true;
		} );
		// The box belongs to the no-script GET form; with scripts on, Enter must not submit it.
		input.removeAttribute( 'form' );
		input.removeAttribute( 'name' );

		function profileField() {
			var field = form.querySelector( '[data-wiw-profile-id]' );
			if ( ! field ) {
				field = document.createElement( 'input' );
				field.type = 'hidden';
				field.name = 'profile_id';
				field.setAttribute( 'data-wiw-profile-id', '1' );
				form.insertBefore( field, form.firstChild );
			}
			return field;
		}

		function say( text ) {
			status.textContent = text;
		}

		function close() {
			list.hidden = true;
			input.setAttribute( 'aria-expanded', 'false' );
			input.removeAttribute( 'aria-activedescendant' );
			active = -1;
		}

		function highlight( index ) {
			var options = list.querySelectorAll( '[role="option"]' );
			if ( 0 === options.length ) {
				return;
			}
			active = ( index + options.length ) % options.length;
			options.forEach( function ( option, i ) {
				option.setAttribute( 'aria-selected', i === active ? 'true' : 'false' );
			} );
			input.setAttribute( 'aria-activedescendant', options[ active ].id );
			options[ active ].scrollIntoView( { block: 'nearest' } );
		}

		function showCreate( query ) {
			if ( ! create ) {
				return;
			}
			var link = create.querySelector( 'a' );
			if ( link ) {
				link.href = create.getAttribute( 'data-wiw-create-base' ) + '&name=' + encodeURIComponent( query );
			}
			create.hidden = false;
		}

		function render( query ) {
			list.textContent = '';
			results.forEach( function ( result, i ) {
				var option = document.createElement( 'li' );
				option.id = 'wiw-profile-option-' + i;
				option.setAttribute( 'role', 'option' );
				option.setAttribute( 'aria-selected', 'false' );
				option.className = 'wiw-awards-option';
				var name = document.createElement( 'span' );
				name.className = 'wiw-awards-option__name';
				name.textContent = result.name;
				var meta = document.createElement( 'span' );
				meta.className = 'wiw-awards-option__meta';
				meta.textContent = [ result.type, result.country, result.state ].filter( Boolean ).join( ' · ' );
				option.appendChild( name );
				option.appendChild( meta );
				// mousedown keeps the focus in the box, so the list does not close before the click lands.
				option.addEventListener( 'mousedown', function ( event ) {
					event.preventDefault();
				} );
				option.addEventListener( 'click', function () {
					pick( result );
				} );
				list.appendChild( option );
			} );
			var count = results.length;
			if ( none ) {
				none.hidden = count > 0;
			}
			if ( create ) {
				create.hidden = true;
			}
			if ( 0 === count ) {
				close();
				say( box.getAttribute( 'data-msg-none' ) );
				showCreate( query );
				return;
			}
			list.hidden = false;
			input.setAttribute( 'aria-expanded', 'true' );
			active = -1;
			say( 1 === count ? box.getAttribute( 'data-msg-one' ) : box.getAttribute( 'data-msg-many' ).replace( '%d', String( count ) ) );
		}

		function search() {
			var query = input.value.trim();
			if ( query.length < 2 ) {
				shown = '';
				results = [];
				list.textContent = '';
				close();
				if ( none ) {
					none.hidden = true;
				}
				if ( create ) {
					create.hidden = true;
				}
				say( query.length > 0 ? box.getAttribute( 'data-msg-short' ) : '' );
				return;
			}
			// Enter (or a pause in typing) for the text already being searched, or already shown, does not ask again: the local
			// and shared hosts answer one request at a time, so a repeat only adds to the wait.
			if ( query === pending ) {
				return;
			}
			if ( query === shown ) {
				if ( results.length > 0 && list.hidden ) {
					list.hidden = false;
					input.setAttribute( 'aria-expanded', 'true' );
				}
				return;
			}
			var ticket = ++asked;
			pending = query;
			combo.classList.add( 'is-searching' );
			say( box.getAttribute( 'data-msg-searching' ) || '' );
			post( url, {
				action: box.getAttribute( 'data-search-action' ),
				_wpnonce: box.getAttribute( 'data-search-nonce' ),
				q: query,
			} )
				.then( function ( data ) {
					if ( ticket !== asked ) {
						return;
					}
					pending = '';
					shown = query;
					combo.classList.remove( 'is-searching' );
					results = data && Array.isArray( data.results ) ? data.results.slice( 0, 10 ) : [];
					render( query );
				} )
				.catch( function () {
					if ( ticket === asked ) {
						pending = '';
						shown = '';
						combo.classList.remove( 'is-searching' );
						close();
						say( box.getAttribute( 'data-msg-error' ) );
					}
				} );
		}

		function contactField() {
			return form.querySelector( '[data-wiw-contact]' );
		}

		// The Contact email follows the picked profile (its claimed owner, else its contact email) unless staff typed their own.
		function fillContact( profileId ) {
			var field = contactField();
			var note = form.querySelector( '[data-wiw-contact-note]' );
			if ( ! field || ( '' !== field.value && 'auto' !== field.getAttribute( 'data-wiw-contact' ) ) ) {
				return;
			}
			post( url, {
				action: box.getAttribute( 'data-check-action' ),
				_wpnonce: box.getAttribute( 'data-check-nonce' ),
				profile_id: String( profileId ),
				category_id: category ? category.value : '',
			} )
				.then( function ( data ) {
					if ( '' !== field.value && 'auto' !== field.getAttribute( 'data-wiw-contact' ) ) {
						return;
					}
					field.value = data && data.contact ? data.contact : '';
					field.setAttribute( 'data-wiw-contact', '' === field.value ? '1' : 'auto' );
					if ( note ) {
						note.textContent = data && data.contact_note ? data.contact_note : '';
						note.hidden = '' === note.textContent;
					}
				} )
				.catch( function () {} );
		}

		function clearContact() {
			var field = contactField();
			var note = form.querySelector( '[data-wiw-contact-note]' );
			if ( field && 'auto' === field.getAttribute( 'data-wiw-contact' ) ) {
				field.value = '';
				field.setAttribute( 'data-wiw-contact', '1' );
			}
			if ( note ) {
				note.hidden = true;
			}
		}

		function checkDuplicate() {
			if ( ! duplicate || ! category ) {
				return;
			}
			var profile = profileField().value;
			duplicate.hidden = true;
			if ( '' === profile || '' === category.value ) {
				return;
			}
			post( url, {
				action: box.getAttribute( 'data-check-action' ),
				_wpnonce: box.getAttribute( 'data-check-nonce' ),
				profile_id: profile,
				category_id: category.value,
			} )
				.then( function ( data ) {
					duplicate.hidden = ! ( data && true === data.nominated );
				} )
				.catch( function () {
					duplicate.hidden = true;
				} );
		}

		function fillCard( result ) {
			if ( ! picked ) {
				return;
			}
			var thumb = picked.querySelector( '.wiw-awards-picked__thumb' );
			thumb.textContent = '';
			if ( result.thumb ) {
				var img = document.createElement( 'img' );
				img.src = result.thumb;
				img.alt = '';
				img.width = 48;
				img.height = 48;
				thumb.appendChild( img );
			} else {
				var initial = document.createElement( 'span' );
				initial.textContent = result.name.charAt( 0 ).toUpperCase();
				thumb.appendChild( initial );
			}
			picked.querySelector( '[data-wiw-picked-name]' ).textContent = result.name;
			picked.querySelector( '[data-wiw-picked-meta]' ).textContent = [ result.type, result.country ].filter( Boolean ).join( ' · ' );
			var state = picked.querySelector( '[data-wiw-picked-state]' );
			var notReviewed = result.state === box.getAttribute( 'data-not-reviewed' );
			state.textContent = result.state;
			state.className = 'wiw-pill ' + ( notReviewed ? 'wiw-pill--warning' : 'wiw-pill--success' );
			picked.hidden = false;
			if ( unreviewed ) {
				unreviewed.hidden = ! notReviewed;
			}
		}

		function pick( result ) {
			var choices = form.querySelector( '[data-wiw-choices]' );
			if ( choices ) {
				choices.parentNode.removeChild( choices );
			}
			profileField().value = String( result.id );
			fillCard( result );
			input.value = result.name;
			close();
			if ( none ) {
				none.hidden = true;
			}
			if ( create ) {
				create.hidden = true;
			}
			say( box.getAttribute( 'data-msg-picked' ).replace( '%s', result.name ) );
			checkDuplicate();
			fillContact( result.id );
			if ( category ) {
				category.focus();
			}
		}

		function change( event ) {
			if ( event ) {
				event.preventDefault();
			}
			profileField().value = '';
			clearContact();
			if ( picked ) {
				picked.hidden = true;
			}
			if ( unreviewed ) {
				unreviewed.hidden = true;
			}
			if ( duplicate ) {
				duplicate.hidden = true;
			}
			input.value = '';
			say( '' );
			input.focus();
		}

		input.addEventListener( 'input', function () {
			window.clearTimeout( timer );
			timer = window.setTimeout( search, 250 );
		} );
		input.addEventListener( 'keydown', function ( event ) {
			if ( 'ArrowDown' === event.key || 'ArrowUp' === event.key ) {
				event.preventDefault();
				if ( list.hidden && results.length > 0 ) {
					list.hidden = false;
					input.setAttribute( 'aria-expanded', 'true' );
				}
				highlight( 'ArrowDown' === event.key ? active + 1 : active - 1 );
			} else if ( 'Enter' === event.key ) {
				// Enter in the box never submits the add form: it picks the highlighted profile, or searches.
				event.preventDefault();
				if ( ! list.hidden && active >= 0 && results[ active ] ) {
					pick( results[ active ] );
				} else {
					window.clearTimeout( timer );
					search();
				}
			} else if ( 'Escape' === event.key ) {
				if ( ! list.hidden ) {
					event.preventDefault();
					close();
				} else if ( '' !== input.value ) {
					event.preventDefault();
					input.value = '';
					say( '' );
				}
			}
		} );
		input.addEventListener( 'blur', function () {
			window.setTimeout( close, 150 );
		} );
		var changeLink = form.querySelector( '[data-wiw-change]' );
		if ( changeLink ) {
			changeLink.addEventListener( 'click', change );
		}
		if ( category ) {
			category.addEventListener( 'change', checkDuplicate );
		}
		if ( contactField() ) {
			contactField().addEventListener( 'input', function () {
				// Staff typed their own address: a later pick no longer replaces it.
				contactField().setAttribute( 'data-wiw-contact', '1' );
				var note = form.querySelector( '[data-wiw-contact-note]' );
				if ( note ) {
					note.hidden = true;
				}
			} );
		}
		form.addEventListener( 'change', function ( event ) {
			// A choice from the no-script list of matches counts as a pick for the duplicate check.
			if ( event.target instanceof HTMLSelectElement && 'profile_id' === event.target.name && '' !== event.target.value && category && duplicate && '' !== category.value ) {
				post( url, {
					action: box.getAttribute( 'data-check-action' ),
					_wpnonce: box.getAttribute( 'data-check-nonce' ),
					profile_id: event.target.value,
					category_id: category.value,
				} ).then( function ( data ) {
					duplicate.hidden = ! ( data && true === data.nominated );
				} );
			}
		} );
	}

	/* ------------------------------------------------------------ Filters: the group narrows the categories. */

	function setupFilters( filters ) {
		var group = filters.querySelector( '[data-wiw-group-filter]' );
		var category = filters.querySelector( '[data-wiw-category-filter]' );
		if ( ! group || ! category ) {
			return;
		}
		function narrow() {
			var chosen = group.value;
			category.querySelectorAll( 'optgroup' ).forEach( function ( optgroup ) {
				var off = '' !== chosen && optgroup.getAttribute( 'data-group' ) !== chosen;
				optgroup.hidden = off;
				optgroup.disabled = off;
			} );
			var selected = category.options[ category.selectedIndex ];
			if ( selected && selected.parentNode && selected.parentNode.disabled ) {
				category.value = '';
			}
		}
		group.addEventListener( 'change', narrow );
		narrow();
	}

	/* ------------------------------------------------------------ Rows: one-click stage and Live, without a reload. */

	function setupRows() {
		document.addEventListener( 'click', function ( event ) {
			var button = event.target instanceof Element ? event.target.closest( '[data-wiw-control] button, button[data-wiw-control]' ) : null;
			if ( ! button || ! button.form || ! window.fetch ) {
				return;
			}
			var form = button.form;
			var id = form.getAttribute( 'data-wiw-nomination' );
			var row = id ? document.getElementById( 'wiw-nomination-' + id ) : null;
			if ( ! row ) {
				return;
			}
			event.preventDefault();
			var fields = {};
			new window.FormData( form ).forEach( function ( value, key ) {
				fields[ key ] = value;
			} );
			fields.value = button.value;
			var message = row.querySelector( '.wiw-awards-row-msg' );
			button.setAttribute( 'aria-busy', 'true' );
			post( window.ajaxurl || form.action.replace( 'admin-post.php', 'admin-ajax.php' ), fields )
				.then( function ( data ) {
					applyRow( row, data );
					if ( message ) {
						message.textContent = data.message;
						message.classList.toggle( 'is-error', ! data.ok );
					}
				} )
				.catch( function () {
					// No usable answer: post the form the ordinary way.
					form.requestSubmit ? form.requestSubmit( button ) : form.submit();
				} )
				.then( function () {
					button.removeAttribute( 'aria-busy' );
				} );
		} );
	}

	function applyRow( row, data ) {
		if ( ! data || ! data.stage ) {
			return;
		}
		row.querySelectorAll( '[data-wiw-control="stage"] button' ).forEach( function ( option ) {
			option.setAttribute( 'aria-pressed', option.value === data.stage ? 'true' : 'false' );
		} );
		var live = row.querySelector( 'button[data-wiw-control="status"]' );
		if ( live ) {
			var on = 'live' === data.status;
			live.setAttribute( 'aria-checked', on ? 'true' : 'false' );
			live.value = on ? 'not_live' : 'live';
		}
		row.classList.add( 'wiw-awards-row--new' );
	}

	document.querySelectorAll( 'form[data-wiw-add-nominee]' ).forEach( setupPicker );
	document.querySelectorAll( '[data-wiw-nomination-filters]' ).forEach( setupFilters );
	setupRows();
} )();
