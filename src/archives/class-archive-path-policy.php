<?php
/**
 * A private FTP-visible archive directory outside the document root.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Archives;

use FeuerEinsatz\Media\Path_Policy;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Archive_Path_Policy {
	/** @return string|WP_Error */
	public static function root() {
		$private = Path_Policy::private_root();
		if ( is_wp_error( $private ) ) {
			return $private;
		}
		$directory = trailingslashit( $private ) . 'archives';
		if ( ! is_dir( $directory ) && ! wp_mkdir_p( $directory ) ) {
			return new WP_Error( 'feuer_einsatz_archive_root_create_failed', __( 'Der geschützte Archivordner konnte nicht angelegt werden. Prüfen Sie die Schreibrechte des privaten Plugin-Speichers.', 'feuer-einsatz' ) );
		}
		$root = realpath( $directory );
		$private_root = realpath( $private );
		if ( false === $root || false === $private_root || is_link( $directory ) ) {
			return new WP_Error( 'feuer_einsatz_archive_root_unsafe', __( 'Der Archivordner ist nicht verfügbar oder ist ein symbolischer Link. Er darf nicht außerhalb des geschützten Speichers liegen.', 'feuer-einsatz' ) );
		}
		$root_normalized = wp_normalize_path( $root );
		$private_normalized = rtrim( wp_normalize_path( $private_root ), '/' );
		if ( '\\' === DIRECTORY_SEPARATOR ) {
			$root_normalized = strtolower( $root_normalized );
			$private_normalized = strtolower( $private_normalized );
		}
		if ( ! str_starts_with( $root_normalized, $private_normalized . '/' ) ) {
			return new WP_Error( 'feuer_einsatz_archive_root_escape', __( 'Der Archivordner liegt nicht innerhalb des geschützten Plugin-Speichers. Der Zugriff wurde verweigert.', 'feuer-einsatz' ) );
		}
		return $root;
	}

	/** @return string|WP_Error */
	public static function existing_zip( string $basename ) {
		if ( strlen( $basename ) > 191 || ! preg_match( '/^[A-Za-z0-9][A-Za-z0-9._-]*\.zip$/iD', $basename ) || str_contains( $basename, '..' ) ) {
			return new WP_Error( 'feuer_einsatz_archive_name_invalid', __( 'Der Archivdateiname ist ungültig. Verwenden Sie nur Buchstaben, Ziffern, Punkt, Bindestrich und Unterstrich mit der Endung .zip.', 'feuer-einsatz' ) );
		}
		$root = self::root();
		return is_wp_error( $root ) ? $root : Path_Policy::resolve_existing( $root, $basename );
	}
}
