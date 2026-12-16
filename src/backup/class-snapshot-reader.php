<?php
/**
 * Reads and verifies a data snapshot ZIP without executing anything from it.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Backup;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Snapshot_Reader {
	private ?\ZipArchive $zip = null;
	private array $manifest   = array();
	private string $path      = '';

	/**
	 * Opens a snapshot. With $verify every entry is streamed and its SHA-256
	 * compared to the manifest; unknown entries are rejected.
	 *
	 * @return self|WP_Error
	 */
	public function open( string $path, bool $verify = true ) {
		if ( ! class_exists( \ZipArchive::class ) ) {
			return new WP_Error( 'feuer_einsatz_backup_zip_missing', __( 'Die PHP-Erweiterung „zip“ fehlt.', 'feuer-einsatz' ) );
		}
		$zip = new \ZipArchive();
		if ( true !== $zip->open( $path, \ZipArchive::RDONLY ) ) {
			return new WP_Error( 'feuer_einsatz_backup_zip_invalid', __( 'Die Sicherung ist keine lesbare ZIP-Datei.', 'feuer-einsatz' ) );
		}
		$raw = $zip->getFromName( 'manifest.json', 4 * 1024 * 1024 );
		$manifest = is_string( $raw ) ? json_decode( $raw, true ) : null;
		if ( ! is_array( $manifest ) || Snapshot_Writer::FORMAT !== ( $manifest['format'] ?? '' ) || ! is_int( $manifest['format_version'] ?? null ) ) {
			$zip->close();
			return new WP_Error( 'feuer_einsatz_backup_manifest_invalid', __( 'Die Sicherung enthält kein gültiges Inhaltsverzeichnis (manifest.json). Es handelt sich nicht um eine Einsatzberichte-Sicherung.', 'feuer-einsatz' ) );
		}
		if ( $manifest['format_version'] > Snapshot_Writer::FORMAT_VERSION ) {
			$zip->close();
			return new WP_Error( 'feuer_einsatz_backup_format_newer', __( 'Die Sicherung wurde mit einer neueren Plugin-Version im neueren Format erstellt. Installieren Sie die passende Plugin-Version, um sie zu lesen.', 'feuer-einsatz' ) );
		}
		if ( ! is_array( $manifest['tables'] ?? null ) || ! is_array( $manifest['files'] ?? null ) ) {
			$zip->close();
			return new WP_Error( 'feuer_einsatz_backup_manifest_invalid', __( 'Das Inhaltsverzeichnis der Sicherung ist unvollständig.', 'feuer-einsatz' ) );
		}
		$expected = array( 'manifest.json' => null );
		foreach ( $manifest['tables'] as $name => $table ) {
			if ( 1 !== preg_match( '/^[a-z_]{2,40}$/D', (string) $name ) || ! is_array( $table ) || ! is_string( $table['sha256'] ?? null ) ) {
				$zip->close();
				return new WP_Error( 'feuer_einsatz_backup_manifest_invalid', __( 'Das Inhaltsverzeichnis der Sicherung enthält eine ungültige Tabelle.', 'feuer-einsatz' ) );
			}
			$expected[ 'db/' . $name . '.ndjson' ] = $table['sha256'];
		}
		foreach ( $manifest['files'] as $key => $file ) {
			if ( ! Snapshot_Scope::safe_relative( (string) $key ) || ! is_array( $file ) || ! is_string( $file['sha256'] ?? null ) ) {
				$zip->close();
				return new WP_Error( 'feuer_einsatz_backup_manifest_invalid', __( 'Das Inhaltsverzeichnis der Sicherung enthält einen unsicheren Dateipfad.', 'feuer-einsatz' ) );
			}
			$expected[ 'files/' . $key ] = $file['sha256'];
		}
		if ( $verify ) {
			for ( $i = 0; $i < $zip->numFiles; $i++ ) {
				$name = (string) $zip->getNameIndex( $i );
				if ( ! array_key_exists( $name, $expected ) ) {
					$zip->close();
					return new WP_Error( 'feuer_einsatz_backup_entry_unknown', sprintf( __( 'Die Sicherung enthält eine nicht verzeichnete Datei: %s', 'feuer-einsatz' ), $name ) );
				}
			}
			foreach ( $expected as $name => $sha ) {
				if ( null === $sha ) {
					continue;
				}
				$stream = $zip->getStream( $name );
				if ( false === $stream ) {
					$zip->close();
					return new WP_Error( 'feuer_einsatz_backup_entry_missing', sprintf( __( 'In der Sicherung fehlt die Datei %s.', 'feuer-einsatz' ), $name ) );
				}
				$context = hash_init( 'sha256' );
				hash_update_stream( $context, $stream );
				fclose( $stream );
				if ( ! hash_equals( $sha, hash_final( $context ) ) ) {
					$zip->close();
					return new WP_Error( 'feuer_einsatz_backup_entry_corrupt', sprintf( __( 'Die Prüfsumme von %s in der Sicherung ist falsch. Die Sicherung ist beschädigt und wird nicht verwendet.', 'feuer-einsatz' ), $name ) );
				}
			}
		}
		$this->zip      = $zip;
		$this->manifest = $manifest;
		$this->path     = $path;
		return $this;
	}

	public function manifest(): array {
		return $this->manifest;
	}

	public function path(): string {
		return $this->path;
	}

	/**
	 * @return \Generator<int, array<string, mixed>>
	 */
	public function rows( string $table ): \Generator {
		if ( null === $this->zip || ! isset( $this->manifest['tables'][ $table ] ) ) {
			return;
		}
		$stream = $this->zip->getStream( 'db/' . $table . '.ndjson' );
		if ( false === $stream ) {
			throw new \RuntimeException( sprintf( 'Tabelle %s fehlt in der Sicherung.', $table ) );
		}
		while ( false !== ( $line = fgets( $stream ) ) ) {
			$line = rtrim( $line, "\n" );
			if ( '' === $line ) {
				continue;
			}
			$row = json_decode( $line, true );
			if ( ! is_array( $row ) ) {
				fclose( $stream );
				throw new \RuntimeException( sprintf( 'Ein Datensatz der Tabelle %s in der Sicherung ist beschädigt.', $table ) );
			}
			Backup_Store::heartbeat();
			yield $row;
		}
		fclose( $stream );
	}

	/** Extracts one file entry to $destination and checks its hash. @return true|WP_Error */
	public function extract_file( string $key, string $destination ) {
		$sha = $this->manifest['files'][ $key ]['sha256'] ?? null;
		if ( null === $this->zip || ! is_string( $sha ) ) {
			return new WP_Error( 'feuer_einsatz_backup_file_unknown', sprintf( __( 'Die Datei %s ist nicht in der Sicherung verzeichnet.', 'feuer-einsatz' ), $key ) );
		}
		Backup_Store::heartbeat();
		$stream = $this->zip->getStream( 'files/' . $key );
		if ( false === $stream || ! wp_mkdir_p( dirname( $destination ) ) ) {
			return new WP_Error( 'feuer_einsatz_backup_file_extract_failed', sprintf( __( 'Die Datei %s konnte nicht aus der Sicherung gelesen werden.', 'feuer-einsatz' ), $key ) );
		}
		$out = fopen( $destination, 'wb' );
		if ( false === $out ) {
			fclose( $stream );
			return new WP_Error( 'feuer_einsatz_backup_file_extract_failed', sprintf( __( 'Die Datei %s konnte nicht in den Vorbereitungsordner geschrieben werden.', 'feuer-einsatz' ), $key ) );
		}
		stream_copy_to_stream( $stream, $out );
		fclose( $stream );
		fclose( $out );
		if ( ! hash_equals( $sha, (string) hash_file( 'sha256', $destination ) ) ) {
			@unlink( $destination );
			return new WP_Error( 'feuer_einsatz_backup_file_corrupt', sprintf( __( 'Die Datei %s aus der Sicherung ist beschädigt.', 'feuer-einsatz' ), $key ) );
		}
		return true;
	}

	public function close(): void {
		if ( null !== $this->zip ) {
			$this->zip->close();
			$this->zip = null;
		}
	}
}
