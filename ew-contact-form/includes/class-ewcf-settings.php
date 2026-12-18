<?php
/**
 * Settings.
 *
 * Form settings are stored in one option, keyed by form ID.
 * The form "default" always exists; further forms are created in the admin area and
 * embedded via the shortcode attribute id (column form_id in the database).
 * General settings (privacy link, Turnstile, retention) apply to all forms.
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

	/** true: sanitize_forms() replaces the stored list instead of merging into it (create/delete). */
	private static $replace = false;

	/* ---------------------------------------------------------------
	 * Formats
	 * ------------------------------------------------------------- */

	/** Allowed file formats: extension => label, MIME type (determined from the file content), image yes/no. */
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
	 * Forms
	 * ------------------------------------------------------------- */

	public static function defaults() {
		return array(
			'form_title'       => '',
			'recipient'        => '',
			'subject'          => __( 'New request via the website', 'ew-contact-form' ),
			'success_message'  => __( 'Thank you, we have received your request. We will get back to you as soon as possible.', 'ew-contact-form' ),
			'thank_you_url'    => '',
			'message_hint'     => '',
			'email_required'   => 1,
			'phone_required'   => 0,
			'fields'           => array(),
			'upload_enabled'   => 0,
			'upload_label'     => __( 'Files', 'ew-contact-form' ),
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

	/** Display name in the admin area. For deleted forms only the ID remains. */
	public static function title( $id ) {
		$id    = (string) $id;
		$forms = self::stored_forms();
		if ( ! empty( $forms[ $id ]['form_title'] ) ) {
			return (string) $forms[ $id ]['form_title'];
		}
		return self::DEFAULT_FORM === $id ? __( 'Default', 'ew-contact-form' ) : $id;
	}

	public static function exists( $id ) {
		return in_array( (string) $id, self::form_ids(), true );
	}

	/**
	 * Free form ID derived from the name. IDs under which submissions are still stored
	 * are not reused (otherwise old submissions would be assigned to the new form).
	 *
	 * @param string   $title Form name.
	 * @param string[] $used  IDs from the database.
	 */
	public static function unique_id( $title, array $used = array() ) {
		$base = substr( sanitize_key( sanitize_title( remove_accents( (string) $title ) ) ), 0, 40 );
		if ( '' === $base ) {
			$base = 'form';
		}
		if ( ctype_digit( $base ) ) {
			$base = 'form-' . $base; // Purely numeric array keys would become integers.
		}
		$taken = array_merge( self::form_ids(), $used );
		$id    = $base;
		for ( $i = 2; in_array( $id, $taken, true ); $i++ ) {
			$id = $base . '-' . $i;
		}
		return $id;
	}

	/** All forms (raw settings), "default" always first. */
	public static function all_forms() {
		$out = array();
		foreach ( self::form_ids() as $id ) {
			$out[ $id ] = self::form( $id );
		}
		return $out;
	}

	/** Stores the complete form list (create, duplicate, delete). */
	public static function save_forms( array $forms ) {
		self::$replace = true;
		update_option( self::OPT_FORMS, $forms );
		self::$replace = false;
	}

	/**
	 * Settings of a form (completed with defaults).
	 *
	 * @param string $id Form ID.
	 * @return array|null Null if the form does not exist.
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
		// Forms up to 1.4.x have an extra field and a choice field: take them over as custom fields until the form is saved again.
		if ( ! array_key_exists( 'fields', $stored ) ) {
			$out['fields'] = self::legacy_fields( $stored );
		}
		foreach ( array( 'line_enabled', 'line_label', 'line_required', 'items_label', 'items_name', 'items_list', 'items_mode' ) as $old ) {
			unset( $out[ $old ] );
		}
		return $out;
	}

	/* ---------------------------------------------------------------
	 * Derived values of a form
	 * ------------------------------------------------------------- */

	/** @return string[] Choice entries, one per line. */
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

	/** Field types for custom fields. */
	public static function field_types() {
		return array(
			'text'     => __( 'Text input', 'ew-contact-form' ),
			'checkbox' => __( 'Checkboxes', 'ew-contact-form' ),
			'radio'    => __( 'Radio buttons', 'ew-contact-form' ),
			'select'   => __( 'Dropdown', 'ew-contact-form' ),
		);
	}

	/** Field widths as a percentage of the form width (12-column grid). */
	public static function field_widths() {
		return array(
			'100' => __( 'Full width', 'ew-contact-form' ),
			'75'  => '3/4',
			'66'  => '2/3',
			'50'  => '1/2',
			'33'  => '1/3',
			'25'  => '1/4',
		);
	}

	/** @return array[] Custom fields: key, label, type, required, width, options. */
	public static function fields( array $form ) {
		return isset( $form['fields'] ) && is_array( $form['fields'] ) ? $form['fields'] : array();
	}

	/** Technical field name (a-z, 0-9, underscore only) from name or label. */
	public static function field_key( $label, $name = '' ) {
		$key = '' !== (string) $name ? strtolower( (string) $name ) : sanitize_title( remove_accents( (string) $label ) );
		$key = substr( preg_replace( '/[^a-z0-9_]/', '', str_replace( '-', '_', $key ) ), 0, 40 );
		return '' !== $key ? $key : 'field';
	}

	/** Makes a field name unique within a form. */
	private static function unique_key( $key, array &$used ) {
		$base = substr( $key, 0, 36 );
		$out  = $key;
		for ( $i = 2; isset( $used[ $out ] ); $i++ ) {
			$out = $base . '_' . $i;
		}
		$used[ $out ] = true;
		return $out;
	}

	/** Extra field and choice field from version 1.4 and earlier, as custom fields. */
	private static function legacy_fields( array $s ) {
		$out  = array();
		$used = array();
		if ( ! empty( $s['line_enabled'] ) ) {
			$label = self::line( isset( $s['line_label'] ) ? $s['line_label'] : '', 80, __( 'Subject', 'ew-contact-form' ) );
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
			$label = self::line( isset( $s['items_label'] ) ? $s['items_label'] : '', 80, __( 'Your request', 'ew-contact-form' ) );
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

	/** @return string[] Active extensions. */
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

	/** @return string[] MIME types of the active formats. */
	public static function upload_mimes( array $form ) {
		$all  = self::formats();
		$out  = array();
		foreach ( self::upload_formats( $form ) as $ext ) {
			$out[] = $all[ $ext ]['mime'];
		}
		return $out;
	}

	/** Display like "JPG, PNG, PDF". */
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

	/** Server limit for one file (the smaller of upload_max_filesize and post_max_size), 0 = unknown. */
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

	/** Effective maximum size per file in bytes (setting, capped by the server). */
	public static function upload_max_bytes( array $form ) {
		$bytes  = max( 1, min( 50, (int) $form['upload_max_mb'] ) ) * 1048576;
		$server = self::server_limit();
		return ( $server > 0 && $server < $bytes ) ? $server : $bytes;
	}

	/* ---------------------------------------------------------------
	 * General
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
	 * Sanitising (register_setting)
	 * ------------------------------------------------------------- */

	/** Values come from options.php, where they have already been unslashed. */
	public static function sanitize_forms( $input ) {
		$out   = self::$replace ? array() : self::stored_forms();
		$input = is_array( $input ) ? $input : array();
		foreach ( $input as $id => $form ) {
			$id = sanitize_key( (string) $id );
			if ( '' === $id || ! is_array( $form ) ) {
				continue;
			}
			// A form deleted in another tab must not reappear through "Save".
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

	/** Thank-you URL: absolute http(s) URL, or a path on this site (stored as an absolute URL). */
	private static function redirect_url( $value ) {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$value = trim( $value );
		if ( '' === $value ) {
			return '';
		}
		if ( 0 === strpos( $value, '/' ) && 0 !== strpos( $value, '//' ) ) {
			$value = home_url( $value );
		}
		if ( ! preg_match( '#^https?://#i', $value ) ) {
			return '';
		}
		return (string) esc_url_raw( $value, array( 'http', 'https' ) );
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
			'thank_you_url'    => self::redirect_url( isset( $f['thank_you_url'] ) ? $f['thank_you_url'] : '' ),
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

	/** Custom fields from the admin form. Fields without a label or choice fields without options are dropped. */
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
