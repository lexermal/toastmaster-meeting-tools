<?php
/**
 * The filler chart on the progress page (plan 6.4a): fillers per minute per talk over time, the member's
 * top 3 filler words and the total; speeches as circles, Table Topics as squares. Inline SVG, no library,
 * no external request. Every point has a hover title, and the same numbers are in a table below.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Filler chart.
 */
class TMMT_Filler_Chart {

	/** Categorical series colors in fixed order (one per top word); the total uses the text color. */
	const COLORS = array( '#257de0', '#f47230', '#00a888' );

	/**
	 * Chart HTML.
	 *
	 * @param array $fillers TMMT_Summary_Parts::fillers() result.
	 * @return string
	 */
	public static function render( $fillers ) {
		$talks = $fillers['talks'];
		if ( empty( $fillers['show_chart'] ) ) {
			return '<p class="tmmt-muted">' . esc_html__( 'The chart shows up after 3 talks with filler counts and timing.', 'tm-meeting-tools' ) . '</p>';
		}
		$w      = 340;
		$h      = 180;
		$left   = 34;
		$right  = 10;
		$top    = 10;
		$bottom = 28;
		$series = array( '__total' => array_column( $talks, 'rate' ) ) + $fillers['series'];
		$max    = max( 1, (float) max( array_map( 'max', $series ) ) );
		$max    = ceil( $max );
		$n      = count( $talks );
		$x      = static fn( $i ) => $left + ( $n > 1 ? $i * ( $w - $left - $right ) / ( $n - 1 ) : ( $w - $left - $right ) / 2 );
		$y      = static fn( $v ) => $top + ( 1 - $v / $max ) * ( $h - $top - $bottom );
		$label  = __( 'Filler words per minute per talk', 'tm-meeting-tools' );

		$svg = '<svg class="tmmt-chart" viewBox="0 0 ' . $w . ' ' . $h . '" role="img" aria-label="' . esc_attr( $label ) . '">';
		// Recessive grid: three lines with their values.
		foreach ( array( 0, $max / 2, $max ) as $v ) {
			$svg .= sprintf( '<line class="tmmt-chart-grid" x1="%d" x2="%d" y1="%.1f" y2="%.1f"/>', $left, $w - $right, $y( $v ), $y( $v ) );
			$svg .= sprintf( '<text class="tmmt-chart-axis" x="%d" y="%.1f" text-anchor="end">%s</text>', $left - 6, $y( $v ) + 4, esc_html( number_format_i18n( $v, $v < 10 && floor( $v ) != $v ? 1 : 0 ) ) ); // phpcs:ignore Universal.Operators.StrictComparisons
		}
		$svg .= sprintf( '<text class="tmmt-chart-axis" x="%d" y="%d">%s</text>', $left, $h - 8, esc_html( TMMT_Recommend_Text::date( $talks[0]['date'] ) ) );
		$svg .= sprintf( '<text class="tmmt-chart-axis" x="%d" y="%d" text-anchor="end">%s</text>', $w - $right, $h - 8, esc_html( TMMT_Recommend_Text::date( $talks[ $n - 1 ]['date'] ) ) );

		$i = 0;
		foreach ( $fillers['series'] as $word => $values ) {
			$svg .= self::line( $values, $x, $y, 'stroke:' . self::COLORS[ $i ], 'tmmt-chart-line' );
			++$i;
		}
		$svg .= self::line( $series['__total'], $x, $y, '', 'tmmt-chart-line tmmt-chart-total' );
		foreach ( $talks as $k => $t ) {
			/* translators: 1: date, 2: fillers per minute. */
			$title = sprintf( __( '%1$s: %2$s per minute', 'tm-meeting-tools' ), TMMT_Recommend_Text::date( $t['date'] ), number_format_i18n( $t['rate'], 1 ) );
			$cx    = $x( $k );
			$cy    = $y( $t['rate'] );
			$svg  .= 'speech' === $t['kind']
				? sprintf( '<circle class="tmmt-chart-dot" cx="%.1f" cy="%.1f" r="4.5"><title>%s</title></circle>', $cx, $cy, esc_html( $title ) )
				: sprintf( '<rect class="tmmt-chart-dot" x="%.1f" y="%.1f" width="9" height="9" rx="1.5"><title>%s</title></rect>', $cx - 4.5, $cy - 4.5, esc_html( $title ) );
		}
		$svg .= '</svg>';

		$legend = '<ul class="tmmt-chart-legend"><li><span class="tmmt-key tmmt-key-total"></span>' . esc_html__( 'All filler words', 'tm-meeting-tools' ) . '</li>';
		$i      = 0;
		foreach ( array_keys( $fillers['series'] ) as $word ) {
			$legend .= '<li><span class="tmmt-key" style="background:' . esc_attr( self::COLORS[ $i++ ] ) . '"></span>' . esc_html( '"' . $word . '"' ) . '</li>';
		}
		$legend .= '<li><span class="tmmt-key-dot"></span>' . esc_html__( 'Speech', 'tm-meeting-tools' ) . '</li><li><span class="tmmt-key-square"></span>' . esc_html__( 'Table Topics', 'tm-meeting-tools' ) . '</li></ul>';

		return '<figure class="tmmt-chart-wrap">' . $svg . $legend . self::table( $fillers ) . '</figure>';
	}

	/**
	 * Polyline of one series.
	 *
	 * @param float[]  $values Values per talk.
	 * @param callable $x      Index to x.
	 * @param callable $y      Value to y.
	 * @param string   $style  Inline style.
	 * @param string   $class  Class.
	 * @return string
	 */
	private static function line( $values, $x, $y, $style, $class ) {
		$points = array();
		foreach ( array_values( $values ) as $i => $v ) {
			$points[] = sprintf( '%.1f,%.1f', $x( $i ), $y( $v ) );
		}
		return '<polyline class="' . esc_attr( $class ) . '"' . ( $style ? ' style="' . esc_attr( $style ) . '"' : '' ) . ' points="' . implode( ' ', $points ) . '"/>';
	}

	/**
	 * The chart's numbers as a table (screen readers, and anyone who prefers numbers).
	 *
	 * @param array $fillers Fillers.
	 * @return string
	 */
	private static function table( $fillers ) {
		$out  = '<details class="tmmt-chart-table"><summary>' . esc_html__( 'Show as table', 'tm-meeting-tools' ) . '</summary><div class="tmmt-table-scroll"><table><thead><tr><th scope="col">' . esc_html__( 'Date', 'tm-meeting-tools' ) . '</th><th scope="col">' . esc_html__( 'Talk', 'tm-meeting-tools' ) . '</th><th scope="col">' . esc_html__( 'All', 'tm-meeting-tools' ) . '</th>';
		foreach ( array_keys( $fillers['series'] ) as $word ) {
			$out .= '<th scope="col">' . esc_html( $word ) . '</th>';
		}
		$out .= '</tr></thead><tbody>';
		foreach ( $fillers['talks'] as $k => $t ) {
			$out .= '<tr><td>' . esc_html( TMMT_Recommend_Text::date( $t['date'] ) ) . '</td><td>' . esc_html( 'speech' === $t['kind'] ? __( 'Speech', 'tm-meeting-tools' ) : __( 'Table Topics', 'tm-meeting-tools' ) ) . '</td><td>' . esc_html( number_format_i18n( $t['rate'], 1 ) ) . '</td>';
			foreach ( $fillers['series'] as $values ) {
				$out .= '<td>' . esc_html( number_format_i18n( $values[ $k ], 1 ) ) . '</td>';
			}
			$out .= '</tr>';
		}
		return $out . '</tbody></table></div><p class="tmmt-muted">' . esc_html__( 'Per minute of speaking time.', 'tm-meeting-tools' ) . '</p></details>';
	}
}
