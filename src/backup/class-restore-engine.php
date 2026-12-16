<?php
/**
 * Full restore of a data snapshot: plan, confirmation, safety backup, staged
 * files, one database transaction, verification, journal and rollback.
 *
 * Restore replaces all Einsatzberichte data with the snapshot state, keeping
 * the original IDs and slugs (so public URLs stay the same on this site).
 * Rollback returns to the automatic safety backup taken right before the
 * restore, but leaves rows and files alone that someone changed after the
 * restore (they are listed as conflicts instead of being overwritten).
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Backup;

use FeuerEinsatz\Infrastructure\Schema;
use FeuerEinsatz\Reports\Report_Type;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Restore_Engine {
	public const HISTORY_OPTION = 'feuer_einsatz_restore_history';
	private const CHUNK         = 200;

	/* ------------------------------------------------------------------ */
	/* Plan                                                                */
	/* ------------------------------------------------------------------ */

	/**
	 * Builds and stores a restore plan for a snapshot. Nothing is changed.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public function plan( string $snapshot_file ) {
		$path = Backup_Store::snapshot_path( $snapshot_file );
		if ( is_wp_error( $path ) ) {
			return $path;
		}
		$reader = ( new Snapshot_Reader() )->open( $path, true );
		if ( is_wp_error( $reader ) ) {
			return $reader;
		}
		try {
			$plan = $this->build_plan( $reader, null );
		} catch ( \Throwable $e ) {
			$plan = new WP_Error( 'feuer_einsatz_restore_plan_exception', sprintf( __( 'Der Wiederherstellungsplan konnte nicht erstellt werden: %s', 'feuer-einsatz' ), $e->getMessage() ) );
		}
		$reader->close();
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$plan['id']       = substr( str_replace( '-', '', wp_generate_uuid4() ), 0, 12 );
		$plan['snapshot'] = $snapshot_file;
		$plan['created']  = gmdate( 'Y-m-d H:i:s' );
		unset( $plan['sets'] );
		$saved = $this->save_json( 'plan-' . $plan['id'] . '.json', $plan );
		return is_wp_error( $saved ) ? $saved : $plan;
	}

	/** @return array<string, mixed>|WP_Error */
	public function load_plan( string $plan_id ) {
		if ( 1 !== preg_match( '/^[a-f0-9]{12}$/D', $plan_id ) ) {
			return new WP_Error( 'feuer_einsatz_restore_plan_id', __( 'Die Kennung des Wiederherstellungsplans ist ungültig.', 'feuer-einsatz' ) );
		}
		return $this->load_json( 'plan-' . $plan_id . '.json' );
	}

	/**
	 * Compares snapshot and current data.
	 *
	 * @param array<string, array<string,string>>|null $guard Optional post-restore hashes (rollback):
	 *                                                         rows whose current hash differs are skipped.
	 * @return array<string, mixed>|WP_Error
	 */
	private function build_plan( Snapshot_Reader $reader, ?array $guard ) {
		global $wpdb;
		$manifest  = $reader->manifest();
		$tables    = Snapshot_Scope::tables();
		$conflicts = array();
		$warnings  = array();
		$summary   = array();
		$sets      = array();
		$digest    = hash_init( 'sha256' );

		if ( version_compare( (string) $manifest['schema_version'], Schema::VERSION, '>' ) ) {
			$conflicts[] = sprintf( __( 'Die Sicherung stammt von Datenbankschema %1$s, dieses Plugin unterstützt höchstens %2$s. Installieren Sie zuerst die passende Plugin-Version (%3$s).', 'feuer-einsatz' ), $manifest['schema_version'], Schema::VERSION, $manifest['plugin_version'] );
		}
		if ( untrailingslashit( (string) $manifest['site_url'] ) !== untrailingslashit( home_url( '/' ) ) ) {
			$warnings[] = sprintf( __( 'Die Sicherung stammt von einer anderen Adresse (%s). Die Wiederherstellung übernimmt IDs unverändert; Konflikte mit vorhandenen fremden Daten werden unten aufgeführt.', 'feuer-einsatz' ), $manifest['site_url'] );
		}
		foreach ( (array) ( $manifest['problems'] ?? array() ) as $problem ) {
			$warnings[] = __( 'Hinweis aus der Sicherung:', 'feuer-einsatz' ) . ' ' . $problem;
		}
		$engines = self::non_transactional_tables( $tables );
		if ( is_wp_error( $engines ) ) {
			return $engines;
		}
		if ( $engines ) {
			$conflicts[] = sprintf( __( 'Diese Tabellen unterstützen keine Transaktionen (nicht InnoDB): %s. Eine Wiederherstellung könnte bei einem Fehler halb geschriebene Daten hinterlassen und ist deshalb gesperrt. Stellen Sie die Tabellen auf InnoDB um (z. B. ALTER TABLE … ENGINE=InnoDB) oder fragen Sie Ihren Hoster.', 'feuer-einsatz' ), implode( ', ', $engines ) );
		}
		foreach ( array_keys( $manifest['tables'] ) as $name ) {
			if ( ! isset( $tables[ $name ] ) ) {
				$conflicts[] = sprintf( __( 'Die Sicherung enthält den unbekannten Datenbereich „%s“.', 'feuer-einsatz' ), $name );
			}
		}
		$report_titles_snapshot = array();
		foreach ( $tables as $name => $definition ) {
			$current = $this->current_state( $definition );
			if ( is_wp_error( $current ) ) {
				return $current;
			}
			hash_update( $digest, $name . ':' . self::map_digest( $current ) );
			$target = array();
			if ( isset( $manifest['tables'][ $name ] ) ) {
				$live_columns = $wpdb->get_col( "SHOW COLUMNS FROM {$definition['table']}", 0 );
				$unknown      = array_diff( (array) ( $manifest['tables'][ $name ]['columns'] ?? array() ), is_array( $live_columns ) ? $live_columns : array() );
				if ( $unknown ) {
					$conflicts[] = sprintf( __( 'Der Datenbereich „%1$s“ der Sicherung enthält Spalten, die hier fehlen: %2$s. Aktualisieren Sie zuerst das Plugin.', 'feuer-einsatz' ), $definition['label'], implode( ', ', $unknown ) );
				}
				foreach ( $reader->rows( $name ) as $row ) {
					$target[ Snapshot_Scope::row_key( $definition, $row ) ] = Snapshot_Scope::row_hash( $definition, $row );
					if ( 'posts' === $name && Report_Type::NAME === ( $row['post_type'] ?? '' ) ) {
						$report_titles_snapshot[ (string) $row['ID'] ] = true;
					}
				}
			} elseif ( null === $guard ) {
				$warnings[] = sprintf( __( 'Der Bereich „%s“ fehlt in der Sicherung (ältere Version); vorhandene Daten dieses Bereichs werden entfernt.', 'feuer-einsatz' ), $definition['label'] );
			}
			$set = array( 'insert' => array(), 'update' => array(), 'delete' => array(), 'skipped' => array() );
			$unchanged = 0;
			$keys = $current + $target;
			if ( null !== $guard ) {
				$keys += $guard[ $name ] ?? array();
			}
			foreach ( array_keys( $keys ) as $key ) {
				$key = (string) $key;
				$now = $current[ $key ] ?? null;
				$want = $target[ $key ] ?? null;
				if ( null !== $guard ) {
					$after_restore = $guard[ $name ][ $key ] ?? null;
					if ( $now !== $after_restore && $now !== $want ) {
						$set['skipped'][] = $key;
						continue;
					}
				}
				if ( $now === $want ) {
					++$unchanged;
				} elseif ( null === $now ) {
					$set['insert'][] = $key;
				} elseif ( null === $want ) {
					$set['delete'][] = $key;
				} else {
					$set['update'][] = $key;
				}
			}
			if ( $set['insert'] && in_array( $name, array( 'posts', 'postmeta', 'comments', 'commentmeta', 'terms', 'term_taxonomy', 'termmeta', 'term_relationships' ), true ) ) {
				$foreign = $this->foreign_collisions( $definition, $set['insert'] );
				if ( is_wp_error( $foreign ) ) {
					return $foreign;
				}
				if ( $foreign ) {
					$conflicts[] = sprintf( __( '%1$s: %2$d Datensätze der Sicherung haben IDs, die hier bereits von anderen WordPress-Inhalten belegt sind (z. B. %3$s). Eine Wiederherstellung würde fremde Inhalte überschreiben und ist deshalb gesperrt. Diese Sicherung passt nicht zu dieser Website.', 'feuer-einsatz' ), $definition['label'], count( $foreign ), implode( ', ', array_slice( $foreign, 0, 5 ) ) );
				}
			}
			$summary[ $name ] = array( 'label' => $definition['label'], 'insert' => count( $set['insert'] ), 'update' => count( $set['update'] ), 'delete' => count( $set['delete'] ), 'unchanged' => $unchanged, 'skipped' => count( $set['skipped'] ) );
			$sets[ $name ]    = $set;
		}
		$lost = $this->reports_lost( $manifest, $sets['posts'], $report_titles_snapshot );
		foreach ( $lost as $line ) {
			$warnings[] = $line;
		}
		$files = $this->file_plan( $reader, $manifest, $guard );
		if ( is_wp_error( $files ) ) {
			return $files;
		}
		hash_update( $digest, 'files:' . $files['digest'] );
		return array(
			'manifest'    => array_intersect_key( $manifest, array_flip( array( 'id', 'reason', 'label', 'created_at', 'plugin_version', 'schema_version', 'site_url', 'consistency' ) ) ),
			'summary'     => $summary,
			'files'       => $files['summary'],
			'conflicts'   => $conflicts,
			'warnings'    => $warnings,
			'fingerprint' => hash_final( $digest ),
			'sets'        => $sets,
			'file_sets'   => $files['sets'],
		);
	}

	/** @return array<string, string>|WP_Error key => hash of currently owned rows. */
	private function current_state( array $definition ) {
		global $wpdb;
		$order  = implode( ',', array_map( static fn( $c ) => '`' . $c . '`', $definition['pk'] ) );
		$state  = array();
		$offset = 0;
		do {
			$rows = $wpdb->get_results( "SELECT * FROM {$definition['table']} WHERE {$definition['where']} ORDER BY {$order} LIMIT 1000 OFFSET {$offset}", ARRAY_A );
			if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
				return new WP_Error( 'feuer_einsatz_restore_read_failed', sprintf( __( 'Der aktuelle Datenbestand „%1$s“ konnte nicht gelesen werden: %2$s', 'feuer-einsatz' ), $definition['label'], $wpdb->last_error ) );
			}
			foreach ( $rows as $row ) {
				$state[ Snapshot_Scope::row_key( $definition, $row ) ] = Snapshot_Scope::row_hash( $definition, $row );
			}
			$offset += 1000;
		} while ( 1000 === count( $rows ) );
		return $state;
	}

	private static function map_digest( array $map ): string {
		ksort( $map, SORT_STRING );
		$context = hash_init( 'sha256' );
		foreach ( $map as $key => $hash ) {
			hash_update( $context, $key . "\x1e" . $hash . "\n" );
		}
		return hash_final( $context );
	}

	/** Keys to insert that already exist in the table but outside of the plugin's data. */
	private function foreign_collisions( array $definition, array $keys ) {
		global $wpdb;
		$found = array();
		$pk    = $definition['pk'];
		foreach ( array_chunk( $keys, self::CHUNK ) as $chunk ) {
			$where = $this->keys_where( $pk, $chunk );
			$rows  = $wpdb->get_results( "SELECT " . implode( ',', array_map( static fn( $c ) => '`' . $c . '`', $pk ) ) . " FROM {$definition['table']} WHERE {$where}", ARRAY_A );
			if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
				return new WP_Error( 'feuer_einsatz_restore_read_failed', __( 'Die Prüfung auf belegte IDs ist fehlgeschlagen.', 'feuer-einsatz' ) );
			}
			foreach ( $rows as $row ) {
				$found[] = str_replace( "\x1f", '/', Snapshot_Scope::row_key( $definition, $row ) );
			}
		}
		return $found;
	}

	private function keys_where( array $pk, array $keys ): string {
		global $wpdb;
		if ( 1 === count( $pk ) ) {
			$values = array_map( static fn( $k ) => "'" . esc_sql( (string) $k ) . "'", $keys );
			return '`' . $pk[0] . '` IN (' . implode( ',', $values ) . ')';
		}
		$parts = array();
		foreach ( $keys as $key ) {
			$values = explode( "\x1f", (string) $key );
			$cond   = array();
			foreach ( $pk as $i => $column ) {
				$cond[] = '`' . $column . "` = '" . esc_sql( (string) ( $values[ $i ] ?? '' ) ) . "'";
			}
			$parts[] = '(' . implode( ' AND ', $cond ) . ')';
		}
		return implode( ' OR ', $parts );
	}

	/** Human readable list of reports that the restore removes or resets. */
	private function reports_lost( array $manifest, array $post_set, array $snapshot_reports ): array {
		global $wpdb;
		$lines   = array();
		$ids     = array_map( 'intval', array_merge( $post_set['delete'], $post_set['update'] ) );
		if ( ! $ids ) {
			return $lines;
		}
		$rows = array();
		foreach ( array_chunk( $ids, self::CHUNK ) as $chunk ) {
			$part = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_title, post_type, post_status, post_modified_gmt FROM {$wpdb->posts} WHERE post_type = %s AND ID IN (" . implode( ',', $chunk ) . ')', Report_Type::NAME ), ARRAY_A );
			$rows = array_merge( $rows, is_array( $part ) ? $part : array() );
		}
		$removed = array();
		$changed = array();
		foreach ( $rows as $row ) {
			if ( 'auto-draft' === $row['post_status'] ) {
				continue;
			}
			$title = '' !== (string) $row['post_title'] ? (string) $row['post_title'] : sprintf( __( '(ohne Titel, ID %d)', 'feuer-einsatz' ), (int) $row['ID'] );
			if ( ! isset( $snapshot_reports[ (string) $row['ID'] ] ) ) {
				$removed[] = $title;
			} elseif ( (string) $row['post_modified_gmt'] > (string) $manifest['created_at'] ) {
				$changed[] = $title;
			}
		}
		if ( $removed ) {
			$lines[] = sprintf( _n( '%1$d Einsatz ist nicht in der Sicherung und wird entfernt: %2$s', '%1$d Einsätze sind nicht in der Sicherung und werden entfernt: %2$s', count( $removed ), 'feuer-einsatz' ), count( $removed ), implode( '; ', array_slice( $removed, 0, 15 ) ) . ( count( $removed ) > 15 ? ' …' : '' ) );
		}
		if ( $changed ) {
			$lines[] = sprintf( _n( '%1$d Einsatz wurde nach der Sicherung geändert; diese Änderungen gehen verloren: %2$s', '%1$d Einsätze wurden nach der Sicherung geändert; diese Änderungen gehen verloren: %2$s', count( $changed ), 'feuer-einsatz' ), count( $changed ), implode( '; ', array_slice( $changed, 0, 15 ) ) . ( count( $changed ) > 15 ? ' …' : '' ) );
		}
		return $lines;
	}

	/**
	 * Compares snapshot files with the current files of the plugin.
	 *
	 * @return array{summary: array, sets: array, digest: string}|WP_Error
	 */
	private function file_plan( Snapshot_Reader $reader, array $manifest, ?array $guard ) {
		$current = $this->current_files();
		if ( is_wp_error( $current ) ) {
			return $current;
		}
		$unexpected = $this->unexpected_files( $reader, $manifest );
		if ( $unexpected ) {
			return new WP_Error( 'feuer_einsatz_restore_files_unexpected', sprintf( __( 'Die Sicherung enthält Dateien, die zu keinem Foto, Medium oder keiner Karte ihrer Daten gehören oder einen unzulässigen Dateityp haben (z. B. %s). Aus Sicherheitsgründen wird sie nicht wiederhergestellt.', 'feuer-einsatz' ), implode( ', ', array_slice( $unexpected, 0, 5 ) ) ) );
		}
		$sets    = array( 'write' => array(), 'remove' => array() );
		$summary = array( 'add' => 0, 'replace' => 0, 'remove' => 0, 'unchanged' => 0 );
		$digest  = hash_init( 'sha256' );
		foreach ( $manifest['files'] as $key => $file ) {
			$target = Snapshot_Scope::target_path( (string) $key );
			if ( is_wp_error( $target ) ) {
				return $target;
			}
			$now = is_file( $target ) ? (string) hash_file( 'sha256', $target ) : null;
			hash_update( $digest, $key . ':' . ( $now ?? '-' ) . "\n" );
			if ( $now === $file['sha256'] ) {
				++$summary['unchanged'];
				continue;
			}
			$sets['write'][] = (string) $key;
			++$summary[ null === $now ? 'add' : 'replace' ];
		}
		foreach ( $current as $key => $path ) {
			if ( isset( $manifest['files'][ $key ] ) || null !== $guard ) {
				continue;
			}
			$sha = is_file( $path ) ? (string) hash_file( 'sha256', $path ) : null;
			hash_update( $digest, $key . ':' . ( $sha ?? '-' ) . "\n" );
			if ( null !== $sha ) {
				$sets['remove'][] = (string) $key;
				++$summary['remove'];
			}
		}
		return array( 'summary' => $summary, 'sets' => $sets, 'digest' => hash_final( $digest ) );
	}

	/**
	 * Files in the snapshot that its own rows do not reference, or whose type
	 * WordPress would not accept as an upload. Such a file could place code
	 * (for example a .php file) in a public folder.
	 *
	 * @return array<int, string> Offending archive keys.
	 */
	private function unexpected_files( Snapshot_Reader $reader, array $manifest ): array {
		$media = array();
		$meta  = array();
		foreach ( $reader->rows( 'fe_media' ) as $row ) {
			$media[] = $row;
		}
		foreach ( $reader->rows( 'postmeta' ) as $row ) {
			if ( in_array( $row['meta_key'] ?? '', array( '_wp_attached_file', '_wp_attachment_metadata' ), true ) ) {
				$meta[] = $row;
			}
		}
		$allowed = Snapshot_Scope::files( $media, $meta )['files'];
		$types   = get_allowed_mime_types();
		$bad     = array();
		foreach ( array_keys( (array) $manifest['files'] ) as $key ) {
			$key = (string) $key;
			if ( 1 === preg_match( '#^public/public/maps/[0-9]+/[A-Za-z0-9._-]+\.svg$#D', $key ) ) {
				continue; // Static map images generated by the plugin.
			}
			$type = wp_check_filetype( basename( $key ), $types );
			if ( ! isset( $allowed[ $key ] ) || empty( $type['ext'] ) ) {
				$bad[] = $key;
			}
		}
		return $bad;
	}

	/**
	 * Tables of the snapshot scope that cannot roll back a transaction.
	 *
	 * @return array<int, string>|WP_Error Table names.
	 */
	private static function non_transactional_tables( array $tables ) {
		global $wpdb;
		$names        = array_values( array_unique( array_map( static fn( $d ) => $d['table'], $tables ) ) );
		$placeholders = implode( ',', array_fill( 0, count( $names ), '%s' ) );
		$rows         = $wpdb->get_results( $wpdb->prepare( "SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ({$placeholders})", ...$names ), ARRAY_A );
		if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
			return new WP_Error( 'feuer_einsatz_restore_engine_unknown', __( 'Die Speicher-Engine der Datenbanktabellen konnte nicht geprüft werden. Aus Sicherheitsgründen wird nichts wiederhergestellt.', 'feuer-einsatz' ) );
		}
		$bad = array();
		foreach ( $rows as $row ) {
			if ( 'innodb' !== strtolower( (string) $row['ENGINE'] ) ) {
				$bad[] = (string) $row['TABLE_NAME'];
			}
		}
		return $bad;
	}

	/** @return array<string, string>|WP_Error Files referenced by the current data. */
	private function current_files() {
		global $wpdb;
		$tables = Snapshot_Scope::tables();
		$media  = $wpdb->get_results( "SELECT * FROM {$tables['fe_media']['table']}", ARRAY_A );
		$meta   = $wpdb->get_results( "SELECT * FROM {$wpdb->postmeta} WHERE meta_key IN ('_wp_attached_file','_wp_attachment_metadata') AND {$tables['postmeta']['where']}", ARRAY_A );
		if ( ! is_array( $media ) || ! is_array( $meta ) || '' !== $wpdb->last_error ) {
			return new WP_Error( 'feuer_einsatz_restore_read_failed', __( 'Die aktuellen Dateizuordnungen konnten nicht gelesen werden.', 'feuer-einsatz' ) );
		}
		$scope = Snapshot_Scope::files( $media, $meta );
		return array_map( static fn( $f ) => $f['path'], $scope['files'] );
	}

	/* ------------------------------------------------------------------ */
	/* Apply                                                               */
	/* ------------------------------------------------------------------ */

	/**
	 * Executes a confirmed plan.
	 *
	 * @return array<string, mixed>|WP_Error History entry of the restore.
	 */
	public function apply( string $plan_id, bool $restore_schema_version = false ) {
		$stored = $this->load_plan( $plan_id );
		if ( is_wp_error( $stored ) ) {
			return $stored;
		}
		$lock = Backup_Store::lock( 'Wiederherstellung' );
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 );
		}
		try {
			$result = $this->apply_locked( $stored, $restore_schema_version );
		} catch ( \Throwable $e ) {
			$result = new WP_Error( 'feuer_einsatz_restore_exception', sprintf( __( 'Die Wiederherstellung wurde wegen eines unerwarteten Fehlers abgebrochen: %s', 'feuer-einsatz' ), $e->getMessage() ) );
		}
		Backup_Store::unlock( $lock );
		do_action( 'feuer_einsatz_restore_finished', $result );
		return $result;
	}

	/** @return array<string, mixed>|WP_Error */
	private function apply_locked( array $stored, bool $restore_schema_version ) {
		$path = Backup_Store::snapshot_path( (string) $stored['snapshot'] );
		if ( is_wp_error( $path ) ) {
			return $path;
		}
		$reader = ( new Snapshot_Reader() )->open( $path, true );
		if ( is_wp_error( $reader ) ) {
			return $reader;
		}
		$plan = $this->build_plan( $reader, null );
		if ( is_wp_error( $plan ) ) {
			$reader->close();
			return $plan;
		}
		if ( ! hash_equals( (string) $stored['fingerprint'], $plan['fingerprint'] ) ) {
			$reader->close();
			return new WP_Error( 'feuer_einsatz_restore_plan_stale', __( 'Seit der Erstellung des Plans wurden Einsatzdaten oder Dateien geändert. Aus Sicherheitsgründen wurde nichts wiederhergestellt. Erstellen Sie einen neuen Plan und prüfen Sie ihn erneut.', 'feuer-einsatz' ) );
		}
		if ( $plan['conflicts'] ) {
			$reader->close();
			return new WP_Error( 'feuer_einsatz_restore_conflicts', implode( "\n", $plan['conflicts'] ) );
		}
		$safety = ( new Snapshot_Writer() )->create( 'pre-restore', sprintf( 'Vor Wiederherstellung von %s', $stored['snapshot'] ), false );
		if ( is_wp_error( $safety ) ) {
			$reader->close();
			return new WP_Error( 'feuer_einsatz_restore_safety_failed', __( 'Vor der Wiederherstellung konnte keine Sicherheitskopie des aktuellen Stands erstellt werden. Es wurde nichts geändert.', 'feuer-einsatz' ) . ' ' . $safety->get_error_message() );
		}
		$restore_id = gmdate( 'Ymd-His' ) . '-' . substr( str_replace( '-', '', wp_generate_uuid4() ), 0, 6 );
		$executed   = $this->execute( $reader, $plan, $restore_id, true );
		if ( is_wp_error( $executed ) ) {
			$reader->close();
			$this->emergency_revert( $safety['file'], $executed );
			return $executed;
		}
		if ( $restore_schema_version && '' !== (string) $plan['manifest']['schema_version'] ) {
			update_option( 'feuer_einsatz_schema_version', (string) $plan['manifest']['schema_version'], false );
		} elseif ( version_compare( (string) $plan['manifest']['schema_version'], Schema::VERSION, '<' ) ) {
			try {
				Schema::install();
			} catch ( \RuntimeException $e ) {
				$executed['notes'][] = __( 'Nachträgliche Schemaaktualisierung meldete:', 'feuer-einsatz' ) . ' ' . $e->getMessage();
			}
		}
		$this->clear_caches();
		$check = $this->build_plan( $reader, null );
		$reader->close();
		$verified = ! is_wp_error( $check ) && self::plan_is_noop( $check );
		$entry = array(
			'id'               => $restore_id,
			'type'             => 'restore',
			'snapshot'         => $stored['snapshot'],
			'safety_snapshot'  => $safety['file'],
			'user'             => get_current_user_id(),
			'started_at'       => $executed['started_at'],
			'finished_at'      => gmdate( 'Y-m-d H:i:s' ),
			'summary'          => $plan['summary'],
			'files'            => $plan['files'],
			'verified'         => $verified,
			'verification'     => $verified ? __( 'Nach der Wiederherstellung stimmen alle Datensätze und Dateien mit der Sicherung überein.', 'feuer-einsatz' ) : __( 'Die Kontrolle nach der Wiederherstellung fand Abweichungen. Prüfen Sie die Daten und führen Sie bei Bedarf einen Rückgängig-Lauf aus.', 'feuer-einsatz' ),
			'notes'            => $executed['notes'],
			'rolled_back'      => false,
		);
		$this->add_history( $entry );
		return $entry;
	}

	private static function plan_is_noop( array $plan ): bool {
		foreach ( $plan['summary'] as $table ) {
			if ( $table['insert'] || $table['update'] || $table['delete'] ) {
				return false;
			}
		}
		return 0 === $plan['files']['add'] + $plan['files']['replace'] + $plan['files']['remove'];
	}

	/**
	 * Writes the planned rows in one transaction and swaps the files.
	 * Stores a journal so that the operation can be undone.
	 *
	 * @return array{started_at:string, notes:array}|WP_Error
	 */
	private function execute( Snapshot_Reader $reader, array $plan, string $restore_id, bool $journal ) {
		global $wpdb;
		$started  = gmdate( 'Y-m-d H:i:s' );
		$restores = Backup_Store::directory( 'restores' );
		if ( is_wp_error( $restores ) ) {
			return $restores;
		}
		Snapshot_Writer::protect_directory( $restores );
		$dir = $restores . '/' . $restore_id;
		if ( ! wp_mkdir_p( $dir . '/staged' ) || ! wp_mkdir_p( $dir . '/previous' ) ) {
			return new WP_Error( 'feuer_einsatz_restore_dir_failed', __( 'Der Arbeitsordner der Wiederherstellung konnte nicht angelegt werden.', 'feuer-einsatz' ) );
		}
		// 1. Stage all files first; nothing on the site changes if this fails.
		foreach ( $plan['file_sets']['write'] as $key ) {
			$staged = $reader->extract_file( $key, $dir . '/staged/' . $key );
			if ( is_wp_error( $staged ) ) {
				Backup_Store::remove_tree( $dir );
				return $staged;
			}
		}
		// 2. Database: one transaction for all tables.
		$tables  = Snapshot_Scope::tables();
		$engines = self::non_transactional_tables( $tables );
		if ( is_wp_error( $engines ) || $engines ) {
			Backup_Store::remove_tree( $dir );
			return is_wp_error( $engines ) ? $engines : new WP_Error( 'feuer_einsatz_restore_not_innodb', sprintf( __( 'Die Datenbank wurde nicht verändert: Diese Tabellen unterstützen keine Transaktionen (nicht InnoDB): %s.', 'feuer-einsatz' ), implode( ', ', $engines ) ) );
		}
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			Backup_Store::remove_tree( $dir );
			return new WP_Error( 'feuer_einsatz_restore_db_failed', __( 'Die Datenbank wurde nicht verändert: Die Transaktion konnte nicht gestartet werden.', 'feuer-einsatz' ) . ' ' . $wpdb->last_error );
		}
		$failed = null;
		foreach ( $tables as $name => $definition ) {
			$set    = $plan['sets'][ $name ];
			$remove = array_merge( $set['delete'], $set['update'] );
			foreach ( array_chunk( $remove, self::CHUNK ) as $chunk ) {
				if ( false === $wpdb->query( "DELETE FROM {$definition['table']} WHERE " . $this->keys_where( $definition['pk'], $chunk ) ) ) {
					$failed = sprintf( __( 'Löschen in „%1$s“ fehlgeschlagen: %2$s', 'feuer-einsatz' ), $definition['label'], $wpdb->last_error );
					break 2;
				}
			}
		}
		if ( null === $failed ) {
			foreach ( $tables as $name => $definition ) {
				$set  = $plan['sets'][ $name ];
				$want = array_flip( array_merge( $set['insert'], $set['update'] ) );
				if ( ! $want ) {
					continue;
				}
				$columns = $wpdb->get_col( "SHOW COLUMNS FROM {$definition['table']}", 0 );
				foreach ( $reader->rows( $name ) as $row ) {
					if ( ! isset( $want[ Snapshot_Scope::row_key( $definition, $row ) ] ) ) {
						continue;
					}
					foreach ( $definition['ignore'] as $column ) {
						unset( $row[ $column ] );
					}
					$row = array_intersect_key( $row, array_flip( (array) $columns ) );
					if ( false === $wpdb->insert( $definition['table'], $row ) ) {
						$failed = sprintf( __( 'Schreiben in „%1$s“ fehlgeschlagen: %2$s', 'feuer-einsatz' ), $definition['label'], $wpdb->last_error );
						break 2;
					}
				}
			}
		}
		if ( null === $failed ) {
			// Verify inside the transaction before committing.
			foreach ( $tables as $name => $definition ) {
				$set   = $plan['sets'][ $name ];
				$state = $this->current_state( $definition );
				if ( is_wp_error( $state ) ) {
					$failed = $state->get_error_message();
					break;
				}
				$expected = array();
				foreach ( $reader->rows( $name ) as $row ) {
					$expected[ Snapshot_Scope::row_key( $definition, $row ) ] = Snapshot_Scope::row_hash( $definition, $row );
				}
				foreach ( $set['skipped'] as $key ) {
					unset( $expected[ $key ], $state[ $key ] );
				}
				if ( self::map_digest( $expected ) !== self::map_digest( $state ) ) {
					$failed = sprintf( __( 'Die Kontrolle des Bereichs „%s“ ergab nach dem Schreiben Abweichungen.', 'feuer-einsatz' ), $definition['label'] );
					break;
				}
			}
		}
		if ( null !== $failed ) {
			$wpdb->query( 'ROLLBACK' );
			Backup_Store::remove_tree( $dir );
			return new WP_Error( 'feuer_einsatz_restore_db_failed', __( 'Die Datenbank wurde nicht verändert (Transaktion zurückgerollt).', 'feuer-einsatz' ) . ' ' . $failed );
		}
		if ( false === $wpdb->query( 'COMMIT' ) ) {
			$commit_error = $wpdb->last_error;
			$wpdb->query( 'ROLLBACK' );
			Backup_Store::remove_tree( $dir );
			return new WP_Error( 'feuer_einsatz_restore_db_failed', __( 'Die Datenbank wurde nicht verändert: Der Abschluss der Transaktion (COMMIT) ist fehlgeschlagen.', 'feuer-einsatz' ) . ' ' . $commit_error );
		}
		// 3. Files: move current versions aside, then put the staged files in place.
		$ops   = array();
		$notes = array();
		foreach ( array_merge( array_map( static fn( $k ) => array( 'write', $k ), $plan['file_sets']['write'] ), array_map( static fn( $k ) => array( 'remove', $k ), $plan['file_sets']['remove'] ) ) as [ $action, $key ] ) {
			$target = Snapshot_Scope::target_path( $key );
			if ( is_wp_error( $target ) ) {
				$notes[] = $target->get_error_message();
				continue;
			}
			$op = array( 'key' => $key, 'action' => $action, 'had_previous' => false, 'new_sha' => null );
			if ( is_file( $target ) ) {
				if ( ! self::move( $target, $dir . '/previous/' . $key ) ) {
					$this->revert_files( $ops, $dir );
					return new WP_Error( 'feuer_einsatz_restore_file_failed', sprintf( __( 'Die vorhandene Datei %s konnte nicht beiseitegelegt werden. Prüfen Sie die Dateirechte.', 'feuer-einsatz' ), $key ) );
				}
				$op['had_previous'] = true;
			}
			if ( 'write' === $action ) {
				if ( ! wp_mkdir_p( dirname( $target ) ) || ! self::move( $dir . '/staged/' . $key, $target ) ) {
					$ops[] = $op;
					$this->revert_files( $ops, $dir );
					return new WP_Error( 'feuer_einsatz_restore_file_failed', sprintf( __( 'Die Datei %s konnte nicht wiederhergestellt werden. Prüfen Sie die Dateirechte.', 'feuer-einsatz' ), $key ) );
				}
				$op['new_sha'] = (string) hash_file( 'sha256', $target );
			}
			$ops[] = $op;
		}
		if ( $journal ) {
			$after = array();
			foreach ( $tables as $name => $definition ) {
				$state = $this->current_state( $definition );
				$after[ $name ] = is_wp_error( $state ) ? array() : $state;
			}
			$saved = $this->save_json( $restore_id . '/journal.json', array( 'file_ops' => $ops, 'after' => $after ) );
			if ( is_wp_error( $saved ) ) {
				$notes[] = $saved->get_error_message();
			}
		}
		Backup_Store::remove_tree( $dir . '/staged' );
		return array( 'started_at' => $started, 'notes' => $notes );
	}

	private static function move( string $from, string $to ): bool {
		if ( ! wp_mkdir_p( dirname( $to ) ) ) {
			return false;
		}
		if ( @rename( $from, $to ) ) {
			return true;
		}
		if ( @copy( $from, $to ) && hash_file( 'sha256', $from ) === hash_file( 'sha256', $to ) ) {
			return @unlink( $from );
		}
		return false;
	}

	private function revert_files( array $ops, string $dir ): void {
		foreach ( array_reverse( $ops ) as $op ) {
			$target = Snapshot_Scope::target_path( $op['key'] );
			if ( is_wp_error( $target ) ) {
				continue;
			}
			if ( 'write' === $op['action'] && is_file( $target ) ) {
				@unlink( $target );
			}
			if ( $op['had_previous'] ) {
				self::move( $dir . '/previous/' . $op['key'], $target );
			}
		}
	}

	/** After a failed file step the database is already committed: return to the safety snapshot. */
	private function emergency_revert( string $safety_file, WP_Error $error ): void {
		if ( 'feuer_einsatz_restore_file_failed' !== $error->get_error_code() ) {
			return;
		}
		$path   = Backup_Store::snapshot_path( $safety_file );
		$reader = is_wp_error( $path ) ? $path : ( new Snapshot_Reader() )->open( $path, true );
		if ( is_wp_error( $reader ) ) {
			$error->add( 'feuer_einsatz_restore_revert_failed', __( 'Die automatische Rückkehr zum vorherigen Stand war nicht möglich. Stellen Sie die Sicherheitskopie manuell wieder her:', 'feuer-einsatz' ) . ' ' . $safety_file );
			return;
		}
		$plan = $this->build_plan( $reader, null );
		$done = is_wp_error( $plan ) ? $plan : $this->execute( $reader, $plan, 'revert-' . gmdate( 'Ymd-His' ), false );
		$reader->close();
		$this->clear_caches();
		$error->add( 'feuer_einsatz_restore_reverted', is_wp_error( $done ) ? __( 'Die automatische Rückkehr zum vorherigen Stand ist fehlgeschlagen. Stellen Sie die Sicherheitskopie manuell wieder her:', 'feuer-einsatz' ) . ' ' . $safety_file : __( 'Der vorherige Datenstand wurde automatisch aus der Sicherheitskopie zurückgeholt.', 'feuer-einsatz' ) );
	}

	private function clear_caches(): void {
		wp_cache_flush();
		delete_option( 'rewrite_rules' );
		if ( function_exists( 'clean_taxonomy_cache' ) ) {
			clean_taxonomy_cache( \FeuerEinsatz\Reports\Category_Taxonomy::NAME );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Rollback                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * Undoes a restore by returning to its safety snapshot. Rows and files that
	 * were changed after the restore are kept unless $force is true.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public function rollback( string $restore_id, bool $force = false ) {
		$history = $this->history();
		$entry   = null;
		foreach ( $history as $item ) {
			if ( ( $item['id'] ?? '' ) === $restore_id ) {
				$entry = $item;
			}
		}
		if ( null === $entry || 'restore' !== ( $entry['type'] ?? '' ) ) {
			return new WP_Error( 'feuer_einsatz_rollback_unknown', __( 'Diese Wiederherstellung ist nicht im Protokoll verzeichnet.', 'feuer-einsatz' ) );
		}
		if ( ! empty( $entry['rolled_back'] ) ) {
			return new WP_Error( 'feuer_einsatz_rollback_done', __( 'Diese Wiederherstellung wurde bereits rückgängig gemacht.', 'feuer-einsatz' ) );
		}
		$journal = $this->load_json( $restore_id . '/journal.json' );
		if ( is_wp_error( $journal ) ) {
			return $journal;
		}
		$lock = Backup_Store::lock( 'Rückgängig machen' );
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}
		try {
			$result = $this->rollback_locked( $entry, $journal, $force );
		} catch ( \Throwable $e ) {
			$result = new WP_Error( 'feuer_einsatz_rollback_exception', $e->getMessage() );
		}
		Backup_Store::unlock( $lock );
		return $result;
	}

	private function rollback_locked( array $entry, array $journal, bool $force ) {
		$path = Backup_Store::snapshot_path( (string) $entry['safety_snapshot'] );
		if ( is_wp_error( $path ) ) {
			return $path;
		}
		$reader = ( new Snapshot_Reader() )->open( $path, true );
		if ( is_wp_error( $reader ) ) {
			return $reader;
		}
		$plan = $this->build_plan( $reader, $force ? null : (array) $journal['after'] );
		if ( is_wp_error( $plan ) ) {
			$reader->close();
			return $plan;
		}
		// Files: only reverse what the restore did, and only where nobody changed the file since.
		$plan['file_sets'] = array( 'write' => array(), 'remove' => array() );
		$file_conflicts    = array();
		$manual_files      = array();
		foreach ( array_reverse( (array) $journal['file_ops'] ) as $op ) {
			$target = Snapshot_Scope::target_path( (string) $op['key'] );
			if ( is_wp_error( $target ) ) {
				continue;
			}
			$now = is_file( $target ) ? (string) hash_file( 'sha256', $target ) : null;
			if ( ! $force && $now !== $op['new_sha'] ) {
				$file_conflicts[] = $op['key'];
				continue;
			}
			$manual_files[] = $op;
		}
		$pre = ( new Snapshot_Writer() )->create( 'pre-rollback', sprintf( 'Vor Rückgängig von %s', $entry['id'] ), false );
		if ( is_wp_error( $pre ) ) {
			$reader->close();
			return $pre;
		}
		$executed = $this->execute( $reader, $plan, 'rollback-' . $entry['id'], false );
		$reader->close();
		if ( is_wp_error( $executed ) ) {
			return $executed;
		}
		$restores = Backup_Store::directory( 'restores' );
		$notes    = $executed['notes'];
		foreach ( $manual_files as $op ) {
			$target = Snapshot_Scope::target_path( (string) $op['key'] );
			if ( 'write' === $op['action'] && is_file( $target ) ) {
				@unlink( $target );
			}
			if ( $op['had_previous'] && ! is_wp_error( $restores ) && ! self::move( $restores . '/' . $entry['id'] . '/previous/' . $op['key'], $target ) ) {
				$notes[] = sprintf( __( 'Datei konnte nicht zurückgelegt werden: %s', 'feuer-einsatz' ), $op['key'] );
			}
		}
		$this->clear_caches();
		$skipped = 0;
		foreach ( $plan['summary'] as $table ) {
			$skipped += $table['skipped'];
		}
		$history = $this->history();
		foreach ( $history as &$item ) {
			if ( ( $item['id'] ?? '' ) === $entry['id'] ) {
				$item['rolled_back']    = true;
				$item['rolled_back_at'] = gmdate( 'Y-m-d H:i:s' );
			}
		}
		unset( $item );
		update_option( self::HISTORY_OPTION, $history, false );
		$result = array(
			'id'              => 'rollback-' . $entry['id'],
			'type'            => 'rollback',
			'of'              => $entry['id'],
			'safety_snapshot' => $pre['file'],
			'finished_at'     => gmdate( 'Y-m-d H:i:s' ),
			'summary'         => $plan['summary'],
			'kept_rows'       => $skipped,
			'kept_files'      => $file_conflicts,
			'notes'           => $notes,
			'verified'        => true,
		);
		$this->add_history( $result );
		return $result;
	}

	/* ------------------------------------------------------------------ */
	/* History and storage                                                 */
	/* ------------------------------------------------------------------ */

	public function history(): array {
		wp_cache_delete( self::HISTORY_OPTION, 'options' );
		$history = get_option( self::HISTORY_OPTION, array() );
		return is_array( $history ) ? $history : array();
	}

	private function add_history( array $entry ): void {
		$history   = $this->history();
		$history[] = $entry;
		update_option( self::HISTORY_OPTION, array_slice( $history, -30 ), false );
	}

	private function save_json( string $relative, array $data ) {
		$dir = Backup_Store::directory( 'restores' );
		if ( is_wp_error( $dir ) ) {
			return $dir;
		}
		$path = $dir . '/' . $relative;
		$json = wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( ! is_string( $json ) || ! wp_mkdir_p( dirname( $path ) ) || false === file_put_contents( $path, $json, LOCK_EX ) ) {
			return new WP_Error( 'feuer_einsatz_restore_save_failed', __( 'Die Wiederherstellungsdaten konnten nicht gespeichert werden. Prüfen Sie den freien Speicher.', 'feuer-einsatz' ) );
		}
		return true;
	}

	private function load_json( string $relative ) {
		$dir = Backup_Store::directory( 'restores' );
		if ( is_wp_error( $dir ) ) {
			return $dir;
		}
		$path = $dir . '/' . $relative;
		$data = is_file( $path ) ? json_decode( (string) file_get_contents( $path ), true ) : null;
		if ( ! is_array( $data ) ) {
			return new WP_Error( 'feuer_einsatz_restore_data_missing', __( 'Die gespeicherten Wiederherstellungsdaten fehlen oder sind beschädigt. Erstellen Sie den Plan neu.', 'feuer-einsatz' ) );
		}
		return $data;
	}
}
