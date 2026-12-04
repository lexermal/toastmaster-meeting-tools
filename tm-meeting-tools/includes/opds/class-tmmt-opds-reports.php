<?php
/**
 * The four report books (Timekeeper, Grammarian, Speech Evaluator, General Evaluator), with the same
 * data the live reports on the meeting page show. The rules are PHP ports of the JS report views;
 * each method names the JS function it mirrors, so a change on one side reminds you of the other.
 *
 * A book is: title, author, language, pages. A page is a heading and blocks; a block is an optional
 * bold line ('b') and an optional text ('t', newlines kept).
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Report books.
 */
class TMMT_OPDS_Reports {

	/** Rows per page: one page must fit an e-ink screen at a large font without scrolling. */
	const PER_PAGE = 5;

	/**
	 * Everything the reports need, loaded once per request.
	 *
	 * @param array $meeting Meeting with agenda.
	 * @return array
	 */
	public static function context( $meeting ) {
		$data    = TMMT_Results::full_report( array( 'meeting_id' => $meeting['id'] ) );
		$timings = array();
		foreach ( $data['timings'] as $t ) {
			if ( $t['agenda_item_id'] ) {
				$timings[ $t['agenda_item_id'] ] = $t['duration_sec'];
			}
		}
		return array(
			'meeting'  => $meeting,
			'timings'  => $timings,
			'fillers'  => $data['filler_counts'],
			'feedback' => $data['feedback'],
			'roles'    => TMMT_Roles::all(),
		);
	}

	/**
	 * The report roles on the agenda that have a person: one entry each, every Speech Evaluator on
	 * their own. Matched by label like the JS tools, because role names are free text; for the
	 * single roles the last match is the report (earlier ones are introductions).
	 *
	 * @param array $ctx Context.
	 * @return array[] kind, item, slug, role, title (the report name the web app shows).
	 */
	public static function entries( $ctx ) {
		$agenda = array_values( array_filter( $ctx['meeting']['agenda'], static fn( $i ) => '' !== trim( $i['person_name'] ) ) );
		$last   = static function ( $pattern, $not = null ) use ( $agenda ) {
			$hits = array_filter( $agenda, static fn( $i ) => preg_match( $pattern, $i['label'] ) && ( ! $not || ! preg_match( $not, $i['label'] ) ) );
			return $hits ? end( $hits ) : null;
		};
		$out  = array();
		$add  = static function ( $kind, $item, $slug, $role, $title ) use ( &$out ) {
			if ( $item ) {
				$out[] = array(
					'kind'  => $kind,
					'item'  => $item,
					'slug'  => $slug,
					'role'  => $role,
					'title' => $title,
				);
			}
		};
		// Titles are the headings of the live reports on the meeting page.
		$add( 'timer', $last( '/timekeeper|timer/i' ), 'timekeeper', __( 'Timekeeper', 'tm-meeting-tools' ), __( 'Timing report', 'tm-meeting-tools' ) );
		$add( 'grammarian', $last( '/grammarian|ah-counter/i' ), 'grammarian', __( 'Grammarian', 'tm-meeting-tools' ), __( 'Ah-Counter report', 'tm-meeting-tools' ) );
		$speakers = array_values( array_filter( $ctx['meeting']['agenda'], static fn( $i ) => 'speech' === $i['category'] && '' !== $i['person_name'] ) );
		foreach ( TMMT_OPDS_Agenda::evaluators( $ctx['meeting']['agenda'] ) as $n => $item ) {
			if ( '' !== trim( $item['person_name'] ) ) {
				/* translators: %d: evaluator number. */
				$role = sprintf( __( 'Speech Evaluator %d', 'tm-meeting-tools' ), $n + 1 );
				/* translators: %s: speaker. */
				$add( 'evaluator', $item, 'speech-evaluator-' . ( $n + 1 ), $role, isset( $speakers[ $n ] ) ? sprintf( __( 'Speech evaluation for %s', 'tm-meeting-tools' ), $speakers[ $n ]['person_name'] ) : $role );
			}
		}
		$add( 'ge', $last( '/general evaluator/i' ), 'general-evaluator', __( 'General Evaluator', 'tm-meeting-tools' ), __( 'General Evaluator report', 'tm-meeting-tools' ) );
		return $out;
	}

	/**
	 * Builds one book.
	 *
	 * @param array $ctx   Context.
	 * @param array $entry Entry from entries().
	 * @return array
	 */
	public static function build( $ctx, $entry ) {
		$m     = $ctx['meeting'];
		$lines = array( array( 'b' => $entry['role'] . ': ' . $entry['item']['person_name'] ), array( 't' => date_i18n( 'l j F Y', strtotime( $m['date'] ) ) . ' · ' . $m['time'] ) );
		if ( '' !== $m['theme'] ) {
			$lines[] = array( 't' => $m['theme'] );
		}
		$cover = array(
			'heading' => $entry['title'],
			'blocks'  => $lines,
		);
		$fn    = array(
			'timer'      => 'timer',
			'grammarian' => 'grammarian',
			'evaluator'  => 'evaluator',
			'ge'         => 'general_evaluator',
		)[ $entry['kind'] ];
		$pages = self::$fn( $ctx, $entry );
		if ( ! $pages ) {
			$pages = array(
				array(
					'heading' => __( 'Nothing recorded yet', 'tm-meeting-tools' ),
					'blocks'  => array(),
				),
			);
		}
		return array(
			'title'    => $entry['title'],
			// The person who presents the report at the meeting.
			'author'   => $entry['item']['person_name'],
			'language' => get_bloginfo( 'language' ),
			'pages'    => array_merge( array( $cover ), $pages ),
		);
	}

	/**
	 * Timing report. Mirrors timer.js renderReport(): every timed agenda item except the Table
	 * Topics Master, grouped by agenda section, the verdict against the item's current window.
	 *
	 * @param array $ctx Context.
	 * @return array[] Pages.
	 */
	private static function timer( $ctx ) {
		$agenda  = $ctx['meeting']['agenda'];
		$items   = array_values( array_filter( $agenda, static fn( $i ) => $i['timed'] && ! TMMT_OPDS_Agenda::is_tt_master( $i, $ctx['roles'] ) ) );
		$pages   = array();
		$counts  = array_fill_keys( array( 'within', 'under', 'over', 'not_timed', 'guest' ), 0 );
		foreach ( TMMT_OPDS_Agenda::sections( $agenda, $items ) as $group ) {
			$rows = array();
			foreach ( $group['items'] as $i ) {
				$time = isset( $ctx['timings'][ $i['id'] ] ) ? (int) $ctx['timings'][ $i['id'] ] : null;
				// Guests are timed but not rated: their result just says Guest.
				$verdict = null === $time ? 'not_timed' : ( $i['is_guest'] ? 'guest' : tmmt_timing_verdict( $time, $i['green_sec'], $i['red_sec'] ) );
				++$counts[ $verdict ];
				// A break has nobody assigned; show its name instead of "Open".
				$who    = 'break' === $i['category'] && '' === $i['person_name'] ? $i['label'] : ( '' !== $i['person_name'] ? $i['person_name'] . ', ' . $i['label'] : __( 'Open', 'tm-meeting-tools' ) . ', ' . $i['label'] );
				$result = null === $time ? '-' : TMMT_Report_View::verdict_label( $verdict ) . ' (' . tmmt_format_time( $time ) . ')';
				$rows[] = array(
					'b' => $who,
					/* translators: 1: result, 2: green time, 3: red time. */
					't' => sprintf( __( '%1$s · %2$s to %3$s', 'tm-meeting-tools' ), $result, tmmt_format_time( $i['green_sec'] ), tmmt_format_time( $i['red_sec'] ) ),
				);
			}
			$pages = array_merge( $pages, self::paginate( $group['label'], $rows ) );
		}
		$total   = count( $items ) - $counts['not_timed'];
		$summary = array();
		foreach ( $counts as $verdict => $n ) {
			if ( $n ) {
				$summary[] = array( 't' => TMMT_Report_View::verdict_label( $verdict ) . ': ' . $n );
			}
		}
		if ( $total ) {
			$pages[] = array(
				'heading' => __( 'Summary', 'tm-meeting-tools' ),
				'blocks'  => $summary,
			);
		}
		return $total ? $pages : array();
	}

	/**
	 * Ah-Counter report. Mirrors ah-counter.js speakers() and report(): people with a speaking slot
	 * up to the Ah-Counter's report (guests not counted), grouped by person, the top two filler words,
	 * the Word of the Day count and the Grammarian's two notes.
	 *
	 * @param array $ctx Context.
	 * @return array[] Pages.
	 */
	private static function grammarian( $ctx ) {
		$agenda = $ctx['meeting']['agenda'];
		$wotd   = $ctx['meeting']['word_of_day'];
		$cut    = count( $agenda );
		foreach ( $agenda as $n => $i ) {
			if ( preg_match( '/ah-counter/i', $i['label'] ) ) {
				$cut = $n;
			}
		}
		$speakers = array_filter( array_slice( $agenda, 0, $cut ), static fn( $i ) => '' !== $i['person_name'] && $i['red_sec'] > 0 && ! $i['is_guest'] );
		$records  = array();
		foreach ( $ctx['fillers'] as $f ) {
			if ( $f['agenda_item_id'] ) {
				$records[ $f['agenda_item_id'] ] = $f;
			}
		}
		$people = array();
		foreach ( $speakers as $i ) {
			$people[ $i['person_name'] ][] = $i;
		}
		$pages = array();
		$uses  = 0;
		$any   = false;
		foreach ( $people as $name => $items ) {
			$blocks = array();
			foreach ( $items as $i ) {
				$r      = isset( $records[ $i['id'] ] ) ? $records[ $i['id'] ] : null;
				$counts = $r ? $r['counts'] : array();
				$any    = $any || (bool) $r;
				$text   = array( __( 'Top filler words', 'tm-meeting-tools' ) . ': ' . self::top_fillers( $counts ) );
				if ( '' !== $wotd ) {
					$n      = isset( $counts[ $wotd ] ) ? (int) $counts[ $wotd ] : 0;
					$uses  += $n;
					$text[] = $wotd . ': ' . ( $n ? $n : '-' );
				}
				if ( $r && '' !== trim( $r['expressions'] ) ) {
					$text[] = __( 'Expressions:', 'tm-meeting-tools' ) . ' ' . trim( $r['expressions'] );
				}
				if ( $r && '' !== trim( $r['to_improve'] ) ) {
					$text[] = __( 'To improve:', 'tm-meeting-tools' ) . ' ' . trim( $r['to_improve'] );
				}
				$blocks[] = array(
					'b' => $i['label'],
					't' => implode( "\n", $text ),
				);
			}
			$pages = array_merge( $pages, self::paginate( $name, $blocks, 3 ) );
		}
		if ( ! $any ) {
			return array();
		}
		if ( '' !== $wotd ) {
			array_unshift(
				$pages,
				array(
					'heading' => __( 'Word of the Day', 'tm-meeting-tools' ),
					/* translators: %d: how often the Word of the Day was used. */
					'blocks'  => array( array( 'b' => $wotd ), array( 't' => sprintf( _n( 'Used %d time', 'Used %d times', $uses, 'tm-meeting-tools' ), $uses ) ) ),
				)
			);
		}
		return $pages;
	}

	/**
	 * The evaluation this Speech Evaluator saved. Mirrors speech-evaluator.js evaluatorFor(): the nth
	 * evaluator on the agenda evaluates the nth speaker. Falls back to the evaluation they signed with
	 * their name. The saved text is the form as text (asText()): blocks split by a blank line,
	 * "Criterion: Level (definition)" with the comment under it; one block per page.
	 *
	 * @param array $ctx   Context.
	 * @param array $entry Entry.
	 * @return array[] Pages.
	 */
	private static function evaluator( $ctx, $entry ) {
		$agenda   = $ctx['meeting']['agenda'];
		$speakers = array_values( array_filter( $agenda, static fn( $i ) => 'speech' === $i['category'] && '' !== $i['person_name'] ) );
		$n        = array_search( $entry['item']['id'], wp_list_pluck( TMMT_OPDS_Agenda::evaluators( $agenda ), 'id' ), true );
		$speech   = false !== $n && isset( $speakers[ $n ] ) ? $speakers[ $n ] : null;
		// Same "about" value TMMT_Results::save_speech_evaluation() stores, which tells these apart from feedback form entries.
		$about = __( 'Speech evaluation', 'tm-meeting-tools' );
		$evals = array_values( array_filter( $ctx['feedback'], static fn( $f ) => 'evaluation' === $f['kind'] && $about === $f['about'] ) );
		$found = null;
		foreach ( $evals as $f ) {
			if ( $speech && $f['agenda_item_id'] === $speech['id'] ) {
				$found = $f;
			}
		}
		foreach ( $found ? array() : $evals as $f ) {
			if ( $f['giver_name'] === $entry['item']['person_name'] ) {
				$found = $f;
			}
		}
		if ( ! $found ) {
			return array();
		}
		$title_prefix = __( 'Speech title', 'tm-meeting-tools' ) . ': ';
		$intro        = array( array( 'b' => $found['person_name'] ) );
		$pages        = array();
		foreach ( preg_split( "/\n\s*\n/", trim( $found['body'] ) ) as $block ) {
			$block = trim( $block );
			if ( 0 === strpos( $block, $title_prefix ) ) {
				$intro[] = array( 't' => substr( $block, strlen( $title_prefix ) ) );
				continue;
			}
			$lines = explode( "\n", $block );
			$first = array_shift( $lines );
			$colon = strpos( $first, ':' );
			// "Try this next time:" has its text on the next line; criteria have the level after the colon.
			$head = false === $colon ? $first : substr( $first, 0, $colon );
			$rest = false === $colon ? '' : trim( substr( $first, $colon + 1 ) );
			$text = trim( $rest . ( $rest && $lines ? "\n\n" : '' ) . implode( "\n", $lines ) );
			$pages[] = array(
				'heading' => $head,
				'blocks'  => '' === $text ? array() : array( array( 't' => $text ) ),
			);
		}
		array_unshift(
			$pages,
			array(
				'heading' => __( 'Speech', 'tm-meeting-tools' ),
				'blocks'  => $intro,
			)
		);
		return $pages;
	}

	/**
	 * General Evaluator report. Mirrors general-evaluator.js ordered(), itemsFor() and report(): every
	 * topic in agenda order, who it is about, the notes. Topics without notes share one last page.
	 *
	 * @param array $ctx Context.
	 * @return array[] Pages.
	 */
	private static function general_evaluator( $ctx ) {
		$agenda = $ctx['meeting']['agenda'];
		$labels = tmmt_ge_topics();
		$notes  = array_values( wp_list_filter( $ctx['feedback'], array( 'kind' => 'general' ) ) );
		$topics = array();
		foreach ( $labels as $key => $label ) {
			if ( 'evaluator' !== $key ) {
				$topics[] = array(
					'key'   => $key,
					'label' => $label,
					'item'  => null,
				);
				continue;
			}
			foreach ( TMMT_OPDS_Agenda::evaluators( $agenda ) as $i ) {
				if ( '' !== $i['person_name'] ) {
					$topics[] = array(
						'key'   => $key,
						'label' => $label,
						'item'  => $i['id'],
					);
				}
			}
		}
		$at = static function ( $t ) use ( $agenda ) {
			// Setup comes before everything; Closing and the overall impression after it, in that order.
			if ( 'setup' === $t['key'] ) {
				return -PHP_INT_MAX;
			}
			if ( 'closing' === $t['key'] || 'overall' === $t['key'] ) {
				return PHP_INT_MAX;
			}
			$items = TMMT_OPDS_Agenda::ge_items( $agenda, $t['key'], $t['item'] );
			return $items ? $items[0]['position'] : PHP_INT_MAX;
		};
		// usort is stable (PHP 8), so topics at the same place keep the configured order like the JS sort.
		usort( $topics, static fn( $a, $b ) => $at( $a ) <=> $at( $b ) );
		$pages = array();
		$empty = array();
		foreach ( $topics as $t ) {
			$who  = implode( ', ', array_unique( array_filter( wp_list_pluck( TMMT_OPDS_Agenda::ge_items( $agenda, $t['key'], $t['item'] ), 'person_name' ) ) ) );
			$text = '';
			foreach ( $notes as $n ) {
				if ( $n['about'] === $t['label'] && ( ! $t['item'] || $n['agenda_item_id'] === $t['item'] ) ) {
					$text = TMMT_Ratings::ge_text( $n );
				}
			}
			if ( '' === $text ) {
				$empty[] = array( 't' => $t['label'] . ( '' !== $who ? ' (' . $who . ')' : '' ) );
				continue;
			}
			$pages[] = array(
				'heading' => $t['label'],
				'blocks'  => array_values( array_filter( array( '' !== $who ? array( 'b' => $who ) : null, array( 't' => $text ) ) ) ),
			);
		}
		if ( ! $pages ) {
			return array();
		}
		return array_merge( $pages, self::paginate( __( 'No notes', 'tm-meeting-tools' ), $empty, 8 ) );
	}

	/**
	 * "11x um, 4x like": the two most used filler words, or "-". Mirrors ah-counter.js summary().
	 *
	 * @param array $counts Word => count.
	 * @return string
	 */
	private static function top_fillers( $counts ) {
		$words = array_values( array_filter( tmmt_filler_words(), static fn( $w ) => ! empty( $counts[ $w ] ) ) );
		// Stable sort: ties keep the filler word order, as in the JS.
		usort( $words, static fn( $a, $b ) => $counts[ $b ] <=> $counts[ $a ] );
		$top = array_map( static fn( $w ) => $counts[ $w ] . 'x ' . $w, array_slice( $words, 0, 2 ) );
		return $top ? implode( ', ', $top ) : '-';
	}

	/**
	 * Splits blocks over pages of a few blocks each, all with the same heading.
	 *
	 * @param string $heading Heading.
	 * @param array  $blocks  Blocks.
	 * @param int    $per     Blocks per page.
	 * @return array[]
	 */
	private static function paginate( $heading, $blocks, $per = self::PER_PAGE ) {
		return array_map(
			static fn( $chunk ) => array(
				'heading' => $heading,
				'blocks'  => $chunk,
			),
			array_chunk( $blocks, $per )
		);
	}
}
