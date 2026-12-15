<?php
/**
 * Where a speech goes: the next meeting with room. Used by the WhatsApp "Speaker" vote, the recap's
 * "take this role" button and the speech requests members made in easy-Speak (the club manager sends
 * that list with its sync). Booking itself is a take_role request, as for every role.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Speech scheduling.
 */
class TMMT_Speeches {

	const OPTION = 'tmmt_speeches';      // Switches: order, queue. Both on unless an officer switches them off.
	const QUEUE  = 'tmmt_speech_queue';  // synced (time), speeches.
	const BOOKED = 'tmmt_speech_booked'; // speech id => at, full (meeting ids), done.
	const MAX_SPEECHES = 4;
	/** An older copy of the request list is not acted on: requests may have been withdrawn. */
	const QUEUE_MAX_AGE = DAY_IN_SECONDS;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'tmmt_tick', array( __CLASS__, 'schedule_queue' ) );
		add_action( 'tmmt_request_reported', array( __CLASS__, 'reported' ) );
	}

	/**
	 * Whether a switch is on.
	 *
	 * @param string $key order|queue.
	 * @return bool
	 */
	public static function on( $key ) {
		return (bool) ( ( (array) get_option( self::OPTION, array() ) )[ $key ] ?? true );
	}

	/**
	 * Synced meetings that have not started, soonest first.
	 *
	 * @param array|null $from Leave out meetings before this one.
	 * @return array[] Meetings (TMMT_Meetings::format) with start and open_speech_slots.
	 */
	public static function upcoming( $from = null ) {
		global $wpdb;
		$table = tmmt_table( 'meetings' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE es_meeting_id IS NOT NULL AND source = 'live' AND status = 'planned' AND meeting_date >= %s ORDER BY meeting_date, start_time LIMIT 12", current_time( 'Y-m-d' ) ), ARRAY_A );
		$first = $from ? tmmt_meeting_start( $from ) : 0;
		$out   = array();
		foreach ( (array) $rows as $row ) {
			$m = TMMT_Meetings::format( $row ) + array(
				'start'             => 0,
				'open_speech_slots' => (int) $row['open_speech_slots'],
			);
			$m['start'] = tmmt_meeting_start( $m );
			if ( $m['start'] > time() && $m['start'] >= $first ) {
				$out[] = $m;
			}
		}
		return $out;
	}

	/**
	 * The filled speech slots of a meeting.
	 *
	 * @param int $meeting_id Meeting.
	 * @return array[] slot, item, tm_id, name; in slot order.
	 */
	public static function speakers( $meeting_id ) {
		$out = array();
		foreach ( TMMT_Meetings::items( $meeting_id ) as $i ) {
			if ( 'speech' === $i['category'] && ( '' !== $i['tm_id'] || '' !== $i['person_name'] ) ) {
				$out[ $i['es_role_item_id'] . ':' . $i['slot'] . ':' . $i['tm_id'] ] = array(
					'slot'  => $i['slot'],
					'item'  => $i['es_role_item_id'],
					'tm_id' => $i['tm_id'],
					'name'  => $i['person_name'],
				);
			}
		}
		$out = array_values( $out );
		usort( $out, static fn( $a, $b ) => $a['slot'] <=> $b['slot'] );
		return $out;
	}

	/**
	 * Members whose speaker booking for a meeting is still under way.
	 *
	 * @param string $es_meeting_id easy-Speak meeting.
	 * @return string[] tm_ids.
	 */
	public static function pending( $es_meeting_id ) {
		global $wpdb;
		$table = tmmt_table( 'requests' );
		$out   = array();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		foreach ( (array) $wpdb->get_results( "SELECT tm_id, payload FROM $table WHERE status = 'open' AND type = 'take_role'", ARRAY_A ) as $r ) {
			$p = (array) json_decode( (string) $r['payload'], true );
			// Past its meeting start the bridge books nothing any more.
			if ( 'speaker' === ( $p['any'] ?? '' ) && (string) ( $p['es_meeting_id'] ?? '' ) === (string) $es_meeting_id && ( empty( $p['expires'] ) || (int) $p['expires'] > time() ) ) {
				$out[] = (string) $r['tm_id'];
			}
		}
		return $out;
	}

	/**
	 * The meeting a member's speech goes to: the first from $from on with fewer than MAX_SPEECHES and a
	 * free slot. A meeting they already speak at on the way there wins: nobody gets a second slot.
	 *
	 * @param string     $tm_id      Member.
	 * @param array|null $from       First meeting to look at, null = the next one.
	 * @param int[]      $full       Meetings easy-Speak already called full.
	 * @param int        $not_before Skip meetings starting earlier.
	 * @return array|null meeting, held (bool), pending (bool, not confirmed yet).
	 */
	public static function target( $tm_id, $from = null, $full = array(), $not_before = 0 ) {
		foreach ( self::upcoming( $from ) as $m ) {
			$speakers = self::speakers( $m['id'] );
			$pending  = self::pending( $m['es_meeting_id'] );
			if ( in_array( (string) $tm_id, array_column( $speakers, 'tm_id' ), true ) ) {
				return array( 'meeting' => $m, 'held' => true, 'pending' => false );
			}
			if ( in_array( (string) $tm_id, $pending, true ) ) {
				return array( 'meeting' => $m, 'held' => true, 'pending' => true );
			}
			if ( $m['start'] < $not_before || in_array( $m['id'], $full, true ) ) {
				continue;
			}
			if ( count( $speakers ) + count( $pending ) < self::MAX_SPEECHES && $m['open_speech_slots'] - count( $pending ) > 0 ) {
				return array( 'meeting' => $m, 'held' => false, 'pending' => false );
			}
		}
		return null;
	}

	/**
	 * Whether an agenda slot is a speech slot.
	 *
	 * @param int    $meeting_id Meeting.
	 * @param string $item       easy-Speak role item.
	 * @return bool
	 */
	public static function is_speech_slot( $meeting_id, $item ) {
		foreach ( TMMT_Meetings::items( $meeting_id ) as $i ) {
			if ( $i['es_role_item_id'] === (string) $item && 'speech' === $i['category'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * take_role payload of a speech: the club manager picks the free slot. With a speech the member
	 * requested in easy-Speak, that one is put there, so title and project come with it.
	 *
	 * @param string $tm_id   Member.
	 * @param array  $meeting Meeting from target().
	 * @return array
	 */
	public static function payload( $tm_id, $meeting ) {
		$payload = array(
			'es_meeting_id' => $meeting['es_meeting_id'],
			'meeting_id'    => $meeting['id'],
			'any'           => 'speaker',
			'expires'       => tmmt_meeting_start( $meeting ),
		);
		// Also one that was booked before: being in the list again, it waits for a meeting, and the
		// member is asking for one.
		foreach ( self::queue() as $s ) {
			if ( $s['tm_id'] === (string) $tm_id ) {
				$payload['speech_id'] = $s['speech_id'];
				self::mark( $s['speech_id'], array( 'at' => time() ) );
				break;
			}
		}
		return $payload;
	}

	/**
	 * The requested speeches as last synced, oldest request first.
	 *
	 * @return array[]
	 */
	public static function queue() {
		$q = (array) get_option( self::QUEUE, array() );
		return time() - (int) ( $q['synced'] ?? 0 ) < self::QUEUE_MAX_AGE ? (array) $q['speeches'] : array();
	}

	/**
	 * Stores the request list the club manager read from easy-Speak.
	 *
	 * @param array[] $speeches speech_id, tm_id, title, project, path, requested_on, preferences (Y-m-d).
	 * @return int Stored.
	 */
	public static function set_queue( $speeches ) {
		$out = array();
		foreach ( (array) $speeches as $s ) {
			$s = (array) $s;
			$e = array();
			foreach ( array( 'speech_id', 'tm_id', 'title', 'project', 'path', 'requested_on' ) as $key ) {
				$e[ $key ] = tmmt_clean_line( (string) ( $s[ $key ] ?? '' ) );
			}
			$e['preferences'] = array_values( preg_grep( '/^\d{4}-\d{2}-\d{2}$/', array_map( 'strval', (array) ( $s['preferences'] ?? array() ) ) ) );
			if ( '' !== $e['speech_id'] && '' !== $e['tm_id'] ) {
				$out[] = $e;
			}
		}
		usort( $out, static fn( $a, $b ) => array( $a['requested_on'], (int) $a['speech_id'] ) <=> array( $b['requested_on'], (int) $b['speech_id'] ) );
		update_option(
			self::QUEUE,
			array(
				'synced'   => time(),
				'speeches' => $out,
			),
			false
		);
		return count( $out );
	}

	/**
	 * Remembers what was done with a speech request.
	 *
	 * @param string $speech_id Speech.
	 * @param array  $data      at, full, done.
	 */
	private static function mark( $speech_id, $data ) {
		$booked               = (array) get_option( self::BOOKED, array() );
		$booked[ $speech_id ] = $data + (array) ( $booked[ $speech_id ] ?? array() );
		// Kept long: a speech an officer takes off a meeting comes back to the list and must stay off.
		$booked = array_filter( $booked, static fn( $b ) => (int) ( $b['at'] ?? 0 ) > time() - YEAR_IN_SECONDS || ! empty( $b['full'] ) );
		update_option( self::BOOKED, $booked, false );
	}

	/**
	 * Opens bookings for requested speeches (switch "queue"), oldest request first. One upcoming speech
	 * per member, only for members with "Booking roles", never earlier than their first preferred date
	 * and never into a meeting that has started.
	 */
	public static function schedule_queue() {
		global $wpdb;
		if ( ! self::on( 'queue' ) ) {
			return;
		}
		$table  = tmmt_table( 'members' );
		$booked = (array) get_option( self::BOOKED, array() );
		foreach ( self::queue() as $s ) {
			$b = $booked[ $s['speech_id'] ] ?? array();
			// A failed booking is tried again the next day; a finished one never.
			if ( ! empty( $b['done'] ) || (int) ( $b['at'] ?? 0 ) > time() - DAY_IN_SECONDS || ! tmmt_member_has_flag( $s['tm_id'], 'take_role' ) ) {
				continue;
			}
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
			$membership = $wpdb->get_var( $wpdb->prepare( "SELECT membership FROM $table WHERE tm_id = %s", $s['tm_id'] ) );
			if ( null === $membership || in_array( $membership, array( 'inactive', 'departed' ), true ) || self::speaking( $s['tm_id'] ) ) {
				continue;
			}
			$not_before = time();
			if ( $s['preferences'] ) {
				$not_before = max( $not_before, ( new DateTimeImmutable( min( $s['preferences'] ), wp_timezone() ) )->getTimestamp() );
			}
			$target = self::target( $s['tm_id'], null, (array) ( $b['full'] ?? array() ), $not_before );
			if ( ! $target ) {
				continue;
			}
			// "speech_only": without the requested speech there is nothing to book.
			TMMT_Requests::create(
				'take_role',
				$s['tm_id'],
				array( 'speech_id' => $s['speech_id'], 'speech_only' => true, 'queued' => true ) + self::payload( $s['tm_id'], $target['meeting'] )
			);
		}
	}

	/**
	 * Whether a member has a speech coming up, booked or on the way.
	 *
	 * @param string $tm_id Member.
	 * @return bool
	 */
	private static function speaking( $tm_id ) {
		foreach ( self::upcoming() as $m ) {
			if ( in_array( (string) $tm_id, array_merge( array_column( self::speakers( $m['id'] ), 'tm_id' ), self::pending( $m['es_meeting_id'] ) ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The bridge reported a booking that carried a requested speech.
	 *
	 * @param array $req Request.
	 */
	public static function reported( $req ) {
		$id = (string) ( $req['payload']['speech_id'] ?? '' );
		if ( 'take_role' !== $req['type'] || '' === $id ) {
			return;
		}
		$status = (string) ( $req['result']['status'] ?? '' );
		if ( 'done' === $req['status'] && 'assigned' === $status && ! empty( $req['result']['speech'] ) ) {
			self::mark( $id, array( 'at' => time(), 'done' => true ) );
		} elseif ( 'taken' === $status ) {
			// That meeting is full after all: the next tick tries the one after.
			$booked = (array) get_option( self::BOOKED, array() );
			$full   = (array) ( $booked[ $id ]['full'] ?? array() );
			$full[] = (int) ( $req['payload']['meeting_id'] ?? 0 );
			self::mark( $id, array( 'at' => 0, 'full' => array_values( array_unique( $full ) ) ) );
		}
	}

	/**
	 * Tells the group when a vote put a speech on another day than the poll's.
	 *
	 * @param string $key     Unique for the vote.
	 * @param string $who     Mention.
	 * @param array  $meeting Meeting booked.
	 */
	public static function announce_date( $key, $who, $meeting ) {
		TMMT_WA_Queue::add(
			array(
				'kind'       => 'speech_date',
				'meeting_id' => $meeting['id'],
				'dedupe_key' => "speech-date:$key:{$meeting['id']}",
				/* translators: 1: person, 2: date. */
				'body'       => sprintf( __( '%1$s your speech is on %2$s.', 'tm-meeting-tools' ), $who, wp_date( 'j M', tmmt_meeting_start( $meeting ) ) ),
				'closes_at'  => tmmt_meeting_start( $meeting ),
			)
		);
	}
}
