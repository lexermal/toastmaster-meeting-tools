<?php
/**
 * Pieces of the member summary that are calculated from already loaded data: filler rates and the
 * chart series, roles held with "days since", the speech list of a path and the latest talk for the
 * tips. No database access except the live ratings of the latest speech.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Summary calculations.
 */
class TMMT_Summary_Parts {

	/** The filler chart needs this many talks with data (plan 6.4a). */
	const CHART_MIN_TALKS = 3;

	/**
	 * Whole days from one date to another.
	 *
	 * @param string $from Y-m-d.
	 * @param string $to   Y-m-d.
	 * @return int
	 */
	public static function days( $from, $to ) {
		return (int) round( ( strtotime( $to ) - strtotime( $from ) ) / DAY_IN_SECONDS );
	}

	/**
	 * Filler words of the member's talks: rate per minute per talk, the top 3 words and their per-minute
	 * series for the chart (speeches and Table Topics apart), the club medians.
	 *
	 * @param array[] $talks   TMMT_Member_Data::talks() of the member, oldest first.
	 * @param array   $medians Club medians per kind.
	 * @return array talks (item_id, date, kind, rate, total, minutes, counts), top3, series (word => [rate per talk]),
	 *               club_median, show_chart.
	 */
	public static function fillers( $talks, $medians ) {
		$words = tmmt_filler_words();
		$list  = array();
		$sum   = array();
		foreach ( $talks as $t ) {
			$rate = TMMT_Member_Data::filler_rate( $t );
			if ( null === $rate ) {
				continue;
			}
			// Only real filler words: the Word of the Day is counted too, but using it is good.
			$counts = array_intersect_key( (array) $t['counts'], array_flip( $words ) );
			foreach ( $counts as $w => $n ) {
				$sum[ $w ] = ( isset( $sum[ $w ] ) ? $sum[ $w ] : 0 ) + $n;
			}
			$list[] = array(
				'item_id' => $t['item_id'],
				'date'    => $t['date'],
				'kind'    => $t['kind'],
				'rate'    => round( $rate, 2 ),
				'total'   => $t['total'],
				'minutes' => round( $t['duration'] / 60, 1 ),
				'counts'  => array_filter( $counts ),
			);
		}
		$sum = array_filter( $sum );
		arsort( $sum );
		$top3   = array_slice( array_keys( $sum ), 0, 3 );
		$series = array();
		foreach ( $top3 as $w ) {
			$series[ $w ] = array_map( static fn( $t ) => round( ( isset( $t['counts'][ $w ] ) ? $t['counts'][ $w ] : 0 ) / max( 0.1, $t['minutes'] ), 2 ), $list );
		}
		return array(
			'talks'       => $list,
			'top3'        => $top3,
			'series'      => $series,
			'club_median' => array_map( static fn( $m ) => null === $m ? null : round( $m, 2 ), $medians ),
			'show_chart'  => count( $list ) >= self::CHART_MIN_TALKS,
		);
	}

	/**
	 * Roles held, per role: how often, when last, days since. Speaker and Table Topics are left out (they
	 * have their own sections).
	 *
	 * @param array[] $history Role history (date, role, meeting_id).
	 * @param string  $today   Y-m-d.
	 * @return array<string,array> role => label, count, last, days_since.
	 */
	public static function roles( $history, $today ) {
		$out = array();
		foreach ( $history as $h ) {
			if ( in_array( $h['role'], array( 'speaker', 'table_topic' ), true ) ) {
				continue;
			}
			$r = isset( $out[ $h['role'] ] ) ? $out[ $h['role'] ] : array(
				'label' => TMMT_Role_Ladder::label( $h['role'] ),
				'count' => 0,
				'last'  => null,
			);
			++$r['count'];
			$r['last']          = $h['date'];
			$r['days_since']    = self::days( $h['date'], $today );
			$out[ $h['role'] ] = $r;
		}
		uasort( $out, static fn( $a, $b ) => strcmp( $b['last'], $a['last'] ) );
		return $out;
	}

	/**
	 * The speeches of one path for the page, newest first, with timing and filler rate.
	 *
	 * @param array[] $speech_items Past speech items (TMMT_Member_Data::items()).
	 * @param string  $path_id      Path.
	 * @param array   $talk_by_item Talks by agenda item ID.
	 * @return array[] item_id, meeting_id, date, title, project, part, level, source, duration, green, red, verdict, filler_rate.
	 */
	public static function path_speeches( $speech_items, $path_id, $talk_by_item ) {
		$out = array();
		foreach ( $speech_items as $s ) {
			if ( TMMT_Pathways::path_id( $s['path'] ) !== $path_id ) {
				continue;
			}
			list( $name, $part ) = TMMT_Pathways::parse_project( $s['project'] );
			$talk                = isset( $talk_by_item[ $s['item_id'] ] ) ? $talk_by_item[ $s['item_id'] ] : null;
			$timed               = $talk && $talk['duration'];
			$rate                = $talk ? TMMT_Member_Data::filler_rate( $talk ) : null;
			$out[]               = array(
				'item_id'     => $s['item_id'],
				'meeting_id'  => $s['meeting_id'],
				'date'        => $s['date'],
				'title'       => $s['title'],
				'project'     => $name,
				'part'        => $part,
				// Speeches imported before the sync derived levels have none stored.
				'level'       => null !== $s['level'] ? $s['level'] : TMMT_Pathways::level_for( $s['path'], $s['project'] ),
				'source'      => $s['source'],
				'duration'    => $timed ? $talk['duration'] : null,
				'green'       => $timed ? $talk['green'] : null,
				'red'         => $timed ? $talk['red'] : null,
				'verdict'     => $timed ? tmmt_timing_verdict( $talk['duration'], $talk['green'], $talk['red'] ) : null,
				'filler_rate' => null === $rate ? null : round( $rate, 2 ),
			);
		}
		return array_reverse( $out );
	}

	/**
	 * Table Topics answers, newest first.
	 *
	 * @param array[] $talks Member talks.
	 * @return array[] item_id, date, duration, verdict, filler_rate, fillers.
	 */
	public static function table_topics( $talks ) {
		$out = array();
		foreach ( $talks as $t ) {
			if ( 'table_topics' !== $t['kind'] ) {
				continue;
			}
			$rate  = TMMT_Member_Data::filler_rate( $t );
			$out[] = array(
				'item_id'     => $t['item_id'],
				'date'        => $t['date'],
				'duration'    => $t['duration'],
				'verdict'     => $t['duration'] && $t['green'] ? tmmt_timing_verdict( $t['duration'], $t['green'], $t['red'] ) : null,
				'filler_rate' => null === $rate ? null : round( $rate, 2 ),
				'fillers'     => $t['total'],
			);
		}
		return array_reverse( $out );
	}

	/**
	 * The member's latest talk as input for the tips: ratings (speech), timing verdict, filler rate against
	 * the club median and the last 3 talks before it, Word of the Day used.
	 *
	 * @param array[] $talks   Member talks, oldest first.
	 * @param array   $medians Club medians.
	 * @return array|null kind, date, item_id, evaluator, audience, verdict, filler.
	 */
	public static function latest_talk( $talks, $medians ) {
		if ( ! $talks ) {
			return null;
		}
		$last = end( $talks );
		// A speech beats a Table Topics answer of the same meeting (those come later on the agenda): only the
		// speech has the evaluator's and audience's ratings.
		foreach ( $talks as $t ) {
			if ( 'speech' === $t['kind'] && $t['date'] === $last['date'] ) {
				$last = $t;
			}
		}
		$prev = array();
		foreach ( $talks as $t ) {
			// Only talks before it: the same evening's Table Topics answer may come after the speech.
			if ( $t['item_id'] === $last['item_id'] ) {
				break;
			}
			$rate = TMMT_Member_Data::filler_rate( $t );
			if ( null !== $rate ) {
				$prev[] = $rate;
			}
		}
		$rate   = TMMT_Member_Data::filler_rate( $last );
		$wod    = $last['word_of_day'];
		$filler = null === $rate ? null : array(
			'rate'             => $rate,
			'counts'           => array_intersect_key( (array) $last['counts'], array_flip( tmmt_filler_words() ) ),
			'prev_rates'       => array_slice( $prev, -3 ),
			'club_median'      => $medians[ $last['kind'] ],
			'word_of_day_used' => '' !== $wod && ! empty( $last['counts'][ $wod ] ) ? $wod : null,
		);
		$ratings = 'speech' === $last['kind'] ? TMMT_Member_Data::ratings( $last['item_id'] ) : null;
		return array(
			'kind'      => $last['kind'],
			'date'      => $last['date'],
			'item_id'   => $last['item_id'],
			'evaluator' => $ratings ? $ratings['evaluator'] : array(),
			'audience'  => $ratings ? $ratings['audience'] : array(),
			'verdict'   => $last['duration'] && $last['green'] ? tmmt_timing_verdict( $last['duration'], $last['green'], $last['red'] ) : null,
			'filler'    => $filler,
		);
	}
}
