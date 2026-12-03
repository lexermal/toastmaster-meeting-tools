<?php
/**
 * The Toastmasters Pathways structure as code: the 11 paths (6 current, 5 legacy), their levels, required
 * projects, number of electives per level and the education series slots, from TI's "Pathways
 * Competencies by Path" (8078, rev. 11/2024). Generic Toastmasters data, not club content, so it ships
 * with the plugin.
 *
 * Every project has a kind that decides the next-step text and how it is counted:
 * speech (a speech slot), speech_evaluate (Evaluation and Feedback: a speech, then evaluating someone
 * else), education (a 5-10 min presentation of a TI module in an "Education" slot), outside (done outside
 * the meeting, e.g. a leadership project). All kinds count as done when they are in the speech list.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Pathways structure and name matching.
 */
class TMMT_Pathways {

	const SPEECH          = 'speech';
	const SPEECH_EVALUATE = 'speech_evaluate';
	const EDUCATION       = 'education';
	const OUTSIDE         = 'outside';
	const ELECTIVE        = 'elective';

	/** The education series: easy-Speak lists them as their own workbook, not under the member's path. */
	const SERIES = array(
		'successful_club'       => 'Successful Club Series',
		'better_speaker'        => 'Better Speaker Series',
		'leadership_excellence' => 'Leadership Excellence Series',
	);

	/**
	 * Path-specific projects: id => [name, legacy, level 2 (two projects), level 3, level 4, level 5].
	 *
	 * @return array<string,array>
	 */
	private static function path_table() {
		$ls = 'Understanding Your Leadership Style';
		$cs = 'Understanding Your Communication Style';
		$al = 'Active Listening';
		$hp = 'High Performance Leadership';
		return array(
			'dynamic-leadership'      => array( 'Dynamic Leadership', false, array( $ls, $cs ), 'Negotiate the Best Outcome', 'Manage Change', 'Lead in Any Situation' ),
			'engaging-humor'          => array( 'Engaging Humor', false, array( 'Connect with Your Audience', 'Know Your Sense of Humor' ), 'Engage Your Audience with Humor', 'The Power of Humor in an Impromptu Speech', 'Deliver Your Message with Humor' ),
			'motivational-strategies' => array( 'Motivational Strategies', false, array( $al, $cs ), 'Understanding Emotional Intelligence', 'Motivate Others', 'Team Building' ),
			'persuasive-influence'    => array( 'Persuasive Influence', false, array( $al, $ls ), 'Understanding Conflict Resolution', 'Leading in Difficult Situations', $hp ),
			'presentation-mastery'    => array( 'Presentation Mastery', false, array( $cs, 'Effective Body Language' ), 'Persuasive Speaking', 'Managing a Difficult Audience', 'Prepare to Speak Professionally' ),
			'visionary-communication' => array( 'Visionary Communication', false, array( $ls, $cs ), 'Develop a Communication Plan', 'Communicate Change', 'Develop Your Vision' ),
			'effective-coaching'      => array( 'Effective Coaching', true, array( $ls, $cs ), 'Reaching Consensus', 'Improvement Through Positive Coaching', $hp ),
			'innovative-planning'     => array( 'Innovative Planning', true, array( $ls, 'Connect with Your Audience' ), 'Present a Proposal', 'Manage Projects Successfully', $hp ),
			'leadership-development'  => array( 'Leadership Development', true, array( 'Managing Time', $ls ), 'Planning and Implementing', 'Leading Your Team', 'Manage Successful Events' ),
			'strategic-relationships' => array( 'Strategic Relationships', true, array( $ls, $al ), 'Make Connections Through Networking', 'Public Relations Strategies', 'Leading in Your Volunteer Organization' ),
			'team-collaboration'      => array( 'Team Collaboration', true, array( $ls, $al ), 'Successful Collaboration', 'Motivate Others', 'Lead in Any Situation' ),
		);
	}

	/**
	 * Electives per level. An elective that is already required on the path is not offered again.
	 *
	 * @return array<int,string[]>
	 */
	public static function electives() {
		return array(
			3 => array( 'Deliver Social Speeches', 'Using Presentation Software', 'Connect with Storytelling', 'Connect with Your Audience', 'Creating Effective Visual Aids', 'Using Descriptive Language', 'Make Connections Through Networking', 'Focus on the Positive', 'Inspire Your Audience', 'Prepare for an Interview', 'Researching and Presenting', 'Understanding Vocal Variety', 'Effective Body Language', 'Active Listening', 'Know Your Sense of Humor' ),
			4 => array( 'Create a Podcast', 'Building a Social Media Presence', 'Managing a Difficult Audience', 'Write a Compelling Blog', 'Manage Online Meetings', 'Question-and-Answer Session', 'Public Relations Strategies', 'Manage Projects Successfully' ),
			5 => array( 'Lessons Learned', 'Moderate a Panel Discussion', 'Ethical Leadership', 'High Performance Leadership', 'Leading in Your Volunteer Organization', 'Prepare to Speak Professionally' ),
		);
	}

	/**
	 * Projects done outside the meeting (plan 6.6 point 7): no slot, "talk to your mentor / VPE". Only the
	 * final speech is in the speech list.
	 */
	const OUTSIDE_PROJECTS = array( 'Introduction to Toastmasters Mentoring', 'High Performance Leadership', 'Team Building', 'Manage Successful Events' );

	/** Known part counts of multi-part projects (easy-Speak records them as "Name - 1", "Name - 2"). */
	const PARTS = array( 'Evaluation and Feedback' => 2 );

	/** Other spellings seen in easy-Speak. Keyed by the normalised alias. */
	const ALIASES = array(
		'icebreaker'                => 'Ice Breaker',
		'theicebreaker'             => 'Ice Breaker',
		'leadershipstyle'           => 'Understanding Your Leadership Style',
		'communicationstyle'        => 'Understanding Your Communication Style',
		'introductiontomentoring'   => 'Introduction to Toastmasters Mentoring',
		'mentoring'                 => 'Introduction to Toastmasters Mentoring',
		'thesuccessfulclubseries'   => 'Successful Club Series',
		'questionandanswersession'  => 'Question-and-Answer Session',
	);

	/**
	 * All paths: id => name, current paths first.
	 *
	 * @return array<string,string>
	 */
	public static function paths() {
		$out = array();
		foreach ( self::path_table() as $id => $p ) {
			$out[ $id ] = $p[1] ? $p[0] . ' ' . __( '(legacy)', 'tm-meeting-tools' ) : $p[0];
		}
		return $out;
	}

	/**
	 * Path id for an easy-Speak workbook name ("Presentation Mastery", "Legacy: Effective Coaching", ...).
	 *
	 * @param string $name Workbook / path name.
	 * @return string|null
	 */
	public static function path_id( $name ) {
		$key = preg_replace( '/^legacy/', '', self::norm( $name ) );
		foreach ( self::path_table() as $id => $p ) {
			if ( self::norm( $p[0] ) === $key || str_replace( '-', '', $id ) === $key ) {
				return $id;
			}
		}
		return null;
	}

	/**
	 * Levels of one path: level => list of slots. A slot is a required project or an elective/series slot.
	 * Slot: name (null for an elective slot), kind, parts, options (elective names for an elective slot).
	 *
	 * @param string $path_id Path.
	 * @return array<int,array[]>|null
	 */
	public static function structure( $path_id ) {
		$table = self::path_table();
		if ( ! isset( $table[ $path_id ] ) ) {
			return null;
		}
		$p        = $table[ $path_id ];
		$required = array_merge( $p[2], array( $p[3], $p[4], $p[5] ) );
		// null = an elective slot. Order = the order the next project is suggested in.
		$levels = array(
			1 => array( 'Ice Breaker', 'Writing a Speech with Purpose', 'Introduction to Vocal Variety and Body Language', 'Evaluation and Feedback' ),
			2 => array( $p[2][0], $p[2][1], 'Introduction to Toastmasters Mentoring' ),
			3 => array( $p[3], null, null, self::SERIES['successful_club'] ),
			4 => array( $p[4], null, self::SERIES['successful_club'], self::SERIES['better_speaker'] ),
			5 => array( $p[5], null, self::SERIES['successful_club'], self::SERIES['leadership_excellence'], 'Reflect on Your Path' ),
		);
		$out = array();
		foreach ( $levels as $level => $names ) {
			$options = isset( self::electives()[ $level ] ) ? array_values( array_filter( self::electives()[ $level ], static fn( $e ) => ! in_array( $e, $required, true ) ) ) : array();
			foreach ( $names as $name ) {
				$out[ $level ][] = null === $name
					? array(
						'name'    => null,
						'kind'    => self::ELECTIVE,
						'parts'   => 1,
						'options' => $options,
					)
					: self::project( $name );
			}
		}
		return $out;
	}

	/**
	 * A required project slot.
	 *
	 * @param string $name Project.
	 * @return array name, kind, parts, options.
	 */
	private static function project( $name ) {
		return array(
			'name'    => $name,
			'kind'    => self::kind( $name ),
			'parts'   => isset( self::PARTS[ $name ] ) ? self::PARTS[ $name ] : 1,
			'options' => array(),
		);
	}

	/**
	 * Kind of a project.
	 *
	 * @param string $name Canonical project name.
	 * @return string
	 */
	public static function kind( $name ) {
		if ( 'Evaluation and Feedback' === $name ) {
			return self::SPEECH_EVALUATE;
		}
		if ( in_array( $name, self::SERIES, true ) ) {
			return self::EDUCATION;
		}
		return in_array( $name, self::OUTSIDE_PROJECTS, true ) ? self::OUTSIDE : self::SPEECH;
	}

	/**
	 * Lower case letters and digits only: "Ice-Breaker " and "icebreaker" are the same.
	 *
	 * @param string $s Text.
	 * @return string
	 */
	public static function norm( $s ) {
		$s = strtolower( remove_accents( (string) $s ) );
		return preg_replace( '/[^a-z0-9]/', '', str_replace( '&', 'and', $s ) );
	}

	/**
	 * Splits an easy-Speak project name into the canonical name and part: "Evaluation and Feedback - 2"
	 * gives ["Evaluation and Feedback", 2]. Case, spacing, dashes and the spellings in ALIASES don't matter.
	 * Unknown names come back cleaned, so they can still be listed.
	 *
	 * @param string $project Project name as recorded.
	 * @return array{0:string,1:int|null} Name, part (null when not a multi-part entry).
	 */
	public static function parse_project( $project ) {
		$project = trim( (string) $project );
		$part    = null;
		// easy-Speak writes "Name - 1"; some imports use "Name (Part 1)" or "Name 1".
		if ( preg_match( '/^(.*?)\s*(?:[-–]\s*|\(\s*part\s*|part\s+)(\d)\s*\)?$/i', $project, $m ) && '' !== trim( $m[1] ) ) {
			$project = trim( $m[1] );
			$part    = (int) $m[2];
		}
		return array( self::canonical( $project ), $part );
	}

	/**
	 * Canonical project name for a recorded one.
	 *
	 * @param string $name Recorded name, without part.
	 * @return string
	 */
	public static function canonical( $name ) {
		static $index = null;
		if ( null === $index ) {
			$index = array();
			$all   = array( 'Ice Breaker', 'Writing a Speech with Purpose', 'Introduction to Vocal Variety and Body Language', 'Evaluation and Feedback', 'Introduction to Toastmasters Mentoring', 'Reflect on Your Path' );
			foreach ( self::path_table() as $p ) {
				$all = array_merge( $all, $p[2], array( $p[3], $p[4], $p[5] ) );
			}
			foreach ( self::electives() as $list ) {
				$all = array_merge( $all, $list );
			}
			foreach ( array_merge( $all, array_values( self::SERIES ) ) as $n ) {
				$index[ self::norm( $n ) ] = $n;
			}
			foreach ( self::ALIASES as $alias => $n ) {
				$index[ $alias ] = $n;
			}
		}
		$key = self::norm( $name );
		if ( isset( $index[ $key ] ) ) {
			return $index[ $key ];
		}
		// "The Successful Club Series" and similar: a leading "the" is noise.
		$key = preg_replace( '/^the/', '', $key );
		return isset( $index[ $key ] ) ? $index[ $key ] : trim( (string) $name );
	}

	/**
	 * Level of a project on a path (a required project or an elective of that level), else null.
	 *
	 * @param string $path    Workbook / path name.
	 * @param string $project Project as recorded (with or without "- N").
	 * @return int|null
	 */
	public static function level_for( $path, $project ) {
		$name = self::parse_project( $project )[0];
		if ( self::series_key( $path ) ) {
			return null;
		}
		$structure = self::structure( (string) self::path_id( $path ) );
		foreach ( (array) $structure as $level => $slots ) {
			foreach ( $slots as $slot ) {
				if ( $slot['name'] === $name || in_array( $name, $slot['options'], true ) ) {
					return $level;
				}
			}
		}
		return null;
	}

	/**
	 * Series key when a workbook or project is one of the education series, else null.
	 *
	 * @param string $name Workbook or project name.
	 * @return string|null
	 */
	public static function series_key( $name ) {
		$key = array_search( self::canonical( $name ), self::SERIES, true );
		return false === $key ? null : $key;
	}
}
