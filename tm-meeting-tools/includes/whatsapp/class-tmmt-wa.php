<?php
/**
 * The WhatsApp connection: settings, QR login and logout (with the webhook set up and removed)
 * and which member each person in the club group is.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Connection and matching.
 */
class TMMT_WA {

	const OPTION = 'tmmt_wa';

	/**
	 * One stored setting: group, group_name, secret, state.
	 *
	 * @param string $key     Name.
	 * @param mixed  $default Fallback.
	 * @return mixed
	 */
	public static function get( $key, $default = '' ) {
		$all = (array) get_option( self::OPTION, array() );
		return $all[ $key ] ?? $default;
	}

	/**
	 * Stores settings.
	 *
	 * @param array $values Name => value.
	 */
	public static function set( $values ) {
		update_option( self::OPTION, array_merge( (array) get_option( self::OPTION, array() ), $values ), false );
	}

	/**
	 * The secret Green API sends back with every webhook.
	 *
	 * @return string
	 */
	public static function secret() {
		$secret = (string) self::get( 'secret' );
		if ( '' === $secret ) {
			$secret = wp_generate_password( 40, false );
			self::set( array( 'secret' => $secret ) );
		}
		return $secret;
	}

	/**
	 * Where Green API posts to.
	 *
	 * @return string
	 */
	public static function webhook_url() {
		return rest_url( 'tmmt/v1/wa-webhook' );
	}

	/**
	 * authorized | notAuthorized | starting | ... or '' when it can't be asked.
	 *
	 * @return string
	 */
	public static function state() {
		$res     = TMMT_WA_Client::call( 'getStateInstance' );
		$limited = static fn( $r ) => is_wp_error( $r ) && 429 === (int) ( $r->get_error_data()['status'] ?? 0 );
		if ( $limited( $res ) ) {
			sleep( 1 );
			$res = TMMT_WA_Client::call( 'getStateInstance' );
			// Asked too often is not the same as disconnected: go by what we knew.
			if ( $limited( $res ) ) {
				return (string) self::get( 'state' );
			}
		}
		$state = is_wp_error( $res ) ? '' : sanitize_key( (string) ( $res['stateInstance'] ?? '' ) );
		if ( '' !== $state ) {
			// sanitize_key lowercases; compare lowercase everywhere.
			self::set( array( 'state' => $state ) );
		}
		return $state;
	}

	/**
	 * A login QR code as base64 PNG.
	 *
	 * @return string|WP_Error
	 */
	public static function qr() {
		$res = TMMT_WA_Client::call( 'qr' );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		if ( 'qrCode' !== ( $res['type'] ?? '' ) ) {
			return new WP_Error( 'tmmt_wa_qr', __( 'No QR code yet. Try again in a moment.', 'tm-meeting-tools' ) );
		}
		return (string) $res['message'];
	}

	/**
	 * Whose webhook the instance has: ours, none, or the other site's address. One instance serves one
	 * site, so a test site must not silently take over (or log out) the live one.
	 *
	 * @return array|WP_Error owner (ours|none|other), url, settings.
	 */
	public static function webhook_owner() {
		$s = TMMT_WA_Client::call( 'getSettings' );
		if ( is_wp_error( $s ) ) {
			return $s;
		}
		$url   = (string) ( $s['webhookUrl'] ?? '' );
		$owner = '' === $url ? 'none' : ( self::webhook_url() === $url ? 'ours' : 'other' );
		return array(
			'owner'    => $owner,
			'url'      => $url,
			'settings' => $s,
		);
	}

	/**
	 * Points the instance's webhook here. Only writes when something differs: setSettings restarts the
	 * instance and takes up to 5 minutes.
	 *
	 * @param bool $takeover Replace another site's webhook.
	 * @return string|WP_Error 'ok' (already set), 'changed' or an error.
	 */
	public static function ensure_webhook( $takeover = false ) {
		$now = self::webhook_owner();
		if ( is_wp_error( $now ) ) {
			return $now;
		}
		if ( 'other' === $now['owner'] && ! $takeover ) {
			/* translators: %s: URL. */
			return new WP_Error( 'tmmt_wa_taken', sprintf( __( 'This WhatsApp instance is in use by %s.', 'tm-meeting-tools' ), $now['url'] ) );
		}
		$want = array(
			'webhookUrl'                => self::webhook_url(),
			'webhookUrlToken'           => 'Bearer ' . self::secret(),
			'incomingWebhook'           => 'yes',
			'outgoingWebhook'           => 'yes',
			'outgoingMessageWebhook'    => 'yes',
			'outgoingAPIMessageWebhook' => 'yes',
			'pollMessageWebhook'        => 'yes',
			'stateWebhook'              => 'yes',
		);
		if ( ! array_diff_assoc( $want, array_map( 'strval', array_filter( $now['settings'], 'is_scalar' ) ) ) ) {
			return 'ok';
		}
		$res = TMMT_WA_Client::call( 'setSettings', $want );
		return is_wp_error( $res ) ? $res : 'changed';
	}

	/**
	 * Removes our webhook, then logs the number out.
	 *
	 * @param bool $takeover Also when the webhook belongs to another site.
	 * @return true|WP_Error
	 */
	public static function logout( $takeover = false ) {
		$now = self::webhook_owner();
		if ( is_wp_error( $now ) ) {
			return $now;
		}
		if ( 'other' === $now['owner'] && ! $takeover ) {
			/* translators: %s: URL. */
			return new WP_Error( 'tmmt_wa_taken', sprintf( __( 'This WhatsApp instance is in use by %s.', 'tm-meeting-tools' ), $now['url'] ) );
		}
		$res = TMMT_WA_Client::call(
			'setSettings',
			array(
				'webhookUrl'      => '',
				'webhookUrlToken' => '',
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$res = TMMT_WA_Client::call( 'logout' );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		TMMT_WA_Sync::clear();
		self::set( array( 'state' => 'notauthorized' ) );
		return true;
	}

	/**
	 * Every id one WhatsApp user goes by: a vote may carry the phone or the lid form.
	 *
	 * @param string $id Participant or voter id.
	 * @return string[]
	 */
	public static function aliases( $id ) {
		foreach ( TMMT_WA_Sync::people() as $pid => $p ) {
			$all = array_filter( array( (string) $pid, $p['lid'], $p['phone'] ? $p['phone'] . '@c.us' : '' ) );
			if ( in_array( $id, $all, true ) ) {
				return $all;
			}
		}
		return array( $id );
	}

	/**
	 * The member behind a WhatsApp user.
	 *
	 * @param string $id Voter id.
	 * @return array|null id, tm_id, name, wa_id.
	 */
	public static function member( $id ) {
		global $wpdb;
		$table = tmmt_table( 'members' );
		$ids   = self::aliases( $id );
		$in    = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL -- table name and placeholders only.
		return $wpdb->get_row( $wpdb->prepare( "SELECT id, tm_id, name, wa_id FROM $table WHERE wa_id IN ($in) ORDER BY id LIMIT 1", $ids ), ARRAY_A );
	}

	/**
	 * Sets (or clears) a member's WhatsApp user. Each user belongs to one member.
	 *
	 * @param int    $member_id Member.
	 * @param string $wa_id     Participant id, '' = none.
	 */
	public static function match( $member_id, $wa_id ) {
		global $wpdb;
		$table = tmmt_table( 'members' );
		if ( '' !== $wa_id ) {
			$wpdb->update( $table, array( 'wa_id' => '' ), array( 'wa_id' => $wa_id ) );
		}
		$wpdb->update( $table, array( 'wa_id' => $wa_id ), array( 'id' => (int) $member_id ) );
	}

	/**
	 * How to address a member in the group.
	 *
	 * @param string $wa_id Their id.
	 * @param string $name  Fallback name.
	 * @return string "@<number>" or the first name.
	 */
	public static function mention( $wa_id, $name ) {
		foreach ( self::aliases( $wa_id ) as $id ) {
			if ( str_ends_with( $id, '@c.us' ) ) {
				return '@' . strstr( $id, '@', true );
			}
		}
		return strtok( $name, ' ' );
	}
}
