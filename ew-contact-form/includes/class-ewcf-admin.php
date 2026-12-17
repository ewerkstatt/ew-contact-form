<?php
/**
 * Backend: Anfragenliste, Detailansicht, Löschen, geschützte Datei-Auslieferung, allgemeine Einstellungen.
 * Die Formularverwaltung liegt in class-ewcf-admin-forms.php.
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
		add_menu_page( 'EW Contact Form', $label, self::cap(), self::PAGE, array( __CLASS__, 'page' ), 'dashicons-email-alt', 26 );
		add_submenu_page( self::PAGE, 'Anfragen', 'Anfragen', self::cap(), self::PAGE, array( __CLASS__, 'page' ) );
		add_submenu_page( self::PAGE, 'Formulare', 'Formulare', self::cap(), EWCF_Admin_Forms::PAGE, array( 'EWCF_Admin_Forms', 'page' ) );
		add_submenu_page( self::PAGE, 'Einstellungen', 'Einstellungen', self::cap(), self::PAGE_SET, array( __CLASS__, 'settings_page' ) );
	}

	private static function unread_count() {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . EWCF_Storage::table() . ' WHERE is_read = 0' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/* ---------------------------------------------------------------
	 * Seiten
	 * ------------------------------------------------------------- */

	public static function page() {
		if ( ! current_user_can( self::cap() ) ) {
			wp_die( esc_html__( 'Keine Berechtigung.', 'ew-contact-form' ), 403 );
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
		// Formulare aus den Einstellungen und solche, zu denen es noch Anfragen gibt.
		$form_ids  = array_values( array_unique( array_merge( EWCF_Settings::form_ids(), array_map( 'strval', array_keys( $counts ) ) ) ) );
		$show_form = count( $form_ids ) > 1;
		?>
		<div class="wrap">
			<h1>Anfragen</h1>
			<?php $deleted = isset( $_GET['deleted'] ) ? absint( $_GET['deleted'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
			<?php if ( $deleted ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html( 1 === $deleted ? 'Anfrage gelöscht.' : $deleted . ' Anfragen gelöscht.' ); ?></p></div>
			<?php endif; ?>
			<?php
			$marked = isset( $_GET['marked'] ) ? absint( $_GET['marked'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$state  = ( isset( $_GET['mark'] ) && 'read' === $_GET['mark'] ) ? 'gelesen' : 'ungelesen'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			?>
			<?php if ( $marked ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html( ( 1 === $marked ? '1 Anfrage' : $marked . ' Anfragen' ) . ' als ' . $state . ' markiert.' ); ?></p></div>
			<?php endif; ?>
			<p>Anfragen werden <?php echo esc_html( EWCF_Settings::retention_days() ); ?> Tage nach Eingang automatisch samt Dateien gelöscht.</p>
			<?php if ( $show_form ) : ?>
				<ul class="subsubsub">
					<li><a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE ) ); ?>"<?php echo '' === $filter ? ' class="current" aria-current="page"' : ''; ?>>Alle <span class="count">(<?php echo (int) $all; ?>)</span></a></li>
					<?php foreach ( $form_ids as $fid ) : ?>
						<li> | <a href="<?php echo esc_url( add_query_arg( array( 'page' => self::PAGE, 'form_id' => $fid ), admin_url( 'admin.php' ) ) ); ?>"<?php echo $filter === $fid ? ' class="current" aria-current="page"' : ''; ?>><?php echo esc_html( EWCF_Settings::title( $fid ) . ( EWCF_Settings::exists( $fid ) ? '' : ' (gelöscht)' ) ); ?> <span class="count">(<?php echo (int) ( isset( $counts[ $fid ] ) ? $counts[ $fid ] : 0 ); ?>)</span></a></li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="var f=this;if(!f.bulk_action.value){return false;}if(!f.querySelector('tbody input[type=checkbox]:checked')){alert('Bitte zuerst Einträge auswählen.');return false;}return f.bulk_action.value!=='delete'||confirm('Ausgewählte Anfragen samt Dateien endgültig löschen?');">
			<input type="hidden" name="action" value="ewcf_bulk">
			<input type="hidden" name="paged" value="<?php echo esc_attr( $paged ); ?>">
			<input type="hidden" name="form_id" value="<?php echo esc_attr( $filter ); ?>">
			<?php wp_nonce_field( 'ewcf_bulk' ); ?>
			<div class="tablenav top">
				<div class="alignleft actions bulkactions">
					<label for="ewcf-bulk-action" class="screen-reader-text">Mehrfachbearbeitung</label>
					<select name="bulk_action" id="ewcf-bulk-action">
						<option value="">Mehrfachbearbeitung</option>
						<option value="unread">Als ungelesen markieren</option>
						<option value="read">Als gelesen markieren</option>
						<option value="delete">Löschen</option>
					</select>
					<button type="submit" class="button action">Übernehmen</button>
				</div>
			</div>
			<table class="widefat striped">
				<thead><tr>
					<td class="manage-column column-cb check-column"><input type="checkbox" aria-label="Alle auswählen"></td>
					<th>Eingang</th><th>Name</th><?php echo $show_form ? '<th>Formular</th>' : ''; ?><th>E-Mail</th><th>Auswahl</th><th>Dateien</th><th>Löschung am</th>
				</tr></thead>
				<tbody>
				<?php if ( ! $rows ) : ?>
					<tr><td colspan="<?php echo $show_form ? 8 : 7; ?>">Noch keine Anfragen.</td></tr>
				<?php endif; ?>
				<?php foreach ( $rows as $r ) : ?>
					<?php
					$url   = add_query_arg( array( 'page' => self::PAGE, 'view' => (int) $r['id'] ), admin_url( 'admin.php' ) );
					$files = EWCF_Storage::decode_files( $r['files'] );
					?>
					<tr>
						<th scope="row" class="check-column"><input type="checkbox" name="ids[]" value="<?php echo esc_attr( (int) $r['id'] ); ?>" aria-label="Anfrage von <?php echo esc_attr( $r['name'] ); ?> auswählen"></th>
						<td><a href="<?php echo esc_url( $url ); ?>"><?php echo esc_html( self::fmt( strtotime( $r['created_at'] . ' UTC' ) ) ); ?></a></td>
						<td><a href="<?php echo esc_url( $url ); ?>"><?php echo $r['is_read'] ? '' : '<strong>'; echo esc_html( $r['name'] ); echo $r['is_read'] ? '' : '</strong>'; ?></a></td>
						<?php if ( $show_form ) : ?>
							<td><?php echo esc_html( EWCF_Settings::title( $r['form_id'] ) ); ?></td>
						<?php endif; ?>
						<td><?php echo esc_html( $r['email'] ); ?></td>
						<td><?php echo esc_html( $r['items'] ); ?></td>
						<td><?php echo esc_html( count( $files ) ); ?></td>
						<td><?php echo esc_html( self::fmt( EWCF_Storage::expires_at( $r['created_at'] ), true ) ); ?></td>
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
			echo '<div class="wrap"><h1>Anfrage</h1><p>Die Anfrage existiert nicht (mehr).</p><p><a href="' . esc_url( admin_url( 'admin.php?page=' . self::PAGE ) ) . '">Zurück zur Liste</a></p></div>';
			return;
		}
		if ( ! $row['is_read'] ) {
			$wpdb->update( EWCF_Storage::table(), array( 'is_read' => 1 ), array( 'id' => (int) $id ), array( '%d' ), array( '%d' ) );
		}
		$files = EWCF_Storage::decode_files( $row['files'] );
		?>
		<div class="wrap">
			<h1>Anfrage von <?php echo esc_html( $row['name'] ); ?></h1>
			<p><a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE ) ); ?>">&larr; Zurück zur Liste</a></p>
			<?php if ( isset( $_GET['resent'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
				<?php if ( '1' === $_GET['resent'] ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
					<div class="notice notice-success is-dismissible"><p>Benachrichtigung wurde erneut gesendet.</p></div>
				<?php else : ?>
					<div class="notice notice-error is-dismissible"><p>Die E-Mail konnte nicht gesendet werden. Bitte die Mail-Einstellungen der Website prüfen.</p></div>
				<?php endif; ?>
			<?php endif; ?>
			<table class="form-table" role="presentation">
				<tr><th>Eingang</th><td><?php echo esc_html( self::fmt( strtotime( $row['created_at'] . ' UTC' ) ) ); ?></td></tr>
				<tr><th>Löschung am</th><td><?php echo esc_html( self::fmt( EWCF_Storage::expires_at( $row['created_at'] ), true ) ); ?></td></tr>
				<tr><th>Ansichtslink</th><td><input type="text" readonly class="large-text code" value="<?php echo esc_attr( EWCF_View::url( EWCF_Storage::ensure_token( $row ) ) ); ?>" onclick="this.select()"><p class="description">Ohne Login abrufbar, gültig bis zur automatischen Löschung. Wie in der Benachrichtigungs-Mail.</p></td></tr>
				<tr><th>Formular</th><td><?php echo esc_html( EWCF_Settings::title( $row['form_id'] ) ); ?></td></tr>
				<tr><th>Name</th><td><?php echo esc_html( $row['name'] ); ?></td></tr>
				<tr><th>E-Mail</th><td><?php echo '' !== $row['email'] ? '<a href="' . esc_url( EWCF_View::mailto( $row['email'] ) ) . '">' . esc_html( $row['email'] ) . '</a>' : '–'; ?></td></tr>
				<tr><th>Telefon</th><td><?php echo '' !== $row['phone'] ? '<a href="tel:' . esc_attr( preg_replace( '/[^0-9+]/', '', $row['phone'] ) ) . '">' . esc_html( $row['phone'] ) . '</a>' : '–'; ?></td></tr>
				<?php if ( '' !== $row['line_label'] ) : ?>
					<tr><th><?php echo esc_html( $row['line_label'] ); ?></th><td><?php echo '' !== $row['line_value'] ? esc_html( $row['line_value'] ) : '–'; ?></td></tr>
				<?php endif; ?>
				<?php if ( '' !== $row['items_label'] ) : ?>
					<tr><th><?php echo esc_html( $row['items_label'] ); ?></th><td><?php echo '' !== $row['items'] ? esc_html( $row['items'] ) : '–'; ?></td></tr>
				<?php endif; ?>
				<tr><th>Nachricht</th><td><?php echo nl2br( esc_html( $row['message'] ) ); ?></td></tr>
				<?php if ( $files ) : ?>
					<tr><th>Dateien</th><td>
						<div style="display:flex;flex-wrap:wrap;gap:12px">
						<?php foreach ( $files as $i => $f ) : ?>
							<?php $src = self::file_url( (int) $id, (int) $i ); ?>
							<?php if ( 'pdf' === strtolower( pathinfo( $f, PATHINFO_EXTENSION ) ) ) : ?>
								<a href="<?php echo esc_url( $src ); ?>" target="_blank" rel="noopener" style="display:flex;align-items:center;justify-content:center;width:160px;height:160px;border:1px solid #c3c4c7;border-radius:3px;text-decoration:none;font-weight:600">PDF <?php echo esc_html( (int) $i + 1 ); ?> öffnen</a>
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
				<button type="submit" class="button button-primary">Benachrichtigung erneut senden</button>
			</form>
			<?php else : ?>
				<p class="description">Das Formular dieser Anfrage wurde gelöscht, die Benachrichtigung kann nicht erneut gesendet werden.</p>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block" onsubmit="return confirm('Diese Anfrage samt Dateien endgültig löschen?');">
				<input type="hidden" name="action" value="ewcf_delete">
				<input type="hidden" name="id" value="<?php echo esc_attr( (int) $id ); ?>">
				<?php wp_nonce_field( 'ewcf_delete_' . (int) $id ); ?>
				<button type="submit" class="button button-link-delete">Jetzt löschen</button>
			</form>
		</div>
		<?php
	}

	private static function fmt( $ts, $date_only = false ) {
		return wp_date( $date_only ? 'd.m.Y' : 'd.m.Y, H:i', (int) $ts );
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
	 * Aktionen
	 * ------------------------------------------------------------- */

	public static function handle_delete() {
		if ( ! current_user_can( self::cap() ) ) {
			wp_die( esc_html__( 'Keine Berechtigung.', 'ew-contact-form' ), 403 );
		}
		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		check_admin_referer( 'ewcf_delete_' . $id );
		EWCF_Storage::delete( $id );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE . '&deleted=1' ) );
		exit;
	}

	/** Mehrfachbearbeitung in der Anfragenliste (derzeit: Löschen). */
	public static function handle_bulk() {
		if ( ! current_user_can( self::cap() ) ) {
			wp_die( esc_html__( 'Keine Berechtigung.', 'ew-contact-form' ), 403 );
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

	/** Sendet die Benachrichtigungs-Mail zu einer Anfrage erneut an den eingestellten Empfänger. */
	public static function handle_resend() {
		if ( ! current_user_can( self::cap() ) ) {
			wp_die( esc_html__( 'Keine Berechtigung.', 'ew-contact-form' ), 403 );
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

	/** Liefert eine Datei nur an berechtigte, angemeldete Benutzer mit gültigem Nonce. */
	public static function handle_file() {
		if ( ! current_user_can( self::cap() ) ) {
			wp_die( esc_html__( 'Keine Berechtigung.', 'ew-contact-form' ), 403 );
		}
		$id    = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		$index = isset( $_GET['i'] ) ? absint( $_GET['i'] ) : 0;
		check_admin_referer( 'ewcf_file_' . $id . '_' . $index );

		$row = EWCF_Storage::get( $id );
		if ( ! $row ) {
			wp_die( 'Nicht gefunden.', 404 );
		}
		$files = EWCF_Storage::decode_files( $row['files'] );
		if ( ! isset( $files[ $index ] ) ) {
			wp_die( 'Nicht gefunden.', 404 );
		}
		$path = EWCF_Storage::file_path( $files[ $index ] );
		if ( ! $path || ! is_file( $path ) ) {
			wp_die( 'Nicht gefunden.', 404 );
		}
		$ext   = pathinfo( $path, PATHINFO_EXTENSION );
		$types = array(
			'jpg'  => 'image/jpeg',
			'png'  => 'image/png',
			'webp' => 'image/webp',
			'gif'  => 'image/gif',
			'pdf'  => 'application/pdf',
		);
		// PDFs werden als Download ausgeliefert, nicht im Browser geöffnet.
		$disposition = 'pdf' === $ext ? 'attachment' : 'inline';

		nocache_headers();
		header( 'Content-Type: ' . $types[ $ext ] );
		header( 'Content-Length: ' . filesize( $path ) );
		header( 'X-Content-Type-Options: nosniff' );
		header( "Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; sandbox" );
		header( 'Content-Disposition: ' . $disposition . '; filename="anfrage-' . (int) $id . '-' . ( (int) $index + 1 ) . '.' . $ext . '"' );
		readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
		exit;
	}

	/* ---------------------------------------------------------------
	 * Einstellungen
	 * ------------------------------------------------------------- */

	public static function register_settings() {
		// Eigene Gruppe: options.php überschreibt alle Optionen der abgeschickten Gruppe.
		register_setting( 'ewcf_form', EWCF_Settings::OPT_FORMS, array( 'type' => 'array', 'sanitize_callback' => array( 'EWCF_Settings', 'sanitize_forms' ), 'default' => array() ) );
		register_setting( 'ewcf', EWCF_Settings::OPT_PRIVACY, array( 'type' => 'string', 'sanitize_callback' => 'esc_url_raw', 'default' => '' ) );
		register_setting( 'ewcf', EWCF_Settings::OPT_RETENTION, array( 'type' => 'integer', 'sanitize_callback' => array( 'EWCF_Settings', 'sanitize_retention' ), 'default' => 120 ) );
		register_setting( 'ewcf', EWCF_Settings::OPT_TS_SITE, array( 'type' => 'string', 'sanitize_callback' => array( 'EWCF_Settings', 'sanitize_key_field' ), 'default' => '' ) );
		register_setting( 'ewcf', EWCF_Settings::OPT_TS_SECRET, array( 'type' => 'string', 'sanitize_callback' => array( 'EWCF_Settings', 'sanitize_key_field' ), 'default' => '' ) );
	}

	public static function settings_page() {
		if ( ! current_user_can( self::cap() ) ) {
			wp_die( esc_html__( 'Keine Berechtigung.', 'ew-contact-form' ), 403 );
		}
		?>
		<div class="wrap">
			<h1>Allgemeine Einstellungen</h1>
			<?php settings_errors(); ?>
			<p>Gelten für alle Formulare. Empfänger, Betreff, Felder und Upload stellen Sie je Formular unter <a href="<?php echo esc_url( EWCF_Admin_Forms::url() ); ?>">Formulare</a> ein.</p>
			<form method="post" action="options.php">
				<?php settings_fields( 'ewcf' ); ?>

				<table class="form-table" role="presentation">
					<tr>
						<th><label for="ewcf_retention">Aufbewahrung (Tage)</label></th>
						<td><input type="number" min="1" max="3650" step="1" class="small-text" id="ewcf_retention" name="<?php echo esc_attr( EWCF_Settings::OPT_RETENTION ); ?>" value="<?php echo esc_attr( EWCF_Settings::retention_days() ); ?>" <?php disabled( defined( 'EWCF_RETENTION_DAYS' ) ); ?>>
						<p class="description">Anfragen und Dateien werden danach automatisch gelöscht.<?php echo defined( 'EWCF_RETENTION_DAYS' ) ? ' Der Wert ist in der wp-config.php festgelegt.' : ''; ?></p></td>
					</tr>
					<tr>
						<th><label for="ewcf_privacy_url">Link zur Datenschutzerklärung</label></th>
						<td><input type="url" class="regular-text" id="ewcf_privacy_url" name="<?php echo esc_attr( EWCF_Settings::OPT_PRIVACY ); ?>" value="<?php echo esc_attr( get_option( EWCF_Settings::OPT_PRIVACY, '' ) ); ?>">
						<p class="description">Leer = Datenschutzseite aus den WordPress-Einstellungen.</p></td>
					</tr>
					<tr>
						<th><label for="ewcf_ts_site">Cloudflare Turnstile: Site Key</label></th>
						<td><input type="text" class="regular-text" id="ewcf_ts_site" name="<?php echo esc_attr( EWCF_Settings::OPT_TS_SITE ); ?>" value="<?php echo esc_attr( get_option( EWCF_Settings::OPT_TS_SITE, '' ) ); ?>" autocomplete="off"></td>
					</tr>
					<tr>
						<th><label for="ewcf_ts_secret">Cloudflare Turnstile: Secret Key</label></th>
						<td><input type="password" class="regular-text" id="ewcf_ts_secret" name="<?php echo esc_attr( EWCF_Settings::OPT_TS_SECRET ); ?>" value="<?php echo esc_attr( get_option( EWCF_Settings::OPT_TS_SECRET, '' ) ); ?>" autocomplete="new-password">
						<p class="description">Optional. Nur wenn beide Schlüssel eingetragen sind, wird Turnstile aktiv. Der Spam-Schutz per Honeypot, Zeit-Token und Begrenzung läuft immer.</p></td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}
}
