<?php
/**
 * Smoke test for section anchors (plan 6.4c): only on pages chosen in the settings; there ids are added to
 * heading and details blocks on save, kept when a heading is renamed, existing ids untouched. Run with:
 *   docker compose run --rm -T -v $PWD/tests:/tests:ro cli wp eval-file /tests/anchors-smoke.php
 * Creates a draft page "Anchors smoke" and deletes it again.
 */

$fails = 0;
$ok    = function ( $cond, $msg ) use ( &$fails ) {
	echo ( $cond ? 'PASS ' : 'FAIL ' ) . $msg . "\n";
	if ( ! $cond ) {
		++$fails;
	}
};
wp_set_current_user( 1 );

$content = '<!-- wp:heading -->
<h2 class="wp-block-heading">Vocal variety</h2>
<!-- /wp:heading -->

<!-- wp:paragraph -->
<p>Intro text.</p>
<!-- /wp:paragraph -->

<!-- wp:details -->
<details class="wp-block-details"><summary>Eye contact</summary><!-- wp:heading {"level":3} -->
<h3 class="wp-block-heading">Eye contact</h3>
<!-- /wp:heading -->

<!-- wp:paragraph -->
<p>Look at one person per sentence.</p>
<!-- /wp:paragraph --></details>
<!-- /wp:details -->

<!-- wp:heading -->
<h2 class="wp-block-heading" id="keep-me">Already linked</h2>
<!-- /wp:heading -->

<!-- wp:heading -->
<h2 class="wp-block-heading">Fear &amp; confidence – Ärger</h2>
<!-- /wp:heading -->';

$before = get_option( TMMT_Anchors::OPTION, null );
$id     = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Anchors smoke', 'post_content' => $content ) );
update_option( TMMT_Anchors::OPTION, array() );
wp_update_post( array( 'ID' => $id, 'post_content' => $content ) );
$ok( false === strpos( get_post_field( 'post_content', $id ), 'id="vocal-variety"' ) && ! TMMT_Anchors::enabled_for( $id ), 'page not chosen in the settings: no anchors added' );
update_option( TMMT_Anchors::OPTION, array( $id ) );
$ok( TMMT_Anchors::enabled_for( $id ), 'chosen page has section links' );
wp_update_post( array( 'ID' => $id, 'post_content' => $content ) );
$saved = get_post_field( 'post_content', $id );
$ok( false !== strpos( $saved, '<h2 class="wp-block-heading" id="vocal-variety">' ) || false !== strpos( $saved, '<h2 id="vocal-variety" class="wp-block-heading">' ), 'heading gets an id from its text' );
$ok( false !== strpos( $saved, '<details id="eye-contact" class="wp-block-details">' ), 'details block gets an id from its summary' );
$ok( false !== strpos( $saved, 'id="eye-contact-2"' ), 'same text twice: unique id with -2' );
$ok( false !== strpos( $saved, 'id="keep-me"' ) && 1 === substr_count( $saved, 'id="keep-me"' ) && false === strpos( $saved, 'id="already-linked"' ), 'existing id untouched' );
$ok( false !== strpos( $saved, 'id="fear-confidence-arger"' ), 'special characters and umlauts: ' . ( preg_match( '/id="(fear[^"]*)"/', $saved, $m ) ? $m[1] : '?' ) );
$blocks = parse_blocks( $saved );
$ok( 'core/heading' === $blocks[0]['blockName'] && 'core/details' === $blocks[4]['blockName'] && 'core/heading' === $blocks[4]['innerBlocks'][0]['blockName'], 'blocks still parse as heading and details' );
$ok( false !== strpos( $saved, 'Look at one person per sentence.' ) && false !== strpos( $saved, '<!-- /wp:details -->' ), 'rest of the content unchanged' );

// Rename the heading: the id stays, so old links keep working.
$renamed = str_replace( '>Vocal variety<', '>Voice and variety<', $saved );
wp_update_post( array( 'ID' => $id, 'post_content' => $renamed ) );
$after = get_post_field( 'post_content', $id );
$ok( false !== strpos( $after, 'id="vocal-variety"' ) && false !== strpos( $after, 'Voice and variety' ) && false === strpos( $after, 'voice-and-variety' ), 'renamed heading keeps its id' );
$ok( TMMT_Anchors::add_ids( $after ) === $after, 'nothing missing: content left byte for byte' );
$plain = '<p>No blocks here</p><h2>Classic heading</h2>';
$ok( TMMT_Anchors::add_ids( $plain ) === $plain, 'classic content without blocks is left alone' );

wp_delete_post( $id, true );
// Default without a saved choice: the Resources and Roles pages by slug, if they exist.
delete_option( TMMT_Anchors::OPTION );
$expect = array_values( array_filter( array_map( static fn( $s ) => ( $p = get_page_by_path( $s ) ) && 'publish' === $p->post_status ? (int) $p->ID : 0, array( 'resources', 'roles' ) ) ) );
$ok( TMMT_Anchors::pages() === $expect, 'default pages: Resources and Roles by slug (' . implode( ',', $expect ) . ')' );
if ( null !== $before ) {
	update_option( TMMT_Anchors::OPTION, $before );
}
echo $fails ? "\n$fails FAILED\n" : "\nALL PASSED\n";
