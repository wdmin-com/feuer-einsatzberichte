<?php
/**
 * WP-CLI: wp feuer-einsatz backup <command>
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Backup;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Data backups, full restore, rollback and plugin version rollback.
 */
final class Backup_Cli {
	/**
	 * Create a consistent, verified backup now.
	 *
	 * ## OPTIONS
	 *
	 * [--label=<text>]
	 * : Optional note.
	 */
	public function create( array $args, array $assoc ): void {
		$this->authorize();
		$result = ( new Snapshot_Writer() )->create( 'cli', (string) ( $assoc['label'] ?? '' ) );
		$this->check( $result );
		foreach ( (array) $result['problems'] as $problem ) {
			\WP_CLI::warning( (string) $problem );
		}
		\WP_CLI::success( sprintf( 'Sicherung erstellt und geprüft: %s (%s, Konsistenz: %s)', $result['file'], size_format( (int) $result['size'] ), $result['consistency'] ) );
	}

	/**
	 * List backups.
	 *
	 * @subcommand list
	 */
	public function list_( array $args, array $assoc ): void {
		$this->authorize();
		$items = Backup_Store::all();
		$this->check( $items );
		$rows = array_map(
			static fn( $i ) => array(
				'file'       => $i['file'],
				'created_at' => $i['created_at'],
				'reason'     => $i['reason'],
				'version'    => $i['plugin_version'] ?? '',
				'reports'    => (int) ( $i['counts']['fe_reports'] ?? 0 ),
				'files'      => (int) ( $i['file_count'] ?? 0 ),
				'verified'   => ! empty( $i['verified'] ) ? 'ja' : 'nein',
			),
			$items
		);
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'file', 'created_at', 'reason', 'version', 'reports', 'files', 'verified' ) );
	}

	/**
	 * Verify every file of a backup against its checksums.
	 *
	 * <file>
	 * : Backup file name.
	 */
	public function verify( array $args, array $assoc ): void {
		$this->authorize();
		$path = Backup_Store::snapshot_path( (string) ( $args[0] ?? '' ) );
		$this->check( $path );
		$reader = ( new Snapshot_Reader() )->open( $path, true );
		$this->check( $reader );
		$reader->close();
		\WP_CLI::success( 'Die Sicherung ist vollständig und unbeschädigt.' );
	}

	/**
	 * Show what a restore would change. Changes nothing.
	 *
	 * <file>
	 * : Backup file name.
	 */
	public function plan( array $args, array $assoc ): void {
		$this->authorize();
		$plan = ( new Restore_Engine() )->plan( (string) ( $args[0] ?? '' ) );
		$this->check( $plan );
		$this->print_plan( $plan );
		\WP_CLI::log( sprintf( 'Plan-ID: %s  →  wp feuer-einsatz backup restore %s --plan=%s --yes', $plan['id'], $args[0], $plan['id'] ) );
	}

	/**
	 * Restore a backup (full replace of all Einsatzberichte data).
	 *
	 * <file>
	 * : Backup file name.
	 *
	 * [--plan=<id>]
	 * : Plan reviewed before; refused if data changed since.
	 *
	 * [--yes]
	 * : Confirm.
	 */
	public function restore( array $args, array $assoc ): void {
		$this->authorize();
		$engine = new Restore_Engine();
		if ( empty( $assoc['plan'] ) ) {
			$plan = $engine->plan( (string) ( $args[0] ?? '' ) );
			$this->check( $plan );
			$this->print_plan( $plan );
			$plan_id = $plan['id'];
		} else {
			$plan_id = (string) $assoc['plan'];
		}
		\WP_CLI::confirm( 'Alle Einsatzdaten auf den Stand dieser Sicherung setzen?', $assoc );
		$result = $engine->apply( $plan_id );
		$this->check( $result );
		\WP_CLI::success( sprintf( 'Wiederhergestellt (ID %s). %s Vorheriger Stand: %s', $result['id'], $result['verification'], $result['safety_snapshot'] ) );
	}

	/**
	 * Undo a restore.
	 *
	 * <restore-id>
	 * : ID from the restore history.
	 *
	 * [--force]
	 * : Also overwrite changes made after the restore.
	 *
	 * [--yes]
	 * : Confirm.
	 */
	public function rollback( array $args, array $assoc ): void {
		$this->authorize();
		\WP_CLI::confirm( 'Wiederherstellung rückgängig machen?', $assoc );
		$result = ( new Restore_Engine() )->rollback( (string) ( $args[0] ?? '' ), ! empty( $assoc['force'] ) );
		$this->check( $result );
		\WP_CLI::success( sprintf( 'Rückgängig gemacht. Beibehaltene spätere Änderungen: %d Datensätze, %d Dateien.', (int) $result['kept_rows'], count( (array) $result['kept_files'] ) ) );
	}

	/** Show the restore history. */
	public function history( array $args, array $assoc ): void {
		$this->authorize();
		$rows = array_map( static fn( $e ) => array( 'id' => $e['id'] ?? '', 'type' => $e['type'] ?? '', 'finished_at' => $e['finished_at'] ?? '', 'verified' => ! empty( $e['verified'] ) ? 'ja' : 'nein', 'rolled_back' => ! empty( $e['rolled_back'] ) ? 'ja' : '' ), ( new Restore_Engine() )->history() );
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'id', 'type', 'finished_at', 'verified', 'rolled_back' ) );
	}

	/** List saved plugin versions. */
	public function versions( array $args, array $assoc ): void {
		$this->authorize();
		\WP_CLI\Utils\format_items( 'table', ( new Version_Store() )->all(), array( 'file', 'version', 'created_at', 'snapshot' ) );
	}

	/**
	 * Switch back to a saved plugin version.
	 *
	 * <file>
	 * : Version file name from `versions`.
	 *
	 * [--without-data]
	 * : Keep current data; only swap the code.
	 *
	 * [--yes]
	 * : Confirm.
	 *
	 * @subcommand version-rollback
	 */
	public function version_rollback( array $args, array $assoc ): void {
		$this->authorize();
		\WP_CLI::confirm( 'Zur gespeicherten Plugin-Version zurückkehren?', $assoc );
		$result = ( new Version_Store() )->rollback( (string) ( $args[0] ?? '' ), empty( $assoc['without-data'] ) );
		$this->check( $result );
		foreach ( $result['notes'] as $note ) {
			\WP_CLI::log( (string) $note );
		}
		\WP_CLI::success( sprintf( 'Version %s ist wieder installiert. Bisheriger Code gesichert als %s.', $result['version'], $result['previous_code'] ) );
	}

	/**
	 * Take over the data of an archive of the old plugin (archive format 1 or 2).
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : Path to the ZIP archive.
	 *
	 * [--dry-run]
	 * : Only show what would be imported.
	 *
	 * [--without-media]
	 * : Do not import photos.
	 *
	 * [--hide-place]
	 * : Keep the place of every imported report hidden from the public (default: show the street as the old plugin did).
	 *
	 * [--yes]
	 * : Confirm.
	 *
	 * @subcommand legacy-import
	 */
	public function legacy_import( array $args, array $assoc ): void {
		$this->authorize();
		$file = (string) ( $args[0] ?? '' );
		$importer = new \FeuerEinsatz\Archives\Legacy_Importer();
		$summary = $importer->analyze( $file );
		$this->check( $summary );
		$rows = array();
		foreach ( $summary['counts'] as $section => $count ) $rows[] = array( 'bereich' => $section, 'anzahl' => $count );
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'bereich', 'anzahl' ) );
		\WP_CLI::log( sprintf( 'Format %d, Quelle %s; bereits übernommen: %d; im Papierkorb: %d; Fotos: %d; Kartenbilder ausgelassen: %d; Straßenverläufe: %d', $summary['format'], $summary['source_site'], $summary['already_imported'], $summary['skipped_trash'], $summary['photos'], $summary['map_images_skipped'], $summary['geometries'] ) );
		foreach ( $summary['warnings'] as $warning ) \WP_CLI::warning( (string) $warning );
		if ( ! empty( $assoc['dry-run'] ) ) return;
		\WP_CLI::confirm( 'Daten jetzt übernehmen? Vorher wird automatisch eine Sicherung erstellt.', $assoc );
		$result = ( new \FeuerEinsatz\Archives\Legacy_Importer() )->import( $file, array( 'with_media' => empty( $assoc['without-media'] ), 'public_place' => empty( $assoc['hide-place'] ) ? 'street' : 'hidden' ) );
		$this->check( $result );
		foreach ( $result['warnings'] as $warning ) \WP_CLI::warning( (string) $warning );
		\WP_CLI::success( sprintf( 'Übernommen: %s. Übersprungen: %s. Sicherung davor: %s', wp_json_encode( $result['created'] ), wp_json_encode( $result['skipped'] ), $result['snapshot'] ) );
	}

	private function print_plan( array $plan ): void {
		$rows = array();
		foreach ( $plan['summary'] as $row ) {
			$rows[] = array( 'bereich' => $row['label'], 'neu' => $row['insert'], 'ersetzt' => $row['update'], 'entfernt' => $row['delete'], 'unverändert' => $row['unchanged'] );
		}
		$rows[] = array( 'bereich' => 'Dateien', 'neu' => $plan['files']['add'], 'ersetzt' => $plan['files']['replace'], 'entfernt' => $plan['files']['remove'], 'unverändert' => $plan['files']['unchanged'] );
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'bereich', 'neu', 'ersetzt', 'entfernt', 'unverändert' ) );
		foreach ( $plan['warnings'] as $warning ) {
			\WP_CLI::warning( (string) $warning );
		}
		if ( $plan['conflicts'] ) {
			\WP_CLI::error( "Wiederherstellung gesperrt:\n" . implode( "\n", $plan['conflicts'] ) );
		}
	}

	private function authorize(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			\WP_CLI::error( 'Administratorrechte fehlen. Verwenden Sie --user=<Administrator-ID>.' );
		}
	}

	private function check( $result ): void {
		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( implode( "\n", $result->get_error_messages() ) );
		}
	}
}
