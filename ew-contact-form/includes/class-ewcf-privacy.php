<?php
/**
 * Einbindung in die WordPress-Werkzeuge für Datenschutz (Export, Löschung, Textvorschlag).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class EWCF_Privacy {

	public static function init() {
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
		add_action( 'admin_init', array( __CLASS__, 'policy_text' ) );
	}

	public static function register_exporter( $exporters ) {
		$exporters['ew-contact-form'] = array(
			'exporter_friendly_name' => 'EW Contact Form',
			'callback'               => array( __CLASS__, 'export' ),
		);
		return $exporters;
	}

	public static function register_eraser( $erasers ) {
		$erasers['ew-contact-form'] = array(
			'eraser_friendly_name' => 'EW Contact Form',
			'callback'             => array( __CLASS__, 'erase' ),
		);
		return $erasers;
	}

	private static function ids_for_email( $email ) {
		global $wpdb;
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . EWCF_Storage::table() . ' WHERE email = %s', $email ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	public static function export( $email ) {
		$items = array();
		foreach ( self::ids_for_email( $email ) as $id ) {
			$row = EWCF_Storage::get( $id );
			if ( ! $row ) {
				continue;
			}
			$data = array(
				array( 'name' => 'Eingang (UTC)', 'value' => $row['created_at'] ),
				array( 'name' => 'Name', 'value' => $row['name'] ),
				array( 'name' => 'E-Mail', 'value' => $row['email'] ),
				array( 'name' => 'Telefon', 'value' => $row['phone'] ),
			);
			if ( '' !== $row['line_label'] ) {
				$data[] = array( 'name' => $row['line_label'], 'value' => $row['line_value'] );
			}
			if ( '' !== $row['items_label'] ) {
				$data[] = array( 'name' => $row['items_label'], 'value' => $row['items'] );
			}
			$data[]  = array( 'name' => 'Nachricht', 'value' => $row['message'] );
			$data[]  = array( 'name' => 'Anzahl Dateien', 'value' => count( EWCF_Storage::decode_files( $row['files'] ) ) );
			$items[] = array(
				'group_id'    => 'ewcf-submissions',
				'group_label' => 'Anfragen über das Kontaktformular',
				'item_id'     => 'ewcf-' . $id,
				'data'        => $data,
			);
		}
		return array( 'data' => $items, 'done' => true );
	}

	public static function erase( $email ) {
		$removed = false;
		foreach ( self::ids_for_email( $email ) as $id ) {
			if ( EWCF_Storage::delete( $id ) ) {
				$removed = true;
			}
		}
		return array(
			'items_removed'  => $removed,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
	}

	public static function policy_text() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$text = sprintf(
			'<p>Über das Kontaktformular erheben wir Name, E-Mail-Adresse, optional Telefonnummer, die Nachricht, gegebenenfalls eine Auswahl aus vorgegebenen Möglichkeiten und, sofern der Upload aktiviert ist, optional hochgeladene Dateien. Die Daten dienen ausschließlich der Bearbeitung der Anfrage. Sie werden im Backend der Website gespeichert und nach %d Tagen automatisch gelöscht. Die IP-Adresse wird nicht gespeichert; zur Missbrauchsabwehr wird sie nur als nicht umkehrbarer Hash für höchstens eine Stunde verwendet. Hochgeladene Bilder werden neu kodiert, dabei werden Metadaten wie Standortangaben entfernt. PDF-Dateien werden unverändert gespeichert.</p>',
			EWCF_Settings::retention_days()
		);
		if ( '' !== (string) get_option( EWCF_Settings::OPT_TS_SITE, '' ) && '' !== (string) get_option( EWCF_Settings::OPT_TS_SECRET, '' ) ) {
			$text .= '<p>Zum Schutz vor automatisiertem Missbrauch nutzt das Formular Cloudflare Turnstile. Dabei werden beim Laden und Absenden technische Daten (u. a. IP-Adresse, Browserinformationen) an Cloudflare übermittelt.</p>';
		}
		wp_add_privacy_policy_content( 'EW Contact Form', wp_kses_post( wpautop( $text, false ) ) );
	}
}
