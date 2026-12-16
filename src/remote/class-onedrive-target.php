<?php
/**
 * OneDrive target (Microsoft Graph). Files go to the app folder "Apps/<App name>/<folder>",
 * so the app never sees the rest of the drive (permission Files.ReadWrite.AppFolder).
 * Large files use an upload session that is resumed after an interruption.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Remote;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class OneDrive_Target implements Remote_Target {
	private const GRAPH    = 'https://graph.microsoft.com/v1.0/me/drive/special/approot';
	private const SESSIONS = 'feuer_einsatz_onedrive_sessions';
	private const CHUNK    = 5242880; // 16 × 320 KiB, as Graph requires.
	private const SIMPLE   = 4000000;

	public function id(): string {
		return 'onedrive';
	}

	public function label(): string {
		return 'OneDrive';
	}

	public function ready(): bool {
		$stored = Oauth_Client::stored( 'microsoft' );
		return ! empty( Remote_Settings::all()['onedrive_enabled'] ) && is_array( $stored );
	}

	private function path( string $relative ): string {
		$parts = array_filter( explode( '/', (string) Remote_Settings::all()['onedrive_folder'] . '/' . ltrim( str_replace( '\\', '/', $relative ), '/' ) ), 'strlen' );
		return implode( '/', array_map( 'rawurlencode', $parts ) );
	}

	public function put( string $local, string $relative ) {
		$size = (int) filesize( $local );
		if ( $size <= self::SIMPLE ) {
			$r = Oauth_Client::api( 'microsoft', 'PUT', self::GRAPH . ':/' . $this->path( $relative ) . ':/content', (string) file_get_contents( $local ), array( 'Content-Type' => 'application/octet-stream' ) );
			if ( is_wp_error( $r ) ) return $r;
			return $this->check_size( $r['body'], $size, $relative );
		}
		$sha = hash_file( 'sha256', $local );
		$sessions = get_option( self::SESSIONS, array() );
		$sessions = is_array( $sessions ) ? $sessions : array();
		$session = $sessions[ $relative ] ?? null;
		$offset = 0;
		if ( is_array( $session ) && $session['sha'] === $sha && strtotime( (string) $session['expires'] ) > time() + 60 ) {
			$status = wp_remote_get( $session['url'], array( 'timeout' => 30 ) );
			$json = is_wp_error( $status ) ? null : json_decode( (string) wp_remote_retrieve_body( $status ), true );
			$next = is_array( $json ) ? (string) ( $json['nextExpectedRanges'][0] ?? '' ) : '';
			if ( preg_match( '/^(\d+)-/', $next, $m ) ) {
				$offset = (int) $m[1];
			} else {
				$session = null;
			}
		} else {
			$session = null;
		}
		if ( null === $session ) {
			$r = Oauth_Client::api( 'microsoft', 'POST', self::GRAPH . ':/' . $this->path( $relative ) . ':/createUploadSession', array( 'item' => array( '@microsoft.graph.conflictBehavior' => 'replace' ) ) );
			if ( is_wp_error( $r ) ) return $r;
			if ( empty( $r['body']['uploadUrl'] ) ) return new WP_Error( 'feuer_einsatz_onedrive_session', __( 'OneDrive hat keine Upload-Sitzung bereitgestellt.', 'feuer-einsatz' ) );
			$session = array( 'url' => (string) $r['body']['uploadUrl'], 'sha' => $sha, 'expires' => (string) ( $r['body']['expirationDateTime'] ?? gmdate( 'c', time() + 3600 ) ) );
			$sessions[ $relative ] = $session;
			update_option( self::SESSIONS, $sessions, false );
		}
		$handle = fopen( $local, 'rb' );
		if ( ! $handle ) return new WP_Error( 'feuer_einsatz_onedrive_local', __( 'Die lokale Datei konnte nicht gelesen werden.', 'feuer-einsatz' ) );
		try {
			while ( $offset < $size ) {
				fseek( $handle, $offset );
				$chunk = (string) fread( $handle, self::CHUNK );
				$end = $offset + strlen( $chunk ) - 1;
				$r = null;
				for ( $try = 1; $try <= 3; $try++ ) {
					// The upload URL is pre-authorized; it must not receive the Authorization header.
					$r = wp_remote_request( $session['url'], array( 'method' => 'PUT', 'timeout' => 120, 'body' => $chunk, 'headers' => array( 'Content-Length' => (string) strlen( $chunk ), 'Content-Range' => 'bytes ' . $offset . '-' . $end . '/' . $size ) ) );
					$code = is_wp_error( $r ) ? 0 : (int) wp_remote_retrieve_response_code( $r );
					if ( in_array( $code, array( 200, 201, 202 ), true ) ) break;
					if ( $code >= 400 && $code < 500 && 429 !== $code ) break;
					sleep( $try );
				}
				$code = is_wp_error( $r ) ? 0 : (int) wp_remote_retrieve_response_code( $r );
				if ( ! in_array( $code, array( 200, 201, 202 ), true ) ) {
					return new WP_Error( 'feuer_einsatz_onedrive_chunk', sprintf( __( 'Die Übertragung zu OneDrive wurde bei Byte %1$d unterbrochen (HTTP %2$d). Der nächste Versuch setzt an dieser Stelle fort.', 'feuer-einsatz' ), $offset, $code ) );
				}
				$offset = $end + 1;
				if ( 202 !== $code ) {
					unset( $sessions[ $relative ] );
					update_option( self::SESSIONS, $sessions, false );
					return $this->check_size( json_decode( (string) wp_remote_retrieve_body( $r ), true ), $size, $relative );
				}
			}
		} finally {
			fclose( $handle );
		}
		return new WP_Error( 'feuer_einsatz_onedrive_incomplete', __( 'OneDrive hat den Abschluss der Übertragung nicht bestätigt.', 'feuer-einsatz' ) );
	}

	/** @param mixed $item */
	private function check_size( $item, int $size, string $relative ) {
		if ( ! is_array( $item ) || (int) ( $item['size'] ?? -1 ) !== $size ) {
			return new WP_Error( 'feuer_einsatz_onedrive_size', sprintf( __( 'Die Größe von %s in OneDrive stimmt nicht mit der lokalen Datei überein.', 'feuer-einsatz' ), $relative ) );
		}
		return array( 'size' => $size );
	}

	public function list( string $relative_dir ) {
		$names = array();
		$url = self::GRAPH . ':/' . $this->path( $relative_dir ) . ':/children?$select=name&$top=200';
		for ( $page = 0; $page < 50 && $url; $page++ ) {
			$r = Oauth_Client::api( 'microsoft', 'GET', $url );
			if ( is_wp_error( $r ) ) return 404 === (int) ( $r->get_error_data()['status'] ?? 0 ) ? array() : $r;
			foreach ( (array) ( $r['body']['value'] ?? array() ) as $item ) $names[] = (string) ( $item['name'] ?? '' );
			$url = (string) ( $r['body']['@odata.nextLink'] ?? '' );
		}
		return array_values( array_filter( $names ) );
	}

	public function delete( string $relative ) {
		$r = Oauth_Client::api( 'microsoft', 'DELETE', self::GRAPH . ':/' . $this->path( $relative ) );
		return is_wp_error( $r ) && 404 !== (int) ( $r->get_error_data()['status'] ?? 0 ) ? $r : true;
	}

	public function test() {
		if ( ! function_exists( 'wp_tempnam' ) ) require_once ABSPATH . 'wp-admin/includes/file.php';
		$tmp = wp_tempnam( 'feuer-einsatz-test' );
		file_put_contents( $tmp, 'Feuer Einsatzberichte ' . gmdate( 'c' ) ); // phpcs:ignore
		$put = $this->put( $tmp, 'verbindungstest.txt' );
		@unlink( $tmp ); // phpcs:ignore
		return is_wp_error( $put ) ? $put : $this->delete( 'verbindungstest.txt' );
	}
}
