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
		$members  = TMMT_Members::all();
		$summary  = TMMT_Summary::all_members();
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
						<th><?php esc_html_e( 'Goal status', 'tm-meeting-tools' ); ?></th>
						<th><?php esc_html_e( 'Last speech', 'tm-meeting-tools' ); ?></th>
						<th><?php esc_html_e( 'Last attended', 'tm-meeting-tools' ); ?></th>
						<th><?php esc_html_e( 'Next recommendation', 'tm-meeting-tools' ); ?></th>
						<th><?php esc_html_e( 'Personal link', 'tm-meeting-tools' ); ?></th>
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
							<?php self::overview_cells( $m, isset( $summary[ $m['tm_id'] ] ) ? $summary[ $m['tm_id'] ] : null ); ?>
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
							<td colspan="5"></td>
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
	 * VPE overview cells (plan 6.6 points 4-5): goal status, last speech, last attended, next
	 * recommendation, and the personal link button with when it was last sent. Read-only.
	 *
	 * @param array      $m Member.
	 * @param array|null $s Member summary.
	 */
	private static function overview_cells( $m, $s ) {
		$status = array(
			'green' => __( 'On track', 'tm-meeting-tools' ),
			'amber' => __( 'Needs a push', 'tm-meeting-tools' ),
			'red'   => __( 'Off track', 'tm-meeting-tools' ),
			'done'  => __( 'Done', 'tm-meeting-tools' ),
		);
		$date   = static fn( $d ) => $d ? mysql2date( get_option( 'date_format' ), $d ) : '–';
		$goal   = $s && isset( $status[ $s['goal_status'] ] ) ? $s['goal_status'] : '';
		echo '<td>' . ( $goal ? '<span class="tmmt-status tmmt-status-' . esc_attr( $goal ) . '">' . esc_html( $status[ $goal ] ) . '</span>' : '–' ) . '</td>';
		echo '<td>' . esc_html( $date( $s ? $s['last_speech'] : null ) ) . '</td>';
		echo '<td>' . esc_html( $date( $s ? $s['last_attended'] : null ) ) . '</td>';
		echo '<td class="tmmt-next-cell">' . esc_html( $s ? TMMT_Recommend_Text::next_step( $s['recommendation']['next'] ) : '–' ) . '</td>';
		echo '<td>';
		if ( '' !== $m['tm_id'] ) {
			printf(
				'<button type="submit" class="button" name="new_link" value="%s" onclick="return confirm(this.dataset.confirm)" data-confirm="%s">%s</button>',
				esc_attr( $m['id'] ),
				esc_attr__( 'Send a new personal link? The old link stops working.', 'tm-meeting-tools' ),
				esc_html__( 'Send new personal link', 'tm-meeting-tools' )
			);
			/* translators: %s: date. */
			echo '<br><span class="description">' . esc_html( $m['link_sent_at'] ? sprintf( __( 'Last sent: %s', 'tm-meeting-tools' ), $date( $m['link_sent_at'] ) ) : __( 'Never sent', 'tm-meeting-tools' ) ) . '</span>';
		}
		echo '</td>';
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
		<td>
		<?php
		if ( ! empty( $m['mentor_name'] ) ) {
			echo esc_html( $m['mentor_name'] );
		} elseif ( $m && 'departed' !== $m['membership'] ) {
			// Decision tree onboarding step 1: every member should have a mentor.
			echo '<strong class="tmmt-no-mentor">' . esc_html__( 'No mentor', 'tm-meeting-tools' ) . '</strong>';
		} else {
			echo '–';
		}
		?>
		</td>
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
		if ( ! empty( $post['new_link'] ) ) {
			$who = wp_list_filter( TMMT_Members::all(), array( 'id' => absint( $post['new_link'] ) ) );
			$who = reset( $who );
			$res = $who ? TMMT_Personal_Link::send_new( $who['tm_id'] ) : new WP_Error( 'tmmt_not_found', __( 'Member not found.', 'tm-meeting-tools' ) );
			if ( is_wp_error( $res ) ) {
				$err = $res;
			} elseif ( ! $err ) {
				/* translators: 1: member name, 2: link. */
				TMMT_Admin::back( admin_url( 'admin.php?page=tmmt-members' ), sprintf( __( 'New personal link for %1$s queued for e-mail; the old link no longer works. Link: %2$s', 'tm-meeting-tools' ), $who['name'], $res['url'] ) );
			}
		}
		TMMT_Admin::back( admin_url( 'admin.php?page=tmmt-members' ), $err ? $err : __( 'Members saved.', 'tm-meeting-tools' ) );
	}
}
