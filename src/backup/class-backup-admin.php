<?php
/**
 * Screen "Sicherung & Wiederherstellung": backups, restore plan with
 * confirmation, history with rollback, saved plugin versions.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Backup;

use FeuerEinsatz\Core\Admin_Notices;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Backup_Admin {
	public const PAGE = 'feuer-einsatz-backup';

	public static function register(): void {
		foreach ( array( 'create', 'plan', 'apply', 'rollback', 'download', 'upload', 'version_rollback', 'verify', 'probe' ) as $action ) {
			add_action( 'admin_post_feuer_einsatz_backup_' . $action, array( self::class, 'handle_' . $action ) );
		}
	}

	private static function guard( string $nonce ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sie dürfen Sicherungen nicht verwalten.', 'feuer-einsatz' ), 403 );
		}
		check_admin_referer( $nonce );
	}

	private static function field( string $name ): string {
		return isset( $_POST[ $name ] ) && is_scalar( $_POST[ $name ] ) ? sanitize_text_field( wp_unslash( (string) $_POST[ $name ] ) ) : '';
	}

	private static function back( array $args, $result = null ): void {
		if ( $result instanceof WP_Error ) {
			$args['backup_message'] = 'error';
			$args['backup_error']   = Admin_Notices::store_error( $result );
		}
		wp_safe_redirect( add_query_arg( array_merge( array( 'page' => self::PAGE ), $args ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function handle_create(): void {
		self::guard( 'feuer_einsatz_backup_create' );
		$reason = 'year-end' === self::field( 'reason' ) ? 'year-end' : 'manual';
		$label  = self::field( 'label' );
		if ( 'year-end' === $reason && '' === $label ) {
			$label = sprintf( /* translators: %s: year */ __( 'Jahresabschluss %s', 'feuer-einsatz' ), (string) ( (int) wp_date( 'Y' ) - 1 ) );
		}
		$result = ( new Snapshot_Writer() )->create( $reason, $label );
		$back   = self::field( 'return' );
		if ( '' !== $back && ! is_wp_error( $result ) && str_starts_with( $back, admin_url() ) ) {
			wp_safe_redirect( add_query_arg( 'fe_done', 'backup', $back ) );
			exit;
		}
		self::back( array( 'backup_message' => 'created' ), $result );
	}

	public static function handle_probe(): void {
		self::guard( 'feuer_einsatz_backup_probe' );
		$probe = Backup_Scheduler::run_probe();
		self::back( array( 'backup_message' => $probe['ok'] ? 'probe_ok' : 'error' ), $probe['ok'] ? null : new WP_Error( 'feuer_einsatz_probe_failed', (string) $probe['message'] ) );
	}

	public static function handle_verify(): void {
		self::guard( 'feuer_einsatz_backup_verify' );
		$file = self::field( 'file' );
		$path = Backup_Store::snapshot_path( $file );
		$reader = is_wp_error( $path ) ? $path : ( new Snapshot_Reader() )->open( $path, true );
		if ( ! is_wp_error( $reader ) ) {
			$reader->close();
			$sidecar = json_decode( (string) @file_get_contents( substr( $path, 0, -4 ) . '.json' ), true );
			if ( is_array( $sidecar ) ) {
				$sidecar['verified']    = true;
				$sidecar['verified_at'] = gmdate( 'Y-m-d H:i:s' );
				Backup_Store::write_sidecar( $path, $sidecar );
			}
		}
		self::back( array( 'backup_message' => 'verified' ), is_wp_error( $reader ) ? $reader : null );
	}

	public static function handle_plan(): void {
		self::guard( 'feuer_einsatz_backup_plan' );
		$plan = ( new Restore_Engine() )->plan( self::field( 'file' ) );
		if ( is_wp_error( $plan ) ) {
			self::back( array(), $plan );
		}
		self::back( array( 'plan' => $plan['id'] ) );
	}

	public static function handle_apply(): void {
		self::guard( 'feuer_einsatz_backup_apply' );
		$plan_id = self::field( 'plan' );
		if ( '1' !== self::field( 'confirm' ) ) {
			self::back( array( 'plan' => $plan_id ), new WP_Error( 'feuer_einsatz_restore_unconfirmed', __( 'Bitte bestätigen Sie, dass Sie die Auswirkungen geprüft haben. Es wurde nichts wiederhergestellt.', 'feuer-einsatz' ) ) );
		}
		$result = ( new Restore_Engine() )->apply( $plan_id );
		self::back( is_wp_error( $result ) ? array( 'plan' => $plan_id ) : array( 'backup_message' => 'restored' ), $result );
	}

	public static function handle_rollback(): void {
		self::guard( 'feuer_einsatz_backup_rollback' );
		if ( '1' !== self::field( 'confirm' ) ) {
			self::back( array(), new WP_Error( 'feuer_einsatz_rollback_unconfirmed', __( 'Bitte bestätigen Sie das Rückgängigmachen. Es wurde nichts geändert.', 'feuer-einsatz' ) ) );
		}
		$result = ( new Restore_Engine() )->rollback( self::field( 'restore' ), '1' === self::field( 'force' ) );
		self::back( array( 'backup_message' => 'rolled_back' ), $result );
	}

	public static function handle_version_rollback(): void {
		self::guard( 'feuer_einsatz_backup_version_rollback' );
		if ( '1' !== self::field( 'confirm' ) ) {
			self::back( array(), new WP_Error( 'feuer_einsatz_version_unconfirmed', __( 'Bitte bestätigen Sie den Versionswechsel. Es wurde nichts geändert.', 'feuer-einsatz' ) ) );
		}
		$result = ( new Version_Store() )->rollback( self::field( 'file' ), '1' === self::field( 'with_data' ) );
		self::back( array( 'backup_message' => 'version_switched' ), $result );
	}

	public static function handle_download(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sie dürfen Sicherungen nicht herunterladen.', 'feuer-einsatz' ), 403 );
		}
		$file = isset( $_GET['file'] ) && is_scalar( $_GET['file'] ) ? sanitize_file_name( wp_unslash( (string) $_GET['file'] ) ) : '';
		check_admin_referer( 'feuer_einsatz_backup_download_' . $file );
		$path = Backup_Store::snapshot_path( $file );
		if ( is_wp_error( $path ) ) {
			wp_die( esc_html( $path->get_error_message() ), 404 );
		}
		nocache_headers();
		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="' . $file . '"' );
		header( 'Content-Length: ' . (string) filesize( $path ) );
		readfile( $path );
		exit;
	}

	public static function handle_upload(): void {
		self::guard( 'feuer_einsatz_backup_upload' );
		$upload = $_FILES['backup'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( ! is_array( $upload ) || UPLOAD_ERR_OK !== (int) ( $upload['error'] ?? -1 ) || ! is_uploaded_file( (string) $upload['tmp_name'] ) ) {
			self::back( array(), new WP_Error( 'feuer_einsatz_backup_upload_failed', __( 'Die Datei wurde nicht vollständig hochgeladen. Prüfen Sie die maximale Upload-Größe des Servers oder legen Sie die ZIP-Datei per FTP in den Sicherungsordner.', 'feuer-einsatz' ) ) );
		}
		$reader = ( new Snapshot_Reader() )->open( (string) $upload['tmp_name'], true );
		if ( is_wp_error( $reader ) ) {
			self::back( array(), $reader );
		}
		$manifest = $reader->manifest();
		$reader->close();
		$dir  = Backup_Store::directory( 'backups' );
		$name = 'feuer-einsatz-backup-' . gmdate( 'Ymd-His' ) . '-uploaded-' . substr( str_replace( '-', '', wp_generate_uuid4() ), 0, 8 ) . '.zip';
		if ( is_wp_error( $dir ) || ! move_uploaded_file( (string) $upload['tmp_name'], $dir . '/' . $name ) ) {
			self::back( array(), is_wp_error( $dir ) ? $dir : new WP_Error( 'feuer_einsatz_backup_upload_failed', __( 'Die hochgeladene Sicherung konnte nicht gespeichert werden.', 'feuer-einsatz' ) ) );
		}
		Backup_Store::write_sidecar( $dir . '/' . $name, array( 'id' => (string) $manifest['id'], 'file' => $name, 'reason' => 'uploaded', 'label' => sprintf( __( 'Hochgeladen; ursprünglich %1$s von %2$s', 'feuer-einsatz' ), (string) $manifest['created_at'], (string) $manifest['site_url'] ), 'created_at' => (string) $manifest['created_at'], 'plugin_version' => (string) $manifest['plugin_version'], 'schema_version' => (string) $manifest['schema_version'], 'counts' => array_map( static fn( $t ) => (int) ( $t['rows'] ?? 0 ), (array) $manifest['tables'] ), 'file_count' => count( (array) $manifest['files'] ), 'problems' => (array) ( $manifest['problems'] ?? array() ), 'verified' => true, 'verified_at' => gmdate( 'Y-m-d H:i:s' ) ) );
		self::back( array( 'backup_message' => 'uploaded' ) );
	}

	/* ------------------------------------------------------------------ */

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sie dürfen Sicherungen nicht verwalten.', 'feuer-einsatz' ), 403 );
		}
		echo '<div class="wrap feuer-einsatz-backup">';
		\FeuerEinsatz\Admin\Admin_Ui::page_header( __( 'Sicherung & Wiederherstellung', 'feuer-einsatz' ) );
		self::notices();
		$plan_id = isset( $_GET['plan'] ) && is_scalar( $_GET['plan'] ) ? sanitize_key( wp_unslash( (string) $_GET['plan'] ) ) : '';
		if ( '' !== $plan_id ) {
			self::render_plan( $plan_id );
			echo '</div>';
			return;
		}
		if ( \FeuerEinsatz\Archives\Legacy_Import_Admin::render_review() ) {
			echo '</div>';
			return;
		}
		$items = Backup_Store::all();
		if ( is_wp_error( $items ) ) {
			self::error( $items );
			echo '</div>';
			return;
		}
		$sections = array(
			static fn() => self::render_status( $items ),
			static fn() => self::render_backups( $items ),
			static fn() => self::render_history(),
			static fn() => self::render_versions(),
			static fn() => \FeuerEinsatz\Archives\Legacy_Import_Admin::render_section(),
		);
		foreach ( $sections as $section ) {
			echo '<section class="feuer-einsatz-section">';
			$section();
			echo '</section>';
		}
		echo '</div>';
	}

	private static function notices(): void {
		$token = isset( $_GET['backup_error'] ) && is_scalar( $_GET['backup_error'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['backup_error'] ) ) : '';
		if ( '' !== $token ) {
			$notice = Admin_Notices::get_error( $token );
			self::error( new WP_Error( 'feuer_einsatz_backup_error', $notice['messages'] ?: array( __( 'Der Vorgang ist fehlgeschlagen. Die genaue Meldung ist nicht mehr verfügbar.', 'feuer-einsatz' ) ) ) );
			return;
		}
		$message = isset( $_GET['backup_message'] ) ? sanitize_key( wp_unslash( (string) $_GET['backup_message'] ) ) : '';
		$texts   = array(
			'created'          => __( 'Die Sicherung wurde erstellt und vollständig geprüft.', 'feuer-einsatz' ),
			'verified'         => __( 'Die Sicherung ist vollständig und unbeschädigt.', 'feuer-einsatz' ),
			'restored'         => __( 'Die Wiederherstellung ist abgeschlossen. Das Ergebnis der Kontrolle steht im Protokoll unten.', 'feuer-einsatz' ),
			'rolled_back'      => __( 'Die Wiederherstellung wurde rückgängig gemacht. Später geänderte Daten wurden beibehalten; Details im Protokoll.', 'feuer-einsatz' ),
			'version_switched' => __( 'Die gewählte Plugin-Version ist wieder installiert.', 'feuer-einsatz' ),
			'uploaded'         => __( 'Die hochgeladene Sicherung wurde geprüft und gespeichert.', 'feuer-einsatz' ),
			'probe_ok'         => __( 'Probe-Wiederherstellung bestanden: Die neueste Sicherung ist lesbar und passt zu dieser Website. Es wurde nichts verändert.', 'feuer-einsatz' ),
			'legacy_imported'  => __( 'Die Daten aus dem alten Plugin wurden übernommen. Das Ergebnis und eventuelle Hinweise stehen unten unter „Daten aus dem alten Plugin übernehmen“.', 'feuer-einsatz' ),
		);
		if ( isset( $texts[ $message ] ) ) {
			echo '<div class="notice notice-success"><p>' . esc_html( $texts[ $message ] ) . '</p></div>';
		}
	}

	private static function render_status( array $items ): void {
		$settings = Backup_Settings::all();
		$last     = $items[0] ?? null;
		$dir      = Backup_Store::directory( 'backups' );
		echo '<h2>' . esc_html__( 'Übersicht', 'feuer-einsatz' ) . '</h2><table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row">' . esc_html__( 'Letzte Sicherung', 'feuer-einsatz' ) . '</th><td>' . ( $last ? esc_html( self::local_time( (string) $last['created_at'] ) . ' · ' . self::reason_label( (string) $last['reason'] ) ) : esc_html__( 'Noch keine Sicherung vorhanden.', 'feuer-einsatz' ) ) . '</td></tr>';
		$next     = wp_next_scheduled( Backup_Scheduler::HOOK );
		echo '<tr><th scope="row">' . esc_html__( 'Automatische Sicherung', 'feuer-einsatz' ) . '</th><td>' . esc_html( Backup_Settings::describe( $settings ) );
		if ( $next ) {
			echo ' · ' . esc_html__( 'nächste:', 'feuer-einsatz' ) . ' ' . esc_html( wp_date( 'd.m.Y H:i', $next ) );
		}
		$retention = 'gfs' === $settings['retention']
			? sprintf( /* translators: 1: days, 2: weeks, 3: months */ __( 'automatische Sicherungen: je eine der letzten %1$d Tage, %2$d Wochen und %3$d Monate', 'feuer-einsatz' ), (int) $settings['keep_daily'], (int) $settings['keep_weekly'], (int) $settings['keep_monthly'] )
			: sprintf( __( 'es werden die letzten %d Sicherungen je Art aufbewahrt', 'feuer-einsatz' ), (int) $settings['keep_backups'] );
		echo ' · ' . esc_html( $retention ) . ' · <a href="' . esc_url( admin_url( 'admin.php?page=feuer-einsatz-settings&tab=archives' ) ) . '">' . esc_html__( 'ändern', 'feuer-einsatz' ) . '</a></td></tr>';
		$run = Backup_Scheduler::last_run();
		if ( $run ) {
			$text = match ( (string) ( $run['result'] ?? '' ) ) {
				'created'   => __( 'Sicherung erstellt', 'feuer-einsatz' ),
				'unchanged' => __( 'keine Änderungen seit der letzten Sicherung, nichts Neues gespeichert', 'feuer-einsatz' ),
				default     => __( 'fehlgeschlagen:', 'feuer-einsatz' ) . ' ' . (string) ( $run['message'] ?? '' ),
			};
			echo '<tr><th scope="row">' . esc_html__( 'Letzter automatischer Lauf', 'feuer-einsatz' ) . '</th><td>' . esc_html( wp_date( 'd.m.Y H:i', (int) $run['at'] ) . ' · ' . $text ) . '</td></tr>';
		}
		$probe = get_option( Backup_Scheduler::PROBE );
		echo '<tr><th scope="row">' . esc_html__( 'Probe-Wiederherstellung', 'feuer-einsatz' ) . '</th><td>';
		if ( is_array( $probe ) ) {
			echo \FeuerEinsatz\Admin\System_Checks::badge( ! empty( $probe['ok'] ) ? 'ok' : 'error' ) . ' ' . esc_html( wp_date( 'd.m.Y H:i', (int) $probe['at'] ) . ' · ' . (string) $probe['message'] ); // phpcs:ignore WordPress.Security.EscapeOutput -- badge is escaped.
		} else {
			echo esc_html__( 'Noch nicht durchgeführt.', 'feuer-einsatz' );
		}
		echo ' <span class="description">' . esc_html( sprintf( /* translators: %d: days */ __( 'Prüft die neueste Sicherung vollständig und plant eine Wiederherstellung, ohne etwas zu ändern. Automatisch alle %d Tage, wenn eingeschaltet.', 'feuer-einsatz' ), Backup_Scheduler::PROBE_DAYS ) ) . '</span>';
		if ( $items ) {
			self::post_button( 'probe', array(), __( 'Jetzt prüfen', 'feuer-einsatz' ), 'button' );
		}
		echo '</td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Vor Plugin-Updates', 'feuer-einsatz' ) . '</th><td>' . esc_html__( 'Vor jedem Update über WordPress oder WP-CLI wird automatisch eine geprüfte Sicherung und eine Kopie der installierten Version angelegt. Schlägt das fehl, wird das Update gestoppt.', 'feuer-einsatz' ) . '</td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Speicherort', 'feuer-einsatz' ) . '</th><td>' . ( is_wp_error( $dir ) ? esc_html( $dir->get_error_message() ) : '<code>' . esc_html( $dir ) . '</code>' ) . '</td></tr>';
		echo '</tbody></table>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="feuer-einsatz-inline-form"><input type="hidden" name="action" value="feuer_einsatz_backup_create">';
		wp_nonce_field( 'feuer_einsatz_backup_create' );
		echo '<label for="feuer-einsatz-backup-label">' . esc_html__( 'Notiz (optional)', 'feuer-einsatz' ) . '</label> <input type="text" class="regular-text" id="feuer-einsatz-backup-label" name="label" maxlength="120"> ';
		submit_button( __( 'Jetzt sichern', 'feuer-einsatz' ), 'primary', 'submit', false );
		echo '</form>';
	}

	private static function render_backups( array $items ): void {
		echo '<h2>' . esc_html__( 'Vorhandene Sicherungen', 'feuer-einsatz' ) . '</h2>';
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Erstellt', 'feuer-einsatz' ) . '</th><th>' . esc_html__( 'Anlass', 'feuer-einsatz' ) . '</th><th>' . esc_html__( 'Inhalt', 'feuer-einsatz' ) . '</th><th>' . esc_html__( 'Plugin-Version', 'feuer-einsatz' ) . '</th><th>' . esc_html__( 'Größe', 'feuer-einsatz' ) . '</th><th>' . esc_html__( 'Prüfung', 'feuer-einsatz' ) . '</th><th>' . esc_html__( 'Aktionen', 'feuer-einsatz' ) . '</th></tr></thead><tbody>';
		if ( ! $items ) {
			echo '<tr><td colspan="7">' . esc_html__( 'Noch keine Sicherungen. Erstellen Sie oben die erste Sicherung.', 'feuer-einsatz' ) . '</td></tr>';
		}
		foreach ( $items as $item ) {
			$counts = (array) ( $item['counts'] ?? array() );
			$content = sprintf( __( '%1$d Einsätze, %2$d Fotos, %3$d Teilnehmer, %4$d Kategorien, %5$d Dateien', 'feuer-einsatz' ), (int) ( $counts['fe_reports'] ?? 0 ), (int) ( $counts['fe_media'] ?? 0 ), (int) ( $counts['fe_people'] ?? 0 ), (int) ( $counts['term_taxonomy'] ?? 0 ), (int) ( $item['file_count'] ?? 0 ) );
			echo '<tr><td>' . esc_html( self::local_time( (string) $item['created_at'] ) ) . '<br><code class="feuer-einsatz-small">' . esc_html( (string) $item['file'] ) . '</code></td>';
			echo '<td>' . esc_html( self::reason_label( (string) $item['reason'] ) ) . ( ! empty( $item['label'] ) ? '<br>' . esc_html( (string) $item['label'] ) : '' ) . '</td>';
			echo '<td>' . esc_html( $content ) . '</td><td>' . esc_html( (string) ( $item['plugin_version'] ?? '' ) ) . '</td><td>' . esc_html( size_format( (int) ( $item['size'] ?? 0 ), 1 ) ) . '</td><td>';
			if ( ! empty( $item['verified'] ) ) {
				echo esc_html( sprintf( __( 'geprüft %s', 'feuer-einsatz' ), self::local_time( (string) ( $item['verified_at'] ?? '' ) ) ) );
			} else {
				echo esc_html__( 'nicht geprüft', 'feuer-einsatz' );
			}
			if ( ! empty( $item['problems'] ) ) {
				echo '<details><summary>' . esc_html( sprintf( _n( '%d Hinweis', '%d Hinweise', count( (array) $item['problems'] ), 'feuer-einsatz' ), count( (array) $item['problems'] ) ) ) . '</summary><ul>';
				foreach ( (array) $item['problems'] as $problem ) {
					echo '<li>' . esc_html( (string) $problem ) . '</li>';
				}
				echo '</ul></details>';
			}
			echo '</td><td class="feuer-einsatz-actions">';
			self::post_button( 'plan', array( 'file' => $item['file'] ), __( 'Wiederherstellen …', 'feuer-einsatz' ), 'button' );
			self::post_button( 'verify', array( 'file' => $item['file'] ), __( 'Erneut prüfen', 'feuer-einsatz' ), 'button-link' );
			$url = wp_nonce_url( add_query_arg( array( 'action' => 'feuer_einsatz_backup_download', 'file' => $item['file'] ), admin_url( 'admin-post.php' ) ), 'feuer_einsatz_backup_download_' . $item['file'] );
			echo '<a class="button-link" href="' . esc_url( $url ) . '">' . esc_html__( 'Herunterladen', 'feuer-einsatz' ) . '</a>';
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="feuer-einsatz-inline-form"><input type="hidden" name="action" value="feuer_einsatz_backup_upload">';
		wp_nonce_field( 'feuer_einsatz_backup_upload' );
		echo '<label for="feuer-einsatz-backup-file">' . esc_html__( 'Sicherung hochladen (ZIP)', 'feuer-einsatz' ) . '</label> <input type="file" id="feuer-einsatz-backup-file" name="backup" accept=".zip,application/zip" required> ';
		submit_button( __( 'Hochladen und prüfen', 'feuer-einsatz' ), 'secondary', 'submit', false );
		echo '</form>';
	}

	private static function render_plan( string $plan_id ): void {
		$plan = ( new Restore_Engine() )->load_plan( $plan_id );
		echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=' . self::PAGE ) ) . '">&larr; ' . esc_html__( 'Zurück zur Übersicht', 'feuer-einsatz' ) . '</a></p>';
		if ( is_wp_error( $plan ) ) {
			self::error( $plan );
			return;
		}
		echo '<h2>' . esc_html__( 'Wiederherstellung prüfen und bestätigen', 'feuer-einsatz' ) . '</h2>';
		echo '<p>' . esc_html( sprintf( __( 'Sicherung vom %1$s (%2$s, Plugin %3$s). Plan erstellt %4$s. Es wurde noch nichts verändert.', 'feuer-einsatz' ), self::local_time( (string) $plan['manifest']['created_at'] ), self::reason_label( (string) $plan['manifest']['reason'] ), (string) $plan['manifest']['plugin_version'], self::local_time( (string) $plan['created'] ) ) ) . '</p>';
		if ( $plan['conflicts'] ) {
			echo '<div class="notice notice-error inline"><p><strong>' . esc_html__( 'Diese Sicherung kann hier nicht wiederhergestellt werden:', 'feuer-einsatz' ) . '</strong></p><ul>';
			foreach ( $plan['conflicts'] as $conflict ) {
				echo '<li>' . esc_html( (string) $conflict ) . '</li>';
			}
			echo '</ul></div>';
		}
		if ( $plan['warnings'] ) {
			echo '<div class="notice notice-warning inline"><p><strong>' . esc_html__( 'Bitte beachten:', 'feuer-einsatz' ) . '</strong></p><ul>';
			foreach ( $plan['warnings'] as $warning ) {
				echo '<li>' . esc_html( (string) $warning ) . '</li>';
			}
			echo '</ul></div>';
		}
		echo '<table class="widefat striped feuer-einsatz-plan"><thead><tr><th>' . esc_html__( 'Bereich', 'feuer-einsatz' ) . '</th><th class="num">' . esc_html__( 'neu', 'feuer-einsatz' ) . '</th><th class="num">' . esc_html__( 'ersetzt', 'feuer-einsatz' ) . '</th><th class="num">' . esc_html__( 'entfernt', 'feuer-einsatz' ) . '</th><th class="num">' . esc_html__( 'unverändert', 'feuer-einsatz' ) . '</th></tr></thead><tbody>';
		foreach ( $plan['summary'] as $row ) {
			echo '<tr><td>' . esc_html( (string) $row['label'] ) . '</td><td class="num">' . (int) $row['insert'] . '</td><td class="num">' . (int) $row['update'] . '</td><td class="num">' . (int) $row['delete'] . '</td><td class="num">' . (int) $row['unchanged'] . '</td></tr>';
		}
		$f = $plan['files'];
		echo '<tr><td>' . esc_html__( 'Dateien (Fotos, Vorschaubilder, Karten)', 'feuer-einsatz' ) . '</td><td class="num">' . (int) $f['add'] . '</td><td class="num">' . (int) $f['replace'] . '</td><td class="num">' . (int) $f['remove'] . '</td><td class="num">' . (int) $f['unchanged'] . '</td></tr>';
		echo '</tbody></table>';
		echo '<p>' . esc_html__( 'Ablauf: Vor dem Schreiben wird automatisch eine Sicherheitskopie des aktuellen Stands angelegt. Dateien werden vorbereitet und geprüft, die Datenbank wird in einer einzigen Transaktion geschrieben und vor dem Abschluss kontrolliert. Bei einem Fehler bleibt der bisherige Stand erhalten. Danach kann die Wiederherstellung im Protokoll rückgängig gemacht werden. IDs und Adressen der Einsätze bleiben wie in der Sicherung.', 'feuer-einsatz' ) . '</p>';
		if ( ! $plan['conflicts'] ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="feuer_einsatz_backup_apply"><input type="hidden" name="plan" value="' . esc_attr( $plan_id ) . '">';
			wp_nonce_field( 'feuer_einsatz_backup_apply' );
			echo '<p><label><input type="checkbox" name="confirm" value="1" required> ' . esc_html__( 'Ich habe die Auswirkungen geprüft. Alle Einsatzdaten werden auf den Stand der Sicherung gesetzt.', 'feuer-einsatz' ) . '</label></p>';
			submit_button( __( 'Wiederherstellung ausführen', 'feuer-einsatz' ), 'primary', 'submit', false );
			echo ' <a class="button" href="' . esc_url( admin_url( 'admin.php?page=' . self::PAGE ) ) . '">' . esc_html__( 'Abbrechen', 'feuer-einsatz' ) . '</a></form>';
		}
	}

	public static function render_history(): void {
		$history = array_reverse( ( new Restore_Engine() )->history() );
		echo '<h2>' . esc_html__( 'Protokoll der Wiederherstellungen', 'feuer-einsatz' ) . '</h2>';
		if ( ! $history ) {
			echo '<p>' . esc_html__( 'Bisher wurde nichts wiederhergestellt.', 'feuer-einsatz' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Zeitpunkt', 'feuer-einsatz' ) . '</th><th>' . esc_html__( 'Vorgang', 'feuer-einsatz' ) . '</th><th>' . esc_html__( 'Ergebnis', 'feuer-einsatz' ) . '</th><th>' . esc_html__( 'Aktion', 'feuer-einsatz' ) . '</th></tr></thead><tbody>';
		foreach ( $history as $entry ) {
			$type = (string) ( $entry['type'] ?? '' );
			echo '<tr><td>' . esc_html( self::local_time( (string) ( $entry['finished_at'] ?? '' ) ) ) . '</td><td>';
			if ( 'restore' === $type ) {
				echo esc_html( sprintf( __( 'Wiederherstellung aus %s', 'feuer-einsatz' ), (string) $entry['snapshot'] ) );
			} elseif ( 'rollback' === $type ) {
				echo esc_html( sprintf( __( 'Rückgängig gemacht: %s', 'feuer-einsatz' ), (string) $entry['of'] ) );
			} else {
				echo esc_html( sprintf( __( 'Plugin-Version gewechselt: %1$s → %2$s', 'feuer-einsatz' ), (string) ( $entry['from'] ?? '' ), (string) ( $entry['to'] ?? '' ) ) );
			}
			echo '</td><td>';
			if ( isset( $entry['verification'] ) ) {
				echo esc_html( (string) $entry['verification'] );
			}
			if ( ! empty( $entry['kept_rows'] ) || ! empty( $entry['kept_files'] ) ) {
				echo esc_html( sprintf( __( 'Beibehalten, weil nach der Wiederherstellung geändert: %1$d Datensätze, %2$d Dateien.', 'feuer-einsatz' ), (int) ( $entry['kept_rows'] ?? 0 ), count( (array) ( $entry['kept_files'] ?? array() ) ) ) );
			}
			foreach ( (array) ( $entry['notes'] ?? array() ) as $note ) {
				echo '<br>' . esc_html( (string) $note );
			}
			if ( ! empty( $entry['rolled_back'] ) ) {
				echo '<br><em>' . esc_html__( 'wurde rückgängig gemacht', 'feuer-einsatz' ) . '</em>';
			}
			echo '</td><td>';
			if ( 'restore' === $type && empty( $entry['rolled_back'] ) ) {
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="feuer_einsatz_backup_rollback"><input type="hidden" name="restore" value="' . esc_attr( (string) $entry['id'] ) . '">';
				wp_nonce_field( 'feuer_einsatz_backup_rollback' );
				echo '<label><input type="checkbox" name="confirm" value="1" required> ' . esc_html__( 'Zum Stand davor zurückkehren', 'feuer-einsatz' ) . '</label><br>';
				echo '<label><input type="checkbox" name="force" value="1"> ' . esc_html__( 'auch spätere Änderungen anderer Personen überschreiben', 'feuer-einsatz' ) . '</label><br>';
				submit_button( __( 'Rückgängig machen', 'feuer-einsatz' ), 'secondary small', 'submit', false );
				echo '</form>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}

	private static function render_versions(): void {
		$versions = ( new Version_Store() )->all();
		echo '<h2>' . esc_html__( 'Gespeicherte Plugin-Versionen', 'feuer-einsatz' ) . '</h2>';
		echo '<p>' . esc_html__( 'Vor jedem Update wird der bisherige Programmcode hier abgelegt. Ein Rückwechsel setzt zuerst die Daten auf den Stand vor dem Update zurück und tauscht dann den Code.', 'feuer-einsatz' ) . '</p>';
		if ( ! $versions ) {
			echo '<p>' . esc_html__( 'Noch keine gespeicherten Versionen.', 'feuer-einsatz' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Version', 'feuer-einsatz' ) . '</th><th>' . esc_html__( 'Gespeichert', 'feuer-einsatz' ) . '</th><th>' . esc_html__( 'Verknüpfte Datensicherung', 'feuer-einsatz' ) . '</th><th>' . esc_html__( 'Aktion', 'feuer-einsatz' ) . '</th></tr></thead><tbody>';
		foreach ( $versions as $version ) {
			echo '<tr><td>' . esc_html( (string) $version['version'] ) . '</td><td>' . esc_html( self::local_time( (string) $version['created_at'] ) ) . '</td><td>' . ( '' !== (string) $version['snapshot'] ? '<code class="feuer-einsatz-small">' . esc_html( (string) $version['snapshot'] ) . '</code>' : '—' ) . '</td><td>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="feuer_einsatz_backup_version_rollback"><input type="hidden" name="file" value="' . esc_attr( (string) $version['file'] ) . '">';
			wp_nonce_field( 'feuer_einsatz_backup_version_rollback' );
			echo '<label><input type="checkbox" name="confirm" value="1" required> ' . esc_html( sprintf( __( 'Zu Version %s zurückkehren', 'feuer-einsatz' ), (string) $version['version'] ) ) . '</label><br>';
			if ( '' !== (string) $version['snapshot'] ) {
				echo '<label><input type="checkbox" name="with_data" value="1" checked> ' . esc_html__( 'Daten auf den Stand vor dem Update zurücksetzen (empfohlen)', 'feuer-einsatz' ) . '</label><br>';
			}
			submit_button( __( 'Version wiederherstellen', 'feuer-einsatz' ), 'secondary small', 'submit', false );
			echo '</form></td></tr>';
		}
		echo '</tbody></table>';
	}

	private static function post_button( string $action, array $fields, string $label, string $class ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="feuer-einsatz-inline-action"><input type="hidden" name="action" value="feuer_einsatz_backup_' . esc_attr( $action ) . '">';
		foreach ( $fields as $name => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '">';
		}
		wp_nonce_field( 'feuer_einsatz_backup_' . $action );
		echo '<button type="submit" class="' . esc_attr( $class ) . '">' . esc_html( $label ) . '</button></form>';
	}

	public static function reason_label( string $reason ): string {
		return match ( $reason ) {
			'manual' => __( 'manuell', 'feuer-einsatz' ),
			'scheduled' => __( 'automatisch (Zeitplan)', 'feuer-einsatz' ),
			'pre-update' => __( 'vor Plugin-Update', 'feuer-einsatz' ),
			'pre-restore' => __( 'vor Wiederherstellung', 'feuer-einsatz' ),
			'pre-rollback' => __( 'vor Rückgängig', 'feuer-einsatz' ),
			'uploaded' => __( 'hochgeladen', 'feuer-einsatz' ),
			'pre-import' => __( 'vor Datenübernahme', 'feuer-einsatz' ),
			'cli' => __( 'WP-CLI', 'feuer-einsatz' ),
			'year-end' => __( 'Jahresabschluss (wird nie automatisch gelöscht)', 'feuer-einsatz' ),
			default => $reason,
		};
	}

	public static function local_time( string $gmt ): string {
		return '' === $gmt ? '—' : get_date_from_gmt( $gmt, 'd.m.Y H:i' );
	}

	private static function error( WP_Error $error ): void {
		echo '<div class="notice notice-error"><ul>';
		foreach ( $error->get_error_messages() as $message ) {
			foreach ( (array) $message as $line ) {
				echo '<li>' . nl2br( esc_html( (string) $line ) ) . '</li>';
			}
		}
		echo '</ul></div>';
	}
}
