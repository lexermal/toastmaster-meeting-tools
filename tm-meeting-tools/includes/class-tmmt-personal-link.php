<?php
/**
 * Personal links to the progress page (plan section 10): a short random code per member, e.g.
 * …/progress/7fQ2xK9mPa4tLw (14 characters from 62, ~83 bits, can't be guessed). "Send new personal
 * link" replaces the code, so the old link stops working. Lookups are rate-limited per IP.
 *
 * The code stays in the address and no cookie is set: two personal links (a mentor testing a mentee's
 * view, two people on one computer) open side by side in one browser, each showing its own member. Every
 * link and form on the page carries the code. Older links in the form …/progress/?k=CODE keep working.
 *
 * Forgot link: a member types their easy-Speak username; a forgot_link request goes to the club manager,
 * which e-mails the link to their easy-Speak address. Same answer for known and unknown usernames.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Personal links.
 */
class TMMT_Personal_Link {

	const CODE_LENGTH = 14;

	/** Query var of the code in …/progress/CODE (set by the rewrite rule). */
	const QUERY_VAR = 'tmmt_k';

	/** Bump to flush the rewrite rules again after a change to them (plugin upgrade). */
	const REWRITE_VERSION = '1';

	/** Wrong codes one IP may try per window before it is blocked for the rest of it. */
	const MAX_BAD_LOOKUPS = 10;
	const WINDOW          = 15 * MINUTE_IN_SECONDS;

	/** Forgot-link limits: per username per hour / per day, per IP per day, whole site per day. */
	const FORGOT_PER_USER_DAY = 3;
	const FORGOT_PER_IP_DAY   = 5;
	const FORGOT_GLOBAL_DAY   = 30;

	/**
	 * Hooks: the …/progress/CODE address.
	 */
	public static function init() {
		add_filter( 'query_vars', static fn( $vars ) => array_merge( $vars, array( self::QUERY_VAR ) ) );
		add_action( 'init', array( __CLASS__, 'rewrite' ) );
	}

	/**
	 * Rewrite rule for the progress page with a code as the last path segment. The rules are flushed once
	 * when the page's address or the rule changes (activation, upgrade, page renamed or moved), not on
	 * every request: flushing is slow.
	 */
	public static function rewrite() {
		$url = self::page_url();
		if ( '' === $url || ! get_option( 'permalink_structure' ) ) {
			return;
		}
		$uri = get_page_uri( (int) get_option( 'tmmt_progress_page_id' ) );
		if ( ! $uri ) {
			return;
		}
		add_rewrite_rule( '^' . preg_quote( $uri, '#' ) . '/([A-Za-z0-9]{' . self::CODE_LENGTH . '})/?$', 'index.php?pagename=' . $uri . '&' . self::QUERY_VAR . '=$matches[1]', 'top' );
		$stamp = $uri . '|' . self::REWRITE_VERSION;
		if ( get_option( 'tmmt_progress_rewrite' ) !== $stamp ) {
			flush_rewrite_rules( false );
			update_option( 'tmmt_progress_rewrite', $stamp, false );
		}
	}

	/**
	 * A new random code.
	 *
	 * @return string
	 */
	public static function generate_code() {
		$chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
		$code  = '';
		for ( $i = 0; $i < self::CODE_LENGTH; $i++ ) {
			$code .= $chars[ random_int( 0, 61 ) ];
		}
		return $code;
	}

	/**
	 * Gives a member a new code; the old link stops working.
	 *
	 * @param string $tm_id Member.
	 * @return string|WP_Error The new code.
	 */
	public static function regenerate( $tm_id ) {
		global $wpdb;
		$table = tmmt_table( 'members' );
		if ( '' === (string) $tm_id ) {
			return new WP_Error( 'tmmt_invalid', __( 'This member has no Toastmasters ID yet.', 'tm-meeting-tools' ) );
		}
		$code = self::generate_code();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		$done = $wpdb->query( $wpdb->prepare( "UPDATE $table SET link_code = %s WHERE tm_id = %s", $code, $tm_id ) );
		return $done ? $code : new WP_Error( 'tmmt_not_found', __( 'Member not found.', 'tm-meeting-tools' ) );
	}

	/**
	 * "Send new personal link": new code + the e-mail in the queue (no flag needed, an officer sends it on
	 * purpose). The forgot-link e-mail is the same text with its own type (flag email_forgot_link): it is
	 * checked first, so a refused one doesn't break the member's current link.
	 *
	 * @param string $tm_id Member.
	 * @param string $type  personal_link|forgot_link.
	 * @return array|WP_Error url, queue_id.
	 */
	public static function send_new( $tm_id, $type = 'personal_link' ) {
		global $wpdb;
		if ( 'personal_link' !== $type && ! TMMT_Email_Queue::allowed( (string) $tm_id, $type ) ) {
			return new WP_Error( 'tmmt_email_skipped', __( 'This e-mail is switched off for this member.', 'tm-meeting-tools' ) );
		}
		// Checked before regenerate(): without a page the link would lead nowhere and the old code be lost.
		if ( '' === self::page_url() ) {
			return new WP_Error( 'tmmt_no_progress_page', __( 'No link sent: there is no progress page yet. Add a published page with the shortcode [tm_progress] (for example /progress/), then try again.', 'tm-meeting-tools' ) );
		}
		$code = self::regenerate( $tm_id );
		if ( is_wp_error( $code ) ) {
			return $code;
		}
		$url    = self::url( $code );
		$member = wp_list_filter( TMMT_Members::all(), array( 'tm_id' => (string) $tm_id ) );
		$member = reset( $member );
		/* translators: %s: member's first name. */
		$body  = '<p>' . esc_html( sprintf( __( 'Hi %s,', 'tm-meeting-tools' ), strtok( $member['name'], ' ' ) ) ) . '</p>';
		$body .= '<p>' . esc_html__( 'Here is your personal link to your progress page:', 'tm-meeting-tools' ) . ' <a href="' . esc_url( $url ) . '">' . esc_html( $url ) . '</a></p>';
		$body .= '<p>' . esc_html__( 'This link replaces any link you got before; older links no longer work. Keep this e-mail, or request a new link with your easy-Speak username on the page.', 'tm-meeting-tools' ) . '</p>';
		$queued = TMMT_Email_Queue::enqueue( (string) $tm_id, $type, __( 'Your personal progress page', 'tm-meeting-tools' ), $body );
		if ( is_wp_error( $queued ) ) {
			return $queued;
		}
		$wpdb->update( tmmt_table( 'members' ), array( 'link_sent_at' => current_time( 'mysql' ) ), array( 'tm_id' => (string) $tm_id ) );
		return array(
			'url'      => $url,
			'queue_id' => $queued,
		);
	}

	/**
	 * The progress page: the first published page with the [tm_progress] shortcode (remembered).
	 *
	 * @return string URL, '' when there is none.
	 */
	public static function page_url() {
		global $wpdb;
		$id = (int) get_option( 'tmmt_progress_page_id' );
		if ( ! $id || 'publish' !== get_post_status( $id ) || ! has_shortcode( (string) get_post_field( 'post_content', $id ), 'tm_progress' ) ) {
			$id = (int) $wpdb->get_var( "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type = 'page' AND post_content LIKE '%[tm\\_progress%' ORDER BY ID LIMIT 1" );
			update_option( 'tmmt_progress_page_id', $id, false );
		}
		return $id ? get_permalink( $id ) : '';
	}

	/**
	 * Personal link for a code.
	 *
	 * @param string $code    Code.
	 * @param string $path_id Optional path to open.
	 * @return string
	 */
	public static function url( $code, $path_id = '' ) {
		$page = self::page_url();
		$args = '' !== $path_id ? array( 'path' => $path_id ) : array();
		// Pretty permalinks: the code is the last path segment (rewrite()). Plain permalinks: ?k=CODE.
		if ( '' !== $page && get_option( 'permalink_structure' ) && false === strpos( $page, '?' ) ) {
			return add_query_arg( $args, trailingslashit( $page ) . rawurlencode( $code ) . '/' );
		}
		return add_query_arg( array( 'k' => $code ) + $args, '' !== $page ? $page : home_url( '/' ) );
	}

	/**
	 * Code of the current request: from …/progress/CODE, or the older ?k=CODE. '' when none.
	 *
	 * @return string
	 */
	public static function request_code() {
		$code = (string) get_query_var( self::QUERY_VAR );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the code is the credential itself.
		if ( '' === $code && isset( $_GET['k'] ) ) {
			$code = sanitize_text_field( wp_unslash( $_GET['k'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}
		return preg_match( '/^[A-Za-z0-9]{1,64}$/', $code ) ? $code : '';
	}

	/**
	 * The visitor's IP. REMOTE_ADDR only: forwarded headers can be faked to dodge the rate limit.
	 *
	 * @return string
	 */
	public static function ip() {
		return isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
	}

	/**
	 * Member for a code, with the per-IP limit on wrong codes.
	 *
	 * @param string $code Code.
	 * @return array|WP_Error Member (TMMT_Members::all() shape); tmmt_rate_limited or tmmt_bad_link.
	 */
	public static function lookup( $code ) {
		global $wpdb;
		$key = 'tmmt_lk_' . md5( self::ip() );
		$bad = (int) get_transient( $key );
		if ( $bad >= self::MAX_BAD_LOOKUPS ) {
			return new WP_Error( 'tmmt_rate_limited', __( 'Too many tries. Please wait a few minutes.', 'tm-meeting-tools' ) );
		}
		$code  = (string) $code;
		$tm_id = null;
		if ( preg_match( '/^[A-Za-z0-9]{' . self::CODE_LENGTH . '}$/', $code ) ) {
			$table = tmmt_table( 'members' );
			// BINARY: the code is case-sensitive, the column collation is not.
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
			$tm_id = $wpdb->get_var( $wpdb->prepare( "SELECT tm_id FROM $table WHERE BINARY link_code = %s AND tm_id <> '' LIMIT 1", $code ) );
		}
		if ( ! $tm_id ) {
			set_transient( $key, $bad + 1, self::WINDOW );
			return new WP_Error( 'tmmt_bad_link', __( 'This link doesn\'t work (any more). Request a new one below.', 'tm-meeting-tools' ) );
		}
		$member = wp_list_filter( TMMT_Members::all(), array( 'tm_id' => (string) $tm_id ) );
		return reset( $member );
	}

	/**
	 * Whether the forgot-link form is offered (admin switch).
	 *
	 * @return bool
	 */
	public static function forgot_enabled() {
		return TMMT_Email_Settings::enabled( 'forgot_link' );
	}

	/**
	 * Handles the forgot-link form. Always the same outcome for the visitor: whether the username is known,
	 * flagged or rate-limited is never revealed. Limits: 1 per username per hour, a few per day, per IP and
	 * site-wide per day.
	 *
	 * @param string $username easy-Speak username.
	 * @return bool Whether a request was created (for tests; never shown).
	 */
	public static function forgot( $username ) {
		global $wpdb;
		$username = strtolower( substr( tmmt_clean_line( $username ), 0, 100 ) );
		if ( '' === $username || ! self::forgot_enabled() ) {
			return false;
		}
		$day   = current_time( 'Y-m-d' );
		$hour  = 'tmmt_fl_h_' . md5( $username );
		$udays = 'tmmt_fl_d_' . md5( $username . $day );
		$ips   = 'tmmt_fl_i_' . md5( self::ip() . $day );
		$all   = get_option( 'tmmt_forgot_count', array() );
		$all   = is_array( $all ) && isset( $all['day'] ) && $all['day'] === $day ? $all : array(
			'day'   => $day,
			'count' => 0,
		);
		if ( get_transient( $hour ) || (int) get_transient( $udays ) >= self::FORGOT_PER_USER_DAY || (int) get_transient( $ips ) >= self::FORGOT_PER_IP_DAY || $all['count'] >= self::FORGOT_GLOBAL_DAY ) {
			return false;
		}
		set_transient( $hour, 1, HOUR_IN_SECONDS );
		set_transient( $udays, (int) get_transient( $udays ) + 1, DAY_IN_SECONDS );
		set_transient( $ips, (int) get_transient( $ips ) + 1, DAY_IN_SECONDS );
		++$all['count'];
		update_option( 'tmmt_forgot_count', $all, false );

		$table = tmmt_table( 'members' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		$tm_id = (string) $wpdb->get_var( $wpdb->prepare( "SELECT tm_id FROM $table WHERE LOWER(es_username) = %s AND tm_id <> '' LIMIT 1", $username ) );
		// A known member without the flag gets nothing (same answer). An unknown username still goes to the
		// club manager: WordPress may not know every username yet; it resolves it in easy-Speak.
		if ( '' !== $tm_id && ! tmmt_member_has_flag( $tm_id, 'email_forgot_link' ) ) {
			return false;
		}
		$req = TMMT_Requests::create( 'forgot_link', $tm_id, array( 'username' => $username ) );
		return ! is_wp_error( $req );
	}
}
