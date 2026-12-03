<?php
/**
 * The survey on the progress page (plan section 3), opened with &survey=<path id> (or 1 without a path),
 * from the progress page. Pre-filled with the last answers. Two cards: the goal for the path
 * first, then the rest (roles per month, speech pace, roles to try or avoid). Save or Cancel at the end.
 * The "Roles and speeches" questions are in the page's settings as well.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Progress page survey.
 */
class TMMT_Progress_Survey {

	/**
	 * Option lists of the answers.
	 *
	 * @return array roles_per_month, speech_frequency (value => label).
	 */
	private static function options() {
		return array(
			'roles_per_month'  => array(
				'1'     => __( '1', 'tm-meeting-tools' ),
				'2'     => __( '2', 'tm-meeting-tools' ),
				'every' => __( 'Every meeting', 'tm-meeting-tools' ),
			),
			'speech_frequency' => array(
				'month'   => __( 'Every month', 'tm-meeting-tools' ),
				'6weeks'  => __( 'Every 6 weeks', 'tm-meeting-tools' ),
				'2months' => __( 'Every 2 months', 'tm-meeting-tools' ),
				'ready'   => __( 'When I\'m ready', 'tm-meeting-tools' ),
			),
		);
	}

	/**
	 * The form.
	 *
	 * @param array  $viewer Member.
	 * @param string $which  Path id, or '1' for "no path chosen".
	 * @return string
	 */
	public static function render( $viewer, $which ) {
		$summary = TMMT_Progress_View::summary( $viewer['tm_id'] );
		$paths   = TMMT_Pathways::paths();
		$path_id = isset( $paths[ $which ] ) ? $which : (string) $summary['default_path'];
		// "Which path are you on?" only while there is no speech in any path yet; legacy paths can't be started.
		$no_path = ! array_filter( array_column( $summary['paths'], 'speeches' ) );
		$current = array_filter( $paths, static fn( $id ) => ! TMMT_Progress_Page::is_legacy( $id ), ARRAY_FILTER_USE_KEY );
		if ( $no_path && ! isset( $current[ $path_id ] ) ) {
			$path_id = (string) array_key_first( $current );
		}

		$out  = TMMT_Progress_Forms::open( 'survey', $viewer, $no_path ? array() : array( 'path' => $path_id ), 'tmmt-form tmmt-survey' );
		$out .= '<fieldset class="tmmt-card"><legend>' . esc_html( $no_path ? __( 'Your goal', 'tm-meeting-tools' ) : sprintf( /* translators: %s: path name. */ __( 'Your goal for %s', 'tm-meeting-tools' ), $paths[ $path_id ] ) ) . '</legend>';
		if ( $no_path ) {
			$out .= TMMT_Progress_Forms::field( 'tmmt-path', __( 'Which path are you on?', 'tm-meeting-tools' ), TMMT_Progress_Forms::select( 'tmmt-path', 'path', $current, $path_id ) );
		}
		$out .= TMMT_Progress_Forms::goal_fields( 'tmmt-survey-goal', TMMT_Goals::get( $viewer['tm_id'], $path_id ), TMMT_Progress_Page::earliest( $viewer['tm_id'], $path_id ) );
		$out .= '</fieldset>';

		$out .= '<fieldset class="tmmt-card"><legend>' . esc_html__( 'Roles and speeches', 'tm-meeting-tools' ) . '</legend>';
		$out .= self::wishes( $viewer['tm_id'], $path_id, 'tmmt' );
		$out .= '</fieldset>';

		$cancel = TMMT_Progress_Page::link( array( 'path' => $no_path ? '' : $path_id ) );
		$out   .= '<p class="tmmt-actions tmmt-form-end"><button type="submit" class="tmmt-btn tmmt-btn--primary">' . esc_html__( 'Save', 'tm-meeting-tools' ) . '</button>';
		return $out . '<a class="tmmt-btn" href="' . esc_url( $cancel ) . '">' . esc_html__( 'Cancel', 'tm-meeting-tools' ) . '</a></p></form>';
	}

	/**
	 * The "Roles and speeches" questions with the last answers; used by the survey and the settings.
	 *
	 * @param string $tm_id   Member.
	 * @param string $path_id Path ('' = none: only the question that is not about a path).
	 * @param string $prefix  Field ID prefix.
	 * @return string
	 */
	public static function wishes( $tm_id, $path_id, $prefix ) {
		$member  = TMMT_Survey::get( $tm_id );
		$answers = '' !== $path_id ? TMMT_Survey::get( $tm_id, $path_id ) : array();
		$opts    = self::options();
		$roles   = array( '' => __( '(none)', 'tm-meeting-tools' ) ) + TMMT_Role_Ladder::labels();
		unset( $roles['speaker'], $roles['table_topic'] );
		$field = static fn( $key, $name, $label, $options, $value ) => TMMT_Progress_Forms::field( $prefix . '-' . $key, $label, TMMT_Progress_Forms::select( $prefix . '-' . $key, $name, $options, $value ) );
		$out   = $field( 'rpm', 'roles_per_month', __( 'How many roles per month is fine for you?', 'tm-meeting-tools' ), $opts['roles_per_month'], isset( $member['roles_per_month'] ) ? $member['roles_per_month'] : 'every' );
		if ( '' === $path_id ) {
			return $out;
		}
		$out .= $field( 'freq', 'speech_frequency', __( 'How often do you want to give a speech?', 'tm-meeting-tools' ), $opts['speech_frequency'], isset( $answers['speech_frequency'] ) ? $answers['speech_frequency'] : '6weeks' );
		$out .= $field( 'try', 'role_try', __( 'A role you\'d like to try next? (optional)', 'tm-meeting-tools' ), $roles, isset( $answers['role_try'] ) ? $answers['role_try'] : '' );
		return $out . $field( 'avoid', 'role_avoid', __( 'One you\'d rather avoid for now? (optional)', 'tm-meeting-tools' ), $roles, isset( $answers['role_avoid'] ) ? $answers['role_avoid'] : '' );
	}
}
