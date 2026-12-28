/**
 * inCalendar admin pages: Settings and Migrate under Events.
 *
 * The pages work without this script: every section is shown, stacked, and
 * every form submits. The script turns the sections of the settings page into
 * tabs, adds a busy state to buttons while their form is submitted, notes
 * unsaved changes beside Save, and adds Copy buttons and select-on-focus to the
 * read-only code fields. It holds only what these two pages use.
 */
( function () {
	'use strict';

	var root = document.querySelector( '.incalendar-admin' );
	if ( ! root ) {
		return;
	}

	/**
	 * Announces a message through a status region.
	 */
	function announce( region, text ) {
		if ( ! region || ! text ) {
			return;
		}
		// Clearing first makes screen readers announce a repeated message.
		region.textContent = '';
		window.setTimeout( function () {
			region.textContent = text;
		}, 50 );
	}

	/* -------------------------------------------------------------- save bar */

	/**
	 * The Save bar stays over the end of the page, and grows when its two parts
	 * wrap. The page is told its real height, so a field that takes focus is
	 * scrolled clear of it.
	 */
	function initSaveBar() {
		var bar = root.querySelector( '.incalendar-settings__footer' );
		if ( ! bar || typeof window.ResizeObserver !== 'function' ) {
			return;
		}

		new window.ResizeObserver( function () {
			document.documentElement.style.scrollPaddingBlockEnd = bar.offsetHeight + 24 + 'px';
		} ).observe( bar );
	}

	/* ---------------------------------------------------------- unsaved work */

	var settingsForm = root.querySelector( 'form.incalendar-settings' );
	var dirtyStatus = root.querySelector( '.incalendar-settings__dirty' );
	var dirty = false;
	var leaving = false;
	// The forms of an added tab that keep their own unsaved changes (data-incalendar-own-form) and differ
	// from what is saved, by form id.
	var changedForms = {};

	/**
	 * Whether a form of its own other than the one given holds unsaved changes.
	 *
	 * @param {Element|null} except The form being submitted, whose own changes it saves.
	 * @return {boolean}
	 */
	function unsavedForms( except ) {
		return Object.keys( changedForms ).some( function ( id ) {
			return changedForms[ id ] && ! ( except && except.id === id );
		} );
	}

	/**
	 * Notes that a setting now differs from what is saved, and says so beside Save.
	 */
	function markDirty() {
		if ( dirty || ! dirtyStatus ) {
			return;
		}
		dirty = true;
		dirtyStatus.textContent = dirtyStatus.getAttribute( 'data-incalendar-dirty' ) || '';
	}

	/**
	 * Every field of the settings form marks the page as changed; leaving it
	 * with unsaved changes asks first. The other forms on the page reload it
	 * too: the submit handler below asks before they do.
	 */
	function initDirty() {
		if ( ! settingsForm || ! dirtyStatus ) {
			return;
		}

		settingsForm.addEventListener( 'input', markDirty );
		settingsForm.addEventListener( 'change', markDirty );

		// A form of its own on an added tab, as a processor's form: its fields, and any
		// field that belongs to it through the form attribute, which is why the change is read from the field
		// and not the form. A form reset holds what is saved again.
		function markForm( event ) {
			var form = event.target ? event.target.form : null;
			if ( form && form.id && form.hasAttribute( 'data-incalendar-own-form' ) ) {
				changedForms[ form.id ] = true;
			}
		}
		root.addEventListener( 'input', markForm );
		root.addEventListener( 'change', markForm );
		root.addEventListener( 'reset', function ( event ) {
			if ( event.target && event.target.id ) {
				delete changedForms[ event.target.id ];
			}
		} );

		window.addEventListener( 'beforeunload', function ( event ) {
			if ( ( dirty || unsavedForms( null ) ) && ! leaving ) {
				event.preventDefault();
				// Some browsers ask only when this is set.
				event.returnValue = '';
			}
		} );
	}

	/**
	 * A notice that is already in the page when it loads is not read out by
	 * most screen readers, so the outcome of the last action is said once more.
	 */
	function initNotices() {
		var texts = [];
		root.querySelectorAll( '.incalendar-admin__body > .incalendar-alert[role]' ).forEach( function ( notice ) {
			var words = notice.textContent.replace( /\s+/g, ' ' ).trim();
			if ( words ) {
				texts.push( words );
			}
		} );
		if ( texts.length ) {
			announce( root.querySelector( '[data-incalendar-busy-status]' ), texts.join( ' ' ) );
		}
	}

	/* ------------------------------------------------------------------ tabs */

	/**
	 * WAI-ARIA tabs: arrows, Home and End move between tabs and selection
	 * follows focus. The active tab is kept in the URL hash and in
	 * sessionStorage, so it survives the redirects after Save and Clear log.
	 * A link to a tab merged into Customization opens Customization at that
	 * tab's card.
	 */
	function initTabs() {
		var tablist = root.querySelector( '.incalendar-tabs[role="tablist"]' );
		if ( ! tablist ) {
			return;
		}

		var tabs = Array.prototype.slice.call( tablist.querySelectorAll( '[role="tab"]' ) );
		var panels = tabs.map( function ( tab ) {
			return document.getElementById( tab.getAttribute( 'aria-controls' ) );
		} );
		if ( ! tabs.length || panels.indexOf( null ) !== -1 ) {
			return;
		}

		var footer = root.querySelector( '.incalendar-settings__footer' );
		var storageKey = 'incalendar-settings-tab';

		// The tabs merged into Customization, and the heading of the card each became:
		// a link to #colors opens Customization at that card; the name remembered from before opens Customization.
		var merged = {
			colors: 'incalendar-colors-title',
		};

		/**
		 * The heading a merged tab's name leads to.
		 *
		 * @return {string} Its id, or '' for any other name.
		 */
		function mergedTarget( name ) {
			name = String( name || '' ).replace( /^incalendar-panel-/, '' );
			return Object.prototype.hasOwnProperty.call( merged, name ) ? merged[ name ] : '';
		}

		function indexOfName( name ) {
			// A link written for a page without the script points at the panel itself. A view inside a
			// panel follows its name after a slash, as #panel/view: the panel is the part before it.
			name = String( name || '' ).replace( /^incalendar-panel-/, '' ).split( '/' )[ 0 ];
			if ( mergedTarget( name ) ) {
				name = 'customization';
			}
			for ( var i = 0; i < tabs.length; i++ ) {
				if ( tabs[ i ].getAttribute( 'data-incalendar-tab' ) === name ) {
					return i;
				}
			}
			return -1;
		}

		function select( index, focus ) {
			tabs.forEach( function ( tab, i ) {
				var selected = i === index;
				tab.setAttribute( 'aria-selected', selected ? 'true' : 'false' );
				tab.tabIndex = selected ? 0 : -1;
				// Hidden, not removed: fields in an inactive panel are still saved.
				panels[ i ].hidden = ! selected;
			} );

			// The settings form goes with its Save button, or it would still take up a gap in the page.
			var noSave = panels[ index ].hasAttribute( 'data-incalendar-no-save' );
			if ( footer ) {
				footer.hidden = noSave;
			}
			if ( settingsForm ) {
				settingsForm.hidden = noSave;
			}

			var name = tabs[ index ].getAttribute( 'data-incalendar-tab' );
			try {
				window.sessionStorage.setItem( storageKey, name );
			} catch ( error ) {
				// Storage can be unavailable; the hash still works.
			}
			// The address names the panel, and the view it shows when it has views (data-incalendar-route), so
			// an address already in this panel, as #panel/view, is left as it is.
			var hash = window.location.hash;
			if ( hash !== '#' + name && hash.indexOf( '#' + name + '/' ) !== 0 && window.history && typeof window.history.replaceState === 'function' ) {
				var route = panels[ index ].getAttribute( 'data-incalendar-route' );
				// replaceState, unlike setting location.hash, neither scrolls nor adds history entries.
				window.history.replaceState( null, '', '#' + name + ( route ? '/' + route : '' ) );
			}

			if ( focus ) {
				tabs[ index ].focus();
			}
		}

		// The sections become tab panels only now, so without the script they are plain sections.
		panels.forEach( function ( panel, i ) {
			panel.setAttribute( 'role', 'tabpanel' );
			panel.setAttribute( 'tabindex', '0' );
			panel.setAttribute( 'aria-labelledby', tabs[ i ].id );
		} );

		/**
		 * A link to something inside a panel, such as a card: its panel is opened, and focus goes to it.
		 *
		 * @return {boolean} Whether the hash named such an element.
		 */
		function openTarget( id ) {
			id = mergedTarget( id ) || id;
			var target = id ? document.getElementById( id ) : null;
			var index = target ? panels.indexOf( target.closest( '[data-incalendar-tabpanel]' ) ) : -1;
			if ( index < 0 ) {
				return false;
			}
			select( index, false );
			if ( ! target.hasAttribute( 'tabindex' ) ) {
				target.setAttribute( 'tabindex', '-1' );
			}
			target.focus();
			return true;
		}

		var initial = indexOfName( window.location.hash.slice( 1 ) );
		if ( initial < 0 ) {
			try {
				initial = indexOfName( window.sessionStorage.getItem( storageKey ) || '' );
			} catch ( error ) {
				initial = -1;
			}
		}

		tablist.hidden = false;
		root.classList.add( 'has-tabs' );
		if ( ! openTarget( window.location.hash.slice( 1 ) ) ) {
			select( initial < 0 ? 0 : initial, false );
		}

		tablist.addEventListener( 'click', function ( event ) {
			var tab = event.target.closest( '[role="tab"]' );
			if ( tab ) {
				select( tabs.indexOf( tab ), false );
			}
		} );

		tablist.addEventListener( 'keydown', function ( event ) {
			var current = tabs.indexOf( document.activeElement );
			if ( current < 0 ) {
				return;
			}

			var rtl = window.getComputedStyle( tablist ).direction === 'rtl';
			var last = tabs.length - 1;
			var next = null;

			if ( event.key === 'ArrowRight' ) {
				next = rtl ? current - 1 : current + 1;
			} else if ( event.key === 'ArrowLeft' ) {
				next = rtl ? current + 1 : current - 1;
			} else if ( event.key === 'Home' ) {
				next = 0;
			} else if ( event.key === 'End' ) {
				next = last;
			}

			if ( next === null ) {
				return;
			}
			event.preventDefault();
			select( ( next + tabs.length ) % tabs.length, true );
		} );

		window.addEventListener( 'hashchange', function () {
			var hash = window.location.hash.slice( 1 );
			// A merged tab's name goes to its card, not only to the top of Customization.
			var index = mergedTarget( hash ) ? -1 : indexOfName( hash );
			if ( index >= 0 ) {
				// A link inside a panel led here, and that panel is now hidden: focus goes to the tab that is shown.
				// A link to a view of the panel already shown, as a link back to a panel's overview, leaves the focus to the view.
				select( index, panels[ index ].hidden );
			} else {
				openTarget( hash );
			}
		} );

		// The browser refuses to submit a form with an invalid field, and says why at the field. A field in a
		// hidden panel cannot be shown that way, and nothing would happen at all: its panel is opened first.
		if ( settingsForm ) {
			settingsForm.addEventListener(
				'invalid',
				function ( event ) {
					var panel = event.target.closest ? event.target.closest( '[data-incalendar-tabpanel]' ) : null;
					var index = panels.indexOf( panel );
					if ( index >= 0 && panel.hidden ) {
						select( index, false );
					}
				},
				true
			);
		}
	}

	/* ------------------------------------------------------------ busy state */

	/**
	 * Shows that a form is on its way and ignores further submits of it.
	 *
	 * The button is never given the disabled attribute: set before the browser
	 * has collected the form data it would drop the button from the submission,
	 * and it would take the button out of the keyboard order while the page
	 * is still shown.
	 */
	function initBusy() {
		var status = root.querySelector( '[data-incalendar-busy-status]' );
		var timer = 0;

		function reset() {
			window.clearTimeout( timer );
			leaving = false;
			root.querySelectorAll( 'form[data-incalendar-submitting]' ).forEach( function ( form ) {
				form.removeAttribute( 'data-incalendar-submitting' );
			} );
			root.querySelectorAll( '.is-busy[data-incalendar-label]' ).forEach( function ( button ) {
				button.textContent = button.getAttribute( 'data-incalendar-label' );
				button.removeAttribute( 'data-incalendar-label' );
				button.removeAttribute( 'aria-disabled' );
				button.classList.remove( 'is-busy' );
			} );
		}

		root.addEventListener( 'submit', function ( event ) {
			var form = event.target;
			if ( event.defaultPrevented || ! form || form.tagName !== 'FORM' ) {
				return;
			}

			if ( form.hasAttribute( 'data-incalendar-submitting' ) ) {
				event.preventDefault();
				return;
			}

			// Any form but the settings form reloads the page and would discard unsaved settings, and any
			// form but a form of its own would discard what was typed in that form.
			if ( ( dirty && form !== settingsForm ) || unsavedForms( form ) ) {
				var question = dirtyStatus ? dirtyStatus.getAttribute( 'data-incalendar-leave' ) : '';
				if ( question && ! window.confirm( question ) ) {
					event.preventDefault();
					return;
				}
			}
			leaving = true;
			form.setAttribute( 'data-incalendar-submitting', '' );

			// A request that was stopped or never answered must not leave the page refusing to submit.
			window.clearTimeout( timer );
			timer = window.setTimeout( reset, 90000 );

			var button = event.submitter || null;
			if ( ! button || ! button.hasAttribute( 'data-incalendar-busy' ) ) {
				return;
			}

			var busy = button.getAttribute( 'data-incalendar-busy' );
			button.setAttribute( 'data-incalendar-label', button.textContent );
			button.textContent = busy;
			button.setAttribute( 'aria-disabled', 'true' );
			button.classList.add( 'is-busy' );

			// Buttons named by aria-label do not announce their new text; the status region does.
			var name = button.getAttribute( 'aria-label' );
			announce( status, name ? name + '. ' + busy : busy );
		} );

		// A page restored from the back-forward cache comes back busy and refusing to submit. Undo that.
		window.addEventListener( 'pageshow', function ( event ) {
			if ( event.persisted ) {
				reset();
			}
		} );
	}

	/* ------------------------------------------------------------ copy fields */

	function initCopy() {
		// The whole value is selected when a read-only field gets focus.
		root.querySelectorAll( '[data-incalendar-select]' ).forEach( function ( input ) {
			input.addEventListener( 'focus', function () {
				input.select();
			} );
			// A click that focuses the field would otherwise drop the selection again.
			input.addEventListener( 'mouseup', function () {
				if ( input.selectionStart === input.selectionEnd ) {
					input.select();
				}
			} );
		} );

		// The Clipboard API needs HTTPS. On a site without it the older copy command still
		// works on a selected field, so the Copy buttons are there either way.
		var hasClipboard = !! ( navigator.clipboard && typeof navigator.clipboard.writeText === 'function' );
		var timers = {};

		function copy( input ) {
			if ( hasClipboard ) {
				return navigator.clipboard.writeText( input.value );
			}

			input.focus();
			input.select();
			var copied = false;
			try {
				copied = document.execCommand( 'copy' );
			} catch ( error ) {
				copied = false;
			}
			return copied ? Promise.resolve() : Promise.reject( new Error( 'Copying is not available.' ) );
		}

		root.querySelectorAll( 'button[data-incalendar-copy]' ).forEach( function ( button ) {
			var label = button.textContent;
			var target = button.getAttribute( 'data-incalendar-copy' );
			var input = document.getElementById( target );
			// Each card says what was copied in its own words.
			var card = button.closest( '.incalendar-panel' );
			var status = card ? card.querySelector( '[data-incalendar-copy-status]' ) : null;
			if ( ! input ) {
				return;
			}

			button.hidden = false;

			var name = button.getAttribute( 'aria-label' );

			button.addEventListener( 'click', function () {
				copy( input ).then(
					function () {
						window.clearTimeout( timers[ target ] );
						button.textContent = button.getAttribute( 'data-incalendar-done' ) || label;
						// The name follows the text it shows, so asking for the button by what it says still finds it.
						if ( name ) {
							button.setAttribute( 'aria-label', button.textContent );
						}
						announce( status, status ? status.getAttribute( 'data-incalendar-copy-status' ) : '' );
						timers[ target ] = window.setTimeout( function () {
							button.textContent = label;
							if ( name ) {
								button.setAttribute( 'aria-label', name );
							}
						}, 2000 );
					},
					function () {
						// Copying was refused: leave the text selected so it can be copied by hand.
						input.focus();
						input.select();
					}
				);
			} );
		} );
	}

	/* ---------------------------------------------------------------- colors */

	/**
	 * Each color field gets a swatch that opens the browser's color picker.
	 * The text field stays the value that is saved; the two are kept in step.
	 * "Use the theme's colors" empties every field; like any edit, it applies
	 * on Save, and the card says so.
	 */
	function initColors() {
		function normalize( value ) {
			var match = /^#?([0-9a-f]{3}|[0-9a-f]{6})$/i.exec( value.trim() );
			if ( ! match ) {
				return '';
			}
			var hex = match[ 1 ].toLowerCase();
			if ( hex.length === 3 ) {
				hex = hex[ 0 ] + hex[ 0 ] + hex[ 1 ] + hex[ 1 ] + hex[ 2 ] + hex[ 2 ];
			}
			return '#' + hex;
		}

		root.querySelectorAll( '.incalendar-color' ).forEach( function ( box ) {
			var text = box.querySelector( '[data-incalendar-color-text]' );
			var swatch = box.querySelector( '[data-incalendar-color-swatch]' );
			var picker = box.querySelector( '[data-incalendar-color-picker]' );
			if ( ! text || ! swatch || ! picker ) {
				return;
			}

			function paint() {
				var hex = normalize( text.value );
				swatch.classList.toggle( 'is-empty', ! hex );
				swatch.style.backgroundColor = hex;
				if ( hex ) {
					picker.value = hex;
				}
			}

			swatch.hidden = false;
			paint();

			text.addEventListener( 'input', paint );
			// The picker's own input event bubbles to the form, which notes the unsaved change.
			picker.addEventListener( 'input', function () {
				text.value = picker.value;
				paint();
			} );
		} );

		root.querySelectorAll( '[data-incalendar-colors]' ).forEach( function ( card ) {
			var reset = card.querySelector( '[data-incalendar-colors-reset]' );
			var status = card.querySelector( '.incalendar-colors__status' );
			var live = card.querySelector( '[data-incalendar-colors-live]' );
			if ( ! reset ) {
				return;
			}

			reset.hidden = false;
			reset.addEventListener( 'click', function () {
				card.querySelectorAll( '[data-incalendar-color-text]' ).forEach( function ( field ) {
					if ( field.value !== '' ) {
						field.value = '';
						// The swatch follows its field, and the page notes the unsaved change.
						field.dispatchEvent( new Event( 'input', { bubbles: true } ) );
					}
				} );
				if ( status ) {
					status.textContent = status.getAttribute( 'data-incalendar-colors-status' ) || '';
				}
				announce( live, status ? status.getAttribute( 'data-incalendar-colors-status' ) : '' );
			} );

			// The owner's own edit of a field: what the reset said no longer holds.
			card.addEventListener( 'input', function ( event ) {
				if ( event.isTrusted && status ) {
					status.textContent = '';
				}
			} );
		} );
	}

	initDirty();
	initNotices();
	initTabs();
	initSaveBar();
	initBusy();
	initCopy();
	initColors();
} )();
