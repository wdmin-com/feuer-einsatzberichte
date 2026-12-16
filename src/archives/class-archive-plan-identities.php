<?php
/** Durable, retry-safe identity reservations across archive plan pages. */
namespace FeuerEinsatz\Archives;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Archive_Plan_Identities {
	/** @return bool|WP_Error */
	public function contains_report_attachment( string $job_uuid, string $archive_sha256, string $report_uuid, string $attachment_id ) {
		if ( 1 !== preg_match( '/^[a-f0-9]{64}$/D', $archive_sha256 ) || 1 !== preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/iD', $report_uuid ) || 1 !== preg_match( '/^[1-9][0-9]{0,19}$/D', $attachment_id ) ) return self::error( 'attachment_invalid', 'Eine archivierte Anhangs-ID oder Einsatz-UUID ist ungültig.' );
		return $this->contains_key( $job_uuid, $archive_sha256, 'media_records', 'attachment-report-' . hash( 'sha256', strtolower( $report_uuid ) . ':' . $attachment_id ) );
	}
	/** @return bool|WP_Error */
	public function contains_number_match( string $job_uuid, string $archive_sha256, string $uuid, string $number, string $created, string $source_post_id ) {
		if ( 1 !== preg_match( '/^[a-f0-9]{64}$/D', $archive_sha256 ) || 1 !== preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/iD', $uuid ) || 1 !== preg_match( '/^[1-9][0-9]{0,19}$/D', $number ) || 1 !== preg_match( '/^[1-9][0-9]{0,19}$/D', $source_post_id ) || 1 !== preg_match( '/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$/D', $created ) ) return self::error( 'number_invalid', 'Die archivierte Einsatznummer, Bericht-ID oder ihr Erstellungsdatum ist ungültig.' );
		return $this->contains_key( $job_uuid, $archive_sha256, 'number_reservations', 'match-' . hash( 'sha256', strtolower( $uuid ) . ':' . $number . ':' . $created . ':' . $source_post_id ) );
	}
	/** @return bool|WP_Error */
	public function contains( string $job_uuid, string $archive_sha256, string $kind, string $uuid ) {
		if ( 1 !== preg_match( '/^[a-f0-9]{64}$/D', $archive_sha256 ) || ! in_array( $kind, Archive_Part_Store::KINDS, true ) || 1 !== preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/iD', $uuid ) ) return self::error( 'reference_invalid', 'Eine Archivzuordnung enthält eine ungültige dauerhafte ID oder einen ungültigen Datentyp.' );
		return $this->contains_key( $job_uuid, $archive_sha256, $kind, strtolower( $uuid ) );
	}

	/** @return bool|WP_Error */
	public function contains_media_file( string $job_uuid, string $archive_sha256, string $media_path ) {
		if ( 1 !== preg_match( '/^[a-f0-9]{64}$/D', $archive_sha256 ) || 1 !== preg_match( '#^media/[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}/(?:original\.(?:jpg|jpeg|png|webp)|public\.jpg)$#D', $media_path ) ) return self::error( 'media_path_invalid', 'Ein archivierter Medienpfad ist ungültig oder wird von keinem Foto unterstützt. Die Archivprüfung wurde gestoppt.' );
		return $this->contains_key( $job_uuid, $archive_sha256, 'media_records', 'file-' . hash( 'sha256', $media_path ) );
	}

	/** @return string|WP_Error Parent UUID, or an empty string for a root. */
	public function category_parent( string $job_uuid, string $archive_sha256, string $uuid ) {
		$pattern = '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/iD';
		if ( 1 !== preg_match( '/^[a-f0-9]{64}$/D', $archive_sha256 ) || 1 !== preg_match( $pattern, $uuid ) ) return self::error( 'reference_invalid', 'Eine Kategoriezuordnung enthält eine ungültige dauerhafte ID.' );
		$work = ( new Archive_Part_Store() )->work_directory( $job_uuid );
		if ( is_wp_error( $work ) ) return $work;
		$directory = $work . DIRECTORY_SEPARATOR . 'identities' . DIRECTORY_SEPARATOR . 'categories';
		$path = $directory . DIRECTORY_SEPARATOR . 'parent-' . strtolower( $uuid );
		if ( is_link( $directory ) || is_link( dirname( $directory ) ) || is_link( $path ) || ! is_file( $path ) ) return self::error( 'category_parent_missing', 'Eine gespeicherte Kategoriezuordnung fehlt oder ist ein symbolischer Link. Erstellen Sie einen neuen Archivplan.' );
		$resolved = realpath( $path );
		$base = rtrim( wp_normalize_path( $work ), '/' );
		$canonical = false === $resolved ? '' : wp_normalize_path( $resolved );
		if ( '\\' === DIRECTORY_SEPARATOR ) { $base = strtolower( $base ); $canonical = strtolower( $canonical ); }
		if ( false === $resolved || ! str_starts_with( $canonical, $base . '/identities/categories/' ) ) return self::error( 'path_unsafe', 'Eine gespeicherte Kategoriezuordnung liegt außerhalb des privaten Arbeitsverzeichnisses.' );
		$value = file_get_contents( $resolved, false, null, 0, 160 );
		$prefix = $archive_sha256 . ':';
		if ( ! is_string( $value ) || ! str_starts_with( $value, $prefix ) || 1 !== preg_match( '/^[0-9]+:([a-f0-9-]*)$/D', substr( $value, strlen( $prefix ) ), $match ) || ( '' !== $match[1] && 1 !== preg_match( $pattern, $match[1] ) ) ) return self::error( 'category_parent_corrupt', 'Eine gespeicherte Kategoriezuordnung ist beschädigt oder gehört zu einem anderen Archiv. Erstellen Sie einen neuen Plan.' );
		return $match[1];
	}

	/** @return bool|WP_Error */
	private function contains_key( string $job_uuid, string $archive_sha256, string $kind, string $key ) {
		$work = ( new Archive_Part_Store() )->work_directory( $job_uuid );
		if ( is_wp_error( $work ) ) return $work;
		$directory = $work . DIRECTORY_SEPARATOR . 'identities' . DIRECTORY_SEPARATOR . $kind;
		$path = $directory . DIRECTORY_SEPARATOR . $key;
		if ( is_link( $directory ) || is_link( dirname( $directory ) ) || is_link( $path ) ) return self::error( 'path_unsafe', 'Eine gespeicherte ID-Prüfung oder ihr Ordner ist ein symbolischer Link. Die Archivprüfung wurde gestoppt.' );
		if ( ! is_file( $path ) ) return false;
		$resolved = realpath( $path );
		$base = rtrim( wp_normalize_path( $work ), '/' );
		$canonical = false === $resolved ? '' : wp_normalize_path( $resolved );
		if ( '\\' === DIRECTORY_SEPARATOR ) { $base = strtolower( $base ); $canonical = strtolower( $canonical ); }
		if ( false === $resolved || ! str_starts_with( $canonical, $base . '/identities/' . $kind . '/' ) ) return self::error( 'path_unsafe', 'Eine gespeicherte ID-Prüfung liegt außerhalb des privaten Arbeitsverzeichnisses.' );
		$value = file_get_contents( $resolved );
		if ( ! is_string( $value ) || 1 !== preg_match( '/^' . preg_quote( $archive_sha256, '/' ) . ':[0-9]+$/D', $value ) ) return self::error( 'identity_corrupt', 'Eine gespeicherte ID-Prüfung ist beschädigt oder gehört zu einem anderen Archiv. Erstellen Sie einen neuen Plan.' );
		return true;
	}

	/** @return true|WP_Error */
	public function record( string $job_uuid, string $archive_sha256, int $offset, array $page ) {
		$kind = $page['kind'] ?? null;
		$decisions = $page['decisions'] ?? null;
		if ( 1 !== preg_match( '/^[a-f0-9]{64}$/D', $archive_sha256 ) || $offset < 0 || ! is_string( $kind ) || ! is_array( $decisions ) || ( 'media' !== $kind && ! in_array( $kind, Archive_Part_Store::KINDS, true ) ) ) return self::error( 'page_invalid', 'Die Archivportion oder ihr Prüfwert ist ungültig. Die Prüfung dauerhafter IDs wurde gestoppt.' );
		if ( 'media' === $kind ) return true;
		$keys = array();
		foreach ( $decisions as $decision ) {
			$uuid = is_array( $decision ) ? ( $decision['uuid'] ?? null ) : null;
			if ( ! is_string( $uuid ) || 1 !== preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/iD', $uuid ) ) return self::error( 'identity_invalid', 'Eine Planentscheidung enthält keine gültige dauerhafte ID. Die Archivprüfung wurde gestoppt.' );
			$key = strtolower( $uuid );
			if ( isset( $keys[ $key ] ) ) return self::duplicate( $kind, $key );
			$keys[ $key ] = true;
			if ( 'number_reservations' === $kind ) {
				$number = $decision['number'] ?? null;
				$source = $decision['source'] ?? null; $created = is_array( $source ) ? ( $source['created_at'] ?? null ) : null; $post_id = is_array( $source ) ? ( $source['source_post_id'] ?? null ) : null;
				if ( ! is_string( $number ) || 1 !== preg_match( '/^[1-9][0-9]{0,19}$/D', $number ) || ! is_string( $created ) || 1 !== preg_match( '/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$/D', $created ) ) return self::error( 'number_invalid', 'Eine archivierte Einsatznummer oder ihr Erstellungsdatum ist ungültig. Die Archivprüfung wurde gestoppt.' );
				$number_key = 'number-' . hash( 'sha256', $number );
				if ( isset( $keys[ $number_key ] ) ) return self::duplicate( $kind, $number_key );
				$keys[ $number_key ] = true;
				if ( 'active' === ( $source['status'] ?? null ) ) {
					if ( ! is_string( $post_id ) || 1 !== preg_match( '/^[1-9][0-9]{0,19}$/D', $post_id ) ) return self::error( 'number_post_invalid', 'Eine aktive Einsatznummer enthält keine gültige ursprüngliche Bericht-ID.' );
					$keys[ 'match-' . hash( 'sha256', $key . ':' . $number . ':' . $created . ':' . $post_id ) ] = true;
				}
			}
			if ( 'categories' === $kind ) {
				$parent = $decision['source_parent_uuid'] ?? null;
				if ( ! is_string( $parent ) || ( '' !== $parent && 1 !== preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/iD', $parent ) ) ) return self::error( 'category_parent_invalid', 'Eine archivierte Kategorie enthält eine ungültige übergeordnete Kategorie-ID.' );
				$keys[ 'parent-' . $key ] = strtolower( $parent );
			}
			if ( 'assignments' === $kind ) {
				$source = $decision['source'] ?? null;
				$report = is_array( $source ) ? ( $source['report_uuid'] ?? null ) : null;
				$person = is_array( $source ) ? ( $source['person_uuid'] ?? null ) : null;
				$pattern = '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/iD';
				if ( ! is_string( $report ) || ! is_string( $person ) || 1 !== preg_match( $pattern, $report ) || 1 !== preg_match( $pattern, $person ) ) return self::error( 'assignment_invalid', 'Eine historische Teilnehmerzuordnung enthält keine gültige Einsatz- oder Teilnehmer-ID. Die Archivprüfung wurde gestoppt.' );
				$pair = 'pair-' . strtolower( $report ) . '-' . strtolower( $person );
				if ( isset( $keys[ $pair ] ) ) return self::duplicate( $kind, $pair );
				$keys[ $pair ] = true;
			}
			if ( 'media_records' === $kind ) {
				$source = $decision['source'] ?? null;
				$attachment = is_array( $source ) ? ( $source['attachment'] ?? null ) : null;
				if ( is_array( $attachment ) && array_key_exists( 'source_id', $attachment ) ) {
					$id = $attachment['source_id']; $report_uuid = $source['report_uuid'] ?? null;
					if ( ! is_int( $id ) || $id < 1 || ! is_string( $report_uuid ) || 1 !== preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/iD', $report_uuid ) ) return self::error( 'attachment_invalid', 'Ein archiviertes Foto enthält eine ungültige Anhangs- oder Einsatz-ID.' );
					$attachment_key = 'attachment-' . hash( 'sha256', (string) $id );
					if ( isset( $keys[$attachment_key] ) ) return self::duplicate( $kind, $attachment_key );
					$keys[$attachment_key] = true;
					$keys['attachment-report-' . hash( 'sha256', strtolower( $report_uuid ) . ':' . $id )] = true;
				}
				foreach ( array( 'original_file', 'public_file' ) as $field ) {
					$file = is_array( $source ) ? ( $source[ $field ] ?? null ) : null;
					if ( ! is_string( $file ) || 1 !== preg_match( '#^media/' . preg_quote( $key, '#' ) . '/(?:original\.(?:jpg|jpeg|png|webp)|public\.jpg)$#D', $file ) ) return self::error( 'media_path_invalid', 'Ein Medienobjekt enthält einen ungültigen Dateipfad. Die Archivprüfung wurde gestoppt.' );
					$file_key = 'file-' . hash( 'sha256', $file );
					if ( isset( $keys[ $file_key ] ) ) return self::error( 'media_duplicate', 'Ein archivierter Fotodateipfad wird mehrfach einem Medienobjekt zugeordnet. Die Archivprüfung wurde gestoppt.' );
					$keys[ $file_key ] = true;
				}
			}
		}
		if ( 'settings' === $kind && count( $keys ) ) $keys['singleton'] = true;
		$work = ( new Archive_Part_Store() )->work_directory( $job_uuid );
		if ( is_wp_error( $work ) ) return $work;
		$directory = $work . DIRECTORY_SEPARATOR . 'identities' . DIRECTORY_SEPARATOR . $kind;
		if ( ! is_dir( $directory ) && ! wp_mkdir_p( $directory ) ) return self::error( 'directory_failed', 'Der private Ordner für die Prüfung dauerhafter IDs konnte nicht erstellt werden. Prüfen Sie Dateirechte und Speicherplatz.' );
		$resolved = realpath( $directory );
		$work_path = rtrim( wp_normalize_path( $work ), '/' );
		$resolved_path = false === $resolved ? '' : wp_normalize_path( $resolved );
		if ( '\\' === DIRECTORY_SEPARATOR ) { $work_path = strtolower( $work_path ); $resolved_path = strtolower( $resolved_path ); }
		if ( false === $resolved || is_link( $directory ) || is_link( dirname( $directory ) ) || ! str_starts_with( $resolved_path, $work_path . '/' ) ) return self::error( 'directory_unsafe', 'Der Ordner für die Prüfung dauerhafter IDs liegt außerhalb des privaten Arbeitsverzeichnisses oder ist ein symbolischer Link.' );
		foreach ( $keys as $key => $value ) {
			$contents = $archive_sha256 . ':' . $offset . ( is_string( $value ) ? ':' . $value : '' );
			$path = $resolved . DIRECTORY_SEPARATOR . $key;
			if ( is_link( $path ) ) return self::error( 'path_unsafe', 'Eine gespeicherte ID-Prüfung ist ein symbolischer Link. Die Archivprüfung wurde gestoppt.' );
			if ( ! is_file( $path ) ) {
				$partial = $resolved . DIRECTORY_SEPARATOR . '.' . bin2hex( random_bytes( 16 ) ) . '.partial';
				$stream = fopen( $partial, 'xb' );
				if ( false === $stream ) return self::error( 'write_failed', 'Eine ID-Prüfung konnte nicht angelegt werden. Prüfen Sie Dateirechte und Speicherplatz.' );
				try { $written = fwrite( $stream, $contents ); $flushed = fflush( $stream ); } finally { fclose( $stream ); }
				if ( strlen( $contents ) !== $written || ! $flushed ) { unlink( $partial ); return self::error( 'write_failed', 'Eine ID-Prüfung konnte nicht vollständig gespeichert werden. Prüfen Sie den Dateispeicher.' ); }
				if ( ! link( $partial, $path ) && ! is_file( $path ) ) { unlink( $partial ); return self::error( 'publish_failed', 'Eine ID-Prüfung konnte nicht atomar freigegeben werden. Prüfen Sie Dateirechte und Dateisystem.' ); }
				unlink( $partial );
			}
			$existing = is_link( $path ) ? false : file_get_contents( $path );
			if ( ! is_string( $existing ) ) return self::error( 'read_failed', 'Eine gespeicherte ID-Prüfung kann nicht gelesen werden. Prüfen Sie den Dateispeicher.' );
			if ( ! hash_equals( $contents, $existing ) ) return self::duplicate( $kind, $key );
		}
		return true;
	}

	private static function duplicate( string $kind, string $uuid ): WP_Error {
		if ( str_starts_with( $uuid, 'pair-' ) ) return new WP_Error( 'feuer_einsatz_archive_plan_duplicate_assignment', sprintf( __( 'Die Zuordnung von Einsatz %1$s zu Teilnehmer %2$s ist im Archiv mehrfach vorhanden. Der Wiederherstellungsplan wurde gestoppt.', 'feuer-einsatz' ), substr( $uuid, 5, 36 ), substr( $uuid, 42, 36 ) ) );
		return new WP_Error( 'feuer_einsatz_archive_plan_duplicate_identity', sprintf( __( 'Die Archivsektion %1$s enthält die dauerhafte ID %2$s mehrfach oder mehrere Einstellungsdatensätze. Der Wiederherstellungsplan wurde gestoppt.', 'feuer-einsatz' ), $kind, $uuid ) );
	}
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_archive_plan_identity_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
