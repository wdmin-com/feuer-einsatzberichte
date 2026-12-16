<?php
/** Builds read-only organization decisions for a checked archive part. */
namespace FeuerEinsatz\Archives;

use WP_Error;
use ZipArchive;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Organization_Plan_Batch {
	/** @return array<int, array<string, mixed>>|WP_Error */
	public function plan( ZipArchive $zip, array $descriptor ) {
		if ( 'organizations' !== ( $descriptor['kind'] ?? null ) ) {
			return new WP_Error( 'feuer_einsatz_archive_organization_part_invalid', __( 'Für den Organisationsplan wurde keine Organisationsportion angegeben. Die Prüfung wurde gestoppt.', 'feuer-einsatz' ) );
		}
		$records = ( new Portable_Record_Reader() )->read_part( $zip, $descriptor );
		if ( is_wp_error( $records ) ) return $records;
		$planner = new Organization_Match_Planner();
		$results = array();
		$seen = array();
		foreach ( $records as $record ) {
			$key = strtolower( $record['uuid'] );
			if ( isset( $seen[ $key ] ) ) return new WP_Error( 'feuer_einsatz_archive_organization_uuid_duplicate', __( 'Eine Organisationsportion enthält dieselbe dauerhafte ID mehrfach. Der Importplan wurde gestoppt; prüfen Sie das Archiv.', 'feuer-einsatz' ) );
			$seen[ $key ] = true;
			$decision = $planner->plan_record( $record );
			if ( is_wp_error( $decision ) ) return $decision;
			$decision['source'] = $record['data'];
			$results[] = $decision;
		}
		return $results;
	}
}
