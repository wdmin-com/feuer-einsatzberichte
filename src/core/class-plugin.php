<?php
/**
 * Registers the small set of hooks needed on every request.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Core;

use FeuerEinsatz\Reports\Category_Taxonomy;
use FeuerEinsatz\Reports\Admin_Controller;
use FeuerEinsatz\Reports\Report_Type;
use FeuerEinsatz\People\Mannschaft_Sync;
use FeuerEinsatz\Reports\Public_Controller;
use FeuerEinsatz\Reports\Public_Api;
use FeuerEinsatz\Jobs\Job_Runner;
use FeuerEinsatz\Jobs\Jobs_Admin;
use FeuerEinsatz\Infrastructure\Schema;
use FeuerEinsatz\Maps\Maps_Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Plugin bootstrap without admin or public rendering dependencies.
 */
final class Plugin {
	/**
	 * Registers persistent WordPress identities.
	 *
	 * @return void
	 */
	public static function boot(): void {
		\FeuerEinsatz\Updates\Update_Guard::register();
		\FeuerEinsatz\Updates\Plugin_Updater::register();
		try {
			Schema::assert_compatible_version();
		} catch ( \RuntimeException $exception ) {
			if ( function_exists( 'is_admin' ) && is_admin() ) {
				add_action( 'admin_notices', static function () use ( $exception ): void {
					if ( ! current_user_can( 'manage_options' ) ) return;
					echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Einsatzberichte wurde wegen einer inkompatiblen Datenbankversion nicht gestartet.', 'feuer-einsatz' ) . '</strong> ' . esc_html( $exception->getMessage() ) . '</p></div>';
				} );
			}
			return;
		}
		add_action( 'init', array( Report_Type::class, 'register' ), 10 );
		add_action( 'init', array( Category_Taxonomy::class, 'register' ), 11 );
		\FeuerEinsatz\Reports\Legacy_Routes::register();
		Public_Controller::register();
		\FeuerEinsatz\Reports\Seo::register();
		add_action( 'rest_api_init', array( Public_Api::class, 'register' ) );
		\FeuerEinsatz\Api\Api_Rest::register();
		Job_Runner::register();
		\FeuerEinsatz\Settings\Access::register();
		\FeuerEinsatz\Backup\Backup_Scheduler::register();
		Cron_Heartbeat::register();
		Advisor::register();
		\FeuerEinsatz\Maps\Static_Map::register();
		\FeuerEinsatz\Maps\Map_Consent::register();
		\FeuerEinsatz\Remote\Remote_Sync::register();
		\FeuerEinsatz\Remote\Calendar_Sync::register();
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'feuer-einsatz', \FeuerEinsatz\Jobs\Cli_Command::class );
			\WP_CLI::add_command( 'feuer-einsatz backup', \FeuerEinsatz\Backup\Backup_Cli::class );
			\WP_CLI::add_command( 'feuer-einsatz doctor', array( \FeuerEinsatz\Admin\Setup_Cli::class, 'doctor' ) );
		}
		if ( function_exists( 'is_admin' ) && is_admin() ) {
			Admin_Controller::register();
			Jobs_Admin::register();
			Maps_Admin::register();
			\FeuerEinsatz\Ai\Ai_Admin::register();
			\FeuerEinsatz\Sync\Google_Drive_Admin::register();
			\FeuerEinsatz\Backup\Backup_Admin::register();
			\FeuerEinsatz\Archives\Legacy_Import_Admin::register();
			\FeuerEinsatz\Sync\Remote_Admin::register();
			\FeuerEinsatz\Statistics\Statistics_Admin::register();
			\FeuerEinsatz\Privacy\Privacy_Admin::register();
			\FeuerEinsatz\Settings\Settings_Page::register();
			\FeuerEinsatz\Api\Api_Keys_Admin::register();
			\FeuerEinsatz\Admin\Setup_Wizard::register();
			Author_Info::register();
			\FeuerEinsatz\Admin\Admin_Ui::register();
			\FeuerEinsatz\Admin\Logs_Page::register();
			add_action( 'admin_notices', array( \FeuerEinsatz\Backup\Backup_Scheduler::class, 'admin_notice' ) );
			add_action( 'admin_init', array( self::class, 'upgrade_schema' ) );
		}
		add_action( 'save_post_feuer_mannschaft', array( Mannschaft_Sync::class, 'on_save' ), 100, 3 );
		add_action( 'before_delete_post', array( Mannschaft_Sync::class, 'before_delete' ), 10, 1 );
		add_action( 'init', array( Mannschaft_Sync::class, 'ensure_scheduled' ), 20 );
		add_action( Mannschaft_Sync::RECONCILE_HOOK, array( Mannschaft_Sync::class, 'reconcile_batch' ) );
	}

	/**
	 * Applies additive schema upgrades before plugin admin actions use new columns.
	 */
	public static function upgrade_schema(): void {
		if ( ! current_user_can( 'manage_options' ) || get_option( 'feuer_einsatz_schema_version' ) === Schema::VERSION || get_option( \FeuerEinsatz\Backup\Version_Store::ROLLBACK_FLAG ) ) {
			return;
		}
		try {
			Schema::install();
		} catch ( \RuntimeException $exception ) {
			add_action( 'admin_notices', static function () use ( $exception ): void {
				echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Einsatzberichte: Die Datenbankaktualisierung ist fehlgeschlagen.', 'feuer-einsatz' ) . '</strong> ' . esc_html( $exception->getMessage() ) . '</p></div>';
			} );
		}
	}
}
