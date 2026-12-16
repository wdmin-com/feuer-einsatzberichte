<?php
/**
 * File path boundaries for report media.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Media;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Resolves only existing files contained by an approved storage root.
 */
final class Path_Policy {
	public const PUBLIC_SUBDIRECTORY = 'feuer-einsatzberichte-file';

	/**
	 * Returns the configured public file root.
	 *
	 * @return string|WP_Error
	 */
	public static function public_root() {
		$uploads = wp_upload_dir( null, false );

		if ( ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) ) {
			return new WP_Error( 'feuer_einsatz_uploads_unavailable', __( 'Das Upload-Verzeichnis ist nicht verfügbar.', 'feuer-einsatz' ) );
		}

		return trailingslashit( $uploads['basedir'] ) . self::PUBLIC_SUBDIRECTORY;
	}

	/**
	 * Returns the private root only when it is outside the WordPress tree.
	 *
	 * @return string|WP_Error
	 */
	public static function private_root() {
		if ( ! defined( 'FEUER_EINSATZ_PRIVATE_DIR' ) || ! is_string( FEUER_EINSATZ_PRIVATE_DIR ) ) {
			return new WP_Error( 'feuer_einsatz_private_root_missing', __( 'Der geschützte Speicherort ist nicht konfiguriert.', 'feuer-einsatz' ) );
		}

		$root         = realpath( FEUER_EINSATZ_PRIVATE_DIR );
		$wp_root      = realpath( ABSPATH );
		$uploads      = wp_upload_dir( null, false );
		$upload_dir   = empty( $uploads['basedir'] ) ? false : realpath( $uploads['basedir'] );
		$document_dir = empty( $_SERVER['DOCUMENT_ROOT'] ) ? false : realpath( sanitize_text_field( wp_unslash( $_SERVER['DOCUMENT_ROOT'] ) ) );

		if (
			false === $root || false === $wp_root || ! is_dir( $root )
			|| self::is_at_or_within( $root, $wp_root )
			|| ( false !== $upload_dir && self::is_at_or_within( $root, $upload_dir ) )
			|| ( false !== $document_dir && self::is_at_or_within( $root, $document_dir ) )
		) {
			return new WP_Error( 'feuer_einsatz_private_root_unsafe', __( 'Der geschützte Speicherort muss außerhalb des WordPress-Verzeichnisses liegen.', 'feuer-einsatz' ) );
		}

		return $root;
	}

	/**
	 * Resolves an existing relative file without following a link outside root.
	 *
	 * @param string $root Approved root.
	 * @param string $relative Relative path saved in the database.
	 * @return string|WP_Error
	 */
	public static function resolve_existing( string $root, string $relative ) {
		if ( '' === $relative || preg_match( '#(^|/)\.\.?(/|$)|[\\\\:\x00-\x1f]#', $relative ) || str_starts_with( $relative, '/' ) ) {
			return new WP_Error( 'feuer_einsatz_media_path_invalid', __( 'Ungültiger Dateipfad.', 'feuer-einsatz' ) );
		}

		$canonical_root = realpath( $root );
		$target         = realpath( trailingslashit( $root ) . $relative );

		if ( false === $canonical_root || false === $target || ! is_file( $target ) || ! self::is_at_or_within( $target, $canonical_root ) ) {
			return new WP_Error( 'feuer_einsatz_media_path_unavailable', __( 'Die Datei ist nicht verfügbar.', 'feuer-einsatz' ) );
		}

		return $target;
	}

	/**
	 * Checks canonical containment with a separator boundary.
	 *
	 * @param string $path Candidate path.
	 * @param string $root Canonical root path.
	 * @return bool
	 */
	private static function is_at_or_within( string $path, string $root ): bool {
		$path = wp_normalize_path( $path );
		$root = rtrim( wp_normalize_path( $root ), '/' );
		if ( '\\' === DIRECTORY_SEPARATOR ) {
			$path = strtolower( $path );
			$root = strtolower( $root );
		}

		return $path === $root || str_starts_with( $path, $root . '/' );
	}
}
