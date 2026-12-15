<?php
/**
 * E-mail queue and bridge requests. The plugin never sends e-mail and never writes to easy-Speak: it
 * queues the work here, and the club manager (bridge) fetches it with the tick ability, does it and
 * reports back (easy-Speak has no mail API WordPress could use). Work that is due once a day (status,
 * offboarding reminders) is queued by the daily cron job (TMMT_Cron); work due within minutes (recaps,
 * first-time role e-mails) is still worked out on the tick.
 *
 * Every queue change is written to the e-mail log file (TMMT_Email_Log).
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * E-mail queue.
 */
class TMMT_Email_Queue {

	/** Minutes a handed-out e-mail or request stays hidden from other ticks while the bridge works on it. */
	const LEASE_MINUTES = 10;

	/** A failed e-mail the bridge wants retried is given up after this many tries. */
	const MAX_TRIES = 5;

	/**
	 * Which member flag lets an e-mail type out, and which personal switch must be on. The flag is
	 * checked on the member who receives the e-mail (for mentor e-mails: the mentor).
	 *
	 * @return array<string,array{0:string|null,1:string|null}> type => [flag, member column].
	 */
	public static function rules() {
		return array(
			'recap'                => array( 'email_recap', 'recaps_on' ),
			'first_role'           => array( 'email_first_role', null ),
			'tm_prep'              => array( 'email_tm_prep', null ),
			'speech_missing'       => array( 'email_speech_missing', null ),
			'goals'                => array( 'email_goals', null ),
			'mentor_goals_updated' => array( 'email_mentor', 'mentor_mails_on' ),
			'mentor_off_track'     => array( 'email_mentor', 'mentor_mails_on' ),
			// To the member who finished a Pathways level and to the VP Education.
			'level_complete'       => array( 'email_level_complete', null ),
			// To the mentor and board members of an absent member; "E-mails about my mentees" covers both.
			'offboarding'          => array( 'email_offboarding', 'mentor_mails_on' ),
			'forgot_link'          => array( 'email_forgot_link', null ),
			// Sent by an officer on purpose, one member at a time: no flag, no switch.
			'personal_link'        => array( null, null ),
			// To the VP Education when the WhatsApp bot can't post: part of that feature, no flag.
			'wa_fallback'          => array( null, null ),
			'wa_unmatched'         => array( null, null ),
		);
	}

	/**
	 * Queues an e-mail, if the admin switch, the member's feature flag and the member's own switch allow
	 * it. Refused e-mails are logged as "skipped" with the reason.
	 *
	 * @param string      $tm_id      Recipient's Toastmasters ID.
	 * @param string      $type       A key of rules().
	 * @param string      $subject    Subject.
	 * @param string      $body       HTML body.
	 * @param string|null $dedupe_key Optional: an e-mail with the same key is never queued twice (e.g. "first_role:<tm_id>:<role>").
	 * @return int|WP_Error Queue ID; WP_Error tmmt_email_skipped (with the reason) or tmmt_invalid.
	 */
	public static function enqueue( $tm_id, $type, $subject, $body, $dedupe_key = null ) {
		global $wpdb;
		$rules = self::rules();
		if ( ! isset( $rules[ $type ] ) ) {
			return new WP_Error( 'tmmt_invalid', __( 'Unknown e-mail type.', 'tm-meeting-tools' ) );
		}
		$email = array(
			'tm_id'   => (string) $tm_id,
			'type'    => $type,
			// A prefix such as "[Test] " marks e-mails from a local or test site (option tmmt_email_subject_prefix).
			'subject' => tmmt_clean_line( (string) get_option( 'tmmt_email_subject_prefix', '' ) . $subject, 255 ),
			'body'    => wp_kses_post( (string) $body ),
		);
		$reason = self::refusal( $email['tm_id'], $type, $rules[ $type ] );
		$table  = tmmt_table( 'email_queue' );
		if ( ! $reason && null !== $dedupe_key ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
			if ( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $table WHERE dedupe_key = %s", $dedupe_key ) ) ) {
				$reason = __( 'already queued once', 'tm-meeting-tools' );
			}
		}
		if ( $reason ) {
			TMMT_Email_Log::write( 'skipped', $email + array( 'error' => $reason ) );
			return new WP_Error( 'tmmt_email_skipped', $reason );
		}
		$wpdb->insert(
			$table,
			$email + array(
				'status'     => 'queued',
				'dedupe_key' => null === $dedupe_key ? null : substr( (string) $dedupe_key, 0, 190 ),
				'created_at' => current_time( 'mysql' ),
			)
		);
		$email['id'] = (int) $wpdb->insert_id;
		TMMT_Email_Log::write( 'queued', $email );
		return $email['id'];
	}

	/**
	 * Whether an e-mail type may go to this member now (admin switch, flag, personal switch), without
	 * logging anything. The tick checks this before building an e-mail, so a member without the flag
	 * doesn't fill the log with a "skipped" line every minute.
	 *
	 * @param string $tm_id Recipient.
	 * @param string $type  A key of rules().
	 * @return bool
	 */
	public static function allowed( $tm_id, $type ) {
		$rules = self::rules();
		return isset( $rules[ $type ] ) && '' === self::refusal( (string) $tm_id, $type, $rules[ $type ] );
	}

	/**
	 * Whether an e-mail with this dedupe key was queued before (whatever happened to it since).
	 *
	 * @param string $dedupe_key Key.
	 * @return bool
	 */
	public static function is_queued( $dedupe_key ) {
		global $wpdb;
		$table = tmmt_table( 'email_queue' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $table WHERE dedupe_key = %s", substr( (string) $dedupe_key, 0, 190 ) ) );
	}

	/**
	 * Why an e-mail may not go out, or '' when it may.
	 *
	 * @param string $tm_id Recipient.
	 * @param string $type  E-mail type.
	 * @param array  $rule  [flag, member column].
	 * @return string
	 */
	private static function refusal( $tm_id, $type, $rule ) {
		global $wpdb;
		if ( ! TMMT_Email_Settings::type_allowed( $type ) ) {
			return __( 'switched off in Settings', 'tm-meeting-tools' );
		}
		$members = tmmt_table( 'members' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		$member = '' === $tm_id ? null : $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $members WHERE tm_id = %s ORDER BY id LIMIT 1", $tm_id ), ARRAY_A );
		if ( ! $member ) {
			return __( 'no member with this Toastmasters ID', 'tm-meeting-tools' );
		}
		list( $flag, $column ) = $rule;
		if ( $flag && ! in_array( $flag, TMMT_Members::decode_flags( $member['feature_flags'] ), true ) ) {
			/* translators: %s: feature flag name. */
			return sprintf( __( 'feature flag %s is off for this member', 'tm-meeting-tools' ), $flag );
		}
		if ( $column && empty( $member[ $column ] ) ) {
			/* translators: %s: member setting. */
			return sprintf( __( 'the member switched %s off', 'tm-meeting-tools' ), $column );
		}
		return '';
	}

	/**
	 * Hands out queued e-mails for sending: oldest first, at most $limit, and hides them from other ticks
	 * for LEASE_MINUTES. If the bridge never reports back, they come back after that.
	 *
	 * @param int $limit Max e-mails.
	 * @return array[] id, tm_id, name, type, subject, body, tries.
	 */
	public static function lease( $limit ) {
		global $wpdb;
		$table   = tmmt_table( 'email_queue' );
		$members = tmmt_table( 'members' );
		$now     = current_time( 'mysql' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names only.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT q.*, (SELECT name FROM $members m WHERE m.tm_id = q.tm_id ORDER BY m.id LIMIT 1) AS name FROM $table q WHERE q.status = 'queued' AND (q.leased_until IS NULL OR q.leased_until < %s) ORDER BY q.id LIMIT %d", $now, max( 1, (int) $limit ) ), ARRAY_A );
		$until = wp_date( 'Y-m-d H:i:s', time() + self::LEASE_MINUTES * MINUTE_IN_SECONDS );
		$out   = array();
		foreach ( (array) $rows as $r ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
			$wpdb->query( $wpdb->prepare( "UPDATE $table SET leased_until = %s, tries = tries + 1 WHERE id = %d", $until, $r['id'] ) );
			$out[] = array(
				'id'      => (int) $r['id'],
				'tm_id'   => (string) $r['tm_id'],
				'name'    => (string) $r['name'],
				'type'    => (string) $r['type'],
				'subject' => (string) $r['subject'],
				'body'    => (string) $r['body'],
				'tries'   => (int) $r['tries'] + 1,
			);
		}
		return $out;
	}

	/**
	 * Number of e-mails waiting to be sent (leased or not).
	 *
	 * @return int
	 */
	public static function queued_count() {
		global $wpdb;
		$table = tmmt_table( 'email_queue' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table WHERE status = 'queued'" );
	}

	/**
	 * The bridge's result for one e-mail. "failed" with retry puts it back in the queue until MAX_TRIES.
	 * Reporting "sent" twice changes nothing.
	 *
	 * @param int    $id     Queue ID.
	 * @param string $status sent|failed.
	 * @param string $error  Error text (failed).
	 * @param bool   $retry  Try again later.
	 * @return array|WP_Error id, status, tries.
	 */
	public static function report( $id, $status, $error = '', $retry = false ) {
		global $wpdb;
		$table = tmmt_table( 'email_queue' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE id = %d", $id ), ARRAY_A );
		if ( ! $row ) {
			return new WP_Error( 'tmmt_not_found', __( 'E-mail not found in the queue.', 'tm-meeting-tools' ), array( 'status' => 404 ) );
		}
		if ( 'sent' === $row['status'] ) {
			return self::short( $row );
		}
		$error = tmmt_clean_text( $error, 2000 );
		if ( 'sent' === $status ) {
			$set   = array( 'status' => 'sent', 'sent_at' => current_time( 'mysql' ), 'leased_until' => null, 'error' => null );
			$event = 'sent';
		} elseif ( $retry && (int) $row['tries'] < self::MAX_TRIES ) {
			$set   = array( 'status' => 'queued', 'leased_until' => null, 'error' => $error );
			$event = 'retry';
		} else {
			$set   = array( 'status' => 'failed', 'leased_until' => null, 'error' => $error );
			$event = 'failed';
		}
		$wpdb->update( $table, $set, array( 'id' => (int) $id ) );
		TMMT_Email_Log::write( $event, array_merge( $row, array( 'error' => $error ) ) );
		return self::short( array_merge( $row, $set ) );
	}

	/**
	 * @param array $row Queue row.
	 * @return array id, status, tries.
	 */
	private static function short( $row ) {
		return array(
			'id'     => (int) $row['id'],
			'status' => (string) $row['status'],
			'tries'  => (int) $row['tries'],
		);
	}
}
