<?php
/**
 * The only place that knows the WhatsApp provider (Green API): HTTP calls and webhook payloads.
 * Credentials come from Meeting Tools > Settings or the constants GREEN_API_URL,
 * GREEN_API_INSTANCE_ID and GREEN_API_TOKEN (wp-config.php). The token is part of every URL, so URLs never go into an error message or a log.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Green API client.
 */
class TMMT_WA_Client {

	/** Access data entered under Meeting Tools > Settings: url, instance, token. */
	const OPTION = 'tmmt_wa_api';

	/**
	 * One access value: from the settings page, else from wp-config.php.
	 *
	 * @param string $key url|instance|token.
	 * @return string
	 */
	public static function credential( $key ) {
		$saved = (array) get_option( self::OPTION, array() );
		if ( ! empty( $saved[ $key ] ) ) {
			return (string) $saved[ $key ];
		}
		$constant = array( 'url' => 'GREEN_API_URL', 'instance' => 'GREEN_API_INSTANCE_ID', 'token' => 'GREEN_API_TOKEN' )[ $key ];
		return defined( $constant ) ? (string) constant( $constant ) : '';
	}

	/**
	 * Whether all three are set.
	 *
	 * @return bool
	 */
	public static function configured() {
		return self::credential( 'url' ) && self::credential( 'instance' ) && self::credential( 'token' );
	}

	/**
	 * The configured instance, to check that a webhook is meant for us.
	 *
	 * @return string
	 */
	public static function instance_id() {
		return self::credential( 'instance' );
	}

	/**
	 * One API call.
	 *
	 * @param string     $api   Method name, e.g. sendMessage.
	 * @param array|null $body  JSON body (makes it a POST).
	 * @param array      $query Query parameters.
	 * @return array|WP_Error Decoded JSON.
	 */
	public static function call( $api, $body = null, $query = array() ) {
		if ( ! self::configured() ) {
			return new WP_Error( 'tmmt_wa_config', __( 'The Green API credentials are not set.', 'tm-meeting-tools' ) );
		}
		$url = rtrim( self::credential( 'url' ), '/' ) . '/waInstance' . rawurlencode( self::instance_id() ) . '/' . $api . '/' . rawurlencode( self::credential( 'token' ) );
		if ( $query ) {
			$url = add_query_arg( $query, $url );
		}
		$args = array(
			'method'  => null === $body ? 'GET' : 'POST',
			'timeout' => 20,
		);
		if ( null !== $body ) {
			$args['headers'] = array( 'Content-Type' => 'application/json' );
			$args['body']    = wp_json_encode( $body );
		}
		$res = wp_remote_request( $url, $args );
		if ( is_wp_error( $res ) ) {
			/* translators: %s: API method. */
			return new WP_Error( 'tmmt_wa_http', sprintf( __( 'WhatsApp service not reachable (%s).', 'tm-meeting-tools' ), $api ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$json = json_decode( wp_remote_retrieve_body( $res ), true );
		// The provider's own status for "this month's allowance is used up".
		if ( 466 === $code ) {
			return new WP_Error( 'tmmt_wa_quota', __( 'The monthly limit of the WhatsApp service (Green API) is used up. Upgrade the plan or wait for next month.', 'tm-meeting-tools' ), array( 'status' => $code ) );
		}
		if ( $code < 200 || $code > 299 || ! is_array( $json ) ) {
			/* translators: 1: API method, 2: HTTP status. */
			return new WP_Error( 'tmmt_wa_http', sprintf( __( 'WhatsApp service error (%1$s, HTTP %2$d).', 'tm-meeting-tools' ), $api, $code ), array( 'status' => $code ) );
		}
		return $json;
	}

	/**
	 * A read, waiting and trying once more when the provider is busy (it also answers 500 to quick
	 * successive group reads). Never for sending: a retried send can post twice.
	 *
	 * @param string     $api   Method.
	 * @param array|null $body  Body.
	 * @param array      $query Query.
	 * @return array|WP_Error
	 */
	public static function read( $api, $body = null, $query = array() ) {
		$res = self::call( $api, $body, $query );
		if ( self::limited( $res ) || 500 <= self::status( $res ) ) {
			sleep( 1 );
			$res = self::call( $api, $body, $query );
		}
		return $res;
	}

	/**
	 * The HTTP status of a failed call, 0 when there was no answer or no error.
	 *
	 * @param mixed $res Result.
	 * @return int
	 */
	public static function status( $res ) {
		return is_wp_error( $res ) ? (int) ( $res->get_error_data()['status'] ?? 0 ) : 0;
	}

	/**
	 * Whether the provider refused because of too many requests.
	 *
	 * @param mixed $res Result.
	 * @return bool
	 */
	public static function limited( $res ) {
		return 429 === self::status( $res );
	}

	/**
	 * What a webhook body says, reduced to what the plugin uses. Everything else is "other" and is
	 * neither stored nor logged.
	 *
	 * @param array $b Decoded body.
	 * @return array type: poll (chat, poll_id, time, votes: label => voter ids) | state (state) | other.
	 */
	public static function parse_webhook( $b ) {
		$other = array( 'type' => 'other' );
		if ( ! is_array( $b ) || (string) ( $b['instanceData']['idInstance'] ?? '' ) !== self::instance_id() ) {
			return $other;
		}
		$kind = (string) ( $b['typeWebhook'] ?? '' );
		if ( 'stateInstanceChanged' === $kind ) {
			return array(
				'type'  => 'state',
				'state' => sanitize_key( (string) ( $b['stateInstance'] ?? '' ) ),
			);
		}
		// The connected account's own votes arrive as outgoing messages.
		if ( ! in_array( $kind, array( 'incomingMessageReceived', 'outgoingMessageReceived' ), true ) || 'pollUpdateMessage' !== ( $b['messageData']['typeMessage'] ?? '' ) ) {
			return $other;
		}
		$poll  = (array) ( $b['messageData']['pollMessageData'] ?? array() );
		$votes = array();
		foreach ( (array) ( $poll['votes'] ?? array() ) as $v ) {
			$votes[ (string) ( $v['optionName'] ?? '' ) ] = array_map( 'sanitize_text_field', (array) ( $v['optionVoters'] ?? array() ) );
		}
		return array(
			'type'    => 'poll',
			'chat'    => (string) ( $b['senderData']['chatId'] ?? '' ),
			'poll_id' => sanitize_text_field( (string) ( $poll['stanzaId'] ?? '' ) ),
			'time'    => (int) ( $b['timestamp'] ?? 0 ),
			'votes'   => $votes,
		);
	}
}
