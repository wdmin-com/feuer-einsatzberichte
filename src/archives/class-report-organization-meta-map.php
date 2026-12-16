<?php
/** Maps archived organization UUIDs to local IDs without trusting source IDs. */
namespace FeuerEinsatz\Archives;

use FeuerEinsatz\Infrastructure\Schema;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Report_Organization_Meta_Map {
	/** Caller must provide a validated report record. @return array|WP_Error */
	public function map( array $record ) {
		global $wpdb;
		$data = $record['data']; $rows = $data['wordpress_meta']; $uuids = $data['organization_uuids']; $index = null;
		foreach ( $rows as $i => $row ) if ( '_feuer_einsatz_organization_ids' === $row['meta_key'] ) {
			if ( null !== $index ) return self::error( 'duplicate', 'Der archivierte Einsatz enthält mehrere Organisations-Metadatenzeilen. Die Zuordnung ist nicht eindeutig und wurde nicht übernommen.' );
			$index = $i;
		}
		if ( null === $index ) return $uuids ? self::error( 'missing', 'Die archivierten Organisations-UUIDs besitzen keine zugehörige Metadatenzeile. Die Zuordnung wurde nicht übernommen.' ) : $rows;
		$raw = $rows[$index]['meta_value'];
		$source_ids = is_string( $raw ) ? @unserialize( $raw, array( 'allowed_classes' => false ) ) : false;
		if ( ! is_array( $source_ids ) || ! array_is_list( $source_ids ) || count( $source_ids ) !== count( $uuids ) ) return self::error( 'invalid', 'Die archivierte Organisationsliste ist ungültig oder stimmt nicht mit der Anzahl ihrer UUIDs überein. Die Zuordnung wurde nicht übernommen.' );
		foreach ( $source_ids as $id ) if ( ( ! is_int( $id ) && ! is_string( $id ) ) || 1 !== preg_match( '/^[1-9][0-9]{0,19}$/D', (string) $id ) ) return self::error( 'invalid', 'Eine archivierte Organisations-ID ist ungültig. Die Zuordnung wurde nicht übernommen.' );
		$ids = array(); $table = Schema::table_names()['organizations'];
		foreach ( $uuids as $uuid ) {
			$found = $wpdb->get_results( $wpdb->prepare( "SELECT id, uuid FROM {$table} WHERE uuid = %s LIMIT 2", $uuid ), ARRAY_A );
			if ( '' !== $wpdb->last_error || ! is_array( $found ) ) return self::error( 'read_failed', 'Die Zielorganisationen konnten nicht vollständig gelesen werden. Prüfen Sie Datenbankverbindung und Serverprotokoll.' );
			if ( 1 !== count( $found ) || (int) $found[0]['id'] < 1 || 0 !== strcasecmp( (string) $found[0]['uuid'], $uuid ) ) return new WP_Error( 'feuer_einsatz_report_org_meta_missing', sprintf( __( 'Die beteiligte Organisation mit UUID %s fehlt auf der Zielwebsite oder ist nicht eindeutig. Die Zuordnung wurde nicht übernommen.', 'feuer-einsatz' ), $uuid ) );
			$ids[] = (int) $found[0]['id'];
		}
		$rows[$index]['meta_value'] = serialize( $ids );
		return $rows;
	}
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_report_org_meta_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
