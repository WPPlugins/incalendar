<?php
/**
 * A CSV file of events to import items: reads the text (any delimiter, a BOM,
 * Excel's Windows-1252), guesses which column holds what from its header, and
 * turns each row into an InCalendar_Import_Item. Pure: it takes text and returns
 * arrays, it never touches the database, the network or a file.
 *
 * A CSV row never repeats: its recurrence stays the default rule.
 *
 * @package InCalendar
 */

defined( 'ABSPATH' ) || exit;

class InCalendar_Csv_Parser {

	/**
	 * The most rows a file is read for, and the most columns of a row. A file may be
	 * written by someone else: whatever it holds, reading it ends.
	 */
	const MAX_ROWS    = 20000;
	const MAX_COLUMNS = 200;

	/**
	 * The delimiters a file may use, in the order a tie is settled.
	 */
	const DELIMITERS = array( ',', ';', "\t", '|' );

	/**
	 * The fields that carry a date, read when settling whether the file writes the day first.
	 */
	const DATE_FIELDS = array( 'start_date', 'end_date', 'start', 'end' );

	/**
	 * Windows-1252's bytes 0x80 to 0x9F as Unicode code points; every other byte
	 * over 0x7F is the code point of the same number (Latin-1).
	 */
	const CP1252 = array(
		0x80 => 0x20AC,
		0x82 => 0x201A,
		0x83 => 0x0192,
		0x84 => 0x201E,
		0x85 => 0x2026,
		0x86 => 0x2020,
		0x87 => 0x2021,
		0x88 => 0x02C6,
		0x89 => 0x2030,
		0x8A => 0x0160,
		0x8B => 0x2039,
		0x8C => 0x0152,
		0x8E => 0x017D,
		0x91 => 0x2018,
		0x92 => 0x2019,
		0x93 => 0x201C,
		0x94 => 0x201D,
		0x95 => 0x2022,
		0x96 => 0x2013,
		0x97 => 0x2014,
		0x98 => 0x02DC,
		0x99 => 0x2122,
		0x9A => 0x0161,
		0x9B => 0x203A,
		0x9C => 0x0153,
		0x9E => 0x017E,
		0x9F => 0x0178,
	);

	/**
	 * The headers each field answers to, normalized as key() leaves them: lower
	 * case, no accents, no spaces or punctuation. A header that starts with
	 * "event" or ends with "del evento" is also tried without it, so "Event Cost"
	 * finds "cost" and "Fecha de inicio del evento" finds "fechadeinicio".
	 */
	const ALIASES = array(
		'title'             => array( 'title', 'name', 'event', 'eventname', 'eventtitle', 'headline', 'summary', 'subject', 'titulo', 'nombre', 'evento', 'asunto' ),
		'description'       => array( 'description', 'content', 'details', 'body', 'descripcion', 'contenido', 'detalles' ),
		'excerpt'           => array( 'excerpt', 'shortdescription', 'extracto', 'resumen', 'descripcioncorta' ),
		'start_date'        => array( 'startdate', 'date', 'datestart', 'begindate', 'fechadeinicio', 'fechainicio', 'fechadecomienzo', 'fecha', 'dia' ),
		'start_time'        => array( 'starttime', 'time', 'timestart', 'begintime', 'horadeinicio', 'horainicio', 'horadecomienzo', 'hora' ),
		'end_date'          => array( 'enddate', 'dateend', 'finishdate', 'fechadefin', 'fechafin', 'fechadefinalizacion', 'fechadetermino', 'fechafinal' ),
		'end_time'          => array( 'endtime', 'timeend', 'finishtime', 'horadefin', 'horafin', 'horadefinalizacion', 'horadetermino', 'horafinal' ),
		'start'             => array( 'start', 'starts', 'begin', 'startdatetime', 'from', 'inicio', 'comienzo', 'desde' ),
		'end'               => array( 'end', 'ends', 'finish', 'enddatetime', 'until', 'to', 'fin', 'final', 'hasta' ),
		'all_day'           => array( 'allday', 'alldayevent', 'todoeldia', 'diacompleto', 'eventodetodoeldia' ),
		'timezone'          => array( 'timezone', 'tz', 'zone', 'zonahoraria', 'husohorario' ),
		'cost'              => array( 'cost', 'price', 'fee', 'costo', 'coste', 'precio', 'valor', 'entrada' ),
		'url'               => array( 'website', 'url', 'link', 'web', 'sitioweb', 'enlace', 'paginaweb' ),
		'status'            => array( 'status', 'estado', 'estadodelevento' ),
		'featured'          => array( 'featured', 'destacado', 'destacada' ),
		'categories'        => array( 'category', 'categories', 'categoria', 'categorias' ),
		'tags'              => array( 'tags', 'tag', 'keywords', 'etiquetas', 'etiqueta' ),
		'image'             => array( 'featuredimage', 'image', 'imageurl', 'photo', 'picture', 'imagen', 'imagendestacada', 'foto' ),
		'uid'               => array( 'uid', 'id', 'eventid', 'externalid', 'identificador' ),
		'slug'              => array( 'slug' ),
		'post_status'       => array( 'poststatus', 'publishstatus', 'visibility', 'estadodepublicacion', 'publicacion' ),
		'online_url'        => array( 'onlineurl', 'joinurl', 'meetingurl', 'livestream', 'livestreamurl', 'virtualurl', 'onlinelink', 'enlaceonline', 'enlacedeacceso', 'enlacevirtual', 'transmision' ),
		'venue_name'        => array( 'venuename', 'venue', 'location', 'place', 'lugar', 'sede', 'recinto', 'nombredellugar', 'ubicacion' ),
		'venue_address'     => array( 'venueaddress', 'address', 'street', 'streetaddress', 'direccion', 'domicilio', 'calle' ),
		'venue_city'        => array( 'venuecity', 'city', 'town', 'ciudad', 'localidad' ),
		'venue_state'       => array( 'venuestate', 'venuestateprovince', 'venueprovince', 'state', 'province', 'stateprovince', 'region', 'provincia' ),
		'venue_zip'         => array( 'venuezip', 'venuepostalcode', 'zip', 'zipcode', 'postalcode', 'postcode', 'codigopostal', 'cp' ),
		'venue_country'     => array( 'venuecountry', 'country', 'pais' ),
		'venue_phone'       => array( 'venuephone', 'phone', 'telephone', 'telefono', 'telefonodellugar' ),
		'venue_website'     => array( 'venuewebsite', 'venueurl', 'webdellugar', 'sitiowebdellugar' ),
		'venue_lat'         => array( 'venuelatitude', 'venuelat', 'latitude', 'lat', 'latitud' ),
		'venue_lng'         => array( 'venuelongitude', 'venuelng', 'venuelon', 'longitude', 'lng', 'lon', 'long', 'longitud' ),
		'organizer_name'    => array( 'organizername', 'organizer', 'organizers', 'organiser', 'host', 'organizador', 'organizadores', 'organiza', 'nombredelorganizador' ),
		'organizer_phone'   => array( 'organizerphone', 'telefonodelorganizador' ),
		'organizer_email'   => array( 'organizeremail', 'email', 'mail', 'contactemail', 'correo', 'correoelectronico', 'emaildelorganizador' ),
		'organizer_website' => array( 'organizerwebsite', 'organizerurl', 'webdelorganizador', 'sitiowebdelorganizador' ),
	);

	/**
	 * Month names in English and Spanish, full and short, without accents or dots.
	 */
	const MONTHS = array(
		'january'    => 1,
		'jan'        => 1,
		'enero'      => 1,
		'ene'        => 1,
		'february'   => 2,
		'feb'        => 2,
		'febrero'    => 2,
		'march'      => 3,
		'mar'        => 3,
		'marzo'      => 3,
		'april'      => 4,
		'apr'        => 4,
		'abril'      => 4,
		'abr'        => 4,
		'may'        => 5,
		'mayo'       => 5,
		'june'       => 6,
		'jun'        => 6,
		'junio'      => 6,
		'july'       => 7,
		'jul'        => 7,
		'julio'      => 7,
		'august'     => 8,
		'aug'        => 8,
		'agosto'     => 8,
		'ago'        => 8,
		'september'  => 9,
		'sep'        => 9,
		'sept'       => 9,
		'septiembre' => 9,
		'setiembre'  => 9,
		'set'        => 9,
		'october'    => 10,
		'oct'        => 10,
		'octubre'    => 10,
		'november'   => 11,
		'nov'        => 11,
		'noviembre'  => 11,
		'december'   => 12,
		'dec'        => 12,
		'diciembre'  => 12,
		'dic'        => 12,
	);

	/**
	 * Splits CSV text into its header and its rows.
	 *
	 * Strips a UTF-8 BOM, reads the text as Windows-1252 when it is not valid
	 * UTF-8 (what Excel saves in Western locales), takes the delimiter the first
	 * line uses most (`,` `;` tab or `|`, outside quotes), and honours quoted
	 * fields with delimiters, doubled quotes and line breaks inside. Cells are
	 * trimmed; rows with every cell empty are left out.
	 *
	 * @param string $csv The file's text.
	 * @return array 'headers' => string[], 'rows' => string[][], 'delimiter' => string.
	 */
	public static function read( $csv ) {
		$csv = (string) $csv;
		if ( 0 === strpos( $csv, "\xEF\xBB\xBF" ) ) {
			$csv = substr( $csv, 3 );
		}
		if ( ! self::is_utf8( $csv ) ) {
			$csv = self::from_cp1252( $csv );
		}

		$delimiter = self::delimiter( $csv );
		$records   = array();
		foreach ( self::records( $csv, $delimiter ) as $record ) {
			$record = array_map( 'trim', $record );
			if ( '' !== implode( '', $record ) ) {
				$records[] = $record;
			}
		}

		$headers   = $records ? array_shift( $records ) : array();
		$truncated = count( $records ) > self::MAX_ROWS;

		return array(
			'headers'   => $headers,
			'rows'      => $truncated ? array_slice( $records, 0, self::MAX_ROWS ) : $records,
			'delimiter' => $delimiter,
			'truncated' => $truncated,
		);
	}

	/**
	 * The fields a column can map to, key to label, in the order a mapping
	 * screen offers them. '' (no field) is not among them.
	 *
	 * @return array
	 */
	public static function fields() {
		return array(
			'title'             => __( 'Title', 'incalendar' ),
			'description'       => __( 'Description', 'incalendar' ),
			'excerpt'           => __( 'Excerpt', 'incalendar' ),
			'start_date'        => __( 'Start date', 'incalendar' ),
			'start_time'        => __( 'Start time', 'incalendar' ),
			'end_date'          => __( 'End date', 'incalendar' ),
			'end_time'          => __( 'End time', 'incalendar' ),
			'start'             => __( 'Start (date and time)', 'incalendar' ),
			'end'               => __( 'End (date and time)', 'incalendar' ),
			'all_day'           => __( 'All day', 'incalendar' ),
			'timezone'          => __( 'Timezone', 'incalendar' ),
			'cost'              => __( 'Cost', 'incalendar' ),
			'url'               => __( 'Event website', 'incalendar' ),
			'status'            => __( 'Status (canceled, postponed)', 'incalendar' ),
			'featured'          => __( 'Featured', 'incalendar' ),
			'categories'        => __( 'Categories', 'incalendar' ),
			'tags'              => __( 'Tags', 'incalendar' ),
			'image'             => __( 'Image address', 'incalendar' ),
			'uid'               => __( 'Unique ID', 'incalendar' ),
			'slug'              => __( 'Slug', 'incalendar' ),
			'post_status'       => __( 'Post status (publish, draft)', 'incalendar' ),
			'online_url'        => __( 'Online join link', 'incalendar' ),
			'venue_name'        => __( 'Venue name', 'incalendar' ),
			'venue_address'     => __( 'Venue address', 'incalendar' ),
			'venue_city'        => __( 'Venue city', 'incalendar' ),
			'venue_state'       => __( 'Venue state or province', 'incalendar' ),
			'venue_zip'         => __( 'Venue postal code', 'incalendar' ),
			'venue_country'     => __( 'Venue country', 'incalendar' ),
			'venue_phone'       => __( 'Venue phone', 'incalendar' ),
			'venue_website'     => __( 'Venue website', 'incalendar' ),
			'venue_lat'         => __( 'Venue latitude', 'incalendar' ),
			'venue_lng'         => __( 'Venue longitude', 'incalendar' ),
			'organizer_name'    => __( 'Organizer name', 'incalendar' ),
			'organizer_phone'   => __( 'Organizer phone', 'incalendar' ),
			'organizer_email'   => __( 'Organizer email', 'incalendar' ),
			'organizer_website' => __( 'Organizer website', 'incalendar' ),
		);
	}

	/**
	 * The field each column most likely holds, by its header, ignoring case,
	 * spaces, underscores, punctuation and accents. A field goes to the first
	 * column that answers to it; a column nothing answers to gets ''.
	 *
	 * @param array $headers The header row, as read() gives it.
	 * @return array Column index (0-based, every column) => field key or ''.
	 */
	public static function guess_map( array $headers ) {
		$lookup = array();
		foreach ( self::ALIASES as $field => $aliases ) {
			foreach ( $aliases as $alias ) {
				if ( ! isset( $lookup[ $alias ] ) ) {
					$lookup[ $alias ] = $field;
				}
			}
		}

		$map   = array();
		$taken = array();
		foreach ( array_values( $headers ) as $index => $header ) {
			$map[ $index ] = '';
			$key           = self::key( $header );
			$tries         = array( $key );
			if ( 0 === strpos( $key, 'event' ) && strlen( $key ) > 5 ) {
				$tries[] = substr( $key, 5 );
			}
			if ( strlen( $key ) > 9 && 'delevento' === substr( $key, -9 ) ) {
				$tries[] = substr( $key, 0, -9 );
			}
			foreach ( $tries as $try ) {
				if ( isset( $lookup[ $try ] ) && ! isset( $taken[ $lookup[ $try ] ] ) ) {
					$map[ $index ]             = $lookup[ $try ];
					$taken[ $lookup[ $try ] ] = true;
					break;
				}
			}
		}
		return $map;
	}

	/**
	 * Items from CSV text, one per row.
	 *
	 * Dates may be ISO (with a time, a T, a Z or an offset), m/d/Y, d/m/Y (with
	 * `/`, `-` or `.`), "December 25, 2026" or "25 de diciembre de 2026"; a
	 * slashed date is read day first when its first number is over 12, or when
	 * the file has such a date and none with the second number over 12, or, with
	 * no evidence either way, when the file is `;`-delimited (Excel in the
	 * locales that write the day first). Times are 24h or am/pm. A row whose
	 * start has no time is all-day, unless an all-day column says otherwise.
	 * A timezone column, or an offset in the date, converts to site time.
	 *
	 * A row without a title or a start, or with the same uid as an earlier row,
	 * is not an item but an error line naming its row (the header is row 1).
	 *
	 * @param string $csv The file's text.
	 * @param array  $map Column index => field key, as guess_map() gives it. Empty: the guessed map.
	 *                    Columns it leaves out map to nothing; unknown fields are ignored.
	 * @return array 'items' => normalized items, 'errors' => string[], 'meta' => array(
	 *               'map' => the map used (every column), 'headers' => string[], 'rows' => int,
	 *               'delimiter' => string, 'day_first' => bool ).
	 */
	public static function parse( $csv, array $map = array() ) {
		$read    = self::read( $csv );
		$headers = $read['headers'];
		$map     = $map ? self::clean_map( $map, count( $headers ) ) : self::guess_map( $headers );

		$columns = array();
		foreach ( $map as $index => $field ) {
			if ( '' !== $field ) {
				$columns[ $field ][] = $index;
			}
		}

		$day_first = self::day_first( $read['rows'], $columns, $read['delimiter'] );
		$items     = array();
		$errors    = array();
		$seen      = array();

		if ( ! empty( $read['truncated'] ) ) {
			$errors[] = sprintf(
				/* translators: %s: the most rows a file is read for */
				__( 'The file has more than %s rows; the rest were not read.', 'incalendar' ),
				number_format_i18n( self::MAX_ROWS )
			);
		}
		if ( ! $headers ) {
			$errors[] = __( 'The file is empty.', 'incalendar' );
		} elseif ( ! $read['rows'] ) {
			$errors[] = __( 'The file has a header row and no events under it.', 'incalendar' );
		}

		foreach ( $read['rows'] as $position => $row ) {
			$number = $position + 2;
			$result = self::row_item( $row, $columns, $day_first );
			if ( is_string( $result ) ) {
				/* translators: 1: the row's number in the file, the header being row 1. 2: what is wrong with it. */
				$errors[] = sprintf( __( 'Row %1$d: %2$s', 'incalendar' ), $number, $result );
				continue;
			}
			$item = InCalendar_Import_Item::normalize( $result );
			if ( ! InCalendar_Import_Item::valid( $item ) ) {
				/* translators: %d: the row's number in the file, the header being row 1. */
				$errors[] = sprintf( __( 'Row %d: not an event inCalendar can import', 'incalendar' ), $number );
				continue;
			}
			if ( isset( $seen[ $item['uid'] ] ) ) {
				/* translators: 1: the row's number in the file. 2: the number of the earlier row it repeats. */
				$errors[] = sprintf( __( 'Row %1$d: the same event as row %2$d; only the first is imported', 'incalendar' ), $number, $seen[ $item['uid'] ] );
				continue;
			}
			$seen[ $item['uid'] ] = $number;
			$items[]              = $item;
		}

		return array(
			'items'  => $items,
			'errors' => $errors,
			'meta'   => array(
				'map'       => $map,
				'headers'   => $headers,
				'rows'      => count( $read['rows'] ),
				'delimiter' => $read['delimiter'],
				'day_first' => $day_first,
			),
		);
	}

	/**
	 * One row as an item (not yet normalized), or what is wrong with it.
	 *
	 * @param array $row       The row's cells.
	 * @param array $columns   Field => the column indexes mapped to it.
	 * @param bool  $day_first Whether an ambiguous slashed date is read day first.
	 * @return array|string
	 */
	protected static function row_item( array $row, array $columns, $day_first ) {
		$cell  = function ( $field ) use ( $row, $columns ) {
			return self::cell( $row, $columns, $field );
		};
		$title = $cell( 'title' );
		if ( '' === $title ) {
			return __( 'no title', 'incalendar' );
		}

		$raw_start = '' !== $cell( 'start_date' ) ? $cell( 'start_date' ) : $cell( 'start' );
		if ( '' === $raw_start ) {
			return __( 'no start date', 'incalendar' );
		}
		list( $start_date, $start_time, $start_zone ) = self::split( $raw_start, $day_first );
		if ( '' === $start_date ) {
			/* translators: %s: the start date as the file writes it. */
			return sprintf( __( 'the start date "%s" is not a date', 'incalendar' ), $raw_start );
		}
		$notes = array();
		if ( '' !== $cell( 'start_time' ) ) {
			$time = self::time( $cell( 'start_time' ) );
			if ( '' !== $time ) {
				$start_time = $time;
			} else {
				/* translators: %s: the start time as the file writes it. */
				$notes[] = sprintf( __( 'The start time "%s" could not be read.', 'incalendar' ), $cell( 'start_time' ) );
			}
		}

		$all_day = '' !== $cell( 'all_day' ) ? self::truthy( $cell( 'all_day' ) ) : '' === $start_time;

		$raw_end = '' !== $cell( 'end_date' ) ? $cell( 'end_date' ) : $cell( 'end' );
		list( $end_date, $end_time, $end_zone ) = '' === $raw_end ? array( '', '', '' ) : self::split( $raw_end, $day_first );
		if ( '' !== $raw_end && '' === $end_date ) {
			/* translators: %s: the end date as the file writes it. */
			$notes[] = sprintf( __( 'The end date "%s" could not be read; the event ends on the day it starts.', 'incalendar' ), $raw_end );
		}
		if ( '' !== $cell( 'end_time' ) ) {
			$time = self::time( $cell( 'end_time' ) );
			if ( '' !== $time ) {
				$end_time = $time;
			}
		}
		if ( '' === $end_date ) {
			$end_date = $start_date;
			// Ends on the same day at an hour before it starts: past midnight (22:00 to 02:00).
			if ( '' !== $end_time && '' !== $start_time && $end_time < $start_time ) {
				$end_date = gmdate( 'Y-m-d', strtotime( $start_date . ' 12:00:00 UTC +1 day' ) );
			}
		}

		$zone_cell = $cell( 'timezone' );
		$zone      = '' !== $zone_cell ? self::zone( $zone_cell ) : $start_zone;
		if ( null === $zone ) {
			/* translators: %s: the timezone as the file writes it. */
			$notes[] = sprintf( __( 'The timezone "%s" is not one inCalendar knows; the times were read as the site\'s.', 'incalendar' ), $zone_cell );
			$zone    = '';
		}

		if ( $all_day ) {
			$start = $start_date . ' 00:00:00';
			$end   = $end_date . ' 23:59:59';
		} else {
			$start = $start_date . ' ' . ( '' !== $start_time ? $start_time : '00:00:00' );
			$end   = '' !== $end_time ? $end_date . ' ' . $end_time : ( $end_date === $start_date ? $start : $end_date . ' ' . substr( $start, 11 ) );
			if ( '' !== $zone ) {
				$end   = InCalendar_Import_Item::to_site_time( $end, '' !== $zone_cell || '' === $end_zone ? $zone : $end_zone );
				$start = InCalendar_Import_Item::to_site_time( $start, $zone );
			}
		}
		if ( $end < $start ) {
			/* translators: 1: the end as the file gives it. 2: the start. */
			$notes[] = sprintf( __( 'The end (%1$s) was before the start (%2$s); the event ends when it starts.', 'incalendar' ), $end, $start );
			$end     = $all_day ? substr( $start, 0, 10 ) . ' 23:59:59' : $start;
		}

		$join_url = self::address( $cell( 'online_url' ) );
		$venue    = array(
			'name'    => $cell( 'venue_name' ),
			'address' => $cell( 'venue_address' ),
			'city'    => $cell( 'venue_city' ),
			'state'   => $cell( 'venue_state' ),
			'zip'     => $cell( 'venue_zip' ),
			'country' => $cell( 'venue_country' ),
			'phone'   => $cell( 'venue_phone' ),
			'website' => self::address( $cell( 'venue_website' ) ),
			'lat'     => self::coordinate( $cell( 'venue_lat' ) ),
			'lng'     => self::coordinate( $cell( 'venue_lng' ) ),
		);
		// A venue known only by its address is named by it, as a venue needs a name.
		if ( '' === $venue['name'] && '' !== $venue['address'] ) {
			$venue['name'] = $venue['address'];
		}
		$attendance = 'in_person';
		if ( '' !== $join_url ) {
			$attendance = '' === $venue['name'] ? 'online' : 'mixed';
		}

		$uid = $cell( 'uid' );
		return array(
			'uid'         => '' !== $uid ? $uid : sha1( $title . '|' . $start ),
			'title'       => $title,
			'description' => $cell( 'description' ),
			'excerpt'     => $cell( 'excerpt' ),
			'slug'        => $cell( 'slug' ),
			'start'       => $start,
			'end'         => $end,
			'all_day'     => $all_day,
			'timezone'    => $all_day ? '' : $zone,
			'notes'       => $notes,
			'status'      => self::status( $cell( 'status' ) ),
			'featured'    => self::truthy( $cell( 'featured' ) ),
			'cost'        => $cell( 'cost' ),
			'url'         => self::address( $cell( 'url' ) ),
			'attendance'  => $attendance,
			'join_url'    => $join_url,
			'venue'       => $venue,
			'organizer'   => array(
				'name'    => $cell( 'organizer_name' ),
				'phone'   => $cell( 'organizer_phone' ),
				'email'   => $cell( 'organizer_email' ),
				'website' => self::address( $cell( 'organizer_website' ) ),
			),
			'categories'  => self::names( $cell( 'categories' ) ),
			'tags'        => self::names( $cell( 'tags' ) ),
			'image'       => self::address( $cell( 'image' ) ),
			'post_status' => self::post_status( $cell( 'post_status' ) ),
		);
	}

	/**
	 * The first non-empty cell among the columns mapped to a field, or ''.
	 * A row shorter than the header has '' in the cells it lacks.
	 *
	 * @param array  $row     The row's cells.
	 * @param array  $columns Field => column indexes.
	 * @param string $field   The field.
	 * @return string
	 */
	protected static function cell( array $row, array $columns, $field ) {
		if ( empty( $columns[ $field ] ) ) {
			return '';
		}
		foreach ( $columns[ $field ] as $index ) {
			if ( isset( $row[ $index ] ) && '' !== $row[ $index ] ) {
				return $row[ $index ];
			}
		}
		return '';
	}

	/**
	 * A map as the caller gave it, with an entry for every column: indexes past
	 * the header and unknown fields are dropped, missing columns map to ''.
	 *
	 * @param array $map   Column index => field key.
	 * @param int   $count How many columns the header has.
	 * @return array
	 */
	protected static function clean_map( array $map, $count ) {
		$fields = self::fields();
		$clean  = array();
		for ( $index = 0; $index < $count; $index++ ) {
			$field           = isset( $map[ $index ] ) && is_scalar( $map[ $index ] ) ? (string) $map[ $index ] : '';
			$clean[ $index ] = isset( $fields[ $field ] ) ? $field : '';
		}
		return $clean;
	}

	/**
	 * Whether the file writes ambiguous slashed dates day first: yes when one of
	 * its dates only fits day first and none only fits month first; no for the
	 * reverse; with no evidence, yes for a `;`-delimited file and no otherwise.
	 *
	 * @param array  $rows      The rows.
	 * @param array  $columns   Field => column indexes.
	 * @param string $delimiter The file's delimiter.
	 * @return bool
	 */
	protected static function day_first( array $rows, array $columns, $delimiter ) {
		$day = false;
		$mon = false;
		foreach ( self::DATE_FIELDS as $field ) {
			foreach ( isset( $columns[ $field ] ) ? $columns[ $field ] : array() as $index ) {
				foreach ( $rows as $row ) {
					if ( isset( $row[ $index ] ) && preg_match( '/^(\d{1,2})[\/.\-](\d{1,2})[\/.\-]\d{2,4}\b/', $row[ $index ], $m ) ) {
						$day = $day || ( (int) $m[1] > 12 && (int) $m[2] <= 12 );
						$mon = $mon || ( (int) $m[2] > 12 && (int) $m[1] <= 12 );
					}
				}
			}
		}
		if ( $day !== $mon ) {
			return $day;
		}
		return ! $day && ';' === $delimiter;
	}

	/**
	 * A date, with or without a time and an offset, as its parts.
	 *
	 * @param string $value     What the cell holds.
	 * @param bool   $day_first Whether an ambiguous slashed date is read day first.
	 * @return array 'Y-m-d' or '', 'H:i:s' or '', a zone ('UTC', '+02:00') or ''.
	 */
	protected static function split( $value, $day_first ) {
		$value = trim( (string) $value );
		$zone  = '';
		$time  = '';
		if ( preg_match( '/^(.*?\d)(?:[T\s]+|,\s*)(\d{1,2}(?::\d{2}){1,2}(?:\.\d+)?\s*(?:[ap]\.?\s?m\.?)?|\d{1,2}\s*[ap]\.?\s?m\.?)\s*(Z|[+-]\d{2}:?\d{2})?$/i', $value, $m ) ) {
			$time  = self::time( $m[2] );
			$value = $m[1];
			if ( isset( $m[3] ) && '' !== $m[3] ) {
				$zone = 'z' === strtolower( $m[3] ) ? 'UTC' : substr( $m[3], 0, 3 ) . ':' . substr( str_replace( ':', '', $m[3] ), 3, 2 );
			}
		}
		return array( self::date( $value, $day_first ), $time, $zone );
	}

	/**
	 * A date as 'Y-m-d', or '' when it is none.
	 *
	 * @param string $value     The date without a time.
	 * @param bool   $day_first Whether an ambiguous slashed date is read day first.
	 * @return string
	 */
	protected static function date( $value, $day_first ) {
		$value = trim( (string) $value );
		$y     = 0;
		$mon   = 0;
		$d     = 0;
		if ( preg_match( '/^(\d{4})[\-\/.](\d{1,2})[\-\/.](\d{1,2})$/', $value, $m ) ) {
			list( , $y, $mon, $d ) = $m;
		} elseif ( preg_match( '/^(\d{1,2})[\/.\-](\d{1,2})[\/.\-](\d{2}|\d{4})$/', $value, $m ) ) {
			$first  = (int) $m[1];
			$second = (int) $m[2];
			$dmy    = $first > 12 || ( $second <= 12 && $day_first );
			$d      = $dmy ? $first : $second;
			$mon    = $dmy ? $second : $first;
			$y      = $m[3];
		} else {
			// Month names: "December 25, 2026", "Thu, Dec 25 2026", "25 de diciembre de 2026", "25-Dec-2026".
			$text = trim( preg_replace( '/[\s,.\-\/]+/', ' ', str_replace( ' de ', ' ', ' ' . self::fold( $value ) . ' ' ) ) );
			$months = self::MONTHS;
			// A leading word that is no month is the weekday ("Thu", "jueves").
			if ( preg_match( '/^([a-z]+) /', $text, $m ) && ! isset( $months[ $m[1] ] ) ) {
				$text = substr( $text, strlen( $m[0] ) );
			}
			if ( preg_match( '/^([a-z]+) (\d{1,2})(?:st|nd|rd|th)? (\d{4})$/', $text, $m ) && isset( $months[ $m[1] ] ) ) {
				list( $mon, $d, $y ) = array( $months[ $m[1] ], $m[2], $m[3] );
			} elseif ( preg_match( '/^(\d{1,2})(?:st|nd|rd|th)? ([a-z]+) (\d{4})$/', $text, $m ) && isset( $months[ $m[2] ] ) ) {
				list( $d, $mon, $y ) = array( $m[1], $months[ $m[2] ], $m[3] );
			}
		}
		$y = (int) $y;
		if ( $y > 0 && $y < 100 ) {
			$y += 2000;
		}
		if ( ! $y || ! checkdate( (int) $mon, (int) $d, $y ) ) {
			return '';
		}
		return sprintf( '%04d-%02d-%02d', $y, (int) $mon, (int) $d );
	}

	/**
	 * A time as 'H:i:s', or '' when it is none. Reads 19:00, 19:00:00, 19.30,
	 * 19h30, 7pm, 7:30 PM and 7:30 p.m.
	 *
	 * @param string $value What the cell holds.
	 * @return string
	 */
	protected static function time( $value ) {
		$value = strtolower( trim( (string) $value ) );
		if ( ! preg_match( '/^(\d{1,2})(?:[:.h](\d{2})(?::(\d{2})(?:\.\d+)?)?)?\s*(?:([ap])\.?\s?m\.?)?$/', $value, $m ) ) {
			return '';
		}
		$hour   = (int) $m[1];
		$minute = isset( $m[2] ) && '' !== $m[2] ? (int) $m[2] : 0;
		$second = isset( $m[3] ) && '' !== $m[3] ? (int) $m[3] : 0;
		$half   = isset( $m[4] ) ? $m[4] : '';
		// A bare number is an hour only with am or pm: "7" alone is no time.
		if ( '' === $half && ( ! isset( $m[2] ) || '' === $m[2] ) ) {
			return '';
		}
		if ( '' !== $half ) {
			if ( $hour < 1 || $hour > 12 ) {
				return '';
			}
			$hour = ( 12 === $hour ? 0 : $hour ) + ( 'p' === $half ? 12 : 0 );
		}
		if ( $hour > 23 || $minute > 59 || $second > 59 ) {
			return '';
		}
		return sprintf( '%02d:%02d:%02d', $hour, $minute, $second );
	}

	/**
	 * A timezone cell as a name DateTimeZone accepts ('America/Chicago', 'UTC',
	 * '-05:00'), '' for an empty cell, or null for one it does not know.
	 * Reads "UTC-5", "GMT+05:30" and "UTC" too.
	 *
	 * @param string $value What the cell holds.
	 * @return string|null
	 */
	protected static function zone( $value ) {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return '';
		}
		if ( preg_match( '/^(?:utc|gmt)?\s*([+-])(\d{1,2})(?::?(\d{2}))?$/i', $value, $m ) ) {
			return sprintf( '%s%02d:%02d', $m[1], (int) $m[2], isset( $m[3] ) ? (int) $m[3] : 0 );
		}
		if ( preg_match( '/^(?:utc|gmt|z)$/i', $value ) ) {
			return 'UTC';
		}
		try {
			new DateTimeZone( $value );
		} catch ( Exception $e ) {
			return null;
		}
		return $value;
	}

	/**
	 * Whether a cell says yes: 1, yes, true, y, si, sí, x, or Spanish Excel's VERDADERO.
	 *
	 * @param string $value What the cell holds.
	 * @return bool
	 */
	protected static function truthy( $value ) {
		return in_array( self::fold( trim( (string) $value ) ), array( '1', 'yes', 'true', 'y', 'si', 'x', 'verdadero' ), true );
	}

	/**
	 * An event status from a cell: 'canceled', 'postponed' or 'scheduled'.
	 *
	 * @param string $value What the cell holds.
	 * @return string
	 */
	protected static function status( $value ) {
		$value = self::key( $value );
		if ( in_array( $value, array( 'canceled', 'cancelled', 'cancelado', 'cancelada', 'suspendido', 'suspendida' ), true ) ) {
			return 'canceled';
		}
		if ( in_array( $value, array( 'postponed', 'pospuesto', 'pospuesta', 'aplazado', 'aplazada', 'postergado', 'postergada' ), true ) ) {
			return 'postponed';
		}
		return 'scheduled';
	}

	/**
	 * A post status from a cell: 'publish', 'draft', or '' to leave it to the import.
	 *
	 * @param string $value What the cell holds.
	 * @return string
	 */
	protected static function post_status( $value ) {
		$value = self::key( $value );
		if ( in_array( $value, array( 'publish', 'published', 'public', 'publicado', 'publicada', 'publico' ), true ) ) {
			return 'publish';
		}
		if ( in_array( $value, array( 'draft', 'borrador' ), true ) ) {
			return 'draft';
		}
		return '';
	}

	/**
	 * Category or tag names from a cell, split on `,` `;` and `|`.
	 *
	 * @param string $value What the cell holds.
	 * @return string[]
	 */
	protected static function names( $value ) {
		return array_values( array_filter( array_map( 'trim', preg_split( '/[,;|]/', (string) $value ) ), 'strlen' ) );
	}

	/**
	 * An http(s) address, or ''.
	 *
	 * @param string $value What the cell holds.
	 * @return string
	 */
	protected static function address( $value ) {
		$value = trim( (string) $value );
		return preg_match( '#^https?://[^\s]+$#i', $value ) ? $value : '';
	}

	/**
	 * A coordinate as a decimal with a dot (Excel in Spanish writes "-34,6037"), or ''.
	 *
	 * @param string $value What the cell holds.
	 * @return string
	 */
	protected static function coordinate( $value ) {
		$value = str_replace( ',', '.', trim( (string) $value ) );
		return is_numeric( $value ) ? $value : '';
	}

	/**
	 * A header or a word as the aliases are written: lower case, no accents,
	 * only letters and digits.
	 *
	 * @param string $value The text.
	 * @return string
	 */
	protected static function key( $value ) {
		return preg_replace( '/[^a-z0-9]/', '', self::fold( (string) $value ) );
	}

	/**
	 * Text in lower case without the accents of Spanish, Portuguese, French and German.
	 *
	 * @param string $value UTF-8 text.
	 * @return string
	 */
	protected static function fold( $value ) {
		static $accents = null;
		if ( null === $accents ) {
			$accents = array();
			$plain   = array(
				'a' => 'áàâäãåÁÀÂÄÃÅ',
				'e' => 'éèêëÉÈÊË',
				'i' => 'íìîïÍÌÎÏ',
				'o' => 'óòôöõÓÒÔÖÕ',
				'u' => 'úùûüÚÙÛÜ',
				'n' => 'ñÑ',
				'c' => 'çÇ',
			);
			foreach ( $plain as $letter => $marked ) {
				foreach ( preg_split( '//u', $marked, -1, PREG_SPLIT_NO_EMPTY ) as $character ) {
					$accents[ $character ] = $letter;
				}
			}
		}
		return strtolower( strtr( (string) $value, $accents ) );
	}

	/**
	 * Whether text is valid UTF-8.
	 *
	 * @param string $text The text.
	 * @return bool
	 */
	protected static function is_utf8( $text ) {
		return '' === $text || 1 === preg_match( '//u', $text );
	}

	/**
	 * Windows-1252 text as UTF-8, without mbstring or iconv, which a host may lack.
	 *
	 * @param string $text Windows-1252 text.
	 * @return string
	 */
	protected static function from_cp1252( $text ) {
		return preg_replace_callback(
			'/[\x80-\xFF]/',
			function ( $m ) {
				$table = self::CP1252;
				$byte  = ord( $m[0] );
				$point = isset( $table[ $byte ] ) ? $table[ $byte ] : $byte;
				if ( $point < 0x800 ) {
					return chr( 0xC0 | ( $point >> 6 ) ) . chr( 0x80 | ( $point & 0x3F ) );
				}
				return chr( 0xE0 | ( $point >> 12 ) ) . chr( 0x80 | ( ( $point >> 6 ) & 0x3F ) ) . chr( 0x80 | ( $point & 0x3F ) );
			},
			$text
		);
	}

	/**
	 * The delimiter the first line uses most, outside quotes; `,` when it uses none.
	 *
	 * @param string $csv The text.
	 * @return string
	 */
	protected static function delimiter( $csv ) {
		$counts = array_fill_keys( self::DELIMITERS, 0 );
		$quoted = false;
		$length = strlen( $csv );
		for ( $i = 0; $i < $length; $i++ ) {
			$char = $csv[ $i ];
			if ( '"' === $char ) {
				$quoted = ! $quoted;
			} elseif ( ! $quoted && ( "\n" === $char || "\r" === $char ) ) {
				break;
			} elseif ( ! $quoted && isset( $counts[ $char ] ) ) {
				++$counts[ $char ];
			}
		}
		$best = ',';
		foreach ( $counts as $delimiter => $count ) {
			if ( $count > $counts[ $best ] ) {
				$best = $delimiter;
			}
		}
		return $best;
	}

	/**
	 * The records of CSV text, as RFC 4180 writes them: a quote opens a field
	 * only at its start, a doubled quote inside is one quote, and a quoted field
	 * may hold delimiters and line breaks. Lines end in CRLF, LF or CR. Written by
	 * hand rather than with str_getcsv(), which splits no records and whose
	 * backslash escape changed meaning across PHP versions.
	 *
	 * @param string $csv       The text.
	 * @param string $delimiter The delimiter.
	 * @return array[]
	 */
	protected static function records( $csv, $delimiter ) {
		$records = array();
		$record  = array();
		$field   = '';
		$length  = strlen( $csv );
		$stops   = $delimiter . "\"\r\n";
		$i       = 0;
		$started = false;

		while ( $i < $length ) {
			$run = strcspn( $csv, $stops, $i );
			if ( $run > 0 ) {
				$field  .= substr( $csv, $i, $run );
				$i      += $run;
				$started = true;
				continue;
			}
			$char = $csv[ $i ];
			if ( '"' === $char && '' === trim( $field ) ) {
				// A quoted field: read to its closing quote, a doubled quote being one.
				$field = '';
				++$i;
				while ( $i < $length ) {
					$quote = strpos( $csv, '"', $i );
					if ( false === $quote ) {
						$field .= substr( $csv, $i );
						$i      = $length;
						break;
					}
					$field .= substr( $csv, $i, $quote - $i );
					$i      = $quote + 1;
					if ( $i < $length && '"' === $csv[ $i ] ) {
						$field .= '"';
						++$i;
						continue;
					}
					break;
				}
				$started = true;
			} elseif ( $char === $delimiter ) {
				// No more cells than MAX_COLUMNS: the ones past it are dropped.
				if ( count( $record ) < self::MAX_COLUMNS ) {
					$record[] = $field;
				}
				$field    = '';
				$started  = true;
				++$i;
			} elseif ( "\r" === $char || "\n" === $char ) {
				if ( count( $record ) < self::MAX_COLUMNS ) {
					$record[] = $field;
				}
				$records[] = $record;
				$record    = array();
				$field     = '';
				$started   = false;
				$i        += ( "\r" === $char && $i + 1 < $length && "\n" === $csv[ $i + 1 ] ) ? 2 : 1;
				// The header and MAX_ROWS rows, and one more that says there were more: the rest is not read.
				if ( count( $records ) > self::MAX_ROWS + 1 ) {
					return $records;
				}
			} else {
				// A quote in the middle of an unquoted field is just a character.
				$field  .= $char;
				$started = true;
				++$i;
			}
		}
		if ( $started || $record ) {
			if ( count( $record ) < self::MAX_COLUMNS ) {
				$record[] = $field;
			}
			$records[] = $record;
		}
		return $records;
	}
}
