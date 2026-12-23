/**
 * Settings screen behaviour: building, adding and removing mapping rows, and
 * submitting only the forms that were edited so large sites stay under PHP's
 * max_input_vars limit.
 */
( function () {
	'use strict';

	var form = document.querySelector( '.gfxs-settings-form' );

	if ( ! form ) {
		return;
	}

	var sections = Array.prototype.slice.call( form.querySelectorAll( '.gfxs-form' ) );
	var liveRegion = form.querySelector( '.gfxs-live-region' );
	var OPEN_FORMS_KEY = 'gfxsOpenForms';
	var SAVE_TIMEOUT = 10000;
	var firstInvalid = null;

	function each( root, selector, callback ) {
		Array.prototype.forEach.call( root.querySelectorAll( selector ), callback );
	}

	function announce( message ) {
		liveRegion.textContent = '';
		window.setTimeout( function () {
			liveRegion.textContent = message;
		}, 50 );
	}

	/** Show the control that matches the row's value source; the other is not submitted. */
	function updateValueControl( row ) {
		var source = row.querySelector( '.gfxs-source' ).value;
		var fieldSelect = row.querySelector( '.gfxs-field-value' );
		var textInput = row.querySelector( '.gfxs-text-value' );
		var usesField = source === 'field';
		var usesText = source === 'fixed' || source === 'reference';

		fieldSelect.hidden = fieldSelect.disabled = ! usesField;
		textInput.hidden = textInput.disabled = ! usesText;
		textInput.placeholder = textInput.getAttribute( 'data-' + source + '-placeholder' ) || '';
		textInput.parentNode.classList.toggle( 'gfxs-no-value', ! usesField && ! usesText );
	}

	/** Re-sync everything derived from the number of rows. */
	function updateRows( section ) {
		var tbody = section.querySelector( 'tbody' );
		var count = tbody.rows.length;
		var isFull = count >= parseInt( tbody.dataset.max, 10 );

		each( tbody, '.gfxs-row-number', function ( cell, index ) {
			cell.textContent = index + 1;
		} );
		section.querySelector( 'thead' ).hidden = count === 0;
		section.querySelector( 'input[name$="[expected_mappings]"]' ).value = count;
		section.querySelector( '.gfxs-add' ).disabled = isFull;
		section.querySelector( '.gfxs-limit' ).hidden = ! isFull;
	}

	/** Build one row from the form's template, optionally filled with a saved mapping. */
	function appendRow( section, mapping ) {
		var tbody = section.querySelector( 'tbody' );
		var row = section.querySelector( 'template' ).content.querySelector( 'tr' ).cloneNode( true );
		var fieldSelect = row.querySelector( '.gfxs-field-value' );
		var index = parseInt( tbody.dataset.nextIndex || '0', 10 );

		tbody.dataset.nextIndex = index + 1;
		each( row, '[id], [name], [aria-labelledby]', function ( element ) {
			[ 'id', 'name', 'aria-labelledby' ].forEach( function ( attribute ) {
				if ( element.hasAttribute( attribute ) ) {
					element.setAttribute( attribute, element.getAttribute( attribute ).replace( /__INDEX__/g, index ) );
				}
			} );
		} );

		if ( mapping ) {
			row.querySelector( '.gfxs-element' ).value = mapping.element;
			row.querySelector( '.gfxs-source' ).value = mapping.source;

			if ( mapping.source === 'field' ) {
				fieldSelect.value = mapping.value;
				if ( fieldSelect.value !== mapping.value ) {
					// The field was deleted from the form: keep the mapping visible.
					fieldSelect.add( new Option( mapping.value + ' — ' + form.dataset.unavailableField, mapping.value, true, true ), 1 );
				}
			} else {
				row.querySelector( '.gfxs-text-value' ).value = mapping.value;
			}
		}

		updateValueControl( row );
		tbody.appendChild( row );

		return row;
	}

	/** Everything the user can set in one form, as a single comparable string. */
	function readValues( section ) {
		return JSON.stringify( Array.prototype.map.call( section.querySelectorAll( 'input, select' ), function ( control ) {
			return control.type === 'checkbox' ? control.checked : control.value;
		} ) );
	}

	/** Rows are only built for forms that are opened. */
	function buildSavedRows( section ) {
		var hasEdits;

		if ( section.dataset.built === '1' ) {
			return;
		}
		section.dataset.built = '1';
		hasEdits = readValues( section ) !== section.gfxsSavedValues;

		JSON.parse( section.querySelector( '.gfxs-saved-mappings' ).textContent ).forEach( function ( mapping ) {
			appendRow( section, mapping );
		} );
		updateRows( section );
		section.gfxsSavedValues = readValues( section );

		if ( hasEdits ) {
			markChanged( section );
		}
	}

	/**
	 * Browser extensions and scripts can fill in values without firing the
	 * events that mark a form as changed, so compare the values as well.
	 */
	function isChanged( section ) {
		if ( section.dataset.changed !== '1' && readValues( section ) !== section.gfxsSavedValues ) {
			markChanged( section );
			each( section, 'tbody tr', updateValueControl );
		}

		return section.dataset.changed === '1';
	}

	function markChanged( section ) {
		buildSavedRows( section );
		section.dataset.changed = '1';
		section.querySelector( '.gfxs-status-changed' ).hidden = false;
	}

	function addRow( section ) {
		var row;

		markChanged( section );
		row = appendRow( section );
		updateRows( section );
		row.querySelector( '.gfxs-element' ).focus();
		announce( form.dataset.rowAdded + ( section.querySelector( '.gfxs-limit' ).hidden ? '' : ' ' + section.querySelector( '.gfxs-limit' ).textContent.trim() ) );
	}

	function removeRow( section, row ) {
		var neighbour = row.nextElementSibling || row.previousElementSibling;

		row.remove();
		updateRows( section );
		markChanged( section );
		( neighbour ? neighbour.querySelector( '.gfxs-remove' ) : section.querySelector( '.gfxs-add' ) ).focus();
		announce( form.dataset.rowRemoved );
	}

	function setSubmitting( isSubmitting ) {
		form.dataset.submitting = isSubmitting ? '1' : '';

		// Disabled controls are not submitted, and the server keeps the stored
		// configuration of every form that is missing from a save.
		sections.forEach( function ( section ) {
			if ( ! isSubmitting || ! isChanged( section ) ) {
				each( section, 'input, select', function ( control ) {
					control.disabled = isSubmitting;
				} );
				if ( ! isSubmitting ) {
					each( section, 'tbody tr', updateValueControl );
				}
			}
		} );

		each( form, 'input[type="submit"]', function ( button ) {
			button.dataset.label = button.dataset.label || button.value;
			button.value = isSubmitting ? form.dataset.saving : button.dataset.label;
			button.disabled = isSubmitting;
		} );
	}

	/** Reopen the forms the user was working on after the page reloads on save. */
	function rememberOpenForms() {
		try {
			window.sessionStorage.setItem( OPEN_FORMS_KEY, JSON.stringify( sections.filter( function ( section ) {
				return section.open;
			} ).map( function ( section ) {
				return section.dataset.formId;
			} ) ) );
		} catch ( error ) {
			// Storage can be blocked; forms then simply start closed.
		}
	}

	function restoreOpenForms() {
		var ids = [];

		try {
			ids = JSON.parse( window.sessionStorage.getItem( OPEN_FORMS_KEY ) ) || [];
		} catch ( error ) {
			// As above.
		}
		sections.forEach( function ( section ) {
			section.open = section.open || ids.indexOf( section.dataset.formId ) !== -1;
		} );
	}

	form.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '.gfxs-add, .gfxs-remove' );

		if ( ! button ) {
			return;
		}
		if ( button.classList.contains( 'gfxs-add' ) ) {
			addRow( button.closest( '.gfxs-form' ) );
		} else {
			removeRow( button.closest( '.gfxs-form' ), button.closest( 'tr' ) );
		}
	} );

	[ 'input', 'change' ].forEach( function ( type ) {
		form.addEventListener( type, function ( event ) {
			var section = event.target.closest( '.gfxs-form' );

			if ( section ) {
				markChanged( section );
			}
			if ( event.target.classList.contains( 'gfxs-source' ) ) {
				updateValueControl( event.target.closest( 'tr' ) );
			}
		} );
	} );

	// "toggle" and "invalid" do not bubble, so listen while they are captured.
	form.addEventListener( 'toggle', function ( event ) {
		if ( event.target.open ) {
			buildSavedRows( event.target );
		}
		rememberOpenForms();
	}, true );

	// A browser cannot point at an invalid field inside a closed form. Safari
	// also gives up before the form has opened, so point at the field again.
	form.addEventListener( 'invalid', function ( event ) {
		var section = event.target.closest( '.gfxs-form' );
		var wasClosed = ! section.open;

		section.open = true;
		if ( firstInvalid ) {
			return;
		}
		firstInvalid = event.target;
		window.setTimeout( function () {
			if ( wasClosed ) {
				firstInvalid.reportValidity();
			}
			firstInvalid = null;
		}, 0 );
	}, true );

	form.addEventListener( 'submit', function ( event ) {
		if ( form.dataset.submitting === '1' ) {
			event.preventDefault();
			return;
		}
		setSubmitting( true );

		// Browsers do not report a save that was stopped part-way. Saving twice
		// is harmless, so make the page usable and guarded again after a while.
		window.setTimeout( setSubmitting, SAVE_TIMEOUT, false );
	} );

	window.addEventListener( 'pageshow', function ( event ) {
		if ( event.persisted && form.dataset.submitting === '1' ) {
			setSubmitting( false );
		}
	} );

	window.addEventListener( 'beforeunload', function ( event ) {
		if ( form.dataset.submitting !== '1' && sections.some( isChanged ) ) {
			event.preventDefault();
			event.returnValue = '';
		}
	} );

	each( form, 'input[type="submit"]', function ( button ) {
		button.disabled = false;
	} );

	sections.forEach( function ( section ) {
		section.gfxsSavedValues = readValues( section );
	} );
	restoreOpenForms();
	sections.forEach( function ( section ) {
		if ( section.open ) {
			buildSavedRows( section );
		}
	} );
}() );
