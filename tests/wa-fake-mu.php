<?php
/**
 * Test helper, never shipped: fakes Green API so the WhatsApp admin page works without a number. Use:
 *   docker compose cp tests/wa-fake-mu.php wordpress:/var/www/html/wp-content/mu-plugins/
 * and delete it there afterwards. The option wa_fake_state (authorized | notAuthorized) picks the state.
 */

defined( 'GREEN_API_URL' ) || define( 'GREEN_API_URL', 'https://fake.green' );
defined( 'GREEN_API_INSTANCE_ID' ) || define( 'GREEN_API_INSTANCE_ID', '1101' );
defined( 'GREEN_API_TOKEN' ) || define( 'GREEN_API_TOKEN', 'fake' );

add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		if ( ! preg_match( '#/waInstance[^/]+/([A-Za-z]+)/#', $url, $m ) ) {
			return $pre;
		}
		$settings = get_option( 'wa_fake_settings', array( 'wid' => '46700000000@c.us', 'webhookUrl' => '' ) );
		$names    = array( '46701111111@c.us' => 'Anna', '46702222222@c.us' => 'Bert' );
		$query    = array();
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$body = empty( $args['body'] ) ? array() : json_decode( $args['body'], true );
		switch ( $m[1] ) {
			case 'getStateInstance':
				$out = array( 'stateInstance' => get_option( 'wa_fake_state', 'notAuthorized' ) );
				break;
			case 'qr':
				// A 1x1 black PNG.
				$out = array( 'type' => 'qrCode', 'message' => 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAAAAAA6fptVAAAACklEQVR4nGNgAAAAAgABSK+kcQAAAABJRU5ErkJggg==' );
				break;
			case 'getSettings':
				$out = $settings;
				break;
			case 'setSettings':
				update_option( 'wa_fake_settings', array_merge( $settings, $body ) );
				$out = array( 'saveSettings' => true );
				break;
			case 'logout':
				update_option( 'wa_fake_state', 'notAuthorized' );
				$out = array( 'isLogout' => true );
				break;
			case 'getContacts':
				$out = array( array( 'id' => 'quiet@g.us' ), array( 'id' => 'club@g.us' ) );
				break;
			case 'getChats':
				$out = array( array( 'id' => 'club@g.us' ) );
				break;
			case 'getGroupData':
				$id  = $body['groupId'] ?? $query['groupId'];
				$out = array(
					'subject'      => 'club@g.us' === $id ? 'Malmö Toastmasters members and friends' : 'Old board planning',
					'participants' => array( array( 'id' => '46700000000@c.us', 'isAdmin' => true ), array( 'id' => '46701111111@c.us' ), array( 'id' => '46702222222@c.us' ) ),
				);
				break;
			case 'getContactInfo':
				$out = array( 'name' => $names[ $body['chatId'] ?? '' ] ?? 'Club bot' );
				break;
			case 'sendMessage':
			case 'sendPoll':
				$out = array( 'idMessage' => wp_generate_password( 12, false ) );
				break;
			default:
				$out = array();
		}
		return array( 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( $out ), 'headers' => array() );
	},
	10,
	3
);
