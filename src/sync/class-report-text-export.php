<?php
/** Builds one private, readable report document without uploading or writing it. */
namespace FeuerEinsatz\Sync;

use FeuerEinsatz\Archives\Archive_Export_Source;
use FeuerEinsatz\Infrastructure\Schema;
use FeuerEinsatz\Reports\Category_Taxonomy;
use FeuerEinsatz\Reports\Report_Number;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Report_Text_Export {
	/**
	 * This document is not a consistent backup or a complete restore package.
	 * @return array{filename:string,content:string,report_uuid:string}|WP_Error
	 */
	public function prepare( int $report_id ) {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) ) return self::error( 'forbidden', 'Sie dürfen keine privaten Einsatzdaten für die Synchronisierung vorbereiten.' );
		$number = ( new Report_Number() )->get( $report_id );
		if ( is_wp_error( $number ) ) return $number;
		if ( ! is_string( $number ) || 1 !== preg_match( '/^[1-9][0-9]{0,19}$/D', $number ) ) return self::error( 'number_missing', 'Für die Textdatei fehlt eine dauerhafte Einsatznummer. Speichern Sie den Bericht erneut, bevor Sie ihn synchronisieren.' );
		$records = ( new Archive_Export_Source() )->batch( 'reports', $report_id - 1, 1 );
		if ( is_wp_error( $records ) ) return $records;
		if ( count( $records ) !== 1 || $records[0]['source_id'] !== $report_id ) return self::error( 'report_missing', 'Der Einsatz wurde nicht gefunden oder ist ein automatischer Entwurf. Es wurde keine Datei erstellt.' );
		$record = $records[0]; $data = $record['data'];
		$place = $data['private_place'] ?? null;
		$date = is_array( $place ) ? ( $place['event_date'] ?? null ) : null;
		if ( ! is_string( $date ) || 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $parts ) || ! checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] ) ) return self::error( 'date_missing', 'Für den Dateinamen fehlt ein gültiges Einsatzdatum. Ergänzen Sie das Datum im Einsatzbericht.' );
		$terms = wp_get_object_terms( $report_id, Category_Taxonomy::NAME );
		if ( is_wp_error( $terms ) ) return $terms;
		if ( ! is_array( $terms ) ) return self::error( 'categories_read', 'Die Kategorien des Einsatzes konnten nicht vollständig gelesen werden.' );
		$categories = array();
		foreach ( $terms as $term ) {
			if ( ! $term instanceof \WP_Term ) return self::error( 'category_invalid', 'Eine Einsatzkategorie ist ungültig. Die Textdatei wurde nicht erstellt.' );
			$categories[] = array( 'source_id' => (int) $term->term_id, 'name' => (string) $term->name, 'slug' => (string) $term->slug );
		}
		$tables = Schema::table_names(); $organizations = array();
		foreach ( $data['organization_uuids'] as $uuid ) {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$tables['organizations']} WHERE uuid = %s", $uuid ), ARRAY_A );
			if ( '' !== $wpdb->last_error || ! is_array( $row ) ) return self::error( 'organization_read', 'Eine beteiligte Organisation konnte nicht vollständig gelesen werden. Die Textdatei wurde nicht erstellt.' );
			$organizations[] = $row;
		}
		$assignments = $wpdb->get_results( $wpdb->prepare( "SELECT a.*, p.uuid AS person_uuid FROM {$tables['assignments']} a LEFT JOIN {$tables['people']} p ON p.id = a.person_id WHERE a.report_id = %d ORDER BY a.id ASC", $report_id ), ARRAY_A );
		if ( '' !== $wpdb->last_error || ! is_array( $assignments ) ) return self::error( 'assignments_read', 'Die historischen Teilnehmerzuordnungen konnten nicht vollständig gelesen werden. Die Textdatei wurde nicht erstellt.' );
		$participants = array();
		foreach ( $assignments as $assignment ) {
			if ( ! is_string( $assignment['person_uuid'] ?? null ) || '' === $assignment['person_uuid'] ) return self::error( 'participant_missing', 'Eine historische Teilnehmerzuordnung verweist auf einen fehlenden Teilnehmer. Die Textdatei wurde nicht erstellt.' );
			$person = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$tables['people']} WHERE uuid = %s", $assignment['person_uuid'] ), ARRAY_A );
			if ( '' !== $wpdb->last_error || ! is_array( $person ) ) return self::error( 'participant_read', 'Ein Teilnehmerprofil konnte nicht vollständig gelesen werden. Die Textdatei wurde nicht erstellt.' );
			$participants[] = $person;
		}
		$bundle = array( 'format' => 'feuer-einsatz-report-text', 'version' => 1, 'number' => (string) $number, 'report' => $record, 'categories' => $categories, 'organizations' => $organizations, 'participants' => $participants, 'assignments' => $assignments );
		$json = wp_json_encode( $bundle, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( ! is_string( $json ) ) return self::error( 'encode', 'Die Einsatzdaten konnten nicht vollständig als UTF-8-Text aufbereitet werden.' );
		$names = array_map( static fn( $row ) => $row['name'], $categories );
		$org_names = array_map( static fn( $row ) => (string) $row['name'], $organizations );
		$people = array_map( static fn( $row ) => (string) $row['person_name_snapshot'] . ' (' . (string) $row['function_label'] . ')', $assignments );
		$address = trim( (string) ( $place['street'] ?? '' ) . ' ' . (string) ( $place['house_number'] ?? '' ) );
		$locality = trim( (string) ( $place['postal_code'] ?? '' ) . ' ' . (string) ( $place['city'] ?? '' ) . ' ' . (string) ( $place['district'] ?? '' ) );
		$text = "Einsatznummer: {$number}\nUUID: {$record['uuid']}\nDatum: {$date}\nUhrzeit: " . (string) ( $place['event_time'] ?? '' ) . "\nAdresse: {$address}\nOrt: {$locality}\nKoordinaten: " . (string) ( $place['latitude'] ?? '' ) . ', ' . (string) ( $place['longitude'] ?? '' ) . "\nTitel: {$data['title']}\nKategorien: " . implode( ', ', $names ) . "\nOrganisationen: " . implode( ', ', $org_names ) . "\nTeilnehmer: " . implode( ', ', $people ) . "\nKartenmodus: " . (string) $data['public_place_mode'] . "\n\nBeschreibung:\n" . wp_strip_all_tags( $data['content'] ) . "\n\nVollständige exportierte Einsatzdaten (JSON):\n" . $json . "\n";
		return array( 'filename' => (string) $number . '-' . $parts[2] . '-' . $parts[1] . '.txt', 'content' => $text, 'report_uuid' => $record['uuid'] );
	}
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_sync_text_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
