<?php
/** Coordinates retryable restoration of one verified archived photo. */
namespace FeuerEinsatz\Archives;

use ZipArchive;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Archive_Media_Restore {
	/** Caller must own an authorized restore job and verify the archive and report mapping. @return array|\WP_Error */
	public function restore_for_job( ZipArchive $zip, string $job_uuid, array $record, int $report_id ) {
		$files = ( new Archive_Media_Files() )->restore_for_job( $zip, $job_uuid, $record, $report_id );
		if ( is_wp_error( $files ) ) return $files;
		$registered = ( new Archive_Media_Register() )->register_for_job( $record, $report_id, $files );
		if ( is_wp_error( $registered ) ) {
			$registered->add( 'feuer_einsatz_media_restore_partial', __( 'Die geprüften Fotodateien können bereits im privaten und öffentlichen Speicher liegen. Sie wurden nicht gelöscht; prüfen Sie den vollständigen Fehler und den Aufgabenstatus vor einem erneuten Versuch.', 'feuer-einsatz' ) );
			return $registered;
		}
		return array( 'id' => $registered['id'], 'attachment_id' => $registered['attachment_id'], 'action' => $registered['action'], 'original_path' => $files['original_path'], 'public_path' => $files['public_path'] );
	}
}
