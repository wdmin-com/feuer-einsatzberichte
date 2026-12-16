<?php
/** Iterates prepared private export parts without loading them into memory. */
namespace FeuerEinsatz\Archives;

use RuntimeException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Archive_Export_Parts {
	/** @return \Generator<int, array<string, mixed>> */
	public function all( string $work_directory ): \Generator {
		$store = new Archive_Part_Store();
		foreach ( Archive_Part_Store::KINDS as $kind ) {
			$directory = $work_directory . DIRECTORY_SEPARATOR . 'records' . DIRECTORY_SEPARATOR . $kind;
			if ( ! is_dir( $directory ) ) {
				continue;
			}
			$indices = array();
			foreach ( new \DirectoryIterator( $directory ) as $entry ) {
				if ( $entry->isDot() || str_ends_with( $entry->getFilename(), '.partial' ) ) {
					continue;
				}
				if ( ! $entry->isFile() || $entry->isLink() || ! preg_match( '/^([0-9]{6})\.ndjson$/D', $entry->getFilename(), $match ) ) {
					throw new RuntimeException( 'Im privaten Arbeitsordner liegt eine unerwartete Datei oder ein symbolischer Link. Die ZIP-Erstellung wurde gestoppt.' );
				}
				$indices[] = (int) $match[1];
			}
			sort( $indices, SORT_NUMERIC );
			foreach ( $indices as $index ) {
				$part = $store->existing_records( $work_directory, $kind, $index );
				if ( is_wp_error( $part ) ) {
					throw new RuntimeException( $part->get_error_message() );
				}
				yield $part;
			}
		}
		$media_root = $work_directory . DIRECTORY_SEPARATOR . 'media';
		if ( ! is_dir( $media_root ) ) {
			return;
		}
		foreach ( new \DirectoryIterator( $media_root ) as $directory ) {
			if ( $directory->isDot() ) {
				continue;
			}
			$uuid = $directory->getFilename();
			if ( ! $directory->isDir() || $directory->isLink() || ! preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/iD', $uuid ) ) {
				throw new RuntimeException( 'Im privaten Medienarbeitsordner liegt ein unerwarteter Eintrag. Die ZIP-Erstellung wurde gestoppt.' );
			}
			foreach ( new \DirectoryIterator( $directory->getPathname() ) as $file ) {
				if ( $file->isDot() || str_ends_with( $file->getFilename(), '.partial' ) ) {
					continue;
				}
				$name = $file->getFilename();
				if ( ! $file->isFile() || $file->isLink() || ! preg_match( '/^(?:original\.(?:jpg|jpeg|png|webp)|public\.jpg)$/D', $name ) ) {
					throw new RuntimeException( 'Ein vorbereitetes Medium besitzt einen unbekannten Dateinamen oder ist ein symbolischer Link. Die ZIP-Erstellung wurde gestoppt.' );
				}
				yield array( 'kind' => 'media', 'path' => 'media/' . $uuid . '/' . $name, 'source' => $file->getPathname() );
			}
		}
	}
}
