<?php
/**
 * Creates a consistent, verified snapshot of all Einsatzberichte data.
 *
 * All database rows are read inside one InnoDB transaction
 * (START TRANSACTION WITH CONSISTENT SNAPSHOT), so changes made by other
 * requests while the backup runs are either completely in the snapshot or
 * completely absent; nothing is half-saved. Files are copied while that read
 * view is open and checked against the SHA-256 values stored in the snapshot.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Backup;

use FeuerEinsatz\Infrastructure\Schema;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Snapshot_Writer {
	public const FORMAT         = 'feuer-einsatz-snapshot';
	public const FORMAT_VERSION = 1;
	private const PAGE          = 500;

	/**
	 * @param string $reason manual|scheduled|pre-update|pre-restore|pre-rollback|cli
	 * @return array<string, mixed>|WP_Error Catalog entry of the verified snapshot.
	 */
	public function create( string $reason, string $label = '', bool $take_lock = true ) {
		if ( 1 !== preg_match( '/^[a-z-]{2,20}$/D', $reason ) ) {
			return new WP_Error( 'feuer_einsatz_backup_reason_invalid', __( 'Der Anlass der Sicherung ist ungültig.', 'feuer-einsatz' ) );
		}
		$token = '';
		if ( $take_lock ) {
			$token = Backup_Store::lock( 'Sicherung' );
			if ( is_wp_error( $token ) ) {
				return $token;
			}
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 );
		}
		try {
			$result = $this->create_unlocked( $reason, $label );
			// A file that vanished between reading the row and copying it means a concurrent delete: retry once.
			if ( is_wp_error( $result ) && 'feuer_einsatz_backup_file_vanished' === $result->get_error_code() ) {
				$result = $this->create_unlocked( $reason, $label );
			}
		} catch ( \Throwable $exception ) {
			$result = new WP_Error( 'feuer_einsatz_backup_exception', sprintf( __( 'Die Sicherung wurde wegen eines unerwarteten Fehlers abgebrochen: %s', 'feuer-einsatz' ), $exception->getMessage() ) );
		}
		if ( $take_lock ) {
			Backup_Store::unlock( $token );
		}
		if ( ! is_wp_error( $result ) ) {
			Backup_Store::prune( (int) Backup_Settings::get( 'keep_backups' ), Backup_Settings::all() );
		}
		do_action( 'feuer_einsatz_backup_finished', $result, $reason );
		return $result;
	}

	/** @return array<string, mixed>|WP_Error */
	private function create_unlocked( string $reason, string $label ) {
		global $wpdb;
		$backups = Backup_Store::directory( 'backups' );
		$workdir = Backup_Store::directory( 'backups/work' );
		if ( is_wp_error( $backups ) ) {
			return $backups;
		}
		if ( is_wp_error( $workdir ) ) {
			return $workdir;
		}
		self::protect_directory( $backups );
		$id       = substr( str_replace( '-', '', wp_generate_uuid4() ), 0, 8 );
		$created  = gmdate( 'Y-m-d H:i:s' );
		$basename = 'feuer-einsatz-backup-' . gmdate( 'Ymd-His' ) . '-' . $reason . '-' . $id . '.zip';
		$work     = $workdir . '/' . $id;
		if ( ! wp_mkdir_p( $work . '/db' ) || ! wp_mkdir_p( $work . '/files' ) ) {
			return new WP_Error( 'feuer_einsatz_backup_work_failed', __( 'Der Arbeitsordner der Sicherung konnte nicht angelegt werden. Prüfen Sie Schreibrechte und freien Speicherplatz.', 'feuer-einsatz' ) );
		}
		$tables      = Snapshot_Scope::tables();
		$transaction = $this->all_innodb( $tables );
		if ( is_wp_error( $transaction ) ) {
			Backup_Store::remove_tree( $work );
			return $transaction;
		}
		$manifest = array(
			'format'         => self::FORMAT,
			'format_version' => self::FORMAT_VERSION,
			'id'             => $id,
			'reason'         => $reason,
			'label'          => $label,
			'created_at'     => $created,
			'plugin_version' => defined( 'FEUER_EINSATZ_VERSION' ) ? FEUER_EINSATZ_VERSION : '',
			'schema_version' => (string) get_option( 'feuer_einsatz_schema_version', '' ),
			'wp_version'     => (string) get_bloginfo( 'version' ),
			'site_url'       => (string) home_url( '/' ),
			'consistency'    => $transaction ? 'transaction' : 'double-read',
			'tables'         => array(),
			'files'          => array(),
			'problems'       => array(),
		);
		if ( $transaction ) {
			$wpdb->query( 'SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ' );
			if ( false === $wpdb->query( 'START TRANSACTION WITH CONSISTENT SNAPSHOT' ) ) {
				Backup_Store::remove_tree( $work );
				return new WP_Error( 'feuer_einsatz_backup_transaction_failed', __( 'Die Datenbank konnte keinen konsistenten Lesestand für die Sicherung öffnen. Prüfen Sie die Datenbankrechte.', 'feuer-einsatz' ) );
			}
		}
		$dumped = $this->dump_tables( $tables, $work, $manifest );
		$files  = is_wp_error( $dumped ) ? $dumped : $this->copy_files( $dumped, $work, $manifest );
		if ( $transaction ) {
			$wpdb->query( 'COMMIT' );
		} elseif ( ! is_wp_error( $files ) ) {
			// Without transactions: read everything a second time; any difference means data changed meanwhile.
			foreach ( $tables as $name => $definition ) {
				$again = $this->table_digest( $definition );
				if ( is_wp_error( $again ) || $again !== $manifest['tables'][ $name ]['content_sha256'] ) {
					$files = new WP_Error( 'feuer_einsatz_backup_changed', __( 'Während der Sicherung wurden Einsatzdaten geändert, und die Datenbank unterstützt keine Transaktionen (keine InnoDB-Tabellen). Die Sicherung wurde verworfen; starten Sie sie erneut, wenn niemand Daten bearbeitet.', 'feuer-einsatz' ) );
					break;
				}
			}
		}
		if ( is_wp_error( $files ) ) {
			Backup_Store::remove_tree( $work );
			return $files;
		}
		$manifest_json = wp_json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( ! is_string( $manifest_json ) || false === file_put_contents( $work . '/manifest.json', $manifest_json ) ) {
			Backup_Store::remove_tree( $work );
			return new WP_Error( 'feuer_einsatz_backup_manifest_failed', __( 'Das Inhaltsverzeichnis der Sicherung konnte nicht geschrieben werden.', 'feuer-einsatz' ) );
		}
		$zip_path = $backups . '/' . $basename;
		$packed   = $this->package( $work, $zip_path . '.part', $manifest );
		Backup_Store::remove_tree( $work );
		if ( is_wp_error( $packed ) ) {
			@unlink( $zip_path . '.part' );
			return $packed;
		}
		$verified = ( new Snapshot_Reader() )->open( $zip_path . '.part', true );
		if ( is_wp_error( $verified ) ) {
			@unlink( $zip_path . '.part' );
			return new WP_Error( 'feuer_einsatz_backup_verify_failed', __( 'Die neu erstellte Sicherung hat die Prüfung nicht bestanden und wurde verworfen:', 'feuer-einsatz' ) . ' ' . $verified->get_error_message() );
		}
		$verified->close();
		if ( ! rename( $zip_path . '.part', $zip_path ) ) {
			@unlink( $zip_path . '.part' );
			return new WP_Error( 'feuer_einsatz_backup_publish_failed', __( 'Die geprüfte Sicherung konnte nicht unter ihrem endgültigen Namen gespeichert werden.', 'feuer-einsatz' ) );
		}
		@chmod( $zip_path, 0600 );
		$entry = array(
			'id'             => $id,
			'file'           => $basename,
			'reason'         => $reason,
			'label'          => $label,
			'created_at'     => $created,
			'plugin_version' => $manifest['plugin_version'],
			'schema_version' => $manifest['schema_version'],
			'consistency'    => $manifest['consistency'],
			'counts'         => array_map( static fn( $t ) => $t['rows'], $manifest['tables'] ),
			'file_count'     => count( $manifest['files'] ),
			'problems'       => $manifest['problems'],
			'sha256'         => (string) hash_file( 'sha256', $zip_path ),
			'size'           => (int) filesize( $zip_path ),
			'verified'       => true,
			'verified_at'    => gmdate( 'Y-m-d H:i:s' ),
		);
		Backup_Store::write_sidecar( $zip_path, $entry );
		return $entry;
	}

	/**
	 * @return bool|WP_Error True when every table supports transactions.
	 */
	private function all_innodb( array $tables ) {
		global $wpdb;
		$names        = array_map( static fn( $d ) => $d['table'], $tables );
		$placeholders = implode( ',', array_fill( 0, count( $names ), '%s' ) );
		$rows         = $wpdb->get_results( $wpdb->prepare( "SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ({$placeholders})", ...array_values( $names ) ), ARRAY_A );
		if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
			return false;
		}
		if ( count( $rows ) !== count( array_unique( $names ) ) ) {
			return new WP_Error( 'feuer_einsatz_backup_tables_missing', __( 'Nicht alle Datenbanktabellen der Einsatzberichte sind vorhanden. Öffnen Sie die Diagnose und reparieren Sie das Schema, bevor Sie sichern.', 'feuer-einsatz' ) );
		}
		foreach ( $rows as $row ) {
			if ( 'innodb' !== strtolower( (string) $row['ENGINE'] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Streams every table to NDJSON.
	 *
	 * @return array{media: array<int, array>, postmeta: array<int, array>}|WP_Error
	 */
	private function dump_tables( array $tables, string $work, array &$manifest ) {
		global $wpdb;
		$keep = array( 'media' => array(), 'postmeta' => array() );
		foreach ( $tables as $name => $definition ) {
			$file   = $work . '/db/' . $name . '.ndjson';
			$handle = fopen( $file, 'wb' );
			if ( false === $handle ) {
				return new WP_Error( 'feuer_einsatz_backup_write_failed', __( 'Eine Datendatei der Sicherung konnte nicht geschrieben werden. Prüfen Sie den freien Speicherplatz.', 'feuer-einsatz' ) );
			}
			$columns = $wpdb->get_col( "SHOW COLUMNS FROM {$definition['table']}", 0 );
			$order   = implode( ',', array_map( static fn( $c ) => '`' . $c . '`', $definition['pk'] ) );
			$offset  = 0;
			$count   = 0;
			$digest  = hash_init( 'sha256' );
			do {
				$rows = $wpdb->get_results( "SELECT * FROM {$definition['table']} WHERE {$definition['where']} ORDER BY {$order} LIMIT " . self::PAGE . ' OFFSET ' . $offset, ARRAY_A );
				if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
					fclose( $handle );
					return new WP_Error( 'feuer_einsatz_backup_read_failed', sprintf( __( 'Die Tabelle „%1$s“ konnte nicht gelesen werden: %2$s', 'feuer-einsatz' ), $definition['label'], $wpdb->last_error ) );
				}
				foreach ( $rows as $row ) {
					$line = wp_json_encode( $row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
					if ( ! is_string( $line ) || false === fwrite( $handle, $line . "\n" ) ) {
						fclose( $handle );
						return new WP_Error( 'feuer_einsatz_backup_encode_failed', sprintf( __( 'Ein Datensatz aus „%s“ konnte nicht gespeichert werden (ungültige Zeichenkodierung oder voller Speicher).', 'feuer-einsatz' ), $definition['label'] ) );
					}
					hash_update( $digest, Snapshot_Scope::row_key( $definition, $row ) . "\x1e" . Snapshot_Scope::row_hash( $definition, $row ) . "\n" );
					if ( 'fe_media' === $name ) {
						$keep['media'][] = $row;
					} elseif ( 'postmeta' === $name && in_array( $row['meta_key'], array( '_wp_attached_file', '_wp_attachment_metadata' ), true ) ) {
						$keep['postmeta'][] = $row;
					}
					++$count;
				}
				$offset += self::PAGE;
				Backup_Store::heartbeat();
			} while ( count( $rows ) === self::PAGE );
			fclose( $handle );
			/** Fires after one table was written into the snapshot (used by consistency tests). */
			do_action( 'feuer_einsatz_backup_table_dumped', $name );
			$manifest['tables'][ $name ] = array( 'rows' => $count, 'columns' => is_array( $columns ) ? $columns : array(), 'sha256' => (string) hash_file( 'sha256', $file ), 'content_sha256' => hash_final( $digest ) );
		}
		return $keep;
	}

	/**
	 * Content fingerprint of everything a snapshot would contain (same row digests as the dump).
	 * Used to skip an automatic backup when nothing changed since the last one.
	 *
	 * @return string|WP_Error
	 */
	public function fingerprint() {
		$all = hash_init( 'sha256' );
		foreach ( Snapshot_Scope::tables() as $name => $definition ) {
			$digest = $this->table_digest( $definition );
			if ( is_wp_error( $digest ) ) {
				return $digest;
			}
			hash_update( $all, $name . '=' . $digest . "\n" );
		}
		return hash_final( $all );
	}

	/** Digest identical to the one built while dumping; used for the double-read check. */
	private function table_digest( array $definition ) {
		global $wpdb;
		$order  = implode( ',', array_map( static fn( $c ) => '`' . $c . '`', $definition['pk'] ) );
		$offset = 0;
		$digest = hash_init( 'sha256' );
		do {
			$rows = $wpdb->get_results( "SELECT * FROM {$definition['table']} WHERE {$definition['where']} ORDER BY {$order} LIMIT " . self::PAGE . ' OFFSET ' . $offset, ARRAY_A );
			if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
				return new WP_Error( 'feuer_einsatz_backup_read_failed', __( 'Die Kontrolllesung der Sicherung ist fehlgeschlagen.', 'feuer-einsatz' ) );
			}
			foreach ( $rows as $row ) {
				hash_update( $digest, Snapshot_Scope::row_key( $definition, $row ) . "\x1e" . Snapshot_Scope::row_hash( $definition, $row ) . "\n" );
			}
			$offset += self::PAGE;
		} while ( count( $rows ) === self::PAGE );
		return hash_final( $digest );
	}

	/** @return true|WP_Error */
	private function copy_files( array $dumped, string $work, array &$manifest ) {
		$scope = Snapshot_Scope::files( $dumped['media'], $dumped['postmeta'] );
		foreach ( $scope['problems'] as $problem ) {
			$manifest['problems'][] = $problem;
		}
		foreach ( $scope['files'] as $key => $file ) {
			Backup_Store::heartbeat();
			$source = $file['path'];
			if ( ! is_file( $source ) || is_link( $source ) ) {
				if ( '' !== $file['expected_sha256'] && $this->recently_deleted( $key ) ) {
					return new WP_Error( 'feuer_einsatz_backup_file_vanished', 'vanished' );
				}
				$manifest['problems'][] = sprintf( __( 'Datei fehlt bereits auf dem Server und ist nicht in der Sicherung: %s', 'feuer-einsatz' ), $key );
				continue;
			}
			$target = $work . '/files/' . $key;
			if ( ! wp_mkdir_p( dirname( $target ) ) || ! copy( $source, $target ) ) {
				return new WP_Error( 'feuer_einsatz_backup_copy_failed', sprintf( __( 'Die Datei %s konnte nicht in die Sicherung kopiert werden. Prüfen Sie Leserechte und freien Speicher.', 'feuer-einsatz' ), $key ) );
			}
			$sha = (string) hash_file( 'sha256', $target );
			if ( '' !== $file['expected_sha256'] && ! hash_equals( strtolower( $file['expected_sha256'] ), $sha ) ) {
				$manifest['problems'][] = sprintf( __( 'Prüfsumme der Datei %s stimmt nicht mit der Datenbank überein (Datei wurde außerhalb des Plugins verändert). Sie wurde im aktuellen Zustand gesichert.', 'feuer-einsatz' ), $key );
			}
			$manifest['files'][ $key ] = array( 'sha256' => $sha, 'size' => (int) filesize( $target ) );
		}
		return true;
	}

	/** A media row that exists in the snapshot but whose file is gone: treat as a race only once. */
	private function recently_deleted( string $key ): bool {
		static $seen = array();
		if ( isset( $seen[ $key ] ) ) {
			return false;
		}
		$seen[ $key ] = true;
		return true;
	}

	/** @return true|WP_Error */
	private function package( string $work, string $zip_path, array $manifest ) {
		if ( ! class_exists( \ZipArchive::class ) ) {
			return new WP_Error( 'feuer_einsatz_backup_zip_missing', __( 'Die PHP-Erweiterung „zip“ fehlt. Ohne sie kann keine Sicherung erstellt werden.', 'feuer-einsatz' ) );
		}
		$zip = new \ZipArchive();
		if ( true !== $zip->open( $zip_path, \ZipArchive::CREATE | \ZipArchive::EXCL ) ) {
			return new WP_Error( 'feuer_einsatz_backup_zip_open_failed', __( 'Die ZIP-Datei der Sicherung konnte nicht angelegt werden.', 'feuer-einsatz' ) );
		}
		$ok = $zip->addFile( $work . '/manifest.json', 'manifest.json' );
		foreach ( array_keys( $manifest['tables'] ) as $name ) {
			$ok = $ok && $zip->addFile( $work . '/db/' . $name . '.ndjson', 'db/' . $name . '.ndjson' );
		}
		foreach ( array_keys( $manifest['files'] ) as $key ) {
			$ok = $ok && $zip->addFile( $work . '/files/' . $key, 'files/' . $key );
			if ( $ok && preg_match( '/\.(jpe?g|png|webp|gif|zip)$/i', $key ) ) {
				$zip->setCompressionName( 'files/' . $key, \ZipArchive::CM_STORE );
			}
		}
		Backup_Store::heartbeat();
		if ( ! $ok || ! $zip->close() ) {
			return new WP_Error( 'feuer_einsatz_backup_zip_write_failed', __( 'Die ZIP-Datei der Sicherung konnte nicht vollständig geschrieben werden. Prüfen Sie den freien Speicherplatz.', 'feuer-einsatz' ) );
		}
		return true;
	}

	public static function protect_directory( string $directory ): void {
		if ( ! is_file( $directory . '/.htaccess' ) ) {
			@file_put_contents( $directory . '/.htaccess', "Require all denied\nDeny from all\n" );
		}
		if ( ! is_file( $directory . '/index.php' ) ) {
			@file_put_contents( $directory . '/index.php', "<?php\n// Silence.\n" );
		}
	}
}
