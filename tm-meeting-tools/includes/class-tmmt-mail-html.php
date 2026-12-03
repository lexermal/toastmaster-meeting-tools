<?php
/**
 * Building blocks for the e-mails the plugin queues (recap, first-time role, goals, mentor). Mail apps
 * ignore <style> blocks and external CSS, and many drop <div> layout, so everything here is a table or a
 * plain tag with inline styles, light colours only, and no images or scripts. The queue runs bodies
 * through wp_kses_post(), which keeps these tags and styles.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * E-mail HTML helpers.
 */
class TMMT_Mail_Html {

	const TEXT   = '#222222';
	const MUTED  = '#666666';
	const ACCENT = '#772432';
	const BLUE   = '#004165';
	const STAR   = '#c9a227';
	const NOSTAR = '#d6d6d6';

	/**
	 * The whole body: one centred column, max. 600 px wide.
	 *
	 * @param string $inner Body HTML.
	 * @return string
	 */
	public static function doc( $inner ) {
		return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:600px;border-collapse:collapse"><tr><td style="font-family:Arial,Helvetica,sans-serif;font-size:16px;line-height:1.5;color:' . self::TEXT . ';padding:8px 4px">' . $inner . '</td></tr></table>';
	}

	/**
	 * Section heading.
	 *
	 * @param string $text Plain text.
	 * @return string
	 */
	public static function h( $text ) {
		return '<h3 style="margin:24px 0 8px;font-size:18px;line-height:1.3;color:' . self::ACCENT . '">' . esc_html( $text ) . '</h3>';
	}

	/**
	 * Paragraph of plain text (line breaks kept).
	 *
	 * @param string $text Plain text.
	 * @return string
	 */
	public static function p( $text ) {
		return self::p_html( nl2br( esc_html( trim( (string) $text ) ) ) );
	}

	/**
	 * Paragraph of ready HTML.
	 *
	 * @param string $html HTML.
	 * @param bool   $muted Grey, smaller text.
	 * @return string
	 */
	public static function p_html( $html, $muted = false ) {
		$style = $muted ? 'margin:0 0 12px;font-size:14px;color:' . self::MUTED : 'margin:0 0 12px';
		return '<p style="' . $style . '">' . $html . '</p>';
	}

	/**
	 * "<strong>Label:</strong> text" paragraph.
	 *
	 * @param string $label Plain label.
	 * @param string $text  Plain text.
	 * @return string
	 */
	public static function labelled( $label, $text ) {
		return self::p_html( '<strong>' . esc_html( $label ) . '</strong><br>' . nl2br( esc_html( trim( (string) $text ) ) ) );
	}

	/**
	 * Bulleted list of ready HTML items.
	 *
	 * @param string[] $items HTML.
	 * @return string
	 */
	public static function ul( $items ) {
		$items = array_filter( (array) $items, static fn( $i ) => '' !== trim( (string) $i ) );
		if ( ! $items ) {
			return '';
		}
		return '<ul style="margin:0 0 12px;padding-left:20px">' . implode( '', array_map( static fn( $i ) => '<li style="margin:0 0 6px">' . $i . '</li>', $items ) ) . '</ul>';
	}

	/**
	 * A link.
	 *
	 * @param string $url   URL.
	 * @param string $label Plain text.
	 * @return string
	 */
	public static function link( $url, $label ) {
		return '<a href="' . esc_url( $url ) . '" style="color:' . self::BLUE . ';text-decoration:underline">' . esc_html( $label ) . '</a>';
	}

	/**
	 * A resource as "Title (note)", linked.
	 *
	 * @param array $r Resource (title, link, note).
	 * @return string
	 */
	public static function resource( $r ) {
		return self::link( $r['link'], $r['title'] ) . ( '' !== (string) $r['note'] ? ' <span style="color:' . self::MUTED . '">(' . esc_html( $r['note'] ) . ')</span>' : '' );
	}

	/**
	 * A big button. A table cell with a background works in Outlook too, where padding on <a> doesn't.
	 *
	 * @param string $url   URL.
	 * @param string $label Plain text.
	 * @return string
	 */
	public static function button( $url, $label ) {
		return '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:8px 0 16px;border-collapse:collapse"><tr><td style="background-color:' . self::BLUE . ';padding:12px 20px"><a href="' . esc_url( $url ) . '" style="color:#ffffff;font-weight:bold;text-decoration:none;font-size:16px">' . esc_html( $label ) . '</a></td></tr></table>';
	}

	/**
	 * 1–5 stars, filled and empty in two colours.
	 *
	 * @param int $n Stars.
	 * @return string
	 */
	public static function stars( $n ) {
		$n = max( 0, min( 5, (int) $n ) );
		return '<span style="color:' . self::STAR . ';letter-spacing:1px">' . str_repeat( '&#9733;', $n ) . '</span><span style="color:' . self::NOSTAR . ';letter-spacing:1px">' . str_repeat( '&#9733;', 5 - $n ) . '</span>';
	}

	/**
	 * Ratings side by side (never combined, no counts). A source passed as null has no column (its recap
	 * section is switched off); rows without any stars are left out.
	 *
	 * @param array|null $evaluator      Criterion => stars, or null.
	 * @param array|null $audience       Criterion => median, or null.
	 * @param string     $evaluator_name Shown in the column head.
	 * @return string '' when there is nothing to show.
	 */
	public static function ratings_table( $evaluator, $audience, $evaluator_name = '' ) {
		$cols = array();
		if ( null !== $evaluator ) {
			/* translators: %s: evaluator's name. */
			$cols[] = array( $evaluator, '' !== $evaluator_name ? sprintf( __( 'Evaluator (%s)', 'tm-meeting-tools' ), $evaluator_name ) : __( 'Evaluator', 'tm-meeting-tools' ) );
		}
		if ( null !== $audience ) {
			$cols[] = array( $audience, __( 'Audience', 'tm-meeting-tools' ) );
		}
		if ( ! array_filter( array_column( $cols, 0 ) ) ) {
			return '';
		}
		$cell = 'padding:6px 8px;border-bottom:1px solid #e5e5e5;text-align:left;vertical-align:top';
		$out  = '<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="border-collapse:collapse;margin:0 0 12px;font-size:15px"><tr><th style="' . $cell . '"></th>';
		foreach ( $cols as $c ) {
			$out .= '<th style="' . $cell . ';color:' . self::MUTED . ';font-weight:normal">' . esc_html( $c[1] ) . '</th>';
		}
		$out .= '</tr>';
		foreach ( TMMT_Ratings::criteria() as $key => $label ) {
			if ( ! array_filter( $cols, static fn( $c ) => isset( $c[0][ $key ] ) ) ) {
				continue;
			}
			$out .= '<tr><th style="' . $cell . ';font-weight:normal">' . esc_html( $label ) . '</th>';
			foreach ( $cols as $c ) {
				$out .= '<td style="' . $cell . ';white-space:nowrap">' . ( isset( $c[0][ $key ] ) ? self::stars( $c[0][ $key ] ) : '<span style="color:' . self::MUTED . '">&ndash;</span>' ) . '</td>';
			}
			$out .= '</tr>';
		}
		return $out . '</table>';
	}

	/**
	 * First name for the greeting.
	 *
	 * @param string $name Full name.
	 * @return string
	 */
	public static function first_name( $name ) {
		$first = strtok( trim( (string) $name ), ' ' );
		return false === $first ? '' : $first;
	}

	/**
	 * "Hi Mary," paragraph.
	 *
	 * @param string $name Full name.
	 * @return string
	 */
	public static function hello( $name ) {
		/* translators: %s: first name. */
		return self::p( sprintf( __( 'Hi %s,', 'tm-meeting-tools' ), self::first_name( $name ) ) );
	}

	/**
	 * "Mon 13 Jan".
	 *
	 * @param string $date Y-m-d.
	 * @return string
	 */
	public static function date( $date ) {
		return wp_date( 'D j M', strtotime( $date . ' 12:00:00' ) );
	}

	/**
	 * A member's personal link code; a member without one gets a new one (nothing to break), unless
	 * $create is false.
	 *
	 * @param string $tm_id  Member.
	 * @param bool   $create Create when missing.
	 * @return string '' when there is none.
	 */
	public static function link_code( $tm_id, $create = true ) {
		global $wpdb;
		$table = tmmt_table( 'members' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		$code = (string) $wpdb->get_var( $wpdb->prepare( "SELECT link_code FROM $table WHERE tm_id = %s ORDER BY id LIMIT 1", $tm_id ) );
		if ( '' === $code && $create ) {
			$new  = TMMT_Personal_Link::regenerate( $tm_id );
			$code = is_wp_error( $new ) ? '' : $new;
		}
		return $code;
	}

	/**
	 * The member's progress page: the personal link when they have one, else the page itself (which offers
	 * the forgot-link form).
	 *
	 * @param string $tm_id   Member.
	 * @param string $path_id Optional path.
	 * @return string '' when the site has no progress page.
	 */
	public static function progress_url( $tm_id, $path_id = '' ) {
		if ( '' === TMMT_Personal_Link::page_url() ) {
			return '';
		}
		$code = self::link_code( $tm_id, false );
		return '' !== $code ? TMMT_Personal_Link::url( $code, $path_id ) : TMMT_Personal_Link::page_url();
	}
}
