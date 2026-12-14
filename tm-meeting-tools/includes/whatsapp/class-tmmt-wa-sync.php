<?php
/**
 * Keeps a local copy of what the admin page shows (the groups the account administers and the people
 * in the club group), so no page load ever waits for the provider. An account can be in a hundred
 * groups and each takes its own call, so the work is done in short steps: by the page in the
 * background, and by the minute cron if the page is closed before it is finished.
 *
 * Checked groups are remembered, because the provider's free plan limits group reads per month.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Background sync.
 */
class TMMT_WA_Sync {

	const STATE  = 'tmmt_wa_sync';   // listed (time), pending (bool), wid.
	const GROUPS = 'tmmt_wa_groups'; // jid => name, admin, rank, checked.
	const PEOPLE = 'tmmt_wa_people'; // group, listed, people.

	const LIST_AGE  = MINUTE_IN_SECONDS;
	const FRESH     = 10 * MINUTE_IN_SECONDS;
	const STALE     = WEEK_IN_SECONDS;
	const RECENT    = 10;

	// TEMPORARY: false lists every group, for testing. Set back to true before going live.
	const ADMIN_ONLY = false;

	/** Marks everything as to be done, e.g. after a login or when another group was chosen. */
	public static function start() {
		update_option( self::STATE, array( 'listed' => 0, 'pending' => true ), false );
	}

	/** Forgets the account's data (logout). */
	public static function clear() {
		foreach ( array( self::STATE, self::GROUPS, self::PEOPLE ) as $option ) {
			delete_option( $option );
		}
		delete_transient( 'tmmt_wa_profile' );
	}

	/** The minute cron finishes what a closed page left behind. */
	public static function resume() {
		$state = (array) get_option( self::STATE, array() );
		if ( ! empty( $state['pending'] ) && 'authorized' === TMMT_WA::get( 'state' ) ) {
			self::step( 20 );
		}
	}

	/**
	 * The groups to offer (the admin ones, see ADMIN_ONLY), most recently active first.
	 *
	 * @return array[] jid, name.
	 */
	public static function groups() {
		$rows = array();
		foreach ( (array) get_option( self::GROUPS, array() ) as $jid => $g ) {
			if ( ! self::ADMIN_ONLY || ! empty( $g['admin'] ) ) {
				$rows[] = array( 'jid' => (string) $jid, 'name' => $g['name'], 'rank' => $g['rank'] );
			}
		}
		usort( $rows, static fn( $a, $b ) => $a['rank'] === $b['rank'] ? strcasecmp( $a['name'], $b['name'] ) : $a['rank'] <=> $b['rank'] );
		return array_map( static fn( $g ) => array( 'jid' => $g['jid'], 'name' => $g['name'] ), $rows );
	}

	/**
	 * People in the chosen club group, as far as they are known.
	 *
	 * @return array<string,array> id => name, phone, lid, picture, own, known.
	 */
	public static function people() {
		$stored = (array) get_option( self::PEOPLE, array() );
		return ( $stored['group'] ?? null ) === TMMT_WA::get( 'group' ) ? $stored['people'] : array();
	}

	/**
	 * The connected account's chat id, remembered until the next sync is started.
	 *
	 * @return string '' when the provider can't be asked right now.
	 */
	private static function wid() {
		$state = (array) get_option( self::STATE, array() );
		if ( ! empty( $state['wid'] ) ) {
			return $state['wid'];
		}
		$res = self::call( 'getSettings' );
		$wid = is_wp_error( $res ) ? '' : (string) ( $res['wid'] ?? '' );
		if ( '' !== $wid ) {
			update_option( self::STATE, array_merge( $state, array( 'wid' => $wid ) ), false );
		}
		return $wid;
	}

	/**
	 * The connected account, for the page.
	 *
	 * @return array name, phone, picture.
	 */
	public static function profile() {
		$wid    = self::wid();
		$cached = get_transient( 'tmmt_wa_profile' );
		if ( is_array( $cached ) && $cached['wid'] === $wid ) {
			return $cached;
		}
		$info    = '' === $wid ? array() : TMMT_WA_Client::call( 'getContactInfo', array( 'chatId' => $wid ) );
		$profile = array(
			'wid'     => $wid,
			'phone'   => preg_replace( '/\D/', '', (string) strstr( $wid . '@', '@', true ) ),
			'name'    => is_wp_error( $info ) ? '' : tmmt_clean_line( (string) ( ( $info['name'] ?? '' ) ?: ( $info['contactName'] ?? '' ) ) ),
			'picture' => is_wp_error( $info ) ? '' : esc_url_raw( (string) ( $info['avatar'] ?? '' ) ),
		);
		if ( ! is_wp_error( $info ) ) {
			// The picture address expires, so it is asked for again after a while.
			set_transient( 'tmmt_wa_profile', $profile, 6 * HOUR_IN_SECONDS );
		}
		return $profile;
	}

	/**
	 * Does as much as fits in the time.
	 *
	 * @param int  $seconds Time budget.
	 * @param bool $force   Read everything again.
	 * @return array done (bool), error (string).
	 */
	public static function step( $seconds = 8, $force = false ) {
		global $wpdb;
		if ( ! $wpdb->get_var( "SELECT GET_LOCK('tmmt_wa_sync', 0)" ) ) {
			return array( 'done' => false, 'error' => '' );
		}
		$until = time() + $seconds;
		$wid = self::wid();
		// Without our own id every group would look like one we don't administer: try again later.
		if ( '' === $wid ) {
			$wpdb->query( "SELECT RELEASE_LOCK('tmmt_wa_sync')" );
			return array( 'done' => false, 'error' => '' );
		}
		$own   = array( $wid );
		$res   = self::sync_groups( $own, $until, $force );
		// The member list is read even when the group list could not be finished.
		$people = self::sync_people( $own, $until, $force );
		$done   = true === $res && true === $people;
		$res    = is_wp_error( $res ) ? $res : $people;
		$state = (array) get_option( self::STATE, array() );
		update_option( self::STATE, array_merge( $state, array( 'pending' => ! $done ) ), false );
		$wpdb->query( "SELECT RELEASE_LOCK('tmmt_wa_sync')" );
		return array( 'done' => $done, 'error' => is_wp_error( $res ) ? $res->get_error_message() : '' );
	}

	/**
	 * One call, waiting and trying once more when the provider is busy.
	 *
	 * @param string     $api   Method.
	 * @param array|null $body  Body.
	 * @param array      $query Query.
	 * @return array|WP_Error
	 */
	private static function call( $api, $body = null, $query = array() ) {
		$res = TMMT_WA_Client::call( $api, $body, $query );
		// It answers 500 too when asked for groups in quick succession.
		if ( self::limited( $res ) || self::failed( $res ) ) {
			sleep( 1 );
			$res = TMMT_WA_Client::call( $api, $body, $query );
		}
		return $res;
	}

	/**
	 * Whether the provider refused because of too many requests.
	 *
	 * @param mixed $res Result.
	 * @return bool
	 */
	private static function limited( $res ) {
		return is_wp_error( $res ) && 429 === (int) ( $res->get_error_data()['status'] ?? 0 );
	}

	/**
	 * Whether the provider had an error of its own.
	 *
	 * @param mixed $res Result.
	 * @return bool
	 */
	private static function failed( $res ) {
		return is_wp_error( $res ) && 500 <= (int) ( $res->get_error_data()['status'] ?? 0 );
	}

	/**
	 * Lists the groups and checks the ones that are due for whether we are admin.
	 *
	 * @param string[] $own   Own ids.
	 * @param int      $until Deadline.
	 * @param bool     $force Check all.
	 * @return bool|WP_Error True when nothing is left.
	 */
	private static function sync_groups( $own, $until, $force ) {
		$state  = (array) get_option( self::STATE, array() );
		$groups = (array) get_option( self::GROUPS, array() );
		if ( $force || time() - (int) ( $state['listed'] ?? 0 ) >= self::LIST_AGE ) {
			$contacts = self::call( 'getContacts', null, array( 'group' => 'true' ) );
			if ( is_wp_error( $contacts ) ) {
				return $contacts;
			}
			// The chat list comes in activity order; groups not in it go last.
			$chats = self::call( 'getChats' );
			$order = is_wp_error( $chats ) ? array() : array_flip( array_column( $chats, 'id' ) );
			$next  = array();
			foreach ( $contacts as $c ) {
				$jid = (string) ( $c['id'] ?? '' );
				if ( '' === $jid ) {
					continue;
				}
				$next[ $jid ]         = $groups[ $jid ] ?? array( 'name' => tmmt_clean_line( (string) ( $c['name'] ?? $jid ) ), 'admin' => false, 'checked' => 0 );
				$next[ $jid ]['rank'] = $order[ $jid ] ?? PHP_INT_MAX;
			}
			$groups          = $next;
			$state['listed'] = time();
			update_option( self::STATE, $state, false );
		}

		// Group reads are limited per month, and only the admin rule needs them.
		if ( ! self::ADMIN_ONLY ) {
			update_option( self::GROUPS, $groups, false );
			return true;
		}

		uasort( $groups, static fn( $a, $b ) => $a['rank'] <=> $b['rank'] );
		$position = 0;
		$todo     = array();
		foreach ( $groups as $jid => $g ) {
			// Admin groups and the busiest ones are looked at again soon, the rest once a week.
			$max = $g['admin'] || $position++ < self::RECENT ? self::FRESH : self::STALE;
			if ( $force || time() - (int) $g['checked'] >= $max ) {
				$todo[] = (string) $jid;
			}
		}
		$left = count( $todo );
		foreach ( $todo as $jid ) {
			if ( time() >= $until ) {
				break;
			}
			$data = self::call( 'getGroupData', array( 'groupId' => $jid ) );
			if ( self::limited( $data ) ) {
				break;
			}
			if ( is_wp_error( $data ) && 'tmmt_wa_quota' === $data->get_error_code() ) {
				update_option( self::GROUPS, $groups, false );
				return $data;
			}
			// A group that can't be read keeps what we knew, so it doesn't block the others, and is
			// tried again soon.
			$groups[ $jid ]['checked'] = is_wp_error( $data ) ? time() - self::STALE + self::FRESH : time();
			if ( ! is_wp_error( $data ) ) {
				$admin = false;
				foreach ( (array) ( $data['participants'] ?? array() ) as $p ) {
					if ( ( ! empty( $p['isAdmin'] ) || ! empty( $p['isSuperAdmin'] ) ) && self::is_own( $p, $own ) ) {
						$admin = true;
						break;
					}
				}
				// Communities have no chat of their own to post in.
				$groups[ $jid ]['admin'] = $admin && empty( $data['isCommunity'] );
				$groups[ $jid ]['name']  = tmmt_clean_line( (string) ( $data['subject'] ?? $groups[ $jid ]['name'] ) );
			}
			--$left;
		}
		update_option( self::GROUPS, $groups, false );
		return 0 === $left;
	}

	/**
	 * Reads who is in the club group, then their names and pictures.
	 *
	 * @param string[] $own   Own ids.
	 * @param int      $until Deadline.
	 * @param bool     $force Read the member list again.
	 * @return bool|WP_Error True when nothing is left.
	 */
	private static function sync_people( $own, $until, $force ) {
		$group = (string) TMMT_WA::get( 'group' );
		if ( '' === $group ) {
			return true;
		}
		$stored = (array) get_option( self::PEOPLE, array() );
		$same   = ( $stored['group'] ?? null ) === $group;
		$people = $same ? $stored['people'] : array();
		$listed = $same ? (int) $stored['listed'] : 0;
		if ( $force || time() - $listed >= self::FRESH ) {
			$data = self::call( 'getGroupData', array( 'groupId' => $group ) );
			if ( is_wp_error( $data ) ) {
				return $data;
			}
			$next = array();
			foreach ( (array) ( $data['participants'] ?? array() ) as $p ) {
				$id = sanitize_text_field( (string) ( $p['id'] ?? '' ) );
				if ( '' === $id ) {
					continue;
				}
				$next[ $id ] = array(
					'phone' => preg_replace( '/\D/', '', (string) ( ( $p['phoneNumber'] ?? '' ) ?: ( str_ends_with( $id, '@c.us' ) ? $id : '' ) ) ),
					'lid'   => sanitize_text_field( (string) ( $p['lid'] ?? '' ) ),
					'own'   => self::is_own( $p, $own ),
				) + ( $people[ $id ] ?? array( 'name' => '', 'picture' => '', 'known' => false ) );
			}
			$people = $next;
			$listed = time();
		}
		$left = 0;
		foreach ( $people as $id => $p ) {
			if ( ! empty( $p['known'] ) ) {
				continue;
			}
			$info = time() < $until ? self::call( 'getContactInfo', array( 'chatId' => (string) $id ) ) : null;
			if ( null === $info || self::limited( $info ) ) {
				++$left;
				continue;
			}
			$info                  = is_wp_error( $info ) ? array() : $info;
			$people[ $id ]['name']    = tmmt_clean_line( (string) ( ( $info['contactName'] ?? '' ) ?: ( $info['name'] ?? '' ) ) );
			$people[ $id ]['picture'] = esc_url_raw( (string) ( $info['avatar'] ?? '' ) );
			$people[ $id ]['known']   = true;
		}
		update_option( self::PEOPLE, array( 'group' => $group, 'listed' => $listed, 'people' => $people ), false );
		return 0 === $left;
	}

	/**
	 * Whether this participant is the connected account.
	 *
	 * @param array    $p   Participant.
	 * @param string[] $own Own ids.
	 * @return bool
	 */
	private static function is_own( $p, $own ) {
		$ids = array( (string) ( $p['id'] ?? '' ), (string) ( $p['lid'] ?? '' ) );
		if ( ! empty( $p['phoneNumber'] ) ) {
			$ids[] = preg_replace( '/\D/', '', (string) $p['phoneNumber'] ) . '@c.us';
		}
		return (bool) array_intersect( array_filter( $ids ), $own );
	}
}
