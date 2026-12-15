<?php
/**
 * Uninstall: drops the plugin tables and options.
 *
 * @package TM_Meeting_Tools
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;
foreach ( array( 'role_types', 'members', 'meetings', 'agenda_items', 'timings', 'filler_counts', 'feedback', 'meeting_attendance', 'goals', 'survey_answers', 'busy_periods', 'resources', 'email_queue', 'requests', 'member_summary', 'wa_messages', 'wa_votes' ) as $tmmt_table ) {
	$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'tmmt_' . $tmmt_table ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.SchemaChange -- fixed table names.
}
// The e-mail log folder (random name in uploads), before its option is deleted.
if ( ! class_exists( 'TMMT_Email_Log' ) ) {
	require_once __DIR__ . '/includes/class-tmmt-email-log.php';
}
TMMT_Email_Log::delete_all();
foreach ( array( 'tmmt_db_version', 'tmmt_tools_password_hash', 'tmmt_color_scheme', 'tmmt_member_inactive_days', 'tmmt_member_inactive_meetings', 'tmmt_member_drifting_meetings', 'tmmt_feedback_keep_days', 'tmmt_opds_versions', 'tmmt_email_toggles', 'tmmt_prep_templates', 'tmmt_prep_page_url', 'tmmt_goal_interval_months', 'tmmt_feedback_keep_days_consent', 'tmmt_sync_upcoming_meetings', 'tmmt_backfill_months', 'tmmt_email_log_dir', 'tmmt_email_subject_prefix', 'tmmt_goal_events', 'tmmt_take_codes', 'tmmt_recap_meetings_done', 'tmmt_recaps_since', 'tmmt_topic_labels', 'tmmt_progress_page_id', 'tmmt_forgot_count', 'tmmt_goal_mail_day', 'tmmt_summary_day', 'tmmt_speech_claims', 'tmmt_auto_reset_done', 'tmmt_anchor_pages', 'tmmt_progress_rewrite', 'tmmt_offboarding', 'tmmt_member_checkin_meetings', 'tmmt_wa', 'tmmt_wa_api', 'tmmt_wa_sync', 'tmmt_wa_groups', 'tmmt_wa_people', 'tmmt_speeches', 'tmmt_speech_queue', 'tmmt_speech_booked', 'tmmt_speech_signups', 'tmmt_speech_reorders' ) as $tmmt_option ) {
	delete_option( $tmmt_option );
}
// Rate limit transients expire by themselves; remove any left over.
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_tmmt\\_%' OR option_name LIKE '\\_transient\\_timeout\\_tmmt\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
