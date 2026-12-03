<?php
/**
 * Forms of the progress page: forgot link (no valid link), the goal form (also used by the mentor for a
 * mentee and by the survey), busy periods and settings. The survey itself: TMMT_Progress_Survey.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Progress page forms.
 */
class TMMT_Progress_Forms {

	/**
	 * Opening tag of a form with the action and the member's token.
	 *
	 * @param string $action Action.
	 * @param array  $viewer Member viewing.
	 * @param array  $extra  Hidden fields.
	 * @param string $class  Form class.
	 * @return string
	 */
	public static function open( $action, $viewer, $extra = array(), $class = 'tmmt-form' ) {
		// The current address minus the message: it carries the personal code, tab and path back after the post.
		$out = '<form method="post" class="' . esc_attr( $class ) . '" action="' . esc_url( remove_query_arg( array( 'tmmt_msg' ) ) ) . '"><input type="hidden" name="tmmt_action" value="' . esc_attr( $action ) . '">';
		if ( $viewer ) {
			$out .= '<input type="hidden" name="token" value="' . esc_attr( TMMT_Progress_Page::token( $viewer ) ) . '">';
		}
		foreach ( $extra as $k => $v ) {
			$out .= '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '">';
		}
		return $out;
	}

	/**
	 * A labelled field.
	 *
	 * @param string $id    Field ID.
	 * @param string $label Label.
	 * @param string $input Input HTML.
	 * @param string $class Extra class.
	 * @return string
	 */
	public static function field( $id, $label, $input, $class = '' ) {
		return '<p class="tmmt-field ' . esc_attr( $class ) . '"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>' . $input . '</p>';
	}

	/**
	 * A select.
	 *
	 * @param string $id       ID.
	 * @param string $name     Name.
	 * @param array  $options  Value => label.
	 * @param string $selected Selected value.
	 * @return string
	 */
	public static function select( $id, $name, $options, $selected ) {
		$out = '<select class="tmmt-input" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '">';
		foreach ( $options as $value => $label ) {
			$out .= '<option value="' . esc_attr( $value ) . '"' . selected( (string) $selected, (string) $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		return $out . '</select>';
	}

	/**
	 * Without a working link: what happened + the forgot-link form (when switched on).
	 *
	 * @param WP_Error|null $error     Why the link failed.
	 * @param bool          $requested The forgot form was just sent.
	 * @return string
	 */
	public static function no_link( $error, $requested ) {
		$out = '<h2 class="tmmt-h">' . esc_html__( 'Your progress page', 'tm-meeting-tools' ) . '</h2>';
		if ( $requested ) {
			// Same text whether the username exists or not, so nobody can test usernames here.
			return $out . '<p class="tmmt-notice" role="status">' . esc_html__( 'Thanks! If this username belongs to a member, you\'ll get an e-mail with your link within a few minutes.', 'tm-meeting-tools' ) . '</p>';
		}
		$out .= '<p class="tmmt-muted">' . esc_html( $error ? $error->get_error_message() : __( 'Open this page with the personal link from your e-mail.', 'tm-meeting-tools' ) ) . '</p>';
		if ( ! TMMT_Personal_Link::forgot_enabled() || ( $error && 'tmmt_rate_limited' === $error->get_error_code() ) ) {
			return $out;
		}
		$out .= self::open( 'forgot', null ) . '<h3 class="tmmt-h3">' . esc_html__( 'Get your link again', 'tm-meeting-tools' ) . '</h3>';
		$out .= self::field( 'tmmt-username', __( 'Your easy-Speak username', 'tm-meeting-tools' ), '<input class="tmmt-input" id="tmmt-username" name="username" autocomplete="username" required maxlength="100">' );
		$out .= '<p class="tmmt-muted">' . esc_html__( 'We send the link to the e-mail address you have on easy-Speak.', 'tm-meeting-tools' ) . '</p>';
		return $out . '<button type="submit" class="tmmt-btn tmmt-btn--primary">' . esc_html__( 'Send me my link', 'tm-meeting-tools' ) . '</button></form>';
	}

	/**
	 * Goal fields (type, target, deadline, notes), pre-filled. The deadline can't be earlier than the goal
	 * allows (TMMT_Goals::earliest_deadlines()): the date field's min and the note below it follow the
	 * chosen goal (progress.js, from data-earliest); the server checks it again on save.
	 *
	 * @param string     $prefix   ID prefix.
	 * @param array|null $goal     Current goal.
	 * @param array      $earliest TMMT_Goals::earliest_deadlines() for the member and path.
	 * @return string
	 */
	public static function goal_fields( $prefix, $goal, $earliest ) {
		$goal  = $goal ? $goal : array(
			'goal_type' => 'complete_level',
			'target'    => '1',
			'deadline'  => '',
			'notes'     => '',
		);
		$type  = $goal['goal_type'];
		$roles = TMMT_Role_Ladder::labels();
		unset( $roles['speaker'], $roles['table_topic'] );
		$levels = array();
		for ( $i = 1; $i <= 5; $i++ ) {
			/* translators: %d: level. */
			$levels[ $i ] = sprintf( __( 'Level %d', 'tm-meeting-tools' ), $i );
		}
		$min      = TMMT_Goals::earliest_deadline( $type, $goal['target'], $earliest );
		$deadline = '' !== (string) $goal['deadline'] ? $goal['deadline'] : max( $min, wp_date( 'Y-m-d', strtotime( '+3 months' ) ) );
		$note     = in_array( $type, array( 'event', 'contest' ), true ) ? '' : sprintf(
			/* translators: %s: date. */
			'first_role' === $type ? __( 'The earliest date to reach this goal is %s, the next meeting where this role is free (or in 2 weeks).', 'tm-meeting-tools' ) : __( 'The earliest date to reach this goal is %s, because meetings happen every 2 weeks.', 'tm-meeting-tools' ),
			TMMT_Recommend_Text::date( $min ) . ' ' . wp_date( 'Y', strtotime( $min . ' 12:00' ) )
		);
		// progress.js sets data-goal-type, which hides the other target fields; without JS all show.
		$out  = '<div class="tmmt-goal-fields" data-earliest="' . esc_attr( wp_json_encode( $earliest ) ) . '">';
		$out .= self::field( $prefix . '-type', __( 'Goal for this path', 'tm-meeting-tools' ), self::select( $prefix . '-type', 'goal_type', TMMT_Goals::type_labels(), $type ) );
		$out .= self::field( $prefix . '-level', __( 'Which level?', 'tm-meeting-tools' ), self::select( $prefix . '-level', 'target_level', $levels, 'complete_level' === $type ? $goal['target'] : '1' ), 'tmmt-for-complete_level' );
		$out .= self::field( $prefix . '-count', __( 'How many speeches?', 'tm-meeting-tools' ), '<input class="tmmt-input" type="number" min="1" max="50" id="' . esc_attr( $prefix ) . '-count" name="target_count" value="' . esc_attr( 'speeches' === $type ? $goal['target'] : '3' ) . '">', 'tmmt-for-speeches' );
		$out .= self::field( $prefix . '-role', __( 'Which role?', 'tm-meeting-tools' ), self::select( $prefix . '-role', 'target_role', $roles, 'first_role' === $type ? $goal['target'] : 'toastmaster' ), 'tmmt-for-first_role' );
		$out .= self::field( $prefix . '-text', __( 'Which event or contest?', 'tm-meeting-tools' ), '<input class="tmmt-input" id="' . esc_attr( $prefix ) . '-text" name="target_text" maxlength="190" value="' . esc_attr( in_array( $type, array( 'event', 'contest' ), true ) ? $goal['target'] : '' ) . '" placeholder="' . esc_attr__( 'e.g. job interview, wedding speech', 'tm-meeting-tools' ) . '">', 'tmmt-for-event tmmt-for-contest' );
		$date = '<input class="tmmt-input" type="date" required id="' . esc_attr( $prefix ) . '-deadline" name="deadline" min="' . esc_attr( $min ) . '" value="' . esc_attr( (string) $deadline ) . '" aria-describedby="' . esc_attr( $prefix ) . '-earliest">';
		$date .= '<span class="tmmt-muted tmmt-earliest" id="' . esc_attr( $prefix ) . '-earliest" aria-live="polite">' . esc_html( $note ) . '</span>';
		$out .= self::field( $prefix . '-deadline', __( 'By when?', 'tm-meeting-tools' ), $date );
		$out .= self::field( $prefix . '-notes', __( 'Notes for your mentor (the real goal behind it)', 'tm-meeting-tools' ), '<textarea class="tmmt-input" rows="3" id="' . esc_attr( $prefix ) . '-notes" name="notes" maxlength="2000">' . esc_textarea( $goal['notes'] ) . '</textarea>' );
		return $out . '</div>';
	}

	/**
	 * "Change goal" (folded away until opened).
	 *
	 * @param array      $viewer  Member viewing.
	 * @param string     $path_id Path.
	 * @param array|null $goal    Current goal.
	 * @param string     $mentee  Mentee's tm_id when a mentor changes it.
	 * @return string
	 */
	public static function goal( $viewer, $path_id, $goal, $mentee = '' ) {
		$prefix = 'tmmt-goal-' . ( $mentee ? $mentee : 'me' );
		$extra  = array( 'path' => $path_id ) + ( $mentee ? array( 'mentee' => $mentee ) : array() );
		$out    = '<details class="tmmt-fold"><summary class="tmmt-btn">' . esc_html( $goal ? __( 'Change goal', 'tm-meeting-tools' ) : __( 'Set a goal', 'tm-meeting-tools' ) ) . '</summary>';
		$out   .= self::open( 'goal', $viewer, $extra ) . self::goal_fields( $prefix, $goal, TMMT_Progress_Page::earliest( $mentee ? $mentee : $viewer['tm_id'], $path_id ) );
		return $out . '<button type="submit" class="tmmt-btn tmmt-btn--primary">' . esc_html__( 'Save goal', 'tm-meeting-tools' ) . '</button></form></details>';
	}

	/**
	 * One busy period as text.
	 *
	 * @param array $b from, to, note.
	 * @return string
	 */
	private static function busy_text( $b ) {
		return TMMT_Recommend_Text::date( $b['from'] ) . ' to ' . TMMT_Recommend_Text::date( $b['to'] ) . ( '' !== $b['note'] ? ': ' . $b['note'] : '' );
	}

	/**
	 * A mentee's busy periods, read-only: a mentor may only change the goal.
	 *
	 * @param string $tm_id Mentee.
	 * @return string
	 */
	public static function busy_list( $tm_id ) {
		$items = '';
		foreach ( TMMT_Survey::busy( $tm_id ) as $b ) {
			$items .= '<li class="tmmt-row"><span>' . esc_html( self::busy_text( $b ) ) . '</span></li>';
		}
		return $items ? '<ul class="tmmt-list">' . $items . '</ul>' : '<p class="tmmt-muted">' . esc_html__( 'No busy periods.', 'tm-meeting-tools' ) . '</p>';
	}

	/**
	 * Busy periods: list with Remove, and an Add form.
	 *
	 * @param array $viewer Member.
	 * @return string
	 */
	public static function busy( $viewer ) {
		$out  = '<ul class="tmmt-list">';
		$list = TMMT_Survey::busy( $viewer['tm_id'] );
		foreach ( $list as $b ) {
			$text = self::busy_text( $b );
			$out .= '<li class="tmmt-row"><span>' . esc_html( $text ) . '</span>' . self::open( 'busy_remove', $viewer, array( 'id' => $b['id'] ), 'tmmt-inline' ) . '<button type="submit" class="tmmt-btn tmmt-btn-small" aria-label="' . esc_attr( sprintf( /* translators: %s: period. */ __( 'Remove %s', 'tm-meeting-tools' ), $text ) ) . '">' . esc_html__( 'Remove', 'tm-meeting-tools' ) . '</button></form></li>';
		}
		$out .= '</ul>';
		if ( ! $list ) {
			$out = '<p class="tmmt-muted">' . esc_html__( 'No busy periods. Add one and we won\'t suggest roles then.', 'tm-meeting-tools' ) . '</p>';
		}
		$out .= '<details class="tmmt-fold"><summary class="tmmt-btn">' . esc_html__( 'Add a busy period', 'tm-meeting-tools' ) . '</summary>' . self::open( 'busy_add', $viewer ) . '<div class="tmmt-two">';
		$out .= self::field( 'tmmt-busy-from', __( 'From', 'tm-meeting-tools' ), '<input class="tmmt-input" type="date" id="tmmt-busy-from" name="from" required>' );
		$out .= self::field( 'tmmt-busy-to', __( 'To', 'tm-meeting-tools' ), '<input class="tmmt-input" type="date" id="tmmt-busy-to" name="to" required>' ) . '</div>';
		$out .= self::field( 'tmmt-busy-note', __( 'Note (optional)', 'tm-meeting-tools' ), '<input class="tmmt-input" id="tmmt-busy-note" name="note" maxlength="190" placeholder="' . esc_attr__( 'e.g. travelling', 'tm-meeting-tools' ) . '">' );
		return $out . '<button type="submit" class="tmmt-btn tmmt-btn--primary">' . esc_html__( 'Add', 'tm-meeting-tools' ) . '</button></form></details>';
	}

	/**
	 * Settings: feedback consent, recaps on/off; for mentors "e-mails about my mentees".
	 *
	 * @param array $viewer    Member.
	 * @param bool  $is_mentor Has mentees.
	 * @return string
	 */
	public static function settings( $viewer, $is_mentor ) {
		$box = static fn( $name, $on, $label ) => '<p class="tmmt-check"><label><input type="checkbox" name="' . esc_attr( $name ) . '" value="1"' . checked( $on, true, false ) . '> ' . esc_html( $label ) . '</label></p>';
		$out = self::open( 'settings', $viewer );
		$out .= $box( 'consent_feedback', $viewer['consent_feedback'], __( 'My mentor may see the feedback I get for my speeches', 'tm-meeting-tools' ) );
		$out .= $box( 'recaps_on', $viewer['recaps_on'], __( 'Send me meeting recaps', 'tm-meeting-tools' ) );
		if ( $is_mentor ) {
			$out .= $box( 'mentor_mails_on', $viewer['mentor_mails_on'], __( 'E-mails about my mentees', 'tm-meeting-tools' ) );
		}
		return $out . '<button type="submit" class="tmmt-btn tmmt-btn--primary">' . esc_html__( 'Save settings', 'tm-meeting-tools' ) . '</button></form>';
	}
}
