<?php
/**
 * Stable report identity independent of the WordPress post ID.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Reports;

use FeuerEinsatz\Infrastructure\Schema;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Report_Identity {
	/**
	 * Creates a UUID once; later edits keep the same identity.
	 *
	 * @return string|WP_Error
	 */
	public function ensure( int $post_id ) {
		global $wpdb;
		$post = $post_id > 0 ? get_post( $post_id ) : null;
		if ( ! $post || Report_Type::NAME !== $post->post_type ) {
			return new WP_Error( 'feuer_einsatz_report_identity_post_missing', __( 'Die dauerhafte Einsatz-ID kann keinem gültigen Bericht zugeordnet werden.', 'feuer-einsatz' ) );
		}
		$table = Schema::table_names()['reports'];
		$existing = $wpdb->get_var( $wpdb->prepare( "SELECT uuid FROM {$table} WHERE post_id = %d LIMIT 1", $post_id ) );
		if ( '' !== $wpdb->last_error ) {
			return new WP_Error( 'feuer_einsatz_report_identity_read_failed', __( 'Die dauerhafte Einsatz-ID konnte wegen eines Datenbankfehlers nicht gelesen werden. Prüfen Sie die Datenbankverbindung und das Serverprotokoll.', 'feuer-einsatz' ) );
		}
		if ( is_string( $existing ) && self::valid_uuid( $existing ) ) {
			return $existing;
		}
		if ( is_string( $existing ) && '' !== $existing ) {
			return new WP_Error( 'feuer_einsatz_report_identity_corrupt', __( 'Der Einsatz hat bereits eine ungültige dauerhafte ID. Sie wurde nicht überschrieben; prüfen Sie die Plugin-Tabelle vor einem Export.', 'feuer-einsatz' ) );
		}
		$uuid = wp_generate_uuid4();
		$inserted = $wpdb->insert( $table, array( 'post_id' => $post_id, 'uuid' => $uuid, 'origin' => 'local', 'origin_id' => '', 'created_at' => current_time( 'mysql', true ) ) );
		if ( false === $inserted ) {
			// A concurrent request may have created the identity meanwhile.
			$after = $wpdb->get_var( $wpdb->prepare( "SELECT uuid FROM {$table} WHERE post_id = %d LIMIT 1", $post_id ) );
			if ( '' === $wpdb->last_error && is_string( $after ) && self::valid_uuid( $after ) ) {
				return $after;
			}
			return new WP_Error( 'feuer_einsatz_report_identity_write_failed', __( 'Die dauerhafte Einsatz-ID konnte nicht gespeichert werden. Prüfen Sie die eindeutigen Datenbank-Indizes und das Serverprotokoll; ein Export darf diesen Bericht noch nicht übernehmen.', 'feuer-einsatz' ) );
		}
		$stored = $wpdb->get_var( $wpdb->prepare( "SELECT uuid FROM {$table} WHERE post_id = %d LIMIT 1", $post_id ) );
		return $uuid === $stored ? $uuid : new WP_Error( 'feuer_einsatz_report_identity_verify_failed', __( 'Die gespeicherte dauerhafte Einsatz-ID konnte nicht bestätigt werden. Prüfen Sie die Datenbank, bevor Sie den Bericht exportieren.', 'feuer-einsatz' ) );
	}

	private static function valid_uuid( string $uuid ): bool {
		return 1 === preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/iD', $uuid );
	}
}
