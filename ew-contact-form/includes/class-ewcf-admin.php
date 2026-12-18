<?php
/**
 * Admin: submission list, detail view, deletion, protected file delivery, general settings.
 * Form management lives in class-ewcf-admin-forms.php.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class EWCF_Admin {

	const PER_PAGE = 20;
	const PAGE     = 'ewcf';
	const PAGE_SET = 'ewcf-settings';

	public static function cap() {
		return (string) apply_filters( 'ewcf_capability', 'manage_options' );
	}

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_post_ewcf_delete', array( __CLASS__, 'handle_delete' ) );
		add_action( 'admin_post_ewcf_file', array( __CLASS__, 'handle_file' ) );
		add_action( 'admin_post_ewcf_resend', array( __CLASS__, 'handle_resend' ) );
		add_action( 'admin_post_ewcf_bulk', array( __CLASS__, 'handle_bulk' ) );
	}

	public static function menu() {
		$unread = self::unread_count();
		$label  = 'EW Contact Form' . ( $unread ? ' <span class="awaiting-mod">' . (int) $unread . '</span>' : '' );
		$hook = add_menu_page( 'EW Contact Form', $label, self::cap(), self::PAGE, array( __CLASS__, 'page' ), 'dashicons-email-alt', 26 );
		// Optional list columns: shown under "Screen Options" > "Columns".
		add_action( 'load-' . $hook, array( __CLASS__, 'register_columns' ) );
		add_submenu_page( self::PAGE, __( 'Submissions', 'ew-contact-form' ), __( 'Submissions', 'ew-contact-form' ), self::cap(), self::PAGE, array( __CLASS__, 'page' ) );
		add_submenu_page( self::PAGE, __( 'Forms', 'ew-contact-form' ), __( 'Forms', 'ew-contact-form' ), self::cap(), EWCF_Admin_Forms::PAGE, array( 'EWCF_Admin_Forms', 'page' ) );
		add_submenu_page( self::PAGE, __( 'Settings', 'ew-contact-form' ), __( 'Settings', 'ew-contact-form' ), self::cap(), self::PAGE_SET, array( __CLASS__, 'settings_page' ) );
	}

	/** Registers the column picker of the submission list (Screen Options). */
	public static function register_columns() {
		$screen = get_current_screen();
		if ( ! $screen || isset( $_GET['view'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		add_filter( 'manage_' . $screen->id . '_columns', array( __CLASS__, 'columns' ) );
		add_filter( 'default_hidden_columns', array( __CLASS__, 'default_hidden' ), 10, 2 );
	}

	/** Whether the list needs a "Form" column (more than one form). */
	private static function show_form() {
		$ids = array_unique( array_merge( EWCF_Settings::form_ids(), array_map( 'strval', array_keys( EWCF_Storage::counts_by_form() ) ) ) );
		return count( $ids ) > 1;
	}

	/** Column ID for a custom field label. */
	private static function field_col( $label ) {
		return 'cf_' . substr( md5( $label ), 0, 8 );
	}

	/** @return string[] Labels of all custom fields of all forms (unique). */
	private static function field_labels() {
		$labels = array();
		foreach ( EWCF_Settings::form_ids() as $fid ) {
			$form = EWCF_Settings::form( $fid );
			if ( ! $form ) {
				continue;
			}
			foreach ( EWCF_Settings::fields( $form ) as $f ) {
				$labels[ self::field_col( $f['label'] ) ] = $f['label'];
			}
		}
		return $labels;
	}

	/** Fixed columns first; everything else can be switched on in Screen Options. */
	public static function columns( $cols ) {
		$cols = array(
			'cb'       => '',
			'received' => __( 'Received', 'ew-contact-form' ),
			'name'     => __( 'Name', 'ew-contact-form' ),
		);
		if ( self::show_form() ) {
			$cols['form'] = __( 'Form', 'ew-contact-form' );
		}
		$cols['expires']   = __( 'Deleted on', 'ew-contact-form' );
		$cols['email']     = __( 'Email', 'ew-contact-form' );
		$cols['phone']     = __( 'Phone', 'ew-contact-form' );
		$cols['selection'] = __( 'Selection', 'ew-contact-form' );
		$cols['files']     = __( 'Files', 'ew-contact-form' );
		foreach ( self::field_labels() as $key => $label ) {
			$cols[ $key ] = $label;
		}
		return $cols;
	}

	/** Hidden until the user switches them on. */
	public static function default_hidden( $hidden, $screen ) {
		$hidden = array_merge( (array) $hidden, array( 'email', 'phone', 'selection', 'files' ), array_keys( self::field_labels() ) );
		return $hidden;
	}

	/** Cell content of an optional column. */
	private static function cell( $key, array $r, array $files ) {
		switch ( $key ) {
			case 'email':
				return esc_html( $r['email'] );
			case 'phone':
				return esc_html( $r['phone'] );
			case 'selection':
				return esc_html( EWCF_Storage::choice_summary( $r ) );
			case 'files':
				return esc_html( count( $files ) );
		}
		foreach ( EWCF_Storage::fields_of_row( $r ) as $f ) {
			if ( self::field_col( $f['label'] ) === $key ) {
				return esc_html( $f['value'] );
			}
		}
		return '';
	}

	private static function unread_count() {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . EWCF_Storage::table() . ' WHERE is_read = 0' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/* ---------------------------------------------------------------
	 * Pages
	 * ------------------------------------------------------------- */

	public static function page() {
		if ( ! current_user_can( self::cap() ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'ew-contact-form' ), 403 );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['view'] ) ) {
			self::view( absint( $_GET['view'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		self::list_view();
	}

	private static function list_view() {
		global $wpdb;
		$table = EWCF_Storage::table();
		$paged = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$filter = isset( $_GET['form_id'] ) && is_string( $_GET['form_id'] ) ? sanitize_key( wp_unslash( $_GET['form_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$counts = EWCF_Storage::counts_by_form();
		$all    = array_sum( $counts );
		$total  = '' === $filter ? $all : ( isset( $counts[ $filter ] ) ? $counts[ $filter ] : 0 );
		$limit  = array( self::PER_PAGE, ( $paged - 1 ) * self::PER_PAGE );
		if ( '' === $filter ) {
			$query = $wpdb->prepare( "SELECT * FROM {$table} ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d", $limit ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		} else {
			$query = $wpdb->prepare( "SELECT * FROM {$table} WHERE form_id = %s ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d", array_merge( array( $filter ), $limit ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
		$rows = $wpdb->get_results( $query, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		// Forms from the settings plus those that still have submissions.
		$form_ids  = array_values( array_unique( array_merge( EWCF_Settings::form_ids(), array_map( 'strval', array_keys( $counts ) ) ) ) );
		$show_form = count( $form_ids ) > 1;
		$screen    = get_current_screen();
		$cols      = array_diff_key( get_column_headers( $screen ), array( 'cb' => 1 ) );
		$hidden    = get_hidden_columns( $screen );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Submissions', 'ew-contact-form' ); ?></h1>
			<?php $deleted = isset( $_GET['deleted'] ) ? absint( $_GET['deleted'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
			<?php if ( $deleted ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html( sprintf( /* translators: %d: number of submissions */ _n( '%d submission deleted.', '%d submissions deleted.', $deleted, 'ew-contact-form' ), $deleted ) ); ?></p></div>
			<?php endif; ?>
			<?php
			$marked  = isset( $_GET['marked'] ) ? absint( $_GET['marked'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$as_read = isset( $_GET['mark'] ) && 'read' === $_GET['mark']; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$days    = EWCF_Settings::retention_days();
			?>
			<?php if ( $marked ) : ?>
				<div class="notice notice-success is-dismissible"><p>
					<?php
					if ( $as_read ) {
						/* translators: %d: number of submissions */
						$marked_text = _n( '%d submission marked as read.', '%d submissions marked as read.', $marked, 'ew-contact-form' );
					} else {
						/* translators: %d: number of submissions */
						$marked_text = _n( '%d submission marked as unread.', '%d submissions marked as unread.', $marked, 'ew-contact-form' );
					}
					echo esc_html( sprintf( $marked_text, $marked ) );
					?>
				</p></div>
			<?php endif; ?>
			<p>
				<?php
				echo esc_html(
					sprintf(
						/* translators: %d: number of days */
						_n( 'Submissions are deleted automatically, together with their files, %d day after they are received.', 'Submissions are deleted automatically, together with their files, %d days after they are received.', $days, 'ew-contact-form' ),
						$days
					)
				);
				?>
			</p>
			<?php if ( $show_form ) : ?>
				<ul class="subsubsub">
					<li><a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE ) ); ?>"<?php echo '' === $filter ? ' class="current" aria-current="page"' : ''; ?>><?php esc_html_e( 'All', 'ew-contact-form' ); ?> <span class="count">(<?php echo (int) $all; ?>)</span></a></li>
					<?php foreach ( $form_ids as $fid ) : ?>
						<li> | <a href="<?php echo esc_url( add_query_arg( array( 'page' => self::PAGE, 'form_id' => $fid ), admin_url( 'admin.php' ) ) ); ?>"<?php echo $filter === $fid ? ' class="current" aria-current="page"' : ''; ?>><?php echo esc_html( EWCF_Settings::title( $fid ) . ( EWCF_Settings::exists( $fid ) ? '' : ' ' . __( '(deleted)', 'ew-contact-form' ) ) ); ?> <span class="count">(<?php echo (int) ( isset( $counts[ $fid ] ) ? $counts[ $fid ] : 0 ); ?>)</span></a></li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="var f=this;if(!f.bulk_action.value){return false;}if(!f.querySelector('tbody input[type=checkbox]:checked')){alert('<?php echo esc_js( __( 'Please select entries first.', 'ew-contact-form' ) ); ?>');return false;}return f.bulk_action.value!=='delete'||confirm('<?php echo esc_js( __( 'Permanently delete the selected submissions and their files?', 'ew-contact-form' ) ); ?>');">
			<input type="hidden" name="action" value="ewcf_bulk">
			<input type="hidden" name="paged" value="<?php echo esc_attr( $paged ); ?>">
			<input type="hidden" name="form_id" value="<?php echo esc_attr( $filter ); ?>">
			<?php wp_nonce_field( 'ewcf_bulk' ); ?>
			<div class="tablenav top">
				<div class="alignleft actions bulkactions">
					<label for="ewcf-bulk-action" class="screen-reader-text"><?php esc_html_e( 'Bulk actions', 'ew-contact-form' ); ?></label>
					<select name="bulk_action" id="ewcf-bulk-action">
						<option value=""><?php esc_html_e( 'Bulk actions', 'ew-contact-form' ); ?></option>
						<option value="unread"><?php esc_html_e( 'Mark as unread', 'ew-contact-form' ); ?></option>
						<option value="read"><?php esc_html_e( 'Mark as read', 'ew-contact-form' ); ?></option>
						<option value="delete"><?php esc_html_e( 'Delete', 'ew-contact-form' ); ?></option>
					</select>
					<button type="submit" class="button action"><?php esc_html_e( 'Apply', 'ew-contact-form' ); ?></button>
				</div>
			</div>
			<table class="widefat striped">
				<thead><tr>
					<td class="manage-column column-cb check-column"><input type="checkbox" aria-label="<?php esc_attr_e( 'Select all', 'ew-contact-form' ); ?>"></td>
					<?php foreach ( $cols as $key => $title ) : ?>
						<th scope="col" id="<?php echo esc_attr( $key ); ?>" class="manage-column column-<?php echo esc_attr( $key ); ?><?php echo in_array( $key, $hidden, true ) ? ' hidden' : ''; ?>"><?php echo esc_html( $title ); ?></th>
					<?php endforeach; ?>
				</tr></thead>
				<tbody>
				<?php if ( ! $rows ) : ?>
					<tr><td colspan="<?php echo (int) count( $cols ) + 1; ?>"><?php esc_html_e( 'No submissions yet.', 'ew-contact-form' ); ?></td></tr>
				<?php endif; ?>
				<?php foreach ( $rows as $r ) : ?>
					<?php
					$url   = add_query_arg( array( 'page' => self::PAGE, 'view' => (int) $r['id'] ), admin_url( 'admin.php' ) );
					$files = EWCF_Storage::decode_files( $r['files'] );
					?>
					<tr>
						<th scope="row" class="check-column"><input type="checkbox" name="ids[]" value="<?php echo esc_attr( (int) $r['id'] ); ?>" aria-label="<?php /* translators: %s: name of the sender */ echo esc_attr( sprintf( __( 'Select submission from %s', 'ew-contact-form' ), $r['name'] ) ); ?>"></th>
						<?php foreach ( $cols as $key => $title ) : ?>
							<?php
							$cls = 'column-' . $key . ( in_array( $key, $hidden, true ) ? ' hidden' : '' );
							if ( 'received' === $key ) :
								?>
								<td class="<?php echo esc_attr( $cls ); ?>" data-colname="<?php echo esc_attr( $title ); ?>"><a href="<?php echo esc_url( $url ); ?>"><?php echo esc_html( self::fmt( strtotime( $r['created_at'] . ' UTC' ) ) ); ?></a></td>
							<?php elseif ( 'name' === $key ) : ?>
								<td class="<?php echo esc_attr( $cls ); ?>"><a href="<?php echo esc_url( $url ); ?>"><?php echo $r['is_read'] ? '' : '<strong>'; echo esc_html( $r['name'] ); echo $r['is_read'] ? '' : '</strong>'; ?></a></td>
							<?php elseif ( 'form' === $key ) : ?>
								<td class="<?php echo esc_attr( $cls ); ?>"><?php echo esc_html( EWCF_Settings::title( $r['form_id'] ) ); ?></td>
							<?php elseif ( 'expires' === $key ) : ?>
								<td class="<?php echo esc_attr( $cls ); ?>"><?php echo esc_html( self::fmt( EWCF_Storage::expires_at( $r['created_at'] ), true ) ); ?></td>
							<?php else : ?>
								<td class="<?php echo esc_attr( $cls ); ?>"><?php echo self::cell( $key, $r, $files ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in cell() ?></td>
							<?php endif; ?>
						<?php endforeach; ?>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			</form>
			<?php
			$links = paginate_links(
				array(
					'base'      => add_query_arg( 'paged', '%#%' ),
					'format'    => '',
					'current'   => $paged,
					'total'     => max( 1, (int) ceil( $total / self::PER_PAGE ) ),
					'prev_text' => '‹',
					'next_text' => '›',
				)
			);
			if ( $links ) {
				echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post( $links ) . '</div></div>';
			}
			?>
		</div>
		<?php
	}

	private static function view( $id ) {
		global $wpdb;
		$row = EWCF_Storage::get( $id );
		if ( ! $row ) {
			echo '<div class="wrap"><h1>' . esc_html__( 'Submission', 'ew-contact-form' ) . '</h1><p>' . esc_html__( 'This submission does not exist (any more).', 'ew-contact-form' ) . '</p><p><a href="' . esc_url( admin_url( 'admin.php?page=' . self::PAGE ) ) . '">' . esc_html__( 'Back to list', 'ew-contact-form' ) . '</a></p></div>';
			return;
		}
		if ( ! $row['is_read'] ) {
			$wpdb->update( EWCF_Storage::table(), array( 'is_read' => 1 ), array( 'id' => (int) $id ), array( '%d' ), array( '%d' ) );
		}
		$files = EWCF_Storage::decode_files( $row['files'] );
		?>
		<div class="wrap">
			<h1><?php /* translators: %s: name of the sender */ echo esc_html( sprintf( __( 'Submission from %s', 'ew-contact-form' ), $row['name'] ) ); ?></h1>
			<p><a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE ) ); ?>">&larr; <?php esc_html_e( 'Back to list', 'ew-contact-form' ); ?></a></p>
			<?php if ( isset( $_GET['resent'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
				<?php if ( '1' === $_GET['resent'] ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
					<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Notification sent again.', 'ew-contact-form' ); ?></p></div>
				<?php else : ?>
					<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'The email could not be sent. Please check the mail settings of the website.', 'ew-contact-form' ); ?></p></div>
				<?php endif; ?>
			<?php endif; ?>
			<table class="form-table" role="presentation">
				<tr><th><?php esc_html_e( 'Received', 'ew-contact-form' ); ?></th><td><?php echo esc_html( self::fmt( strtotime( $row['created_at'] . ' UTC' ) ) ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Deleted on', 'ew-contact-form' ); ?></th><td><?php echo esc_html( self::fmt( EWCF_Storage::expires_at( $row['created_at'] ), true ) ); ?></td></tr>
				<tr><th><?php esc_html_e( 'View link', 'ew-contact-form' ); ?></th><td><input type="text" readonly class="large-text code" value="<?php echo esc_attr( EWCF_View::url( EWCF_Storage::ensure_token( $row ) ) ); ?>" onclick="this.select()"><p class="description"><?php esc_html_e( 'Accessible without login, valid until automatic deletion. Same link as in the notification email.', 'ew-contact-form' ); ?></p></td></tr>
				<tr><th><?php esc_html_e( 'Form', 'ew-contact-form' ); ?></th><td><?php echo esc_html( EWCF_Settings::title( $row['form_id'] ) ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Name', 'ew-contact-form' ); ?></th><td><?php echo esc_html( $row['name'] ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Email', 'ew-contact-form' ); ?></th><td><?php echo '' !== $row['email'] ? '<a href="' . esc_url( EWCF_View::mailto( $row['email'] ) ) . '">' . esc_html( $row['email'] ) . '</a>' : '–'; ?></td></tr>
				<tr><th><?php esc_html_e( 'Phone', 'ew-contact-form' ); ?></th><td><?php echo '' !== $row['phone'] ? '<a href="tel:' . esc_attr( preg_replace( '/[^0-9+]/', '', $row['phone'] ) ) . '">' . esc_html( $row['phone'] ) . '</a>' : '–'; ?></td></tr>
				<?php foreach ( EWCF_Storage::fields_of_row( $row ) as $fd ) : ?>
					<tr><th><?php echo esc_html( $fd['label'] ); ?></th><td><?php echo '' !== $fd['value'] ? esc_html( $fd['value'] ) : '–'; ?></td></tr>
				<?php endforeach; ?>
				<tr><th><?php esc_html_e( 'Message', 'ew-contact-form' ); ?></th><td><?php echo nl2br( esc_html( $row['message'] ) ); ?></td></tr>
				<?php if ( $files ) : ?>
					<tr><th><?php esc_html_e( 'Files', 'ew-contact-form' ); ?></th><td>
						<div style="display:flex;flex-wrap:wrap;gap:12px">
						<?php foreach ( $files as $i => $f ) : ?>
							<?php $src = self::file_url( (int) $id, (int) $i ); ?>
							<?php if ( 'pdf' === strtolower( pathinfo( $f, PATHINFO_EXTENSION ) ) ) : ?>
								<a href="<?php echo esc_url( $src ); ?>" target="_blank" rel="noopener" style="display:flex;align-items:center;justify-content:center;width:160px;height:160px;border:1px solid #c3c4c7;border-radius:3px;text-decoration:none;font-weight:600"><?php /* translators: %d: position of the file */ echo esc_html( sprintf( __( 'Open PDF %d', 'ew-contact-form' ), (int) $i + 1 ) ); ?></a>
							<?php else : ?>
								<a href="<?php echo esc_url( $src ); ?>" target="_blank" rel="noopener">
									<img src="<?php echo esc_url( $src ); ?>" alt="" style="width:160px;height:160px;object-fit:cover;border:1px solid #c3c4c7;border-radius:3px">
								</a>
							<?php endif; ?>
						<?php endforeach; ?>
						</div>
					</td></tr>
				<?php endif; ?>
			</table>
			<?php if ( EWCF_Settings::exists( $row['form_id'] ) ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin-right:16px">
				<input type="hidden" name="action" value="ewcf_resend">
				<input type="hidden" name="id" value="<?php echo esc_attr( (int) $id ); ?>">
				<?php wp_nonce_field( 'ewcf_resend_' . (int) $id ); ?>
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Resend notification', 'ew-contact-form' ); ?></button>
			</form>
			<?php else : ?>
				<p class="description"><?php esc_html_e( 'The form of this submission has been deleted, so the notification cannot be resent.', 'ew-contact-form' ); ?></p>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block" onsubmit="return confirm('<?php echo esc_js( __( 'Permanently delete this submission and its files?', 'ew-contact-form' ) ); ?>');">
				<input type="hidden" name="action" value="ewcf_delete">
				<input type="hidden" name="id" value="<?php echo esc_attr( (int) $id ); ?>">
				<?php wp_nonce_field( 'ewcf_delete_' . (int) $id ); ?>
				<button type="submit" class="button button-link-delete"><?php esc_html_e( 'Delete now', 'ew-contact-form' ); ?></button>
			</form>
		</div>
		<?php
	}

	private static function fmt( $ts, $date_only = false ) {
		$format = get_option( 'date_format' );
		if ( ! $date_only ) {
			$format .= ', ' . get_option( 'time_format' );
		}
		return wp_date( $format, (int) $ts );
	}

	private static function file_url( $id, $index ) {
		return wp_nonce_url(
			add_query_arg(
				array( 'action' => 'ewcf_file', 'id' => $id, 'i' => $index ),
				admin_url( 'admin-post.php' )
			),
			'ewcf_file_' . $id . '_' . $index
		);
	}

	/* ---------------------------------------------------------------
	 * Actions
	 * ------------------------------------------------------------- */

	public static function handle_delete() {
		if ( ! current_user_can( self::cap() ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'ew-contact-form' ), 403 );
		}
		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		check_admin_referer( 'ewcf_delete_' . $id );
		EWCF_Storage::delete( $id );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE . '&deleted=1' ) );
		exit;
	}

	/** Bulk actions in the submission list (delete, mark as read/unread). */
	public static function handle_bulk() {
		if ( ! current_user_can( self::cap() ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'ew-contact-form' ), 403 );
		}
		check_admin_referer( 'ewcf_bulk' );
		$action = isset( $_POST['bulk_action'] ) ? sanitize_key( wp_unslash( $_POST['bulk_action'] ) ) : '';
		$ids    = isset( $_POST['ids'] ) && is_array( $_POST['ids'] ) ? array_map( 'absint', wp_unslash( $_POST['ids'] ) ) : array();
		$ids    = array_slice( array_values( array_unique( array_filter( $ids ) ) ), 0, 200 );
		$paged  = isset( $_POST['paged'] ) ? max( 1, absint( $_POST['paged'] ) ) : 1;
		$count  = 0;
		$args   = array( 'page' => self::PAGE );
		$filter = isset( $_POST['form_id'] ) && is_string( $_POST['form_id'] ) ? sanitize_key( wp_unslash( $_POST['form_id'] ) ) : '';
		if ( '' !== $filter ) {
			$args['form_id'] = $filter;
		}
		if ( 'delete' === $action ) {
			foreach ( $ids as $id ) {
				if ( EWCF_Storage::delete( $id ) ) {
					++$count;
				}
			}
			if ( $count ) {
				$args['deleted'] = $count;
			}
		} elseif ( $ids && in_array( $action, array( 'read', 'unread' ), true ) ) {
			global $wpdb;
			$marks = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			$count = (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . EWCF_Storage::table() . " SET is_read = %d WHERE id IN ({$marks})", array_merge( array( 'read' === $action ? 1 : 0 ), $ids ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
			if ( $count ) {
				$args['marked'] = $count;
				$args['mark']   = $action;
			}
			if ( $paged > 1 ) {
				$args['paged'] = $paged;
			}
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/** Sends the notification email for a submission again to the configured recipient. */
	public static function handle_resend() {
		if ( ! current_user_can( self::cap() ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'ew-contact-form' ), 403 );
		}
		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		check_admin_referer( 'ewcf_resend_' . $id );
		$row = EWCF_Storage::get( $id );
		if ( ! $row ) {
			wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE ) );
			exit;
		}
		$ok = EWCF_Submit::resend( $row );
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'   => self::PAGE,
					'view'   => $id,
					'resent' => $ok ? 1 : 0,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/** Delivers a file only to authorised, logged-in users with a valid nonce. */
	public static function handle_file() {
		if ( ! current_user_can( self::cap() ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'ew-contact-form' ), 403 );
		}
		$id    = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		$index = isset( $_GET['i'] ) ? absint( $_GET['i'] ) : 0;
		check_admin_referer( 'ewcf_file_' . $id . '_' . $index );

		$row = EWCF_Storage::get( $id );
		if ( ! $row ) {
			wp_die( esc_html__( 'Not found.', 'ew-contact-form' ), 404 );
		}
		$files = EWCF_Storage::decode_files( $row['files'] );
		if ( ! isset( $files[ $index ] ) ) {
			wp_die( esc_html__( 'Not found.', 'ew-contact-form' ), 404 );
		}
		$path = EWCF_Storage::file_path( $files[ $index ] );
		if ( ! $path || ! is_file( $path ) ) {
			wp_die( esc_html__( 'Not found.', 'ew-contact-form' ), 404 );
		}
		$ext   = pathinfo( $path, PATHINFO_EXTENSION );
		$types = array(
			'jpg'  => 'image/jpeg',
			'png'  => 'image/png',
			'webp' => 'image/webp',
			'gif'  => 'image/gif',
			'pdf'  => 'application/pdf',
		);
		// PDFs are delivered as a download, not opened in the browser.
		$disposition = 'pdf' === $ext ? 'attachment' : 'inline';

		nocache_headers();
		header( 'Content-Type: ' . $types[ $ext ] );
		header( 'Content-Length: ' . filesize( $path ) );
		header( 'X-Content-Type-Options: nosniff' );
		header( "Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; sandbox" );
		header( 'Content-Disposition: ' . $disposition . '; filename="submission-' . (int) $id . '-' . ( (int) $index + 1 ) . '.' . $ext . '"' );
		readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
		exit;
	}

	/* ---------------------------------------------------------------
	 * Settings
	 * ------------------------------------------------------------- */

	public static function register_settings() {
		// Separate group: options.php overwrites all options of the submitted group.
		register_setting( 'ewcf_form', EWCF_Settings::OPT_FORMS, array( 'type' => 'array', 'sanitize_callback' => array( 'EWCF_Settings', 'sanitize_forms' ), 'default' => array() ) );
		register_setting( 'ewcf', EWCF_Settings::OPT_PRIVACY, array( 'type' => 'string', 'sanitize_callback' => 'esc_url_raw', 'default' => '' ) );
		register_setting( 'ewcf', EWCF_Settings::OPT_RETENTION, array( 'type' => 'integer', 'sanitize_callback' => array( 'EWCF_Settings', 'sanitize_retention' ), 'default' => 120 ) );
		register_setting( 'ewcf', EWCF_Settings::OPT_TS_SITE, array( 'type' => 'string', 'sanitize_callback' => array( 'EWCF_Settings', 'sanitize_key_field' ), 'default' => '' ) );
		register_setting( 'ewcf', EWCF_Settings::OPT_TS_SECRET, array( 'type' => 'string', 'sanitize_callback' => array( 'EWCF_Settings', 'sanitize_key_field' ), 'default' => '' ) );
	}

	public static function settings_page() {
		if ( ! current_user_can( self::cap() ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'ew-contact-form' ), 403 );
		}
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'General settings', 'ew-contact-form' ); ?></h1>
			<?php settings_errors(); ?>
			<p>
				<?php
				echo wp_kses(
					sprintf(
						/* translators: %s: link to the forms page */
						__( 'Applies to all forms. Recipient, subject, fields and upload are set per form under %s.', 'ew-contact-form' ),
						'<a href="' . esc_url( EWCF_Admin_Forms::url() ) . '">' . esc_html__( 'Forms', 'ew-contact-form' ) . '</a>'
					),
					array( 'a' => array( 'href' => array() ) )
				);
				?>
			</p>
			<form method="post" action="options.php">
				<?php settings_fields( 'ewcf' ); ?>

				<table class="form-table" role="presentation">
					<tr>
						<th><label for="ewcf_retention"><?php esc_html_e( 'Retention (days)', 'ew-contact-form' ); ?></label></th>
						<td><input type="number" min="1" max="3650" step="1" class="small-text" id="ewcf_retention" name="<?php echo esc_attr( EWCF_Settings::OPT_RETENTION ); ?>" value="<?php echo esc_attr( EWCF_Settings::retention_days() ); ?>" <?php disabled( defined( 'EWCF_RETENTION_DAYS' ) ); ?>>
						<p class="description"><?php esc_html_e( 'Submissions and files are deleted automatically after this period.', 'ew-contact-form' ); ?><?php echo defined( 'EWCF_RETENTION_DAYS' ) ? ' ' . esc_html__( 'The value is defined in wp-config.php.', 'ew-contact-form' ) : ''; ?></p></td>
					</tr>
					<tr>
						<th><label for="ewcf_privacy_url"><?php esc_html_e( 'Link to privacy policy', 'ew-contact-form' ); ?></label></th>
						<td><input type="url" class="regular-text" id="ewcf_privacy_url" name="<?php echo esc_attr( EWCF_Settings::OPT_PRIVACY ); ?>" value="<?php echo esc_attr( get_option( EWCF_Settings::OPT_PRIVACY, '' ) ); ?>">
						<p class="description"><?php esc_html_e( 'Empty = privacy page from the WordPress settings.', 'ew-contact-form' ); ?></p></td>
					</tr>
					<tr>
						<th><label for="ewcf_ts_site">Cloudflare Turnstile: Site Key</label></th>
						<td><input type="text" class="regular-text" id="ewcf_ts_site" name="<?php echo esc_attr( EWCF_Settings::OPT_TS_SITE ); ?>" value="<?php echo esc_attr( get_option( EWCF_Settings::OPT_TS_SITE, '' ) ); ?>" autocomplete="off"></td>
					</tr>
					<tr>
						<th><label for="ewcf_ts_secret">Cloudflare Turnstile: Secret Key</label></th>
						<td><input type="password" class="regular-text" id="ewcf_ts_secret" name="<?php echo esc_attr( EWCF_Settings::OPT_TS_SECRET ); ?>" value="<?php echo esc_attr( get_option( EWCF_Settings::OPT_TS_SECRET, '' ) ); ?>" autocomplete="new-password">
						<p class="description"><?php esc_html_e( 'Optional. Turnstile is only active if both keys are entered. Spam protection via honeypot, time token and rate limit is always on.', 'ew-contact-form' ); ?></p></td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}
}
