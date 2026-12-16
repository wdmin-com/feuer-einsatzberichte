<?php
/**
 * Keeps copies of installed plugin versions and switches back to one.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Backup;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Version_Store {
	public const ROLLBACK_FLAG = 'feuer_einsatz_version_rollback';

	/**
	 * Zips the currently installed plugin code.
	 *
	 * @return array<string, mixed>|WP_Error Catalog entry.
	 */
	public function save_current( string $snapshot_file = '', string $keep_file = '' ) {
		$dir = Backup_Store::directory( 'versions' );
		if ( is_wp_error( $dir ) ) {
			return $dir;
		}
		Snapshot_Writer::protect_directory( $dir );
		$source  = rtrim( FEUER_EINSATZ_DIR, '/\\' );
		$version = defined( 'FEUER_EINSATZ_VERSION' ) ? FEUER_EINSATZ_VERSION : '0';
		$name    = 'feuer-einsatz-code-' . preg_replace( '/[^A-Za-z0-9.-]/', '-', $version ) . '-' . gmdate( 'Ymd-His' ) . '-' . substr( md5( uniqid( '', true ) ), 0, 6 ) . '.zip'; // Unique even for two copies in the same second.
		$path    = $dir . '/' . $name;
		$zip     = new \ZipArchive();
		if ( true !== $zip->open( $path . '.part', \ZipArchive::CREATE | \ZipArchive::EXCL ) ) {
			return new WP_Error( 'feuer_einsatz_version_zip_failed', __( 'Die Kopie der installierten Plugin-Version konnte nicht angelegt werden.', 'feuer-einsatz' ) );
		}
		$count    = 0;
		$folder   = self::folder();
		$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $source, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::FOLLOW_SYMLINKS ) );
		foreach ( $iterator as $file ) {
			if ( ! $file->isFile() ) {
				continue;
			}
			$relative = ltrim( str_replace( '\\', '/', substr( $file->getPathname(), strlen( $source ) ) ), '/' );
			if ( str_starts_with( $relative, '.git/' ) || str_starts_with( $relative, 'dist/' ) ) {
				continue;
			}
			if ( ! $zip->addFile( $file->getPathname(), $folder . '/' . $relative ) ) {
				$zip->close();
				@unlink( $path . '.part' );
				return new WP_Error( 'feuer_einsatz_version_zip_failed', sprintf( __( 'Die Datei %s konnte nicht in die Versionskopie aufgenommen werden.', 'feuer-einsatz' ), $relative ) );
			}
			++$count;
		}
		if ( ! $zip->close() || $count < 2 || ! rename( $path . '.part', $path ) ) {
			@unlink( $path . '.part' );
			return new WP_Error( 'feuer_einsatz_version_zip_failed', __( 'Die Kopie der installierten Plugin-Version ist unvollständig.', 'feuer-einsatz' ) );
		}
		$entry = array( 'file' => $name, 'version' => $version, 'created_at' => gmdate( 'Y-m-d H:i:s' ), 'files' => $count, 'sha256' => (string) hash_file( 'sha256', $path ), 'snapshot' => $snapshot_file );
		file_put_contents( substr( $path, 0, -4 ) . '.json', (string) wp_json_encode( $entry, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
		$this->prune( 5, $keep_file );
		return $entry;
	}

	/** @return array<int, array<string, mixed>> */
	public function all(): array {
		$dir = Backup_Store::directory( 'versions' );
		if ( is_wp_error( $dir ) ) {
			return array();
		}
		$items = array();
		foreach ( (array) glob( $dir . '/feuer-einsatz-code-*.json' ) as $json ) {
			$info = json_decode( (string) file_get_contents( (string) $json ), true );
			if ( is_array( $info ) && is_file( $dir . '/' . ( $info['file'] ?? '' ) ) ) {
				$items[] = $info;
			}
		}
		usort( $items, static fn( $a, $b ) => strcmp( (string) $b['created_at'], (string) $a['created_at'] ) );
		return $items;
	}

	private function prune( int $keep, string $keep_file = '' ): void {
		$dir = Backup_Store::directory( 'versions' );
		if ( is_wp_error( $dir ) ) {
			return;
		}
		foreach ( array_slice( $this->all(), $keep ) as $old ) {
			if ( '' !== $keep_file && $old['file'] === $keep_file ) {
				continue; // The version being switched to must survive.
			}
			@unlink( $dir . '/' . $old['file'] );
			@unlink( $dir . '/' . substr( (string) $old['file'], 0, -4 ) . '.json' );
		}
	}

	/**
	 * Returns to a saved version: first the data snapshot taken before the
	 * update that replaced it, then the code.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public function rollback( string $file, bool $with_data = true ) {
		$entry = null;
		foreach ( $this->all() as $item ) {
			if ( $item['file'] === $file ) {
				$entry = $item;
			}
		}
		if ( null === $entry ) {
			return new WP_Error( 'feuer_einsatz_version_unknown', __( 'Diese Plugin-Version ist nicht im geschützten Speicher vorhanden.', 'feuer-einsatz' ) );
		}
		$plugin_dir = rtrim( FEUER_EINSATZ_DIR, '/\\' );
		if ( is_link( $plugin_dir ) ) {
			return new WP_Error( 'feuer_einsatz_version_symlink', __( 'Das Plugin ist über einen symbolischen Link installiert. Ein automatischer Versionswechsel ist dann nicht möglich; tauschen Sie die Dateien manuell aus.', 'feuer-einsatz' ) );
		}
		$dir     = Backup_Store::directory( 'versions' );
		$zip     = new \ZipArchive();
		if ( is_wp_error( $dir ) || true !== $zip->open( $dir . '/' . $file, \ZipArchive::RDONLY ) || ! hash_equals( (string) $entry['sha256'], (string) hash_file( 'sha256', $dir . '/' . $file ) ) ) {
			return new WP_Error( 'feuer_einsatz_version_corrupt', __( 'Die gespeicherte Plugin-Version ist beschädigt und wird nicht verwendet.', 'feuer-einsatz' ) );
		}
		$folder = self::folder();
		$main   = $folder . '/' . basename( FEUER_EINSATZ_FILE );
		if ( false === $zip->locateName( $main ) && false !== $zip->locateName( 'feuer-einsatz/feuer-einsatz.php' ) && 'feuer-einsatz' !== $folder ) {
			$zip->close();
			return new WP_Error( 'feuer_einsatz_version_renamed', __( 'Diese Plugin-Version stammt aus der Zeit vor der Umbenennung des Plugin-Ordners in „feuer-einsatzberichte“ und kann nicht automatisch zurückgespielt werden. Laden Sie bei Bedarf das ZIP dieser Version über „Plugins › Installieren“ hoch.', 'feuer-einsatz' ) );
		}
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$name = (string) $zip->getNameIndex( $i );
			if ( ! str_starts_with( $name, $folder . '/' ) || ! Snapshot_Scope::safe_relative( $name ) ) {
				$zip->close();
				return new WP_Error( 'feuer_einsatz_version_unsafe', __( 'Die gespeicherte Plugin-Version enthält unsichere Pfade.', 'feuer-einsatz' ) );
			}
		}
		if ( false === $zip->locateName( $main ) ) {
			$zip->close();
			return new WP_Error( 'feuer_einsatz_version_incomplete', __( 'Die gespeicherte Plugin-Version enthält keine Plugin-Hauptdatei.', 'feuer-einsatz' ) );
		}
		// 1. Prepare the code first. Until the swap nothing on the site changes.
		$upgrade = WP_CONTENT_DIR . '/upgrade';
		$stamp   = gmdate( 'YmdHis' );
		$staging = $upgrade . '/feuer-einsatz-rollback-' . $stamp;
		if ( ! wp_mkdir_p( $staging ) || ! $zip->extractTo( $staging ) || ! is_file( $staging . '/' . $main ) ) {
			$zip->close();
			Backup_Store::remove_tree( $staging );
			return new WP_Error( 'feuer_einsatz_version_extract_failed', __( 'Die gespeicherte Plugin-Version konnte nicht entpackt werden. Es wurde nichts geändert.', 'feuer-einsatz' ) );
		}
		$zip->close();
		$notes = array();
		update_option( self::ROLLBACK_FLAG, array( 'started' => time(), 'to' => $entry['version'] ), false );
		// Keep the current code too, so this step can be reversed (never pruning the target version).
		$current_copy = $this->save_current( '', $file );
		if ( is_wp_error( $current_copy ) ) {
			Backup_Store::remove_tree( $staging );
			delete_option( self::ROLLBACK_FLAG );
			return $current_copy;
		}
		// 2. Data.
		$done           = null;
		$schema_version = get_option( 'feuer_einsatz_schema_version', '' );
		if ( $with_data ) {
			if ( empty( $entry['snapshot'] ) ) {
				$notes[] = __( 'Zu dieser Version gibt es keine verknüpfte Datensicherung; nur der Programmcode wurde gewechselt.', 'feuer-einsatz' );
			} else {
				$engine = new Restore_Engine();
				$plan   = $engine->plan( (string) $entry['snapshot'] );
				$done   = is_wp_error( $plan ) ? $plan : ( $plan['conflicts'] ? new WP_Error( 'feuer_einsatz_version_data_conflicts', implode( "\n", $plan['conflicts'] ) ) : $engine->apply( (string) $plan['id'], true ) );
				if ( is_wp_error( $done ) ) {
					Backup_Store::remove_tree( $staging );
					delete_option( self::ROLLBACK_FLAG );
					return new WP_Error( 'feuer_einsatz_version_data_failed', __( 'Die Daten konnten nicht auf den Stand vor dem Update zurückgesetzt werden; der Programmcode wurde nicht gewechselt.', 'feuer-einsatz' ) . ' ' . $done->get_error_message() );
				}
				$notes[] = sprintf( __( 'Daten auf den Stand der Sicherung %s zurückgesetzt (Rückgängig-ID %s).', 'feuer-einsatz' ), $entry['snapshot'], $done['id'] );
			}
		}
		// 3. Swap the code. If that fails, the data goes back too, so code and data always match.
		$old = $upgrade . '/feuer-einsatz-replaced-' . $stamp;
		$swap_error = null;
		if ( ! @rename( $plugin_dir, $old ) ) {
			$swap_error = __( 'Der aktuelle Plugin-Ordner konnte nicht ersetzt werden. Prüfen Sie die Schreibrechte von wp-content/plugins.', 'feuer-einsatz' );
		} elseif ( ! @rename( $staging . '/' . $folder, $plugin_dir ) ) {
			@rename( $old, $plugin_dir );
			$swap_error = __( 'Die ältere Plugin-Version konnte nicht eingesetzt werden; der bisherige Code wurde zurückgelegt.', 'feuer-einsatz' );
		}
		if ( null !== $swap_error ) {
			Backup_Store::remove_tree( $staging );
			delete_option( self::ROLLBACK_FLAG );
			$error = new WP_Error( 'feuer_einsatz_version_swap_failed', $swap_error );
			if ( is_array( $done ) ) {
				$undo = ( new Restore_Engine() )->rollback( (string) $done['id'], true );
				update_option( 'feuer_einsatz_schema_version', $schema_version, false ); // The current code needs its own schema number back.
				$error->add( 'feuer_einsatz_version_data_undone', is_wp_error( $undo )
					? sprintf( __( 'Die Daten konnten nicht automatisch auf den Stand vor dem Versionswechsel zurückgebracht werden. Machen Sie die Wiederherstellung %1$s auf der Seite „Sicherung“ rückgängig. Ursache: %2$s', 'feuer-einsatz' ), $done['id'], $undo->get_error_message() )
					: __( 'Die Daten wurden auf den Stand vor dem Versionswechsel zurückgebracht.', 'feuer-einsatz' ) );
			}
			return $error;
		}
		Backup_Store::remove_tree( $staging );
		Backup_Store::remove_tree( $old );
		if ( function_exists( 'opcache_reset' ) ) {
			@opcache_reset();
		}
		delete_option( self::ROLLBACK_FLAG );
		$result = array( 'version' => $entry['version'], 'previous_code' => $current_copy['file'], 'notes' => $notes );
		$history   = get_option( Restore_Engine::HISTORY_OPTION, array() );
		$history   = is_array( $history ) ? $history : array();
		$history[] = array( 'id' => 'version-' . $stamp, 'type' => 'version', 'finished_at' => gmdate( 'Y-m-d H:i:s' ), 'to' => $entry['version'], 'from' => $current_copy['version'], 'notes' => $notes, 'verified' => true );
		update_option( Restore_Engine::HISTORY_OPTION, array_slice( $history, -30 ), false );
		return $result;
	}

	/** Name of the installed plugin folder (feuer-einsatzberichte; older builds: feuer-einsatz). */
	private static function folder(): string {
		return basename( dirname( FEUER_EINSATZ_FILE ) );
	}
}
