/**
 * inCalendar editor blocks (no build step — plain wp.element, loaded only in
 * the block editor).
 *
 * The event's data (date, venue, organizer, cost, website, recurrence) is
 * edited in one place: the "Event" panel of the document sidebar. It persists
 * as post meta, so it stays in sync with the classic meta box and migrated
 * events. Another script adds sections and notices to the Registration panel
 * through its points (docs/extension-points.md). The blocks only show that data:
 *
 * - incalendar/event-details: the whole details box in one block, as events
 *   created before the parts have it. Its sidebar repeats the event panels.
 * - The parts (incalendar/event-date, event-venue, event-organizer, event-cost,
 *   event-website, event-categories, event-map, add-to-calendar,
 *   event-registration, more-events, event-nav): one block per piece of the
 *   box, which a new event opens with.
 *   Each shows a preview from the unsaved meta; PHP renders the site through
 *   the theme-overridable templates, or through the theme's replacement block.
 * - incalendar/calendar: block wrapper around the [incalendar] shortcode engine;
 *   on a term's page it can show only that term's events, and on a venue's or
 *   an organizer's page only its events.
 * - incalendar/term-children: on a term's page, links to the terms under it.
 * - incalendar/place-details: on a venue's or an organizer's page, its details.
 */
( function ( wp ) {
	'use strict';

	var el = wp.element.createElement;
	var Fragment = wp.element.Fragment;
	var useEffect = wp.element.useEffect;
	var __ = wp.i18n.__;
	var _n = wp.i18n._n;
	var sprintf = wp.i18n.sprintf;
	var registerBlockType = wp.blocks.registerBlockType;
	var InspectorControls = wp.blockEditor.InspectorControls;
	var useBlockProps = wp.blockEditor.useBlockProps;
	var PanelBody = wp.components.PanelBody;
	var TextControl = wp.components.TextControl;
	var TextareaControl = wp.components.TextareaControl;
	var ToggleControl = wp.components.ToggleControl;
	var SelectControl = wp.components.SelectControl;
	var CheckboxControl = wp.components.CheckboxControl;
	var FormTokenField = wp.components.FormTokenField;
	var RangeControl = wp.components.RangeControl;
	var Notice = wp.components.Notice;
	var Disabled = wp.components.Disabled;
	var useEntityProp = wp.coreData.useEntityProp;
	var useSelect = wp.data.useSelect;
	var useDispatch = wp.data.useDispatch;
	var ServerSideRender = wp.serverSideRender;
	var registerPlugin = wp.plugins ? wp.plugins.registerPlugin : null;
	// Moved from edit-post to editor in WordPress 6.6; both are tried.
	var PluginDocumentSettingPanel = ( wp.editor && wp.editor.PluginDocumentSettingPanel ) || ( wp.editPost && wp.editPost.PluginDocumentSettingPanel ) || null;

	var EVENT_TYPE = 'incalendar_event';
	// The parts turned off on this site, as the filter incalendar_layout_off answers (InCalendar_Blocks::off_parts()): those blocks are not offered, and their fields are hidden.
	var OFF = ( window.incalendarEditor && window.incalendarEditor.off ) || [];
	function isOff( part ) {
		return OFF.indexOf( part ) !== -1;
	}
	// The groups of fields, one sidebar panel each; the first opens by itself the first time.
	var GROUPS = [
		{ key: 'when', name: 'incalendar-date', title: __( 'Event date', 'incalendar' ) },
		{ key: 'repeats', name: 'incalendar-repeats', title: __( 'Event repeats', 'incalendar' ) },
		{ key: 'where', name: 'incalendar-place', title: __( 'Event venue & organizer', 'incalendar' ) },
		{ key: 'links', name: 'incalendar-links', title: __( 'Event cost & website', 'incalendar' ) },
		{ key: 'status', name: 'incalendar-status', title: __( 'Event status & listings', 'incalendar' ) },
		{ key: 'registration', name: 'incalendar-registration', title: __( 'Registration', 'incalendar' ) },
	];
	var FIRST_PANEL = 'incalendar-event/' + GROUPS[ 0 ].name;

	var WEEKDAYS = [
		{ value: 1, label: __( 'Monday', 'incalendar' ) },
		{ value: 2, label: __( 'Tuesday', 'incalendar' ) },
		{ value: 3, label: __( 'Wednesday', 'incalendar' ) },
		{ value: 4, label: __( 'Thursday', 'incalendar' ) },
		{ value: 5, label: __( 'Friday', 'incalendar' ) },
		{ value: 6, label: __( 'Saturday', 'incalendar' ) },
		{ value: 7, label: __( 'Sunday', 'incalendar' ) },
	];

	// The statuses of an event, as InCalendar_Event_Flags::statuses() has them; Scheduled is stored as ''.
	var STATUSES = [
		{ value: 'scheduled', label: __( 'Scheduled', 'incalendar' ) },
		{ value: 'canceled', label: __( 'Canceled', 'incalendar' ) },
		{ value: 'postponed', label: __( 'Postponed', 'incalendar' ) },
	];

	/**
	 * A field of the event's panels: the control with the props the editor
	 * expects today (no margin of its own, the 40px size), so it draws without
	 * deprecation notices. The panels space the fields themselves.
	 */
	function ctl( Component, props ) {
		var defaults = { __nextHasNoMarginBottom: true };
		// A toggle, a checkbox and a textarea have no 40px size: the prop would reach the DOM.
		if ( Component !== ToggleControl && Component !== CheckboxControl && Component !== TextareaControl ) {
			defaults.__next40pxDefaultSize = true;
		}
		return el( Component, Object.assign( defaults, props ) );
	}

	function isDateToken( token ) {
		return /^\d{4}-\d{2}-\d{2}$/.test( token );
	}

	/* ------------------------------------------------ datetime helpers */

	// 'Y-m-d H:i:s' (stored) <-> 'YYYY-MM-DDTHH:MM' (datetime-local input).
	function toInput( dt ) {
		return dt ? dt.slice( 0, 10 ) + 'T' + dt.slice( 11, 16 ) : '';
	}
	function fromInput( value ) {
		return value ? value.replace( 'T', ' ' ) + ':00' : '';
	}
	function formatForPreview( dt, allDay ) {
		if ( ! dt ) {
			return '';
		}
		return allDay ? dt.slice( 0, 10 ) : dt.slice( 0, 10 ) + ' ' + dt.slice( 11, 16 );
	}
	// The month and day of the date badge, in the browser's language.
	function badgeFor( dt ) {
		if ( ! dt ) {
			return null;
		}
		var date = new Date( dt.slice( 0, 10 ) + 'T12:00:00' );
		if ( isNaN( date.getTime() ) ) {
			return null;
		}
		return {
			month: date.toLocaleDateString( undefined, { month: 'short' } ),
			day: String( date.getDate() ),
		};
	}

	/* -------------------------------------------- entity select helper */

	function usePostOptions( type, noneLabel ) {
		return useSelect(
			function ( select ) {
				var items = select( 'core' ).getEntityRecords( 'postType', type, {
					per_page: 100,
					orderby: 'title',
					order: 'asc',
					status: 'publish',
				} );
				var options = [ { label: noneLabel, value: 0 } ];
				( items || [] ).forEach( function ( item ) {
					options.push( {
						label: item.title && item.title.rendered ? item.title.rendered : __( '(no title)', 'incalendar' ),
						value: item.id,
					} );
				} );
				return options;
			},
			[ type ]
		);
	}

	function optionLabel( options, value ) {
		var found = ( options || [] ).filter( function ( o ) {
			return o.value === value;
		} )[ 0 ];
		return found && value ? found.label : '';
	}

	/* ------------------------------------------------------ event meta */

	/**
	 * The event's meta and the functions that change it, shared by the Event
	 * panel, the details block and every part's preview.
	 */
	function useEventMeta() {
		var postType = useSelect( function ( select ) {
			var editor = select( 'core/editor' );
			return editor ? editor.getCurrentPostType() : null;
		}, [] );

		var isEvent = postType === EVENT_TYPE;
		var metaPair = useEntityProp( 'postType', postType || 'post', 'meta' );
		var meta = metaPair[ 0 ] || {};
		var setMeta = metaPair[ 1 ];
		var venueOptions = usePostOptions( 'incalendar_venue', __( '— No venue —', 'incalendar' ) );
		var organizerOptions = usePostOptions( 'incalendar_organizer', __( '— No organizer —', 'incalendar' ) );

		function set( key, value ) {
			var change = {};
			change[ key ] = value;
			setMeta( Object.assign( {}, meta, change ) );
		}

		var recurrence = Object.assign(
			{ freq: 'none', interval: 1, until: '', weekdays: [], monthday: 'date', position: {}, dates: [], exclude: [] },
			meta._incalendar_recurrence || {}
		);
		function setRecurrence( key, value ) {
			var change = {};
			change[ key ] = value;
			set( '_incalendar_recurrence', Object.assign( {}, recurrence, change ) );
		}

		return {
			isEvent: isEvent,
			meta: meta,
			set: set,
			recurrence: recurrence,
			setRecurrence: setRecurrence,
			venueOptions: venueOptions,
			organizerOptions: organizerOptions,
		};
	}

	/**
	 * The read-only lines of the Registration panel, from window.incalendarRegistration
	 * (InCalendar_Registration_Meta::editor_values()): the seats taken of the next date
	 * or of the series, the link to the attendees, a warning for each date
	 * removed while people are registered for it. First, the notices another script
	 * adds (incalendar.editor.registrationNotices), and for an event that sells tickets
	 * while the add-on that sells them is not active, why its registration is closed.
	 * Nothing before the database has the registrations' tables, nor, but for those
	 * notices, for an event that never took any.
	 *
	 * @param {Object} state The event's meta, from useEventMeta().
	 * @return {Object|null} The lines.
	 */
	function registrationInfo( state ) {
		var info = window.incalendarRegistration;
		if ( ! info || ! info.ready ) {
			return null;
		}
		var summary = info.summary || {};
		var removed = info.removed || [];
		/**
		 * Filters the notices first in the block editor's Registration panel, before its counts.
		 *
		 * @param {Array}  elements The notices: elements with a key each. [] by default.
		 * @param {Object} state    The event's meta and the functions that change it, as useEventMeta() gives them.
		 */
		var notices = addedElements( wp.hooks.applyFilters( 'incalendar.editor.registrationNotices', [], state ) );
		if ( info.sellsTickets && ! info.ticketsActive ) {
			notices.push( el( Notice, { key: 'tickets-inactive', status: 'warning', isDismissible: false }, __( 'This event sells tickets, and the add-on that sells them is not active. Registration stays closed, and its registrations cannot be changed, until it is active again.', 'incalendar' ) ) );
		}
		if ( ! state.meta._incalendar_registration && ! summary.taken && ! removed.length ) {
			return notices.length ? el( 'div', { key: 'info', className: 'incalendar-registration-info' }, notices ) : null;
		}
		var taken;
		if ( null === summary.capacity || undefined === summary.capacity ) {
			/* translators: %d: seats taken. */
			taken = sprintf( _n( '%d taken', '%d taken', summary.taken || 0, 'incalendar' ), summary.taken || 0 );
		} else {
			/* translators: 1: seats taken, 2: the capacity. */
			taken = sprintf( _n( '%1$d of %2$d taken', '%1$d of %2$d taken', summary.taken || 0, 'incalendar' ), summary.taken || 0, summary.capacity );
		}
		var overbooked = null;
		if ( summary.overbooked > 0 ) {
			/* translators: %d: seats taken beyond the capacity. */
			overbooked = el( Notice, { status: 'warning', isDismissible: false }, sprintf( _n( 'Overbooked by %d', 'Overbooked by %d', summary.overbooked, 'incalendar' ), summary.overbooked ) );
		}
		return el(
			'div',
			{ key: 'info', className: 'incalendar-registration-info' },
			notices,
			summary.label ? el( 'p', { className: 'incalendar-event-fields__note' }, summary.label ) : null,
			el( 'p', { className: 'incalendar-event-fields__note' }, taken, ' · ', el( 'a', { href: info.attendeesUrl }, __( 'View attendees', 'incalendar' ) ) ),
			overbooked,
			removed.map( function ( date ) {
				return el(
					Notice,
					{ key: date.label, status: 'warning', isDismissible: false },
					sprintf(
						/* translators: 1: number of people, 2: a date, as "October 20". */
						_n( '%1$d person is registered for %2$s, a date this event no longer has.', '%1$d people are registered for %2$s, a date this event no longer has.', date.people, 'incalendar' ),
						date.people,
						date.label
					)
				);
			} )
		);
	}

	/**
	 * What another script added through one of the editor's points (docs/extension-points.md),
	 * whose answer starts as []: the elements of the answer. An answer that is not a list adds
	 * nothing, nor does an entry of it that is not an element.
	 *
	 * @param {*} answer The filter's answer.
	 * @return {Array} The elements.
	 */
	function addedElements( answer ) {
		if ( ! Array.isArray( answer ) ) {
			return [];
		}
		return answer.filter( function ( element ) {
			return wp.element.isValidElement( element );
		} );
	}

	/**
	 * The sections another script adds to the Registration panel, after its counts.
	 *
	 * @param {Object} meta The event's meta.
	 * @return {Array} The sections.
	 */
	function registrationSections( meta ) {
		/**
		 * Filters the sections of the block editor's Registration panel, drawn after its counts.
		 *
		 * @param {Array}  elements The sections: elements with a key each. [] by default.
		 * @param {Object} context  'meta' (the event's) and 'isOff( part )' (whether a part is turned off on this site).
		 */
		return addedElements( wp.hooks.applyFilters( 'incalendar.editor.registrationSections', [], { meta: meta, isOff: isOff } ) );
	}

	/**
	 * The fields that edit the event, in the groups of GROUPS. `group( key,
	 * title, children )` draws a group: a PanelBody in a block's sidebar, a
	 * document panel of its own in the editor sidebar.
	 */
	function EventFields( state, group ) {
		var meta = state.meta;
		var set = state.set;
		var recurrence = state.recurrence;
		var setRecurrence = state.setRecurrence;
		// What the server knows of the registrations: whether their scope is fixed, how full the event is.
		var registration = window.incalendarRegistration || {};
		var online = 'online' === meta._incalendar_attendance || 'mixed' === meta._incalendar_attendance;

		return el(
			Fragment,
			{},
			group(
				'when',
				GROUPS[ 0 ].title,
				[
					ctl( TextControl, {
						key: 'start',
						label: __( 'Start', 'incalendar' ),
						type: 'datetime-local',
						value: toInput( meta._incalendar_start ),
						onChange: function ( v ) {
							set( '_incalendar_start', fromInput( v ) );
						},
					} ),
					ctl( TextControl, {
						key: 'end',
						label: __( 'End', 'incalendar' ),
						type: 'datetime-local',
						value: toInput( meta._incalendar_end ),
						onChange: function ( v ) {
							set( '_incalendar_end', fromInput( v ) );
						},
					} ),
					ctl( ToggleControl, {
						key: 'allday',
						label: __( 'All-day event', 'incalendar' ),
						checked: !! meta._incalendar_all_day,
						onChange: function ( v ) {
							set( '_incalendar_all_day', !! v );
						},
					} ),
				]
			),
			group(
				'repeats',
				GROUPS[ 1 ].title,
				[
					ctl( SelectControl, {
						key: 'freq',
						label: __( 'Repeats', 'incalendar' ),
						value: recurrence.freq,
						options: [
							{ label: __( 'Does not repeat', 'incalendar' ), value: 'none' },
							{ label: __( 'Daily', 'incalendar' ), value: 'daily' },
							{ label: __( 'Weekly', 'incalendar' ), value: 'weekly' },
							{ label: __( 'Monthly', 'incalendar' ), value: 'monthly' },
							{ label: __( 'Yearly', 'incalendar' ), value: 'yearly' },
						],
						onChange: function ( v ) {
							setRecurrence( 'freq', v );
						},
					} ),
					recurrence.freq !== 'none' &&
						ctl( TextControl, {
							key: 'interval',
							label: __( 'Every (interval)', 'incalendar' ),
							type: 'number',
							min: 1,
							max: 99,
							value: recurrence.interval,
							onChange: function ( v ) {
								setRecurrence( 'interval', Math.max( 1, parseInt( v, 10 ) || 1 ) );
							},
						} ),
					recurrence.freq !== 'none' &&
						ctl( TextControl, {
							key: 'until',
							label: __( 'Until', 'incalendar' ),
							type: 'date',
							value: recurrence.until,
							onChange: function ( v ) {
								setRecurrence( 'until', v || '' );
							},
						} ),
					recurrence.freq === 'weekly' &&
						el(
							'div',
							{ key: 'weekdays', className: 'incalendar-event-fields incalendar-event-fields--tight' },
							el( 'p', { className: 'incalendar-event-fields__note' }, __( 'On days (none checked = start day):', 'incalendar' ) ),
							WEEKDAYS.map( function ( wd ) {
								return ctl( CheckboxControl, {
									key: wd.value,
									label: wd.label,
									checked: ( recurrence.weekdays || [] ).indexOf( wd.value ) !== -1,
									onChange: function ( checked ) {
										var days = ( recurrence.weekdays || [] ).filter( function ( d ) {
											return d !== wd.value;
										} );
										if ( checked ) {
											days.push( wd.value );
										}
										days.sort();
										setRecurrence( 'weekdays', days );
									},
								} );
							} )
						),
					recurrence.freq === 'monthly' &&
						ctl( SelectControl, {
							key: 'monthday',
							label: __( 'Monthly pattern', 'incalendar' ),
							value: recurrence.monthday || 'date',
							options: [
								{ label: __( 'On the same date each month', 'incalendar' ), value: 'date' },
								{ label: __( 'On a weekday position (e.g. third Friday)', 'incalendar' ), value: 'position' },
							],
							onChange: function ( v ) {
								setRecurrence( 'monthday', v );
							},
						} ),
					recurrence.freq === 'monthly' &&
						recurrence.monthday === 'position' &&
						ctl( SelectControl, {
							key: 'week',
							label: __( 'Week of the month', 'incalendar' ),
							value: String( ( recurrence.position && recurrence.position.week ) || 1 ),
							options: [
								{ label: __( 'First', 'incalendar' ), value: '1' },
								{ label: __( 'Second', 'incalendar' ), value: '2' },
								{ label: __( 'Third', 'incalendar' ), value: '3' },
								{ label: __( 'Fourth', 'incalendar' ), value: '4' },
								{ label: __( 'Last', 'incalendar' ), value: '-1' },
							],
							onChange: function ( v ) {
								setRecurrence( 'position', Object.assign( { week: 1, day: 1 }, recurrence.position, { week: parseInt( v, 10 ) } ) );
							},
						} ),
					recurrence.freq === 'monthly' &&
						recurrence.monthday === 'position' &&
						ctl( SelectControl, {
							key: 'weekday',
							label: __( 'Weekday', 'incalendar' ),
							value: String( ( recurrence.position && recurrence.position.day ) || 1 ),
							options: WEEKDAYS.map( function ( wd ) {
								return { label: wd.label, value: String( wd.value ) };
							} ),
							onChange: function ( v ) {
								setRecurrence( 'position', Object.assign( { week: 1, day: 1 }, recurrence.position, { day: parseInt( v, 10 ) } ) );
							},
						} ),
					ctl( FormTokenField, {
						key: 'dates',
						label: __( 'Additional dates (YYYY-MM-DD)', 'incalendar' ),
						value: recurrence.dates || [],
						onChange: function ( tokens ) {
							setRecurrence( 'dates', tokens.filter( isDateToken ) );
						},
					} ),
					ctl( FormTokenField, {
						key: 'exclude',
						label: __( 'Skipped dates (YYYY-MM-DD)', 'incalendar' ),
						value: recurrence.exclude || [],
						onChange: function ( tokens ) {
							setRecurrence( 'exclude', tokens.filter( isDateToken ) );
						},
					} ),
				]
			),
			group(
				'where',
				GROUPS[ 2 ].title,
				[
					! isOff( 'event-venue' ) &&
						ctl( SelectControl, {
							key: 'venue',
							label: __( 'Venue', 'incalendar' ),
							value: meta._incalendar_venue_id || 0,
							options: state.venueOptions,
							onChange: function ( v ) {
								set( '_incalendar_venue_id', parseInt( v, 10 ) || 0 );
							},
						} ),
					! isOff( 'event-organizer' ) &&
						ctl( SelectControl, {
							key: 'organizer',
							label: __( 'Organizer', 'incalendar' ),
							value: meta._incalendar_organizer_id || 0,
							options: state.organizerOptions,
							onChange: function ( v ) {
								set( '_incalendar_organizer_id', parseInt( v, 10 ) || 0 );
							},
						} ),
				]
			),
			group(
				'links',
				GROUPS[ 3 ].title,
				[
					! isOff( 'event-cost' ) &&
						ctl( TextControl, {
							key: 'cost',
							label: __( 'Cost', 'incalendar' ),
							value: meta._incalendar_cost || '',
							placeholder: __( 'e.g. Free, $10, 10–25 €', 'incalendar' ),
							onChange: function ( v ) {
								set( '_incalendar_cost', v );
							},
						} ),
					! isOff( 'event-website' ) &&
						ctl( TextControl, {
							key: 'url',
							label: __( 'Event website', 'incalendar' ),
							type: 'url',
							value: meta._incalendar_url || '',
							placeholder: 'https://',
							onChange: function ( v ) {
								set( '_incalendar_url', v );
							},
						} ),
				]
			),
			group(
				'status',
				GROUPS[ 4 ].title,
				[
					ctl( SelectControl, {
						key: 'status',
						label: __( 'Status', 'incalendar' ),
						value: meta._incalendar_status || 'scheduled',
						options: STATUSES,
						onChange: function ( v ) {
							set( '_incalendar_status', 'scheduled' === v ? '' : v );
						},
					} ),
					( 'canceled' === meta._incalendar_status || 'postponed' === meta._incalendar_status ) &&
						ctl( TextControl, {
							key: 'reason',
							label: __( 'Reason (optional)', 'incalendar' ),
							value: meta._incalendar_status_reason || '',
							onChange: function ( v ) {
								set( '_incalendar_status_reason', v );
							},
						} ),
					ctl( ToggleControl, {
						key: 'featured',
						label: __( 'Feature event', 'incalendar' ),
						checked: !! meta._incalendar_featured,
						onChange: function ( v ) {
							set( '_incalendar_featured', !! v );
						},
					} ),
					ctl( ToggleControl, {
						key: 'hidden',
						label: __( 'Hide from event listings', 'incalendar' ),
						help: __( 'A hidden event keeps its own page and link, and is left out of the calendar, the event lists and the iCal feed.', 'incalendar' ),
						checked: !! meta._incalendar_hide_from_listings,
						onChange: function ( v ) {
							set( '_incalendar_hide_from_listings', !! v );
						},
					} ),
				]
			),
			group(
				'registration',
				GROUPS[ 5 ].title,
				[
					! isOff( 'event-registration' ) &&
						ctl( ToggleControl, {
							key: 'registration',
							label: __( 'Take registrations', 'incalendar' ),
							checked: !! meta._incalendar_registration,
							onChange: function ( v ) {
								set( '_incalendar_registration', !! v );
							},
						} ),
					! isOff( 'event-registration' ) &&
						!! meta._incalendar_registration &&
						( recurrence.freq !== 'none' || ( recurrence.dates || [] ).length > 0 ) &&
						ctl( SelectControl, {
							key: 'scope',
							label: __( 'Registrations are for', 'incalendar' ),
							value: registration.scopeLocked || meta._incalendar_registration_scope || 'date',
							disabled: !! registration.scopeLocked,
							help: registration.scopeLocked ? __( 'This event has registrations, which keep this choice.', 'incalendar' ) : undefined,
							options: [
								{ label: __( 'Each date', 'incalendar' ), value: 'date' },
								{ label: __( 'The whole series', 'incalendar' ), value: 'series' },
							],
							onChange: function ( v ) {
								set( '_incalendar_registration_scope', v );
							},
						} ),
					! isOff( 'event-registration' ) &&
						!! meta._incalendar_registration &&
						ctl( TextControl, {
							key: 'capacity',
							label: __( 'Capacity', 'incalendar' ),
							help: __( 'Seats for each date, or for the whole series. Leave it empty for no limit.', 'incalendar' ),
							type: 'number',
							min: 0,
							placeholder: __( 'No limit', 'incalendar' ),
							value: meta._incalendar_registration_capacity || '',
							onChange: function ( v ) {
								// Kept as text: an empty field is no limit, never 0.
								set( '_incalendar_registration_capacity', v );
							},
						} ),
					! isOff( 'event-registration' ) &&
						!! meta._incalendar_registration &&
						ctl( TextControl, {
							key: 'max',
							label: __( 'Most seats per registration', 'incalendar' ),
							type: 'number',
							min: 1,
							max: 50,
							value: meta._incalendar_registration_max || 10,
							onChange: function ( v ) {
								set( '_incalendar_registration_max', Math.min( 50, Math.max( 1, parseInt( v, 10 ) || 10 ) ) );
							},
						} ),
					! isOff( 'event-registration' ) &&
						!! meta._incalendar_registration &&
						ctl( TextControl, {
							key: 'close',
							label: __( 'Close registration, in hours before the start', 'incalendar' ),
							help: __( 'Each date closes on its own; a series closes before its first date.', 'incalendar' ),
							type: 'number',
							min: 0,
							max: 720,
							value: meta._incalendar_registration_close_hours || 0,
							onChange: function ( v ) {
								set( '_incalendar_registration_close_hours', Math.min( 720, Math.max( 0, parseInt( v, 10 ) || 0 ) ) );
							},
						} ),
					! isOff( 'event-registration' ) && registrationInfo( state ),
					registrationSections( meta ),
					ctl( SelectControl, {
						key: 'attendance',
						label: __( 'Attendance', 'incalendar' ),
						value: meta._incalendar_attendance || 'in_person',
						options: [
							{ label: __( 'In person', 'incalendar' ), value: 'in_person' },
							{ label: __( 'Online', 'incalendar' ), value: 'online' },
							{ label: __( 'In person and online', 'incalendar' ), value: 'mixed' },
						],
						onChange: function ( v ) {
							set( '_incalendar_attendance', v );
						},
					} ),
					online &&
						ctl( TextControl, {
							key: 'join-url',
							label: __( 'Join link', 'incalendar' ),
							type: 'url',
							placeholder: 'https://',
							value: meta._incalendar_join_url || '',
							onChange: function ( v ) {
								set( '_incalendar_join_url', v );
							},
						} ),
					online &&
						ctl( TextareaControl, {
							key: 'join-notes',
							label: __( 'Join instructions', 'incalendar' ),
							value: meta._incalendar_join_notes || '',
							onChange: function ( v ) {
								set( '_incalendar_join_notes', v );
							},
						} ),
					online &&
						ctl( SelectControl, {
							key: 'join-visibility',
							label: __( 'Who sees the join link', 'incalendar' ),
							help: __( 'The people registered get the link in their confirmation. Search engines and the calendar feeds never get it.', 'incalendar' ),
							// The default, which no one chose and nothing stores, follows "Take registrations" and the registrations made.
							value: joinVisibility( meta ),
							options: [
								{ label: __( 'People registered', 'incalendar' ), value: 'registered' },
								{ label: __( "Everyone, on the event's page", 'incalendar' ), value: 'everyone' },
							],
							onChange: function ( v ) {
								set( '_incalendar_join_visibility', v );
							},
						} ),
				]
			)
		);
	}

	// The fields of a group that are shown: a field whose part is turned off is false here.
	function shown( children ) {
		return children.filter( Boolean );
	}

	// A group in a block's sidebar: a panel of its own. Nothing when every field of it is off.
	function panelGroup( key, title, children ) {
		children = shown( children );
		if ( ! children.length ) {
			return null;
		}
		return el( PanelBody, { key: key, title: title, initialOpen: 'when' === key }, el( 'div', { className: 'incalendar-event-fields' }, children ) );
	}

	// A group in the document sidebar: a collapsible document panel of its own, like Categories or Featured image.
	function documentGroup( key, title, children ) {
		children = shown( children );
		if ( ! children.length ) {
			return null;
		}
		var group = GROUPS.filter( function ( g ) {
			return g.key === key;
		} )[ 0 ];
		return el(
			PluginDocumentSettingPanel,
			{ key: key, name: group ? group.name : key, title: title, className: 'incalendar-event-panel incalendar-event-panel--' + key },
			el( 'div', { className: 'incalendar-event-fields' }, children )
		);
	}

	/* ---------------------------------------------------- event panels */

	/**
	 * The event's panels in the document sidebar, one per group of fields: the
	 * one place the event is edited. Shown on events only; the date panel is
	 * opened the first time, the others fold like the editor's own panels.
	 */
	function EventPanels() {
		var state = useEventMeta();
		var dispatch = useDispatch( 'core/editor' );
		var opened = useSelect( function ( select ) {
			var editor = select( 'core/editor' );
			return editor && editor.isEditorPanelOpened ? editor.isEditorPanelOpened( FIRST_PANEL ) : true;
		}, [] );

		useEffect( function () {
			if ( state.isEvent && ! opened && dispatch && dispatch.toggleEditorPanelOpened ) {
				dispatch.toggleEditorPanelOpened( FIRST_PANEL );
			}
			// Once, when the editor opens: later the person decides.
		}, [ state.isEvent ] ); // eslint-disable-line react-hooks/exhaustive-deps

		if ( ! state.isEvent ) {
			return null;
		}

		return EventFields( state, documentGroup );
	}

	if ( registerPlugin && PluginDocumentSettingPanel ) {
		registerPlugin( 'incalendar-event', { render: EventPanels, icon: 'calendar-alt' } );
	}

	/* ------------------------------------------------ preview helpers */

	function notAnEvent( blockProps ) {
		return el(
			'div',
			blockProps,
			el( Notice, { status: 'warning', isDismissible: false }, __( 'This inCalendar block only works inside an event.', 'incalendar' ) )
		);
	}

	function detailPreview( key, label, value ) {
		return el(
			'div',
			{ className: 'incalendar-detail incalendar-detail--' + key },
			el( 'span', { className: 'incalendar-detail-label' }, label ),
			el( 'span', { className: 'incalendar-detail-value' }, value )
		);
	}

	// What a part shows while the event lacks the data it is about.
	function missing( text ) {
		return el( 'div', { className: 'incalendar-detail incalendar-part-empty' }, el( 'span', { className: 'incalendar-detail-value' }, text ) );
	}

	// The notice the site prints before the date block and the details box of a canceled or postponed event.
	function statusNotice( state ) {
		var status = state.meta._incalendar_status;
		var found = STATUSES.filter( function ( s ) {
			return 'scheduled' !== s.value && s.value === status;
		} )[ 0 ];
		if ( ! found ) {
			return null;
		}
		return el(
			'div',
			{ key: 'status', className: 'incalendar-wrap incalendar-status-notice incalendar-status-notice--' + status },
			el( 'p', { className: 'incalendar-status-notice__label' }, found.label ),
			state.meta._incalendar_status_reason ? el( 'p', { className: 'incalendar-status-notice__reason' }, state.meta._incalendar_status_reason ) : null
		);
	}

	var freqLabels = {
		daily: __( 'Repeats daily', 'incalendar' ),
		weekly: __( 'Repeats weekly', 'incalendar' ),
		monthly: __( 'Repeats monthly', 'incalendar' ),
		yearly: __( 'Repeats yearly', 'incalendar' ),
	};

	// The site's zone at a start in site time, as an online event's times show it (InCalendar_Registration_Meta::zone()),
	// from the changes of its offset the editor was given; '' when the start is outside them.
	function zoneAt( dt ) {
		var zones = ( window.incalendarRegistration && window.incalendarRegistration.zones ) || [];
		var parts = /^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2})/.exec( dt || '' );
		var zone = '';
		if ( ! parts ) {
			return zone;
		}
		var asUtc = Date.UTC( +parts[ 1 ], +parts[ 2 ] - 1, +parts[ 3 ], +parts[ 4 ], +parts[ 5 ] ) / 1000;
		zones.forEach( function ( change ) {
			if ( asUtc - change.offset >= change.from ) {
				zone = change.zone;
			}
		} );
		return zone;
	}

	function whenText( state ) {
		var meta = state.meta;
		var when = formatForPreview( meta._incalendar_start, meta._incalendar_all_day );
		if ( when && meta._incalendar_end && meta._incalendar_end !== meta._incalendar_start ) {
			when += ' – ' + formatForPreview( meta._incalendar_end, meta._incalendar_all_day );
		}
		// An online event's people may be anywhere: its times say the site's zone, as on the site.
		var zone = when && ! meta._incalendar_all_day && 'in_person' !== ( meta._incalendar_attendance || 'in_person' ) ? zoneAt( meta._incalendar_start ) : '';
		if ( zone ) {
			when += ' ' + zone;
		}
		if ( when && state.recurrence.freq !== 'none' ) {
			when += ' · ' + ( freqLabels[ state.recurrence.freq ] || '' );
		}
		return when;
	}

	// Who sees the join link, as InCalendar_Registration_Meta::join_visibility() says: the one chosen, else the people registered
	// while "Take registrations" is on or the event has registrations (a scope they fixed), and everyone only for an event
	// that never took any, so turning registration off never publishes a link its people were sent.
	function joinVisibility( meta ) {
		var registration = window.incalendarRegistration || {};
		return meta._incalendar_join_visibility || ( meta._incalendar_registration || registration.scopeLocked ? 'registered' : 'everyone' );
	}

	// The Where row, as the site writes it (InCalendar_Views::event_detail_rows()): the venue of an event in person;
	// "Online" for an online event, with "Join the event" when it shows its link to everyone; and both, the
	// venue with "Online" under it, for one in person and online. Null when there is nothing to say.
	function whereValue( state ) {
		var meta = state.meta;
		var venue = optionLabel( state.venueOptions, meta._incalendar_venue_id );
		var attendance = meta._incalendar_attendance || 'in_person';
		if ( 'in_person' === attendance ) {
			return venue || null;
		}
		var visibility = joinVisibility( meta );
		var online = el(
			Fragment,
			{},
			__( 'Online', 'incalendar' ),
			'everyone' === visibility && meta._incalendar_join_url ? el( Fragment, {}, ' ', el( 'span', { className: 'incalendar-detail-join' }, __( 'Join the event', 'incalendar' ) ) ) : null
		);
		if ( 'mixed' === attendance && venue ) {
			return el( Fragment, {}, venue, el( 'span', { className: 'incalendar-detail-sub' }, online ) );
		}
		return online;
	}

	/* ------------------------------------------------- event details */

	registerBlockType( 'incalendar/event-details', {
		apiVersion: 2,
		title: __( 'Event details', 'incalendar' ),
		description: __( 'Date, venue, organizer, cost, and website for this event in one box. Edit the values in the event panels of the sidebar. The "Event layout" pattern offers the same as separate blocks.', 'incalendar' ),
		icon: 'calendar-alt',
		category: 'widgets',
		supports: { multiple: false, html: false },

		edit: function () {
			var blockProps = useBlockProps();
			var state = useEventMeta();
			var meta = state.meta;

			if ( ! state.isEvent ) {
				return notAnEvent( blockProps );
			}

			// Canvas preview: mirrors the frontend rows from unsaved meta, so
			// edits show instantly without a server round-trip.
			var previewRows = [];
			var when = whenText( state );
			if ( when ) {
				previewRows.push( [ __( 'When', 'incalendar' ), when ] );
			}
			var where = whereValue( state );
			if ( where && ! isOff( 'event-venue' ) ) {
				previewRows.push( [ __( 'Where', 'incalendar' ), where ] );
			}
			var organizerLabel = optionLabel( state.organizerOptions, meta._incalendar_organizer_id );
			if ( organizerLabel && ! isOff( 'event-organizer' ) ) {
				previewRows.push( [ __( 'Organizer', 'incalendar' ), organizerLabel ] );
			}
			if ( meta._incalendar_cost && ! isOff( 'event-cost' ) ) {
				previewRows.push( [ __( 'Cost', 'incalendar' ), meta._incalendar_cost ] );
			}
			if ( meta._incalendar_url && ! isOff( 'event-website' ) ) {
				previewRows.push( [ __( 'Website', 'incalendar' ), meta._incalendar_url ] );
			}

			var preview = el(
				'div',
				{ className: 'incalendar-wrap incalendar-single-details' },
				previewRows.length
					? previewRows.map( function ( row ) {
							return el(
								'div',
								{ className: 'incalendar-detail', key: row[ 0 ] },
								el( 'span', { className: 'incalendar-detail-label' }, row[ 0 ] ),
								el( 'span', { className: 'incalendar-detail-value' }, row[ 1 ] )
							);
					  } )
					: missing( __( 'Set the event date, venue, and other details in the event panels of the sidebar →', 'incalendar' ) )
			);

			return el( 'div', blockProps, el( InspectorControls, {}, EventFields( state, panelGroup ) ), statusNotice( state ), preview );
		},

		// Dynamic block: PHP renders the frontend through the template system.
		save: function () {
			return null;
		},
	} );

	/* ----------------------------------------------------------- parts */

	/**
	 * Registers one part of the details box: a block that shows one piece of
	 * the event, previewed here from the unsaved meta.
	 *
	 * @param {string}   part    Block name after 'incalendar/'.
	 * @param {Object}   options title, description, icon, preview( state, props ), attributes, inspector( props ).
	 */
	function registerPart( part, options ) {
		var off = isOff( part );
		registerBlockType( 'incalendar/' + part, {
			apiVersion: 2,
			title: options.title,
			description: options.description,
			icon: options.icon,
			category: 'widgets',
			// A part turned off stays registered, so saved content keeps its block, but is not offered.
			supports: off ? { html: false, inserter: false } : { html: false },
			attributes: options.attributes || {},

			edit: function ( props ) {
				var blockProps = useBlockProps( { className: 'incalendar-part incalendar-part--' + part } );
				var state = useEventMeta();

				if ( ! state.isEvent ) {
					return notAnEvent( blockProps );
				}

				if ( off ) {
					return el(
						'div',
						blockProps,
						el( Notice, { status: 'info', isDismissible: false }, __( 'This block is turned off for the whole site. It shows nothing until it is turned on again; what was saved for it is kept.', 'incalendar' ) )
					);
				}

				return el(
					'div',
					blockProps,
					options.inspector ? el( InspectorControls, {}, options.inspector( props ) ) : null,
					options.preview( state, props )
				);
			},

			save: function () {
				return null;
			},
		} );
	}

	// The arrow of the link, the icon InCalendar_Views::icon( 'arrow-left' ) prints on the site.
	function arrowLeftIcon() {
		return el(
			'svg',
			{
				className: 'incalendar-icon incalendar-icon--arrow-left',
				'aria-hidden': 'true',
				focusable: 'false',
				viewBox: '0 0 24 24',
				width: '1em',
				height: '1em',
				fill: 'none',
				stroke: 'currentColor',
				strokeWidth: '2',
				strokeLinecap: 'round',
				strokeLinejoin: 'round',
			},
			el( 'line', { x1: '19', y1: '12', x2: '5', y2: '12' } ),
			el( 'polyline', { points: '12 19 5 12 12 5' } )
		);
	}

	registerPart( 'back-link', {
		title: __( 'All events link', 'incalendar' ),
		description: __( 'A link back to the calendar: inCalendar\'s page, or the page chosen under Events → Settings → Display.', 'incalendar' ),
		icon: 'arrow-left-alt',
		preview: function () {
			return el( 'p', { className: 'incalendar-single-back' }, el( 'span', { className: 'incalendar-part-link' }, arrowLeftIcon(), ' ', __( 'All events', 'incalendar' ) ) );
		},
	} );

	registerPart( 'event-date', {
		title: __( 'Event date', 'incalendar' ),
		description: __( 'The date badge and when the event takes place.', 'incalendar' ),
		icon: 'calendar',
		preview: function ( state ) {
			var when = whenText( state );
			if ( ! when ) {
				return missing( __( 'Set the date in the event panels of the sidebar.', 'incalendar' ) );
			}
			var badge = badgeFor( state.meta._incalendar_start );
			// The notice of a canceled or postponed event comes first, as on the site.
			return el(
				Fragment,
				{},
				statusNotice( state ),
				el(
					'div',
					{ className: 'incalendar-detail-hero' },
					badge &&
						el(
							'span',
							{ className: 'incalendar-date-badge', 'aria-hidden': 'true' },
							el( 'span', { className: 'incalendar-date-badge-month' }, badge.month ),
							el( 'span', { className: 'incalendar-date-badge-day' }, badge.day )
						),
					el(
						'div',
						{ className: 'incalendar-detail-hero-text' },
						el( 'span', { className: 'incalendar-detail-label' }, __( 'When', 'incalendar' ) ),
						el( 'span', { className: 'incalendar-detail-hero-when' }, when )
					)
				)
			);
		},
	} );

	registerPart( 'event-venue', {
		title: __( 'Event venue', 'incalendar' ),
		description: __( 'Where the event takes place, with its address and a map link.', 'incalendar' ),
		icon: 'location',
		preview: function ( state ) {
			var where = whereValue( state );
			return where ? detailPreview( 'where', __( 'Where', 'incalendar' ), where ) : missing( __( 'Choose a venue in the event panels of the sidebar.', 'incalendar' ) );
		},
	} );

	registerPart( 'event-organizer', {
		title: __( 'Event organizer', 'incalendar' ),
		description: __( 'Who organizes the event, linked to their page.', 'incalendar' ),
		icon: 'groups',
		preview: function ( state ) {
			var label = optionLabel( state.organizerOptions, state.meta._incalendar_organizer_id );
			return label ? detailPreview( 'organizer', __( 'Organizer', 'incalendar' ), label ) : missing( __( 'Choose an organizer in the event panels of the sidebar.', 'incalendar' ) );
		},
	} );

	registerPart( 'event-cost', {
		title: __( 'Event cost', 'incalendar' ),
		description: __( 'What the event costs, as written in the event panels of the sidebar.', 'incalendar' ),
		icon: 'tickets-alt',
		preview: function ( state ) {
			return state.meta._incalendar_cost ? detailPreview( 'cost', __( 'Cost', 'incalendar' ), state.meta._incalendar_cost ) : missing( __( 'Enter a cost in the event panels of the sidebar.', 'incalendar' ) );
		},
	} );

	registerPart( 'event-website', {
		title: __( 'Event website', 'incalendar' ),
		description: __( 'A link to the event\'s own website.', 'incalendar' ),
		icon: 'admin-links',
		preview: function ( state ) {
			return state.meta._incalendar_url ? detailPreview( 'website', __( 'Website', 'incalendar' ), state.meta._incalendar_url ) : missing( __( 'Enter a website in the event panels of the sidebar.', 'incalendar' ) );
		},
	} );

	registerPart( 'event-categories', {
		title: __( 'Event categories', 'incalendar' ),
		description: __( 'The event\'s categories and tags, as chips.', 'incalendar' ),
		icon: 'category',
		preview: function () {
			return detailPreview( 'categories', __( 'Categories', 'incalendar' ), __( 'The categories and tags of the event, as saved.', 'incalendar' ) );
		},
	} );

	registerPart( 'event-map', {
		title: __( 'Event map', 'incalendar' ),
		description: __( 'A map of the venue, when the venue has coordinates.', 'incalendar' ),
		icon: 'location-alt',
		preview: function ( state ) {
			var label = optionLabel( state.venueOptions, state.meta._incalendar_venue_id );
			return el(
				'div',
				{ className: 'incalendar-part-placeholder' },
				label
					? sprintf( /* translators: %s: venue name */ __( 'Map of %s, shown on the site when the venue has coordinates.', 'incalendar' ), label )
					: __( 'The venue\'s map. Choose a venue in the event panels of the sidebar.', 'incalendar' )
			);
		},
	} );

	registerPart( 'add-to-calendar', {
		title: __( 'Add to calendar', 'incalendar' ),
		description: __( 'The "Add to calendar" menu: Google, Apple, Outlook and Yahoo calendars, and the .ics download. Shown while iCal is on in Events → Settings.', 'incalendar' ),
		icon: 'calendar-alt',
		preview: function () {
			return el( 'div', { className: 'incalendar-detail-actions' }, el( 'span', { className: 'incalendar-ical-btn' }, __( 'Add to calendar', 'incalendar' ) ) );
		},
	} );

	registerPart( 'event-registration', {
		title: __( 'Registration', 'incalendar' ),
		description: __( 'The form that takes registrations, while the event takes them, with the seats left.', 'incalendar' ),
		icon: 'clipboard',
		preview: function () {
			return el( 'div', { className: 'incalendar-part-placeholder' }, __( 'The registration form, with the dates offered and the seats left, shown on the site while the event takes registrations.', 'incalendar' ) );
		},
	} );

	registerPart( 'more-events', {
		title: __( 'Related events', 'incalendar' ),
		description: __( 'Upcoming events that share a category with this one, or the next upcoming events, with a link to the calendar.', 'incalendar' ),
		icon: 'list-view',
		attributes: {
			count: { type: 'integer', default: ( window.incalendarEditor && window.incalendarEditor.relatedCount ) || 3 },
			title: { type: 'string', default: '' },
		},
		inspector: function ( props ) {
			return el(
				PanelBody,
				{ title: __( 'Related events', 'incalendar' ), initialOpen: true },
				el( 'div', { className: 'incalendar-event-fields' },
				ctl( RangeControl, {
					label: __( 'How many', 'incalendar' ),
					min: 1,
					max: 20,
					value: props.attributes.count,
					onChange: function ( v ) {
						props.setAttributes( { count: v } );
					},
				} ),
				ctl( TextControl, {
					label: __( 'Heading', 'incalendar' ),
					value: props.attributes.title,
					placeholder: __( 'Related events', 'incalendar' ),
					onChange: function ( v ) {
						props.setAttributes( { title: v } );
					},
				} )
				)
			);
		},
		preview: function ( state, props ) {
			return el(
				'div',
				{ className: 'incalendar-part-placeholder' },
				el( 'strong', {}, props.attributes.title || __( 'Related events', 'incalendar' ) ),
				' — ',
				sprintf( /* translators: %d: number of events */ __( 'up to %d related events, listed on the site.', 'incalendar' ), props.attributes.count )
			);
		},
	} );

	registerPart( 'event-nav', {
		title: __( 'Previous and next events', 'incalendar' ),
		description: __( 'Links to the events just before and after this one in the calendar.', 'incalendar' ),
		icon: 'leftright',
		preview: function () {
			return el( 'div', { className: 'incalendar-part-placeholder' }, __( '← Previous event · Next event →, linked on the site to the events just before and after this one.', 'incalendar' ) );
		},
	} );

	/* ---------------------------------------------------- calendar */

	// The views the View control offers: those the calendar renders on this site, from the editor's data
	// (InCalendar_Views::view_labels(), an add-on's included), and the block's own view, as it is, while it is not
	// among them, so a calendar that asks for one the site does not have keeps it until it is changed.
	function calendarViews( view ) {
		var views = window.incalendarEditor && Array.isArray( window.incalendarEditor.views ) ? window.incalendarEditor.views : [];
		var options = views.map( function ( entry ) {
			return { label: entry.label, value: entry.value };
		} );
		var listed = options.some( function ( option ) {
			return option.value === view;
		} );
		if ( view && ! listed ) {
			options.push( { label: view, value: view } );
		}
		return options;
	}

	registerBlockType( 'incalendar/calendar', {
		apiVersion: 2,
		title: __( 'inCalendar', 'incalendar' ),
		description: __( 'Your events as a list, month grid, or day view — the block version of the [incalendar] shortcode.', 'incalendar' ),
		icon: 'calendar',
		category: 'widgets',
		supports: { html: false },
		attributes: {
			view: { type: 'string', default: 'list' },
			// On a term's page, the calendar shows that term's events: inCalendar's term templates set it.
			pageTerm: { type: 'boolean', default: false },
			// On a venue's or an organizer's page, its events: inCalendar's templates of those pages set it.
			pagePlace: { type: 'boolean', default: false },
		},

		edit: function ( props ) {
			var blockProps = useBlockProps();
			return el(
				'div',
				blockProps,
				el(
					InspectorControls,
					{},
					el(
						PanelBody,
						{ title: __( 'Calendar', 'incalendar' ), initialOpen: true },
						// A column with room between the fields: editor.css, which spaces the event panels, loads on event screens only.
						el(
							'div',
							{ style: { display: 'grid', gap: '16px' } },
							ctl( SelectControl, {
								label: __( 'View', 'incalendar' ),
								value: props.attributes.view,
								options: calendarViews( props.attributes.view ),
								onChange: function ( v ) {
									props.setAttributes( { view: v } );
								},
							} ),
							ctl( ToggleControl, {
								label: __( 'Only the events of the page\'s term', 'incalendar' ),
								help: __( 'On the page of an event category, or of a term of another taxonomy events have, the calendar shows only the events of that term and of the terms under it. Elsewhere it shows every event.', 'incalendar' ),
								checked: !! props.attributes.pageTerm,
								onChange: function ( v ) {
									props.setAttributes( { pageTerm: v } );
								},
							} ),
							ctl( ToggleControl, {
								label: __( 'Only the events of the page\'s venue or organizer', 'incalendar' ),
								help: __( 'On the page of a venue or an organizer, the calendar shows only the events at that venue or by that organizer, and nothing to a visitor who may not see it. Elsewhere it shows every event.', 'incalendar' ),
								checked: !! props.attributes.pagePlace,
								onChange: function ( v ) {
									props.setAttributes( { pagePlace: v } );
								},
							} )
						)
					)
				),
				// The preview is inert, as core's server-rendered previews are: a click on it selects the
				// block instead of following a link (an event's card, the switcher, an arrow) out of the editor.
				el(
					Disabled,
					{},
					el( ServerSideRender, {
						block: 'incalendar/calendar',
						attributes: props.attributes,
					} )
				)
			);
		},

		save: function () {
			return null;
		},
	} );

	/* ----------------------------------------------- child terms */

	registerBlockType( 'incalendar/term-children', {
		apiVersion: 2,
		title: __( 'Child terms', 'incalendar' ),
		description: __( 'On the page of an event category, or of a term of another taxonomy events have, links to the terms under it that events use, such as Concerts and Choir under Music.', 'incalendar' ),
		icon: 'tag',
		category: 'theme',
		supports: { html: false },

		edit: function () {
			var blockProps = useBlockProps();
			// The terms come from the page a visitor opens, which the editor does not show: two samples stand in for them.
			return el(
				'div',
				blockProps,
				el(
					'div',
					{ className: 'incalendar-wrap incalendar-term-children' },
					el(
						'ul',
						{ className: 'incalendar-term-children__list', role: 'list' },
						[ __( 'Child term', 'incalendar' ), __( 'Another child term', 'incalendar' ) ].map( function ( label ) {
							return el( 'li', { key: label }, el( 'span', { className: 'incalendar-term-child' }, label ) );
						} )
					)
				)
			);
		},

		save: function () {
			return null;
		},
	} );

	/* --------------------------------------- venue or organizer details */

	registerBlockType( 'incalendar/place-details', {
		apiVersion: 2,
		title: __( 'Venue or organizer details', 'incalendar' ),
		description: __( 'On the page of a venue, its address, phone, website and map; on the page of an organizer, its phone, email and website.', 'incalendar' ),
		icon: 'location',
		category: 'theme',
		supports: { html: false },

		edit: function () {
			var blockProps = useBlockProps();
			// The details come from the page a visitor opens, which the editor does not show: samples stand in for them.
			return el(
				'div',
				blockProps,
				el(
					'div',
					{ className: 'incalendar-wrap incalendar-single-details' },
					el(
						'div',
						{ className: 'incalendar-detail-grid' },
						[ __( 'Address', 'incalendar' ), __( 'Phone', 'incalendar' ), __( 'Website', 'incalendar' ) ].map( function ( label ) {
							return el(
								'div',
								{ key: label, className: 'incalendar-detail' },
								el( 'span', { className: 'incalendar-detail-label' }, label ),
								el( 'span', { className: 'incalendar-detail-value' }, '…' )
							);
						} )
					)
				)
			);
		},

		save: function () {
			return null;
		},
	} );
} )( window.wp );
