<?php
/**
 * The member progress page, shortcode [tm_progress] (plan section 2): opened with the personal link
 * (?k=CODE, then a cookie), path chosen with &path=<id>. Handles the page's own forms (goal, survey, busy
 * periods, settings, forgot link) with a redirect after each post. Reading the page only reads the
 * database (mostly member_summary); nothing external is called.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Progress page routing and form handling.
 */
class TMMT_Progress_Page {

	/** @var array|null|false Member viewing the page; false until resolved. */
	private static $viewer = false;

	/** @var WP_Error|null Why the link did not work. */
	private static $error = null;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'init', static fn() => add_shortcode( 'tm_progress', array( __CLASS__, 'shortcode' ) ) );
		add_action( 'template_redirect', array( __CLASS__, 'route' ) );
	}

	/**
	 * Whether the current request is the progress page.
	 *
	 * @return bool
	 */
	private static function is_page() {
		$post = get_post();
		return is_singular() && $post && has_shortcode( $post->post_content, 'tm_progress' );
	}

	/**
	 * Link in the address bar → cookie + clean URL; form posts → action + redirect.
	 */
	public static function route() {
		if ( ! self::is_page() ) {
			return;
		}
		// Personal data: never cached by the page cache (W3 Total Cache on the live site) or a proxy.
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		nocache_headers();
		header( 'Referrer-Policy: no-referrer' );
		// phpcs:disable WordPress.Security.NonceVerification -- the personal code and the per-member token protect these.
		if ( isset( $_GET['k'] ) ) {
			$code   = sanitize_text_field( wp_unslash( $_GET['k'] ) );
			$member = TMMT_Personal_Link::lookup( $code );
			if ( ! is_wp_error( $member ) ) {
				TMMT_Personal_Link::set_cookie( $code );
				wp_safe_redirect( remove_query_arg( 'k' ) );
				exit;
			}
			self::$error  = $member;
			self::$viewer = null;
		}
		if ( 'POST' === ( isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '' ) && isset( $_POST['tmmt_action'] ) ) {
			self::handle_post( wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- cleaned per field.
		}
		// phpcs:enable
	}

	/**
	 * Member viewing the page (from the cookie), or null.
	 *
	 * @return array|null
	 */
	public static function viewer() {
		if ( false === self::$viewer ) {
			self::$viewer = null;
			$code         = TMMT_Personal_Link::cookie_code();
			if ( '' !== $code ) {
				$member = TMMT_Personal_Link::lookup( $code );
				if ( is_wp_error( $member ) ) {
					self::$error = $member;
				} else {
					self::$viewer = $member;
				}
			}
		}
		return self::$viewer;
	}

	/**
	 * Per-member form token. Bound to the current link code, so a new link also ends old open forms.
	 *
	 * @param array $member Member.
	 * @return string
	 */
	public static function token( $member ) {
		return substr( hash_hmac( 'sha256', 'tmmt-progress|' . $member['tm_id'], wp_salt( 'nonce' ) . TMMT_Personal_Link::cookie_code() ), 0, 32 );
	}

	/**
	 * Mentees of a member.
	 *
	 * @param array $member Member.
	 * @return array[]
	 */
	public static function mentees( $member ) {
		return array_values( wp_list_filter( TMMT_Members::all(), array( 'mentor_tm_id' => $member['tm_id'] ) ) );
	}

	/**
	 * Goal fields from a form: the target field depends on the goal type.
	 *
	 * @param array $post Posted data.
	 * @return array goal_type, target, deadline, notes.
	 */
	private static function goal_fields( $post ) {
		$type   = isset( $post['goal_type'] ) ? (string) $post['goal_type'] : '';
		$fields = array(
			'complete_level' => 'target_level',
			'speeches'       => 'target_count',
			'first_role'     => 'target_role',
			'event'          => 'target_text',
			'contest'        => 'target_text',
		);
		$field  = isset( $fields[ $type ] ) ? $fields[ $type ] : '';
		return array(
			'goal_type' => $type,
			'target'    => $field && isset( $post[ $field ] ) ? (string) $post[ $field ] : '',
			'deadline'  => isset( $post['deadline'] ) ? (string) $post['deadline'] : '',
			'notes'     => isset( $post['notes'] ) ? (string) $post['notes'] : '',
		);
	}

	/**
	 * Runs one form action and redirects back to the page.
	 *
	 * @param array $post Posted data (unslashed).
	 */
	private static function handle_post( $post ) {
		$action = (string) $post['tmmt_action'];
		$back   = remove_query_arg( array( 'tmmt_msg', 'survey' ) );
		if ( 'forgot' === $action ) {
			TMMT_Personal_Link::forgot( isset( $post['username'] ) ? (string) $post['username'] : '' );
			wp_safe_redirect( add_query_arg( 'tmmt_msg', 'forgot', $back ) );
			exit;
		}
		$viewer = self::viewer();
		if ( ! $viewer || ! isset( $post['token'] ) || ! hash_equals( self::token( $viewer ), (string) $post['token'] ) ) {
			wp_safe_redirect( add_query_arg( 'tmmt_msg', 'expired', $back ) );
			exit;
		}
		$target = $viewer;
		$by     = 'member';
		if ( ! empty( $post['mentee'] ) ) {
			// A mentor may only change a mentee's goal, nothing else of theirs.
			$mentee = wp_list_filter( self::mentees( $viewer ), array( 'tm_id' => (string) $post['mentee'] ) );
			if ( ! $mentee || 'goal' !== $action ) {
				wp_safe_redirect( add_query_arg( 'tmmt_msg', 'expired', $back ) );
				exit;
			}
			$target = reset( $mentee );
			$by     = 'mentor';
		}
		$path   = isset( $post['path'] ) ? sanitize_key( $post['path'] ) : '';
		$result = true;
		switch ( $action ) {
			case 'goal':
				$result = TMMT_Goals::save( $target['tm_id'], $path, self::goal_fields( $post ), $by );
				break;
			case 'goal_done':
				TMMT_Goals::mark_done( $target['tm_id'], $path );
				break;
			case 'survey':
				TMMT_Survey::save( $target['tm_id'], '', $post );
				if ( '' !== $path ) {
					$result = TMMT_Goals::save( $target['tm_id'], $path, self::goal_fields( $post ), 'member' );
					if ( ! is_wp_error( $result ) ) {
						TMMT_Survey::save( $target['tm_id'], $path, $post );
					}
				}
				break;
			case 'busy_add':
				$result = TMMT_Survey::add_busy( $target['tm_id'], isset( $post['from'] ) ? (string) $post['from'] : '', isset( $post['to'] ) ? (string) $post['to'] : '', isset( $post['note'] ) ? (string) $post['note'] : '' );
				break;
			case 'busy_remove':
				TMMT_Survey::remove_busy( $target['tm_id'], isset( $post['id'] ) ? (int) $post['id'] : 0 );
				break;
			case 'settings':
				global $wpdb;
				$row = array(
					'consent_feedback' => empty( $post['consent_feedback'] ) ? 0 : 1,
					'recaps_on'        => empty( $post['recaps_on'] ) ? 0 : 1,
				);
				if ( self::mentees( $viewer ) ) {
					$row['mentor_mails_on'] = empty( $post['mentor_mails_on'] ) ? 0 : 1;
				}
				$wpdb->update( tmmt_table( 'members' ), $row, array( 'tm_id' => $viewer['tm_id'] ) );
				break;
		}
		if ( is_wp_error( $result ) ) {
			// Shown once on the page after the redirect.
			set_transient( 'tmmt_pe_' . md5( TMMT_Personal_Link::cookie_code() ), $result->get_error_message(), MINUTE_IN_SECONDS );
			$args = array( 'tmmt_msg' => 'error' );
			if ( 'survey' === $action ) {
				$args['survey'] = '' === $path ? '1' : $path;
			}
			wp_safe_redirect( add_query_arg( $args, $back ) );
			exit;
		}
		TMMT_Summary::rebuild( $target['tm_id'] );
		if ( '' !== $path ) {
			$back = add_query_arg( 'path', $path, $back );
		}
		wp_safe_redirect( add_query_arg( 'tmmt_msg', 'saved', $back ) . ( 'busy_add' === $action || 'busy_remove' === $action ? '#tmmt-busy' : '' ) );
		exit;
	}

	/**
	 * Shortcode [tm_progress].
	 *
	 * @return string
	 */
	public static function shortcode() {
		wp_enqueue_style( 'tmmt-front' );
		wp_enqueue_style( 'tmmt-progress', TMMT_URL . 'assets/css/progress.css', array( 'tmmt-front' ), TMMT_VERSION . '.' . (int) filemtime( TMMT_DIR . 'assets/css/progress.css' ) );
		wp_enqueue_script( 'tmmt-progress', TMMT_URL . 'assets/js/progress.js', array(), TMMT_VERSION . '.' . (int) filemtime( TMMT_DIR . 'assets/js/progress.js' ), true );
		$viewer = self::viewer();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only view selection.
		$msg = isset( $_GET['tmmt_msg'] ) ? sanitize_key( $_GET['tmmt_msg'] ) : '';
		$out = '<div class="tmmt tmmt-progress">' . self::notice( $msg );
		if ( ! $viewer ) {
			$out .= TMMT_Progress_Forms::no_link( self::$error, 'forgot' === $msg );
			return $out . '</div>';
		}
		if ( isset( $_GET['survey'] ) ) {
			$out .= TMMT_Progress_Forms::survey( $viewer, sanitize_key( $_GET['survey'] ) );
			return $out . '</div>';
		}
		$path = isset( $_GET['path'] ) ? sanitize_key( $_GET['path'] ) : '';
		$out .= TMMT_Progress_View::page( $viewer, $path, isset( $_GET['mpath'] ) && is_array( $_GET['mpath'] ) ? array_map( 'sanitize_key', wp_unslash( $_GET['mpath'] ) ) : array() );
		// phpcs:enable
		return $out . '</div>';
	}

	/**
	 * Message after a form was sent.
	 *
	 * @param string $msg Message key.
	 * @return string
	 */
	private static function notice( $msg ) {
		$texts = array(
			'saved'   => __( 'Saved.', 'tm-meeting-tools' ),
			'expired' => __( 'That didn\'t work: the page was out of date. Please try again.', 'tm-meeting-tools' ),
		);
		if ( 'error' === $msg ) {
			$key  = 'tmmt_pe_' . md5( TMMT_Personal_Link::cookie_code() );
			$text = get_transient( $key );
			delete_transient( $key );
			return $text ? '<p class="tmmt-notice tmmt-notice-error" role="alert">' . esc_html( $text ) . '</p>' : '';
		}
		return isset( $texts[ $msg ] ) ? '<p class="tmmt-notice" role="status">' . esc_html( $texts[ $msg ] ) . '</p>' : '';
	}
}
