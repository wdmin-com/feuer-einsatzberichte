<?php
/** WP-CLI entry points for the shared archive catalog and job runner. */
namespace FeuerEinsatz\Jobs;

use FeuerEinsatz\Archives\Archive_Catalog;
use FeuerEinsatz\Archives\Archive_Export_Runner;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Cli_Command {
	/** List discovered archives. Run with --user=<administrator>. */
	public function archives( array $args, array $assoc_args ): void {
		$this->authorize();
		$catalog = new Archive_Catalog();
		$this->check( $catalog->discover() );
		$rows = $catalog->recent();
		$this->check( $rows );
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'uuid', 'file_path', 'status', 'file_size', 'format_version', 'error_message' ) );
	}

	/** List recent background jobs. Run with --user=<administrator>. */
	public function jobs( array $args, array $assoc_args ): void {
		$this->authorize();
		$rows = ( new Job_Repository() )->recent();
		$this->check( $rows );
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'uuid', 'job_type', 'status', 'stage', 'progress_done', 'progress_total', 'error_message' ) );
	}

	/** Queue a portable archive export. Run with --user=<administrator>. */
	public function export( array $args, array $assoc_args ): void {
		$this->authorize();
		$uuid = Archive_Export_Runner::queue();
		$this->check( $uuid );
		\WP_CLI::success( sprintf( 'Der Archivexport wurde eingereiht. Aufgaben-ID: %s', $uuid ) );
	}

	/**
	 * Verify an archive already registered in the catalog.
	 *
	 * ## OPTIONS
	 *
	 * <uuid>
	 * : UUID of the archive.
	 */
	public function verify( array $args, array $assoc_args ): void {
		$this->authorize();
		$result = ( new Archive_Catalog() )->verify( $args[0] ?? '' );
		$this->check( $result );
		\WP_CLI::success( sprintf( 'Das Archiv wurde geprüft. Formatversion: %s. Die Prüfsumme steht im Archivkatalog.', (string) $result['format_version'] ) );
	}

	/**
	 * Show one background job, including its complete error message.
	 *
	 * ## OPTIONS
	 *
	 * <uuid>
	 * : UUID of the job.
	 */
	public function status( array $args, array $assoc_args ): void {
		$this->authorize();
		$uuid = $args[0] ?? '';
		$row = ( new Job_Repository() )->status( $uuid );
		$this->check( $row );
		if ( null === $row ) {
			\WP_CLI::error( 'Die angegebene Aufgabe wurde nicht gefunden. Prüfen Sie die Aufgaben-ID.' );
		}
		\WP_CLI\Utils\format_items( 'table', array( $row ), array( 'uuid', 'job_type', 'status', 'stage', 'progress_done', 'progress_total', 'last_activity_at', 'error_message' ) );
	}

	/** Run one queued job batch. Run with --user=<administrator>. */
	public function run( array $args, array $assoc_args ): void {
		$this->authorize();
		$this->check( Job_Runner::run_next() );
		\WP_CLI::success( 'Die Warteschlange wurde geprüft. Den aktuellen Aufgabenstand zeigt „wp feuer-einsatz jobs“.' );
	}

	private function authorize(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			\WP_CLI::error( 'Administratorrechte fehlen. Verwenden Sie --user=<Administrator-ID>.' );
		}
	}

	private function check( $result ): void {
		if ( is_wp_error( $result ) ) {
			\WP_CLI::error( $result->get_error_code() . ': ' . implode( ' ', $result->get_error_messages() ) );
		}
	}
}
