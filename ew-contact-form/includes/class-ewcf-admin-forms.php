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

	/** Eine Karte im Editor für eigene Felder (auch als Vorlage mit Platzhalter __I__). */
	private static function field_row( $base, $i, array $fd ) {
		$fd    = array_merge( array( 'key' => '', 'label' => '', 'type' => 'text', 'required' => 0, 'width' => '100', 'options' => array() ), $fd );
		$name  = $base . '[fields][' . $i . ']';
		$types = EWCF_Settings::field_types();
		?>
		<div class="ewcf-fld">
			<div class="ewcf-fld__head">
				<span class="ewcf-fld__no" aria-hidden="true"></span>
				<span class="ewcf-fld__title"><?php echo '' !== $fd['label'] ? esc_html( $fd['label'] ) : 'Neues Feld'; ?></span>
				<span class="ewcf-fld__type"><?php echo esc_html( isset( $types[ $fd['type'] ] ) ? $types[ $fd['type'] ] : '' ); ?></span>
				<span class="ewcf-fld__tools">
					<button type="button" class="button ewcf-up" title="Nach oben" aria-label="Nach oben"><span aria-hidden="true" style="font-size:16px;line-height:1">&uarr;</span></button>
					<button type="button" class="button ewcf-down" title="Nach unten" aria-label="Nach unten"><span aria-hidden="true" style="font-size:16px;line-height:1">&darr;</span></button>
					<button type="button" class="button ewcf-del" title="Feld entfernen" aria-label="Feld entfernen"><span class="dashicons dashicons-trash" aria-hidden="true"></span></button>
				</span>
			</div>
			<div class="ewcf-fld__body">
				<div>
					<label class="ewcf-cap">Typ</label>
					<select class="ewcf-type" name="<?php echo esc_attr( $name ); ?>[type]">
						<?php foreach ( $types as $type => $label ) : ?>
							<option value="<?php echo esc_attr( $type ); ?>" <?php selected( $fd['type'], $type ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
				<div>
					<label class="ewcf-cap">Bezeichnung</label>
					<input type="text" class="ewcf-label" name="<?php echo esc_attr( $name ); ?>[label]" value="<?php echo esc_attr( $fd['label'] ); ?>" maxlength="80" placeholder="z. B. Postleitzahl">
				</div>
				<div>
					<label class="ewcf-cap">Breite</label>
					<select name="<?php echo esc_attr( $name ); ?>[width]">
						<?php foreach ( EWCF_Settings::field_widths() as $w => $label ) : ?>
							<option value="<?php echo esc_attr( $w ); ?>" <?php selected( (string) $fd['width'], (string) $w ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
				<div>
					<label class="ewcf-cap">Pflicht</label>
					<label class="ewcf-check"><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[required]" value="1" <?php checked( ! empty( $fd['required'] ) ); ?>> Ja</label>
				</div>
				<div class="ewcf-opt ewcf-wide">
					<label class="ewcf-cap">Möglichkeiten (eine pro Zeile)</label>
					<textarea class="code" rows="4" name="<?php echo esc_attr( $name ); ?>[options]"><?php echo esc_textarea( implode( "\n", (array) $fd['options'] ) ); ?></textarea>
				</div>
				<details class="ewcf-wide">
					<summary>Erweitert</summary>
					<label class="ewcf-cap" style="margin-top:8px">Feldname (technisch, leer = automatisch)</label>
					<input type="text" name="<?php echo esc_attr( $name ); ?>[name]" value="<?php echo esc_attr( $fd['key'] ); ?>" maxlength="40" placeholder="automatisch" style="max-width:260px">
				</details>
			</div>
		</div>
		<?php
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
		$flds  = EWCF_Settings::fields( $f );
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

				<h2 class="title">Eigene Felder</h2>
				<p class="description" style="max-width:760px">Erscheinen in dieser Reihenfolge über „Ihre Nachricht“. Bei Checkboxen, Radio-Buttons und Dropdown steht eine Möglichkeit pro Zeile. Felder ohne Bezeichnung und Auswahlfelder ohne Möglichkeiten werden nicht gespeichert. Die Breite gilt ab 600 px Bildschirmbreite, darunter stehen alle Felder untereinander.</p>
				<style>
					#ewcf-fields { counter-reset: ewcf-f; max-width: 820px; }
					.ewcf-fld { counter-increment: ewcf-f; background: #fff; border: 1px solid #c3c4c7; border-radius: 6px; margin: 0 0 12px; box-shadow: 0 1px 1px rgba(0,0,0,.04); }
					.ewcf-fld__head { display: flex; align-items: center; gap: 10px; padding: 8px 12px; background: #f6f7f7; border-bottom: 1px solid #dcdcde; border-radius: 6px 6px 0 0; }
					.ewcf-fld__no::before { content: counter(ewcf-f); }
					.ewcf-fld__no { flex: none; width: 24px; height: 24px; border-radius: 50%; background: #2271b1; color: #fff; font-size: 12px; font-weight: 600; display: inline-flex; align-items: center; justify-content: center; }
					.ewcf-fld__title { flex: 1; min-width: 0; font-weight: 600; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
					.ewcf-fld__type { flex: none; font-size: 11px; text-transform: uppercase; letter-spacing: .04em; color: #50575e; background: #e8eaed; border-radius: 10px; padding: 2px 8px; }
					.ewcf-fld__tools { flex: none; display: flex; gap: 4px; }
					.ewcf-fld__tools .button { display: inline-flex; align-items: center; justify-content: center; width: 32px; height: 30px; min-height: 0; padding: 0; line-height: 1; }
					.ewcf-fld__tools .dashicons { font-size: 18px; width: 18px; height: 18px; line-height: 18px; margin: 0; vertical-align: middle; }
					.ewcf-fld__tools .ewcf-del:hover { color: #b32d2e; border-color: #b32d2e; }
					.ewcf-fld__body { display: grid; grid-template-columns: 160px minmax(0, 1fr) 140px 80px; gap: 12px 14px; padding: 14px 12px; }
					.ewcf-fld__body select, .ewcf-fld__body input[type=text], .ewcf-fld__body textarea { width: 100%; max-width: none; }
					.ewcf-fld__body .ewcf-wide { grid-column: 1 / -1; }
					.ewcf-cap { display: block; font-size: 12px; color: #50575e; margin: 0 0 4px; }
					.ewcf-check { display: flex; align-items: center; gap: 6px; min-height: 30px; }
					.ewcf-fld details summary { cursor: pointer; color: #2271b1; font-size: 12px; }
					@media (max-width: 782px) { .ewcf-fld__body { grid-template-columns: 1fr 1fr; } .ewcf-fld__body > div:nth-child(2) { grid-column: 1 / -1; } }
				</style>
				<div id="ewcf-fields" style="margin-top:12px">
					<?php foreach ( $flds as $i => $fd ) : ?>
						<?php self::field_row( $base, (string) $i, $fd ); ?>
					<?php endforeach; ?>
				</div>
				<p><button type="button" class="button" id="ewcf-add">Feld hinzufügen</button></p>
				<template id="ewcf-tpl"><?php self::field_row( $base, '__I__', array() ); ?></template>
				<script>
				(function () {
					var box = document.getElementById('ewcf-fields'), tpl = document.getElementById('ewcf-tpl'), n = 0;
					function sync(row) {
						var t = row.querySelector('.ewcf-type');
						row.querySelector('.ewcf-opt').style.display = t.value === 'text' ? 'none' : '';
						row.querySelector('.ewcf-fld__type').textContent = t.options[t.selectedIndex].text;
					}
					Array.prototype.forEach.call(box.children, sync);
					document.getElementById('ewcf-add').addEventListener('click', function () {
						var d = document.createElement('div');
						d.innerHTML = tpl.innerHTML.replace(/__I__/g, 'n' + (n++));
						box.appendChild(d.firstElementChild);
						sync(box.lastElementChild);
						box.lastElementChild.querySelector('.ewcf-label').focus();
					});
					box.addEventListener('input', function (e) {
						if (e.target.classList.contains('ewcf-label')) {
							e.target.closest('.ewcf-fld').querySelector('.ewcf-fld__title').textContent = e.target.value.trim() || 'Neues Feld';
						}
					});
					box.addEventListener('change', function (e) {
						if (e.target.classList.contains('ewcf-type')) { sync(e.target.closest('.ewcf-fld')); }
					});
					box.addEventListener('click', function (e) {
						var b = e.target.closest('button'), row = e.target.closest('.ewcf-fld');
						if (!b || !row) { return; }
						if (b.classList.contains('ewcf-del')) { row.remove(); }
						if (b.classList.contains('ewcf-up') && row.previousElementSibling) { box.insertBefore(row, row.previousElementSibling); }
						if (b.classList.contains('ewcf-down') && row.nextElementSibling) { box.insertBefore(row.nextElementSibling, row); }
					});
				})();
				</script>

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
