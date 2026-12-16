<?php
/** Read-only review of the original plugin's incident keyword terms. */
namespace FeuerEinsatz\Archives;

use FeuerEinsatz\Jobs\Job_Repository;
use FeuerEinsatz\Reports\Category_Taxonomy;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Legacy_Category_Plan {
	/** @return array<int,array<string,mixed>>|WP_Error */
	public function plan_for_job( array $records, Job_Repository $repository, string $uuid, string $token, string $section = 'keyword_terms' ) {
		$state = $repository->owned_checkpoint( $uuid, $token );
		if ( is_wp_error( $state ) ) return $state;
		if ( ! is_array( $state ) || 2 !== ( $state['format_version'] ?? null ) ) return self::error( 'job', 'Die Archivaufgabe ist nicht für die Prüfung alter Einsatzkategorien freigegeben.' );
		if ( ! in_array( $section, array( 'keyword_terms', 'terms' ), true ) ) return self::error( 'section', 'Die angeforderte Kategorieart ist ungültig.' );
		$taxonomy = 'terms' === $section ? 'category' : Category_Taxonomy::NAME;
		if ( count( $records ) > 25 ) return self::error( 'size', 'Eine Prüfportion darf höchstens 25 Einsatzkategorien enthalten.' );
		$seen = array(); $decisions = array();
		foreach ( $records as $record ) {
			$data = is_array( $record ) ? ( $record['value'] ?? null ) : null;
			$id = is_array( $data ) ? ( $data['term_id'] ?? null ) : null;
			$parent = is_array( $data ) ? ( $data['parent'] ?? null ) : null;
			if ( ( ! is_int( $id ) && ! is_string( $id ) ) || 1 !== preg_match( '/^[1-9][0-9]{0,18}$/D', (string) $id ) || ( ! is_int( $parent ) && ! is_string( $parent ) ) || 1 !== preg_match( '/^(0|[1-9][0-9]{0,18})$/D', (string) $parent ) || ! is_string( $data['name'] ?? null ) || '' === trim( $data['name'] ) || ! is_string( $data['slug'] ?? null ) || '' === $data['slug'] || ! is_string( $data['description'] ?? null ) || (string) $id === (string) $parent ) return self::error( 'record', 'Eine alte Einsatzkategorie enthält eine ungültige ID, übergeordnete Kategorie, Bezeichnung, Beschreibung oder URL. Die Prüfportion wurde gestoppt.' );
			$id = (string) $id;
			if ( isset( $seen[$id] ) ) return self::error( 'duplicate', 'Eine Prüfportion enthält dieselbe Kategorie-ID mehrfach.' );
			$seen[$id] = true;
			$terms = get_terms( array( 'taxonomy' => $taxonomy, 'hide_empty' => false, 'slug' => $data['slug'], 'number' => 3 ) );
			if ( is_wp_error( $terms ) ) return $terms;
			if ( ! is_array( $terms ) ) return self::error( 'read', 'Die vorhandenen Einsatzkategorien konnten nicht vollständig geprüft werden.' );
			$candidates = array();
			foreach ( $terms as $term ) {
				if ( ! $term instanceof \WP_Term || $taxonomy !== $term->taxonomy ) return self::error( 'read', 'Eine vorhandene Kategorie konnte nicht sicher gelesen werden.' );
				$candidates[] = (int) $term->term_id;
			}
			$decisions[] = array( 'source_id' => $id, 'name' => $data['name'], 'slug' => $data['slug'], 'source_parent_id' => (string) $parent, 'target_taxonomy' => $taxonomy, 'action' => $candidates ? 'conflict_slug' : 'requires_review', 'candidate_ids' => $candidates, 'review' => array( 'source_identity', 'parent', 'legacy_category_mapping', 'report_assignments' ) );
		}
		return $decisions;
	}
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_legacy_category_plan_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
