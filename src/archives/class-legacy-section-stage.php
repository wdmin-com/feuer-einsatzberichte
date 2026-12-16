<?php
/** Stages verified format-2 records as bounded immutable pages. */
namespace FeuerEinsatz\Archives;

use WP_Error;
use ZipArchive;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Legacy_Section_Stage {
	private const SECTIONS = array( 'reports', 'options', 'transients', 'comments', 'terms', 'keyword_terms', 'attachments', 'participants', 'stats', 'statistics_cache', 'organizations', 'logs' );
	private const MAX_PAGE_BYTES = 8388608;

	/** One provisional page. The caller must run verify_parts before use. */
	public function stage_page( string $job_uuid, string $archive_path, string $archive_sha256, string $section, int $offset, int $index ) {
		if ( ! in_array( $section, self::SECTIONS, true ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $archive_sha256 ) || $offset < 0 || $index < 0 || is_link( $archive_path ) || ! is_file( $archive_path ) ) return self::error( 'input', 'Archiv, Prüfsumme, Position oder Datensektion ist ungültig.' );
		$work = ( new Archive_Part_Store() )->work_directory( $job_uuid );
		if ( is_wp_error( $work ) ) return $work;
		$zip = new ZipArchive();
		if ( true !== $zip->open( $archive_path, ZipArchive::CHECKCONS ) ) return self::error( 'open', 'Das alte Archiv kann nicht geöffnet werden.' );
		try {
			$path = 'records/' . $section . '.ndjson';
			$stat = $zip->statName( $path );
			if ( ! is_array( $stat ) || ! isset( $stat['size'] ) || $offset > (int) $stat['size'] ) return self::error( 'offset', 'Die gespeicherte Position liegt außerhalb der Archivsektion.' );
			$stream = $zip->getStream( $path );
			if ( false === $stream ) return self::error( 'section_open', 'Die angeforderte Archivsektion kann nicht geöffnet werden.' );
			try {
				$remaining = $offset;
				while ( $remaining > 0 ) {
					$chunk = fread( $stream, min( 65536, $remaining ) );
					if ( false === $chunk || '' === $chunk ) return self::error( 'read', 'Die gespeicherte Position der Archivsektion konnte nicht erreicht werden.' );
					$remaining -= strlen( $chunk );
				}
				$buffer = ''; $count = 0;
				while ( $count < 25 ) {
					$line = fgets( $stream, self::MAX_PAGE_BYTES + 1 );
					if ( false === $line ) {
						if ( ! feof( $stream ) ) return self::error( 'read', 'Die Archivsektion konnte nicht vollständig gelesen werden.' );
						break;
					}
					if ( ! str_ends_with( $line, "\n" ) || strlen( $line ) > self::MAX_PAGE_BYTES ) return self::error( 'record_size', 'Ein Datensatz ist unvollständig oder größer als 8 MiB.' );
					if ( $count > 0 && strlen( $buffer ) + strlen( $line ) > self::MAX_PAGE_BYTES ) break;
					$row = json_decode( $line, true );
					if ( ! is_array( $row ) || ! isset( $row['key'] ) || ( ! is_string( $row['key'] ) && ! is_int( $row['key'] ) ) || ! array_key_exists( 'value', $row ) ) return self::error( 'record', 'Ein Datensatz der Archivsektion hat keinen gültigen Schlüssel oder Wert.' );
					$buffer .= $line; ++$count;
				}
				if ( 0 === $count ) return array( 'offset' => $offset, 'done' => true, 'part' => null );
				$part = $this->publish( $work, $archive_sha256, $section, $index, $buffer, $count );
				if ( is_wp_error( $part ) ) return $part;
				return array( 'offset' => $offset + strlen( $buffer ), 'done' => false, 'part' => $part );
			} finally { fclose( $stream ); }
		} finally { $zip->close(); }
	}

	/** Verifies all provisional pages against the inspected ZIP and section. */
	public function verify_parts( string $job_uuid, string $archive_path, string $archive_sha256, string $section, array $parts ) {
		if ( ! in_array( $section, self::SECTIONS, true ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $archive_sha256 ) || ! array_is_list( $parts ) || is_link( $archive_path ) || ! is_file( $archive_path ) ) return self::error( 'input', 'Archiv oder vorbereitete Archivportionen sind ungültig.' );
		$before = hash_file( 'sha256', $archive_path );
		if ( ! is_string( $before ) || ! hash_equals( $archive_sha256, $before ) ) return self::error( 'archive_changed', 'Das Archiv stimmt nicht mehr mit der geprüften SHA-256-Prüfsumme überein.' );
		$work = ( new Archive_Part_Store() )->work_directory( $job_uuid );
		if ( is_wp_error( $work ) ) return $work;
		$zip = new ZipArchive();
		if ( true !== $zip->open( $archive_path, ZipArchive::CHECKCONS ) ) return self::error( 'open', 'Das geprüfte Archiv kann nicht geöffnet werden.' );
		try {
			$stat = $zip->statName( 'manifest.json' );
			if ( ! is_array( $stat ) || (int) $stat['size'] < 2 || (int) $stat['size'] > 1048576 ) return self::error( 'manifest', 'Das Manifest fehlt oder ist größer als 1 MiB.' );
			$manifest = json_decode( (string) $zip->getFromName( 'manifest.json' ), true );
			$descriptor = is_array( $manifest ) ? ( $manifest['records'][ $section ] ?? null ) : null;
			if ( 2 !== ( $manifest['manifest_version'] ?? null ) || ! is_array( $descriptor ) || 'records/' . $section . '.ndjson' !== ( $descriptor['path'] ?? null ) || ! is_int( $descriptor['count'] ?? null ) || $descriptor['count'] < 0 || ! is_string( $descriptor['sha256'] ?? null ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $descriptor['sha256'] ) ) return self::error( 'descriptor', 'Die Beschreibung der Archivsektion im Manifest ist ungültig.' );
		} finally { $zip->close(); }
		$context = hash_init( 'sha256' ); $count = 0;
		foreach ( $parts as $index => $part ) {
			if ( ! is_array( $part ) || ( $part['index'] ?? null ) !== $index ) return self::error( 'part_descriptor', 'Die Reihenfolge der vorbereiteten Archivportionen ist ungültig.' );
			$rows = $this->read_part( $job_uuid, $archive_sha256, $section, $part );
			if ( is_wp_error( $rows ) ) return $rows;
			$path = $this->path( $work, $archive_sha256, $section, $index );
			$raw = is_link( $path ) ? false : file_get_contents( $path, false, null, 0, self::MAX_PAGE_BYTES + 1 );
			if ( ! is_string( $raw ) || strlen( $raw ) > self::MAX_PAGE_BYTES || ! hash_equals( $part['sha256'], hash( 'sha256', $raw ) ) ) return self::error( 'part_checksum', 'Eine vorbereitete Archivportion wurde während der Prüfung geändert.' );
			hash_update( $context, $raw ); $count += count( $rows );
		}
		if ( $count !== $descriptor['count'] || ! hash_equals( $descriptor['sha256'], hash_final( $context ) ) ) return self::error( 'checksum', 'Die vorbereiteten Portionen stimmen in Anzahl oder SHA-256 nicht mit der Archivsektion überein. Sie wurden nicht freigegeben.' );
		$after = hash_file( 'sha256', $archive_path );
		if ( ! is_string( $after ) || ! hash_equals( $archive_sha256, $after ) ) return self::error( 'archive_changed', 'Das Archiv wurde während der Prüfung geändert. Die Portionen wurden nicht freigegeben.' );
		return true;
	}

	/**
	 * The archive must already have been fully inspected and the supplied digest
	 * saved with that inspection. Returned descriptors must be kept in trusted
	 * job state. No data are restored by this operation.
	 * @return array{archive_sha256:string,section:string,parts:array}|WP_Error
	 */
	public function stage( string $job_uuid, string $archive_path, string $archive_sha256, string $section ) {
		if ( ! in_array( $section, self::SECTIONS, true ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $archive_sha256 ) || is_link( $archive_path ) || ! is_file( $archive_path ) ) return self::error( 'input', 'Archiv, Prüfsumme oder Datensektion für die Vorbereitung ist ungültig.' );
		$before = hash_file( 'sha256', $archive_path );
		if ( ! is_string( $before ) || ! hash_equals( $archive_sha256, $before ) ) return self::error( 'archive_changed', 'Das Archiv stimmt nicht mehr mit der geprüften SHA-256-Prüfsumme überein.' );
		$work = ( new Archive_Part_Store() )->work_directory( $job_uuid );
		if ( is_wp_error( $work ) ) return $work;
		$zip = new ZipArchive();
		if ( true !== $zip->open( $archive_path, ZipArchive::CHECKCONS ) ) return self::error( 'open', 'Das geprüfte Archiv kann nicht geöffnet werden.' );
		try {
			$stat = $zip->statName( 'manifest.json' );
			if ( ! is_array( $stat ) || (int) $stat['size'] < 2 || (int) $stat['size'] > 1048576 ) return self::error( 'manifest', 'Das Manifest fehlt oder ist größer als 1 MiB.' );
			$manifest = json_decode( (string) $zip->getFromName( 'manifest.json' ), true );
			$descriptor = is_array( $manifest ) ? ( $manifest['records'][ $section ] ?? null ) : null;
			$path = 'records/' . $section . '.ndjson';
			if ( 2 !== ( $manifest['manifest_version'] ?? null ) || ! is_array( $descriptor ) || $path !== ( $descriptor['path'] ?? null ) || ! is_int( $descriptor['count'] ?? null ) || $descriptor['count'] < 0 || ! is_string( $descriptor['sha256'] ?? null ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $descriptor['sha256'] ) ) return self::error( 'descriptor', 'Das Manifest enthält keine gültige Beschreibung der angeforderten Sektion im Format 2.' );
			$stream = $zip->getStream( $path );
			if ( false === $stream ) return self::error( 'section_open', 'Die angeforderte Archivsektion kann nicht geöffnet werden.' );
			$hash = hash_init( 'sha256' ); $parts = array(); $buffer = ''; $page_count = 0; $count = 0;
			try {
				while ( ! feof( $stream ) ) {
					$line = fgets( $stream, self::MAX_PAGE_BYTES + 1 );
					if ( false === $line ) {
						if ( ! feof( $stream ) ) return self::error( 'read', 'Die Archivsektion konnte nicht vollständig gelesen werden.' );
						break;
					}
					if ( ! str_ends_with( $line, "\n" ) || strlen( $line ) > self::MAX_PAGE_BYTES ) return self::error( 'record_size', 'Ein Datensatz ist unvollständig oder größer als 8 MiB. Die Vorbereitung wurde gestoppt.' );
					hash_update( $hash, $line );
					$row = json_decode( $line, true );
					if ( ! is_array( $row ) || ! isset( $row['key'] ) || ( ! is_string( $row['key'] ) && ! is_int( $row['key'] ) ) || ! array_key_exists( 'value', $row ) ) return self::error( 'record', 'Ein Datensatz der Archivsektion hat keinen gültigen Schlüssel oder Wert.' );
					if ( $page_count > 0 && ( $page_count === 25 || strlen( $buffer ) + strlen( $line ) > self::MAX_PAGE_BYTES ) ) {
						$part = $this->publish( $work, $archive_sha256, $section, count( $parts ), $buffer, $page_count );
						if ( is_wp_error( $part ) ) return $part;
						$parts[] = $part; $buffer = ''; $page_count = 0;
					}
					$buffer .= $line; ++$page_count; ++$count;
				}
				if ( $page_count > 0 ) {
					$part = $this->publish( $work, $archive_sha256, $section, count( $parts ), $buffer, $page_count );
					if ( is_wp_error( $part ) ) return $part;
					$parts[] = $part;
				}
			} finally { fclose( $stream ); }
			if ( $count !== $descriptor['count'] || ! hash_equals( $descriptor['sha256'], hash_final( $hash ) ) ) return self::error( 'checksum', 'Anzahl oder SHA-256-Prüfsumme der Archivsektion stimmt nicht mit dem Manifest überein. Die vorbereiteten Portionen wurden nicht freigegeben.' );
			$after = hash_file( 'sha256', $archive_path );
			if ( ! is_string( $after ) || ! hash_equals( $archive_sha256, $after ) ) return self::error( 'archive_changed', 'Das Archiv wurde während der Vorbereitung geändert. Die Portionen wurden nicht freigegeben.' );
			return array( 'archive_sha256' => $archive_sha256, 'section' => $section, 'parts' => $parts );
		} finally { $zip->close(); }
	}

	/** @return array<int,array>|WP_Error */
	public function read_part( string $job_uuid, string $archive_sha256, string $section, array $part ) {
		$index = $part['index'] ?? null; $count = $part['count'] ?? null; $digest = $part['sha256'] ?? null;
		if ( ! in_array( $section, self::SECTIONS, true ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $archive_sha256 ) || ! is_int( $index ) || $index < 0 || ! is_int( $count ) || $count < 1 || $count > 25 || ! is_string( $digest ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $digest ) ) return self::error( 'part_descriptor', 'Die Beschreibung einer vorbereiteten Archivportion ist ungültig.' );
		$work = ( new Archive_Part_Store() )->work_directory( $job_uuid );
		if ( is_wp_error( $work ) ) return $work;
		$path = $this->path( $work, $archive_sha256, $section, $index );
		if ( is_link( $path ) || ! is_file( $path ) || filesize( $path ) > self::MAX_PAGE_BYTES ) return self::error( 'part_missing', 'Die vorbereitete Archivportion fehlt, ist zu groß oder ist ein symbolischer Link.' );
		$raw = file_get_contents( $path, false, null, 0, self::MAX_PAGE_BYTES + 1 );
		if ( ! is_string( $raw ) || strlen( $raw ) > self::MAX_PAGE_BYTES || ! hash_equals( $digest, hash( 'sha256', $raw ) ) ) return self::error( 'part_checksum', 'Die vorbereitete Archivportion stimmt nicht mit ihrer SHA-256-Prüfsumme überein oder ist zu groß.' );
		$lines = explode( "\n", $raw );
		if ( '' !== array_pop( $lines ) || count( $lines ) !== $count ) return self::error( 'part_invalid', 'Die vorbereitete Archivportion ist unvollständig oder besitzt eine falsche Datensatzanzahl.' );
		$rows = array();
		foreach ( $lines as $line ) {
			$row = json_decode( $line, true );
			if ( ! is_array( $row ) || ! isset( $row['key'] ) || ( ! is_string( $row['key'] ) && ! is_int( $row['key'] ) ) || ! array_key_exists( 'value', $row ) ) return self::error( 'part_invalid', 'Eine vorbereitete Archivportion enthält einen ungültigen Datensatz.' );
			$rows[] = $row;
		}
		return $rows;
	}

	private function publish( string $work, string $archive_sha256, string $section, int $index, string $buffer, int $count ) {
		$path = $this->path( $work, $archive_sha256, $section, $index );
		if ( is_link( $path ) ) return self::error( 'path', 'Eine vorbereitete Archivportion ist ein symbolischer Link.' );
		$expected = hash( 'sha256', $buffer );
		if ( ! is_file( $path ) ) {
			$partial = $path . '.' . bin2hex( random_bytes( 8 ) ) . '.partial';
			try {
				if ( strlen( $buffer ) !== file_put_contents( $partial, $buffer, LOCK_EX ) ) return self::error( 'write', 'Die Archivportion konnte nicht vollständig im geschützten Speicher angelegt werden.' );
				if ( ! link( $partial, $path ) && ! is_file( $path ) ) return self::error( 'publish', 'Die Archivportion konnte nicht atomar freigegeben werden.' );
			} finally { if ( is_file( $partial ) ) unlink( $partial ); }
		}
		$actual = is_link( $path ) ? false : hash_file( 'sha256', $path );
		if ( ! is_string( $actual ) || ! hash_equals( $expected, $actual ) ) return self::error( 'part_conflict', 'Eine vorhandene Archivportion enthält andere Daten. Erstellen Sie einen neuen Plan.' );
		return array( 'index' => $index, 'count' => $count, 'sha256' => $expected );
	}

	private function path( string $work, string $sha256, string $section, int $index ): string { return $work . DIRECTORY_SEPARATOR . 'legacy-' . $sha256 . '-' . $section . '-' . $index . '.ndjson'; }
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_legacy_stage_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
