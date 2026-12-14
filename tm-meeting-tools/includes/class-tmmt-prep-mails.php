<?php
/**
 * Meeting preparation e-mails, queued on the tick:
 * - TM_DAYS before: the Toastmaster gets the speakers, members to invite and a checklist;
 * - SPEECH_HOURS before the start: a speaker whose evaluator, speech title or description is missing
 *   gets told, at whatever time of day that is.
 * Once per meeting and member. Signing up later than that sends it right away.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Preparation e-mails.
 */
class TMMT_Prep_Mails {

	const TM_DAYS     = 5;
	const SPEECH_HOURS = 36;
	/** Site hour from which the Toastmaster's goes out, so a new day doesn't mail just after midnight. */
	const FROM_HOUR   = 9;
	const SUGGESTIONS = 3;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'tmmt_tick', array( __CLASS__, 'tick' ) );
	}

	/**
	 * Runs on every tick.
	 */
	public static function tick() {
		if ( (int) current_time( 'G' ) >= self::FROM_HOUR ) {
			self::tm_mails();
		}
		self::speaker_mails();
	}

	/**
	 * Queues the Toastmaster e-mails that are due.
	 *
	 * @return array<string,int|string> dedupe key => queue ID or reason.
	 */
	public static function tm_mails() {
		$out = array();
		foreach ( self::meetings( self::TM_DAYS ) as $meeting ) {
			$agenda = self::agenda( $meeting['id'] );
			foreach ( $agenda as $item ) {
				$key = 'tm_prep:' . $meeting['id'] . ':' . $item['tm_id'];
				if ( 'toastmaster' !== $item['key'] || '' === $item['tm_id'] || isset( $out[ $key ] ) || ! self::due( $item['tm_id'], 'tm_prep', $key ) ) {
					continue;
				}
				$mail        = self::tm_mail( $item, $meeting, $agenda );
				$out[ $key ] = self::queue( $item['tm_id'], 'tm_prep', $mail, $key );
			}
		}
		return $out;
	}

	/**
	 * Queues the "details are missing" e-mails that are due.
	 *
	 * @return array<string,int|string> dedupe key => queue ID or reason.
	 */
	public static function speaker_mails() {
		$out = array();
		// The date query is a day wider than needed; the start time decides.
		foreach ( self::meetings( (int) ceil( self::SPEECH_HOURS / 24 ) + 1 ) as $meeting ) {
			$until = tmmt_meeting_start( TMMT_Meetings::format( $meeting ) ) - time();
			if ( $until <= 0 || $until > self::SPEECH_HOURS * HOUR_IN_SECONDS ) {
				continue;
			}
			$agenda = self::agenda( $meeting['id'] );
			foreach ( self::speakers( $agenda ) as $speaker ) {
				$speaker['has_evaluator'] = '' !== self::evaluator( $speaker, $agenda );
				$key     = 'speech_missing:' . $meeting['id'] . ':' . $speaker['tm_id'];
				$missing = self::missing( $speaker );
				if ( '' === $speaker['tm_id'] || ! $missing || isset( $out[ $key ] ) || ! self::due( $speaker['tm_id'], 'speech_missing', $key ) ) {
					continue;
				}
				$mail        = self::speaker_mail( $speaker, $missing, $meeting, $agenda );
				$out[ $key ] = self::queue( $speaker['tm_id'], 'speech_missing', $mail, $key );
			}
		}
		return $out;
	}

	private static function due( $tm_id, $type, $key ) {
		return ! TMMT_Email_Queue::is_queued( $key ) && TMMT_Email_Queue::allowed( $tm_id, $type );
	}

	private static function queue( $tm_id, $type, $mail, $key ) {
		$id = TMMT_Email_Queue::enqueue( $tm_id, $type, $mail['subject'], $mail['html'], $key );
		return is_wp_error( $id ) ? $id->get_error_message() : $id;
	}

	/**
	 * Synced meetings still to come within the next $days days.
	 *
	 * @param int $days Days.
	 * @return array[] Meeting rows.
	 */
	private static function meetings( $days ) {
		global $wpdb;
		$table = tmmt_table( 'meetings' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE source = 'live' AND es_meeting_id IS NOT NULL AND status = 'planned' AND meeting_date >= %s AND meeting_date <= %s ORDER BY meeting_date", current_time( 'Y-m-d' ), wp_date( 'Y-m-d', time() + $days * DAY_IN_SECONDS ) ), ARRAY_A );
	}

	/**
	 * Agenda lines of a meeting, with the role key.
	 *
	 * @param int $meeting_id Meeting.
	 * @return array[]
	 */
	private static function agenda( $meeting_id ) {
		global $wpdb;
		$i = tmmt_table( 'agenda_items' );
		$r = tmmt_table( 'role_types' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names only.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT i.*, r.name AS role_name, r.category FROM $i i JOIN $r r ON r.id = i.role_type_id WHERE i.meeting_id = %d ORDER BY i.position, i.id", $meeting_id ), ARRAY_A );
		foreach ( $rows as &$row ) {
			$row['key'] = TMMT_Role_Ladder::key_for( $row['role_name'], $row['category'] );
		}
		return $rows;
	}

	private static function speakers( $agenda ) {
		return array_values( array_filter( $agenda, static fn( $i ) => 'speaker' === $i['key'] && '' !== $i['person_name'] ) );
	}

	/**
	 * The speaker's evaluator: the one with the same easy-Speak slot (1st with 1st); with a single speech
	 * and a single evaluator, that one.
	 *
	 * @param array   $speaker Agenda line.
	 * @param array[] $agenda  Agenda.
	 * @return string Name, '' when there is none.
	 */
	private static function evaluator( $speaker, $agenda ) {
		$evals = array_values( array_filter( $agenda, static fn( $i ) => 'evaluator' === $i['key'] && '' !== $i['person_name'] ) );
		foreach ( $evals as $e ) {
			if ( (int) $e['slot'] === (int) $speaker['slot'] ) {
				return $e['person_name'];
			}
		}
		return 1 === count( $evals ) && 1 === count( self::speakers( $agenda ) ) ? $evals[0]['person_name'] : '';
	}

	private static function title( $speaker ) {
		$title = trim( (string) $speaker['speech_title'] );
		return preg_match( '/^(tba|tbd|n\/?a|-+|\?+)?$/i', $title ) ? '' : $title;
	}

	private static function missing( $speaker ) {
		$out = array();
		if ( '' === self::title( $speaker ) ) {
			$out['title'] = __( 'the speech title', 'tm-meeting-tools' );
		}
		if ( '' === trim( (string) $speaker['speech_description'] ) ) {
			$out['description'] = __( 'the speech description ("Introduction" on easy-Speak)', 'tm-meeting-tools' );
		}
		if ( empty( $speaker['has_evaluator'] ) ) {
			$out['evaluator'] = __( 'an evaluator', 'tm-meeting-tools' );
		}
		return $out;
	}

	private static function member( $tm_id ) {
		$found = wp_list_filter( TMMT_Members::all(), array( 'tm_id' => $tm_id ) );
		return $found ? reset( $found ) : null;
	}

	private static function first_name( $tm_id, $fallback ) {
		$member = self::member( $tm_id );
		$name   = $member ? $member['name'] : $fallback;
		return (string) strtok( trim( $name ), ' ' );
	}

	/**
	 * Builds the Toastmaster e-mail.
	 *
	 * @param array   $item    The Toastmaster's agenda line.
	 * @param array   $meeting Meeting row.
	 * @param array[] $agenda  Agenda.
	 * @return array{subject:string,html:string}
	 */
	public static function tm_mail( $item, $meeting, $agenda ) {
		$speakers = self::speakers( $agenda );
		$lines    = array();
		foreach ( $speakers as $s ) {
			$title = self::title( $s );
			$eval  = self::evaluator( $s, $agenda );
			/* translators: %s: evaluator's name. */
			$with    = '' !== $eval ? sprintf( __( 'evaluator: %s', 'tm-meeting-tools' ), $eval ) : __( 'no evaluator yet', 'tm-meeting-tools' );
			$lines[] = '<strong>' . esc_html( $s['person_name'] ) . '</strong>: ' . esc_html( '' !== $title ? '"' . $title . '"' : __( 'title not set yet', 'tm-meeting-tools' ) ) . ' (' . esc_html( $with ) . ')';
		}
		$open = (int) $meeting['open_speech_slots'];
		if ( $open ) {
			/* translators: %d: number of slots. */
			$lines[] = esc_html( sprintf( _n( '%d speech slot is still open', '%d speech slots are still open', $open, 'tm-meeting-tools' ), $open ) );
		}
		if ( ! $lines ) {
			$lines[] = esc_html__( 'No speakers yet', 'tm-meeting-tools' );
		}
		$board = array();
		foreach ( TMMT_Prep_Templates::board() as $key => $office ) {
			$names = wp_list_pluck( TMMT_Board_Roles::holders( $office ), 'name' );
			// Never empty: that would drop the whole line it stands in.
			/* translators: %s: club office. */
			$board[ $key ] = $names ? implode( ', ', $names ) : sprintf( __( 'the %s', 'tm-meeting-tools' ), $office );
		}
		$unset = __( 'not set yet', 'tm-meeting-tools' );
		return TMMT_Prep_Templates::render(
			'tm_prep',
			array(
				'first_name'    => self::first_name( $item['tm_id'], $item['person_name'] ),
				'date'          => TMMT_Recommend_Text::date( $meeting['meeting_date'] ),
				'time'          => substr( (string) $meeting['start_time'], 0, 5 ),
				'theme'         => '' !== trim( $meeting['theme'] ) ? $meeting['theme'] : $unset,
				'room'          => '' !== $meeting['venue'] ? $meeting['venue'] : $unset,
				'description'   => (string) $meeting['description'],
				'speaker_count' => (string) count( $speakers ),
			) + $board,
			array(
				'speakers'          => TMMT_Mail_Html::ul( $lines ),
				'suggested_members' => $open ? TMMT_Mail_Html::ul( self::suggestions( $agenda ) ) : '',
			)
		);
	}

	/**
	 * Members to invite: those not on this agenda whose last speech is the longest ago (never spoken first).
	 *
	 * @param array[] $agenda Agenda.
	 * @return string[] HTML list items.
	 */
	public static function suggestions( $agenda ) {
		global $wpdb;
		$i = tmmt_table( 'agenda_items' );
		$m = tmmt_table( 'meetings' );
		$r = tmmt_table( 'role_types' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names only.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT i.tm_id, MAX(m.meeting_date) AS last FROM $i i JOIN $m m ON m.id = i.meeting_id JOIN $r r ON r.id = i.role_type_id WHERE r.category = 'speech' AND i.tm_id <> '' AND m.meeting_date < %s GROUP BY i.tm_id", current_time( 'Y-m-d' ) ), ARRAY_A );
		$last = wp_list_pluck( (array) $rows, 'last', 'tm_id' );
		// The club's service account is a member on easy-Speak but nobody to invite.
		$skip = array_merge( wp_list_pluck( $agenda, 'tm_id' ), apply_filters( 'tmmt_suggest_exclude', array( '155341' ) ) );
		$pool = array();
		foreach ( TMMT_Members::all() as $member ) {
			if ( '' !== $member['tm_id'] && ! in_array( $member['tm_id'], $skip, true ) && ! in_array( $member['membership'], array( 'paused', 'inactive', 'departed' ), true ) ) {
				$pool[ $member['tm_id'] ] = array( $member['name'], isset( $last[ $member['tm_id'] ] ) ? $last[ $member['tm_id'] ] : '' );
			}
		}
		uasort( $pool, static fn( $a, $b ) => array( $a[1], $a[0] ) <=> array( $b[1], $b[0] ) );
		$out = array();
		foreach ( array_slice( $pool, 0, self::SUGGESTIONS ) as list( $name, $date ) ) {
			/* translators: %s: date of the last speech. */
			$when  = '' !== $date ? sprintf( __( 'last speech %s', 'tm-meeting-tools' ), wp_date( 'j M Y', strtotime( $date . ' 12:00' ) ) ) : __( 'no speech yet', 'tm-meeting-tools' );
			$out[] = esc_html( $name . ' (' . $when . ')' );
		}
		return $out;
	}

	/**
	 * Builds the "details are missing" e-mail.
	 *
	 * @param array   $speaker Agenda line.
	 * @param array   $missing What is missing (key => label).
	 * @param array   $meeting Meeting row.
	 * @param array[] $agenda  Agenda.
	 * @return array{subject:string,html:string}
	 */
	private static function speaker_mail( $speaker, $missing, $meeting, $agenda ) {
		$eval = self::evaluator( $speaker, $agenda );
		$tm   = wp_list_filter( $agenda, array( 'key' => 'toastmaster' ) );
		$tm   = array_values( array_filter( wp_list_pluck( $tm, 'person_name' ) ) );
		return TMMT_Prep_Templates::render(
			'speech_missing',
			array(
				'first_name'                    => self::first_name( $speaker['tm_id'], $speaker['person_name'] ),
				'date'                          => TMMT_Recommend_Text::date( $meeting['meeting_date'] ),
				'theme'                         => (string) $meeting['theme'],
				'evaluator'                     => $eval,
				'toastmaster_without_evaluator' => '' !== $eval ? '' : ( $tm ? $tm[0] : __( 'the Toastmaster of the evening', 'tm-meeting-tools' ) ),
			),
			array(
				'missing_items' => TMMT_Mail_Html::ul( array_map( 'esc_html', array_values( $missing ) ) ),
				'meeting_link'  => TMMT_Mail_Html::link( 'https://tmclub.eu/view_meeting.php?t=' . rawurlencode( (string) $meeting['es_meeting_id'] ), __( 'open the meeting', 'tm-meeting-tools' ) ),
			)
		);
	}
}
