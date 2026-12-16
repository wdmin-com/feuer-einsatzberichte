<?php
/**
 * Stores a participant's historical role on a report.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\People;

use FeuerEinsatz\Infrastructure\Schema;
use FeuerEinsatz\Reports\Report_Type;
use WP_Error;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Creates an assignment only after checking report and participant state.
 */
final class Assignment_Service {
	/**
	 * Assigns one active participant to a report with a fixed role and name.
	 *
	 * HTTP callers must verify a nonce before invoking this method.
	 *
	 * @param int    $report_id Report post ID.
	 * @param int    $person_id Local participant ID.
	 * @param string $function_label Selected role; empty selects Mannschaft.
	 * @return int|WP_Error Assignment ID or failure.
	 */
	public function assign( int $report_id, int $person_id, string $function_label = '' ) {
		global $wpdb;

		if ( $report_id < 1 || $person_id < 1 ) {
			return new WP_Error( 'feuer_einsatz_assignment_invalid', __( 'Ungültiger Einsatz oder Teilnehmer.', 'feuer-einsatz' ) );
		}

		$access = self::check_report_access( $report_id );
		if ( is_wp_error( $access ) ) {
			return $access;
		}

		$person = ( new People_Repository() )->find_by_id( $person_id );
		if ( is_wp_error( $person ) ) {
			return $person;
		}

		if ( ! is_array( $person ) || 'active' !== ( $person['profile_status'] ?? '' ) ) {
			return new WP_Error( 'feuer_einsatz_person_unavailable', __( 'Der Teilnehmer ist nicht verfügbar.', 'feuer-einsatz' ) );
		}

		$function_label = sanitize_text_field( trim( $function_label ) );
		$function_label = '' === $function_label ? Function_Options::DEFAULT_FUNCTION : $function_label;
		if ( ! in_array( $function_label, Function_Options::from_profile( $person ), true ) ) {
			return new WP_Error( 'feuer_einsatz_function_invalid', __( 'Diese Funktion ist für den Teilnehmer nicht verfügbar.', 'feuer-einsatz' ) );
		}

		$person_name = trim( sanitize_text_field( (string) ( $person['first_name'] ?? '' ) . ' ' . (string) ( $person['last_name'] ?? '' ) ) );
		if ( '' === $person_name || 1 !== preg_match( '/^.{1,301}$/us', $person_name ) ) {
			return new WP_Error( 'feuer_einsatz_person_name_invalid', __( 'Der Teilnehmer hat keinen gültigen Namen.', 'feuer-einsatz' ) );
		}

		$inserted = $wpdb->insert(
			Schema::table_names()['assignments'],
			array(
				'uuid'                 => wp_generate_uuid4(),
				'report_id'            => $report_id,
				'person_id'            => $person_id,
				'function_label'       => $function_label,
				'person_name_snapshot' => $person_name,
				'created_at'           => current_time( 'mysql', true ),
			)
		);

		if ( false === $inserted ) {
			return new WP_Error( 'feuer_einsatz_assignment_save_failed', __( 'Die Zuordnung konnte nicht gespeichert werden.', 'feuer-einsatz' ) );
		}

		return (int) $wpdb->insert_id;
	}

	/**
	 * Lists historical assignments without joining current profile data.
	 *
	 * @param int $report_id Report post ID.
	 * @param int $limit Maximum rows, capped at 100.
	 * @param int $after_id Last assignment ID from the previous page.
	 * @return array<int, array<string, mixed>>|WP_Error
	 */
	public function list_for_report( int $report_id, int $limit = 50, int $after_id = 0 ) {
		global $wpdb;

		$access = self::check_report_access( $report_id );
		if ( is_wp_error( $access ) ) {
			return $access;
		}

		$table = Schema::table_names()['assignments'];
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, person_id, function_label, person_name_snapshot, created_at FROM {$table} WHERE report_id = %d AND id > %d ORDER BY id ASC LIMIT %d",
				$report_id,
				max( 0, $after_id ),
				max( 1, min( 100, $limit ) )
			),
			ARRAY_A
		);

		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
			return new WP_Error( 'feuer_einsatz_assignments_read_failed', __( 'Die Zuordnungen konnten nicht gelesen werden.', 'feuer-einsatz' ) );
		}

		return $rows;
	}

	/**
	 * Removes an assignment while a report is still a draft.
	 *
	 * @param int $report_id Report post ID.
	 * @param int $assignment_id Assignment row ID.
	 * @return bool|WP_Error
	 */
	public function remove_from_draft( int $report_id, int $assignment_id ) {
		global $wpdb;

		$access = self::check_report_access( $report_id );
		if ( is_wp_error( $access ) ) {
			return $access;
		}

		$report = get_post( $report_id );
		if ( 'draft' !== $report->post_status ) {
			return new WP_Error( 'feuer_einsatz_assignment_locked', __( 'Zuordnungen können nur in Entwürfen geändert werden.', 'feuer-einsatz' ) );
		}

		$table   = Schema::table_names()['assignments'];
		$deleted = $wpdb->delete(
			$table,
			array(
				'id'        => max( 0, $assignment_id ),
				'report_id' => $report_id,
			)
		);

		if ( false === $deleted ) {
			return new WP_Error( 'feuer_einsatz_assignment_remove_failed', __( 'Die Zuordnung konnte nicht entfernt werden.', 'feuer-einsatz' ) );
		}

		return $deleted > 0;
	}

	/**
	 * Requires a real report and permission to edit it.
	 *
	 * @param int $report_id Report post ID.
	 * @return true|WP_Error
	 */
	private static function check_report_access( int $report_id ) {
		$report = $report_id > 0 ? get_post( $report_id ) : null;
		if ( ! $report instanceof WP_Post || Report_Type::NAME !== $report->post_type ) {
			return new WP_Error( 'feuer_einsatz_report_missing', __( 'Der Einsatzbericht wurde nicht gefunden.', 'feuer-einsatz' ) );
		}

		if ( ! current_user_can( 'edit_post', $report_id ) ) {
			return new WP_Error( 'feuer_einsatz_assignment_forbidden', __( 'Keine Berechtigung zum Bearbeiten dieses Einsatzes.', 'feuer-einsatz' ) );
		}

		return true;
	}
}
