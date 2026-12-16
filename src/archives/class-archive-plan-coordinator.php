<?php
/** Coordinates checked, read-only archive planning one index entry at a time. */
namespace FeuerEinsatz\Archives;

use WP_Error;
use ZipArchive;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Archive_Plan_Coordinator {
	/** @return array{archive_sha256:string,index_sha256:string,offset:int}|WP_Error */
	public function prepare( string $job_uuid, string $archive_path ) {
		if ( is_link( $archive_path ) || ! is_file( $archive_path ) ) return self::error( 'archive_unavailable', 'Das Archiv fehlt oder ist ein symbolischer Link. Die Wiederherstellungsplanung wurde nicht gestartet.' );
		$before = hash_file( 'sha256', $archive_path );
		if ( ! is_string( $before ) ) return self::error( 'archive_hash', 'Die SHA-256-Prüfsumme des Archivs konnte nicht berechnet werden. Prüfen Sie den Dateispeicher.' );
		$inspection = Archive_Inspector::inspect( $archive_path );
		if ( is_wp_error( $inspection ) ) return $inspection;
		if ( ! in_array( $inspection['format_version'] ?? null, array( 3, 4 ), true ) ) return self::error( 'format_unsupported', 'Die automatische Planung unterstützt dieses Archivformat noch nicht. Es wurde keine Wiederherstellung begonnen.' );
		$after = hash_file( 'sha256', $archive_path );
		if ( ! is_string( $after ) || ! hash_equals( $before, $after ) ) return self::error( 'archive_changed', 'Das Archiv wurde während der Prüfung geändert. Erstellen Sie den Plan erneut.' );
		$index = ( new Portable_Index_Stage() )->stage( $job_uuid, $archive_path, $before );
		if ( is_wp_error( $index ) ) return $index;
		return array( 'archive_sha256' => $before, 'index_sha256' => $index['sha256'], 'format_version' => $inspection['format_version'], 'offset' => 0 );
	}

	/**
	 * The checkpoint must originate from prepare() and be saved by the job owner.
	 * A caller may advance it only after this method has stored the plan page.
	 * @return array{archive_sha256:string,index_sha256:string,offset:int,done:bool}|WP_Error
	 */
	public function next( string $job_uuid, string $archive_path, array $checkpoint, bool $verify_only = false ) {
		$archive_hash = $checkpoint['archive_sha256'] ?? null;
		$index_hash = $checkpoint['index_sha256'] ?? null;
		$offset = $checkpoint['offset'] ?? null;
		$version = $checkpoint['format_version'] ?? 3;
		if ( ! is_string( $archive_hash ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $archive_hash ) || ! is_string( $index_hash ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $index_hash ) || ! in_array( $version, array( 3, 4 ), true ) || ! is_int( $offset ) || $offset < 0 ) return self::error( 'checkpoint_invalid', 'Der gespeicherte Wiederherstellungsplan enthält einen ungültigen Prüfwert oder Fortschritt. Der Lauf wurde gestoppt.' );
		$index = ( new Portable_Index_Stage() )->stage( $job_uuid, $archive_path, $archive_hash );
		if ( is_wp_error( $index ) ) return $index;
		if ( ! hash_equals( $index_hash, $index['sha256'] ) ) return self::error( 'index_changed', 'Der vorbereitete Archivindex stimmt nicht mit dem gespeicherten Prüfwert überein. Erstellen Sie einen neuen Plan.' );
		$stream = fopen( $index['path'], 'rb' );
		if ( false === $stream ) return self::error( 'index_unavailable', 'Der vorbereitete Archivindex kann nicht gelesen werden. Prüfen Sie den Dateispeicher.' );
		$zip = new ZipArchive();
		if ( true !== $zip->open( $archive_path, ZipArchive::CHECKCONS ) ) { fclose( $stream ); return self::error( 'archive_unavailable', 'Das geprüfte Archiv kann nicht geöffnet werden. Prüfen Sie den Dateispeicher.' ); }
		try { $page = ( new Archive_Plan_Page() )->plan( $zip, $stream, $offset ); }
		finally { $zip->close(); fclose( $stream ); }
		if ( is_wp_error( $page ) ) return $page;
		$after = hash_file( 'sha256', $archive_path );
		$index_after = is_link( $index['path'] ) ? false : hash_file( 'sha256', $index['path'] );
		if ( ! is_string( $after ) || ! hash_equals( $archive_hash, $after ) || ! is_string( $index_after ) || ! hash_equals( $index_hash, $index_after ) ) return self::error( 'archive_changed', 'Das Archiv oder sein Index wurde während der Planung geändert. Die Portion wurde nicht gespeichert.' );
		if ( ! $page['done'] ) {
			$identities = ( new Archive_Plan_Identities() )->record( $job_uuid, $archive_hash, $offset, $page );
			if ( is_wp_error( $identities ) ) return $identities;
			$saved = ( new Archive_Plan_Store() )->save( $job_uuid, $archive_hash, $offset, $page, $verify_only );
			if ( is_wp_error( $saved ) ) return $saved;
		}
		return array( 'archive_sha256' => $archive_hash, 'index_sha256' => $index_hash, 'format_version' => $version, 'offset' => $page['offset'], 'done' => $page['done'] );
	}

	/** @return array{offset:int,done:bool}|WP_Error */
	public function check_references( string $job_uuid, string $archive_path, array $checkpoint, int $offset ) {
		$archive_hash = $checkpoint['archive_sha256'] ?? null;
		$index_hash = $checkpoint['index_sha256'] ?? null;
		$version = $checkpoint['format_version'] ?? 3;
		if ( ! is_string( $archive_hash ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $archive_hash ) || ! is_string( $index_hash ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $index_hash ) || ! in_array( $version, array( 3, 4 ), true ) || $offset < 0 ) return self::error( 'checkpoint_invalid', 'Der gespeicherte Prüfstand der Archivzuordnungen ist ungültig.' );
		$index = ( new Portable_Index_Stage() )->stage( $job_uuid, $archive_path, $archive_hash );
		if ( is_wp_error( $index ) ) return $index;
		if ( ! hash_equals( $index_hash, $index['sha256'] ) ) return self::error( 'index_changed', 'Der vorbereitete Archivindex stimmt nicht mit dem gespeicherten Prüfwert überein.' );
		$stream = fopen( $index['path'], 'rb' );
		if ( false === $stream ) return self::error( 'index_unavailable', 'Der vorbereitete Archivindex kann nicht gelesen werden.' );
		$zip = new ZipArchive();
		if ( true !== $zip->open( $archive_path, ZipArchive::CHECKCONS ) ) { fclose( $stream ); return self::error( 'archive_unavailable', 'Das geprüfte Archiv kann nicht geöffnet werden.' ); }
		try {
			$page = ( new Portable_Index_Page() )->read( $stream, $offset, 1 );
			if ( is_wp_error( $page ) ) return $page;
			if ( ! $page['done'] ) {
				$checked = ( new Archive_Reference_Page() )->check( $zip, $page['descriptors'][0], $job_uuid, $archive_hash, 4 === $version );
				if ( is_wp_error( $checked ) ) return $checked;
			}
		} finally { $zip->close(); fclose( $stream ); }
		$after = hash_file( 'sha256', $archive_path );
		$index_after = is_link( $index['path'] ) ? false : hash_file( 'sha256', $index['path'] );
		if ( ! is_string( $after ) || ! hash_equals( $archive_hash, $after ) || ! is_string( $index_after ) || ! hash_equals( $index_hash, $index_after ) ) return self::error( 'archive_changed', 'Das Archiv oder sein Index wurde während der Prüfung der Zuordnungen geändert. Die Prüfung wurde gestoppt.' );
		return array( 'offset' => $page['offset'], 'done' => $page['done'] );
	}

	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_archive_plan_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
