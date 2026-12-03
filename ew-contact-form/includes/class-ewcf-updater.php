<?php
/**
 * Self-update via the E-Werkstatt repository server.
 *
 * Uses YahnisElsts' plugin-update-checker (bundled in ./plugin-update-checker/) in
 * self-hosted mode. The metadata endpoint is a wp-update-server instance at
 * https://repository.ewerkstatt.com that answers ?action=get_metadata&slug=<slug>
 * and serves packages/<slug>.zip.
 *
 * GitHub only hosts the source. The release ZIP is pushed to the repository server
 * by a deploy workflow when main changes.
 *
 * If the library is missing (e.g. a hand-built ZIP without it), the plugin stays fully
 * functional, it just does not offer updates.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class EWCF_Updater {

	/** Must match packages/<slug>.zip on the repository server and the plugin folder name. */
	const SLUG = 'ew-contact-form';

	const METADATA_URL = 'https://repository.ewerkstatt.com/?action=get_metadata&slug=' . self::SLUG;

	/** Seconds the metadata request may take (PUC default is 3 outside cron). */
	const REQUEST_TIMEOUT = 10;

	public static function init() {
		$lib = EWCF_DIR . 'plugin-update-checker/plugin-update-checker.php';
		if ( ! file_exists( $lib ) ) {
			return;
		}
		require_once $lib;

		$factory = 'YahnisElsts\\PluginUpdateChecker\\v5\\PucFactory';
		if ( ! class_exists( $factory ) ) {
			return;
		}

		$checker = $factory::buildUpdateChecker( self::METADATA_URL, EWCF_FILE, self::SLUG );
		$checker->addFilter( 'request_info_options', array( __CLASS__, 'request_options' ), 10, 1 );
	}

	/**
	 * @param mixed $options wp_remote_get() options.
	 * @return mixed
	 */
	public static function request_options( $options ) {
		if ( is_array( $options ) ) {
			$options['timeout'] = self::REQUEST_TIMEOUT;
		}
		return $options;
	}
}
