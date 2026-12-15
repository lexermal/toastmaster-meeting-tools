<?php
/**
 * wp-admin: member list. Each member shows as plain info with an Edit dialog, the personal link
 * button and Delete; below it the feature flags that are on.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-tmmt-admin-members-dialog.php';

/**
 * Members admin.
 */
class TMMT_Admin_Members {

	/**
	 * An empty cell. Marked so phones can leave out the whole line.
	 */
	const NONE = '<span class="tmmt-muted tmmt-none">-</span>';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_post_tmmt_save_member', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_tmmt_member_action', array( __CLASS__, 'handle_action' ) );
	}

	/**
	 * Page: one block per member (main row and detail rows), the add/edit dialog.
	 */
	public static function page() {
		$members = TMMT_Members::all();
		$summary = TMMT_Summary::all_members();
		$heads   = self::headings();
		?>
		<div class="wrap tmmt-admin">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Members', 'tm-meeting-tools' ); ?></h1>
			<button type="button" class="page-title-action" data-tmmt-member="{}"><?php esc_html_e( 'Add member', 'tm-meeting-tools' ); ?></button>
			<hr class="wp-header-end">
			<p class="description"><?php esc_html_e( 'Feature flags: e-mails and bookings in easy-Speak only happen for members who have the feature switched on here (and only when the e-mail is switched on in Settings). Try a feature with your own account first, then switch it on for more members.', 'tm-meeting-tools' ); ?></p>
			<p class="description"><?php /* translators: %d: number of days. */ echo esc_html( sprintf( __( 'Members who are not seen in a meeting for %d days are removed automatically (paused members are kept; change it in Settings).', 'tm-meeting-tools' ), tmmt_member_inactive_days() ) ); ?></p>
			<?php // Buttons in the table post this form through their form attribute; a form per row would be a lot of nonces. ?>
			<form id="tmmt-member-actions" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="tmmt_member_action">
				<?php wp_nonce_field( 'tmmt_member_action' ); ?>
			</form>
			<div class="tmmt-table-wrap">
			<table class="widefat tmmt-members">
				<thead><tr>
					<?php foreach ( $heads as $h ) : ?>
						<th scope="col"><?php echo esc_html( $h ); ?></th>
					<?php endforeach; ?>
				</tr></thead>
				<?php foreach ( $members as $m ) : ?>
					<?php self::member_rows( $m, isset( $summary[ $m['tm_id'] ] ) ? $summary[ $m['tm_id'] ] : null, $heads ); ?>
				<?php endforeach; ?>
			</table>
			</div>
			<?php if ( ! $members ) : ?>
				<p><?php esc_html_e( 'No members yet.', 'tm-meeting-tools' ); ?></p>
			<?php endif; ?>
			<?php TMMT_Admin_Members_Dialog::render( $members ); ?>
		</div>
		<?php
	}

	/**
	 * Column headings by key; the keys also label the cells on phones.
	 *
	 * @return array<string,string>
	 */
	private static function headings() {
		return array(
			'name'       => __( 'Name', 'tm-meeting-tools' ),
			'membership' => __( 'Membership', 'tm-meeting-tools' ),
			'mentor'     => __( 'Mentor', 'tm-meeting-tools' ),
			'synced'     => __( 'Last synced', 'tm-meeting-tools' ),
			'overview'   => __( 'Attendance, goal, next step', 'tm-meeting-tools' ),
			'actions'    => __( 'Actions', 'tm-meeting-tools' ),
		);
	}

	/**
	 * One member: a tbody with the info row and, when any is on, the feature flags row. A tbody per member keeps the rows together as one block.
	 *
	 * @param array      $m     Member.
	 * @param array|null $s     Member summary.
	 * @param array      $heads Column headings.
	 */
	private static function member_rows( $m, $s, $heads ) {
		$labels     = TMMT_Admin_Members_Dialog::membership_labels();
		$membership = isset( $labels[ $m['membership'] ] ) ? $m['membership'] : 'active';
		$cell       = static fn( $key, $html ) => printf( '<td class="tmmt-col-%1$s" data-label="%2$s">%3$s</td>', esc_attr( $key ), esc_attr( $heads[ $key ] ), $html ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $html is escaped by the callers.
		?>
		<tbody class="tmmt-member" id="tmmt-member-<?php echo esc_attr( $m['id'] ); ?>">
			<tr>
				<?php
				// Offices are read-only: easy-Speak is the source of truth (set-board-roles, daily).
				$offices = implode( '', array_map( static fn( $o ) => '<span class="tmmt-flag-chip tmmt-office-chip">' . esc_html( $o ) . '</span>', $m['club_roles'] ) );
				$cell( 'name', '<strong>' . esc_html( $m['name'] ) . '</strong>' . $offices );
				/* translators: %s: date. */
				$until = $m['paused_until'] ? ' <span class="tmmt-muted">' . esc_html( sprintf( __( 'until %s', 'tm-meeting-tools' ), self::date( $m['paused_until'] ) ) ) . '</span>' : '';
				$cell( 'membership', '<span class="tmmt-membership tmmt-membership-' . esc_attr( $membership ) . '">' . esc_html( $labels[ $membership ] ) . '</span>' . $until );
				$cell( 'mentor', self::mentor_html( $m ) );
				$cell( 'synced', $m['last_synced_at'] ? esc_html( self::date( $m['last_synced_at'] ) ) : self::NONE );
				ob_start();
				self::overview( $s );
				$cell( 'overview', ob_get_clean() );
				$cell( 'actions', self::actions_html( $m ) );
				?>
			</tr>
			<?php if ( $m['feature_flags'] ) : ?>
				<tr class="tmmt-member-sub">
					<td colspan="<?php echo count( $heads ); ?>">
						<span class="tmmt-sub-label"><?php esc_html_e( 'Try out', 'tm-meeting-tools' ); ?></span>
						<?php foreach ( $m['feature_flags'] as $flag ) : ?>
							<span class="tmmt-flag-chip"><?php echo esc_html( self::flag_labels()[ $flag ] ); ?></span>
						<?php endforeach; ?>
					</td>
				</tr>
			<?php endif; ?>
		</tbody>
		<?php
	}

	/**
	 * Short date: "9 Dec", with the year when it is not this year.
	 *
	 * @param string $d Y-m-d or MySQL datetime (site time).
	 * @return string
	 */
	private static function date( $d ) {
		$same_year = substr( $d, 0, 4 ) === current_time( 'Y' );
		return mysql2date( $same_year ? 'j M' : 'j M Y', $d );
	}

	/**
	 * Mentor name, or the "No mentor" marker (decision tree onboarding step 1: every member should
	 * have one; departed members don't need one).
	 *
	 * @param array $m Member.
	 * @return string HTML.
	 */
	private static function mentor_html( $m ) {
		if ( '' !== $m['mentor_name'] ) {
			return esc_html( $m['mentor_name'] );
		}
		return 'departed' === $m['membership'] ? '-' : '<strong class="tmmt-no-mentor">' . esc_html__( 'No mentor', 'tm-meeting-tools' ) . '</strong>';
	}

	/**
	 * Edit, personal link (with when it was last sent) and Delete.
	 *
	 * @param array $m Member.
	 * @return string HTML.
	 */
	private static function actions_html( $m ) {
		$out = sprintf(
			'<button type="button" class="button button-small" data-tmmt-member="%s">%s</button>',
			esc_attr( TMMT_Admin_Members_Dialog::member_json( $m ) ),
			esc_html__( 'Edit', 'tm-meeting-tools' )
		);
		if ( '' !== $m['tm_id'] ) {
			$out .= sprintf(
				'<button type="submit" form="tmmt-member-actions" class="button button-small" name="link" value="%s" onclick="return confirm(this.dataset.confirm)" data-confirm="%s">%s</button>',
				esc_attr( $m['id'] ),
				esc_attr__( 'Send a new personal link? The old link stops working.', 'tm-meeting-tools' ),
				esc_html__( 'Send new personal link', 'tm-meeting-tools' )
			);
		}
		$out .= sprintf(
			'<button type="submit" form="tmmt-member-actions" class="button-link tmmt-delete" name="delete" value="%s" onclick="return confirm(this.dataset.confirm)" data-confirm="%s">%s</button>',
			esc_attr( $m['id'] ),
			/* translators: %s: member name. */
			esc_attr( sprintf( __( 'Delete %s? Meetings keep the name.', 'tm-meeting-tools' ), $m['name'] ) ),
			esc_html__( 'Delete', 'tm-meeting-tools' )
		);
		if ( $m['link_sent_at'] ) {
			/* translators: %s: date. */
			$out .= '<span class="description tmmt-link-sent">' . esc_html( sprintf( __( 'Link last sent: %s', 'tm-meeting-tools' ), self::date( $m['link_sent_at'] ) ) ) . '</span>';
		}
		return '<div class="tmmt-row-actions">' . $out . '</div>';
	}

	/**
	 * VPE overview (plan 6.6 points 4-5): last speech and attendance, goal status, next step. Read-only.
	 *
	 * @param array|null $s Member summary.
	 */
	private static function overview( $s ) {
		if ( ! $s ) {
			echo '<span class="tmmt-muted">' . esc_html__( 'No progress data yet.', 'tm-meeting-tools' ) . '</span>';
			return;
		}
		$status = array(
			'green' => __( 'On track', 'tm-meeting-tools' ),
			'amber' => __( 'Needs a push', 'tm-meeting-tools' ),
			'red'   => __( 'Off track', 'tm-meeting-tools' ),
			'done'  => __( 'Done', 'tm-meeting-tools' ),
		);
		$parts = array(
			/* translators: %s: date. */
			$s['last_speech'] ? sprintf( __( 'Last speech: %s', 'tm-meeting-tools' ), self::date( $s['last_speech'] ) ) : __( 'No speech yet', 'tm-meeting-tools' ),
		);
		if ( ! empty( $s['attendance'] ) ) {
			/* translators: 1: meetings attended, 2: meetings looked at. */
			$parts[] = sprintf( __( 'attended %1$d of last %2$d', 'tm-meeting-tools' ), $s['attended_last'], count( $s['attendance'] ) );
		}
		$goal = isset( $status[ $s['goal_status'] ] ) ? $s['goal_status'] : '';
		?>
		<div class="tmmt-overview">
			<span><span class="tmmt-sub-label"><?php esc_html_e( 'Attendance', 'tm-meeting-tools' ); ?></span> <?php echo esc_html( implode( ' · ', $parts ) ); ?></span>
			<span><span class="tmmt-sub-label"><?php esc_html_e( 'Goal', 'tm-meeting-tools' ); ?></span>
				<?php if ( $goal ) : ?>
					<span class="tmmt-status tmmt-status-<?php echo esc_attr( $goal ); ?>"><?php echo esc_html( $status[ $goal ] ); ?></span>
				<?php else : ?>
					<span class="tmmt-muted"><?php esc_html_e( 'No goal set', 'tm-meeting-tools' ); ?></span>
				<?php endif; ?>
			</span>
			<span class="tmmt-overview-next"><span class="tmmt-sub-label"><?php esc_html_e( 'Next step', 'tm-meeting-tools' ); ?></span> <?php echo esc_html( TMMT_Recommend_Text::next_step( $s['recommendation']['next'] ) ); ?></span>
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
			'email_tm_prep'     => __( 'Toastmaster preparation e-mail', 'tm-meeting-tools' ),
			'email_speech_missing' => __( 'Missing speech details e-mail', 'tm-meeting-tools' ),
			'email_goals'       => __( 'Goal e-mail', 'tm-meeting-tools' ),
			'email_mentor'      => __( 'E-mails about mentees (as mentor)', 'tm-meeting-tools' ),
			'email_offboarding' => __( 'Offboarding reminders (as mentor or officer)', 'tm-meeting-tools' ),
			'email_level_complete' => __( 'Level finished reminder (as member or VP Education)', 'tm-meeting-tools' ),
			'email_forgot_link' => __( 'Forgot-link e-mail', 'tm-meeting-tools' ),
			'take_role'         => __( 'Booking roles ("Take this role" button and WhatsApp poll)', 'tm-meeting-tools' ),
		);
	}

	/**
	 * Saves the add / edit dialog: one member.
	 */
	public static function handle_save() {
		TMMT_Admin::guard( 'tmmt_save_member' );
		$post = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- cleaned in TMMT_Members.
		$id   = isset( $post['member_id'] ) ? absint( $post['member_id'] ) : 0;
		$data = array(
			'name'          => isset( $post['name'] ) ? (string) $post['name'] : '',
			'tm_id'         => isset( $post['tm_id'] ) ? (string) $post['tm_id'] : '',
			'membership'    => isset( $post['membership'] ) ? (string) $post['membership'] : 'active',
			'paused_until'  => isset( $post['paused_until'] ) ? (string) $post['paused_until'] : '',
			// Unticked checkboxes are not posted at all: none posted means all off.
			'feature_flags' => isset( $post['feature_flags'] ) ? (array) $post['feature_flags'] : array(),
		);
		$mentor = isset( $post['mentor_tm_id'] ) ? (string) $post['mentor_tm_id'] : '';
		if ( ! $id || ( isset( $post['mentor_before'] ) ? (string) $post['mentor_before'] : '' ) !== $mentor ) {
			$data['mentor_tm_id'] = $mentor;
		}
		$res = $id ? TMMT_Members::update( $id, $data ) : TMMT_Members::create( $data );
		if ( is_wp_error( $res ) ) {
			TMMT_Admin::back( admin_url( 'admin.php?page=tmmt-members' ), $res );
		}
		$anchor = '#tmmt-member-' . ( $id ? $id : (int) $res );
		/* translators: %s: member name. */
		$done = sprintf( $id ? __( '%s saved.', 'tm-meeting-tools' ) : __( '%s added.', 'tm-meeting-tools' ), tmmt_clean_line( $data['name'] ) );
		TMMT_Admin::back( admin_url( 'admin.php?page=tmmt-members' ) . $anchor, $done );
	}

	/**
	 * The row buttons: send a new personal link, or delete a member.
	 */
	public static function handle_action() {
		TMMT_Admin::guard( 'tmmt_member_action' );
		$url = admin_url( 'admin.php?page=tmmt-members' );
		$id  = absint( isset( $_POST['link'] ) ? wp_unslash( $_POST['link'] ) : ( isset( $_POST['delete'] ) ? wp_unslash( $_POST['delete'] ) : 0 ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- absint.
		$who = wp_list_filter( TMMT_Members::all(), array( 'id' => $id ) );
		$who = reset( $who );
		if ( ! $who ) {
			TMMT_Admin::back( $url, new WP_Error( 'tmmt_not_found', __( 'Member not found.', 'tm-meeting-tools' ) ) );
		}
		if ( isset( $_POST['delete'] ) ) {
			TMMT_Members::delete( $id );
			/* translators: %s: member name. */
			TMMT_Admin::back( $url, sprintf( __( '%s deleted.', 'tm-meeting-tools' ), $who['name'] ) );
		}
		$res = TMMT_Personal_Link::send_new( $who['tm_id'] );
		/* translators: 1: member name, 2: link. */
		TMMT_Admin::back( $url . '#tmmt-member-' . $id, is_wp_error( $res ) ? $res : sprintf( __( 'New personal link for %1$s queued for e-mail; the old link no longer works. Link: %2$s', 'tm-meeting-tools' ), $who['name'], $res['url'] ) );
	}
}
