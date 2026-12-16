<?php
/** Builds read-only category decisions for one verified archive part. */
namespace FeuerEinsatz\Archives;

use WP_Error;
use ZipArchive;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Category_Plan_Batch {
	/** @return array<int, array<string, mixed>>|WP_Error */
	public function plan( ZipArchive $zip, array $descriptor ) {
		if ( 'categories' !== ( $descriptor['kind'] ?? null ) ) {
			return new WP_Error( 'feuer_einsatz_archive_category_part_invalid', __( 'Für den Kategorieplan wurde keine Kategorieportion angegeben. Die Prüfung wurde gestoppt.', 'feuer-einsatz' ) );
		}
		$records = ( new Portable_Record_Reader() )->read_part( $zip, $descriptor );
		if ( is_wp_error( $records ) ) return $records;
		$planner = new Term_Match_Planner();
		$results = array();
		$seen = array();
		foreach ( $records as $record ) {
			$key = strtolower( $record['uuid'] );
			if ( isset( $seen[ $key ] ) ) {
				return new WP_Error( 'feuer_einsatz_archive_category_uuid_duplicate', __( 'Eine Kategorieportion enthält dieselbe dauerhafte ID mehrfach. Der Importplan wurde gestoppt; prüfen Sie das Archiv.', 'feuer-einsatz' ) );
			}
			$seen[ $key ] = true;
			$decision = $planner->plan_record( $record );
			if ( is_wp_error( $decision ) ) return $decision;
			$decision['source_name'] = $record['data']['name'];
			$decision['source_description'] = $record['data']['description'] ?? '';
			$decision['source_parent_uuid'] = $record['data']['parent_uuid'] ?? '';
			$results[] = $decision;
		}
		return $results;
	}
}
