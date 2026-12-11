<?php
/**
 * The member progress page, shortcode [tm_progress] (plan section 2): opened with the personal link
 * (…/progress/CODE, older links …/progress/?k=CODE). The code stays in the address and every link and
 * form on the page carries it (no cookie), so two personal links work side by side in one browser.
 * One page; ?tab=mentees&mentee=<id> opens a mentee; path chosen with &path=<id>. Handles the
 * page's own forms (goal, survey, settings, forgot link) with a redirect after each post.
 * Reading the page only reads the database; nothing external is called.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Progress page routing and form handling.
 */
class TMMT_Progress_Page {

	const TABS = array( 'overview', 'mentees' );

	/** @var array|null|false Member viewing the page; false until resolved. */
	private static $viewer = false;

	/** @var WP_Error|null Why the link did not work. */
	private static $error = null;

	/**
	 * Hooks.
	 */
	public static function init() {
		TMMT_Personal_Link::init();
		add_action( 'init', static fn() => add_shortcode( 'tm_progress', array( __CLASS__, 'shortcode' ) ) );
		add_action( 'template_redirect', array( __CLASS__, 'route' ) );
		// WordPress would otherwise "correct" …/progress/CODE/ to …/progress/ and lose the code.
		add_filter( 'redirect_canonical', static fn( $to ) => '' !== TMMT_Personal_Link::request_code() && self::is_page() ? false : $to );
		add_filter( 'the_title', array( __CLASS__, 'title' ), 10, 2 );
		add_filter( 'document_title_parts', array( __CLASS__, 'document_title' ) );
		add_filter( 'render_block_core/post-title', array( __CLASS__, 'hide_theme_title' ), 10, 3 );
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
	 * Whether the survey is open.
	 *
	 * @return bool
	 */
	private static function is_survey() {
		return isset( $_GET['survey'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * Heading of the page for a member, '' when the link did not work (the page's own title stays).
	 *
	 * @return string
	 */
	private static function heading() {
		if ( null === self::viewer() ) {
			return '';
		}
		return self::is_survey() ? __( 'My goals and wishes', 'tm-meeting-tools' ) : __( 'Progress overview', 'tm-meeting-tools' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * The page heading: "Progress overview", or "My goals and wishes" in the survey.
	 *
	 * @param string $title   Title.
	 * @param int    $post_id Post.
	 * @return string
	 */
	public static function title( $title, $post_id = 0 ) {
		if ( ! is_admin() && self::is_page() && get_queried_object_id() === (int) $post_id && '' !== self::heading() ) {
			return self::heading();
		}
		return $title;
	}

	/**
	 * Leaves out the theme's page heading on the member's overview, which draws its own heading with the
	 * settings gear next to it. The survey and the "link doesn't work" page keep the theme's heading.
	 *
	 * @param string   $html     Block HTML.
	 * @param array    $parsed   Parsed block.
	 * @param WP_Block $block    Block.
	 * @return string
	 */
	public static function hide_theme_title( $html, $parsed, $block ) {
		$own = isset( $block->context['postId'] ) && get_queried_object_id() === (int) $block->context['postId'];
		return $own && self::is_page() && null !== self::viewer() && ! self::is_survey() ? '' : $html;
	}

	/**
	 * The browser tab title.
	 *
	 * @param array $parts Title parts.
	 * @return array
	 */
	public static function document_title( $parts ) {
		if ( self::is_page() && '' !== self::heading() ) {
			$parts['title'] = self::heading();
		}
		return $parts;
	}

	/**
	 * No caching, no referrer; form posts → action + redirect.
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
		// The code is in the address: never send it to other sites as a referrer.
		header( 'Referrer-Policy: no-referrer' );
		// phpcs:disable WordPress.Security.NonceVerification -- the personal code and the per-member token protect these.
		if ( 'POST' === ( isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '' ) && isset( $_POST['tmmt_action'] ) ) {
			self::handle_post( wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- cleaned per field.
		}
		if ( isset( $_GET['export'] ) && self::viewer() ) {
			TMMT_Progress_Export::send( self::viewer() );
		}
		// phpcs:enable
	}

	/**
	 * Code in the address, '' when none.
	 *
	 * @return string
	 */
	public static function code() {
		return TMMT_Personal_Link::request_code();
	}

	/**
	 * Member viewing the page (from the code in the address), or null.
	 *
	 * @return array|null
	 */
	public static function viewer() {
		if ( false === self::$viewer ) {
			self::$viewer = null;
			$code         = self::code();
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
	 * Link within the page, always with the viewer's code. The current path is kept unless $args sets
	 * 'path' ('' drops it).
	 *
	 * @param array $args Query args (tab, path, meeting, mentee, survey).
	 * @return string
	 */
	public static function link( $args = array() ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view selection.
		$keep = isset( $_GET['path'] ) && ! isset( $_GET['mentee'] ) ? array( 'path' => sanitize_key( $_GET['path'] ) ) : array();
		$args = array_filter( array_merge( $keep, $args ), static fn( $v ) => '' !== (string) $v );
		return add_query_arg( array_map( 'rawurlencode', $args ), TMMT_Personal_Link::url( self::code() ) );
	}

	/**
	 * Per-member form token. Bound to the current link code, so a new link also ends old open forms.
	 *
	 * @param array $member Member.
	 * @return string
	 */
	public static function token( $member ) {
		return substr( hash_hmac( 'sha256', 'tmmt-progress|' . $member['tm_id'], wp_salt( 'nonce' ) . self::code() ), 0, 32 );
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
	 * A member by easy-Speak id.
	 *
	 * @param string $tm_id Member.
	 * @return array|null
	 */
	public static function member( $tm_id ) {
		if ( '' === (string) $tm_id ) {
			return null;
		}
		$m = wp_list_filter( TMMT_Members::all(), array( 'tm_id' => (string) $tm_id ) );
		return $m ? reset( $m ) : null;
	}

	/**
	 * Whether a path is a legacy path (offered only where the member already has data in it).
	 *
	 * @param string $path_id Path.
	 * @return bool
	 */
	public static function is_legacy( $path_id ) {
		$name = isset( TMMT_Pathways::paths()[ $path_id ] ) ? TMMT_Pathways::paths()[ $path_id ] : '';
		// TMMT_Pathways::paths() marks legacy paths with this suffix; it has no other public flag.
		$mark = ' ' . __( '(legacy)', 'tm-meeting-tools' );
		return '' !== $name && substr( $name, -strlen( $mark ) ) === $mark;
	}

	/**
	 * Earliest goal deadlines of a member for a path (survey date rule).
	 *
	 * @param string $tm_id   Member.
	 * @param string $path_id Path ('' = none).
	 * @return array TMMT_Goals::earliest_deadlines().
	 */
	public static function earliest( $tm_id, $path_id ) {
		$progress = null;
		if ( '' !== $path_id && isset( TMMT_Pathways::paths()[ $path_id ] ) ) {
			$row      = TMMT_Summary::get( $tm_id, $path_id );
			$progress = $row ? $row['progress'] : TMMT_Path_Progress::calculate( $path_id, array() );
		}
		$s = TMMT_Summary::get( $tm_id );
		return TMMT_Goals::earliest_deadlines( $progress, $s ? array_keys( $s['roles'] ) : array(), TMMT_Member_Data::open_slots(), current_time( 'Y-m-d' ) );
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
	 * Saves a goal after checking the deadline against the earliest possible date (the browser checks it
	 * too, but a form can be sent without the browser's check).
	 *
	 * @param string $tm_id   Member.
	 * @param string $path_id Path.
	 * @param array  $post    Posted data.
	 * @param string $by      member|mentor.
	 * @return array|WP_Error
	 */
	private static function save_goal( $tm_id, $path_id, $post, $by ) {
		$data = self::goal_fields( $post );
		if ( isset( TMMT_Pathways::paths()[ $path_id ] ) && in_array( $data['goal_type'], TMMT_Goals::TYPES, true ) && '' !== $data['deadline'] ) {
			$min = TMMT_Goals::earliest_deadline( $data['goal_type'], $data['target'], self::earliest( $tm_id, $path_id ) );
			if ( $data['deadline'] < $min ) {
				/* translators: %s: date. */
				return new WP_Error( 'tmmt_invalid', sprintf( __( 'The earliest date to reach this goal is %s, because meetings happen every 2 weeks.', 'tm-meeting-tools' ), TMMT_Recommend_Text::date( $min ) ) );
			}
		}
		return TMMT_Goals::save( $tm_id, $path_id, $data, $by );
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
		if ( 'take' === $action ) {
			// The check button: the slot comes from the stored recommendation, never from the form. The click is
			// the confirmation; a sign-up already asked for is not asked again.
			$next = TMMT_Progress_View::summary( $viewer['tm_id'] )['recommendation']['next'];
			$ok   = TMMT_Progress_Next::bookable( $viewer['tm_id'], $next );
			if ( $ok && '' === TMMT_Take_Role::requested( $viewer['tm_id'], $next['slot'] ) ) {
				$code = TMMT_Take_Role::create( $viewer['tm_id'], $next['slot'] );
				$ok   = ! is_wp_error( $code );
				if ( $ok ) {
					TMMT_Take_Role::confirm( $code );
				}
			}
			wp_safe_redirect( $ok ? $back : add_query_arg( 'tmmt_msg', 'expired', $back ) );
			exit;
		}
		$path   = isset( $post['path'] ) ? sanitize_key( $post['path'] ) : '';
		$result = true;
		switch ( $action ) {
			case 'goal':
				$result = self::save_goal( $target['tm_id'], $path, $post, $by );
				break;
			case 'goal_done':
				TMMT_Goals::mark_done( $target['tm_id'], $path );
				break;
			case 'survey':
				if ( '' !== $path ) {
					$result = self::save_goal( $target['tm_id'], $path, $post, 'member' );
					if ( ! is_wp_error( $result ) ) {
						TMMT_Survey::save( $target['tm_id'], '', $post );
						TMMT_Survey::save( $target['tm_id'], $path, $post );
					}
				} else {
					$result = new WP_Error( 'tmmt_invalid', __( 'Please choose a path.', 'tm-meeting-tools' ) );
				}
				$back = remove_query_arg( 'tab', $back );
				break;
			case 'wishes':
				TMMT_Survey::save( $target['tm_id'], '', $post );
				if ( isset( TMMT_Pathways::paths()[ $path ] ) ) {
					TMMT_Survey::save( $target['tm_id'], $path, $post );
				}
				break;
			case 'settings':
				global $wpdb;
				$row = array(
					'consent_feedback' => empty( $post['consent_feedback'] ) ? 0 : 1,
					'recaps_on'        => empty( $post['recaps_on'] ) ? 0 : 1,
				);
				// Only saved when the form showed it (mentors and officers, see TMMT_Progress_Forms::settings()).
				if ( self::mentees( $viewer ) || array_intersect( TMMT_Offboarding_Settings::RECIPIENTS, $viewer['club_roles'] ) ) {
					$row['mentor_mails_on'] = empty( $post['mentor_mails_on'] ) ? 0 : 1;
				}
				$wpdb->update( tmmt_table( 'members' ), $row, array( 'tm_id' => $viewer['tm_id'] ) );
				break;
		}
		if ( is_wp_error( $result ) ) {
			// Shown once on the page after the redirect.
			set_transient( 'tmmt_pe_' . md5( self::code() ), $result->get_error_message(), MINUTE_IN_SECONDS );
			$args = array( 'tmmt_msg' => 'error' );
			if ( 'survey' === $action ) {
				$args['survey'] = '' === $path ? '1' : $path;
			}
			wp_safe_redirect( add_query_arg( $args, $back ) );
			exit;
		}
		TMMT_Summary::rebuild( $target['tm_id'] );
		if ( '' !== $path && 'mentor' !== $by ) {
			$back = add_query_arg( 'path', $path, $back );
		}
		wp_safe_redirect( add_query_arg( 'tmmt_msg', 'saved', $back ) );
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
		wp_enqueue_style( 'tmmt-progress-charts', TMMT_URL . 'assets/css/progress-charts.css', array( 'tmmt-progress' ), TMMT_VERSION . '.' . (int) filemtime( TMMT_DIR . 'assets/css/progress-charts.css' ) );
		wp_enqueue_script( 'tmmt-progress', TMMT_URL . 'assets/js/progress.js', array(), TMMT_VERSION . '.' . (int) filemtime( TMMT_DIR . 'assets/js/progress.js' ), true );
		wp_add_inline_script(
			'tmmt-progress',
			'window.tmmtProgress = ' . wp_json_encode(
				array(
					/* translators: %s: date. */
					'earliest'     => __( 'The earliest date to reach this goal is %s, because meetings happen every 2 weeks.', 'tm-meeting-tools' ),
					/* translators: %s: date. */
					'earliestRole' => __( 'The earliest date to reach this goal is %s, the next meeting where this role is free (or in 2 weeks).', 'tm-meeting-tools' ),
					'saved'        => __( 'Saved.', 'tm-meeting-tools' ),
					'notSaved'     => __( 'That didn\'t work. Reload the page and try again.', 'tm-meeting-tools' ),
					'locale'       => str_replace( '_', '-', get_locale() ),
				)
			) . ';',
			'before'
		);
		$viewer = self::viewer();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only view selection.
		$msg = isset( $_GET['tmmt_msg'] ) ? sanitize_key( $_GET['tmmt_msg'] ) : '';
		$out = '<div class="tmmt tmmt-progress">' . self::notice( $msg );
		if ( ! $viewer ) {
			$out .= TMMT_Progress_Forms::no_link( self::$error, 'forgot' === $msg );
			return $out . '</div>';
		}
		if ( isset( $_GET['survey'] ) ) {
			$out .= TMMT_Progress_Survey::render( $viewer, sanitize_key( $_GET['survey'] ) );
			return $out . '</div>';
		}
		$tab = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : 'overview';
		$out .= TMMT_Progress_View::page(
			$viewer,
			array(
				'tab'     => in_array( $tab, self::TABS, true ) ? $tab : 'overview',
				'path'    => isset( $_GET['path'] ) ? sanitize_key( $_GET['path'] ) : '',
				'meeting' => isset( $_GET['meeting'] ) ? absint( $_GET['meeting'] ) : 0,
				'mentee'  => isset( $_GET['mentee'] ) ? sanitize_text_field( wp_unslash( $_GET['mentee'] ) ) : '',
			)
		);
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
			$key  = 'tmmt_pe_' . md5( self::code() );
			$text = get_transient( $key );
			delete_transient( $key );
			return $text ? '<p class="tmmt-notice tmmt-notice-error" role="alert">' . esc_html( $text ) . '</p>' : '';
		}
		return isset( $texts[ $msg ] ) ? '<p class="tmmt-notice" role="status">' . esc_html( $texts[ $msg ] ) . '</p>' : '';
	}
}
