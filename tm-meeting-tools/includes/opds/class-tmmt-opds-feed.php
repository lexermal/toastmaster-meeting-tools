<?php
/**
 * OPDS 1.2 acquisition feed (Atom) of a meeting's report books.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Feed renderer.
 */
class TMMT_OPDS_Feed {

	/**
	 * Feed XML.
	 *
	 * @param array|null $meeting Meeting, or null when there is none (an empty feed, still valid).
	 * @param array[]    $books   entry, book, version, url.
	 * @param string     $self    This feed's URL.
	 * @return string
	 */
	public static function render( $meeting, $books, $self ) {
		$x       = array( 'TMMT_OPDS_Epub', 'x' );
		$type    = 'application/atom+xml;profile=opds-catalog;kind=acquisition';
		$updated = $books ? max( wp_list_pluck( $books, 'version' ) ) : '';
		$title   = $meeting
			/* translators: %s: meeting date. */
			? sprintf( __( 'Reports – %s', 'tm-meeting-tools' ), date_i18n( 'j M Y', strtotime( $meeting['date'] ) ) ) . ( '' !== $meeting['theme'] ? ' – ' . $meeting['theme'] : '' )
			: __( 'Reports – no meeting yet', 'tm-meeting-tools' );
		$xml  = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
		$xml .= '<feed xmlns="http://www.w3.org/2005/Atom" xmlns:dc="http://purl.org/dc/terms/" xmlns:opds="http://opds-spec.org/2010/catalog">';
		$xml .= '<id>urn:tmmt:meeting:' . ( $meeting ? (int) $meeting['id'] : 0 ) . '</id>';
		$xml .= '<title>' . $x( $title ) . '</title>';
		$xml .= '<updated>' . self::atom_time( $updated ) . '</updated>';
		$xml .= '<author><name>' . $x( get_bloginfo( 'name' ) ) . '</name></author>';
		$xml .= '<link rel="self" href="' . $x( $self ) . '" type="' . $type . '"/>';
		$xml .= '<link rel="start" href="' . $x( TMMT_OPDS::url( '/opds' ) ) . '" type="' . $type . '"/>';
		foreach ( $books as $b ) {
			$xml .= '<entry>';
			$xml .= '<id>urn:tmmt:' . (int) $meeting['id'] . ':' . (int) $b['entry']['item']['id'] . ':v' . $x( $b['version'] ) . '</id>';
			$xml .= '<title>' . $x( $b['book']['title'] ) . '</title>';
			$xml .= '<author><name>' . $x( $b['book']['author'] ) . '</name></author>';
			$xml .= '<updated>' . self::atom_time( $b['version'] ) . '</updated>';
			$xml .= '<dc:language>' . $x( $b['book']['language'] ) . '</dc:language>';
			$xml .= '<link rel="http://opds-spec.org/acquisition" href="' . $x( $b['url'] ) . '" type="application/epub+zip"/>';
			$xml .= '</entry>';
		}
		return $xml . "</feed>\n";
	}

	/**
	 * YYYYMMDDHHMMSS (site time) => RFC 3339, now when empty.
	 *
	 * @param string $version Version.
	 * @return string
	 */
	private static function atom_time( $version ) {
		$d = $version ? DateTimeImmutable::createFromFormat( 'YmdHis', $version, wp_timezone() ) : false;
		return $d ? $d->format( DATE_RFC3339 ) : gmdate( DATE_RFC3339 );
	}
}
