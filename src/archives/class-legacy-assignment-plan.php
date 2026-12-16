<?php
/** Read-only review of legacy participant statistics and report links. */
namespace FeuerEinsatz\Archives;

use FeuerEinsatz\Jobs\Job_Repository;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Legacy_Assignment_Plan {
	/** @return array<int,array<string,mixed>>|WP_Error */
	public function plan_for_job( array $records, Job_Repository $repository, string $uuid, string $token, string $hash ) {
		$state = $repository->owned_checkpoint( $uuid, $token );
		if ( is_wp_error( $state ) ) return $state;
		if ( ! is_array( $state ) || 2 !== ( $state['format_version'] ?? null ) || count( $records ) > 25 ) return self::error( 'job', 'Die Archivaufgabe oder Statistikportion ist ungültig.' );
		$seen = array(); $decisions = array(); $identities = new Archive_Plan_Identities();
		foreach ( $records as $record ) {
			$data = is_array( $record ) ? ( $record['value'] ?? null ) : null;
			if ( ! is_array( $data ) || ! self::valid_id( $data['id'] ?? null ) || ! self::valid_id( $data['post_id'] ?? null ) || ! self::valid_id( $data['teilnehmer_id'] ?? null ) || ! is_string( $data['funktion'] ?? null ) || ! is_string( $data['created_at'] ?? null ) ) return self::error( 'record', 'Eine alte Statistikzeile enthält eine ungültige ID, Funktion oder Erstellungszeit. Der Teilplan wurde gestoppt.' );
			$id = (string) $data['id']; $report = (string) $data['post_id']; $person = (string) $data['teilnehmer_id'];
			if ( isset( $seen[$id] ) ) return self::error( 'duplicate', 'Eine Statistikportion enthält dieselbe Quell-ID mehrfach.' );
			$seen[$id] = true;
			$missing = array();
			foreach ( array( 'reports' => $report, 'participants' => $person ) as $section => $source_id ) {
				$found = $identities->contains( $uuid, $hash, 'reports', Legacy_Archive_Plan_Runner::reservation_uuid( $source_id, $section ) );
				if ( is_wp_error( $found ) ) return $found;
				if ( ! $found ) $missing[$section] = $source_id;
			}
			$decisions[] = array( 'source_id' => $id, 'source_report_id' => $report, 'source_person_id' => $person, 'function' => $data['funktion'], 'created_at' => $data['created_at'], 'action' => $missing ? 'conflict_missing_reference' : 'requires_review', 'missing_references' => $missing, 'review' => array( 'report_mapping', 'person_mapping', 'historical_name', 'function', 'duplicate_assignment' ) );
		}
		return $decisions;
	}
	private static function valid_id( $id ): bool { return ( is_int( $id ) || is_string( $id ) ) && 1 === preg_match( '/^[1-9][0-9]{0,18}$/D', (string) $id ); }
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_legacy_assignment_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
