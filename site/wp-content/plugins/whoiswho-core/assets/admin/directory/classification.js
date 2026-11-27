/**
 * Edit profile and Add profile classification controls (REQ-009, REQ-125, REQ-209).
 *
 * - A search box with data-wiw-filter-for="<select id>" is shown and hides the options of that select that do not contain the
 *   typed text (a group with no match is hidden too).
 * - A select with data-wiw-chip-add="<name>" turns the chosen industry into a removable chip in the list with
 *   data-wiw-chips="<name>", then resets itself. The hint with data-wiw-chips-hint="<name>" follows: data-hint-none while no chip
 *   is ticked, data-hint-some once one is.
 * - The place cascade, Country > State > City (REQ-009 as amended 2026-11-27): a select with data-wiw-state-for="<country select
 *   id>" offers only the states of the chosen country, and its row shows only once a country with states is chosen; a select
 *   with data-wiw-city-for="<country select id>" offers only the cities of the chosen state (its data-wiw-city-state select),
 *   and its row shows only once a state is chosen, or at once for a country with no states. "Not in a state" (an option with
 *   data-wiw-no-state) offers the country's cities that sit in no state. Choosing a city fills in its state. Without the script every state and city is offered (grouped by country, each city
 *   labelled with its state); with it the labels drop the state, as the State select already says it.
 *
 * Without JavaScript the selects still work: the add select is sent with the form and the server keeps every industry chosen,
 * and the server works out a city's state.
 */
( function () {
	'use strict';

	function matches( option, text ) {
		return '' === text || '0' === option.value || option.textContent.toLowerCase().indexOf( text ) !== -1;
	}

	function filter( input ) {
		var select = document.getElementById( input.getAttribute( 'data-wiw-filter-for' ) );
		if ( ! select ) {
			return;
		}
		var text = input.value.trim().toLowerCase();
		Array.prototype.forEach.call( select.options, function ( option ) {
			option.hidden = ! matches( option, text );
		} );
		Array.prototype.forEach.call( select.querySelectorAll( 'optgroup' ), function ( group ) {
			group.hidden = ! Array.prototype.some.call( group.querySelectorAll( 'option' ), function ( option ) {
				return ! option.hidden;
			} );
		} );
	}

	function updateHint( name ) {
		var hint = document.querySelector( '[data-wiw-chips-hint="' + name + '"]' );
		var list = document.querySelector( '[data-wiw-chips="' + name + '"]' );
		if ( ! hint || ! list ) {
			return;
		}
		var some = null !== list.querySelector( 'input[type="checkbox"]:checked' );
		hint.textContent = hint.getAttribute( some ? 'data-hint-some' : 'data-hint-none' ) || hint.textContent;
	}

	function addChip( select ) {
		var name = select.getAttribute( 'data-wiw-chip-add' );
		var list = document.querySelector( '[data-wiw-chips="' + name + '"]' );
		var option = select.options[ select.selectedIndex ];
		if ( ! list || ! option || '0' === option.value ) {
			return;
		}
		var existing = list.querySelector( 'input[value="' + option.value + '"]' );
		if ( existing ) {
			existing.checked = true;
		} else {
			var group = option.parentNode && option.parentNode.label ? ' (' + option.parentNode.label + ')' : '';
			var item = document.createElement( 'li' );
			var label = document.createElement( 'label' );
			var box = document.createElement( 'input' );
			label.className = 'wiw-chip';
			box.type = 'checkbox';
			box.name = name + '[]';
			box.value = option.value;
			box.checked = true;
			label.appendChild( box );
			label.appendChild( document.createTextNode( ' ' + option.textContent + group ) );
			item.appendChild( label );
			list.appendChild( item );
		}
		select.value = '0';
		updateHint( name );
	}

	function narrowGroups( select, chosen ) {
		Array.prototype.forEach.call( select.querySelectorAll( 'optgroup' ), function ( group ) {
			var mine = group.getAttribute( 'data-wiw-country' ) === chosen;
			group.hidden = ! mine;
			group.disabled = ! mine;
		} );
	}

	function resetIfHidden( select ) {
		var current = select.options[ select.selectedIndex ];
		if ( current && ( current.hidden || current.disabled || ( current.parentNode && current.parentNode.disabled ) ) ) {
			select.value = '0';
		}
	}

	function narrowStates( select ) {
		var country = document.getElementById( select.getAttribute( 'data-wiw-state-for' ) );
		if ( ! country ) {
			return;
		}
		narrowGroups( select, country.value );
		resetIfHidden( select );
	}

	function rowOf( element ) {
		return element.closest( '.wiw-field' ) || element.closest( 'tr' ) || element.parentNode;
	}

	function hasStates( stateSelect, country ) {
		return !! stateSelect && null !== stateSelect.querySelector( 'optgroup[data-wiw-country="' + country + '"] option:not([data-wiw-no-state])' );
	}

	function noStateOption( stateSelect, country ) {
		return stateSelect ? stateSelect.querySelector( 'optgroup[data-wiw-country="' + country + '"] option[data-wiw-no-state]' ) : null;
	}

	function narrowCities( select ) {
		var country = document.getElementById( select.getAttribute( 'data-wiw-city-for' ) );
		var state = document.getElementById( select.getAttribute( 'data-wiw-city-state' ) || '' );
		if ( ! country ) {
			return;
		}
		narrowGroups( select, country.value );
		var chosen = state && state.value ? state.value : '0';
		var none = '0' !== chosen && state.options[ state.selectedIndex ] && state.options[ state.selectedIndex ].hasAttribute( 'data-wiw-no-state' );
		Array.prototype.forEach.call( select.querySelectorAll( 'option[data-wiw-state]' ), function ( option ) {
			var own = option.getAttribute( 'data-wiw-state' );
			var off = none ? '0' !== own : '0' !== chosen && own !== chosen;
			option.hidden = off;
			option.disabled = off;
			if ( option.getAttribute( 'data-wiw-name' ) ) {
				option.textContent = option.getAttribute( 'data-wiw-name' );
			}
		} );
		resetIfHidden( select );
	}

	function showRows( select ) {
		var country = document.getElementById( select.getAttribute( 'data-wiw-city-for' ) );
		var state = document.getElementById( select.getAttribute( 'data-wiw-city-state' ) || '' );
		if ( ! country ) {
			return;
		}
		var chosen = '' !== country.value && '0' !== country.value;
		var states = chosen && hasStates( state, country.value );
		if ( state ) {
			rowOf( state ).hidden = ! states;
		}
		rowOf( select ).hidden = ! chosen || ( states && '0' === state.value && '0' === select.value );
	}

	function cityPicked( select ) {
		var country = document.getElementById( select.getAttribute( 'data-wiw-city-for' ) );
		var state = document.getElementById( select.getAttribute( 'data-wiw-city-state' ) || '' );
		var option = select.options[ select.selectedIndex ];
		if ( ! state || ! option || '0' === option.value ) {
			return;
		}
		var own = option.getAttribute( 'data-wiw-state' ) || '0';
		var none = country ? noStateOption( state, country.value ) : null;
		var target = '0' === own && none ? none.value : own;
		if ( state.value !== target ) {
			state.value = target;
			narrowCities( select );
		}
		showRows( select );
	}

	document.querySelectorAll( '[data-wiw-filter-for]' ).forEach( function ( input ) {
		input.hidden = false;
		input.addEventListener( 'input', function () {
			filter( input );
		} );
	} );

	document.querySelectorAll( '[data-wiw-chip-add]' ).forEach( function ( select ) {
		select.addEventListener( 'change', function () {
			addChip( select );
		} );
	} );

	document.querySelectorAll( '[data-wiw-chips]' ).forEach( function ( list ) {
		var name = list.getAttribute( 'data-wiw-chips' );
		list.addEventListener( 'change', function () {
			updateHint( name );
		} );
	} );

	document.querySelectorAll( '[data-wiw-state-for]' ).forEach( function ( select ) {
		var country = document.getElementById( select.getAttribute( 'data-wiw-state-for' ) );
		if ( country ) {
			country.addEventListener( 'change', function () {
				narrowStates( select );
			} );
		}
		narrowStates( select );
	} );

	document.querySelectorAll( '[data-wiw-city-for]' ).forEach( function ( select ) {
		var country = document.getElementById( select.getAttribute( 'data-wiw-city-for' ) );
		var state = document.getElementById( select.getAttribute( 'data-wiw-city-state' ) || '' );
		if ( country ) {
			country.addEventListener( 'change', function () {
				narrowCities( select );
				showRows( select );
			} );
		}
		if ( state ) {
			state.addEventListener( 'change', function () {
				narrowCities( select );
				showRows( select );
			} );
		}
		select.addEventListener( 'change', function () {
			cityPicked( select );
		} );
		cityPicked( select );
		narrowCities( select );
		showRows( select );
	} );
}() );
