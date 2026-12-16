<?php
/**
 * Creates a verified data backup and a copy of the current code before
 * WordPress replaces this plugin. If either fails, the update is stopped.
 *
 * Covered: updates via Dashboard → Updates, plugin list, WP-CLI
 * (`wp plugin update`), and replacing the plugin by uploading a ZIP.
 * Not covered: replacing files by FTP or while the plugin is deactivated.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Updates;

use FeuerEinsatz\Backup\Snapshot_Writer;
use FeuerEinsatz\Backup\Version_Store;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Update_Guard {
	private static array|WP_Error|null $done = null;

	public static function register(): void {
		add_filter( 'upgrader_pre_install', array( self::class, 'before_install' ), 1, 2 );
		add_filter( 'upgrader_source_selection', array( self::class, 'before_overwrite' ), 1, 4 );
	}

	/** @return mixed|WP_Error */
	public static function before_install( $response, array $hook_extra ) {
		if ( is_wp_error( $response ) || ! isset( $hook_extra['plugin'] ) || ! is_string( $hook_extra['plugin'] ) || plugin_basename( FEUER_EINSATZ_FILE ) !== $hook_extra['plugin'] ) {
			return $response;
		}
		$backup = self::backup();
		return is_wp_error( $backup ) ? $backup : $response;
	}

	/** Upload of a ZIP that replaces this plugin ("Replace current with uploaded"). */
	public static function before_overwrite( $source, $remote_source = '', $upgrader = null, $hook_extra = array() ) {
		if ( is_wp_error( $source ) || ! is_string( $source ) || ! is_array( $hook_extra ) || 'plugin' !== ( $hook_extra['type'] ?? '' ) || 'install' !== ( $hook_extra['action'] ?? '' ) ) {
			return $source;
		}
		if ( ! is_file( trailingslashit( $source ) . basename( FEUER_EINSATZ_FILE ) ) || basename( untrailingslashit( $source ) ) !== basename( dirname( FEUER_EINSATZ_FILE ) ) ) {
			return $source;
		}
		$backup = self::backup();
		return is_wp_error( $backup ) ? $backup : $source;
	}

	/** @return array|WP_Error */
	public static function backup() {
		if ( null !== self::$done ) {
			return self::$done;
		}
		if ( ! class_exists( Snapshot_Writer::class ) || ! class_exists( Version_Store::class ) ) {
			self::$done = new WP_Error( 'feuer_einsatz_update_backup_unavailable', __( 'Das Update von Feuer Einsatzberichte wurde gestoppt, weil die Sicherungsfunktion nicht geladen werden konnte. Es wurde nichts verändert.', 'feuer-einsatz' ) );
			return self::$done;
		}
		$snapshot = ( new Snapshot_Writer() )->create( 'pre-update', sprintf( 'Vor Update von %s', FEUER_EINSATZ_VERSION ) );
		if ( is_wp_error( $snapshot ) ) {
			return new WP_Error( 'feuer_einsatz_update_backup_failed', __( 'Das Update von Feuer Einsatzberichte wurde gestoppt, weil die automatische Datensicherung nicht erstellt oder nicht geprüft werden konnte. Es wurde nichts verändert. Ursache:', 'feuer-einsatz' ) . ' ' . $snapshot->get_error_message() );
		}
		$version = ( new Version_Store() )->save_current( (string) $snapshot['file'] );
		if ( is_wp_error( $version ) ) {
			return new WP_Error( 'feuer_einsatz_update_code_copy_failed', __( 'Das Update von Feuer Einsatzberichte wurde gestoppt, weil keine Kopie der installierten Version für einen späteren Rückwechsel angelegt werden konnte. Ursache:', 'feuer-einsatz' ) . ' ' . $version->get_error_message() );
		}
		self::$done = array( 'snapshot' => $snapshot, 'version' => $version );
		return self::$done;
	}
}
