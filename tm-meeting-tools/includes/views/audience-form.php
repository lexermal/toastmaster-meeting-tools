<?php
/**
 * Anonymous audience feedback form. Submitted by assets/js/feedback.js to the submit-feedback ability.
 *
 * Variables: $meeting (array with agenda), $back (inside the meeting page: Back and Send go to the agenda).
 *
 * Shows a list of the speeches until one is chosen (the agenda's "Give Feedback" button chooses it
 * directly), then the form for that one speech.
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

	<input type="hidden" name="agenda_item_id" value="">

	<p class="tmmt-msg" data-fb-thanks role="status" aria-live="polite"></p>

	<?php // Shown when no speech is chosen yet (e.g. the QR code form). feedback.js keeps the list fresh. ?>
	<div class="tmmt-fb-pick">
		<p class="tmmt-label"><?php esc_html_e( 'Which speech is your feedback for?', 'tm-meeting-tools' ); ?></p>
		<ul class="tmmt-fb-speeches">
			<?php foreach ( $tmmt_speakers as $tmmt_item ) : ?>
				<li><button type="button" class="tmmt-fb-speech" data-item="<?php echo esc_attr( $tmmt_item['id'] ); ?>" data-name="<?php echo esc_attr( $tmmt_item['person_name'] ); ?>" data-title="<?php echo esc_attr( $tmmt_item['speech_title'] ); ?>"><span class="tmmt-fb-speech-name"><?php echo esc_html( $tmmt_item['person_name'] ); ?></span><?php if ( '' !== $tmmt_item['speech_title'] ) : ?><span class="tmmt-fb-speech-title"><?php echo esc_html( $tmmt_item['speech_title'] ); ?></span><?php endif; ?></button></li>
			<?php endforeach; ?>
		</ul>
		<p class="tmmt-empty"<?php echo $tmmt_speakers ? ' hidden' : ''; ?>><?php esc_html_e( 'There are no speeches on the agenda yet.', 'tm-meeting-tools' ); ?></p>
		<?php if ( ! empty( $back ) ) : ?>
			<div class="tmmt-form-actions"><a class="tmmt-btn" href="#agenda"><?php esc_html_e( 'Back', 'tm-meeting-tools' ); ?></a></div>
		<?php endif; ?>
	</div>

	<div class="tmmt-fb-fields" hidden>
		<?php /* translators: %s: speaker name. The name is filled in by feedback.js. */ ?>
		<h2 class="tmmt-fb-head"><?php echo wp_kses( sprintf( __( 'Feedback for %s', 'tm-meeting-tools' ), '<span class="tmmt-fb-name"></span>' ), array( 'span' => array( 'class' => true ) ) ); ?></h2>
		<p class="tmmt-fb-title"></p>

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
			<?php // Inside the meeting page Back goes to the agenda; on its own it goes back to the list of speeches. ?>
			<?php if ( ! empty( $back ) ) : ?>
				<a class="tmmt-btn" href="#agenda"><?php esc_html_e( 'Back', 'tm-meeting-tools' ); ?></a>
			<?php else : ?>
				<button type="button" class="tmmt-btn" data-fb-back><?php esc_html_e( 'Back', 'tm-meeting-tools' ); ?></button>
			<?php endif; ?>
			<button type="submit" class="tmmt-btn tmmt-btn--primary"><?php esc_html_e( 'Send feedback', 'tm-meeting-tools' ); ?></button>
		</div>
	</div>
	<noscript><p><?php esc_html_e( 'This form needs JavaScript.', 'tm-meeting-tools' ); ?></p></noscript>
</form>
