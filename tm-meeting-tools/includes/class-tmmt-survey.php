<?php
/**
 * What the member tells us on the progress page: the survey (plan section 3: a member part, asked once,
 * and a part per path) and busy periods. The goal itself is saved through TMMT_Goals.
 *
 * Member part answers: roles_per_month (1|2|every). Path part answers: speech_frequency
 * (month|6weeks|2months|ready), role_try, role_avoid (role keys or '').
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Survey answers and busy periods.
 */
class TMMT_Survey {

	const ROLES_PER_MONTH  = array( '1', '2', 'every' );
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
				'roles_per_month' => isset( $raw['roles_per_month'] ) && in_array( $raw['roles_per_month'], self::ROLES_PER_MONTH, true ) ? $raw['roles_per_month'] : 'every',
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
	 * Roles per month the member is fine with; null = every meeting.
	 *
	 * @param array $answers Member part answers.
	 * @return int|null
	 */
	public static function roles_per_month( $answers ) {
		$v = isset( $answers['roles_per_month'] ) ? $answers['roles_per_month'] : 'every';
		return 'every' === $v ? null : (int) $v;
	}

	/**
	 * Current and future busy periods.
	 *
	 * @param string $tm_id Member.
	 * @return array[] id, from, to, note.
	 */
	public static function busy( $tm_id ) {
		global $wpdb;
		$table = tmmt_table( 'busy_periods' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE tm_id = %s AND to_date >= %s ORDER BY from_date", $tm_id, current_time( 'Y-m-d' ) ), ARRAY_A );
		return array_map(
			static fn( $r ) => array(
				'id'   => (int) $r['id'],
				'from' => (string) $r['from_date'],
				'to'   => (string) $r['to_date'],
				'note' => (string) $r['note'],
			),
			(array) $rows
		);
	}

	/**
	 * Adds a busy period.
	 *
	 * @param string $tm_id Member.
	 * @param string $from  Y-m-d.
	 * @param string $to    Y-m-d.
	 * @param string $note  Short note.
	 * @return int|WP_Error
	 */
	public static function add_busy( $tm_id, $from, $to, $note ) {
		global $wpdb;
		$valid = static function ( $d ) {
			$date = DateTime::createFromFormat( '!Y-m-d', (string) $d );
			return $date && $date->format( 'Y-m-d' ) === $d;
		};
		if ( ! $valid( $from ) || ! $valid( $to ) || $to < $from ) {
			return new WP_Error( 'tmmt_invalid', __( 'Please pick a start and an end date (the end not before the start).', 'tm-meeting-tools' ) );
		}
		if ( $to < current_time( 'Y-m-d' ) ) {
			return new WP_Error( 'tmmt_invalid', __( 'This period is already over.', 'tm-meeting-tools' ) );
		}
		$wpdb->insert(
			tmmt_table( 'busy_periods' ),
			array(
				'tm_id'     => (string) $tm_id,
				'from_date' => $from,
				'to_date'   => $to,
				'note'      => tmmt_clean_line( $note ),
			)
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Removes one of the member's busy periods.
	 *
	 * @param string $tm_id Member.
	 * @param int    $id    Busy period.
	 */
	public static function remove_busy( $tm_id, $id ) {
		global $wpdb;
		$wpdb->delete( tmmt_table( 'busy_periods' ), array( 'id' => (int) $id, 'tm_id' => (string) $tm_id ) );
	}
}
