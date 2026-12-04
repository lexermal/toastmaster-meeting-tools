<?php
/**
 * Builds one member's meeting recap e-mail (plan section 8): timing, evaluator and audience stars side by
 * side, the evaluator's notes and tip, audience notes, the General Evaluator's notes, filler words, the Word
 * of the Day and Grammarian notes, tips (one per rating source) with a resource, and the next step (led in
 * by the goal status) with the "Yes, I'll take it" link. Every section has an admin switch (TMMT_Email_Settings::recap_sections());
 * a recap is only built when at least one switched-on section has something for this member.
 *
 * Feedback is read live (retention rules apply); the next step comes from the member summary, which the
 * caller rebuilds first.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Recap e-mail content.
 */
class TMMT_Recap_Builder {

	/**
	 * The member's part of a meeting: agenda items they held, their timings, filler counts and feedback.
	 *
	 * @param array  $meeting Meeting (TMMT_Meetings::get(), without agenda is fine).
	 * @param string $tm_id   Member.
	 * @return array items, timings, fillers, feedback (each a list).
	 */
	public static function mine( $meeting, $tm_id ) {
		$items  = array_values( array_filter( TMMT_Meetings::items( $meeting['id'] ), static fn( $i ) => $i['tm_id'] === $tm_id && ! $i['is_guest'] ) );
		$ids    = array_column( $items, 'id' );
		$report = TMMT_Results::full_report( array( 'meeting_id' => $meeting['id'] ) );
		// Table Topics speakers added on the evening have no synced agenda link, only their name-linked results.
		$is_mine = static fn( $r ) => $r['tm_id'] === $tm_id || ( $r['agenda_item_id'] && in_array( $r['agenda_item_id'], $ids, true ) );
		$latest  = static function ( $rows ) {
			$out = array();
			foreach ( $rows as $r ) {
				// Timed or counted again: the later row wins.
				$key = $r['agenda_item_id'] ? 'i' . $r['agenda_item_id'] : 'r' . $r['id'];
				if ( ! isset( $out[ $key ] ) || $r['id'] > $out[ $key ]['id'] ) {
					$out[ $key ] = $r;
				}
			}
			return array_values( $out );
		};
		return array(
			'items'    => $items,
			'timings'  => $latest( array_filter( $report['timings'], $is_mine ) ),
			'fillers'  => $latest( array_filter( $report['filler_counts'], $is_mine ) ),
			'feedback' => array_values( array_filter( $report['feedback'], $is_mine ) ),
		);
	}

	/**
	 * Whether the member's timings or filler counts include a Table Topics answer. Role holders are timed
	 * and counted too (e.g. the Toastmaster), which is not a talk to give tips on.
	 *
	 * @param array $meeting Meeting.
	 * @param array $mine    From mine().
	 * @return bool
	 */
	private static function answered_table_topic( $meeting, $mine ) {
		$categories = array_column( TMMT_Meetings::items( $meeting['id'] ), 'category', 'id' );
		foreach ( array_merge( $mine['timings'], $mine['fillers'] ) as $r ) {
			// Counted by name only (no agenda line): someone who spoke without being on the agenda.
			if ( ! $r['agenda_item_id'] || 'table_topic' === ( $categories[ $r['agenda_item_id'] ] ?? '' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Builds the recap, or null when the member did nothing at this meeting or no switched-on section has
	 * content for them.
	 *
	 * @param array $meeting Meeting.
	 * @param array $member  Member (TMMT_Members::all() shape).
	 * @return array|null subject, html, sections (keys with content), topics, resource_ids.
	 */
	public static function build( $meeting, $member ) {
		$tm_id = $member['tm_id'];
		$mine  = self::mine( $meeting, $tm_id );
		if ( ! $mine['items'] && ! $mine['timings'] && ! $mine['fillers'] && ! $mine['feedback'] ) {
			return null;
		}
		$on       = TMMT_Email_Settings::toggles();
		$speeches = array_values( array_filter( $mine['items'], static fn( $i ) => 'speech' === $i['category'] ) );
		$talked   = $speeches || self::answered_table_topic( $meeting, $mine );
		$sent     = array(
			'topics'    => array(),
			'resources' => array(),
		);
		$sections = array();

		if ( $on['recap_timing'] ) {
			$sections['recap_timing'] = self::timing( $mine['timings'] );
		}
		$eval_html = '';
		foreach ( $speeches as $s ) {
			$eval_html .= self::speech_feedback( $s, $on );
		}
		// The evaluator's written notes go with the evaluator's stars; feedback-form evaluations of roles too.
		if ( $on['recap_eval_ratings'] ) {
			$eval_html .= self::other_evaluations( $mine['feedback'], array_column( $speeches, 'id' ) );
		}
		$sections['recap_eval'] = $eval_html;
		if ( $on['recap_audience_notes'] ) {
			$sections['recap_audience_notes'] = self::audience_notes( $mine['feedback'] );
		}
		if ( $on['recap_ge_notes'] ) {
			$sections['recap_ge_notes'] = self::ge_notes( $mine['feedback'] );
		}
		$summary = TMMT_Summary::get( $tm_id );
		$rec     = $summary ? $summary['recommendation'] : null;
		if ( $on['recap_fillers'] ) {
			// The "fewer filler words" praise goes on the filler line, so the words appear only once.
			$drop                      = $rec && $talked ? wp_list_filter( $rec['praise'], array( 'type' => 'fillers_dropped' ) ) : array();
			$sections['recap_fillers'] = self::fillers( $mine['fillers'], $mine['timings'], (string) $meeting['word_of_day'], $drop ? reset( $drop ) : null );
		}
		// recap_votes: the meeting tools record no votes yet, so there is nothing to show.
		if ( $rec && $on['recap_tips'] ) {
			$sections['recap_tips'] = TMMT_Recap_Next::tips( $rec, $talked, $sent ) . TMMT_Recap_Next::next_step( $member, $summary, $speeches, $meeting, $on, $sent );
		}
		$sections = array_filter( $sections, static fn( $h ) => '' !== $h );
		if ( ! $sections ) {
			return null;
		}

		$date = TMMT_Recommend_Text::date( $meeting['date'] );
		$html = TMMT_Mail_Html::hello( $member['name'] ) . self::intro( $mine, $speeches, $date );
		foreach ( array( 'recap_timing', 'recap_eval', 'recap_audience_notes', 'recap_ge_notes', 'recap_fillers', 'recap_tips' ) as $key ) {
			$html .= isset( $sections[ $key ] ) ? $sections[ $key ] : '';
		}
		$url = TMMT_Mail_Html::progress_url( $tm_id );
		if ( '' !== $url ) {
			$html .= TMMT_Mail_Html::p_html( TMMT_Mail_Html::link( $url, __( 'See all your progress', 'tm-meeting-tools' ) ) );
		}
		return array(
			/* translators: %s: meeting date. */
			'subject'      => $speeches ? sprintf( __( 'Your speech on %s: feedback and next step', 'tm-meeting-tools' ), $date ) : sprintf( __( 'Your meeting on %s: recap and next step', 'tm-meeting-tools' ), $date ),
			'html'         => TMMT_Mail_Html::doc( $html ),
			'sections'     => array_keys( $sections ),
			'topics'       => $sent['topics'],
			'resource_ids' => $sent['resources'],
		);
	}

	/**
	 * "Thank you for your speech "X" at the meeting on 9 Dec!" or the roles held. The project is named in the
	 * Base Camp line of the next step, so it isn't repeated here.
	 *
	 * @param array  $mine     From mine().
	 * @param array  $speeches Speech items.
	 * @param string $date     "9 Dec".
	 * @return string
	 */
	private static function intro( $mine, $speeches, $date ) {
		if ( $speeches ) {
			$what = '' !== $speeches[0]['speech_title'] ? '"' . $speeches[0]['speech_title'] . '"' : '';
			/* translators: 1: speech title and project, 2: date. */
			return TMMT_Mail_Html::p( trim( preg_replace( '/\s+/', ' ', sprintf( __( 'Thank you for your speech %1$s at the meeting on %2$s!', 'tm-meeting-tools' ), $what, $date ) ) ) );
		}
		$roles = array();
		foreach ( $mine['items'] as $i ) {
			$key                      = TMMT_Role_Ladder::key_for( $i['role_name'], $i['category'] );
			$roles[ $key ? $key : $i['role_name'] ] = $key ? TMMT_Role_Ladder::label( $key ) : $i['role_name'];
		}
		if ( ! $roles ) {
			$roles[] = TMMT_Role_Ladder::label( 'table_topic' );
		}
		/* translators: 1: roles, e.g. "Toastmaster and Evaluator", 2: date. */
		return TMMT_Mail_Html::p( sprintf( __( 'Thank you for being %1$s at the meeting on %2$s!', 'tm-meeting-tools' ), wp_sprintf( '%l', array_values( $roles ) ), $date ) );
	}

	/**
	 * Timing of every talk: "Speaker 1: on time, 6:48 (green 5:00, red 7:00)".
	 *
	 * @param array[] $timings Timing rows.
	 * @return string
	 */
	private static function timing( $timings ) {
		$texts = array(
			'within' => __( 'on time', 'tm-meeting-tools' ),
			'under'  => __( 'under the green time', 'tm-meeting-tools' ),
			'over'   => __( 'over the red time', 'tm-meeting-tools' ),
		);
		$lines = array();
		foreach ( $timings as $t ) {
			if ( ! $t['duration_sec'] ) {
				continue;
			}
			$time = tmmt_format_time( $t['duration_sec'] );
			if ( $t['red_sec'] ) {
				/* translators: 1: verdict, e.g. "on time", 2: time, 3: green time, 4: red time. */
				$time = sprintf( __( '%1$s, %2$s (green %3$s, red %4$s)', 'tm-meeting-tools' ), $texts[ $t['verdict'] ], $time, tmmt_format_time( $t['green_sec'] ), tmmt_format_time( $t['red_sec'] ) );
			}
			$lines[] = '<strong>' . esc_html( $t['role_label'] ) . ':</strong> ' . esc_html( $time );
		}
		return $lines ? TMMT_Mail_Html::h( __( 'Timing', 'tm-meeting-tools' ) ) . TMMT_Mail_Html::ul( $lines ) : '';
	}

	/**
	 * Stars (switched-on sources only), the evaluator's notes and tip of one speech.
	 *
	 * @param array $item Speech item.
	 * @param array $on   Switches.
	 * @return string
	 */
	private static function speech_feedback( $item, $on ) {
		$r    = TMMT_Member_Data::ratings( $item['id'] );
		$out  = TMMT_Mail_Html::ratings_table( $on['recap_eval_ratings'] ? $r['evaluator'] : null, $on['recap_audience_ratings'] ? $r['audience'] : null, $r['evaluator_name'] );
		$out  = '' !== $out ? TMMT_Mail_Html::h( __( 'Ratings', 'tm-meeting-tools' ) ) . $out : '';
		$eval = wp_list_filter( $r['rows'], array( 'kind' => 'evaluation' ) );
		if ( $on['recap_eval_ratings'] && $eval ) {
			$notes = '';
			foreach ( $eval as $e ) {
				$notes .= self::evaluation_notes( $e );
			}
			if ( '' !== $notes ) {
				$out .= TMMT_Mail_Html::h( __( 'What your evaluator wrote', 'tm-meeting-tools' ) ) . $notes;
			}
		}
		if ( $on['recap_eval_tip'] && '' !== trim( $r['tip'] ) ) {
			$out .= TMMT_Mail_Html::p_html( '<em>' . esc_html__( 'Your evaluator\'s tip for next time:', 'tm-meeting-tools' ) . '</em> "' . esc_html( trim( $r['tip'] ) ) . '"' );
		}
		return $out;
	}

	/**
	 * One written evaluation: comments per criterion (star evaluations) or the old plain text, plus the
	 * "went well" / "potential" boxes. The tip has its own section.
	 *
	 * @param array $e Feedback record.
	 * @return string
	 */
	private static function evaluation_notes( $e ) {
		$out = '';
		if ( ! empty( $e['ratings']['comments'] ) ) {
			$items = array();
			foreach ( TMMT_Ratings::criteria() as $key => $label ) {
				if ( isset( $e['ratings']['comments'][ $key ] ) ) {
					$items[] = '<strong>' . esc_html( $label ) . ':</strong> ' . nl2br( esc_html( $e['ratings']['comments'][ $key ] ) );
				}
			}
			$out .= TMMT_Mail_Html::ul( $items );
		} elseif ( empty( $e['ratings'] ) && '' !== trim( $e['body'] ) ) {
			$out .= TMMT_Mail_Html::p( $e['body'] );
		}
		if ( '' !== trim( $e['went_well'] ) ) {
			$out .= TMMT_Mail_Html::labelled( __( 'What you did great', 'tm-meeting-tools' ), $e['went_well'] );
		}
		if ( '' !== trim( $e['potential'] ) ) {
			$out .= TMMT_Mail_Html::labelled( __( 'Where you have potential', 'tm-meeting-tools' ), $e['potential'] );
		}
		return $out;
	}

	/**
	 * Evaluations sent through the feedback form about something other than a speech (e.g. a role).
	 *
	 * @param array[] $feedback   Member's feedback.
	 * @param int[]   $speech_ids Speech items (handled with the stars).
	 * @return string
	 */
	private static function other_evaluations( $feedback, $speech_ids ) {
		$out = '';
		foreach ( $feedback as $e ) {
			if ( 'evaluation' === $e['kind'] && ! in_array( $e['agenda_item_id'], $speech_ids, true ) ) {
				$out .= self::evaluation_notes( $e );
			}
		}
		return '' !== $out ? TMMT_Mail_Html::h( __( 'Evaluation', 'tm-meeting-tools' ) ) . $out : '';
	}

	/**
	 * Anonymous audience notes as written.
	 *
	 * @param array[] $feedback Member's feedback.
	 * @return string
	 */
	private static function audience_notes( $feedback ) {
		$aud   = wp_list_filter( $feedback, array( 'kind' => 'audience' ) );
		$great = array_filter( array_map( static fn( $n ) => trim( $n['went_well'] . ( '' !== trim( $n['body'] ) && '' === trim( $n['went_well'] . $n['potential'] ) ? $n['body'] : '' ) ), $aud ) );
		$pot   = array_filter( array_map( static fn( $n ) => trim( $n['potential'] ), $aud ) );
		if ( ! $great && ! $pot ) {
			return '';
		}
		$out = TMMT_Mail_Html::h( __( 'What the audience said', 'tm-meeting-tools' ) );
		$li  = static fn( $list ) => TMMT_Mail_Html::ul( array_map( static fn( $s ) => nl2br( esc_html( $s ) ), $list ) );
		if ( $great ) {
			$out .= TMMT_Mail_Html::p_html( '<strong>' . esc_html__( 'Great:', 'tm-meeting-tools' ) . '</strong>' ) . $li( $great );
		}
		if ( $pot ) {
			$out .= TMMT_Mail_Html::p_html( '<strong>' . esc_html__( 'Potential:', 'tm-meeting-tools' ) . '</strong>' ) . $li( $pot );
		}
		return $out;
	}

	/**
	 * The General Evaluator's stars and notes on the member's role(s).
	 *
	 * @param array[] $feedback Member's feedback.
	 * @return string
	 */
	private static function ge_notes( $feedback ) {
		$out = '';
		foreach ( wp_list_filter( $feedback, array( 'kind' => 'general' ) ) as $n ) {
			$text = TMMT_Ratings::ge_text( $n );
			if ( '' !== $text ) {
				$out .= TMMT_Mail_Html::labelled( $n['about'], $text );
			}
		}
		return '' !== $out ? TMMT_Mail_Html::h( __( 'From the General Evaluator', 'tm-meeting-tools' ) ) . $out : '';
	}

	/**
	 * The Ah-Counter's and Grammarian's part, one list per talk: filler words ("0.6 per minute (so ×3, um ×1)",
	 * with the drop against earlier talks), how often the Word of the Day was used, and the Grammarian's notes.
	 * "Filler words" is written only here: tips about fillers are worded without it.
	 *
	 * @param array[]    $fillers Filler rows.
	 * @param array[]    $timings Timing rows (for the rate).
	 * @param string     $wod     Word of the Day.
	 * @param array|null $drop    "fillers_dropped" praise (from, to) or null.
	 * @return string
	 */
	private static function fillers( $fillers, $timings, $wod, $drop ) {
		$dur = array();
		foreach ( $timings as $t ) {
			if ( $t['agenda_item_id'] ) {
				$dur[ $t['agenda_item_id'] ] = $t['duration_sec'];
			}
		}
		$words = tmmt_filler_words();
		$out   = '';
		$label = static fn( $l, $text ) => '<strong>' . esc_html( $l ) . '</strong> ' . nl2br( esc_html( trim( (string) $text ) ) );
		foreach ( $fillers as $f ) {
			$counts = array_filter( array_intersect_key( $f['counts'], array_flip( $words ) ) );
			arsort( $counts );
			$total = array_sum( $counts );
			$parts = array_map( static fn( $w, $n ) => $w . ' ×' . $n, array_keys( $counts ), $counts );
			$secs  = isset( $dur[ $f['agenda_item_id'] ] ) ? (int) $dur[ $f['agenda_item_id'] ] : 0;
			if ( $secs >= TMMT_Member_Data::MIN_TALK_SEC ) {
				/* translators: %s: filler words per minute. */
				$line = sprintf( __( '%s per minute', 'tm-meeting-tools' ), number_format_i18n( $total / ( $secs / 60 ), 1 ) );
			} else {
				/* translators: %d: number of filler words. */
				$line = sprintf( __( '%d in total', 'tm-meeting-tools' ), $total );
			}
			$line .= $parts ? ' (' . implode( ', ', $parts ) . ')' : '';
			if ( $drop ) {
				/* translators: %s: earlier filler words per minute. */
				$line .= '. ' . sprintf( __( 'Down from %s, well done!', 'tm-meeting-tools' ), number_format_i18n( $drop['from'], 1 ) );
				$drop  = null;
			}
			$items = array( $label( __( 'Filler words:', 'tm-meeting-tools' ), $line ) );
			if ( '' !== $wod && array_key_exists( $wod, $f['counts'] ) ) {
				$n = (int) $f['counts'][ $wod ];
				/* translators: %d: how often the Word of the Day was used. */
				$used    = $n ? sprintf( _n( 'used %d time', 'used %d times', $n, 'tm-meeting-tools' ), $n ) : __( 'not used this time', 'tm-meeting-tools' );
				/* translators: %s: word of the day. */
				$items[] = $label( sprintf( __( 'Word of the Day ("%s"):', 'tm-meeting-tools' ), $wod ), $used );
			}
			if ( '' !== trim( $f['expressions'] ) ) {
				$items[] = $label( __( 'Outstanding expressions:', 'tm-meeting-tools' ), $f['expressions'] );
			}
			if ( '' !== trim( $f['to_improve'] ) ) {
				$items[] = $label( __( 'Things to improve:', 'tm-meeting-tools' ), $f['to_improve'] );
			}
			$out .= TMMT_Mail_Html::ul( $items );
		}
		return '' !== $out ? TMMT_Mail_Html::h( __( 'Your language', 'tm-meeting-tools' ) ) . $out : '';
	}
}
