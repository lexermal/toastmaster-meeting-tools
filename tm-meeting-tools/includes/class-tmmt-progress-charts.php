<?php
/**
 * Charts of the progress page (no library, no external request): path progress per level (HTML bars),
 * and as inline SVG speeches and roles per month, speech ratings over time (evaluator and audience as two lines, never
 * combined). Colours: the series colours of the filler chart, which read on light and dark themes; the
 * rest follows the theme tokens. Every chart has a text alternative (aria-label + a table).
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Progress charts.
 */
class TMMT_Progress_Charts {

	/** Width of the SVG coordinate system; it scales to the card. */
	const W = 340;

	/**
	 * Projects done per level as horizontal bars. HTML bars, not SVG: they keep the text size of the page
	 * at any width, where a scaled SVG would make the labels huge on a wide screen.
	 *
	 * @param array $p Path progress.
	 * @return string
	 */
	public static function levels( $p ) {
		$alt  = array();
		$rows = '';
		foreach ( $p['levels'] as $level => $l ) {
			$total = count( $l['slots'] );
			$done  = count( array_filter( array_column( $l['slots'], 'done' ) ) );
			/* translators: %d: level. */
			$name = sprintf( __( 'Level %d', 'tm-meeting-tools' ), $level );
			/* translators: 1: projects done, 2: projects in the level. */
			$count = sprintf( __( '%1$d of %2$d', 'tm-meeting-tools' ), $done, $total );
			$alt[] = $name . ': ' . $count;
			$pct   = $total ? round( 100 * $done / $total ) : 0;
			$rows .= '<li><span class="tmmt-lvl-name">' . esc_html( $name ) . '</span><span class="tmmt-lvl-track"><span class="tmmt-lvl-bar' . ( $l['complete'] ? ' tmmt-lvl-done' : '' ) . '" style="width:' . (int) $pct . '%"></span></span><span class="tmmt-lvl-count">' . esc_html( $count ) . '</span></li>';
		}
		$label = __( 'Projects done per level', 'tm-meeting-tools' ) . ': ' . implode( ', ', $alt );
		$out   = '<ul class="tmmt-levels" role="img" aria-label="' . esc_attr( $label ) . '">' . $rows . '</ul>';
		return $out . '<p class="tmmt-muted tmmt-chart-note">' . esc_html__( 'Projects with a speech at our meetings. Details in Goals & wishes.', 'tm-meeting-tools' ) . '</p>';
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
		$h      = 150;
		$top    = 12;
		$bottom = 22;
		$left   = 22;
		$slot   = ( self::W - $left ) / 12;
		$bar    = min( 9, ( $slot - 4 ) / 2 );
		$y      = static fn( $v ) => $top + ( 1 - $v / $max ) * ( $h - $top - $bottom );
		$svg    = '';
		foreach ( array_unique( array( 0, (int) ceil( $max / 2 ), $max ) ) as $v ) {
			$svg .= sprintf( '<line class="tmmt-chart-grid" x1="%d" x2="%d" y1="%.1f" y2="%.1f"/>', $left, self::W, $y( $v ), $y( $v ) );
			$svg .= sprintf( '<text class="tmmt-chart-axis" x="%d" y="%.1f" text-anchor="end">%d</text>', $left - 5, $y( $v ) + 4, $v );
		}
		$i     = 0;
		$rows  = '';
		foreach ( $months as $m => $v ) {
			$x     = $left + $i * $slot + ( $slot - 2 * $bar - 2 ) / 2;
			$ts    = strtotime( $m . '-01 12:00' );
			$label = wp_date( 'M Y', $ts );
			foreach ( array( 0, 1 ) as $s ) {
				if ( $v[ $s ] ) {
					/* translators: 1: month, 2: number of speeches. 3: number of roles. */
					$title = sprintf( 0 === $s ? _n( '%1$s: %2$d speech', '%1$s: %2$d speeches', $v[ $s ], 'tm-meeting-tools' ) : _n( '%1$s: %2$d role', '%1$s: %2$d roles', $v[ $s ], 'tm-meeting-tools' ), $label, $v[ $s ] );
					$svg  .= sprintf( '<rect class="tmmt-chart-s%d" x="%.1f" y="%.1f" width="%.1f" height="%.1f" rx="2"><title>%s</title></rect>', $s + 1, $x + $s * ( $bar + 2 ), $y( $v[ $s ] ), $bar, $y( 0 ) - $y( $v[ $s ] ), esc_html( $title ) );
				}
			}
			$svg  .= sprintf( '<text class="tmmt-chart-axis" x="%.1f" y="%d" text-anchor="middle">%s</text>', $left + ( $i + 0.5 ) * $slot, $h - 6, esc_html( wp_date( 'M', $ts ) ) );
			$rows .= '<tr><td>' . esc_html( $label ) . '</td><td>' . (int) $v[0] . '</td><td>' . (int) $v[1] . '</td></tr>';
			++$i;
		}
		$aria = __( 'Speeches and roles per month, last 12 months', 'tm-meeting-tools' );
		$out  = '<svg class="tmmt-chart" viewBox="0 0 ' . self::W . ' ' . $h . '" role="img" aria-label="' . esc_attr( $aria ) . '">' . $svg . '</svg>';
		$out .= '<ul class="tmmt-chart-legend"><li><span class="tmmt-key tmmt-key-s1"></span>' . esc_html__( 'Speeches', 'tm-meeting-tools' ) . '</li><li><span class="tmmt-key tmmt-key-s2"></span>' . esc_html__( 'Roles', 'tm-meeting-tools' ) . '</li></ul>';
		return $out . self::table( array( __( 'Month', 'tm-meeting-tools' ), __( 'Speeches', 'tm-meeting-tools' ), __( 'Roles', 'tm-meeting-tools' ) ), $rows );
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
		$h      = 160;
		$top    = 10;
		$bottom = 24;
		$left   = 22;
		$right  = 10;
		$n      = count( $points );
		$x      = static fn( $i ) => $left + ( $n > 1 ? $i * ( self::W - $left - $right ) / ( $n - 1 ) : 0 );
		$y      = static fn( $v ) => $top + ( 5 - $v ) / 4 * ( $h - $top - $bottom );
		$svg    = '';
		foreach ( array( 1, 3, 5 ) as $v ) {
			$svg .= sprintf( '<line class="tmmt-chart-grid" x1="%d" x2="%d" y1="%.1f" y2="%.1f"/>', $left, self::W - $right, $y( $v ), $y( $v ) );
			$svg .= sprintf( '<text class="tmmt-chart-axis" x="%d" y="%.1f" text-anchor="end">%d★</text>', $left - 3, $y( $v ) + 4, $v );
		}
		$svg  .= sprintf( '<text class="tmmt-chart-axis" x="%d" y="%d">%s</text>', $left, $h - 6, esc_html( TMMT_Recommend_Text::date( $points[0]['date'] ) ) );
		$svg  .= sprintf( '<text class="tmmt-chart-axis" x="%d" y="%d" text-anchor="end">%s</text>', self::W - $right, $h - 6, esc_html( TMMT_Recommend_Text::date( $points[ $n - 1 ]['date'] ) ) );
		$names = array(
			'ev' => __( 'Evaluator', 'tm-meeting-tools' ),
			'au' => __( 'Audience', 'tm-meeting-tools' ),
		);
		$s     = 1;
		foreach ( $names as $key => $name ) {
			$line = array();
			$dots = '';
			foreach ( $points as $i => $p ) {
				if ( null === $p[ $key ] ) {
					continue;
				}
				$line[] = sprintf( '%.1f,%.1f', $x( $i ), $y( $p[ $key ] ) );
				/* translators: 1: source, 2: date, 3: average stars. */
				$dots .= sprintf( '<circle class="tmmt-chart-s%d" cx="%.1f" cy="%.1f" r="4"><title>%s</title></circle>', $s, $x( $i ), $y( $p[ $key ] ), esc_html( sprintf( __( '%1$s, %2$s: %3$s stars', 'tm-meeting-tools' ), $name, TMMT_Recommend_Text::date( $p['date'] ), number_format_i18n( $p[ $key ], 1 ) ) ) );
			}
			$svg .= count( $line ) > 1 ? '<polyline class="tmmt-chart-line tmmt-chart-l' . $s . '" points="' . implode( ' ', $line ) . '"/>' : '';
			$svg .= $dots;
			++$s;
		}
		$rows = '';
		foreach ( $points as $p ) {
			$rows .= '<tr><td>' . esc_html( TMMT_Recommend_Text::date( $p['date'] ) ) . '</td><td>' . ( null === $p['ev'] ? '-' : esc_html( number_format_i18n( $p['ev'], 1 ) ) ) . '</td><td>' . ( null === $p['au'] ? '-' : esc_html( number_format_i18n( $p['au'], 1 ) ) ) . '</td></tr>';
		}
		$aria = __( 'Average stars per speech, evaluator and audience shown apart', 'tm-meeting-tools' );
		$out  = '<svg class="tmmt-chart" viewBox="0 0 ' . self::W . ' ' . $h . '" role="img" aria-label="' . esc_attr( $aria ) . '">' . $svg . '</svg>';
		$out .= '<ul class="tmmt-chart-legend"><li><span class="tmmt-key tmmt-key-s1"></span>' . esc_html__( 'Evaluator', 'tm-meeting-tools' ) . '</li><li><span class="tmmt-key tmmt-key-s2"></span>' . esc_html__( 'Audience (median)', 'tm-meeting-tools' ) . '</li></ul>';
		$out .= '<p class="tmmt-muted tmmt-chart-note">' . esc_html__( 'Average of the criteria rated, per speech.', 'tm-meeting-tools' ) . '</p>';
		return $out . self::table( array( __( 'Date', 'tm-meeting-tools' ), __( 'Evaluator', 'tm-meeting-tools' ), __( 'Audience', 'tm-meeting-tools' ) ), $rows );
	}

	/**
	 * A chart's numbers as a folded table.
	 *
	 * @param string[] $head Column headings.
	 * @param string   $rows Table rows HTML.
	 * @return string
	 */
	private static function table( $head, $rows ) {
		$th = implode( '', array_map( static fn( $h ) => '<th scope="col">' . esc_html( $h ) . '</th>', $head ) );
		return '<details class="tmmt-chart-table"><summary>' . esc_html__( 'Show as table', 'tm-meeting-tools' ) . '</summary><div class="tmmt-table-scroll"><table><thead><tr>' . $th . '</tr></thead><tbody>' . $rows . '</tbody></table></div></details>';
	}
}
