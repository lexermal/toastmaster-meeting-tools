<?php
/**
 * "Export data" on the Your meetings card: the member's own meetings as CSV, one row per meeting and one
 * value per column (&export=meetings on the progress page, so the personal link is the only key to it).
 * A meeting with two speeches or Table Topics answers lists both in the cell, separated by "; ".
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * CSV export of the member's meetings.
 */
class TMMT_Progress_Export {

	/**
	 * Sends the file and ends the request.
	 *
	 * @param array $member Member (only ever the owner of the link).
	 */
	public static function send( $member ) {
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="my-meetings-' . current_time( 'Y-m-d' ) . '.csv"' );
		$out = fopen( 'php://output', 'w' );
		// Byte order mark: without it Excel reads "Malmö" wrong.
		fwrite( $out, "\xEF\xBB\xBF" );
		foreach ( self::table( $member ) as $row ) {
			fputcsv( $out, array_map( array( __CLASS__, 'cell' ), $row ), ',', '"', '' );
		}
		fclose( $out );
		exit;
	}

	/**
	 * A value for a cell. Text typed by people must not run as a formula in a spreadsheet.
	 *
	 * @param mixed $v Value.
	 * @return string
	 */
	private static function cell( $v ) {
		$v = (string) $v;
		return '' !== $v && ! is_numeric( $v ) && false !== strpos( "=+-@\t\r", $v[0] ) ? "'" . $v : $v;
	}

	/**
	 * Header row, then one row per meeting, newest first.
	 *
	 * @param array $member Member.
	 * @return array[]
	 */
	public static function table( $member ) {
		$columns = self::columns();
		$table   = array( array_values( $columns ) );
		foreach ( TMMT_Progress_Meetings::meetings( $member['tm_id'] ) as $m ) {
			$values = self::values( $member, $m );
			$row    = array();
			foreach ( array_keys( $columns ) as $key ) {
				$row[] = isset( $values[ $key ] ) ? implode( '; ', $values[ $key ] ) : '';
			}
			$table[] = $row;
		}
		return $table;
	}

	/**
	 * Column key => heading.
	 *
	 * @return array<string,string>
	 */
	private static function columns() {
		$cols = array(
			'date'  => 'Date',
			'theme' => 'Theme',
			'roles' => 'Roles',
		);
		foreach ( TMMT_Role_Ladder::labels() as $role => $label ) {
			if ( ! in_array( $role, array( 'speaker', 'table_topic', 'general_evaluator' ), true ) ) {
				$cols[ 'stars_' . $role ] = $label . ' stars';
			}
		}
		$cols += array(
			'title'     => 'Speech title',
			'project'   => 'Project',
			'sp_time'   => 'Speech time (seconds)',
			'sp_timing' => 'Speech timing',
			'evaluator' => 'Evaluator name',
		);
		foreach ( array(
			'ev' => 'Evaluator',
			'au' => 'Audience',
		) as $key => $source ) {
			foreach ( TMMT_Ratings::criteria() as $c => $label ) {
				$cols[ $key . '_' . $c ] = $source . ' ' . $label;
			}
		}
		$cols += array(
			'tip'       => 'Evaluator tip',
			'great'     => 'Audience: great',
			'potential' => 'Audience: potential',
		);
		foreach ( array(
			'sp' => 'Speech',
			'tt' => 'Table Topics',
		) as $key => $kind ) {
			if ( 'tt' === $key ) {
				$cols['tt_time']   = 'Table Topics time (seconds)';
				$cols['tt_timing'] = 'Table Topics timing';
			}
			$cols[ $key . '_rate' ]  = $kind . ' filler words per minute';
			$cols[ $key . '_total' ] = $kind . ' filler words';
			foreach ( tmmt_filler_words() as $word ) {
				$cols[ $key . '_w_' . $word ] = $kind . ' "' . $word . '"';
			}
		}
		$cols['ge_notes'] = 'General Evaluator notes';
		return $cols;
	}

	/**
	 * The values of one meeting.
	 *
	 * @param array $member Member.
	 * @param array $m      From TMMT_Progress_Meetings::meetings().
	 * @return array<string,array> column key => values.
	 */
	private static function values( $member, $m ) {
		$v       = array(
			'date'  => array( $m['date'] ),
			'roles' => $m['what'],
		);
		$meeting = TMMT_Meetings::get( $m['meeting_id'], false );
		if ( ! $meeting ) {
			return $v;
		}
		$v['theme'] = array( $meeting['theme'] );
		$mine       = TMMT_Recap_Builder::mine( $meeting, $member['tm_id'] );
		$cats       = array_column( TMMT_Meetings::items( $meeting['id'] ), 'category', 'id' );

		$labels = TMMT_Role_Ladder::labels();
		$given  = TMMT_Ratings::ge_role_ratings( $member['tm_id'], array_keys( array_intersect( $labels, $m['what'] ) ) );
		foreach ( $given as $role => $by_date ) {
			if ( isset( $by_date[ $m['date'] ] ) ) {
				$v[ 'stars_' . $role ] = array( round( $by_date[ $m['date'] ], 1 ) );
			}
		}

		$speeches = array();
		foreach ( $mine['items'] as $i ) {
			if ( 'speech' !== $i['category'] ) {
				continue;
			}
			$speeches[ $i['id'] ] = true;
			$v['title'][]         = (string) $i['speech_title'];
			$v['project'][]       = (string) $i['project'];
			$r                    = TMMT_Member_Data::ratings( $i['id'] );
			if ( '' !== $r['evaluator_name'] ) {
				$v['evaluator'][] = $r['evaluator_name'];
			}
			foreach ( array(
				'ev' => $r['evaluator'],
				'au' => $r['audience'],
			) as $key => $ratings ) {
				foreach ( (array) $ratings as $c => $n ) {
					$v[ $key . '_' . $c ][] = $n;
				}
			}
			if ( '' !== $r['tip'] ) {
				$v['tip'][] = $r['tip'];
			}
		}

		// Same split as on the page: a speech's records carry its agenda line, Table Topics ones a table topic line or none.
		$kind = static function ( $row ) use ( $speeches, $cats ) {
			$id = $row['agenda_item_id'];
			if ( isset( $speeches[ $id ] ) ) {
				return 'sp';
			}
			return ! $id || 'table_topic' === ( $cats[ $id ] ?? '' ) ? 'tt' : '';
		};
		$time = array();
		foreach ( $mine['timings'] as $t ) {
			$k = $kind( $t );
			if ( $k ) {
				$v[ $k . '_time' ][]   = $t['duration_sec'];
				$v[ $k . '_timing' ][] = (string) $t['verdict'];
				$time[ $k ][]          = $t['duration_sec'];
			}
		}
		$n = array();
		foreach ( $mine['fillers'] as $f ) {
			$k = $kind( $f );
			if ( ! $k ) {
				continue;
			}
			// Answers counted by name only have no agenda line: paired with the timings in order.
			$sec     = $time[ $k ][ $n[ $k ] ?? 0 ] ?? 0;
			$n[ $k ] = ( $n[ $k ] ?? 0 ) + 1;
			if ( $sec >= TMMT_Member_Data::MIN_TALK_SEC ) {
				$v[ $k . '_rate' ][] = round( $f['total'] / ( $sec / 60 ), 2 );
			}
			$v[ $k . '_total' ][] = (int) $f['total'];
			foreach ( tmmt_filler_words() as $word ) {
				$v[ $k . '_w_' . $word ][] = (int) ( $f['counts'][ $word ] ?? 0 );
			}
		}

		foreach ( $mine['feedback'] as $row ) {
			if ( 'audience' === $row['kind'] ) {
				if ( '' !== trim( $row['went_well'] ) ) {
					$v['great'][] = $row['went_well'];
				}
				if ( '' !== trim( $row['potential'] ) ) {
					$v['potential'][] = $row['potential'];
				}
			} elseif ( 'general' === $row['kind'] && '' !== trim( $row['body'] ) ) {
				$v['ge_notes'][] = $row['about'] . ': ' . $row['body'];
			}
		}
		return $v;
	}
}
