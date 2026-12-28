/**
 * Drives the batched migration: fires sequential AJAX requests until the
 * server reports done, updating the progress bar between batches.
 *
 * While it runs, the button shows its busy text and ignores further clicks.
 * It is never given the disabled attribute, which would take it out of the
 * keyboard order while the page is still shown.
 */
( function () {
	'use strict';

	var button = document.getElementById( 'incalendar-migrate-start' );
	if ( ! button || ! window.incalendarMigrate ) {
		return;
	}

	var progressWrap = document.getElementById( 'incalendar-migrate-progress' );
	var bar = progressWrap ? progressWrap.querySelector( '.incalendar-progress__bar' ) : null;
	var status = document.getElementById( 'incalendar-migrate-status' );
	var label = button.textContent;
	var running = false;

	function setStatus( text ) {
		if ( status ) {
			status.textContent = text;
		}
	}

	function setBusy( busy ) {
		running = busy;
		button.textContent = busy ? button.getAttribute( 'data-incalendar-busy' ) || label : label;
		button.classList.toggle( 'is-busy', busy );
		if ( busy ) {
			button.setAttribute( 'aria-disabled', 'true' );
		} else {
			button.removeAttribute( 'aria-disabled' );
		}
	}

	function runBatch() {
		var body = new URLSearchParams();
		body.append( 'action', 'incalendar_migrate_batch' );
		body.append( 'nonce', window.incalendarMigrate.nonce );

		fetch( window.incalendarMigrate.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: body.toString()
		} )
			.then( function ( response ) {
				if ( ! response.ok ) {
					throw new Error( 'HTTP ' + response.status );
				}
				return response.json();
			} )
			.then( function ( json ) {
				if ( ! json || ! json.success ) {
					throw new Error( 'Bad response' );
				}
				var data = json.data;
				var pct = data.total > 0 ? Math.min( 100, Math.round( ( data.migrated / data.total ) * 100 ) ) : 100;
				if ( bar ) {
					bar.style.width = pct + '%';
				}
				setStatus(
					window.incalendarMigrate.i18n.progress
						.replace( '%1$s', data.migrated )
						.replace( '%2$s', data.total )
				);
				if ( data.done ) {
					setStatus( window.incalendarMigrate.i18n.done );
					setBusy( false );
					if ( bar ) {
						bar.style.width = '100%';
					}
				} else {
					runBatch(); // Next chunk.
				}
			} )
			.catch( function () {
				setStatus( window.incalendarMigrate.i18n.failed );
				setBusy( false );
			} );
	}

	button.addEventListener( 'click', function () {
		if ( running || button.disabled ) {
			return;
		}
		setBusy( true );
		if ( progressWrap ) {
			progressWrap.hidden = false;
		}
		setStatus( window.incalendarMigrate.i18n.working );
		runBatch();
	} );
} )();
