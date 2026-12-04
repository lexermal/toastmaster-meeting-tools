<?php
/**
 * The recommendations inside the goal card: what to do (sign up for the next speech or role) and what to
 * improve, each with the club's resource link.
 *
 * The check button signs up right away (take_role flag only): the same request as "Yes, I'll take it"
 * in the recap e-mail, which the club manager books in easy-Speak. Without the flag, or when booking
 * failed, there is a link to the meeting there instead.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Recommendations of the goal card.
 */
class TMMT_Progress_Next {

	/**
	 * Heading and the two lists.
	 *
	 * @param array $viewer    Member viewing.
	 * @param array $s         Summary of the member shown.
	 * @param bool  $as_mentor Mentor view (nothing to sign up for).
	 * @param bool  $shared    Whether this viewer may see feedback.
	 * @return string
	 */
	public static function render( $viewer, $s, $as_mentor, $shared ) {
		$next  = $s['recommendation']['next'];
		$items = self::action( $viewer, $next, $as_mentor );
		// Tips come from ratings, filler counts and timing: a mentor needs the mentee's consent.
		foreach ( $shared ? $s['recommendation']['tips'] : array() as $tip ) {
			$items .= self::improve( $tip );
		}
		$title = 'speech' === $next['type'] ? __( 'Time for a speech', 'tm-meeting-tools' ) : __( 'Recommendations', 'tm-meeting-tools' );
		return '<h4 class="tmmt-h4">' . esc_html( $title ) . '</h4><ul class="tmmt-todo">' . $items . '</ul>';
	}

	/**
	 * Whether the recommended slot can be booked from the page (the same actions as in the e-mail).
	 *
	 * @param string $tm_id Member.
	 * @param array  $next  Next step.
	 * @return bool
	 */
	public static function bookable( $tm_id, $next ) {
		return ! empty( $next['slot']['es_role_item_id'] ) && in_array( $next['action'], TMMT_Recap_Next::BOOKABLE, true ) && tmmt_member_has_flag( $tm_id, 'take_role' );
	}

	/**
	 * Right of the action: the check button, or where an earlier sign-up stands.
	 *
	 * @param array  $viewer Member.
	 * @param array  $next   Next step.
	 * @param string $what   "Speech on 11 Jan", the button's spoken name.
	 * @return array{0:string,1:string} the control on the action's line, a link for the line below.
	 */
	private static function sign_up( $viewer, $next, $what ) {
		$url  = ! empty( $next['slot']['es_meeting_id'] ) ? TMMT_Take_Role::easy_speak_url( $next['slot']['es_meeting_id'] ) : '';
		$link = $url ? '<p><a class="tmmt-link" href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Sign up on easy-Speak', 'tm-meeting-tools' ) . '</a></p>' : '';
		if ( ! self::bookable( $viewer['tm_id'], $next ) ) {
			return array( '', $link );
		}
		$state = TMMT_Take_Role::requested( $viewer['tm_id'], $next['slot'] );
		$texts = array(
			'pending'  => __( 'Signing you up…', 'tm-meeting-tools' ),
			'assigned' => __( 'Signed up ✓', 'tm-meeting-tools' ),
			'mine'     => __( 'Signed up ✓', 'tm-meeting-tools' ),
			'taken'    => __( 'Taken meanwhile', 'tm-meeting-tools' ),
			'failed'   => __( 'That didn\'t work', 'tm-meeting-tools' ),
		);
		if ( isset( $texts[ $state ] ) ) {
			return array( '<span class="tmmt-take tmmt-muted" role="status">' . esc_html( $texts[ $state ] ) . '</span>', 'failed' === $state ? $link : '' );
		}
		/* translators: %s: e.g. "Speech on 11 Jan". */
		$label = sprintf( __( 'Sign me up: %s', 'tm-meeting-tools' ), $what );
		$check = '<svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg>';
		$form  = TMMT_Progress_Forms::open( 'take', $viewer, array(), 'tmmt-take' ) . '<button type="submit" class="tmmt-take-btn" aria-label="' . esc_attr( $label ) . '" title="' . esc_attr( $label ) . '">' . $check . '</button></form>';
		return array( $form, '' );
	}

	/**
	 * The thing to do next.
	 *
	 * @param array $viewer    Member viewing.
	 * @param array $next      Next step.
	 * @param bool  $as_mentor Mentor view.
	 * @return string
	 */
	private static function action( $viewer, $next, $as_mentor ) {
		$resource = ! empty( $next['resource'] ) ? TMMT_Progress_View::resource( $next['resource'] ) : '';
		$slot     = in_array( $next['action'], array( 'speech_slot', 'role_slot', 'evaluator_role' ), true ) && ! empty( $next['slot']['date'] );
		if ( ! $slot ) {
			// Nothing to sign up for (education slot, outside the meeting, rest): say it in words.
			return '<li><strong>' . esc_html( TMMT_Recommend_Text::next_step( $next ) ) . '</strong>' . $resource . '</li>';
		}
		$what = 'speech_slot' === $next['action'] ? __( 'Speech', 'tm-meeting-tools' ) : TMMT_Role_Ladder::label( $next['role'] );
		/* translators: 1: Speech or a role, 2: date. */
		$what = sprintf( __( '%1$s on %2$s', 'tm-meeting-tools' ), $what, TMMT_Recommend_Text::date( $next['slot']['date'] ) );
		list( $control, $below ) = $as_mentor ? array( '', '' ) : self::sign_up( $viewer, $next, $what );
		$out = '<li><div class="tmmt-todo-line"><strong>' . esc_html( $what ) . '</strong>' . $control . '</div>';
		if ( ! empty( $next['project'] ) ) {
			$out .= '<p class="tmmt-muted">' . esc_html( TMMT_Recommend_Text::project( $next['project'] ) ) . '</p>';
		}
		return $out . $below . $resource . '</li>';
	}

	/**
	 * One thing to improve; the words themselves link to the club's resource.
	 *
	 * @param array $tip Tip from TMMT_Recommend_Tips.
	 * @return string
	 */
	private static function improve( $tip ) {
		$text = 'lowest_rating' === $tip['reason'] && $tip['criterion']
			/* translators: %s: criterion, e.g. "clarity". */
			? sprintf( __( 'Improve %s', 'tm-meeting-tools' ), strtolower( TMMT_Ratings::criteria()[ $tip['criterion'] ] ) )
			: TMMT_Recommend_Text::tip( $tip );
		$html = esc_html( $text );
		if ( $tip['resource'] ) {
			$html = '<a class="tmmt-link" href="' . esc_url( $tip['resource']['link'] ) . '">' . $html . '</a>';
		}
		return '<li><strong>' . $html . '</strong></li>';
	}
}
