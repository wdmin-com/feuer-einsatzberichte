<?php
/**
 * Plugin Name: Feuer Einsatzberichte
 * Plugin URI: https://wdmin.com/
 * Description: Einsatzberichte mit Karten, Mannschaftsanbindung und geprüften Archiven.
 * Version: 3.5.1
 * Requires at least: 7.1.5
 * Requires PHP: 8.3
 * Author: Walter Färber
 * Author URI: https://wdmin.com/
 * Text Domain: feuer-einsatz
 * Update URI: https://wdmin.com/
 *
 * @package FeuerEinsatz
 * @author  Walter Färber <https://wdmin.com/>
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// A second copy (e.g. the former folder "feuer-einsatz" next to "feuer-einsatzberichte") must not load twice.
if ( defined( 'FEUER_EINSATZ_VERSION' ) ) {
	add_action( 'admin_notices', static function (): void {
		if ( current_user_can( 'activate_plugins' ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Feuer Einsatzberichte ist zweimal installiert. Deaktivieren und löschen Sie die ältere Kopie im Ordner „feuer-einsatz“; die Daten bleiben erhalten.', 'feuer-einsatz' ) . '</p></div>';
		}
	} );
	return;
}

define( 'FEUER_EINSATZ_VERSION', '3.5.1' );
define( 'FEUER_EINSATZ_FILE', __FILE__ );
define( 'FEUER_EINSATZ_DIR', plugin_dir_path( __FILE__ ) );

/**
 * Loads only classes owned by this plugin.
 *
 * @param string $class Fully qualified class name.
 * @return void
 */
if ( ! function_exists( 'feuer_einsatz_autoload' ) ) {
function feuer_einsatz_autoload( string $class ): void {
	$prefix = 'FeuerEinsatz\\';

	if ( 0 !== strpos( $class, $prefix ) ) {
		return;
	}

	$relative = substr( $class, strlen( $prefix ) );
	$parts    = explode( '\\', $relative );
	$name     = array_pop( $parts );
	$parts    = array_map( 'strtolower', $parts );
	$path     = FEUER_EINSATZ_DIR . 'src/' . ( $parts ? implode( '/', $parts ) . '/' : '' ) . 'class-' . strtolower( str_replace( '_', '-', $name ) ) . '.php';

	if ( is_file( $path ) ) {
		require_once $path;
	}
}
} // Declared at run time, so a second copy of the plugin stops at the check above instead of a fatal error.

spl_autoload_register( 'feuer_einsatz_autoload' );

/**
 * Checks the supported runtime before activation.
 *
 * @return void
 */
if ( ! function_exists( 'feuer_einsatz_activate' ) ) {
function feuer_einsatz_activate(): void {
	if ( version_compare( PHP_VERSION, '8.3', '<' ) ) {
		wp_die( esc_html__( 'Feuer Einsatzberichte benötigt PHP 8.3 oder neuer.', 'feuer-einsatz' ) );
	}

	if ( version_compare( get_bloginfo( 'version' ), '7.1.5', '<' ) ) {
		wp_die( esc_html__( 'Feuer Einsatzberichte benötigt WordPress 7.1.5 oder neuer.', 'feuer-einsatz' ) );
	}

	try {
		\FeuerEinsatz\Infrastructure\Schema::install();
		\FeuerEinsatz\Reports\Report_Type::register();
		\FeuerEinsatz\Reports\Category_Taxonomy::register();
		\FeuerEinsatz\Reports\Legacy_Routes::add_rules();
		flush_rewrite_rules();
		\FeuerEinsatz\Admin\Setup_Wizard::on_activation();
		update_option( 'feuer_einsatz_rewrite_version', \FeuerEinsatz\Reports\Legacy_Routes::VERSION, true );
	} catch ( \RuntimeException $exception ) {
		$message = sprintf(
			/* translators: %s: full database setup failure description */
			__( 'Feuer Einsatzberichte konnte nicht aktiviert werden. Ursache: %s', 'feuer-einsatz' ),
			$exception->getMessage()
		);
		wp_die( esc_html( $message ) );
	}
}
} // Declared at run time, so a second copy of the plugin stops at the check above instead of a fatal error.

register_activation_hook( FEUER_EINSATZ_FILE, 'feuer_einsatz_activate' );

add_action( 'plugins_loaded', array( \FeuerEinsatz\Core\Plugin::class, 'boot' ) );
