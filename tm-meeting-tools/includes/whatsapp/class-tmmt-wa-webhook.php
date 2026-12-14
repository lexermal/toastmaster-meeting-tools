<?php
/**
 * REST route Green API posts to: POST tmmt/v1/wa-webhook, with our secret in the Authorization header.
 * Only votes in the club group and connection changes are used. Nothing else is stored or logged.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Webhook.
 */
class TMMT_WA_Webhook {

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action(
			'rest_api_init',
			static function () {
				register_rest_route(
					'tmmt/v1',
					'/wa-webhook',
					array(
						'methods'             => 'POST',
						'callback'            => array( __CLASS__, 'handle' ),
						'permission_callback' => array( __CLASS__, 'allowed' ),
					)
				);
			}
		);
	}

	/**
	 * Whether the request carries our secret.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return bool
	 */
	public static function allowed( $req ) {
		$sent = trim( preg_replace( '/^Bearer\s+/i', '', (string) $req->get_header( 'authorization' ) ) );
		return '' !== (string) TMMT_WA::get( 'secret' ) && hash_equals( (string) TMMT_WA::get( 'secret' ), $sent );
	}

	/**
	 * One event. Always 200 for an authorised call, so the provider doesn't retry what we ignore.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return array|WP_Error
	 */
	public static function handle( $req ) {
		$e = TMMT_WA_Client::parse_webhook( $req->get_json_params() );
		if ( 'state' === $e['type'] ) {
			TMMT_WA::set( array( 'state' => $e['state'] ) );
			if ( 'authorized' === $e['state'] ) {
				TMMT_WA_Sync::start();
			}
		} elseif ( 'poll' === $e['type'] && '' !== $e['chat'] && $e['chat'] === TMMT_WA::get( 'group' ) ) {
			if ( ! TMMT_WA_Polls::apply( $e['poll_id'], $e['votes'], $e['time'] ) ) {
				// Busy with the same poll: an error makes the provider send it again.
				return new WP_Error( 'tmmt_wa_busy', 'busy', array( 'status' => 503 ) );
			}
		}
		return array( 'ok' => true );
	}
}
