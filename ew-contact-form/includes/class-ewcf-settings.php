<?php
/**
 * Einstellungen.
 *
 * Formular-Einstellungen liegen in einer Option, gekeyed nach Formular-ID ("default").
 * Aktuell gibt es nur das Formular "default"; die Struktur ist für mehrere Formulare
 * vorbereitet (Shortcode-Attribut id, Spalte form_id in der Datenbank).
 * Allgemeine Einstellungen (Datenschutz-Link, Turnstile, Aufbewahrung) gelten für alle Formulare.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class EWCF_Settings {

	const OPT_FORMS     = 'ewcf_forms';
	const OPT_PRIVACY   = 'ewcf_privacy_url';
	const OPT_TS_SITE   = 'ewcf_turnstile_site';
	const OPT_TS_SECRET = 'ewcf_turnstile_secret';
	const OPT_RETENTION = 'ewcf_retention_days';
	const DEFAULT_FORM  = 'default';

	const MAX_ITEMS = 50;

	/* ---------------------------------------------------------------
	 * Formate
	 * ------------------------------------------------------------- */

	/** Erlaubte Dateiformate: Endung => Bezeichnung, MIME-Typ (aus dem Dateiinhalt ermittelt), Bild ja/nein. */
	public static function formats() {
		return array(
			'jpg'  => array( 'label' => 'JPG', 'mime' => 'image/jpeg', 'image' => true ),
			'png'  => array( 'label' => 'PNG', 'mime' => 'image/png', 'image' => true ),
			'webp' => array( 'label' => 'WEBP', 'mime' => 'image/webp', 'image' => true ),
			'gif'  => array( 'label' => 'GIF', 'mime' => 'image/gif', 'image' => true ),
			'pdf'  => array( 'label' => 'PDF', 'mime' => 'application/pdf', 'image' => false ),
		);
	}

	/** Feldnamen, die das Plugin selbst verwendet. */
	public static function reserved_names() {
		return array( 'name', 'email', 'phone', 'message', 'website', 'token', 'files', 'form_id', 'action', 'line', 'cf-turnstile-response' );
	}

	/* ---------------------------------------------------------------
	 * Formulare
	 * ------------------------------------------------------------- */

	public static function defaults() {
		return array(
			'recipient'        => '',
			'subject'          => 'Neue Anfrage über die Website',
			'success_message'  => 'Vielen Dank, Ihre Anfrage ist bei uns eingegangen. Wir melden uns so rasch wie möglich bei Ihnen.',
			'message_hint'     => '',
			'email_required'   => 1,
			'phone_required'   => 0,
			'line_enabled'     => 0,
			'line_label'       => 'Betreff',
			'line_required'    => 0,
			'items_label'      => 'Ihr Anliegen',
			'items_name'       => '',
			'items_list'       => '',
			'items_mode'       => 'multiple',
			'upload_enabled'   => 0,
			'upload_label'     => 'Dateien',
			'upload_hint'      => '',
			'upload_max_mb'    => 10,
			'upload_max_files' => 5,
			'upload_formats'   => array( 'jpg', 'png', 'webp' ),
		);
	}

	private static function stored_forms() {
		$forms = get_option( self::OPT_FORMS, array() );
		return is_array( $forms ) ? $forms : array();
	}

	/** @return string[] */
	public static function form_ids() {
		$ids = array_keys( self::stored_forms() );
		if ( ! in_array( self::DEFAULT_FORM, $ids, true ) ) {
			array_unshift( $ids, self::DEFAULT_FORM );
		}
		return $ids;
	}

	/**
	 * Einstellungen eines Formulars (mit Vorgabewerten ergänzt).
	 *
	 * @param string $id Formular-ID.
	 * @return array|null Null, wenn es das Formular nicht gibt.
	 */
	public static function form( $id ) {
		$id = sanitize_key( (string) $id );
		if ( '' === $id ) {
			$id = self::DEFAULT_FORM;
		}
		$forms = self::stored_forms();
		if ( isset( $forms[ $id ] ) && is_array( $forms[ $id ] ) ) {
			return array_merge( self::defaults(), $forms[ $id ] );
		}
		if ( self::DEFAULT_FORM === $id ) {
			return self::defaults();
		}
		return null;
	}

	/* ---------------------------------------------------------------
	 * Abgeleitete Werte eines Formulars
	 * ------------------------------------------------------------- */

	/** @return string[] Auswahl-Einträge, einer pro Zeile in den Einstellungen. */
	public static function parse_items( $text ) {
		$out = array();
		foreach ( preg_split( '/\r\n|\r|\n/', (string) $text ) as $line ) {
			$line = mb_substr( sanitize_text_field( $line ), 0, 100 );
			if ( '' !== $line ) {
				$out[ $line ] = $line;
			}
			if ( count( $out ) >= self::MAX_ITEMS ) {
				break;
			}
		}
		return array_values( $out );
	}

	public static function items( array $form ) {
		return self::parse_items( $form['items_list'] );
	}

	public static function items_enabled( array $form ) {
		return (bool) self::items( $form );
	}

	/** Technischer Feldname des Auswahlfelds (Formular, Datenbank, Mail, dataLayer). */
	public static function items_field( array $form ) {
		$name = (string) $form['items_name'];
		if ( '' === $name ) {
			$name = str_replace( '-', '_', sanitize_title( remove_accents( (string) $form['items_label'] ) ) );
		}
		$name = substr( preg_replace( '/[^a-z0-9_]/', '', strtolower( $name ) ), 0, 40 );
		if ( '' === $name ) {
			$name = 'items';
		}
		if ( in_array( $name, self::reserved_names(), true ) ) {
			$name .= '_items';
		}
		return $name;
	}

	/** @return string[] Aktive Endungen. */
	public static function upload_formats( array $form ) {
		$all = self::formats();
		$out = array();
		foreach ( (array) $form['upload_formats'] as $ext ) {
			if ( is_string( $ext ) && isset( $all[ $ext ] ) ) {
				$out[ $ext ] = $ext;
			}
		}
		return array_values( $out );
	}

	public static function upload_enabled( array $form ) {
		return ! empty( $form['upload_enabled'] ) && (bool) self::upload_formats( $form );
	}

	/** @return string[] MIME-Typen der aktiven Formate. */
	public static function upload_mimes( array $form ) {
		$all  = self::formats();
		$out  = array();
		foreach ( self::upload_formats( $form ) as $ext ) {
			$out[] = $all[ $ext ]['mime'];
		}
		return $out;
	}

	/** Anzeige wie "JPG, PNG, PDF". */
	public static function upload_format_label( array $form ) {
		$all = self::formats();
		$out = array();
		foreach ( self::upload_formats( $form ) as $ext ) {
			$out[] = $all[ $ext ]['label'];
		}
		return implode( ', ', $out );
	}

	public static function upload_max_files( array $form ) {
		return max( 1, min( 10, (int) $form['upload_max_files'] ) );
	}

	/** Server-Obergrenze für eine Datei (kleinerer Wert aus upload_max_filesize und post_max_size), 0 = unbekannt. */
	public static function server_limit() {
		$vals = array(
			(int) wp_convert_hr_to_bytes( (string) ini_get( 'upload_max_filesize' ) ),
			(int) wp_convert_hr_to_bytes( (string) ini_get( 'post_max_size' ) ),
		);
		$vals = array_filter(
			$vals,
			static function ( $v ) {
				return $v > 0;
			}
		);
		return $vals ? (int) min( $vals ) : 0;
	}

	/** Wirksame Maximalgröße je Datei in Bytes (Einstellung, begrenzt durch den Server). */
	public static function upload_max_bytes( array $form ) {
		$bytes  = max( 1, min( 50, (int) $form['upload_max_mb'] ) ) * 1048576;
		$server = self::server_limit();
		return ( $server > 0 && $server < $bytes ) ? $server : $bytes;
	}

	/* ---------------------------------------------------------------
	 * Allgemein
	 * ------------------------------------------------------------- */

	public static function retention_days() {
		if ( defined( 'EWCF_RETENTION_DAYS' ) ) {
			$days = (int) EWCF_RETENTION_DAYS;
		} else {
			$days = (int) get_option( self::OPT_RETENTION, 120 );
		}
		return max( 1, min( 3650, $days ) );
	}

	/* ---------------------------------------------------------------
	 * Sanitizing (register_setting)
	 * ------------------------------------------------------------- */

	/** Werte kommen aus options.php und sind dort bereits per wp_unslash() bereinigt. */
	public static function sanitize_forms( $input ) {
		$out   = self::stored_forms();
		$input = is_array( $input ) ? $input : array();
		foreach ( $input as $id => $form ) {
			$id = sanitize_key( (string) $id );
			if ( '' === $id || ! is_array( $form ) ) {
				continue;
			}
			$out[ $id ] = self::sanitize_form( $form );
		}
		if ( ! isset( $out[ self::DEFAULT_FORM ] ) ) {
			$out[ self::DEFAULT_FORM ] = self::sanitize_form( array() );
		}
		return $out;
	}

	private static function line( $value, $max, $fallback = '' ) {
		$value = mb_substr( sanitize_text_field( is_string( $value ) ? $value : '' ), 0, $max );
		return '' !== $value ? $value : $fallback;
	}

	public static function sanitize_form( array $f ) {
		$d = self::defaults();

		$name = isset( $f['items_name'] ) && is_string( $f['items_name'] ) ? strtolower( $f['items_name'] ) : '';
		$name = substr( preg_replace( '/[^a-z0-9_]/', '', str_replace( '-', '_', $name ) ), 0, 40 );

		$list = self::parse_items( isset( $f['items_list'] ) && is_string( $f['items_list'] ) ? $f['items_list'] : '' );

		$formats = array();
		if ( isset( $f['upload_formats'] ) && is_array( $f['upload_formats'] ) ) {
			foreach ( $f['upload_formats'] as $ext ) {
				if ( is_string( $ext ) && isset( self::formats()[ $ext ] ) ) {
					$formats[ $ext ] = $ext;
				}
			}
		}
		if ( ! $formats ) {
			$formats = array_combine( $d['upload_formats'], $d['upload_formats'] );
		}

		return array(
			'recipient'        => isset( $f['recipient'] ) && is_string( $f['recipient'] ) ? sanitize_email( $f['recipient'] ) : '',
			'subject'          => self::line( isset( $f['subject'] ) ? $f['subject'] : '', 150, $d['subject'] ),
			'success_message'  => self::line( isset( $f['success_message'] ) ? $f['success_message'] : '', 300, $d['success_message'] ),
			'message_hint'     => self::line( isset( $f['message_hint'] ) ? $f['message_hint'] : '', 300 ),
			'email_required'   => empty( $f['email_required'] ) ? 0 : 1,
			'phone_required'   => empty( $f['phone_required'] ) ? 0 : 1,
			'line_enabled'     => empty( $f['line_enabled'] ) ? 0 : 1,
			'line_label'       => self::line( isset( $f['line_label'] ) ? $f['line_label'] : '', 80, $d['line_label'] ),
			'line_required'    => empty( $f['line_required'] ) ? 0 : 1,
			'items_label'      => self::line( isset( $f['items_label'] ) ? $f['items_label'] : '', 80, $d['items_label'] ),
			'items_name'       => $name,
			'items_list'       => implode( "\n", $list ),
			'items_mode'       => ( isset( $f['items_mode'] ) && 'single' === $f['items_mode'] ) ? 'single' : 'multiple',
			'upload_enabled'   => empty( $f['upload_enabled'] ) ? 0 : 1,
			'upload_label'     => self::line( isset( $f['upload_label'] ) ? $f['upload_label'] : '', 80, $d['upload_label'] ),
			'upload_hint'      => self::line( isset( $f['upload_hint'] ) ? $f['upload_hint'] : '', 300 ),
			'upload_max_mb'    => max( 1, min( 50, isset( $f['upload_max_mb'] ) ? absint( $f['upload_max_mb'] ) : $d['upload_max_mb'] ) ),
			'upload_max_files' => max( 1, min( 10, isset( $f['upload_max_files'] ) ? absint( $f['upload_max_files'] ) : $d['upload_max_files'] ) ),
			'upload_formats'   => array_values( $formats ),
		);
	}

	public static function sanitize_retention( $v ) {
		return max( 1, min( 3650, absint( $v ) ) );
	}

	public static function sanitize_key_field( $v ) {
		return preg_replace( '/[^A-Za-z0-9_\-]/', '', (string) $v );
	}
}
