<?php
/**
 * Google Drive as a target for backups and report files. Uses the existing Google Drive
 * connection (permission drive.file) and its folder "Feuer Einsatzberichte"; subfolders
 * "sicherungen" and "einsaetze" are created inside it. Uploads are resumable.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Remote;

use FeuerEinsatz\Sync\Google_Drive_Connection;
use FeuerEinsatz\Sync\Google_Drive_Folder_Manager;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Google_Drive_Target implements Remote_Target {
	private const API      = 'https://www.googleapis.com/drive/v3/files';
	private const UPLOAD   = 'https://www.googleapis.com/upload/drive/v3/files';
	private const FOLDERS  = 'feuer_einsatz_gdrive_target_folders';
	private const SESSIONS = 'feuer_einsatz_gdrive_target_sessions';
	private const CHUNK    = 8388608; // multiple of 256 KiB

	private ?string $token = null;

	public function id(): string {
		return 'google_drive';
	}

	public function label(): string {
		return 'Google Drive';
	}

	public function ready(): bool {
		return ! empty( Remote_Settings::all()['gdrive_enabled'] ) && null !== get_option( 'feuer_einsatz_google_drive_credentials', null );
	}

	/** @return string|WP_Error */
	private function token() {
		if ( null !== $this->token ) return $this->token;
		$token = ( new Google_Drive_Connection() )->access_token();
		if ( is_wp_error( $token ) ) return $token;
		return $this->token = $token;
	}

	/**
	 * @param array<string, mixed>|string|null $body
	 * @return array{code: int, body: mixed, headers: array<string, string>}|WP_Error
	 */
	private function call( string $method, string $url, $body = null, array $headers = array() ) {
		$token = $this->token();
		if ( is_wp_error( $token ) ) return $token;
		$args = array( 'method' => $method, 'timeout' => 120, 'headers' => array_merge( array( 'Authorization' => 'Bearer ' . $token ), $headers ) );
		if ( is_array( $body ) ) {
			$args['body'] = wp_json_encode( $body );
			$args['headers']['Content-Type'] = 'application/json; charset=UTF-8';
		} elseif ( is_string( $body ) ) {
			$args['body'] = $body;
		}
		$r = wp_remote_request( $url, $args );
		if ( is_wp_error( $r ) ) return new WP_Error( 'feuer_einsatz_gdrive_http', sprintf( __( 'Google Drive ist nicht erreichbar: %s', 'feuer-einsatz' ), $r->get_error_message() ) );
		$code = (int) wp_remote_retrieve_response_code( $r );
		$json = json_decode( (string) wp_remote_retrieve_body( $r ), true );
		$hdrs = array();
		foreach ( (array) wp_remote_retrieve_headers( $r ) as $k => $v ) $hdrs[ strtolower( (string) $k ) ] = is_array( $v ) ? (string) reset( $v ) : (string) $v;
		if ( $code >= 400 ) {
			return new WP_Error( 'feuer_einsatz_gdrive_status', sprintf( __( 'Google Drive meldet einen Fehler (HTTP %1$d): %2$s', 'feuer-einsatz' ), $code, mb_substr( (string) ( $json['error']['message'] ?? '' ), 0, 300 ) ), array( 'status' => $code ) );
		}
		return array( 'code' => $code, 'body' => $json, 'headers' => $hdrs );
	}

	private static function q( string $value ): string {
		return str_replace( array( '\\', "'" ), array( '\\\\', "\\'" ), $value );
	}

	/** @return string|WP_Error Folder ID for a relative directory ('' = root folder). */
	private function folder( string $dir ) {
		$root = ( new Google_Drive_Folder_Manager() )->ensure();
		if ( is_wp_error( $root ) ) return $root;
		$parent = (string) $root['id'];
		$cache = get_option( self::FOLDERS, array() );
		$cache = is_array( $cache ) && ( $cache['root'] ?? '' ) === $parent ? $cache : array( 'root' => $parent );
		$path = '';
		foreach ( array_filter( explode( '/', trim( $dir, '/' ) ), 'strlen' ) as $part ) {
			$path .= '/' . $part;
			if ( isset( $cache[ $path ] ) ) {
				$parent = $cache[ $path ];
				continue;
			}
			$q = "name = '" . self::q( $part ) . "' and '" . self::q( $parent ) . "' in parents and mimeType = 'application/vnd.google-apps.folder' and trashed = false";
			$r = $this->call( 'GET', self::API . '?' . http_build_query( array( 'q' => $q, 'fields' => 'files(id)', 'pageSize' => 1 ), '', '&', PHP_QUERY_RFC3986 ) );
			if ( is_wp_error( $r ) ) return $r;
			$id = (string) ( $r['body']['files'][0]['id'] ?? '' );
			if ( '' === $id ) {
				$r = $this->call( 'POST', self::API . '?fields=id', array( 'name' => $part, 'mimeType' => 'application/vnd.google-apps.folder', 'parents' => array( $parent ) ) );
				if ( is_wp_error( $r ) ) return $r;
				$id = (string) ( $r['body']['id'] ?? '' );
				if ( '' === $id ) return new WP_Error( 'feuer_einsatz_gdrive_folder', sprintf( __( 'Der Ordner %s konnte in Google Drive nicht angelegt werden.', 'feuer-einsatz' ), $part ) );
			}
			$cache[ $path ] = $id;
			$parent = $id;
		}
		update_option( self::FOLDERS, $cache, false );
		return $parent;
	}

	/** @return string|null|WP_Error */
	private function find( string $folder, string $name ) {
		$q = "name = '" . self::q( $name ) . "' and '" . self::q( $folder ) . "' in parents and trashed = false";
		$r = $this->call( 'GET', self::API . '?' . http_build_query( array( 'q' => $q, 'fields' => 'files(id)', 'pageSize' => 1 ), '', '&', PHP_QUERY_RFC3986 ) );
		if ( is_wp_error( $r ) ) return $r;
		return isset( $r['body']['files'][0]['id'] ) ? (string) $r['body']['files'][0]['id'] : null;
	}

	public function put( string $local, string $relative ) {
		$relative = ltrim( str_replace( '\\', '/', $relative ), '/' );
		$folder = $this->folder( dirname( $relative ) === '.' ? '' : dirname( $relative ) );
		if ( is_wp_error( $folder ) ) return $folder;
		$name = basename( $relative );
		$size = (int) filesize( $local );
		$sha = (string) hash_file( 'sha256', $local );
		$sessions = get_option( self::SESSIONS, array() );
		$sessions = is_array( $sessions ) ? $sessions : array();
		$session = $sessions[ $relative ] ?? null;
		$offset = 0;
		if ( is_array( $session ) && $session['sha'] === $sha ) {
			$r = wp_remote_request( $session['url'], array( 'method' => 'PUT', 'timeout' => 30, 'headers' => array( 'Content-Length' => '0', 'Content-Range' => 'bytes */' . $size ) ) );
			$code = is_wp_error( $r ) ? 0 : (int) wp_remote_retrieve_response_code( $r );
			if ( 308 === $code ) {
				$range = (string) wp_remote_retrieve_header( $r, 'range' );
				$offset = preg_match( '/bytes=0-(\d+)/', $range, $m ) ? (int) $m[1] + 1 : 0;
			} elseif ( in_array( $code, array( 200, 201 ), true ) ) {
				unset( $sessions[ $relative ] );
				update_option( self::SESSIONS, $sessions, false );
				return array( 'size' => $size );
			} else {
				$session = null;
			}
		} else {
			$session = null;
		}
		if ( null === $session ) {
			$existing = $this->find( $folder, $name );
			if ( is_wp_error( $existing ) ) return $existing;
			$r = null === $existing
				? $this->call( 'POST', self::UPLOAD . '?uploadType=resumable&fields=id,size', array( 'name' => $name, 'parents' => array( $folder ) ), array( 'X-Upload-Content-Length' => (string) $size, 'X-Upload-Content-Type' => 'application/octet-stream' ) )
				: $this->call( 'PATCH', self::UPLOAD . '/' . rawurlencode( $existing ) . '?uploadType=resumable&fields=id,size', array(), array( 'X-Upload-Content-Length' => (string) $size, 'X-Upload-Content-Type' => 'application/octet-stream' ) );
			if ( is_wp_error( $r ) ) return $r;
			$url = (string) ( $r['headers']['location'] ?? '' );
			if ( '' === $url ) return new WP_Error( 'feuer_einsatz_gdrive_session', __( 'Google Drive hat keine Upload-Sitzung bereitgestellt.', 'feuer-einsatz' ) );
			$session = array( 'url' => $url, 'sha' => $sha );
			$sessions[ $relative ] = $session;
			update_option( self::SESSIONS, $sessions, false );
		}
		$handle = fopen( $local, 'rb' );
		if ( ! $handle ) return new WP_Error( 'feuer_einsatz_gdrive_local', __( 'Die lokale Datei konnte nicht gelesen werden.', 'feuer-einsatz' ) );
		try {
			do {
				fseek( $handle, $offset );
				$chunk = $size > 0 ? (string) fread( $handle, self::CHUNK ) : '';
				$end = $offset + strlen( $chunk ) - 1;
				$headers = array( 'Content-Length' => (string) strlen( $chunk ) );
				if ( $size > 0 ) $headers['Content-Range'] = 'bytes ' . $offset . '-' . $end . '/' . $size;
				$r = null;
				for ( $try = 1; $try <= 3; $try++ ) {
					$r = wp_remote_request( $session['url'], array( 'method' => 'PUT', 'timeout' => 120, 'body' => $chunk, 'headers' => $headers ) );
					$code = is_wp_error( $r ) ? 0 : (int) wp_remote_retrieve_response_code( $r );
					if ( in_array( $code, array( 200, 201, 308 ), true ) || ( $code >= 400 && $code < 500 && 429 !== $code ) ) break;
					sleep( $try );
				}
				$code = is_wp_error( $r ) ? 0 : (int) wp_remote_retrieve_response_code( $r );
				if ( in_array( $code, array( 200, 201 ), true ) ) {
					unset( $sessions[ $relative ] );
					update_option( self::SESSIONS, $sessions, false );
					$item = json_decode( (string) wp_remote_retrieve_body( $r ), true );
					if ( isset( $item['size'] ) && (int) $item['size'] !== $size ) return new WP_Error( 'feuer_einsatz_gdrive_size', sprintf( __( 'Die Größe von %s in Google Drive stimmt nicht mit der lokalen Datei überein.', 'feuer-einsatz' ), $name ) );
					return array( 'size' => $size );
				}
				if ( 308 !== $code ) {
					return new WP_Error( 'feuer_einsatz_gdrive_chunk', sprintf( __( 'Die Übertragung zu Google Drive wurde bei Byte %1$d unterbrochen (HTTP %2$d). Der nächste Versuch setzt an dieser Stelle fort.', 'feuer-einsatz' ), $offset, $code ) );
				}
				$range = (string) wp_remote_retrieve_header( $r, 'range' );
				$offset = preg_match( '/bytes=0-(\d+)/', $range, $m ) ? (int) $m[1] + 1 : $end + 1;
			} while ( $offset < $size );
		} finally {
			fclose( $handle );
		}
		return new WP_Error( 'feuer_einsatz_gdrive_incomplete', __( 'Google Drive hat den Abschluss der Übertragung nicht bestätigt.', 'feuer-einsatz' ) );
	}

	public function list( string $relative_dir ) {
		$folder = $this->folder( $relative_dir );
		if ( is_wp_error( $folder ) ) return $folder;
		$names = array();
		$token = '';
		for ( $page = 0; $page < 50; $page++ ) {
			$args = array( 'q' => "'" . self::q( $folder ) . "' in parents and trashed = false", 'fields' => 'nextPageToken,files(name)', 'pageSize' => 1000 );
			if ( '' !== $token ) $args['pageToken'] = $token;
			$r = $this->call( 'GET', self::API . '?' . http_build_query( $args, '', '&', PHP_QUERY_RFC3986 ) );
			if ( is_wp_error( $r ) ) return $r;
			foreach ( (array) ( $r['body']['files'] ?? array() ) as $f ) $names[] = (string) ( $f['name'] ?? '' );
			$token = (string) ( $r['body']['nextPageToken'] ?? '' );
			if ( '' === $token ) break;
		}
		return array_values( array_filter( $names ) );
	}

	public function delete( string $relative ) {
		$relative = ltrim( $relative, '/' );
		$folder = $this->folder( dirname( $relative ) === '.' ? '' : dirname( $relative ) );
		if ( is_wp_error( $folder ) ) return $folder;
		$id = $this->find( $folder, basename( $relative ) );
		if ( is_wp_error( $id ) ) return $id;
		if ( null === $id ) return true;
		$r = $this->call( 'DELETE', self::API . '/' . rawurlencode( $id ) );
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
