<?php
/**
 * REST endpoints: fetch a token and submit a request.
 *
 * Protection: honeypot, signed time token (minimum/maximum age),
 * rate limit per IP (stored hashed only), optional Cloudflare Turnstile,
 * strict validation, upload checks on file content and re-encoding of images.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class EWCF_Submit {

	const NS         = 'ew-contact-form/v1';
	const MIN_AGE    = 3;                  // Seconds between loading the form and submitting it.
	const MAX_AGE    = 6 * HOUR_IN_SECONDS;
	const RATE_LIMIT = 5;                  // Requests per IP and hour.
	const MAX_PIXELS = 60000000;           // 60 megapixels as protection against decompression bombs.
	const MAX_EDGE   = 3000;               // Longest edge after re-encoding.

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	public static function register_routes() {
		// Public endpoints: visitors are not logged in, protection comes from token, honeypot and rate limit.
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
	 * Helpers
	 * ------------------------------------------------------------- */

	private static function error( $message, $status = 400 ) {
		return new WP_REST_Response( array( 'ok' => false, 'message' => $message ), $status );
	}

	/** REMOTE_ADDR only; behind a proxy/CDN adjust via filter (never trust X-Forwarded-For unchecked). */
	private static function client_ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return (string) apply_filters( 'ewcf_client_ip', $ip );
	}

	/** IPv6 addresses are reduced to the /64 prefix, IPv4-mapped addresses are treated as IPv4. */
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

	/** Counter name per IP group and hour (fixed time windows, cleaned up by cron). */
	private static function rate_key() {
		$hash = substr( hash_hmac( 'sha256', self::ip_group( self::client_ip() ), wp_salt( 'nonce' ) ), 0, 32 );
		return 'ewcf_rl_' . (int) floor( time() / HOUR_IN_SECONDS ) . '_' . $hash;
	}

	private static function rate_count( $key ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/** Increment atomically (unique key option_name), returns the new value. */
	private static function rate_bump( $key ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '1', 'no') ON DUPLICATE KEY UPDATE option_value = option_value + 1", $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return self::rate_count( $key );
	}

	/** Consume a token once: false if it was already used (INSERT IGNORE is atomic). */
	private static function consume_token( $token ) {
		global $wpdb;
		$name = 'ewcf_tu_' . substr( hash( 'sha256', (string) $token ), 0, 32 );
		$rows = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, (string) time() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return 1 === (int) $rows;
	}

	/** Cron: remove expired token markers and counters of earlier hours. */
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
			return true; // Not enabled (as in the form: only with both keys).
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
	 * Submit
	 * ------------------------------------------------------------- */

	public static function handle_submit( WP_REST_Request $request ) {
		$p = $request->get_body_params();

		// 1. Honeypot: bots fill the field, humans do not see it. Silent "success".
		if ( ! empty( $p['website'] ) ) {
			return new WP_REST_Response( array( 'ok' => true, 'message' => '' ), 200 );
		}

		// 2. Determine the form.
		$form_id = isset( $p['form_id'] ) && is_string( $p['form_id'] ) ? sanitize_key( $p['form_id'] ) : EWCF_Settings::DEFAULT_FORM;
		$form    = EWCF_Settings::form( $form_id );
		if ( ! $form ) {
			return self::error( __( 'Unknown form.', 'ew-contact-form' ) );
		}
		$form_id = '' !== $form_id ? $form_id : EWCF_Settings::DEFAULT_FORM;

		// 3. Time token.
		if ( ! self::token_valid( isset( $p['token'] ) ? $p['token'] : '' ) ) {
			return self::error( __( 'The session has expired or the form was submitted too quickly. Please wait a moment and try again.', 'ew-contact-form' ) );
		}

		// 4. Rate limit.
		$key = self::rate_key();
		if ( self::rate_count( $key ) >= self::RATE_LIMIT ) {
			return self::error( __( 'Too many requests in a short time. Please try again later.', 'ew-contact-form' ), 429 );
		}

		// 5. Turnstile (optional).
		if ( ! self::verify_turnstile( isset( $p['cf-turnstile-response'] ) ? $p['cf-turnstile-response'] : '' ) ) {
			return self::error( __( 'The spam check failed. Please reload the page and try again.', 'ew-contact-form' ) );
		}

		// 6. Validate fields.
		$name    = isset( $p['name'] ) ? self::clean_line( $p['name'], 100 ) : '';
		$email   = isset( $p['email'] ) && is_string( $p['email'] ) ? sanitize_email( wp_unslash( $p['email'] ) ) : '';
		$phone   = isset( $p['phone'] ) ? self::clean_line( $p['phone'], 40 ) : '';
		$message = isset( $p['message'] ) ? self::clean_text( $p['message'], 5000 ) : '';

		$errors = array();
		if ( mb_strlen( $name ) < 2 ) {
			$errors[] = __( 'Please enter your name.', 'ew-contact-form' );
		}
		$email_req = ! empty( $form['email_required'] );
		$phone_req = ! empty( $form['phone_required'] );
		if ( '' === $email && '' === $phone && ! $email_req && ! $phone_req ) {
			// Both optional: at least one way of contact is required, otherwise no reply is possible.
			$errors[] = __( 'Please enter an email address or a phone number.', 'ew-contact-form' );
		}
		if ( '' !== $email || $email_req ) {
			if ( ! is_email( $email ) || strlen( $email ) > 190 ) {
				$errors[] = __( 'Please enter a valid email address.', 'ew-contact-form' );
			}
		}
		if ( '' === $phone && $phone_req ) {
			$errors[] = __( 'Please enter your phone number.', 'ew-contact-form' );
		}
		if ( '' !== $phone && 1 !== preg_match( '/^[0-9+()\/\-.\s]{5,40}$/', $phone ) ) {
			$errors[] = __( 'The phone number contains invalid characters.', 'ew-contact-form' );
		}
		if ( mb_strlen( $message ) < 10 ) {
			$errors[] = __( 'Please describe your request in a few words.', 'ew-contact-form' );
		}

		// Custom fields: values arrive as ewcf_f[key] or ewcf_f[key][]. Choices are accepted only from the options in the settings.
		$extra  = array();
		$posted = ( isset( $p['ewcf_f'] ) && is_array( $p['ewcf_f'] ) ) ? $p['ewcf_f'] : array();
		foreach ( EWCF_Settings::fields( $form ) as $fd ) {
			$raw   = isset( $posted[ $fd['key'] ] ) ? $posted[ $fd['key'] ] : '';
			$value = '';
			if ( 'text' === $fd['type'] ) {
				$value = self::clean_line( $raw, 190 );
			} else {
				$picked = array();
				foreach ( is_array( $raw ) ? $raw : array( $raw ) as $o ) {
					if ( is_string( $o ) && in_array( $o, $fd['options'], true ) ) {
						$picked[ $o ] = $o;
					}
				}
				if ( 'checkbox' !== $fd['type'] ) {
					$picked = array_slice( $picked, 0, 1, true );
				}
				$value = implode( ', ', $picked );
			}
			if ( '' === $value && ! empty( $fd['required'] ) ) {
				$errors[] = 'text' === $fd['type']
					/* translators: %s: field label */
					? sprintf( __( 'Please fill in the field “%s”.', 'ew-contact-form' ), $fd['label'] )
					/* translators: %s: field label */
					: sprintf( __( 'Please choose an option for “%s”.', 'ew-contact-form' ), $fd['label'] );
			}
			$extra[] = array( 'label' => $fd['label'], 'type' => $fd['type'], 'value' => $value );
		}

		if ( $errors ) {
			return self::error( implode( ' ', $errors ), 422 );
		}

		// 6b. From here on the request does real work: consume the token once and count the attempt atomically
		// before uploads are processed (this also counts requests that fail later).
		if ( ! self::consume_token( isset( $p['token'] ) ? $p['token'] : '' ) ) {
			return self::error( __( 'The session has expired. Please reload the page and try again.', 'ew-contact-form' ) );
		}
		if ( self::rate_bump( $key ) > self::RATE_LIMIT ) {
			return self::error( __( 'Too many requests in a short time. Please try again later.', 'ew-contact-form' ), 429 );
		}

		// 7. Process uploads (only if enabled in the form, otherwise files are ignored).
		$stored = array();
		if ( EWCF_Settings::upload_enabled( $form ) ) {
			$files = self::collect_uploads( $request->get_file_params(), $form );
			if ( is_wp_error( $files ) ) {
				return self::error( $files->get_error_message(), 422 );
			}
			if ( $files ) {
				if ( ! EWCF_Storage::ensure_upload_dir() ) {
					return self::error( __( 'File upload is currently not possible. Please send your request without a file.', 'ew-contact-form' ), 500 );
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

		// 8. Store.
		$view_token = EWCF_Storage::new_token();
		$id         = EWCF_Storage::insert(
			array(
				'form_id'     => $form_id,
				'name'        => $name,
				'email'       => $email,
				'phone'       => $phone,
				'extra'       => wp_json_encode( $extra ),
				'message'     => $message,
				'files'       => $stored,
				'view_token'  => $view_token,
			)
		);
		if ( ! $id ) {
			EWCF_Storage::delete_files( $stored );
			return self::error( __( 'Your request could not be saved. Please try again later.', 'ew-contact-form' ), 500 );
		}

		self::notify( $id, $form, $name, $email, $phone, $extra, $message, count( $stored ), $view_token );

		return new WP_REST_Response(
			array(
				'ok'      => true,
				'message' => (string) $form['success_message'],
				'redirect' => (string) $form['thank_you_url'],
			),
			200
		);
	}

	private static function clean_line( $value, $max ) {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$value = sanitize_text_field( wp_unslash( $value ) ); // Strips tags, line breaks and control characters.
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
	 * Normalises $_FILES['files'] to a list of single files.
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
			return new WP_Error(
				'ewcf_count',
				sprintf(
					/* translators: %d: maximum number of files */
					_n( 'Please upload one file at most.', 'Please upload no more than %d files.', $max, 'ew-contact-form' ),
					$max
				)
			);
		}
		return $list;
	}

	/**
	 * Checks a file and stores it under a random name.
	 * Images are re-encoded (removes EXIF/GPS), PDFs are stored unchanged.
	 *
	 * @return string|WP_Error File name.
	 */
	private static function process_file( array $file, array $form ) {
		$max_bytes = EWCF_Settings::upload_max_bytes( $form );
		$limit_mb  = max( 1, (int) floor( $max_bytes / 1048576 ) );
		/* translators: %d: maximum size per file in MB */
		$size_err  = new WP_Error( 'ewcf_size', sprintf( __( 'A file is too large (maximum %d MB per file).', 'ew-contact-form' ), $limit_mb ) );

		if ( UPLOAD_ERR_INI_SIZE === $file['error'] || UPLOAD_ERR_FORM_SIZE === $file['error'] ) {
			return $size_err;
		}
		if ( UPLOAD_ERR_OK !== $file['error'] ) {
			return new WP_Error( 'ewcf_upload', __( 'A file could not be uploaded. Please try again.', 'ew-contact-form' ) );
		}
		if ( $file['size'] <= 0 || $file['size'] > $max_bytes ) {
			return $size_err;
		}
		if ( ! is_uploaded_file( $file['tmp_name'] ) ) {
			return new WP_Error( 'ewcf_upload', __( 'Invalid upload.', 'ew-contact-form' ) );
		}

		// MIME type from the file content, never from the file name or the browser.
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
			/* translators: %s: allowed formats such as "JPG, PNG" */
				return new WP_Error( 'ewcf_type', sprintf( __( 'Only files in the following formats are allowed: %s.', 'ew-contact-form' ), EWCF_Settings::upload_format_label( $form ) ) );
		}

		$is_image = $formats[ $ext ]['image'];

		if ( $is_image ) {
			$info = @getimagesize( $file['tmp_name'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( ! $info || empty( $info['mime'] ) || $info['mime'] !== $mime || $info[0] < 1 || $info[1] < 1 ) {
				return new WP_Error( 'ewcf_type', __( 'A file is not a valid image.', 'ew-contact-form' ) );
			}
			if ( $info[0] * $info[1] > self::MAX_PIXELS ) {
				return new WP_Error( 'ewcf_dim', __( 'An image has too high a resolution. Please reduce its size.', 'ew-contact-form' ) );
			}
		} else {
			// PDF: check the file header.
			$head = (string) file_get_contents( $file['tmp_name'], false, null, 0, 5 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			if ( '%PDF-' !== $head ) {
				return new WP_Error( 'ewcf_type', __( 'A file is not a valid PDF.', 'ew-contact-form' ) );
			}
		}

		$filename = bin2hex( random_bytes( 16 ) ) . '.' . $ext;
		$target   = EWCF_Storage::upload_dir() . '/' . $filename;

		// Re-encoding removes EXIF/GPS data and embedded foreign content.
		if ( $is_image ) {
			$fail   = new WP_Error( 'ewcf_image', __( 'An image could not be processed. Please try another image or format.', 'ew-contact-form' ) );
			$editor = wp_get_image_editor( $file['tmp_name'] );
			if ( is_wp_error( $editor ) ) {
				return $fail; // No fallback to the original file (polyglot protection).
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

		// PDF: keep the verified original file.
		if ( ! move_uploaded_file( $file['tmp_name'], $target ) ) {
			return new WP_Error( 'ewcf_upload', __( 'A file could not be saved.', 'ew-contact-form' ) );
		}
		chmod( $target, 0640 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
		return $filename;
	}

	/* ---------------------------------------------------------------
	 * Notification
	 * ------------------------------------------------------------- */

	private static function notify( $id, array $form, $name, $email, $phone, array $extra, $message, $file_count, $view_token, $resent = false ) {
		$to = (string) $form['recipient'];
		if ( ! is_email( $to ) ) {
			$to = get_option( 'admin_email' );
		}
		$subject = ( $resent ? __( '[Sent again]', 'ew-contact-form' ) . ' ' : '' ) . (string) $form['subject'];
		$safe_nm = trim( str_replace( array( '"', '<', '>', ',', ';' ), '', $name ) );

		$lines = array(
			/* translators: %s: host name of the website */
			sprintf( __( 'New request via the form on %s', 'ew-contact-form' ), wp_parse_url( home_url(), PHP_URL_HOST ) ),
			'',
			/* translators: %s: name of the sender */
			sprintf( __( 'Name: %s', 'ew-contact-form' ), $name ),
			/* translators: %s: email address of the sender */
			sprintf( __( 'Email: %s', 'ew-contact-form' ), '' !== $email ? $email : '-' ),
			/* translators: %s: phone number of the sender */
			sprintf( __( 'Phone: %s', 'ew-contact-form' ), '' !== $phone ? $phone : '-' ),
		);
		if ( count( EWCF_Settings::form_ids() ) > 1 && '' !== (string) $form['form_title'] ) {
			/* translators: %s: name of the form */
			array_splice( $lines, 2, 0, sprintf( __( 'Form: %s', 'ew-contact-form' ), $form['form_title'] ) );
		}
		foreach ( $extra as $e ) {
			$lines[] = $e['label'] . ': ' . ( '' !== $e['value'] ? $e['value'] : '-' );
		}
		if ( EWCF_Settings::upload_enabled( $form ) ) {
			/* translators: %d: number of uploaded files */
			$lines[] = sprintf( __( 'Files: %d', 'ew-contact-form' ), (int) $file_count );
		}
		$lines = array_merge(
			$lines,
			array(
				'',
				__( 'Message:', 'ew-contact-form' ),
				$message,
				'',
				__( 'View the request with all files (no login needed, also on a smartphone):', 'ew-contact-form' ),
				EWCF_View::url( $view_token ),
				'',
				__( 'In the WordPress admin area (login required):', 'ew-contact-form' ),
				admin_url( 'admin.php?page=ewcf&view=' . (int) $id ),
				'',
				sprintf(
					/* translators: %d: number of days */
					_n( 'The request is deleted automatically after %d day.', 'The request is deleted automatically after %d days.', EWCF_Settings::retention_days(), 'ew-contact-form' ),
					EWCF_Settings::retention_days()
				),
			)
		);

		$headers = array( 'Content-Type: text/plain; charset=UTF-8' );
		if ( is_email( $email ) ) {
			$headers[] = '' !== $safe_nm ? 'Reply-To: ' . $safe_nm . ' <' . $email . '>' : 'Reply-To: ' . $email;
		}
		return wp_mail( $to, $subject, implode( "\n", $lines ), $headers );
	}

	/** Resend the notification for a stored request (admin button). */
	public static function resend( array $row ) {
		// Deleted form: do not send to the recipient of another form.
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
			EWCF_Storage::fields_of_row( $row ),
			$row['message'],
			count( EWCF_Storage::decode_files( $row['files'] ) ),
			EWCF_Storage::ensure_token( $row ),
			true
		);
	}
}
