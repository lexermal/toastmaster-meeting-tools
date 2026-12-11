<?php
/**
 * Offboarding reminders: when a member keeps missing meetings, their mentor and board members (Settings)
 * get an e-mail that tells them what to do. Nothing is ever sent to the absent member. Runs in the daily
 * job (TMMT_Cron), after the status was refreshed.
 *
 * One stage marker per member (members.offboarding_stage, 0-3) is the highest stage already handled.
 * The job only acts when a member's current stage is above the marker, sends only that (highest) stage,
 * never the ones skipped on the way, and then moves the marker, whatever happened to the e-mail (sent,
 * recipient without the flag, nobody to send to, reminder switched off). So every outcome is logged
 * once, not every day. The marker falls back when the member comes again.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Offboarding reminders.
 */
class TMMT_Offboarding {

	/**
	 * A member's current stage: the highest stage whose number of missed meetings is reached. A stage
	 * that is switched off still counts, so switching it on later does not mail old streaks.
	 *
	 * @param int   $missed   Meetings missed in a row.
	 * @param array $settings TMMT_Offboarding_Settings::get().
	 * @return int 0-3.
	 */
	public static function stage_for( $missed, $settings ) {
		$stage = 0;
		foreach ( $settings as $n => $s ) {
			if ( $missed >= $s['meetings'] ) {
				$stage = max( $stage, (int) $n );
			}
		}
		return $stage;
	}

	/**
	 * Sets every member's marker to their current stage, without any e-mail. Used when the feature is
	 * installed and whenever the settings are saved.
	 *
	 * @return int Members changed.
	 */
	public static function remark_all() {
		$settings = TMMT_Offboarding_Settings::get();
		$changed  = 0;
		foreach ( TMMT_Members::missed_counts() as $tm_id => $missed ) {
			$changed += self::set_marker( $tm_id, self::stage_for( $missed, $settings ) );
		}
		return $changed;
	}

	/**
	 * The daily job: queues the reminder of every member who reached a new stage.
	 *
	 * @return array<string,array> tm_id => { stage, result } for the members that reached a new stage;
	 *                             result is "off" (reminder switched off), "handled by hand" or a list of
	 *                             recipient tm_id => queue ID or the reason it was not queued.
	 */
	public static function run() {
		$settings = TMMT_Offboarding_Settings::get();
		$missed   = TMMT_Members::missed_counts();
		$out      = array();
		foreach ( TMMT_Members::all() as $m ) {
			// Paused and departed members are not absent; their marker resets once they count again.
			if ( ! isset( $missed[ $m['tm_id'] ] ) || in_array( $m['membership'], array( 'paused', 'departed' ), true ) ) {
				continue;
			}
			$count = $missed[ $m['tm_id'] ];
			$stage = self::stage_for( $count, $settings );
			if ( $stage <= $m['offboarding_stage'] ) {
				if ( $stage < $m['offboarding_stage'] ) {
					// They came again (or the numbers went up): the next streak starts from stage 1.
					self::set_marker( $m['tm_id'], $stage );
				}
				continue;
			}
			self::set_marker( $m['tm_id'], $stage );
			if ( ! $settings[ $stage ]['enabled'] ) {
				$result = 'off';
			} elseif ( 'inactive' === $m['membership'] && $stage < 3 ) {
				// An officer set them inactive by hand before the streak got that long: they know already.
				$result = 'handled by hand';
			} else {
				$result = self::send( $m, $stage, $count, $settings[ $stage ]['recipients'] );
			}
			$out[ $m['tm_id'] ] = array(
				'stage'  => $stage,
				'result' => $result,
			);
		}
		return $out;
	}

	/**
	 * Stores a member's marker.
	 *
	 * @param string $tm_id Member.
	 * @param int    $stage 0-3.
	 * @return int Rows changed.
	 */
	private static function set_marker( $tm_id, $stage ) {
		global $wpdb;
		return (int) $wpdb->update( tmmt_table( 'members' ), array( 'offboarding_stage' => (int) $stage ), array( 'tm_id' => (string) $tm_id ) );
	}

	/**
	 * Who gets the e-mail: the ticked recipients resolved to members, the same person once (a mentor who
	 * is also President gets one e-mail). The absent member never gets it, even when they hold an office.
	 *
	 * @param array    $member     Absent member.
	 * @param string[] $recipients Keys of TMMT_Offboarding_Settings::RECIPIENTS.
	 * @return array{0:array<string,array>,1:string[]} [ tm_id => { member, as (keys) } ], recipient keys that resolved to nobody.
	 */
	public static function recipients( $member, $recipients ) {
		$people = array();
		$nobody = array();
		$by_id  = array();
		foreach ( TMMT_Members::all() as $m ) {
			$by_id[ $m['tm_id'] ] = $m;
		}
		foreach ( $recipients as $key ) {
			if ( 'mentor' === $key ) {
				$found = '' !== $member['mentor_tm_id'] && isset( $by_id[ $member['mentor_tm_id'] ] ) ? array( $by_id[ $member['mentor_tm_id'] ] ) : array();
			} else {
				$found = TMMT_Board_Roles::holders( $key );
			}
			$found = array_filter( $found, static fn( $p ) => '' !== $p['tm_id'] && $p['tm_id'] !== $member['tm_id'] );
			if ( ! $found ) {
				$nobody[] = $key;
			}
			foreach ( $found as $p ) {
				if ( ! isset( $people[ $p['tm_id'] ] ) ) {
					$people[ $p['tm_id'] ] = array(
						'member' => $p,
						'as'     => array(),
					);
				}
				$people[ $p['tm_id'] ]['as'][] = $key;
			}
		}
		return array( $people, $nobody );
	}

	/**
	 * Queues one stage e-mail per recipient. The queue checks the recipient's flag email_offboarding and
	 * their switch mentor_mails_on and logs a refusal; since the marker moves on afterwards, that is
	 * logged once and not every day.
	 *
	 * @param array    $member     Absent member.
	 * @param int      $stage      1-3.
	 * @param int      $missed     Meetings missed in a row.
	 * @param string[] $recipients Ticked recipients.
	 * @return array<string,int|string> recipient tm_id (or "nobody:<key>") => queue ID or reason.
	 */
	private static function send( $member, $stage, $missed, $recipients ) {
		list( $people, $nobody ) = self::recipients( $member, $recipients );
		$out     = array();
		$facts   = TMMT_Offboarding_Mails::facts( $member, $missed );
		$subject = TMMT_Offboarding_Mails::subject( $stage, $member, $missed );
		foreach ( $nobody as $key ) {
			// No hidden fallback to someone else: tick a board role too if you want a safety net.
			/* translators: 1: recipient (e.g. "The member's mentor"), 2: member name. */
			$reason = sprintf( __( 'nobody to send it to: %1$s (for %2$s)', 'tm-meeting-tools' ), TMMT_Offboarding_Settings::recipient_labels()[ $key ], $member['name'] );
			TMMT_Email_Log::write(
				'skipped',
				array(
					'type'    => 'offboarding',
					'subject' => $subject,
					'error'   => $reason,
				)
			);
			$out[ 'nobody:' . $key ] = $reason;
		}
		foreach ( $people as $tm_id => $p ) {
			// last_attended_on in the key: a new streak after the member came back is a new e-mail.
			$key           = 'offboarding:' . $tm_id . ':' . $member['tm_id'] . ':' . $stage . ':' . $member['last_attended_on'];
			$body          = TMMT_Offboarding_Mails::body( $stage, $p['member'], $p['as'], $member, $missed, $facts );
			$id            = TMMT_Email_Queue::enqueue( $tm_id, 'offboarding', $subject, $body, $key );
			$out[ $tm_id ] = is_wp_error( $id ) ? $id->get_error_message() : $id;
		}
		return $out;
	}
}
