<?php
/** Places verified archive photos in the plugin's private and public stores. */
namespace FeuerEinsatz\Archives;

use FeuerEinsatz\Infrastructure\Schema;
use FeuerEinsatz\Media\Path_Policy;
use FeuerEinsatz\Reports\Report_Type;
use WP_Error;
use ZipArchive;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Archive_Media_Files {
	/** Caller must own an authorized restore job and verify the archive. @return array|WP_Error */
	public function restore_for_job( ZipArchive $zip, string $job_uuid, array $record, int $report_id ) {
		global $wpdb;
		$uuid = $record['uuid'] ?? null; $data = $record['data'] ?? null;
		if ( $report_id < 1 || ! is_string( $uuid ) || 1 !== preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D', $uuid ) || ! is_array( $data ) || ! is_string( $data['report_uuid'] ?? null ) || 1 !== preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/iD', $data['report_uuid'] ) ) return self::error( 'input', 'Die archivierte Foto- oder Einsatzidentität ist ungültig. Es wurden keine Dateien übernommen.' );
		$table = Schema::table_names()['reports'];
		$target = $wpdb->get_row( $wpdb->prepare( "SELECT r.post_id, r.origin, p.post_type, p.post_status FROM {$table} r INNER JOIN {$wpdb->posts} p ON p.ID = r.post_id WHERE r.post_id = %d AND r.uuid = %s", $report_id, $data['report_uuid'] ), ARRAY_A );
		if ( '' !== $wpdb->last_error ) return self::error( 'report_read', 'Der Zielbericht für das Foto konnte nicht geprüft werden. Prüfen Sie Datenbankverbindung und Serverprotokoll.' );
		if ( ! is_array( $target ) || 'archive-stage' !== $target['origin'] || Report_Type::NAME !== $target['post_type'] || 'draft' !== $target['post_status'] ) return self::error( 'report_mismatch', 'Das Foto gehört nicht zu diesem vorbereiteten Archiv-Entwurf. Es wurden keine Dateien übernommen.' );
		$staged = ( new Archive_Media_Stage() )->stage( $zip, $job_uuid, $record ); if ( is_wp_error( $staged ) ) return $staged;
		$extension = strtolower( pathinfo( $data['original_file'], PATHINFO_EXTENSION ) );
		$mime = array( 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp' );
		$original_info = @getimagesize( $staged['original'] ); $public_info = @getimagesize( $staged['public'] );
		if ( ! isset( $mime[$extension] ) || ! is_array( $original_info ) || ( $original_info['mime'] ?? null ) !== $mime[$extension] || ! is_array( $public_info ) || ( $public_info['mime'] ?? null ) !== 'image/jpeg' || (int) ( $original_info[0] ?? 0 ) < 1 || (int) ( $original_info[1] ?? 0 ) < 1 || (int) ( $public_info[0] ?? 0 ) < 1 || (int) ( $public_info[1] ?? 0 ) < 1 ) return self::error( 'image_invalid', 'Das archivierte Original oder die öffentliche Kopie ist kein lesbares Bild im erwarteten Format. Es wurden keine Dateien übernommen.' );
		$safe_public = ( new Archive_Public_Jpeg_Check() )->check( $staged['public'] ); if ( is_wp_error( $safe_public ) ) return $safe_public;
		$private_root = Path_Policy::private_root(); if ( is_wp_error( $private_root ) ) return $private_root;
		$public_root = Path_Policy::public_root(); if ( is_wp_error( $public_root ) ) return $public_root;
		$uploads = wp_upload_dir( null, false ); $base = empty( $uploads['basedir'] ) ? false : realpath( $uploads['basedir'] );
		if ( false === $base || is_link( $public_root ) || ( ! is_dir( $public_root ) && ! mkdir( $public_root, 0755 ) ) ) return self::error( 'public_root', 'Der öffentliche Fotoordner ist nicht verfügbar oder ein symbolischer Link.' );
		$public_real = realpath( $public_root );
		if ( false === $public_real || ! $this->within( $public_real, $base ) ) return self::error( 'public_root', 'Der öffentliche Fotoordner liegt außerhalb des WordPress-Uploadverzeichnisses.' );
		$private_dir = $this->directory( $private_root, array( 'photos', (string) $report_id ) ); if ( is_wp_error( $private_dir ) ) return $private_dir;
		$public_dir = $this->directory( $public_real, array( 'public', 'photos', (string) $report_id ) ); if ( is_wp_error( $public_dir ) ) return $public_dir;
		$private_relative = 'photos/' . $report_id . '/' . $uuid . '.' . $extension; $public_relative = 'public/photos/' . $report_id . '/' . $uuid . '.jpg';
		$copy = new Archive_Media_File_Copy();
		$private = $copy->copy( $staged['original'], $private_dir . DIRECTORY_SEPARATOR . $uuid . '.' . $extension, $data['original_size'], $data['original_sha256'], true );
		if ( is_wp_error( $private ) ) return $private;
		$public = $copy->copy( $staged['public'], $public_dir . DIRECTORY_SEPARATOR . $uuid . '.jpg', $data['public_size'], $data['public_sha256'] );
		if ( is_wp_error( $public ) ) { $public->add( 'feuer_einsatz_media_files_partial', __( 'Das private Original kann bereits gespeichert sein. Es wurde nicht entfernt; prüfen Sie den Aufgabenstatus vor einem erneuten Versuch.', 'feuer-einsatz' ) ); return $public; }
		return array( 'original_path' => $private_relative, 'public_path' => $public_relative );
	}
	private function directory( string $root, array $parts ) {
		$base = realpath( $root ); if ( false === $base || is_link( $root ) ) return self::error( 'directory_unsafe', 'Ein Foto-Speicherordner ist nicht verfügbar oder ein symbolischer Link.' );
		$dir = $base;
		foreach ( $parts as $part ) {
			$dir .= DIRECTORY_SEPARATOR . $part;
			if ( is_link( $dir ) || ( ! is_dir( $dir ) && ! mkdir( $dir, 0755 ) ) ) return self::error( 'directory_failed', 'Ein Foto-Speicherordner ist ein symbolischer Link oder konnte nicht angelegt werden.' );
			$real = realpath( $dir ); if ( false === $real || ! $this->within( $real, $base ) ) return self::error( 'directory_unsafe', 'Ein Foto-Speicherordner liegt außerhalb des vorgesehenen Speicherorts.' );
			$dir = $real;
		}
		return $dir;
	}
	private function within( string $path, string $root ): bool {
		$path = wp_normalize_path( $path ); $root = rtrim( wp_normalize_path( $root ), '/' );
		if ( '\\' === DIRECTORY_SEPARATOR ) { $path = strtolower( $path ); $root = strtolower( $root ); }
		return str_starts_with( $path, $root . '/' );
	}
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_media_files_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
