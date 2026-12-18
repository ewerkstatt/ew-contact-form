<?php
/**
 * Integration with the WordPress privacy tools (export, erasure, policy text suggestion).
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
				array( 'name' => __( 'Received (UTC)', 'ew-contact-form' ), 'value' => $row['created_at'] ),
				array( 'name' => __( 'Name', 'ew-contact-form' ), 'value' => $row['name'] ),
				array( 'name' => __( 'Email', 'ew-contact-form' ), 'value' => $row['email'] ),
				array( 'name' => __( 'Phone', 'ew-contact-form' ), 'value' => $row['phone'] ),
			);
			foreach ( EWCF_Storage::fields_of_row( $row ) as $fd ) {
				$data[] = array( 'name' => $fd['label'], 'value' => $fd['value'] );
			}
			$data[]  = array( 'name' => __( 'Message', 'ew-contact-form' ), 'value' => $row['message'] );
			$data[]  = array( 'name' => __( 'Number of files', 'ew-contact-form' ), 'value' => count( EWCF_Storage::decode_files( $row['files'] ) ) );
			$items[] = array(
				'group_id'    => 'ewcf-submissions',
				'group_label' => __( 'Contact form submissions', 'ew-contact-form' ),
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
		$days = EWCF_Settings::retention_days();
		$text = '<p>' . sprintf(
			/* translators: %d: number of days */
			_n(
				'Via the contact form we collect your name, email address, optionally a phone number, the message, possibly a selection from predefined options and, if upload is enabled, optionally uploaded files. The data is used solely to process the request. It is stored in the admin area of the website and deleted automatically after %d day. The IP address is not stored; to prevent abuse it is only used as an irreversible hash for one hour at most. Uploaded images are re-encoded, which removes metadata such as location data. PDF files are stored unchanged.',
				'Via the contact form we collect your name, email address, optionally a phone number, the message, possibly a selection from predefined options and, if upload is enabled, optionally uploaded files. The data is used solely to process the request. It is stored in the admin area of the website and deleted automatically after %d days. The IP address is not stored; to prevent abuse it is only used as an irreversible hash for one hour at most. Uploaded images are re-encoded, which removes metadata such as location data. PDF files are stored unchanged.',
				$days,
				'ew-contact-form'
			),
			$days
		) . '</p>';
		if ( '' !== (string) get_option( EWCF_Settings::OPT_TS_SITE, '' ) && '' !== (string) get_option( EWCF_Settings::OPT_TS_SECRET, '' ) ) {
			$text .= '<p>' . __( 'To protect against automated abuse, the form uses Cloudflare Turnstile. When the form is loaded and submitted, technical data (including IP address and browser information) is transmitted to Cloudflare.', 'ew-contact-form' ) . '</p>';
		}
		wp_add_privacy_policy_content( 'EW Contact Form', wp_kses_post( wpautop( $text, false ) ) );
	}
}
