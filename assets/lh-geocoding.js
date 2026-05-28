/**
 * LH Geocoding — xProfile address autocomplete
 *
 * Attaches to the "Address Lookup" xProfile field, debounces keystrokes,
 * hits the local REST endpoint, and populates the structured address fields
 * plus hidden user meta inputs on selection.
 */
( function ( $ ) {
	'use strict';

	var settings  = window.lhGeocodingSettings || {};
	var endpoint  = settings.endpoint  || '';
	var nonce     = settings.nonce     || '';
	var fieldMap  = settings.fields    || {};
	var metaKeys  = settings.metaKeys  || {};
	var i18n      = settings.i18n      || {};

	var debounceTimer = null;
	var $dropdown     = null;
	var $lookupInput  = null;

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	/**
	 * Find an xProfile field's <input> or <textarea> by its field label.
	 * BuddyPress renders the label text as the <legend> or <label> for the field.
	 */
	function findXProfileInput( fieldName ) {
		var $found = $( [] );

		$( '#profile-edit-form .editfield' ).each( function () {
			var $wrap  = $( this );
			var label  = $wrap.find( 'legend, label' ).first().text().trim();
			if ( label === fieldName ) {
				$found = $wrap.find( 'input[type="text"], textarea' ).first();
				return false; // break
			}
		} );

		return $found;
	}

	/**
	 * Get or create a hidden input for storing user meta values on form submit.
	 * BuddyPress doesn't have built-in hidden fields; we inject them into the form.
	 */
	function getOrCreateHiddenInput( key ) {
		var id   = 'lh-geo-hidden-' + key;
		var $el  = $( '#' + id );
		if ( ! $el.length ) {
			$el = $( '<input>', {
				type : 'hidden',
				id   : id,
				name : 'lh_geo[' + key + ']',
			} );
			$( '#profile-edit-form' ).append( $el );
		}
		return $el;
	}

	// -------------------------------------------------------------------------
	// Dropdown
	// -------------------------------------------------------------------------

	function createDropdown() {
		$dropdown = $( '<ul>', { 'class': 'lh-geocoding-dropdown' } );
		$lookupInput.after( $dropdown );
	}

	function showDropdown( results ) {
		$dropdown.empty();

		if ( ! results || ! results.length ) {
			$dropdown.append(
				$( '<li>', { 'class': 'lh-geocoding-no-results', text: i18n.no_results } )
			);
			$dropdown.show();
			return;
		}

		$.each( results, function ( i, result ) {
			var $item = $( '<li>', {
				'class'           : 'lh-geocoding-result',
				text              : result.display_name,
				'data-result'     : JSON.stringify( result ),
			} );

			$item.on( 'click', function () {
				selectResult( result );
			} );

			$dropdown.append( $item );
		} );

		$dropdown.show();
	}

	function hideDropdown() {
		if ( $dropdown ) {
			$dropdown.hide().empty();
		}
	}

	// -------------------------------------------------------------------------
	// Selection — populate structured fields + hidden meta inputs
	// -------------------------------------------------------------------------

	function selectResult( result ) {
		// Populate visible xProfile fields
		var fieldPairs = [
			[ fieldMap.lookup,   result.display_name ],
			[ fieldMap.street,   result.street        ],
			[ fieldMap.suburb,   result.suburb        ],
			[ fieldMap.state,    result.state         ],
			[ fieldMap.postcode, result.postcode      ],
			[ fieldMap.country,  result.country       ],
		];

		$.each( fieldPairs, function ( i, pair ) {
			var $input = findXProfileInput( pair[0] );
			if ( $input.length ) {
				$input.val( pair[1] ).trigger( 'change' );
			}
		} );

		// Store lat/lng/display in hidden inputs so the server can write to user meta
		getOrCreateHiddenInput( metaKeys.lat     ).val( result.lat );
		getOrCreateHiddenInput( metaKeys.lng     ).val( result.lng );
		getOrCreateHiddenInput( metaKeys.display ).val( result.display_name );

		hideDropdown();
	}

	// -------------------------------------------------------------------------
	// Search
	// -------------------------------------------------------------------------

	function doSearch( query ) {
		if ( query.length < 3 ) {
			hideDropdown();
			return;
		}

		$.ajax( {
			url      : endpoint,
			method   : 'GET',
			data     : { q: query },
			headers  : { 'X-WP-Nonce': nonce },
			beforeSend: function () {
				$dropdown.empty().append(
					$( '<li>', { 'class': 'lh-geocoding-searching', text: i18n.searching } )
				).show();
			},
			success  : function ( data ) {
				showDropdown( data );
			},
			error    : function () {
				$dropdown.empty().append(
					$( '<li>', { 'class': 'lh-geocoding-error', text: i18n.error } )
				).show();
			},
		} );
	}

	// -------------------------------------------------------------------------
	// Init
	// -------------------------------------------------------------------------

	function init() {
		$lookupInput = findXProfileInput( fieldMap.lookup );

		if ( ! $lookupInput.length ) {
			return;
		}

		// Make the lookup field clearly an autocomplete widget
		$lookupInput.attr( {
			autocomplete : 'off',
			placeholder  : 'Start typing your address…',
		} );

		createDropdown();

		$lookupInput.on( 'input', function () {
			var query = $( this ).val().trim();
			clearTimeout( debounceTimer );
			debounceTimer = setTimeout( function () {
				doSearch( query );
			}, 350 );
		} );

		// Hide dropdown on outside click
		$( document ).on( 'click', function ( e ) {
			if ( ! $( e.target ).closest( '.lh-geocoding-dropdown, #' + $lookupInput.attr( 'id' ) ).length ) {
				hideDropdown();
			}
		} );

		// Keyboard navigation
		$lookupInput.on( 'keydown', function ( e ) {
			var $items  = $dropdown.find( 'li.lh-geocoding-result' );
			var $active = $items.filter( '.is-active' );

			if ( e.key === 'ArrowDown' ) {
				e.preventDefault();
				if ( ! $active.length ) {
					$items.first().addClass( 'is-active' );
				} else {
					$active.removeClass( 'is-active' ).next().addClass( 'is-active' );
				}
			} else if ( e.key === 'ArrowUp' ) {
				e.preventDefault();
				$active.removeClass( 'is-active' ).prev().addClass( 'is-active' );
			} else if ( e.key === 'Enter' && $active.length ) {
				e.preventDefault();
				$active.trigger( 'click' );
			} else if ( e.key === 'Escape' ) {
				hideDropdown();
			}
		} );
	}

	$( document ).ready( init );

} )( jQuery );
