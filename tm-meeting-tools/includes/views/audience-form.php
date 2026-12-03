<?php
/**
 * Anonymous audience feedback form. Submitted by assets/js/feedback.js to the submit-feedback ability.
 *
 * Variables: $meeting (array with agenda), $back (show a Back button to the agenda).
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

$tmmt_speakers = array();
foreach ( $meeting['agenda'] as $tmmt_item ) {
	if ( '' !== $tmmt_item['person_name'] && 'speech' === $tmmt_item['category'] ) {
		$tmmt_speakers[] = $tmmt_item;
	}
}
$tmmt_fid = 'tmmt-af-' . (int) $meeting['id'] . '-' . wp_rand( 100, 999 );
?>
<form class="tmmt-form tmmt-audience-form" data-meeting="<?php echo esc_attr( $meeting['id'] ); ?>" novalidate>
	<input type="hidden" name="nonce" value="<?php echo esc_attr( wp_create_nonce( 'tmmt_audience' ) ); ?>">
	<?php // Honeypot: hidden from people, bots fill it in. ?>
	<div class="tmmt-hp" aria-hidden="true">
		<label for="<?php echo esc_attr( $tmmt_fid ); ?>-website"><?php esc_html_e( 'Website', 'tm-meeting-tools' ); ?></label>
		<input type="text" id="<?php echo esc_attr( $tmmt_fid ); ?>-website" name="website" tabindex="-1" autocomplete="off">
	</div>

	<label class="tmmt-label" for="<?php echo esc_attr( $tmmt_fid ); ?>-who"><?php esc_html_e( 'Speaker', 'tm-meeting-tools' ); ?></label>
	<select class="tmmt-input" id="<?php echo esc_attr( $tmmt_fid ); ?>-who" name="agenda_item_id" required>
		<option value="" disabled selected hidden><?php esc_html_e( 'Choose a speaker', 'tm-meeting-tools' ); ?></option>
		<?php foreach ( $tmmt_speakers as $tmmt_n => $tmmt_item ) : ?>
			<?php /* translators: %d: speaker number in tonight's order. */ ?>
			<option value="<?php echo esc_attr( $tmmt_item['id'] ); ?>"><?php
				// &#45; not "-": wptexturize would turn " - " into an en dash.
				echo esc_html( sprintf( __( 'Speaker %d', 'tm-meeting-tools' ), $tmmt_n + 1 ) ) . ' &#45; ' . esc_html( $tmmt_item['person_name'] . ( '' !== $tmmt_item['speech_title'] ? ' (' . $tmmt_item['speech_title'] . ')' : '' ) );
			?></option>
		<?php endforeach; ?>
	</select>

	<label class="tmmt-label" for="<?php echo esc_attr( $tmmt_fid ); ?>-great"><?php esc_html_e( 'What did they do great?', 'tm-meeting-tools' ); ?></label>
	<textarea class="tmmt-input" id="<?php echo esc_attr( $tmmt_fid ); ?>-great" name="went_well" rows="4" maxlength="5000"></textarea>

	<label class="tmmt-label" for="<?php echo esc_attr( $tmmt_fid ); ?>-potential"><?php esc_html_e( 'Where do they have potential?', 'tm-meeting-tools' ); ?></label>
	<textarea class="tmmt-input" id="<?php echo esc_attr( $tmmt_fid ); ?>-potential" name="potential" rows="4" maxlength="5000"></textarea>

	<?php
	// Optional stars on the evaluation form's criteria. Four show at once (phones), the rest under "More".
	$tmmt_criteria = TMMT_Ratings::criteria();
	$tmmt_star_row = static function ( $key, $label ) use ( $tmmt_fid ) {
		$legend = $tmmt_fid . '-r-' . $key;
		echo '<fieldset class="tmmt-rate-row" role="radiogroup" aria-labelledby="' . esc_attr( $legend ) . '"><legend id="' . esc_attr( $legend ) . '">' . esc_html( $label ) . '</legend><span class="tmmt-rate-stars">';
		for ( $n = 1; $n <= 5; $n++ ) {
			$id = $legend . '-' . $n;
			/* translators: %d: number of stars, 1 to 5. */
			$text = sprintf( __( '%d of 5 stars', 'tm-meeting-tools' ), $n );
			echo '<input type="radio" class="tmmt-rate-input" id="' . esc_attr( $id ) . '" name="rating[' . esc_attr( $key ) . ']" value="' . esc_attr( $n ) . '">';
			echo '<label for="' . esc_attr( $id ) . '" title="' . esc_attr( $text ) . '"><span aria-hidden="true">★</span><span class="tmmt-sr">' . esc_html( $text ) . '</span></label>';
		}
		echo '</span></fieldset>';
	};
	?>
	<div class="tmmt-rate">
		<p class="tmmt-label"><?php esc_html_e( 'Rate the speech (optional)', 'tm-meeting-tools' ); ?></p>
		<p class="tmmt-muted tmmt-rate-hint"><?php esc_html_e( '1 star: needs work, 5 stars: excellent. Tap a star again to clear it.', 'tm-meeting-tools' ); ?></p>
		<?php
		foreach ( TMMT_Ratings::FIRST as $tmmt_key ) {
			$tmmt_star_row( $tmmt_key, $tmmt_criteria[ $tmmt_key ] );
		}
		?>
		<details class="tmmt-rate-more">
			<summary><?php esc_html_e( 'More', 'tm-meeting-tools' ); ?></summary>
			<?php
			foreach ( array_diff_key( $tmmt_criteria, array_flip( TMMT_Ratings::FIRST ) ) as $tmmt_key => $tmmt_label ) {
				$tmmt_star_row( $tmmt_key, $tmmt_label );
			}
			?>
		</details>
	</div>

	<p class="tmmt-msg" role="status" aria-live="polite"></p>
	<div class="tmmt-form-actions">
		<?php if ( ! empty( $back ) ) : ?>
			<a class="tmmt-btn" href="#agenda"><?php esc_html_e( 'Back', 'tm-meeting-tools' ); ?></a>
		<?php endif; ?>
		<button type="submit" class="tmmt-btn tmmt-btn--primary"><?php esc_html_e( 'Send feedback', 'tm-meeting-tools' ); ?></button>
	</div>
	<noscript><p><?php esc_html_e( 'This form needs JavaScript.', 'tm-meeting-tools' ); ?></p></noscript>
</form>
