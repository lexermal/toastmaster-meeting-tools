<?php
/**
 * Agenda matching shared by the report books: PHP ports of the label and section rules in the JS tools.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Agenda helpers.
 */
class TMMT_OPDS_Agenda {

	/**
	 * Agenda items a General Evaluator topic is about. Mirrors general-evaluator.js itemsFor().
	 *
	 * @param array    $agenda  Agenda.
	 * @param string   $key     Topic key.
	 * @param int|null $item_id Evaluator agenda item.
	 * @return array[]
	 */
	public static function ge_items( $agenda, $key, $item_id ) {
		if ( $item_id ) {
			return array_values( wp_list_filter( $agenda, array( 'id' => $item_id ) ) );
		}
		$match = static fn( $pattern ) => array_values( array_filter( $agenda, static fn( $i ) => (bool) preg_match( $pattern, $i['label'] ) ) );
		// Toastmaster must start the label, so "Table Topics Master" does not match.
		$roles = array(
			'toastmaster' => '/^toastmaster\b/i',
			'ah_counter'  => '/ah-counter/i',
			'grammarian'  => '/grammarian/i',
			'timer'       => '/timekeeper|timer/i',
			'meet_greet'  => '/meet\s*(and|&)\s*greet/i',
		);
		if ( isset( $roles[ $key ] ) ) {
			return array_slice( $match( $roles[ $key ] ), -1 );
		}
		if ( 'opening' === $key ) {
			return array_slice( $match( '/president|opening/i' ), 0, 1 );
		}
		if ( 'tt_master' === $key ) {
			return array_slice( array_values( array_filter( $match( '/master/i' ), static fn( $i ) => 'table_topic' === $i['category'] ) ), 0, 1 );
		}
		if ( 'break' === $key ) {
			foreach ( self::sections( $agenda, $agenda ) as $g ) {
				if ( 'break' === $g['key'] ) {
					return $g['items'];
				}
			}
		}
		return array();
	}

	/**
	 * Speech evaluators on the agenda, in order (with or without a person, like evaluatorFor()).
	 *
	 * @param array $agenda Agenda.
	 * @return array[]
	 */
	public static function evaluators( $agenda ) {
		return array_values( array_filter( $agenda, static fn( $i ) => preg_match( '/evaluator/i', $i['label'] ) && ! preg_match( '/general/i', $i['label'] ) ) );
	}

	/**
	 * Table Topics Master: a table topic item that is not the (shorter) speaker role. Mirrors timer.js
	 * isMaster() with app.js tableTopicRole().
	 *
	 * @param array $item  Agenda item.
	 * @param array $roles All roles.
	 * @return bool
	 */
	public static function is_tt_master( $item, $roles ) {
		if ( 'table_topic' !== $item['category'] ) {
			return false;
		}
		$tt = array_filter( $roles, static fn( $r ) => 'table_topic' === $r['category'] && $r['red_sec'] > 0 );
		usort( $tt, static fn( $a, $b ) => $a['red_sec'] <=> $b['red_sec'] );
		return ! $tt || (int) $item['role_type_id'] !== (int) $tt[0]['id'];
	}

	/**
	 * Groups items into agenda sections, keeping agenda order. Mirrors core.js sections().
	 *
	 * @param array $agenda Whole agenda (decides the sections).
	 * @param array $items  Items to group.
	 * @return array[] key, label, items.
	 */
	public static function sections( $agenda, $items ) {
		$labels = array(
			'meet_greet'  => __( 'Meet and Greet', 'tm-meeting-tools' ),
			'intro'       => __( 'Introduction', 'tm-meeting-tools' ),
			'speech'      => __( 'Speeches', 'tm-meeting-tools' ),
			'break'       => __( 'Break', 'tm-meeting-tools' ),
			'table_topic' => __( 'Table Topics', 'tm-meeting-tools' ),
			'feedback'    => __( 'Feedback', 'tm-meeting-tools' ),
		);
		$keys   = array();
		$main   = false;
		foreach ( $agenda as $i ) {
			$key = in_array( $i['category'], array( 'speech', 'break', 'table_topic' ), true ) ? $i['category'] : ( $main ? 'feedback' : 'intro' );
			if ( preg_match( '/meet\s*(and|&)\s*greet/i', $i['role_name'] ) ) {
				$key = 'meet_greet';
			}
			$main              = $main || ! in_array( $key, array( 'meet_greet', 'intro', 'feedback' ), true );
			$keys[ $i['id'] ] = $key;
		}
		$groups = array();
		foreach ( $items as $i ) {
			$n = count( $groups ) - 1;
			if ( $n >= 0 && $groups[ $n ]['key'] === $keys[ $i['id'] ] ) {
				$groups[ $n ]['items'][] = $i;
			} else {
				$groups[] = array(
					'key'   => $keys[ $i['id'] ],
					'label' => $labels[ $keys[ $i['id'] ] ],
					'items' => array( $i ),
				);
			}
		}
		return $groups;
	}
}
