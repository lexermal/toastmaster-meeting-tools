<?php
/**
 * Section links that anyone can copy (plan 6.4c), only on the pages chosen in the plugin settings
 * ("Pages with copyable section links"; default: the club's Resources and Roles pages, found by slug).
 * WordPress itself has an "HTML anchor" field per heading but no button to copy the link, so the plugin
 * keeps this feature, limited to the pages where admins collect links for resources. On those pages:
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
		add_action( 'admin_post_tmmt_save_anchor_pages', array( __CLASS__, 'handle_save' ) );
	}

	/** Option: page ids with copyable section links. Not set yet → default_pages(). */
	const OPTION = 'tmmt_anchor_pages';

	/**
	 * The club's Resources and Roles pages, when they exist (by slug).
	 *
	 * @return int[]
	 */
	public static function default_pages() {
		$ids = array();
		foreach ( array( 'resources', 'roles' ) as $slug ) {
			$page = get_page_by_path( $slug );
			if ( $page && 'publish' === $page->post_status ) {
				$ids[] = (int) $page->ID;
			}
		}
		return $ids;
	}

	/**
	 * Pages with copyable section links.
	 *
	 * @return int[]
	 */
	public static function pages() {
		$ids = get_option( self::OPTION, null );
		return is_array( $ids ) ? array_map( 'intval', $ids ) : self::default_pages();
	}

	/**
	 * Whether a post gets anchors. Revisions follow their page.
	 *
	 * @param int $post_id Post or revision.
	 * @return bool
	 */
	public static function enabled_for( $post_id ) {
		$post_id = (int) $post_id;
		$parent  = $post_id ? wp_is_post_revision( $post_id ) : false;
		return $post_id && in_array( $parent ? (int) $parent : $post_id, self::pages(), true );
	}

	/**
	 * Settings section (on the plugin's Settings page).
	 */
	public static function settings_section() {
		$chosen = self::pages();
		$pages  = get_pages( array( 'sort_column' => 'post_title' ) );
		?>
		<h2><?php esc_html_e( 'Pages with copyable section links', 'tm-meeting-tools' ); ?></h2>
		<p class="description"><?php esc_html_e( 'On these pages every heading gets a "#" button that copies a link to that section, for example to paste into a resource. WordPress has an "HTML anchor" field per heading, but no button to copy the link.', 'tm-meeting-tools' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="tmmt_save_anchor_pages">
			<?php wp_nonce_field( 'tmmt_save_anchor_pages' ); ?>
			<fieldset class="tmmt-anchor-pages">
				<legend class="screen-reader-text"><?php esc_html_e( 'Pages with copyable section links', 'tm-meeting-tools' ); ?></legend>
				<?php foreach ( $pages as $page ) : ?>
					<label><input type="checkbox" name="anchor_pages[]" value="<?php echo (int) $page->ID; ?>" <?php checked( in_array( (int) $page->ID, $chosen, true ) ); ?>> <?php echo esc_html( get_the_title( $page ) ); ?></label><br>
				<?php endforeach; ?>
			</fieldset>
			<?php submit_button( __( 'Save pages', 'tm-meeting-tools' ) ); ?>
		</form>
		<?php
	}

	/**
	 * Saves the chosen pages (an empty choice is stored too: then no page has the links).
	 */
	public static function handle_save() {
		TMMT_Admin::guard( 'tmmt_save_anchor_pages' );
		$ids = isset( $_POST['anchor_pages'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['anchor_pages'] ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		update_option( self::OPTION, array_values( array_filter( $ids ) ), false );
		TMMT_Admin::back( admin_url( 'admin.php?page=tmmt-settings' ), __( 'Settings saved.', 'tm-meeting-tools' ) );
	}

	/**
	 * Adds missing anchors when a post or page is saved.
	 *
	 * @param array $data    Slashed post data.
	 * @param array $postarr Raw post array.
	 * @return array
	 */
	public static function on_save( $data, $postarr ) {
		$id = ! empty( $postarr['ID'] ) ? (int) $postarr['ID'] : 0;
		if ( 'revision' === $data['post_type'] && ! empty( $data['post_parent'] ) ) {
			$id = (int) $data['post_parent'];
		}
		// A brand-new post has no id yet, so it can't be a chosen page: anchors come with its next save.
		if ( empty( $data['post_content'] ) || ! in_array( $data['post_type'], array( 'post', 'page', 'revision' ), true ) || ! self::enabled_for( $id ) ) {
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
	 * The copy button and hash handling on the chosen pages.
	 */
	public static function enqueue() {
		if ( ! is_singular() || ! self::enabled_for( get_queried_object_id() ) ) {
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
