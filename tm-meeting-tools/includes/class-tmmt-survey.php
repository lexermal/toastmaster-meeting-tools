<?php
/**
 * What the member tells us on the progress page: the survey (plan section 3: a member part, asked once,
 * and a part per path). The goal itself is saved through TMMT_Goals.
 *
 * Member part answers: role_every (1|2|3: a role at most every Nth meeting). Path part answers: speech_frequency
 * (month|6weeks|2months|ready), role_try, role_avoid (role keys or '').
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Survey answers.
 */
class TMMT_Survey {

	const ROLE_EVERY       = array( '1', '2', '3' );
	const SPEECH_FREQUENCY = array(
		'month'   => 30,
		'6weeks'  => 42,
		'2months' => 61,
		'ready'   => null,
	);

	/**
	 * Latest answers of one part.
	 *
	 * @param string $tm_id   Member.
	 * @param string $path_id Path id, '' for the member part.
	 * @return array Answers, empty when never answered.
	 */
	public static function get( $tm_id, $path_id = '' ) {
		global $wpdb;
		$table = tmmt_table( 'survey_answers' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT answers FROM $table WHERE tm_id = %s AND path_name = %s ORDER BY id DESC LIMIT 1", $tm_id, $path_id ) );
		$out = json_decode( (string) $raw, true );
		return is_array( $out ) ? $out : array();
	}

	/**
	 * Path ids the member answered the path part for.
	 *
	 * @param string $tm_id Member.
	 * @return string[]
	 */
	public static function paths( $tm_id ) {
		global $wpdb;
		$table = tmmt_table( 'survey_answers' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		return $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT path_name FROM $table WHERE tm_id = %s AND path_name <> ''", $tm_id ) );
	}

	/**
	 * Saves one part. Every save is a new row, so the history stays.
	 *
	 * @param string $tm_id   Member.
	 * @param string $path_id Path id, '' for the member part.
	 * @param array  $raw     Submitted answers.
	 * @return array The cleaned answers.
	 */
	public static function save( $tm_id, $path_id, $raw ) {
		global $wpdb;
		$roles = array_keys( TMMT_Role_Ladder::labels() );
		if ( '' === $path_id ) {
			$answers = array(
				'role_every' => isset( $raw['role_every'] ) && in_array( $raw['role_every'], self::ROLE_EVERY, true ) ? $raw['role_every'] : '1',
			);
		} else {
			$answers = array(
				'speech_frequency' => isset( $raw['speech_frequency'] ) && array_key_exists( $raw['speech_frequency'], self::SPEECH_FREQUENCY ) ? $raw['speech_frequency'] : '6weeks',
				'role_try'         => isset( $raw['role_try'] ) && in_array( $raw['role_try'], $roles, true ) ? $raw['role_try'] : '',
				'role_avoid'       => isset( $raw['role_avoid'] ) && in_array( $raw['role_avoid'], $roles, true ) ? $raw['role_avoid'] : '',
			);
		}
		$wpdb->insert(
			tmmt_table( 'survey_answers' ),
			array(
				'tm_id'      => (string) $tm_id,
				'path_name'  => (string) $path_id,
				'answers'    => wp_json_encode( $answers ),
				'created_at' => current_time( 'mysql' ),
			)
		);
		/**
		 * A survey part was answered.
		 *
		 * @param string $tm_id   Member.
		 * @param string $path_id Path id, '' for the member part.
		 * @param array  $answers Answers.
		 */
		do_action( 'tmmt_survey_saved', (string) $tm_id, (string) $path_id, $answers );
		return $answers;
	}

	/**
	 * Days between speeches the member wants for a path; null = "when I'm ready".
	 *
	 * @param array $answers Path part answers.
	 * @return int|null
	 */
	public static function pace_days( $answers ) {
		$f = isset( $answers['speech_frequency'] ) ? $answers['speech_frequency'] : '6weeks';
		return array_key_exists( $f, self::SPEECH_FREQUENCY ) ? self::SPEECH_FREQUENCY[ $f ] : TMMT_Recommend::DEFAULT_PACE_DAYS;
	}

	/**
	 * The member takes a role at most every Nth meeting.
	 *
	 * @param array $answers Member part answers.
	 * @return int 1, 2 or 3.
	 */
	public static function role_every( $answers ) {
		if ( isset( $answers['role_every'] ) ) {
			return (int) $answers['role_every'];
		}
		// Answers saved before 1.8.2 hold "roles per month". The club meets twice a month, so one role a
		// month is every second meeting; two or "every" is every meeting.
		return isset( $answers['roles_per_month'] ) && '1' === $answers['roles_per_month'] ? 2 : 1;
	}
}
