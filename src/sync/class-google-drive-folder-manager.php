<?php
/** Persists the folder ID before creating it, allowing safe retries. */
namespace FeuerEinsatz\Sync;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Google_Drive_Folder_Manager {
	private const OPTION = 'feuer_einsatz_drive_folder';
	/** @return array{id:string,name:string}|WP_Error */
	public function ensure() {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) ) return self::error( 'forbidden', 'Sie dürfen den Google-Drive-Ordner nicht verwalten.' );
		$lock_name = 'feuer_drive_folder_' . substr( hash( 'sha256', $wpdb->prefix ), 0, 40 );
		$locked = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock_name ) );
		if ( '' !== $wpdb->last_error || '1' !== (string) $locked ) return self::error( 'busy', 'Der Google-Drive-Ordner wird bereits bearbeitet oder die Datenbanksperre ist nicht verfügbar.' );
		try {
			$token = ( new Google_Drive_Connection() )->access_token();
			if ( is_wp_error( $token ) ) return $token;
			$state = get_option( self::OPTION, null );
			if ( null === $state ) {
				$id = ( new Google_Drive_Files() )->generate_id( $token );
				if ( is_wp_error( $id ) ) return $id;
				try { $marker = bin2hex( random_bytes( 32 ) ); }
				catch ( \Throwable $exception ) { return self::error( 'random', 'Die dauerhafte Ordner-Markierung konnte nicht erzeugt werden. Der Ordner wurde nicht angelegt.' ); }
				$state = array( 'version' => 1, 'id' => $id, 'marker' => $marker, 'status' => 'pending' );
				if ( ! add_option( self::OPTION, $state, '', false ) || get_option( self::OPTION, null ) !== $state ) return self::error( 'save_failed', 'Die reservierte Google-Drive-Ordner-ID konnte nicht sicher gespeichert werden. Es wurde kein Ordner erstellt.' );
			}
			if ( ! is_array( $state ) || count( $state ) !== 4 || 1 !== ( $state['version'] ?? null ) || ! is_string( $state['id'] ?? null ) || 1 !== preg_match( '/^[A-Za-z0-9_-]{1,256}$/D', $state['id'] ) || ! is_string( $state['marker'] ?? null ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $state['marker'] ) || ! in_array( $state['status'] ?? null, array( 'pending', 'ready' ), true ) ) return self::error( 'state_invalid', 'Die gespeicherte Google-Drive-Ordnerzuordnung ist beschädigt. Es wurde kein neuer Ordner angelegt.' );
			$folders = new Google_Drive_Folders();
			if ( 'pending' === $state['status'] ) {
				$created = $folders->create( $token, $state['id'], $state['marker'] );
				if ( is_wp_error( $created ) ) return $created;
			}
			$checked = $folders->inspect( $token, $state['id'], $state['marker'] );
			if ( is_wp_error( $checked ) ) return $checked;
			if ( 'ready' !== $checked['state'] ) return new WP_Error( 'feuer_einsatz_drive_folder_unavailable', sprintf( __( 'Der gespeicherte Google-Drive-Ordner ist nicht bereit (%s). Prüfen Sie Konto, Papierkorb und Schreibrechte. Es wurde keine neue Ordner-ID vergeben.', 'feuer-einsatz' ), $checked['state'] ) );
			if ( 'pending' === $state['status'] ) {
				$state['status'] = 'ready'; update_option( self::OPTION, $state, false );
				if ( get_option( self::OPTION, null ) !== $state ) return self::error( 'confirm_failed', 'Der Google-Drive-Ordner wurde bestätigt, aber sein lokaler Status konnte nicht gespeichert werden. Wiederholen Sie die Prüfung mit derselben Ordner-ID.' );
			}
			return array( 'id' => $state['id'], 'name' => $checked['name'] );
		} finally { $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) ); }
	}
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_drive_folder_manager_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
