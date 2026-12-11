<?php
/**
 * Settings of the offboarding reminders (Settings → E-mails and member progress → Offboarding
 * reminders): per stage after how many missed meetings, on/off and who gets the e-mail.
 *
 * The numbers of stage 1 and 3 are the drifting and inactive limits (options tmmt_member_drifting_meetings,
 * tmmt_member_inactive_meetings), so the status and the e-mail can never disagree. Stage 2 has its own
 * option tmmt_member_checkin_meetings. On/off and recipients are in the option tmmt_offboarding.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Offboarding reminder settings.
 */
class TMMT_Offboarding_Settings {

	/** Who can be ticked as a recipient: the member's mentor or a board role (TMMT_Board_Roles). */
	const RECIPIENTS = array( 'mentor', 'President', 'VPM', 'VPE' );

	/** Stage number => option holding its number of missed meetings. */
	const MEETING_OPTIONS = array(
		1 => 'tmmt_member_drifting_meetings',
		2 => 'tmmt_member_checkin_meetings',
		3 => 'tmmt_member_inactive_meetings',
	);

	/**
	 * Labels of the recipients.
	 *
	 * @return array<string,string>
	 */
	public static function recipient_labels() {
		return array(
			'mentor'    => __( 'The member\'s mentor', 'tm-meeting-tools' ),
			'President' => __( 'President', 'tm-meeting-tools' ),
			'VPM'       => __( 'VP Membership', 'tm-meeting-tools' ),
			'VPE'       => __( 'VP Education', 'tm-meeting-tools' ),
		);
	}

	/**
	 * Defaults of on/off and recipients per stage (plan: mentor at 3; mentor and President at 6;
	 * President, VPM and mentor at 8).
	 *
	 * @return array<int,array{enabled:bool,recipients:string[]}>
	 */
	public static function defaults() {
		return array(
			1 => array(
				'enabled'    => true,
				'recipients' => array( 'mentor' ),
			),
			2 => array(
				'enabled'    => true,
				'recipients' => array( 'mentor', 'President' ),
			),
			3 => array(
				'enabled'    => true,
				'recipients' => array( 'mentor', 'President', 'VPM' ),
			),
		);
	}

	/**
	 * The three stages as they are now; defaults for anything not saved.
	 *
	 * @return array<int,array{meetings:int,enabled:bool,recipients:string[]}>
	 */
	public static function get() {
		$saved = get_option( 'tmmt_offboarding', array() );
		$saved = is_array( $saved ) ? $saved : array();
		$out   = array();
		foreach ( self::defaults() as $stage => $default ) {
			$s             = isset( $saved[ $stage ] ) && is_array( $saved[ $stage ] ) ? $saved[ $stage ] : array();
			$out[ $stage ] = array(
				'meetings'   => self::meetings( $stage ),
				'enabled'    => isset( $s['enabled'] ) ? (bool) $s['enabled'] : $default['enabled'],
				'recipients' => isset( $s['recipients'] ) ? self::clean_recipients( $s['recipients'] ) : $default['recipients'],
			);
		}
		return $out;
	}

	/**
	 * Missed meetings of one stage.
	 *
	 * @param int $stage 1-3.
	 * @return int
	 */
	public static function meetings( $stage ) {
		if ( 1 === $stage ) {
			return tmmt_member_drifting_meetings();
		}
		if ( 3 === $stage ) {
			return tmmt_member_inactive_meetings();
		}
		return max( 1, (int) get_option( self::MEETING_OPTIONS[2], 6 ) );
	}

	/**
	 * Whether at least one reminder is on. There is no other switch for the e-mail type.
	 *
	 * @return bool
	 */
	public static function any_enabled() {
		return (bool) array_filter( array_column( self::get(), 'enabled' ) );
	}

	/**
	 * Known recipients only, in a fixed order.
	 *
	 * @param mixed $list Posted or stored list.
	 * @return string[]
	 */
	private static function clean_recipients( $list ) {
		return array_values( array_intersect( self::RECIPIENTS, array_map( 'strval', (array) $list ) ) );
	}

	/**
	 * Saves all three stages, after checking that the numbers go up (N1 < N2 < N3, each at least 1).
	 * Then every member's stage marker is set to what they are at now, without e-mails: a changed number
	 * or a reminder switched on must not mail people about streaks they already had.
	 *
	 * @param array $input stage => { meetings, enabled, recipients }. A stage left out keeps its values.
	 * @return true|WP_Error
	 */
	public static function save( $input ) {
		$current = self::get();
		$next    = array();
		foreach ( $current as $stage => $now ) {
			$in             = isset( $input[ $stage ] ) && is_array( $input[ $stage ] ) ? $input[ $stage ] : array();
			$next[ $stage ] = array(
				'meetings'   => isset( $in['meetings'] ) ? (int) $in['meetings'] : $now['meetings'],
				'enabled'    => isset( $in['enabled'] ) ? (bool) $in['enabled'] : $now['enabled'],
				'recipients' => isset( $in['recipients'] ) ? self::clean_recipients( $in['recipients'] ) : $now['recipients'],
			);
		}
		if ( $next[1]['meetings'] < 1 || $next[1]['meetings'] >= $next[2]['meetings'] || $next[2]['meetings'] >= $next[3]['meetings'] ) {
			return new WP_Error( 'tmmt_invalid', __( 'The numbers of missed meetings must go up from reminder to reminder (for example 3, 6, 8), each at least 1.', 'tm-meeting-tools' ), array( 'status' => 400 ) );
		}
		$stored = array();
		foreach ( $next as $stage => $s ) {
			update_option( self::MEETING_OPTIONS[ $stage ], $s['meetings'] );
			$stored[ $stage ] = array(
				'enabled'    => $s['enabled'],
				'recipients' => $s['recipients'],
			);
		}
		update_option( 'tmmt_offboarding', $stored, false );
		TMMT_Offboarding::remark_all();
		return true;
	}
}
