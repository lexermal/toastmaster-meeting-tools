<?php
/**
 * Recommended resources: a fixed list of topics (the keys the recommendation rules know) and the club's
 * own links behind each topic. The plugin ships no content. The club can rename a topic's label, not add
 * topics, since no rule would point to a new one.
 *
 * Option tmmt_topic_labels: topic => custom label.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Topics and resources.
 */
class TMMT_Resources {

	/**
	 * Topics in groups: group label => [topic => default label].
	 *
	 * @return array<string,array<string,string>>
	 */
	public static function topic_groups() {
		$roles = array();
		foreach ( array( 'timekeeper', 'ah_counter', 'grammarian', 'tt_master', 'evaluator', 'speaker', 'general_evaluator', 'toastmaster' ) as $r ) {
			$roles[ 'role_' . $r ] = TMMT_Role_Ladder::label( $r );
		}
		$levels = array();
		for ( $i = 1; $i <= 5; $i++ ) {
			/* translators: %d: Pathways level 1-5. */
			$levels[ 'level_' . $i ] = sprintf( __( 'Level %d', 'tm-meeting-tools' ), $i );
		}
		return array(
			__( 'Speech skills', 'tm-meeting-tools' )  => array(
				'clarity'            => __( 'Clarity / organizing', 'tm-meeting-tools' ),
				'vocal_variety'      => __( 'Vocal variety', 'tm-meeting-tools' ),
				'eye_contact'        => __( 'Eye contact', 'tm-meeting-tools' ),
				'gestures'           => __( 'Gestures & body language', 'tm-meeting-tools' ),
				'audience_awareness' => __( 'Audience awareness', 'tm-meeting-tools' ),
				'confidence'         => __( 'Confidence', 'tm-meeting-tools' ),
				'interest'           => __( 'Interest (openings, storytelling)', 'tm-meeting-tools' ),
				'well_supported'     => __( 'Well supported', 'tm-meeting-tools' ),
				'filler_words'       => __( 'Filler words', 'tm-meeting-tools' ),
				'pausing'            => __( 'Pausing', 'tm-meeting-tools' ),
				'preparation'        => __( 'Preparation & practice', 'tm-meeting-tools' ),
				'impromptu'          => __( 'Impromptu speaking', 'tm-meeting-tools' ),
			),
			__( 'Roles', 'tm-meeting-tools' )          => $roles,
			__( 'Pathways levels', 'tm-meeting-tools' ) => $levels,
		);
	}

	/**
	 * Every topic with its label (the club's label when renamed).
	 *
	 * @return array<string,string>
	 */
	public static function topics() {
		$saved = get_option( 'tmmt_topic_labels', array() );
		$saved = is_array( $saved ) ? $saved : array();
		$out   = array();
		foreach ( self::topic_groups() as $topics ) {
			foreach ( $topics as $key => $label ) {
				$out[ $key ] = isset( $saved[ $key ] ) && '' !== $saved[ $key ] ? $saved[ $key ] : $label;
			}
		}
		return $out;
	}

	/**
	 * Label of a topic.
	 *
	 * @param string $topic Topic key.
	 * @return string
	 */
	public static function label( $topic ) {
		$t = self::topics();
		return isset( $t[ $topic ] ) ? $t[ $topic ] : (string) $topic;
	}

	/**
	 * Saves renamed labels; an empty or default label goes back to the default.
	 *
	 * @param array<string,string> $labels Topic => label.
	 */
	public static function save_labels( $labels ) {
		$defaults = array();
		foreach ( self::topic_groups() as $topics ) {
			$defaults += $topics;
		}
		$out = array();
		foreach ( (array) $labels as $key => $label ) {
			$label = tmmt_clean_line( $label, 100 );
			if ( isset( $defaults[ $key ] ) && '' !== $label && $label !== $defaults[ $key ] ) {
				$out[ $key ] = $label;
			}
		}
		update_option( 'tmmt_topic_labels', $out, false );
	}

	/**
	 * All resources, grouped by topic, in the club's order.
	 *
	 * @return array<string,array[]> topic => list of id, topic, title, link, note, sort_order.
	 */
	public static function by_topic() {
		global $wpdb;
		$table = tmmt_table( 'resources' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		$rows = $wpdb->get_results( "SELECT * FROM $table ORDER BY topic, sort_order, id", ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[ $r['topic'] ][] = array(
				'id'         => (int) $r['id'],
				'topic'      => (string) $r['topic'],
				'title'      => (string) $r['title'],
				'link'       => (string) $r['link'],
				'note'       => (string) $r['note'],
				'sort_order' => (int) $r['sort_order'],
			);
		}
		return $out;
	}

	/**
	 * Adds or changes a resource.
	 *
	 * @param array $data id (to change), topic, title, link, note, sort_order.
	 * @return int|WP_Error ID.
	 */
	public static function save( $data ) {
		global $wpdb;
		$topic = isset( $data['topic'] ) ? (string) $data['topic'] : '';
		if ( ! isset( self::topics()[ $topic ] ) ) {
			return new WP_Error( 'tmmt_invalid', __( 'Unknown topic.', 'tm-meeting-tools' ) );
		}
		$row = array(
			'topic'      => $topic,
			'title'      => tmmt_clean_line( isset( $data['title'] ) ? $data['title'] : '' ),
			// A text field on purpose: any URL, including a #section link copied from a club page.
			'link'       => esc_url_raw( trim( isset( $data['link'] ) ? (string) $data['link'] : '' ) ),
			'note'       => tmmt_clean_line( isset( $data['note'] ) ? $data['note'] : '' ),
			'sort_order' => isset( $data['sort_order'] ) ? (int) $data['sort_order'] : 0,
		);
		if ( '' === $row['title'] || '' === $row['link'] ) {
			return new WP_Error( 'tmmt_invalid', __( 'A resource needs a title and a link.', 'tm-meeting-tools' ) );
		}
		if ( ! empty( $data['id'] ) ) {
			$wpdb->update( tmmt_table( 'resources' ), $row, array( 'id' => (int) $data['id'] ) );
			return (int) $data['id'];
		}
		$wpdb->insert( tmmt_table( 'resources' ), $row );
		return (int) $wpdb->insert_id;
	}

	/**
	 * Removes a resource.
	 *
	 * @param int $id Resource.
	 */
	public static function delete( $id ) {
		global $wpdb;
		$wpdb->delete( tmmt_table( 'resources' ), array( 'id' => (int) $id ), array( '%d' ) );
	}

	/**
	 * The resource of a topic to send next: the first one (in the club's order) this member was not sent
	 * yet; when all were sent, the one sent longest ago, so the rotation goes round.
	 *
	 * @param array[] $list     Resources of the topic, in order.
	 * @param int[]   $sent_ids Resource IDs already sent to the member, oldest first.
	 * @return array|null
	 */
	public static function pick( $list, $sent_ids ) {
		if ( ! $list ) {
			return null;
		}
		$sent = array_map( 'intval', (array) $sent_ids );
		$best = null;
		$when = PHP_INT_MAX;
		foreach ( $list as $r ) {
			$keys = array_keys( $sent, (int) $r['id'], true );
			if ( ! $keys ) {
				return $r;
			}
			if ( max( $keys ) < $when ) {
				$when = max( $keys );
				$best = $r;
			}
		}
		return $best;
	}
}
