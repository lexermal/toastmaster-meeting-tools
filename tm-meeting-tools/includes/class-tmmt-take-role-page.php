<?php
/**
 * The "Yes, take this role" page: ?tmmt_take=CODE on the home URL, a small standalone page (no theme,
 * phone first, light and dark). GET shows where the slot stands and, when it is open, a confirm button;
 * the confirm POST opens the take_role request. Mail apps and link scanners open links in e-mails by
 * themselves, so a plain GET must never book anything. While the club manager works (it asks WordPress
 * every minute) the page polls ?tmmt_take=CODE&tmmt_poll=1.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Take-role page.
 */
class TMMT_Take_Role_Page {

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'template_redirect', array( __CLASS__, 'route' ), 1 );
	}

	/**
	 * Handles the page, the confirm post and the poll.
	 */
	public static function route() {
		// phpcs:disable WordPress.Security.NonceVerification -- the single-use code is the secret; no login.
		if ( ! isset( $_GET['tmmt_take'] ) ) {
			return;
		}
		$code = preg_replace( '/[^A-Za-z0-9]/', '', sanitize_text_field( wp_unslash( $_GET['tmmt_take'] ) ) );
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		nocache_headers();
		header( 'Referrer-Policy: no-referrer' );
		header( 'X-Robots-Tag: noindex' );
		if ( isset( $_GET['tmmt_poll'] ) ) {
			$s = TMMT_Take_Role::state( $code );
			wp_send_json(
				array(
					'state' => $s['state'],
					'html'  => self::card( $s ),
				)
			);
		}
		if ( 'POST' === ( isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '' ) && isset( $_POST['tmmt_take_confirm'] ) ) {
			TMMT_Take_Role::confirm( $code );
			// After the post, a reload must not post again.
			wp_safe_redirect( TMMT_Take_Role::url( $code ) );
			exit;
		}
		// phpcs:enable
		status_header( 200 );
		header( 'Content-Type: text/html; charset=utf-8' );
		echo self::page( $code, TMMT_Take_Role::state( $code ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
		exit;
	}

	/**
	 * "Table Topics Master on Mon 13 Jan".
	 *
	 * @param array $c Code data.
	 * @return array{0:string,1:string} role label, date.
	 */
	private static function what( $c ) {
		$role = 'speaker' === $c['role'] ? __( 'Speaker', 'tm-meeting-tools' ) : TMMT_Role_Ladder::label( $c['role'] );
		return array( $role, wp_date( 'l j F', strtotime( $c['date'] . ' 12:00:00' ) ) );
	}

	/**
	 * Inner HTML for a state.
	 *
	 * @param array $s From TMMT_Take_Role::state().
	 * @return string
	 */
	public static function card( $s ) {
		$c = $s['c'];
		if ( 'invalid' === $s['state'] ) {
			return '<h1>' . esc_html__( 'This link doesn\'t work', 'tm-meeting-tools' ) . '</h1><p>' . esc_html__( 'Please sign up for roles on easy-Speak.', 'tm-meeting-tools' ) . '</p>';
		}
		list( $role, $date ) = self::what( $c );
		$es                  = '<p><a class="btn" href="' . esc_url( TMMT_Take_Role::easy_speak_url( $c['es_meeting_id'] ) ) . '">' . esc_html__( 'Open the meeting on easy-Speak', 'tm-meeting-tools' ) . '</a></p>';
		switch ( $s['state'] ) {
			case 'open':
				$ask = 'speaker' === $c['role']
					? __( 'The speech slot is still free. Shall we book it for you? You can fill in the title and description later in easy-Speak.', 'tm-meeting-tools' )
					: __( 'The role is still free. Shall we book it for you?', 'tm-meeting-tools' );
				/* translators: 1: role, 2: date. */
				return '<h1>' . esc_html( sprintf( __( '%1$s on %2$s', 'tm-meeting-tools' ), $role, $date ) ) . '</h1><p>' . esc_html( $ask ) . '</p>'
					. '<form method="post"><input type="hidden" name="tmmt_take_confirm" value="1"><button type="submit" class="btn">' . esc_html__( 'Yes, book it', 'tm-meeting-tools' ) . '</button></form>';
			case 'pending':
				return '<h1>' . esc_html__( 'Booking your role…', 'tm-meeting-tools' ) . '</h1><p class="spin" aria-hidden="true"></p><p>'
					/* translators: 1: role, 2: date. */
					. esc_html( sprintf( __( '%1$s on %2$s. This can take up to a minute.', 'tm-meeting-tools' ), $role, $date ) ) . '</p>';
			case 'assigned':
			case 'mine':
				$res  = TMMT_Resources::by_topic();
				$res  = isset( $res[ 'role_' . $c['role'] ] ) ? $res[ 'role_' . $c['role'] ][0] : null;
				/* translators: 1: role, 2: date. */
				$out  = '<h1>' . esc_html__( 'Done!', 'tm-meeting-tools' ) . '</h1><p>' . esc_html( sprintf( __( 'You\'re %1$s on %2$s.', 'tm-meeting-tools' ), $role, $date ) ) . '</p>';
				$out .= $res ? '<p><a href="' . esc_url( $res['link'] ) . '">' . esc_html( $res['title'] ) . '</a></p>' : '';
				if ( 'speaker' === $c['role'] ) {
					$out .= '<p>' . esc_html__( 'Fill in your speech title and description in easy-Speak whenever you\'re ready.', 'tm-meeting-tools' ) . '</p>' . $es;
				}
				return $out;
			case 'taken':
				return '<h1>' . esc_html__( 'Sorry, this role was just taken', 'tm-meeting-tools' ) . '</h1><p>' . esc_html__( 'Pick another one:', 'tm-meeting-tools' ) . '</p>' . $es;
			case 'expired':
				return '<h1>' . esc_html__( 'Too late for this link', 'tm-meeting-tools' ) . '</h1><p>' . esc_html__( 'The meeting has started, so roles can\'t be booked here any more.', 'tm-meeting-tools' ) . '</p>';
		}
		// failed, no_flag.
		return '<h1>' . esc_html__( 'That didn\'t work', 'tm-meeting-tools' ) . '</h1><p>' . esc_html__( 'Please sign up on easy-Speak:', 'tm-meeting-tools' ) . '</p>' . $es;
	}

	/**
	 * The whole page.
	 *
	 * @param string $code Code.
	 * @param array  $s    State.
	 * @return string
	 */
	private static function page( $code, $s ) {
		$poll = 'pending' === $s['state'] ? wp_json_encode( add_query_arg( 'tmmt_poll', '1', TMMT_Take_Role::url( $code ) ) ) : 'null';
		$slow = wp_json_encode( __( 'This takes longer than usual. You can close this page and open the link again later to see the result.', 'tm-meeting-tools' ) );
		ob_start();
		?>
<!doctype html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?php echo esc_html( __( 'Take this role', 'tm-meeting-tools' ) . ' | ' . get_bloginfo( 'name' ) ); ?></title>
<style>
:root{--bg:#f4f4f2;--card:#fff;--text:#222;--muted:#666;--btn:#004165;--btn-text:#fff}
@media (prefers-color-scheme:dark){:root{--bg:#121417;--card:#1e2227;--text:#eee;--muted:#aaa;--btn:#4a9fd8;--btn-text:#0b1620}}
*{box-sizing:border-box}
body{margin:0;background:var(--bg);color:var(--text);font:17px/1.5 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif}
main{max-width:480px;margin:0 auto;padding:24px 16px}
.site{color:var(--muted);font-size:14px;margin:0 0 12px}
.card{background:var(--card);border-radius:12px;padding:20px 18px;box-shadow:0 1px 3px rgba(0,0,0,.12)}
h1{font-size:22px;line-height:1.3;margin:0 0 12px}
p{margin:0 0 14px}
a{color:var(--btn)}
.btn{display:block;width:100%;text-align:center;background:var(--btn);color:var(--btn-text);border:0;border-radius:10px;padding:14px 16px;font:inherit;font-weight:600;text-decoration:none;cursor:pointer}
.spin{width:28px;height:28px;border:3px solid var(--muted);border-top-color:transparent;border-radius:50%;animation:s 1s linear infinite}
@keyframes s{to{transform:rotate(360deg)}}
@media (prefers-reduced-motion:reduce){.spin{animation:none}}
</style>
</head>
<body>
<main>
<p class="site"><?php echo esc_html( get_bloginfo( 'name' ) ); ?></p>
<div class="card" id="card" data-state="<?php echo esc_attr( $s['state'] ); ?>" aria-live="polite"><?php echo self::card( $s ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in card(). ?></div>
</main>
<script>
( function () {
	var url = <?php echo $poll; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON. ?>, slow = <?php echo $slow; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON. ?>, start = Date.now(), card = document.getElementById( 'card' );
	if ( ! url ) { return; }
	// The club manager picks the request up within about a minute; after 3 minutes say so and stop.
	function poll() {
		if ( Date.now() - start > 180000 ) {
			var p = document.createElement( 'p' );
			p.textContent = slow;
			card.appendChild( p );
			return;
		}
		fetch( url, { cache: 'no-store' } ).then( function ( r ) { return r.json(); } ).then( function ( d ) {
			if ( d.state === 'pending' ) { setTimeout( poll, 3000 ); return; }
			card.dataset.state = d.state;
			card.innerHTML = d.html;
		} ).catch( function () { setTimeout( poll, 5000 ); } );
	}
	setTimeout( poll, 3000 );
}() );
</script>
</body>
</html>
		<?php
		return ob_get_clean();
	}
}
