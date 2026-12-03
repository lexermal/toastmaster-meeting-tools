<?php
/**
 * wp-admin: member list (name, Toastmasters ID, membership; the mentor is read-only, from easy-Speak).
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Members admin.
 */
class TMMT_Admin_Members {

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_post_tmmt_save_members', array( __CLASS__, 'handle_save' ) );
	}

	/**
	 * Page: one editable table, a New row at the bottom, Remove per row.
	 */
	public static function page() {
		$members = TMMT_Members::all();
		?>
		<div class="wrap tmmt-admin">
			<h1><?php esc_html_e( 'Members', 'tm-meeting-tools' ); ?></h1>
			<p class="description"><?php esc_html_e( 'Feature flags: e-mails and bookings in easy-Speak only happen for members ticked here (and only when the e-mail is switched on in Settings). Try a feature with your own account first, then tick more members.', 'tm-meeting-tools' ); ?></p>
			<p class="description"><?php /* translators: %d: number of days. */ echo esc_html( sprintf( __( 'Members who are not seen in a meeting for %d days are removed automatically (paused members are kept; change it in Settings). The Toastmasters ID is the tmclub.eu user ID.', 'tm-meeting-tools' ), tmmt_member_inactive_days() ) ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="tmmt_save_members">
				<?php wp_nonce_field( 'tmmt_save_members' ); ?>
				<?php // Pressing Enter submits the first submit button in the form; without this it would be a "Remove" button. ?>
				<button type="submit" class="tmmt-default-submit" tabindex="-1" aria-hidden="true"><?php esc_html_e( 'Save members', 'tm-meeting-tools' ); ?></button>
				<div class="tmmt-table-wrap">
				<table class="widefat striped tmmt-members">
					<thead><tr>
						<th><?php esc_html_e( 'Name', 'tm-meeting-tools' ); ?></th>
						<th><?php esc_html_e( 'Toastmasters ID', 'tm-meeting-tools' ); ?></th>
						<th><?php esc_html_e( 'Membership', 'tm-meeting-tools' ); ?></th>
						<th><?php esc_html_e( 'Paused until', 'tm-meeting-tools' ); ?></th>
						<th><?php esc_html_e( 'Mentor', 'tm-meeting-tools' ); ?></th>
						<th><?php esc_html_e( 'Last synced', 'tm-meeting-tools' ); ?></th>
						<th><?php esc_html_e( 'Try out (feature flags)', 'tm-meeting-tools' ); ?></th>
						<th><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'tm-meeting-tools' ); ?></span></th>
					</tr></thead>
					<tbody>
					<?php foreach ( $members as $m ) : ?>
						<?php $n = 'members[' . $m['id'] . ']'; ?>
						<tr>
							<td><input type="text" class="regular-text" name="<?php echo esc_attr( $n ); ?>[name]" value="<?php echo esc_attr( $m['name'] ); ?>" required aria-label="<?php esc_attr_e( 'Name', 'tm-meeting-tools' ); ?>"></td>
							<td><input type="text" name="<?php echo esc_attr( $n ); ?>[tm_id]" value="<?php echo esc_attr( $m['tm_id'] ); ?>" maxlength="30" aria-label="<?php esc_attr_e( 'Toastmasters ID', 'tm-meeting-tools' ); ?>"></td>
							<?php self::membership_cells( $n, $m ); ?>
							<td><?php echo esc_html( $m['last_synced_at'] ? mysql2date( get_option( 'date_format' ), $m['last_synced_at'] ) : '–' ); ?></td>
							<td><?php self::flag_boxes( $n, $m ); ?></td>
							<td><button type="submit" class="button-link tmmt-delete" name="remove" value="<?php echo esc_attr( $m['id'] ); ?>" onclick="return confirm(this.dataset.confirm)" data-confirm="<?php esc_attr_e( 'Remove this member? Meetings keep the name.', 'tm-meeting-tools' ); ?>"><?php esc_html_e( 'Remove', 'tm-meeting-tools' ); ?></button></td>
						</tr>
					<?php endforeach; ?>
						<tr class="tmmt-new-row">
							<td><input type="text" class="regular-text" name="new[name]" placeholder="<?php esc_attr_e( 'New member', 'tm-meeting-tools' ); ?>" aria-label="<?php esc_attr_e( 'Name', 'tm-meeting-tools' ); ?>"></td>
							<td><input type="text" name="new[tm_id]" maxlength="30" aria-label="<?php esc_attr_e( 'Toastmasters ID', 'tm-meeting-tools' ); ?>"></td>
							<?php self::membership_cells( 'new', array() ); ?>
							<td></td>
							<td></td>
							<td></td>
						</tr>
					</tbody>
				</table>
				</div>
				<?php submit_button( __( 'Save members', 'tm-meeting-tools' ) ); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Labels of the feature flags.
	 *
	 * @return array<string,string>
	 */
	public static function flag_labels() {
		return array(
			'email_recap'       => __( 'Meeting recap e-mail', 'tm-meeting-tools' ),
			'email_first_role'  => __( 'First-time role e-mail', 'tm-meeting-tools' ),
			'email_goals'       => __( 'Goal e-mail', 'tm-meeting-tools' ),
			'email_mentor'      => __( 'E-mails about mentees (as mentor)', 'tm-meeting-tools' ),
			'email_forgot_link' => __( 'Forgot-link e-mail', 'tm-meeting-tools' ),
			'take_role'         => __( '"Take this role" button', 'tm-meeting-tools' ),
		);
	}

	/**
	 * One checkbox per feature flag. The hidden field tells the save that the boxes were on the form,
	 * since unticked checkboxes are not posted at all.
	 *
	 * @param string $n Field name prefix.
	 * @param array  $m Member.
	 */
	private static function flag_boxes( $n, $m ) {
		echo '<input type="hidden" name="' . esc_attr( $n ) . '[flags_shown]" value="1"><div class="tmmt-flags">';
		foreach ( self::flag_labels() as $flag => $label ) {
			printf(
				'<label><input type="checkbox" name="%s[feature_flags][]" value="%s" %s> %s</label>',
				esc_attr( $n ),
				esc_attr( $flag ),
				checked( in_array( $flag, $m['feature_flags'], true ), true, false ),
				esc_html( $label )
			);
		}
		echo '</div>';
	}

	/**
	 * Membership, pause date and mentor cells of one row.
	 *
	 * @param string $n Field name prefix.
	 * @param array  $m Member, empty for the New row.
	 */
	private static function membership_cells( $n, $m ) {
		$labels = array(
			'active'   => __( 'Active', 'tm-meeting-tools' ),
			'drifting' => __( 'Drifting', 'tm-meeting-tools' ),
			'inactive' => __( 'Inactive', 'tm-meeting-tools' ),
			'paused'   => __( 'Paused', 'tm-meeting-tools' ),
			'departed' => __( 'Departed', 'tm-meeting-tools' ),
		);
		?>
		<td><select name="<?php echo esc_attr( $n ); ?>[membership]" aria-label="<?php esc_attr_e( 'Membership', 'tm-meeting-tools' ); ?>">
			<?php foreach ( $labels as $value => $label ) : ?>
				<option value="<?php echo esc_attr( $value ); ?>" <?php selected( isset( $m['membership'] ) ? $m['membership'] : 'active', $value ); ?>><?php echo esc_html( $label ); ?></option>
			<?php endforeach; ?>
		</select></td>
		<td><input type="date" name="<?php echo esc_attr( $n ); ?>[paused_until]" value="<?php echo esc_attr( isset( $m['paused_until'] ) ? $m['paused_until'] : '' ); ?>" aria-label="<?php esc_attr_e( 'Paused until', 'tm-meeting-tools' ); ?>"></td>
		<td><?php echo esc_html( ! empty( $m['mentor_name'] ) ? $m['mentor_name'] : '–' ); ?></td>
		<?php
	}

	/**
	 * Saves all rows, adds the New row, removes one member.
	 */
	public static function handle_save() {
		TMMT_Admin::guard( 'tmmt_save_members' );
		$post = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- cleaned in TMMT_Members.
		$err  = null;
		$rows = isset( $post['members'] ) && is_array( $post['members'] ) ? $post['members'] : array();
		foreach ( $rows as $id => $raw ) {
			$raw = (array) $raw;
			if ( ! empty( $raw['flags_shown'] ) && ! isset( $raw['feature_flags'] ) ) {
				$raw['feature_flags'] = array();
			}
			$res = TMMT_Members::update( (int) $id, $raw );
			if ( is_wp_error( $res ) ) {
				$err = $res;
			}
		}
		if ( ! empty( $post['new']['name'] ) ) {
			$res = TMMT_Members::create( (array) $post['new'] );
			if ( is_wp_error( $res ) ) {
				$err = $res;
			}
		}
		if ( ! empty( $post['remove'] ) ) {
			TMMT_Members::delete( absint( $post['remove'] ) );
		}
		TMMT_Admin::back( admin_url( 'admin.php?page=tmmt-members' ), $err ? $err : __( 'Members saved.', 'tm-meeting-tools' ) );
	}
}
