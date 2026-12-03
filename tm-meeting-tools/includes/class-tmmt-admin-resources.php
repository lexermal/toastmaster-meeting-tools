<?php
/**
 * wp-admin: "Recommended resources". The topics are fixed (the recommendation rules know them); per topic
 * the club adds its own links (title, link, optional note, order).
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Resources admin.
 */
class TMMT_Admin_Resources {

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 12 );
		add_action( 'admin_post_tmmt_save_resources', array( __CLASS__, 'handle_save' ) );
		add_action( 'wp_ajax_tmmt_delete_resource', array( __CLASS__, 'handle_delete' ) );
	}

	/**
	 * Menu entry.
	 */
	public static function menu() {
		add_submenu_page( 'tmmt-meetings', __( 'Recommended resources', 'tm-meeting-tools' ), __( 'Recommended resources', 'tm-meeting-tools' ), tmmt_manage_cap(), 'tmmt-resources', array( __CLASS__, 'page' ) );
	}

	/**
	 * Page: one folded block per topic.
	 */
	public static function page() {
		$labels = TMMT_Resources::topics();
		$by     = TMMT_Resources::by_topic();
		?>
		<div class="wrap tmmt-admin">
			<h1><?php esc_html_e( 'Recommended resources', 'tm-meeting-tools' ); ?></h1>
			<p><?php esc_html_e( 'Add your club\'s links (videos, PDFs, pages) for each topic. When the plugin gives a member a tip about that topic, in a recap e-mail or on their progress page, it adds one of these links.', 'tm-meeting-tools' ); ?></p>
			<ul class="tmmt-help">
				<li><?php esc_html_e( 'With several links in a topic, a member gets the top one first and the next one the time after. Drag the handle to change the order, then save.', 'tm-meeting-tools' ); ?></li>
				<li><?php esc_html_e( 'The note is optional. Members see it in brackets after the link, in e-mails and on their progress page, e.g. "4 min video".', 'tm-meeting-tools' ); ?></li>
				<li><?php esc_html_e( 'A speech skill without any link gets no tip at all. A role\'s links are all listed in the e-mail a member gets before holding that role for the first time.', 'tm-meeting-tools' ); ?></li>
				<li><?php esc_html_e( 'To link to one section of a club page, copy its address with the # icon next to the heading.', 'tm-meeting-tools' ); ?></li>
			</ul>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="tmmt_save_resources">
				<?php wp_nonce_field( 'tmmt_save_resources' ); ?>
				<?php foreach ( TMMT_Resources::topic_groups() as $group => $topics ) : ?>
					<h2><?php echo esc_html( $group ); ?></h2>
					<?php foreach ( $topics as $topic => $default ) : ?>
						<?php $list = isset( $by[ $topic ] ) ? $by[ $topic ] : array(); ?>
						<details class="tmmt-topic">
							<summary><strong><?php echo esc_html( $labels[ $topic ] ); ?></strong> <span class="description">(<?php echo esc_html( sprintf( /* translators: %d: number of resources. */ _n( '%d resource', '%d resources', count( $list ), 'tm-meeting-tools' ), count( $list ) ) ); ?>)</span></summary>
							<div class="tmmt-table-wrap">
							<table class="widefat striped tmmt-resource-list">
								<thead><tr>
									<th class="tmmt-drag-col"><span class="screen-reader-text"><?php esc_html_e( 'Order', 'tm-meeting-tools' ); ?></span></th>
									<th><?php esc_html_e( 'Title', 'tm-meeting-tools' ); ?></th>
									<th><?php esc_html_e( 'Link', 'tm-meeting-tools' ); ?></th>
									<th><?php esc_html_e( 'Note (optional)', 'tm-meeting-tools' ); ?></th>
									<th><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'tm-meeting-tools' ); ?></span></th>
								</tr></thead>
								<tbody>
								<?php foreach ( array_merge( $list, array( null ) ) as $i => $r ) : ?>
									<?php $n = $r ? 'res[' . $r['id'] . ']' : 'new[' . $topic . ']'; ?>
									<tr<?php echo $r ? '' : ' class="tmmt-new-row"'; ?>>
										<td class="tmmt-drag-col">
											<?php if ( $r ) : ?>
												<span class="tmmt-drag dashicons dashicons-menu" title="<?php esc_attr_e( 'Drag to change the order', 'tm-meeting-tools' ); ?>" aria-hidden="true"></span>
											<?php endif; ?>
											<input type="hidden" class="tmmt-sort" name="<?php echo esc_attr( $n ); ?>[sort_order]" value="<?php echo esc_attr( $r ? $r['sort_order'] : ( $i + 1 ) * 10 ); ?>">
										</td>
										<td><input type="text" name="<?php echo esc_attr( $n ); ?>[title]" value="<?php echo esc_attr( $r ? $r['title'] : '' ); ?>" placeholder="<?php echo esc_attr( $r ? '' : __( 'New resource', 'tm-meeting-tools' ) ); ?>" aria-label="<?php esc_attr_e( 'Title', 'tm-meeting-tools' ); ?>"></td>
										<td><input type="text" class="regular-text" name="<?php echo esc_attr( $n ); ?>[link]" value="<?php echo esc_attr( $r ? $r['link'] : '' ); ?>" aria-label="<?php esc_attr_e( 'Link', 'tm-meeting-tools' ); ?>"></td>
										<td><input type="text" name="<?php echo esc_attr( $n ); ?>[note]" value="<?php echo esc_attr( $r ? $r['note'] : '' ); ?>" placeholder="<?php esc_attr_e( 'e.g. 4 min', 'tm-meeting-tools' ); ?>" aria-label="<?php esc_attr_e( 'Note', 'tm-meeting-tools' ); ?>"></td>
										<td><?php if ( $r ) : ?><button type="button" class="button-link tmmt-delete tmmt-resource-remove" data-id="<?php echo (int) $r['id']; ?>"><?php esc_html_e( 'Remove', 'tm-meeting-tools' ); ?></button><?php endif; ?></td>
									</tr>
								<?php endforeach; ?>
								</tbody>
							</table>
							</div>
						</details>
					<?php endforeach; ?>
				<?php endforeach; ?>
				<?php submit_button( __( 'Save resources', 'tm-meeting-tools' ) ); ?>
			</form>
		</div>
		<script>
		// Removes in the background, so text typed elsewhere on the page and not yet saved is kept.
		document.querySelectorAll( '.tmmt-resource-remove' ).forEach( function ( button ) {
			button.addEventListener( 'click', function () {
				if ( ! window.confirm( <?php echo wp_json_encode( __( 'Remove this resource?', 'tm-meeting-tools' ) ); ?> ) ) {
					return;
				}
				button.disabled = true;
				var data = new URLSearchParams( { action: 'tmmt_delete_resource', id: button.dataset.id, _ajax_nonce: <?php echo wp_json_encode( wp_create_nonce( 'tmmt_delete_resource' ) ); ?> } );
				fetch( <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>, { method: 'POST', credentials: 'same-origin', body: data } )
					.then( function ( response ) {
						if ( ! response.ok ) {
							throw new Error( response.status );
						}
						var topic = button.closest( '.tmmt-topic' );
						button.closest( 'tr' ).remove();
						var count = topic.querySelectorAll( '.tmmt-resource-remove' ).length;
						topic.querySelector( 'summary .description' ).textContent = '(' + ( 1 === count ? <?php echo wp_json_encode( __( '1 resource', 'tm-meeting-tools' ) ); ?> : <?php echo wp_json_encode( __( '%d resources', 'tm-meeting-tools' ) ); ?>.replace( '%d', count ) ) + ')';
					} )
					.catch( function () {
						button.disabled = false;
						window.alert( <?php echo wp_json_encode( __( 'Could not remove it. Reload the page and try again.', 'tm-meeting-tools' ) ); ?> );
					} );
			} );
		} );
		</script>
		<?php
	}

	/**
	 * Removes one resource right away (the "Remove" button).
	 */
	public static function handle_delete() {
		check_ajax_referer( 'tmmt_delete_resource' );
		if ( ! current_user_can( tmmt_manage_cap() ) ) {
			wp_send_json_error( null, 403 );
		}
		TMMT_Resources::delete( isset( $_POST['id'] ) ? (int) $_POST['id'] : 0 );
		wp_send_json_success();
	}

	/**
	 * Saves changed and new resources.
	 */
	public static function handle_save() {
		TMMT_Admin::guard( 'tmmt_save_resources' );
		$post = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- cleaned in TMMT_Resources.
		$err  = null;
		$existing = array();
		foreach ( TMMT_Resources::by_topic() as $list ) {
			foreach ( $list as $r ) {
				$existing[ $r['id'] ] = $r['topic'];
			}
		}
		foreach ( isset( $post['res'] ) ? (array) $post['res'] : array() as $id => $raw ) {
			if ( ! isset( $existing[ (int) $id ] ) ) {
				continue;
			}
			$res = TMMT_Resources::save( array( 'id' => (int) $id, 'topic' => $existing[ (int) $id ] ) + (array) $raw );
			$err = is_wp_error( $res ) ? $res : $err;
		}
		foreach ( isset( $post['new'] ) ? (array) $post['new'] : array() as $topic => $raw ) {
			if ( '' === trim( (string) ( isset( $raw['title'] ) ? $raw['title'] : '' ) ) && '' === trim( (string) ( isset( $raw['link'] ) ? $raw['link'] : '' ) ) ) {
				continue;
			}
			$res = TMMT_Resources::save( array( 'topic' => (string) $topic ) + (array) $raw );
			$err = is_wp_error( $res ) ? $res : $err;
		}
		TMMT_Admin::back( admin_url( 'admin.php?page=tmmt-resources' ), $err ? $err : __( 'Resources saved.', 'tm-meeting-tools' ) );
	}
}
