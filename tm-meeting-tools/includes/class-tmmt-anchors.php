<?php
/**
 * Section links that anyone can copy (plan 6.4c), site-wide:
 * - on save, every heading block and every details block without an anchor gets one from its text
 *   ("Vocal variety" → #vocal-variety), stored in the block's HTML. It is only added when missing, so a
 *   renamed heading keeps its old id and links to it keep working;
 * - on the front end a small "#" button next to these headings copies the link ("Link copied");
 * - opening a link with a #hash opens the collapsed <details> around the target and scrolls there.
 *
 * Reading only, so no feature flag.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Heading anchors.
 */
class TMMT_Anchors {

	/**
	 * Hooks.
	 */
	public static function init() {
		add_filter( 'wp_insert_post_data', array( __CLASS__, 'on_save' ), 10, 2 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	/**
	 * Adds missing anchors when a post or page is saved.
	 *
	 * @param array $data    Slashed post data.
	 * @param array $postarr Raw post array.
	 * @return array
	 */
	public static function on_save( $data, $postarr ) {
		unset( $postarr );
		if ( empty( $data['post_content'] ) || ! in_array( $data['post_type'], array( 'post', 'page', 'revision' ), true ) ) {
			return $data;
		}
		$content = wp_unslash( $data['post_content'] );
		$new     = self::add_ids( $content );
		if ( $new !== $content ) {
			$data['post_content'] = wp_slash( $new );
		}
		return $data;
	}

	/**
	 * Block content with an id on every heading and details block that has none.
	 *
	 * @param string $content Post content.
	 * @return string Unchanged when nothing was missing.
	 */
	public static function add_ids( $content ) {
		if ( false === strpos( $content, '<!-- wp:heading' ) && false === strpos( $content, '<!-- wp:details' ) ) {
			return $content;
		}
		preg_match_all( '/\sid="([^"]+)"/', $content, $m );
		$used    = array_flip( $m[1] );
		$changed = false;
		$blocks  = self::walk( parse_blocks( $content ), $used, $changed );
		// Only re-serialize when something was added: everything else stays byte for byte as the editor saved it.
		return $changed ? serialize_blocks( $blocks ) : $content;
	}

	/**
	 * Adds the ids, recursively.
	 *
	 * @param array[] $blocks  Parsed blocks.
	 * @param array   $used    Ids in use (keys).
	 * @param bool    $changed Set when an id was added.
	 * @return array[]
	 */
	private static function walk( $blocks, &$used, &$changed ) {
		foreach ( $blocks as $n => $b ) {
			$tag = null;
			if ( 'core/heading' === $b['blockName'] ) {
				$tag = 'h[1-6]';
			} elseif ( 'core/details' === $b['blockName'] ) {
				$tag = 'details';
			}
			if ( $tag && isset( $b['innerContent'][0] ) && is_string( $b['innerContent'][0] ) ) {
				$first = $b['innerContent'][0];
				$text  = 'details' === $tag
					? ( preg_match( '#<summary[^>]*>(.*?)</summary>#s', $first, $s ) ? $s[1] : '' )
					: wp_strip_all_tags( $b['innerHTML'] );
				$slug  = sanitize_title( wp_strip_all_tags( html_entity_decode( $text, ENT_QUOTES ) ) );
				if ( preg_match( '#<(' . $tag . ')\b([^>]*)>#', $first, $open ) && ! preg_match( '/\sid=/', $open[2] ) && '' !== $slug ) {
					$id = $slug;
					for ( $i = 2; isset( $used[ $id ] ); $i++ ) {
						$id = $slug . '-' . $i;
					}
					$used[ $id ]                      = true;
					$with                             = '<' . $open[1] . ' id="' . esc_attr( $id ) . '"' . $open[2] . '>';
					$blocks[ $n ]['innerContent'][0]  = preg_replace( '#' . preg_quote( $open[0], '#' ) . '#', $with, $first, 1 );
					$blocks[ $n ]['innerHTML']        = preg_replace( '#' . preg_quote( $open[0], '#' ) . '#', $with, $b['innerHTML'], 1 );
					$changed                          = true;
				}
			}
			if ( ! empty( $b['innerBlocks'] ) ) {
				$blocks[ $n ]['innerBlocks'] = self::walk( $b['innerBlocks'], $used, $changed );
			}
		}
		return $blocks;
	}

	/**
	 * The copy button and hash handling on posts and pages.
	 */
	public static function enqueue() {
		if ( ! is_singular() ) {
			return;
		}
		$v = static fn( $f ) => TMMT_VERSION . '.' . (int) filemtime( TMMT_DIR . $f );
		wp_enqueue_style( 'tmmt-anchors', TMMT_URL . 'assets/css/anchors.css', array(), $v( 'assets/css/anchors.css' ) );
		wp_enqueue_script( 'tmmt-anchors', TMMT_URL . 'assets/js/anchors.js', array(), $v( 'assets/js/anchors.js' ), array( 'in_footer' => true, 'strategy' => 'defer' ) );
		wp_add_inline_script(
			'tmmt-anchors',
			'window.tmmtAnchors = ' . wp_json_encode(
				array(
					'copy'   => __( 'Copy link to this section', 'tm-meeting-tools' ),
					'copied' => __( 'Link copied', 'tm-meeting-tools' ),
				)
			) . ';',
			'before'
		);
	}
}
