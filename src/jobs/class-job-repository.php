<?php
/**
 * Durable state and lease ownership for bounded background jobs.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Jobs;

use FeuerEinsatz\Infrastructure\Schema;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Writes job state using owner tokens and database-side UTC leases.
 */
final class Job_Repository {
	private const LEASE_SECONDS = 120;

	/**
	 * Creates a queued job without starting work.
	 *
	 * @param string $type Registered job type.
	 * @param int    $total Expected work units.
	 * @param array<string, mixed> $initial_checkpoint Durable starting state.
	 * @return string|WP_Error Job UUID.
	 */
	public function create( string $type, int $total = 0, array $initial_checkpoint = array() ) {
		global $wpdb;
		if ( ! in_array( $type, array( 'event_date_backfill', 'category_identity_backfill', 'archive_export', 'archive_plan', 'archive_media_collect' ), true ) || $total < 0 ) {
			return new WP_Error( 'feuer_einsatz_job_invalid', __( 'Aufgabentyp oder Gesamtzahl ist ungültig. Prüfen Sie die Eingaben vor dem Start.', 'feuer-einsatz' ) );
		}
		$checkpoint_json = wp_json_encode( $initial_checkpoint );
		if ( ! is_string( $checkpoint_json ) ) {
			return new WP_Error( 'feuer_einsatz_job_initial_checkpoint_invalid', __( 'Der Anfangsstand der Aufgabe konnte nicht als JSON gespeichert werden. Die Aufgabe wurde nicht angelegt.', 'feuer-einsatz' ) );
		}
		$uuid = wp_generate_uuid4();
		$now = current_time( 'mysql', true );
		$inserted = $wpdb->insert( Schema::table_names()['jobs'], array( 'uuid' => $uuid, 'job_type' => $type, 'status' => 'queued', 'stage' => 'queued', 'progress_total' => $total, 'progress_done' => 0, 'checkpoint' => $checkpoint_json, 'error_message' => '', 'owner_token' => '', 'last_activity_at' => $now, 'created_at' => $now, 'updated_at' => $now ) );
		if ( 1 !== $inserted ) {
			return new WP_Error( 'feuer_einsatz_job_create_failed', __( 'Die Aufgabe konnte nicht in der Plugin-Datenbank angelegt werden. Prüfen Sie die Datenbankverbindung, Schreibrechte und das Serverprotokoll.', 'feuer-einsatz' ) );
		}
		return $uuid;
	}

	/**
	 * Atomically claims an unowned or expired job.
	 *
	 * @param string $uuid Job UUID.
	 * @return string|WP_Error New owner token or failure.
	 */
	public function claim( string $uuid ) {
		global $wpdb;
		if ( ! self::valid_uuid( $uuid ) ) {
			return new WP_Error( 'feuer_einsatz_job_id_invalid', __( 'Die Aufgaben-ID ist ungültig. Laden Sie die Aufgabenliste neu.', 'feuer-einsatz' ) );
		}
		$token = bin2hex( random_bytes( 32 ) );
		$table = Schema::table_names()['jobs'];
		$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = %s, error_message = '', owner_token = %s, lease_expires_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL %d SECOND), last_activity_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE uuid = %s AND (status IN (%s, %s) OR (status = %s AND lease_expires_at < UTC_TIMESTAMP())) AND (owner_token = '' OR lease_expires_at < UTC_TIMESTAMP())", 'running', $token, self::LEASE_SECONDS, $uuid, 'queued', 'interrupted', 'running' ) );
		if ( false === $updated ) {
			return new WP_Error( 'feuer_einsatz_job_claim_failed', __( 'Die Aufgabe konnte wegen eines Datenbankfehlers nicht übernommen werden. Prüfen Sie das Serverprotokoll; der vorhandene Status bleibt erhalten.', 'feuer-einsatz' ) );
		}
		if ( 0 === $updated ) {
			return new WP_Error( 'feuer_einsatz_job_busy', __( 'Die Aufgabe ist nicht verfügbar oder wird noch von einem anderen Prozess bearbeitet. Prüfen Sie ihren aktuellen Status und versuchen Sie es später erneut.', 'feuer-einsatz' ) );
		}
		return $token;
	}

	/**
	 * Stores a checkpoint only for the current owner.
	 *
	 * @param string               $uuid Job UUID.
	 * @param string               $token Owner token.
	 * @param string               $stage Current stage.
	 * @param int                  $done Finished work units.
	 * @param int                  $total Total work units.
	 * @param array<string, mixed> $checkpoint Serializable state.
	 * @return true|WP_Error
	 */
	public function checkpoint( string $uuid, string $token, string $stage, int $done, int $total, array $checkpoint ) {
		global $wpdb;
		if ( ! self::valid_uuid( $uuid ) || ! preg_match( '/^[a-f0-9]{64}$/D', $token ) || ! preg_match( '/^[a-z][a-z0-9_]{0,59}$/D', $stage ) || $done < 0 || $total < 0 || $done > $total ) {
			return new WP_Error( 'feuer_einsatz_job_checkpoint_invalid', __( 'Der Aufgabenfortschritt ist ungültig. Die Aufgabe wurde nicht verändert.', 'feuer-einsatz' ) );
		}
		$json = wp_json_encode( $checkpoint );
		if ( ! is_string( $json ) ) {
			return new WP_Error( 'feuer_einsatz_job_checkpoint_encode_failed', __( 'Der Aufgabenstand konnte nicht als JSON gespeichert werden. Prüfen Sie die enthaltenen Daten.', 'feuer-einsatz' ) );
		}
		$table = Schema::table_names()['jobs'];
		$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET stage = %s, progress_done = %d, progress_total = %d, checkpoint = %s, lease_expires_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL %d SECOND), last_activity_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE uuid = %s AND owner_token = %s AND status = %s AND lease_expires_at >= UTC_TIMESTAMP()", $stage, $done, $total, $json, self::LEASE_SECONDS, $uuid, $token, 'running' ) );
		if ( false === $updated ) {
			return new WP_Error( 'feuer_einsatz_job_checkpoint_failed', __( 'Der Aufgabenstand konnte wegen eines Datenbankfehlers nicht gespeichert werden. Prüfen Sie das Serverprotokoll; die Aufgabe darf ohne gesicherten Stand nicht fortgesetzt werden.', 'feuer-einsatz' ) );
		}
		if ( 0 === $updated ) {
			return new WP_Error( 'feuer_einsatz_job_lease_lost', __( 'Die Aufgabe hat ihre Bearbeitungssperre verloren oder wurde von einem anderen Prozess übernommen. Stoppen Sie diesen Lauf und prüfen Sie den Aufgabenstatus.', 'feuer-einsatz' ) );
		}
		return true;
	}

	/**
	 * Reads one job status without exposing its owner token.
	 *
	 * @param string $uuid Job UUID.
	 * @return array<string, mixed>|WP_Error|null
	 */
	public function status( string $uuid ) {
		global $wpdb;
		if ( ! self::valid_uuid( $uuid ) ) {
			return new WP_Error( 'feuer_einsatz_job_id_invalid', __( 'Die Aufgaben-ID ist ungültig. Laden Sie die Aufgabenliste neu.', 'feuer-einsatz' ) );
		}
		$table = Schema::table_names()['jobs'];
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT uuid, job_type, status, stage, progress_total, progress_done, error_message, lease_expires_at, last_activity_at, created_at, updated_at FROM {$table} WHERE uuid = %s LIMIT 1", $uuid ), ARRAY_A );
		if ( '' !== $wpdb->last_error ) {
			return new WP_Error( 'feuer_einsatz_job_read_failed', __( 'Der Aufgabenstatus konnte nicht aus der Plugin-Datenbank gelesen werden. Prüfen Sie die Datenbankverbindung und das Serverprotokoll.', 'feuer-einsatz' ) );
		}
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Reads the checkpoint only while this worker owns a valid lease.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public function owned_checkpoint( string $uuid, string $token ) {
		global $wpdb;
		if ( ! self::valid_uuid( $uuid ) || ! preg_match( '/^[a-f0-9]{64}$/D', $token ) ) {
			return new WP_Error( 'feuer_einsatz_job_owner_invalid', __( 'Die Aufgaben-ID oder Bearbeitungssperre ist ungültig. Dieser Lauf muss beendet werden.', 'feuer-einsatz' ) );
		}
		$table = Schema::table_names()['jobs'];
		$json = $wpdb->get_var( $wpdb->prepare( "SELECT checkpoint FROM {$table} WHERE uuid = %s AND owner_token = %s AND status = %s AND lease_expires_at >= UTC_TIMESTAMP() LIMIT 1", $uuid, $token, 'running' ) );
		if ( '' !== $wpdb->last_error ) {
			return new WP_Error( 'feuer_einsatz_job_checkpoint_read_failed', __( 'Der gespeicherte Aufgabenstand konnte wegen eines Datenbankfehlers nicht gelesen werden. Der Lauf wurde gestoppt.', 'feuer-einsatz' ) );
		}
		if ( ! is_string( $json ) ) {
			return new WP_Error( 'feuer_einsatz_job_lease_lost', __( 'Die Aufgabe gehört nicht mehr diesem Prozess oder ihre Bearbeitungssperre ist abgelaufen. Der Lauf wurde gestoppt.', 'feuer-einsatz' ) );
		}
		$checkpoint = json_decode( $json, true );
		return is_array( $checkpoint ) ? $checkpoint : new WP_Error( 'feuer_einsatz_job_checkpoint_corrupt', __( 'Der gespeicherte Aufgabenstand enthält ungültiges JSON. Die Aufgabe kann nicht sicher fortgesetzt werden.', 'feuer-einsatz' ) );
	}

	/**
	 * Marks expired workers as interrupted so the admin screen reflects reality.
	 *
	 * @return true|WP_Error
	 */
	public function mark_expired_interrupted() {
		global $wpdb;
		$table = Schema::table_names()['jobs'];
		$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = %s, stage = %s, error_message = %s, owner_token = '', lease_expires_at = NULL, updated_at = UTC_TIMESTAMP() WHERE status = %s AND lease_expires_at < UTC_TIMESTAMP()", 'interrupted', 'lease_expired', __( 'Der vorherige Lauf hat seine Bearbeitungssperre nicht rechtzeitig verlängert. Die Aufgabe wird bei einem weiteren Cron-Lauf oder manuellen Start ab dem letzten gespeicherten Kontrollpunkt fortgesetzt.', 'feuer-einsatz' ), 'running' ) );
		return false === $updated ? new WP_Error( 'feuer_einsatz_job_expiry_failed', __( 'Abgelaufene Aufgaben konnten nicht als unterbrochen markiert werden. Prüfen Sie die Datenbankverbindung und das Serverprotokoll.', 'feuer-einsatz' ) ) : true;
	}

	/**
	 * Finishes a job only while its owner lease is valid.
	 *
	 * @param string $uuid Job UUID.
	 * @param string $token Owner token.
	 * @param bool   $success Whether all work finished.
	 * @param string $stage Final stage or error code.
	 * @param string $error_message Complete failure description.
	 * @return true|WP_Error
	 */
	public function finish( string $uuid, string $token, bool $success, string $stage, string $error_message = '' ) {
		global $wpdb;
		if ( ! self::valid_uuid( $uuid ) || ! preg_match( '/^[a-f0-9]{64}$/D', $token ) || ! preg_match( '/^[a-z][a-z0-9_]{0,59}$/D', $stage ) ) {
			return new WP_Error( 'feuer_einsatz_job_finish_invalid', __( 'Die Abschlussdaten der Aufgabe sind ungültig. Ihr Status wurde nicht verändert.', 'feuer-einsatz' ) );
		}
		$table = Schema::table_names()['jobs'];
		$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = %s, stage = %s, error_message = %s, owner_token = '', lease_expires_at = NULL, last_activity_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE uuid = %s AND owner_token = %s AND status = %s AND lease_expires_at >= UTC_TIMESTAMP()", $success ? 'completed' : 'failed', $stage, $error_message, $uuid, $token, 'running' ) );
		if ( false === $updated ) {
			return new WP_Error( 'feuer_einsatz_job_finish_failed', __( 'Der Aufgabenabschluss konnte wegen eines Datenbankfehlers nicht gespeichert werden. Prüfen Sie das Serverprotokoll und den aktuellen Aufgabenstatus.', 'feuer-einsatz' ) );
		}
		if ( 0 === $updated ) {
			return new WP_Error( 'feuer_einsatz_job_lease_lost', __( 'Die Aufgabe hat ihre Bearbeitungssperre verloren. Der Abschluss wurde nicht übernommen; prüfen Sie den aktuellen Aufgabenstatus.', 'feuer-einsatz' ) );
		}
		return true;
	}

	/**
	 * Returns a finished batch to the queue without losing its checkpoint.
	 *
	 * @return true|WP_Error
	 */
	public function yield_batch( string $uuid, string $token ) {
		global $wpdb;
		if ( ! self::valid_uuid( $uuid ) || ! preg_match( '/^[a-f0-9]{64}$/D', $token ) ) {
			return new WP_Error( 'feuer_einsatz_job_owner_invalid', __( 'Die Aufgaben-ID oder Bearbeitungssperre ist ungültig. Die Portion konnte nicht freigegeben werden.', 'feuer-einsatz' ) );
		}
		$table = Schema::table_names()['jobs'];
		$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = %s, owner_token = '', lease_expires_at = NULL, updated_at = UTC_TIMESTAMP() WHERE uuid = %s AND owner_token = %s AND status = %s AND lease_expires_at >= UTC_TIMESTAMP()", 'queued', $uuid, $token, 'running' ) );
		if ( false === $updated ) {
			return new WP_Error( 'feuer_einsatz_job_yield_failed', __( 'Die bearbeitete Portion konnte wegen eines Datenbankfehlers nicht freigegeben werden. Prüfen Sie das Serverprotokoll; die Sperre läuft selbstständig ab.', 'feuer-einsatz' ) );
		}
		return 0 === $updated ? new WP_Error( 'feuer_einsatz_job_lease_lost', __( 'Die Bearbeitungssperre ging vor der Freigabe verloren. Stoppen Sie diesen Lauf und prüfen Sie den Aufgabenstatus.', 'feuer-einsatz' ) ) : true;
	}

	/**
	 * Lists recent jobs for an administrator without owner tokens or checkpoints.
	 *
	 * @return array<int, array<string, mixed>>|WP_Error
	 */
	public function recent( int $offset = 0 ) {
		global $wpdb;
		if ( $offset < 0 || $offset > 1000000 ) return new WP_Error( 'feuer_einsatz_jobs_offset_invalid', __( 'Die Seite der Aufgabenliste ist ungültig. Öffnen Sie die erste Seite erneut.', 'feuer-einsatz' ) );
		$table = Schema::table_names()['jobs'];
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT uuid, job_type, status, stage, progress_total, progress_done, error_message, lease_expires_at, last_activity_at, created_at, updated_at FROM {$table} ORDER BY created_at DESC, uuid DESC LIMIT 50 OFFSET %d", $offset ), ARRAY_A );
		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
			return new WP_Error( 'feuer_einsatz_jobs_read_failed', __( 'Die Aufgabenliste konnte nicht aus der Plugin-Datenbank gelesen werden. Prüfen Sie die Datenbankverbindung und das Serverprotokoll.', 'feuer-einsatz' ) );
		}
		return $rows;
	}

	/** @return array{count:int,items:array}|WP_Error */
	public function failures() {
		global $wpdb;
		$table = Schema::table_names()['jobs'];
		$count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE status = %s", 'failed' ) );
		if ( '' !== $wpdb->last_error || null === $count ) return new WP_Error( 'feuer_einsatz_failed_jobs_read_failed', __( 'Fehlgeschlagene Hintergrundaufgaben konnten nicht gezählt werden. Prüfen Sie die Datenbankverbindung und das Serverprotokoll.', 'feuer-einsatz' ) );
		if ( 0 === (int) $count ) return array( 'count' => 0, 'items' => array() );
		$items = $wpdb->get_results( $wpdb->prepare( "SELECT uuid, job_type, error_message FROM {$table} WHERE status = %s ORDER BY updated_at DESC, uuid DESC LIMIT 5", 'failed' ), ARRAY_A );
		if ( '' !== $wpdb->last_error || ! is_array( $items ) ) return new WP_Error( 'feuer_einsatz_failed_jobs_read_failed', __( 'Fehlgeschlagene Hintergrundaufgaben konnten nicht gelesen werden. Prüfen Sie die Datenbankverbindung und das Serverprotokoll.', 'feuer-einsatz' ) );
		return array( 'count' => (int) $count, 'items' => $items );
	}

	/** @return array<string,mixed>|WP_Error */
	public function completed_archive_plan( string $uuid ) {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) ) return new WP_Error( 'feuer_einsatz_plan_forbidden', __( 'Sie dürfen Archivpläne nicht anzeigen.', 'feuer-einsatz' ) );
		if ( ! self::valid_uuid( $uuid ) ) return new WP_Error( 'feuer_einsatz_plan_id_invalid', __( 'Die Aufgaben-ID ist ungültig. Laden Sie die Aufgabenliste neu.', 'feuer-einsatz' ) );
		$table = Schema::table_names()['jobs'];
		$json = $wpdb->get_var( $wpdb->prepare( "SELECT checkpoint FROM {$table} WHERE uuid = %s AND job_type = %s AND status = %s AND stage = %s LIMIT 1", $uuid, 'archive_plan', 'completed', 'plan_ready' ) );
		if ( '' !== $wpdb->last_error ) return new WP_Error( 'feuer_einsatz_plan_read_failed', __( 'Der Archivplan konnte wegen eines Datenbankfehlers nicht gelesen werden. Prüfen Sie die Datenbankverbindung und das Serverprotokoll.', 'feuer-einsatz' ) );
		if ( ! is_string( $json ) ) return new WP_Error( 'feuer_einsatz_plan_unavailable', __( 'Der Archivplan wurde nicht gefunden oder ist noch nicht abgeschlossen. Prüfen Sie den Aufgabenstatus.', 'feuer-einsatz' ) );
		$state = json_decode( $json, true );
		$plan = is_array( $state ) ? ( $state['plan'] ?? null ) : null;
		if ( ! is_array( $plan ) || ! is_string( $plan['archive_sha256'] ?? null ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $plan['archive_sha256'] ) || ! is_int( $plan['offset'] ?? null ) || $plan['offset'] < 0 ) return new WP_Error( 'feuer_einsatz_plan_checkpoint_invalid', __( 'Der gespeicherte Archivplan enthält einen ungültigen Fortschritt oder Prüfwert. Erstellen Sie einen neuen Plan.', 'feuer-einsatz' ) );
		return $plan;
	}

	private static function valid_uuid( string $uuid ): bool {
		return 1 === preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/iD', $uuid );
	}
}
