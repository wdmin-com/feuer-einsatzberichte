<?php
/** Background, read-only report-only plan for checked legacy format-2 ZIPs. */
namespace FeuerEinsatz\Archives;

use FeuerEinsatz\Jobs\Job_Repository;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Legacy_Archive_Plan_Runner {
	/** @return true|WP_Error */
	public static function run_batch( Job_Repository $repository, string $uuid, string $token, array $state ) {
		$name = $state['archive_file'] ?? null; $hash = $state['expected_sha256'] ?? null;
		if ( 2 !== ( $state['format_version'] ?? null ) || ! is_string( $name ) || ! is_string( $hash ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $hash ) ) return self::error( 'checkpoint', 'Der gespeicherte Prüfstand für das alte Archiv ist ungültig.' );
		$path = Archive_Path_Policy::existing_zip( $name );
		if ( is_wp_error( $path ) ) return $path;
		if ( ! isset( $state['legacy_parts'] ) ) {
			$sections = $state['legacy_sections'] ?? array( 'reports' );
			if ( ! in_array( $sections, array( array( 'reports' ), array( 'reports', 'keyword_terms' ), array( 'reports', 'keyword_terms', 'terms' ), array( 'reports', 'keyword_terms', 'terms', 'attachments' ), array( 'reports', 'keyword_terms', 'terms', 'attachments', 'participants' ), array( 'reports', 'keyword_terms', 'terms', 'attachments', 'participants', 'stats' ), array( 'reports', 'keyword_terms', 'terms', 'attachments', 'participants', 'stats', 'organizations' ) ), true ) ) return self::error( 'checkpoint', 'Die gespeicherten Archivsektionen sind ungültig.' );
			$preparation = $state['legacy_preparation'] ?? array( 'offset' => 0, 'parts' => array() );
			$section_index = $preparation['section_index'] ?? 0; $all_parts = $preparation['all_parts'] ?? array();
			if ( ! is_array( $preparation ) || ! is_int( $preparation['offset'] ?? null ) || $preparation['offset'] < 0 || ! is_array( $preparation['parts'] ?? null ) || ! array_is_list( $preparation['parts'] ) || ! is_int( $section_index ) || ! isset( $sections[$section_index] ) || ! is_array( $all_parts ) || ! array_is_list( $all_parts ) ) return self::error( 'checkpoint', 'Der gespeicherte Vorbereitungsstand des alten Archivs ist ungültig.' );
			$section = $sections[$section_index];
			$stager = new Legacy_Section_Stage();
			$next = $stager->stage_page( $uuid, $path, $hash, $section, $preparation['offset'], count( $preparation['parts'] ) );
			if ( is_wp_error( $next ) ) return $next;
			if ( ! $next['done'] ) {
				$preparation['offset'] = $next['offset']; $preparation['parts'][] = $next['part'];
				$state['legacy_preparation'] = $preparation;
				$saved = $repository->checkpoint( $uuid, $token, 'preparing_legacy_reports', 0, 0, $state );
				return is_wp_error( $saved ) ? $saved : $repository->yield_batch( $uuid, $token );
			}
			$verified = $stager->verify_parts( $uuid, $path, $hash, $section, $preparation['parts'] );
			if ( is_wp_error( $verified ) ) return $verified;
			foreach ( $preparation['parts'] as $part ) { $part['section'] = $section; $all_parts[] = $part; }
			if ( isset( $sections[$section_index + 1] ) ) {
				$state['legacy_preparation'] = array( 'offset' => 0, 'parts' => array(), 'section_index' => $section_index + 1, 'all_parts' => $all_parts );
				$saved = $repository->checkpoint( $uuid, $token, 'preparing_legacy_reports', 0, 0, $state );
				return is_wp_error( $saved ) ? $saved : $repository->yield_batch( $uuid, $token );
			}
			$state['legacy_parts'] = $all_parts;
			unset( $state['legacy_preparation'] );
			$state['plan'] = array( 'archive_sha256' => $hash, 'offset' => 0 );
			$state['legacy_verify'] = false;
			$state['legacy_cursor'] = 0;
			$saved = $repository->checkpoint( $uuid, $token, 'legacy_reports_prepared', 0, count( $state['legacy_parts'] ) * 2, $state );
			return is_wp_error( $saved ) ? $saved : $repository->yield_batch( $uuid, $token );
		}
		$parts = $state['legacy_parts']; $cursor = $state['legacy_cursor'] ?? null; $verify = $state['legacy_verify'] ?? null;
		if ( ! is_array( $parts ) || ! array_is_list( $parts ) || ! is_int( $cursor ) || $cursor < 0 || $cursor > count( $parts ) || ! is_bool( $verify ) || ! is_array( $state['plan'] ?? null ) || ( $state['plan']['archive_sha256'] ?? null ) !== $hash || ! is_int( $state['plan']['offset'] ?? null ) || $state['plan']['offset'] < 0 || $state['plan']['offset'] > count( $parts ) || ( ! $verify && $state['plan']['offset'] !== $cursor ) || ( $verify && $state['plan']['offset'] !== count( $parts ) ) ) return self::error( 'checkpoint', 'Der gespeicherte Fortschritt für den alten Archivplan ist widersprüchlich. Erstellen Sie einen neuen Teilplan.' );
		$total = count( $parts ) * 2;
		if ( $cursor === count( $parts ) ) {
			if ( ! $verify ) {
				if ( true === ( $state['legacy_check_references'] ?? false ) ) {
					$reference_cursor = $state['legacy_reference_cursor'] ?? 0;
					if ( ! is_int( $reference_cursor ) || $reference_cursor < 0 || $reference_cursor > count( $parts ) ) return self::error( 'checkpoint', 'Der gespeicherte Prüfstand der alten Kategoriezuordnungen ist ungültig.' );
					if ( $reference_cursor < count( $parts ) ) {
						$part = $parts[$reference_cursor];
						$section = is_array( $part ) ? ( $part['section'] ?? null ) : null;
						if ( ! in_array( $section, array( 'reports', 'keyword_terms', 'terms', 'attachments', 'participants', 'stats', 'organizations' ), true ) ) return self::error( 'part_invalid', 'Die Archivportion für die Zuordnungsprüfung ist ungültig.' );
						$records = ( new Legacy_Section_Stage() )->read_part( $uuid, $hash, $section, $part );
						if ( is_wp_error( $records ) ) return $records;
						$checked = ( new Legacy_Reference_Check() )->check( $uuid, $hash, $section, $records, true === ( $state['legacy_check_hierarchy'] ?? false ), true === ( $state['legacy_check_standard_categories'] ?? false ), true === ( $state['legacy_check_media'] ?? false ), true === ( $state['legacy_check_people'] ?? false ), true === ( $state['legacy_check_organizations'] ?? false ) );
						if ( is_wp_error( $checked ) ) return $checked;
						$state['legacy_reference_cursor'] = $reference_cursor + 1;
						$saved = $repository->checkpoint( $uuid, $token, 'checking_legacy_references', count( $parts ), $total, $state );
						return is_wp_error( $saved ) ? $saved : $repository->yield_batch( $uuid, $token );
					}
				}
				$state['legacy_verify'] = true; $state['legacy_cursor'] = 0;
				$saved = $repository->checkpoint( $uuid, $token, 'verifying_legacy_reports', count( $parts ), $total, $state );
				return is_wp_error( $saved ) ? $saved : $repository->yield_batch( $uuid, $token );
			}
			$actual = hash_file( 'sha256', $path );
			if ( ! is_string( $actual ) || ! hash_equals( $hash, $actual ) ) return self::error( 'archive_changed', 'Das alte Archiv hat sich während der Planung geändert. Der Teilplan wurde nicht freigegeben.' );
			return $repository->finish( $uuid, $token, true, 'plan_ready' );
		}
		$part = $parts[ $cursor ];
		$section = is_array( $part ) ? ( $part['section'] ?? 'reports' ) : null;
		if ( ! is_array( $part ) || ! in_array( $section, array( 'reports', 'keyword_terms', 'terms', 'attachments', 'participants', 'stats', 'organizations' ), true ) ) return self::error( 'part_invalid', 'Die vorbereitete Archivportion hat eine ungültige Sektion.' );
		$records = ( new Legacy_Section_Stage() )->read_part( $uuid, $hash, $section, $part );
		if ( is_wp_error( $records ) ) return $records;
		$decisions = match ( $section ) {
			'reports' => ( new Legacy_Report_Plan() )->plan_for_job( $records, $repository, $uuid, $token ),
			'attachments' => ( new Legacy_Attachment_Plan() )->plan_for_job( $records, $repository, $uuid, $token, $path ),
			'participants' => ( new Legacy_Person_Plan() )->plan_for_job( $records, $repository, $uuid, $token ),
			'stats' => ( new Legacy_Assignment_Plan() )->plan_for_job( $records, $repository, $uuid, $token, $hash ),
			'organizations' => ( new Legacy_Organization_Plan() )->plan_for_job( $records, $repository, $uuid, $token ),
			default => ( new Legacy_Category_Plan() )->plan_for_job( $records, $repository, $uuid, $token, $section ),
		};
		if ( is_wp_error( $decisions ) ) return $decisions;
		$pairs = array();
		foreach ( $decisions as $decision ) {
			$identities = array( array( 'uuid' => self::reservation_uuid( $decision['source_id'], $section ) ) );
			$identity_check = ( new Archive_Plan_Identities() )->record( $uuid, $hash, $cursor, array( 'kind' => 'reports', 'decisions' => $identities ) );
			if ( is_wp_error( $identity_check ) ) {
				if ( 'feuer_einsatz_archive_plan_duplicate_identity' === $identity_check->get_error_code() ) return new WP_Error( 'feuer_einsatz_legacy_plan_duplicate_id', sprintf( __( 'Die Quell-ID %1$s kommt in mehreren Portionen der Archivsektion %2$s vor. Der Teilplan wurde gestoppt; prüfen Sie das Archiv.', 'feuer-einsatz' ), $decision['source_id'], $section ) );
				return $identity_check;
			}
			if ( in_array( $section, array( 'keyword_terms', 'terms' ), true ) && true === ( $state['legacy_check_hierarchy'] ?? false ) ) {
				$parent = $decision['source_parent_id'];
				$category = array( 'uuid' => self::reservation_uuid( $decision['source_id'], $section ), 'source_parent_uuid' => '0' === $parent ? '' : self::reservation_uuid( $parent, $section ) );
				$identity_check = ( new Archive_Plan_Identities() )->record( $uuid, $hash, $cursor, array( 'kind' => 'categories', 'decisions' => array( $category ) ) );
				if ( is_wp_error( $identity_check ) ) return $identity_check;
			}
			if ( 'stats' === $section ) {
				$pair = $decision['source_report_id'] . ':' . $decision['source_person_id'];
				if ( isset( $pairs[$pair] ) ) return new WP_Error( 'feuer_einsatz_legacy_plan_duplicate_assignment', sprintf( __( 'Die Zuordnung von Einsatz %1$s zu Teilnehmer %2$s ist im alten Archiv mehrfach vorhanden. Der Teilplan wurde gestoppt.', 'feuer-einsatz' ), $decision['source_report_id'], $decision['source_person_id'] ) );
				$pairs[$pair] = true;
				$assignment = array( 'uuid' => self::reservation_uuid( $decision['source_id'], 'stats' ), 'source' => array( 'report_uuid' => self::reservation_uuid( $decision['source_report_id'], 'reports' ), 'person_uuid' => self::reservation_uuid( $decision['source_person_id'], 'participants' ) ) );
				$identity_check = ( new Archive_Plan_Identities() )->record( $uuid, $hash, $cursor, array( 'kind' => 'assignments', 'decisions' => array( $assignment ) ) );
				if ( is_wp_error( $identity_check ) ) {
					if ( 'feuer_einsatz_archive_plan_duplicate_assignment' === $identity_check->get_error_code() ) return new WP_Error( 'feuer_einsatz_legacy_plan_duplicate_assignment', sprintf( __( 'Die Zuordnung von Einsatz %1$s zu Teilnehmer %2$s ist im alten Archiv mehrfach vorhanden. Der Teilplan wurde gestoppt.', 'feuer-einsatz' ), $decision['source_report_id'], $decision['source_person_id'] ) );
					return $identity_check;
				}
			}
		}
		$page = array( 'offset' => $cursor + 1, 'done' => false, 'kind' => 'legacy_' . $section, 'decisions' => $decisions );
		$saved = ( new Archive_Plan_Store() )->save( $uuid, $hash, $cursor, $page, $verify );
		if ( is_wp_error( $saved ) ) return $saved;
		$state['legacy_cursor'] = $cursor + 1;
		if ( ! $verify ) $state['plan']['offset'] = $cursor + 1;
		$done = ( $verify ? count( $parts ) : 0 ) + $cursor + 1;
		$saved = $repository->checkpoint( $uuid, $token, $verify ? 'verifying_legacy_reports' : 'planning_legacy_reports', $done, $total, $state );
		return is_wp_error( $saved ) ? $saved : $repository->yield_batch( $uuid, $token );
	}

	/** Local reservation key only; it is not the report's permanent identity. */
	public static function reservation_uuid( string $source_id, string $section ): string {
		$prefix = match ( $section ) { 'reports' => 'legacy-report:', 'terms' => 'legacy-wp-category:', 'attachments' => 'legacy-attachment:', 'participants' => 'legacy-person:', 'stats' => 'legacy-assignment:', 'organizations' => 'legacy-organization:', default => 'legacy-category:' };
		$hex = hash( 'sha256', $prefix . $source_id );
		return substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-4' . substr( $hex, 13, 3 ) . '-8' . substr( $hex, 17, 3 ) . '-' . substr( $hex, 20, 12 );
	}
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_legacy_plan_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
