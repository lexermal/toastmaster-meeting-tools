<?php
/**
 * The daily job (WP-Cron event tmmt_daily, about 04:00 site time): membership status, deleting old
 * members, the member summary, the "level finished" and the offboarding reminders, in that order. On the live site a real
 * server cron calls wp-cron.php and DISABLE_WP_CRON is set (README "Daily job"), so it does not
 * depend on visitors.
 *
 * Sending is not done here: easy-Speak has no mail API, so the club manager still fetches queued
 * e-mails with the tick ability and sends them.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Daily cron job.
 */
class TMMT_Cron {

	const HOOK = 'tmmt_daily';

	/** Transient set by the sync abilities while the club manager pushes data. */
	const LOCK = 'tmmt_sync_lock';

	/** Hour (site time) of the daily run: the club manager is quiet then, no meeting is near. */
	const HOUR = 4;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		// Activation schedules it, but a plugin updated by file upload is never activated again.
		add_action( 'init', array( __CLASS__, 'schedule' ) );
	}

	/**
	 * Schedules the daily event once (safe to call on every load).
	 */
	public static function schedule() {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( self::next_run(), 'daily', self::HOOK );
		}
	}

	/**
	 * Removes the event (plugin deactivated).
	 */
	public static function unschedule() {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * Next HOUR:00 in the site's time zone, as a timestamp.
	 *
	 * @return int
	 */
	public static function next_run() {
		$now  = new DateTimeImmutable( 'now', wp_timezone() );
		$next = $now->setTime( self::HOUR, 0 );
		return ( $next <= $now ? $next->modify( '+1 day' ) : $next )->getTimestamp();
	}

	/**
	 * Marks a sync as running for 10 minutes. Not cleared at the end on purpose: the club manager pushes
	 * meetings and members in separate requests, and the gap between them must be covered too.
	 */
	public static function lock() {
		set_transient( self::LOCK, 1, 10 * MINUTE_IN_SECONDS );
	}

	/**
	 * The cron event: runs the jobs, or tries again in 15 minutes while a sync is running (a job in the
	 * middle of a push would read meetings that are new and members that are not updated yet).
	 *
	 * @return bool Whether the jobs ran.
	 */
	public static function run() {
		if ( get_transient( self::LOCK ) ) {
			wp_schedule_single_event( time() + 15 * MINUTE_IN_SECONDS, self::HOOK );
			return false;
		}
		self::run_jobs();
		return true;
	}

	/**
	 * The jobs in order. The status comes first, so the reminders and the summary see today's status.
	 *
	 * @return callable[]
	 */
	public static function jobs() {
		return array(
			array( 'TMMT_Members', 'refresh_memberships' ),
			array( 'TMMT_Members', 'prune_inactive' ),
			array( 'TMMT_Summary', 'daily' ),
			array( 'TMMT_Level_Mails', 'run' ),
			array( 'TMMT_Offboarding', 'run' ),
		);
	}

	/**
	 * Runs every job once, without looking at the lock (for testing: `wp eval "TMMT_Cron::run_jobs();"`).
	 *
	 * @return array Result of the offboarding job (see TMMT_Offboarding::run()).
	 */
	public static function run_jobs() {
		$out = array();
		foreach ( self::jobs() as $job ) {
			$out = call_user_func( $job );
		}
		return is_array( $out ) ? $out : array();
	}
}
