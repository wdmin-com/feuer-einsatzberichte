<?php
/**
 * Administrator controls and visible job diagnostics.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Jobs;

use FeuerEinsatz\Core\Admin_Notices;
use FeuerEinsatz\Archives\Archive_Export_Runner;
use FeuerEinsatz\Archives\Archive_Plan_Store;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Jobs_Admin {
	private const PAGE = 'feuer-einsatz-jobs';

	public static function register(): void {
		add_action( 'admin_notices', array( self::class, 'failure_notice' ) );
		add_action( 'admin_post_feuer_einsatz_queue_dates', array( self::class, 'queue_dates' ) );
		add_action( 'admin_post_feuer_einsatz_queue_category_ids', array( self::class, 'queue_category_ids' ) );
		add_action( 'admin_post_feuer_einsatz_queue_archive_export', array( self::class, 'queue_archive_export' ) );
		add_action( 'admin_post_feuer_einsatz_run_job_batch', array( self::class, 'run_batch' ) );
	}

	public static function failure_notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) return;
		$failures = ( new Job_Repository() )->failures();
		if ( is_wp_error( $failures ) ) { self::error( $failures ); return; }
		if ( 0 === $failures['count'] ) return;
		echo '<div class="notice notice-error"><p><strong>' . esc_html( sprintf( __( '%d Hintergrundaufgaben sind fehlgeschlagen.', 'feuer-einsatz' ), $failures['count'] ) ) . '</strong> ' . esc_html__( 'Bis zu fünf zuletzt fehlgeschlagene Aufgaben mit vollständiger Fehlerbeschreibung:', 'feuer-einsatz' ) . '</p><ul>';
		foreach ( $failures['items'] as $job ) {
			$message = '' !== (string) $job['error_message'] ? (string) $job['error_message'] : __( 'Keine Fehlerbeschreibung gespeichert. Prüfen Sie den Aufgabenstatus und das Serverprotokoll.', 'feuer-einsatz' );
			echo '<li><code>' . esc_html( $job['uuid'] ) . '</code> (' . esc_html( $job['job_type'] ) . '): ' . nl2br( esc_html( $message ) ) . '</li>';
		}
		$url = add_query_arg( array( 'page' => self::PAGE ), admin_url( 'admin.php' ) );
		echo '</ul><p><a href="' . esc_url( $url ) . '">' . esc_html__( 'Alle Aufgaben und weitere Fehler ansehen', 'feuer-einsatz' ) . '</a></p></div>';
	}

	public static function queue_dates(): void {
		self::authorize( 'feuer_einsatz_queue_dates' );
		self::redirect_result( Job_Runner::queue_event_date_backfill(), 'queued' );
	}

	public static function queue_category_ids(): void {
		self::authorize( 'feuer_einsatz_queue_category_ids' );
		self::redirect_result( Job_Runner::queue_category_identity_backfill(), 'categories_queued' );
	}

	public static function queue_archive_export(): void {
		self::authorize( 'feuer_einsatz_queue_archive_export' );
		self::redirect_result( Archive_Export_Runner::queue(), 'archive_queued' );
	}

	public static function run_batch(): void {
		self::authorize( 'feuer_einsatz_run_job_batch' );
		self::redirect_result( Job_Runner::run_next(), 'batch_ran' );
	}

	private static function authorize( string $action ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sie dürfen Hintergrundaufgaben nicht verwalten.', 'feuer-einsatz' ) );
		}
		check_admin_referer( $action );
	}

	private static function redirect_result( $result, string $success ): void {
		$args = array( 'page' => self::PAGE );
		if ( is_wp_error( $result ) ) {
			$args['job_error_notice'] = Admin_Notices::store_error( $result );
		} else {
			$args['job_message'] = $success;
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sie dürfen Hintergrundaufgaben nicht anzeigen.', 'feuer-einsatz' ) );
		}
		echo '<div class="wrap">';
		\FeuerEinsatz\Admin\Admin_Ui::page_header( __( 'Hintergrundaufgaben', 'feuer-einsatz' ) );
		self::render_body();
		echo '</div>';
	}

	/** Job list, notices and actions; shown under Logs › Hintergrundaufgaben. */
	public static function render_body(): void {
		if ( isset( $_GET['plan_uuid'] ) ) {
			self::render_plan();
			return;
		}
		if ( isset( $_GET['job_error_notice'] ) && is_scalar( $_GET['job_error_notice'] ) ) {
			$notice = Admin_Notices::get_error( sanitize_text_field( wp_unslash( (string) $_GET['job_error_notice'] ) ) );
			echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Die Aufgabe ist fehlgeschlagen. Vollständige Fehlerbeschreibung:', 'feuer-einsatz' ) . '</strong></p><ul>';
			$messages = $notice['messages'] ?: array( __( 'Die gespeicherte Fehlerbeschreibung ist nicht mehr verfügbar. Prüfen Sie den Aufgabenstatus und das Serverprotokoll.', 'feuer-einsatz' ) );
			foreach ( $messages as $message ) {
				echo '<li>' . esc_html( $message ) . '</li>';
			}
			echo '</ul></div>';
		}
		$message = isset( $_GET['job_message'] ) ? sanitize_key( wp_unslash( (string) $_GET['job_message'] ) ) : '';
		if ( 'queued' === $message ) {
			echo '<div class="notice notice-success"><p>' . esc_html__( 'Die Datumsaufgabe wurde in die Warteschlange gestellt.', 'feuer-einsatz' ) . '</p></div>';
		} elseif ( 'categories_queued' === $message ) {
			echo '<div class="notice notice-success"><p>' . esc_html__( 'Die Aufgabe für dauerhafte Kategorie-IDs wurde in die Warteschlange gestellt.', 'feuer-einsatz' ) . '</p></div>';
		} elseif ( 'archive_queued' === $message ) {
			echo '<div class="notice notice-success"><p>' . esc_html__( 'Der Archivexport wurde in die Warteschlange gestellt. Das geprüfte ZIP erscheint nach Abschluss unter „Archive“; der Export ändert keine Berichte.', 'feuer-einsatz' ) . '</p></div>';
		} elseif ( 'batch_ran' === $message ) {
			echo '<div class="notice notice-success"><p>' . esc_html__( 'Die nächste verfügbare Portion wurde bearbeitet. Laden Sie die Liste für den aktuellen Stand neu.', 'feuer-einsatz' ) . '</p></div>';
		}
		$repository = new Job_Repository();
		$expired = $repository->mark_expired_interrupted();
		if ( is_wp_error( $expired ) ) {
			self::error( $expired );
		}
		$page_value = isset( $_GET['job_page'] ) && is_scalar( $_GET['job_page'] ) ? wp_unslash( (string) $_GET['job_page'] ) : '1';
		$page_number = ctype_digit( $page_value ) ? max( 1, min( 20001, (int) $page_value ) ) : 1;
		$jobs = $repository->recent( ( $page_number - 1 ) * 50 );
		if ( is_wp_error( $jobs ) ) {
			self::error( $jobs );
			$jobs = array();
		}
		echo '<p>' . esc_html__( 'WordPress-Cron prüft die Warteschlange mindestens alle fünf Minuten und plant nach einer bearbeiteten Portion den nächsten Lauf. Die Ausführung benötigt Website-Aufrufe oder einen System-Cron für wp-cron.php. Alternativ können Sie eine Portion hier manuell starten.', 'feuer-einsatz' ) . '</p>';
		$next_run = wp_next_scheduled( Job_Runner::HOOK );
		if ( false === $next_run ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Für Einsatzberichte ist kein nächster WordPress-Cron-Lauf registriert. Wartende Aufgaben bleiben liegen. Aktivieren Sie das Plugin erneut oder prüfen Sie die Cron-Konfiguration; bis dahin können Sie eine Portion hier manuell starten.', 'feuer-einsatz' ) . '</p></div>';
		} elseif ( $next_run < time() - 600 ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'Der nächste geplante Lauf ist seit mehr als zehn Minuten überfällig. WordPress-Cron verarbeitet die Warteschlange derzeit möglicherweise nicht. Prüfen Sie Website-Aufrufe oder den System-Cron und starten Sie bei Bedarf eine Portion manuell.', 'feuer-einsatz' ) . '</p></div>';
		}
		if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
			echo '<div class="notice notice-info"><p>' . esc_html__( 'Automatische WordPress-Cron-Aufrufe sind in dieser Installation deaktiviert. Ein System-Cron muss wp-cron.php regelmäßig aufrufen; ohne ihn laufen Aufgaben nur über die manuelle Schaltfläche.', 'feuer-einsatz' ) . '</p></div>';
		}
		self::form( 'feuer_einsatz_queue_dates', __( 'Datumsindex für vorhandene Berichte aufbauen', 'feuer-einsatz' ) );
		self::form( 'feuer_einsatz_queue_category_ids', __( 'Dauerhafte IDs für vorhandene Kategorien aufbauen', 'feuer-einsatz' ) );
		echo '<div class="notice notice-warning"><p>' . esc_html__( 'Der Archivexport erstellt noch keinen durchgehend konsistenten Datenbankschnappschuss. Änderungen an Einsätzen oder Einstellungen während des Exports können im ZIP fehlen, auch wenn die Aufgabe erfolgreich endet. Verwenden Sie diesen Export noch nicht als garantierte Sicherung vor einem Update.', 'feuer-einsatz' ) . '</p></div>';
		self::form( 'feuer_einsatz_queue_archive_export', __( 'Portables ZIP-Archiv erstellen', 'feuer-einsatz' ) );
		self::form( 'feuer_einsatz_run_job_batch', __( 'Nächste Portion jetzt ausführen', 'feuer-einsatz' ) );
		echo '<h2>' . esc_html__( 'Letzte Aufgaben', 'feuer-einsatz' ) . '</h2><table class="widefat striped"><thead><tr><th>' . esc_html__( 'ID', 'feuer-einsatz' ) . '</th><th>' . esc_html__( 'Typ', 'feuer-einsatz' ) . '</th><th>' . esc_html__( 'Status', 'feuer-einsatz' ) . '</th><th>' . esc_html__( 'Fortschritt', 'feuer-einsatz' ) . '</th><th>' . esc_html__( 'Letzte Aktivität (UTC)', 'feuer-einsatz' ) . '</th><th>' . esc_html__( 'Fehler', 'feuer-einsatz' ) . '</th></tr></thead><tbody>';
		foreach ( $jobs as $job ) {
			$stage = match ( $job['stage'] ) {
				'preparing_legacy_reports' => __( 'Alte Einsatzberichte werden portionsweise vorbereitet', 'feuer-einsatz' ),
				'legacy_reports_prepared' => __( 'Vorbereitete Einsatzberichte wurden gegen das Archiv geprüft', 'feuer-einsatz' ),
				'planning_legacy_reports' => __( 'Alte Einsatzberichte werden mit der Website verglichen', 'feuer-einsatz' ),
				'checking_legacy_references' => __( 'Kategoriezuordnungen im alten Archiv werden geprüft', 'feuer-einsatz' ),
				'verifying_legacy_reports' => __( 'Vergleich alter Einsatzberichte wird erneut geprüft', 'feuer-einsatz' ),
				'export_verify_source' => __( 'Quelldaten werden erneut geprüft', 'feuer-einsatz' ),
				'export_packaging' => __( 'ZIP wird erstellt und geprüft', 'feuer-einsatz' ),
				'archive_ready' => __( 'Archiv fertig', 'feuer-einsatz' ),
				'plan_prepared' => __( 'Archivplan vorbereitet', 'feuer-einsatz' ),
				'planning_archive' => __( 'Archivplan wird erstellt', 'feuer-einsatz' ),
				'checking_references' => __( 'Archivzuordnungen werden geprüft', 'feuer-einsatz' ),
				'verifying_plan' => __( 'Vergleichsergebnisse werden erneut geprüft', 'feuer-einsatz' ),
				'plan_ready' => __( 'Teilplan erstellt; Konfliktprüfung und Wiederherstellung nicht abgeschlossen', 'feuer-einsatz' ),
				default => $job['stage'],
			};
			$link = '';
			if ( 'archive_plan' === $job['job_type'] && 'completed' === $job['status'] && 'plan_ready' === $job['stage'] ) {
				$url = add_query_arg( array( 'page' => self::PAGE, 'plan_uuid' => $job['uuid'], 'plan_offset' => 0 ), admin_url( 'admin.php' ) );
				$link = '<br><a href="' . esc_url( $url ) . '">' . esc_html__( 'Teilplan ansehen', 'feuer-einsatz' ) . '</a>';
			}
			echo '<tr><td><code>' . esc_html( $job['uuid'] ) . '</code>' . $link . '</td><td>' . esc_html( $job['job_type'] ) . '</td><td>' . esc_html( $job['status'] . ' / ' . $stage ) . '</td><td>' . esc_html( $job['progress_done'] . ' / ' . $job['progress_total'] ) . '</td><td>' . esc_html( $job['last_activity_at'] ) . '</td><td>' . esc_html( $job['error_message'] ?? '' ) . '</td></tr>';
		}
		if ( ! $jobs ) {
			echo '<tr><td colspan="6">' . esc_html__( 'Noch keine Aufgaben vorhanden.', 'feuer-einsatz' ) . '</td></tr>';
		}
		echo '</tbody></table>';
		if ( $page_number > 1 ) echo '<p><a class="button" href="' . esc_url( add_query_arg( array( 'page' => self::PAGE, 'job_page' => $page_number - 1 ), admin_url( 'admin.php' ) ) ) . '">' . esc_html__( 'Vorherige Aufgaben', 'feuer-einsatz' ) . '</a></p>';
		if ( 50 === count( $jobs ) && $page_number < 20001 ) echo '<p><a class="button" href="' . esc_url( add_query_arg( array( 'page' => self::PAGE, 'job_page' => $page_number + 1 ), admin_url( 'admin.php' ) ) ) . '">' . esc_html__( 'Ältere Aufgaben', 'feuer-einsatz' ) . '</a></p>';
	}

	private static function render_plan(): void {
		$uuid = is_scalar( $_GET['plan_uuid'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['plan_uuid'] ) ) : '';
		$raw_offset = isset( $_GET['plan_offset'] ) && is_scalar( $_GET['plan_offset'] ) ? (string) wp_unslash( $_GET['plan_offset'] ) : '0';
		if ( 1 !== preg_match( '/^(0|[1-9][0-9]{0,17})$/D', $raw_offset ) || (float) $raw_offset > PHP_INT_MAX ) {
			self::error( new WP_Error( 'feuer_einsatz_plan_offset_invalid', __( 'Die Position im Archivplan ist ungültig. Öffnen Sie den Plan erneut aus der Aufgabenliste.', 'feuer-einsatz' ) ) );
			return;
		}
		$offset = (int) $raw_offset;
		$plan = ( new Job_Repository() )->completed_archive_plan( $uuid );
		if ( is_wp_error( $plan ) ) { self::error( $plan ); return; }
		echo '<h2>' . esc_html__( 'Archiv-Teilplan', 'feuer-einsatz' ) . '</h2><p>' . esc_html__( 'Diese Übersicht zeigt gespeicherte Vergleichsergebnisse zum Zeitpunkt der Planung. Sie ist keine vollständige Wiederherstellungsfreigabe; Daten wurden nicht wiederhergestellt. Änderungen seit der Planung sind nicht enthalten.', 'feuer-einsatz' ) . '</p>';
		if ( $offset === $plan['offset'] ) { echo '<p>' . esc_html__( 'Ende des Teilplans.', 'feuer-einsatz' ) . '</p>'; return; }
		if ( $offset > $plan['offset'] ) { self::error( new WP_Error( 'feuer_einsatz_plan_offset_invalid', __( 'Die Position liegt hinter dem Ende des Archivplans.', 'feuer-einsatz' ) ) ); return; }
		$page = ( new Archive_Plan_Store() )->read( $uuid, $plan['archive_sha256'], $offset );
		if ( is_wp_error( $page ) ) { self::error( $page ); return; }
		if ( $page['offset'] > $plan['offset'] ) { self::error( new WP_Error( 'feuer_einsatz_plan_page_invalid', __( 'Die Planportion reicht über das gespeicherte Planende hinaus. Erstellen Sie einen neuen Plan.', 'feuer-einsatz' ) ) ); return; }
		if ( in_array( $page['kind'], array( 'legacy_reports', 'legacy_keyword_terms', 'legacy_terms', 'legacy_attachments', 'legacy_participants', 'legacy_stats', 'legacy_organizations' ), true ) ) echo '<p>' . esc_html__( 'Dieser Teilplan zeigt nur die ausdrücklich aufgeführten Archivsektionen und mögliche Konflikte. Zuordnungen sowie Teilnehmer, Organisationen, Medien und weitere Daten sind noch nicht vollständig geplant.', 'feuer-einsatz' ) . '</p>';
		echo '<p><strong>' . esc_html__( 'Sektion:', 'feuer-einsatz' ) . '</strong> ' . esc_html( $page['kind'] ) . '</p>';
		if ( ! $page['decisions'] ) echo '<p>' . esc_html__( 'Für diesen Indexeintrag gibt es keine Vergleichsentscheidung.', 'feuer-einsatz' ) . '</p>';
		foreach ( $page['decisions'] as $decision ) {
			$json = wp_json_encode( $decision, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			if ( ! is_string( $json ) ) { self::error( new WP_Error( 'feuer_einsatz_plan_display_failed', __( 'Eine Planentscheidung konnte nicht vollständig dargestellt werden. Erstellen Sie einen neuen Plan.', 'feuer-einsatz' ) ) ); return; }
			echo '<pre style="white-space:pre-wrap;overflow-wrap:anywhere">' . esc_html( $json ) . '</pre>';
		}
		$url = add_query_arg( array( 'page' => self::PAGE, 'plan_uuid' => $uuid, 'plan_offset' => $page['offset'] ), admin_url( 'admin.php' ) );
		echo '<p><a class="button" href="' . esc_url( $url ) . '">' . esc_html__( 'Nächste Portion', 'feuer-einsatz' ) . '</a></p>';
	}

	private static function form( string $action, string $label ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( $action ) . '">';
		wp_nonce_field( $action );
		echo '<p><button class="button" type="submit">' . esc_html( $label ) . '</button></p></form>';
	}

	private static function error( WP_Error $error ): void {
		echo '<div class="notice notice-error"><ul>';
		foreach ( $error->get_error_messages() as $message ) {
			echo '<li>' . esc_html( $message ) . '</li>';
		}
		echo '</ul></div>';
	}
}
