<?php
/**
 * Charts of the progress page (no library, no external request): path progress and speeches and roles
 * per month (HTML bars), and as inline SVG speech ratings over time (evaluator and audience as two lines, never
 * combined). Colours: the series colours of the filler chart, which read on light and dark themes; the
 * rest follows the theme tokens. Every chart has a text alternative (aria-label).
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Progress charts.
 */
class TMMT_Progress_Charts {


	/**
	 * The level being worked on, as a bar of its projects done. Finished and untouched levels are left
	 * out; when none is half done, the current level shows with an empty bar. HTML bars, not SVG: they
	 * keep the text size of the page at any width.
	 *
	 * @param array $p Path progress.
	 * @return string
	 */
	public static function levels( $p ) {
		$count = static fn( $l ) => count( array_filter( array_column( $l['slots'], 'done' ) ) );
		$show  = array_filter( $p['levels'], static fn( $l ) => $count( $l ) > 0 && ! $l['complete'] );
		if ( ! $show && null !== $p['current_level'] ) {
			$show = array( $p['current_level'] => $p['levels'][ $p['current_level'] ] );
		}
		if ( ! $show ) {
			// All five levels done: the text below the chart says so.
			return '';
		}
		$rows = '';
		foreach ( $show as $level => $l ) {
			$total = count( $l['slots'] );
			$done  = $count( $l );
			/* translators: %d: level. */
			$name = sprintf( __( 'Level %d', 'tm-meeting-tools' ), $level );
			/* translators: 1: level, 2: projects done, 3: projects in the level. */
			$alt   = sprintf( __( '%1$s: %2$d of %3$d projects done', 'tm-meeting-tools' ), $name, $done, $total );
			$pct   = $total ? round( 100 * $done / $total ) : 0;
			$rows .= '<li role="img" aria-label="' . esc_attr( $alt ) . '"><span class="tmmt-lvl-name">' . esc_html( $name ) . '</span><span class="tmmt-lvl-track"><span class="tmmt-lvl-bar" style="width:' . (int) $pct . '%"></span></span></li>';
		}
		return '<ul class="tmmt-levels">' . $rows . '</ul>';
	}

	/**
	 * Speeches and roles per month, the last 12 months, as grouped columns.
	 *
	 * @param string $tm_id Member.
	 * @return string
	 */
	public static function activity( $tm_id ) {
		$today  = current_time( 'Y-m-d' );
		$months = array();
		$first  = strtotime( wp_date( 'Y-m-01', strtotime( $today . ' 12:00' ) ) . ' 12:00 -11 months' );
		for ( $i = 0; $i < 12; $i++ ) {
			$months[ wp_date( 'Y-m', strtotime( '+' . $i . ' months', $first ) ) ] = array( 0, 0 );
		}
		$seen = array();
		foreach ( TMMT_Member_Data::items( $tm_id ) as $it ) {
			$m = substr( $it['date'], 0, 7 );
			if ( ! isset( $months[ $m ] ) || ( $it['date'] > $today && ! $it['completed'] ) ) {
				continue;
			}
			$speech = '' !== $it['project'] || 'speaker' === $it['role'];
			if ( ! $speech && ! $it['role'] ) {
				continue;
			}
			// A role with two agenda points (Timekeeper introduction + report) counts once per meeting.
			$k = $it['meeting_id'] . ':' . ( $speech ? 'speech' . $it['item_id'] : $it['role'] );
			if ( isset( $seen[ $k ] ) || 'table_topic' === $it['role'] ) {
				continue;
			}
			$seen[ $k ] = true;
			++$months[ $m ][ $speech ? 0 : 1 ];
		}
		$max = max( 1, max( array_map( 'max', $months ) ) );
		if ( ! array_sum( array_map( 'array_sum', $months ) ) ) {
			return '<p class="tmmt-muted">' . esc_html__( 'No speeches or roles in the last 12 months yet.', 'tm-meeting-tools' ) . '</p>';
		}
		$cols = '';
		foreach ( $months as $m => $v ) {
			$ts = strtotime( $m . '-01 12:00' );
			/* translators: 1: month, 2: speeches, 3: roles. */
			$alt  = sprintf( __( '%1$s: speeches %2$d, roles %3$d', 'tm-meeting-tools' ), wp_date( 'M Y', $ts ), $v[0], $v[1] );
			$bars = '';
			foreach ( array( 0, 1 ) as $i ) {
				$bars .= '<span class="tmmt-col-bar tmmt-key-s' . ( $i + 1 ) . '" style="height:' . (int) round( 100 * $v[ $i ] / $max ) . '%">' . ( $v[ $i ] ? '<span aria-hidden="true">' . (int) $v[ $i ] . '</span>' : '' ) . '</span>';
			}
			$cols .= '<li role="img" aria-label="' . esc_attr( $alt ) . '" title="' . esc_attr( $alt ) . '"><span class="tmmt-col-bars">' . $bars . '</span><span class="tmmt-col-month" aria-hidden="true">' . esc_html( wp_date( 'M', $ts ) ) . '</span></li>';
		}
		$out = '<ul class="tmmt-columns">' . $cols . '</ul>';
		return $out . '<ul class="tmmt-chart-legend"><li><span class="tmmt-key tmmt-key-s1"></span>' . esc_html__( 'Speeches', 'tm-meeting-tools' ) . '</li><li><span class="tmmt-key tmmt-key-s2"></span>' . esc_html__( 'Roles', 'tm-meeting-tools' ) . '</li></ul>';
	}

	/**
	 * Speech ratings over time: per speech the evaluator's average stars and the audience's average
	 * median stars, as two separate lines.
	 *
	 * @param string $tm_id Member.
	 * @return string
	 */
	public static function ratings( $tm_id ) {
		$points = array();
		foreach ( TMMT_Member_Data::talks( $tm_id ) as $t ) {
			if ( 'speech' !== $t['kind'] ) {
				continue;
			}
			$r   = TMMT_Member_Data::ratings( $t['item_id'] );
			$avg = static fn( $list ) => $list ? array_sum( $list ) / count( $list ) : null;
			$ev  = $avg( array_map( 'intval', (array) $r['evaluator'] ) );
			$au  = $avg( array_map( 'intval', (array) $r['audience'] ) );
			if ( null !== $ev || null !== $au ) {
				$points[] = array(
					'date' => $t['date'],
					'ev'   => $ev,
					'au'   => $au,
				);
			}
		}
		if ( count( $points ) < 2 ) {
			return '<p class="tmmt-muted">' . esc_html__( 'The chart shows up after 2 speeches with ratings. Each meeting\'s ratings are in Meetings.', 'tm-meeting-tools' ) . '</p>';
		}
		$dates  = array();
		$series = array(
			1 => array(),
			2 => array(),
		);
		$names  = array(
			1 => array( 'ev', __( 'Evaluator', 'tm-meeting-tools' ) ),
			2 => array( 'au', __( 'Audience', 'tm-meeting-tools' ) ),
		);
		foreach ( $points as $i => $p ) {
			$dates[] = $p['date'];
			foreach ( $names as $s => $name ) {
				if ( null !== $p[ $name[0] ] ) {
					/* translators: %s: average stars. */
					$series[ $s ][ $i ] = array( $p[ $name[0] ], sprintf( __( '%s stars', 'tm-meeting-tools' ), number_format_i18n( $p[ $name[0] ], 1 ) ) );
				}
			}
		}
		$aria = __( 'Average stars per speech, evaluator and audience shown apart', 'tm-meeting-tools' );
		$out  = self::line_chart(
			$dates,
			$series,
			1,
			5,
			array(
				1 => '1★',
				3 => '3★',
				5 => '5★',
			),
			$aria,
			array_combine( array_keys( $names ), array_column( $names, 1 ) )
		);
		$out .= '<ul class="tmmt-chart-legend"><li><span class="tmmt-key tmmt-key-s1"></span>' . esc_html__( 'Evaluator', 'tm-meeting-tools' ) . '</li><li><span class="tmmt-key tmmt-key-s2"></span>' . esc_html__( 'Audience (median)', 'tm-meeting-tools' ) . '</li></ul>';
		$out .= '<p class="tmmt-muted tmmt-chart-note">' . esc_html__( 'Average of the criteria rated, per speech.', 'tm-meeting-tools' ) . '</p>';
		return $out;
	}

	/**
	 * A line chart as wide as its card. Positions are percentages instead of one scaled viewBox, so the
	 * text and dots keep their size on a phone and on a wide screen. Every point in time is labelled, and
	 * progress.js shows all values of the one nearest the pointer (data-tip).
	 *
	 * @param string[] $dates  X axis, one position per entry (Y-m-d).
	 * @param array    $series Colour number (1 or 2) => date index => [value, value as text].
	 * @param float    $min    Lowest Y.
	 * @param float    $max    Highest Y.
	 * @param array    $ticks  Y value => label.
	 * @param string   $aria   Description.
	 * @param array    $names  Colour number => series name.
	 * @return string
	 */
	public static function line_chart( $dates, $series, $min, $max, $ticks, $aria, $names ) {
		$n    = count( $dates );
		$x    = static fn( $i ) => round( $n > 1 ? 100 * $i / ( $n - 1 ) : 50, 2 );
		$y    = static fn( $v ) => round( 100 * ( $max - $v ) / ( $max - $min ), 2 );
		$grid = '';
		$axis = '';
		foreach ( $ticks as $v => $label ) {
			$grid .= '<line class="tmmt-chart-grid" x1="0" x2="100%" y1="' . $y( $v ) . '%" y2="' . $y( $v ) . '%"/>';
			$axis .= '<span style="top:' . $y( $v ) . '%">' . esc_html( $label ) . '</span>';
		}
		$lines = '';
		$dots  = '';
		foreach ( $series as $s => $points ) {
			$line = array();
			foreach ( $points as $i => $p ) {
				$line[] = $x( $i ) . ',' . $y( $p[0] );
				$dots  .= '<circle class="tmmt-chart-s' . (int) $s . '" cx="' . $x( $i ) . '%" cy="' . $y( $p[0] ) . '%" r="4"/>';
			}
			$lines .= count( $line ) > 1 ? '<polyline class="tmmt-chart-line tmmt-chart-l' . (int) $s . '" vector-effect="non-scaling-stroke" points="' . implode( ' ', $line ) . '"/>' : '';
		}
		$tip   = array();
		$times = '';
		foreach ( array_values( $dates ) as $i => $date ) {
			$label = TMMT_Recommend_Text::date( $date );
			$rows  = array();
			foreach ( $names as $s => $name ) {
				$rows[] = array( $s, $name, isset( $series[ $s ][ $i ] ) ? $series[ $s ][ $i ][1] : '–' );
			}
			$tip[]  = array(
				'x'    => $x( $i ),
				'date' => $label,
				'rows' => $rows,
			);
			$times .= '<span style="left:' . $x( $i ) . '%">' . esc_html( $label ) . '</span>';
		}
		$out = '<div class="tmmt-plot" role="img" aria-label="' . esc_attr( $aria ) . '" data-tip="' . esc_attr( wp_json_encode( $tip ) ) . '"><div class="tmmt-plot-y" aria-hidden="true">' . $axis . '</div>';
		// polyline takes no percentages: the lines get their own stretched 100 x 100 box.
		$out .= '<div class="tmmt-plot-box"><svg class="tmmt-plot-area" width="100%" height="100%">' . $grid . '<svg width="100%" height="100%" viewBox="0 0 100 100" preserveAspectRatio="none" overflow="visible">' . $lines . '</svg>' . $dots . '</svg>';
		$out .= '<span class="tmmt-plot-guide" hidden></span><div class="tmmt-plot-tip" hidden></div></div>';
		return $out . '<div class="tmmt-plot-x" aria-hidden="true">' . $times . '</div></div>';
	}
}
