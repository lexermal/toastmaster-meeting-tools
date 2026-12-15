<?php
/**
 * wp-admin, Meeting Tools > Settings > Speeches: the two switches for what the plugin changes on
 * easy-Speak by itself.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Speech settings.
 */
class TMMT_Admin_Speeches {

	/** Hooks. */
	public static function init() {
		add_action( 'admin_post_tmmt_speeches', array( __CLASS__, 'handle_save' ) );
	}

	/** The section on the settings page. */
	public static function section() {
		$switches = array(
			'order' => array(
				__( 'Order speakers by experience', 'tm-meeting-tools' ),
				__( 'The least experienced member speaks first (Pathways level, then speeches in that path, then who signed up first). Speakers are moved on easy-Speak, each evaluator moves with their speaker, and the WhatsApp group is told who moved.', 'tm-meeting-tools' ),
			),
			'queue' => array(
				__( 'Schedule speech requests from easy-Speak', 'tm-meeting-tools' ),
				__( 'Requested speeches are put into the next meeting with fewer than 4 speeches, oldest request first, not before the member\'s first preferred date. Only for members with "Booking roles" switched on.', 'tm-meeting-tools' ),
			),
		);
		// tmmt-wa: the class the dark mode styles hang on.
		echo '<div class="tmmt-wa"><h2>' . esc_html__( 'Speeches', 'tm-meeting-tools' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'A speech taken in the WhatsApp poll or with "Take this role" always goes to the next meeting with fewer than 4 speeches. The two switches below let the plugin change easy-Speak on its own as well.', 'tm-meeting-tools' ) . '</p>';
		printf( '<form method="post" action="%s"><input type="hidden" name="action" value="tmmt_speeches">', esc_url( admin_url( 'admin-post.php' ) ) );
		wp_nonce_field( 'tmmt_speeches' );
		foreach ( $switches as $key => list( $label, $hint ) ) {
			printf(
				'<p><label><input type="checkbox" name="%1$s" value="1" %2$s> <strong>%3$s</strong></label></p><p class="description">%4$s</p>',
				esc_attr( $key ),
				checked( TMMT_Speeches::on( $key ), true, false ),
				esc_html( $label ),
				esc_html( $hint )
			);
		}
		submit_button( __( 'Save', 'tm-meeting-tools' ) );
		echo '</form></div>';
	}

	/** Saves the switches. */
	public static function handle_save() {
		TMMT_Admin::guard( 'tmmt_speeches' );
		update_option(
			TMMT_Speeches::OPTION,
			array(
				'order' => ! empty( $_POST['order'] ), // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
				'queue' => ! empty( $_POST['queue'] ), // phpcs:ignore WordPress.Security.NonceVerification.Missing
			),
			false
		);
		TMMT_Admin::back( TMMT_Admin::settings_url( 'speeches' ), __( 'Settings saved.', 'tm-meeting-tools' ) );
	}
}
