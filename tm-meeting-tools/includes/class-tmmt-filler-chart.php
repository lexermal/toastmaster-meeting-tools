<?php
/**
 * The filler chart on the progress page (plan 6.4a): all filler words per minute over time, one line for
 * speeches and one for Table Topics, so a meeting where someone did both shows two points.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Filler chart.
 */
class TMMT_Filler_Chart {

	/**
	 * Chart HTML.
	 *
	 * @param array $fillers TMMT_Summary_Parts::fillers() result.
	 * @return string
	 */
	public static function render( $fillers ) {
		if ( empty( $fillers['show_chart'] ) ) {
			return '<p class="tmmt-muted">' . esc_html__( 'The chart shows up after 3 talks with filler counts and timing.', 'tm-meeting-tools' ) . '</p>';
		}
		$kinds = array(
			'speech'       => array( 1, __( 'Speeches', 'tm-meeting-tools' ) ),
			'table_topics' => array( 2, __( 'Table Topics', 'tm-meeting-tools' ) ),
		);
		// Several talks of one kind on a day (two Table Topics answers) are averaged into one point.
		$rates = array();
		foreach ( $fillers['talks'] as $t ) {
			$rates[ $t['date'] ][ $t['kind'] ][] = $t['rate'];
		}
		ksort( $rates );
		$series = array(
			1 => array(),
			2 => array(),
		);
		$max    = 1;
		foreach ( array_values( $rates ) as $i => $day ) {
			$date = array_keys( $rates )[ $i ];
			foreach ( $day as $kind => $list ) {
				$rate = array_sum( $list ) / count( $list );
				$max  = max( $max, $rate );
				/* translators: 1: Speeches or Table Topics, 2: date, 3: fillers per minute. */
				$title                            = sprintf( __( '%1$s, %2$s: %3$s per minute', 'tm-meeting-tools' ), $kinds[ $kind ][1], TMMT_Recommend_Text::date( $date ), number_format_i18n( $rate, 1 ) );
				$series[ $kinds[ $kind ][0] ][ $i ] = array( $rate, $title );
			}
		}
		// Even, so the middle grid line is a whole number.
		$max    = (int) ( 2 * ceil( $max / 2 ) );
		$ticks  = array(
			0        => '0',
			$max / 2 => (string) ( $max / 2 ),
			$max     => (string) $max,
		);
		$legend = '';
		foreach ( $kinds as $kind ) {
			$legend .= '<li><span class="tmmt-key tmmt-key-s' . $kind[0] . '"></span>' . esc_html( $kind[1] ) . '</li>';
		}
		$chart = TMMT_Progress_Charts::line_chart( array_keys( $rates ), $series, 0, $max, $ticks, __( 'All filler words per minute, speeches and Table Topics apart', 'tm-meeting-tools' ) );
		return '<figure class="tmmt-chart-wrap">' . $chart . '<ul class="tmmt-chart-legend">' . $legend . '</ul></figure>';
	}
}
