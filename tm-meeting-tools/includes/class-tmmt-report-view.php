<?php
/**
 * Results view (timings, Ah-Counter, feedback) per meeting and per person.
 * Used by the wp-admin Feedback screen and the front-end report block.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Report renderer.
 */
class TMMT_Report_View {

	/**
	 * Renders filters and results.
	 *
	 * @param array  $filter  meeting_id, person_name.
	 * @param string $context admin|front.
	 * @return string HTML.
	 */
	public static function render( $filter, $context ) {
		$meetings = TMMT_Meetings::list_meetings( array( 'limit' => 200 ) );
		$people   = TMMT_Results::people();
		$filter   = array_filter( $filter );
		ob_start();
		// In wp-admin the page is opened from the meetings list (click a date), so no filter form there.
		if ( 'admin' !== $context ) {
			self::filters( $filter, $meetings, $people, $context );
		}
		if ( ! $filter ) {
			if ( 'admin' === $context ) {
				echo '<p class="tmmt-muted">' . esc_html__( 'Open a meeting from the meetings list to see its results.', 'tm-meeting-tools' ) . '</p>';
			} else {
				echo '<p class="tmmt-muted">' . esc_html__( 'Choose a meeting or a person to see timings, Ah-Counter results and feedback.', 'tm-meeting-tools' ) . '</p>';
			}
			return ob_get_clean();
		}
		$data = TMMT_Results::full_report( $filter );
		// One meeting: lay the results out along its agenda. General Evaluator notes are shown there,
		// so the feedback list below keeps only audience and evaluator feedback.
		$meeting = isset( $filter['meeting_id'] ) && ! isset( $filter['person_name'] ) ? TMMT_Meetings::get( (int) $filter['meeting_id'] ) : null;
		if ( $meeting ) {
			TMMT_Meeting_Report::render( $meeting, $data, self::table_class( $context ) );
			list( $speech, $other ) = self::split_speech_evaluations( $data['feedback'] );
			list( $other, $cards ) = self::speech_evaluations( $speech, $other, $context );
			self::feedback( array_values( array_filter( $other, static fn( $r ) => 'general' !== $r['kind'] ) ), $context, $cards );
			return ob_get_clean();
		}
		self::timings( $data['timings'], $context );
		self::fillers( $data['filler_counts'], $context );
		list( $speech, $other ) = self::split_speech_evaluations( $data['feedback'] );
		list( $other, $cards ) = self::speech_evaluations( $speech, $other, $context );
		self::feedback( $other, $context, $cards );
		return ob_get_clean();
	}

	/**
	 * Splits the Speech Evaluator's evaluations (see TMMT_Results::save_speech_evaluation) from the other feedback.
	 *
	 * @param array $rows Feedback.
	 * @return array{0: array, 1: array} Speech evaluations, other feedback.
	 */
	private static function split_speech_evaluations( $rows ) {
		$about = __( 'Speech evaluation', 'tm-meeting-tools' );
		$is    = static fn( $r ) => 'evaluation' === $r['kind'] && $about === $r['about'];
		return array( array_values( array_filter( $rows, $is ) ), array_values( array_filter( $rows, static fn( $r ) => ! $is( $r ) ) ) );
	}

	/**
	 * The Speech Evaluator's evaluations, one card per speech: evaluator and audience stars side by side,
	 * the evaluator's comments and tip, and at the bottom what the audience wrote. Speeches with only
	 * audience feedback get a card too. Old evaluations saved as plain text (before ratings were stored
	 * as data) show their text.
	 *
	 * @param array  $rows    Speech evaluations.
	 * @param array  $other   The other feedback (the audience's comes from here).
	 * @param string $context admin|front. Officers in wp-admin see audience stars from the first one; the
	 *                        shared results page only from TMMT_Ratings::MIN_AUDIENCE.
	 * @return array{0: array, 1: bool} The other feedback not shown on a card, and whether there were cards.
	 */
	private static function speech_evaluations( $rows, $other, $context ) {
		$audience = array();
		$rest     = array();
		foreach ( $other as $r ) {
			if ( 'audience' === $r['kind'] && $r['agenda_item_id'] ) {
				$audience[ $r['agenda_item_id'] ][] = $r;
			} else {
				$rest[] = $r;
			}
		}
		$min     = 'admin' === $context ? 1 : TMMT_Ratings::MIN_AUDIENCE;
		$medians = array();
		$cards   = array();
		foreach ( $rows as $r ) {
			$cards[ $r['agenda_item_id'] ? $r['agenda_item_id'] : 'e' . $r['id'] ] = $r;
		}
		foreach ( $audience as $item_id => $given ) {
			$medians[ $item_id ] = TMMT_Ratings::audience_medians( $given, $min );
			$written             = array_filter( $given, static fn( $r ) => '' !== trim( $r['went_well'] . $r['potential'] . $r['body'] ) );
			if ( ! isset( $cards[ $item_id ] ) && ( $medians[ $item_id ] || $written ) ) {
				$cards[ $item_id ] = array(
					'person_name'    => $given[0]['person_name'],
					'meeting_date'   => $given[0]['meeting_date'],
					'agenda_item_id' => $item_id,
					'audience_only'  => true,
				);
			} elseif ( ! isset( $cards[ $item_id ] ) ) {
				// Stars only and too few to show: no card.
				$rest = array_merge( $rest, $given );
			}
		}
		if ( ! $cards ) {
			return array( $rest, false );
		}
		echo '<h2 class="tmmt-h">' . esc_html__( 'Speech evaluations', 'tm-meeting-tools' ) . '</h2>';
		echo '<div class="tmmt-feedback-list">';
		foreach ( $cards as $key => $r ) {
			$m = isset( $medians[ $key ] ) ? $medians[ $key ] : array();
			echo '<article class="tmmt-fb">';
			echo '<header><strong>' . esc_html( $r['person_name'] ) . '</strong> <span class="tmmt-muted">' . esc_html( $r['meeting_date'] ) . '</span>';
			if ( ! empty( $r['giver_name'] ) ) {
				/* translators: %s: evaluator name. */
				echo '<br><span class="tmmt-muted">' . esc_html( sprintf( __( 'Evaluated by %s', 'tm-meeting-tools' ), $r['giver_name'] ) ) . '</span>';
			}
			if ( empty( $r['audience_only'] ) ) {
				// Same rule as TMMT_Results::purge_old_feedback(). created_at is site time, so no timezone shift.
				$purge = strtotime( $r['created_at'] ) + tmmt_feedback_keep_days_for( $r['tm_id'] ) * DAY_IN_SECONDS;
				/* translators: %s: date, e.g. 2 December 2026. */
				echo '<br><span class="tmmt-muted">' . esc_html( sprintf( __( 'Will automatically be deleted on %s', 'tm-meeting-tools' ), date_i18n( get_option( 'date_format' ), $purge ) ) ) . '</span>';
			}
			echo '</header>';
			$ratings = ! empty( $r['ratings'] ) ? $r['ratings'] : null;
			echo TMMT_Ratings::table_html( $ratings && isset( $ratings['criteria'] ) ? $ratings['criteria'] : array(), $m ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside.
			if ( $ratings ) {
				self::evaluation_comments( $ratings );
			} elseif ( empty( $r['audience_only'] ) ) {
				// Saved before evaluations were stored as data: show the text as it was written.
				echo '<p>' . nl2br( esc_html( $r['body'] ) ) . '</p>';
			}
			self::community_feedback( isset( $audience[ $key ] ) ? $audience[ $key ] : array() );
			echo '</article>';
		}
		echo '</div>';
		return array( $rest, true );
	}

	/**
	 * What the audience wrote about one speech, anonymous, under the two questions of their form.
	 *
	 * @param array $rows Audience feedback for the speech.
	 */
	private static function community_feedback( $rows ) {
		$questions = array(
			'went_well' => __( 'What did you like?', 'tm-meeting-tools' ),
			'potential' => __( 'What would make it even better?', 'tm-meeting-tools' ),
			'body'      => __( 'Notes', 'tm-meeting-tools' ),
		);
		$out   = '';
		$purge = null;
		foreach ( $questions as $field => $question ) {
			$texts = array_filter( array_map( static fn( $r ) => trim( $r[ $field ] ), $rows ), 'strlen' );
			if ( $texts ) {
				$out .= '<p><em>' . esc_html( $question ) . '</em></p><ul>';
				foreach ( $texts as $text ) {
					$out .= '<li>' . nl2br( esc_html( $text ) ) . '</li>';
				}
				$out .= '</ul>';
			}
		}
		if ( '' === $out ) {
			return;
		}
		// Same rule as TMMT_Results::purge_old_feedback(): the earliest of these to go. created_at is site time.
		foreach ( $rows as $r ) {
			$at    = strtotime( $r['created_at'] ) + tmmt_feedback_keep_days_for( $r['tm_id'] ) * DAY_IN_SECONDS;
			$purge = null === $purge ? $at : min( $purge, $at );
		}
		echo '<h3>' . esc_html__( 'Community feedback', 'tm-meeting-tools' ) . '</h3>' . $out; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		/* translators: %s: date, e.g. 2 December 2026. */
		echo '<p class="tmmt-muted">' . esc_html( sprintf( __( 'Community feedback is deleted from %s', 'tm-meeting-tools' ), date_i18n( get_option( 'date_format' ), $purge ) ) ) . '</p>';
	}

	/**
	 * The evaluator's comment per criterion and "Try this next time".
	 *
	 * @param array $ratings Ratings data (TMMT_Ratings).
	 */
	private static function evaluation_comments( $ratings ) {
		$comments = isset( $ratings['comments'] ) ? (array) $ratings['comments'] : array();
		$items    = '';
		foreach ( TMMT_Ratings::criteria() as $key => $label ) {
			if ( ! empty( $comments[ $key ] ) ) {
				$items .= '<li><em>' . esc_html( $label ) . ':</em> ' . nl2br( esc_html( $comments[ $key ] ) ) . '</li>';
			}
		}
		if ( '' !== $items ) {
			echo '<ul>' . $items . '</ul>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		}
		if ( ! empty( $ratings['tip'] ) ) {
			echo '<p><em>' . esc_html__( 'Try this next time', 'tm-meeting-tools' ) . ':</em> ' . nl2br( esc_html( $ratings['tip'] ) ) . '</p>';
		}
	}

	/**
	 * Filter form (GET).
	 *
	 * @param array  $filter   Current filter.
	 * @param array  $meetings Meetings.
	 * @param array  $people   Person names.
	 * @param string $context  admin|front.
	 */
	private static function filters( $filter, $meetings, $people, $context ) {
		$mid    = isset( $filter['meeting_id'] ) ? (int) $filter['meeting_id'] : 0;
		$person = isset( $filter['person_name'] ) ? $filter['person_name'] : '';
		?>
		<form method="get" class="tmmt-report-filter">
			<?php
			// A GET form drops the action's query string, so carry it over (page=..., or page_id=... without pretty permalinks).
			$keep = array();
			if ( 'admin' === $context ) {
				$keep['page'] = 'tmmt-feedback';
			} else {
				wp_parse_str( (string) wp_parse_url( (string) get_permalink(), PHP_URL_QUERY ), $keep );
			}
			foreach ( $keep as $k => $v ) {
				echo '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '">';
			}
			?>
			<label>
				<span><?php esc_html_e( 'Meeting', 'tm-meeting-tools' ); ?></span>
				<select name="tm_meeting">
					<option value=""><?php esc_html_e( 'All meetings', 'tm-meeting-tools' ); ?></option>
					<?php foreach ( $meetings as $m ) : ?>
						<option value="<?php echo esc_attr( $m['id'] ); ?>" <?php selected( $mid, $m['id'] ); ?>><?php echo esc_html( $m['date'] . ( $m['theme'] ? ' ' . $m['theme'] : '' ) ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<label>
				<span><?php esc_html_e( 'Person', 'tm-meeting-tools' ); ?></span>
				<select name="tm_person">
					<option value=""><?php esc_html_e( 'Everyone', 'tm-meeting-tools' ); ?></option>
					<?php foreach ( $people as $p ) : ?>
						<option value="<?php echo esc_attr( $p ); ?>" <?php selected( $person, $p ); ?>><?php echo esc_html( $p ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<button type="submit" class="button tmmt-btn"><?php esc_html_e( 'Show', 'tm-meeting-tools' ); ?></button>
		</form>
		<?php
	}

	/**
	 * Verdict label.
	 *
	 * @param string $verdict within|under|over.
	 * @return string
	 */
	public static function verdict_label( $verdict ) {
		$labels = array(
			'within'    => __( 'Within time', 'tm-meeting-tools' ),
			'under'     => __( 'Under time', 'tm-meeting-tools' ),
			'over'      => __( 'Over time', 'tm-meeting-tools' ),
			'not_timed' => __( 'Not timed', 'tm-meeting-tools' ),
			'guest'     => __( 'Guest', 'tm-meeting-tools' ),
		);
		return isset( $labels[ $verdict ] ) ? $labels[ $verdict ] : $verdict;
	}

	/**
	 * Table class for the context.
	 *
	 * @param string $context admin|front.
	 * @return string
	 */
	private static function table_class( $context ) {
		return 'admin' === $context ? 'widefat striped tmmt-table' : 'tmmt-table';
	}

	/**
	 * Timings table.
	 *
	 * @param array  $rows    Timings.
	 * @param string $context admin|front.
	 */
	private static function timings( $rows, $context ) {
		echo '<h2 class="tmmt-h">' . esc_html__( 'Timings', 'tm-meeting-tools' ) . '</h2>';
		if ( ! $rows ) {
			echo '<p class="tmmt-muted">' . esc_html__( 'No timings recorded.', 'tm-meeting-tools' ) . '</p>';
			return;
		}
		echo '<div class="tmmt-table-wrap"><table class="' . esc_attr( self::table_class( $context ) ) . '"><thead><tr>';
		foreach ( array( __( 'Date', 'tm-meeting-tools' ), __( 'Person', 'tm-meeting-tools' ), __( 'Role', 'tm-meeting-tools' ), __( 'Time', 'tm-meeting-tools' ), __( 'Window', 'tm-meeting-tools' ), __( 'Result', 'tm-meeting-tools' ) ) as $h ) {
			echo '<th scope="col">' . esc_html( $h ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $r ) {
			printf(
				'<tr><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td><span class="tmmt-verdict tmmt-verdict--%s">%s</span></td></tr>',
				esc_html( $r['meeting_date'] ),
				esc_html( $r['person_name'] ),
				esc_html( $r['role_label'] ),
				esc_html( tmmt_format_time( $r['duration_sec'] ) ),
				esc_html( tmmt_format_time( $r['green_sec'] ) . ' / ' . tmmt_format_time( $r['yellow_sec'] ) . ' / ' . tmmt_format_time( $r['red_sec'] ) ),
				esc_attr( $r['verdict'] ),
				esc_html( self::verdict_label( $r['verdict'] ) )
			);
		}
		echo '</tbody></table></div>';
	}

	/**
	 * Filler counts table.
	 *
	 * @param array  $rows    Records.
	 * @param string $context admin|front.
	 */
	private static function fillers( $rows, $context ) {
		echo '<h2 class="tmmt-h">' . esc_html__( 'Ah-Counter', 'tm-meeting-tools' ) . '</h2>';
		if ( ! $rows ) {
			echo '<p class="tmmt-muted">' . esc_html__( 'No filler words counted.', 'tm-meeting-tools' ) . '</p>';
			return;
		}
		echo '<div class="tmmt-table-wrap"><table class="' . esc_attr( self::table_class( $context ) ) . '"><thead><tr>';
		foreach ( array( __( 'Date', 'tm-meeting-tools' ), __( 'Person', 'tm-meeting-tools' ), __( 'Total', 'tm-meeting-tools' ), __( 'Words', 'tm-meeting-tools' ) ) as $h ) {
			echo '<th scope="col">' . esc_html( $h ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $r ) {
			$parts = array();
			foreach ( $r['counts'] as $word => $n ) {
				if ( $n > 0 ) {
					$parts[] = $word . ' x' . $n;
				}
			}
			printf(
				'<tr><td>%s</td><td>%s</td><td>%d</td><td>%s</td></tr>',
				esc_html( $r['meeting_date'] ),
				esc_html( $r['person_name'] ),
				(int) $r['total'],
				esc_html( $parts ? implode( ', ', $parts ) : __( 'none', 'tm-meeting-tools' ) )
			);
		}
		echo '</tbody></table></div>';
	}

	/**
	 * Feedback list.
	 *
	 * @param array  $rows    Feedback.
	 * @param string $context   admin|front.
	 * @param bool   $has_cards Speech cards were shown above.
	 */
	private static function feedback( $rows, $context, $has_cards = false ) {
		// Nothing left beside the speech cards: no empty section.
		if ( ! $rows && $has_cards ) {
			return;
		}
		echo '<h2 class="tmmt-h">' . esc_html( $has_cards ? __( 'Other feedback', 'tm-meeting-tools' ) : __( 'Feedback', 'tm-meeting-tools' ) ) . '</h2>';
		if ( ! $rows ) {
			echo '<p class="tmmt-muted">' . esc_html__( 'No feedback yet.', 'tm-meeting-tools' ) . '</p>';
			return;
		}
		// One card per person (and meeting): all their feedback merged into "Did great" / "Potential" / "Notes".
		$groups = array();
		foreach ( $rows as $r ) {
			$key = $r['meeting_date'] . "\0" . ( '' !== $r['person_name'] ? $r['person_name'] : $r['about'] );
			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = array(
					'name'  => '' !== $r['person_name'] ? $r['person_name'] : $r['about'],
					'date'  => $r['meeting_date'],
					'great' => array(),
					'pot'   => array(),
					'notes' => array(),
					'purge' => null,
					'title' => '',
				);
			}
			// The speech the feedback is about, from its agenda item.
			if ( '' === $groups[ $key ]['title'] && $r['agenda_item_id'] ) {
				$item                     = TMMT_Meetings::get_item( (int) $r['agenda_item_id'] );
				$groups[ $key ]['title'] = $item ? $item['speech_title'] : '';
			}
			// Matches TMMT_Results::purge_old_feedback(): audience and evaluator feedback go some days after it was given.
			if ( in_array( $r['kind'], array( 'audience', 'evaluation' ), true ) ) {
				$at = strtotime( $r['created_at'] ) + tmmt_feedback_keep_days_for( $r['tm_id'] ) * DAY_IN_SECONDS;
				$groups[ $key ]['purge'] = null === $groups[ $key ]['purge'] ? $at : min( $groups[ $key ]['purge'], $at );
			}
			// Feedback from a named role holder says who gave it; audience feedback stays anonymous.
			$from = 'evaluation' === $r['kind'] && '' !== $r['giver_name'] ? $r['giver_name'] : ( 'general' === $r['kind'] ? __( 'General Evaluator', 'tm-meeting-tools' ) : '' );
			if ( 'general' === $r['kind'] ) {
				$r['body'] = TMMT_Ratings::ge_text( $r );
			}
			foreach ( array( 'went_well' => 'great', 'potential' => 'pot', 'body' => 'notes' ) as $field => $bucket ) {
				if ( '' !== trim( $r[ $field ] ) ) {
					$groups[ $key ][ $bucket ][] = array(
						'text' => trim( $r[ $field ] ),
						'from' => $from,
					);
				}
			}
		}
		$titles = array(
			'great' => __( 'Did great', 'tm-meeting-tools' ),
			'pot'   => __( 'Potential', 'tm-meeting-tools' ),
			'notes' => __( 'Notes', 'tm-meeting-tools' ),
		);
		echo '<div class="tmmt-feedback-list">';
		foreach ( $groups as $g ) {
			echo '<article class="tmmt-fb">';
			echo '<header><strong>' . esc_html( $g['name'] ) . '</strong>' . ( '' !== $g['title'] ? ': ' . esc_html( $g['title'] ) : '' ) . ' <span class="tmmt-muted">' . esc_html( $g['date'] ) . '</span>';
			if ( $g['purge'] ) {
				// created_at is site time, so format it as such (no timezone shift).
				/* translators: %s: date, e.g. 2 December 2026. */
				echo '<br><span class="tmmt-muted">' . esc_html( sprintf( __( 'Will automatically be deleted on %s', 'tm-meeting-tools' ), date_i18n( get_option( 'date_format' ), $g['purge'] ) ) ) . '</span>';
			}
			echo '</header>';
			foreach ( $titles as $bucket => $title ) {
				if ( ! $g[ $bucket ] ) {
					continue;
				}
				echo '<p><em>' . esc_html( $title ) . ':</em></p><ul>';
				foreach ( $g[ $bucket ] as $entry ) {
					echo '<li>' . nl2br( esc_html( $entry['text'] ) );
					if ( '' !== $entry['from'] ) {
						/* translators: %s: who gave the feedback. */
						echo ' <span class="tmmt-muted">' . esc_html( sprintf( __( '(from %s)', 'tm-meeting-tools' ), $entry['from'] ) ) . '</span>';
					}
					echo '</li>';
				}
				echo '</ul>';
			}
			echo '</article>';
		}
		echo '</div>';
	}
}
