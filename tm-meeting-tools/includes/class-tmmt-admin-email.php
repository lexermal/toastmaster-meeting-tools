<?php
/**
 * wp-admin: the member progress settings (on the Settings page) and the "E-mail log" page.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * E-mail settings and log admin.
 */
class TMMT_Admin_Email {

	/**
	 * Hooks.
	 */
	public static function init() {
		// After TMMT_Admin::menu(), so the log comes below Settings.
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 11 );
		add_action( 'admin_post_tmmt_save_email_settings', array( __CLASS__, 'handle_save' ) );
	}

	/**
	 * Menu entry for the log.
	 */
	public static function menu() {
		add_submenu_page( 'tmmt-meetings', __( 'E-mail log', 'tm-meeting-tools' ), __( 'E-mail log', 'tm-meeting-tools' ), tmmt_manage_cap(), 'tmmt-email-log', array( __CLASS__, 'log_page' ) );
	}

	/**
	 * Settings section, shown on the Settings page.
	 */
	public static function settings_section() {
		$toggles = TMMT_Email_Settings::toggles();
		$box     = static function ( $key, $label ) use ( $toggles ) {
			printf( '<label><input type="checkbox" name="on[]" value="%s" %s> %s</label><br>', esc_attr( $key ), checked( $toggles[ $key ], true, false ), esc_html( $label ) );
		};
		$number = static function ( $id, $name, $value, $unit ) {
			printf( '<input type="number" id="%s" name="%s" min="1" step="1" class="small-text" value="%s" required> %s', esc_attr( $id ), esc_attr( $name ), esc_attr( $value ), esc_html( $unit ) );
		};
		?>
		<h2><?php esc_html_e( 'E-mails and member progress', 'tm-meeting-tools' ); ?></h2>
		<p class="description"><?php esc_html_e( 'E-mails only go to members whose feature flag is ticked in the members list, and only while the e-mail is switched on here. The club manager sends them through easy-Speak.', 'tm-meeting-tools' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="tmmt_save_email_settings">
			<?php wp_nonce_field( 'tmmt_save_email_settings' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Meeting recap: sections', 'tm-meeting-tools' ); ?></th>
					<td><fieldset><legend class="screen-reader-text"><?php esc_html_e( 'Meeting recap: sections', 'tm-meeting-tools' ); ?></legend>
						<?php
						foreach ( TMMT_Email_Settings::recap_sections() as $key => $label ) {
							$box( $key, $label );
						}
						?>
						<p class="description"><?php esc_html_e( 'All sections off: no recaps are sent.', 'tm-meeting-tools' ); ?></p>
					</fieldset></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Other e-mails', 'tm-meeting-tools' ); ?></th>
					<td><fieldset><legend class="screen-reader-text"><?php esc_html_e( 'Other e-mails', 'tm-meeting-tools' ); ?></legend>
						<?php
						foreach ( TMMT_Email_Settings::email_types() as $key => $label ) {
							$box( $key, $label );
						}
						?>
						<p class="description"><?php esc_html_e( '"Send new personal link" in the members list always works.', 'tm-meeting-tools' ); ?></p>
					</fieldset></td>
				</tr>
				<tr>
					<th scope="row"><label for="tmmt-goal-months"><?php esc_html_e( 'Send the goal e-mail every', 'tm-meeting-tools' ); ?></label></th>
					<td><?php $number( 'tmmt-goal-months', 'goal_interval_months', TMMT_Email_Settings::goal_interval_months(), __( 'months', 'tm-meeting-tools' ) ); ?></td>
				</tr>
				<tr>
					<th scope="row"><label for="tmmt-consent-days"><?php esc_html_e( 'Keep feedback of members who share it with their mentor for', 'tm-meeting-tools' ); ?></label></th>
					<td><?php $number( 'tmmt-consent-days', 'feedback_keep_days_consent', tmmt_feedback_keep_days_consent(), __( 'days', 'tm-meeting-tools' ) ); ?>
						<p class="description"><?php esc_html_e( 'Feedback of everyone else is deleted after the days set above.', 'tm-meeting-tools' ); ?></p></td>
				</tr>
				<tr>
					<th scope="row"><label for="tmmt-sync-upcoming"><?php esc_html_e( 'Upcoming meetings to sync', 'tm-meeting-tools' ); ?></label></th>
					<td><?php $number( 'tmmt-sync-upcoming', 'sync_upcoming_meetings', TMMT_Email_Settings::sync_upcoming_meetings(), __( 'meetings', 'tm-meeting-tools' ) ); ?></td>
				</tr>
				<tr>
					<th scope="row"><label for="tmmt-backfill"><?php esc_html_e( 'Load past meetings from the last', 'tm-meeting-tools' ); ?></label></th>
					<td><?php $number( 'tmmt-backfill', 'backfill_months', TMMT_Email_Settings::backfill_months(), __( 'months', 'tm-meeting-tools' ) ); ?>
						<p class="description"><?php esc_html_e( 'Used once when the club manager first loads the meeting history.', 'tm-meeting-tools' ); ?></p></td>
				</tr>
			</table>
			<?php submit_button( __( 'Save e-mail settings', 'tm-meeting-tools' ) ); ?>
		</form>
		<?php
	}

	/**
	 * Saves the section.
	 */
	public static function handle_save() {
		TMMT_Admin::guard( 'tmmt_save_email_settings' );
		$post = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- keys are matched against fixed lists, numbers cast.
		TMMT_Email_Settings::save_toggles( isset( $post['on'] ) ? array_map( 'strval', (array) $post['on'] ) : array() );
		foreach ( array( 'goal_interval_months', 'feedback_keep_days_consent', 'sync_upcoming_meetings', 'backfill_months' ) as $key ) {
			if ( isset( $post[ $key ] ) ) {
				update_option( 'tmmt_' . $key, max( 1, absint( $post[ $key ] ) ) );
			}
		}
		TMMT_Admin::back( admin_url( 'admin.php?page=tmmt-settings' ), __( 'E-mail settings saved.', 'tm-meeting-tools' ) );
	}

	/**
	 * The log of the last 30 days, one day at a time, newest entries first.
	 */
	public static function log_page() {
		$days = TMMT_Email_Log::days();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only day picker.
		$day     = isset( $_GET['day'] ) && in_array( $_GET['day'], $days, true ) ? sanitize_text_field( wp_unslash( $_GET['day'] ) ) : ( $days ? $days[0] : '' );
		$entries = $day ? TMMT_Email_Log::read( $day ) : array();
		$events  = array(
			'queued'  => __( 'Queued', 'tm-meeting-tools' ),
			'skipped' => __( 'Not sent (skipped)', 'tm-meeting-tools' ),
			'sent'    => __( 'Sent', 'tm-meeting-tools' ),
			'failed'  => __( 'Failed', 'tm-meeting-tools' ),
			'retry'   => __( 'Failed, will retry', 'tm-meeting-tools' ),
		);
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter.
		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
		if ( ! isset( $events[ $status ] ) ) {
			$status = '';
		} else {
			$entries = wp_list_filter( $entries, array( 'event' => $status ) );
		}
		?>
		<div class="wrap tmmt-admin">
			<h1><?php esc_html_e( 'E-mail log', 'tm-meeting-tools' ); ?></h1>
			<p class="description"><?php esc_html_e( 'Every e-mail that was queued, skipped, sent or failed in the last 30 days, with its full text. Entries are deleted after 30 days.', 'tm-meeting-tools' ); ?></p>
			<?php if ( ! $days ) : ?>
				<p><?php esc_html_e( 'No e-mails in the last 30 days.', 'tm-meeting-tools' ); ?></p>
			<?php else : ?>
				<form method="get" class="tmmt-actions">
					<input type="hidden" name="page" value="tmmt-email-log">
					<label for="tmmt-log-day"><?php esc_html_e( 'Day', 'tm-meeting-tools' ); ?></label>
					<select id="tmmt-log-day" name="day">
						<?php foreach ( $days as $d ) : ?>
							<option value="<?php echo esc_attr( $d ); ?>" <?php selected( $day, $d ); ?>><?php echo esc_html( $d ); ?></option>
						<?php endforeach; ?>
					</select>
					<label for="tmmt-log-status"><?php esc_html_e( 'Status', 'tm-meeting-tools' ); ?></label>
					<select id="tmmt-log-status" name="status">
						<option value=""><?php esc_html_e( 'All', 'tm-meeting-tools' ); ?></option>
						<?php foreach ( $events as $key => $label ) : ?>
							<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $status, $key ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
					<button type="submit" class="button"><?php esc_html_e( 'Show', 'tm-meeting-tools' ); ?></button>
				</form>
				<div class="tmmt-table-wrap">
				<table class="widefat striped tmmt-email-log">
					<thead><tr>
						<th scope="col"><?php esc_html_e( 'Time', 'tm-meeting-tools' ); ?></th>
						<th scope="col"><?php esc_html_e( 'What', 'tm-meeting-tools' ); ?></th>
						<th scope="col"><?php esc_html_e( 'To', 'tm-meeting-tools' ); ?></th>
						<th scope="col"><?php esc_html_e( 'E-mail', 'tm-meeting-tools' ); ?></th>
					</tr></thead>
					<tbody>
					<?php foreach ( $entries as $e ) : ?>
						<tr>
							<td><?php echo esc_html( substr( (string) $e['time'], 11 ) ); ?></td>
							<td><?php echo esc_html( isset( $events[ $e['event'] ] ) ? $events[ $e['event'] ] : $e['event'] ); ?>
								<?php if ( '' !== (string) $e['error'] ) : ?>
									<br><span class="tmmt-muted"><?php echo esc_html( $e['error'] ); ?></span>
								<?php endif; ?>
							</td>
							<td><?php echo esc_html( trim( $e['name'] . ' (' . $e['tm_id'] . ')' ) ); ?></td>
							<td>
								<strong><?php echo esc_html( $e['subject'] ); ?></strong> <span class="tmmt-muted"><?php echo esc_html( $e['type'] . ( $e['id'] ? ' #' . $e['id'] : '' ) ); ?></span>
								<?php if ( '' !== (string) $e['body'] ) : ?>
									<details><summary><?php esc_html_e( 'Show e-mail', 'tm-meeting-tools' ); ?></summary><div class="tmmt-email-body"><?php echo wp_kses_post( $e['body'] ); ?></div></details>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
					<?php if ( ! $entries ) : ?>
						<tr><td colspan="4"><?php esc_html_e( 'No e-mails with this status on this day.', 'tm-meeting-tools' ); ?></td></tr>
					<?php endif; ?>
					</tbody>
				</table>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}
}
