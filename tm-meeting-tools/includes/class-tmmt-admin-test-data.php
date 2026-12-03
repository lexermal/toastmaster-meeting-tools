<?php
/**
 * wp-admin: the "Test data" section of a meeting's edit page. Members can try out the timer, the
 * Ah-Counter and the evaluation tools before the meeting; this shows what they left behind and removes it.
 *
 * "Before the meeting" means before the moment TMMT_Meetings::reset_started() uses: the start time minus
 * TMMT_Meetings::AUTO_RESET_LEAD on the meeting day. Everything recorded after that is real meeting data
 * and is never counted or removed here.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Test data from before a meeting.
 */
class TMMT_Admin_Test_Data {

	/**
	 * Local 'Y-m-d H:i:s' from which entries count as real meeting data.
	 *
	 * @param array $m Meeting.
	 * @return string
	 */
	public static function cutoff( $m ) {
		// Same string arithmetic as reset_started(): local wall-clock times compared as strings.
		return ( new DateTimeImmutable( $m['date'] . ' ' . ( $m['time'] ? $m['time'] : '00:00' ) . ':00' ) )->modify( '-' . TMMT_Meetings::AUTO_RESET_LEAD . ' seconds' )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Whether the meeting is still ahead (the cutoff has not passed).
	 *
	 * @param array $m Meeting.
	 * @return bool
	 */
	private static function before_meeting( $m ) {
		return 'completed' !== $m['status'] && current_time( 'Y-m-d H:i:s' ) < self::cutoff( $m );
	}

	/**
	 * What was entered before the meeting.
	 *
	 * @param array $m Meeting with agenda.
	 * @return array<string,int> timings, fillers, feedback, adhoc, claims.
	 */
	public static function counts( $m ) {
		global $wpdb;
		$cutoff = self::cutoff( $m );
		$out    = array();
		foreach ( array(
			'timings'  => array( 'timings', 'recorded_at' ),
			'fillers'  => array( 'filler_counts', 'created_at' ),
			'feedback' => array( 'feedback', 'created_at' ),
		) as $key => $t ) {
			$table = tmmt_table( $t[0] );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table and column names only.
			$out[ $key ] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $table WHERE meeting_id = %d AND {$t[1]} < %s", $m['id'], $cutoff ) );
		}
		// Table Topics speakers added in the timer and started speech evaluations carry no time. Before the
		// meeting they can only be tests; once it has started they belong to the meeting.
		$ahead           = self::before_meeting( $m );
		$out['adhoc']    = $ahead ? count( wp_list_filter( $m['agenda'], array( 'is_adhoc' => true ) ) ) : 0;
		$out['claims']   = $ahead ? count( TMMT_Results::speech_evaluation_claims( (int) $m['id'], '' ) ) : 0;
		return $out;
	}

	/**
	 * Removes the test data. Before the meeting that is everything (TMMT_Meetings::reset_data()); after its
	 * start only what was recorded before the cutoff, so real results stay.
	 *
	 * @param array $m Meeting.
	 * @return true|WP_Error
	 */
	public static function remove( $m ) {
		global $wpdb;
		if ( self::before_meeting( $m ) ) {
			return TMMT_Meetings::reset_data( (int) $m['id'] );
		}
		$cutoff = self::cutoff( $m );
		foreach ( array( 'timings' => 'recorded_at', 'filler_counts' => 'created_at', 'feedback' => 'created_at' ) as $t => $col ) {
			$table = tmmt_table( $t );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table and column names only.
			$wpdb->query( $wpdb->prepare( "DELETE FROM $table WHERE meeting_id = %d AND $col < %s", $m['id'], $cutoff ) );
		}
		return true;
	}

	/**
	 * "3 timings, 1 feedback and 2 filler counts", or '' when there is nothing.
	 *
	 * @param array<string,int> $c From counts().
	 * @return string
	 */
	public static function summary( $c ) {
		$parts = array();
		/* translators: %d: number of timings. */
		$parts[] = $c['timings'] ? sprintf( _n( '%d timing', '%d timings', $c['timings'], 'tm-meeting-tools' ), $c['timings'] ) : '';
		/* translators: %d: number of feedback entries (audience feedback, evaluations, General Evaluator notes). */
		$parts[] = $c['feedback'] ? sprintf( _n( '%d feedback', '%d feedback', $c['feedback'], 'tm-meeting-tools' ), $c['feedback'] ) : '';
		/* translators: %d: number of Ah-Counter / Grammarian counts. */
		$parts[] = $c['fillers'] ? sprintf( _n( '%d filler count', '%d filler counts', $c['fillers'], 'tm-meeting-tools' ), $c['fillers'] ) : '';
		/* translators: %d: number of speakers. */
		$parts[] = $c['adhoc'] ? sprintf( _n( '%d Table Topics speaker added in the timer', '%d Table Topics speakers added in the timer', $c['adhoc'], 'tm-meeting-tools' ), $c['adhoc'] ) : '';
		/* translators: %d: number of speech evaluations. */
		$parts[] = $c['claims'] ? sprintf( _n( '%d started speech evaluation', '%d started speech evaluations', $c['claims'], 'tm-meeting-tools' ), $c['claims'] ) : '';
		$parts   = array_values( array_filter( $parts ) );
		return $parts ? wp_sprintf( '%l', $parts ) : '';
	}

	/**
	 * The section.
	 *
	 * @param array $m Meeting with agenda.
	 */
	public static function section( $m ) {
		$counts = self::counts( $m );
		$what   = self::summary( $counts );
		$lead   = (int) ( TMMT_Meetings::AUTO_RESET_LEAD / MINUTE_IN_SECONDS );
		?>
		<h2><?php esc_html_e( 'Test data', 'tm-meeting-tools' ); ?></h2>
		<p class="description">
			<?php esc_html_e( 'Members can try out the timer, the Ah-Counter and the evaluation tools before the meeting. What they enter, such as evaluations or timings, is then already stored before the real meeting happens.', 'tm-meeting-tools' ); ?>
			<?php
			/* translators: %d: minutes before the start. */
			echo esc_html( sprintf( __( 'To remove this test data, an automatic cleaning removes all Ah-Counter and other meeting tool data %d minutes before the meeting starts.', 'tm-meeting-tools' ), $lead ) );
			?>
		</p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="tmmt-test-data">
			<input type="hidden" name="action" value="tmmt_reset_meeting">
			<input type="hidden" name="id" value="<?php echo esc_attr( $m['id'] ); ?>">
			<?php wp_nonce_field( 'tmmt_reset_meeting_' . $m['id'] ); ?>
			<p id="tmmt-test-data-state">
				<?php if ( '' !== $what ) : ?>
					<?php
					/* translators: %s: e.g. "3 timings, 1 feedback and 2 filler counts". */
					echo esc_html( sprintf( _n( '%s was entered before the meeting.', '%s were entered before the meeting.', array_sum( $counts ), 'tm-meeting-tools' ), $what ) );
					?>
				<?php else : ?>
					<?php esc_html_e( 'No test data: nothing was entered before the meeting.', 'tm-meeting-tools' ); ?>
				<?php endif; ?>
			</p>
			<button type="submit" class="button tmmt-delete" aria-describedby="tmmt-test-data-state" <?php disabled( '' === $what ); ?> onclick="return confirm(this.dataset.confirm)" data-confirm="<?php esc_attr_e( 'Clean the meeting tool data now? This cannot be undone.', 'tm-meeting-tools' ); ?>"><?php esc_html_e( 'Clean meeting tool data now', 'tm-meeting-tools' ); ?></button>
		</form>
		<?php
	}
}
