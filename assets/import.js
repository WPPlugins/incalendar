/**
 * Events → Import: the preview, the column map and the batched import, each
 * through admin-ajax with the incalendar_import nonce.
 *
 * An add-on's script builds on this one through wp.hooks (docs/extension-points.md):
 * incalendar.import.sourceChanged when another source is chosen, incalendar.import.validate
 * before a preview, incalendar.import.keepsPreview for its own fields, and
 * incalendar.import.finished once an import is done; window.incalendarImport.runBatches is
 * the batch loop, for a run it starts itself.
 *
 * An uploaded file is not kept on the server, so the browser keeps it: a new
 * column map sends the same file again with the map. Everything that came
 * from the file or the feed (titles, headers, values, error lines) goes into
 * the page as text, never as markup.
 *
 * Buttons that run show their busy text and ignore further clicks; they are
 * never given the disabled attribute, which would take them out of the
 * keyboard order while the page is still shown.
 */
( function () {
	'use strict';

	var config = window.incalendarImport;
	var form = document.getElementById( 'incalendar-import-form' );
	if ( ! form || ! config ) {
		return;
	}
	var i18n = config.i18n;

	function byId( id ) {
		return document.getElementById( id );
	}

	var formStatus = byId( 'incalendar-import-form-status' );
	var previewButton = byId( 'incalendar-import-preview-button' );
	var fileInput = byId( 'incalendar-import-file' );
	var fileField = form.querySelector( '[data-incalendar-import-file]' );
	var fileHint = byId( 'incalendar-import-file-hint' );
	var fileSample = form.querySelector( '[data-incalendar-import-sample]' );

	var previewBox = byId( 'incalendar-import-preview' );
	var previewTitle = byId( 'incalendar-import-preview-title' );
	var previewIntro = byId( 'incalendar-import-preview-intro' );
	var tiles = previewBox.querySelectorAll( '[data-incalendar-import-tiles] dd' );
	var mapBox = byId( 'incalendar-import-map' );
	var mapFields = byId( 'incalendar-import-map-fields' );
	var mapStatus = byId( 'incalendar-import-map-status' );
	var errorsBox = byId( 'incalendar-import-errors' );
	var errorsSummary = byId( 'incalendar-import-errors-summary' );
	var errorsList = byId( 'incalendar-import-errors-list' );
	var rowsBody = byId( 'incalendar-import-rows' );
	var startButton = byId( 'incalendar-import-start' );
	var cancelButton = byId( 'incalendar-import-cancel' );

	var pills = byId( 'incalendar-import-pills' );

	var ui = {
		main: {
			progress: byId( 'incalendar-import-progress' ),
			status: byId( 'incalendar-import-progress-status' ),
			done: byId( 'incalendar-import-done' ),
			doneText: byId( 'incalendar-import-done-text' ),
			doneErrors: byId( 'incalendar-import-done-errors' ),
			error: byId( 'incalendar-import-error' ),
			errorText: byId( 'incalendar-import-error-text' ),
			errorList: byId( 'incalendar-import-error-list' )
		}
	};

	var ACTIONS = [ 'create', 'update', 'unchanged', 'kept', 'failed' ];

	var state = {
		job: '', // The staged import the preview shows.
		file: null, // The file previewed, sent again for a new column map.
		pairs: [], // The form's fields as they were previewed.
		busy: false, // A request of the New import panel is on its way.
		finished: false // The import previewed is done.
	};

	/* ---------------------------------------------------------------- helpers */

	/**
	 * Announces a message through a status region. Clearing first makes screen
	 * readers announce the same message a second time.
	 */
	function say( region, text ) {
		if ( ! region ) {
			return;
		}
		region.textContent = '';
		window.setTimeout( function () {
			region.textContent = text || '';
		}, 50 );
	}

	/**
	 * Fills a placeholder of a translated string with a value taken as it is.
	 */
	function fill( text, value ) {
		return String( text ).replace( '%s', function () {
			return String( value );
		} );
	}

	/**
	 * Shows a button as busy, or as idle with the label given.
	 */
	function setBusy( button, busy, idle ) {
		if ( ! button ) {
			return;
		}
		if ( busy ) {
			if ( ! button.hasAttribute( 'data-incalendar-idle' ) ) {
				button.setAttribute( 'data-incalendar-idle', button.textContent );
			}
			button.textContent = button.getAttribute( 'data-incalendar-busy' ) || button.textContent;
			button.setAttribute( 'aria-disabled', 'true' );
			button.classList.add( 'is-busy' );
			return;
		}
		button.textContent = idle || button.getAttribute( 'data-incalendar-idle' ) || button.textContent;
		button.removeAttribute( 'data-incalendar-idle' );
		button.removeAttribute( 'aria-disabled' );
		button.classList.remove( 'is-busy' );
	}

	function clear( element ) {
		while ( element && element.firstChild ) {
			element.removeChild( element.firstChild );
		}
	}

	function make( tag, className, text ) {
		var element = document.createElement( tag );
		if ( className ) {
			element.className = className;
		}
		if ( text !== undefined && text !== null ) {
			element.textContent = String( text );
		}
		return element;
	}

	/**
	 * A copy of one of the page's pills, by its name.
	 */
	function pill( name ) {
		var holder = pills && pills.content ? pills.content.querySelector( '[data-incalendar-pill="' + name + '"]' ) : null;
		var found = holder ? holder.querySelector( '.incalendar-pill' ) : null;
		return found ? found.cloneNode( true ) : make( 'span', '', name );
	}

	/**
	 * The form's fields as name and value pairs; the file is sent apart.
	 */
	function formPairs() {
		var pairs = [];
		Array.prototype.forEach.call( form.elements, function ( element ) {
			if ( ! element.name || element.disabled || element.type === 'file' || element.type === 'submit' || element.type === 'button' ) {
				return;
			}
			if ( ( element.type === 'checkbox' || element.type === 'radio' ) && ! element.checked ) {
				return;
			}
			pairs.push( [ element.name, element.value ] );
		} );
		return pairs;
	}

	/**
	 * Posts to admin-ajax. Resolves with the answer's data; rejects with an
	 * error whose message is the server's sentence, and whose `answered` says
	 * whether the server answered at all (false: the connection or the server failed).
	 */
	function request( action, pairs, extra ) {
		var body = new FormData();
		body.append( 'action', action );
		body.append( 'nonce', config.nonce );
		( pairs || [] ).forEach( function ( pair ) {
			body.append( pair[ 0 ], pair[ 1 ] );
		} );
		Object.keys( extra || {} ).forEach( function ( key ) {
			var value = extra[ key ];
			if ( value === null || value === undefined || value === '' ) {
				return;
			}
			if ( window.File && value instanceof window.File ) {
				body.append( key, value, value.name );
			} else if ( typeof value === 'object' ) {
				Object.keys( value ).forEach( function ( index ) {
					body.append( key + '[' + index + ']', value[ index ] );
				} );
			} else {
				body.append( key, String( value ) );
			}
		} );

		return fetch( config.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body: body
		} ).then( function ( response ) {
			return response.json().catch( function () {
				return null;
			} ).then( function ( json ) {
				if ( json && json.success ) {
					return json.data;
				}
				var data = json && json.data && typeof json.data === 'object' ? json.data : {};
				var error = new Error( data.message ? String( data.message ) : i18n.requestError );
				error.answered = !! data.message;
				error.data = data;
				throw error;
			} );
		}, function () {
			var error = new Error( i18n.requestError );
			error.answered = false;
			error.data = {};
			throw error;
		} );
	}

	/**
	 * Shows the outcome of a run in a panel: its success box or its error box.
	 */
	function hideOutcomes( box ) {
		box.done.hidden = true;
		box.error.hidden = true;
	}

	function showError( box, message, lines ) {
		box.done.hidden = true;
		box.errorText.textContent = message;
		if ( box.errorList ) {
			clear( box.errorList );
			( lines || [] ).forEach( function ( line ) {
				box.errorList.appendChild( make( 'li', '', line ) );
			} );
		}
		box.error.hidden = false;
	}

	function showDone( box, data ) {
		box.error.hidden = true;
		box.doneText.textContent = data.summary || '';
		box.doneErrors.textContent = data.errors_text || '';
		box.doneErrors.hidden = ! data.errors_text;
		box.done.hidden = false;
	}

	/**
	 * Asks for batches of an import until the server says it is done, as the
	 * migration does: onProgress gets each batch's answer, onDone the last one,
	 * onError the error that stopped them. An add-on calls it for a run it
	 * starts itself, as window.incalendarImport.runBatches.
	 */
	function runBatches( jobId, onProgress, onDone, onError ) {
		request( 'incalendar_import_batch', [], { job: jobId } )
			.then( function ( data ) {
				if ( onProgress ) {
					onProgress( data );
				}
				if ( data.done ) {
					onDone( data );
				} else {
					runBatches( jobId, onProgress, onDone, onError ); // Next batch.
				}
			} )
			.catch( onError );
	}
	config.runBatches = runBatches;

	/**
	 * Moves a panel's progress bar and says how far a run is.
	 */
	function progressIn( box ) {
		var bar = box.progress ? box.progress.querySelector( '.incalendar-progress__bar' ) : null;
		return function ( data ) {
			if ( bar ) {
				bar.style.width = data.percent + '%';
			}
			box.status.textContent = data.progress || '';
		};
	}

	/* ---------------------------------------------------------- the sources */

	function currentRadio() {
		return form.querySelector( '[data-incalendar-import-source]:checked' );
	}

	function currentType() {
		var checked = currentRadio();
		return checked ? checked.value : 'csv';
	}

	/**
	 * Whether the source chosen reads a file: its radio says so.
	 */
	function isUploadChosen() {
		var checked = currentRadio();
		return checked ? checked.hasAttribute( 'data-incalendar-upload' ) : true;
	}

	/**
	 * Shows the file field, with its hint, for a source that reads a file, and
	 * hides it for any other, whose fields an add-on shows.
	 */
	function syncSource() {
		var type = currentType();
		var isUpload = isUploadChosen();
		fileField.hidden = ! isUpload;
		if ( isUpload ) {
			var kind = type === 'csv' ? 'csv' : 'ics';
			fileInput.setAttribute( 'accept', fileInput.getAttribute( 'data-incalendar-accept-' + kind ) || '' );
			fileHint.textContent = fileHint.getAttribute( 'data-incalendar-hint-' + kind ) || '';
			// The sample is a CSV file: its line shows for that source alone.
			if ( fileSample ) {
				fileSample.hidden = kind !== 'csv';
			}
		}
		wp.hooks.doAction( 'incalendar.import.sourceChanged', type, isUpload );
	}

	/* ------------------------------------------------------------ the preview */

	function buildRow( row ) {
		var tr = document.createElement( 'tr' );
		tr.appendChild( make( 'td', 'incalendar-log__message', row.title ) );
		tr.appendChild( make( 'td', '', row.when ) );
		tr.appendChild( make( 'td', '', row.venue ) );
		tr.appendChild( make( 'td', '', row.recurrence ) );
		var action = make( 'td' );
		action.appendChild( pill( ACTIONS.indexOf( row.action ) === -1 ? 'failed' : row.action ) );
		tr.appendChild( action );
		tr.appendChild( make( 'td', '', ( row.notes || [] ).join( ' ' ) ) );
		return tr;
	}

	/**
	 * One select per column of the CSV file, with the field it fills and its value
	 * in the first row.
	 */
	function buildMap( csv ) {
		clear( mapFields );
		csv.headers.forEach( function ( header, index ) {
			var id = 'incalendar-import-map-' + index;
			var field = make( 'div', 'incalendar-field' );
			var label = make( 'label', 'incalendar-field__label', header !== '' ? header : fill( i18n.column, index + 1 ) );
			label.htmlFor = id;
			var select = make( 'select', 'incalendar-input' );
			select.id = id;
			select.setAttribute( 'data-incalendar-column', String( index ) );
			select.setAttribute( 'aria-describedby', id + '-hint' );
			csv.fields.forEach( function ( choice ) {
				var option = make( 'option', '', choice[ 1 ] );
				option.value = choice[ 0 ];
				select.appendChild( option );
			} );
			select.value = csv.map[ index ] || '';
			var sample = csv.sample[ index ] || '';
			var hint = make( 'p', 'incalendar-field__hint', sample !== '' ? fill( i18n.sample, sample ) : i18n.sampleEmpty );
			hint.id = id + '-hint';
			field.appendChild( label );
			field.appendChild( select );
			field.appendChild( hint );
			mapFields.appendChild( field );
		} );
	}

	function showPreview( data, rebuildMap ) {
		previewIntro.textContent = data.intro || '';
		Array.prototype.forEach.call( tiles, function ( tile, index ) {
			tile.textContent = data.tiles && data.tiles[ index ] !== undefined ? data.tiles[ index ] : '0';
		} );

		clear( rowsBody );
		( data.rows || [] ).forEach( function ( row ) {
			rowsBody.appendChild( buildRow( row ) );
		} );

		clear( errorsList );
		( data.errors || [] ).forEach( function ( line ) {
			errorsList.appendChild( make( 'li', '', line ) );
		} );
		errorsSummary.textContent = data.errors_text || '';
		errorsBox.hidden = ! ( data.errors && data.errors.length );

		if ( data.csv ) {
			if ( rebuildMap || ! mapFields.firstChild ) {
				buildMap( data.csv );
			} else {
				Array.prototype.forEach.call( mapFields.querySelectorAll( 'select' ), function ( select ) {
					select.value = data.csv.map[ Number( select.getAttribute( 'data-incalendar-column' ) ) ] || '';
				} );
			}
			mapBox.hidden = false;
		} else {
			clear( mapFields );
			mapBox.hidden = true;
		}

		var bar = ui.main.progress.querySelector( '.incalendar-progress__bar' );
		if ( bar ) {
			bar.style.width = '0';
		}
		ui.main.progress.hidden = true;
		ui.main.status.textContent = '';
		startButton.hidden = ! data.total;
		cancelButton.hidden = false;
		setBusy( startButton, false, i18n.import );
		previewBox.hidden = false;
	}

	/**
	 * Takes the preview away; the staged import is discarded unless it ran.
	 */
	function resetPreview( discard ) {
		if ( discard && state.job && ! state.finished ) {
			request( 'incalendar_import_discard', [], { job: state.job } ).catch( function () {} );
		}
		state.job = '';
		state.file = null;
		state.finished = false;
		previewBox.hidden = true;
	}

	function setMapDisabled( disabled ) {
		Array.prototype.forEach.call( mapFields.querySelectorAll( 'select' ), function ( select ) {
			select.disabled = disabled;
		} );
	}

	form.addEventListener( 'submit', function ( event ) {
		event.preventDefault();
		if ( state.busy ) {
			return;
		}
		var type = currentType();
		var file = null;
		if ( isUploadChosen() ) {
			file = fileInput.files && fileInput.files[ 0 ] ? fileInput.files[ 0 ] : null;
			if ( ! file ) {
				say( formStatus, i18n.noFile );
				fileInput.focus();
				return;
			}
			if ( config.maxBytes && file.size > config.maxBytes ) {
				say( formStatus, i18n.tooLarge );
				fileInput.focus();
				return;
			}
		}
		// An add-on checks its own fields: a sentence stops the preview, and is said.
		var problem = wp.hooks.applyFilters( 'incalendar.import.validate', '', type, form );
		if ( problem ) {
			say( formStatus, String( problem ) );
			return;
		}

		var pairs = formPairs();
		state.busy = true;
		setBusy( previewButton, true );
		hideOutcomes( ui.main );
		say( formStatus, i18n.reading );

		request( 'incalendar_import_preview', pairs, { file: file, previous: state.finished ? '' : state.job } )
			.then( function ( data ) {
				state.job = data.job;
				state.file = file;
				state.pairs = pairs;
				state.finished = false;
				showPreview( data, true );
				say( formStatus, i18n.previewed );
				previewTitle.focus();
			} )
			.catch( function ( error ) {
				state.job = '';
				previewBox.hidden = true;
				showError( ui.main, error.message, error.data ? error.data.errors : [] );
				say( formStatus, error.message );
			} )
			.then( function () {
				state.busy = false;
				setBusy( previewButton, false );
			} );
	} );

	form.addEventListener( 'change', function ( event ) {
		var target = event.target;
		if ( target && target.hasAttribute( 'data-incalendar-import-source' ) ) {
			syncSource();
		}
		// The fields whose change does not touch what the preview staged: an add-on's own.
		var keeps = wp.hooks.applyFilters( 'incalendar.import.keepsPreview', [] );
		var kept = target && Array.isArray( keeps ) && keeps.indexOf( target.name ) !== -1;
		if ( previewBox.hidden || state.busy || ( kept && ! state.finished ) ) {
			return;
		}
		// What was staged no longer matches the form.
		resetPreview( true );
		say( formStatus, i18n.changed );
	} );

	mapFields.addEventListener( 'change', function () {
		if ( state.busy || ! state.job || ! state.file ) {
			return;
		}
		var map = {};
		Array.prototype.forEach.call( mapFields.querySelectorAll( 'select' ), function ( select ) {
			map[ select.getAttribute( 'data-incalendar-column' ) ] = select.value;
		} );

		state.busy = true;
		say( mapStatus, i18n.remapping );
		request( 'incalendar_import_remap', state.pairs, { file: state.file, previous: state.job, map: map } )
			.then( function ( data ) {
				state.job = data.job;
				showPreview( data, false );
				say( mapStatus, i18n.previewed );
			} )
			.catch( function ( error ) {
				state.job = '';
				previewBox.hidden = true;
				showError( ui.main, error.message, error.data ? error.data.errors : [] );
				say( formStatus, error.message );
			} )
			.then( function () {
				state.busy = false;
			} );
	} );

	/* ------------------------------------------------------------- the import */

	startButton.addEventListener( 'click', function () {
		if ( state.busy || ! state.job || state.finished ) {
			return;
		}
		state.busy = true;
		setBusy( startButton, true );
		cancelButton.hidden = true;
		setMapDisabled( true );
		hideOutcomes( ui.main );
		ui.main.progress.hidden = false;
		say( ui.main.status, i18n.starting );

		runBatches(
			state.job,
			progressIn( ui.main ),
			function ( data ) {
				state.busy = false;
				state.finished = true;
				setBusy( startButton, false, i18n.import );
				startButton.hidden = true;
				showDone( ui.main, data );
				say( ui.main.status, data.summary );
				// An add-on goes on from here: what it keeps of the run, with the form as it was imported.
				wp.hooks.doAction( 'incalendar.import.finished', data, currentType(), form );
			},
			function ( error ) {
				state.busy = false;
				if ( error.answered ) {
					// The import is gone: nothing to continue.
					setBusy( startButton, false, i18n.import );
					resetPreview( false );
					showError( ui.main, error.message, [] );
					say( formStatus, error.message );
					return;
				}
				// What was imported stays; the next press goes on from the last item done.
				setBusy( startButton, false, i18n.continue );
				say( ui.main.status, i18n.failed );
			}
		);
	} );

	cancelButton.addEventListener( 'click', function () {
		if ( state.busy ) {
			return;
		}
		resetPreview( true );
		hideOutcomes( ui.main );
		say( formStatus, i18n.canceled );
		previewButton.focus();
	} );

	syncSource();
} )();
