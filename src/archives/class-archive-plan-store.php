<?php
/** Immutable private plan pages, keyed by their verified archive and cursor. */
namespace FeuerEinsatz\Archives;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Archive_Plan_Store {
	/** @return array<string,mixed>|WP_Error */
	public function read( string $job_uuid, string $archive_sha256, int $start_offset ) {
		if ( 1 !== preg_match( '/^[a-f0-9]{64}$/D', $archive_sha256 ) || $start_offset < 0 ) return self::error( 'page_invalid', 'Die Archiv-ID oder Position der Planportion ist ungültig.' );
		$work = ( new Archive_Part_Store() )->work_directory( $job_uuid );
		if ( is_wp_error( $work ) ) return $work;
		$directory = $work . DIRECTORY_SEPARATOR . 'plan';
		$path = $directory . DIRECTORY_SEPARATOR . sprintf( '%020d.json', $start_offset );
		if ( is_link( $directory ) || is_link( $path ) || ! is_file( $path ) ) return self::error( 'page_missing', 'Die gespeicherte Planportion fehlt oder ist ein symbolischer Link. Erstellen Sie bei Bedarf einen neuen Plan.' );
		$resolved = realpath( $path );
		$base = rtrim( wp_normalize_path( $work ), '/' );
		$canonical = false === $resolved ? '' : wp_normalize_path( $resolved );
		if ( '\\' === DIRECTORY_SEPARATOR ) { $base = strtolower( $base ); $canonical = strtolower( $canonical ); }
		if ( false === $resolved || ! str_starts_with( $canonical, $base . '/plan/' ) ) return self::error( 'path_unsafe', 'Die Planportion liegt außerhalb des privaten Arbeitsverzeichnisses.' );
		$size = filesize( $resolved );
		$limit = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		$budget = $limit > 0 ? max( 0, intdiv( $limit - memory_get_usage( true ), 4 ) ) : 67108864;
		if ( false === $size || $size < 2 || $size > min( $budget, 67108864 ) ) return self::error( 'page_size', 'Die Planportion fehlt, ist zu groß oder benötigt mehr Arbeitsspeicher als verfügbar. Prüfen Sie den Dateispeicher und das PHP-Speicherlimit.' );
		$json = file_get_contents( $resolved );
		$seal = get_option( self::seal_name( $job_uuid, $start_offset ), false );
		if ( ! is_string( $json ) || ! is_string( $seal ) || ! hash_equals( $archive_sha256 . ':' . hash( 'sha256', $json ), $seal ) ) return self::error( 'page_checksum', 'Die Prüfsumme der Planportion fehlt oder stimmt nicht mit dem gespeicherten Wert in der Datenbank überein. Erstellen Sie einen neuen Plan.' );
		$data = is_string( $json ) ? json_decode( $json, true ) : null;
		$page = is_array( $data ) ? ( $data['page'] ?? null ) : null;
		if ( ! is_array( $data ) || ( $data['archive_sha256'] ?? null ) !== $archive_sha256 || ( $data['start_offset'] ?? null ) !== $start_offset || ! is_array( $page ) || ! is_int( $page['offset'] ?? null ) || $page['offset'] <= $start_offset || false !== ( $page['done'] ?? null ) || ! is_string( $page['kind'] ?? null ) || ! is_array( $page['decisions'] ?? null ) ) return self::error( 'page_corrupt', 'Die Planportion ist beschädigt oder gehört zu einem anderen Archiv. Erstellen Sie einen neuen Plan.' );
		return $page;
	}

	/** @return array{path: string, sha256: string}|WP_Error */
	public function save( string $job_uuid, string $archive_sha256, int $start_offset, array $page, bool $must_exist = false ) {
		if ( 1 !== preg_match( '/^[a-f0-9]{64}$/D', $archive_sha256 ) || $start_offset < 0 || ! is_int( $page['offset'] ?? null ) || $page['offset'] <= $start_offset || ! is_bool( $page['done'] ?? null ) || $page['done'] || ! is_string( $page['kind'] ?? null ) || ! is_array( $page['decisions'] ?? null ) ) return self::error( 'page_invalid', 'Die Archiv-ID oder der Fortschritt einer Planportion ist ungültig. Die Portion wurde nicht gespeichert.' );
		$work = ( new Archive_Part_Store() )->work_directory( $job_uuid );
		if ( is_wp_error( $work ) ) return $work;
		$directory = $work . DIRECTORY_SEPARATOR . 'plan';
		if ( ! is_dir( $directory ) && ! wp_mkdir_p( $directory ) ) return self::error( 'directory_failed', 'Der private Ordner für den Wiederherstellungsplan konnte nicht angelegt werden. Prüfen Sie Dateirechte und Speicherplatz.' );
		$resolved = realpath( $directory );
		$base = rtrim( wp_normalize_path( $work ), '/' );
		$normalized = false === $resolved ? '' : wp_normalize_path( $resolved );
		if ( '\\' === DIRECTORY_SEPARATOR ) { $base = strtolower( $base ); $normalized = strtolower( $normalized ); }
		if ( false === $resolved || is_link( $directory ) || ! str_starts_with( $normalized, $base . '/' ) ) return self::error( 'directory_unsafe', 'Der Planordner liegt außerhalb des privaten Arbeitsverzeichnisses oder ist ein symbolischer Link.' );
		$path = $resolved . DIRECTORY_SEPARATOR . sprintf( '%020d.json', $start_offset );
		$json = wp_json_encode( array( 'archive_sha256' => $archive_sha256, 'start_offset' => $start_offset, 'page' => $page ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( ! is_string( $json ) ) return self::error( 'encode_failed', 'Die Planportion konnte nicht als JSON gespeichert werden. Prüfen Sie die Archivdaten.' );
		$digest = hash( 'sha256', $json );
		if ( is_link( $path ) ) return self::error( 'path_unsafe', 'Eine vorhandene Planportion ist ein symbolischer Link und darf nicht verwendet werden.' );
		if ( is_file( $path ) ) return $this->seal( $job_uuid, $archive_sha256, $start_offset, $path, $digest, $must_exist );
		if ( $must_exist ) return self::error( 'page_missing', 'Eine zuvor gespeicherte Planportion fehlt bei der erneuten Prüfung. Erstellen Sie einen neuen Plan.' );
		$partial = $path . '.' . bin2hex( random_bytes( 8 ) ) . '.partial';
		$stream = fopen( $partial, 'xb' );
		if ( false === $stream ) return self::error( 'write_failed', 'Die temporäre Planportion konnte nicht angelegt werden. Prüfen Sie Dateirechte und Speicherplatz.' );
		$offset = 0;
		$length = strlen( $json );
		$failed = false;
		try {
			while ( $offset < $length ) {
				$written = fwrite( $stream, substr( $json, $offset, 65536 ) );
				if ( false === $written || 0 === $written ) { $failed = true; break; }
				$offset += $written;
			}
			if ( ! fflush( $stream ) ) $failed = true;
		} finally { fclose( $stream ); }
		if ( $failed ) { unlink( $partial ); return self::error( 'write_failed', 'Die Planportion konnte nicht vollständig geschrieben werden. Prüfen Sie Dateirechte und Speicherplatz.' ); }
		if ( ! link( $partial, $path ) && ! is_file( $path ) ) { unlink( $partial ); return self::error( 'publish_failed', 'Die Planportion konnte nicht atomar freigegeben werden. Prüfen Sie Dateirechte und Dateisystem.' ); }
		unlink( $partial );
		return $this->seal( $job_uuid, $archive_sha256, $start_offset, $path, $digest );
	}

	/** @return array{path: string, sha256: string}|WP_Error */
	private function seal( string $job_uuid, string $archive_sha256, int $offset, string $path, string $digest, bool $must_exist = false ) {
		$existing = $this->existing( $path, $digest );
		if ( is_wp_error( $existing ) ) return $existing;
		$name = self::seal_name( $job_uuid, $offset );
		$expected = $archive_sha256 . ':' . $digest;
		if ( ! $must_exist ) add_option( $name, $expected, '', false );
		$actual = get_option( $name, false );
		if ( ! is_string( $actual ) || ! hash_equals( $expected, $actual ) ) return self::error( 'seal_failed', 'Die unabhängige Prüfsumme der Planportion konnte nicht gespeichert werden oder widerspricht einem vorhandenen Wert. Prüfen Sie die Datenbank und erstellen Sie bei Bedarf einen neuen Plan.' );
		return $existing;
	}

	private static function seal_name( string $job_uuid, int $offset ): string {
		return 'feuer_einsatz_plan_hash_' . hash( 'sha256', strtolower( $job_uuid ) . ':' . $offset );
	}

	/** @return array{path: string, sha256: string}|WP_Error */
	private function existing( string $path, string $digest ) {
		if ( is_link( $path ) || ! is_file( $path ) ) return self::error( 'path_unsafe', 'Die gespeicherte Planportion fehlt oder ist ein symbolischer Link.' );
		$actual = hash_file( 'sha256', $path );
		return is_string( $actual ) && hash_equals( $digest, $actual ) ? array( 'path' => $path, 'sha256' => $actual ) : self::error( 'retry_mismatch', 'Eine vorhandene Planportion weicht vom aktuellen Ergebnis oder Archiv ab. Die Aufgabe wurde gestoppt; erstellen Sie einen neuen Plan.' );
	}

	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_archive_plan_store_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
