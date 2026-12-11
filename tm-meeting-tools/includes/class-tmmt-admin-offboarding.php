<?php
/**
 * wp-admin: the "Offboarding reminders" block on the Settings page (below "E-mails and member
 * progress").
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Offboarding settings admin.
 */
class TMMT_Admin_Offboarding {

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_post_tmmt_save_offboarding', array( __CLASS__, 'handle_save' ) );
	}

	/**
	 * Stage names and what each e-mail asks for, shown next to the stage.
	 *
	 * @return array<int,array{0:string,1:string}>
	 */
	private static function stages() {
		return array(
			1 => array( __( '1. Encourage', 'tm-meeting-tools' ), __( 'The member is marked drifting. The e-mail asks to reach out personally and invite them back.', 'tm-meeting-tools' ) ),
			2 => array( __( '2. Check in', 'tm-meeting-tools' ), __( 'The e-mail asks for a conversation about the reasons and the options: a break (pause date), coming less often, another club or a supporter role.', 'tm-meeting-tools' ) ),
			3 => array( __( '3. Inactive', 'tm-meeting-tools' ), __( 'The member is marked inactive. The e-mail asks for a final conversation, a thank-you, staying in touch (with their consent) and keeping the door open, then to set them inactive in easy-Speak.', 'tm-meeting-tools' ) ),
		);
	}

	/**
	 * Settings block, shown on the Settings page.
	 */
	public static function settings_section() {
		$settings = TMMT_Offboarding_Settings::get();
		$labels   = TMMT_Offboarding_Settings::recipient_labels();
		?>
		<h2 id="tmmt-offboarding"><?php esc_html_e( 'Offboarding reminders', 'tm-meeting-tools' ); ?></h2>
		<p class="description"><?php esc_html_e( 'When a member keeps missing meetings, different board members get reminders to keep the member engaged in the club and to be clear about where their relationship with the club stands. This gives the member a more professional impression and keeps the connection friendly. A meeting counts as missed once officers have closed it in easy-Speak, or 7 days after it.', 'tm-meeting-tools' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="tmmt_save_offboarding">
			<?php wp_nonce_field( 'tmmt_save_offboarding' ); ?>
			<?php foreach ( self::stages() as $stage => list( $name, $help ) ) : ?>
				<?php
				$s    = $settings[ $stage ];
				$base = 'stage[' . $stage . ']';
				$id   = 'tmmt-offboarding-' . $stage;
				?>
				<div class="tmmt-ob-card">
					<h3><?php echo esc_html( $name ); ?></h3>
					<p class="description"><?php echo esc_html( $help ); ?></p>
					<p><label for="<?php echo esc_attr( $id ); ?>"><?php esc_html_e( 'After missing', 'tm-meeting-tools' ); ?></label>
						<input type="number" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $base ); ?>[meetings]" min="1" step="1" class="small-text tmmt-ob-number" value="<?php echo esc_attr( $s['meetings'] ); ?>" required>
						<?php esc_html_e( 'meetings in a row', 'tm-meeting-tools' ); ?></p>
					<p><?php esc_html_e( 'Send to:', 'tm-meeting-tools' ); ?>
						<?php foreach ( $labels as $key => $label ) : ?>
							<label class="tmmt-inline-check"><input type="checkbox" name="<?php echo esc_attr( $base ); ?>[recipients][]" value="<?php echo esc_attr( $key ); ?>" <?php checked( in_array( $key, $s['recipients'], true ) ); ?>> <?php echo esc_html( $label ); ?></label>
						<?php endforeach; ?>
					</p>
				</div>
			<?php endforeach; ?>
			<style>
				.tmmt-ob-card { background: #fff; border: 1px solid #c3c4c7; border-radius: 4px; padding: 4px 16px 8px; margin: 12px 0; max-width: 760px; }
				.tmmt-ob-card h3 { margin: 12px 0 4px; }
			</style>
			<script>
				// Each number may only sit between its neighbours (previous + 1, next - 1), so the order 1 < 2 < 3 holds
				// while typing; the server checks it again on save.
				( function () {
					var inputs = document.querySelectorAll( '.tmmt-ob-number' );
					function limits() {
						inputs.forEach( function ( input, i ) {
							var prev = inputs[ i - 1 ], next = inputs[ i + 1 ];
							input.min = prev && prev.value ? parseInt( prev.value, 10 ) + 1 : 1;
							if ( next && next.value ) { input.max = parseInt( next.value, 10 ) - 1; } else { input.removeAttribute( 'max' ); }
						} );
					}
					inputs.forEach( function ( input ) { input.addEventListener( 'input', limits ); } );
					limits();
				}() );
			</script>
			<p class="description"><?php esc_html_e( 'Tick nobody to switch this reminder off. The member is still marked drifting or inactive.', 'tm-meeting-tools' ); ?></p>
			<?php submit_button( __( 'Save offboarding reminders', 'tm-meeting-tools' ) ); ?>
		</form>
		<?php
	}

	/**
	 * Saves the block.
	 */
	public static function handle_save() {
		TMMT_Admin::guard( 'tmmt_save_offboarding' );
		$post  = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- numbers cast, recipients matched against a fixed list.
		$in    = isset( $post['stage'] ) && is_array( $post['stage'] ) ? $post['stage'] : array();
		$input = array();
		foreach ( array( 1, 2, 3 ) as $stage ) {
			$s               = isset( $in[ $stage ] ) && is_array( $in[ $stage ] ) ? $in[ $stage ] : array();
			$input[ $stage ] = array(
				'meetings'   => isset( $s['meetings'] ) ? absint( $s['meetings'] ) : 0,
				'recipients' => isset( $s['recipients'] ) ? array_map( 'strval', (array) $s['recipients'] ) : array(),
			);
			// No separate on/off box: a reminder with nobody ticked is off. Unticked checkboxes are not posted at all.
			$input[ $stage ]['enabled'] = ! empty( $input[ $stage ]['recipients'] );
		}
		$res = TMMT_Offboarding_Settings::save( $input );
		TMMT_Admin::back( admin_url( 'admin.php?page=tmmt-settings#tmmt-offboarding' ), is_wp_error( $res ) ? $res : __( 'Offboarding reminders saved.', 'tm-meeting-tools' ) );
	}
}
