<?php
/** Stable identity for historical participant assignments. */
namespace FeuerEinsatz\People;

use FeuerEinsatz\Infrastructure\Schema;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Assignment_Identity {
	/** @return string|WP_Error */
	public function ensure( int $assignment_id ) {
		global $wpdb;
		if ( $assignment_id < 1 ) {
			return new WP_Error( 'feuer_einsatz_assignment_identity_invalid', __( 'Die dauerhafte Zuordnungs-ID benötigt eine gültige historische Zuordnung.', 'feuer-einsatz' ) );
		}
		$table = Schema::table_names()['assignments'];
		$existing = $wpdb->get_var( $wpdb->prepare( "SELECT uuid FROM {$table} WHERE id = %d LIMIT 1", $assignment_id ) );
		if ( '' !== $wpdb->last_error ) {
			return new WP_Error( 'feuer_einsatz_assignment_identity_read_failed', __( 'Die dauerhafte Zuordnungs-ID konnte wegen eines Datenbankfehlers nicht gelesen werden. Prüfen Sie die Plugin-Datenbank und das Serverprotokoll.', 'feuer-einsatz' ) );
		}
		if ( is_string( $existing ) && self::valid_uuid( $existing ) ) {
			return $existing;
		}
		if ( is_string( $existing ) && '' !== $existing ) {
			return new WP_Error( 'feuer_einsatz_assignment_identity_corrupt', __( 'Eine historische Teilnehmerzuordnung hat bereits eine ungültige dauerhafte ID. Sie wurde nicht überschrieben; prüfen Sie die Plugin-Tabelle vor einem Export.', 'feuer-einsatz' ) );
		}
		$uuid = wp_generate_uuid4();
		$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET uuid = %s WHERE id = %d AND (uuid IS NULL OR uuid = '')", $uuid, $assignment_id ) );
		if ( false === $updated ) {
			return new WP_Error( 'feuer_einsatz_assignment_identity_write_failed', __( 'Die dauerhafte Zuordnungs-ID konnte nicht gespeichert werden. Prüfen Sie die eindeutigen Datenbank-Indizes und das Serverprotokoll.', 'feuer-einsatz' ) );
		}
		$stored = $wpdb->get_var( $wpdb->prepare( "SELECT uuid FROM {$table} WHERE id = %d LIMIT 1", $assignment_id ) );
		if ( '' !== $wpdb->last_error || ! is_string( $stored ) || ! self::valid_uuid( $stored ) ) {
			return new WP_Error( 'feuer_einsatz_assignment_identity_verify_failed', __( 'Die gespeicherte dauerhafte Zuordnungs-ID konnte nicht bestätigt werden. Prüfen Sie die Plugin-Datenbank vor einem Export.', 'feuer-einsatz' ) );
		}
		return $stored;
	}

	private static function valid_uuid( string $uuid ): bool {
		return 1 === preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/iD', $uuid );
	}
}
