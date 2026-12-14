<?php
/**
 * wp-admin, on the Settings page: the texts of the meeting preparation e-mails.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Preparation e-mail texts.
 */
class TMMT_Admin_Prep {

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_post_tmmt_save_prep_templates', array( __CLASS__, 'handle_save' ) );
	}

	/**
	 * Settings section.
	 */
	public static function settings_section() {
		$labels = TMMT_Email_Settings::email_types();
		?>
		<h2><?php esc_html_e( 'Meeting preparation e-mails: texts', 'tm-meeting-tools' ); ?></h2>
		<p class="description"><?php esc_html_e( 'A blank line starts a new paragraph, "## " a heading and "- " a list item. A line whose placeholder has nothing to show is left out; an empty list takes its whole paragraph with it, and the heading if nothing else is under it.', 'tm-meeting-tools' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="tmmt_save_prep_templates">
			<?php wp_nonce_field( 'tmmt_save_prep_templates' ); ?>
			<table class="form-table" role="presentation">
				<?php
				foreach ( TMMT_Prep_Templates::placeholders() as $type => $placeholders ) :
					$text = TMMT_Prep_Templates::get( $type );
					?>
					<tr>
						<th scope="row"><?php echo esc_html( $labels[ $type ] ); ?></th>
						<td>
							<p><label for="tmmt-subject-<?php echo esc_attr( $type ); ?>"><?php esc_html_e( 'Subject', 'tm-meeting-tools' ); ?></label><br>
								<input type="text" id="tmmt-subject-<?php echo esc_attr( $type ); ?>" name="subject[<?php echo esc_attr( $type ); ?>]" class="large-text" value="<?php echo esc_attr( $text['subject'] ); ?>"></p>
							<p><label for="tmmt-body-<?php echo esc_attr( $type ); ?>"><?php esc_html_e( 'Text', 'tm-meeting-tools' ); ?></label><br>
								<textarea id="tmmt-body-<?php echo esc_attr( $type ); ?>" name="body[<?php echo esc_attr( $type ); ?>]" class="large-text code" rows="18"><?php echo esc_textarea( $text['body'] ); ?></textarea></p>
							<ul>
								<?php foreach ( $placeholders as $name => $what ) : ?>
									<li><code>{<?php echo esc_html( $name ); ?>}</code> <?php echo esc_html( $what ); ?></li>
								<?php endforeach; ?>
							</ul>
							<button type="submit" class="button" name="reset" value="<?php echo esc_attr( $type ); ?>"><?php esc_html_e( 'Reset to default', 'tm-meeting-tools' ); ?></button>
						</td>
					</tr>
				<?php endforeach; ?>
			</table>
			<?php submit_button( __( 'Save e-mail texts', 'tm-meeting-tools' ) ); ?>
		</form>
		<?php
	}

	/**
	 * Saves the section; "Reset to default" drops one e-mail's own text.
	 */
	public static function handle_save() {
		TMMT_Admin::guard( 'tmmt_save_prep_templates' );
		$post  = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- cleaned in save().
		$reset = isset( $post['reset'] ) ? sanitize_key( $post['reset'] ) : '';
		foreach ( array_keys( TMMT_Prep_Templates::defaults() ) as $type ) {
			$subject = $type !== $reset && isset( $post['subject'][ $type ] ) ? (string) $post['subject'][ $type ] : '';
			$body    = $type !== $reset && isset( $post['body'][ $type ] ) ? (string) $post['body'][ $type ] : '';
			TMMT_Prep_Templates::save( $type, $subject, $body );
		}
		TMMT_Admin::back( TMMT_Admin::settings_url( 'emails' ), __( 'E-mail texts saved.', 'tm-meeting-tools' ) );
	}
}
