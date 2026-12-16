<?php
/** Rejects public archive JPEGs with metadata-bearing application segments. */
namespace FeuerEinsatz\Archives;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Archive_Public_Jpeg_Check {
	/** The archive's exact bytes are retained; unsafe copies must be regenerated before import. @return true|WP_Error */
	public function check( string $path ) {
		$file = @fopen( $path, 'rb' );
		if ( false === $file ) return self::error();
		try {
			if ( "\xff\xd8" !== fread( $file, 2 ) ) return self::error();
			$scan = false; $seen_scan = false;
			while ( ! feof( $file ) ) {
				if ( $scan ) {
					$chunk = fread( $file, 65536 ); if ( '' === $chunk ) break;
					$position = strpos( $chunk, "\xff" ); if ( false === $position ) continue;
					if ( 0 !== fseek( $file, $position - strlen( $chunk ), SEEK_CUR ) ) return self::error();
				}
				$byte = fread( $file, 1 );
				if ( '' === $byte ) break;
				if ( "\xff" !== $byte ) { if ( ! $scan ) return self::error(); continue; }
				do { $marker = fread( $file, 1 ); } while ( "\xff" === $marker );
				if ( '' === $marker ) return self::error();
				$code = ord( $marker );
				if ( $scan && ( 0 === $code || ( $code >= 0xd0 && $code <= 0xd7 ) ) ) continue;
				if ( 0xd9 === $code ) return $seen_scan && '' === fread( $file, 1 ) ? true : self::error();
				if ( 0xd8 === $code || 0x00 === $code || 0x01 === $code || ( $code >= 0xd0 && $code <= 0xd7 ) ) return self::error();
				$length_bytes = fread( $file, 2 ); if ( 2 !== strlen( $length_bytes ) ) return self::error();
				$length = unpack( 'n', $length_bytes )[1]; if ( $length < 2 ) return self::error();
				$remaining = $length - 2;
				if ( $code >= 0xe1 && $code <= 0xef ) return self::error();
				if ( 0xe0 === $code ) {
					if ( 14 !== $remaining ) return self::error();
					$jfif = fread( $file, $remaining );
					if ( 14 !== strlen( $jfif ) || "JFIF\0" !== substr( $jfif, 0, 5 ) || "\0\0" !== substr( $jfif, 12, 2 ) ) return self::error();
				} elseif ( 0xfe === $code ) {
					if ( 0 === $remaining ) return self::error();
					$comment = fread( $file, $remaining );
					if ( strlen( $comment ) !== $remaining || 1 !== preg_match( '/\ACREATOR: gd-jpeg v[0-9.]+ \(using IJG JPEG v[0-9a-z.]+\), (?:default quality|quality = [0-9]+)\n\z/D', $comment ) ) return self::error();
				} else {
					while ( $remaining > 0 ) { $chunk = fread( $file, min( $remaining, 65536 ) ); if ( '' === $chunk ) return self::error(); $remaining -= strlen( $chunk ); }
				}
				$scan = 0xda === $code; $seen_scan = $seen_scan || $scan;
			}
			return self::error();
		} finally { fclose( $file ); }
	}
	private static function error(): WP_Error { return new WP_Error( 'feuer_einsatz_archive_public_jpeg_unsafe', __( 'Die öffentliche JPEG-Kopie ist beschädigt oder enthält zusätzliche Metadaten, Vorschaubilder oder angehängte Daten. Sie wurde nicht öffentlich gespeichert. Erstellen Sie eine bereinigte Kopie und prüfen Sie das Archiv vor einem erneuten Versuch.', 'feuer-einsatz' ) ); }
}
