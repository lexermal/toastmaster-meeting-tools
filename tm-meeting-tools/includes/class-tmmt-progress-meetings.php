<?php
/**
 * Meetings tab of the progress page: the meetings where the member held a role, gave a speech or answered
 * a Table Topic, newest first. Each one opens its own results: timing against the window, the evaluator's
 * and the audience's ratings side by side (never combined), the evaluator's tip, audience notes, filler
 * words, the General Evaluator's notes and the tips for that talk. A mentor sees feedback only with the
 * mentee's consent; timing is always shown.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Per-meeting results.
 */
class TMMT_Progress_Meetings {

	/**
	 * The tab: the list, or one meeting.
	 *
	 * @param array $viewer  Member viewing.
	 * @param array $member  Member shown.
	 * @param int   $meeting Meeting to open (0 = list).
	 * @param array $args    Link args of this view (tab, mentee).
	 * @return string
	 */
	public static function render( $viewer, $member, $meeting, $args ) {
		$shared = $viewer['tm_id'] === $member['tm_id'] || $member['consent_feedback'];
		$list   = self::meetings( $member['tm_id'] );
		if ( $meeting && isset( $list[ $meeting ] ) ) {
			return self::detail( $member, $list[ $meeting ], $shared, $args );
		}
		return self::upcoming( $member ) . self::listing( $list, $args );
	}

	/**
	 * Past meetings the member took part in, newest first.
	 *
	 * @param string $tm_id Member.
	 * @return array<int,array> meeting_id => meeting_id, date, source, what (labels).
	 */
	public static function meetings( $tm_id ) {
		$today = current_time( 'Y-m-d' );
		$out   = array();
		$add   = static function ( $id, $date, $source, $label ) use ( &$out ) {
			if ( ! isset( $out[ $id ] ) ) {
				$out[ $id ] = array(
					'meeting_id' => $id,
					'date'       => $date,
					'source'     => $source,
					'what'       => array(),
				);
			}
			if ( '' !== $label && ! in_array( $label, $out[ $id ]['what'], true ) ) {
				$out[ $id ]['what'][] = $label;
			}
		};
		foreach ( TMMT_Member_Data::items( $tm_id ) as $i ) {
			if ( $i['date'] > $today && ! $i['completed'] ) {
				continue;
			}
			$label = $i['role'] ? TMMT_Role_Ladder::label( $i['role'] ) : $i['role_name'];
			if ( '' !== $i['project'] || 'speaker' === $i['role'] ) {
				$label = __( 'Speech', 'tm-meeting-tools' );
			}
			$add( $i['meeting_id'], $i['date'], $i['source'], $label );
		}
		// Table Topics answers counted by name only have no agenda link to the member.
		foreach ( TMMT_Member_Data::talks( $tm_id ) as $t ) {
			$add( $t['meeting_id'], $t['date'], 'live', 'speech' === $t['kind'] ? __( 'Speech', 'tm-meeting-tools' ) : __( 'Table Topics', 'tm-meeting-tools' ) );
		}
		uasort( $out, static fn( $a, $b ) => strcmp( $b['date'], $a['date'] ) );
		return $out;
	}

	/**
	 * Roles coming up.
	 *
	 * @param array $member Member.
	 * @return string
	 */
	private static function upcoming( $member ) {
		$s = TMMT_Progress_View::summary( $member['tm_id'] );
		if ( ! $s['upcoming_roles'] ) {
			return '';
		}
		$items = '';
		foreach ( $s['upcoming_roles'] as $u ) {
			$items .= '<li class="tmmt-row"><span>' . esc_html( TMMT_Recommend_Text::date( $u['date'] ) ) . '</span><span>' . esc_html( $u['label'] ) . '</span></li>';
		}
		return TMMT_Progress_View::section( 'tmmt-upcoming-' . sanitize_key( $member['tm_id'] ), __( 'Coming up', 'tm-meeting-tools' ), '<ul class="tmmt-list">' . $items . '</ul>' );
	}

	/**
	 * The list of meetings, each a link to its results.
	 *
	 * @param array[] $list From meetings().
	 * @param array   $args Link args.
	 * @return string
	 */
	private static function listing( $list, $args ) {
		if ( ! $list ) {
			$body = '<p class="tmmt-muted">' . esc_html__( 'No meetings with a role or a speech yet.', 'tm-meeting-tools' ) . '</p>';
		} else {
			$body = '<p class="tmmt-muted">' . esc_html__( 'Pick a meeting to see your timing, ratings and feedback.', 'tm-meeting-tools' ) . '</p><ul class="tmmt-meetings">';
			foreach ( $list as $m ) {
				$body .= '<li><a href="' . esc_url( TMMT_Progress_Page::link( $args + array( 'meeting' => $m['meeting_id'] ) ) ) . '"><span class="tmmt-meeting-date">' . esc_html( TMMT_Recommend_Text::date( $m['date'] ) . ' ' . wp_date( 'Y', strtotime( $m['date'] . ' 12:00' ) ) ) . '</span><span class="tmmt-meeting-what">' . esc_html( implode( ', ', $m['what'] ) ) . '</span><span class="tmmt-chevron" aria-hidden="true">›</span></a></li>';
			}
			$body .= '</ul>';
		}
		return TMMT_Progress_View::section( 'tmmt-meetings', __( 'Your meetings', 'tm-meeting-tools' ), $body );
	}

	/**
	 * One meeting: what the member did and the results.
	 *
	 * @param array $member Member.
	 * @param array $m      From meetings().
	 * @param bool  $shared Feedback may be shown.
	 * @param array $args   Link args.
	 * @return string
	 */
	private static function detail( $member, $m, $shared, $args ) {
		$meeting = TMMT_Meetings::get( $m['meeting_id'], false );
		$out     = '<p><a class="tmmt-link" href="' . esc_url( TMMT_Progress_Page::link( $args ) ) . '">' . esc_html__( 'All meetings', 'tm-meeting-tools' ) . '</a></p>';
		/* translators: %s: date. */
		$out .= '<h3 class="tmmt-h">' . esc_html( sprintf( __( 'Meeting on %s', 'tm-meeting-tools' ), wp_date( get_option( 'date_format' ), strtotime( $m['date'] . ' 12:00' ) ) ) ) . '</h3>';
		if ( ! $meeting ) {
			return $out;
		}
		$mine     = TMMT_Recap_Builder::mine( $meeting, $member['tm_id'] );
		$by_item  = static function ( $rows ) {
			$out = array();
			foreach ( $rows as $r ) {
				$out[ $r['agenda_item_id'] ? $r['agenda_item_id'] : 'r' . $r['id'] ] = $r;
			}
			return $out;
		};
		$timings  = $by_item( $mine['timings'] );
		$fillers  = $by_item( $mine['fillers'] );
		$cats     = array_column( TMMT_Meetings::items( $meeting['id'] ), 'category', 'id' );
		$key      = sanitize_key( $member['tm_id'] . '-' . $meeting['id'] );
		$speeches = array_values( array_filter( $mine['items'], static fn( $i ) => 'speech' === $i['category'] ) );
		foreach ( $speeches as $n => $sp ) {
			$out .= self::speech( $member, $meeting, $sp, $timings, $fillers, $mine['feedback'], $shared, $key . '-' . $n );
			unset( $timings[ $sp['id'] ], $fillers[ $sp['id'] ] );
		}
		// Roles (one card each); a role's own timing (e.g. the Toastmaster's) goes with it.
		$roles = array();
		foreach ( $mine['items'] as $i ) {
			$role = TMMT_Role_Ladder::key_for( (string) $i['role_name'], (string) $i['category'] );
			// Table Topics answers get their own card below; a Break or similar is no role.
			if ( 'speech' === $i['category'] || 'table_topic' === $role || 'break' === $i['category'] ) {
				continue;
			}
			$label           = $role ? TMMT_Role_Ladder::label( $role ) : $i['role_name'];
			$roles[ $label ] = ( isset( $roles[ $label ] ) ? $roles[ $label ] : '' ) . ( isset( $timings[ $i['id'] ] ) ? self::timing_row( $timings[ $i['id'] ] ) : '' );
			unset( $timings[ $i['id'] ] );
		}
		$ge = '';
		foreach ( wp_list_filter( $mine['feedback'], array( 'kind' => 'general' ) ) as $n ) {
			if ( '' !== trim( $n['body'] ) ) {
				$ge .= '<p><strong>' . esc_html( $n['about'] ) . ':</strong> ' . nl2br( esc_html( $n['body'] ) ) . '</p>';
			}
		}
		foreach ( $roles as $label => $body ) {
			$out .= TMMT_Progress_View::section( 'tmmt-role-' . $key . '-' . sanitize_key( $label ), $label, '' !== $body ? $body : '<p class="tmmt-muted">' . esc_html__( 'No timing for this role.', 'tm-meeting-tools' ) . '</p>' );
		}
		// What is left: Table Topics answers (on the agenda as table topic, or counted by name only).
		$is_tt = static fn( $r ) => ! $r['agenda_item_id'] || 'table_topic' === ( $cats[ $r['agenda_item_id'] ] ?? '' );
		$tt_t  = array_values( array_filter( $timings, $is_tt ) );
		$tt_f  = array_values( array_filter( $fillers, $is_tt ) );
		$tt    = implode( '', array_map( array( __CLASS__, 'timing_row' ), $tt_t ) );
		foreach ( $shared ? $tt_f : array() as $n => $f ) {
			// Answers counted by name only can't be matched by agenda line: pair them in order when the counts agree.
			$tt .= self::filler_line( $f, count( $tt_t ) === count( $tt_f ) ? $tt_t[ $n ] : null );
		}
		if ( '' !== $tt ) {
			$tips = $shared ? self::tips( $member['tm_id'], $meeting['date'], 'table_topics' ) : '';
			$out .= TMMT_Progress_View::section( 'tmmt-tt-' . $key, __( 'Table Topics', 'tm-meeting-tools' ), $tt . $tips );
		}
		if ( '' !== $ge ) {
			$out .= TMMT_Progress_View::section( 'tmmt-ge-' . $key, __( 'From the General Evaluator', 'tm-meeting-tools' ), $shared ? $ge : TMMT_Progress_View::not_shared() );
		}
		return $out;
	}

	/**
	 * One speech of the meeting.
	 *
	 * @param array   $member   Member.
	 * @param array   $meeting  Meeting.
	 * @param array   $sp       Agenda item.
	 * @param array   $timings  Timings by item.
	 * @param array   $fillers  Filler counts by item.
	 * @param array[] $feedback The member's feedback at this meeting.
	 * @param bool    $shared   Feedback may be shown.
	 * @param string  $key      Unique id part.
	 * @return string
	 */
	private static function speech( $member, $meeting, $sp, $timings, $fillers, $feedback, $shared, $key ) {
		$title = '' !== (string) $sp['speech_title'] ? $sp['speech_title'] : __( 'Speech', 'tm-meeting-tools' );
		$body  = '' !== (string) $sp['project'] ? '<p class="tmmt-muted">' . esc_html( trim( $sp['path_name'] . ', ' . $sp['project'], ', ' ) ) . '</p>' : '';
		$body .= isset( $timings[ $sp['id'] ] ) ? self::timing_row( $timings[ $sp['id'] ] ) : '<p class="tmmt-muted">' . esc_html__( 'No timing recorded.', 'tm-meeting-tools' ) . '</p>';
		$r     = TMMT_Member_Data::ratings( $sp['id'] );
		if ( ! $shared ) {
			return TMMT_Progress_View::section( 'tmmt-speech-' . $key, $title, $body . TMMT_Progress_View::not_shared() );
		}
		if ( $r['evaluator'] || $r['audience'] ) {
			/* translators: %s: evaluator name. */
			$body .= '' !== $r['evaluator_name'] ? '<p>' . esc_html( sprintf( __( 'Evaluator: %s', 'tm-meeting-tools' ), $r['evaluator_name'] ) ) . '</p>' : '';
			$body .= '<h4 class="tmmt-h4">' . esc_html__( 'Ratings', 'tm-meeting-tools' ) . '</h4>' . TMMT_Ratings::table_html( $r['evaluator'], $r['audience'] );
			$body .= $r['audience'] ? '' : '<p class="tmmt-muted">' . esc_html__( 'Audience ratings show when at least 3 people rated.', 'tm-meeting-tools' ) . '</p>';
		} else {
			$body .= '<p class="tmmt-muted">' . esc_html__( 'No ratings for this speech.', 'tm-meeting-tools' ) . '</p>';
		}
		if ( '' !== $r['tip'] ) {
			$body .= '<p><em>' . esc_html__( 'Evaluator\'s tip for next time:', 'tm-meeting-tools' ) . '</em> ' . esc_html( $r['tip'] ) . '</p>';
		}
		$body .= self::audience_notes( $feedback, (int) $sp['id'] );
		if ( isset( $fillers[ $sp['id'] ] ) ) {
			$body .= self::filler_line( $fillers[ $sp['id'] ], isset( $timings[ $sp['id'] ] ) ? $timings[ $sp['id'] ] : null );
		}
		$body .= self::tips( $member['tm_id'], $meeting['date'], 'speech' );
		return TMMT_Progress_View::section( 'tmmt-speech-' . $key, $title, $body );
	}

	/**
	 * Timing row: role label, time and the verdict.
	 *
	 * @param array $t Timing record.
	 * @return string
	 */
	private static function timing_row( $t ) {
		return '<p class="tmmt-timing-row"><span class="tmmt-muted">' . esc_html__( 'Time', 'tm-meeting-tools' ) . '</span> ' . TMMT_Progress_Sections::timing( $t['duration_sec'], $t['green_sec'], $t['red_sec'], $t['verdict'] ) . '</p>';
	}

	/**
	 * Filler words of one talk: per minute and the words.
	 *
	 * @param array      $f Filler record.
	 * @param array|null $t Timing record (for the rate).
	 * @return string
	 */
	private static function filler_line( $f, $t ) {
		$counts = array_filter( array_intersect_key( $f['counts'], array_flip( tmmt_filler_words() ) ) );
		arsort( $counts );
		$words = implode( ', ', array_map( static fn( $w, $n ) => $w . ' ×' . $n, array_keys( $counts ), $counts ) );
		$text  = $t && $t['duration_sec'] >= TMMT_Member_Data::MIN_TALK_SEC
			/* translators: %s: fillers per minute. */
			? sprintf( __( '%s per minute', 'tm-meeting-tools' ), number_format_i18n( $f['total'] / ( $t['duration_sec'] / 60 ), 1 ) )
			/* translators: %d: count. */
			: sprintf( _n( '%d filler word', '%d filler words', (int) $f['total'], 'tm-meeting-tools' ), (int) $f['total'] );
		$out = '<p><strong>' . esc_html__( 'Filler words:', 'tm-meeting-tools' ) . '</strong> ' . esc_html( $text . ( '' !== $words ? ' (' . $words . ')' : '' ) ) . '</p>';
		return $out . ( '' !== trim( $f['to_improve'] ) ? '<p><em>' . esc_html__( 'Grammarian:', 'tm-meeting-tools' ) . '</em> ' . esc_html( $f['to_improve'] ) . '</p>' : '' );
	}

	/**
	 * Audience notes on one speech ("great" / "potential"), shown as given.
	 *
	 * @param array[] $feedback Feedback.
	 * @param int     $item_id  Speech item.
	 * @return string
	 */
	private static function audience_notes( $feedback, $item_id ) {
		$great = array();
		$pot   = array();
		foreach ( $feedback as $r ) {
			if ( 'audience' === $r['kind'] && (int) $r['agenda_item_id'] === $item_id ) {
				if ( '' !== trim( $r['went_well'] ) ) {
					$great[] = $r['went_well'];
				}
				if ( '' !== trim( $r['potential'] ) ) {
					$pot[] = $r['potential'];
				}
			}
		}
		if ( ! $great && ! $pot ) {
			return '';
		}
		$list = static fn( $items ) => '<ul>' . implode( '', array_map( static fn( $t ) => '<li>' . esc_html( $t ) . '</li>', $items ) ) . '</ul>';
		$out  = '<h4 class="tmmt-h4">' . esc_html__( 'What the audience said', 'tm-meeting-tools' ) . '</h4>';
		$out .= $great ? '<p><strong>' . esc_html__( 'Great:', 'tm-meeting-tools' ) . '</strong></p>' . $list( $great ) : '';
		return $out . ( $pot ? '<p><strong>' . esc_html__( 'Potential:', 'tm-meeting-tools' ) . '</strong></p>' . $list( $pot ) : '' );
	}

	/**
	 * Tips for the talk of that meeting, from the same rules as the recap (one per rating source, never
	 * combined; else timing or filler words).
	 *
	 * @param string $tm_id Member.
	 * @param string $date  Meeting date.
	 * @param string $kind  speech|table_topics.
	 * @return string
	 */
	private static function tips( $tm_id, $date, $kind ) {
		// The talks up to this meeting: latest_talk() then reads this meeting's talk as the latest one.
		$talks = array_values( array_filter( TMMT_Member_Data::talks( $tm_id ), static fn( $t ) => $t['date'] <= $date && ( $t['date'] < $date || $t['kind'] === $kind ) ) );
		$talk  = TMMT_Summary_Parts::latest_talk( $talks, TMMT_Member_Data::club_medians() );
		if ( ! $talk || $talk['date'] !== $date ) {
			return '';
		}
		$res = TMMT_Recommend_Tips::tips(
			array(
				'latest_talk' => $talk,
				'resources'   => TMMT_Resources::by_topic(),
			)
		);
		$out = '';
		foreach ( $res['praise'] as $p ) {
			$out .= '<p>' . esc_html( TMMT_Recommend_Text::praise( $p ) ) . '</p>';
		}
		foreach ( $res['tips'] as $tip ) {
			$out .= '<p>' . esc_html( TMMT_Recommend_Text::tip( $tip ) ) . '</p>' . ( $tip['resource'] ? TMMT_Progress_View::resource( $tip['resource'] ) : '' );
		}
		return '' !== $out ? '<div class="tmmt-tips"><h4 class="tmmt-h4">' . esc_html__( 'Tips', 'tm-meeting-tools' ) . '</h4>' . $out . '</div>' : '';
	}
}
