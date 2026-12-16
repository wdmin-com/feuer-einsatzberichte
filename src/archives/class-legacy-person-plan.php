<?php
/** Read-only review of legacy participants; external IDs require human mapping. */
namespace FeuerEinsatz\Archives;

use FeuerEinsatz\Jobs\Job_Repository;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Legacy_Person_Plan {
	/** @return array<int,array<string,mixed>>|WP_Error */
	public function plan_for_job( array $records, Job_Repository $repository, string $uuid, string $token ) {
		$state = $repository->owned_checkpoint( $uuid, $token );
		if ( is_wp_error( $state ) ) return $state;
		if ( ! is_array( $state ) || 2 !== ( $state['format_version'] ?? null ) || count( $records ) > 25 ) return self::error( 'job', 'Die Archivaufgabe oder Teilnehmerportion ist ungültig.' );
		$seen = array(); $decisions = array();
		$source_fields = array( 'id', 'vorname', 'nachname', 'job_title', 'entry_date', 'rank_title', 'member_function', 'education', 'description', 'sort_order', 'category_ids', 'gallery_ids', 'primary_image_id', 'default_functions', 'external_provider', 'external_id', 'external_name_locked', 'is_archived', 'is_deleted', 'created_at' );
		foreach ( $records as $record ) {
			$data = is_array( $record ) ? ( $record['value'] ?? null ) : null;
			$id = is_array( $data ) ? ( $data['id'] ?? null ) : null;
			if ( ( ! is_int( $id ) && ! is_string( $id ) ) || 1 !== preg_match( '/^[1-9][0-9]{0,18}$/D', (string) $id ) || ! is_string( $data['vorname'] ?? null ) || ! is_string( $data['nachname'] ?? null ) || ( '' === trim( $data['vorname'] ) && '' === trim( $data['nachname'] ) ) ) return self::error( 'record', 'Ein alter Teilnehmer enthält eine ungültige ID oder keinen gültigen Namen.' );
			$id = (string) $id;
			if ( isset( $seen[$id] ) ) return self::error( 'duplicate', 'Eine Teilnehmerportion enthält dieselbe Quell-ID mehrfach.' );
			$seen[$id] = true;
			$provider = $data['external_provider'] ?? '';
			$external = $data['external_id'] ?? null;
			if ( ! is_string( $provider ) || ( null !== $external && ! is_string( $external ) && ! is_int( $external ) ) ) return self::error( 'source', 'Die externe Herkunft eines alten Teilnehmers ist ungültig.' );
			$decisions[] = array( 'source_id' => $id, 'first_name' => $data['vorname'], 'last_name' => $data['nachname'], 'external_provider' => $provider, 'external_id' => null === $external ? '' : (string) $external, 'source_fields' => $data, 'missing_source_fields' => array_values( array_diff( $source_fields, array_keys( $data ) ) ), 'unrecognized_source_fields' => array_values( array_diff( array_keys( $data ), $source_fields ) ), 'action' => 'requires_review', 'review' => array( 'source_identity', 'external_profile_mapping', 'historical_assignments', 'participant_categories', 'participant_media', 'profile_fields' ) );
		}
		return $decisions;
	}
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_legacy_person_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
