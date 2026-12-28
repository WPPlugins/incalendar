/**
 * Calendar AJAX navigation: view switching, month arrows and picker,
 * pagination, and live search all swap the calendar in place, with
 * history entries so back/forward and sharing keep working.
 *
 * Everything degrades: without JS (or if a request fails) each control
 * is a normal link or GET form and triggers a full page load.
 */
( function () {
	'use strict';

	function init( wrap ) {
		var ajaxUrl = wrap.getAttribute( 'data-ajax' );
		var nonce = wrap.getAttribute( 'data-nonce' );
		var count = wrap.getAttribute( 'data-count' ) || '';
		// The view the block or shortcode was given: the server falls back to it when the address names none.
		var defaultView = wrap.getAttribute( 'data-default-view' ) || '';
		// The term a term's page shows: every request carries it, so the answer stays limited to it.
		var term = wrap.getAttribute( 'data-term' ) || '';
		// The venue or the organizer a place's page shows, the same way.
		var place = wrap.getAttribute( 'data-place' ) || '';
		var searchTimer = null;

		if ( ! ajaxUrl || ! window.fetch || ! window.URL || ! window.history || ! history.pushState ) {
			enhancePicker( wrap );
			return;
		}

		var filterTimer = null;

		function load( pageUrl, opts ) {
			opts = opts || {};
			var target;
			try {
				target = new URL( pageUrl, window.location.href );
			} catch ( err ) {
				window.location = pageUrl;
				return;
			}
			if ( target.origin !== window.location.origin ) {
				window.location = pageUrl;
				return;
			}

			var params = new URLSearchParams();
			params.set( 'action', 'incalendar_calendar' );
			params.set( 'nonce', nonce );
			// Every navigation parameter: the view, the month, the day, the page, the search, the scope and the filters.
			// Appended, so every param[] value the filter form posted without the script travels.
			target.searchParams.forEach( function ( value, name ) {
				if ( 0 === name.indexOf( 'incalendar_' ) ) {
					params.append( name, value );
				}
			} );
			// What the request needs besides the address, set last so a copy in the address never wins.
			params.set( 'incalendar_base', target.pathname + target.search );
			if ( count ) {
				params.set( 'incalendar_count', count );
			}
			if ( defaultView ) {
				params.set( 'incalendar_default_view', defaultView );
			}
			// Only a term's own calendar names a term: never one the address holds.
			if ( term ) {
				params.set( 'incalendar_term', term );
			} else {
				params.delete( 'incalendar_term' );
			}
			// And only a place's own calendar names a place.
			if ( place ) {
				params.set( 'incalendar_place', place );
			} else {
				params.delete( 'incalendar_place' );
			}

			wrap.classList.add( 'incalendar-loading' );

			fetch( ajaxUrl + '?' + params.toString(), { credentials: 'same-origin' } )
				.then( function ( response ) {
					if ( ! response.ok ) {
						throw new Error( 'HTTP ' + response.status );
					}
					return response.json();
				} )
				.then( function ( data ) {
					if ( ! data || ! data.success || ! data.data || ! data.data.html ) {
						throw new Error( 'unexpected response' );
					}
					disposeMaps( wrap );
					wrap.innerHTML = data.data.html;
					wrap.className = wrap.className.replace( /incalendar-view-\S+/, 'incalendar-view-' + ( data.data.view || 'list' ) );
					wrap.classList.remove( 'incalendar-loading' );
					enhancePicker( wrap );
					// The maps of the content, drawn now.
					initMaps();
					// Another script's turn, with the content in and the wrapper named after its view: an add-on's view draws itself here.
					if ( window.wp && window.wp.hooks ) {
						window.wp.hooks.doAction( 'incalendar.calendar.updated', wrap, data.data.view || 'list' );
					}
					// The menu being used stays open across the swap, so several boxes can be ticked in a row.
					if ( opts.reopen ) {
						var menu = wrap.querySelector( '[data-incalendar-filter][data-incalendar-param="' + opts.reopen + '"]' );
						if ( menu ) {
							menu.open = true;
						}
					}
					if ( false !== opts.push ) {
						history.pushState( { incalendarCalendar: true }, '', target.pathname + target.search );
					}
					if ( opts.refocusSearch ) {
						var input = wrap.querySelector( '.incalendar-search-input' );
						if ( input ) {
							var end = input.value.length;
							input.focus();
							input.setSelectionRange( end, end );
						}
					}
				} )
				.catch( function () {
					// Whatever went wrong, the plain page load still works.
					window.location = pageUrl;
				} );
		}

		function searchUrl( form ) {
			var target = new URL( window.location.href );
			var input = form.querySelector( '.incalendar-search-input' );
			var value = input ? input.value.trim() : '';
			if ( value ) {
				target.searchParams.set( 'incalendar_q', value );
			} else {
				target.searchParams.delete( 'incalendar_q' );
			}
			target.searchParams.delete( 'incalendar_page' ); // A new search restarts pagination.
			return target.toString();
		}

		// Calendar navigation links (switcher, arrows, pagination, "+N more").
		wrap.addEventListener( 'click', function ( event ) {
			var link = event.target.closest ? event.target.closest( 'a' ) : null;
			if ( ! link || ! wrap.contains( link ) ) {
				return;
			}
			// An event's card and its chip in the month open the event, though with plain permalinks
			// its address, ?incalendar_event=…, carries incalendar_ as the navigation links do.
			if ( link.closest( '.incalendar-list-item, .incalendar-chip' ) ) {
				return;
			}
			var href = link.getAttribute( 'href' ) || '';
			// Clear/scope links may carry no incalendar_ params (they REMOVE state),
			// so they are recognized by class instead of URL shape.
			var isNav = -1 !== href.indexOf( 'incalendar_' )
				|| link.classList.contains( 'incalendar-search-clear' )
				|| ( link.closest && ( link.closest( '.incalendar-scope-nav' ) || link.closest( '.incalendar-selections' ) ) );
			if ( ! isNav || -1 !== href.indexOf( 'incalendar_ical' ) ) {
				return; // Event permalinks and .ics downloads navigate normally.
			}
			event.preventDefault();
			load( link.href );
		} );

		// Search: intercept submits, and live-filter while typing.
		wrap.addEventListener( 'submit', function ( event ) {
			var form = event.target.closest ? event.target.closest( '.incalendar-search' ) : null;
			if ( form ) {
				event.preventDefault();
				load( searchUrl( form ), { refocusSearch: true } );
			}
		} );
		wrap.addEventListener( 'input', function ( event ) {
			if ( ! event.target.classList || ! event.target.classList.contains( 'incalendar-search-input' ) ) {
				return;
			}
			var form = event.target.closest( '.incalendar-search' );
			clearTimeout( searchTimer );
			searchTimer = setTimeout( function () {
				load( searchUrl( form ), { refocusSearch: true } );
			}, 400 );
		} );

		/**
		 * Drops a parameter from an address in every form it takes: name, the
		 * name[] the form without the script posts, and the name[0], name[1]…
		 * the server's links rewrite those into (add_query_arg()).
		 */
		function dropParam( url, name ) {
			// The names are listed first: deleting while going through them would skip some.
			Array.from( url.searchParams.keys() ).forEach( function ( key ) {
				if ( key === name || 0 === key.indexOf( name + '[' ) ) {
					url.searchParams.delete( key );
				}
			} );
		}

		/**
		 * The URL for what the filter menus have ticked: one comma-separated
		 * parameter per menu, none when nothing is ticked in it.
		 */
		function filtersUrl( form ) {
			var url = new URL( window.location.href );
			form.querySelectorAll( '[data-incalendar-filter]' ).forEach( function ( menu ) {
				var param = menu.getAttribute( 'data-incalendar-param' );
				var values = [];
				menu.querySelectorAll( 'input[type="checkbox"]:checked' ).forEach( function ( box ) {
					values.push( box.value );
				} );
				// The one comma-separated parameter replaces the menu's values, whatever their form.
				dropParam( url, param );
				if ( values.length ) {
					url.searchParams.set( param, values.join( ',' ) );
				}
			} );
			// A venue's page keeps its own address, ?incalendar_venue={name} with plain permalinks.
			if ( ! place ) {
				dropParam( url, 'incalendar_venue' ); // The venue filter's earlier parameter.
			}
			url.searchParams.delete( 'incalendar_page' ); // A new filter restarts pagination.
			return url.toString();
		}

		// Filter bar: apply the ticked boxes a moment after the last change. Month picker: jump on selection.
		wrap.addEventListener( 'change', function ( event ) {
			var box = event.target.closest ? event.target.closest( '.incalendar-filters input[type="checkbox"]' ) : null;
			if ( box ) {
				var form = box.closest( '.incalendar-filters' );
				var menu = box.closest( '[data-incalendar-filter]' );
				clearTimeout( filterTimer );
				filterTimer = setTimeout( function () {
					load( filtersUrl( form ), { reopen: menu ? menu.getAttribute( 'data-incalendar-param' ) : '' } );
				}, 350 );
				return;
			}
			var select = event.target.closest ? event.target.closest( '.incalendar-month-picker select' ) : null;
			if ( ! select ) {
				return;
			}
			var target = new URL( window.location.href );
			target.searchParams.set( 'incalendar_view', 'month' );
			target.searchParams.set( 'incalendar_month', select.value );
			load( target.toString() );
		} );

		// One filter menu open at a time; a click elsewhere, or Escape, closes it.
		wrap.addEventListener( 'toggle', function ( event ) {
			var menu = event.target;
			if ( ! menu.hasAttribute || ! menu.hasAttribute( 'data-incalendar-filter' ) || ! menu.open ) {
				return;
			}
			wrap.querySelectorAll( '[data-incalendar-filter][open]' ).forEach( function ( other ) {
				if ( other !== menu ) {
					other.open = false;
				}
			} );
			// A menu that would run past the right edge of the window opens from its right instead.
			var panel = menu.querySelector( '.incalendar-filter__menu' );
			menu.classList.remove( 'incalendar-filter--end' );
			if ( panel && panel.getBoundingClientRect().right > window.innerWidth - 8 ) {
				menu.classList.add( 'incalendar-filter--end' );
			}
		}, true );
		document.addEventListener( 'click', function ( event ) {
			wrap.querySelectorAll( '[data-incalendar-filter][open]' ).forEach( function ( menu ) {
				if ( ! menu.contains( event.target ) ) {
					menu.open = false;
				}
			} );
		} );
		wrap.addEventListener( 'keydown', function ( event ) {
			if ( 'Escape' !== event.key ) {
				return;
			}
			var menu = event.target.closest ? event.target.closest( '[data-incalendar-filter][open]' ) : null;
			if ( menu ) {
				menu.open = false;
				menu.querySelector( 'summary' ).focus();
			}
		} );

		// Back/forward buttons re-render the state encoded in the URL.
		window.addEventListener( 'popstate', function () {
			load( window.location.href, { push: false } );
		} );

		enhancePicker( wrap );
	}

	/**
	 * What the script changes in a calendar, at setup, with or without the AJAX
	 * navigation, and after every swap: the no-JS "Go" and "Filter" buttons
	 * hidden, as the picker and the filters apply on change, and a narrow month's
	 * days made buttons (enhanceDays()).
	 */
	function enhancePicker( scope ) {
		scope.querySelectorAll( '.incalendar-month-picker .incalendar-month-go, .incalendar-filters .incalendar-filter-go' ).forEach( function ( go ) {
			go.hidden = true;
		} );
		enhanceDays( scope );
	}

	/**
	 * The days of a narrow month, each a link to its day view without the script,
	 * become buttons that list the day's events under the grid (chooseDay()). The
	 * button keeps the link's name, and says whether its day is the one listed
	 * (aria-pressed), as the link said with aria-current. A browser without
	 * templates keeps the links.
	 */
	function enhanceDays( scope ) {
		if ( ! ( 'content' in document.createElement( 'template' ) ) ) {
			return;
		}
		scope.querySelectorAll( 'a.incalendar-day-pick' ).forEach( function ( link ) {
			var button = document.createElement( 'button' );
			button.type = 'button';
			button.className = link.className;
			button.setAttribute( 'data-incalendar-day', link.getAttribute( 'data-incalendar-day' ) || '' );
			button.setAttribute( 'aria-label', link.getAttribute( 'aria-label' ) || '' );
			button.setAttribute( 'aria-pressed', link.hasAttribute( 'aria-current' ) ? 'true' : 'false' );
			while ( link.firstChild ) {
				button.appendChild( link.firstChild );
			}
			link.parentNode.replaceChild( button, link );
		} );
	}

	/**
	 * Lists a day's events under the grid, from the template the page holds for it,
	 * without a request: the list's live region reads the new list out, politely, and
	 * the focus stays on the day's button. The day's template holds a slot per event,
	 * each naming the template of its card, which the page holds once for the month
	 * whatever the days the event spans: the slots are filled from those.
	 */
	function chooseDay( wrap, button ) {
		var list = wrap.querySelector( '[data-incalendar-agenda]' );
		var source = wrap.querySelector( 'template[data-incalendar-day-list="' + button.getAttribute( 'data-incalendar-day' ) + '"]' );
		if ( ! list || ! source ) {
			return;
		}
		wrap.querySelectorAll( 'button.incalendar-day-pick[aria-pressed="true"]' ).forEach( function ( other ) {
			other.setAttribute( 'aria-pressed', 'false' );
			other.parentNode.classList.remove( 'incalendar-day--chosen' );
		} );
		button.setAttribute( 'aria-pressed', 'true' );
		button.parentNode.classList.add( 'incalendar-day--chosen' );
		list.textContent = '';
		list.appendChild( source.content.cloneNode( true ) );
		list.querySelectorAll( 'li[data-incalendar-card]' ).forEach( function ( slot ) {
			var card = wrap.querySelector( 'template[data-incalendar-card="' + slot.getAttribute( 'data-incalendar-card' ) + '"]' );
			if ( card ) {
				slot.parentNode.replaceChild( card.content.cloneNode( true ), slot );
			} else {
				slot.parentNode.removeChild( slot );
			}
		} );
	}

	/* ------------------------------------------------ Maps (venue and event) */

	// Every .incalendar-map with a latitude and a longitude is drawn with Leaflet on OpenStreetMap. An element that
	// names an engine other than osm (data-incalendar-engine) is another script's to draw: it is left alone, and that
	// script hands it back through window.incalendarMaps.draw() once it has set its engine to osm. An element without
	// coordinates, such as an add-on's map of many places, is its script's too.

	function leafletMap( el, lat, lng ) {
		if ( ! window.L ) {
			return;
		}
		var map = window.L.map( el, { scrollWheelZoom: false } ).setView( [ lat, lng ], 15 );
		window.L.tileLayer( 'https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
			maxZoom: 19,
			attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors',
		} ).addTo( map );
		var marker = window.L.marker( [ lat, lng ] ).addTo( map );
		var label = el.getAttribute( 'data-label' );
		if ( label ) {
			// The name as text, never as markup: Leaflet sets a string as HTML.
			var popup = document.createElement( 'div' );
			popup.textContent = label;
			marker.bindPopup( popup );
		}
		el._incalendarMap = map;
	}

	// The maps inside an element that is about to lose its content release what they hold.
	function disposeMaps( scope ) {
		scope.querySelectorAll( '.incalendar-map' ).forEach( function ( el ) {
			if ( el._incalendarObserver ) {
				el._incalendarObserver.disconnect();
				el._incalendarObserver = null;
			}
			if ( el._incalendarMap && 'function' === typeof el._incalendarMap.remove ) {
				el._incalendarMap.remove();
			}
			el._incalendarMap = null;
		} );
	}

	function initMaps() {
		document.querySelectorAll( '.incalendar-map' ).forEach( function ( el ) {
			if ( el._incalendarMap ) {
				return;
			}
			// Another engine's element, until its script hands it back.
			var engine = el.getAttribute( 'data-incalendar-engine' );
			if ( null !== engine && 'osm' !== engine ) {
				return;
			}
			var lat = parseFloat( el.getAttribute( 'data-lat' ) );
			var lng = parseFloat( el.getAttribute( 'data-lng' ) );
			if ( isNaN( lat ) || isNaN( lng ) ) {
				return;
			}
			leafletMap( el, lat, lng );
		} );
	}

	// For another engine's script: draw() draws every map not drawn yet that is the module's, and dispose( scope )
	// releases the maps inside an element about to lose its content.
	window.incalendarMaps = window.incalendarMaps || {};
	window.incalendarMaps.draw = initMaps;
	window.incalendarMaps.dispose = disposeMaps;

	/* --------------------------------------- Month-view event hover cards */

	var SVG_NS = 'http://www.w3.org/2000/svg';

	// The arrow of the card's link, the icon InCalendar_Views::icon( 'arrow-right' ) prints, built
	// element by element: the text's size and color, hidden from screen readers.
	function arrowIcon() {
		var svg = document.createElementNS( SVG_NS, 'svg' );
		var attrs = {
			'class': 'incalendar-icon incalendar-icon--arrow-right',
			'aria-hidden': 'true',
			focusable: 'false',
			viewBox: '0 0 24 24',
			width: '1em',
			height: '1em',
			fill: 'none',
			stroke: 'currentColor',
			'stroke-width': '2',
			'stroke-linecap': 'round',
			'stroke-linejoin': 'round',
		};
		Object.keys( attrs ).forEach( function ( name ) {
			svg.setAttribute( name, attrs[ name ] );
		} );
		var line = document.createElementNS( SVG_NS, 'line' );
		[ [ 'x1', '5' ], [ 'y1', '12' ], [ 'x2', '19' ], [ 'y2', '12' ] ].forEach( function ( pair ) {
			line.setAttribute( pair[ 0 ], pair[ 1 ] );
		} );
		var head = document.createElementNS( SVG_NS, 'polyline' );
		head.setAttribute( 'points', '12 5 19 12 12 19' );
		svg.appendChild( line );
		svg.appendChild( head );
		return svg;
	}

	function initTips() {
		if ( ! window.matchMedia || ! window.matchMedia( '(hover: hover)' ).matches ) {
			return; // Touch devices: tapping a chip opens the event.
		}

		var tip = null;
		var hideTimer = null;

		function buildTip() {
			tip = document.createElement( 'div' );
			tip.className = 'incalendar-tip';
			tip.hidden = true;
			// The card lives on <body>, outside .incalendar-wrap — carry the tokens it uses
			// over, so it matches the calendar (and any color set under Customization).
			var wrap = document.querySelector( '.incalendar-wrap' );
			if ( wrap && window.getComputedStyle ) {
				var styles = getComputedStyle( wrap );
				[ '--incalendar-accent', '--incalendar-alert' ].forEach( function ( token ) {
					var value = styles.getPropertyValue( token );
					if ( value ) {
						tip.style.setProperty( token, value.trim() );
					}
				} );
			}
			tip.addEventListener( 'mouseenter', function () {
				clearTimeout( hideTimer );
			} );
			tip.addEventListener( 'mouseleave', scheduleHide );
			document.body.appendChild( tip );
		}

		function scheduleHide() {
			clearTimeout( hideTimer );
			hideTimer = setTimeout( function () {
				tip.hidden = true;
			}, 150 );
		}

		function showTip( chip ) {
			if ( ! tip ) {
				buildTip();
			}
			clearTimeout( hideTimer );
			tip.textContent = '';

			var img = chip.getAttribute( 'data-tip-img' );
			if ( img ) {
				var image = document.createElement( 'img' );
				image.className = 'incalendar-tip-img';
				image.setAttribute( 'src', img );
				image.setAttribute( 'alt', '' );
				tip.appendChild( image );
			}

			var body = document.createElement( 'div' );
			body.className = 'incalendar-tip-body';

			var date = document.createElement( 'span' );
			date.className = 'incalendar-tip-date';
			date.textContent = chip.getAttribute( 'data-tip-date' ) || '';
			body.appendChild( date );

			var status = chip.getAttribute( 'data-tip-status' );
			if ( status ) {
				var label = document.createElement( 'span' );
				label.className = 'incalendar-tip-status incalendar-tip-status--' + ( chip.getAttribute( 'data-tip-status-key' ) || '' ).replace( /[^a-z]/g, '' );
				label.textContent = status;
				body.appendChild( label );
			}

			var title = document.createElement( 'strong' );
			title.className = 'incalendar-tip-title';
			title.textContent = chip.getAttribute( 'data-tip-title' ) || chip.textContent;
			body.appendChild( title );

			var desc = chip.getAttribute( 'data-tip-desc' );
			if ( desc ) {
				var p = document.createElement( 'p' );
				p.className = 'incalendar-tip-desc';
				p.textContent = desc;
				body.appendChild( p );
			}

			var link = document.createElement( 'a' );
			link.className = 'incalendar-tip-link';
			link.setAttribute( 'href', chip.href );
			link.textContent = ( window.incalendarFrontend && window.incalendarFrontend.viewEvent ? window.incalendarFrontend.viewEvent : 'View event' ) + ' ';
			link.appendChild( arrowIcon() );
			body.appendChild( link );

			tip.appendChild( body );
			tip.hidden = false;

			// Above the chip when there is room, below it otherwise.
			var rect = chip.getBoundingClientRect();
			var tipRect = tip.getBoundingClientRect();
			var left = Math.max( 8, Math.min(
				rect.left + window.scrollX + rect.width / 2 - tipRect.width / 2,
				window.scrollX + document.documentElement.clientWidth - tipRect.width - 8
			) );
			var top = rect.top + window.scrollY - tipRect.height - 8;
			if ( rect.top - tipRect.height - 8 < 0 ) {
				top = rect.bottom + window.scrollY + 8;
			}
			tip.style.left = left + 'px';
			tip.style.top = top + 'px';
		}

		document.addEventListener( 'mouseover', function ( event ) {
			var chip = event.target.closest ? event.target.closest( '.incalendar-chip[data-tip-title]' ) : null;
			if ( chip ) {
				showTip( chip );
			}
		} );
		document.addEventListener( 'mouseout', function ( event ) {
			var chip = event.target.closest ? event.target.closest( '.incalendar-chip[data-tip-title]' ) : null;
			if ( chip && tip && ! tip.hidden ) {
				scheduleHide();
			}
		} );
	}

	/* ---------------------------------- A narrow month's days: list a day */

	// One listener for every calendar, as the days come and go with each swap.
	document.addEventListener( 'click', function ( event ) {
		var day = event.target.closest ? event.target.closest( 'button.incalendar-day-pick' ) : null;
		var wrap = day ? day.closest( '[data-incalendar-calendar]' ) : null;
		if ( wrap ) {
			chooseDay( wrap, day );
		}
	} );

	/* --------------------------- Calendar dropdowns: close on outside click */

	document.addEventListener( 'click', function ( event ) {
		document.querySelectorAll( 'details.incalendar-cal-menu[open]' ).forEach( function ( menu ) {
			if ( ! menu.contains( event.target ) ) {
				menu.removeAttribute( 'open' );
			}
		} );
	} );

	document.querySelectorAll( '[data-incalendar-calendar]' ).forEach( init );
	initMaps();
	// Leaflet may be enqueued after this script; retry once everything loaded.
	window.addEventListener( 'load', initMaps );
	initTips();
} )();
