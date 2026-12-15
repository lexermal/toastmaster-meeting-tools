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
		$help    = self::help_texts();
		$box     = static function ( $key, $label ) use ( $toggles, $help ) {
			$id = 'tmmt-help-' . $key;
			// The (i) is focusable so the help also opens by keyboard and by tap; the text stays in the DOM and is
			// tied to the checkbox with aria-describedby, so screen readers read it without opening anything.
			printf(
				'<div class="tmmt-check"><label><input type="checkbox" name="on[]" value="%1$s" %2$s aria-describedby="%3$s"> %4$s</label><span class="tmmt-tip" tabindex="0" role="button" aria-label="%5$s" aria-describedby="%3$s"><span class="dashicons dashicons-info-outline" aria-hidden="true"></span><span class="tmmt-tip-text" id="%3$s" role="tooltip">%6$s</span></span></div>',
				esc_attr( $key ),
				checked( $toggles[ $key ], true, false ),
				esc_attr( $id ),
				esc_html( $label ),
				/* translators: %s: setting name. */
				esc_attr( sprintf( __( 'About "%s"', 'tm-meeting-tools' ), $label ) ),
				esc_html( isset( $help[ $key ] ) ? $help[ $key ] : '' )
			);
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
						echo '<div class="tmmt-check-grid">';
						foreach ( TMMT_Email_Settings::recap_sections() as $key => $label ) {
							$box( $key, $label );
						}
						echo '</div>';
						?>
						<p class="description"><?php esc_html_e( 'All sections off: no recaps are sent.', 'tm-meeting-tools' ); ?></p>
					</fieldset></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Other e-mails', 'tm-meeting-tools' ); ?></th>
					<td><fieldset><legend class="screen-reader-text"><?php esc_html_e( 'Other e-mails', 'tm-meeting-tools' ); ?></legend>
						<?php
						echo '<div class="tmmt-check-grid">';
						foreach ( TMMT_Email_Settings::email_types() as $key => $label ) {
							$box( $key, $label );
						}
						echo '</div>';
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
						<p class="description"><?php esc_html_e( 'Feedback of everyone else is deleted after the days set under General.', 'tm-meeting-tools' ); ?></p></td>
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
	 * What each switch does, shown as help next to it. Written from what the code does: keep in sync with
	 * TMMT_Recap_Builder, TMMT_Recap_Next, TMMT_Member_Mails, TMMT_Mentor_Mails and TMMT_Personal_Link.
	 *
	 * @return array<string,string> key => text.
	 */
	private static function help_texts() {
		return array(
			'recap_timing'           => __( 'How long each of the member\'s talks took, with the green and red times and whether it was on time, too short or too long.', 'tm-meeting-tools' ),
			'recap_eval_ratings'     => __( 'The evaluator\'s stars per criterion for each speech, plus what the evaluator wrote (what went well, what to work on). Also evaluations of roles sent through the feedback form.', 'tm-meeting-tools' ),
			'recap_eval_tip'         => __( 'The one tip the evaluator wrote for next time, shown under the speech\'s ratings.', 'tm-meeting-tools' ),
			'recap_audience_ratings' => __( 'The audience\'s stars per criterion (the middle value of all ratings), next to the evaluator\'s stars. Speeches only.', 'tm-meeting-tools' ),
			'recap_audience_notes'   => __( 'The notes the audience wrote in the feedback form, as written and without names.', 'tm-meeting-tools' ),
			'recap_ge_notes'         => __( 'What the General Evaluator wrote about the roles the member held.', 'tm-meeting-tools' ),
			'recap_fillers'          => __( 'Filler words per talk (per minute and which ones), whether the member used the Word of the Day, and the Grammarian\'s notes.', 'tm-meeting-tools' ),
			'recap_votes'            => __( 'Not in use yet: the meeting tools do not record votes, so this section is always empty.', 'tm-meeting-tools' ),
			'recap_tips'             => __( 'Tips and praise based on the ratings, with a recommended resource, when the member gave a speech or a Table Topics answer. Always the suggested next role or speech, and for speakers a reminder to mark the project complete in Base Camp.', 'tm-meeting-tools' ),
			'recap_take_role'        => __( 'A button that books the suggested open role or speech slot in easy-Speak with one click. Needs "Tips and next step" on and the member\'s "Take this role" flag in the members list, and only shows while that meeting has not started.', 'tm-meeting-tools' ),
			'recap_goal_progress'    => __( 'One sentence on how the member is doing with the goal of their main path. Only for members who set a goal.', 'tm-meeting-tools' ),
			'first_role'             => sprintf(
				/* translators: 1: days before, 2: days before for the Grammarian. */
				__( 'Sent %1$d days before a meeting (%2$d for the Grammarian) to a member who holds a role there for the first time, with resources for the role, a link to the meeting tools and their mentor\'s name. Not for speeches and Table Topics. Once per member and role.', 'tm-meeting-tools' ),
				TMMT_Member_Mails::FIRST_ROLE_DAYS,
				TMMT_Member_Mails::FIRST_ROLE_DAYS_GRAMMARIAN
			),
			'tm_prep'                => sprintf(
				/* translators: %d: days before. */
				__( 'Sent %d days before a meeting to the Toastmaster of the evening: speakers, members to invite while a speech slot is open, a checklist and a link to the preparation steps. Once per meeting.', 'tm-meeting-tools' ),
				TMMT_Prep_Mails::TM_DAYS
			),
			'speech_missing'         => sprintf(
				/* translators: %d: hours before. */
				__( 'Sent %d hours before a meeting to a speaker whose evaluator, speech title or description is missing. Once per meeting.', 'tm-meeting-tools' ),
				TMMT_Prep_Mails::SPEECH_HOURS
			),
			'goals'                  => __( 'Asks the member to update their goals, with a survey link for each Pathways path. Sent at the interval set below, but not when they changed a goal or the survey in the last 6 weeks.', 'tm-meeting-tools' ),
			'mentor_goals_updated'   => __( 'Tells a mentor that their mentee changed a goal or answered the survey, with what changed. At most one per mentee a day, and never when the mentor made the change.', 'tm-meeting-tools' ),
			'mentor_off_track'       => __( 'Tells a mentor when a mentee\'s goal gets worse: from "On track" to "Needs a push" or "Off track", or from "Needs a push" to "Off track". Once per change.', 'tm-meeting-tools' ),
			'level_complete'         => sprintf(
				/* translators: %d: days. */
				__( 'When a member gave the last speech of a Pathways level, reminds them to submit it in Base Camp and the VP Education to approve it. Sent by the daily job, once per member and level, and only for levels finished in the last %d days. Both need the "Level finished reminder" flag in the members list.', 'tm-meeting-tools' ),
				TMMT_Level_Mails::RECENT_DAYS
			),
			'forgot_link'            => __( 'Members who lost their personal progress link enter their easy-Speak username on the site and get a new link by e-mail. Limited to a few requests a day. Off also hides that form.', 'tm-meeting-tools' ),
		);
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
		TMMT_Admin::back( TMMT_Admin::settings_url( 'emails' ), __( 'E-mail settings saved.', 'tm-meeting-tools' ) );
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
				<form method="get" class="tmmt-actions tmmt-log-filter">
					<input type="hidden" name="page" value="tmmt-email-log">
					<label for="tmmt-log-day"><?php esc_html_e( 'Day', 'tm-meeting-tools' ); ?></label>
					<select id="tmmt-log-day" name="day" onchange="this.form.submit()">
						<?php foreach ( $days as $d ) : ?>
							<option value="<?php echo esc_attr( $d ); ?>" <?php selected( $day, $d ); ?>><?php echo esc_html( $d ); ?></option>
						<?php endforeach; ?>
					</select>
					<label for="tmmt-log-status"><?php esc_html_e( 'Status', 'tm-meeting-tools' ); ?></label>
					<select id="tmmt-log-status" name="status" onchange="this.form.submit()">
						<option value=""><?php esc_html_e( 'All', 'tm-meeting-tools' ); ?></option>
						<?php foreach ( $events as $key => $label ) : ?>
							<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $status, $key ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
					<?php // Picking a value reloads the list; the button is only needed without JavaScript. ?>
					<noscript><button type="submit" class="button"><?php esc_html_e( 'Show', 'tm-meeting-tools' ); ?></button></noscript>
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
