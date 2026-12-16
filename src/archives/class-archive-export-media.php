<?php
/**
 * Copies one ready media pair into the private export workspace.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Archives;

use FeuerEinsatz\Infrastructure\Schema;
use FeuerEinsatz\Media\Path_Policy;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Archive_Export_Media {
	/** @return array<string, mixed>|WP_Error|null Null when no more media rows exist. */
	public function next( string $job_uuid, int $after_id ) {
		global $wpdb;
		$work = ( new Archive_Part_Store() )->work_directory( $job_uuid );
		if ( is_wp_error( $work ) ) {
			return $work;
		}
		$table = Schema::table_names()['media'];
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, uuid, status, original_path, public_path, original_sha256, public_sha256, original_size, public_size FROM {$table} WHERE id > %d ORDER BY id ASC LIMIT 1", max( 0, $after_id ) ), ARRAY_A );
		if ( '' !== $wpdb->last_error ) {
			return self::error( 'row_read_failed', 'Der nächste Medienbestandteil konnte nicht aus der Plugin-Datenbank gelesen werden. Prüfen Sie Datenbank und Serverprotokoll.' );
		}
		if ( ! is_array( $row ) ) {
			return null;
		}
		$uuid = $row['uuid'] ?? null;
		if ( ! is_string( $uuid ) || 1 !== preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/iD', $uuid ) || 'ready' !== $row['status'] ) {
			return self::error( 'media_invalid', 'Ein Medienobjekt ist nicht bereit oder besitzt keine gültige UUID. Der Export wurde vor der ZIP-Erstellung gestoppt.' );
		}
		$extension = strtolower( pathinfo( (string) $row['original_path'], PATHINFO_EXTENSION ) );
		if ( ! in_array( $extension, array( 'jpg', 'jpeg', 'png', 'webp' ), true ) ) {
			return self::error( 'media_extension_invalid', 'Ein Originalfoto besitzt kein unterstütztes JPEG-, PNG- oder WebP-Format. Prüfen Sie den gespeicherten Medienpfad.' );
		}
		$private_root = Path_Policy::private_root();
		$public_root = Path_Policy::public_root();
		if ( is_wp_error( $private_root ) ) {
			return $private_root;
		}
		if ( is_wp_error( $public_root ) ) {
			return $public_root;
		}
		$original = Path_Policy::resolve_existing( $private_root, (string) $row['original_path'] );
		$public = Path_Policy::resolve_existing( $public_root, (string) $row['public_path'] );
		if ( is_wp_error( $original ) || is_wp_error( $public ) ) {
			return self::error( 'media_file_missing', 'Ein gespeichertes Originalfoto oder seine öffentliche Kopie fehlt beziehungsweise liegt außerhalb des erlaubten Speichers. Prüfen Sie die Medienpfade vor dem Export.' );
		}
		$directory = $work . DIRECTORY_SEPARATOR . 'media' . DIRECTORY_SEPARATOR . $uuid;
		if ( ! is_dir( $directory ) && ! wp_mkdir_p( $directory ) ) {
			return self::error( 'media_directory_failed', 'Der private Medienordner des Archivexports konnte nicht angelegt werden. Prüfen Sie Dateirechte und freien Speicherplatz.' );
		}
		$canonical = realpath( $directory );
		$canonical_work = rtrim( wp_normalize_path( $work ), '/' );
		$canonical_directory = false === $canonical ? '' : wp_normalize_path( $canonical );
		if ( '\\' === DIRECTORY_SEPARATOR ) {
			$canonical_work = strtolower( $canonical_work );
			$canonical_directory = strtolower( $canonical_directory );
		}
		if ( false === $canonical || ! str_starts_with( $canonical_directory, $canonical_work . '/' ) || is_link( $directory ) || is_link( dirname( $directory ) ) ) {
			return self::error( 'media_directory_unsafe', 'Der Medienordner des Archivexports ist ein symbolischer Link oder liegt außerhalb des privaten Arbeitsverzeichnisses.' );
		}
		$original_name = 'original.' . $extension;
		$items = array(
			array( 'source' => $original, 'destination' => $directory . DIRECTORY_SEPARATOR . $original_name, 'path' => 'media/' . $uuid . '/' . $original_name, 'sha256' => $row['original_sha256'], 'size' => (int) $row['original_size'] ),
			array( 'source' => $public, 'destination' => $directory . DIRECTORY_SEPARATOR . 'public.jpg', 'path' => 'media/' . $uuid . '/public.jpg', 'sha256' => $row['public_sha256'], 'size' => (int) $row['public_size'] ),
		);
		$files = array();
		foreach ( $items as $item ) {
			$copied = $this->copy_checked( $item );
			if ( is_wp_error( $copied ) ) {
				return $copied;
			}
			$files[] = array( 'kind' => 'media', 'path' => $item['path'], 'source' => $item['destination'] );
		}
		return array( 'last_source_id' => (int) $row['id'], 'files' => $files );
	}

	/** @return true|WP_Error */
	private function copy_checked( array $item ) {
		if ( ! is_string( $item['sha256'] ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $item['sha256'] ) || $item['size'] < 1 ) {
			return self::error( 'media_metadata_invalid', 'Größe oder SHA-256-Prüfsumme eines Medienobjekts ist ungültig. Der Export wurde gestoppt.' );
		}
		$destination = $item['destination'];
		if ( is_link( $destination ) ) {
			return self::error( 'media_destination_unsafe', 'Ein vorbereitetes Medienziel ist ein symbolischer Link und darf nicht wiederverwendet werden.' );
		}
		if ( is_file( $destination ) ) {
			$hash = hash_file( 'sha256', $destination );
			$size = filesize( $destination );
			return $hash === $item['sha256'] && $size === $item['size'] ? true : self::error( 'media_retry_mismatch', 'Eine bereits vorbereitete Mediendatei stimmt nicht mehr mit ihrer gespeicherten Größe oder SHA-256-Prüfsumme überein. Die Aufgabe wurde gestoppt.' );
		}
		$input = fopen( $item['source'], 'rb' );
		$partial = $destination . '.' . bin2hex( random_bytes( 8 ) ) . '.partial';
		$output = fopen( $partial, 'xb' );
		if ( false === $input || false === $output ) {
			if ( is_resource( $input ) ) fclose( $input );
			if ( is_resource( $output ) ) fclose( $output );
			if ( is_file( $partial ) ) unlink( $partial );
			return self::error( 'media_open_failed', 'Ein Originalfoto oder das private Exportziel konnte nicht geöffnet werden. Prüfen Sie Dateirechte und freien Speicherplatz.' );
		}
		$hash = hash_init( 'sha256' );
		$bytes = 0;
		$failed = false;
		try {
			while ( ! feof( $input ) ) {
				$chunk = fread( $input, 65536 );
				if ( false === $chunk || ( '' === $chunk && ! feof( $input ) ) ) { $failed = true; break; }
				$offset = 0;
				$length = strlen( $chunk );
				while ( $offset < $length ) {
					$written = fwrite( $output, substr( $chunk, $offset ) );
					if ( false === $written || 0 === $written ) { $failed = true; break 2; }
					$offset += $written;
				}
				hash_update( $hash, $chunk );
				$bytes += $length;
			}
			if ( ! fflush( $output ) ) $failed = true;
		} finally {
			fclose( $input );
			fclose( $output );
		}
		if ( $failed || $bytes !== $item['size'] || ! hash_equals( $item['sha256'], hash_final( $hash ) ) ) {
			unlink( $partial );
			return self::error( 'media_integrity_failed', 'Ein Medienobjekt konnte nicht vollständig kopiert werden oder stimmt nicht mit seiner gespeicherten Größe und SHA-256-Prüfsumme überein. Prüfen Sie den Dateispeicher.' );
		}
		if ( ! link( $partial, $destination ) && ! is_file( $destination ) ) {
			unlink( $partial );
			return self::error( 'media_publish_failed', 'Eine geprüfte Mediendatei konnte nicht atomar in den privaten Export übernommen werden. Prüfen Sie Dateirechte und Festplattentyp.' );
		}
		unlink( $partial );
		$published_hash = hash_file( 'sha256', $destination );
		$published_size = filesize( $destination );
		return $published_hash === $item['sha256'] && $published_size === $item['size'] ? true : self::error( 'media_publish_mismatch', 'Die freigegebene Mediendatei stimmt nach einem parallelen Exportzugriff nicht mit der gespeicherten Prüfsumme überein. Die Aufgabe wurde gestoppt.' );
	}

	private static function error( string $code, string $message ): WP_Error {
		return new WP_Error( 'feuer_einsatz_archive_export_media_' . $code, __( $message, 'feuer-einsatz' ) );
	}
}
