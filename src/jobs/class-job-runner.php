<?php
/**
 * Bounded, restartable maintenance jobs.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Jobs;

use FeuerEinsatz\Infrastructure\Schema;
use FeuerEinsatz\Reports\Report_Type;
use FeuerEinsatz\Reports\Report_Identity;
use FeuerEinsatz\Reports\Category_Identity;
use FeuerEinsatz\Reports\Category_Taxonomy;
use FeuerEinsatz\Archives\Archive_Export_Runner;
use FeuerEinsatz\Archives\Archive_Plan_Runner;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Job_Runner {
	public const HOOK = 'feuer_einsatz_run_jobs';
	public const CONTINUE_HOOK = 'feuer_einsatz_continue_jobs';
	private const BATCH_SIZE = 25;

	public static function register(): void {
		add_filter( 'cron_schedules', array( self::class, 'schedule_interval' ) );
		add_action( self::HOOK, array( self::class, 'run_next' ) );
		add_action( self::CONTINUE_HOOK, array( self::class, 'run_next' ) );
		add_action( 'init', array( self::class, 'ensure_scheduled' ), 30 );
	}

	public static function schedule_interval( array $schedules ): array {
		$schedules['feuer_einsatz_five_minutes'] = array( 'interval' => 300, 'display' => __( 'Alle fünf Minuten (Einsatzberichte)', 'feuer-einsatz' ) );
		return $schedules;
	}

	public static function ensure_scheduled(): void {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 60, 'feuer_einsatz_five_minutes', self::HOOK );
		}
	}

	/** @return string|WP_Error */
	public static function queue_event_date_backfill() {
		global $wpdb;
		$jobs = Schema::table_names()['jobs'];
		$active = $wpdb->get_var( $wpdb->prepare( "SELECT uuid FROM {$jobs} WHERE job_type = %s AND status IN (%s,%s,%s) LIMIT 1", 'event_date_backfill', 'queued', 'running', 'interrupted' ) );
		if ( '' !== $wpdb->last_error ) {
			return new WP_Error( 'feuer_einsatz_job_duplicate_check_failed', __( 'Vor dem Start konnte nicht geprüft werden, ob bereits eine Datumsaufgabe läuft. Prüfen Sie die Datenbankverbindung und das Serverprotokoll.', 'feuer-einsatz' ) );
		}
		if ( is_string( $active ) && '' !== $active ) {
			return new WP_Error( 'feuer_einsatz_job_already_active', sprintf( __( 'Eine Datumsaufgabe ist bereits aktiv: %s. Öffnen Sie die Aufgabenliste, bevor Sie eine neue Aufgabe anlegen.', 'feuer-einsatz' ), $active ) );
		}
		$table = $wpdb->posts;
		$count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE post_type = %s AND post_status NOT IN ('trash','auto-draft')", Report_Type::NAME ) );
		if ( '' !== $wpdb->last_error || null === $count ) {
			return new WP_Error( 'feuer_einsatz_job_count_failed', __( 'Die Anzahl der Einsatzberichte konnte nicht gelesen werden. Die Aufgabe wurde nicht angelegt; prüfen Sie die Datenbankverbindung und das Serverprotokoll.', 'feuer-einsatz' ) );
		}
		return ( new Job_Repository() )->create( 'event_date_backfill', (int) $count );
	}

	/** @return string|WP_Error */
	public static function queue_category_identity_backfill() {
		global $wpdb;
		$type = 'category_identity_backfill';
		$jobs = Schema::table_names()['jobs'];
		$active = $wpdb->get_var( $wpdb->prepare( "SELECT uuid FROM {$jobs} WHERE job_type = %s AND status IN (%s,%s,%s) LIMIT 1", $type, 'queued', 'running', 'interrupted' ) );
		if ( '' !== $wpdb->last_error ) {
			return new WP_Error( 'feuer_einsatz_category_job_duplicate_check_failed', __( 'Vor dem Start konnte nicht geprüft werden, ob bereits eine Kategorie-ID-Aufgabe läuft. Prüfen Sie die Datenbankverbindung und das Serverprotokoll.', 'feuer-einsatz' ) );
		}
		if ( is_string( $active ) && '' !== $active ) {
			return new WP_Error( 'feuer_einsatz_category_job_already_active', sprintf( __( 'Eine Kategorie-ID-Aufgabe ist bereits aktiv: %s. Öffnen Sie die Aufgabenliste, bevor Sie eine neue Aufgabe anlegen.', 'feuer-einsatz' ), $active ) );
		}
		$taxonomies = $wpdb->term_taxonomy;
		$count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$taxonomies} WHERE taxonomy = %s", Category_Taxonomy::NAME ) );
		if ( '' !== $wpdb->last_error || null === $count ) {
			return new WP_Error( 'feuer_einsatz_category_job_count_failed', __( 'Die Einsatzkategorien konnten vor dem Start nicht gezählt werden. Prüfen Sie die WordPress-Datenbank und das Serverprotokoll.', 'feuer-einsatz' ) );
		}
		return ( new Job_Repository() )->create( $type, (int) $count );
	}

	/** @return true|WP_Error */
	public static function run_next() {
		global $wpdb;
		$repository = new Job_Repository();
		$expired = $repository->mark_expired_interrupted();
		if ( is_wp_error( $expired ) ) {
			return $expired;
		}
		$table = Schema::table_names()['jobs'];
		$job = $wpdb->get_row( $wpdb->prepare( "SELECT uuid, job_type FROM {$table} WHERE job_type IN (%s,%s,%s,%s,%s) AND status IN (%s,%s) ORDER BY created_at ASC LIMIT 1", 'event_date_backfill', 'category_identity_backfill', 'archive_export', 'archive_plan', 'archive_media_collect', 'queued', 'interrupted' ), ARRAY_A );
		if ( '' !== $wpdb->last_error ) {
			return new WP_Error( 'feuer_einsatz_job_queue_read_failed', __( 'Die wartenden Aufgaben konnten nicht gelesen werden. Prüfen Sie die Datenbankverbindung und das Serverprotokoll.', 'feuer-einsatz' ) );
		}
		if ( ! is_array( $job ) || empty( $job['uuid'] ) ) {
			return true;
		}
		$uuid = (string) $job['uuid'];
		$token = $repository->claim( $uuid );
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		try {
			$result = match ( $job['job_type'] ) {
				'category_identity_backfill' => self::run_category_identity_batch( $repository, $uuid, $token ),
				'archive_export' => Archive_Export_Runner::run_batch( $repository, $uuid, $token ),
				'archive_plan' => Archive_Plan_Runner::run_batch( $repository, $uuid, $token ),
				'archive_media_collect' => \FeuerEinsatz\Archives\Archive_Report_Media_Job::run_batch( $repository, $uuid, $token ),
				default => self::run_event_date_batch( $repository, $uuid, $token ),
			};
		} catch ( \Throwable $exception ) {
			$result = new WP_Error( 'feuer_einsatz_job_exception', sprintf( __( 'Die Hintergrundaufgabe wurde durch einen unerwarteten Fehler unterbrochen: %s. Prüfen Sie den Aufgabenstand und das Serverprotokoll.', 'feuer-einsatz' ), $exception->getMessage() ) );
		}
		if ( is_wp_error( $result ) ) {
			// A lost lease belongs to a newer worker; never change its state.
			if ( 'feuer_einsatz_job_lease_lost' !== $result->get_error_code() ) {
				$message = implode( ' ', $result->get_error_messages() );
				$finished = $repository->finish( $uuid, $token, false, 'job_failed', $result->get_error_code() . ': ' . $message );
				if ( is_wp_error( $finished ) ) {
					$result->add( $finished->get_error_code(), implode( ' ', $finished->get_error_messages() ) );
				}
			}
			return $result;
		}
		// A separate one-shot hook advances the queue promptly while the recurring
		// hook remains a fallback when a request or cron spawn is interrupted.
		if ( ! wp_next_scheduled( self::CONTINUE_HOOK ) ) {
			wp_schedule_single_event( time() + 10, self::CONTINUE_HOOK );
		}
		return true;
	}

	/** @return true|WP_Error */
	private static function run_category_identity_batch( Job_Repository $repository, string $uuid, string $token ) {
		global $wpdb;
		$checkpoint = $repository->owned_checkpoint( $uuid, $token );
		if ( is_wp_error( $checkpoint ) ) {
			return $checkpoint;
		}
		$cursor = isset( $checkpoint['term_id'] ) ? absint( $checkpoint['term_id'] ) : 0;
		$done = isset( $checkpoint['done'] ) ? absint( $checkpoint['done'] ) : 0;
		$status = $repository->status( $uuid );
		if ( is_wp_error( $status ) || ! is_array( $status ) ) {
			return is_wp_error( $status ) ? $status : new WP_Error( 'feuer_einsatz_category_job_missing', __( 'Die Kategorie-ID-Aufgabe wurde nach der Übernahme nicht gefunden. Der Lauf wurde gestoppt.', 'feuer-einsatz' ) );
		}
		$terms = $wpdb->terms;
		$taxonomies = $wpdb->term_taxonomy;
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT t.term_id FROM {$terms} t INNER JOIN {$taxonomies} tt ON tt.term_id = t.term_id WHERE tt.taxonomy = %s AND t.term_id > %d ORDER BY t.term_id ASC LIMIT %d", Category_Taxonomy::NAME, $cursor, self::BATCH_SIZE ) );
		if ( '' !== $wpdb->last_error || ! is_array( $ids ) ) {
			return new WP_Error( 'feuer_einsatz_category_job_read_failed', __( 'Die nächste Portion Einsatzkategorien konnte nicht gelesen werden. Der Lauf wurde gestoppt; prüfen Sie die Datenbankverbindung und das Serverprotokoll.', 'feuer-einsatz' ) );
		}
		if ( ! $ids ) {
			return $repository->finish( $uuid, $token, true, 'completed' );
		}
		$identity = new Category_Identity();
		foreach ( $ids as $id ) {
			$owned = $repository->owned_checkpoint( $uuid, $token );
			if ( is_wp_error( $owned ) ) {
				return $owned;
			}
			$assigned = $identity->ensure( (int) $id );
			if ( is_wp_error( $assigned ) ) {
				return $assigned;
			}
			$cursor = (int) $id;
			++$done;
			$total = max( (int) $status['progress_total'], $done );
			$saved = $repository->checkpoint( $uuid, $token, 'indexing_categories', $done, $total, array( 'term_id' => $cursor, 'done' => $done ) );
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}
		}
		return $repository->yield_batch( $uuid, $token );
	}

	/** @return true|WP_Error */
	private static function run_event_date_batch( Job_Repository $repository, string $uuid, string $token ) {
		global $wpdb;
		$checkpoint = $repository->owned_checkpoint( $uuid, $token );
		if ( is_wp_error( $checkpoint ) ) {
			return $checkpoint;
		}
		$cursor = isset( $checkpoint['post_id'] ) ? absint( $checkpoint['post_id'] ) : 0;
		$done = isset( $checkpoint['done'] ) ? absint( $checkpoint['done'] ) : 0;
		$status = $repository->status( $uuid );
		if ( is_wp_error( $status ) || ! is_array( $status ) ) {
			return is_wp_error( $status ) ? $status : new WP_Error( 'feuer_einsatz_job_missing', __( 'Die Aufgabe wurde nach der Übernahme nicht gefunden. Der Lauf wurde gestoppt.', 'feuer-einsatz' ) );
		}
		$posts = $wpdb->posts;
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$posts} WHERE ID > %d AND post_type = %s AND post_status NOT IN ('trash','auto-draft') ORDER BY ID ASC LIMIT %d", $cursor, Report_Type::NAME, self::BATCH_SIZE ) );
		if ( '' !== $wpdb->last_error || ! is_array( $ids ) ) {
			return new WP_Error( 'feuer_einsatz_job_posts_read_failed', __( 'Die nächste Portion von Einsatzberichten konnte nicht gelesen werden. Der Lauf wurde gestoppt; prüfen Sie die Datenbankverbindung und das Serverprotokoll.', 'feuer-einsatz' ) );
		}
		if ( ! $ids ) {
			return $repository->finish( $uuid, $token, true, 'completed' );
		}
		foreach ( $ids as $id ) {
			$owned = $repository->owned_checkpoint( $uuid, $token );
			if ( is_wp_error( $owned ) ) {
				return $owned;
			}
			$place = get_post_meta( (int) $id, '_feuer_einsatz_private_place', true );
			$identity = ( new Report_Identity() )->ensure( (int) $id );
			if ( is_wp_error( $identity ) ) {
				return $identity;
			}
			$date = is_array( $place ) && isset( $place['event_date'] ) && is_string( $place['event_date'] ) ? $place['event_date'] : '';
			if ( '' !== $date && ! self::valid_date( $date ) ) {
				return new WP_Error( 'feuer_einsatz_job_invalid_event_date', sprintf( __( 'Bericht %d enthält ein ungültiges Einsatzdatum. Korrigieren Sie den Bericht und starten Sie die Aufgabe erneut.', 'feuer-einsatz' ), (int) $id ) );
			}
			update_post_meta( (int) $id, '_feuer_einsatz_event_date', $date );
			if ( $date !== get_post_meta( (int) $id, '_feuer_einsatz_event_date', true ) ) {
				return new WP_Error( 'feuer_einsatz_job_date_write_failed', sprintf( __( 'Das Einsatzdatum von Bericht %d konnte nicht gespeichert werden. Prüfen Sie die Schreibrechte der Datenbank und das Serverprotokoll.', 'feuer-einsatz' ), (int) $id ) );
			}
			$cursor = (int) $id;
			++$done;
			$total = max( (int) $status['progress_total'], $done );
			$saved = $repository->checkpoint( $uuid, $token, 'indexing_dates', $done, $total, array( 'post_id' => $cursor, 'done' => $done ) );
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}
		}
		return $repository->yield_batch( $uuid, $token );
	}

	private static function valid_date( string $date ): bool {
		$parts = array();
		return 1 === preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $parts ) && checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] );
	}
}
