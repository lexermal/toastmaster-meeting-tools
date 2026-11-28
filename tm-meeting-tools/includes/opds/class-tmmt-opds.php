<?php
/**
 * OPDS feed of the role holders' reports (Timekeeper, Grammarian, Speech Evaluators, General Evaluator)
 * as EPUBs, for e-ink readers and OPDS apps that can only fetch an OPDS 1.2 catalog with HTTP Basic Auth.
 *
 * Routes (namespace tm/v1):
 *   GET /opds                                       Feed for today's meeting, else the latest past one.
 *   GET /opds/meeting/{id}                          Feed for one meeting.
 *   GET /epub/{meeting_id}/{agenda_item_id}/{file}  The report EPUB, built on request.
 *
 * Self-contained: remove this folder and its require line in tm-meeting-tools.php to take it out.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-tmmt-opds-agenda.php';
require_once __DIR__ . '/class-tmmt-opds-reports.php';
require_once __DIR__ . '/class-tmmt-opds-epub.php';
require_once __DIR__ . '/class-tmmt-opds-feed.php';

/**
 * Routes, Basic Auth and versions.
 */
class TMMT_OPDS {

	const NS           = 'tm/v1';
	const VERSIONS_OPT = 'tmmt_opds_versions';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_filter( 'rest_pre_serve_request', array( __CLASS__, 'serve_raw' ), 10, 4 );
		add_filter( 'application_password_is_api_request', array( __CLASS__, 'skip_app_passwords' ) );
	}

	/**
	 * Registers the routes. Auth is checked in the callbacks, not in permission_callback: a
	 * permission_callback error is sent as JSON without the WWW-Authenticate header, and OPDS apps
	 * only ask for a password when that header is there.
	 */
	public static function routes() {
		register_rest_route(
			self::NS,
			'/opds',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'feed_current' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			self::NS,
			'/opds/meeting/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'feed_meeting' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			self::NS,
			'/epub/(?P<meeting_id>\d+)/(?P<role>\d+)/(?P<filename>[A-Za-z0-9_.-]+\.epub)',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'epub' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Feed for today's meeting, otherwise the latest past one: reports only exist once a meeting has
	 * started, and TMMT_Meetings::current_id() would jump to next week's empty meeting the day after.
	 *
	 * @return WP_REST_Response
	 */
	public static function feed_current() {
		$denied = self::check_auth();
		if ( $denied ) {
			return $denied;
		}
		$next = TMMT_Meetings::list_meetings(
			array(
				'when'  => 'upcoming',
				'limit' => 1,
			)
		);
		if ( $next && current_time( 'Y-m-d' ) === $next[0]['date'] ) {
			$id = $next[0]['id'];
		} else {
			$past = TMMT_Meetings::list_meetings(
				array(
					'when'  => 'past',
					'limit' => 1,
				)
			);
			$id   = $past ? $past[0]['id'] : 0;
		}
		return self::feed_response( $id ? TMMT_Meetings::get( $id ) : null, self::url( '/opds' ) );
	}

	/**
	 * Feed for one meeting.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function feed_meeting( $request ) {
		$denied = self::check_auth();
		if ( $denied ) {
			return $denied;
		}
		$meeting = TMMT_Meetings::get( (int) $request['id'] );
		if ( ! $meeting ) {
			return self::text( 404, __( 'Meeting not found.', 'tm-meeting-tools' ) );
		}
		return self::feed_response( $meeting, self::url( '/opds/meeting/' . $meeting['id'] ) );
	}

	/**
	 * Builds the feed XML.
	 *
	 * @param array|null $meeting Meeting with agenda, or null when there is none.
	 * @param string     $self    URL of this feed.
	 * @return WP_REST_Response
	 */
	private static function feed_response( $meeting, $self ) {
		$books = array();
		if ( $meeting ) {
			$ctx = TMMT_OPDS_Reports::context( $meeting );
			foreach ( TMMT_OPDS_Reports::entries( $ctx ) as $entry ) {
				$book    = TMMT_OPDS_Reports::build( $ctx, $entry );
				$version = self::version( $meeting['id'], $entry['item']['id'], $book );
				$books[] = array(
					'entry'   => $entry,
					'book'    => $book,
					'version' => $version,
					'url'     => self::epub_url( $meeting, $entry, $version ),
				);
			}
		}
		$xml = TMMT_OPDS_Feed::render( $meeting, $books, $self );
		$res = new WP_REST_Response( $xml, 200 );
		$res->header( 'Content-Type', 'application/atom+xml;profile=opds-catalog;kind=acquisition; charset=utf-8' );
		$res->header( 'Cache-Control', 'private, no-cache' );
		return $res;
	}

	/**
	 * The EPUB of one report.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function epub( $request ) {
		$denied = self::check_auth();
		if ( $denied ) {
			return $denied;
		}
		$meeting = TMMT_Meetings::get( (int) $request['meeting_id'] );
		if ( ! $meeting ) {
			return self::text( 404, __( 'Meeting not found.', 'tm-meeting-tools' ) );
		}
		$ctx   = TMMT_OPDS_Reports::context( $meeting );
		$entry = null;
		foreach ( TMMT_OPDS_Reports::entries( $ctx ) as $e ) {
			if ( $e['item']['id'] === (int) $request['role'] ) {
				$entry = $e;
			}
		}
		// Only the four report roles have a book; any other agenda item is not found.
		if ( ! $entry ) {
			return self::text( 404, __( 'No report for this agenda item.', 'tm-meeting-tools' ) );
		}
		$book     = TMMT_OPDS_Reports::build( $ctx, $entry );
		$version  = self::version( $meeting['id'], $entry['item']['id'], $book );
		$filename = self::filename( $meeting, $entry, $version );
		// A link from an older feed: send the reader to the current version instead of failing.
		if ( $filename !== $request['filename'] ) {
			$res = new WP_REST_Response( '', 302 );
			$res->header( 'Location', self::epub_url( $meeting, $entry, $version ) );
			$res->header( 'Cache-Control', 'private, no-cache' );
			return $res;
		}
		$data = TMMT_OPDS_Epub::build( $book, 'urn:tmmt:' . $meeting['id'] . ':' . $entry['item']['id'] . ':v' . $version, self::modified( $meeting['id'], $entry['item']['id'] ) );
		if ( is_wp_error( $data ) ) {
			return self::text( 500, $data->get_error_message() );
		}
		$res = new WP_REST_Response( $data, 200 );
		$res->header( 'Content-Type', 'application/epub+zip' );
		$res->header( 'Content-Length', (string) strlen( $data ) );
		$res->header( 'Content-Disposition', 'attachment; filename="' . $filename . '"' );
		$res->header( 'Cache-Control', 'private, no-cache' );
		$res->header( 'ETag', '"' . $version . '"' );
		$res->header( 'Last-Modified', gmdate( 'D, d M Y H:i:s', self::modified( $meeting['id'], $entry['item']['id'] ) ) . ' GMT' );
		return $res;
	}

	/**
	 * Sends our string bodies as they are (XML, EPUB bytes, plain text errors) instead of JSON.
	 * WP has already sent the response headers at this point, so only the body is echoed.
	 *
	 * @param bool             $served  Already served.
	 * @param WP_HTTP_Response $result  Response.
	 * @param WP_REST_Request  $request Request.
	 * @return bool
	 */
	public static function serve_raw( $served, $result, $request ) {
		if ( $served || ! self::is_our_route( $request->get_route() ) || ! is_string( $result->get_data() ) ) {
			return $served;
		}
		echo $result->get_data(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- XML built escaped / binary EPUB.
		return true;
	}

	/**
	 * WP core treats any Basic Auth header on a REST request as an application password login and
	 * rejects the whole request (401 invalid_username) when the username is not a WP user, before our
	 * callback runs. Role holders are not WP users, so turn that off for our routes.
	 *
	 * @param bool $is_api Whether WP treats the request as an API request.
	 * @return bool
	 */
	public static function skip_app_passwords( $is_api ) {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only matched.
		// Pretty permalinks (/wp-json/tm/v1/...) and plain ones (?rest_route=/tm/v1/...).
		if ( false !== strpos( $uri, '/' . rest_get_url_prefix() . '/' . self::NS . '/' ) || false !== strpos( rawurldecode( $uri ), 'rest_route=/' . self::NS . '/' ) ) {
			return false;
		}
		return $is_api;
	}

	/**
	 * Whether a REST route is one of ours.
	 *
	 * @param string $route Route.
	 * @return bool
	 */
	private static function is_our_route( $route ) {
		return 0 === strpos( $route, '/' . self::NS . '/opds' ) || 0 === strpos( $route, '/' . self::NS . '/epub/' );
	}

	/**
	 * HTTP Basic Auth with the shared tools password (any username): the same password that unlocks
	 * the live reports on the meeting page. Wrong passwords are rate limited like the unlock form.
	 *
	 * @return WP_REST_Response|null Null when allowed.
	 */
	private static function check_auth() {
		$hash = get_option( TMMT_Auth::PASSWORD_OPT, '' );
		$pass = self::basic_password();
		// An empty password is not an attempt: OPDS apps like Librera first probe with empty Basic
		// credentials, and counting those would lock out the whole club (they share the venue's IP).
		if ( $hash && null !== $pass && '' !== $pass ) {
			if ( TMMT_Auth::rate_limited( 'opds', 10, 10 * MINUTE_IN_SECONDS, false ) ) {
				return self::text( 429, __( 'Too many attempts. Please wait a few minutes.', 'tm-meeting-tools' ) );
			}
			if ( wp_check_password( $pass, $hash ) ) {
				return null;
			}
			TMMT_Auth::rate_limited( 'opds', 10, 10 * MINUTE_IN_SECONDS );
		}
		$res = self::text( 401, __( 'The tools password is needed.', 'tm-meeting-tools' ) );
		$res->header( 'WWW-Authenticate', 'Basic realm="TM reports", charset="UTF-8"' );
		return $res;
	}

	/**
	 * The Basic Auth password, or null when none was sent. Apache with CGI/FastCGI drops the
	 * Authorization header unless .htaccess passes it on (SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1),
	 * which then arrives as HTTP_AUTHORIZATION or REDIRECT_HTTP_AUTHORIZATION.
	 *
	 * @return string|null
	 */
	private static function basic_password() {
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput -- password, compared only.
		if ( isset( $_SERVER['PHP_AUTH_PW'] ) ) {
			return (string) wp_unslash( $_SERVER['PHP_AUTH_PW'] );
		}
		foreach ( array( 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION' ) as $key ) {
			if ( ! empty( $_SERVER[ $key ] ) && 0 === stripos( $_SERVER[ $key ], 'basic ' ) ) {
				$pair = base64_decode( substr( $_SERVER[ $key ], 6 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Basic Auth.
				if ( false !== $pair && false !== strpos( $pair, ':' ) ) {
					return substr( $pair, strpos( $pair, ':' ) + 1 );
				}
			}
		}
		// phpcs:enable
		return null;
	}

	/**
	 * Version of a report: the time its content last changed, as YYYYMMDDHHMMSS. The tables have no
	 * reliable "updated" time (filler counts and notes are overwritten in place), so each book's content
	 * is hashed and the time is moved on whenever the hash changes. Per book, so a filler word tap does
	 * not make the Timekeeper's book new.
	 *
	 * @param int   $meeting_id Meeting.
	 * @param int   $item_id    Agenda item of the role.
	 * @param array $book       Built book.
	 * @return string
	 */
	private static function version( $meeting_id, $item_id, $book ) {
		$all  = get_option( self::VERSIONS_OPT, array() );
		$all  = is_array( $all ) ? $all : array();
		$key  = $meeting_id . ':' . $item_id;
		$hash = md5( wp_json_encode( $book ) );
		if ( ! isset( $all[ $key ] ) || $all[ $key ]['h'] !== $hash ) {
			// At least one second later than the old version: two changes within one second must
			// still give a new file name, or the reader keeps the first one.
			$all[ $key ] = array(
				'h' => $hash,
				't' => max( time(), isset( $all[ $key ]['t'] ) ? $all[ $key ]['t'] + 1 : 0 ),
			);
			// Forget books not changed for 90 days, so the option does not grow forever.
			$all = array_filter( $all, static fn( $v ) => $v['t'] > time() - 90 * DAY_IN_SECONDS );
			update_option( self::VERSIONS_OPT, $all, false );
		}
		return wp_date( 'YmdHis', $all[ $key ]['t'] );
	}

	/**
	 * Unix time of the current version.
	 *
	 * @param int $meeting_id Meeting.
	 * @param int $item_id    Agenda item.
	 * @return int
	 */
	private static function modified( $meeting_id, $item_id ) {
		$all = get_option( self::VERSIONS_OPT, array() );
		$key = $meeting_id . ':' . $item_id;
		return isset( $all[ $key ]['t'] ) ? (int) $all[ $key ]['t'] : time();
	}

	/**
	 * File name: {date}_{role}_v{version}.epub. The version in the name makes readers download a new
	 * file instead of keeping the old one.
	 *
	 * @param array  $meeting Meeting.
	 * @param array  $entry   Report entry.
	 * @param string $version Version.
	 * @return string
	 */
	private static function filename( $meeting, $entry, $version ) {
		return $meeting['date'] . '_' . $entry['slug'] . '_v' . $version . '.epub';
	}

	/**
	 * Absolute EPUB URL.
	 *
	 * @param array  $meeting Meeting.
	 * @param array  $entry   Report entry.
	 * @param string $version Version.
	 * @return string
	 */
	private static function epub_url( $meeting, $entry, $version ) {
		return self::url( '/epub/' . $meeting['id'] . '/' . $entry['item']['id'] . '/' . self::filename( $meeting, $entry, $version ) );
	}

	/**
	 * Root-relative URL of one of our routes ("/wp-json/tm/v1/..."). Not absolute: readers reach the
	 * site under different hosts (a phone uses the PC's LAN IP while WordPress thinks it is localhost,
	 * a proxy may rewrite the host), and a relative link resolves against whatever host the feed came from.
	 *
	 * @param string $path Path after the namespace, starting with "/".
	 * @return string
	 */
	public static function url( $path ) {
		return wp_make_link_relative( rest_url( self::NS . $path ) );
	}

	/**
	 * Plain text response (errors).
	 *
	 * @param int    $status HTTP status.
	 * @param string $text   Message.
	 * @return WP_REST_Response
	 */
	private static function text( $status, $text ) {
		$res = new WP_REST_Response( $text . "\n", $status );
		$res->header( 'Content-Type', 'text/plain; charset=utf-8' );
		return $res;
	}
}
