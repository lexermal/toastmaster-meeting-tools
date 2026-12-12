<?php
/**
 * Club offices (board roles) from easy-Speak's member list, pushed daily by the club manager with the
 * set-board-roles ability. easy-Speak is the source of truth, so they are read-only here. Stored per
 * member in members.club_roles as a JSON list.
 *
 * Office names are normalised to OFFICES in one place (normalize()). Names that are not in the map are
 * kept as easy-Speak spells them: the members list shows them, the reminders ignore them.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Board roles.
 */
class TMMT_Board_Roles {

	const OFFICES = array( 'President', 'VPE', 'VPM', 'VPPR', 'Secretary', 'Treasurer', 'SAA' );

	/**
	 * easy-Speak's office names (lower case, letters and digits only) => OFFICES. Not yet checked
	 * against the live roster (README "Board roles"): add a spelling here when the members list shows a
	 * chip that should be one of the offices.
	 *
	 * @return array<string,string>
	 */
	private static function map() {
		return array(
			'president'                    => 'President',
			'clubpresident'                => 'President',
			'vpe'                          => 'VPE',
			'vpeducation'                  => 'VPE',
			'vicepresidenteducation'       => 'VPE',
			'vicepresidentofeducation'     => 'VPE',
			'vpm'                          => 'VPM',
			'vpmembership'                 => 'VPM',
			'vicepresidentmembership'      => 'VPM',
			'vicepresidentofmembership'    => 'VPM',
			'vppr'                         => 'VPPR',
			'vppublicrelations'            => 'VPPR',
			'vicepresidentpublicrelations' => 'VPPR',
			'vicepresidentofpublicrelations' => 'VPPR',
			'secretary'                    => 'Secretary',
			'clubsecretary'                => 'Secretary',
			'treasurer'                    => 'Treasurer',
			'clubtreasurer'                => 'Treasurer',
			'saa'                          => 'SAA',
			'sergeantatarms'               => 'SAA',
		);
	}

	/**
	 * One easy-Speak office name to the fixed name, or the cleaned name when it is unknown. '' for
	 * easy-Speak's "Member" placeholder (people without an office).
	 *
	 * @param string $name As easy-Speak shows it.
	 * @return string
	 */
	public static function normalize( $name ) {
		$name = tmmt_clean_line( $name, 60 );
		$key  = preg_replace( '/[^a-z0-9]/', '', strtolower( str_replace( '&', 'and', $name ) ) );
		$map  = self::map();
		if ( 'member' === $key || '' === $key ) {
			return '';
		}
		return isset( $map[ $key ] ) ? $map[ $key ] : $name;
	}

	/**
	 * Stored column to a list.
	 *
	 * @param string|null $raw Column value.
	 * @return string[]
	 */
	public static function decode( $raw ) {
		$list = json_decode( (string) $raw, true );
		return is_array( $list ) ? array_values( array_filter( array_map( 'strval', $list ) ) ) : array();
	}

	/**
	 * Replaces every member's offices with the list, like set_mentors(): members not in the list or with
	 * an empty list have none afterwards, so someone who left the board loses the role.
	 *
	 * @param array[] $members List of { tm_id, club_roles (string[]) }.
	 * @return int Members that now hold at least one office.
	 */
	public static function set( $members ) {
		global $wpdb;
		TMMT_Cron::lock();
		$table = tmmt_table( 'members' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		$wpdb->query( "UPDATE $table SET club_roles = ''" );
		$updated = 0;
		foreach ( (array) $members as $m ) {
			$m     = (array) $m;
			$tm_id = substr( tmmt_clean_line( isset( $m['tm_id'] ) ? $m['tm_id'] : '' ), 0, 30 );
			$roles = array_values( array_unique( array_filter( array_map( array( __CLASS__, 'normalize' ), isset( $m['club_roles'] ) ? (array) $m['club_roles'] : array() ) ) ) );
			if ( '' === $tm_id || ! $roles ) {
				continue;
			}
			$updated += $wpdb->update( $table, array( 'club_roles' => wp_json_encode( $roles ) ), array( 'tm_id' => $tm_id ) ) ? 1 : 0;
		}
		return $updated;
	}

	/**
	 * Members who hold an office, departed members left out.
	 *
	 * @param string $office One of OFFICES.
	 * @return array[] Members (TMMT_Members::all()).
	 */
	public static function holders( $office ) {
		return array_values( array_filter( TMMT_Members::all(), static fn( $m ) => 'departed' !== $m['membership'] && in_array( $office, $m['club_roles'], true ) ) );
	}
}
