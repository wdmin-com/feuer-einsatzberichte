<?php
/** Read-only review of organizations participating in historical incidents. */
namespace FeuerEinsatz\Archives;

use FeuerEinsatz\Infrastructure\Schema;
use FeuerEinsatz\Jobs\Job_Repository;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Legacy_Organization_Plan {
	/** @return array<int,array<string,mixed>>|WP_Error */
	public function plan_for_job( array $records, Job_Repository $repository, string $uuid, string $token ) {
		global $wpdb;
		$state = $repository->owned_checkpoint( $uuid, $token );
		if ( is_wp_error( $state ) ) return $state;
		if ( ! is_array( $state ) || 2 !== ( $state['format_version'] ?? null ) || count( $records ) > 25 ) return self::error( 'job', 'Die Archivaufgabe oder Organisationsportion ist ungültig.' );
		$seen = array(); $decisions = array(); $table = Schema::table_names()['organizations'];
		foreach ( $records as $record ) {
			$data = is_array( $record ) ? ( $record['value'] ?? null ) : null;
			$id = is_array( $data ) ? ( $data['id'] ?? null ) : null;
			if ( ( ! is_int( $id ) && ! is_string( $id ) ) || 1 !== preg_match( '/^[1-9][0-9]{0,18}$/D', (string) $id ) || ! is_string( $data['name'] ?? null ) || '' === trim( $data['name'] ) || ! is_string( $data['color'] ?? null ) || 1 !== preg_match( '/^#(?:[a-f0-9]{3}|[a-f0-9]{6})$/iD', $data['color'] ) || ! is_string( $data['post_link'] ?? null ) || ! is_scalar( $data['is_archived'] ?? null ) || ! in_array( (string) $data['is_archived'], array( '0', '1' ), true ) || ! is_scalar( $data['sort_order'] ?? null ) || 1 !== preg_match( '/^-?[0-9]+$/D', (string) $data['sort_order'] ) ) return self::error( 'record', 'Eine alte beteiligte Organisation enthält eine ungültige ID, Bezeichnung, Farbe oder Einstellung.' );
			$id = (string) $id;
			if ( isset( $seen[$id] ) ) return self::error( 'duplicate', 'Eine Organisationsportion enthält dieselbe Quell-ID mehrfach.' );
			$seen[$id] = true;
			$matches = $wpdb->get_results( $wpdb->prepare( "SELECT id, name, color, is_archived FROM {$table} WHERE name = %s ORDER BY id ASC LIMIT 3", $data['name'] ), ARRAY_A );
			if ( '' !== $wpdb->last_error || ! is_array( $matches ) ) return self::error( 'read', 'Die vorhandenen beteiligten Organisationen konnten nicht verglichen werden. Prüfen Sie die Datenbankverbindung und das Serverprotokoll.' );
			$decisions[] = array( 'source_id' => $id, 'name' => $data['name'], 'color' => $data['color'], 'post_link' => $data['post_link'], 'is_archived' => (int) $data['is_archived'], 'sort_order' => (string) $data['sort_order'], 'action' => $matches ? 'conflict_name' : 'requires_review', 'local_candidates' => $matches, 'review' => array( 'source_identity', 'organization_mapping', 'historical_assignments', 'link_and_color' ) );
		}
		return $decisions;
	}
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_legacy_organization_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
