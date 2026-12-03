<?php
/**
 * Datenbank, Dateispeicher und automatische Löschung nach Ablauf der Aufbewahrungsfrist.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class EWCF_Storage {

	const DB_VERSION = '2';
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
			is_read tinyint(1) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY created_at (created_at),
			KEY email (email),
			KEY form_id (form_id)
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
				"# Direktzugriff gesperrt. Dateien werden nur ueber das WordPress-Backend ausgeliefert.\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n"
			);
		}
		$index = $dir . '/index.php';
		if ( ! file_exists( $index ) ) {
			file_put_contents( $index, "<?php\n// Silence is golden.\n" );
		}
		return $dir;
	}

	/** Nur eigene, zufällig erzeugte Dateinamen sind zulässig. */
	public static function valid_filename( $name ) {
		return is_string( $name ) && 1 === preg_match( '/^[a-f0-9]{32}\.(jpg|png|webp|gif|pdf)$/', $name );
	}

	public static function file_path( $name ) {
		return self::valid_filename( $name ) ? self::upload_dir() . '/' . $name : '';
	}

	public static function delete_files( array $names ) {
		foreach ( $names as $name ) {
			$path = self::file_path( $name );
			if ( $path && is_file( $path ) ) {
				wp_delete_file( $path );
			}
		}
	}

	/* ---------------------------------------------------------------
	 * Datensätze
	 * ------------------------------------------------------------- */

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
				'line_label'  => $data['line_label'],
				'line_value'  => $data['line_value'],
				'items'       => $data['items'],
				'items_label' => $data['items_label'],
				'items_field' => $data['items_field'],
				'message'     => $data['message'],
				'files'       => wp_json_encode( array_values( $data['files'] ) ),
				'is_read'     => 0,
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d' )
		);
		return $ok ? (int) $wpdb->insert_id : false;
	}

	public static function get( $id ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', (int) $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return $row ? $row : null;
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

	/** Löschtermin (Timestamp) für einen Datensatz. */
	public static function expires_at( $created_at ) {
		return strtotime( $created_at . ' UTC' ) + EWCF_Settings::retention_days() * DAY_IN_SECONDS;
	}

	/** Cron: alles löschen, was älter als die Aufbewahrungsfrist ist. */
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
				$known[ $f ] = true;
			}
		}
		foreach ( (array) glob( $dir . '/*' ) as $path ) {
			$base = basename( $path );
			if ( self::valid_filename( $base ) && ! isset( $known[ $base ] ) && filemtime( $path ) < time() - 2 * DAY_IN_SECONDS ) {
				wp_delete_file( $path );
			}
		}
	}
}
