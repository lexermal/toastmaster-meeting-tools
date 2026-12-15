<?php
/**
 * Speakers in order of experience, least experienced first: highest Pathways level, then speeches done
 * in that path, ties by sign-up time. WordPress only decides the order; the club manager carries it out
 * on easy-Speak (reorder_speeches), moving each evaluator with their speaker, and reports who moved.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Speech order.
 */
class TMMT_Speech_Order {

	const SIGNUPS = 'tmmt_speech_signups';  // meeting id => tm_id => first seen.
	const ASKED   = 'tmmt_speech_reorders'; // meeting id => order, at, failed.
	const RETRY   = 6 * HOUR_IN_SECONDS;

	/**
	 * Hooks.
	 */
	public static function init() {
		// After TMMT_Speeches::schedule_queue(), so its bookings count as pending.
		add_action( 'tmmt_tick', array( __CLASS__, 'run' ), 20 );
		add_action( 'tmmt_request_reported', array( __CLASS__, 'reported' ) );
	}

	/**
	 * How experienced a member is, from the speeches they have given.
	 *
	 * @param string $tm_id Member.
	 * @return int[] Level (6 = a path finished, 0 = no speech) and speeches in that path.
	 */
	public static function experience( $tm_id ) {
		$today    = current_time( 'Y-m-d' );
		$speeches = array();
		foreach ( TMMT_Member_Data::items( $tm_id ) as $i ) {
			// A booked speech has not been given yet.
			if ( 'speech' === $i['category'] && '' !== $i['project'] && ( $i['date'] < $today || $i['completed'] ) ) {
				$speeches[] = array(
					'path'    => $i['path'],
					'project' => $i['project'],
					'date'    => $i['date'],
				);
			}
		}
		$best  = array( 0, 0 );
		$paths = array_unique( array_filter( array_map( static fn( $s ) => TMMT_Pathways::path_id( $s['path'] ), $speeches ) ) );
		foreach ( $paths as $path_id ) {
			$p = TMMT_Path_Progress::calculate( $path_id, $speeches );
			if ( $p && $p['speeches'] ) {
				$best = max( $best, array( $p['current_level'] ?? 6, $p['speeches'] ) );
			}
		}
		return $best;
	}

	/**
	 * Notes when each speaker was first seen and forgets those who left. Runs with the switch off too, so
	 * sign-up times are known when it is turned on.
	 *
	 * @param array[] $meetings Upcoming meetings.
	 * @return array meeting id => tm_id => time.
	 */
	private static function signups( $meetings ) {
		$old = (array) get_option( self::SIGNUPS, array() );
		$new = array();
		foreach ( $meetings as $m ) {
			$held = array_filter( array_column( TMMT_Speeches::speakers( $m['id'] ), 'tm_id' ) );
			// The request time of a booking is the closest there is to when they signed up.
			$seen = (array) ( $old[ $m['id'] ] ?? array() );
			foreach ( array_merge( TMMT_Speeches::pending( $m['es_meeting_id'] ), $held ) as $tm_id ) {
				$seen += array( $tm_id => time() );
			}
			$new[ $m['id'] ] = array_intersect_key( $seen, array_flip( array_merge( $held, TMMT_Speeches::pending( $m['es_meeting_id'] ) ) ) );
		}
		if ( $new !== $old ) {
			update_option( self::SIGNUPS, $new, false );
		}
		return $new;
	}

	/**
	 * The speakers' order by experience.
	 *
	 * @param array[] $speakers From TMMT_Speeches::speakers().
	 * @param array   $since    tm_id => sign-up time.
	 * @return string[] tm_ids.
	 */
	public static function desired( $speakers, $since ) {
		$rank = array();
		foreach ( $speakers as $s ) {
			$rank[ $s['tm_id'] ] = array_merge( self::experience( $s['tm_id'] ), array( (int) ( $since[ $s['tm_id'] ] ?? time() ), $s['slot'] ) );
		}
		uasort( $rank, static fn( $a, $b ) => $a <=> $b );
		return array_map( 'strval', array_keys( $rank ) );
	}

	/**
	 * Asks the bridge to reorder the meetings that need it.
	 */
	public static function run() {
		$meetings = TMMT_Speeches::upcoming();
		$signups  = self::signups( $meetings );
		if ( ! TMMT_Speeches::on( 'order' ) ) {
			return;
		}
		$asked = (array) get_option( self::ASKED, array() );
		$keep  = array_intersect_key( $asked, array_flip( array_column( $meetings, 'id' ) ) );
		foreach ( $meetings as $m ) {
			if ( $m['start'] <= time() ) {
				continue;
			}
			$speakers = TMMT_Speeches::speakers( $m['id'] );
			$current  = array_column( $speakers, 'tm_id' );
			// Someone unknown (a guest) can't be ranked, and one person twice can't be told apart.
			if ( count( $current ) < 2 || in_array( '', $current, true ) || count( array_unique( $current ) ) < count( $current ) ) {
				continue;
			}
			// Bookings still under way: order once they have landed, so the group gets one message.
			if ( TMMT_Speeches::pending( $m['es_meeting_id'] ) || self::open( $m['es_meeting_id'] ) ) {
				continue;
			}
			$order = self::desired( $speakers, (array) ( $signups[ $m['id'] ] ?? array() ) );
			$last  = $keep[ $m['id'] ] ?? null;
			// The same order is asked for once: an officer's later manual change is left alone.
			if ( $order === $current || ( $last && $last['order'] === $order && ( empty( $last['failed'] ) || time() - $last['at'] < self::RETRY ) ) ) {
				continue;
			}
			TMMT_Requests::create(
				'reorder_speeches',
				'',
				array(
					'es_meeting_id' => $m['es_meeting_id'],
					'meeting_id'    => $m['id'],
					'order'         => $order,
					'expires'       => $m['start'],
				)
			);
			$keep[ $m['id'] ] = array(
				'order' => $order,
				'at'    => time(),
			);
		}
		if ( $keep !== $asked ) {
			update_option( self::ASKED, $keep, false );
		}
	}

	/**
	 * Whether a reorder of this meeting is waiting for the bridge.
	 *
	 * @param string $es_meeting_id easy-Speak meeting.
	 * @return bool
	 */
	private static function open( $es_meeting_id ) {
		global $wpdb;
		$table = tmmt_table( 'requests' );
		$like  = '%' . $wpdb->esc_like( '"es_meeting_id":' . wp_json_encode( (string) $es_meeting_id ) ) . '%';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $table WHERE status = 'open' AND type = 'reorder_speeches' AND payload LIKE %s", $like ) );
	}

	/**
	 * The bridge reported a reorder: one message to the group names who moved.
	 *
	 * @param array $req Request.
	 */
	public static function reported( $req ) {
		global $wpdb;
		if ( 'reorder_speeches' !== $req['type'] ) {
			return;
		}
		$meeting_id = (int) ( $req['payload']['meeting_id'] ?? 0 );
		if ( 'done' !== $req['status'] ) {
			$asked = (array) get_option( self::ASKED, array() );
			if ( isset( $asked[ $meeting_id ] ) ) {
				$asked[ $meeting_id ]['failed'] = true;
				update_option( self::ASKED, $asked, false );
			}
			return;
		}
		$meeting = TMMT_Meetings::get( $meeting_id, false );
		$moved   = (array) ( $req['result']['moved'] ?? array() );
		if ( ! $meeting || ! $moved || ! TMMT_WA::get( 'group' ) ) {
			return;
		}
		$table = tmmt_table( 'members' );
		usort( $moved, static fn( $a, $b ) => (int) $a['slot'] <=> (int) $b['slot'] );
		$lines = array();
		foreach ( $moved as $mv ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
			$member = $wpdb->get_row( $wpdb->prepare( "SELECT name, wa_id FROM $table WHERE tm_id = %s", (string) $mv['tm_id'] ), ARRAY_A );
			if ( ! $member ) {
				continue;
			}
			$who = '' !== (string) $member['wa_id'] ? TMMT_WA::mention( $member['wa_id'], $member['name'] ) : strtok( $member['name'], ' ' );
			/* translators: 1: person, 2: speaker number. */
			$lines[] = sprintf( __( '%1$s is now speaker %2$d', 'tm-meeting-tools' ), $who, (int) $mv['slot'] );
		}
		if ( ! $lines ) {
			return;
		}
		TMMT_WA_Queue::add(
			array(
				'kind'       => 'reorder',
				'meeting_id' => $meeting_id,
				'dedupe_key' => 'reorder:' . (int) $req['id'],
				/* translators: 1: date, 2: who is where. */
				'body'       => sprintf( __( '🔀 New speech order on %1$s: %2$s. Evaluators move with their speaker.', 'tm-meeting-tools' ), wp_date( 'j M', tmmt_meeting_start( $meeting ) ), implode( ', ', $lines ) ),
				'closes_at'  => tmmt_meeting_start( $meeting ),
			)
		);
	}
}
