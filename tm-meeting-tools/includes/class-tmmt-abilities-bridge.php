<?php
/**
 * Abilities for the club manager (the bridge to easy-Speak): push meetings and board roles, fetch queued
 * work (tick), and report what it did with queued e-mails and requests. Admin only (an application password).
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Bridge abilities.
 */
class TMMT_Abilities_Bridge {

	/**
	 * Registers the bridge abilities.
	 */
	public static function register() {
		$s     = 'TMMT_Schemas';
		$admin = array( 'TMMT_Auth', 'can_manage' );
		$any   = array( 'type' => 'object' );

		$item = array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => array(
				'role_type_id'    => $s::int( 'Agenda point (see list-role-types). Either this or role.', 1 ),
				'role'            => $s::str( 'Agenda point by name, e.g. "Speaker" (when role_type_id is not given).' ),
				'slot'            => $s::int( 'easy-Speak slot number of the role (1st, 2nd ...).' ),
				'es_role_item_id' => $s::str( 'easy-Speak role item ID (roleItemId).', 30 ),
				'tm_id'           => $s::str( 'Holder\'s easy-Speak user ID, empty for an open slot.', 30 ),
				'person_name'     => $s::str( 'Holder\'s name as shown on the agenda, empty for an open slot.' ),
				'speech_title'    => $s::str( 'Speech title (only fills an empty one).' ),
				'speech_description' => $s::str( 'The speaker\'s introduction to the speech. Left out = not touched.', 1000 ),
				'path_name'       => $s::str( 'Pathways path of the speech.' ),
				'level'           => array( 'type' => array( 'integer', 'null' ), 'minimum' => 1, 'maximum' => 5, 'description' => 'Pathways level of the project.' ),
				'project'         => $s::str( 'Pathways project of the speech.' ),
				'green_sec'       => $s::int( 'easy-Speak minimum time of this speech. With red_sec it sets the timing of the slot.' ),
				'red_sec'         => $s::int( 'easy-Speak maximum time of this speech.' ),
			),
		);
		$attendance = array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => array(
				'tm_id'    => $s::str( 'easy-Speak user ID.', 30 ),
				'answer'   => $s::enum( 'What they answered on easy-Speak.', TMMT_Sync::ANSWERS ),
				'attended' => array( 'type' => 'boolean', 'description' => 'They were there.' ),
			),
			'required'             => array( 'tm_id' ),
		);
		$meeting = array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => array(
				'es_meeting_id' => $s::str( 'easy-Speak meeting ID; the meeting is matched by it.', 30 ),
				'date'          => $s::str( 'YYYY-MM-DD (needed when the meeting is new).', 10 ),
				'time'          => $s::str( 'Start time HH:MM.', 5 ),
				'theme'         => $s::str( 'Theme; empty keeps the one in WordPress.' ),
				'description'   => $s::str( 'Meeting text as plain text (line breaks kept); empty keeps the one in WordPress.', TMMT_Meetings::DESCRIPTION_MAX ),
				'venue'         => $s::str( 'Room of the meeting. Left out = not touched.' ),
				'open_speech_slots' => $s::int( 'Speech slots nobody has taken yet. Left out = not touched.' ),
				'source'        => $s::enum( 'live (default) or imported (an old speech outside the synced window, only its speech items).', array( 'live', 'imported' ) ),
				'hash'          => $s::str( 'Hash of everything sent for this meeting. Same hash as last time: nothing is written.', 64 ),
				'items'         => $s::arr( $item ),
				'section_starts' => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'description'          => 'easy-Speak\'s planned start "HH:MM" of each part of the meeting. Left out = not touched.',
					'properties'           => array_fill_keys( TMMT_Meetings::SECTIONS, $s::str( 'HH:MM', 5 ) ),
				),
				'attendance'    => array_merge( $s::arr( $attendance ), array( 'description' => 'Replaces the meeting\'s attendance. Leave out to keep it.' ) ),
				'attendance_final' => array( 'type' => 'boolean', 'description' => 'Officers closed the meeting in easy-Speak, so attendance shows who really came. Until then (or until the meeting is 7 days old) it does not count as missed for anyone. Leave out to keep it.' ),
			),
			'required'             => array( 'es_meeting_id' ),
		);

		TMMT_Abilities::add(
			'sync-meetings',
			__( 'Sync meetings', 'tm-meeting-tools' ),
			__( 'Adds or updates meetings from easy-Speak with their role slots (filled or open) and attendance. Matched by es_meeting_id (a live meeting without one on the same date is linked); slots by es_role_item_id and slot, else the next free agenda item of that agenda point, else a new one. Safe to repeat; with an unchanged hash nothing is written.', 'tm-meeting-tools' ),
			$s::input( array( 'meetings' => $s::arr( $meeting ) ), array( 'meetings' ) ),
			$s::obj(
				array(
					'meetings' => $s::arr(
						$s::obj(
							array(
								'es_meeting_id' => array( 'type' => 'string' ),
								'meeting_id'    => array( 'type' => array( 'integer', 'null' ) ),
								'status'        => $s::enum( 'What happened.', array( 'created', 'updated', 'unchanged', 'error' ) ),
								'warnings'      => $s::arr( array( 'type' => 'string' ) ),
								'error'         => array( 'type' => 'string' ),
							)
						)
					),
				)
			),
			static function ( $input ) {
				return array( 'meetings' => TMMT_Sync::meetings( $input['meetings'] ) );
			},
			$admin
		);

		TMMT_Abilities::add(
			'tick',
			__( 'Tick', 'tm-meeting-tools' ),
			__( 'Hands out queued e-mails and open requests for the club manager to do (easy-Speak has no mail API, so the club manager sends them), after queueing what is due within minutes (recaps, first-time role, goal and mentor e-mails). Daily work such as status changes and offboarding reminders runs in the plugin\'s own daily cron job. Handed-out work is hidden from the next ticks for 10 minutes; report each result with report-email / report-request.', 'tm-meeting-tools' ),
			$s::input(
				array(
					'limit'          => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'description' => 'Max e-mails to hand out (default 10).' ),
					'requests_limit' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'description' => 'Max requests to hand out (default 10).' ),
				)
			),
			$s::obj(
				array(
					'emails'   => $s::arr(
						$s::obj(
							array(
								'id'      => array( 'type' => 'integer' ),
								'tm_id'   => $s::str( 'Recipient\'s easy-Speak user ID.', 0 ),
								'name'    => array( 'type' => 'string' ),
								'type'    => array( 'type' => 'string' ),
								'subject' => array( 'type' => 'string' ),
								'body'    => $s::str( 'HTML body.', 0 ),
								'tries'   => array( 'type' => 'integer' ),
							)
						)
					),
					'requests' => $s::arr(
						$s::obj(
							array(
								'id'         => array( 'type' => 'integer' ),
								'type'       => $s::enum( 'Request type.', TMMT_Requests::TYPES ),
								'tm_id'      => array( 'type' => 'string' ),
								'payload'    => $any,
								'status'     => array( 'type' => 'string' ),
								'result'     => array( 'type' => array( 'object', 'null' ) ),
								'created_at' => array( 'type' => 'string' ),
							)
						)
					),
					'queued'   => array( 'type' => 'integer', 'description' => 'E-mails still waiting, including the ones handed out now.' ),
					'settings' => $s::obj(
						array(
							'sync_upcoming_meetings' => array( 'type' => 'integer' ),
							'backfill_months'        => array( 'type' => 'integer' ),
						)
					),
				)
			),
			static function ( $input ) {
				$input = (array) $input;
				/**
				 * Work out and queue what is due within minutes (recaps, first-time role, goal and mentor
				 * e-mails). Runs on every tick, before the queue is handed out.
				 */
				do_action( 'tmmt_tick' );
				return array(
					'emails'   => TMMT_Email_Queue::lease( isset( $input['limit'] ) ? (int) $input['limit'] : 10 ),
					'requests' => TMMT_Requests::lease( isset( $input['requests_limit'] ) ? (int) $input['requests_limit'] : 10 ),
					'queued'   => TMMT_Email_Queue::queued_count(),
					'settings' => array(
						'sync_upcoming_meetings' => TMMT_Email_Settings::sync_upcoming_meetings(),
						'backfill_months'        => TMMT_Email_Settings::backfill_months(),
					),
				);
			},
			$admin
		);

		TMMT_Abilities::add(
			'set-board-roles',
			__( 'Set board roles', 'tm-meeting-tools' ),
			__( 'Replaces every member\'s club offices with easy-Speak\'s member list: members not listed, or with an empty list, hold none afterwards. Office names are normalised (President, VPE, VPM, VPPR, Secretary, Treasurer, SAA); unknown names are kept as sent and easy-Speak\'s "Member" placeholder is dropped. Safe to repeat.', 'tm-meeting-tools' ),
			$s::input(
				array(
					'members' => $s::arr(
						array(
							'type'                 => 'object',
							'additionalProperties' => false,
							'properties'           => array(
								'tm_id'      => $s::str( 'Member\'s easy-Speak user ID.', 30 ),
								'club_roles' => $s::arr( $s::str( 'Office as easy-Speak shows it, e.g. "President" or "VP Education".', 60 ) ),
							),
							'required'             => array( 'tm_id', 'club_roles' ),
						)
					),
				),
				array( 'members' )
			),
			$s::obj( array( 'updated' => array( 'type' => 'integer', 'description' => 'Members that now hold at least one office.' ) ) ),
			static function ( $input ) {
				return array( 'updated' => TMMT_Board_Roles::set( $input['members'] ) );
			},
			$admin
		);

		TMMT_Abilities::add(
			'set-speech-queue',
			__( 'Set speech requests', 'tm-meeting-tools' ),
			__( 'Replaces the list of speeches members requested in easy-Speak that wait for a meeting. With the switch "Schedule speech requests" on, the plugin books them into the next meeting with room through take-role requests.', 'tm-meeting-tools' ),
			$s::input(
				array(
					'speeches' => $s::arr(
						array(
							'type'                 => 'object',
							'additionalProperties' => false,
							'properties'           => array(
								'speech_id'    => $s::str( 'easy-Speak speech ID.', 30 ),
								'tm_id'        => $s::str( 'Speaker\'s easy-Speak user ID.', 30 ),
								'title'        => $s::str( 'Speech title.' ),
								'project'      => $s::str( 'Project.' ),
								'path'         => $s::str( 'Path or manual.' ),
								'requested_on' => $s::str( 'YYYY-MM-DD.', 10 ),
								'preferences'  => $s::arr( $s::str( 'Preferred meeting date, YYYY-MM-DD.', 10 ) ),
							),
							'required'             => array( 'speech_id', 'tm_id' ),
						)
					),
				),
				array( 'speeches' )
			),
			$s::obj( array( 'stored' => array( 'type' => 'integer' ) ) ),
			static function ( $input ) {
				return array( 'stored' => TMMT_Speeches::set_queue( $input['speeches'] ) );
			},
			$admin
		);

		TMMT_Abilities::add(
			'report-email',
			__( 'Report e-mail result', 'tm-meeting-tools' ),
			__( 'Marks a queued e-mail as sent or failed. failed with retry puts it back in the queue (given up after 5 tries). Every result is written to the e-mail log.', 'tm-meeting-tools' ),
			$s::input(
				array(
					'id'     => $s::int( 'Queue ID from tick.', 1 ),
					'status' => $s::enum( 'sent or failed.', array( 'sent', 'failed' ) ),
					'error'  => $s::str( 'What went wrong (failed).', 2000 ),
					'retry'  => array( 'type' => 'boolean', 'description' => 'Try again on a later tick (e.g. easy-Speak said wait).' ),
				),
				array( 'id', 'status' )
			),
			$s::obj(
				array(
					'id'     => array( 'type' => 'integer' ),
					'status' => $s::enum( 'Queue status now.', array( 'queued', 'sent', 'failed' ) ),
					'tries'  => array( 'type' => 'integer' ),
				)
			),
			static function ( $input ) {
				return TMMT_Email_Queue::report( (int) $input['id'], $input['status'], isset( $input['error'] ) ? $input['error'] : '', ! empty( $input['retry'] ) );
			},
			$admin
		);

		TMMT_Abilities::add(
			'report-request',
			__( 'Report request result', 'tm-meeting-tools' ),
			__( 'Stores the result of a forgot-link or take-role request; the page that asked shows it.', 'tm-meeting-tools' ),
			$s::input(
				array(
					'id'     => $s::int( 'Request ID from tick.', 1 ),
					'status' => $s::enum( 'done or failed.', array( 'done', 'failed' ) ),
					'result' => array_merge( $any, array( 'description' => 'E.g. {"status": "assigned"|"taken"|"failed", "holder": "...", "error": "..."} for take-role.' ) ),
				),
				array( 'id', 'status' )
			),
			$s::obj(
				array(
					'id'     => array( 'type' => 'integer' ),
					'type'   => array( 'type' => 'string' ),
					'status' => array( 'type' => 'string' ),
					'result' => array( 'type' => array( 'object', 'null' ) ),
				)
			),
			static function ( $input ) {
				return TMMT_Requests::report( (int) $input['id'], $input['status'], isset( $input['result'] ) ? (array) $input['result'] : array() );
			},
			$admin
		);
	}
}
