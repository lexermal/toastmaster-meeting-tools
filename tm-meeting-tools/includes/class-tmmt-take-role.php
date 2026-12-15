<?php
/**
 * "Yes, take this role" (plan section 9): the recap's next-step button carries a short single-use code
 * bound to one member, one meeting and one role slot, valid until the meeting starts. The link opens
 * ?tmmt_take=CODE (TMMT_Take_Role_Page). The page checks the synced meeting first; if the slot is still
 * open the member confirms and a take_role request goes to the club manager, which books it in easy-Speak.
 *
 * A speech slot's button books the next meeting with room (TMMT_Speeches), which may be a later day.
 *
 * Codes live in the option tmmt_take_codes: code => tm_id, meeting_id, es_meeting_id, es_role_item_id,
 * slot, role, date, expires (timestamp), request (request code once used), used_at.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Take-role codes and their state.
 */
class TMMT_Take_Role {

	const OPTION      = 'tmmt_take_codes';
	const CODE_LENGTH = 16;

	/**
	 * Stored codes.
	 *
	 * @return array<string,array>
	 */
	private static function codes() {
		$codes = get_option( self::OPTION, array() );
		return is_array( $codes ) ? $codes : array();
	}

	/**
	 * Saves the codes, dropping the ones whose meeting started more than a day ago.
	 *
	 * @param array $codes Codes.
	 */
	private static function store( $codes ) {
		$cutoff = time() - DAY_IN_SECONDS;
		$codes  = array_filter( $codes, static fn( $c ) => (int) $c['expires'] > $cutoff );
		update_option( self::OPTION, $codes, false );
	}

	/**
	 * A new code for one member and one open slot (from TMMT_Recommend: meeting_id, es_meeting_id, date,
	 * role, es_role_item_id, slot).
	 *
	 * @param string $tm_id Member.
	 * @param array  $slot  Slot.
	 * @return string|WP_Error Code.
	 */
	public static function create( $tm_id, $slot ) {
		$meeting = TMMT_Meetings::get( (int) $slot['meeting_id'], false );
		if ( ! $meeting || empty( $slot['es_meeting_id'] ) || empty( $slot['es_role_item_id'] ) ) {
			return new WP_Error( 'tmmt_invalid', __( 'This slot can\'t be booked from here.', 'tm-meeting-tools' ) );
		}
		$expires = tmmt_meeting_start( $meeting );
		if ( $expires <= time() ) {
			return new WP_Error( 'tmmt_expired', __( 'The meeting has already started.', 'tm-meeting-tools' ) );
		}
		$code           = wp_generate_password( self::CODE_LENGTH, false );
		$codes          = self::codes();
		$codes[ $code ] = array(
			'tm_id'           => (string) $tm_id,
			'meeting_id'      => (int) $slot['meeting_id'],
			'es_meeting_id'   => (string) $slot['es_meeting_id'],
			'es_role_item_id' => (string) $slot['es_role_item_id'],
			'slot'            => (int) $slot['slot'],
			'role'            => (string) $slot['role'],
			'date'            => (string) $meeting['date'],
			'expires'         => $expires,
			'request'         => '',
			'used_at'         => null,
		);
		self::store( $codes );
		return $code;
	}

	/**
	 * The link for a code.
	 *
	 * @param string $code Code.
	 * @return string
	 */
	public static function url( $code ) {
		return add_query_arg( 'tmmt_take', rawurlencode( $code ), home_url( '/' ) );
	}

	/**
	 * Data of a code, or null.
	 *
	 * @param string $code Code.
	 * @return array|null
	 */
	public static function get( $code ) {
		$codes = self::codes();
		$code  = (string) $code;
		return '' !== $code && isset( $codes[ $code ] ) ? $codes[ $code ] : null;
	}

	/**
	 * The easy-Speak sign-up page of a meeting.
	 *
	 * @param string $es_meeting_id easy-Speak meeting ID.
	 * @return string
	 */
	public static function easy_speak_url( $es_meeting_id ) {
		return 'https://tmclub.eu/view_meeting.php?t=' . rawurlencode( (string) $es_meeting_id );
	}

	/**
	 * Who holds the slot in the synced meeting now.
	 *
	 * @param array $c Code data.
	 * @return array{tm_id:string,name:string}|null Null when the slot is open (or no longer on the agenda).
	 */
	public static function holder( $c ) {
		foreach ( TMMT_Meetings::items( (int) $c['meeting_id'] ) as $i ) {
			if ( $i['es_role_item_id'] === $c['es_role_item_id'] && (int) $i['slot'] === (int) $c['slot'] && ( '' !== $i['tm_id'] || '' !== $i['person_name'] ) ) {
				return array(
					'tm_id' => $i['tm_id'],
					'name'  => $i['person_name'],
				);
			}
		}
		return null;
	}

	/**
	 * Where a code stands, as one state the page shows:
	 * invalid | expired | mine (already holds it) | taken | no_flag | open (confirm) | pending | assigned | failed.
	 *
	 * @param string $code Code.
	 * @return array state, code data (c), request (or null).
	 */
	public static function state( $code ) {
		$c = self::get( $code );
		if ( ! $c ) {
			return array( 'state' => 'invalid', 'c' => null, 'request' => null );
		}
		$out = array( 'c' => $c, 'request' => null );
		// Booked on a later day than asked (a speech): that is the day to show.
		$c        = (array) ( $c['booked'] ?? array() ) + $c;
		$out['c'] = $c;
		if ( '' !== $c['request'] ) {
			$req            = TMMT_Requests::get( 'code', $c['request'] );
			$out['request'] = $req;
			if ( ! $req || 'open' === $req['status'] ) {
				return array( 'state' => $req ? 'pending' : 'failed' ) + $out;
			}
			$status = isset( $req['result']['status'] ) ? (string) $req['result']['status'] : '';
			if ( 'done' === $req['status'] && in_array( $status, array( 'assigned', 'taken' ), true ) ) {
				return array( 'state' => $status ) + $out;
			}
			return array( 'state' => 'failed' ) + $out;
		}
		if ( (int) $c['expires'] <= time() ) {
			return array( 'state' => 'expired' ) + $out;
		}
		// A speech goes to the next meeting with room, so someone else in this slot doesn't matter.
		$speech = TMMT_Speeches::is_speech_slot( (int) $c['meeting_id'], $c['es_role_item_id'] );
		$holder = $speech ? null : self::holder( $c );
		if ( $speech ) {
			$from   = TMMT_Meetings::get( (int) $c['meeting_id'], false );
			$target = $from ? TMMT_Speeches::target( $c['tm_id'], $from ) : null;
			if ( ! $target ) {
				return array( 'state' => 'taken' ) + $out;
			}
			$m                  = $target['meeting'];
			$out['meeting']     = $m;
			$out['c']           = array(
				'meeting_id'    => $m['id'],
				'es_meeting_id' => $m['es_meeting_id'],
				'date'          => $m['date'],
			) + $c;
			if ( $target['held'] ) {
				return array( 'state' => $target['pending'] ? 'pending' : 'mine' ) + $out;
			}
		}
		if ( $holder ) {
			return array( 'state' => $holder['tm_id'] === $c['tm_id'] ? 'mine' : 'taken' ) + $out;
		}
		if ( ! tmmt_member_has_flag( $c['tm_id'], 'take_role' ) ) {
			return array( 'state' => 'no_flag' ) + $out;
		}
		return array( 'state' => 'open' ) + $out;
	}

	/**
	 * Where this member's latest sign-up for a slot stands, from whichever link or button made it.
	 *
	 * @param string $tm_id Member.
	 * @param array  $slot  es_meeting_id, es_role_item_id, slot.
	 * @return string '' when never asked, else pending|assigned|taken|failed.
	 */
	public static function requested( $tm_id, $slot ) {
		foreach ( array_reverse( self::codes(), true ) as $code => $c ) {
			if ( $c['tm_id'] === (string) $tm_id && '' !== $c['request'] && $c['es_meeting_id'] === (string) $slot['es_meeting_id'] && $c['es_role_item_id'] === (string) $slot['es_role_item_id'] && (int) $c['slot'] === (int) $slot['slot'] ) {
				return self::state( (string) $code )['state'];
			}
		}
		return '';
	}

	/**
	 * Books the slot: one take_role request per code, ever (single use). A second call changes nothing.
	 *
	 * @param string $code Code.
	 * @return array The state after it.
	 */
	public static function confirm( $code ) {
		$now = self::state( $code );
		if ( 'open' !== $now['state'] ) {
			return $now;
		}
		$c   = $now['c'];
		$speech = isset( $now['meeting'] );
		$req    = TMMT_Requests::create(
			'take_role',
			$c['tm_id'],
			$speech ? TMMT_Speeches::payload( $c['tm_id'], $now['meeting'] ) : array(
				'es_meeting_id'   => $c['es_meeting_id'],
				'es_role_item_id' => $c['es_role_item_id'],
				'slot'            => (int) $c['slot'],
				'role'            => $c['role'],
			)
		);
		if ( is_wp_error( $req ) ) {
			return array( 'state' => 'no_flag' ) + $now;
		}
		// Read again right before writing: two taps at once must not open two requests.
		$codes = self::codes();
		if ( '' === $codes[ $code ]['request'] ) {
			$codes[ $code ]['request'] = $req['code'];
			$codes[ $code ]['used_at'] = current_time( 'mysql' );
			// Kept apart: requested() finds the code by the slot the button was for.
			if ( $speech ) {
				$codes[ $code ]['booked'] = array_intersect_key( $c, array_flip( array( 'meeting_id', 'es_meeting_id', 'date' ) ) );
			}
			self::store( $codes );
		}
		return self::state( $code );
	}
}
