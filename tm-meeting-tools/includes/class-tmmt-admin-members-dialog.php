<?php
/**
 * wp-admin members: the one dialog that adds or edits a member (name, Toastmasters ID, membership,
 * pause date, mentor, feature flags). The Edit buttons fill it from their data-tmmt-member JSON.
 *
 * @package TM_Meeting_Tools
 */

defined( 'ABSPATH' ) || exit;

/**
 * Add / edit member dialog.
 */
class TMMT_Admin_Members_Dialog {

	/**
	 * Membership labels.
	 *
	 * @return array<string,string>
	 */
	public static function membership_labels() {
		return array(
			'active'   => __( 'Active', 'tm-meeting-tools' ),
			'drifting' => __( 'Drifting', 'tm-meeting-tools' ),
			'inactive' => __( 'Inactive', 'tm-meeting-tools' ),
			'paused'   => __( 'Paused', 'tm-meeting-tools' ),
			'departed' => __( 'Departed', 'tm-meeting-tools' ),
		);
	}

	/**
	 * What an Edit button carries into the dialog.
	 *
	 * @param array $m Member.
	 * @return string JSON.
	 */
	public static function member_json( $m ) {
		return (string) wp_json_encode(
			array(
				'id'            => $m['id'],
				'name'          => $m['name'],
				'tm_id'         => $m['tm_id'],
				'membership'    => $m['membership'],
				'paused_until'  => (string) $m['paused_until'],
				'mentor_tm_id'  => $m['mentor_tm_id'],
				'mentor_name'   => $m['mentor_name'],
				'feature_flags' => $m['feature_flags'],
			)
		);
	}

	/**
	 * The dialog and its script.
	 *
	 * @param array[] $members All members (mentor choices).
	 */
	public static function render( $members ) {
		$mentors = array_filter( $members, static fn( $m ) => '' !== $m['tm_id'] && 'departed' !== $m['membership'] );
		?>
		<dialog id="tmmt-member-dialog" class="tmmt-dialog tmmt-member-dialog" aria-labelledby="tmmt-member-title"
			data-title-add="<?php esc_attr_e( 'Add a member', 'tm-meeting-tools' ); ?>" data-title-edit="<?php esc_attr_e( 'Edit member', 'tm-meeting-tools' ); ?>"
			data-submit-add="<?php esc_attr_e( 'Add member', 'tm-meeting-tools' ); ?>" data-submit-edit="<?php esc_attr_e( 'Save', 'tm-meeting-tools' ); ?>">
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="tmmt_save_member">
				<?php wp_nonce_field( 'tmmt_save_member' ); ?>
				<input type="hidden" name="member_id" value="0">
				<?php // The mentor is only written when it changed, so an untouched easy-Speak mentor stays exactly as synced. ?>
				<input type="hidden" name="mentor_before" value="">
				<h2 id="tmmt-member-title"><?php esc_html_e( 'Add a member', 'tm-meeting-tools' ); ?></h2>
				<div class="tmmt-member-fields">
					<label><?php esc_html_e( 'Name', 'tm-meeting-tools' ); ?>
						<input type="text" name="name" required>
					</label>
					<label><?php esc_html_e( 'Toastmasters ID', 'tm-meeting-tools' ); ?>
						<input type="text" name="tm_id" maxlength="30" inputmode="numeric">
					</label>
					<label><?php esc_html_e( 'Membership', 'tm-meeting-tools' ); ?>
						<select name="membership">
							<?php foreach ( self::membership_labels() as $value => $label ) : ?>
								<option value="<?php echo esc_attr( $value ); ?>"><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
					</label>
					<label class="tmmt-paused-field" hidden><?php esc_html_e( 'Paused until', 'tm-meeting-tools' ); ?>
						<input type="date" name="paused_until">
					</label>
					<label class="tmmt-member-wide"><?php esc_html_e( 'Mentor', 'tm-meeting-tools' ); ?>
						<select name="mentor_tm_id">
							<option value=""><?php esc_html_e( 'No mentor', 'tm-meeting-tools' ); ?></option>
							<?php foreach ( $mentors as $m ) : ?>
								<option value="<?php echo esc_attr( $m['tm_id'] ); ?>"><?php echo esc_html( $m['name'] ); ?></option>
							<?php endforeach; ?>
						</select>
						<span class="description"><?php esc_html_e( 'The next member sync from easy-Speak replaces this with the mentor set there.', 'tm-meeting-tools' ); ?></span>
					</label>
				</div>
				<fieldset class="tmmt-member-flags">
					<legend><?php esc_html_e( 'Try out (feature flags)', 'tm-meeting-tools' ); ?></legend>
					<?php foreach ( TMMT_Admin_Members::flag_labels() as $flag => $label ) : ?>
						<label><input type="checkbox" name="feature_flags[]" value="<?php echo esc_attr( $flag ); ?>"> <?php echo esc_html( $label ); ?></label>
					<?php endforeach; ?>
				</fieldset>
				<p class="tmmt-actions">
					<button type="submit" class="button button-primary tmmt-member-submit"><?php esc_html_e( 'Add member', 'tm-meeting-tools' ); ?></button>
					<button type="submit" class="button" formmethod="dialog" formnovalidate><?php esc_html_e( 'Cancel', 'tm-meeting-tools' ); ?></button>
				</p>
			</form>
		</dialog>
		<script>
		( function () {
			var d = document.getElementById( 'tmmt-member-dialog' );
			var f = d.querySelector( 'form' );
			// Through f.elements: f.name and f.id would be the form's own properties.
			var el = function ( n ) { return f.elements[ n ]; };
			var paused = function () {
				var on = 'paused' === el( 'membership' ).value;
				d.querySelector( '.tmmt-paused-field' ).hidden = ! on;
				el( 'paused_until' ).required = on;
			};
			el( 'membership' ).addEventListener( 'change', paused );
			document.querySelectorAll( '[data-tmmt-member]' ).forEach( function ( b ) {
				b.addEventListener( 'click', function () {
					var m = JSON.parse( b.dataset.tmmtMember || '{}' );
					var edit = !! m.id;
					var mentor = el( 'mentor_tm_id' );
					f.reset();
					f.querySelectorAll( '.tmmt-extra-mentor' ).forEach( function ( o ) { o.remove(); } );
					el( 'member_id' ).value = m.id || 0;
					el( 'name' ).value = m.name || '';
					el( 'tm_id' ).value = m.tm_id || '';
					el( 'membership' ).value = m.membership || 'active';
					el( 'paused_until' ).value = m.paused_until || '';
					// A mentor that is not in the list (e.g. departed) still shows, so saving keeps it.
					if ( m.mentor_tm_id && ! mentor.querySelector( 'option[value="' + CSS.escape( m.mentor_tm_id ) + '"]' ) ) {
						mentor.add( new Option( m.mentor_name || m.mentor_tm_id, m.mentor_tm_id ) );
						mentor.lastElementChild.className = 'tmmt-extra-mentor';
					}
					mentor.value = m.mentor_tm_id || '';
					el( 'mentor_before' ).value = m.mentor_tm_id || '';
					Array.prototype.forEach.call( mentor.options, function ( o ) { o.disabled = !! o.value && o.value === m.tm_id; } );
					f.querySelectorAll( '[name="feature_flags[]"]' ).forEach( function ( c ) { c.checked = ( m.feature_flags || [] ).indexOf( c.value ) > -1; } );
					d.querySelector( 'h2' ).textContent = edit ? d.dataset.titleEdit : d.dataset.titleAdd;
					d.querySelector( '.tmmt-member-submit' ).textContent = edit ? d.dataset.submitEdit : d.dataset.submitAdd;
					paused();
					d.showModal();
				} );
			} );
		}() );
		</script>
		<?php
	}
}
