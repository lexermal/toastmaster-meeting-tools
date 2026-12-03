<?php
/**
 * Resource tips after a talk (plan 6.2, 6.4, 6.4a): one per rating source, never combining the evaluator
 * and the audience; without ratings the strongest other signal (timing, filler words, Table Topics);
 * nothing stands out → the level of the next project. Topics sent in the last 2 recaps and topics without
 * resources are skipped. Pure, like TMMT_Recommend.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Tip rules.
 */
class TMMT_Recommend_Tips {

	/**
	 * Rating criterion => topics in order; the first one with resources is used. Well Supported has its
	 * own topic but falls back to Clarity / organizing (plan 6.4).
	 */
	const CRITERION_TOPICS = array(
		'clarity'            => array( 'clarity' ),
		'vocal_variety'      => array( 'vocal_variety' ),
		'eye_contact'        => array( 'eye_contact' ),
		'gestures'           => array( 'gestures' ),
		'audience_awareness' => array( 'audience_awareness' ),
		'comfort_level'      => array( 'confidence' ),
		'interest'           => array( 'interest' ),
		'well_supported'     => array( 'well_supported', 'clarity' ),
	);

	/**
	 * Resource tips after the latest talk: one per rating source (never combined); without ratings the
	 * strongest other signal; nothing stands out → the level of the next project.
	 *
	 * @param array $in Input.
	 * @return array tips (source, reason, criterion, topic, resource, detail), praise (type, ...).
	 */
	public static function tips( $in ) {
		$in     = array_merge( TMMT_Recommend::defaults(), (array) $in );
		$talk   = $in['latest_talk'];
		$tips   = array();
		$praise = array();
		if ( ! $talk ) {
			return array(
				'tips'   => array(),
				'praise' => array(),
			);
		}
		$filler = isset( $talk['filler'] ) ? $talk['filler'] : null;
		$drop   = self::filler_drop( $filler );
		if ( $drop ) {
			$praise[] = array( 'type' => 'fillers_dropped' ) + $drop;
		}
		if ( $filler && ! empty( $filler['word_of_day_used'] ) ) {
			$praise[] = array(
				'type' => 'word_of_day',
				'word' => $filler['word_of_day_used'],
			);
		}

		if ( 'speech' === $talk['kind'] ) {
			$ev = self::lowest( isset( $talk['evaluator'] ) ? $talk['evaluator'] : array(), $in );
			$au = self::lowest( isset( $talk['audience'] ) ? $talk['audience'] : array(), $in );
			if ( $ev && $au && $ev['topic'] === $au['topic'] ) {
				$tips[] = self::tip( 'both', 'lowest_rating', $ev['topic'], $in, array( 'criterion' => $ev['criterion'] ) );
			} else {
				if ( $ev ) {
					$tips[] = self::tip( 'evaluator', 'lowest_rating', $ev['topic'], $in, array( 'criterion' => $ev['criterion'] ) );
				}
				if ( $au ) {
					$tips[] = self::tip( 'audience', 'lowest_rating', $au['topic'], $in, array( 'criterion' => $au['criterion'] ) );
				}
			}
		}
		if ( ! $tips ) {
			$other = self::other_signal( $talk, $drop, $in );
			if ( $other ) {
				$tips[] = $other;
			}
		}
		return array(
			'tips'   => $tips,
			'praise' => $praise,
		);
	}

	/**
	 * The lowest-rated criterion of one source. A tie goes to the criterion whose topic was not in the
	 * last 2 recaps, else the first in rubric order. The chosen topic must have resources and must not be
	 * in the last 2 recaps, otherwise this source gives no tip.
	 *
	 * @param array<string,int> $stars Criterion => stars.
	 * @param array             $in    Input.
	 * @return array|null criterion, topic.
	 */
	private static function lowest( $stars, $in ) {
		$stars = array_filter( (array) $stars, static fn( $n ) => (int) $n >= 1 );
		if ( ! $stars ) {
			return null;
		}
		$min  = min( $stars );
		$ties = array();
		foreach ( array_keys( self::CRITERION_TOPICS ) as $key ) {
			if ( isset( $stars[ $key ] ) && (int) $stars[ $key ] === (int) $min ) {
				$ties[ $key ] = self::criterion_topic( $key, $in );
			}
		}
		$pick = null;
		foreach ( $ties as $key => $topic ) {
			if ( ! in_array( $topic, $in['recent_topics'], true ) ) {
				$pick = $key;
				break;
			}
		}
		if ( null === $pick ) {
			$pick = array_key_first( $ties );
		}
		$topic = $ties[ $pick ];
		return self::usable( $topic, $in ) ? array(
			'criterion' => $pick,
			'topic'     => $topic,
		) : null;
	}

	/**
	 * Topic of a criterion: the first in its chain that has resources (else the first).
	 *
	 * @param string $criterion Criterion key.
	 * @param array  $in        Input.
	 * @return string
	 */
	private static function criterion_topic( $criterion, $in ) {
		foreach ( self::CRITERION_TOPICS[ $criterion ] as $topic ) {
			if ( ! empty( $in['resources'][ $topic ] ) ) {
				return $topic;
			}
		}
		return self::CRITERION_TOPICS[ $criterion ][0];
	}

	/**
	 * A topic can be recommended: the club has resources for it and it was not in the last 2 recaps.
	 *
	 * @param string $topic Topic.
	 * @param array  $in    Input.
	 * @return bool
	 */
	private static function usable( $topic, $in ) {
		return ! empty( $in['resources'][ $topic ] ) && ! in_array( $topic, $in['recent_topics'], true );
	}

	/**
	 * One tip with its resource (rotation: the first one not sent to this member yet).
	 *
	 * @param string $source evaluator|audience|both|timing|fillers|impromptu|level.
	 * @param string $reason Reason code.
	 * @param string $topic  Topic.
	 * @param array  $in     Input.
	 * @param array  $detail Extra data (criterion, top word, rates ...).
	 * @return array
	 */
	private static function tip( $source, $reason, $topic, $in, $detail = array() ) {
		return array(
			'source'    => $source,
			'reason'    => $reason,
			'criterion' => isset( $detail['criterion'] ) ? $detail['criterion'] : null,
			'topic'     => $topic,
			'resource'  => TMMT_Resources::pick( isset( $in['resources'][ $topic ] ) ? $in['resources'][ $topic ] : array(), $in['sent_resource_ids'] ),
			'detail'    => $detail,
		);
	}

	/**
	 * Fillers per minute dropped against the average of the last 3 talks (praise instead of a tip).
	 *
	 * @param array|null $filler rate, prev_rates.
	 * @return array|null from, to.
	 */
	private static function filler_drop( $filler ) {
		if ( ! $filler || ! isset( $filler['rate'] ) || empty( $filler['prev_rates'] ) ) {
			return null;
		}
		$prev = array_slice( array_values( $filler['prev_rates'] ), -3 );
		$avg  = array_sum( $prev ) / count( $prev );
		// Rounded first, so "down from 1.2 to 1.2" can never be shown.
		if ( round( $filler['rate'], 1 ) < round( $avg, 1 ) ) {
			return array(
				'from' => round( $avg, 1 ),
				'to'   => round( $filler['rate'], 1 ),
			);
		}
		return null;
	}

	/**
	 * Tip from timing or filler words; for Table Topics the filler rule first, else Impromptu speaking;
	 * nothing stands out → the level of the next project.
	 *
	 * @param array      $talk Latest talk.
	 * @param array|null $drop Filler drop (then no filler tip).
	 * @param array      $in   Input.
	 * @return array|null
	 */
	private static function other_signal( $talk, $drop, $in ) {
		$signals = array();
		$verdict = isset( $talk['verdict'] ) ? $talk['verdict'] : null;
		if ( 'over' === $verdict ) {
			$signals[] = array( 'timing', 'over_time', 'preparation', array() );
		} elseif ( 'under' === $verdict ) {
			$signals[] = array( 'timing', 'under_time', 'clarity', array() );
		}
		$filler = isset( $talk['filler'] ) ? $talk['filler'] : null;
		if ( ! $drop && $filler && isset( $filler['rate'], $filler['club_median'] ) && null !== $filler['club_median'] && $filler['rate'] > $filler['club_median'] ) {
			list( $topic, $word ) = self::filler_topic( isset( $filler['counts'] ) ? $filler['counts'] : array() );
			$f                    = array(
				'fillers',
				'fillers_high',
				$topic,
				array(
					'top_word' => $word,
					'rate'     => round( $filler['rate'], 1 ),
					'median'   => round( $filler['club_median'], 1 ),
				),
			);
			// Table Topics: the filler rule comes before timing.
			if ( 'table_topics' === $talk['kind'] ) {
				array_unshift( $signals, $f );
			} else {
				$signals[] = $f;
			}
		}
		if ( 'table_topics' === $talk['kind'] ) {
			$signals[] = array( 'impromptu', 'impromptu', 'impromptu', array() );
		}
		$level     = $in['path'] && $in['path']['progress']['next'] ? $in['path']['progress']['next']['level'] : 1;
		$signals[] = array( 'level', 'level', 'level_' . $level, array( 'level' => $level ) );
		foreach ( $signals as list( $source, $reason, $topic, $detail ) ) {
			if ( self::usable( $topic, $in ) ) {
				return self::tip( $source, $reason, $topic, $in, $detail );
			}
		}
		return null;
	}

	/**
	 * Topic from the most used filler word (6.4a): um/ah/er → pausing; so/and → pausing (transitions);
	 * like/you know → filler words; repeat → preparation & practice.
	 *
	 * @param array<string,int> $counts Word => count.
	 * @return array{0:string,1:string} Topic, top word.
	 */
	public static function filler_topic( $counts ) {
		$counts = array_filter( array_map( 'intval', (array) $counts ) );
		if ( ! $counts ) {
			return array( 'filler_words', '' );
		}
		arsort( $counts );
		$word = (string) array_key_first( $counts );
		$map  = array(
			'um'     => 'pausing',
			'ah'     => 'pausing',
			'er'     => 'pausing',
			'so'     => 'pausing',
			'and'    => 'pausing',
			'repeat' => 'preparation',
		);
		return array( isset( $map[ $word ] ) ? $map[ $word ] : 'filler_words', $word );
	}
}
