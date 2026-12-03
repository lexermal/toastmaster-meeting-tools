<?php
/**
 * E-mails to mentors (plan section 1): "your mentee updated their goals" (at most one per mentee per day,
 * never when the mentor made the change) and "a goal of your mentee is off track" (once per change to
 * worse: green → amber, amber → red, green → red). The flag email_mentor and the switch mentor_mails_on
 * are checked on the mentor (TMMT_Email_Queue).
 *
 * Goal and survey saves of one form post are collected and queued as one e-mail when the request ends,
 * so the e-mail lists everything that changed.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Mentor e-mails.
 */
class TMMT_Mentor_Mails {

	/** @var array<string,string[]> Changes of this request: mentee tm_id => lines. */
	private static $changes = array();

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'tmmt_goal_saved', array( __CLASS__, 'goal_saved' ), 10, 3 );
		add_action( 'tmmt_survey_saved', array( __CLASS__, 'survey_saved' ), 10, 2 );
		// The progress page redirects and exits after a save; shutdown still runs then.
		add_action( 'shutdown', array( __CLASS__, 'flush' ) );
		add_action( 'tmmt_tick', array( __CLASS__, 'off_track' ) );
	}

	/**
	 * A goal was saved.
	 *
	 * @param array      $goal   Goal now.
	 * @param array|null $old    Goal before.
	 * @param string     $set_by member|mentor.
	 */
	public static function goal_saved( $goal, $old, $set_by ) {
		// The mentor made the change: they know already.
		if ( 'mentor' === $set_by ) {
			return;
		}
		$same = $old && $old['goal_type'] === $goal['goal_type'] && $old['target'] === $goal['target'] && $old['deadline'] === $goal['deadline'] && $old['notes'] === $goal['notes'];
		if ( $same ) {
			return;
		}
		$path = isset( TMMT_Pathways::paths()[ $goal['path'] ] ) ? TMMT_Pathways::paths()[ $goal['path'] ] : $goal['path'];
		$now  = TMMT_Recap_Next::goal_name( $goal );
		if ( $old && TMMT_Recap_Next::goal_name( $old ) !== $now ) {
			/* translators: 1: path, 2: old goal, 3: new goal. */
			$line = sprintf( __( '%1$s: goal changed from "%2$s" to "%3$s"', 'tm-meeting-tools' ), $path, TMMT_Recap_Next::goal_name( $old ), $now );
		} elseif ( $old ) {
			/* translators: 1: path, 2: goal. */
			$line = sprintf( __( '%1$s: new notes on the goal "%2$s"', 'tm-meeting-tools' ), $path, $now );
		} else {
			/* translators: 1: path, 2: goal. */
			$line = sprintf( __( '%1$s: new goal "%2$s"', 'tm-meeting-tools' ), $path, $now );
		}
		self::$changes[ $goal['tm_id'] ][] = $line;
	}

	/**
	 * A survey part was answered (always by the member themselves).
	 *
	 * @param string $tm_id   Member.
	 * @param string $path_id Path id or ''.
	 */
	public static function survey_saved( $tm_id, $path_id ) {
		if ( '' === $path_id ) {
			$line = __( 'Answered the survey (roles per month)', 'tm-meeting-tools' );
		} else {
			$path = isset( TMMT_Pathways::paths()[ $path_id ] ) ? TMMT_Pathways::paths()[ $path_id ] : $path_id;
			/* translators: %s: path. */
			$line = sprintf( __( '%s: answered the survey (speech pace, roles to try and avoid)', 'tm-meeting-tools' ), $path );
		}
		self::$changes[ $tm_id ][] = $line;
	}

	/**
	 * Queues the "goals updated" e-mails collected in this request. Public for tests.
	 *
	 * @return array<string,int|string> mentee tm_id => queue ID or reason.
	 */
	public static function flush() {
		$out           = array();
		$changes       = self::$changes;
		self::$changes = array();
		foreach ( $changes as $tm_id => $lines ) {
			$out[ $tm_id ] = self::queue_updated( (string) $tm_id, array_values( array_unique( $lines ) ) );
		}
		return $out;
	}

	/**
	 * A member by tm_id.
	 *
	 * @param string $tm_id Member.
	 * @return array|null
	 */
	private static function member( $tm_id ) {
		if ( '' === (string) $tm_id ) {
			return null;
		}
		$m = wp_list_filter( TMMT_Members::all(), array( 'tm_id' => (string) $tm_id ) );
		return $m ? reset( $m ) : null;
	}

	/**
	 * One "goals updated" e-mail to the mentee's mentor, at most one per mentee per day.
	 *
	 * @param string   $tm_id Mentee.
	 * @param string[] $lines What changed.
	 * @return int|string Queue ID or the reason.
	 */
	private static function queue_updated( $tm_id, $lines ) {
		$mentee = self::member( $tm_id );
		$mentor = $mentee ? self::member( $mentee['mentor_tm_id'] ) : null;
		if ( ! $mentor ) {
			return 'no mentor';
		}
		$key = 'mentor_goals_updated:' . $tm_id . ':' . current_time( 'Y-m-d' );
		if ( TMMT_Email_Queue::is_queued( $key ) ) {
			return 'already today';
		}
		/* translators: %s: mentee's name. */
		$html = TMMT_Mail_Html::hello( $mentor['name'] ) . TMMT_Mail_Html::p( sprintf( __( 'Your mentee %s updated their goals – a good moment for a talk.', 'tm-meeting-tools' ), $mentee['name'] ) );
		$html .= TMMT_Mail_Html::ul( array_map( 'esc_html', $lines ) );
		$html .= self::link( $mentor, $mentee );
		/* translators: %s: mentee's name. */
		$id = TMMT_Email_Queue::enqueue( $mentor['tm_id'], 'mentor_goals_updated', sprintf( __( '%s updated their goals', 'tm-meeting-tools' ), $mentee['name'] ), TMMT_Mail_Html::doc( $html ), $key );
		return is_wp_error( $id ) ? $id->get_error_message() : $id;
	}

	/**
	 * Link to the mentor's own progress page, where the mentee's progress is shown.
	 *
	 * @param array $mentor Mentor.
	 * @param array $mentee Mentee.
	 * @return string
	 */
	private static function link( $mentor, $mentee ) {
		$url = TMMT_Mail_Html::progress_url( $mentor['tm_id'] );
		/* translators: %s: mentee's name. */
		return '' !== $url ? TMMT_Mail_Html::button( $url, sprintf( __( 'See %s\'s progress', 'tm-meeting-tools' ), TMMT_Mail_Html::first_name( $mentee['name'] ) ) ) : '';
	}

	/**
	 * Tick: e-mails the mentor about every goal status that got worse and was not handled yet. Every event
	 * is marked notified, also when nothing could be sent (no mentor, flag off), so it is handled once.
	 *
	 * @return array<int,int|string> event ID => queue ID or reason.
	 */
	public static function off_track() {
		$out = array();
		foreach ( TMMT_Goals::events( true ) as $e ) {
			$out[ (int) $e['id'] ] = self::queue_off_track( $e );
			TMMT_Goals::mark_event_notified( $e['id'] );
		}
		return $out;
	}

	/**
	 * One "off track" e-mail.
	 *
	 * @param array $e Event (TMMT_Goals::events()).
	 * @return int|string Queue ID or the reason.
	 */
	private static function queue_off_track( $e ) {
		$mentee = self::member( $e['tm_id'] );
		$mentor = $mentee ? self::member( $mentee['mentor_tm_id'] ) : null;
		if ( ! $mentor ) {
			return 'no mentor';
		}
		// The goal id, the new status and when: the same change is never sent twice, a later one is.
		$key = 'mentor_off_track:' . $e['goal_id'] . ':' . $e['to'] . ':' . $e['at'];
		if ( TMMT_Email_Queue::is_queued( $key ) || ! TMMT_Email_Queue::allowed( $mentor['tm_id'], 'mentor_off_track' ) ) {
			return 'not sent';
		}
		$goal   = array(
			'goal_type' => $e['goal_type'],
			'target'    => $e['target'],
			'deadline'  => $e['deadline'],
		);
		$status = 'red' === $e['to'] ? __( 'red', 'tm-meeting-tools' ) : __( 'amber', 'tm-meeting-tools' );
		/* translators: 1: mentee's name, 2: goal, 3: amber or red. */
		$line  = sprintf( __( '%1$s\'s goal "%2$s" is now %3$s', 'tm-meeting-tools' ), $mentee['name'], TMMT_Recap_Next::goal_name( $goal ), $status );
		$extra = array();
		if ( null !== $e['left'] && $e['left'] > 0 && 'first_role' !== $e['goal_type'] ) {
			$extra[] = TMMT_Recap_Next::left_text( $goal, (int) $e['left'] );
		}
		$pace = TMMT_Goals::pace_text( array( 'interval_days' => $e['interval_days'], 'left' => $e['left'] ) );
		if ( '' !== $pace ) {
			/* translators: %s: e.g. "1 speech every 3 weeks". */
			$extra[] = sprintf( __( '%s needed', 'tm-meeting-tools' ), $pace );
		}
		$html = TMMT_Mail_Html::hello( $mentor['name'] ) . TMMT_Mail_Html::p( $line . ( $extra ? ': ' . implode( ', ', $extra ) : '' ) . '.' );
		if ( ! empty( $e['busy_until'] ) ) {
			/* translators: 1: mentee's first name, 2: date. */
			$html .= TMMT_Mail_Html::p( sprintf( __( '%1$s said they are busy until %2$s.', 'tm-meeting-tools' ), TMMT_Mail_Html::first_name( $mentee['name'] ), TMMT_Recommend_Text::date( $e['busy_until'] ) ) );
		}
		$html .= TMMT_Mail_Html::p( __( 'Maybe ask how it is going, or help them adjust the goal.', 'tm-meeting-tools' ) ) . self::link( $mentor, $mentee );
		/* translators: %s: mentee's name. */
		$id = TMMT_Email_Queue::enqueue( $mentor['tm_id'], 'mentor_off_track', sprintf( __( '%s\'s goal needs attention', 'tm-meeting-tools' ), $mentee['name'] ), TMMT_Mail_Html::doc( $html ), $key );
		return is_wp_error( $id ) ? $id->get_error_message() : $id;
	}
}
