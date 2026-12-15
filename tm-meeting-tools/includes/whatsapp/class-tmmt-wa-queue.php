<?php
/**
 * Messages to the club group (table wa_messages): the send queue and log. A dedupe key makes the
 * minute cron safe to repeat, and a poll's row is where an incoming vote finds its meeting and options.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Queue.
 */
class TMMT_WA_Queue {

	const MAX_TRIES = 5;
	const PER_RUN   = 5;

	/**
	 * Queues a message. The same dedupe key twice is a no-op.
	 *
	 * @param array $m kind, body, optional meeting_id, dedupe_key, poll (options), closes_at (timestamp), status.
	 */
	public static function add( $m ) {
		global $wpdb;
		$table = tmmt_table( 'wa_messages' );
		if ( ! empty( $m['dedupe_key'] ) && self::has( $m['dedupe_key'] ) ) {
			return;
		}
		// A second cron run racing us loses on the unique key, which is fine.
		$wpdb->suppress_errors( true );
		$wpdb->insert(
			$table,
			array(
				'kind'       => $m['kind'],
				'meeting_id' => (int) ( $m['meeting_id'] ?? 0 ),
				'dedupe_key' => $m['dedupe_key'] ?? null,
				'body'       => $m['body'],
				'poll'       => isset( $m['poll'] ) ? wp_json_encode( $m['poll'] ) : null,
				'closes_at'  => (int) ( $m['closes_at'] ?? 0 ),
				'status'     => $m['status'] ?? 'queued',
				'created_at' => current_time( 'mysql' ),
			)
		);
		$wpdb->suppress_errors( false );
	}

	/**
	 * Whether a dedupe key was used.
	 *
	 * @param string $key Key.
	 * @return bool
	 */
	public static function has( $key ) {
		global $wpdb;
		$table = tmmt_table( 'wa_messages' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $table WHERE dedupe_key = %s", $key ) );
	}

	/**
	 * Sends what is waiting. Only one run at a time.
	 */
	public static function flush() {
		global $wpdb;
		$group = (string) TMMT_WA::get( 'group' );
		if ( '' === $group || ! TMMT_WA_Client::configured() || ! $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', tmmt_lock_name( 'tmmt_wa_send' ) ) ) ) {
			return;
		}
		$table = tmmt_table( 'wa_messages' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE status = 'queued' ORDER BY id LIMIT %d", self::PER_RUN ), ARRAY_A );
		foreach ( (array) $rows as $row ) {
			if ( (int) $row['closes_at'] && (int) $row['closes_at'] <= time() ) {
				$wpdb->update( $table, array( 'status' => 'failed', 'error' => __( 'Too late to send.', 'tm-meeting-tools' ) ), array( 'id' => $row['id'] ) );
				continue;
			}
			$res = self::send( $group, $row );
			if ( is_wp_error( $res ) ) {
				// No answer or a server error: it may have been posted. Sending again could post it twice,
				// so a person looks at the group and presses Retry.
				$status = TMMT_WA_Client::status( $res );
				if ( 'tmmt_wa_http' === $res->get_error_code() && ( $status < 300 || $status >= 500 ) ) {
					$error = $res->get_error_message() . ' ' . __( 'It may have been posted: check the group before you press Retry.', 'tm-meeting-tools' );
					$wpdb->update( $table, array( 'status' => 'failed', 'error' => $error ), array( 'id' => $row['id'] ) );
					break;
				}
				// Allowance used up for the weekly post: hand it to the VP Education instead.
				$weekly = 'theme' === $row['kind'] || 0 === strpos( (string) $row['dedupe_key'], 'roles-poll:' );
				if ( 'tmmt_wa_quota' === $res->get_error_code() && $weekly && TMMT_WA_Fallback::send( (int) $row['meeting_id'] ) ) {
					break;
				}
				$tries = (int) $row['tries'] + 1;
				$wpdb->update(
					$table,
					array(
						'tries'  => $tries,
						'error'  => $res->get_error_message(),
						'status' => $tries >= self::MAX_TRIES ? 'failed' : 'queued',
					),
					array( 'id' => $row['id'] )
				);
				// The poll must not arrive before its announcement: stop and try again next minute.
				break;
			}
			$wpdb->update(
				$table,
				array(
					'status'     => 'sent',
					'error'      => null,
					'message_id' => (string) ( $res['idMessage'] ?? '' ),
					'sent_at'    => current_time( 'mysql' ),
				),
				array( 'id' => $row['id'] )
			);
		}
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', tmmt_lock_name( 'tmmt_wa_send' ) ) );
	}

	/**
	 * One message.
	 *
	 * @param string $group Chat id.
	 * @param array  $row   Queue row.
	 * @return array|WP_Error
	 */
	private static function send( $group, $row ) {
		$poll = json_decode( (string) $row['poll'], true );
		if ( ! $poll ) {
			return TMMT_WA_Client::call( 'sendMessage', array( 'chatId' => $group, 'message' => $row['body'] ) );
		}
		return TMMT_WA_Client::call(
			'sendPoll',
			array(
				'chatId'          => $group,
				'message'         => $row['body'],
				'options'         => array_map( static fn( $o ) => array( 'optionName' => $o['label'] ), $poll ),
				'multipleAnswers' => false,
			)
		);
	}

	/**
	 * Latest messages for the admin log.
	 *
	 * @param int $limit Rows.
	 * @return array[]
	 */
	public static function recent( $limit = 30 ) {
		global $wpdb;
		$table = tmmt_table( 'wa_messages' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE status <> 'skipped' ORDER BY id DESC LIMIT %d", $limit ), ARRAY_A );
	}

	/**
	 * Retry or cancel from the log. A cancelled row keeps its dedupe key, so it isn't queued again.
	 *
	 * @param int  $id    Row.
	 * @param bool $retry Retry (else cancel).
	 */
	public static function retry_or_cancel( $id, $retry ) {
		global $wpdb;
		$data  = $retry ? array( 'status' => 'queued', 'tries' => 0, 'error' => null ) : array( 'status' => 'skipped' );
		$table = tmmt_table( 'wa_messages' );
		// Only waiting or failed ones: a sent or handed-over message must not be posted again.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		if ( in_array( $wpdb->get_var( $wpdb->prepare( "SELECT status FROM $table WHERE id = %d", $id ) ), array( 'queued', 'failed' ), true ) ) {
			$wpdb->update( $table, $data, array( 'id' => (int) $id ) );
		}
	}
}
