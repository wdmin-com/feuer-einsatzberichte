<?php
/**
 * Section "Externe Kopien und Kalender" on the Integration tab of the settings page.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Sync;

use FeuerEinsatz\Core\Admin_Notices;
use FeuerEinsatz\Remote\Calendar_Sync;
use FeuerEinsatz\Remote\Ftp_Target;
use FeuerEinsatz\Remote\Oauth_Client;
use FeuerEinsatz\Remote\OneDrive_Target;
use FeuerEinsatz\Remote\Remote_Settings;
use FeuerEinsatz\Remote\Remote_Sync;
use FeuerEinsatz\Remote\Secret_Box;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Remote_Admin {
	private const ACTIONS = array( 'save', 'test', 'connect', 'disconnect', 'run' );

	public static function register(): void {
		foreach ( self::ACTIONS as $action ) {
			add_action( 'admin_post_feuer_einsatz_remote_' . $action, array( self::class, 'handle_' . $action ) );
		}
		add_action( 'admin_post_feuer_einsatz_oauth_microsoft', array( self::class, 'callback_microsoft' ) );
		add_action( 'admin_post_feuer_einsatz_oauth_google', array( self::class, 'callback_google' ) );
	}

	private static function guard( string $action ): void {
		if ( ! current_user_can( 'manage_options' ) ) wp_die( esc_html__( 'Sie dürfen externe Verbindungen nicht verwalten.', 'feuer-einsatz' ), 403 );
		check_admin_referer( 'feuer_einsatz_remote_' . $action );
	}

	private static function back( string $message, $error = null ): void {
		$args = array( 'page' => 'feuer-einsatz-settings', 'tab' => 'integration', 'remote_message' => $message );
		if ( $error instanceof WP_Error ) {
			$args['remote_message'] = 'error';
			$args['remote_error'] = Admin_Notices::store_error( $error );
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) . '#feuer-einsatz-remote' );
		exit;
	}

	public static function handle_save(): void {
		self::guard( 'save' );
		$input = isset( $_POST['remote'] ) && is_array( $_POST['remote'] ) ? wp_unslash( $_POST['remote'] ) : array(); // phpcs:ignore
		$settings = Remote_Settings::sanitize( $input );
		$settings['run_as'] = get_current_user_id();
		update_option( Remote_Settings::OPTION, $settings, false );
		$password = isset( $_POST['ftp_password'] ) && is_string( $_POST['ftp_password'] ) ? wp_unslash( $_POST['ftp_password'] ) : ''; // phpcs:ignore -- stored encrypted as entered.
		if ( '' !== $password ) {
			$saved = Ftp_Target::save_password( $password );
			if ( is_wp_error( $saved ) ) self::back( '', $saved );
		}
		self::back( 'saved' );
	}

	public static function handle_test(): void {
		self::guard( 'test' );
		$which = sanitize_key( (string) ( $_POST['target'] ?? '' ) );
		$target = 'onedrive' === $which ? new OneDrive_Target() : ( 'google_drive' === $which ? new \FeuerEinsatz\Remote\Google_Drive_Target() : new Ftp_Target() );
		$result = $target->test();
		Remote_Sync::log( $target->label(), __( 'Verbindungstest', 'feuer-einsatz' ), $result );
		self::back( 'tested', is_wp_error( $result ) ? $result : null );
	}

	public static function handle_connect(): void {
		self::guard( 'connect' );
		$provider = 'google' === ( $_POST['provider'] ?? '' ) ? 'google' : 'microsoft';
		$url = Oauth_Client::authorization_url( $provider );
		if ( is_wp_error( $url ) ) self::back( '', $url );
		wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect -- provider login page.
		exit;
	}

	public static function handle_disconnect(): void {
		self::guard( 'disconnect' );
		Oauth_Client::disconnect( 'google' === ( $_POST['provider'] ?? '' ) ? 'google' : 'microsoft' );
		self::back( 'disconnected' );
	}

	public static function handle_run(): void {
		self::guard( 'run' );
		$what = sanitize_key( (string) ( $_POST['what'] ?? '' ) );
		if ( 'backup' === $what ) {
			$items = \FeuerEinsatz\Backup\Backup_Store::all();
			if ( is_wp_error( $items ) || ! $items ) self::back( '', is_wp_error( $items ) ? $items : new WP_Error( 'feuer_einsatz_remote_no_backup', __( 'Es gibt noch keine Sicherung. Erstellen Sie zuerst eine auf der Seite Sicherung.', 'feuer-einsatz' ) ) );
			wp_schedule_single_event( time(), Remote_Sync::HOOK_BACKUP, array( (string) $items[0]['file'], 0 ) );
		} elseif ( 'reports' === $what ) {
			wp_schedule_single_event( time(), Remote_Sync::HOOK_ALL, array( 0 ) );
		} elseif ( 'calendar' === $what ) {
			global $wpdb;
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status = 'publish' ORDER BY ID DESC LIMIT 200", \FeuerEinsatz\Reports\Report_Type::NAME ) );
			foreach ( $ids as $i => $id ) wp_schedule_single_event( time() + $i * 2, Calendar_Sync::HOOK, array( (int) $id, 0 ) );
		}
		spawn_cron();
		self::back( 'queued' );
	}

	private static function callback( string $provider ): void {
		if ( ! current_user_can( 'manage_options' ) ) wp_die( esc_html__( 'Sie dürfen externe Verbindungen nicht verwalten.', 'feuer-einsatz' ), 403 );
		$error = isset( $_GET['error'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['error'] ) ) : '';
		if ( '' !== $error ) {
			$description = isset( $_GET['error_description'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['error_description'] ) ) : '';
			self::back( '', new WP_Error( 'feuer_einsatz_oauth_denied', sprintf( __( 'Die Verbindung wurde beim Anbieter nicht erlaubt: %s', 'feuer-einsatz' ), trim( $error . ' ' . $description ) ) ) );
		}
		$result = Oauth_Client::finish( $provider, sanitize_key( wp_unslash( (string) ( $_GET['state'] ?? '' ) ) ), (string) wp_unslash( $_GET['code'] ?? '' ) ); // phpcs:ignore
		self::back( 'connected', is_wp_error( $result ) ? $result : null );
	}

	public static function callback_microsoft(): void {
		self::callback( 'microsoft' );
	}

	public static function callback_google(): void {
		self::callback( 'google' );
	}

	private static function form( string $action, array $fields, string $label, string $class = 'button' ): string {
		$html = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="feuer-einsatz-inline-form" style="display:inline-block;margin:0 6px 6px 0"><input type="hidden" name="action" value="feuer_einsatz_remote_' . esc_attr( $action ) . '">' . wp_nonce_field( 'feuer_einsatz_remote_' . $action, '_wpnonce', true, false );
		foreach ( $fields as $k => $v ) $html .= '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '">';
		return $html . '<button type="submit" class="' . esc_attr( $class ) . '">' . esc_html( $label ) . '</button></form>';
	}

	private static function connection( string $provider ): string {
		$stored = Oauth_Client::stored( $provider );
		if ( is_array( $stored ) ) {
			$account = (string) ( $stored['account'] ?? '' );
			return '<span class="feuer-einsatz-status is-ok">' . esc_html( '' !== $account ? sprintf( __( 'Verbunden: %s', 'feuer-einsatz' ), $account ) : __( 'Verbunden', 'feuer-einsatz' ) ) . '</span> ' . self::form( 'disconnect', array( 'provider' => $provider ), __( 'Trennen', 'feuer-einsatz' ), 'button-link' );
		}
		if ( is_wp_error( $stored ) ) return '<span class="feuer-einsatz-status is-warning">' . esc_html( $stored->get_error_message() ) . '</span> ' . self::form( 'disconnect', array( 'provider' => $provider ), __( 'Zugang entfernen', 'feuer-einsatz' ), 'button-link' );
		if ( ! Oauth_Client::configured( $provider ) ) {
			$p = Oauth_Client::provider( $provider );
			return '<span class="description">' . esc_html( sprintf( __( 'Nicht eingerichtet. In wp-config.php werden %1$s, %2$s und FEUER_EINSATZ_CREDENTIAL_KEY benötigt. Rücksprungadresse für die App-Registrierung: %3$s', 'feuer-einsatz' ), $p['id_const'], $p['secret_const'], Oauth_Client::redirect_uri( $provider ) ) ) . '</span>';
		}
		return self::form( 'connect', array( 'provider' => $provider ), sprintf( __( 'Mit %s verbinden', 'feuer-einsatz' ), 'google' === $provider ? 'Google' : 'Microsoft' ), 'button button-secondary' ) . ' <span class="description">' . esc_html( sprintf( __( 'Rücksprungadresse: %s', 'feuer-einsatz' ), Oauth_Client::redirect_uri( $provider ) ) ) . '</span>';
	}

	private static function notices(): void {
		$token = isset( $_GET['remote_error'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['remote_error'] ) ) : '';
		if ( '' !== $token ) {
			$notice = Admin_Notices::get_error( $token );
			echo '<div class="notice notice-error inline"><p>' . implode( '<br>', array_map( 'esc_html', $notice['messages'] ?: array( __( 'Der Vorgang ist fehlgeschlagen.', 'feuer-einsatz' ) ) ) ) . '</p></div>'; // phpcs:ignore
			return;
		}
		$texts = array(
			'saved'        => __( 'Die Einstellungen für externe Kopien und Kalender wurden gespeichert.', 'feuer-einsatz' ),
			'tested'       => __( 'Verbindungstest erfolgreich: Eine Testdatei wurde geschrieben und wieder gelöscht.', 'feuer-einsatz' ),
			'connected'    => __( 'Das Konto wurde verbunden.', 'feuer-einsatz' ),
			'disconnected' => __( 'Die Verbindung wurde getrennt und der gespeicherte Zugang gelöscht. Entziehen Sie die Berechtigung bei Bedarf auch im Konto des Anbieters.', 'feuer-einsatz' ),
			'queued'       => __( 'Die Übertragung wurde gestartet und läuft im Hintergrund. Das Ergebnis erscheint im Protokoll.', 'feuer-einsatz' ),
		);
		$m = isset( $_GET['remote_message'] ) ? sanitize_key( wp_unslash( (string) $_GET['remote_message'] ) ) : '';
		if ( isset( $texts[ $m ] ) ) echo '<div class="notice notice-success inline"><p>' . esc_html( $texts[ $m ] ) . '</p></div>';
	}

	public static function render_section(): void {
		$s = Remote_Settings::all();
		echo '<h2 id="feuer-einsatz-remote">' . esc_html__( 'Externe Kopien und Kalender', 'feuer-einsatz' ) . '</h2>';
		self::notices();
		echo '<p>' . esc_html__( 'Sicherungen sowie Text und Kartenbild jedes veröffentlichten Einsatzes können zusätzlich auf einen FTP-Server, nach OneDrive oder Google Drive kopiert werden. Externe Kopien ersetzen nicht die geprüften Sicherungen auf dieser Website.', 'feuer-einsatz' ) . '</p>';
		if ( ! Secret_Box::available() ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Zum Speichern von Passwörtern und Zugängen muss in wp-config.php FEUER_EINSATZ_CREDENTIAL_KEY gesetzt sein (Base64 von 32 zufälligen Bytes, z. B. erzeugt mit: openssl rand -base64 32).', 'feuer-einsatz' ) . '</p></div>';
		}
		$o = 'remote';
		$chk = static fn( string $key, string $label ): string => '<label><input type="checkbox" name="' . $o . '[' . $key . ']" value="1"' . checked( ! empty( $s[ $key ] ), true, false ) . '> ' . esc_html( $label ) . '</label>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="feuer_einsatz_remote_save">';
		wp_nonce_field( 'feuer_einsatz_remote_save' );
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row">' . esc_html__( 'Was wird kopiert', 'feuer-einsatz' ) . '</th><td>' . $chk( 'send_backups', __( 'Jede neue Sicherung (ZIP mit Prüfsummen)', 'feuer-einsatz' ) ) . '<br>' . $chk( 'send_reports', __( 'Text und Kartenbild jedes veröffentlichten Einsatzes (nur bei Änderungen)', 'feuer-einsatz' ) ) . '<br><label>' . esc_html__( 'Extern aufbewahren:', 'feuer-einsatz' ) . ' <input type="number" class="small-text" min="1" max="100" name="remote[remote_keep]" value="' . esc_attr( (string) $s['remote_keep'] ) . '"> ' . esc_html__( 'Sicherungen', 'feuer-einsatz' ) . '</label></td></tr>'; // phpcs:ignore
		echo '<tr><th scope="row">' . esc_html__( 'FTP-Server', 'feuer-einsatz' ) . '</th><td>' . $chk( 'ftp_enabled', __( 'Kopien auf einen FTP-Server übertragen', 'feuer-einsatz' ) ); // phpcs:ignore
		echo '<p><label for="fe-ftp-host">' . esc_html__( 'Server', 'feuer-einsatz' ) . '</label> <input id="fe-ftp-host" class="regular-text" name="remote[ftp_host]" value="' . esc_attr( $s['ftp_host'] ) . '" placeholder="ftp.example.de"> <label for="fe-ftp-port">' . esc_html__( 'Port', 'feuer-einsatz' ) . '</label> <input id="fe-ftp-port" type="number" class="small-text" name="remote[ftp_port]" value="' . esc_attr( (string) $s['ftp_port'] ) . '"></p>';
		echo '<p><label for="fe-ftp-user">' . esc_html__( 'Benutzer', 'feuer-einsatz' ) . '</label> <input id="fe-ftp-user" class="regular-text" name="remote[ftp_user]" value="' . esc_attr( $s['ftp_user'] ) . '" autocomplete="off"> <label for="fe-ftp-pass">' . esc_html__( 'Passwort', 'feuer-einsatz' ) . '</label> <input id="fe-ftp-pass" type="password" class="regular-text" name="ftp_password" value="" autocomplete="new-password" placeholder="' . esc_attr( null !== get_option( Ftp_Target::SECRET, null ) ? __( 'gespeichert – leer lassen zum Beibehalten', 'feuer-einsatz' ) : '' ) . '"></p>';
		echo '<p><label for="fe-ftp-path">' . esc_html__( 'Ordner', 'feuer-einsatz' ) . '</label> <input id="fe-ftp-path" class="regular-text" name="remote[ftp_path]" value="' . esc_attr( $s['ftp_path'] ) . '"></p>';
		echo '<p>' . $chk( 'ftp_tls', __( 'Verschlüsselt (FTPS mit explizitem TLS, empfohlen)', 'feuer-einsatz' ) ) . ' &nbsp; ' . $chk( 'ftp_passive', __( 'Passiver Modus', 'feuer-einsatz' ) ) . '</p></td></tr>'; // phpcs:ignore
		echo '<tr><th scope="row">OneDrive</th><td>' . $chk( 'onedrive_enabled', __( 'Kopien nach OneDrive übertragen (App-Ordner)', 'feuer-einsatz' ) ) . '<p><label for="fe-od-folder">' . esc_html__( 'Ordner im App-Ordner', 'feuer-einsatz' ) . '</label> <input id="fe-od-folder" class="regular-text" name="remote[onedrive_folder]" value="' . esc_attr( $s['onedrive_folder'] ) . '"></p></td></tr>'; // phpcs:ignore
		$gdrive_connected = null !== get_option( 'feuer_einsatz_google_drive_credentials', null );
		echo '<tr><th scope="row">Google Drive</th><td>' . $chk( 'gdrive_enabled', __( 'Kopien nach Google Drive übertragen (Ordner „Feuer Einsatzberichte“)', 'feuer-einsatz' ) ) . '<p class="description">' . esc_html( $gdrive_connected ? __( 'Verwendet die Google-Drive-Verbindung oben auf dieser Seite.', 'feuer-einsatz' ) : __( 'Verbinden Sie zuerst Google Drive oben auf dieser Seite.', 'feuer-einsatz' ) ) . '</p></td></tr>'; // phpcs:ignore
		echo '<tr><th scope="row">' . esc_html__( 'Kalender', 'feuer-einsatz' ) . '</th><td>' . $chk( 'google_calendar_enabled', __( 'Veröffentlichte Einsätze in Google Calendar eintragen', 'feuer-einsatz' ) ) . ' <label for="fe-gcal">' . esc_html__( 'Kalender-ID', 'feuer-einsatz' ) . '</label> <input id="fe-gcal" name="remote[google_calendar_id]" value="' . esc_attr( $s['google_calendar_id'] ) . '"><br>' . $chk( 'outlook_enabled', __( 'Veröffentlichte Einsätze in Outlook eintragen (Microsoft-Konto)', 'feuer-einsatz' ) ); // phpcs:ignore
		echo '<p><label for="fe-cal-addr">' . esc_html__( 'Ort im Termin', 'feuer-einsatz' ) . '</label> <select id="fe-cal-addr" name="remote[calendar_address]">';
		foreach ( array( 'public' => __( 'nur öffentliche Ortsangabe', 'feuer-einsatz' ), 'full' => __( 'genaue Adresse (nur für interne Kalender)', 'feuer-einsatz' ), 'none' => __( 'kein Ort', 'feuer-einsatz' ) ) as $v => $l ) echo '<option value="' . esc_attr( $v ) . '"' . selected( $s['calendar_address'], $v, false ) . '>' . esc_html( $l ) . '</option>';
		echo '</select> <label for="fe-cal-min">' . esc_html__( 'Dauer', 'feuer-einsatz' ) . '</label> <input id="fe-cal-min" type="number" class="small-text" min="15" max="1440" name="remote[calendar_minutes]" value="' . esc_attr( (string) $s['calendar_minutes'] ) . '"> ' . esc_html__( 'Minuten', 'feuer-einsatz' ) . '</p>';
		echo '<p class="description">' . esc_html__( 'Ein Termin wird nur geändert, wenn sich Titel, Zeit, Ort oder Beschreibung geändert haben. Wird ein Einsatz zurückgezogen oder gelöscht, wird sein Termin entfernt.', 'feuer-einsatz' ) . '</p></td></tr>';
		echo '</tbody></table>';
		submit_button( __( 'Einstellungen speichern', 'feuer-einsatz' ), 'primary', 'submit', false );
		echo '</form>';

		echo '<h3>' . esc_html__( 'Verbindungen', 'feuer-einsatz' ) . '</h3><table class="widefat striped" style="max-width:960px"><tbody>';
		echo '<tr><th scope="row">' . esc_html__( 'FTP-Server', 'feuer-einsatz' ) . '</th><td>' . ( ( new Ftp_Target() )->ready() ? self::form( 'test', array( 'target' => 'ftp' ), __( 'Verbindung testen', 'feuer-einsatz' ) ) : '<span class="description">' . esc_html__( 'Aktivieren und Zugangsdaten speichern, dann testen.', 'feuer-einsatz' ) . '</span>' ) . '</td></tr>'; // phpcs:ignore
		echo '<tr><th scope="row">' . esc_html__( 'Microsoft (OneDrive, Outlook)', 'feuer-einsatz' ) . '</th><td>' . self::connection( 'microsoft' ) . ( ( new OneDrive_Target() )->ready() ? ' ' . self::form( 'test', array( 'target' => 'onedrive' ), __( 'OneDrive testen', 'feuer-einsatz' ) ) : '' ) . '</td></tr>'; // phpcs:ignore
		echo '<tr><th scope="row">Google Drive</th><td>' . ( ( new \FeuerEinsatz\Remote\Google_Drive_Target() )->ready() ? self::form( 'test', array( 'target' => 'google_drive' ), __( 'Google Drive testen', 'feuer-einsatz' ) ) : '<span class="description">' . esc_html__( 'Aktivieren und oben mit Google Drive verbinden, dann testen.', 'feuer-einsatz' ) . '</span>' ) . '</td></tr>'; // phpcs:ignore
		echo '<tr><th scope="row">Google Calendar</th><td>' . self::connection( 'google' ) . '</td></tr>'; // phpcs:ignore
		echo '</tbody></table>';

		echo '<p class="feuer-einsatz-actions">' . self::form( 'run', array( 'what' => 'backup' ), __( 'Neueste Sicherung jetzt kopieren', 'feuer-einsatz' ) ) . ' ' . self::form( 'run', array( 'what' => 'reports' ), __( 'Alle Einsätze jetzt abgleichen', 'feuer-einsatz' ) ) . ' ' . self::form( 'run', array( 'what' => 'calendar' ), __( 'Kalender jetzt abgleichen', 'feuer-einsatz' ) ) . '</p>'; // phpcs:ignore

		echo '<h3>' . esc_html__( 'Protokoll', 'feuer-einsatz' ) . '</h3>';
		self::render_log();
	}

	/** Last transfers; also shown under Logs › Externe Kopien. */
	public static function render_log(): void {
		$log = get_option( Remote_Sync::LOG, array() );
		if ( ! is_array( $log ) || ! $log ) {
			echo '<p class="description">' . esc_html__( 'Noch keine Übertragungen.', 'feuer-einsatz' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Zeit', 'feuer-einsatz' ) . '</th><th>' . esc_html__( 'Ziel', 'feuer-einsatz' ) . '</th><th>' . esc_html__( 'Inhalt', 'feuer-einsatz' ) . '</th><th>' . esc_html__( 'Ergebnis', 'feuer-einsatz' ) . '</th></tr></thead><tbody>';
		foreach ( array_slice( $log, 0, 20 ) as $row ) {
			echo '<tr><td>' . esc_html( get_date_from_gmt( (string) $row['at'], 'd.m.Y H:i' ) ) . '</td><td>' . esc_html( (string) $row['target'] ) . '</td><td>' . esc_html( (string) $row['what'] ) . '</td><td>' . ( $row['ok'] ? '<span class="feuer-einsatz-status is-ok">' . esc_html__( 'erfolgreich', 'feuer-einsatz' ) . '</span>' : '<span class="feuer-einsatz-status is-warning">' . esc_html( (string) $row['message'] ) . '</span>' ) . '</td></tr>'; // phpcs:ignore
		}
		echo '</tbody></table>';
	}
}
