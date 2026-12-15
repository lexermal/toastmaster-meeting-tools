<?php
/**
 * What goes to the group and when, run every minute by WP-Cron (a server cron must call wp-cron.php):
 * 7 days before a meeting the announcement and the role poll (closes 4.5 h before the start), and 4 h
 * before a second poll of what is still open (closes at the start).
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Schedule.
 */
class TMMT_WA_Schedule {

	const HOOK            = 'tmmt_wa_minute';
	const ANNOUNCE        = 7 * DAY_IN_SECONDS;
	const WEEKLY_CLOSES   = 16200;
	const LAST_MINUTE     = 4 * HOUR_IN_SECONDS;
	const MIN_LEAD        = 2 * HOUR_IN_SECONDS;
	const REFRESH_TIMEOUT = 30 * MINUTE_IN_SECONDS;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_filter(
			'cron_schedules',
			static function ( $s ) {
				$s['tmmt_minute'] = array(
					'interval' => MINUTE_IN_SECONDS,
					'display'  => __( 'Every minute', 'tm-meeting-tools' ),
				);
				return $s;
			}
		);
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
	}

	/** The minute job runs only while there is something for it to do, not on every site that has the plugin. */
	public static function schedule() {
		$state  = (array) get_option( TMMT_WA_Sync::STATE, array() );
		$wanted = TMMT_WA_Client::configured() && ( TMMT_WA::get( 'group' ) || ! empty( $state['pending'] ) );
		$next   = wp_next_scheduled( self::HOOK );
		if ( $wanted && ! $next ) {
			wp_schedule_event( time(), 'tmmt_minute', self::HOOK );
		} elseif ( ! $wanted && $next ) {
			wp_clear_scheduled_hook( self::HOOK );
		}
	}

	/**
	 * One minute's work.
	 */
	public static function run() {
		TMMT_WA_Sync::resume();
		if ( TMMT_WA::get( 'group' ) ) {
			foreach ( self::upcoming() as $m ) {
				self::meeting( $m );
			}
		}
		TMMT_WA_Polls::housekeeping();
		TMMT_WA_Queue::flush();
	}

	/**
	 * The next synced meetings that have not started.
	 *
	 * @return array[] Meeting rows.
	 */
	private static function upcoming() {
		global $wpdb;
		$table = tmmt_table( 'meetings' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE es_meeting_id IS NOT NULL AND source = 'live' AND status = 'planned' AND meeting_date >= %s ORDER BY meeting_date, start_time LIMIT 4", current_time( 'Y-m-d' ) ), ARRAY_A );
		return (array) $rows;
	}

	/**
	 * Queues what is due for one meeting.
	 *
	 * @param array $row Meeting row.
	 */
	private static function meeting( $row ) {
		$m     = TMMT_Meetings::format( $row );
		$id    = $m['id'];
		$start = tmmt_meeting_start( $m );
		$until = $start - time();

		if ( $until <= self::ANNOUNCE && $until > self::WEEKLY_CLOSES ) {
			$days  = max( 1, (int) round( $until / DAY_IN_SECONDS ) );
			$intro = array(
				/* translators: %d: number of days. */
				'✨ *' . sprintf( _n( 'Our next meeting is in %d day', 'Our next meeting is in %d days', $days, 'tm-meeting-tools' ), $days ) . '*',
				'' === $m['theme'] ? '' : '*' . $m['theme'] . '*',
				trim( $m['description'] ),
			);
			TMMT_WA_Queue::add(
				array(
					'kind'       => 'theme',
					'meeting_id' => $id,
					'dedupe_key' => "theme:$id",
					'body'       => implode( "\n\n", array_filter( $intro ) ),
				)
			);
			/* translators: %s: meeting date. */
			self::poll( $row, "roles-poll:$id", sprintf( __( '🙋 Pick your role for %s', 'tm-meeting-tools' ), wp_date( 'D j F', $start ) ), $start - self::WEEKLY_CLOSES );
		}

		$key = "last-minute-poll:$id";
		if ( $until > self::LAST_MINUTE || $until < self::MIN_LEAD || TMMT_WA_Queue::has( $key ) ) {
			return;
		}
		// Ask the bridge to read the meeting from easy-Speak first; without an answer, use our own copy.
		$asked = self::refresh_request( $m['es_meeting_id'] );
		if ( ! $asked ) {
			TMMT_Requests::create( 'refresh_meeting', '', array( 'es_meeting_id' => $m['es_meeting_id'] ) );
			return;
		}
		if ( 'open' === $asked['status'] && time() - (int) $asked['payload']['asked'] < self::REFRESH_TIMEOUT ) {
			return;
		}
		if ( ! self::poll( $row, $key, __( '⏳ Still open for today', 'tm-meeting-tools' ), $start ) ) {
			// Decided once per meeting: a role freed later doesn't trigger a second look.
			TMMT_WA_Queue::add( array( 'kind' => 'poll', 'meeting_id' => $id, 'dedupe_key' => $key, 'body' => '', 'status' => 'skipped' ) );
		}
	}

	/**
	 * The refresh already asked for this meeting.
	 *
	 * @param string $es_meeting_id easy-Speak meeting.
	 * @return array|null Request.
	 */
	private static function refresh_request( $es_meeting_id ) {
		global $wpdb;
		$table = tmmt_table( 'requests' );
		$like  = '%' . $wpdb->esc_like( '"es_meeting_id":' . wp_json_encode( (string) $es_meeting_id ) ) . '%';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		$id = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $table WHERE type = 'refresh_meeting' AND payload LIKE %s AND created_at > %s ORDER BY id DESC LIMIT 1", $like, wp_date( 'Y-m-d H:i:s', time() - self::LAST_MINUTE ) ) );
		return $id ? TMMT_Requests::get( 'id', $id ) : null;
	}

	/**
	 * Queues a poll of the open roles.
	 *
	 * @param array  $row    Meeting row.
	 * @param string $key    Dedupe key.
	 * @param string $title  Question.
	 * @param int    $closes Timestamp.
	 * @return bool False when nothing is open.
	 */
	private static function poll( $row, $key, $title, $closes ) {
		$options = TMMT_WA_Options::options( $row );
		if ( count( $options ) < 1 ) {
			return false;
		}
		// WhatsApp needs two options.
		if ( 1 === count( $options ) ) {
			$options[] = array( 'label' => __( 'Not this time', 'tm-meeting-tools' ), 'kind' => 'none' );
		}
		TMMT_WA_Queue::add(
			array(
				'kind'       => 'poll',
				'meeting_id' => (int) $row['id'],
				'dedupe_key' => $key,
				'body'       => $title,
				'poll'       => $options,
				'closes_at'  => $closes,
			)
		);
		return true;
	}
}
