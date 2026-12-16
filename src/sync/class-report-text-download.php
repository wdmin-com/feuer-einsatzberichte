<?php
/** Authenticated download of one private report document. */
namespace FeuerEinsatz\Sync;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Report_Text_Download {
	public static function handle(): void {
		if ( ! current_user_can( 'manage_options' ) ) wp_die( esc_html__( 'Sie dürfen keine privaten Einsatzdaten herunterladen.', 'feuer-einsatz' ), '', array( 'response' => 403 ) );
		$raw = isset( $_POST['report_id'] ) && is_scalar( $_POST['report_id'] ) ? wp_unslash( (string) $_POST['report_id'] ) : '';
		$max = (string) PHP_INT_MAX;
		if ( 1 !== preg_match( '/^[1-9][0-9]{0,18}$/D', $raw ) || strlen( $raw ) > strlen( $max ) || ( strlen( $raw ) === strlen( $max ) && strcmp( $raw, $max ) > 0 ) ) wp_die( esc_html__( 'Die Einsatz-ID ist ungültig. Öffnen Sie den Bericht erneut.', 'feuer-einsatz' ), '', array( 'response' => 400 ) );
		$id = (int) $raw;
		check_admin_referer( 'feuer_einsatz_download_report_text_' . $id );
		$result = ( new Report_Text_Export() )->prepare( $id );
		if ( is_wp_error( $result ) ) {
			$messages = array_map( 'esc_html', $result->get_error_messages() );
			wp_die( '<p>' . esc_html__( 'Die Textdatei konnte nicht erstellt werden:', 'feuer-einsatz' ) . '</p><ul><li>' . implode( '</li><li>', $messages ) . '</li></ul>', '', array( 'response' => 400 ) );
		}
		if ( ! is_string( $result['filename'] ?? null ) || 1 !== preg_match( '/^[1-9][0-9]{0,19}-[0-9]{2}-[0-9]{4}\.txt$/D', $result['filename'] ) || ! is_string( $result['content'] ?? null ) ) wp_die( esc_html__( 'Die erzeugte Textdatei ist ungültig. Es wurde kein Download gestartet.', 'feuer-einsatz' ), '', array( 'response' => 500 ) );
		nocache_headers();
		header( 'Content-Type: text/plain; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="' . $result['filename'] . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		echo $result['content'];
		exit;
	}
}
