<?php
/**
 * Read-only archive discovery screen.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Archives;

use FeuerEinsatz\Core\Admin_Notices;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Archive_Admin {
	public static function plan_request(): void {
		if ( ! current_user_can( 'manage_options' ) ) wp_die( esc_html__( 'Sie dürfen keinen Wiederherstellungsplan erstellen.', 'feuer-einsatz' ) );
		$uuid = isset( $_POST['archive_uuid'] ) && is_scalar( $_POST['archive_uuid'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['archive_uuid'] ) ) : '';
		check_admin_referer( 'feuer_einsatz_plan_archive_' . $uuid );
		$result = Archive_Plan_Runner::queue( $uuid );
		$args = array( 'page' => 'feuer-einsatz-archives', 'archive_message' => is_wp_error( $result ) ? 'error' : 'plan_queued' );
		if ( is_wp_error( $result ) ) $args['archive_error_notice'] = Admin_Notices::store_error( $result );
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function verify_request(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sie dürfen Archive nicht prüfen.', 'feuer-einsatz' ) );
		}
		$uuid = isset( $_POST['archive_uuid'] ) && is_scalar( $_POST['archive_uuid'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['archive_uuid'] ) ) : '';
		check_admin_referer( 'feuer_einsatz_verify_archive_' . $uuid );
		$result = ( new Archive_Catalog() )->verify( $uuid );
		$args = array( 'page' => 'feuer-einsatz-archives', 'archive_message' => is_wp_error( $result ) ? 'error' : 'verified' );
		if ( is_wp_error( $result ) ) {
			$args['archive_error_notice'] = Admin_Notices::store_error( $result );
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sie dürfen den Archivkatalog nicht anzeigen.', 'feuer-einsatz' ) );
		}
		echo '<div class="wrap">';
		\FeuerEinsatz\Admin\Admin_Ui::page_header( __( 'Archive', 'feuer-einsatz' ) );
		$notice_token = isset( $_GET['archive_error_notice'] ) && is_scalar( $_GET['archive_error_notice'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['archive_error_notice'] ) ) : '';
		if ( '' !== $notice_token ) {
			$notice = Admin_Notices::get_error( $notice_token );
			self::error( new WP_Error( 'feuer_einsatz_archive_verification_failed', $notice['messages'] ?: array( __( 'Die vollständige Fehlermeldung ist nicht mehr verfügbar. Wiederholen Sie die Archivprüfung und lesen Sie die angezeigte Fehlermeldung.', 'feuer-einsatz' ) ) ) );
		} elseif ( isset( $_GET['archive_message'] ) && 'verified' === sanitize_key( wp_unslash( $_GET['archive_message'] ) ) ) {
			echo '<div class="notice notice-success"><p>' . esc_html__( 'Archiv und Prüfsumme wurden erfolgreich geprüft.', 'feuer-einsatz' ) . '</p></div>';
		} elseif ( isset( $_GET['archive_message'] ) && 'plan_queued' === sanitize_key( wp_unslash( $_GET['archive_message'] ) ) ) {
			echo '<div class="notice notice-success"><p>' . esc_html__( 'Die Erstellung eines Teilplans wurde als Hintergrundaufgabe gestartet. Eine vollständige Konfliktprüfung und die Wiederherstellung sind noch nicht verfügbar. Den Status finden Sie unter Hintergrundaufgaben.', 'feuer-einsatz' ) . '</p></div>';
		}
		$root = Archive_Path_Policy::root();
		if ( is_wp_error( $root ) ) {
			self::error( $root );
		} else {
			echo '<p>' . esc_html__( 'FTP-Zielordner für ZIP-Archive:', 'feuer-einsatz' ) . ' <code>' . esc_html( $root ) . '</code></p>';
		}
		echo '<p>' . esc_html__( 'Beim Öffnen dieser Seite werden ZIP-Dateien im geschützten Ordner neu erkannt. Eine gerade übertragene Datei bleibt unvollständig. Die manuelle Prüfung liest Archivinhalt und SHA-256-Prüfsumme; sie startet keine Wiederherstellung. Große Archive können länger als ein einzelner Webrequest dauern.', 'feuer-einsatz' ) . '</p>';
		$catalog = new Archive_Catalog();
		if ( ! is_wp_error( $root ) ) {
			$discovered = $catalog->discover();
			if ( is_wp_error( $discovered ) ) {
				self::error( $discovered );
			}
		}
		$archives = $catalog->recent();
		if ( is_wp_error( $archives ) ) {
			self::error( $archives );
			$archives = array();
		}
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Datei', 'feuer-einsatz' ) . '</th><th>' . esc_html__( 'Status', 'feuer-einsatz' ) . '</th><th>' . esc_html__( 'Größe', 'feuer-einsatz' ) . '</th><th>' . esc_html__( 'Dateiänderung (UTC)', 'feuer-einsatz' ) . '</th><th>' . esc_html__( 'Format', 'feuer-einsatz' ) . '</th><th>' . esc_html__( 'SHA-256', 'feuer-einsatz' ) . '</th><th>' . esc_html__( 'Aktion', 'feuer-einsatz' ) . '</th></tr></thead><tbody>';
		foreach ( $archives as $archive ) {
			echo '<tr><td>' . esc_html( $archive['file_path'] ) . '</td><td>' . esc_html( self::status_label( $archive['status'] ) );
			if ( ! empty( $archive['error_message'] ) ) {
				echo '<br><strong>' . esc_html__( 'Fehler:', 'feuer-einsatz' ) . '</strong> ' . nl2br( esc_html( $archive['error_message'] ) );
			}
			echo '</td><td>' . esc_html( size_format( (int) $archive['file_size'], 2 ) ) . '</td><td>' . esc_html( $archive['file_mtime'] ?: '—' ) . '</td><td>' . esc_html( $archive['format_version'] ?: '—' ) . '</td><td><code>' . esc_html( $archive['sha256'] ?: '—' ) . '</code></td><td>';
			if ( ! in_array( $archive['status'], array( 'incomplete', 'missing' ), true ) ) {
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="feuer_einsatz_verify_archive"><input type="hidden" name="archive_uuid" value="' . esc_attr( $archive['uuid'] ) . '">';
				wp_nonce_field( 'feuer_einsatz_verify_archive_' . $archive['uuid'] );
				echo '<button class="button" type="submit">' . esc_html__( 'Archiv prüfen', 'feuer-einsatz' ) . '</button></form>';
			}
			if ( 'verified' === $archive['status'] && in_array( (string) $archive['format_version'], array( '2', '3', '4' ), true ) ) {
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="feuer_einsatz_plan_archive"><input type="hidden" name="archive_uuid" value="' . esc_attr( $archive['uuid'] ) . '">';
				wp_nonce_field( 'feuer_einsatz_plan_archive_' . $archive['uuid'] );
				$label = '2' === (string) $archive['format_version'] ? __( 'Teilplan für alte Einsätze und Kategorien erstellen', 'feuer-einsatz' ) : __( 'Archiv-Teilplan erstellen', 'feuer-einsatz' );
				echo '<button class="button" type="submit">' . esc_html( $label ) . '</button></form>';
			}
			echo '</td></tr>';
		}
		if ( ! $archives ) {
			echo '<tr><td colspan="7">' . esc_html__( 'Keine ZIP-Archive im geschützten Ordner gefunden.', 'feuer-einsatz' ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
	}

	private static function status_label( string $status ): string {
		return match ( $status ) {
			'incomplete' => __( 'Übertragung unvollständig oder Datei noch in Änderung', 'feuer-einsatz' ),
			'discovered' => __( 'Gefunden; Inhalt nicht geprüft', 'feuer-einsatz' ),
			'verified' => __( 'Integrität geprüft', 'feuer-einsatz' ),
			'invalid' => __( 'Beschädigt oder ungültig', 'feuer-einsatz' ),
			'missing' => __( 'Datei fehlt im FTP-Ordner', 'feuer-einsatz' ),
			default => sprintf( __( 'Unbekannter Status: %s', 'feuer-einsatz' ), $status ),
		};
	}

	private static function error( WP_Error $error ): void {
		echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Archivfehler: vollständige Beschreibung', 'feuer-einsatz' ) . '</strong></p><ul>';
		foreach ( $error->get_error_messages() as $message ) {
			foreach ( (array) $message as $line ) {
				echo '<li>' . esc_html( (string) $line ) . '</li>';
			}
		}
		echo '</ul></div>';
	}
}
