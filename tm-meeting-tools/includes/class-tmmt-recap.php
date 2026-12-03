<?php
/**
 * When meeting recaps are queued (plan section 8), driven by the tick: once a live meeting is completed
 * and a short grace period has passed (late audience feedback), every member who held a role, gave a
 * speech or has results there gets one recap, built by TMMT_Recap_Builder. Each recap has the dedupe key
 * recap:<meeting>:<tm_id>, so it is never queued twice.
 *
 * Only meetings of the last few days count, and none before the day this feature first ran (option
 * tmmt_recaps_since): the bridge's backfill marks a year of old meetings completed at once, and those must
 * not all send recaps.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Recap scheduling.
 */
class TMMT_Recap {

	/** Minutes after the meeting is marked completed: audience notes may still come in. */
	const GRACE_MINUTES = 15;

	/** Meetings older than this get no recaps (e.g. completed by hand much later). */
	const MAX_AGE_DAYS = 3;

	/** Meeting IDs whose recaps were worked out (option tmmt_recap_meetings_done, the last 100). */
	const DONE_OPTION = 'tmmt_recap_meetings_done';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'tmmt_tick', array( __CLASS__, 'tick' ) );
	}

	/**
	 * Queues the recaps of meetings that just finished.
	 *
	 * @return int[] Meetings handled now.
	 */
	public static function tick() {
		global $wpdb;
		$today = current_time( 'Y-m-d' );
		$since = (string) get_option( 'tmmt_recaps_since', '' );
		if ( '' === $since ) {
			$since = $today;
			update_option( 'tmmt_recaps_since', $since, false );
		}
		$from  = max( $since, wp_date( 'Y-m-d', time() - self::MAX_AGE_DAYS * DAY_IN_SECONDS ) );
		$until = wp_date( 'Y-m-d H:i:s', time() - self::GRACE_MINUTES * MINUTE_IN_SECONDS );
		$table = tmmt_table( 'meetings' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		$ids  = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT id FROM $table WHERE status = 'completed' AND source = 'live' AND meeting_date >= %s AND meeting_date <= %s AND completed_at IS NOT NULL AND completed_at <= %s ORDER BY meeting_date", $from, $today, $until ) ) );
		$done = array_map( 'intval', (array) get_option( self::DONE_OPTION, array() ) );
		$now  = array();
		foreach ( array_diff( $ids, $done ) as $id ) {
			self::queue_meeting( $id );
			$done[] = $id;
			$now[]  = $id;
		}
		if ( $now ) {
			update_option( self::DONE_OPTION, array_slice( $done, -100 ), false );
		}
		return $now;
	}

	/**
	 * Everyone with something at this meeting: agenda items they held and results linked to them.
	 *
	 * @param int $meeting_id Meeting.
	 * @return string[] tm_ids.
	 */
	public static function recipients( $meeting_id ) {
		global $wpdb;
		$parts = array();
		foreach ( array( 'agenda_items', 'timings', 'filler_counts' ) as $t ) {
			$parts[] = 'SELECT tm_id FROM ' . tmmt_table( $t ) . ' WHERE meeting_id = %d';
		}
		// Feedback about someone (not the General Evaluator's notes on a section, which have no tm_id anyway).
		$parts[] = 'SELECT tm_id FROM ' . tmmt_table( 'feedback' ) . ' WHERE meeting_id = %d';
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table names only.
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT tm_id FROM (' . implode( ' UNION ', $parts ) . ") x WHERE tm_id IS NOT NULL AND tm_id <> ''", array_fill( 0, count( $parts ), $meeting_id ) ) );
		return array_map( 'strval', $ids );
	}

	/**
	 * Queues the recaps of one meeting.
	 *
	 * @param int $meeting_id Meeting.
	 * @return array<string,int|string> tm_id => queue ID, or why not (already, not allowed, no content, no member, error).
	 */
	public static function queue_meeting( $meeting_id ) {
		$meeting = TMMT_Meetings::get( (int) $meeting_id, false );
		$out     = array();
		if ( ! $meeting ) {
			return $out;
		}
		// Open slots may have changed since the summary cache was filled in this request.
		TMMT_Summary::flush_cache();
		$members = array();
		foreach ( TMMT_Members::all() as $m ) {
			if ( '' !== $m['tm_id'] && ! isset( $members[ $m['tm_id'] ] ) ) {
				$members[ $m['tm_id'] ] = $m;
			}
		}
		foreach ( self::recipients( $meeting['id'] ) as $tm_id ) {
			$key = 'recap:' . $meeting['id'] . ':' . $tm_id;
			if ( ! isset( $members[ $tm_id ] ) ) {
				$out[ $tm_id ] = 'no member';
			} elseif ( TMMT_Email_Queue::is_queued( $key ) ) {
				$out[ $tm_id ] = 'already';
			} elseif ( ! TMMT_Email_Queue::allowed( $tm_id, 'recap' ) ) {
				// Checked before building: no summary rebuild and no log line for members without the flag.
				$out[ $tm_id ] = 'not allowed';
			} else {
				$out[ $tm_id ] = self::queue_one( $meeting, $members[ $tm_id ], $key );
			}
		}
		return $out;
	}

	/**
	 * Builds and queues one recap.
	 *
	 * @param array  $meeting Meeting.
	 * @param array  $member  Member.
	 * @param string $key     Dedupe key.
	 * @return int|string Queue ID, or why not.
	 */
	private static function queue_one( $meeting, $member, $key ) {
		// The next step and goal status must include this meeting.
		TMMT_Summary::rebuild( $member['tm_id'] );
		$recap = TMMT_Recap_Builder::build( $meeting, $member );
		if ( ! $recap ) {
			return 'no content';
		}
		$id = TMMT_Email_Queue::enqueue( $member['tm_id'], 'recap', $recap['subject'], $recap['html'], $key );
		if ( is_wp_error( $id ) ) {
			return $id->get_error_message();
		}
		TMMT_Summary::record_sent( $member['tm_id'], $recap['topics'], $recap['resource_ids'] );
		return $id;
	}
}
