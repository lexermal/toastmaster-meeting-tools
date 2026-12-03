<?php
/**
 * Progress of one member on one Pathways path, from the speeches they gave at meetings (live and
 * imported) and the built-in structure (TMMT_Pathways). Pure: no database access, so it is easy to test.
 *
 * A project counts as done when it is in the speech list; a multi-part project ("Name - 1", "Name - 2")
 * when all its parts are. Education series presentations are their own workbook in easy-Speak, so they
 * fill the series slots of the path in date order (level 3 first). Base Camp completion is not known here.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Path progress calculation.
 */
class TMMT_Path_Progress {

	/**
	 * Calculates the progress on a path.
	 *
	 * @param string  $path_id  Path (TMMT_Pathways::paths() key).
	 * @param array[] $speeches All of the member's speeches: path (workbook name), project (as recorded), date (Y-m-d).
	 * @return array|null path, name, levels (level => [slots, complete, completed_on]), current_level (null when
	 *                    the path is done), levels_complete, next (level, name, kind, part, options) or null,
	 *                    speeches (count in this path), last_speech, other (projects not in the structure).
	 *                    Slot: name, kind, parts, parts_done (int[]), done, date, options.
	 */
	public static function calculate( $path_id, $speeches ) {
		$structure = TMMT_Pathways::structure( $path_id );
		if ( ! $structure ) {
			return null;
		}
		usort( $speeches, static fn( $a, $b ) => strcmp( (string) $a['date'], (string) $b['date'] ) );
		$done   = array();
		$series = array();
		$count  = 0;
		$last   = null;
		foreach ( $speeches as $s ) {
			list( $name, $part ) = TMMT_Pathways::parse_project( $s['project'] );
			$own                 = TMMT_Pathways::path_id( $s['path'] ) === $path_id;
			$series_key          = TMMT_Pathways::series_key( $s['path'] );
			if ( ! $series_key && $own ) {
				$series_key = TMMT_Pathways::series_key( $name );
			}
			if ( $series_key ) {
				$series[ $series_key ][] = $s['date'];
				continue;
			}
			if ( ! $own ) {
				continue;
			}
			++$count;
			$last = $s['date'];
			if ( ! isset( $done[ $name ] ) ) {
				$done[ $name ] = array(
					'parts' => array(),
					'whole' => false,
					'date'  => $s['date'],
				);
			}
			if ( null === $part ) {
				$done[ $name ]['whole'] = true;
			} else {
				$done[ $name ]['parts'][ $part ] = true;
			}
			$done[ $name ]['date'] = $s['date'];
		}

		$used   = array();
		$levels = array();
		foreach ( $structure as $level => $slots ) {
			foreach ( $slots as $i => $slot ) {
				$slots[ $i ] = self::fill_slot( $slot, $done, $series, $used );
			}
			$complete         = ! in_array( false, wp_list_pluck( $slots, 'done' ), true );
			$levels[ $level ] = array(
				'slots'        => $slots,
				'complete'     => $complete,
				'completed_on' => $complete ? max( wp_list_pluck( $slots, 'date' ) ) : null,
			);
		}

		$current = null;
		foreach ( $levels as $level => $l ) {
			if ( ! $l['complete'] ) {
				$current = $level;
				break;
			}
		}
		return array(
			'path'            => $path_id,
			'name'            => TMMT_Pathways::paths()[ $path_id ],
			'levels'          => $levels,
			'current_level'   => $current,
			'levels_complete' => count( array_filter( wp_list_pluck( $levels, 'complete' ) ) ),
			'next'            => $current ? self::next( $current, $levels[ $current ]['slots'] ) : null,
			'speeches'        => $count,
			'last_speech'     => $last,
			'other'           => array_values( array_diff( array_keys( $done ), array_keys( $used ) ) ),
		);
	}

	/**
	 * Fills one slot from what was done. Each done project and each series presentation is used once.
	 *
	 * @param array $slot   Slot from the structure.
	 * @param array $done   Name => parts, whole, date.
	 * @param array $series Series key => dates (consumed).
	 * @param array $used   Names already used (updated).
	 * @return array Slot with parts_done, done, date.
	 */
	private static function fill_slot( $slot, $done, &$series, &$used ) {
		$slot += array(
			'parts_done' => array(),
			'done'       => false,
			'date'       => null,
		);
		if ( TMMT_Pathways::EDUCATION === $slot['kind'] ) {
			$key = TMMT_Pathways::series_key( $slot['name'] );
			if ( ! empty( $series[ $key ] ) ) {
				$slot['done']       = true;
				$slot['parts_done'] = array( 1 );
				$slot['date']       = array_shift( $series[ $key ] );
			}
			return $slot;
		}
		$candidates = TMMT_Pathways::ELECTIVE === $slot['kind'] ? $slot['options'] : array( $slot['name'] );
		// For an elective slot a finished elective wins over a half-done one.
		$best = null;
		foreach ( $candidates as $name ) {
			if ( ! isset( $done[ $name ] ) || isset( $used[ $name ] ) ) {
				continue;
			}
			$state = self::parts_state( $name, $slot['parts'], $done[ $name ] );
			if ( ! $best || ( $state['done'] && ! $best['done'] ) ) {
				$best = $state + array( 'name' => $name );
			}
		}
		if ( $best ) {
			$used[ $best['name'] ] = true;
			if ( TMMT_Pathways::ELECTIVE === $slot['kind'] ) {
				$slot['name'] = $best['name'];
			}
			$slot['parts']      = $best['parts'];
			$slot['parts_done'] = $best['parts_done'];
			$slot['done']       = $best['done'];
			$slot['date']       = $best['done'] ? $best['date'] : null;
		}
		return $slot;
	}

	/**
	 * Whether a (possibly multi-part) project is done. A "- N" suffix means the project has parts: it needs
	 * at least 2, and every part up to the highest one seen.
	 *
	 * @param string $name  Project.
	 * @param int    $parts Known parts.
	 * @param array  $d     parts, whole, date.
	 * @return array parts, parts_done, done, date.
	 */
	private static function parts_state( $name, $parts, $d ) {
		unset( $name );
		$seen = array_keys( $d['parts'] );
		sort( $seen );
		if ( $d['whole'] && ! $seen ) {
			return array(
				'parts'      => $parts,
				'parts_done' => range( 1, $parts ),
				'done'       => true,
				'date'       => $d['date'],
			);
		}
		$need = max( $parts, $seen ? max( $seen ) : 1, $seen ? 2 : 1 );
		$done = ! array_diff( range( 1, $need ), $seen );
		return array(
			'parts'      => $need,
			'parts_done' => $seen,
			'done'       => $done,
			'date'       => $d['date'],
		);
	}

	/**
	 * Next project in a level: the first slot not done, with the part to do next.
	 *
	 * @param int     $level Level.
	 * @param array[] $slots Filled slots.
	 * @return array|null level, name (null for an open elective), kind, part, options.
	 */
	private static function next( $level, $slots ) {
		foreach ( $slots as $slot ) {
			if ( $slot['done'] ) {
				continue;
			}
			$part = 1;
			while ( in_array( $part, $slot['parts_done'], true ) ) {
				++$part;
			}
			return array(
				'level'   => $level,
				'name'    => $slot['name'],
				'kind'    => TMMT_Pathways::ELECTIVE === $slot['kind'] && $slot['name'] ? TMMT_Pathways::kind( $slot['name'] ) : $slot['kind'],
				'part'    => $slot['parts'] > 1 || $slot['parts_done'] ? $part : null,
				'options' => $slot['name'] ? array() : $slot['options'],
			);
		}
		return null;
	}

	/**
	 * Parts still to give up to and including a level (an open elective slot counts as one).
	 *
	 * @param array $progress From calculate().
	 * @param int   $level    Level 1-5.
	 * @return int
	 */
	public static function items_left( $progress, $level ) {
		$left = 0;
		foreach ( $progress['levels'] as $l => $data ) {
			if ( $l > $level ) {
				break;
			}
			foreach ( $data['slots'] as $slot ) {
				if ( ! $slot['done'] ) {
					$left += max( 1, $slot['parts'] - count( $slot['parts_done'] ) );
				}
			}
		}
		return $left;
	}
}
