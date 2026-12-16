<?php
/**
 * "Logs": background jobs and the protocols of restores, external copies and erasures in one place.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Side menu entry "Logs" with one tab per protocol.
 */
final class Logs_Page {

	public const PAGE = 'feuer-einsatz-logs';

	/** The former stand-alone job screen opens as the first tab. */
	private const JOBS_PAGE = 'feuer-einsatz-jobs';

	public static function register(): void {
		add_action( 'admin_init', array( self::class, 'redirect_jobs' ), 1 );
	}

	public static function tabs(): array {
		return array(
			'jobs'      => __( 'Hintergrundaufgaben', 'feuer-einsatz' ),
			'restores'  => __( 'Wiederherstellungen', 'feuer-einsatz' ),
			'transfers' => __( 'Externe Kopien', 'feuer-einsatz' ),
			'erasures'  => __( 'Datenlöschungen', 'feuer-einsatz' ),
		);
	}

	public static function url( string $tab = 'jobs', array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => self::PAGE, 'tab' => $tab ), $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * Links and handlers that still point at the job screen land on Logs › Hintergrundaufgaben,
	 * with their message arguments.
	 */
	public static function redirect_jobs(): void {
		global $plugin_page;
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) : 'GET';
		if ( 'GET' !== $method || self::JOBS_PAGE !== $plugin_page || wp_doing_ajax() ) {
			return;
		}
		$args = array();
		foreach ( $_GET as $key => $value ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( is_scalar( $value ) && 'page' !== $key ) {
				$args[ sanitize_key( (string) $key ) ] = sanitize_text_field( wp_unslash( (string) $value ) );
			}
		}
		wp_safe_redirect( self::url( 'jobs', $args ) );
		exit;
	}

	private static function current_tab(): string {
		$tab = isset( $_GET['tab'] ) && is_scalar( $_GET['tab'] ) ? sanitize_key( wp_unslash( (string) $_GET['tab'] ) ) : 'jobs'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return isset( self::tabs()[ $tab ] ) ? $tab : 'jobs';
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sie dürfen die Logs nicht öffnen.', 'feuer-einsatz' ), 403 );
		}
		$current = self::current_tab();
		$tabs    = array();
		foreach ( self::tabs() as $key => $label ) {
			$tabs[ $key ] = array( 'label' => $label, 'url' => self::url( $key ) );
		}
		echo '<div class="wrap feuer-einsatz-logs">';
		Admin_Ui::page_header(
			__( 'Logs', 'feuer-einsatz' ),
			array(
				'lead'       => __( 'Was im Hintergrund lief, was wiederhergestellt, extern kopiert oder auf Anfrage gelöscht wurde.', 'feuer-einsatz' ),
				'tabs'       => $tabs,
				'current'    => $current,
				'tabs_label' => __( 'Bereiche der Logs', 'feuer-einsatz' ),
			)
		);
		echo '<section class="feuer-einsatz-section">';
		match ( $current ) {
			'jobs'      => \FeuerEinsatz\Jobs\Jobs_Admin::render_body(),
			'restores'  => \FeuerEinsatz\Backup\Backup_Admin::render_history(),
			'transfers' => self::render_transfers(),
			'erasures'  => \FeuerEinsatz\Privacy\Privacy_Admin::render_log(),
		};
		echo '</section></div>';
	}

	private static function render_transfers(): void {
		echo '<h2>' . esc_html__( 'Externe Kopien und Kalender', 'feuer-einsatz' ) . '</h2>';
		\FeuerEinsatz\Sync\Remote_Admin::render_log();
		echo '<p class="description"><a href="' . esc_url( System_Checks::settings_url( 'integration' ) ) . '">' . esc_html__( 'Ziele und Zugänge einstellen', 'feuer-einsatz' ) . '</a></p>';
	}
}
