<?php
/**
 * Star ratings on the 8 criteria of the Toastmasters speech evaluation form, shared by the Speech
 * Evaluator (stored as JSON in feedback.ratings instead of plain text) and the audience form.
 *
 * Stored shape: {"criteria": {"clarity": 4, ...}, "comments": {"clarity": "..."}, "tip": "..."}.
 * The audience only sends criteria. 1 to 5 stars are the form's levels Developing ... Exemplary.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Ratings helpers.
 */
class TMMT_Ratings {

	/** The audience form's first group ("Rate impression"). */
	const FIRST = array( 'clarity', 'vocal_variety', 'gestures', 'comfort_level' );

	/** The audience form's second group ("Engagement"). */
	const ENGAGEMENT = array( 'eye_contact', 'audience_awareness', 'interest', 'well_supported' );

	/** Fewer ratings than this never show, so one person's rating can't be read off the result. */
	const MIN_AUDIENCE = 3;

	/**
	 * The criteria in the evaluation form's order. The one place their names are set: the audience form,
	 * reports, e-mails and the Speech Evaluator (via TMMT_CONFIG.criteria) all read them from here.
	 * Rename a criterion by changing its label only; the key is stored with every rating, so it stays.
	 *
	 * @return array<string,string> key => title.
	 */
	public static function criteria() {
		return array(
			'clarity'            => __( 'Clarity', 'tm-meeting-tools' ),
			'vocal_variety'      => __( 'Vocal Variety', 'tm-meeting-tools' ),
			'eye_contact'        => __( 'Eye Contact', 'tm-meeting-tools' ),
			'gestures'           => __( 'Gestures', 'tm-meeting-tools' ),
			'audience_awareness' => __( 'Audience Awareness', 'tm-meeting-tools' ),
			'comfort_level'      => __( 'Comfort Level', 'tm-meeting-tools' ),
			'interest'           => __( 'Interest', 'tm-meeting-tools' ),
			'well_supported'     => __( 'Well Supported', 'tm-meeting-tools' ),
		);
	}

	/**
	 * Plainer names for the audience form, which newcomers fill in. Only what that form shows: reports,
	 * e-mails and the Speech Evaluator keep the official names of criteria().
	 *
	 * @return array<string,string> key => title.
	 */
	public static function audience_labels() {
		return array_merge(
			self::criteria(),
			array(
				'clarity'            => __( 'Easy to follow', 'tm-meeting-tools' ),
				'comfort_level'      => __( 'Confident appearance', 'tm-meeting-tools' ),
				'gestures'           => __( 'Supportive gestures', 'tm-meeting-tools' ),
				'audience_awareness' => __( 'Connects with audience', 'tm-meeting-tools' ),
				'interest'           => __( 'Interesting topic', 'tm-meeting-tools' ),
				'well_supported'     => __( 'Strong examples', 'tm-meeting-tools' ),
			)
		);
	}

	/**
	 * The evaluation form's level names, by star count.
	 *
	 * @return array<int,string>
	 */
	public static function levels() {
		return array(
			1 => __( 'Developing', 'tm-meeting-tools' ),
			2 => __( 'Emerging', 'tm-meeting-tools' ),
			3 => __( 'Accomplished', 'tm-meeting-tools' ),
			4 => __( 'Excels', 'tm-meeting-tools' ),
			5 => __( 'Exemplary', 'tm-meeting-tools' ),
		);
	}

	/**
	 * Cleans submitted ratings: known criteria with 1 to 5 stars, comments and tip as text.
	 *
	 * @param mixed $raw       Submitted value (array or JSON string).
	 * @param bool  $with_text Keep comments and the tip (Speech Evaluator), or only stars (audience).
	 * @return array|null Null when nothing is left.
	 */
	public static function sanitize( $raw, $with_text ) {
		if ( is_string( $raw ) ) {
			$raw = json_decode( $raw, true );
		}
		if ( ! is_array( $raw ) ) {
			return null;
		}
		$out      = array( 'criteria' => array() );
		$criteria = isset( $raw['criteria'] ) && is_array( $raw['criteria'] ) ? $raw['criteria'] : array();
		foreach ( array_keys( self::criteria() ) as $key ) {
			$n = isset( $criteria[ $key ] ) ? (int) $criteria[ $key ] : 0;
			if ( $n >= 1 && $n <= 5 ) {
				$out['criteria'][ $key ] = $n;
			}
		}
		if ( $with_text ) {
			$out['comments'] = array();
			$comments        = isset( $raw['comments'] ) && is_array( $raw['comments'] ) ? $raw['comments'] : array();
			foreach ( array_keys( self::criteria() ) as $key ) {
				$text = isset( $comments[ $key ] ) ? trim( tmmt_clean_text( $comments[ $key ], 2000 ) ) : '';
				if ( '' !== $text ) {
					$out['comments'][ $key ] = $text;
				}
			}
			$out['tip'] = isset( $raw['tip'] ) ? trim( tmmt_clean_text( $raw['tip'], 2000 ) ) : '';
			if ( ! $out['comments'] && '' === $out['tip'] && ! $out['criteria'] ) {
				return null;
			}
			return $out;
		}
		return $out['criteria'] ? $out : null;
	}

	/**
	 * "★★★☆☆" for 3 of 5.
	 *
	 * @param int $n Stars.
	 * @return string
	 */
	public static function stars( $n ) {
		$n = max( 0, min( 5, (int) $n ) );
		return str_repeat( '★', $n ) . str_repeat( '☆', 5 - $n );
	}

	/**
	 * Stars for HTML: filled and empty stars styled apart, read out as "3 of 5 stars".
	 *
	 * @param int $n Stars.
	 * @return string
	 */
	public static function stars_html( $n ) {
		$n = max( 0, min( 5, (int) $n ) );
		/* translators: %d: number of stars, 1 to 5. */
		$label = sprintf( __( '%d of 5 stars', 'tm-meeting-tools' ), $n );
		return '<span class="tmmt-stars-view" role="img" aria-label="' . esc_attr( $label ) . '" title="' . esc_attr( $label ) . '"><span class="tmmt-star-on">' . str_repeat( '★', $n ) . '</span><span class="tmmt-star-off">' . str_repeat( '★', 5 - $n ) . '</span></span>';
	}

	/**
	 * Readable text of an evaluation, in the same layout speech-evaluator.js asText() writes (blocks
	 * separated by a blank line, "Criterion: stars level" with the comment below). Used when a caller
	 * sends only the JSON. The level definitions live in the JS only, so they are left out here.
	 *
	 * @param array  $ratings Sanitized ratings.
	 * @param string $title   Speech title, optional.
	 * @return string
	 */
	public static function evaluation_text( $ratings, $title = '' ) {
		$levels = self::levels();
		$blocks = array();
		if ( '' !== $title ) {
			$blocks[] = __( 'Speech title', 'tm-meeting-tools' ) . ': ' . $title;
		}
		foreach ( self::criteria() as $key => $label ) {
			$n    = isset( $ratings['criteria'][ $key ] ) ? $ratings['criteria'][ $key ] : 0;
			$note = isset( $ratings['comments'][ $key ] ) ? $ratings['comments'][ $key ] : '';
			if ( ! $n && '' === $note ) {
				continue;
			}
			$head     = $label . ': ' . ( $n ? self::stars( $n ) . ' ' . $levels[ $n ] : '-' );
			$blocks[] = '' !== $note ? $head . "\n" . $note : $head;
		}
		if ( ! empty( $ratings['tip'] ) ) {
			$blocks[] = __( 'Try this next time', 'tm-meeting-tools' ) . ":\n" . $ratings['tip'];
		}
		return implode( "\n\n", $blocks );
	}

	/**
	 * The General Evaluator's stars on one of their records (ratings {stars: 1-5}), 0 when not rated.
	 *
	 * @param array $row Feedback record of kind "general".
	 * @return int
	 */
	public static function ge_stars( $row ) {
		return isset( $row['ratings']['stars'] ) ? max( 0, min( 5, (int) $row['ratings']['stars'] ) ) : 0;
	}

	/**
	 * Stars and notes of a General Evaluator record as plain text, the stars on their own first line.
	 *
	 * @param array $row Feedback record of kind "general".
	 * @return string '' when it has neither.
	 */
	public static function ge_text( $row ) {
		$n = self::ge_stars( $row );
		return trim( ( $n ? self::stars( $n ) : '' ) . "\n" . trim( $row['body'] ) );
	}

	/**
	 * The General Evaluator's stars per role the member held, over time.
	 *
	 * @param string   $tm_id Member.
	 * @param string[] $held  Role keys the member's page lists.
	 * @return array<string,array> Role key => meeting date => stars (the average when a meeting has more than one).
	 */
	public static function ge_role_ratings( $tm_id, $held ) {
		global $wpdb;
		// Topic => role key. Setup, Meet and Greet, Opening, Break, Closing and Overall are no role in that list.
		$roles  = array(
			'toastmaster' => 'toastmaster',
			'ah_counter'  => 'ah_counter',
			'grammarian'  => 'grammarian',
			'timer'       => 'timekeeper',
			'tt_master'   => 'tt_master',
			'evaluator'   => 'evaluator',
		);
		$topics = array_flip( tmmt_ge_topics() );
		$table  = tmmt_table( 'feedback' );
		$m      = tmmt_table( 'meetings' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names only.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT x.about, x.ratings, m.meeting_date FROM $table x JOIN $m m ON m.id = x.meeting_id WHERE x.kind = 'general' AND x.tm_id = %s AND x.ratings IS NOT NULL ORDER BY m.meeting_date, x.id", $tm_id ), ARRAY_A );
		$by   = array();
		foreach ( $rows as $r ) {
			$topic = isset( $topics[ $r['about'] ] ) ? $topics[ $r['about'] ] : '';
			$n     = self::ge_stars( array( 'ratings' => json_decode( $r['ratings'], true ) ) );
			if ( ! $n || ! isset( $roles[ $topic ] ) ) {
				continue;
			}
			$role = $roles[ $topic ];
			// The combined "Grammarian and Ah-Counter" role is listed as Grammarian only.
			if ( 'ah_counter' === $role && ! in_array( $role, $held, true ) ) {
				$role = 'grammarian';
			}
			$by[ $role ][ $r['meeting_date'] ][] = $n;
		}
		return array_map( static fn( $dates ) => array_map( static fn( $v ) => array_sum( $v ) / count( $v ), $dates ), $by );
	}

	/**
	 * Median of the General Evaluator's stars per role the member held, one value per meeting. One rater, so it
	 * shows from the first rating.
	 *
	 * @param string   $tm_id Member.
	 * @param string[] $held  Role keys the member's page lists.
	 * @return array<string,int> Role key => stars.
	 */
	public static function ge_role_medians( $tm_id, $held ) {
		return array_map( static fn( $v ) => self::median( array_map( 'round', array_values( $v ) ), 1 ), self::ge_role_ratings( $tm_id, $held ) );
	}

	/**
	 * Median of whole-star ratings, or null below MIN_AUDIENCE ratings. With an even count the lower of
	 * the two middle values: a whole star that never flatters, and one 1 against one 5 can't move it.
	 *
	 * @param int[] $values Ratings.
	 * @return int|null
	 */
	public static function median( $values, $min = self::MIN_AUDIENCE ) {
		$values = array_values( array_map( 'intval', (array) $values ) );
		if ( count( $values ) < $min ) {
			return null;
		}
		sort( $values );
		return $values[ intdiv( count( $values ) - 1, 2 ) ];
	}

	/**
	 * Audience median per criterion over feedback records (TMMT_Results::format()); only audience rows count.
	 *
	 * @param array[] $rows Feedback records, e.g. all audience feedback for one speech.
	 * @return array<string,int> Only criteria with enough ratings.
	 */
	public static function audience_medians( $rows ) {
		$by = array();
		foreach ( $rows as $r ) {
			if ( 'audience' !== $r['kind'] || empty( $r['ratings']['criteria'] ) ) {
				continue;
			}
			foreach ( $r['ratings']['criteria'] as $key => $n ) {
				$by[ $key ][] = $n;
			}
		}
		$out = array();
		foreach ( array_keys( self::criteria() ) as $key ) {
			$m = isset( $by[ $key ] ) ? self::median( $by[ $key ] ) : null;
			if ( null !== $m ) {
				$out[ $key ] = $m;
			}
		}
		return $out;
	}

	/**
	 * Evaluator and audience stars side by side, never combined. Rows without either are left out;
	 * the number of audience ratings is not shown.
	 *
	 * @param array<string,int> $evaluator Evaluator stars per criterion.
	 * @param array<string,int> $audience  Audience medians per criterion.
	 * @return string HTML, '' when there is nothing to show.
	 */
	public static function table_html( $evaluator, $audience ) {
		if ( ! $evaluator && ! $audience ) {
			return '';
		}
		$cell = static fn( $list, $key ) => isset( $list[ $key ] ) ? self::stars_html( $list[ $key ] ) : '<span class="tmmt-muted">-</span>';
		$out  = '<table class="tmmt-ratings"><thead><tr><th scope="col">' . esc_html__( 'Criterion', 'tm-meeting-tools' ) . '</th><th scope="col">' . esc_html__( 'Evaluator', 'tm-meeting-tools' ) . '</th><th scope="col">' . esc_html__( 'Audience', 'tm-meeting-tools' ) . '</th></tr></thead><tbody>';
		foreach ( self::criteria() as $key => $label ) {
			if ( ! isset( $evaluator[ $key ] ) && ! isset( $audience[ $key ] ) ) {
				continue;
			}
			$out .= '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . $cell( $evaluator, $key ) . '</td><td>' . $cell( $audience, $key ) . '</td></tr>';
		}
		return $out . '</tbody></table>';
	}
}
