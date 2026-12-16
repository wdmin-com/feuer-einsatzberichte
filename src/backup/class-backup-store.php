<?php
/**
 * Private directories and the catalog of data snapshots.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Backup;

use FeuerEinsatz\Media\Path_Policy;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Backup_Store {
	public const LOCK_OPTION = 'feuer_einsatz_backup_lock';
	public const LOCK_TTL    = 3600;

	/** Token of the lock this request holds, so long loops can extend it. */
	private static string $held = '';
	private static int $refreshed = 0;

	/** @return string|WP_Error Absolute directory below the private root. */
	public static function directory( string $name ) {
		if ( ! in_array( $name, array( 'backups', 'backups/work', 'versions', 'restores', 'staging' ), true ) ) {
			return new WP_Error( 'feuer_einsatz_backup_dir_invalid', __( 'Unbekannter Sicherungsordner.', 'feuer-einsatz' ) );
		}
		$private = Path_Policy::private_root();
		if ( is_wp_error( $private ) ) {
			return new WP_Error( $private->get_error_code(), $private->get_error_message() . ' ' . __( 'Ohne geschützten Speicher (FEUER_EINSATZ_PRIVATE_DIR in wp-config.php) kann keine Sicherung erstellt oder wiederhergestellt werden.', 'feuer-einsatz' ) );
		}
		$directory = trailingslashit( $private ) . $name;
		if ( ! is_dir( $directory ) && ! wp_mkdir_p( $directory ) ) {
			return new WP_Error( 'feuer_einsatz_backup_dir_create_failed', sprintf( __( 'Der Ordner %s im geschützten Speicher konnte nicht angelegt werden. Prüfen Sie die Schreibrechte.', 'feuer-einsatz' ), $name ) );
		}
		if ( is_link( $directory ) ) {
			return new WP_Error( 'feuer_einsatz_backup_dir_link', __( 'Ein Sicherungsordner ist ein symbolischer Link. Aus Sicherheitsgründen wird er nicht verwendet.', 'feuer-einsatz' ) );
		}
		return $directory;
	}

	/**
	 * Takes the global backup/restore mutex. Uses add_option(), which is atomic
	 * because option_name is unique.
	 *
	 * @return string|WP_Error Lock token.
	 */
	public static function lock( string $purpose ) {
		$token   = wp_generate_uuid4();
		$value   = array( 'token' => $token, 'purpose' => $purpose, 'expires' => time() + self::LOCK_TTL );
		if ( add_option( self::LOCK_OPTION, $value, '', false ) ) {
			self::$held      = $token;
			self::$refreshed = time();
			return $token;
		}
		wp_cache_delete( self::LOCK_OPTION, 'options' );
		$current = get_option( self::LOCK_OPTION );
		if ( is_array( $current ) && (int) ( $current['expires'] ?? 0 ) < time() ) {
			delete_option( self::LOCK_OPTION );
			if ( add_option( self::LOCK_OPTION, $value, '', false ) ) {
				self::$held      = $token;
				self::$refreshed = time();
				return $token;
			}
		}
		$purpose_now = is_array( $current ) ? (string) ( $current['purpose'] ?? '' ) : '';
		return new WP_Error( 'feuer_einsatz_backup_locked', sprintf( __( 'Eine andere Sicherung oder Wiederherstellung läuft gerade (%s). Warten Sie, bis sie beendet ist, und versuchen Sie es erneut.', 'feuer-einsatz' ), $purpose_now ?: __( 'unbekannt', 'feuer-einsatz' ) ) );
	}

	/**
	 * Extends the lock held by this request while a long operation is still
	 * working. Cheap to call in loops: writes at most once a minute.
	 */
	public static function heartbeat(): void {
		if ( '' === self::$held || time() - self::$refreshed < 60 ) {
			return;
		}
		self::$refreshed = time();
		wp_cache_delete( self::LOCK_OPTION, 'options' );
		$current = get_option( self::LOCK_OPTION );
		if ( is_array( $current ) && hash_equals( (string) ( $current['token'] ?? '' ), self::$held ) ) {
			$current['expires'] = time() + self::LOCK_TTL;
			update_option( self::LOCK_OPTION, $current, false );
		}
	}

	/** True while this request holds the backup/restore lock. */
	public static function holds_lock(): bool {
		return '' !== self::$held;
	}

	public static function unlock( string $token ): void {
		if ( hash_equals( self::$held, $token ) ) {
			self::$held = '';
		}
		wp_cache_delete( self::LOCK_OPTION, 'options' );
		$current = get_option( self::LOCK_OPTION );
		if ( is_array( $current ) && hash_equals( (string) ( $current['token'] ?? '' ), $token ) ) {
			delete_option( self::LOCK_OPTION );
		}
	}

	/** Validates a snapshot file name and returns its absolute path. */
	public static function snapshot_path( string $basename ) {
		if ( 1 !== preg_match( '/^feuer-einsatz-backup-[0-9]{8}-[0-9]{6}-[a-z-]{2,20}-[a-f0-9]{8}\.zip$/D', $basename ) ) {
			return new WP_Error( 'feuer_einsatz_backup_name_invalid', __( 'Der Name der Sicherung ist ungültig.', 'feuer-einsatz' ) );
		}
		$dir = self::directory( 'backups' );
		if ( is_wp_error( $dir ) ) {
			return $dir;
		}
		$path = $dir . '/' . $basename;
		if ( ! is_file( $path ) || is_link( $path ) ) {
			return new WP_Error( 'feuer_einsatz_backup_missing', sprintf( __( 'Die Sicherung %s wurde im geschützten Speicher nicht gefunden.', 'feuer-einsatz' ), $basename ) );
		}
		return $path;
	}

	/**
	 * Lists snapshots, newest first, using the sidecar catalog files.
	 *
	 * @return array<int, array<string, mixed>>|WP_Error
	 */
	public static function all() {
		$dir = self::directory( 'backups' );
		if ( is_wp_error( $dir ) ) {
			return $dir;
		}
		$items = array();
		foreach ( (array) glob( $dir . '/feuer-einsatz-backup-*.zip' ) as $zip ) {
			$basename = basename( (string) $zip );
			$sidecar  = substr( (string) $zip, 0, -4 ) . '.json';
			$info     = is_file( $sidecar ) ? json_decode( (string) file_get_contents( $sidecar ), true ) : null;
			if ( ! is_array( $info ) ) {
				$info = array( 'id' => '', 'reason' => 'unknown', 'created_at' => gmdate( 'Y-m-d H:i:s', (int) filemtime( (string) $zip ) ), 'verified' => false, 'problems' => array( __( 'Katalogeintrag fehlt; prüfen Sie die Sicherung.', 'feuer-einsatz' ) ) );
			}
			$info['file'] = $basename;
			$info['size'] = (int) filesize( (string) $zip );
			$items[]      = $info;
		}
		usort( $items, static fn( $a, $b ) => strcmp( (string) $b['file'], (string) $a['file'] ) );
		return $items;
	}

	public static function write_sidecar( string $zip_path, array $info ): bool {
		$json = wp_json_encode( $info, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		return is_string( $json ) && false !== file_put_contents( substr( $zip_path, 0, -4 ) . '.json', $json, LOCK_EX );
	}

	/**
	 * Deletes old snapshots beyond the retention rules; never the newest pre-update ones that versions refer to.
	 * "Jahresabschluss" backups (reason year-end) are never deleted automatically. With the retention
	 * "gfs" automatic backups keep the newest one per day, week and month instead of a fixed count.
	 *
	 * @param array<string, mixed>|null $settings Backup settings; read when omitted.
	 */
	public static function prune( int $keep, ?array $settings = null ): void {
		$keep  = max( 3, $keep );
		$items = self::all();
		if ( is_wp_error( $items ) ) {
			return;
		}
		$settings  = $settings ?? ( class_exists( Backup_Settings::class ) ? Backup_Settings::all() : array( 'retention' => 'count' ) );
		$gfs_keep  = null;
		if ( 'gfs' === ( $settings['retention'] ?? 'count' ) ) {
			$scheduled = array_values( array_filter( $items, static fn( $i ) => 'scheduled' === (string) ( $i['reason'] ?? '' ) ) );
			$gfs_keep  = array_flip( Backup_Schedule::gfs_keep( $scheduled, $settings, function_exists( 'wp_timezone' ) ? wp_timezone() : new \DateTimeZone( 'UTC' ) ) );
		}
		$counts = array();
		foreach ( $items as $item ) {
			// Each kind ("je Art") is kept separately, so daily backups never push out "vor Datenübernahme" or manual ones.
			$group = '' !== (string) ( $item['reason'] ?? '' ) ? (string) $item['reason'] : 'regular';
			if ( 'year-end' === $group || empty( $item['file'] ) ) {
				continue;
			}
			$counts[ $group ] = ( $counts[ $group ] ?? 0 ) + 1;
			$delete = null !== $gfs_keep && 'scheduled' === $group ? ! isset( $gfs_keep[ (string) $item['file'] ] ) : $counts[ $group ] > $keep;
			if ( $delete ) {
				$path = self::snapshot_path( (string) $item['file'] );
				if ( ! is_wp_error( $path ) ) {
					@unlink( $path );
					@unlink( substr( $path, 0, -4 ) . '.json' );
				}
			}
		}
	}

	/** Recursively removes a directory created by this module. */
	public static function remove_tree( string $directory ): void {
		if ( ! is_dir( $directory ) || is_link( $directory ) ) {
			return;
		}
		$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $directory, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $iterator as $item ) {
			$item->isDir() && ! $item->isLink() ? @rmdir( $item->getPathname() ) : @unlink( $item->getPathname() );
		}
		@rmdir( $directory );
	}
}
