/**
 * Small enhancements for the event edit screen:
 * - hide time inputs when "all day" is checked
 * - show recurrence interval/until only when the event repeats
 * - show the status reason only for a canceled or postponed event
 * - show the registration rows while the event takes registrations, the
 *   scope while it repeats, and the join rows while people attend online
 * - keep "Who sees the join link", while no one chose it, on the default
 *   "Take registrations" gives it
 */
( function () {
	'use strict';

	var allDay = document.getElementById( 'incalendar_all_day' );
	var freq = document.getElementById( 'incalendar_recurrence_freq' );
	var status = document.getElementById( 'incalendar_status' );
	var registration = document.getElementById( 'incalendar_registration' );
	var attendance = document.getElementById( 'incalendar_attendance' );
	var extraDates = document.getElementById( 'incalendar_recurrence_dates' );
	var visibility = document.getElementById( 'incalendar_join_visibility' );
	var visibilityShown = document.getElementById( 'incalendar_join_visibility_shown' );

	function toggleTimes() {
		document.querySelectorAll( '.incalendar-time-field' ).forEach( function ( field ) {
			field.hidden = allDay.checked;
		} );
	}

	function toggleRecurrence() {
		var extra = document.querySelector( '.incalendar-recurrence-extra' );
		var weekly = document.querySelector( '.incalendar-rec-weekly' );
		var monthly = document.querySelector( '.incalendar-rec-monthly' );
		if ( extra ) {
			extra.hidden = 'none' === freq.value;
		}
		if ( weekly ) {
			weekly.hidden = 'weekly' !== freq.value;
		}
		if ( monthly ) {
			monthly.hidden = 'monthly' !== freq.value;
		}
	}

	function togglePosition() {
		var monthday = document.getElementById( 'incalendar_recurrence_monthday' );
		var position = document.querySelector( '.incalendar-rec-position' );
		if ( monthday && position ) {
			position.hidden = 'position' !== monthday.value;
		}
	}

	function toggleStatusReason() {
		var reason = document.querySelector( '.incalendar-status-reason' );
		if ( reason ) {
			reason.hidden = 'scheduled' === status.value;
		}
	}

	/**
	 * Shows the rows of the Registration and attendance table that apply: the
	 * registration rows while "Take registrations" is ticked, the scope while
	 * the event repeats or adds dates, the join rows unless people attend in
	 * person only.
	 */
	function toggleRegistration() {
		var taking = !! ( registration && registration.checked );
		var repeats = ( freq && 'none' !== freq.value ) || ( extraDates && '' !== extraDates.value.trim() );
		document.querySelectorAll( 'tr.incalendar-registration-row' ).forEach( function ( row ) {
			row.hidden = ! taking;
		} );
		document.querySelectorAll( 'tr.incalendar-registration-scope-row' ).forEach( function ( row ) {
			row.hidden = ! taking || ! repeats;
		} );
		document.querySelectorAll( 'tr.incalendar-join-row' ).forEach( function ( row ) {
			row.hidden = ! attendance || 'in_person' === attendance.value;
		} );
	}

	/**
	 * Keeps "Who sees the join link" on its default while it shows the default: the people
	 * registered while "Take registrations" is ticked or the event has registrations, else
	 * everyone. The hidden field moves with it, so a save stores no choice no one made.
	 */
	function followRegistration() {
		if ( ! registration || ! visibility || ! visibilityShown || visibility.value !== visibilityShown.value ) {
			return;
		}
		visibility.value = registration.checked || visibilityShown.hasAttribute( 'data-incalendar-has-registrations' ) ? 'registered' : 'everyone';
		visibilityShown.value = visibility.value;
	}

	if ( allDay ) {
		allDay.addEventListener( 'change', toggleTimes );
		toggleTimes();
	}
	if ( freq ) {
		freq.addEventListener( 'change', toggleRecurrence );
		toggleRecurrence();
	}
	var monthdaySelect = document.getElementById( 'incalendar_recurrence_monthday' );
	if ( monthdaySelect ) {
		monthdaySelect.addEventListener( 'change', togglePosition );
		togglePosition();
	}
	if ( status ) {
		status.addEventListener( 'change', toggleStatusReason );
		toggleStatusReason();
	}
	[ registration, attendance, freq, extraDates ].forEach( function ( field ) {
		if ( field ) {
			field.addEventListener( 'change', toggleRegistration );
		}
	} );
	if ( registration || attendance ) {
		toggleRegistration();
	}
	if ( registration ) {
		registration.addEventListener( 'change', followRegistration );
	}
} )();
