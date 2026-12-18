<?php
/**
 * Shortcode [ew_contact_form] und Frontend-Assets.
 *
 * Attribute: theme="light" für helle Hintergründe (Standard: dark),
 * id="…" für ein bestimmtes Formular (Standard: default).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class EWCF_Form {

	public static function init() {
		add_shortcode( 'ew_contact_form', array( __CLASS__, 'render' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_assets' ) );
	}

	public static function register_assets() {
		wp_register_style( 'ewcf-form', EWCF_URL . 'assets/form.css', array(), EWCF_VERSION );
		wp_register_script( 'ewcf-form', EWCF_URL . 'assets/form.js', array(), EWCF_VERSION, array( 'in_footer' => true, 'strategy' => 'defer' ) );
	}

	public static function render( $atts ) {
		$atts  = shortcode_atts(
			array(
				'theme' => 'dark',
				'id'    => EWCF_Settings::DEFAULT_FORM,
			),
			$atts,
			'ew_contact_form'
		);
		$theme   = 'light' === $atts['theme'] ? 'light' : 'dark';
		$form_id = sanitize_key( $atts['id'] );
		$form    = EWCF_Settings::form( $form_id );
		if ( ! $form ) {
			return current_user_can( EWCF_Admin::cap() ) ? '<!-- EW Contact Form: Formular "' . esc_html( $form_id ) . '" nicht gefunden -->' : '';
		}
		if ( '' === $form_id ) {
			$form_id = EWCF_Settings::DEFAULT_FORM;
		}

		$site_key = (string) get_option( EWCF_Settings::OPT_TS_SITE, '' );
		$secret   = (string) get_option( EWCF_Settings::OPT_TS_SECRET, '' );
		$use_ts   = '' !== $site_key && '' !== $secret;

		$email_req = ! empty( $form['email_required'] );
		$phone_req = ! empty( $form['phone_required'] );
		$fields    = EWCF_Settings::fields( $form );
		$upload_on = EWCF_Settings::upload_enabled( $form );
		$max_files = EWCF_Settings::upload_max_files( $form );
		$max_bytes = EWCF_Settings::upload_max_bytes( $form );
		$formats   = EWCF_Settings::upload_format_label( $form );

		wp_enqueue_style( 'ewcf-form' );
		wp_enqueue_script( 'ewcf-form' );
		if ( $use_ts ) {
			wp_enqueue_script( 'ewcf-turnstile', 'https://challenges.cloudflare.com/turnstile/v0/api.js', array(), null, array( 'in_footer' => true, 'strategy' => 'async' ) ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion
		}

		// Konfiguration je Formular, damit mehrere Formulare auf einer Seite möglich sind.
		$cfg = array(
			'tokenUrl'  => esc_url_raw( rest_url( EWCF_Submit::NS . '/token' ) ),
			'submitUrl' => esc_url_raw( rest_url( EWCF_Submit::NS . '/submit' ) ),
			'formId'    => $form_id,
			'fields'    => array_map(
				static function ( $fd ) {
					return array(
						'key'      => $fd['key'],
						'label'    => $fd['label'],
						'type'     => $fd['type'],
						'required' => ! empty( $fd['required'] ),
					);
				},
				$fields
			),
			'upload'    => array(
				'enabled'  => $upload_on,
				'label'    => (string) $form['upload_label'],
				'maxFiles' => $max_files,
				'maxBytes' => $max_bytes,
				'types'    => EWCF_Settings::upload_mimes( $form ),
				'formats'  => $formats,
			),
		);

		$uid     = wp_unique_id( 'ewcf-' );
		// CSS-ID je Formular (ewcf-<Formular-ID>); steht dasselbe Formular mehrfach auf der Seite, bekommt nur das erste die ID.
		static $used_ids = array();
		$css_id = '';
		if ( ! isset( $used_ids[ $form_id ] ) ) {
			$used_ids[ $form_id ] = true;
			$css_id               = ' id="ewcf-' . esc_attr( $form_id ) . '"';
		}
		$privacy = (string) get_option( EWCF_Settings::OPT_PRIVACY, '' );
		if ( '' === $privacy ) {
			$privacy = (string) get_privacy_policy_url();
		}
		$limit_mb  = max( 1, (int) floor( $max_bytes / 1048576 ) );
		$upload_hint = '' !== $form['upload_hint']
			? (string) $form['upload_hint']
			: sprintf( '%s, bis %d MB je Datei, höchstens %d Dateien.', $formats, $limit_mb, $max_files );

		ob_start();
		?>
		<div<?php echo $css_id; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> class="ewcf ewcf--<?php echo esc_attr( $theme ); ?>" data-ewcf data-ewcf-config="<?php echo esc_attr( wp_json_encode( $cfg ) ); ?>">
			<form class="ewcf__form" method="post" novalidate>
				<input type="hidden" name="form_id" value="<?php echo esc_attr( $form_id ); ?>">

				<div class="ewcf__field">
					<label for="<?php echo esc_attr( $uid ); ?>-name">Ihr Name <span aria-hidden="true">*</span></label>
					<input type="text" id="<?php echo esc_attr( $uid ); ?>-name" name="name" required maxlength="100" autocomplete="name">
				</div>

				<div class="ewcf__row">
					<div class="ewcf__field">
						<label for="<?php echo esc_attr( $uid ); ?>-email">Ihre E-Mail-Adresse <?php echo $email_req ? '<span aria-hidden="true">*</span>' : '<span class="ewcf__opt">(optional)</span>'; ?></label>
						<input type="email" id="<?php echo esc_attr( $uid ); ?>-email" name="email"<?php echo $email_req ? ' required' : ''; ?> maxlength="190" autocomplete="email">
					</div>
					<div class="ewcf__field">
						<label for="<?php echo esc_attr( $uid ); ?>-phone">Ihre Telefonnummer <?php echo $phone_req ? '<span aria-hidden="true">*</span>' : '<span class="ewcf__opt">(optional)</span>'; ?></label>
						<input type="tel" id="<?php echo esc_attr( $uid ); ?>-phone" name="phone"<?php echo $phone_req ? ' required' : ''; ?> maxlength="40" autocomplete="tel" inputmode="tel">
					</div>
				</div>

				<?php if ( $fields ) : ?><div class="ewcf__fields"><?php endif; ?>
				<?php foreach ( $fields as $n => $fd ) : ?>
					<?php
					$fid  = $uid . '-f' . (int) $n;
					$req  = ! empty( $fd['required'] );
					$mark = $req ? '<span aria-hidden="true">*</span>' : '<span class="ewcf__opt">(optional)</span>';
					$name = 'ewcf_f[' . $fd['key'] . ']';
					$wcls = ' ewcf__w-' . ( isset( $fd['width'] ) && isset( EWCF_Settings::field_widths()[ $fd['width'] ] ) ? $fd['width'] : '100' );
					?>
					<?php if ( 'text' === $fd['type'] ) : ?>
						<div class="ewcf__field<?php echo esc_attr( $wcls ); ?>">
							<label for="<?php echo esc_attr( $fid ); ?>"><?php echo esc_html( $fd['label'] ); ?> <?php echo $mark; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></label>
							<input type="text" id="<?php echo esc_attr( $fid ); ?>" name="<?php echo esc_attr( $name ); ?>" maxlength="190" data-ewcf-field="<?php echo esc_attr( $fd['key'] ); ?>"<?php echo $req ? ' required' : ''; ?>>
						</div>
					<?php elseif ( 'select' === $fd['type'] ) : ?>
						<div class="ewcf__field<?php echo esc_attr( $wcls ); ?>">
							<label for="<?php echo esc_attr( $fid ); ?>"><?php echo esc_html( $fd['label'] ); ?> <?php echo $mark; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></label>
							<select id="<?php echo esc_attr( $fid ); ?>" name="<?php echo esc_attr( $name ); ?>" data-ewcf-field="<?php echo esc_attr( $fd['key'] ); ?>"<?php echo $req ? ' required' : ''; ?>>
								<option value="">Bitte wählen</option>
								<?php foreach ( $fd['options'] as $opt ) : ?>
									<option value="<?php echo esc_attr( $opt ); ?>"><?php echo esc_html( $opt ); ?></option>
								<?php endforeach; ?>
							</select>
						</div>
					<?php else : ?>
						<?php $multi = 'checkbox' === $fd['type']; ?>
						<fieldset class="ewcf__field ewcf__chips<?php echo esc_attr( $wcls ); ?>">
							<legend><?php echo esc_html( $fd['label'] ); ?> <?php echo $mark; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></legend>
							<div class="ewcf__chiplist">
								<?php foreach ( $fd['options'] as $opt ) : ?>
									<label class="ewcf__chip">
										<input type="<?php echo $multi ? 'checkbox' : 'radio'; ?>" name="<?php echo esc_attr( $name . ( $multi ? '[]' : '' ) ); ?>" value="<?php echo esc_attr( $opt ); ?>" data-ewcf-field="<?php echo esc_attr( $fd['key'] ); ?>"<?php echo ( ! $multi && $req ) ? ' required' : ''; ?><?php echo ( ! $multi && ! $req ) ? ' data-ewcf-deselect' : ''; ?>>
										<span><?php echo esc_html( $opt ); ?></span>
									</label>
								<?php endforeach; ?>
							</div>
						</fieldset>
					<?php endif; ?>
				<?php endforeach; ?>
				<?php if ( $fields ) : ?></div><?php endif; ?>

				<div class="ewcf__field">
					<label for="<?php echo esc_attr( $uid ); ?>-msg">Ihre Nachricht <span aria-hidden="true">*</span></label>
					<textarea id="<?php echo esc_attr( $uid ); ?>-msg" name="message" rows="6" required minlength="10" maxlength="5000"<?php echo '' !== $form['message_hint'] ? ' aria-describedby="' . esc_attr( $uid ) . '-msg-hint"' : ''; ?>></textarea>
					<?php if ( '' !== $form['message_hint'] ) : ?>
						<p class="ewcf__hint" id="<?php echo esc_attr( $uid ); ?>-msg-hint"><?php echo esc_html( $form['message_hint'] ); ?></p>
					<?php endif; ?>
				</div>

				<?php if ( $upload_on ) : ?>
					<div class="ewcf__field">
						<span class="ewcf__label" id="<?php echo esc_attr( $uid ); ?>-fl"><?php echo esc_html( $form['upload_label'] ); ?> <span class="ewcf__opt">(optional)</span></span>
						<label class="ewcf__drop" data-ewcf-drop for="<?php echo esc_attr( $uid ); ?>-files">
							<input type="file" id="<?php echo esc_attr( $uid ); ?>-files" name="files[]" accept="<?php echo esc_attr( implode( ',', EWCF_Settings::upload_mimes( $form ) ) ); ?>" multiple aria-describedby="<?php echo esc_attr( $uid ); ?>-fh">
							<svg class="ewcf__icon" viewBox="0 0 24 24" width="28" height="28" aria-hidden="true" focusable="false"><path fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" d="M12 16V5m0 0-4 4m4-4 4 4M4 15v3a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-3"/></svg>
							<span class="ewcf__droptext">Dateien hierher ziehen oder <u>auswählen</u></span>
						</label>
						<p class="ewcf__hint" id="<?php echo esc_attr( $uid ); ?>-fh"><?php echo esc_html( $upload_hint ); ?></p>
						<ul class="ewcf__previews" data-ewcf-previews aria-live="polite"></ul>
					</div>
				<?php endif; ?>

				<?php // Honeypot: für Menschen unsichtbar, von Screenreadern ausgeblendet. ?>
				<div class="ewcf__hp" aria-hidden="true">
					<label>Bitte leer lassen <input type="text" name="website" tabindex="-1" autocomplete="off"></label>
				</div>

				<?php if ( $use_ts ) : ?>
					<div class="cf-turnstile" data-sitekey="<?php echo esc_attr( $site_key ); ?>" data-theme="<?php echo 'light' === $theme ? 'light' : 'dark'; ?>"></div>
				<?php endif; ?>

				<div class="ewcf__status" role="status" aria-live="polite" data-ewcf-status></div>

				<button type="submit" class="ewcf__submit" data-ewcf-submit>
					<span class="ewcf__submit-label">Anfrage senden</span>
					<span class="ewcf__spinner" aria-hidden="true"></span>
				</button>

				<p class="ewcf__privacy">
					Ihre Angaben<?php echo $upload_on ? ' und Dateien' : ''; ?> verwenden wir nur zur Bearbeitung Ihrer Anfrage und löschen sie nach <?php echo esc_html( EWCF_Settings::retention_days() ); ?> Tagen.
					<?php if ( '' !== $privacy ) : ?>
						Mehr dazu in der <a href="<?php echo esc_url( $privacy ); ?>">Datenschutzerklärung</a>.
					<?php endif; ?>
				</p>
			</form>

			<div class="ewcf__done" data-ewcf-done hidden tabindex="-1">
				<div class="ewcf__done-head">
					<svg viewBox="0 0 24 24" width="40" height="40" aria-hidden="true" focusable="false"><path fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" d="m5 12.5 4.5 4.5L19 7.5"/></svg>
					<p data-ewcf-done-text></p>
				</div>
				<p class="ewcf__summary-title">Ihre Angaben im Überblick</p>
				<dl class="ewcf__summary" data-ewcf-summary></dl>
				<ul class="ewcf__thumbs" data-ewcf-thumbs></ul>
			</div>

			<noscript><p class="ewcf__hint">Bitte aktivieren Sie JavaScript, um das Formular abzusenden, oder schreiben Sie uns direkt per E-Mail.</p></noscript>
		</div>
		<?php
		return (string) ob_get_clean();
	}
}
