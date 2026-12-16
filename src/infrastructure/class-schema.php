<?php
/**
 * Database schema for the plugin's own records.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Infrastructure;

use RuntimeException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Installs and verifies the first schema version.
 */
final class Schema {
	public const VERSION = '7';

	private const VERSION_OPTION = 'feuer_einsatz_schema_version';

	/** Refuse an invalid or newer schema before registering data handlers or migrating. */
	public static function assert_compatible_version(): void {
		$installed = get_option( self::VERSION_OPTION, false );
		if ( false !== $installed ) {
			if ( ( ! is_string( $installed ) && ! is_int( $installed ) ) || 1 !== preg_match( '/^(0|[1-9][0-9]*)$/D', (string) $installed ) ) {
				throw new RuntimeException( 'Die gespeicherte Version des Einsatzberichte-Datenbankschemas ist ungültig. Die Datenbank wurde nicht geändert. Prüfen Sie die Installation und stellen Sie bei Bedarf eine geprüfte Sicherung wieder her.' );
			}
			if ( version_compare( (string) $installed, self::VERSION, '>' ) ) {
				throw new RuntimeException( sprintf( 'Die gespeicherte Einsatzberichte-Datenbankversion %1$s ist neuer als die von dieser Plugin-Version unterstützte Version %2$s. Die Datenbank wurde nicht geändert. Verwenden Sie die passende neuere Plugin-Version oder stellen Sie eine geprüfte, dazu passende Sicherung wieder her.', (string) $installed, self::VERSION ) );
			}
		}
	}

	/**
	 * Creates plugin tables without removing existing data.
	 *
	 * @return void
	 * @throws RuntimeException When a table, column or unique index is missing.
	 */
	public static function install(): void {
		global $wpdb;

		self::assert_compatible_version();

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$tables          = self::table_names();
		$required        = self::required_columns();
		$unique_indexes  = self::required_unique_indexes();
		$charset_collate = $wpdb->get_charset_collate();
		$organization_table = $tables['organizations'];
		$existing_org_table = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $organization_table ) ) );
		$previous_org_columns = $existing_org_table === $organization_table ? $wpdb->get_col( "SHOW COLUMNS FROM {$organization_table}", 0 ) : array();
		$had_legacy_active = is_array( $previous_org_columns ) && in_array( 'is_active', $previous_org_columns, true ) && ! in_array( 'is_archived', $previous_org_columns, true );

		foreach ( self::statements( $tables, $charset_collate ) as $statement ) {
			dbDelta( $statement );
		}
		$number_post_column = $wpdb->get_row( "SHOW COLUMNS FROM {$tables['report_numbers']} LIKE 'post_id'", ARRAY_A );
		if ( is_array( $number_post_column ) && 'NO' === ( $number_post_column['Null'] ?? null ) && is_string( $number_post_column['Type'] ?? null ) && 1 === preg_match( '/^bigint(?:\(20\))? unsigned$/iD', $number_post_column['Type'] ) ) {
			$altered = $wpdb->query( "ALTER TABLE {$tables['report_numbers']} MODIFY post_id bigint(20) unsigned DEFAULT NULL" );
			if ( false !== $altered ) $number_post_column = $wpdb->get_row( "SHOW COLUMNS FROM {$tables['report_numbers']} LIKE 'post_id'", ARRAY_A );
		}
		if ( ! is_array( $number_post_column ) || 'YES' !== ( $number_post_column['Null'] ?? null ) || '' !== $wpdb->last_error ) {
			throw new RuntimeException( 'Die Einsatznummerntabelle erlaubt keine unabhängigen Reservierungen für gelöschte Einsätze. Die Schemaversion wurde nicht bestätigt; prüfen Sie Datenbankmigration und Serverprotokoll.' );
		}
		self::backfill_archive_keys( $tables['archives'] );

		if ( $had_legacy_active ) {
			$migrated = $wpdb->query( "UPDATE {$organization_table} SET is_archived = IF(is_active = 1, 0, 1)" );
			if ( false === $migrated ) {
				throw new RuntimeException( 'Die Statuswerte der vorhandenen Organisationen konnten nicht migriert werden. Prüfen Sie die Schreibrechte des Datenbankbenutzers für die WordPress-Datenbank und das Serverprotokoll.' );
			}
		}

		foreach ( $tables as $name => $table ) {
			$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );

			if ( $found !== $table ) {
				throw new RuntimeException( 'Eine benötigte Datenbanktabelle für Einsatzberichte fehlt und konnte nicht angelegt werden. Prüfen Sie die Verbindung zur WordPress-Datenbank sowie die Rechte des Datenbankbenutzers zum Erstellen von Tabellen.' );
			}

			$columns = $wpdb->get_col( "SHOW COLUMNS FROM {$table}", 0 );
			if ( ! is_array( $columns ) || '' !== $wpdb->last_error || array_diff( $required[ $name ], $columns ) ) {
				throw new RuntimeException( 'In einer Datenbanktabelle für Einsatzberichte fehlen benötigte Spalten. Prüfen Sie, ob das Datenbankschema vollständig aktualisiert wurde, und kontrollieren Sie das Serverprotokoll.' );
			}

			$index_rows = $wpdb->get_results( "SHOW INDEX FROM {$table}", ARRAY_A );
			if ( ! is_array( $index_rows ) || '' !== $wpdb->last_error || ! self::has_unique_indexes( $index_rows, $unique_indexes[ $name ] ) ) {
				throw new RuntimeException( 'In einer Datenbanktabelle für Einsatzberichte fehlen benötigte eindeutige Indizes. Prüfen Sie die Datenbankmigration und das Serverprotokoll, bevor Sie das Plugin erneut aktivieren.' );
			}
		}

		update_option( self::VERSION_OPTION, self::VERSION, false );
	}

	/**
	 * Gives rows created by older releases stable keys before catalog discovery.
	 * A nullable column lets dbDelta add the unique index to a populated table.
	 */
	private static function backfill_archive_keys( string $table ): void {
		global $wpdb;
		$rows = $wpdb->get_results( "SELECT uuid, file_path, file_key FROM {$table} WHERE file_key IS NULL OR file_key = ''", ARRAY_A );
		if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
			throw new RuntimeException( 'Die Schlüssel vorhandener Archive konnten nicht gelesen werden. Prüfen Sie die Datenbankmigration und das Serverprotokoll.' );
		}
		foreach ( $rows as $row ) {
			$key = hash( 'sha256', strtolower( basename( (string) $row['file_path'] ) ) );
			if ( false === $wpdb->update( $table, array( 'file_key' => $key ), array( 'uuid' => $row['uuid'] ) ) ) {
				throw new RuntimeException( 'Ein vorhandenes Archiv konnte nicht eindeutig zugeordnet werden. Prüfen Sie doppelte Dateinamen im Archivkatalog und das Serverprotokoll.' );
			}
		}
	}

	/**
	 * Returns table names for the current site's prefix.
	 *
	 * @return array<string, string>
	 */
	public static function table_names(): array {
		global $wpdb;

		return array(
			'reports'       => $wpdb->prefix . 'feuer_einsatz_reports',
			'report_numbers' => $wpdb->prefix . 'feuer_einsatz_report_numbers',
			'people'        => $wpdb->prefix . 'feuer_einsatz_people',
			'assignments'   => $wpdb->prefix . 'feuer_einsatz_assignments',
			'organizations' => $wpdb->prefix . 'feuer_einsatz_organizations',
			'media'         => $wpdb->prefix . 'feuer_einsatz_media',
			'jobs'          => $wpdb->prefix . 'feuer_einsatz_jobs',
			'archives'      => $wpdb->prefix . 'feuer_einsatz_archives',
		);
	}

	/**
	 * Defines the columns that every schema 1 table must contain.
	 *
	 * @return array<string, array<int, string>>
	 */
	private static function required_columns(): array {
		return array(
			'reports'       => array( 'post_id', 'uuid', 'origin', 'origin_id', 'created_at' ),
			'report_numbers' => array( 'number', 'post_id', 'report_uuid', 'created_at' ),
			'people'        => array( 'id', 'uuid', 'source_plugin', 'source_id', 'first_name', 'last_name', 'job_title', 'rank_title', 'function_values', 'education_values', 'lehrgang_values', 'profile_status', 'source_hash', 'last_synced_at', 'created_at', 'updated_at' ),
			'assignments'   => array( 'id', 'uuid', 'report_id', 'person_id', 'function_label', 'person_name_snapshot', 'created_at' ),
			'organizations' => array( 'id', 'uuid', 'name', 'color', 'post_link', 'is_archived', 'sort_order', 'created_at', 'updated_at' ),
			'media'         => array( 'id', 'uuid', 'report_id', 'attachment_id', 'media_role', 'original_path', 'public_path', 'original_sha256', 'public_sha256', 'original_size', 'public_size', 'status', 'created_at' ),
			'jobs'          => array( 'uuid', 'job_type', 'status', 'stage', 'progress_total', 'progress_done', 'checkpoint', 'error_message', 'owner_token', 'lease_expires_at', 'last_activity_at', 'created_at', 'updated_at' ),
			'archives'      => array( 'uuid', 'file_key', 'file_path', 'sha256', 'format_version', 'status', 'error_message', 'file_size', 'file_mtime', 'created_at', 'updated_at' ),
		);
	}

	/**
	 * Defines the unique keys required for identity and duplicate protection.
	 *
	 * @return array<string, array<string, array<int, string>>>
	 */
	private static function required_unique_indexes(): array {
		return array(
			'reports'       => array( 'PRIMARY' => array( 'post_id' ), 'uuid' => array( 'uuid' ) ),
			'report_numbers' => array( 'PRIMARY' => array( 'number' ), 'post_id' => array( 'post_id' ), 'report_uuid' => array( 'report_uuid' ) ),
			'people'        => array( 'PRIMARY' => array( 'id' ), 'uuid' => array( 'uuid' ), 'source_identity' => array( 'source_plugin', 'source_id' ) ),
			'assignments'   => array( 'PRIMARY' => array( 'id' ), 'uuid' => array( 'uuid' ), 'report_person' => array( 'report_id', 'person_id' ) ),
			'organizations' => array( 'PRIMARY' => array( 'id' ), 'uuid' => array( 'uuid' ) ),
			'media'         => array( 'PRIMARY' => array( 'id' ), 'uuid' => array( 'uuid' ) ),
			'jobs'          => array( 'PRIMARY' => array( 'uuid' ) ),
			'archives'      => array( 'PRIMARY' => array( 'uuid' ), 'file_key' => array( 'file_key' ) ),
		);
	}

	/**
	 * Confirms key names, uniqueness and ordered columns.
	 *
	 * @param array<int, array<string, mixed>>           $rows Index metadata from MySQL.
	 * @param array<string, array<int, string>> $required Expected unique indexes.
	 * @return bool
	 */
	private static function has_unique_indexes( array $rows, array $required ): bool {
		$found = array();
		foreach ( $rows as $row ) {
			if ( ! isset( $row['Key_name'], $row['Non_unique'], $row['Seq_in_index'], $row['Column_name'] ) || 0 !== (int) $row['Non_unique'] ) {
				continue;
			}

			$key = (string) $row['Key_name'];
			$found[ $key ][ (int) $row['Seq_in_index'] ] = (string) $row['Column_name'];
		}

		foreach ( $required as $key => $columns ) {
			if ( ! isset( $found[ $key ] ) ) {
				return false;
			}

			ksort( $found[ $key ] );
			if ( $columns !== array_values( $found[ $key ] ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * SQL accepted by WordPress dbDelta().
	 *
	 * @param array<string, string> $tables Table names.
	 * @param string                $charset_collate Database charset and collation.
	 * @return array<int, string>
	 */
	private static function statements( array $tables, string $charset_collate ): array {
		return array(
			"CREATE TABLE {$tables['reports']} (
				post_id bigint(20) unsigned NOT NULL,
				uuid char(36) NOT NULL,
				origin varchar(40) NOT NULL DEFAULT 'local',
				origin_id varchar(191) NOT NULL DEFAULT '',
				created_at datetime NOT NULL,
				PRIMARY KEY  (post_id),
				UNIQUE KEY uuid (uuid),
				KEY origin (origin,origin_id)
			) {$charset_collate};",
			"CREATE TABLE {$tables['report_numbers']} (
				number bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				post_id bigint(20) unsigned DEFAULT NULL,
				report_uuid char(36) NOT NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (number),
				UNIQUE KEY post_id (post_id),
				UNIQUE KEY report_uuid (report_uuid)
			) {$charset_collate};",
			"CREATE TABLE {$tables['people']} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				uuid char(36) NOT NULL,
				source_plugin varchar(40) NOT NULL DEFAULT 'local',
				source_id bigint(20) unsigned DEFAULT NULL,
				first_name varchar(150) NOT NULL DEFAULT '',
				last_name varchar(150) NOT NULL DEFAULT '',
				job_title varchar(191) NOT NULL DEFAULT '',
				rank_title varchar(191) NOT NULL DEFAULT '',
				function_values longtext NULL,
				education_values longtext NULL,
				lehrgang_values longtext NULL,
				profile_status varchar(30) NOT NULL DEFAULT 'active',
				source_hash char(64) NOT NULL DEFAULT '',
				last_synced_at datetime DEFAULT NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY uuid (uuid),
				UNIQUE KEY source_identity (source_plugin,source_id),
				KEY name (last_name,first_name)
			) {$charset_collate};",
			"CREATE TABLE {$tables['assignments']} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				uuid char(36) DEFAULT NULL,
				report_id bigint(20) unsigned NOT NULL,
				person_id bigint(20) unsigned NOT NULL,
				function_label varchar(191) NOT NULL DEFAULT 'Mannschaft',
				person_name_snapshot varchar(301) NOT NULL DEFAULT '',
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY uuid (uuid),
				UNIQUE KEY report_person (report_id,person_id),
				KEY person_id (person_id)
			) {$charset_collate};",
			"CREATE TABLE {$tables['organizations']} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				uuid char(36) NOT NULL,
				name varchar(100) NOT NULL,
				color varchar(7) NOT NULL DEFAULT '#0a4b78',
				post_link varchar(255) NOT NULL DEFAULT '',
				is_archived tinyint(1) NOT NULL DEFAULT 0,
				sort_order int(11) NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY uuid (uuid),
				KEY archived_name (is_archived,name),
				KEY archived_order (is_archived,sort_order)
			) {$charset_collate};",
			"CREATE TABLE {$tables['media']} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				uuid char(36) NOT NULL,
				report_id bigint(20) unsigned NOT NULL,
				attachment_id bigint(20) unsigned DEFAULT NULL,
				media_role varchar(30) NOT NULL,
				original_path varchar(500) NOT NULL DEFAULT '',
				public_path varchar(500) NOT NULL DEFAULT '',
				original_sha256 char(64) NOT NULL DEFAULT '',
				public_sha256 char(64) NOT NULL DEFAULT '',
				original_size bigint(20) unsigned NOT NULL DEFAULT 0,
				public_size bigint(20) unsigned NOT NULL DEFAULT 0,
				status varchar(30) NOT NULL DEFAULT 'pending',
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY uuid (uuid),
				KEY report_role (report_id,media_role),
				KEY attachment_id (attachment_id)
			) {$charset_collate};",
			"CREATE TABLE {$tables['jobs']} (
				uuid char(36) NOT NULL,
				job_type varchar(40) NOT NULL,
				status varchar(30) NOT NULL,
				stage varchar(60) NOT NULL DEFAULT '',
				progress_total bigint(20) unsigned NOT NULL DEFAULT 0,
				progress_done bigint(20) unsigned NOT NULL DEFAULT 0,
				checkpoint longtext NULL,
				error_message longtext NULL,
				owner_token char(64) NOT NULL DEFAULT '',
				lease_expires_at datetime DEFAULT NULL,
				last_activity_at datetime DEFAULT NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (uuid),
				KEY status_activity (status,last_activity_at),
				KEY lease_expires_at (lease_expires_at)
			) {$charset_collate};",
			"CREATE TABLE {$tables['archives']} (
				uuid char(36) NOT NULL,
				file_key char(64) DEFAULT NULL,
				file_path varchar(500) NOT NULL,
				sha256 char(64) NOT NULL DEFAULT '',
				format_version varchar(20) NOT NULL DEFAULT '',
				status varchar(30) NOT NULL DEFAULT 'discovered',
				error_message longtext NULL,
				file_size bigint(20) unsigned NOT NULL DEFAULT 0,
				file_mtime datetime DEFAULT NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (uuid),
				UNIQUE KEY file_key (file_key),
				KEY status_created (status,created_at)
			) {$charset_collate};",
		);
	}
}
