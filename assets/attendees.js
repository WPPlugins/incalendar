/**
 * Events → Attendees: cancels a seat, resends a confirmation, marks a
 * registration as spam or not, applies the bulk actions and adds a
 * registration, through inCalendar's REST routes under incalendar/v1/attendees,
 * without reloading the page. Every request carries the REST API's nonce;
 * every answer brings the counts back, which the tiles show, and a live region
 * says what happened.
 *
 * Another script of the screen builds on this one through wp.hooks
 * (docs/extension-points.md): the filter incalendar.attendees.click sees every
 * click on a button of the screen first, and takes it by answering true,
 * incalendar.attendees.bulkDone follows the answer of a bulk action,
 * incalendar.attendees.countsUpdated follows the counts of every answer,
 * incalendar.attendees.addSeat and incalendar.attendees.addBody add to what "Add
 * registration" sends, and incalendar.attendees.ready hands it
 * window.incalendarAttendees (what it uses of this one) once this script started;
 * window.incalendarAttendees.started says so to a script loaded after.
 *
 * Nothing here opens a browser dialog: Cancel is confirmed in place. Without
 * this script the page is a list, and a note says so.
 */
( function () {
	'use strict';

	// What another script of the screen uses of this one (docs/extension-points.md): it says
	// whether this script started, false until it did, so a script loaded on a page where it
	// does not start (no screen, no fetch) does nothing.
	window.incalendarAttendees = window.incalendarAttendees || {};
	window.incalendarAttendees.started = false;

	var root = document.querySelector( '.incalendar-attendees[data-incalendar-attendees]' );
	if ( ! root || typeof window.fetch !== 'function' ) {
		return;
	}

	var rest = root.getAttribute( 'data-incalendar-rest' ) || '';
	var nonce = root.getAttribute( 'data-incalendar-nonce' ) || '';
	var live = root.querySelector( '[data-incalendar-attendees-live]' );
	var text = {};
	try {
		text = JSON.parse( root.getAttribute( 'data-incalendar-i18n' ) || '{}' ) || {};
	} catch ( error ) {
		text = {};
	}

	/**
	 * A text of the page, its placeholders (%s, %d, %1$d) filled in.
	 *
	 * @param {string} key    The text's key.
	 * @param {Array}  values What fills the placeholders, in order.
	 * @param {Object} words  The texts to read it from; the page's by default.
	 * @return {string} The text.
	 */
	function format( key, values, words ) {
		var next = 0;
		var from = words && 'object' === typeof words ? words : text;
		return String( from[ key ] || '' ).replace( /%(?:(\d+)\$)?[sd]/g, function ( match, position ) {
			var index = position ? parseInt( position, 10 ) - 1 : next++;
			return values && index < values.length ? String( values[ index ] ) : '';
		} );
	}

	/**
	 * Says a message in the live region, cleared first so a repeated one is read again.
	 *
	 * @param {string} message The message.
	 */
	function announce( message ) {
		if ( ! live || ! message ) {
			return;
		}
		live.textContent = '';
		window.setTimeout( function () {
			live.textContent = message;
		}, 50 );
	}

	/**
	 * Sends an action to the REST API as JSON, with the nonce.
	 *
	 * @param {string} path The route under incalendar/v1/.
	 * @param {Object} body The parameters.
	 * @return {Promise<Object>} The answer; rejected with the site's message when it refuses.
	 */
	function request( path, body ) {
		return window.fetch( rest + path, {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': nonce,
			},
			body: JSON.stringify( body || {} ),
		} ).catch( function () {
			throw new Error( format( 'failed' ) );
		} ).then( reply );
	}

	/**
	 * Reads a route of the REST API, with the nonce.
	 *
	 * @param {string} path The route under incalendar/v1/, with its query (query()).
	 * @return {Promise<Object>} The answer; rejected with the site's message when it refuses.
	 */
	function read( path ) {
		return window.fetch( rest + path, {
			method: 'GET',
			credentials: 'same-origin',
			headers: {
				'X-WP-Nonce': nonce,
			},
		} ).catch( function () {
			throw new Error( format( 'failed' ) );
		} ).then( reply );
	}

	/**
	 * An answer of the REST API, read as JSON.
	 *
	 * @param {Response} response The response.
	 * @return {Promise<Object>} The data; rejected with the site's message when it refused.
	 */
	function reply( response ) {
		return response.json().catch( function () {
			return {};
		} ).then( function ( data ) {
			if ( ! response.ok ) {
				throw new Error( data && data.message ? data.message : format( 'failed' ) );
			}
			return data;
		} );
	}

	/**
	 * A parameter of a route's query, after the route's address: '?' or '&' first, as the
	 * REST API's address already has a query on a site without pretty permalinks.
	 *
	 * @param {string} name  The parameter.
	 * @param {string} value Its value.
	 * @return {string} The parameter, encoded.
	 */
	function query( name, value ) {
		return ( -1 === rest.indexOf( '?' ) ? '?' : '&' ) + name + '=' + encodeURIComponent( value );
	}

	/**
	 * Writes a view's count.
	 *
	 * @param {string} view  'confirmed', 'canceled' or 'spam'.
	 * @param {number} count The count.
	 */
	function setView( view, count ) {
		if ( 'number' !== typeof count ) {
			return;
		}
		root.querySelectorAll( '[data-incalendar-view-count="' + view + '"]' ).forEach( function ( node ) {
			node.textContent = String( count );
		} );
	}

	/**
	 * Adds to a view's count, which the answers do not carry.
	 *
	 * @param {string} view The view.
	 * @param {number} more How many more.
	 */
	function addToView( view, more ) {
		root.querySelectorAll( '[data-incalendar-view-count="' + view + '"]' ).forEach( function ( node ) {
			node.textContent = String( ( parseInt( node.textContent.replace( /\D/g, '' ), 10 ) || 0 ) + more );
		} );
	}

	/**
	 * Shows the counts an answer brings: in the tiles, the views and the overbooked line.
	 *
	 * @param {Object} counts registered, capacity (null: no limit), spam, overbooked and
	 *                        overbooked_text, translated where the number decides its words, and the
	 *                        others the answer carries, which incalendar.attendees.countsUpdated hands on.
	 */
	function updateCounts( counts ) {
		if ( ! counts || 'object' !== typeof counts ) {
			return;
		}
		[ 'registered', 'capacity', 'spam' ].forEach( function ( key ) {
			if ( ! Object.prototype.hasOwnProperty.call( counts, key ) ) {
				return;
			}
			var value = null === counts[ key ] ? format( 'noLimit' ) : String( counts[ key ] );
			root.querySelectorAll( '[data-incalendar-count="' + key + '"]' ).forEach( function ( node ) {
				node.textContent = value;
			} );
		} );
		setView( 'confirmed', counts.registered );
		setView( 'spam', counts.spam );
		var over = root.querySelector( '[data-incalendar-overbooked]' );
		if ( over && 'number' === typeof counts.overbooked ) {
			over.hidden = counts.overbooked <= 0;
			over.textContent = counts.overbooked_text || '';
		}
		wp.hooks.doAction( 'incalendar.attendees.countsUpdated', counts, root );
	}

	/**
	 * A row's attendee name.
	 *
	 * @param {Element} row The row.
	 * @return {string} The name.
	 */
	function nameOf( row ) {
		var name = row.querySelector( '[data-incalendar-name]' );
		return name ? name.textContent : '';
	}

	/**
	 * Takes a row out of the list, keeping the keyboard's place on the next one.
	 *
	 * @param {Element} row The row.
	 */
	function removeRow( row ) {
		var next = row.nextElementSibling || row.previousElementSibling;
		var focused = row.contains( document.activeElement );
		row.parentNode.removeChild( row );
		if ( focused ) {
			var target = next ? next.querySelector( 'button, input' ) : null;
			( target || root.querySelector( '.incalendar-table-wrap' ) || root ).focus();
		}
	}

	/**
	 * Cancels a row's seat, emailing the registrant when the row's box says so.
	 *
	 * @param {Element} button The row's "Cancel this seat" button.
	 */
	function cancelSeat( button ) {
		var row = button.closest( '[data-incalendar-row]' );
		if ( ! row || 'true' === button.getAttribute( 'aria-disabled' ) ) {
			return;
		}
		var box = row.querySelector( '[data-incalendar-email-registrant]' );
		var name = nameOf( row );
		button.setAttribute( 'aria-disabled', 'true' );
		request( 'attendees/' + row.getAttribute( 'data-incalendar-attendee' ) + '/cancel', { email_registrant: !! ( box && box.checked ) } ).then( function ( data ) {
			updateCounts( data.counts );
			addToView( 'canceled', 1 );
			removeRow( row );
			announce( format( 'canceled', [ name ] ) );
		} ).catch( function ( error ) {
			button.removeAttribute( 'aria-disabled' );
			announce( error.message );
		} );
	}

	/**
	 * Sends a row's registration its confirmation again, with a new link.
	 *
	 * @param {Element} button The row's "Resend confirmation" button.
	 */
	function resend( button ) {
		var row = button.closest( '[data-incalendar-row]' );
		if ( ! row || 'true' === button.getAttribute( 'aria-disabled' ) ) {
			return;
		}
		button.setAttribute( 'aria-disabled', 'true' );
		request( 'attendees/registrations/' + row.getAttribute( 'data-incalendar-registration' ) + '/resend', {} ).then( function () {
			announce( format( 'resent' ) );
		} ).catch( function ( error ) {
			announce( error.message );
		} ).then( function () {
			button.removeAttribute( 'aria-disabled' );
		} );
	}

	/**
	 * Marks a row's registration as spam, or not: its rows leave the view.
	 *
	 * @param {Element} button The row's "Mark as spam" or "Not spam" button.
	 */
	function markSpam( button ) {
		var row = button.closest( '[data-incalendar-row]' );
		if ( ! row || 'true' === button.getAttribute( 'aria-disabled' ) ) {
			return;
		}
		var registration = row.getAttribute( 'data-incalendar-registration' );
		var asSpam = '1' === button.getAttribute( 'data-incalendar-spam' );
		button.setAttribute( 'aria-disabled', 'true' );
		request( 'attendees/registrations/' + registration + '/spam', { spam: asSpam } ).then( function ( data ) {
			updateCounts( data.counts );
			root.querySelectorAll( '[data-incalendar-row][data-incalendar-registration="' + registration + '"]' ).forEach( function ( each ) {
				removeRow( each );
			} );
			announce( format( asSpam ? 'markedSpam' : 'notSpam' ) );
		} ).catch( function ( error ) {
			button.removeAttribute( 'aria-disabled' );
			announce( error.message );
		} );
	}


	/**
	 * A field's value in a form, '' without it.
	 *
	 * @param {HTMLFormElement} form The form.
	 * @param {string}          name The field's name.
	 * @return {string} The value.
	 */
	function value( form, name ) {
		var field = form.elements.namedItem( name );
		return field && 'value' in field ? String( field.value ) : '';
	}

	/**
	 * Whether a checkbox of a form is ticked.
	 *
	 * @param {HTMLFormElement} form The form.
	 * @param {string}          name The checkbox's name.
	 * @return {boolean} Ticked.
	 */
	function ticked( form, name ) {
		var field = form.elements.namedItem( name );
		return !! ( field && field.checked );
	}

	/**
	 * Applies the bulk action to the rows selected: a canceled row leaves the view, another
	 * done is unticked, then incalendar.attendees.bulkDone hands the answer on before the counts
	 * are shown.
	 *
	 * @param {HTMLFormElement} form  The bulk form.
	 * @param {Event}           event The submit.
	 */
	function bulk( form, event ) {
		event.preventDefault();
		if ( 'true' === form.getAttribute( 'aria-busy' ) ) {
			return;
		}
		var action = value( form, 'bulk_action' );
		var ids = Array.prototype.map.call( root.querySelectorAll( '[data-incalendar-pick]:checked' ), function ( box ) {
			return parseInt( box.value, 10 );
		} ).slice( 0, 200 );
		if ( ! ids.length ) {
			announce( format( 'pickFirst' ) );
			return;
		}
		form.setAttribute( 'aria-busy', 'true' );
		request( 'attendees/bulk', { action: action, ids: ids } ).then( function ( data ) {
			var done = data.done || [];
			done.forEach( function ( id ) {
				var row = root.querySelector( '[data-incalendar-row][data-incalendar-attendee="' + id + '"]' );
				if ( ! row ) {
					return;
				}
				if ( 'cancel' === action ) {
					removeRow( row );
					return;
				}
				var box = row.querySelector( '[data-incalendar-pick]' );
				if ( box ) {
					box.checked = false;
				}
			} );
			if ( 'cancel' === action ) {
				addToView( 'canceled', done.length );
			}
			// Another script of the screen marks the rows of an action of its own.
			wp.hooks.doAction( 'incalendar.attendees.bulkDone', action, done, data, form );
			updateCounts( data.counts );
			announce( format( 'bulkDone', [ done.length, ( data.unchanged || [] ).length ] ) );
		} ).catch( function ( error ) {
			announce( error.message );
		} ).then( function () {
			form.removeAttribute( 'aria-busy' );
		} );
	}

	/**
	 * Adds a seat to the "Add registration" form: a copy of the first, emptied, with a
	 * button that removes it, up to the most a registration takes. Its name is not
	 * required: a seat left empty is one the server leaves out, so a seat added once
	 * too often never stops the form.
	 *
	 * @param {HTMLFormElement} form The form.
	 */
	function addSeat( form ) {
		var list = form.querySelector( '[data-incalendar-seats]' );
		var seats = list.querySelectorAll( '[data-incalendar-seat]' );
		var most = parseInt( list.getAttribute( 'data-incalendar-most' ), 10 ) || 50;
		if ( seats.length >= most ) {
			announce( format( 'mostSeats' ) );
			return;
		}
		var copy = seats[ 0 ].cloneNode( true );
		copy.querySelectorAll( 'input' ).forEach( function ( input ) {
			input.value = '';
			input.required = false;
		} );
		var remove = document.createElement( 'button' );
		remove.type = 'button';
		remove.className = 'incalendar-button incalendar-button--quiet';
		remove.setAttribute( 'data-incalendar-remove-seat', '' );
		remove.textContent = format( 'removeSeat' );
		copy.appendChild( remove );
		list.appendChild( copy );
		numberSeats( list );
		copy.querySelector( 'input' ).focus();
	}

	/**
	 * Removes a seat the "Add a seat" button added, numbers the others again, and gives
	 * the keyboard's place to the seat before it.
	 *
	 * @param {HTMLButtonElement} button The seat's "Remove this seat".
	 */
	function removeSeat( button ) {
		var seat = button.closest( '[data-incalendar-seat]' );
		var list = seat ? seat.parentNode : null;
		if ( ! list ) {
			return;
		}
		var before = seat.previousElementSibling;
		list.removeChild( seat );
		numberSeats( list );
		var input = before ? before.querySelector( 'input' ) : null;
		if ( input ) {
			input.focus();
		}
	}

	/**
	 * Numbers the seats of the "Add registration" form in order: each legend, and the IDs
	 * of its fields with their labels, so no two fields share one.
	 *
	 * @param {HTMLElement} list The seats' list.
	 */
	function numberSeats( list ) {
		list.querySelectorAll( '[data-incalendar-seat]' ).forEach( function ( seat, index ) {
			var number = index + 1;
			seat.querySelector( 'legend' ).textContent = format( 'seat', [ number ] );
			seat.querySelectorAll( 'input, select' ).forEach( function ( input ) {
				input.id = input.id.replace( /-\d+-/, '-' + number + '-' );
			} );
			seat.querySelectorAll( 'label' ).forEach( function ( label ) {
				label.htmlFor = label.htmlFor.replace( /-\d+-/, '-' + number + '-' );
			} );
		} );
	}

	/**
	 * An answer of a filter that should be an object: the answer, or what was asked when it is
	 * none (null, an array, a text).
	 *
	 * @param {*}      answer The answer.
	 * @param {Object} asked  What the filter was given.
	 * @return {Object} The object.
	 */
	function plain( answer, asked ) {
		return answer && 'object' === typeof answer && ! Array.isArray( answer ) ? answer : asked;
	}

	/**
	 * Adds a registration, then shows the page again with it and a notice of the
	 * seats added. Each seat's row passes incalendar.attendees.addSeat, and what is sent
	 * incalendar.attendees.addBody: an answer that is no object is the seat's or the form's.
	 *
	 * @param {HTMLFormElement} form  The "Add registration" form.
	 * @param {Event}           event The submit.
	 */
	function add( form, event ) {
		event.preventDefault();
		if ( 'true' === form.getAttribute( 'aria-busy' ) ) {
			return;
		}
		var status = form.querySelector( '[data-incalendar-add-status]' );
		var seats = Array.prototype.map.call( form.querySelectorAll( '[data-incalendar-seat]' ), function ( seat ) {
			var row = {
				name: seat.querySelector( '[data-incalendar-seat-name]' ).value,
				email: seat.querySelector( '[data-incalendar-seat-email]' ).value,
			};
			return plain( wp.hooks.applyFilters( 'incalendar.attendees.addSeat', row, seat, form ), row );
		} );
		var body = {
			event: parseInt( value( form, 'event' ), 10 ),
			date: value( form, 'date' ),
			name: value( form, 'name' ),
			email: value( form, 'email' ),
			attendees: seats,
			over_capacity: ticked( form, 'over_capacity' ),
			send_email: ticked( form, 'send_email' ),
		};
		body = plain( wp.hooks.applyFilters( 'incalendar.attendees.addBody', body, form ), body );
		form.setAttribute( 'aria-busy', 'true' );
		if ( status ) {
			status.textContent = '';
		}
		request( 'attendees', body ).then( function ( data ) {
			var url = new window.URL( window.location.href );
			url.searchParams.set( 'incalendar_added', String( ( data.attendees || seats ).length ) );
			url.searchParams.delete( 'paged' );
			window.location.assign( url.toString() );
		} ).catch( function ( error ) {
			form.removeAttribute( 'aria-busy' );
			if ( status ) {
				status.textContent = error.message;
			}
		} );
	}

	root.addEventListener( 'click', function ( event ) {
		var button = event.target && event.target.closest ? event.target.closest( 'button' ) : null;
		if ( ! button || ! root.contains( button ) ) {
			return;
		}
		// Another script of the screen sees every click first: true (only true) means it took it.
		if ( true === wp.hooks.applyFilters( 'incalendar.attendees.click', false, button, event ) ) {
			return;
		}
		if ( button.hasAttribute( 'data-incalendar-cancel' ) ) {
			cancelSeat( button );
		} else if ( button.hasAttribute( 'data-incalendar-resend' ) ) {
			resend( button );
		} else if ( button.hasAttribute( 'data-incalendar-spam' ) ) {
			markSpam( button );
		} else if ( button.hasAttribute( 'data-incalendar-add-seat' ) ) {
			addSeat( button.closest( 'form' ) );
		} else if ( button.hasAttribute( 'data-incalendar-remove-seat' ) ) {
			removeSeat( button );
		}
	} );

	root.querySelectorAll( 'form[data-incalendar-bulk]' ).forEach( function ( form ) {
		form.addEventListener( 'submit', function ( event ) {
			bulk( form, event );
		} );
	} );

	root.querySelectorAll( 'form[data-incalendar-add]' ).forEach( function ( form ) {
		form.addEventListener( 'submit', function ( event ) {
			add( form, event );
		} );
	} );

	var pickAll = root.querySelector( '[data-incalendar-pick-all]' );
	if ( pickAll ) {
		pickAll.addEventListener( 'change', function () {
			root.querySelectorAll( '[data-incalendar-pick]' ).forEach( function ( box ) {
				box.checked = pickAll.checked;
			} );
		} );
	}

	root.classList.add( 'has-script' );

	// What another script of the screen uses of this one, and that this one started: a script
	// loaded after it reads started, one loaded before listens to ready.
	window.incalendarAttendees.root = root;
	window.incalendarAttendees.request = request;
	window.incalendarAttendees.read = read;
	window.incalendarAttendees.query = query;
	window.incalendarAttendees.format = format;
	window.incalendarAttendees.announce = announce;
	window.incalendarAttendees.updateCounts = updateCounts;
	window.incalendarAttendees.addToView = addToView;
	window.incalendarAttendees.removeRow = removeRow;
	window.incalendarAttendees.nameOf = nameOf;
	window.incalendarAttendees.started = true;
	wp.hooks.doAction( 'incalendar.attendees.ready', window.incalendarAttendees );
} )();
