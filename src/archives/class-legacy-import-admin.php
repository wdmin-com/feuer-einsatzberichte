<?php
/**
 * "Daten aus dem alten Plugin übernehmen" on the Sicherung page: upload → review → confirm → result.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Archives;

use FeuerEinsatz\Backup\Backup_Admin;
use FeuerEinsatz\Backup\Backup_Store;
use FeuerEinsatz\Core\Admin_Notices;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Legacy_Import_Admin {
	public static function register(): void {
		add_action( 'admin_post_feuer_einsatz_legacy_upload', array( self::class, 'handle_upload' ) );
		add_action( 'admin_post_feuer_einsatz_legacy_import', array( self::class, 'handle_import' ) );
	}

	/** @return string|WP_Error */
	private static function path( string $token ) {
		if ( 1 !== preg_match( '/^[a-f0-9]{16}$/D', $token ) ) {
			return new WP_Error( 'feuer_einsatz_legacy_token', __( 'Das hochgeladene Archiv wurde nicht gefunden. Laden Sie es erneut hoch.', 'feuer-einsatz' ) );
		}
		$dir = Backup_Store::directory( 'staging' );
		if ( is_wp_error( $dir ) ) return $dir;
		$path = $dir . '/legacy-' . $token . '.zip';
		return is_file( $path ) ? $path : new WP_Error( 'feuer_einsatz_legacy_token', __( 'Das hochgeladene Archiv wurde nicht gefunden. Laden Sie es erneut hoch.', 'feuer-einsatz' ) );
	}

	private static function back( array $args, $error = null ): void {
		if ( $error instanceof WP_Error ) {
			$args['backup_message'] = 'error';
			$args['backup_error']   = Admin_Notices::store_error( $error );
		}
		wp_safe_redirect( add_query_arg( array_merge( array( 'page' => Backup_Admin::PAGE ), $args ), admin_url( 'admin.php' ) ) . '#legacy-import' );
		exit;
	}

	public static function handle_upload(): void {
		if ( ! current_user_can( 'manage_options' ) ) wp_die( esc_html__( 'Sie dürfen keine Daten übernehmen.', 'feuer-einsatz' ), 403 );
		check_admin_referer( 'feuer_einsatz_legacy_upload' );
		$upload = $_FILES['legacy'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( ! is_array( $upload ) || UPLOAD_ERR_OK !== (int) ( $upload['error'] ?? -1 ) || ! is_uploaded_file( (string) $upload['tmp_name'] ) ) {
			self::back( array(), new WP_Error( 'feuer_einsatz_legacy_upload_failed', __( 'Die Datei wurde nicht vollständig hochgeladen. Prüfen Sie die maximale Upload-Größe des Servers. Große Archive können Sie per FTP in den privaten Ordner legen und mit „wp feuer-einsatz backup legacy-import <Datei>“ übernehmen.', 'feuer-einsatz' ) ) );
		}
		$dir = Backup_Store::directory( 'staging' );
		$token = substr( hash( 'sha256', wp_generate_uuid4() ), 0, 16 );
		if ( is_wp_error( $dir ) || ! move_uploaded_file( (string) $upload['tmp_name'], $dir . '/legacy-' . $token . '.zip' ) ) {
			self::back( array(), is_wp_error( $dir ) ? $dir : new WP_Error( 'feuer_einsatz_legacy_upload_failed', __( 'Das Archiv konnte nicht im privaten Ordner gespeichert werden. Prüfen Sie die Schreibrechte.', 'feuer-einsatz' ) ) );
		}
		@chmod( $dir . '/legacy-' . $token . '.zip', 0600 ); // phpcs:ignore
		self::back( array( 'legacy' => $token ) );
	}

	public static function handle_import(): void {
		if ( ! current_user_can( 'manage_options' ) ) wp_die( esc_html__( 'Sie dürfen keine Daten übernehmen.', 'feuer-einsatz' ), 403 );
		check_admin_referer( 'feuer_einsatz_legacy_import' );
		$token = isset( $_POST['legacy'] ) ? sanitize_key( wp_unslash( (string) $_POST['legacy'] ) ) : '';
		if ( empty( $_POST['confirm'] ) ) {
			self::back( array( 'legacy' => $token ), new WP_Error( 'feuer_einsatz_legacy_unconfirmed', __( 'Bitte bestätigen Sie die Übernahme. Es wurde nichts geändert.', 'feuer-einsatz' ) ) );
		}
		$path = self::path( $token );
		if ( is_wp_error( $path ) ) self::back( array(), $path );
		$result = ( new Legacy_Importer() )->import( $path, array( 'with_media' => ! empty( $_POST['with_media'] ), 'public_place' => ! empty( $_POST['public_place'] ) ? 'street' : 'hidden' ) );
		if ( is_wp_error( $result ) ) self::back( array( 'legacy' => $token ), $result );
		@unlink( $path ); // phpcs:ignore
		self::back( array( 'backup_message' => 'legacy_imported' ) );
	}

	/** Review screen for an uploaded archive. Returns true when it was rendered. */
	public static function render_review(): bool {
		$token = isset( $_GET['legacy'] ) && is_scalar( $_GET['legacy'] ) ? sanitize_key( wp_unslash( (string) $_GET['legacy'] ) ) : '';
		if ( '' === $token ) return false;
		$back = '<p><a href="' . esc_url( add_query_arg( 'page', Backup_Admin::PAGE, admin_url( 'admin.php' ) ) ) . '">' . esc_html__( '← Zurück zur Übersicht', 'feuer-einsatz' ) . '</a></p>';
		$path = self::path( $token );
		$summary = is_wp_error( $path ) ? $path : ( new Legacy_Importer() )->analyze( $path );
		echo '<h2>' . esc_html__( 'Daten aus dem alten Plugin übernehmen: Prüfung', 'feuer-einsatz' ) . '</h2>';
		if ( is_wp_error( $summary ) ) {
			echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Das Archiv kann nicht übernommen werden.', 'feuer-einsatz' ) . '</strong></p><ul><li>' . implode( '</li><li>', array_map( 'esc_html', $summary->get_error_messages() ) ) . '</li></ul></div>' . $back; // phpcs:ignore
			return true;
		}
		echo '<p>' . esc_html( sprintf( __( 'Archivformat %1$d, alte Plugin-Version %2$s, Quelle: %3$s.', 'feuer-einsatz' ), $summary['format'], '' !== $summary['source_version'] ? $summary['source_version'] : '?', $summary['source_site'] ) ) . '</p>';
		$labels = array( 'reports' => __( 'Einsätze', 'feuer-einsatz' ), 'keyword_terms' => __( 'Stichworte', 'feuer-einsatz' ), 'terms' => __( 'WordPress-Kategorien', 'feuer-einsatz' ), 'participants' => __( 'Teilnehmer', 'feuer-einsatz' ), 'stats' => __( 'Teilnahmen', 'feuer-einsatz' ), 'organizations' => __( 'Kräfte vor Ort', 'feuer-einsatz' ), 'attachments' => __( 'Medien', 'feuer-einsatz' ), 'comments' => __( 'Kommentare', 'feuer-einsatz' ) );
		echo '<table class="widefat striped feuer-einsatz-plan" style="max-width:520px"><thead><tr><th>' . esc_html__( 'Im Archiv', 'feuer-einsatz' ) . '</th><th class="num">' . esc_html__( 'Anzahl', 'feuer-einsatz' ) . '</th></tr></thead><tbody>';
		foreach ( $labels as $key => $label ) echo '<tr><td>' . esc_html( $label ) . '</td><td class="num">' . esc_html( number_format_i18n( (int) ( $summary['counts'][ $key ] ?? 0 ) ) ) . '</td></tr>';
		echo '</tbody></table>';
		echo '<ul class="ul-disc">';
		echo '<li>' . esc_html( sprintf( __( 'Bereits früher übernommen und daher übersprungen: %d Einsätze.', 'feuer-einsatz' ), $summary['already_imported'] ) ) . '</li>';
		echo '<li>' . esc_html( sprintf( __( 'Im Papierkorb des alten Plugins und daher nicht übernommen: %d Einsätze.', 'feuer-einsatz' ), $summary['skipped_trash'] ) ) . '</li>';
		echo '<li>' . esc_html__( 'Vorhandene Einsätze, Teilnehmer und Kategorien werden nicht überschrieben. Gleichnamige Kategorien, Kräfte und Teilnehmer werden wiederverwendet.', 'feuer-einsatz' ) . '</li>';
		echo '<li>' . esc_html( sprintf( __( 'Fotos: %1$d werden übernommen. %2$d Kartenbilder des alten Plugins werden ausgelassen, die Karte zeichnet das neue Plugin selbst (%3$d Straßenverläufe werden direkt übernommen).', 'feuer-einsatz' ), $summary['photos'], $summary['map_images_skipped'], $summary['geometries'] ) ) . '</li>';
		if ( $summary['people_archived'] ) echo '<li>' . esc_html( sprintf( __( '%d archivierte Teilnehmer werden als archiviert übernommen.', 'feuer-einsatz' ), $summary['people_archived'] ) ) . '</li>';
		echo '<li>' . esc_html__( 'Vor der Übernahme wird automatisch eine vollständige Sicherung erstellt. Mit ihr können Sie die Übernahme komplett rückgängig machen.', 'feuer-einsatz' ) . '</li>';
		echo '</ul>';
		foreach ( $summary['warnings'] as $warning ) echo '<div class="notice notice-warning inline"><p>' . esc_html( $warning ) . '</p></div>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="feuer_einsatz_legacy_import"><input type="hidden" name="legacy" value="' . esc_attr( $token ) . '">';
		wp_nonce_field( 'feuer_einsatz_legacy_import' );
		echo '<p><label><input type="checkbox" name="with_media" value="1" checked> ' . esc_html__( 'Fotos übernehmen (JPEG, PNG, WebP; größere Fotos als 8 MiB werden verkleinert)', 'feuer-einsatz' ) . '</label></p>';
		echo '<p><label><input type="checkbox" name="public_place" value="1" checked> ' . esc_html__( 'Straße öffentlich zeigen wie im alten Plugin (ohne Hausnummer). Ohne Haken bleibt der Einsatzort verborgen, bis Sie ihn im Editor freigeben.', 'feuer-einsatz' ) . '</label></p>';
		echo '<p><label><input type="checkbox" name="confirm" value="1" required> ' . esc_html__( 'Ich habe die Übersicht geprüft und möchte die Daten übernehmen.', 'feuer-einsatz' ) . '</label></p>';
		echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Daten übernehmen', 'feuer-einsatz' ) . '</button></p></form>' . $back; // phpcs:ignore
		return true;
	}

	/** Upload form and the last results, shown at the end of the Sicherung page. */
	public static function render_section(): void {
		echo '<h2 id="legacy-import">' . esc_html__( 'Daten aus dem alten Plugin übernehmen', 'feuer-einsatz' ) . '</h2>';
		echo '<p>' . esc_html__( 'Laden Sie ein Archiv des alten Einsatzberichte-Plugins (Archivformat 1 oder 2) hoch. Sie sehen zuerst eine Übersicht; übernommen wird erst nach Ihrer Bestätigung.', 'feuer-einsatz' ) . '</p>';
		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="feuer-einsatz-inline-form"><input type="hidden" name="action" value="feuer_einsatz_legacy_upload">';
		wp_nonce_field( 'feuer_einsatz_legacy_upload' );
		echo '<label for="fe-legacy-file" class="screen-reader-text">' . esc_html__( 'Archiv des alten Plugins', 'feuer-einsatz' ) . '</label><input id="fe-legacy-file" type="file" name="legacy" accept=".zip,application/zip" required> <button type="submit" class="button">' . esc_html__( 'Hochladen und prüfen', 'feuer-einsatz' ) . '</button></form>';
		echo '<p class="description">' . esc_html( sprintf( __( 'Maximale Upload-Größe dieses Servers: %s. Größere Archive übernehmen Sie mit WP-CLI.', 'feuer-einsatz' ), size_format( wp_max_upload_size() ) ) ) . '</p>';
		$history = Legacy_Importer::history();
		if ( ! $history ) return;
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Zeitpunkt', 'feuer-einsatz' ) . '</th><th>' . esc_html__( 'Archiv', 'feuer-einsatz' ) . '</th><th>' . esc_html__( 'Übernommen', 'feuer-einsatz' ) . '</th><th>' . esc_html__( 'Hinweise', 'feuer-einsatz' ) . '</th><th>' . esc_html__( 'Sicherung davor', 'feuer-einsatz' ) . '</th></tr></thead><tbody>';
		foreach ( array_slice( $history, 0, 5 ) as $entry ) {
			$c = (array) ( $entry['created'] ?? array() );
			$created = sprintf( __( '%1$d Einsätze, %2$d Teilnehmer, %3$d Teilnahmen, %4$d Fotos, %5$d Kategorien, %6$d Kräfte, %7$d Kommentare, %8$d Straßenverläufe', 'feuer-einsatz' ), $c['reports'] ?? 0, $c['people'] ?? 0, $c['assignments'] ?? 0, $c['photos'] ?? 0, $c['categories'] ?? 0, $c['organizations'] ?? 0, $c['comments'] ?? 0, $c['geometries'] ?? 0 );
			$warnings = (array) ( $entry['warnings'] ?? array() );
			echo '<tr><td>' . esc_html( Backup_Admin::local_time( str_replace( array( 'T', '+00:00' ), array( ' ', '' ), (string) ( $entry['started_at'] ?? '' ) ) ) ) . '</td><td>' . esc_html( (string) ( $entry['file'] ?? '' ) ) . '</td><td>' . esc_html( $created ) . '</td><td>';
			if ( $warnings ) {
				echo '<details><summary>' . esc_html( sprintf( _n( '%d Hinweis', '%d Hinweise', count( $warnings ), 'feuer-einsatz' ), count( $warnings ) ) ) . '</summary><ul class="ul-disc">';
				foreach ( $warnings as $w ) echo '<li>' . esc_html( (string) $w ) . '</li>';
				echo '</ul></details>';
			} else {
				echo '—';
			}
			echo '</td><td>' . ( ! empty( $entry['snapshot'] ) ? '<code>' . esc_html( (string) $entry['snapshot'] ) . '</code><br><span class="description">' . esc_html__( 'Zum Rückgängigmachen oben „Wiederherstellen…“ bei dieser Sicherung wählen.', 'feuer-einsatz' ) . '</span>' : '—' ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}
}
