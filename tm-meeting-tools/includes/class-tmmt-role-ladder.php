<?php
/**
 * Meeting roles as the recommendation knows them: a fixed key per role, matched from the club's agenda
 * point names, the ladder (easiest first) and the readiness gates from the VPE decision tree.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Role keys, ladder and gates.
 */
class TMMT_Role_Ladder {

	/** Ladder order, easiest first. Speaker is not climbed: speeches follow the member's pace. */
	const LADDER = array( 'timekeeper', 'ah_counter', 'grammarian', 'tt_master', 'evaluator', 'general_evaluator', 'toastmaster' );

	/** First roles for new members: listening roles without speaking preparation. */
	const FIRST_ROLES = array( 'timekeeper', 'ah_counter' );

	/**
	 * Role labels.
	 *
	 * @return array<string,string>
	 */
	public static function labels() {
		return array(
			'timekeeper'        => __( 'Timekeeper', 'tm-meeting-tools' ),
			'ah_counter'        => __( 'Ah-Counter', 'tm-meeting-tools' ),
			'grammarian'        => __( 'Grammarian', 'tm-meeting-tools' ),
			'tt_master'         => __( 'Table Topics Master', 'tm-meeting-tools' ),
			'evaluator'         => __( 'Evaluator', 'tm-meeting-tools' ),
			'speaker'           => __( 'Speaker', 'tm-meeting-tools' ),
			'general_evaluator' => __( 'General Evaluator', 'tm-meeting-tools' ),
			'toastmaster'       => __( 'Toastmaster', 'tm-meeting-tools' ),
			'table_topic'       => __( 'Table Topics speaker', 'tm-meeting-tools' ),
		);
	}

	/**
	 * Label of a role key.
	 *
	 * @param string $key Role key.
	 * @return string
	 */
	public static function label( $key ) {
		$labels = self::labels();
		return isset( $labels[ $key ] ) ? $labels[ $key ] : (string) $key;
	}

	/**
	 * Role key of an agenda point. The club's agenda has "Timekeeper Introduction" and "Timekeeper Report"
	 * for one role, and "Grammarian and Ah-Counter" as one combined role (counted as Grammarian: it needs
	 * the Word of the Day prepared). Agenda points that are no role (Break, President's Introduction) give null.
	 *
	 * @param string $name     Agenda point name.
	 * @param string $category Agenda point category (speech, role, table_topic, break, other).
	 * @return string|null
	 */
	public static function key_for( $name, $category = '' ) {
		$n = strtolower( (string) $name );
		if ( 'speech' === $category ) {
			return 'speaker';
		}
		$rules = array(
			'general evaluator' => 'general_evaluator',
			'table topics master' => 'tt_master',
			'table topic master'  => 'tt_master',
			'table topic'         => 'table_topic',
			'evaluator'           => 'evaluator',
			'timekeeper'          => 'timekeeper',
			'timer'               => 'timekeeper',
			'grammarian'          => 'grammarian',
			'ah-counter'          => 'ah_counter',
			'ah counter'          => 'ah_counter',
			'speaker'             => 'speaker',
		);
		foreach ( $rules as $needle => $key ) {
			if ( false !== strpos( $n, $needle ) ) {
				return $key;
			}
		}
		// "Toastmaster" alone, not "Toastmasters ..." or "Toastmaster of the evening" variations with other roles.
		return preg_match( '/\btoastmaster\b/', $n ) ? 'toastmaster' : null;
	}

	/**
	 * Whether the member is ready for a role (decision tree step 3).
	 *
	 * @param string $role Role key.
	 * @param array  $f    attended, speeches, table_topics, evaluations, distinct_roles, held (role keys ever held).
	 * @return bool
	 */
	public static function ready( $role, $f ) {
		switch ( $role ) {
			case 'grammarian':
				return $f['attended'] >= 2;
			case 'tt_master':
				return $f['attended'] >= 4 && $f['table_topics'] >= 2;
			case 'evaluator':
				return $f['speeches'] >= 2;
			case 'general_evaluator':
				return $f['evaluations'] >= 2 && $f['distinct_roles'] >= 4;
			case 'toastmaster':
				return in_array( 'tt_master', $f['held'], true ) && in_array( 'evaluator', $f['held'], true ) && $f['distinct_roles'] >= 5;
			default:
				return in_array( $role, self::LADDER, true );
		}
	}
}
