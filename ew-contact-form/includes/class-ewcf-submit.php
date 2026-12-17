<?php
/**
 * REST-Endpunkte: Token holen und Anfrage absenden.
 *
 * Schutzmaßnahmen: Honeypot, signiertes Zeit-Token (Mindest-/Höchstalter),
 * Rate-Limit je IP (nur gehasht gespeichert), optional Cloudflare Turnstile,
 * strikte Validierung, Upload-Prüfung am Dateiinhalt und Neu-Kodierung der Bilder.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class EWCF_Submit {

	const NS         = 'ew-contact-form/v1';
	const MIN_AGE    = 3;                  // Sekunden zwischen Formular-Laden und Absenden.
	const MAX_AGE    = 6 * HOUR_IN_SECONDS;
	const RATE_LIMIT = 5;                  // Anfragen je IP und Stunde.
	const MAX_PIXELS = 60000000;           // 60 Megapixel als Schutz vor Dekompressionsbomben.
	const MAX_EDGE   = 3000;               // Längste Kante nach der Neu-Kodierung.

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	public static function register_routes() {
		// Öffentliche Endpunkte: Besucher sind nicht angemeldet, Schutz erfolgt über Token, Honeypot, Rate-Limit.
		register_rest_route(
			self::NS,
			'/token',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'handle_token' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			self::NS,
			'/submit',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle_submit' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/* ---------------------------------------------------------------
	 * Token
	 * ------------------------------------------------------------- */

	private static function make_token() {
		// Random part: tokens are single-use, so two requests in the same second must not get the same one.
		$data = time() . '.' . bin2hex( random_bytes( 8 ) );
		return $data . '.' . hash_hmac( 'sha256', $data, wp_salt( 'auth' ) );
	}

	private static function token_valid( $token ) {
		if ( ! is_string( $token ) || 1 !== preg_match( '/^((\d{10})\.[a-f0-9]{16})\.([a-f0-9]{64})$/', $token, $m ) ) {
			return false;
		}
		if ( ! hash_equals( hash_hmac( 'sha256', $m[1], wp_salt( 'auth' ) ), $m[3] ) ) {
			return false;
		}
		$age = time() - (int) $m[2];
		return $age >= self::MIN_AGE && $age <= self::MAX_AGE;
	}

	public static function handle_token() {
		$res = new WP_REST_Response( array( 'token' => self::make_token() ) );
		$res->header( 'Cache-Control', 'no-store, max-age=0' );
		return $res;
	}

	/* ---------------------------------------------------------------
	 * Hilfsfunktionen
	 * ------------------------------------------------------------- */

	private static function error( $message, $status = 400 ) {
		return new WP_REST_Response( array( 'ok' => false, 'message' => $message ), $status );
	}

	/** Nur REMOTE_ADDR; hinter Proxy/CDN per Filter anpassen (nie ungeprüft X-Forwarded-For verwenden). */
	private static function client_ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return (string) apply_filters( 'ewcf_client_ip', $ip );
	}

	/** IPv6-Adressen werden auf das /64-Präfix reduziert, IPv4-mapped-Adressen als IPv4 behandelt. */
	private static function ip_group( $ip ) {
		if ( false === strpos( $ip, ':' ) ) {
			return $ip;
		}
		$bin = inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $bin || 16 !== strlen( $bin ) ) {
			return $ip;
		}
		if ( str_repeat( "\0", 10 ) . "\xff\xff" === substr( $bin, 0, 12 ) ) {
			return (string) inet_ntop( substr( $bin, 12 ) );
		}
		return bin2hex( substr( $bin, 0, 8 ) );
	}

	/** Zähler-Name je IP-Gruppe und Stunde (feste Zeitfenster, Aufräumen per Cron). */
	private static function rate_key() {
		$hash = substr( hash_hmac( 'sha256', self::ip_group( self::client_ip() ), wp_salt( 'nonce' ) ), 0, 32 );
		return 'ewcf_rl_' . (int) floor( time() / HOUR_IN_SECONDS ) . '_' . $hash;
	}

	private static function rate_count( $key ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/** Atomar erhöhen (eindeutiger Schlüssel option_name), liefert den neuen Wert. */
	private static function rate_bump( $key ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '1', 'no') ON DUPLICATE KEY UPDATE option_value = option_value + 1", $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return self::rate_count( $key );
	}

	/** Token einmalig verbrauchen: false, wenn er schon verwendet wurde (INSERT IGNORE ist atomar). */
	private static function consume_token( $token ) {
		global $wpdb;
		$name = 'ewcf_tu_' . substr( hash( 'sha256', (string) $token ), 0, 32 );
		$rows = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, (string) time() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return 1 === (int) $rows;
	}

	/** Cron: abgelaufene Token-Marker und Zähler früherer Stunden entfernen. */
	public static function purge_markers() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) < %d", $wpdb->esc_like( 'ewcf_tu_' ) . '%', time() - self::MAX_AGE - HOUR_IN_SECONDS ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$min = (int) floor( time() / HOUR_IN_SECONDS ) - 1;
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'ewcf_rl_' ) . '%' ) ) as $name ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( 1 === preg_match( '/^ewcf_rl_(\d+)_/', $name, $m ) && (int) $m[1] < $min ) {
				$wpdb->delete( $wpdb->options, array( 'option_name' => $name ), array( '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
		}
	}

	private static function verify_turnstile( $response ) {
		$secret = (string) get_option( EWCF_Settings::OPT_TS_SECRET, '' );
		$site   = (string) get_option( EWCF_Settings::OPT_TS_SITE, '' );
		if ( '' === $secret || '' === $site ) {
			return true; // Nicht aktiviert (wie im Formular: nur mit beiden Schlüsseln).
		}
		if ( ! is_string( $response ) || '' === $response || strlen( $response ) > 2048 ) {
			return false;
		}
		$r = wp_remote_post(
			'https://challenges.cloudflare.com/turnstile/v0/siteverify',
			array(
				'timeout' => 8,
				'body'    => array(
					'secret'   => $secret,
					'response' => $response,
					'remoteip' => self::client_ip(),
				),
			)
		);
		if ( is_wp_error( $r ) ) {
			return false;
		}
		$body = json_decode( wp_remote_retrieve_body( $r ), true );
		return is_array( $body ) && ! empty( $body['success'] );
	}

	/* ---------------------------------------------------------------
	 * Absenden
	 * ------------------------------------------------------------- */

	public static function handle_submit( WP_REST_Request $request ) {
		$p = $request->get_body_params();

		// 1. Honeypot: Bots füllen das Feld, Menschen sehen es nicht. Stilles "Erfolg".
		if ( ! empty( $p['website'] ) ) {
			return new WP_REST_Response( array( 'ok' => true, 'message' => '' ), 200 );
		}

		// 2. Formular bestimmen.
		$form_id = isset( $p['form_id'] ) && is_string( $p['form_id'] ) ? sanitize_key( $p['form_id'] ) : EWCF_Settings::DEFAULT_FORM;
		$form    = EWCF_Settings::form( $form_id );
		if ( ! $form ) {
			return self::error( 'Unbekanntes Formular.' );
		}
		$form_id = '' !== $form_id ? $form_id : EWCF_Settings::DEFAULT_FORM;

		// 3. Zeit-Token.
		if ( ! self::token_valid( isset( $p['token'] ) ? $p['token'] : '' ) ) {
			return self::error( 'Die Sitzung ist abgelaufen oder wurde zu schnell abgeschickt. Bitte warten Sie einen Moment und versuchen Sie es erneut.' );
		}

		// 4. Rate-Limit.
		$key = self::rate_key();
		if ( self::rate_count( $key ) >= self::RATE_LIMIT ) {
			return self::error( 'Zu viele Anfragen in kurzer Zeit. Bitte versuchen Sie es später erneut.', 429 );
		}

		// 5. Turnstile (optional).
		if ( ! self::verify_turnstile( isset( $p['cf-turnstile-response'] ) ? $p['cf-turnstile-response'] : '' ) ) {
			return self::error( 'Die Spam-Prüfung ist fehlgeschlagen. Bitte laden Sie die Seite neu und versuchen Sie es erneut.' );
		}

		// 6. Felder validieren.
		$name    = isset( $p['name'] ) ? self::clean_line( $p['name'], 100 ) : '';
		$email   = isset( $p['email'] ) && is_string( $p['email'] ) ? sanitize_email( wp_unslash( $p['email'] ) ) : '';
		$phone   = isset( $p['phone'] ) ? self::clean_line( $p['phone'], 40 ) : '';
		$message = isset( $p['message'] ) ? self::clean_text( $p['message'], 5000 ) : '';

		// Zusatzfeld (Textzeile, optional aktivierbar, optional Pflicht).
		$line_label = '';
		$line_value = '';
		if ( ! empty( $form['line_enabled'] ) ) {
			$line_label = (string) $form['line_label'];
			$line_value = isset( $p['line'] ) ? self::clean_line( $p['line'], 190 ) : '';
		}

		$errors = array();
		if ( mb_strlen( $name ) < 2 ) {
			$errors[] = 'Bitte geben Sie Ihren Namen an.';
		}
		$email_req = ! empty( $form['email_required'] );
		$phone_req = ! empty( $form['phone_required'] );
		if ( '' === $email && '' === $phone && ! $email_req && ! $phone_req ) {
			// Beide optional: mindestens ein Kontaktweg ist nötig, sonst ist keine Antwort möglich.
			$errors[] = 'Bitte geben Sie E-Mail-Adresse oder Telefonnummer an.';
		}
		if ( '' !== $email || $email_req ) {
			if ( ! is_email( $email ) || strlen( $email ) > 190 ) {
				$errors[] = 'Bitte geben Sie eine gültige E-Mail-Adresse an.';
			}
		}
		if ( '' === $phone && $phone_req ) {
			$errors[] = 'Bitte geben Sie Ihre Telefonnummer an.';
		}
		if ( '' !== $phone && 1 !== preg_match( '/^[0-9+()\/\-.\s]{5,40}$/', $phone ) ) {
			$errors[] = 'Die Telefonnummer enthält ungültige Zeichen.';
		}
		if ( '' !== $line_label && ! empty( $form['line_required'] ) && '' === $line_value ) {
			$errors[] = sprintf( 'Bitte füllen Sie das Feld „%s“ aus.', $line_label );
		}
		if ( mb_strlen( $message ) < 10 ) {
			$errors[] = 'Bitte beschreiben Sie Ihr Anliegen in einigen Worten.';
		}

		// Auswahlfeld (optional): nur Werte aus der Liste der Einstellungen.
		$items       = array();
		$items_field = '';
		$items_label = '';
		if ( EWCF_Settings::items_enabled( $form ) ) {
			$items_field = EWCF_Settings::items_field( $form );
			$items_label = (string) $form['items_label'];
			$whitelist   = EWCF_Settings::items( $form );
			if ( isset( $p[ $items_field ] ) ) {
				$raw = is_array( $p[ $items_field ] ) ? $p[ $items_field ] : array( $p[ $items_field ] );
				foreach ( $raw as $o ) {
					$o = is_string( $o ) ? $o : '';
					if ( in_array( $o, $whitelist, true ) ) {
						$items[ $o ] = $o;
					}
				}
				if ( 'single' === $form['items_mode'] ) {
					$items = array_slice( $items, 0, 1, true );
				}
			}
		}

		if ( $errors ) {
			return self::error( implode( ' ', $errors ), 422 );
		}

		// 6b. Ab hier wird gearbeitet: Token einmalig verbrauchen und Versuch atomar zählen,
		// bevor Uploads verarbeitet werden (zählt auch Anfragen, die später scheitern).
		if ( ! self::consume_token( isset( $p['token'] ) ? $p['token'] : '' ) ) {
			return self::error( 'Die Sitzung ist abgelaufen. Bitte laden Sie die Seite neu und versuchen Sie es erneut.' );
		}
		if ( self::rate_bump( $key ) > self::RATE_LIMIT ) {
			return self::error( 'Zu viele Anfragen in kurzer Zeit. Bitte versuchen Sie es später erneut.', 429 );
		}

		// 7. Uploads verarbeiten (nur wenn im Formular aktiviert, sonst werden Dateien ignoriert).
		$stored = array();
		if ( EWCF_Settings::upload_enabled( $form ) ) {
			$files = self::collect_uploads( $request->get_file_params(), $form );
			if ( is_wp_error( $files ) ) {
				return self::error( $files->get_error_message(), 422 );
			}
			if ( $files ) {
				if ( ! EWCF_Storage::ensure_upload_dir() ) {
					return self::error( 'Der Datei-Upload ist derzeit nicht möglich. Bitte senden Sie Ihre Anfrage ohne Datei.', 500 );
				}
				foreach ( $files as $file ) {
					$name_stored = self::process_file( $file, $form );
					if ( is_wp_error( $name_stored ) ) {
						EWCF_Storage::delete_files( $stored );
						return self::error( $name_stored->get_error_message(), 422 );
					}
					$stored[] = $name_stored;
				}
			}
		}

		// 8. Speichern.
		$items_text = implode( ', ', $items );
		$view_token = EWCF_Storage::new_token();
		$id         = EWCF_Storage::insert(
			array(
				'form_id'     => $form_id,
				'name'        => $name,
				'email'       => $email,
				'phone'       => $phone,
				'line_label'  => $line_label,
				'line_value'  => $line_value,
				'items'       => $items_text,
				'items_label' => $items_label,
				'items_field' => $items_field,
				'message'     => $message,
				'files'       => $stored,
				'view_token'  => $view_token,
			)
		);
		if ( ! $id ) {
			EWCF_Storage::delete_files( $stored );
			return self::error( 'Ihre Anfrage konnte nicht gespeichert werden. Bitte versuchen Sie es später erneut.', 500 );
		}

		self::notify( $id, $form, $name, $email, $phone, $line_label, $line_value, $items_label, $items_text, $message, count( $stored ), $view_token );

		return new WP_REST_Response(
			array(
				'ok'      => true,
				'message' => (string) $form['success_message'],
			),
			200
		);
	}

	private static function clean_line( $value, $max ) {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$value = sanitize_text_field( wp_unslash( $value ) ); // Entfernt Tags, Zeilenumbrüche und Steuerzeichen.
		return mb_substr( $value, 0, $max );
	}

	private static function clean_text( $value, $max ) {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$value = sanitize_textarea_field( wp_unslash( $value ) );
		return mb_substr( $value, 0, $max );
	}

	/* ---------------------------------------------------------------
	 * Upload
	 * ------------------------------------------------------------- */

	/**
	 * Normalisiert $_FILES['files'] zu einer Liste einzelner Dateien.
	 *
	 * @return array|WP_Error
	 */
	private static function collect_uploads( array $file_params, array $form ) {
		if ( empty( $file_params['files'] ) || ! is_array( $file_params['files'] ) ) {
			return array();
		}
		$f = $file_params['files'];
		if ( ! is_array( $f['name'] ) ) {
			$f = array_map(
				static function ( $v ) {
					return array( $v );
				},
				$f
			);
		}
		$list = array();
		foreach ( $f['name'] as $i => $n ) {
			if ( isset( $f['error'][ $i ] ) && UPLOAD_ERR_NO_FILE === (int) $f['error'][ $i ] ) {
				continue;
			}
			$list[] = array(
				'name'     => (string) $n,
				'tmp_name' => isset( $f['tmp_name'][ $i ] ) ? (string) $f['tmp_name'][ $i ] : '',
				'error'    => isset( $f['error'][ $i ] ) ? (int) $f['error'][ $i ] : UPLOAD_ERR_NO_FILE,
				'size'     => isset( $f['size'][ $i ] ) ? (int) $f['size'][ $i ] : 0,
			);
		}
		$max = EWCF_Settings::upload_max_files( $form );
		if ( count( $list ) > $max ) {
			return new WP_Error( 'ewcf_count', sprintf( 'Bitte laden Sie höchstens %d Dateien hoch.', $max ) );
		}
		return $list;
	}

	/**
	 * Prüft eine Datei und legt sie mit zufälligem Namen ab.
	 * Bilder werden neu kodiert (entfernt EXIF/GPS), PDFs werden unverändert gespeichert.
	 *
	 * @return string|WP_Error Dateiname.
	 */
	private static function process_file( array $file, array $form ) {
		$max_bytes = EWCF_Settings::upload_max_bytes( $form );
		$limit_mb  = max( 1, (int) floor( $max_bytes / 1048576 ) );
		$size_err  = new WP_Error( 'ewcf_size', sprintf( 'Eine Datei ist zu groß (maximal %d MB je Datei).', $limit_mb ) );

		if ( UPLOAD_ERR_INI_SIZE === $file['error'] || UPLOAD_ERR_FORM_SIZE === $file['error'] ) {
			return $size_err;
		}
		if ( UPLOAD_ERR_OK !== $file['error'] ) {
			return new WP_Error( 'ewcf_upload', 'Eine Datei konnte nicht hochgeladen werden. Bitte versuchen Sie es erneut.' );
		}
		if ( $file['size'] <= 0 || $file['size'] > $max_bytes ) {
			return $size_err;
		}
		if ( ! is_uploaded_file( $file['tmp_name'] ) ) {
			return new WP_Error( 'ewcf_upload', 'Ungültiger Upload.' );
		}

		// MIME-Typ aus dem Dateiinhalt, nie aus Dateiname oder Browser-Angabe.
		$finfo   = new finfo( FILEINFO_MIME_TYPE );
		$mime    = $finfo->file( $file['tmp_name'] );
		$formats = EWCF_Settings::formats();
		$ext     = '';
		foreach ( EWCF_Settings::upload_formats( $form ) as $e ) {
			if ( $formats[ $e ]['mime'] === $mime ) {
				$ext = $e;
				break;
			}
		}
		if ( '' === $ext ) {
			return new WP_Error( 'ewcf_type', sprintf( 'Erlaubt sind nur Dateien im Format %s.', EWCF_Settings::upload_format_label( $form ) ) );
		}

		$is_image = $formats[ $ext ]['image'];

		if ( $is_image ) {
			$info = @getimagesize( $file['tmp_name'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( ! $info || empty( $info['mime'] ) || $info['mime'] !== $mime || $info[0] < 1 || $info[1] < 1 ) {
				return new WP_Error( 'ewcf_type', 'Eine Datei ist kein gültiges Bild.' );
			}
			if ( $info[0] * $info[1] > self::MAX_PIXELS ) {
				return new WP_Error( 'ewcf_dim', 'Ein Bild hat eine zu hohe Auflösung. Bitte verkleinern Sie es.' );
			}
		} else {
			// PDF: Dateikopf prüfen.
			$head = (string) file_get_contents( $file['tmp_name'], false, null, 0, 5 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			if ( '%PDF-' !== $head ) {
				return new WP_Error( 'ewcf_type', 'Eine Datei ist kein gültiges PDF.' );
			}
		}

		$filename = bin2hex( random_bytes( 16 ) ) . '.' . $ext;
		$target   = EWCF_Storage::upload_dir() . '/' . $filename;

		// Neu-Kodierung entfernt EXIF/GPS-Daten und eingebettete Fremdinhalte.
		if ( $is_image ) {
			$fail   = new WP_Error( 'ewcf_image', 'Ein Bild konnte nicht verarbeitet werden. Bitte versuchen Sie ein anderes Bild oder Format.' );
			$editor = wp_get_image_editor( $file['tmp_name'] );
			if ( is_wp_error( $editor ) ) {
				return $fail; // Kein Fallback auf die Originaldatei (Polyglot-Schutz).
			}
			$size = $editor->get_size();
			if ( max( $size['width'], $size['height'] ) > self::MAX_EDGE ) {
				$editor->resize( self::MAX_EDGE, self::MAX_EDGE, false );
			}
			$editor->set_quality( 88 );
			$saved = $editor->save( $target, $mime );
			if ( is_wp_error( $saved ) || ! is_file( $target ) ) {
				return $fail;
			}
			chmod( $target, 0640 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
			return $filename;
		}

		// PDF: geprüfte Originaldatei übernehmen.
		if ( ! move_uploaded_file( $file['tmp_name'], $target ) ) {
			return new WP_Error( 'ewcf_upload', 'Eine Datei konnte nicht gespeichert werden.' );
		}
		chmod( $target, 0640 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
		return $filename;
	}

	/* ---------------------------------------------------------------
	 * Benachrichtigung
	 * ------------------------------------------------------------- */

	private static function notify( $id, array $form, $name, $email, $phone, $line_label, $line_value, $items_label, $items_text, $message, $file_count, $view_token, $resent = false ) {
		$to = (string) $form['recipient'];
		if ( ! is_email( $to ) ) {
			$to = get_option( 'admin_email' );
		}
		$subject = ( $resent ? '[Erneut gesendet] ' : '' ) . (string) $form['subject'];
		$safe_nm = trim( str_replace( array( '"', '<', '>', ',', ';' ), '', $name ) );

		$lines = array(
			'Neue Anfrage über das Formular auf ' . wp_parse_url( home_url(), PHP_URL_HOST ),
			'',
			'Name: ' . $name,
			'E-Mail: ' . ( '' !== $email ? $email : '-' ),
			'Telefon: ' . ( '' !== $phone ? $phone : '-' ),
		);
		if ( count( EWCF_Settings::form_ids() ) > 1 && '' !== (string) $form['form_title'] ) {
			array_splice( $lines, 2, 0, 'Formular: ' . $form['form_title'] );
		}
		if ( '' !== $line_label ) {
			$lines[] = $line_label . ': ' . ( '' !== $line_value ? $line_value : '-' );
		}
		if ( '' !== $items_label ) {
			$lines[] = $items_label . ': ' . ( '' !== $items_text ? $items_text : '-' );
		}
		if ( EWCF_Settings::upload_enabled( $form ) ) {
			$lines[] = 'Dateien: ' . (int) $file_count;
		}
		$lines = array_merge(
			$lines,
			array(
				'',
				'Nachricht:',
				$message,
				'',
				'Anfrage mit allen Dateien ansehen (ohne Login, auch am Smartphone):',
				EWCF_View::url( $view_token ),
				'',
				'Im WordPress-Backend (Login nötig):',
				admin_url( 'admin.php?page=ewcf&view=' . (int) $id ),
				'',
				sprintf( 'Die Anfrage wird nach %d Tagen automatisch gelöscht.', EWCF_Settings::retention_days() ),
			)
		);

		$headers = array( 'Content-Type: text/plain; charset=UTF-8' );
		if ( is_email( $email ) ) {
			$headers[] = '' !== $safe_nm ? 'Reply-To: ' . $safe_nm . ' <' . $email . '>' : 'Reply-To: ' . $email;
		}
		return wp_mail( $to, $subject, implode( "\n", $lines ), $headers );
	}

	/** Benachrichtigung zu einer gespeicherten Anfrage erneut senden (Backend-Button). */
	public static function resend( array $row ) {
		// Gelöschtes Formular: nicht an den Empfänger eines anderen Formulars senden.
		$form = EWCF_Settings::form( $row['form_id'] );
		if ( ! $form ) {
			return false;
		}
		return (bool) self::notify(
			(int) $row['id'],
			$form,
			$row['name'],
			$row['email'],
			$row['phone'],
			$row['line_label'],
			$row['line_value'],
			$row['items_label'],
			$row['items'],
			$row['message'],
			count( EWCF_Storage::decode_files( $row['files'] ) ),
			EWCF_Storage::ensure_token( $row ),
			true
		);
	}
}
