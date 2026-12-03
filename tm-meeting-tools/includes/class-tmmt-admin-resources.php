<?php
/**
 * wp-admin: "Recommended resources". The topics are fixed (the recommendation rules know them); per topic
 * the club adds its own links (title, link, optional note, order) and may rename the topic's label.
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
			<p class="description"><?php esc_html_e( 'Tips in the recap e-mails and on the progress pages link to these. Each member gets the first resource of a topic they were not sent yet, in this order. A topic without resources is skipped. The Link field takes any address, e.g. a video, a PDF or a section of a club page copied with the # icon.', 'tm-meeting-tools' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="tmmt_save_resources">
				<?php wp_nonce_field( 'tmmt_save_resources' ); ?>
				<?php foreach ( TMMT_Resources::topic_groups() as $group => $topics ) : ?>
					<h2><?php echo esc_html( $group ); ?></h2>
					<?php foreach ( $topics as $topic => $default ) : ?>
						<?php $list = isset( $by[ $topic ] ) ? $by[ $topic ] : array(); ?>
						<details class="tmmt-topic">
							<summary><strong><?php echo esc_html( $labels[ $topic ] ); ?></strong> <span class="description">(<?php echo esc_html( sprintf( /* translators: %d: number of resources. */ _n( '%d resource', '%d resources', count( $list ), 'tm-meeting-tools' ), count( $list ) ) ); ?>)</span></summary>
							<p>
								<label><?php esc_html_e( 'Label', 'tm-meeting-tools' ); ?>
								<input type="text" class="regular-text" name="labels[<?php echo esc_attr( $topic ); ?>]" value="<?php echo esc_attr( $labels[ $topic ] ); ?>" placeholder="<?php echo esc_attr( $default ); ?>"></label>
							</p>
							<div class="tmmt-table-wrap">
							<table class="widefat striped">
								<thead><tr>
									<th><?php esc_html_e( 'Title', 'tm-meeting-tools' ); ?></th>
									<th><?php esc_html_e( 'Link', 'tm-meeting-tools' ); ?></th>
									<th><?php esc_html_e( 'Note (optional)', 'tm-meeting-tools' ); ?></th>
									<th><?php esc_html_e( 'Order', 'tm-meeting-tools' ); ?></th>
									<th><?php esc_html_e( 'Remove', 'tm-meeting-tools' ); ?></th>
								</tr></thead>
								<tbody>
								<?php foreach ( array_merge( $list, array( null ) ) as $i => $r ) : ?>
									<?php $n = $r ? 'res[' . $r['id'] . ']' : 'new[' . $topic . ']'; ?>
									<tr>
										<td><input type="text" name="<?php echo esc_attr( $n ); ?>[title]" value="<?php echo esc_attr( $r ? $r['title'] : '' ); ?>" placeholder="<?php echo esc_attr( $r ? '' : __( 'New resource', 'tm-meeting-tools' ) ); ?>" aria-label="<?php esc_attr_e( 'Title', 'tm-meeting-tools' ); ?>"></td>
										<td><input type="text" class="regular-text" name="<?php echo esc_attr( $n ); ?>[link]" value="<?php echo esc_attr( $r ? $r['link'] : '' ); ?>" aria-label="<?php esc_attr_e( 'Link', 'tm-meeting-tools' ); ?>"></td>
										<td><input type="text" name="<?php echo esc_attr( $n ); ?>[note]" value="<?php echo esc_attr( $r ? $r['note'] : '' ); ?>" placeholder="<?php esc_attr_e( 'e.g. 4 min', 'tm-meeting-tools' ); ?>" aria-label="<?php esc_attr_e( 'Note', 'tm-meeting-tools' ); ?>"></td>
										<td><input type="number" class="small-text" name="<?php echo esc_attr( $n ); ?>[sort_order]" value="<?php echo esc_attr( $r ? $r['sort_order'] : ( $i + 1 ) * 10 ); ?>" aria-label="<?php esc_attr_e( 'Order', 'tm-meeting-tools' ); ?>"></td>
										<td><?php if ( $r ) : ?><input type="checkbox" name="<?php echo esc_attr( $n ); ?>[remove]" value="1" aria-label="<?php esc_attr_e( 'Remove', 'tm-meeting-tools' ); ?>"><?php endif; ?></td>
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
		<?php
	}

	/**
	 * Saves labels, changed and new resources, removals.
	 */
	public static function handle_save() {
		TMMT_Admin::guard( 'tmmt_save_resources' );
		$post = wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- cleaned in TMMT_Resources.
		$err  = null;
		TMMT_Resources::save_labels( isset( $post['labels'] ) ? (array) $post['labels'] : array() );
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
			if ( ! empty( $raw['remove'] ) ) {
				TMMT_Resources::delete( (int) $id );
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
