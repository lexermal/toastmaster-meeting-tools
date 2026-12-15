<?php
/**
 * Role polls and what a vote does. Each voter has one row per poll (table wa_votes) with the choice
 * they make now and what is booked for them; reconcile() moves one towards the other through bridge
 * requests (take_role, release_role). It is safe to call at any time, as often as needed.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Polls and votes.
 */
class TMMT_WA_Polls {

	const GRACE = 30 * MINUTE_IN_SECONDS;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'tmmt_request_reported', array( __CLASS__, 'reported' ) );
	}

	/**
	 * A poll's queue row.
	 *
	 * @param string     $by    id|message_id.
	 * @param string|int $value Value.
	 * @return array|null
	 */
	private static function poll( $by, $value ) {
		global $wpdb;
		$table  = tmmt_table( 'wa_messages' );
		$column = 'id' === $by ? 'id' : 'message_id';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table and fixed column name.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE $column = %s AND poll IS NOT NULL", $value ), ARRAY_A );
		if ( $row ) {
			$row['options'] = (array) json_decode( $row['poll'], true );
		}
		return $row;
	}

	/**
	 * Runs $fn while holding the poll's lock.
	 *
	 * @param int      $poll_id Queue row.
	 * @param callable $fn      Work.
	 * @return bool False when the lock was not free.
	 */
	private static function locked( $poll_id, $fn ) {
		global $wpdb;
		$name = tmmt_lock_name( 'tmmt_wa_poll_' . (int) $poll_id );
		if ( ! $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $name ) ) ) {
			return false;
		}
		try {
			$fn();
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		}
		return true;
	}

	/**
	 * Applies the provider's picture of a poll: who is on which option now. Anyone we knew who is on
	 * none has removed their vote. An older picture than the last one applied is ignored.
	 *
	 * @param string $message_id Poll message.
	 * @param array  $votes      Label => voter ids.
	 * @param int    $time       When it was so.
	 * @return bool False to ask for redelivery.
	 */
	public static function apply( $message_id, $votes, $time ) {
		$poll = '' === $message_id ? null : self::poll( 'message_id', $message_id );
		if ( ! $poll ) {
			return true;
		}
		return self::locked(
			(int) $poll['id'],
			static function () use ( $poll, $votes, $time ) {
				global $wpdb;
				$messages = tmmt_table( 'wa_messages' );
				$table    = tmmt_table( 'wa_votes' );
				// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names only.
				if ( $time < (int) $wpdb->get_var( $wpdb->prepare( "SELECT snapshot_at FROM $messages WHERE id = %d", $poll['id'] ) ) ) {
					return;
				}
				$wpdb->update( $messages, array( 'snapshot_at' => $time ), array( 'id' => $poll['id'] ) );

				$now = array();
				foreach ( $poll['options'] as $n => $o ) {
					foreach ( (array) ( $votes[ $o['label'] ] ?? array() ) as $voter ) {
						$now[ $voter ] = 'none' === $o['kind'] ? -1 : $n;
					}
				}
				foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT voter FROM $table WHERE poll_id = %d", $poll['id'] ) ) as $voter ) {
					$now += array( $voter => -1 );
				}
				$closed = (int) $poll['closes_at'] && time() > (int) $poll['closes_at'];
				foreach ( $now as $voter => $choice ) {
					$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE poll_id = %d AND voter = %s", $poll['id'], $voter ), ARRAY_A );
					// A speech booked on a later day can still be given back by removing the vote.
					$later = $row && -1 === $choice && self::elsewhere( $poll, $row );
					if ( $closed && ! $later ) {
						// Too late to change anything; note it for the admin page.
						if ( ( $row ? (int) $row['choice'] : -1 ) !== $choice ) {
							// Someone booked keeps their role, so they don't belong among the unbooked.
							if ( $row && (int) $row['booked_choice'] >= 0 ) {
								continue;
							}
							$row ? self::save( $row['id'], array( 'state' => 'late' ) ) : $wpdb->insert( $table, array( 'poll_id' => $poll['id'], 'voter' => $voter, 'choice' => -1, 'state' => 'late' ) );
						}
						continue;
					}
					if ( ! $row ) {
						$wpdb->insert( $table, array( 'poll_id' => $poll['id'], 'voter' => $voter, 'choice' => $choice ) );
						$id = (int) $wpdb->insert_id;
					} else {
						$id = (int) $row['id'];
						if ( (int) $row['choice'] !== $choice ) {
							self::save( $id, array( 'choice' => $choice, 'state' => '' ) );
						}
					}
					self::reconcile( $id );
				}
				// phpcs:enable
			}
		);
	}

	/**
	 * Whether the vote's booking is in another meeting than the poll's, one that has not started.
	 *
	 * @param array $poll Poll row.
	 * @param array $v    Vote row.
	 * @return bool
	 */
	private static function elsewhere( $poll, $v ) {
		$id = (int) $v['booked_meeting'];
		$m  = $id && $id !== (int) $poll['meeting_id'] ? TMMT_Meetings::get( $id, false ) : null;
		return $m && tmmt_meeting_start( $m ) > time();
	}

	/**
	 * Updates a vote row.
	 *
	 * @param int   $id   Row.
	 * @param array $data Columns.
	 */
	private static function save( $id, $data ) {
		global $wpdb;
		$wpdb->update( tmmt_table( 'wa_votes' ), $data, array( 'id' => (int) $id ) );
	}

	/**
	 * One vote row.
	 *
	 * @param int $id Row.
	 * @return array|null
	 */
	private static function vote( $id ) {
		global $wpdb;
		$table = tmmt_table( 'wa_votes' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE id = %d", $id ), ARRAY_A );
	}

	/**
	 * Brings one voter's booking in line with their choice. The caller holds the poll's lock.
	 *
	 * @param int   $id   Vote row.
	 * @param int[] $full Meetings easy-Speak already called full (speeches).
	 */
	private static function reconcile( $id, $full = array() ) {
		$v = self::vote( $id );
		// A request in flight: reported() comes back here.
		if ( ! $v || $v['request_id'] ) {
			return;
		}
		$choice = (int) $v['choice'];
		$booked = (int) $v['booked_choice'];
		if ( $booked >= 0 && $booked !== $choice ) {
			// Only what the poll booked is given back, never a role they already had.
			if ( ! (int) $v['by_poll'] ) {
				self::save( $id, array( 'booked_choice' => -1 ) );
			} else {
				$release = array( 'es_role_item_id' => $v['es_role_item_id'], 'slot' => (int) $v['slot'] );
				$poll    = self::poll( 'id', $v['poll_id'] );
				$kind    = $poll['options'][ $booked ]['kind'] ?? 'slot';
				// Speakers and evaluators can be moved since: then whichever slot of that kind they hold.
				if ( 'slot' !== $kind ) {
					$release['any'] = $kind;
				}
				self::request( $v, 'release_role', $release, (int) $v['booked_meeting'] );
				return;
			}
		} elseif ( $booked >= 0 ) {
			return;
		}
		// 'taken' and 'failed' wait for the voter to choose again.
		if ( $choice < 0 || in_array( $v['state'], array( 'taken', 'failed', 'late' ), true ) ) {
			return;
		}
		$poll = self::poll( 'id', $v['poll_id'] );
		if ( ! $poll || ( (int) $poll['closes_at'] && time() > (int) $poll['closes_at'] ) ) {
			return;
		}
		$option = $poll['options'][ $choice ] ?? null;
		$member = TMMT_WA::member( $v['voter'] );
		if ( ! $option || ! $member || '' === $member['tm_id'] ) {
			self::save( $id, array( 'state' => 'unmatched' ) );
			// Only when it becomes unmatched: this is looked at again every minute.
			if ( $option && 'unmatched' !== $v['state'] ) {
				TMMT_WA_Fallback::unmatched( $v['voter'], $option['name'], (int) $poll['meeting_id'] );
			}
			return;
		}
		self::save( $id, array( 'tm_id' => $member['tm_id'] ) );
		$v['tm_id'] = $member['tm_id'];
		if ( ! tmmt_member_has_flag( $member['tm_id'], 'take_role' ) ) {
			self::save( $id, array( 'state' => 'no_flag' ) );
			return;
		}
		$payload = array();
		foreach ( TMMT_WA_Options::slots( (int) $poll['meeting_id'] ) as $s ) {
			$same_slot = 'slot' === $option['kind'] && $s['item'] === $option['item'] && $s['slot'] === (int) $option['slot'];
			$same_kind = 'slot' !== $option['kind'] && TMMT_WA_Options::kind_of( $s ) === $option['kind'];
			if ( $s['tm_id'] === $member['tm_id'] && ( $same_slot || $same_kind ) ) {
				// Held already (booked elsewhere): never a second one, and not ours to release.
				self::save( $id, array( 'booked_choice' => $choice, 'by_poll' => 0, 'es_role_item_id' => $s['item'], 'slot' => $s['slot'], 'state' => 'booked', 'booked_meeting' => (int) $poll['meeting_id'] ) );
				return;
			}
			if ( $same_slot && ( '' !== $s['tm_id'] || '' !== $s['person_name'] ) ) {
				self::taken( $v, $member, $option, $s['person_name'] );
				return;
			}
		}
		if ( 'speaker' === $option['kind'] ) {
			self::speech( $v, $member, $poll, $option, $full );
			return;
		}
		if ( 'slot' === $option['kind'] ) {
			// Someone else is being booked into it: wait and see whether that works.
			if ( self::in_flight( $v, $option ) ) {
				self::save( $id, array( 'state' => 'waiting' ) );
				return;
			}
			$payload = array( 'es_role_item_id' => $option['item'], 'slot' => (int) $option['slot'] );
		} else {
			$payload = array( 'any' => $option['kind'] );
		}
		self::request( $v, 'take_role', $payload );
	}

	/**
	 * Books a "Speaker" vote into the next meeting with room, which may not be the poll's.
	 *
	 * @param array $v      Vote row.
	 * @param array $member Member.
	 * @param array $poll   Poll row.
	 * @param array $option Option.
	 * @param int[] $full   Meetings already called full.
	 */
	private static function speech( $v, $member, $poll, $option, $full ) {
		$from   = TMMT_Meetings::get( (int) $poll['meeting_id'], false );
		$target = $from ? TMMT_Speeches::target( $member['tm_id'], $from, $full ) : null;
		if ( ! $target ) {
			self::taken( $v, $member, $option, '' );
			return;
		}
		$meeting = $target['meeting'];
		if ( $target['pending'] ) {
			// Asked for elsewhere (the recap button): see how that goes.
			self::save( $v['id'], array( 'state' => 'waiting' ) );
		} elseif ( $target['held'] ) {
			self::save( $v['id'], array( 'booked_choice' => (int) $v['choice'], 'by_poll' => 0, 'booked_meeting' => $meeting['id'], 'state' => 'booked' ) );
			self::tell_date( $v, $member, $poll, $meeting['id'] );
		} else {
			self::request( $v, 'take_role', array( 'full' => $full ) + TMMT_Speeches::payload( $member['tm_id'], $meeting ), $meeting['id'] );
		}
	}

	/**
	 * Says on which day the speech is, when it is not the poll's.
	 *
	 * @param array $v          Vote row.
	 * @param array $member     Member.
	 * @param array $poll       Poll row.
	 * @param int   $meeting_id Meeting booked.
	 */
	private static function tell_date( $v, $member, $poll, $meeting_id ) {
		$meeting = $meeting_id !== (int) $poll['meeting_id'] ? TMMT_Meetings::get( $meeting_id, false ) : null;
		if ( $meeting ) {
			TMMT_Speeches::announce_date( $v['poll_id'] . ':' . md5( $v['voter'] ), TMMT_WA::mention( $v['voter'], $member['name'] ), $meeting );
		}
	}

	/**
	 * Whether another voter's booking of this slot is under way.
	 *
	 * @param array $v      Vote row.
	 * @param array $option Option.
	 * @return bool
	 */
	private static function in_flight( $v, $option ) {
		global $wpdb;
		$table = tmmt_table( 'wa_votes' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $table WHERE id <> %d AND request_id > 0 AND es_role_item_id = %s AND slot = %d", $v['id'], $option['item'], $option['slot'] ) );
	}

	/**
	 * Opens a bridge request for a vote.
	 *
	 * @param array  $v          Vote row.
	 * @param string $type       take_role|release_role.
	 * @param array  $payload    Slot.
	 * @param int    $meeting_id Meeting, 0 = the poll's.
	 */
	private static function request( $v, $type, $payload, $meeting_id = 0 ) {
		$poll    = self::poll( 'id', $v['poll_id'] );
		$meeting = $poll ? TMMT_Meetings::get( $meeting_id ? $meeting_id : (int) $poll['meeting_id'], false ) : null;
		if ( ! $meeting || ! $meeting['es_meeting_id'] ) {
			return;
		}
		$payload += array(
			'es_meeting_id' => $meeting['es_meeting_id'],
			'wa_vote'       => (int) $v['id'],
			'wa_choice'     => (int) $v['choice'],
			// The bridge books nothing once the meeting has started.
			'expires'       => tmmt_meeting_start( $meeting ),
		);
		$req = TMMT_Requests::create( $type, $v['tm_id'], $payload );
		if ( is_wp_error( $req ) ) {
			self::save( $v['id'], array( 'state' => 'failed' ) );
			return;
		}
		$data = array( 'request_id' => $req['id'], 'state' => 'pending' );
		if ( 'take_role' === $type ) {
			$data['booked_meeting'] = $meeting['id'];
		}
		if ( isset( $payload['es_role_item_id'] ) ) {
			$data += array( 'es_role_item_id' => $payload['es_role_item_id'], 'slot' => $payload['slot'] );
		}
		self::save( $v['id'], $data );
	}

	/**
	 * The bridge reported a request.
	 *
	 * @param array $req Request.
	 */
	public static function reported( $req ) {
		$v = empty( $req['payload']['wa_vote'] ) ? null : self::vote( (int) $req['payload']['wa_vote'] );
		if ( ! $v ) {
			return;
		}
		self::locked(
			(int) $v['poll_id'],
			static function () use ( $req, $v ) {
				$v = self::vote( $v['id'] );
				if ( (int) $v['request_id'] !== (int) $req['id'] ) {
					return;
				}
				$result = (array) $req['result'];
				$status = (string) ( $result['status'] ?? '' );
				$choice = (int) $req['payload']['wa_choice'];
				$data   = array( 'request_id' => 0, 'state' => '' );
				$full   = array();
				if ( 'release_role' === $req['type'] ) {
					// Even a failed release is not repeated forever.
					$data += array( 'booked_choice' => -1, 'by_poll' => 0 );
				} elseif ( 'done' === $req['status'] && 'assigned' === $status ) {
					$data = array(
						'request_id'      => 0,
						'state'           => 'booked',
						'booked_choice'   => $choice,
						'by_poll'         => empty( $result['held'] ) ? 1 : 0,
						'es_role_item_id' => (string) ( $result['es_role_item_id'] ?? $v['es_role_item_id'] ),
						'slot'            => (int) ( $result['slot'] ?? $v['slot'] ),
					);
				} elseif ( (int) $v['choice'] === $choice && 'taken' === $status && 'speaker' === ( $req['payload']['any'] ?? '' ) && ! empty( $req['payload']['meeting_id'] ) ) {
					// That meeting filled up meanwhile: reconcile() tries the one after.
					$full = array_merge( (array) ( $req['payload']['full'] ?? array() ), array( (int) $req['payload']['meeting_id'] ) );
				} elseif ( (int) $v['choice'] === $choice ) {
					$data['state'] = 'taken' === $status ? 'taken' : 'failed';
				}
				self::save( $v['id'], $data );
				if ( 'taken' === ( $data['state'] ?? '' ) ) {
					$poll   = self::poll( 'id', $v['poll_id'] );
					$member = TMMT_WA::member( $v['voter'] );
					if ( $poll && $member ) {
						self::taken( $v, $member, $poll['options'][ $choice ], (string) ( $result['holder'] ?? '' ) );
					}
				}
				$member = 'booked' === $data['state'] && ! empty( $req['payload']['meeting_id'] ) ? TMMT_WA::member( $v['voter'] ) : null;
				if ( $member ) {
					self::tell_date( $v, $member, self::poll( 'id', $v['poll_id'] ), (int) $req['payload']['meeting_id'] );
				}
				self::reconcile( $v['id'], $full );
				self::wake( (int) $v['poll_id'] );
			}
		);
	}

	/**
	 * Voters waiting for a slot try again. After a confirmed booking the slot is theirs no more.
	 *
	 * @param int $poll_id Poll.
	 */
	private static function wake( $poll_id ) {
		global $wpdb;
		$table = tmmt_table( 'wa_votes' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE poll_id = %d AND state = 'waiting' ORDER BY id", $poll_id ), ARRAY_A ) as $w ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
			$winner = $wpdb->get_var( $wpdb->prepare( "SELECT tm_id FROM $table WHERE poll_id = %d AND booked_choice = %d AND state = 'booked'", $poll_id, $w['choice'] ) );
			$poll   = self::poll( 'id', $poll_id );
			$option = $poll['options'][ (int) $w['choice'] ] ?? null;
			if ( $winner && $option && 'slot' === $option['kind'] ) {
				self::save( $w['id'], array( 'state' => 'taken' ) );
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
				$name   = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT name FROM ' . tmmt_table( 'members' ) . ' WHERE tm_id = %s', $winner ) );
				$member = TMMT_WA::member( $w['voter'] );
				if ( $member ) {
					self::taken( $w, $member, $option, $name );
				}
				continue;
			}
			self::reconcile( $w['id'] );
		}
	}

	/**
	 * Tells the group, once per person, poll and role, that someone did not get it.
	 *
	 * @param array  $v      Vote row.
	 * @param array  $member Member.
	 * @param array  $option Option.
	 * @param string $holder Who has it, '' when all slots of the role are gone.
	 */
	private static function taken( $v, $member, $option, $holder ) {
		self::save( $v['id'], array( 'state' => 'taken' ) );
		$who = TMMT_WA::mention( $v['voter'], $member['name'] );
		$any = 'slot' !== $option['kind'];
		if ( ! $any && '' === $holder ) {
			return;
		}
		TMMT_WA_Queue::add(
			array(
				'kind'       => 'taken',
				'dedupe_key' => 'taken:' . $v['poll_id'] . ':' . md5( $v['voter'] . '|' . $option['label'] ),
				'body'       => $any
					/* translators: 1: person, 2: role. */
					? sprintf( __( '%1$s sorry, all %2$s slots are taken.', 'tm-meeting-tools' ), $who, $option['name'] )
					/* translators: 1: person, 2: who was faster, 3: role. */
					: sprintf( __( '%1$s sorry, %2$s was faster for %3$s.', 'tm-meeting-tools' ), $who, strtok( $holder, ' ' ), $option['name'] ),
			)
		);
	}

	/**
	 * Every minute: book votes that could not be handled before (matched or switched on since), and
	 * give up on bookings the bridge never did.
	 */
	public static function housekeeping() {
		global $wpdb;
		$votes    = tmmt_table( 'wa_votes' );
		$messages = tmmt_table( 'wa_messages' );
		$requests = tmmt_table( 'requests' );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names only.
		// A booking still open half an hour after its poll closed is not wanted any more.
		$old = $wpdb->get_col( $wpdb->prepare( "SELECT r.id FROM $requests r JOIN $votes v ON v.request_id = r.id JOIN $messages m ON m.id = v.poll_id WHERE r.status = 'open' AND r.type = 'take_role' AND m.closes_at < %d AND (r.leased_until IS NULL OR r.leased_until < %s)", time() - self::GRACE, current_time( 'mysql' ) ) );
		foreach ( $old as $id ) {
			TMMT_Requests::report( (int) $id, 'failed', array( 'status' => 'failed', 'error' => 'Poll closed' ) );
		}
		// A report that could not take the poll's lock is followed up here.
		foreach ( $wpdb->get_col( "SELECT r.id FROM $requests r JOIN $votes v ON v.request_id = r.id WHERE r.status <> 'open'" ) as $id ) {
			self::reported( TMMT_Requests::get( 'id', (int) $id ) );
		}
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT v.id, v.poll_id FROM $votes v JOIN $messages m ON m.id = v.poll_id WHERE v.request_id = 0 AND v.state IN ('unmatched', 'no_flag', 'waiting') AND m.closes_at > %d", time() ), ARRAY_A );
		// phpcs:enable
		foreach ( $rows as $r ) {
			self::locked( (int) $r['poll_id'], static fn() => self::reconcile( (int) $r['id'] ) );
		}
	}
}
