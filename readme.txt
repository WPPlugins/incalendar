=== inCalendar ===
Contributors: elevation1support
Tags: events, calendar, venues, recurring events, ical
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.2
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Events, venues, organizers, recurring events, registration, calendar views, iCalendar (.ics) — with one-click migration from The Events Calendar.

== Description ==

inCalendar adds a calendar of events to WordPress, with venues, organizers, recurring events and registration, and takes its look from your active theme.

* **Events** with dates and times, all-day flag, cost and website, in categories and tags.
* **Venues** and **organizers**, each with a page that shows its events as a calendar, and a Google Maps link for each venue.
* **Recurring events**: daily, weekly, monthly or yearly, with an interval and an end date.
* **Three views**: list, month and day, in your site's date formats and language. On a phone, the month lists the day you tap.
* **iCalendar (.ics)**: a feed of the whole calendar, and "Add to calendar" on each event.
* **Registration** for events, free: per date or for a whole series, with a confirmation email (below).
* **Settings** page (Events → Settings) with tabs for Display (views, the calendar's address, data on uninstall), Customization (the calendar's colors), Taxonomies (what the filter bar offers: categories, tags and venues), Maps (off until you turn them on; the venues' coordinates, found with OpenStreetMap), Registration (notices, spam protection, anonymizing), Add to a page and Support.
* **One-click migration from The Events Calendar** (below).

= Usage =

The calendar lives at `/events/`, and each event at `/events/name/`. `[incalendar view="month"]` forces a view; `[incalendar count="20"]` sets the list length. Each venue answers at `/venue/name/` and each organizer at `/organizer/name/`; both addresses can be changed under Events → Settings → Display, as can the calendar's, and the old ones keep redirecting.

= Registration =

Turn on "Take registrations" in an event's Registration panel, or the classic Event Details box, and its page shows the form with the seats left. Set a capacity, the most seats per registration and a closing time. Each seat takes a name. Each person gets a confirmation with the event's `.ics` and a link to see or cancel their registration until the date starts; the organizer gets a notice. Events → Attendees lists who registered, to add, cancel, resend or mark spam.

= Migration from The Events Calendar =

When The Events Calendar's data is found, even with that plugin deactivated, **Events → Import** migrates it with one button, in batches, from that page. Keep the page open until it says the migration is complete. It moves:

* All events (published, drafts, scheduled, pending, private) with dates, all-day flag, cost, website and password.
* Venues and organizers, with address, contact details and password, linked to their events. A private one stays private; any other is published.
* Event categories (recreated) and tags, and featured images (reused, not duplicated).
* Each event's status (canceled or postponed, with its reason), featured and hidden events, venue coordinates, and the currency symbol of the cost.
* Recurrence rules: daily, weekly, monthly and yearly, with intervals, end dates, "after N occurrences", several weekdays, weekday positions, date lists and excluded dates. Rare patterns take their closest rule and are flagged "Needs review" in the Events list.
* Each event's address (slug), its categories with their parents, dates converted from the event's own timezone to the site's, and virtual or hybrid events (Virtual Events) as online events with their link.

What inCalendar has no place for is named on the event in the Events list ("Migration notes"): the organizers beyond the first (inCalendar keeps one), the Additional Fields of Events Calendar Pro, and the tickets and attendees of Event Tickets, which stay there.

Your original data is never changed or deleted. A second run skips what came over, so an interrupted one continues.

= For theme developers =

To change a template, copy it from the plugin's `templates/` folder to your theme's `incalendar/` folder, at the same path: `templates/single-venue.php` goes to `{your-theme}/incalendar/single-venue.php`, and so do the blocks of an event's page in `templates/blocks/` and the emails in `templates/emails/`.

== Installation ==

1. Upload the `incalendar` folder to `/wp-content/plugins/` and activate it.
2. Add events under Events → Add New Event (Add New on an older WordPress), or import them under Events → Import: from a CSV or iCalendar (.ics) file, or from The Events Calendar on this site.
3. To build a page around the calendar, put `[incalendar]` or the inCalendar block on it and choose it as the calendar page under Events → Settings → Display: `/events/` then redirects there.

== External services ==

inCalendar keeps its data on your site and contacts other services only as listed here. Nothing about your visitors is sent to the plugin's authors, and there is no tracking; a registration may be checked by Akismet (below). Maps are off until you tick "Show maps" under Events → Settings → Maps: until then inCalendar shows no map and sends OpenStreetMap nothing.

**From your server, to OpenStreetMap, to place a venue on the map (only with "Show maps" on).** A venue without coordinates is looked up by its address (never its name alone) on Nominatim (`nominatim.openstreetmap.org`), in the background through WP-Cron: after the venue is saved or migrated, or when a page would first show its map, at most four requests a minute; and on "Locate venues now" under Events → Settings, at most one a second for up to 20 seconds. Never while a visitor waits. A lookup that finds nothing is not repeated until the address changes. The request carries the address and a User-Agent naming your site, as Nominatim requires; the coordinates are stored on the venue. [Nominatim usage policy](https://operations.osmfoundation.org/policies/nominatim/), [OpenStreetMap Foundation privacy policy](https://osmfoundation.org/wiki/Privacy_Policy).

**From your server, to Akismet, to stop spam registrations.** When the Akismet plugin is active with an API key (its own or Jetpack's) and "Spam protection" under Events → Settings → Registration is "Akismet (when available)", the default, each registration from an event's form is checked by Akismet (`rest.akismet.com`), a service of Automattic, before it is saved. The request carries the name and email of the registrant and of each seat, the visitor's IP address, browser details (User-Agent) and the page they came from, the event's address, and your site's address, language and character set. A registration Akismet calls spam is held for your review; one it does not answer is accepted. When your team marks a registration as spam or not, the same details are sent so Akismet learns, while the registration still holds the IP address (30 days). With "Built-in protection only", nothing is sent. [Akismet terms of service](https://akismet.com/tos/), [Automattic Privacy Policy](https://automattic.com/privacy/).

**From a visitor's browser (only with "Show maps" on).** A page with a venue's map loads the map tiles from OpenStreetMap (`tile.openstreetmap.org`), which receives the visitor's IP address and browser details. [Tile usage policy](https://operations.osmfoundation.org/policies/tiles/), [OpenStreetMap Foundation privacy policy](https://osmfoundation.org/wiki/Privacy_Policy).

**From your server, to the images of a file you import.** An import (Events → Import) with "Bring the images" ticked downloads each image the file names, from the address the file gives, into your Media Library. Untick it and none is.

The "Add to calendar" and "Subscribe" links open Google Calendar, Outlook or Yahoo Calendar, and a venue's map link opens Google Maps, only when the visitor clicks them.

inCalendar adds a suggested paragraph about this and about registrations to Settings → Privacy → Policy Guide. Registrations are included in WordPress's personal data export and erasure, under Tools.

Leaflet 1.9.4 (BSD-2-Clause), with its three marker images, served from your site; its source is at https://github.com/Leaflet/Leaflet/tree/v1.9.4 (assets/leaflet/leaflet.js is dist/leaflet.js of that tag). Every other image in the plugin is inCalendar's own.

== Frequently Asked Questions ==

= Does deleting the plugin delete my events? =

Only if you enable "Delete all inCalendar data when the plugin is deleted" under Events → Settings → Display. By default everything is kept.

= Who sees an online event's join link? =

The people registered, in their confirmation and on their registration's page, and whoever can edit the event. It never reaches the iCal feed, search engines, or the REST API for visitors. To show it to everyone on the event's page, set "Who sees the join link" to "Everyone, on the event's page". An online event that does not take registrations, and never took one, shows it to everyone unless it says otherwise.

== Screenshots ==

1. The list view, with search and a category filter.
2. The month view.
3. An event's page, with the venue's map and "Add to calendar".
4. The registration form, with a name for each seat.
5. A venue's page: its details, its map and its events.
6. Events → Attendees: who registered for a date, and the seats each registration holds.

== Changelog ==

= 1.0.2 =
* A new look for the plugin's screens in wp-admin. Your calendar looks the same.

= 1.0.1 =
* A sample CSV to download on Events → Import.
* Maps are off until you turn them on.

= 1.0.0 =
* First release.

== Upgrade Notice ==

= 1.0.2 =
A new look for the plugin's screens in wp-admin.

= 1.0.1 =
Maps are now off until you turn them on, under Events → Settings → Maps.

= 1.0.0 =
First release.
