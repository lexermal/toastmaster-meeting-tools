<?php
/**
 * wp-admin, Meeting Tools > Settings > WhatsApp, below the access data: Connection (QR login, log out), the club group, which member is which
 * WhatsApp user, and the message log.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * WhatsApp admin.
 */
class TMMT_Admin_WA {

	const ACTIONS = array( 'login', 'logout', 'group', 'match', 'message' );

	/**
	 * Hooks.
	 */
	public static function init() {
		foreach ( self::ACTIONS as $a ) {
			add_action( 'admin_post_tmmt_wa_' . $a, array( __CLASS__, 'handle_' . $a ) );
		}
		add_action( 'wp_ajax_tmmt_wa_status', array( __CLASS__, 'ajax_status' ) );
		add_action( 'wp_ajax_tmmt_wa_sync', array( __CLASS__, 'ajax_sync' ) );
	}

	/**
	 * State and, while logging in, the QR code; polled by the page. After the scan the webhook is set up.
	 */
	public static function ajax_status() {
		check_ajax_referer( 'tmmt_wa_status' );
		if ( ! current_user_can( tmmt_manage_cap() ) ) {
			wp_send_json_error( null, 403 );
		}
		$state = TMMT_WA::state();
		$out   = array(
			'state' => $state,
			'error' => '' === $state ? __( 'The WhatsApp service is not reachable.', 'tm-meeting-tools' ) : '',
		);
		if ( 'authorized' === $state ) {
			$res            = TMMT_WA::ensure_webhook();
			if ( ! get_option( TMMT_WA_Sync::GROUPS ) ) {
				TMMT_WA_Sync::start();
			}
			TMMT_WA_Sync::profile();
			$out['webhook'] = is_wp_error( $res ) ? $res->get_error_message() : $res;
		} elseif ( 'notauthorized' === $state ) {
			$qr        = TMMT_WA::qr();
			$out['qr'] = is_wp_error( $qr ) ? '' : $qr;
		}
		$out['shown'] = self::fingerprint();
		wp_send_json_success( $out );
	}

	/** What the connection card is built from: the page reloads when the background check changes it. */
	private static function fingerprint() {
		$p = TMMT_WA_Sync::cached_profile();
		return md5( wp_json_encode( array( TMMT_WA::get( 'state' ), TMMT_WA::get( 'other_url' ), $p['name'], $p['phone'], $p['picture'] ) ) );
	}

	/** One step of the background sync; the page calls it until it says done. */
	public static function ajax_sync() {
		check_ajax_referer( 'tmmt_wa_status' );
		if ( ! current_user_can( tmmt_manage_cap() ) ) {
			wp_send_json_error( null, 403 );
		}
		$out           = TMMT_WA_Sync::step();
		$out['groups'] = TMMT_WA_Sync::groups();
		wp_send_json_success( $out );
	}

	/**
	 * A form that posts to one of the handlers.
	 *
	 * @param string $action One of ACTIONS.
	 * @param string $inner  Escaped HTML of the fields and button.
	 * @param string $class  Form class.
	 */
	private static function form( $action, $inner, $class = 'tmmt-inline-form' ) {
		printf( '<form method="post" action="%s" class="%s"><input type="hidden" name="action" value="tmmt_wa_%s">', esc_url( admin_url( 'admin-post.php' ) ), esc_attr( $class ), esc_attr( $action ) );
		wp_nonce_field( 'tmmt_wa_' . $action );
		echo $inner . '</form>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by the callers.
	}

	/**
	 * The whole section.
	 */
	public static function section() {
		echo '<div class="tmmt-wa">';
		echo '<div class="tmmt-wa-intro">';
		echo '<p>' . esc_html__( 'This feature lets members take roles through the WhatsApp group. They do not need to log in to easy-Speak, so they are more willing to take on roles and hold speeches.', 'tm-meeting-tools' ) . '</p>';
		echo '<p>' . esc_html__( 'Seven days before each meeting, the meeting is announced and a poll opens for the open roles. Members vote to take a role, and it is booked for them. A second poll opens a few hours before the meeting to fill the last-minute roles.', 'tm-meeting-tools' ) . '</p>';
		echo '<p>' . esc_html__( 'With this one-tap signup in WhatsApp, roles fill up more easily and nobody has to chase people or collect answers by hand.', 'tm-meeting-tools' ) . '</p>';
		echo '<p>' . esc_html__( 'It never sends private messages. WhatsApp passes every message of the linked number on to this website, which only uses the votes on its own polls and throws everything else away unread.', 'tm-meeting-tools' ) . '</p>';
		echo '<p><strong>' . esc_html__( 'This feature is optional.', 'tm-meeting-tools' ) . '</strong></p>';
		echo '</div>';
		if ( ! TMMT_WA_Client::configured() ) {
			echo '<p>' . esc_html__( 'First save your Green API access under Advanced below.', 'tm-meeting-tools' ) . '</p></div>';
			return;
		}
		// Stored values only: a slow provider must not hold up the page. script() checks them afterwards.
		$state = (string) TMMT_WA::get( 'state' );
		self::connection( $state );
		if ( 'authorized' === $state ) {
			self::group();
			self::matching();
			self::sync_script();
		}
		self::not_booked();
		self::log();
		echo '</div>';
	}

	/**
	 * Connection card.
	 *
	 * @param string $state Instance state.
	 */
	private static function connection( $state ) {
		$other = (string) TMMT_WA::get( 'other_url' );
		if ( 'authorized' === $state ) {
			echo '<h2>' . esc_html__( 'Connected account', 'tm-meeting-tools' ) . '</h2>';
		} else {
			echo '<h2>' . esc_html__( 'Connection', 'tm-meeting-tools' ) . '</h2>';
		}
		if ( '' !== $other ) {
			/* translators: %s: URL. */
			echo '<div class="notice notice-warning inline"><p>' . esc_html( sprintf( __( 'This instance is in use by %s. Taking over disconnects it from that site.', 'tm-meeting-tools' ), $other ) ) . '</p></div>';
		}
		$takeover = '' === $other ? '' : '<input type="hidden" name="takeover" value="1">';
		if ( 'authorized' === $state ) {
			self::profile( $other );
			if ( '' !== $other ) {
				self::form( 'login', $takeover . '<button class="button button-primary">' . esc_html__( 'Take over', 'tm-meeting-tools' ) . '</button>' );
			}
			echo '<p id="tmmt-wa-error" class="description" role="status" hidden></p>';
			// Also sets the webhook if a login elsewhere left it unset.
			self::script( false );
			return;
		}
		$text = __( 'Not connected.', 'tm-meeting-tools' );
		if ( '' === $state ) {
			$text = __( 'Checking the connection…', 'tm-meeting-tools' );
		} elseif ( 'notauthorized' !== $state ) {
			/* translators: %s: state from the WhatsApp service. */
			$text = sprintf( __( 'Not connected (%s).', 'tm-meeting-tools' ), $state );
		}
		echo '<p>' . esc_html( $text ) . '</p>';
		echo '<p id="tmmt-wa-error" class="description" role="status" hidden></p>';
		echo '<p>' . esc_html__( 'On the club phone: WhatsApp → Linked devices → Link a device, then scan the code.', 'tm-meeting-tools' ) . '</p>';
		echo '<div id="tmmt-wa-qr" class="tmmt-wa-qr"><span>' . esc_html__( 'Loading the QR code…', 'tm-meeting-tools' ) . '</span></div>';
		self::script( true );
	}

	/**
	 * The connected account: picture, name, number and the disconnect link.
	 *
	 * @param string $other Another site's webhook address, '' when it is ours.
	 */
	private static function profile( $other ) {
		$p    = TMMT_WA_Sync::cached_profile();
		$name = '' === $p['name'] ? __( 'Connected', 'tm-meeting-tools' ) : $p['name'];
		echo '<div class="tmmt-wa-profile">';
		if ( '' !== $p['picture'] ) {
			echo '<img src="' . esc_url( $p['picture'] ) . '" alt="" width="56" height="56" referrerpolicy="no-referrer">';
		}
		echo '<div><strong>' . esc_html( $name ) . '</strong>' . ( $p['phone'] ? '<br>+' . esc_html( $p['phone'] ) : '' );
		self::form( 'logout', ( '' === $other ? '' : '<input type="hidden" name="takeover" value="1">' ) . '<button class="button-link" onclick="return confirm(this.dataset.confirm)" data-confirm="' . esc_attr__( 'Disconnect this WhatsApp number?', 'tm-meeting-tools' ) . '">' . esc_html( '' === $other ? __( 'Disconnect', 'tm-meeting-tools' ) : __( 'Take over and disconnect', 'tm-meeting-tools' ) ) . '</button>' );
		echo '</div></div>';
	}

	/**
	 * Polls the state: shows the QR code and reloads once connected.
	 *
	 * @param bool $login Waiting for a scan.
	 */
	private static function script( $login ) {
		$url = add_query_arg(
			array(
				'action'      => 'tmmt_wa_status',
				'_ajax_nonce' => wp_create_nonce( 'tmmt_wa_status' ),
			),
			admin_url( 'admin-ajax.php' )
		);
		?>
		<script>
		(function () {
			var url = <?php echo wp_json_encode( $url ); ?>, login = <?php echo $login ? 'true' : 'false'; ?>,
				shown = <?php echo wp_json_encode( self::fingerprint() ); ?>;
			function tick() {
				fetch(url, { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (r) {
					var note = document.getElementById('tmmt-wa-error');
					note.hidden = !r.data.error;
					note.textContent = r.data.error;
					if (r.data.shown !== shown) return location.reload();
					if (!login) return;
					var box = document.getElementById('tmmt-wa-qr');
					if (r.data.qr) box.innerHTML = '<img alt="QR" src="data:image/png;base64,' + r.data.qr.replace(/[^A-Za-z0-9+\/=]/g, '') + '">';
					setTimeout(tick, 3000);
				}).catch(function () { if (login) setTimeout(tick, 5000); });
			}
			tick();
		})();
		</script>
		<?php
	}

	/**
	 * Group picker. Filled from the local copy; sync_script() keeps it up to date.
	 */
	private static function group() {
		$current = (string) TMMT_WA::get( 'group' );
		$options = '<option value="">' . esc_html__( 'Choose a group…', 'tm-meeting-tools' ) . '</option>';
		$listed  = false;
		foreach ( TMMT_WA_Sync::groups() as $g ) {
			$listed   = $listed || $current === $g['jid'];
			$options .= sprintf( '<option value="%s" %s>%s</option>', esc_attr( $g['jid'] ), selected( $current, $g['jid'], false ), esc_html( $g['name'] ) );
		}
		// The chosen group stays selected while the list is still being read.
		if ( '' !== $current && ! $listed ) {
			$options .= sprintf( '<option value="%s" selected>%s</option>', esc_attr( $current ), esc_html( TMMT_WA::get( 'group_name' ) ) );
		}
		echo '<h2>' . esc_html__( 'Club group', 'tm-meeting-tools' ) . '</h2>';
		self::form( 'group', '<select id="tmmt-wa-group" name="group" aria-label="' . esc_attr__( 'Club group', 'tm-meeting-tools' ) . '">' . $options . '</select> <button class="button button-primary">' . esc_html__( 'Save', 'tm-meeting-tools' ) . '</button>' );
		if ( TMMT_WA_Sync::ADMIN_ONLY ) {
			echo '<p class="description">' . esc_html__( 'You need to be an admin of the group you want to connect to.', 'tm-meeting-tools' ) . '</p>';
		}
		echo '<p id="tmmt-wa-syncing" class="description" role="status" hidden>' . esc_html__( 'Looking for your groups and their members…', 'tm-meeting-tools' ) . '</p>';
	}

	/**
	 * Syncs in the background: on arrival, and again when the group list is about to be used.
	 */
	private static function sync_script() {
		$url = add_query_arg(
			array(
				'action'      => 'tmmt_wa_sync',
				'_ajax_nonce' => wp_create_nonce( 'tmmt_wa_status' ),
			),
			admin_url( 'admin-ajax.php' )
		);
		?>
		<script>
		(function () {
			var url = <?php echo wp_json_encode( $url ); ?>,
				select = document.getElementById('tmmt-wa-group'),
				note = document.getElementById('tmmt-wa-syncing'),
				members = document.getElementById('tmmt-wa-loading'),
				running = false, last = 0, waiting = null;
			function fill(groups) {
				// Rebuilding an open list makes it jump: wait until it is left.
				if (document.activeElement === select && select.options.length > 1) { waiting = groups; return; }
				var chosen = select.value, label = chosen && select.options[select.selectedIndex].text;
				select.length = 1;
				groups.forEach(function (g) { select.add(new Option(g.name, g.jid)); });
				select.value = chosen;
				if (chosen && select.value !== chosen) { select.add(new Option(label, chosen, true, true)); }
			}
			function step(tries) {
				fetch(url, { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (r) {
					fill(r.data.groups);
					if (!r.data.done && !r.data.error && tries < 200) { return setTimeout(function () { step(tries + 1); }, 1000); }
					running = false;
					note.hidden = !r.data.error;
					if (r.data.error) { note.textContent = r.data.error; return; }
					// The member list was still empty when the page was built.
					if (members && r.data.done && document.activeElement !== select) { location.reload(); }
				}).catch(function () { running = false; note.hidden = true; });
			}
			function sync() {
				if (running || Date.now() - last < 30000) { return; }
				running = true;
				last = Date.now();
				note.hidden = select.options.length > 1;
				step(0);
			}
			select.addEventListener('mouseenter', sync);
			select.addEventListener('focus', sync);
			select.addEventListener('blur', function () { if (waiting) { setTimeout(function () { fill(waiting); waiting = null; }, 0); } });
			sync();
		})();
		</script>
		<?php
	}

	/**
	 * One row per person in the group, with the easy-Speak member to pick.
	 */
	private static function matching() {
		$people = TMMT_WA_Sync::people();
		echo '<h2>' . esc_html__( 'Members', 'tm-meeting-tools' ) . '</h2>';
		if ( '' === TMMT_WA::get( 'group' ) ) {
			echo '<p>' . esc_html__( 'Choose the club group first.', 'tm-meeting-tools' ) . '</p>';
			return;
		}
		// Only reload by itself when there is nothing to show yet.
		if ( ! $people || ! array_filter( $people, static fn( $p ) => ! empty( $p['known'] ) || ! empty( $p['tried'] ) ) ) {
			echo '<p id="tmmt-wa-loading">' . esc_html__( 'Loading the people in the group…', 'tm-meeting-tools' ) . '</p>';
			return;
		}
		echo '<p class="description">' . esc_html__( 'For the bot to book the right person, it needs to know which WhatsApp user is which easy-Speak member. Please match them below.', 'tm-meeting-tools' ) . '</p>';
		$members = array_filter( TMMT_Members::all(), static fn( $m ) => 'departed' !== $m['membership'] );
		// Named people first, by name.
		uasort( $people, static fn( $a, $b ) => array( '' === $a['name'], strtolower( $a['name'] ) ) <=> array( '' === $b['name'], strtolower( $b['name'] ) ) );
		echo '<div class="tmmt-wa-members">';
		foreach ( $people as $id => $p ) {
			$match   = TMMT_WA::member( (string) $id );
			$mine    = $match ? (int) $match['id'] : 0;
			$phone   = $p['phone'] ? '+' . $p['phone'] : '';
			$name    = '' !== $p['name'] ? $p['name'] : ( $phone ? $phone : (string) $id );
			$options = '<option value="0">' . esc_html__( 'Not matched', 'tm-meeting-tools' ) . '</option>';
			foreach ( $members as $m ) {
				// A member belongs to one person.
				if ( (int) $m['id'] !== $mine && '' !== (string) $m['wa_id'] && isset( $people[ $m['wa_id'] ] ) ) {
					continue;
				}
				$options .= sprintf( '<option value="%d" %s>%s</option>', (int) $m['id'], selected( $mine, (int) $m['id'], false ), esc_html( $m['name'] ) );
			}
			$picture = $p['picture'] ? '<img src="' . esc_url( $p['picture'] ) . '" alt="" width="32" height="32" loading="lazy" referrerpolicy="no-referrer">' : '';
			self::form(
				'match',
				'<input type="hidden" name="wa_id" value="' . esc_attr( $id ) . '"><span class="tmmt-wa-name">' . $picture . '<span>' . esc_html( $name ) . ( $phone && $phone !== $name ? '<small>' . esc_html( $phone ) . '</small>' : '' ) . '</span></span>'
				/* translators: %s: WhatsApp name or number. */
				. '<select name="member" aria-label="' . esc_attr( sprintf( __( 'easy-Speak member for %s', 'tm-meeting-tools' ), $name ) ) . '" onchange="this.form.submit()">' . $options . '</select><noscript><button class="button">' . esc_html__( 'Save', 'tm-meeting-tools' ) . '</button></noscript>',
				'tmmt-wa-member'
			);
		}
		echo '</div>';
	}

	/**
	 * Recent voters who did not get a role.
	 */
	private static function not_booked() {
		$rows = self::unbooked_votes();
		if ( ! $rows ) {
			return;
		}
		$why    = array(
			'unmatched' => __( 'not matched to a member', 'tm-meeting-tools' ),
			'no_flag'   => __( 'booking roles is off for them', 'tm-meeting-tools' ),
			'taken'     => __( 'role already taken', 'tm-meeting-tools' ),
			'failed'    => __( 'booking failed', 'tm-meeting-tools' ),
			'late'      => __( 'voted after the poll closed', 'tm-meeting-tools' ),
		);
		$people = TMMT_WA_Sync::people();
		echo '<h2>' . esc_html__( 'Votes without a booking', 'tm-meeting-tools' ) . '</h2><ul>';
		foreach ( $rows as $r ) {
			$member = TMMT_WA::member( $r['voter'] );
			$name   = $member['name'] ?? ( ! empty( $people[ $r['voter'] ]['name'] ) ? $people[ $r['voter'] ]['name'] : strstr( $r['voter'] . '@', '@', true ) );
			echo '<li>' . esc_html( $name . ': ' . ( $why[ $r['state'] ] ?? $r['state'] ) ) . '</li>';
		}
		echo '</ul>';
	}

	/**
	 * Voters who did not get booked, for the admin page.
	 *
	 * @return array[] voter, state, meeting_id.
	 */
	private static function unbooked_votes() {
		global $wpdb;
		$votes    = tmmt_table( 'wa_votes' );
		$messages = tmmt_table( 'wa_messages' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names only.
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT v.voter, v.state, m.meeting_id FROM $votes v JOIN $messages m ON m.id = v.poll_id WHERE v.state IN ('unmatched', 'no_flag', 'failed', 'taken', 'late') AND m.closes_at > %d ORDER BY v.id DESC LIMIT 30", time() - DAY_IN_SECONDS ), ARRAY_A );
	}

	/**
	 * Message log.
	 */
	private static function log() {
		$rows = TMMT_WA_Queue::recent();
		echo '<h2>' . esc_html__( 'Messages', 'tm-meeting-tools' ) . '</h2>';
		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'Nothing sent yet.', 'tm-meeting-tools' ) . '</p>';
			return;
		}
		$status = array(
			'queued' => __( 'Waiting', 'tm-meeting-tools' ),
			'sent'   => __( 'Sent', 'tm-meeting-tools' ),
			'failed' => __( 'Failed', 'tm-meeting-tools' ),
			'handed' => __( 'Handed to the VP Education', 'tm-meeting-tools' ),
		);
		echo '<ul class="tmmt-wa-log">';
		foreach ( $rows as $r ) {
			echo '<li><p><strong>' . esc_html( $status[ $r['status'] ] ?? $r['status'] ) . '</strong> · ' . esc_html( mysql2date( 'j M H:i', $r['sent_at'] ? $r['sent_at'] : $r['created_at'] ) ) . '</p>';
			echo '<p>' . nl2br( esc_html( wp_trim_words( $r['body'], 30 ) ) ) . ( $r['error'] ? '<br><em>' . esc_html( $r['error'] ) . '</em>' : '' ) . '</p>';
			if ( in_array( $r['status'], array( 'queued', 'failed' ), true ) ) {
				$id = '<input type="hidden" name="id" value="' . (int) $r['id'] . '">';
				self::form( 'message', $id . '<button class="button button-small" name="do" value="retry">' . esc_html__( 'Retry', 'tm-meeting-tools' ) . '</button> <button class="button-link tmmt-delete" name="do" value="cancel">' . esc_html__( 'Cancel', 'tm-meeting-tools' ) . '</button>' );
			}
			echo '</li>';
		}
		echo '</ul>';
	}

	/**
	 * Checks the request, returns the posted fields.
	 *
	 * @param string $action Action.
	 * @return array
	 */
	private static function posted( $action ) {
		TMMT_Admin::guard( 'tmmt_wa_' . $action );
		return array_map( 'sanitize_text_field', array_filter( wp_unslash( $_POST ), 'is_scalar' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
	}

	/**
	 * Back to the page with a notice.
	 *
	 * @param string|WP_Error|null $result Message.
	 */
	private static function back( $result = null ) {
		TMMT_Admin::back( TMMT_Admin::settings_url( 'whatsapp' ), $result );
	}

	/** Take over another site's webhook. */
	public static function handle_login() {
		$p   = self::posted( 'login' );
		$res = TMMT_WA::ensure_webhook( ! empty( $p['takeover'] ) );
		self::back( is_wp_error( $res ) ? $res : __( 'Webhook set. It is active within 5 minutes.', 'tm-meeting-tools' ) );
	}

	/** Log out. */
	public static function handle_logout() {
		$p   = self::posted( 'logout' );
		$res = TMMT_WA::logout( ! empty( $p['takeover'] ) );
		self::back( is_wp_error( $res ) ? $res : __( 'Disconnected.', 'tm-meeting-tools' ) );
	}

	/** Save the club group. */
	public static function handle_group() {
		$p      = self::posted( 'group' );
		$found  = wp_list_filter( TMMT_WA_Sync::groups(), array( 'jid' => $p['group'] ?? '' ) );
		$group  = reset( $found );
		TMMT_WA::set(
			array(
				'group'      => $group ? $group['jid'] : '',
				'group_name' => $group ? $group['name'] : '',
			)
		);
		TMMT_WA_Sync::start();
		self::back( __( 'Saved.', 'tm-meeting-tools' ) );
	}

	/** Match one person to a member (0 clears it). A vote already waiting is booked within a minute. */
	public static function handle_match() {
		$p = self::posted( 'match' );
		TMMT_WA::match( absint( $p['member'] ?? 0 ), $p['wa_id'] ?? '' );
		self::back( __( 'Saved.', 'tm-meeting-tools' ) );
	}

	/** Retry or cancel a message. */
	public static function handle_message() {
		$p = self::posted( 'message' );
		TMMT_WA_Queue::retry_or_cancel( absint( $p['id'] ?? 0 ), 'retry' === ( $p['do'] ?? '' ) );
		self::back();
	}
}
