<?php
/** Selects the registered streaming archive reader by manifest version. */
namespace FeuerEinsatz\Archives;

use WP_Error;
use ZipArchive;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Archive_Inspector {
	/** @return array<string, mixed>|WP_Error */
	public static function inspect( string $file ) {
		if ( ! class_exists( ZipArchive::class ) ) {
			return new WP_Error( 'feuer_einsatz_archive_zip_missing', __( 'Die PHP-ZIP-Erweiterung fehlt. Installieren Sie ZIP, bevor Archive geprüft oder wiederhergestellt werden.', 'feuer-einsatz' ) );
		}
		$zip = new ZipArchive();
		if ( true !== $zip->open( $file, ZipArchive::CHECKCONS ) ) {
			return new WP_Error( 'feuer_einsatz_archive_invalid_zip', __( 'Das ZIP-Archiv kann nicht geöffnet werden. Prüfen Sie die FTP-Übertragung und die Datei.', 'feuer-einsatz' ) );
		}
		try {
			return false !== $zip->statName( 'index.ndjson' ) ? Portable_Archive_Inspector::inspect( $file ) : Legacy_Archive_Inspector::inspect( $file );
		} finally {
			$zip->close();
		}
	}
}
