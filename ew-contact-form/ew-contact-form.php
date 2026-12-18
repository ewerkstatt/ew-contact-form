<?php
/**
 * Plugin Name:       EW Contact Form
 * Description:       Contact form with multiple forms, custom fields and optional file upload. Stores submissions in the admin area and deletes them automatically after a configurable period. Shortcode: [ew_contact_form]
 * Plugin URI:        https://www.ewerkstatt.com/documentations/ew-contact-form/
 * Version:           1.8.0
 * Requires at least: 6.3
 * Requires PHP:      7.4
 * Author:            E-Werkstatt e.U.
 * Author URI:        https://www.ewerkstatt.com
 * License:           GPL-2.0-or-later
 * Text Domain:       ew-contact-form
 * Domain Path:       /languages
 * Update URI:        https://repository.ewerkstatt.com/?action=get_metadata&slug=ew-contact-form
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'EWCF_VERSION', '1.8.0' );
define( 'EWCF_FILE', __FILE__ );
define( 'EWCF_DIR', plugin_dir_path( __FILE__ ) );
define( 'EWCF_URL', plugin_dir_url( __FILE__ ) );

// Optional in wp-config.php: EWCF_RETENTION_DAYS overrides the "Retention" setting.

require_once EWCF_DIR . 'includes/class-ewcf-settings.php';
require_once EWCF_DIR . 'includes/class-ewcf-storage.php';
require_once EWCF_DIR . 'includes/class-ewcf-submit.php';
require_once EWCF_DIR . 'includes/class-ewcf-form.php';
require_once EWCF_DIR . 'includes/class-ewcf-view.php';
require_once EWCF_DIR . 'includes/class-ewcf-admin.php';
require_once EWCF_DIR . 'includes/class-ewcf-admin-forms.php';
require_once EWCF_DIR . 'includes/class-ewcf-privacy.php';
require_once EWCF_DIR . 'includes/class-ewcf-updater.php';

register_activation_hook( __FILE__, array( 'EWCF_Storage', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'EWCF_Storage', 'deactivate' ) );

/**
 * Load the plugin translation. English is the source language. The German (formal) translation
 * is used for every German locale (de_DE, de_DE_formal, de_AT, de_CH, ...) unless a more specific file exists.
 */
function ewcf_load_textdomain() {
	$locale = determine_locale();
	$dir    = EWCF_DIR . 'languages/';
	$file   = $dir . 'ew-contact-form-' . $locale . '.mo';
	if ( ! is_readable( $file ) && 0 === strpos( $locale, 'de_' ) ) {
		$file = $dir . 'ew-contact-form-de_DE_formal.mo';
	}
	if ( is_readable( $file ) ) {
		load_textdomain( 'ew-contact-form', $file );
	}
}
add_action( 'init', 'ewcf_load_textdomain', 0 );

add_action(
	'plugins_loaded',
	static function () {
		EWCF_Storage::init();
		EWCF_Submit::init();
		EWCF_Form::init();
		EWCF_View::init(); // Public view page via token link
		EWCF_Privacy::init();
		EWCF_Updater::init(); // Updates via repository.ewerkstatt.com
		if ( is_admin() ) {
			EWCF_Admin::init();
			EWCF_Admin_Forms::init();
		}
	}
);
