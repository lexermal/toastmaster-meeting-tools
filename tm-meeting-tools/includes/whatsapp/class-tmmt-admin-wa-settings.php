<?php
/**
 * wp-admin, Meeting Tools > Settings: the Green API access data. What is saved here wins over the
 * GREEN_API_* constants of wp-config.php. The token is never sent back to the browser.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * WhatsApp settings.
 */
class TMMT_Admin_WA_Settings {

	/** Hooks. */
	public static function init() {
		add_action( 'admin_post_tmmt_wa_api', array( __CLASS__, 'handle_save' ) );
	}

	/** The section on the settings page. */
	public static function section() {
		$saved  = (array) get_option( TMMT_WA_Client::OPTION, array() );
		$fields = array(
			'url'      => array( __( 'API URL', 'tm-meeting-tools' ), 'url', 'https://1234.api.greenapi.com' ),
			'instance' => array( __( 'Instance ID', 'tm-meeting-tools' ), 'text', '' ),
			'token'    => array( __( 'API token', 'tm-meeting-tools' ), 'password', '' ),
		);
		echo '<details class="tmmt-advanced"><summary>' . esc_html__( 'Advanced', 'tm-meeting-tools' ) . '</summary>';
		echo '<h2>' . esc_html__( 'WhatsApp service (Green API)', 'tm-meeting-tools' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'WhatsApp offers no free, simple way for a website to post polls in a normal group or to read the votes. Green API is an outside service that does this: it links to your WhatsApp number like WhatsApp Web, posts the announcements and polls for this site, and tells the site who voted for which role. Without it, the WhatsApp feature cannot work. The free plan is enough for most clubs.', 'tm-meeting-tools' ) . '</p>';
		echo '<p class="description">' . esc_html__( 'To set it up, create an instance at console.green-api.com, copy its three values here, then connect your number above.', 'tm-meeting-tools' ) . '</p>';
		printf( '<form method="post" action="%s"><input type="hidden" name="action" value="tmmt_wa_api">', esc_url( admin_url( 'admin-post.php' ) ) );
		wp_nonce_field( 'tmmt_wa_api' );
		echo '<table class="form-table" role="presentation">';
		foreach ( $fields as $key => list( $label, $type, $hint ) ) {
			$value = 'token' === $key ? '' : (string) ( $saved[ $key ] ?? '' );
			if ( empty( $saved[ $key ] ) && '' !== TMMT_WA_Client::credential( $key ) ) {
				$hint = __( 'Set in wp-config.php', 'tm-meeting-tools' );
			} elseif ( 'token' === $key && ! empty( $saved[ $key ] ) ) {
				$hint = __( 'Saved. Leave empty to keep it.', 'tm-meeting-tools' );
			}
			printf(
				'<tr><th scope="row"><label for="tmmt-wa-%1$s">%2$s</label></th><td><input type="%3$s" id="tmmt-wa-%1$s" name="%1$s" class="regular-text" value="%4$s" placeholder="%5$s" autocomplete="%6$s"></td></tr>',
				esc_attr( $key ),
				esc_html( $label ),
				esc_attr( $type ),
				esc_attr( $value ),
				esc_attr( $hint ),
				'token' === $key ? 'new-password' : 'off'
			);
		}
		echo '</table>';
		submit_button( __( 'Save WhatsApp access', 'tm-meeting-tools' ) );
		echo '</form></details>';
	}

	/** Saves. Another instance may be another account: its groups and the chosen group no longer count. */
	public static function handle_save() {
		TMMT_Admin::guard( 'tmmt_wa_api' );
		$post  = array_map( 'sanitize_text_field', array_filter( wp_unslash( $_POST ), 'is_scalar' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		$back  = TMMT_Admin::settings_url( 'whatsapp' );
		$saved = (array) get_option( TMMT_WA_Client::OPTION, array() );
		$new   = array(
			'url'      => esc_url_raw( $post['url'] ?? '', array( 'https' ) ),
			'instance' => preg_replace( '/\D/', '', $post['instance'] ?? '' ),
			'token'    => preg_replace( '/[^A-Za-z0-9]/', '', $post['token'] ?? '' ),
		);
		if ( '' === $new['url'] && ! empty( $post['url'] ) ) {
			TMMT_Admin::back( $back, new WP_Error( 'tmmt_wa_url', __( 'The API URL must start with https://. Nothing was saved.', 'tm-meeting-tools' ) ) );
		}
		// The token is never shown, so an empty field keeps it. Clearing the other two removes all.
		if ( '' === $new['token'] && ( '' !== $new['url'] || '' !== $new['instance'] ) ) {
			$new['token'] = (string) ( $saved['token'] ?? '' );
		}
		$before = TMMT_WA_Client::instance_id();
		update_option( TMMT_WA_Client::OPTION, array_filter( $new ), false );
		if ( TMMT_WA_Client::instance_id() !== $before ) {
			TMMT_WA_Sync::clear();
			TMMT_WA::set( array( 'group' => '', 'group_name' => '', 'state' => '' ) );
		}
		TMMT_Admin::back( $back, __( 'WhatsApp access saved.', 'tm-meeting-tools' ) );
	}
}
