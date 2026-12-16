<?php
/** Administrator-controlled connection to Google Drive. */
namespace FeuerEinsatz\Sync;

use FeuerEinsatz\Core\Admin_Notices;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Google_Drive_Admin {
	private const PAGE = 'feuer-einsatz-sync';

	public static function register(): void {
		add_action( 'admin_post_feuer_einsatz_drive_connect', array( self::class, 'connect' ) );
		add_action( 'admin_post_feuer_einsatz_drive_callback', array( self::class, 'callback' ) );
		add_action( 'admin_post_feuer_einsatz_drive_disconnect', array( self::class, 'disconnect' ) );
		add_action( 'admin_post_feuer_einsatz_drive_folder', array( self::class, 'folder' ) );
		add_action( 'admin_post_feuer_einsatz_drive_report_text', array( self::class, 'report_text' ) );
	}
	public static function connect(): void {
		self::authorize();
		check_admin_referer( 'feuer_einsatz_drive_connect' );
		$config = self::config();
		if ( is_wp_error( $config ) ) self::redirect( $config );
		$ready = ( new Google_Drive_Credential_Store() )->ready();
		if ( is_wp_error( $ready ) ) self::redirect( $ready );
		$state = ( new Google_Drive_OAuth_State() )->issue();
		if ( is_wp_error( $state ) ) self::redirect( $state );
		$url = ( new Google_Drive_OAuth() )->authorization_url( $config['client_id'], self::callback_url(), $state['state'], $state['verifier'] );
		if ( is_wp_error( $url ) ) self::redirect( $url );
		wp_redirect( $url, 302, 'Feuer Einsatzberichte' );
		exit;
	}
	public static function callback(): void {
		self::authorize();
		$state = isset( $_GET['state'] ) && is_string( $_GET['state'] ) ? wp_unslash( $_GET['state'] ) : '';
		$verifier = ( new Google_Drive_OAuth_State() )->consume( $state );
		if ( is_wp_error( $verifier ) ) self::redirect( $verifier );
		if ( isset( $_GET['error'] ) ) {
			$error = is_string( $_GET['error'] ) ? sanitize_text_field( wp_unslash( $_GET['error'] ) ) : '';
			$description = isset( $_GET['error_description'] ) && is_string( $_GET['error_description'] ) ? sanitize_text_field( wp_unslash( $_GET['error_description'] ) ) : '';
			self::redirect( new WP_Error( 'feuer_einsatz_drive_authorization_denied', sprintf( __( 'Google hat die Verbindung nicht freigegeben: %1$s %2$s', 'feuer-einsatz' ), $error, $description ) ) );
		}
		$code = isset( $_GET['code'] ) && is_string( $_GET['code'] ) ? wp_unslash( $_GET['code'] ) : '';
		$config = self::config();
		if ( is_wp_error( $config ) ) self::redirect( $config );
		$tokens = ( new Google_Drive_OAuth() )->exchange( $config['client_id'], $config['client_secret'], self::callback_url(), $code, $verifier );
		if ( is_wp_error( $tokens ) ) self::redirect( $tokens );
		$saved = ( new Google_Drive_Credential_Store() )->save( $tokens['refresh_token'] );
		self::redirect( $saved, 'connected' );
	}
	public static function disconnect(): void {
		self::authorize();
		check_admin_referer( 'feuer_einsatz_drive_disconnect' );
		self::redirect( ( new Google_Drive_Credential_Store() )->remove(), 'disconnected' );
	}
	public static function folder(): void {
		self::authorize();
		check_admin_referer( 'feuer_einsatz_drive_folder' );
		$result = ( new Google_Drive_Folder_Manager() )->ensure();
		self::redirect( $result, 'folder_ready' );
	}
	public static function report_text(): void {
		self::authorize();
		check_admin_referer( 'feuer_einsatz_drive_report_text' );
		$raw = isset( $_POST['report_id'] ) && is_scalar( $_POST['report_id'] ) ? wp_unslash( (string) $_POST['report_id'] ) : '';
		$max = (string) PHP_INT_MAX;
		if ( 1 !== preg_match( '/^[1-9][0-9]{0,18}$/D', $raw ) || strlen( $raw ) > strlen( $max ) || ( strlen( $raw ) === strlen( $max ) && strcmp( $raw, $max ) > 0 ) ) self::redirect( new WP_Error( 'feuer_einsatz_drive_report_id', __( 'Die Einsatz-ID ist ungültig. Geben Sie die numerische WordPress-ID des Einsatzes ein.', 'feuer-einsatz' ) ) );
		self::redirect( ( new Google_Drive_Report_Upload() )->upload( (int) $raw ), 'report_text_uploaded' );
	}
	/** Stand-alone page; the settings page shows render_section() in its Integrationen tab. */
	public static function render(): void {
		self::authorize();
		echo '<div class="wrap">';
		\FeuerEinsatz\Admin\Admin_Ui::page_header( __( 'Google Drive', 'feuer-einsatz' ) );
		self::render_section();
		echo '</div>';
	}

	public static function render_section(): void {
		self::authorize();
		echo '<h2>' . esc_html__( 'Google Drive', 'feuer-einsatz' ) . '</h2>';
		if ( isset( $_GET['sync_error_notice'] ) && is_scalar( $_GET['sync_error_notice'] ) ) {
			$notice = Admin_Notices::get_error( sanitize_text_field( wp_unslash( (string) $_GET['sync_error_notice'] ) ) );
			echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Die Aktion konnte nicht abgeschlossen werden:', 'feuer-einsatz' ) . '</strong></p><ul>';
			foreach ( $notice['messages'] ?: array( __( 'Die Fehlerbeschreibung ist nicht mehr verfügbar. Versuchen Sie es erneut.', 'feuer-einsatz' ) ) as $message ) echo '<li>' . esc_html( $message ) . '</li>';
			echo '</ul></div>';
		}
		$message = isset( $_GET['sync_message'] ) && is_scalar( $_GET['sync_message'] ) ? sanitize_key( wp_unslash( (string) $_GET['sync_message'] ) ) : '';
		$texts   = array(
			'connected'            => __( 'Google Drive wurde verbunden.', 'feuer-einsatz' ),
			'disconnected'         => __( 'Die lokalen Google-Drive-Zugangsdaten wurden entfernt.', 'feuer-einsatz' ),
			'folder_ready'         => __( 'Der Google-Drive-Ordner wurde geprüft und ist beschreibbar.', 'feuer-einsatz' ),
			'report_text_uploaded' => __( 'Die Textkopie wurde übertragen und anhand von Datei-ID, Größe und SHA-256-Prüfsumme überprüft.', 'feuer-einsatz' ),
		);
		if ( isset( $texts[ $message ] ) ) echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $texts[ $message ] ) . '</p></div>';

		$constants = array(
			'FEUER_EINSATZ_GOOGLE_CLIENT_ID'     => __( 'OAuth-Client-ID', 'feuer-einsatz' ),
			'FEUER_EINSATZ_GOOGLE_CLIENT_SECRET' => __( 'OAuth-Client-Secret', 'feuer-einsatz' ),
			'FEUER_EINSATZ_CREDENTIAL_KEY'       => __( 'Schlüssel zum Verschlüsseln der Zugangsdaten', 'feuer-einsatz' ),
		);
		$configured = true;
		$token      = ( new Google_Drive_Credential_Store() )->get();
		echo '<table class="widefat striped feuer-einsatz-status-table"><tbody>';
		foreach ( $constants as $constant => $label ) {
			$set        = \FeuerEinsatz\Admin\System_Checks::constant_set( $constant );
			$configured = $configured && $set;
			echo '<tr><th scope="row">' . esc_html( $label ) . '<br><code>' . esc_html( $constant ) . '</code></th><td>' . ( $set ? '<span class="feuer-einsatz-status is-ok">' . esc_html__( 'in wp-config.php vorhanden', 'feuer-einsatz' ) . '</span>' : '<span class="feuer-einsatz-status is-off">' . esc_html__( 'fehlt', 'feuer-einsatz' ) . '</span>' ) . '</td></tr>';
		}
		echo '<tr><th scope="row">' . esc_html__( 'Rücksprungadresse', 'feuer-einsatz' ) . '</th><td><code class="feuer-einsatz-copy">' . esc_html( self::callback_url() ) . '</code><p class="description">' . esc_html__( 'In Google Cloud als autorisierte Weiterleitungs-URI eintragen.', 'feuer-einsatz' ) . '</p></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Konto', 'feuer-einsatz' ) . '</th><td>';
		if ( is_wp_error( $token ) ) {
			echo '<span class="feuer-einsatz-status is-error">' . esc_html__( 'Fehler', 'feuer-einsatz' ) . '</span> ' . esc_html( implode( ' ', $token->get_error_messages() ) );
		} elseif ( null === $token ) {
			echo '<span class="feuer-einsatz-status is-off">' . esc_html__( 'nicht verbunden', 'feuer-einsatz' ) . '</span>';
		} else {
			echo '<span class="feuer-einsatz-status is-ok">' . esc_html__( 'verbunden', 'feuer-einsatz' ) . '</span> <span class="feuer-einsatz-muted">' . esc_html__( '(bei dieser Anzeige nicht online geprüft)', 'feuer-einsatz' ) . '</span>';
		}
		echo '</td></tr></tbody></table>';

		echo '<details class="feuer-einsatz-help"' . ( $configured ? '' : ' open' ) . '><summary>' . esc_html__( 'Einrichtung', 'feuer-einsatz' ) . '</summary><ol><li>' . esc_html__( 'In Google Cloud ein Projekt anlegen, die Drive API aktivieren und einen OAuth-Client vom Typ „Webanwendung“ erstellen.', 'feuer-einsatz' ) . '</li><li>' . esc_html__( 'Die Rücksprungadresse oben als Weiterleitungs-URI eintragen.', 'feuer-einsatz' ) . '</li><li>' . esc_html__( 'Client-ID, Client-Secret und einen Base64-kodierten 32-Byte-Schlüssel in wp-config.php eintragen.', 'feuer-einsatz' ) . '</li><li>' . esc_html__( '„Google Drive verbinden“ wählen und den Zugriff bestätigen.', 'feuer-einsatz' ) . '</li></ol><p>' . esc_html__( 'Das Plugin sieht nur Dateien, die es selbst anlegt. Nach dem Verbinden unten unter „Externe Kopien“ das Häkchen bei Google Drive setzen, dann werden Sicherungen, Einsatztexte und Kartenbilder automatisch übertragen.', 'feuer-einsatz' ) . '</p></details>';

		echo '<div class="feuer-einsatz-actions-row">';
		if ( ! is_string( $token ) ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="feuer_einsatz_drive_connect">'; wp_nonce_field( 'feuer_einsatz_drive_connect' );
			echo '<button class="button button-primary"' . disabled( $configured, false, false ) . '>' . esc_html__( 'Google Drive verbinden', 'feuer-einsatz' ) . '</button></form>';
		} else {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="feuer_einsatz_drive_folder">'; wp_nonce_field( 'feuer_einsatz_drive_folder' );
			echo '<button class="button">' . esc_html__( 'Ordner prüfen', 'feuer-einsatz' ) . '</button></form>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="feuer_einsatz_drive_disconnect">'; wp_nonce_field( 'feuer_einsatz_drive_disconnect' );
			echo '<button class="button">' . esc_html__( 'Verbindung trennen', 'feuer-einsatz' ) . '</button></form>';
		}
		echo '</div>';
		if ( is_string( $token ) ) {
			echo '<details class="feuer-einsatz-advanced"><summary>' . esc_html__( 'Einzelnen Einsatz als Textkopie übertragen', 'feuer-einsatz' ) . '</summary><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="feuer-einsatz-inline-form"><input type="hidden" name="action" value="feuer_einsatz_drive_report_text">'; wp_nonce_field( 'feuer_einsatz_drive_report_text' );
			echo '<label for="feuer-einsatz-drive-report-id">' . esc_html__( 'WordPress-ID des Einsatzes', 'feuer-einsatz' ) . '</label> <input id="feuer-einsatz-drive-report-id" name="report_id" type="number" min="1" step="1" required class="small-text"> <button class="button">' . esc_html__( 'Übertragen', 'feuer-einsatz' ) . '</button></form><p class="description">' . esc_html__( 'Die Datei enthält Einsatz- und Teilnehmerdaten. Sie ist kein Backup: Fotos und Kartenbild fehlen, spätere Änderungen werden nicht nachgetragen.', 'feuer-einsatz' ) . '</p></details>';
			echo '<p class="description">' . esc_html__( 'Trennen entfernt nur die Zugangsdaten auf dieser Website. Zum vollständigen Widerruf den Zugriff auch im Google-Konto entfernen; übertragene Dateien bleiben erhalten.', 'feuer-einsatz' ) . '</p>';
		}
	}
	private static function config() {
		$id = defined( 'FEUER_EINSATZ_GOOGLE_CLIENT_ID' ) ? constant( 'FEUER_EINSATZ_GOOGLE_CLIENT_ID' ) : null;
		$secret = defined( 'FEUER_EINSATZ_GOOGLE_CLIENT_SECRET' ) ? constant( 'FEUER_EINSATZ_GOOGLE_CLIENT_SECRET' ) : null;
		if ( ! is_string( $id ) || ! is_string( $secret ) || '' === $id || '' === $secret ) return new WP_Error( 'feuer_einsatz_drive_config_missing', __( 'Google-OAuth-Client-ID oder Client-Secret fehlen in wp-config.php. Die Verbindung wurde nicht gestartet.', 'feuer-einsatz' ) );
		return array( 'client_id' => $id, 'client_secret' => $secret );
	}
	private static function callback_url(): string { return add_query_arg( 'action', 'feuer_einsatz_drive_callback', admin_url( 'admin-post.php' ) ); }
	private static function authorize(): void { if ( ! current_user_can( 'manage_options' ) ) wp_die( esc_html__( 'Sie dürfen externe Synchronisierung nicht verwalten.', 'feuer-einsatz' ), '', array( 'response' => 403 ) ); }
	private static function redirect( $result, string $message = '' ): void {
		$args = array( 'page' => self::PAGE );
		if ( is_wp_error( $result ) ) $args['sync_error_notice'] = Admin_Notices::store_error( $result );
		elseif ( '' !== $message ) $args['sync_message'] = $message;
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}
}
