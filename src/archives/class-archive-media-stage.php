<?php
/** Stages verified archive photo bytes in a private, retry-safe directory. */
namespace FeuerEinsatz\Archives;

use WP_Error;
use ZipArchive;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Archive_Media_Stage {
	/** Caller must own an authorized job and supply a record from a verified archive. @return array|WP_Error */
	public function stage( ZipArchive $zip, string $job_uuid, array $record ) {
		$uuid = $record['uuid'] ?? null; $data = $record['data'] ?? null;
		if ( ! is_string( $uuid ) || 1 !== preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D', $uuid ) || ! is_array( $data ) || 'photo' !== ( $data['role'] ?? null ) || ! is_string( $data['original_file'] ?? null ) || 1 !== preg_match( '#^media/' . preg_quote( $uuid, '#' ) . '/original\.(jpg|jpeg|png|webp)$#D', $data['original_file'], $match ) || ( $data['public_file'] ?? null ) !== 'media/' . $uuid . '/public.jpg' ) return self::error( 'record_invalid', 'Der archivierte Fotodatensatz oder seine Dateipfade sind ungültig. Es wurden keine Dateien vorbereitet.' );
		foreach ( array( 'original', 'public' ) as $kind ) if ( ! is_int( $data[$kind . '_size'] ?? null ) || $data[$kind . '_size'] < 1 || ! is_string( $data[$kind . '_sha256'] ?? null ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $data[$kind . '_sha256'] ) ) return self::error( 'record_invalid', 'Die Größe oder Prüfsumme einer archivierten Fotodatei ist ungültig. Es wurden keine Dateien vorbereitet.' );
		$work = ( new Archive_Part_Store() )->work_directory( $job_uuid ); if ( is_wp_error( $work ) ) return $work;
		$parent = $work . DIRECTORY_SEPARATOR . 'staged-media'; $directory = $parent . DIRECTORY_SEPARATOR . $uuid;
		if ( is_link( $parent ) || is_link( $directory ) || ( ! is_dir( $directory ) && ! wp_mkdir_p( $directory ) ) ) return self::error( 'directory_failed', 'Der private Foto-Arbeitsordner ist ein symbolischer Link oder konnte nicht angelegt werden.' );
		$resolved = realpath( $directory ); $base = rtrim( wp_normalize_path( $work ), '/' ); $actual = false === $resolved ? '' : wp_normalize_path( $resolved );
		if ( '\\' === DIRECTORY_SEPARATOR ) { $base = strtolower( $base ); $actual = strtolower( $actual ); }
		if ( false === $resolved || ! str_starts_with( $actual, $base . '/staged-media/' ) ) return self::error( 'directory_unsafe', 'Der Foto-Arbeitsordner liegt außerhalb des privaten Aufgabenverzeichnisses.' );
		$result = array();
		foreach ( array( 'original' => 'original.' . $match[1], 'public' => 'public.jpg' ) as $kind => $name ) {
			$path = $resolved . DIRECTORY_SEPARATOR . $name;
			$staged = $this->file( $zip, $data[$kind . '_file'], $path, $data[$kind . '_size'], $data[$kind . '_sha256'] );
			if ( is_wp_error( $staged ) ) return $staged;
			$result[$kind] = $path;
		}
		return $result;
	}
	private function file( ZipArchive $zip, string $entry, string $path, int $size, string $digest ) {
		if ( is_link( $path ) ) return self::error( 'path_unsafe', 'Eine vorbereitete Fotodatei ist ein symbolischer Link. Sie wurde nicht verwendet.' );
		if ( is_file( $path ) ) return $this->verify( $path, $size, $digest );
		$stat = $zip->statName( $entry ); if ( ! is_array( $stat ) || (int) $stat['size'] !== $size ) return self::error( 'archive_file_missing', 'Eine Fotodatei fehlt im Archiv oder ihre Größe stimmt nicht. Die Vorbereitung wurde gestoppt.' );
		$input = $zip->getStream( $entry ); if ( false === $input ) return self::error( 'archive_read', 'Eine Fotodatei kann nicht aus dem Archiv gelesen werden.' );
		try { $partial = $path . '.' . bin2hex( random_bytes( 16 ) ) . '.partial'; } catch ( \Throwable $exception ) { fclose( $input ); return self::error( 'random_failed', 'Ein temporärer Fotodateiname konnte nicht sicher erzeugt werden.' ); }
		$output = fopen( $partial, 'xb' ); if ( false === $output ) { fclose( $input ); return self::error( 'write_failed', 'Die temporäre Fotodatei konnte nicht angelegt werden. Prüfen Sie Speicherplatz und Dateirechte.' ); }
		$hash = hash_init( 'sha256' ); $total = 0; $failed = false;
		try {
			while ( ! feof( $input ) ) {
				$chunk = fread( $input, 65536 ); if ( false === $chunk || ( '' === $chunk && ! feof( $input ) ) ) { $failed = true; break; }
				$length = strlen( $chunk ); if ( $length > $size - $total ) { $failed = true; break; }
				hash_update( $hash, $chunk ); $total += $length; $offset = 0;
				while ( $offset < $length ) { $written = fwrite( $output, substr( $chunk, $offset ) ); if ( false === $written || 0 === $written ) { $failed = true; break 2; } $offset += $written; }
			}
			if ( ! fflush( $output ) ) $failed = true;
		} finally { fclose( $input ); fclose( $output ); }
		if ( $failed || $total !== $size || ! hash_equals( $digest, hash_final( $hash ) ) ) { unlink( $partial ); return self::error( 'checksum', 'Die Fotodatei konnte nicht vollständig gelesen oder geschrieben werden, oder ihre Größe beziehungsweise SHA-256-Prüfsumme stimmt nicht. Die temporäre Datei wurde verworfen.' ); }
		if ( ! link( $partial, $path ) && ! is_file( $path ) ) { unlink( $partial ); return self::error( 'publish_failed', 'Die geprüfte Fotodatei konnte nicht atomar vorbereitet werden. Prüfen Sie Dateirechte und Dateisystem.' ); }
		unlink( $partial ); return $this->verify( $path, $size, $digest );
	}
	private function verify( string $path, int $size, string $digest ) {
		clearstatcache( true, $path );
		if ( is_link( $path ) || ! is_file( $path ) || filesize( $path ) !== $size ) return self::error( 'existing_conflict', 'Eine vorbereitete Fotodatei fehlt, ist ein symbolischer Link oder hat eine andere Größe. Sie wurde nicht überschrieben.' );
		$hash = hash_file( 'sha256', $path );
		return is_string( $hash ) && hash_equals( $digest, $hash ) ? true : self::error( 'existing_conflict', 'Eine vorbereitete Fotodatei hat eine andere SHA-256-Prüfsumme. Sie wurde nicht überschrieben.' );
	}
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_media_stage_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
