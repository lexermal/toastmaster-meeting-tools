<?php
/**
 * When the provider's monthly allowance is used up, the weekly announcement and role poll can't be
 * posted. The VP Education then gets everything by e-mail, to post in the group and follow up by hand.
 * Only reached while the WhatsApp feature is in use, since only then is anything queued for the group.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Hand-over to the VP Education.
 */
class TMMT_WA_Fallback {

	/**
	 * E-mails a meeting's messages and takes them off the send queue.
	 *
	 * @param int $meeting_id Meeting.
	 * @return bool False when nobody could be e-mailed; the messages then stay queued.
	 */
	public static function send( $meeting_id ) {
		global $wpdb;
		$table   = tmmt_table( 'wa_messages' );
		$meeting = TMMT_Meetings::get( $meeting_id, false );
		if ( ! $meeting ) {
			return false;
		}
		// What would have been posted, as the schedule wrote it.
		$theme = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE dedupe_key = %s", "theme:$meeting_id" ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$poll  = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE dedupe_key = %s", "roles-poll:$meeting_id" ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$date = TMMT_Recommend_Text::date( $meeting['date'] );
		/* translators: %s: meeting date. */
		$subject = sprintf( __( 'Please post the meeting of %s in WhatsApp yourself', 'tm-meeting-tools' ), $date );
		$told    = false;
		foreach ( TMMT_Board_Roles::holders( 'VPE' ) as $vpe ) {
			if ( '' === $vpe['tm_id'] ) {
				continue;
			}
			$key = "wa_fallback:$meeting_id:{$vpe['tm_id']}";
			if ( ! TMMT_Email_Queue::is_queued( $key ) ) {
				$id = TMMT_Email_Queue::enqueue( $vpe['tm_id'], 'wa_fallback', $subject, self::body( $vpe, $meeting, $date, $theme, $poll ), $key );
				if ( is_wp_error( $id ) ) {
					continue;
				}
			}
			$told = true;
		}
		if ( $told ) {
			// Never sent late by the bot, on top of what the VP Education posted.
			foreach ( array( $theme, $poll ) as $row ) {
				if ( $row && 'queued' === $row['status'] ) {
					$wpdb->update( $table, array( 'status' => 'handed', 'error' => __( 'Monthly limit used up: e-mailed to the VP Education to post by hand.', 'tm-meeting-tools' ) ), array( 'id' => $row['id'] ) );
				}
			}
		}
		return $told;
	}

	/**
	 * E-mails the VP Education about a vote from a WhatsApp user who is not matched to a member, once per
	 * person and meeting.
	 *
	 * @param string $voter      Voter id.
	 * @param string $role       Role they voted for.
	 * @param int    $meeting_id Meeting.
	 */
	public static function unmatched( $voter, $role, $meeting_id ) {
		$meeting = TMMT_Meetings::get( $meeting_id, false );
		if ( ! $meeting ) {
			return;
		}
		$aliases = TMMT_WA::aliases( $voter );
		$people  = TMMT_WA_Sync::people();
		$name    = '';
		$phone   = '';
		foreach ( $aliases as $id ) {
			$name  = $name ? $name : (string) ( $people[ $id ]['name'] ?? '' );
			$phone = $phone ? $phone : ( str_ends_with( $id, '@c.us' ) ? '+' . strstr( $id, '@', true ) : '' );
		}
		$unknown = __( 'not known', 'tm-meeting-tools' );
		$date    = TMMT_Recommend_Text::date( $meeting['date'] );
		/* translators: %s: meeting date. */
		$subject = sprintf( __( 'A WhatsApp vote for %s needs you: unknown member', 'tm-meeting-tools' ), $date );
		foreach ( TMMT_Board_Roles::holders( 'VPE' ) as $vpe ) {
			$key = "wa_unmatched:$meeting_id:" . md5( $voter ) . ":{$vpe['tm_id']}";
			if ( '' === $vpe['tm_id'] || TMMT_Email_Queue::is_queued( $key ) ) {
				continue;
			}
			$html  = TMMT_Mail_Html::hello( $vpe['name'] );
			$html .= TMMT_Mail_Html::p( __( 'Someone voted for a role in the WhatsApp group, but their WhatsApp account is not matched to an easy-Speak member, so nothing was booked.', 'tm-meeting-tools' ) );
			$html .= TMMT_Mail_Html::ul(
				array(
					'<strong>' . esc_html__( 'WhatsApp name:', 'tm-meeting-tools' ) . '</strong> ' . esc_html( $name ? $name : $unknown ),
					'<strong>' . esc_html__( 'Number:', 'tm-meeting-tools' ) . '</strong> ' . esc_html( $phone ? $phone : $unknown ),
					'<strong>' . esc_html__( 'Role:', 'tm-meeting-tools' ) . '</strong> ' . esc_html( $role ),
					'<strong>' . esc_html__( 'Meeting:', 'tm-meeting-tools' ) . '</strong> ' . esc_html( $date ),
				)
			);
			$html .= TMMT_Mail_Html::p( __( 'Please match them under Meeting Tools > Settings > WhatsApp. They are then booked automatically while the poll is open. After that, book the role in easy-Speak yourself.', 'tm-meeting-tools' ) );
			$html .= TMMT_Mail_Html::button( admin_url( 'admin.php?page=tmmt-settings&tab=whatsapp' ), __( 'Match the member', 'tm-meeting-tools' ) );
			TMMT_Email_Queue::enqueue( $vpe['tm_id'], 'wa_unmatched', $subject, TMMT_Mail_Html::doc( $html ), $key );
		}
	}

	/**
	 * The e-mail.
	 *
	 * @param array      $vpe     Recipient.
	 * @param array      $meeting Meeting.
	 * @param string     $date    Meeting date as text.
	 * @param array|null $theme   Announcement row.
	 * @param array|null $poll    Poll row, null when no role is open.
	 * @return string HTML.
	 */
	private static function body( $vpe, $meeting, $date, $theme, $poll ) {
		$unset = __( 'not set yet', 'tm-meeting-tools' );
		$html  = TMMT_Mail_Html::hello( $vpe['name'] );
		/* translators: %s: meeting date. */
		$html .= TMMT_Mail_Html::p( sprintf( __( 'The monthly limit of our WhatsApp service is used up, so the bot could not post for the meeting on %s. Please send the info to the WhatsApp group yourself and handle the responses yourself: nothing is booked automatically.', 'tm-meeting-tools' ), $date ) );
		$html .= TMMT_Mail_Html::ul(
			array(
				'<strong>' . esc_html__( 'Theme:', 'tm-meeting-tools' ) . '</strong> ' . esc_html( '' !== trim( $meeting['theme'] ) ? $meeting['theme'] : $unset ),
				'<strong>' . esc_html__( 'Description:', 'tm-meeting-tools' ) . '</strong> ' . nl2br( esc_html( '' !== trim( $meeting['description'] ) ? trim( $meeting['description'] ) : $unset ) ),
			)
		);

		if ( $theme && 'sent' === $theme['status'] ) {
			$html .= TMMT_Mail_Html::p( __( 'The announcement was already posted. Only the poll is missing.', 'tm-meeting-tools' ) );
		} elseif ( $theme ) {
			$html .= TMMT_Mail_Html::h( __( '1. Send this message', 'tm-meeting-tools' ) );
			$html .= TMMT_Mail_Html::p( $theme['body'] );
		}

		if ( $poll ) {
			$html .= TMMT_Mail_Html::h( __( 'Create this poll in the group', 'tm-meeting-tools' ) );
			$html .= TMMT_Mail_Html::p( __( 'Question:', 'tm-meeting-tools' ) . ' ' . $poll['body'] );
			$html .= TMMT_Mail_Html::ul( array_map( static fn( $o ) => esc_html( $o['label'] ), (array) json_decode( (string) $poll['poll'], true ) ) );
		} else {
			$html .= TMMT_Mail_Html::p( __( 'No role is open at the moment, so no poll is needed.', 'tm-meeting-tools' ) );
		}

		$html .= TMMT_Mail_Html::h( __( 'Then', 'tm-meeting-tools' ) );
		$html .= TMMT_Mail_Html::ul(
			array(
				esc_html__( 'Book each role in easy-Speak for the member who voted for it.', 'tm-meeting-tools' ),
				esc_html__( 'Tell anyone whose role was already taken.', 'tm-meeting-tools' ),
				esc_html__( 'A few hours before the meeting, ask the group again for the roles still open.', 'tm-meeting-tools' ),
			)
		);
		$html .= TMMT_Mail_Html::button( 'https://tmclub.eu/view_meeting.php?t=' . rawurlencode( (string) $meeting['es_meeting_id'] ), __( 'Open the meeting on easy-Speak', 'tm-meeting-tools' ) );
		return TMMT_Mail_Html::doc( $html );
	}
}
