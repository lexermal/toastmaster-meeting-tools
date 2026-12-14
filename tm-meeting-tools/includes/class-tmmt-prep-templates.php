<?php
/**
 * The officer-editable texts of the two meeting preparation e-mails, and how they become HTML.
 *
 * Plain text with a little markup: a blank line starts a new paragraph, "## " a heading, "- " a list item,
 * {name} is a placeholder. A line whose placeholder has nothing to show is left out; when that is a list
 * placeholder (LISTS), its whole paragraph goes, and the heading if nothing else is under it.
 *
 * Option: tmmt_prep_templates (type => [subject, body]; missing = default).
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Templates of the preparation e-mails.
 */
class TMMT_Prep_Templates {

	const LISTS = array( 'speakers', 'suggested_members', 'missing_items' );

	/**
	 * The board office placeholders: {board_president}, {board_vpe} and so on.
	 *
	 * @return array<string,string> placeholder => office (TMMT_Board_Roles::OFFICES).
	 */
	public static function board() {
		$out = array();
		foreach ( TMMT_Board_Roles::OFFICES as $office ) {
			$out[ 'board_' . strtolower( $office ) ] = $office;
		}
		return $out;
	}

	/**
	 * Default texts.
	 *
	 * @return array<string,array{subject:string,body:string}> type => texts.
	 */
	public static function defaults() {
		return array(
			'tm_prep'        => array(
				'subject' => __( "You're the Toastmaster on {date}", 'tm-meeting-tools' ),
				'body'    => __(
					'Hi {first_name},

thank you for being our Toastmaster of the evening on {date}. Here is what you need to get ready.

Theme: {theme}

{description}

## Speakers
{speakers}

To get more speakers, how about reaching out to these members:
{suggested_members}
It\'s a good opportunity for them to practice.

## Your checklist
- Choose a room (we have 4) that fits the theme and tell {board_president}, so it can be booked.
- Motivate members to sign up for speeches.
- Ask the speakers to connect their speech to the theme.
- For each speaker: Learn what their speech is about and write a short, warm introduction for introducing them creatively.
- Make sure Table Topics connects to the theme too.
- Prepare your opening speech around the theme.
- Check 30min before the meeting that all roles are filled and every role holder is prepared.

How to prepare, step by step: http://example.com',
					'tm-meeting-tools'
				),
			),
			'speech_missing' => array(
				'subject' => __( 'Your speech on {date}: a few details are missing', 'tm-meeting-tools' ),
				'body'    => __(
					'Hi {first_name},

your speech on {date} is coming up. Thank you for taking a speaking slot!

## Still missing
{missing_items}

## What to do
- Fill in what is missing on easy-Speak: {meeting_link}
- Talk to your evaluator, {evaluator}, about your speech and your goals.
- You have no evaluator yet: ask {toastmaster_without_evaluator} to help you find one.
- Connect your speech to the theme of the evening: {theme}',
					'tm-meeting-tools'
				),
			),
		);
	}

	/**
	 * The placeholders of each e-mail, with what they stand for.
	 *
	 * @return array<string,array<string,string>> type => placeholder => description.
	 */
	public static function placeholders() {
		$both = array(
			'first_name' => __( "Recipient's first name", 'tm-meeting-tools' ),
			'date'       => __( 'Meeting date', 'tm-meeting-tools' ),
			'theme'      => __( 'Theme', 'tm-meeting-tools' ),
		);
		return array(
			'tm_prep'        => $both + array(
				'time'              => __( 'Start time', 'tm-meeting-tools' ),
				'room'              => __( 'Room (venue on easy-Speak)', 'tm-meeting-tools' ),
				'description'       => __( 'Meeting description', 'tm-meeting-tools' ),
				'speaker_count'     => __( 'Number of speakers signed up', 'tm-meeting-tools' ),
				'speakers'          => __( 'List of speakers with speech title and evaluator', 'tm-meeting-tools' ),
				'suggested_members' => __( 'Members to invite, only while a speech slot is open', 'tm-meeting-tools' ),
			) + array_map(
				/* translators: %s: club office. */
				static fn( $office ) => sprintf( __( 'Name of the %s', 'tm-meeting-tools' ), $office ),
				self::board()
			),
			'speech_missing' => $both + array(
				'missing_items'                 => __( 'List of what is missing', 'tm-meeting-tools' ),
				'meeting_link'                  => __( 'Link to the meeting on easy-Speak', 'tm-meeting-tools' ),
				'evaluator'                     => __( 'Name of the evaluator, when there is one', 'tm-meeting-tools' ),
				'toastmaster_without_evaluator' => __( 'Name of the Toastmaster, only when there is no evaluator', 'tm-meeting-tools' ),
			),
		);
	}

	/**
	 * The texts in use.
	 *
	 * @param string $type Template.
	 * @return array{subject:string,body:string}
	 */
	public static function get( $type ) {
		$saved = get_option( 'tmmt_prep_templates', array() );
		$saved = isset( $saved[ $type ] ) && is_array( $saved[ $type ] ) ? $saved[ $type ] : array();
		return array_merge( self::defaults()[ $type ], array_filter( $saved, static fn( $v ) => '' !== trim( (string) $v ) ) );
	}

	/**
	 * Saves a text. One that equals the default is not stored, so later default changes reach it.
	 *
	 * @param string $type    Template.
	 * @param string $subject Subject; '' = default.
	 * @param string $body    Body; '' = default.
	 */
	public static function save( $type, $subject, $body ) {
		$default = self::defaults()[ $type ];
		$saved   = get_option( 'tmmt_prep_templates', array() );
		$saved   = is_array( $saved ) ? $saved : array();
		$text    = array(
			'subject' => tmmt_clean_line( $subject, 200 ),
			'body'    => trim( str_replace( "\r\n", "\n", sanitize_textarea_field( (string) $body ) ) ),
		);
		$text    = array_filter( $text, static fn( $v, $k ) => '' !== $v && str_replace( "\r\n", "\n", $default[ $k ] ) !== $v, ARRAY_FILTER_USE_BOTH );
		if ( $text ) {
			$saved[ $type ] = $text;
		} else {
			unset( $saved[ $type ] );
		}
		update_option( 'tmmt_prep_templates', $saved, false );
	}

	/**
	 * Fills a template.
	 *
	 * @param string $type Template.
	 * @param array  $text Placeholder => plain text.
	 * @param array  $html Placeholder => ready HTML (links and lists), '' when empty.
	 * @return array{subject:string,html:string}
	 */
	public static function render( $type, $text, $html ) {
		$t    = self::get( $type );
		$vars = $html;
		foreach ( $text as $k => $v ) {
			$vars[ $k ] = nl2br( esc_html( trim( (string) $v ) ) );
		}
		$subject = $t['subject'];
		foreach ( $text as $k => $v ) {
			$subject = str_replace( '{' . $k . '}', (string) $v, $subject );
		}

		// Sections split at headings, so an empty list can take its heading with it.
		$sections = preg_split( '/^(?=## )/m', str_replace( "\r\n", "\n", $t['body'] ) );
		$out      = '';
		foreach ( $sections as $section ) {
			$out .= self::section( self::without_empty_lists( $section, $vars ), $vars );
		}
		return array(
			'subject' => $subject,
			'html'    => TMMT_Mail_Html::doc( $out ),
		);
	}

	/**
	 * Drops the paragraphs of a section whose list has nothing to show; a heading left alone goes too.
	 *
	 * @param string $section Template text.
	 * @param array  $vars    Placeholder => HTML.
	 * @return string
	 */
	private static function without_empty_lists( $section, $vars ) {
		$blocks = preg_split( '/\n\s*\n/', trim( $section ) );
		$kept   = array_filter(
			$blocks,
			static function ( $block ) use ( $vars ) {
				foreach ( self::LISTS as $list ) {
					if ( false !== strpos( $block, '{' . $list . '}' ) && empty( $vars[ $list ] ) ) {
						return false;
					}
				}
				return true;
			}
		);
		$rest = implode( "\n\n", $kept );
		return count( $kept ) < count( $blocks ) && preg_match( '/^## [^\n]*$/', $rest ) ? '' : $rest;
	}

	/**
	 * One section as HTML.
	 *
	 * @param string $section Template text.
	 * @param array  $vars    Placeholder => HTML.
	 * @return string
	 */
	private static function section( $section, $vars ) {
		$out   = '';
		$para  = array();
		$items = array();
		$flush = static function () use ( &$out, &$para, &$items ) {
			if ( $para ) {
				$out .= TMMT_Mail_Html::p_html( implode( '<br>', $para ) );
			}
			$out .= TMMT_Mail_Html::ul( $items );
			$para  = array();
			$items = array();
		};
		foreach ( explode( "\n", $section ) as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				$flush();
				continue;
			}
			preg_match_all( '/\{([a-z_]+)\}/', $line, $m );
			foreach ( $m[1] as $name ) {
				// An unknown name stays as typed, so the officer sees the typo.
				if ( isset( $vars[ $name ] ) && '' === $vars[ $name ] ) {
					continue 2;
				}
			}
			$fill = static fn( $s ) => preg_replace_callback( '/\{([a-z_]+)\}/', static fn( $p ) => isset( $vars[ $p[1] ] ) ? $vars[ $p[1] ] : $p[0], make_clickable( esc_html( $s ) ) );
			if ( 0 === strpos( $line, '## ' ) ) {
				$flush();
				$out .= '<h3 style="margin:24px 0 8px;font-size:18px;line-height:1.3;color:' . TMMT_Mail_Html::ACCENT . '">' . $fill( substr( $line, 3 ) ) . '</h3>';
			} elseif ( preg_match( '/^\{(' . implode( '|', self::LISTS ) . ')\}$/', $line, $list ) ) {
				$flush();
				$out .= $vars[ $list[1] ];
			} elseif ( 0 === strpos( $line, '- ' ) ) {
				if ( $para ) {
					$flush();
				}
				$items[] = $fill( substr( $line, 2 ) );
			} else {
				if ( $items ) {
					$flush();
				}
				$para[] = $fill( $line );
			}
		}
		$flush();
		return $out;
	}
}
