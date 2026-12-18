<?php
/**
 * Database, file storage and automatic deletion after the retention period.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class EWCF_Storage {

	const DB_VERSION = '4';
	const THUMB_EDGE = 480;  // Vorschau im Raster.
	const VIEW_EDGE  = 1600; // Display size in the lightbox (saves mobile data).
	const CRON_HOOK  = 'ewcf_daily_cleanup';
	const DIR_NAME   = 'ew-contact-form';

	public static function init() {
		add_action( self::CRON_HOOK, array( __CLASS__, 'cleanup' ) );
		add_action( 'init', array( __CLASS__, 'maybe_upgrade' ) );
		// Selbstheilung, falls der Cron-Eintrag verloren ging.
		add_action(
			'init',
			static function () {
				if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
					wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
				}
			}
		);
	}

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'ewcf_submissions';
	}

	public static function activate() {
		self::create_table();
		self::ensure_upload_dir();
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	public static function maybe_upgrade() {
		if ( get_option( 'ewcf_db_version' ) !== self::DB_VERSION ) {
			self::create_table();
		}
	}

	private static function create_table() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		$table   = self::table();
		$sql     = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			created_at datetime NOT NULL,
			form_id varchar(64) NOT NULL DEFAULT 'default',
			name varchar(120) NOT NULL,
			email varchar(190) NOT NULL,
			phone varchar(50) NOT NULL DEFAULT '',
			line_label varchar(80) NOT NULL DEFAULT '',
			line_value varchar(190) NOT NULL DEFAULT '',
			items varchar(1000) NOT NULL DEFAULT '',
			items_label varchar(80) NOT NULL DEFAULT '',
			items_field varchar(40) NOT NULL DEFAULT '',
			message text NOT NULL,
			files text NOT NULL,
			extra text NOT NULL,
			view_token varchar(64) NOT NULL DEFAULT '',
			is_read tinyint(1) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY created_at (created_at),
			KEY email (email),
			KEY form_id (form_id),
			KEY view_token (view_token)
		) {$charset};";
		dbDelta( $sql );
		update_option( 'ewcf_db_version', self::DB_VERSION, false );
	}

	/* ---------------------------------------------------------------
	 * Dateiverzeichnis
	 * ------------------------------------------------------------- */

	public static function upload_dir() {
		$u = wp_upload_dir( null, false );
		return trailingslashit( $u['basedir'] ) . self::DIR_NAME;
	}

	public static function ensure_upload_dir() {
		$dir = self::upload_dir();
		if ( ! wp_mkdir_p( $dir ) ) {
			return false;
		}
		// Apache: Zugriff sperren. Nginx ignoriert .htaccess, siehe README.
		$htaccess = $dir . '/.htaccess';
		if ( ! file_exists( $htaccess ) ) {
			file_put_contents(
				$htaccess,
				"# Direct access blocked. Files are only delivered through the WordPress admin area.\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n"
			);
		}
		$index = $dir . '/index.php';
		if ( ! file_exists( $index ) ) {
			file_put_contents( $index, "<?php\n// Silence is golden.\n" );
		}
		return $dir;
	}

	/** Only our own, randomly generated file names are valid. */
	public static function valid_filename( $name ) {
		return is_string( $name ) && 1 === preg_match( '/^[a-f0-9]{32}\.(jpg|png|webp|gif|pdf)$/', $name );
	}

	public static function file_path( $name ) {
		return self::valid_filename( $name ) ? self::upload_dir() . '/' . $name : '';
	}

	public static function delete_files( array $names ) {
		foreach ( $names as $name ) {
			$paths = array( self::file_path( $name ), self::variant_path( $name, 't' ), self::variant_path( $name, 'v' ) );
			foreach ( $paths as $path ) {
				if ( $path && is_file( $path ) ) {
					wp_delete_file( $path );
				}
			}
		}
	}

	/** Path of a resized variant ('t' = preview, 'v' = display). Images only. */
	public static function variant_path( $name, $suffix ) {
		if ( ! self::valid_filename( $name ) || 'pdf' === pathinfo( $name, PATHINFO_EXTENSION ) || ! in_array( $suffix, array( 't', 'v' ), true ) ) {
			return '';
		}
		return self::upload_dir() . '/' . pathinfo( $name, PATHINFO_FILENAME ) . '-' . $suffix . '.jpg';
	}

	/**
	 * Liefert die verkleinerte Variante eines Bildes und erzeugt sie beim ersten Abruf.
	 * If the original is not larger than the target size, the original is used.
	 *
	 * @return array|null array( 'path' => string ) oder null.
	 */
	public static function ensure_variant( $name, $suffix ) {
		$src = self::file_path( $name );
		$dst = self::variant_path( $name, $suffix );
		if ( ! $src || ! $dst || ! is_file( $src ) ) {
			return null;
		}
		if ( is_file( $dst ) ) {
			return array( 'path' => $dst );
		}
		$edge   = 't' === $suffix ? self::THUMB_EDGE : self::VIEW_EDGE;
		$editor = wp_get_image_editor( $src );
		if ( is_wp_error( $editor ) ) {
			return null;
		}
		$size = $editor->get_size();
		if ( 'v' === $suffix && max( $size['width'], $size['height'] ) <= $edge ) {
			return array( 'path' => $src ); // Original ist bereits klein genug.
		}
		$editor->resize( $edge, $edge, false );
		$editor->set_quality( 't' === $suffix ? 75 : 82 );
		$saved = $editor->save( $dst, 'image/jpeg' );
		if ( is_wp_error( $saved ) || ! is_file( $dst ) ) {
			return null;
		}
		chmod( $dst, 0640 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
		return array( 'path' => $dst );
	}

	/* ---------------------------------------------------------------
	 * Records
	 * ------------------------------------------------------------- */

	/** Random 256-bit token (64 hex characters) for the public view link. */
	public static function new_token() {
		return bin2hex( random_bytes( 32 ) );
	}

	public static function valid_token( $token ) {
		return is_string( $token ) && 1 === preg_match( '/^[a-f0-9]{64}$/', $token );
	}

	public static function get_by_token( $token ) {
		global $wpdb;
		if ( ! self::valid_token( $token ) ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE view_token = %s', $token ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return $row ? $row : null;
	}

	/** Token of a submission; for older submissions without a token it is created on demand. */
	public static function ensure_token( array $row ) {
		global $wpdb;
		if ( self::valid_token( $row['view_token'] ) ) {
			return $row['view_token'];
		}
		$token = self::new_token();
		$wpdb->update( self::table(), array( 'view_token' => $token ), array( 'id' => (int) $row['id'] ), array( '%s' ), array( '%d' ) );
		return $token;
	}

	/**
	 * @return int|false Insert-ID.
	 */
	public static function insert( array $data ) {
		global $wpdb;
		$ok = $wpdb->insert(
			self::table(),
			array(
				'created_at'  => gmdate( 'Y-m-d H:i:s' ),
				'form_id'     => $data['form_id'],
				'name'        => $data['name'],
				'email'       => $data['email'],
				'phone'       => $data['phone'],
				'message'     => $data['message'],
				'files'       => wp_json_encode( array_values( $data['files'] ) ),
				'view_token'  => $data['view_token'],
				'extra'       => $data['extra'],
				'is_read'     => 0,
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d' )
		);
		return $ok ? (int) $wpdb->insert_id : false;
	}

	public static function get( $id ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', (int) $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return $row ? $row : null;
	}

	/** @return array<string,int> Anzahl Anfragen je Formular-ID. */
	public static function counts_by_form() {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_results( 'SELECT form_id, COUNT(*) AS n FROM ' . self::table() . ' GROUP BY form_id', ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$out[ $row['form_id'] ] = (int) $row['n'];
		}
		return $out;
	}

	/**
	 * Details of a submission from custom fields; for older submissions from the extra and choice field.
	 *
	 * @return array[] label, type ('text', 'checkbox', 'radio', 'select'), value.
	 */
	public static function fields_of_row( array $row ) {
		$out = array();
		if ( ! empty( $row['line_label'] ) ) {
			$out[] = array( 'label' => (string) $row['line_label'], 'type' => 'text', 'value' => (string) $row['line_value'] );
		}
		if ( ! empty( $row['items_label'] ) ) {
			$out[] = array( 'label' => (string) $row['items_label'], 'type' => 'checkbox', 'value' => (string) $row['items'] );
		}
		$extra = isset( $row['extra'] ) ? json_decode( (string) $row['extra'], true ) : null;
		if ( is_array( $extra ) ) {
			foreach ( $extra as $e ) {
				if ( is_array( $e ) && isset( $e['label'], $e['type'], $e['value'] ) && is_string( $e['label'] ) && is_string( $e['value'] ) ) {
					$out[] = array( 'label' => $e['label'], 'type' => (string) $e['type'], 'value' => $e['value'] );
				}
			}
		}
		return $out;
	}

	/** Values of all choice fields (checkbox, radio, dropdown) for the submission list. */
	public static function choice_summary( array $row ) {
		$vals = array();
		foreach ( self::fields_of_row( $row ) as $f ) {
			if ( 'text' !== $f['type'] && '' !== $f['value'] ) {
				$vals[] = $f['value'];
			}
		}
		return implode( '; ', $vals );
	}

	public static function decode_files( $json ) {
		$list = json_decode( (string) $json, true );
		if ( ! is_array( $list ) ) {
			return array();
		}
		return array_values( array_filter( $list, array( __CLASS__, 'valid_filename' ) ) );
	}

	public static function delete( $id ) {
		global $wpdb;
		$row = self::get( $id );
		if ( ! $row ) {
			return false;
		}
		self::delete_files( self::decode_files( $row['files'] ) );
		return false !== $wpdb->delete( self::table(), array( 'id' => (int) $id ), array( '%d' ) );
	}

	/** Deletion time (timestamp) for a record. */
	public static function expires_at( $created_at ) {
		return strtotime( $created_at . ' UTC' ) + EWCF_Settings::retention_days() * DAY_IN_SECONDS;
	}

	/** Cron: delete everything older than the retention period. */
	public static function cleanup() {
		global $wpdb;
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - EWCF_Settings::retention_days() * DAY_IN_SECONDS );
		$table  = self::table();
		do {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, files FROM {$table} WHERE created_at < %s ORDER BY id ASC LIMIT 200", $cutoff ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			foreach ( $rows as $row ) {
				self::delete_files( self::decode_files( $row['files'] ) );
				$wpdb->delete( $table, array( 'id' => (int) $row['id'] ), array( '%d' ) );
			}
		} while ( count( $rows ) === 200 );

		// Verwaiste Dateien (z. B. nach abgebrochenem Speichern) nach 2 Tagen entfernen.
		self::purge_orphans();

		// Expired token markers and rate-limit counters.
		EWCF_Submit::purge_markers();
	}

	private static function purge_orphans() {
		global $wpdb;
		$dir = self::upload_dir();
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$known = array();
		foreach ( (array) $wpdb->get_col( 'SELECT files FROM ' . self::table() ) as $json ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			foreach ( self::decode_files( $json ) as $f ) {
				$known[ pathinfo( $f, PATHINFO_FILENAME ) ] = true;
			}
		}
		foreach ( (array) glob( $dir . '/*' ) as $path ) {
			$base = basename( $path );
			// Originale und deren Vorschau-Varianten (-t / -v).
			if ( 1 === preg_match( '/^([a-f0-9]{32})(?:-[tv])?\.(?:jpg|png|webp|gif|pdf)$/', $base, $m ) && ! isset( $known[ $m[1] ] ) && filemtime( $path ) < time() - 2 * DAY_IN_SECONDS ) {
				wp_delete_file( $path );
			}
		}
	}
}
