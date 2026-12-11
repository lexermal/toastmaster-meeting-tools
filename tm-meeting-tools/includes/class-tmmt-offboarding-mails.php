<?php
/**
 * Texts of the three offboarding reminder e-mails, all in this one place so the board can reword them.
 * Each e-mail is a prompt to act, not a report: the member's facts on top, then the steps that fit the
 * stage, taken from the club's five-step leaving process (1 final conversation, 2 discuss options,
 * 3 show appreciation, 4 stay in touch, 5 enable a future return).
 *
 * Stage 1 (encourage): reach out personally, offer an easy way back. Stage 2 (check-in): steps 1 and 2.
 * Stage 3 (inactive): steps 1, 3, 4 and 5, then set them inactive in easy-Speak if you agree.
 *
 * Who agreed to stay in touch is recorded in easy-Speak by another officer; the plugin stores no consent.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Offboarding e-mail texts.
 */
class TMMT_Offboarding_Mails {

	/**
	 * Subject line.
	 *
	 * @param int   $stage  1-3.
	 * @param array $member Absent member.
	 * @param int   $missed Meetings missed in a row.
	 * @return string
	 */
	public static function subject( $stage, $member, $missed ) {
		if ( 3 === $stage ) {
			/* translators: 1: member name, 2: number of meetings. */
			return sprintf( __( '%1$s is now inactive (%2$d meetings missed)', 'tm-meeting-tools' ), $member['name'], $missed );
		}
		if ( 2 === $stage ) {
			/* translators: 1: member name, 2: number of meetings. */
			return sprintf( __( 'Time to check in with %1$s (%2$d meetings missed)', 'tm-meeting-tools' ), $member['name'], $missed );
		}
		/* translators: 1: member name, 2: number of meetings. */
		return sprintf( __( '%1$s has missed %2$d meetings in a row', 'tm-meeting-tools' ), $member['name'], $missed );
	}

	/**
	 * The member's facts, the same for every recipient (the mentor line is added per recipient in body()).
	 *
	 * @param array $member Absent member.
	 * @param int   $missed Meetings missed in a row.
	 * @return array<string,string> label => plain text.
	 */
	public static function facts( $member, $missed ) {
		$last = self::last_role( $member['tm_id'] );
		return array(
			__( 'Last meeting attended', 'tm-meeting-tools' )    => $member['last_attended_on'] ? TMMT_Mail_Html::date( $member['last_attended_on'] ) . ' ' . substr( $member['last_attended_on'], 0, 4 ) : __( 'not known', 'tm-meeting-tools' ),
			__( 'Last role or speech', 'tm-meeting-tools' )      => '' !== $last ? $last : __( 'none recorded', 'tm-meeting-tools' ),
		);
	}

	/**
	 * The member's latest role or speech up to today, e.g. 'Speech "My story" on Mon 3 Nov 2026'.
	 *
	 * @param string $tm_id Member.
	 * @return string '' when there is none.
	 */
	private static function last_role( $tm_id ) {
		global $wpdb;
		$items    = tmmt_table( 'agenda_items' );
		$meetings = tmmt_table( 'meetings' );
		$roles    = tmmt_table( 'role_types' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names only.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT r.name, r.category, i.speech_title, t.meeting_date FROM $items i JOIN $meetings t ON t.id = i.meeting_id JOIN $roles r ON r.id = i.role_type_id WHERE i.tm_id = %s AND t.meeting_date <= %s ORDER BY t.meeting_date DESC, i.position ASC LIMIT 1", $tm_id, current_time( 'Y-m-d' ) ), ARRAY_A );
		if ( ! $row ) {
			return '';
		}
		$when = TMMT_Mail_Html::date( $row['meeting_date'] ) . ' ' . substr( $row['meeting_date'], 0, 4 );
		if ( 'speech' === $row['category'] && '' !== $row['speech_title'] ) {
			/* translators: 1: speech title, 2: date. */
			return sprintf( __( 'Speech "%1$s" on %2$s', 'tm-meeting-tools' ), $row['speech_title'], $when );
		}
		/* translators: 1: role, 2: date. */
		return sprintf( __( '%1$s on %2$s', 'tm-meeting-tools' ), $row['name'], $when );
	}

	/**
	 * The whole e-mail for one recipient.
	 *
	 * @param int      $stage     1-3.
	 * @param array    $recipient Recipient (member).
	 * @param string[] $as        Why they get it: recipient keys (mentor, President, VPM, VPE).
	 * @param array    $member    Absent member.
	 * @param int      $missed    Meetings missed in a row.
	 * @param array    $facts     facts().
	 * @return string HTML.
	 */
	public static function body( $stage, $recipient, $as, $member, $missed, $facts ) {
		$name  = $member['name'];
		$first = TMMT_Mail_Html::first_name( $name );
		// The mentor knows they are the mentor; everyone else (the board) is told who it is.
		if ( ! in_array( 'mentor', $as, true ) ) {
			$facts[ __( 'Mentor', 'tm-meeting-tools' ) ] = '' !== $member['mentor_name'] ? $member['mentor_name'] : __( 'no mentor yet', 'tm-meeting-tools' );
		}
		$items = array();
		foreach ( $facts as $label => $text ) {
			$items[] = '<strong>' . esc_html( $label ) . ':</strong> ' . esc_html( $text );
		}
		$html  = TMMT_Mail_Html::hello( $recipient['name'] );
		$html .= TMMT_Mail_Html::p( self::intro( $stage, $name, $missed ) );
		$html .= TMMT_Mail_Html::ul( $items );
		$html .= TMMT_Mail_Html::h( __( 'What you can do', 'tm-meeting-tools' ) );
		$html .= TMMT_Mail_Html::ul( array_map( 'esc_html', self::steps( $stage, $first ) ) );
		if ( 3 === $stage ) {
			/* translators: %s: first name. */
			$html .= TMMT_Mail_Html::p( sprintf( __( 'If you agree, also set %s inactive in easy-Speak. This site does not change easy-Speak for you.', 'tm-meeting-tools' ), $first ) );
		}
		/* translators: %s: first name. */
		$html .= TMMT_Mail_Html::button( admin_url( 'admin.php?page=tmmt-members#tmmt-member-' . (int) $member['id'] ), sprintf( __( 'Open %s in the members list', 'tm-meeting-tools' ), $first ) );
		return TMMT_Mail_Html::doc( $html );
	}

	/**
	 * First paragraph.
	 *
	 * @param int    $stage  1-3.
	 * @param string $name   Member name.
	 * @param int    $missed Meetings missed in a row.
	 * @return string
	 */
	private static function intro( $stage, $name, $missed ) {
		if ( 3 === $stage ) {
			/* translators: 1: member name, 2: number of meetings. */
			return sprintf( __( '%1$s has missed %2$d meetings in a row and is now marked inactive on the club website. Please help them leave on good terms, so the door stays open.', 'tm-meeting-tools' ), $name, $missed );
		}
		if ( 2 === $stage ) {
			/* translators: 1: member name, 2: number of meetings. */
			return sprintf( __( '%1$s has now missed %2$d meetings in a row. This is a good moment for a real conversation about how things are going.', 'tm-meeting-tools' ), $name, $missed );
		}
		/* translators: 1: member name, 2: number of meetings. */
		return sprintf( __( '%1$s has missed the last %2$d meetings. A personal word now often brings people back.', 'tm-meeting-tools' ), $name, $missed );
	}

	/**
	 * What to do, in plain words.
	 *
	 * @param int    $stage 1-3.
	 * @param string $first Member's first name.
	 * @return string[]
	 */
	private static function steps( $stage, $first ) {
		if ( 1 === $stage ) {
			return array(
				/* translators: %s: first name. */
				sprintf( __( 'Reach out to %s personally, by phone or a direct message, not in the group chat.', 'tm-meeting-tools' ), $first ),
				__( 'Say you missed them and ask how they are doing.', 'tm-meeting-tools' ),
				__( 'Invite them to the next meeting and offer an easy way back, for example a small role such as Timekeeper.', 'tm-meeting-tools' ),
			);
		}
		$conversation = __( 'Understand the reasons: ask what is going on and listen to what they need.', 'tm-meeting-tools' );
		if ( 2 === $stage ) {
			return array(
				/* translators: %s: first name. */
				sprintf( __( 'Have the conversation now, in person or on the phone with %s.', 'tm-meeting-tools' ), $first ),
				$conversation,
				__( 'Talk through the options: a break, coming less often, a different club, or staying involved as a supporter.', 'tm-meeting-tools' ),
				__( 'If they want a break, set a pause date in their Edit dialog in the members list. The reminders stop until then.', 'tm-meeting-tools' ),
			);
		}
		return array(
			__( 'Have a final conversation, if nobody has yet: understand their reasons for leaving and listen to their needs.', 'tm-meeting-tools' ),
			__( 'Show appreciation: thank them personally and mention what they contributed and achieved.', 'tm-meeting-tools' ),
			__( 'Stay in touch: with their consent, keep them in the loop and invite them to Toastmasters events such as contests, trainings and anniversaries. Whether they agreed is recorded in easy-Speak.', 'tm-meeting-tools' ),
			__( 'Keep the door open: tell them they are welcome to re-join, or to stay involved as a guest, mentor or event supporter.', 'tm-meeting-tools' ),
		);
	}
}
