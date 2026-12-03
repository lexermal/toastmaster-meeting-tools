<?php
/**
 * E-mail log for debugging: every e-mail that is queued, skipped, sent or failed is appended to a file,
 * one file per day, kept 30 days. The entries hold personal feedback, so the folder is never meant to be
 * reachable from the web: it has a random name under wp-content/uploads/, a deny-all .htaccess and an
 * empty index.php, and each file is a .php file that exits at once if a server runs it anyway (nginx
 * ignores .htaccess).
 *
 * One JSON object per line: time, event, id, tm_id, name, type, subject, body, error.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * E-mail log files.
 */
class TMMT_Email_Log {

	const KEEP_DAYS = 30;

	/** First line of every file; read() skips it. */
	const GUARD = "<?php exit; ?>\n";

	/**
	 * The log folder, created on first use with its protection files.
	 *
	 * @return string|null Absolute path without trailing slash, null when uploads are not writable.
	 */
	public static function dir() {
		$uploads = wp_upload_dir( null, false );
		if ( ! empty( $uploads['error'] ) ) {
			return null;
		}
		$name = get_option( 'tmmt_email_log_dir' );
		if ( ! $name ) {
			$name = 'tmmt-email-log-' . wp_generate_password( 20, false );
			update_option( 'tmmt_email_log_dir', $name, false );
		}
		$dir = $uploads['basedir'] . '/' . $name;
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return null;
		}
		if ( ! file_exists( $dir . '/.htaccess' ) ) {
			file_put_contents( $dir . '/.htaccess', "Require all denied\nDeny from all\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		if ( ! file_exists( $dir . '/index.php' ) ) {
			file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		return $dir;
	}

	/**
	 * Appends one entry to today's file and deletes files older than KEEP_DAYS.
	 *
	 * @param string $event queued, skipped, sent, failed or retry.
	 * @param array  $email id, tm_id, type, subject, body, error (all optional).
	 * @return bool Written.
	 */
	public static function write( $event, $email ) {
		$dir = self::dir();
		if ( ! $dir ) {
			return false;
		}
		$tm_id = isset( $email['tm_id'] ) ? (string) $email['tm_id'] : '';
		$entry = array(
			'time'    => current_time( 'mysql' ),
			'event'   => $event,
			'id'      => isset( $email['id'] ) ? (int) $email['id'] : null,
			'tm_id'   => $tm_id,
			'name'    => self::name_of( $tm_id ),
			'type'    => isset( $email['type'] ) ? (string) $email['type'] : '',
			'subject' => isset( $email['subject'] ) ? (string) $email['subject'] : '',
			'body'    => isset( $email['body'] ) ? (string) $email['body'] : '',
			'error'   => isset( $email['error'] ) ? (string) $email['error'] : '',
		);
		$file  = $dir . '/' . current_time( 'Y-m-d' ) . '.log.php';
		$fresh = ! file_exists( $file );
		// phpcs:ignore WordPress.WP.AlternativeFunctions -- appending with a lock; WP_Filesystem has no append.
		$done = false !== file_put_contents( $file, ( $fresh ? self::GUARD : '' ) . wp_json_encode( $entry ) . "\n", FILE_APPEND | LOCK_EX );
		self::prune( $dir );
		return $done;
	}

	/**
	 * Deletes day files older than KEEP_DAYS.
	 *
	 * @param string $dir Log folder.
	 */
	private static function prune( $dir ) {
		$oldest = wp_date( 'Y-m-d', time() - self::KEEP_DAYS * DAY_IN_SECONDS );
		foreach ( (array) glob( $dir . '/*.log.php' ) as $file ) {
			// File names are dates, so they compare as strings.
			if ( basename( $file, '.log.php' ) < $oldest ) {
				wp_delete_file( $file );
			}
		}
	}

	/**
	 * Days with a log file, newest first.
	 *
	 * @return string[] Y-m-d.
	 */
	public static function days() {
		$dir = self::dir();
		if ( ! $dir ) {
			return array();
		}
		$days = array_map( static fn( $f ) => basename( $f, '.log.php' ), (array) glob( $dir . '/*.log.php' ) );
		rsort( $days );
		return $days;
	}

	/**
	 * Entries of one day, newest first.
	 *
	 * @param string $day Y-m-d.
	 * @return array[]
	 */
	public static function read( $day ) {
		$dir = self::dir();
		if ( ! $dir || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $day ) || ! file_exists( "$dir/$day.log.php" ) ) {
			return array();
		}
		$out = array();
		foreach ( (array) file( "$dir/$day.log.php", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) as $line ) {
			$entry = json_decode( $line, true );
			if ( is_array( $entry ) ) {
				$out[] = $entry;
			}
		}
		return array_reverse( $out );
	}

	/**
	 * Deletes the folder and its files (uninstall).
	 */
	public static function delete_all() {
		$name = get_option( 'tmmt_email_log_dir' );
		$up   = wp_upload_dir( null, false );
		if ( ! $name || ! empty( $up['error'] ) ) {
			return;
		}
		$dir = $up['basedir'] . '/' . $name;
		foreach ( array_merge( (array) glob( $dir . '/*' ), (array) glob( $dir . '/.htaccess' ) ) as $file ) {
			wp_delete_file( $file );
		}
		@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions
	}

	/**
	 * Member name for a Toastmasters ID, for readable log entries.
	 *
	 * @param string $tm_id Toastmasters ID.
	 * @return string
	 */
	private static function name_of( $tm_id ) {
		global $wpdb;
		if ( '' === $tm_id ) {
			return '';
		}
		$table = tmmt_table( 'members' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT name FROM $table WHERE tm_id = %s ORDER BY id LIMIT 1", $tm_id ) );
	}
}
