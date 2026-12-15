<?php
/**
 * Work only the club manager (bridge) can do, asked for from a page: forgot-link and take-role. The page
 * creates a request and polls its code; the bridge picks it up with the tick ability and reports the result.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Bridge requests.
 */
class TMMT_Requests {

	const TYPES    = array( 'forgot_link', 'take_role', 'release_role', 'refresh_meeting', 'reorder_speeches' );
	const STATUSES = array( 'open', 'done', 'failed' );

	/**
	 * Opens a request.
	 *
	 * @param string $type    One of TYPES.
	 * @param string $tm_id   Member it is for.
	 * @param array  $payload Whatever the bridge needs (e.g. es_meeting_id, es_role_item_id, slot).
	 * @return array|WP_Error id, code.
	 */
	public static function create( $type, $tm_id, $payload ) {
		global $wpdb;
		if ( ! in_array( $type, self::TYPES, true ) ) {
			return new WP_Error( 'tmmt_invalid', __( 'Unknown request type.', 'tm-meeting-tools' ) );
		}
		// Booking in easy-Speak is an outgoing write: only for members with the take_role feature flag.
		if ( 'take_role' === $type && ! tmmt_member_has_flag( (string) $tm_id, 'take_role' ) ) {
			return new WP_Error( 'tmmt_flag_off', __( 'Booking roles is not switched on for this member.', 'tm-meeting-tools' ) );
		}
		// The code is what a page polls with, so it must not be guessable.
		$code = wp_generate_password( 20, false );
		$wpdb->insert(
			tmmt_table( 'requests' ),
			array(
				'code'       => $code,
				'type'       => $type,
				'tm_id'      => substr( (string) $tm_id, 0, 30 ),
				// refresh_meeting remembers when it was asked: the schedule waits only so long.
				'payload'    => wp_json_encode( 'refresh_meeting' === $type ? (array) $payload + array( 'asked' => time() ) : (array) $payload ),
				'status'     => 'open',
				'created_at' => current_time( 'mysql' ),
			)
		);
		return array(
			'id'   => (int) $wpdb->insert_id,
			'code' => $code,
		);
	}

	/**
	 * Hands out open requests, hidden from other ticks for TMMT_Email_Queue::LEASE_MINUTES.
	 *
	 * @param int $limit Max requests.
	 * @return array[] id, type, tm_id, payload, created_at.
	 */
	public static function lease( $limit ) {
		global $wpdb;
		$table = tmmt_table( 'requests' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE status = 'open' AND (leased_until IS NULL OR leased_until < %s) ORDER BY id LIMIT %d", current_time( 'mysql' ), max( 1, (int) $limit ) ), ARRAY_A );
		$until = wp_date( 'Y-m-d H:i:s', time() + TMMT_Email_Queue::LEASE_MINUTES * MINUTE_IN_SECONDS );
		$out   = array();
		foreach ( (array) $rows as $r ) {
			$wpdb->update( $table, array( 'leased_until' => $until ), array( 'id' => (int) $r['id'] ) );
			$out[] = self::format( $r );
		}
		return $out;
	}

	/**
	 * Stores the bridge's result.
	 *
	 * @param int    $id     Request.
	 * @param string $status done|failed.
	 * @param array  $result E.g. { status: assigned|taken|failed, holder, error } for take-role.
	 * @return array|WP_Error The request.
	 */
	public static function report( $id, $status, $result ) {
		global $wpdb;
		$table = tmmt_table( 'requests' );
		if ( ! in_array( $status, array( 'done', 'failed' ), true ) ) {
			return new WP_Error( 'tmmt_invalid', __( 'Status must be done or failed.', 'tm-meeting-tools' ), array( 'status' => 400 ) );
		}
		$updated = $wpdb->update(
			$table,
			array(
				'status'       => $status,
				'result'       => wp_json_encode( (array) $result ),
				'done_at'      => current_time( 'mysql' ),
				'leased_until' => null,
			),
			array( 'id' => (int) $id )
		);
		$row = self::get( 'id', $id );
		if ( false === $updated || ! $row ) {
			return new WP_Error( 'tmmt_not_found', __( 'Request not found.', 'tm-meeting-tools' ), array( 'status' => 404 ) );
		}
		/**
		 * The bridge reported a request (the WhatsApp polls follow up on theirs).
		 */
		do_action( 'tmmt_request_reported', $row );
		return $row;
	}

	/**
	 * One request by ID or code.
	 *
	 * @param string     $by    id|code.
	 * @param int|string $value Value.
	 * @return array|null
	 */
	public static function get( $by, $value ) {
		global $wpdb;
		$table = tmmt_table( 'requests' );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		$row = 'code' === $by
			? $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE code = %s", (string) $value ), ARRAY_A )
			: $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE id = %d", (int) $value ), ARRAY_A );
		// phpcs:enable
		return $row ? self::format( $row ) : null;
	}

	/**
	 * Casts a row. The code is left out: only the page that created the request knows it.
	 *
	 * @param array $r Row.
	 * @return array
	 */
	private static function format( $r ) {
		$payload = json_decode( (string) $r['payload'], true );
		$result  = null === $r['result'] ? null : json_decode( (string) $r['result'], true );
		return array(
			'id'         => (int) $r['id'],
			'type'       => (string) $r['type'],
			'tm_id'      => (string) $r['tm_id'],
			'payload'    => is_array( $payload ) ? $payload : array(),
			'status'     => (string) $r['status'],
			'result'     => is_array( $result ) ? $result : null,
			'created_at' => (string) $r['created_at'],
		);
	}
}
