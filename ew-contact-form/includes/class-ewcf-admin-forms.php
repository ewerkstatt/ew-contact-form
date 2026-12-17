<?php
/**
 * Backend: Formulare anlegen, duplizieren, löschen und je Formular einstellen.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class EWCF_Admin_Forms {

	const PAGE = 'ewcf-forms';

	public static function init() {
		add_action( 'admin_post_ewcf_form_create', array( __CLASS__, 'handle_create' ) );
		add_action( 'admin_post_ewcf_form_duplicate', array( __CLASS__, 'handle_duplicate' ) );
		add_action( 'admin_post_ewcf_form_delete', array( __CLASS__, 'handle_delete' ) );
	}

	public static function url( array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::PAGE ), $args ), admin_url( 'admin.php' ) );
	}

	private static function shortcode( $id ) {
		return EWCF_Settings::DEFAULT_FORM === $id ? '[ew_contact_form]' : '[ew_contact_form id="' . $id . '"]';
	}

	private static function check_cap() {
		if ( ! current_user_can( EWCF_Admin::cap() ) ) {
			wp_die( esc_html__( 'Keine Berechtigung.', 'ew-contact-form' ), 403 );
		}
	}

	public static function page() {
		self::check_cap();
		$id = isset( $_GET['form'] ) && is_string( $_GET['form'] ) ? sanitize_key( wp_unslash( $_GET['form'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( '' !== $id && EWCF_Settings::exists( $id ) ) {
			self::edit( $id );
			return;
		}
		self::overview();
	}

	/* ---------------------------------------------------------------
	 * Übersicht
	 * ------------------------------------------------------------- */

	private static function overview() {
		$counts = EWCF_Storage::counts_by_form();
		$done   = isset( $_GET['done'] ) ? sanitize_key( wp_unslash( $_GET['done'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		?>
		<div class="wrap">
			<h1>Formulare</h1>
			<?php if ( 'deleted' === $done ) : ?>
				<div class="notice notice-success is-dismissible"><p>Formular gelöscht.</p></div>
			<?php endif; ?>
			<table class="widefat striped">
				<thead><tr><th>Name</th><th>Shortcode</th><th>Empfänger</th><th>Upload</th><th>Anfragen</th><th>Aktionen</th></tr></thead>
				<tbody>
				<?php foreach ( EWCF_Settings::all_forms() as $id => $f ) : ?>
					<?php $n = isset( $counts[ $id ] ) ? $counts[ $id ] : 0; ?>
					<tr>
						<td><strong><a href="<?php echo esc_url( self::url( array( 'form' => $id ) ) ); ?>"><?php echo esc_html( EWCF_Settings::title( $id ) ); ?></a></strong></td>
						<td><input type="text" readonly class="regular-text code" value="<?php echo esc_attr( self::shortcode( $id ) ); ?>" onclick="this.select()" aria-label="Shortcode"></td>
						<td><?php echo esc_html( '' !== $f['recipient'] ? $f['recipient'] : get_option( 'admin_email' ) ); ?></td>
						<td><?php echo EWCF_Settings::upload_enabled( $f ) ? 'Ja' : 'Nein'; ?></td>
						<td><a href="<?php echo esc_url( add_query_arg( array( 'page' => EWCF_Admin::PAGE, 'form_id' => $id ), admin_url( 'admin.php' ) ) ); ?>"><?php echo (int) $n; ?></a></td>
						<td>
							<a class="button button-small" href="<?php echo esc_url( self::url( array( 'form' => $id ) ) ); ?>">Bearbeiten</a>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline">
								<input type="hidden" name="action" value="ewcf_form_duplicate">
								<input type="hidden" name="form" value="<?php echo esc_attr( $id ); ?>">
								<?php wp_nonce_field( 'ewcf_form_duplicate_' . $id ); ?>
								<button type="submit" class="button button-small">Duplizieren</button>
							</form>
							<?php if ( EWCF_Settings::DEFAULT_FORM !== $id ) : ?>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline" onsubmit="return confirm('Formular löschen? Der Shortcode zeigt dann nichts mehr an. Gespeicherte Anfragen bleiben bis zur automatischen Löschung erhalten.');">
									<input type="hidden" name="action" value="ewcf_form_delete">
									<input type="hidden" name="form" value="<?php echo esc_attr( $id ); ?>">
									<?php wp_nonce_field( 'ewcf_form_delete_' . $id ); ?>
									<button type="submit" class="button button-small button-link-delete">Löschen</button>
								</form>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>

			<h2>Neues Formular</h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="ewcf_form_create">
				<?php wp_nonce_field( 'ewcf_form_create' ); ?>
				<label for="ewcf_new_title" class="screen-reader-text">Name des neuen Formulars</label>
				<input type="text" class="regular-text" id="ewcf_new_title" name="title" maxlength="80" required placeholder="Name, z. B. Rückrufbitte">
				<button type="submit" class="button button-primary">Anlegen</button>
				<p class="description">Aus dem Namen entsteht die ID für den Shortcode. Sie bleibt auch bei einer späteren Umbenennung gleich.</p>
			</form>
		</div>
		<?php
	}

	/* ---------------------------------------------------------------
	 * Aktionen
	 * ------------------------------------------------------------- */

	private static function add_form( $title, array $settings ) {
		$id    = EWCF_Settings::unique_id( $title, array_map( 'strval', array_keys( EWCF_Storage::counts_by_form() ) ) );
		$forms = EWCF_Settings::all_forms();

		$settings['form_title'] = $title;
		$forms[ $id ]           = $settings;
		EWCF_Settings::save_forms( $forms );

		wp_safe_redirect( self::url( array( 'form' => $id, 'done' => 'created' ) ) );
		exit;
	}

	private static function posted_id() {
		return isset( $_POST['form'] ) && is_string( $_POST['form'] ) ? sanitize_key( wp_unslash( $_POST['form'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
	}

	public static function handle_create() {
		self::check_cap();
		check_admin_referer( 'ewcf_form_create' );
		$title = isset( $_POST['title'] ) && is_string( $_POST['title'] ) ? mb_substr( sanitize_text_field( wp_unslash( $_POST['title'] ) ), 0, 80 ) : '';
		if ( '' === $title ) {
			wp_safe_redirect( self::url() );
			exit;
		}
		self::add_form( $title, EWCF_Settings::defaults() );
	}

	public static function handle_duplicate() {
		self::check_cap();
		$id = self::posted_id();
		check_admin_referer( 'ewcf_form_duplicate_' . $id );
		if ( ! EWCF_Settings::exists( $id ) ) {
			wp_safe_redirect( self::url() );
			exit;
		}
		self::add_form( mb_substr( EWCF_Settings::title( $id ) . ' (Kopie)', 0, 80 ), EWCF_Settings::form( $id ) );
	}

	public static function handle_delete() {
		self::check_cap();
		$id = self::posted_id();
		check_admin_referer( 'ewcf_form_delete_' . $id );
		if ( EWCF_Settings::DEFAULT_FORM !== $id && EWCF_Settings::exists( $id ) ) {
			$forms = EWCF_Settings::all_forms();
			unset( $forms[ $id ] );
			EWCF_Settings::save_forms( $forms );
		}
		wp_safe_redirect( self::url( array( 'done' => 'deleted' ) ) );
		exit;
	}

	/* ---------------------------------------------------------------
	 * Einstellungen eines Formulars
	 * ------------------------------------------------------------- */

	private static function edit( $fid ) {
		$f     = EWCF_Settings::form( $fid );
		$base  = EWCF_Settings::OPT_FORMS . '[' . $fid . ']';
		$limit = EWCF_Settings::server_limit();
		$all   = EWCF_Settings::formats();
		$on    = EWCF_Settings::upload_formats( $f );
		$done  = isset( $_GET['done'] ) ? sanitize_key( wp_unslash( $_GET['done'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		?>
		<div class="wrap">
			<h1>Formular „<?php echo esc_html( EWCF_Settings::title( $fid ) ); ?>“</h1>
			<p><a href="<?php echo esc_url( self::url() ); ?>">&larr; Alle Formulare</a></p>
			<?php settings_errors(); ?>
			<?php if ( 'created' === $done && ! isset( $_GET['settings-updated'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
				<div class="notice notice-success is-dismissible"><p>Formular angelegt. Bitte Einstellungen prüfen und speichern.</p></div>
			<?php endif; ?>
			<p><strong>Shortcode:</strong> <code><?php echo esc_html( self::shortcode( $fid ) ); ?></code> (dunkler Hintergrund), für helle Hintergründe zusätzlich <code>theme="light"</code></p>
			<form method="post" action="options.php">
				<?php settings_fields( 'ewcf_form' ); ?>

				<table class="form-table" role="presentation">
					<tr>
						<th><label for="ewcf_form_title">Name des Formulars</label></th>
						<td><input type="text" class="regular-text" id="ewcf_form_title" name="<?php echo esc_attr( $base ); ?>[form_title]" value="<?php echo esc_attr( EWCF_Settings::title( $fid ) ); ?>" maxlength="80">
						<p class="description">Nur im Backend und in der Benachrichtigung sichtbar.</p></td>
					</tr>
				</table>

				<h2 class="title">Formular</h2>
				<table class="form-table" role="presentation">
					<tr>
						<th><label for="ewcf_recipient">Empfänger der Benachrichtigung</label></th>
						<td><input type="email" class="regular-text" id="ewcf_recipient" name="<?php echo esc_attr( $base ); ?>[recipient]" value="<?php echo esc_attr( $f['recipient'] ); ?>" placeholder="<?php echo esc_attr( get_option( 'admin_email' ) ); ?>">
						<p class="description">Leer = Administrator-E-Mail der Website.</p></td>
					</tr>
					<tr>
						<th><label for="ewcf_subject">Betreff der Benachrichtigung</label></th>
						<td><input type="text" class="regular-text" id="ewcf_subject" name="<?php echo esc_attr( $base ); ?>[subject]" value="<?php echo esc_attr( $f['subject'] ); ?>" maxlength="150"></td>
					</tr>
					<tr>
						<th><label for="ewcf_success">Text nach dem Absenden</label></th>
						<td><input type="text" class="large-text" id="ewcf_success" name="<?php echo esc_attr( $base ); ?>[success_message]" value="<?php echo esc_attr( $f['success_message'] ); ?>" maxlength="300"></td>
					</tr>
					<tr>
						<th><label for="ewcf_msghint">Hinweis unter der Nachricht</label></th>
						<td><input type="text" class="large-text" id="ewcf_msghint" name="<?php echo esc_attr( $base ); ?>[message_hint]" value="<?php echo esc_attr( $f['message_hint'] ); ?>" maxlength="300">
						<p class="description">Optional. Leer = kein Hinweis.</p></td>
					</tr>
				</table>

				<h2 class="title">E-Mail und Telefon</h2>
				<table class="form-table" role="presentation">
					<tr>
						<th>Pflichtfelder</th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr( $base ); ?>[email_required]" value="1" <?php checked( ! empty( $f['email_required'] ) ); ?>> E-Mail-Adresse ist Pflicht</label><br>
							<label><input type="checkbox" name="<?php echo esc_attr( $base ); ?>[phone_required]" value="1" <?php checked( ! empty( $f['phone_required'] ) ); ?>> Telefonnummer ist Pflicht</label>
							<p class="description">Sind beide Felder optional, muss mindestens eines ausgefüllt werden.</p>
						</td>
					</tr>
				</table>

				<h2 class="title">Zusatzfeld (Textzeile)</h2>
				<table class="form-table" role="presentation">
					<tr>
						<th>Feld</th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( $base ); ?>[line_enabled]" value="1" <?php checked( ! empty( $f['line_enabled'] ) ); ?>> Zusatzfeld unter E-Mail und Telefon anzeigen</label></td>
					</tr>
					<tr>
						<th><label for="ewcf_line_label">Bezeichnung</label></th>
						<td><input type="text" class="regular-text" id="ewcf_line_label" name="<?php echo esc_attr( $base ); ?>[line_label]" value="<?php echo esc_attr( $f['line_label'] ); ?>" maxlength="80">
						<p class="description">z. B. „Betreff“.</p></td>
					</tr>
					<tr>
						<th>Pflichtfeld</th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( $base ); ?>[line_required]" value="1" <?php checked( ! empty( $f['line_required'] ) ); ?>> Das Feld muss ausgefüllt werden</label></td>
					</tr>
				</table>

				<h2 class="title">Auswahlfeld</h2>
				<table class="form-table" role="presentation">
					<tr>
						<th><label for="ewcf_items_label">Bezeichnung</label></th>
						<td><input type="text" class="regular-text" id="ewcf_items_label" name="<?php echo esc_attr( $base ); ?>[items_label]" value="<?php echo esc_attr( $f['items_label'] ); ?>" maxlength="80">
						<p class="description">Wird über den Auswahlmöglichkeiten angezeigt und in der Mail und im Backend verwendet.</p></td>
					</tr>
					<tr>
						<th><label for="ewcf_items_name">Feldname</label></th>
						<td><input type="text" class="regular-text" id="ewcf_items_name" name="<?php echo esc_attr( $base ); ?>[items_name]" value="<?php echo esc_attr( $f['items_name'] ); ?>" maxlength="40" placeholder="<?php echo esc_attr( EWCF_Settings::items_field( array_merge( $f, array( 'items_name' => '' ) ) ) ); ?>">
						<p class="description">Technischer Name, nur Kleinbuchstaben, Ziffern und Unterstrich. Leer = automatisch aus der Bezeichnung (siehe Platzhalter). Aktuell wirksam: <code><?php echo esc_html( EWCF_Settings::items_field( $f ) ); ?></code></p></td>
					</tr>
					<tr>
						<th><label for="ewcf_items_list">Auswahlmöglichkeiten</label></th>
						<td><textarea class="large-text code" rows="8" id="ewcf_items_list" name="<?php echo esc_attr( $base ); ?>[items_list]"><?php echo esc_textarea( $f['items_list'] ); ?></textarea>
						<p class="description">Eine Möglichkeit pro Zeile, höchstens <?php echo esc_html( EWCF_Settings::MAX_ITEMS ); ?>. <strong>Leer = Feld wird nicht angezeigt.</strong></p></td>
					</tr>
					<tr>
						<th>Auswahl</th>
						<td>
							<label><input type="radio" name="<?php echo esc_attr( $base ); ?>[items_mode]" value="multiple" <?php checked( $f['items_mode'], 'multiple' ); ?>> Mehrfachauswahl</label><br>
							<label><input type="radio" name="<?php echo esc_attr( $base ); ?>[items_mode]" value="single" <?php checked( $f['items_mode'], 'single' ); ?>> Einfachauswahl</label>
							<p class="description">Das Feld ist immer optional.</p>
						</td>
					</tr>
				</table>

				<h2 class="title">Datei-Upload</h2>
				<table class="form-table" role="presentation">
					<tr>
						<th>Upload</th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( $base ); ?>[upload_enabled]" value="1" <?php checked( ! empty( $f['upload_enabled'] ) ); ?>> Datei-Upload im Formular aktivieren</label></td>
					</tr>
					<tr>
						<th><label for="ewcf_upload_label">Bezeichnung</label></th>
						<td><input type="text" class="regular-text" id="ewcf_upload_label" name="<?php echo esc_attr( $base ); ?>[upload_label]" value="<?php echo esc_attr( $f['upload_label'] ); ?>" maxlength="80"></td>
					</tr>
					<tr>
						<th><label for="ewcf_upload_mb">Max. Größe pro Datei (MB)</label></th>
						<td><input type="number" min="1" max="50" step="1" class="small-text" id="ewcf_upload_mb" name="<?php echo esc_attr( $base ); ?>[upload_max_mb]" value="<?php echo esc_attr( (int) $f['upload_max_mb'] ); ?>">
						<p class="description">
							<?php if ( $limit > 0 ) : ?>
								Der Server begrenzt Uploads auf <?php echo esc_html( size_format( $limit ) ); ?> pro Datei. Höhere Werte greifen nicht.
							<?php else : ?>
								Das Server-Limit konnte nicht ermittelt werden.
							<?php endif; ?>
						</p></td>
					</tr>
					<tr>
						<th><label for="ewcf_upload_files">Max. Anzahl Dateien</label></th>
						<td><input type="number" min="1" max="10" step="1" class="small-text" id="ewcf_upload_files" name="<?php echo esc_attr( $base ); ?>[upload_max_files]" value="<?php echo esc_attr( (int) $f['upload_max_files'] ); ?>"></td>
					</tr>
					<tr>
						<th>Erlaubte Formate</th>
						<td>
							<?php foreach ( $all as $ext => $info ) : ?>
								<label style="margin-right:16px"><input type="checkbox" name="<?php echo esc_attr( $base ); ?>[upload_formats][]" value="<?php echo esc_attr( $ext ); ?>" <?php checked( in_array( $ext, $on, true ) ); ?>> <?php echo esc_html( $info['label'] ); ?></label>
							<?php endforeach; ?>
							<p class="description">Bilder werden neu kodiert, dabei werden Standortdaten (EXIF) entfernt. PDFs werden unverändert gespeichert.</p>
						</td>
					</tr>
					<tr>
						<th><label for="ewcf_upload_hint">Hinweis unter dem Upload</label></th>
						<td><input type="text" class="large-text" id="ewcf_upload_hint" name="<?php echo esc_attr( $base ); ?>[upload_hint]" value="<?php echo esc_attr( $f['upload_hint'] ); ?>" maxlength="300">
						<p class="description">Leer = automatisch (Formate, Größe, Anzahl).</p></td>
					</tr>
				</table>

				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}
}
