<?php
/**
 * FTP / FTPS (explicit TLS) target based on the PHP FTP extension.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Remote;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Ftp_Target implements Remote_Target {
	public const SECRET = 'feuer_einsatz_ftp_password';

	/** @var \FTP\Connection|resource|null */
	private $conn = null;

	public function id(): string {
		return 'ftp';
	}

	public function label(): string {
		return __( 'FTP-Server', 'feuer-einsatz' );
	}

	public function ready(): bool {
		$s = Remote_Settings::all();
		return ! empty( $s['ftp_enabled'] ) && '' !== $s['ftp_host'] && '' !== $s['ftp_user'] && function_exists( 'ftp_connect' );
	}

	public static function save_password( string $password ) {
		return Secret_Box::put( self::SECRET, 'ftp', array( 'password' => $password ) );
	}

	/** @return true|WP_Error */
	private function connect() {
		if ( null !== $this->conn ) return true;
		if ( ! function_exists( 'ftp_connect' ) ) return new WP_Error( 'feuer_einsatz_ftp_ext', __( 'Die PHP-FTP-Erweiterung ist auf diesem Server nicht aktiviert.', 'feuer-einsatz' ) );
		$s = Remote_Settings::all();
		$secret = Secret_Box::get( self::SECRET, 'ftp' );
		if ( is_wp_error( $secret ) ) return $secret;
		if ( null === $secret ) return new WP_Error( 'feuer_einsatz_ftp_password_missing', __( 'Für den FTP-Server ist kein Passwort gespeichert.', 'feuer-einsatz' ) );
		$conn = $s['ftp_tls'] ? ( function_exists( 'ftp_ssl_connect' ) ? @ftp_ssl_connect( $s['ftp_host'], (int) $s['ftp_port'], 20 ) : false ) : @ftp_connect( $s['ftp_host'], (int) $s['ftp_port'], 20 ); // phpcs:ignore
		if ( ! $conn ) {
			return new WP_Error( 'feuer_einsatz_ftp_connect', sprintf( __( 'Keine Verbindung zu %1$s:%2$d%3$s. Prüfen Sie Adresse, Port und Firewall.', 'feuer-einsatz' ), $s['ftp_host'], (int) $s['ftp_port'], $s['ftp_tls'] ? ' (FTPS)' : '' ) );
		}
		if ( ! @ftp_login( $conn, $s['ftp_user'], (string) ( $secret['password'] ?? '' ) ) ) { // phpcs:ignore
			@ftp_close( $conn ); // phpcs:ignore
			return new WP_Error( 'feuer_einsatz_ftp_login', $s['ftp_tls'] ? __( 'Die Anmeldung am FTP-Server wurde abgelehnt. Prüfen Sie Benutzername und Passwort und ob der Server FTPS (explizites TLS) unterstützt.', 'feuer-einsatz' ) : __( 'Die Anmeldung am FTP-Server wurde abgelehnt. Prüfen Sie Benutzername und Passwort.', 'feuer-einsatz' ) );
		}
		ftp_pasv( $conn, (bool) $s['ftp_passive'] );
		$this->conn = $conn;
		return true;
	}

	private function remote( string $relative ): string {
		$relative = ltrim( str_replace( '\\', '/', $relative ), '/' );
		return rtrim( (string) Remote_Settings::all()['ftp_path'], '/' ) . ( '' === $relative ? '' : '/' . $relative );
	}

	/** @return true|WP_Error */
	private function mkdirs( string $dir ) {
		$path = '';
		foreach ( array_filter( explode( '/', $dir ), 'strlen' ) as $part ) {
			$path .= '/' . $part;
			if ( @ftp_chdir( $this->conn, $path ) ) continue; // phpcs:ignore
			if ( ! @ftp_mkdir( $this->conn, $path ) ) { // phpcs:ignore
				return new WP_Error( 'feuer_einsatz_ftp_mkdir', sprintf( __( 'Der Ordner %s konnte auf dem FTP-Server nicht angelegt werden. Prüfen Sie die Schreibrechte.', 'feuer-einsatz' ), $path ) );
			}
		}
		@ftp_chdir( $this->conn, '/' ); // phpcs:ignore
		return true;
	}

	public function put( string $local, string $relative ) {
		$ok = $this->connect();
		if ( is_wp_error( $ok ) ) return $ok;
		$target = $this->remote( $relative );
		$dir = $this->mkdirs( dirname( $target ) );
		if ( is_wp_error( $dir ) ) return $dir;
		$size = (int) filesize( $local );
		$part = $target . '.part';
		// Resume an interrupted upload of the same file.
		$existing = (int) @ftp_size( $this->conn, $part ); // phpcs:ignore
		$resume = $existing > 0 && $existing < $size ? $existing : 0;
		if ( $existing >= $size ) @ftp_delete( $this->conn, $part ); // phpcs:ignore
		$handle = fopen( $local, 'rb' );
		if ( ! $handle ) return new WP_Error( 'feuer_einsatz_ftp_local', __( 'Die lokale Datei konnte nicht gelesen werden.', 'feuer-einsatz' ) );
		if ( $resume ) fseek( $handle, $resume );
		$put = @ftp_fput( $this->conn, $part, $handle, FTP_BINARY, $resume ); // phpcs:ignore
		fclose( $handle );
		if ( ! $put ) {
			return new WP_Error( 'feuer_einsatz_ftp_put', sprintf( __( 'Die Übertragung von %s zum FTP-Server ist fehlgeschlagen. Ein erneuter Versuch setzt die Übertragung fort.', 'feuer-einsatz' ), basename( $local ) ) );
		}
		$remote_size = (int) @ftp_size( $this->conn, $part ); // phpcs:ignore
		if ( $remote_size !== $size && -1 !== $remote_size ) {
			@ftp_delete( $this->conn, $part ); // phpcs:ignore
			return new WP_Error( 'feuer_einsatz_ftp_size', sprintf( __( 'Die Datei %1$s kam unvollständig an (%2$d von %3$d Byte) und wurde verworfen.', 'feuer-einsatz' ), basename( $local ), $remote_size, $size ) );
		}
		@ftp_delete( $this->conn, $target ); // phpcs:ignore
		if ( ! @ftp_rename( $this->conn, $part, $target ) ) { // phpcs:ignore
			return new WP_Error( 'feuer_einsatz_ftp_rename', __( 'Die übertragene Datei konnte auf dem FTP-Server nicht umbenannt werden.', 'feuer-einsatz' ) );
		}
		return array( 'size' => $size );
	}

	public function list( string $relative_dir ) {
		$ok = $this->connect();
		if ( is_wp_error( $ok ) ) return $ok;
		$names = @ftp_nlist( $this->conn, $this->remote( $relative_dir ) ); // phpcs:ignore
		if ( false === $names ) return array();
		return array_values( array_filter( array_map( 'basename', $names ), static fn( $n ) => '.' !== $n && '..' !== $n ) );
	}

	public function delete( string $relative ) {
		$ok = $this->connect();
		if ( is_wp_error( $ok ) ) return $ok;
		if ( @ftp_delete( $this->conn, $this->remote( $relative ) ) ) return true; // phpcs:ignore
		// A file that is already gone counts as deleted; only a readable folder listing proves that.
		$listing = @ftp_nlist( $this->conn, dirname( $this->remote( $relative ) ) ); // phpcs:ignore
		if ( is_array( $listing ) && ! in_array( basename( $relative ), array_map( 'basename', $listing ), true ) ) return true;
		return new WP_Error( 'feuer_einsatz_ftp_delete', sprintf( __( '%s konnte auf dem FTP-Server nicht gelöscht werden.', 'feuer-einsatz' ), $relative ) ); // phpcs:ignore
	}

	public function test() {
		if ( ! function_exists( 'wp_tempnam' ) ) require_once ABSPATH . 'wp-admin/includes/file.php';
		$tmp = wp_tempnam( 'feuer-einsatz-test' );
		file_put_contents( $tmp, 'Feuer Einsatzberichte ' . gmdate( 'c' ) ); // phpcs:ignore
		$put = $this->put( $tmp, '.verbindungstest.txt' );
		@unlink( $tmp ); // phpcs:ignore
		if ( is_wp_error( $put ) ) return $put;
		return $this->delete( '.verbindungstest.txt' );
	}

	public function __destruct() {
		if ( $this->conn ) @ftp_close( $this->conn ); // phpcs:ignore
	}
}
