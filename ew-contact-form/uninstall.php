<?php
/**
 * Deinstallation: entfernt Tabelle, Dateien und Einstellungen.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

$u   = wp_upload_dir( null, false );
$dir = trailingslashit( $u['basedir'] ) . 'ew-contact-form';
if ( is_dir( $dir ) ) {
	foreach ( (array) glob( $dir . '/{,.}*', GLOB_BRACE ) as $path ) {
		if ( is_file( $path ) ) {
			wp_delete_file( $path );
		}
	}
	@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
}

$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'ewcf_submissions' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared

foreach ( array( 'ewcf_db_version', 'ewcf_forms', 'ewcf_privacy_url', 'ewcf_retention_days', 'ewcf_turnstile_site', 'ewcf_turnstile_secret' ) as $opt ) {
	delete_option( $opt );
}
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'ewcf\\_tu\\_%' OR option_name LIKE 'ewcf\\_rl\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared
wp_clear_scheduled_hook( 'ewcf_daily_cleanup' );
