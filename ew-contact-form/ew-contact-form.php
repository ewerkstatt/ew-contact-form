<?php
/**
 * Plugin Name:       EW Contact Form
 * Description:       Kontaktformular mit mehreren Formularen, eigenen Feldern und optionalem Datei-Upload. Speichert Anfragen im Backend und löscht sie nach einer einstellbaren Frist automatisch. Shortcode: [ew_contact_form]
 * Version:           1.6.0
 * Requires at least: 6.3
 * Requires PHP:      7.4
 * Author:            E-Werkstatt e.U.
 * Author URI:        https://www.ewerkstatt.com
 * License:           GPL-2.0-or-later
 * Text Domain:       ew-contact-form
 * Update URI:        https://repository.ewerkstatt.com/?action=get_metadata&slug=ew-contact-form
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'EWCF_VERSION', '1.6.0' );
define( 'EWCF_FILE', __FILE__ );
define( 'EWCF_DIR', plugin_dir_path( __FILE__ ) );
define( 'EWCF_URL', plugin_dir_url( __FILE__ ) );

// Optional in wp-config.php: EWCF_RETENTION_DAYS überschreibt die Einstellung "Aufbewahrung".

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

add_action(
	'plugins_loaded',
	static function () {
		EWCF_Storage::init();
		EWCF_Submit::init();
		EWCF_Form::init();
		EWCF_View::init(); // Öffentliche Ansichtsseite per Token-Link
		EWCF_Privacy::init();
		EWCF_Updater::init(); // Updates via repository.ewerkstatt.com
		if ( is_admin() ) {
			EWCF_Admin::init();
			EWCF_Admin_Forms::init();
		}
	}
);
