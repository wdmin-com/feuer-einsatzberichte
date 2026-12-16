<?php
/** Dispatches one checked archive part to its read-only conflict planner. */
namespace FeuerEinsatz\Archives;

use WP_Error;
use ZipArchive;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Archive_Plan_Batch {
	/**
	 * The descriptor must come from the verified index of this open archive.
	 * Each planner rechecks the part checksum before returning decisions.
	 *
	 * @return array<int, array<string, mixed>>|WP_Error
	 */
	public function plan( ZipArchive $zip, array $descriptor ) {
		$planner = match ( $descriptor['kind'] ?? null ) {
			'categories' => new Category_Plan_Batch(),
			'organizations' => new Organization_Plan_Batch(),
			'people' => new Person_Plan_Batch(),
			'reports' => new Report_Plan_Batch(),
			'assignments' => new Assignment_Plan_Batch(),
			'media_records' => new Media_Plan_Batch(),
			'settings' => new Settings_Plan_Batch(),
			'number_reservations' => new Number_Reservation_Plan_Batch(),
			default => null,
		};
		if ( null === $planner ) {
			return new WP_Error( 'feuer_einsatz_archive_plan_kind_unavailable', __( 'Für diese Archivsektion ist die Konfliktplanung noch nicht verfügbar. Es wurde kein vollständiger Wiederherstellungsplan erstellt.', 'feuer-einsatz' ) );
		}
		return $planner->plan( $zip, $descriptor );
	}
}
