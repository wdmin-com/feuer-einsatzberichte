<?php
/** Copies checked photo bytes without replacing an existing destination. */
namespace FeuerEinsatz\Archives;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Archive_Media_File_Copy {
	/** Caller must verify both paths belong to approved private/public roots. @return true|WP_Error */
	public function copy( string $source, string $destination, int $size, string $digest, bool $private = false ) {
		if ( $size < 1 || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $digest ) || is_link( $source ) || ! is_file( $source ) || is_link( $destination ) ) return self::error( 'input', 'Die Quelldatei, das Ziel, die Dateigröße oder die SHA-256-Prüfsumme der Fotokopie ist ungültig.' );
		if ( is_file( $destination ) ) {
			$verified = $this->verify( $destination, $size, $digest );
			if ( is_wp_error( $verified ) ) return $verified;
			return ! $private || chmod( $destination, 0600 ) ? true : self::error( 'permissions', 'Die Rechte der vorhandenen privaten Fotodatei konnten nicht eingeschränkt werden.' );
		}
		if ( file_exists( $destination ) ) return self::error( 'target_conflict', 'Das Ziel der Fotokopie ist bereits belegt und wurde nicht überschrieben.' );
		$in = fopen( $source, 'rb' ); if ( false === $in ) return self::error( 'read_failed', 'Die vorbereitete Fotodatei konnte nicht gelesen werden. Prüfen Sie den Dateispeicher.' );
		try { $partial = $destination . '.' . bin2hex( random_bytes( 16 ) ) . '.partial'; } catch ( \Throwable $exception ) { fclose( $in ); return self::error( 'random_failed', 'Ein temporärer Dateiname für das Foto konnte nicht sicher erzeugt werden.' ); }
		$out = fopen( $partial, 'xb' ); if ( false === $out ) { fclose( $in ); return self::error( 'write_failed', 'Die temporäre Fotokopie konnte nicht angelegt werden. Prüfen Sie Speicherplatz und Dateirechte.' ); }
		$hash = hash_init( 'sha256' ); $total = 0; $failed = false;
		try {
			while ( ! feof( $in ) ) {
				$chunk = fread( $in, 65536 ); if ( false === $chunk || ( '' === $chunk && ! feof( $in ) ) ) { $failed = true; break; }
				$length = strlen( $chunk ); if ( $length > $size - $total ) { $failed = true; break; }
				$offset = 0; hash_update( $hash, $chunk ); $total += $length;
				while ( $offset < $length ) { $written = fwrite( $out, substr( $chunk, $offset ) ); if ( false === $written || 0 === $written ) { $failed = true; break 2; } $offset += $written; }
			}
			if ( ! fflush( $out ) ) $failed = true;
		} finally { fclose( $in ); fclose( $out ); }
		if ( $failed || $total !== $size || ! hash_equals( $digest, hash_final( $hash ) ) ) { unlink( $partial ); return self::error( 'checksum', 'Die Fotokopie konnte nicht vollständig geschrieben werden oder ihre Größe beziehungsweise SHA-256-Prüfsumme stimmt nicht. Die temporäre Datei wurde verworfen.' ); }
		if ( $private && ! chmod( $partial, 0600 ) ) { unlink( $partial ); return self::error( 'permissions', 'Die Rechte der privaten Fotokopie konnten nicht eingeschränkt werden. Die temporäre Datei wurde verworfen.' ); }
		if ( ! link( $partial, $destination ) && ! is_file( $destination ) ) { unlink( $partial ); return self::error( 'publish_failed', 'Die geprüfte Fotokopie konnte nicht atomar angelegt werden. Prüfen Sie Dateirechte und Dateisystem.' ); }
		unlink( $partial ); $verified = $this->verify( $destination, $size, $digest );
		if ( is_wp_error( $verified ) ) return $verified;
		return ! $private || chmod( $destination, 0600 ) ? true : self::error( 'permissions', 'Die Rechte der privaten Fotodatei konnten nicht eingeschränkt werden. Prüfen Sie den Dateispeicher.' );
	}
	private function verify( string $path, int $size, string $digest ) {
		clearstatcache( true, $path );
		if ( is_link( $path ) || ! is_file( $path ) || filesize( $path ) !== $size ) return self::error( 'target_conflict', 'Eine vorhandene Fotodatei ist ungültig oder hat eine andere Größe. Sie wurde nicht überschrieben.' );
		$actual = hash_file( 'sha256', $path );
		return is_string( $actual ) && hash_equals( $digest, $actual ) ? true : self::error( 'target_conflict', 'Eine vorhandene Fotodatei hat eine andere SHA-256-Prüfsumme. Sie wurde nicht überschrieben.' );
	}
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_media_copy_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
