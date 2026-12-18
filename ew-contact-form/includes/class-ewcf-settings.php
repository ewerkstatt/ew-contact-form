<?php
/**
 * Einstellungen.
 *
 * Formular-Einstellungen liegen in einer Option, gekeyed nach Formular-ID.
 * Das Formular "default" gibt es immer; weitere werden im Backend angelegt und
 * per Shortcode-Attribut id eingebunden (Spalte form_id in der Datenbank).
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

	const MAX_ITEMS  = 50;
	const MAX_FIELDS = 20;

	/** true: sanitize_forms() ersetzt die gespeicherte Liste, statt sie zu ergänzen (Anlegen/Löschen). */
	private static $replace = false;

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

	/* ---------------------------------------------------------------
	 * Formulare
	 * ------------------------------------------------------------- */

	public static function defaults() {
		return array(
			'form_title'       => '',
			'recipient'        => '',
			'subject'          => 'Neue Anfrage über die Website',
			'success_message'  => 'Vielen Dank, Ihre Anfrage ist bei uns eingegangen. Wir melden uns so rasch wie möglich bei Ihnen.',
			'message_hint'     => '',
			'email_required'   => 1,
			'phone_required'   => 0,
			'fields'           => array(),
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

	/** Anzeigename im Backend. Für gelöschte Formulare bleibt nur die ID. */
	public static function title( $id ) {
		$id    = (string) $id;
		$forms = self::stored_forms();
		if ( ! empty( $forms[ $id ]['form_title'] ) ) {
			return (string) $forms[ $id ]['form_title'];
		}
		return self::DEFAULT_FORM === $id ? 'Standard' : $id;
	}

	public static function exists( $id ) {
		return in_array( (string) $id, self::form_ids(), true );
	}

	/**
	 * Freie Formular-ID aus dem Namen. IDs, unter denen noch Anfragen gespeichert sind,
	 * werden nicht neu vergeben (sonst würden alte Anfragen dem neuen Formular zugeordnet).
	 *
	 * @param string   $title Formularname.
	 * @param string[] $used  IDs aus der Datenbank.
	 */
	public static function unique_id( $title, array $used = array() ) {
		$base = substr( sanitize_key( sanitize_title( remove_accents( (string) $title ) ) ), 0, 40 );
		if ( '' === $base ) {
			$base = 'formular';
		}
		if ( ctype_digit( $base ) ) {
			$base = 'formular-' . $base; // Rein numerische Array-Schlüssel würden zu Integern.
		}
		$taken = array_merge( self::form_ids(), $used );
		$id    = $base;
		for ( $i = 2; in_array( $id, $taken, true ); $i++ ) {
			$id = $base . '-' . $i;
		}
		return $id;
	}

	/** Alle Formulare (Roh-Einstellungen), "default" immer zuerst. */
	public static function all_forms() {
		$out = array();
		foreach ( self::form_ids() as $id ) {
			$out[ $id ] = self::form( $id );
		}
		return $out;
	}

	/** Speichert die vollständige Formularliste (Anlegen, Duplizieren, Löschen). */
	public static function save_forms( array $forms ) {
		self::$replace = true;
		update_option( self::OPT_FORMS, $forms );
		self::$replace = false;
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
		$forms  = self::stored_forms();
		$stored = null;
		if ( isset( $forms[ $id ] ) && is_array( $forms[ $id ] ) ) {
			$stored = $forms[ $id ];
		} elseif ( self::DEFAULT_FORM === $id ) {
			$stored = array();
		}
		if ( null === $stored ) {
			return null;
		}
		$out = array_merge( self::defaults(), $stored );
		// Formulare bis 1.4.x kennen Zusatzfeld und Auswahlfeld: als eigene Felder übernehmen, bis sie neu gespeichert werden.
		if ( ! array_key_exists( 'fields', $stored ) ) {
			$out['fields'] = self::legacy_fields( $stored );
		}
		foreach ( array( 'line_enabled', 'line_label', 'line_required', 'items_label', 'items_name', 'items_list', 'items_mode' ) as $old ) {
			unset( $out[ $old ] );
		}
		return $out;
	}

	/* ---------------------------------------------------------------
	 * Abgeleitete Werte eines Formulars
	 * ------------------------------------------------------------- */

	/** @return string[] Auswahl-Einträge, einer pro Zeile. */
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

	/** Feldtypen für eigene Felder. */
	public static function field_types() {
		return array(
			'text'     => 'Texteingabe',
			'checkbox' => 'Checkboxen',
			'radio'    => 'Radio-Buttons',
			'select'   => 'Dropdown',
		);
	}

	/** Feldbreiten in Prozent der Formularbreite (Raster mit 12 Spalten). */
	public static function field_widths() {
		return array(
			'100' => 'Volle Breite',
			'75'  => '3/4',
			'66'  => '2/3',
			'50'  => '1/2',
			'33'  => '1/3',
			'25'  => '1/4',
		);
	}

	/** @return array[] Eigene Felder: key, label, type, required, width, options. */
	public static function fields( array $form ) {
		return isset( $form['fields'] ) && is_array( $form['fields'] ) ? $form['fields'] : array();
	}

	/** Technischer Feldname (nur a-z, 0-9, Unterstrich) aus Name oder Bezeichnung. */
	public static function field_key( $label, $name = '' ) {
		$key = '' !== (string) $name ? strtolower( (string) $name ) : sanitize_title( remove_accents( (string) $label ) );
		$key = substr( preg_replace( '/[^a-z0-9_]/', '', str_replace( '-', '_', $key ) ), 0, 40 );
		return '' !== $key ? $key : 'feld';
	}

	/** Macht einen Feldnamen eindeutig innerhalb eines Formulars. */
	private static function unique_key( $key, array &$used ) {
		$base = substr( $key, 0, 36 );
		$out  = $key;
		for ( $i = 2; isset( $used[ $out ] ); $i++ ) {
			$out = $base . '_' . $i;
		}
		$used[ $out ] = true;
		return $out;
	}

	/** Zusatzfeld und Auswahlfeld aus Version 1.4 und früher als eigene Felder. */
	private static function legacy_fields( array $s ) {
		$out  = array();
		$used = array();
		if ( ! empty( $s['line_enabled'] ) ) {
			$label = self::line( isset( $s['line_label'] ) ? $s['line_label'] : '', 80, 'Betreff' );
			$out[] = array(
				'key'      => self::unique_key( self::field_key( $label ), $used ),
				'label'    => $label,
				'type'     => 'text',
				'required' => empty( $s['line_required'] ) ? 0 : 1,
				'options'  => array(),
			);
		}
		$list = self::parse_items( isset( $s['items_list'] ) && is_string( $s['items_list'] ) ? $s['items_list'] : '' );
		if ( $list ) {
			$label = self::line( isset( $s['items_label'] ) ? $s['items_label'] : '', 80, 'Ihr Anliegen' );
			$name  = isset( $s['items_name'] ) && is_string( $s['items_name'] ) ? $s['items_name'] : '';
			$out[] = array(
				'key'      => self::unique_key( self::field_key( $label, $name ), $used ),
				'label'    => $label,
				'type'     => ( isset( $s['items_mode'] ) && 'single' === $s['items_mode'] ) ? 'radio' : 'checkbox',
				'required' => 0,
				'options'  => $list,
			);
		}
		return $out;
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
		$out   = self::$replace ? array() : self::stored_forms();
		$input = is_array( $input ) ? $input : array();
		foreach ( $input as $id => $form ) {
			$id = sanitize_key( (string) $id );
			if ( '' === $id || ! is_array( $form ) ) {
				continue;
			}
			// Ein in einem anderen Tab gelöschtes Formular darf durch "Speichern" nicht neu entstehen.
			if ( ! self::$replace && self::DEFAULT_FORM !== $id && ! isset( $out[ $id ] ) ) {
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
			'form_title'       => self::line( isset( $f['form_title'] ) ? $f['form_title'] : '', 80 ),
			'recipient'        => isset( $f['recipient'] ) && is_string( $f['recipient'] ) ? sanitize_email( $f['recipient'] ) : '',
			'subject'          => self::line( isset( $f['subject'] ) ? $f['subject'] : '', 150, $d['subject'] ),
			'success_message'  => self::line( isset( $f['success_message'] ) ? $f['success_message'] : '', 300, $d['success_message'] ),
			'message_hint'     => self::line( isset( $f['message_hint'] ) ? $f['message_hint'] : '', 300 ),
			'email_required'   => empty( $f['email_required'] ) ? 0 : 1,
			'phone_required'   => empty( $f['phone_required'] ) ? 0 : 1,
			'fields'           => self::sanitize_fields( isset( $f['fields'] ) ? $f['fields'] : array() ),
			'upload_enabled'   => empty( $f['upload_enabled'] ) ? 0 : 1,
			'upload_label'     => self::line( isset( $f['upload_label'] ) ? $f['upload_label'] : '', 80, $d['upload_label'] ),
			'upload_hint'      => self::line( isset( $f['upload_hint'] ) ? $f['upload_hint'] : '', 300 ),
			'upload_max_mb'    => max( 1, min( 50, isset( $f['upload_max_mb'] ) ? absint( $f['upload_max_mb'] ) : $d['upload_max_mb'] ) ),
			'upload_max_files' => max( 1, min( 10, isset( $f['upload_max_files'] ) ? absint( $f['upload_max_files'] ) : $d['upload_max_files'] ) ),
			'upload_formats'   => array_values( $formats ),
		);
	}

	/** Eigene Felder aus dem Backend-Formular. Felder ohne Bezeichnung oder Auswahlfelder ohne Möglichkeiten entfallen. */
	public static function sanitize_fields( $raw ) {
		$out   = array();
		$used  = array();
		$types = self::field_types();
		if ( ! is_array( $raw ) ) {
			return $out;
		}
		foreach ( $raw as $fd ) {
			if ( ! is_array( $fd ) ) {
				continue;
			}
			$type  = ( isset( $fd['type'] ) && is_string( $fd['type'] ) && isset( $types[ $fd['type'] ] ) ) ? $fd['type'] : 'text';
			$label = self::line( isset( $fd['label'] ) ? $fd['label'] : '', 80 );
			if ( '' === $label ) {
				continue;
			}
			$options = array();
			if ( 'text' !== $type ) {
				$options = self::parse_items( isset( $fd['options'] ) && is_string( $fd['options'] ) ? $fd['options'] : '' );
				if ( ! $options ) {
					continue;
				}
			}
			$name  = isset( $fd['name'] ) && is_string( $fd['name'] ) ? $fd['name'] : '';
			$out[] = array(
				'key'      => self::unique_key( self::field_key( $label, $name ), $used ),
				'label'    => $label,
				'type'     => $type,
				'required' => empty( $fd['required'] ) ? 0 : 1,
				'width'    => ( isset( $fd['width'] ) && is_string( $fd['width'] ) && isset( self::field_widths()[ $fd['width'] ] ) ) ? $fd['width'] : '100',
				'options'  => $options,
			);
			if ( count( $out ) >= self::MAX_FIELDS ) {
				break;
			}
		}
		return $out;
	}

	public static function sanitize_retention( $v ) {
		return max( 1, min( 3650, absint( $v ) ) );
	}

	public static function sanitize_key_field( $v ) {
		return preg_replace( '/[^A-Za-z0-9_\-]/', '', (string) $v );
	}
}
