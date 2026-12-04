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
	 * The level being worked on, as a full-width bar of its projects done. No visible label: the goal card
	 * names the goal above it.
	 *
	 * @param array $p Path progress.
	 * @return string
	 */
	public static function levels( $p ) {
		$level = $p['current_level'];
		if ( null === $level ) {
			// All five levels done: the progress details say so.
			return '';
		}
		$slots = $p['levels'][ $level ]['slots'];
		$total = count( $slots );
		$done  = count( array_filter( array_column( $slots, 'done' ) ) );
		/* translators: 1: level, 2: projects done, 3: projects in the level. */
		$alt = sprintf( __( 'Level %1$d: %2$d of %3$d projects done', 'tm-meeting-tools' ), $level, $done, $total );
		$pct = $total ? round( 100 * $done / $total ) : 0;
		return '<div class="tmmt-lvl-track" role="img" aria-label="' . esc_attr( $alt ) . '"><span class="tmmt-lvl-bar" style="width:' . (int) $pct . '%"></span></div>';
	}

	/**
	 * All speeches and roles held so far as a pie: one slice for the speeches, one per role. Pointing at
	 * (or tapping) a slice shows how often and when last (progress.js).
	 *
	 * @param array $s Summary (member row).
	 * @return string
	 */
	public static function activity( $s ) {
		$today  = current_time( 'Y-m-d' );
		$speech = array(
			'label' => __( 'Speeches', 'tm-meeting-tools' ),
			'count' => 0,
			'last'  => '',
		);
		foreach ( TMMT_Member_Data::items( $s['tm_id'] ) as $it ) {
			if ( ( $it['date'] < $today || $it['completed'] ) && ( '' !== $it['project'] || 'speaker' === $it['role'] ) ) {
				++$speech['count'];
				$speech['last'] = max( $speech['last'], $it['date'] );
			}
		}
		// The summary's roles leave out speaking and Table Topics.
		$slices = array_values( array_filter( array_merge( array( $speech ), array_values( $s['roles'] ) ), static fn( $r ) => $r['count'] > 0 ) );
		$total  = array_sum( array_column( $slices, 'count' ) );
		if ( ! $total ) {
			return '<p class="tmmt-muted">' . esc_html__( 'No speeches or roles yet.', 'tm-meeting-tools' ) . '</p>';
		}
		$paths  = '';
		$shares = '';
		$legend = '';
		$done   = 0;
		// A point on the circle, clockwise from the top.
		$at = static fn( $share ) => round( 50 + 50 * sin( 2 * M_PI * $share ), 3 ) . ' ' . round( 50 - 50 * cos( 2 * M_PI * $share ), 3 );
		foreach ( $slices as $i => $r ) {
			$colour = 'tmmt-pie-' . ( $i % 9 );
			/* translators: %d: how often. */
			$times = sprintf( _n( '%d time', '%d times', $r['count'], 'tm-meeting-tools' ), $r['count'] );
			/* translators: %s: date. */
			$last = sprintf( __( 'Last time: %s', 'tm-meeting-tools' ), TMMT_Recommend_Text::date( $r['last'] ) . ' ' . substr( $r['last'], 0, 4 ) );
			$tip  = array( $r['label'], $times, $last );
			$attr = ' class="tmmt-pie-slice ' . $colour . '" tabindex="0" role="img" aria-label="' . esc_attr( implode( ', ', $tip ) ) . '" data-slice="' . esc_attr( wp_json_encode( $tip ) ) . '"';
			// An arc can't go all the way round: a single slice is a circle.
			$paths  .= $r['count'] === $total
				? '<circle cx="50" cy="50" r="50"' . $attr . '/>'
				: '<path d="M50 50 L' . $at( $done / $total ) . ' A50 50 0 ' . ( 2 * $r['count'] > $total ? 1 : 0 ) . ' 1 ' . $at( ( $done + $r['count'] ) / $total ) . ' Z"' . $attr . '/>';
			// The share, written in the middle of the slice (a whole pie: in the centre).
			$mid     = 2 * M_PI * ( $done + $r['count'] / 2 ) / $total;
			$radius  = $r['count'] === $total ? 0 : 33;
			$shares .= '<text class="tmmt-pie-share" x="' . round( 50 + $radius * sin( $mid ), 2 ) . '" y="' . round( 50 - $radius * cos( $mid ), 2 ) . '" aria-hidden="true">' . (int) round( 100 * $r['count'] / $total ) . '%</text>';
			$legend .= '<li><span class="tmmt-key ' . $colour . '"></span>' . esc_html( $r['label'] ) . '</li>';
			$done   += $r['count'];
		}
		return '<figure class="tmmt-pie"><svg viewBox="0 0 100 100">' . $paths . $shares . '</svg><ul class="tmmt-chart-legend">' . $legend . '</ul><div class="tmmt-plot-tip" hidden></div></figure>';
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
		$out .= '<div class="tmmt-plot-tip" hidden></div></div>';
		return $out . '<div class="tmmt-plot-x" aria-hidden="true">' . $times . '</div></div>';
	}
}
