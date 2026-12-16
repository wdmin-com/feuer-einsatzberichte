<?php
/**
 * Sends backups and per-report files (text + static map) to the enabled external targets.
 * Runs in WP-Cron, retries with growing pauses and keeps a short log for the admin.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Remote;

use FeuerEinsatz\Backup\Backup_Store;
use FeuerEinsatz\Maps\Static_Map;
use FeuerEinsatz\Reports\Report_Type;
use FeuerEinsatz\Sync\Report_Text_Export;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Remote_Sync {
	public const HOOK_BACKUP = 'feuer_einsatz_remote_backup';
	public const HOOK_REPORT = 'feuer_einsatz_remote_report';
	public const HOOK_ALL    = 'feuer_einsatz_remote_all_reports';
	public const HOOK_REMOVE = 'feuer_einsatz_remote_remove_report';
	public const LOG         = 'feuer_einsatz_remote_log';
	public const FILES_META  = '_feuer_einsatz_remote_files';
	private const RETRY      = array( 300, 1800, 7200 );

	public static function register(): void {
		add_action( 'feuer_einsatz_backup_finished', array( self::class, 'on_backup' ), 20, 2 );
		add_action( self::HOOK_BACKUP, array( self::class, 'run_backup' ), 10, 2 );
		add_action( 'save_post_' . Report_Type::NAME, array( self::class, 'on_report_change' ), 60 );
		add_action( self::HOOK_REPORT, array( self::class, 'run_report' ), 10, 2 );
		add_action( self::HOOK_ALL, array( self::class, 'run_all' ), 10, 1 );
		add_action( 'before_delete_post', array( self::class, 'on_report_delete' ), 10, 1 );
		add_action( self::HOOK_REMOVE, array( self::class, 'run_remove' ), 10, 3 );
	}

	/** @return array<int, Remote_Target> */
	public static function targets(): array {
		return array_values( array_filter( array( new Ftp_Target(), new OneDrive_Target(), new Google_Drive_Target() ), static fn( Remote_Target $t ) => $t->ready() ) );
	}

	public static function log( string $target, string $what, $result ): void {
		$log = get_option( self::LOG, array() );
		$log = is_array( $log ) ? $log : array();
		array_unshift( $log, array( 'at' => gmdate( 'Y-m-d H:i:s' ), 'target' => $target, 'what' => $what, 'ok' => ! is_wp_error( $result ), 'message' => is_wp_error( $result ) ? implode( ' ', $result->get_error_messages() ) : '' ) );
		update_option( self::LOG, array_slice( $log, 0, 60 ), false );
	}

	private static function as_admin(): void {
		if ( current_user_can( 'manage_options' ) ) return;
		$id = (int) Remote_Settings::all()['run_as'];
		$user = $id ? get_userdata( $id ) : false;
		if ( ! $user || ! user_can( $user, 'manage_options' ) ) {
			$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'orderby' => 'ID', 'fields' => 'ID' ) );
			$id = $admins ? (int) $admins[0] : 0;
		}
		if ( $id ) wp_set_current_user( $id );
	}

	/* --- Backups -------------------------------------------------------- */

	/** @param array<string, mixed>|WP_Error $result */
	public static function on_backup( $result, string $reason = '' ): void {
		if ( is_wp_error( $result ) || ! is_array( $result ) || empty( Remote_Settings::all()['send_backups'] ) || ! self::targets() ) return;
		wp_schedule_single_event( time() + 30, self::HOOK_BACKUP, array( (string) $result['file'], 0 ) );
	}

	/** @return array<string, true|WP_Error> */
	public static function run_backup( string $file, int $attempt = 0 ): array {
		self::as_admin();
		$path = Backup_Store::snapshot_path( $file );
		if ( is_wp_error( $path ) ) {
			self::log( '-', $file, $path );
			return array();
		}
		$results = array();
		$failed = false;
		foreach ( self::targets() as $target ) {
			$r = $target->put( $path, 'sicherungen/' . $file );
			if ( ! is_wp_error( $r ) && is_file( substr( $path, 0, -4 ) . '.json' ) ) $r = $target->put( substr( $path, 0, -4 ) . '.json', 'sicherungen/' . substr( $file, 0, -4 ) . '.json' );
			if ( ! is_wp_error( $r ) ) $r = self::prune( $target );
			self::log( $target->label(), sprintf( __( 'Sicherung %s', 'feuer-einsatz' ), $file ), $r );
			$results[ $target->id() ] = is_wp_error( $r ) ? $r : true;
			$failed = $failed || is_wp_error( $r );
		}
		if ( $failed && isset( self::RETRY[ $attempt ] ) ) wp_schedule_single_event( time() + self::RETRY[ $attempt ], self::HOOK_BACKUP, array( $file, $attempt + 1 ) );
		return $results;
	}

	/** Keeps the newest N backups on the target. @return true|WP_Error */
	private static function prune( Remote_Target $target ) {
		$names = $target->list( 'sicherungen' );
		if ( is_wp_error( $names ) ) return $names;
		$zips = array_values( array_filter( $names, static fn( $n ) => 1 === preg_match( '/^feuer-einsatz-backup-\d{8}-\d{6}-[a-z-]+-[a-f0-9]{8}\.zip$/D', $n ) ) );
		rsort( $zips );
		foreach ( array_slice( $zips, (int) Remote_Settings::all()['remote_keep'] ) as $old ) {
			$target->delete( 'sicherungen/' . $old );
			$target->delete( 'sicherungen/' . substr( $old, 0, -4 ) . '.json' );
		}
		return true;
	}

	/* --- Report files ---------------------------------------------------- */

	public static function on_report_change( int $post_id ): void {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) || ! self::targets() ) return;
		// Files already sent must also be removed again when the report is unpublished, even if sending was switched off since.
		if ( empty( Remote_Settings::all()['send_reports'] ) && ! get_post_meta( $post_id, self::FILES_META, true ) ) return;
		if ( ! wp_next_scheduled( self::HOOK_REPORT, array( $post_id, 0 ) ) ) wp_schedule_single_event( time() + 60, self::HOOK_REPORT, array( $post_id, 0 ) );
	}

	/**
	 * Uploads "<Nummer>-<MM>-<JJJJ>.txt" and the static map of a published report; only when changed.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public static function run_report( int $report_id, int $attempt = 0, bool $force = false ) {
		self::as_admin();
		$post = get_post( $report_id );
		if ( ! $post || Report_Type::NAME !== $post->post_type ) return array( 'skipped' => 'not_published' );
		if ( 'publish' !== $post->post_status ) {
			// Unpublished, private, draft or trash: the external copy (address, coordinates, people) must go.
			$state = get_post_meta( $report_id, self::FILES_META, true );
			if ( ! is_array( $state ) || ! $state ) return array( 'skipped' => 'not_published' );
			$left = self::remove_files( $report_id, $state, $attempt );
			$left ? update_post_meta( $report_id, self::FILES_META, $left ) : delete_post_meta( $report_id, self::FILES_META );
			return array( 'removed' => array_diff_key( $state, $left ) );
		}
		if ( empty( Remote_Settings::all()['send_reports'] ) ) return array( 'skipped' => 'disabled' );
		$document = ( new Report_Text_Export() )->prepare( $report_id );
		if ( is_wp_error( $document ) ) {
			self::log( '-', sprintf( __( 'Einsatz #%d', 'feuer-einsatz' ), $report_id ), $document );
			return $document;
		}
		$map_dir = Static_Map::directory( $report_id );
		$map = is_wp_error( $map_dir ) ? '' : $map_dir . '/map.svg';
		$map = '' !== $map && is_file( $map ) ? $map : '';
		$hash = hash( 'sha256', $document['content'] . "\n" . ( '' !== $map ? (string) hash_file( 'sha256', $map ) : '' ) );
		$state = get_post_meta( $report_id, self::FILES_META, true );
		$state = is_array( $state ) ? $state : array();
		$base = substr( $document['filename'], 0, -4 );
		if ( ! function_exists( 'wp_tempnam' ) ) require_once ABSPATH . 'wp-admin/includes/file.php';
		$tmp = wp_tempnam( $document['filename'] );
		file_put_contents( $tmp, $document['content'] ); // phpcs:ignore
		$result = array();
		$failed = false;
		foreach ( self::targets() as $target ) {
			$id = $target->id();
			if ( ! $force && ( $state[ $id ]['hash'] ?? '' ) === $hash ) {
				$result[ $id ] = 'unchanged';
				continue;
			}
			$r = $target->put( $tmp, 'einsaetze/' . $document['filename'] );
			if ( ! is_wp_error( $r ) && '' !== $map ) $r = $target->put( $map, 'einsaetze/' . $base . '-karte.svg' );
			$previous = (string) ( $state[ $id ]['base'] ?? '' );
			if ( ! is_wp_error( $r ) && '' !== $previous && $previous !== $base ) {
				$target->delete( 'einsaetze/' . $previous . '.txt' );
				$target->delete( 'einsaetze/' . $previous . '-karte.svg' );
			}
			self::log( $target->label(), $document['filename'], $r );
			if ( is_wp_error( $r ) ) {
				$failed = true;
				$result[ $id ] = $r->get_error_message();
				continue;
			}
			$state[ $id ] = array( 'hash' => $hash, 'base' => $base, 'at' => gmdate( 'Y-m-d H:i:s' ) );
			$result[ $id ] = 'uploaded';
		}
		@unlink( $tmp ); // phpcs:ignore
		update_post_meta( $report_id, self::FILES_META, $state );
		if ( $failed && isset( self::RETRY[ $attempt ] ) ) wp_schedule_single_event( time() + self::RETRY[ $attempt ], self::HOOK_REPORT, array( $report_id, $attempt + 1 ) );
		return $result;
	}

	/** Permanent deletion: the post meta is gone when cron runs, so the state travels with the event. */
	public static function on_report_delete( int $post_id ): void {
		if ( Report_Type::NAME !== get_post_type( $post_id ) ) return;
		$state = get_post_meta( $post_id, self::FILES_META, true );
		if ( is_array( $state ) && $state ) wp_schedule_single_event( time() + 30, self::HOOK_REMOVE, array( $post_id, $state, 0 ) );
	}

	/** @param array<string, array<string, string>> $state */
	public static function run_remove( int $report_id, array $state, int $attempt = 0 ): array {
		self::as_admin();
		return self::remove_files( $report_id, $state, $attempt );
	}

	/**
	 * Deletes the text file and map of a report on every target that has them.
	 * Failed targets are retried later.
	 *
	 * @param array<string, array<string, string>> $state Per target: base file name.
	 * @return array<string, array<string, string>> State of targets where deletion failed.
	 */
	private static function remove_files( int $report_id, array $state, int $attempt ): array {
		$left = array();
		$known = array();
		foreach ( self::targets() as $target ) {
			$known[ $target->id() ] = $target;
		}
		foreach ( $state as $id => $info ) {
			$base = (string) ( $info['base'] ?? '' );
			if ( '' === $base || ! isset( $known[ $id ] ) ) {
				if ( '' !== $base ) $left[ $id ] = $info; // Target switched off: keep the note so it can be removed later.
				continue;
			}
			$target = $known[ $id ];
			$r = $target->delete( 'einsaetze/' . $base . '.txt' );
			if ( ! is_wp_error( $r ) ) {
				$map = $target->delete( 'einsaetze/' . $base . '-karte.svg' );
				// A report without a map has no map file; only the text file must be confirmed gone.
				if ( is_wp_error( $map ) ) self::log( $target->label(), $base . '-karte.svg', $map );
			}
			self::log( $target->label(), sprintf( __( 'Entfernt: %s', 'feuer-einsatz' ), $base . '.txt' ), $r );
			if ( is_wp_error( $r ) ) $left[ $id ] = $info;
		}
		$retry = array_intersect_key( $left, $known );
		if ( $retry && isset( self::RETRY[ $attempt ] ) ) wp_schedule_single_event( time() + self::RETRY[ $attempt ], self::HOOK_REMOVE, array( $report_id, $retry, $attempt + 1 ) );
		return $left;
	}

	/** Pages through all published reports (manual "Alle übertragen"). */
	public static function run_all( int $after_id = 0 ): void {
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status = 'publish' AND ID > %d ORDER BY ID ASC LIMIT 20", Report_Type::NAME, $after_id ) );
		foreach ( $ids as $id ) self::run_report( (int) $id );
		if ( count( $ids ) === 20 ) wp_schedule_single_event( time() + 5, self::HOOK_ALL, array( (int) end( $ids ) ) );
	}
}
