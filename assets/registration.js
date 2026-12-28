/**
 * inCalendar's registration form.
 *
 * On load it asks the availability route, past any cache, and redraws the form
 * from the answer, so a cached page never offers seats that are gone. It shows
 * one row per seat chosen, never more than the date has left or the event
 * takes, and sends the registration as JSON to the registrations route, one
 * submission at a time, saying what happened in the form's live region. When
 * the site turns the request away before the route sees it (a REST API closed
 * to visitors, a firewall), the form posts as it does without the script.
 * Without the script the form posts to admin-post.php, every seat row shows,
 * and the named ones count. A form the browser restores from its back-forward
 * cache is free again, not busy as it was left.
 *
 * Another script, such as the ticket form's of the add-on that sells tickets,
 * builds on this one through wp.hooks (docs/extension-points.md): the actions
 * incalendar.registration.ready (a form set up), incalendar.registration.state (a
 * form redrawn from the availability route) and incalendar.registration.restored
 * (a form free again after a submission or a restore); the filters
 * incalendar.registration.limitSeats (true: it limited the seats itself),
 * incalendar.registration.body (what is sent) and incalendar.registration.answer
 * (true: it took the route's answer, and the form stays busy); and
 * window.incalendarRegistrationForm.showSeats( root, count ); the forms already
 * started are in window.incalendarRegistrationForm.forms, so a script that loads
 * after they started (an optimizer may delay every script) sets them up too.
 * The forms start once the page's scripts are in, where the page allows it.
 */
( function () {
	'use strict';

	/**
	 * Sets up one form.
	 *
	 * @param {HTMLElement} root The section.incalendar-registration[data-incalendar-registration].
	 */
	function init( root ) {
		var form = root.querySelector( '[data-incalendar-registration-form]' );
		if ( ! form || ! window.fetch || ! window.FormData ) {
			return;
		}
		var seats = root.querySelector( '[data-incalendar-registration-seats]' );
		var seatsField = root.querySelector( '[data-incalendar-registration-seats-field]' );
		var date = root.querySelector( '[data-incalendar-registration-date]' );
		var name = form.querySelector( '[name="name"]' );
		var first = form.querySelector( '[name="attendees[1][name]"]' );
		var copied = '';

		// With the script, the seats follow the number chosen.
		if ( seatsField ) {
			seatsField.hidden = false;
		}
		root.querySelectorAll( '[data-incalendar-registration-nojs]' ).forEach( function ( note ) {
			note.hidden = true;
		} );
		if ( seats ) {
			seats.addEventListener( 'change', function () {
				showSeats( root, parseInt( seats.value, 10 ) || 1 );
			} );
		}
		if ( date ) {
			date.addEventListener( 'change', function () {
				limitSeats( root );
			} );
		}
		// The registrant's name fills the first seat while that seat is empty or still the copy.
		if ( name && first ) {
			name.addEventListener( 'input', function () {
				if ( '' === first.value || copied === first.value ) {
					first.value = name.value;
					copied = name.value;
				}
			} );
		}
		form.addEventListener( 'submit', function ( event ) {
			submit( root, event );
		} );

		// The form is set up: another script adds its own to it, now (incalendar.registration.ready)
		// or, loaded later, from the list of the forms started.
		window.incalendarRegistrationForm.forms.push( root );
		wp.hooks.doAction( 'incalendar.registration.ready', root );
		limitSeats( root );
		refresh( root );
	}

	/**
	 * Asks the availability route, past any cache, and redraws the form from its answer.
	 * The route's own 404 (incalendar_not_available) means the event no longer takes
	 * registrations: the form goes. Any other 404, of a firewall or of a REST API closed
	 * to visitors, leaves the form, which posts without its script then.
	 *
	 * @param {HTMLElement} root The section.
	 * @return {Promise} Settles once the form is redrawn, or left as the server drew it.
	 */
	function refresh( root ) {
		var url = root.getAttribute( 'data-incalendar-availability' );
		if ( ! url ) {
			return Promise.resolve();
		}
		return fetch( url, { cache: 'no-store', credentials: 'same-origin' } )
			.then( function ( response ) {
				if ( 404 === response.status ) {
					return response.json().then( function ( answer ) {
						if ( answer && 'incalendar_not_available' === answer.code ) {
							root.remove();
						}
						return null;
					} );
				}
				return response.ok ? response.json() : null;
			} )
			.then( function ( state ) {
				if ( state && state.status ) {
					applyState( root, state );
				}
			} )
			.catch( function () {
				// The form stays as the server drew it.
			} );
	}

	/**
	 * Draws the form from a state of the availability route: the dates offered, with
	 * their notes and the full ones disabled, or the message in place of the form.
	 *
	 * @param {HTMLElement} root  The section.
	 * @param {Object}      state status, message, series, dates (each key, label, left, full, note,
	 *                            and what another script reads of them) and max.
	 */
	function applyState( root, state ) {
		var form = root.querySelector( '[data-incalendar-registration-form]' );
		var status = root.querySelector( '[data-incalendar-registration-status]' );
		var select = root.querySelector( '[data-incalendar-registration-date]' );
		var series = root.querySelector( '[data-incalendar-registration-series]' );
		var dates = state.dates || [];
		var open = 'open' === state.status;

		if ( status ) {
			status.textContent = state.message || '';
			status.hidden = open;
		}
		if ( form ) {
			form.hidden = ! open;
		}
		if ( select ) {
			var current = select.value;
			select.textContent = '';
			dates.forEach( function ( date ) {
				var option = document.createElement( 'option' );
				option.value = date.key;
				option.textContent = date.note ? date.label + ' — ' + date.note : date.label;
				option.disabled = !! date.full;
				option.setAttribute( 'data-incalendar-left', null === date.left ? '' : String( date.left ) );
				option.selected = date.key === current && ! date.full;
				select.appendChild( option );
			} );
		}
		if ( series && dates[ 0 ] ) {
			series.textContent = dates[ 0 ].note ? dates[ 0 ].label + ' — ' + dates[ 0 ].note : dates[ 0 ].label;
			series.setAttribute( 'data-incalendar-left', null === dates[ 0 ].left ? '' : String( dates[ 0 ].left ) );
		}
		// The dates are redrawn: another script reads what the state says of them.
		wp.hooks.doAction( 'incalendar.registration.state', root, state );
		// The most seats one registration takes now: a page cached before the event lowered it offers no more.
		root.setAttribute( 'data-incalendar-max', state.max ? String( state.max ) : '' );
		limitSeats( root );
	}

	/**
	 * Offers no more seats than the chosen date (or the series) has left, nor than one
	 * registration takes as the availability route last said, then shows the rows of the
	 * seats chosen. Another script that limits the seats of its own form itself, such as the
	 * ticket form's, says so through incalendar.registration.limitSeats.
	 *
	 * @param {HTMLElement} root The section.
	 */
	function limitSeats( root ) {
		if ( true === wp.hooks.applyFilters( 'incalendar.registration.limitSeats', false, root ) ) {
			return;
		}
		var seats = root.querySelector( '[data-incalendar-registration-seats]' );
		if ( ! seats ) {
			return;
		}
		var select = root.querySelector( '[data-incalendar-registration-date]' );
		var source = select ? select.options[ select.selectedIndex ] : root.querySelector( '[data-incalendar-registration-series]' );
		var left = source ? source.getAttribute( 'data-incalendar-left' ) : '';
		var most = left ? Math.max( 1, parseInt( left, 10 ) ) : seats.options.length;
		var cap = parseInt( root.getAttribute( 'data-incalendar-max' ), 10 );
		if ( cap > 0 ) {
			most = Math.min( most, cap );
		}

		Array.prototype.forEach.call( seats.options, function ( option ) {
			option.disabled = parseInt( option.value, 10 ) > most;
		} );
		if ( parseInt( seats.value, 10 ) > most ) {
			seats.value = String( most );
		}
		showSeats( root, parseInt( seats.value, 10 ) || 1 );
	}

	/**
	 * Shows the rows of the seats chosen and hides the others, whose fields are disabled
	 * so they are neither sent nor checked; each seat shown needs its name.
	 *
	 * @param {HTMLElement} root  The section.
	 * @param {number}      count The seats chosen.
	 */
	function showSeats( root, count ) {
		root.querySelectorAll( '[data-incalendar-registration-seat]' ).forEach( function ( seat ) {
			var shown = parseInt( seat.getAttribute( 'data-incalendar-registration-seat' ), 10 ) <= count;
			seat.hidden = ! shown;
			seat.querySelectorAll( 'input' ).forEach( function ( input ) {
				input.disabled = ! shown;
				if ( /\[name\]$/.test( input.name ) ) {
					input.required = shown;
				}
			} );
		} );
	}

	/**
	 * Sends the registration as JSON: the date, the registrant, the seats shown, the
	 * trap and any field a challenge added, as incalendar.registration.body leaves them. A
	 * second submit while one is on its way does nothing, so a double click never
	 * registers twice. An answer another script takes (incalendar.registration.answer), such
	 * as one that names the page to pay on, leaves the form busy. An answer that is not the
	 * route's own, a 401, 403 or 404 of a REST API closed to visitors or of a firewall,
	 * means the request never reached it: the form then posts without its script, to
	 * admin-post.php. Never after a 2xx or a 5xx, when it may have registered.
	 *
	 * @param {HTMLElement} root  The section.
	 * @param {Event}       event The form's submit event.
	 */
	function submit( root, event ) {
		event.preventDefault();
		if ( root.getAttribute( 'aria-busy' ) === 'true' ) {
			return;
		}
		var form = event.target;
		var button = form.querySelector( '[type="submit"]' );
		var label = button ? button.textContent : '';
		var data = new FormData( form );
		var trap = form.querySelector( '.incalendar-registration__trap input' );
		var body = {
			date: data.get( 'date' ) || '',
			name: data.get( 'name' ) || '',
			email: data.get( 'email' ) || '',
			attendees: [],
		};

		if ( trap ) {
			body[ trap.name ] = trap.value;
		}
		// Any other field goes as it is: the answer of a challenge, such as Turnstile, that a
		// plugin adds through incalendar_registration_form_fields and checks in incalendar_registration_is_spam.
		data.forEach( function ( value, key ) {
			if ( 'string' === typeof value && ! Object.prototype.hasOwnProperty.call( body, key ) && -1 === [ 'action', 'event_id', 'seats' ].indexOf( key ) && 0 !== key.indexOf( 'attendees[' ) ) {
				body[ key ] = value;
			}
		} );
		root.querySelectorAll( '[data-incalendar-registration-seat]' ).forEach( function ( seat ) {
			if ( seat.hidden ) {
				return;
			}
			var inputs = seat.querySelectorAll( 'input' );
			body.attendees.push( { name: inputs[ 0 ].value, email: inputs[ 1 ] ? inputs[ 1 ].value : '' } );
		} );
		// What another script's form adds to it, such as the tickets chosen; an answer that is not
		// an object leaves the body as it was.
		var filtered = wp.hooks.applyFilters( 'incalendar.registration.body', body, root, data );
		if ( filtered && 'object' === typeof filtered ) {
			body = filtered;
		}

		root.setAttribute( 'aria-busy', 'true' );
		if ( button ) {
			// Kept, for a page the browser restores from its back-forward cache (restore()).
			button.setAttribute( 'data-incalendar-idle', label );
			button.setAttribute( 'aria-disabled', 'true' );
			button.textContent = button.getAttribute( 'data-incalendar-busy' ) || label;
		}

		var posted = false;
		fetch( root.getAttribute( 'data-incalendar-submit' ), {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json' },
			body: JSON.stringify( body ),
		} )
			.then( function ( response ) {
				return response.json().then(
					function ( result ) {
						return { ok: response.ok, status: response.status, result: result || null };
					},
					function () {
						return { ok: response.ok, status: response.status, result: null };
					}
				);
			} )
			.then( function ( answer ) {
				if ( answer.ok && answer.result ) {
					if ( true === wp.hooks.applyFilters( 'incalendar.registration.answer', false, answer, root ) ) {
						// Another script took the answer, such as a page to go to: the form stays busy.
						posted = true;
						return null;
					}
					form.hidden = true;
					say( root, answer.result.message || '', false );
					focusTitle( root );
					return null;
				}
				if ( ! fromRoute( answer.result ) && -1 !== [ 401, 403, 404 ].indexOf( answer.status ) ) {
					// The site turned the request away before the route saw it: the form posts as it
					// does without the script. Submitting this way fires no submit event, so it runs
					// once, and works whatever a theme's copy of the form names its fields.
					posted = true;
					HTMLFormElement.prototype.submit.call( form );
					return null;
				}
				say( root, ( answer.result && answer.result.message ) || root.getAttribute( 'data-incalendar-failed' ) || '', true );
				return refresh( root );
			} )
			.catch( function () {
				say( root, root.getAttribute( 'data-incalendar-failed' ) || '', true );
			} )
			.then( function () {
				// A form posted without the script keeps its busy state while the page goes.
				if ( posted ) {
					return;
				}
				root.removeAttribute( 'aria-busy' );
				if ( button ) {
					button.removeAttribute( 'aria-disabled' );
					button.textContent = label;
				}
				wp.hooks.doAction( 'incalendar.registration.restored', root );
			} );
	}

	/**
	 * Frees a form the browser restored from its back-forward cache, as it was left when its
	 * page went elsewhere (or posted without the script): busy, its button saying "Please
	 * wait…", refusing every submit. The button gets its words back, another script hears of
	 * it (incalendar.registration.restored), and the form is redrawn from the availability
	 * route, so it counts the seats taken meanwhile.
	 *
	 * @param {HTMLElement} root The section.
	 */
	function restore( root ) {
		if ( root.getAttribute( 'aria-busy' ) !== 'true' ) {
			return;
		}
		root.removeAttribute( 'aria-busy' );
		var button = root.querySelector( '[type="submit"]' );
		if ( button ) {
			button.removeAttribute( 'aria-disabled' );
			if ( null !== button.getAttribute( 'data-incalendar-idle' ) ) {
				button.textContent = button.getAttribute( 'data-incalendar-idle' );
			}
		}
		wp.hooks.doAction( 'incalendar.registration.restored', root );
		refresh( root );
	}

	/**
	 * Whether an answer is the registrations route's own: InCalendar_Registration_Submit gives each
	 * a code and its HTTP status, where a REST API closed to visitors, a missing route or a
	 * firewall gives neither.
	 *
	 * @param {Object|null} result The answer's JSON, or null for none.
	 * @return {boolean}
	 */
	function fromRoute( result ) {
		return !! result && 'string' === typeof result.code && 'number' === typeof result.status;
	}

	/**
	 * Gives the keyboard's place to the section's heading once the form that had it is
	 * hidden, so it stays where the form was, above the message, rather than going back to
	 * the start of the page.
	 *
	 * @param {HTMLElement} root The section.
	 */
	function focusTitle( root ) {
		var title = document.getElementById( root.getAttribute( 'aria-labelledby' ) || '' );
		if ( ! title ) {
			return;
		}
		title.setAttribute( 'tabindex', '-1' );
		title.focus();
	}

	/**
	 * Says a result in the form's live region, which screen readers announce.
	 *
	 * @param {HTMLElement} root    The section.
	 * @param {string}      text    What to say.
	 * @param {boolean}     isError Whether it is an error.
	 */
	function say( root, text, isError ) {
		var live = root.querySelector( '[data-incalendar-registration-live]' );
		if ( ! live ) {
			return;
		}
		var message = document.createElement( 'p' );
		message.className = 'incalendar-registration__message incalendar-registration__message--' + ( isError ? 'error' : 'success' );
		message.textContent = text;
		live.textContent = '';
		live.appendChild( message );
	}

	/**
	 * Sets up every form of the page.
	 */
	function start() {
		document.querySelectorAll( '[data-incalendar-registration]' ).forEach( init );
	}

	// What another script's form uses of this one (docs/extension-points.md): the forms started,
	// so a script loaded after they started sets them up too, and showSeats().
	window.incalendarRegistrationForm = window.incalendarRegistrationForm || {};
	var started = window.incalendarRegistrationForm.forms || [];
	window.incalendarRegistrationForm.forms = started;
	window.incalendarRegistrationForm.showSeats = showSeats;

	// A page restored from the back-forward cache (the visitor pressed Back on the page the
	// form went to) runs no script again, and comes back busy: undo that.
	if ( window.addEventListener ) {
		window.addEventListener( 'pageshow', function ( event ) {
			if ( event.persisted ) {
				document.querySelectorAll( '[data-incalendar-registration]' ).forEach( restore );
			}
		} );
	}

	// Once every script of the page is in, so the listeners of one loaded after this are there.
	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}
}() );
