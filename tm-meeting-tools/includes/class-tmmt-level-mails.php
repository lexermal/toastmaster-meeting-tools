<?php
/**
 * "Level finished" reminder: when a member gave the last speech of a Pathways level, they and the VP
 * Education get an e-mail to submit and approve it in Base Camp. Base Camp has no API, so the plugin
 * cannot mark it there itself. Runs in the daily job (TMMT_Cron), after the member summary.
 *
 * Only levels finished in the last RECENT_DAYS count, so neither the first run nor an import of old
 * meetings mails about levels finished long ago. The dedupe key makes it once per member and level.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Level reminders.
 */
class TMMT_Level_Mails {

	/** How long after the last speech of a level the reminder can still go out. */
	const RECENT_DAYS = 14;

	/**
	 * The daily job.
	 *
	 * @return array<string,int|string> dedupe key => queue ID or the reason it was not queued.
	 */
	public static function run() {
		$since   = wp_date( 'Y-m-d', time() - self::RECENT_DAYS * DAY_IN_SECONDS );
		$members = array();
		foreach ( TMMT_Members::all() as $m ) {
			if ( '' !== $m['tm_id'] && 'departed' !== $m['membership'] ) {
				$members[ $m['tm_id'] ] = $m;
			}
		}
		$out = array();
		foreach ( TMMT_Summary::all_paths() as $row ) {
			if ( ! isset( $members[ $row['tm_id'] ] ) ) {
				continue;
			}
			foreach ( $row['data']['progress']['levels'] as $level => $l ) {
				if ( $l['complete'] && $l['completed_on'] >= $since ) {
					$out += self::queue( $members[ $row['tm_id'] ], $row['path'], $row['data']['progress']['name'], (int) $level );
				}
			}
		}
		return $out;
	}

	/**
	 * The e-mails of one finished level: to the member and every VP Education (one e-mail for a VPE who
	 * finished a level themselves).
	 *
	 * @param array  $member  Who finished it.
	 * @param string $path_id Path id.
	 * @param string $path    Path name.
	 * @param int    $level   Level 1-5.
	 * @return array<string,int|string>
	 */
	private static function queue( $member, $path_id, $path, $level ) {
		$people = array( $member['tm_id'] => $member );
		foreach ( TMMT_Board_Roles::holders( 'VPE' ) as $vpe ) {
			if ( '' !== $vpe['tm_id'] && ! isset( $people[ $vpe['tm_id'] ] ) ) {
				$people[ $vpe['tm_id'] ] = $vpe;
			}
		}
		$out = array();
		foreach ( $people as $tm_id => $to ) {
			$key = 'level_complete:' . $member['tm_id'] . ':' . $path_id . ':' . $level . ':' . $tm_id;
			// Checked before building, so a recipient without the flag doesn't fill the log every day.
			if ( TMMT_Email_Queue::is_queued( $key ) || ! TMMT_Email_Queue::allowed( (string) $tm_id, 'level_complete' ) ) {
				continue;
			}
			$own = (string) $tm_id === $member['tm_id'];
			/* translators: 1: level number, 2: path, 3: member's name. */
			$subject = $own
				? sprintf( __( 'You finished Level %1$d of %2$s: mark it in Base Camp', 'tm-meeting-tools' ), $level, $path )
				: sprintf( __( '%3$s finished Level %1$d of %2$s', 'tm-meeting-tools' ), $level, $path, $member['name'] );
			$html = TMMT_Mail_Html::hello( $to['name'] );
			if ( $own ) {
				/* translators: 1: level number, 2: path. */
				$html .= TMMT_Mail_Html::p( sprintf( __( 'Congratulations, you gave the last speech of Level %1$d in %2$s!', 'tm-meeting-tools' ), $level, $path ) );
				$html .= TMMT_Mail_Html::p( __( 'To make it count, log in to Base Camp, mark your projects as complete and submit the level for approval. If you did that already, there is nothing to do.', 'tm-meeting-tools' ) );
			} else {
				/* translators: 1: member's name, 2: level number, 3: path. */
				$html .= TMMT_Mail_Html::p( sprintf( __( '%1$s gave the last speech of Level %2$d in %3$s.', 'tm-meeting-tools' ), $member['name'], $level, $path ) );
				$html .= TMMT_Mail_Html::p( __( 'Please approve the level in Base Camp once they have submitted it, and remind them if they have not.', 'tm-meeting-tools' ) );
			}
			$html       .= TMMT_Mail_Html::button( 'https://basecamp.toastmasters.org/', __( 'Open Base Camp', 'tm-meeting-tools' ) );
			$html       .= TMMT_Mail_Html::p( __( 'This is based on the club\'s speech list, not on what is recorded in Base Camp.', 'tm-meeting-tools' ) );
			$id          = TMMT_Email_Queue::enqueue( (string) $tm_id, 'level_complete', $subject, TMMT_Mail_Html::doc( $html ), $key );
			$out[ $key ] = is_wp_error( $id ) ? $id->get_error_message() : $id;
		}
		return $out;
	}
}
