<?php
/**
 * Settings of the member progress feature (WP options): which e-mails and recap sections are on, the
 * goal e-mail interval, how long consenting members keep their feedback and what the club manager syncs.
 *
 * Options: tmmt_email_toggles (array key => bool, every key on by default), tmmt_goal_interval_months (3),
 * tmmt_feedback_keep_days_consent (365, see helpers.php), tmmt_sync_upcoming_meetings (5),
 * tmmt_backfill_months (12).
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * E-mail and sync settings.
 */
class TMMT_Email_Settings {

	/**
	 * Sections of the meeting recap e-mail; each can be switched off.
	 *
	 * @return array<string,string> key => label.
	 */
	public static function recap_sections() {
		return array(
			'recap_timing'           => __( 'Timing', 'tm-meeting-tools' ),
			'recap_eval_ratings'     => __( 'Evaluator ratings', 'tm-meeting-tools' ),
			'recap_eval_tip'         => __( "Evaluator's tip for next time", 'tm-meeting-tools' ),
			'recap_audience_ratings' => __( 'Audience ratings', 'tm-meeting-tools' ),
			'recap_audience_notes'   => __( 'Audience notes', 'tm-meeting-tools' ),
			'recap_ge_notes'         => __( "General Evaluator's notes on the role", 'tm-meeting-tools' ),
			'recap_fillers'          => __( 'Filler words and Grammarian notes', 'tm-meeting-tools' ),
			'recap_votes'            => __( 'Votes won', 'tm-meeting-tools' ),
			'recap_tips'             => __( 'Tips and next step', 'tm-meeting-tools' ),
			'recap_take_role'        => __( '"Take this role" button', 'tm-meeting-tools' ),
			'recap_goal_progress'    => __( 'Goal progress', 'tm-meeting-tools' ),
		);
	}

	/**
	 * The other e-mails; each can be switched off. The personal link e-mail has no switch: an officer
	 * sends it on purpose.
	 *
	 * @return array<string,string> key (= e-mail type) => label.
	 */
	public static function email_types() {
		return array(
			'first_role'           => __( 'First-time role e-mail', 'tm-meeting-tools' ),
			'tm_prep'              => __( 'Toastmaster preparation e-mail', 'tm-meeting-tools' ),
			'speech_missing'       => __( 'Missing speech details e-mail', 'tm-meeting-tools' ),
			'goals'                => __( 'Goal e-mail', 'tm-meeting-tools' ),
			'mentor_goals_updated' => __( 'Mentor e-mail: goals updated', 'tm-meeting-tools' ),
			'mentor_off_track'     => __( 'Mentor e-mail: goal off track', 'tm-meeting-tools' ),
			'level_complete'       => __( 'Level finished reminder (mark it in Base Camp)', 'tm-meeting-tools' ),
			'forgot_link'          => __( 'Forgot-link e-mail (off also hides the form)', 'tm-meeting-tools' ),
		);
	}

	/**
	 * Every switch with its current state.
	 *
	 * @return array<string,bool>
	 */
	public static function toggles() {
		$saved = get_option( 'tmmt_email_toggles', array() );
		$saved = is_array( $saved ) ? $saved : array();
		$out   = array();
		foreach ( array_keys( self::recap_sections() + self::email_types() ) as $key ) {
			// A switch that was never saved is on: new switches start on.
			$out[ $key ] = ! isset( $saved[ $key ] ) || (bool) $saved[ $key ];
		}
		return $out;
	}

	/**
	 * Whether one switch is on.
	 *
	 * @param string $key Recap section or e-mail type.
	 * @return bool
	 */
	public static function enabled( $key ) {
		$t = self::toggles();
		return ! empty( $t[ $key ] );
	}

	/**
	 * Whether an e-mail type may go out at all (admin switches only; members' flags are checked on enqueue).
	 * A recap needs at least one section on.
	 *
	 * @param string $type E-mail type: recap, personal_link, wa_fallback, wa_unmatched, offboarding or a key of email_types().
	 * @return bool
	 */
	public static function type_allowed( $type ) {
		if ( in_array( $type, array( 'personal_link', 'wa_fallback', 'wa_unmatched' ), true ) ) {
			return true;
		}
		if ( 'recap' === $type ) {
			return (bool) array_filter( array_intersect_key( self::toggles(), self::recap_sections() ) );
		}
		// No switch of its own: the per-stage on/off of the reminders are the switches.
		if ( 'offboarding' === $type ) {
			return TMMT_Offboarding_Settings::any_enabled();
		}
		return self::enabled( $type );
	}

	/**
	 * Saves the switches: the ones listed in $on are on, all others off.
	 *
	 * @param string[] $on Keys that are on.
	 */
	public static function save_toggles( $on ) {
		$out = array();
		foreach ( array_keys( self::recap_sections() + self::email_types() ) as $key ) {
			$out[ $key ] = in_array( $key, (array) $on, true );
		}
		update_option( 'tmmt_email_toggles', $out, false );
	}

	/**
	 * Months between two goal e-mails to a member.
	 *
	 * @return int At least 1.
	 */
	public static function goal_interval_months() {
		return max( 1, (int) get_option( 'tmmt_goal_interval_months', 3 ) );
	}

	/**
	 * How many upcoming meetings the club manager keeps in sync.
	 *
	 * @return int At least 1.
	 */
	public static function sync_upcoming_meetings() {
		return max( 1, (int) get_option( 'tmmt_sync_upcoming_meetings', 5 ) );
	}

	/**
	 * How many months of past meetings the club manager loads once at setup.
	 *
	 * @return int At least 1.
	 */
	public static function backfill_months() {
		return max( 1, (int) get_option( 'tmmt_backfill_months', 12 ) );
	}
}
