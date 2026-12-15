<?php
/**
 * What a meeting's role poll offers: the open roles of the synced agenda.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Poll options.
 */
class TMMT_WA_Options {

	const MAX_OPTIONS = 12;
	const NOT_POLLED  = '/table ?topics? (volunteer|speaker)|meet (and|&) greet|president.{0,3}s intro|club business/i';

	/**
	 * Agenda slots of a meeting as easy-Speak knows them (an introduction and a report line are one).
	 *
	 * @param int $meeting_id Meeting.
	 * @return array[] item, slot, name, category, tm_id, person_name.
	 */
	public static function slots( $meeting_id ) {
		$out = array();
		foreach ( TMMT_Meetings::items( $meeting_id ) as $i ) {
			if ( '' === $i['es_role_item_id'] || 'break' === $i['category'] ) {
				continue;
			}
			$key = $i['es_role_item_id'] . ':' . $i['slot'];
			if ( isset( $out[ $key ] ) ) {
				continue;
			}
			$out[ $key ] = array(
				'item'        => $i['es_role_item_id'],
				'slot'        => $i['slot'],
				'name'        => trim( preg_replace( '/ (Introduction|Report)$/', '', $i['role_name'] ) ),
				'category'    => $i['category'],
				'tm_id'       => $i['tm_id'],
				'person_name' => $i['person_name'],
			);
		}
		return $out;
	}

	/**
	 * speaker, evaluator (any free slot of these will do) or slot (that very one).
	 *
	 * @param array $s Slot.
	 * @return string
	 */
	public static function kind_of( $s ) {
		if ( 'speech' === $s['category'] ) {
			return 'speaker';
		}
		// easy-Speak is always in English; "General Evaluator" is a role of its own.
		return preg_match( '/^(speech )?evaluator$/i', $s['name'] ) ? 'evaluator' : 'slot';
	}

	/**
	 * Poll options for the open roles: speakers are one choice and so are evaluators.
	 *
	 * @param array $meeting Meeting row.
	 * @return array[] label, kind, item, slot, name.
	 */
	public static function options( $meeting ) {
		$speakers   = (int) $meeting['open_speech_slots'];
		$evaluators = false;
		$roles      = array();
		foreach ( self::slots( (int) $meeting['id'] ) as $s ) {
			if ( '' !== $s['tm_id'] || '' !== $s['person_name'] || preg_match( self::NOT_POLLED, $s['name'] ) ) {
				continue;
			}
			$kind = self::kind_of( $s );
			if ( 'evaluator' === $kind ) {
				$evaluators = true;
			} elseif ( 'slot' === $kind ) {
				$roles[] = $s;
			}
		}
		$out = array();
		if ( $speakers > 0 ) {
			/* translators: %d: free slots. */
			$out[] = array( 'label' => sprintf( _n( 'Speaker (%d slot available)', 'Speaker (%d slots available)', $speakers, 'tm-meeting-tools' ), $speakers ), 'kind' => 'speaker', 'name' => __( 'Speaker', 'tm-meeting-tools' ) );
		}
		if ( $evaluators ) {
			$out[] = array( 'label' => __( 'Evaluator (mention for whom)', 'tm-meeting-tools' ), 'kind' => 'evaluator', 'name' => __( 'Evaluator', 'tm-meeting-tools' ) );
		}
		$seen = array();
		foreach ( $roles as $s ) {
			$seen[ $s['name'] ] = ( $seen[ $s['name'] ] ?? 0 ) + 1;
			// Labels must differ: a vote comes back as the label.
			$label = $seen[ $s['name'] ] > 1 ? $s['name'] . ' ' . $seen[ $s['name'] ] : $s['name'];
			$out[] = array( 'label' => $label, 'kind' => 'slot', 'item' => $s['item'], 'slot' => $s['slot'], 'name' => $label );
		}
		return array_slice( $out, 0, self::MAX_OPTIONS );
	}
}
