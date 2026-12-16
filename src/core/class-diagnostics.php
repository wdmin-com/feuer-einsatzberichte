<?php
/**
 * Read-only checks for the current WordPress installation.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Core;

use FeuerEinsatz\Infrastructure\Schema;
use FeuerEinsatz\People\Mannschaft_Reader;
use FeuerEinsatz\Media\Path_Policy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shows installation problems without changing site data.
 */
final class Diagnostics {
	/** Stand-alone page; the settings page shows render_section() in its System tab. */
	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sie dürfen die Diagnose von Feuer Einsatzberichte nicht öffnen.', 'feuer-einsatz' ) );
		}
		echo '<div class="wrap">';
		\FeuerEinsatz\Admin\Admin_Ui::page_header( __( 'Diagnose', 'feuer-einsatz' ) );
		self::render_section();
		echo '</div>';
	}

	/**
	 * All read-only checks in two compact tables. Changes no data.
	 */
	public static function render_section(): void {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		echo '<p>' . esc_html__( 'Diese Prüfungen lesen nur den aktuellen Zustand und ändern keine Daten.', 'feuer-einsatz' ) . '</p>';
		echo '<h2>' . esc_html__( 'Prüfungen', 'feuer-einsatz' ) . '</h2><table class="widefat striped feuer-einsatz-status-table"><thead><tr><th scope="col">' . esc_html__( 'Bereich', 'feuer-einsatz' ) . '</th><th scope="col">' . esc_html__( 'Zustand', 'feuer-einsatz' ) . '</th><th scope="col">' . esc_html__( 'Hinweis', 'feuer-einsatz' ) . '</th></tr></thead><tbody>';
		foreach ( \FeuerEinsatz\Admin\System_Checks::all() as $check ) {
			echo '<tr><th scope="row">' . esc_html( $check['label'] ) . '</th><td>' . \FeuerEinsatz\Admin\System_Checks::badge( $check['state'] ) . '</td><td>' . esc_html( $check['text'] ); // phpcs:ignore WordPress.Security.EscapeOutput -- badge is escaped.
			if ( '' !== $check['url'] && ! str_contains( $check['url'], 'tab=system' ) ) {
				echo ' <a href="' . esc_url( $check['url'] ) . '">' . esc_html( $check['action'] ) . '</a>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';

		echo '<h2>' . esc_html__( 'Installation', 'feuer-einsatz' ) . '</h2><table class="widefat striped feuer-einsatz-status-table"><tbody>';
		$rows = array(
			__( 'Plugin-Version', 'feuer-einsatz' )   => defined( 'FEUER_EINSATZ_VERSION' ) ? FEUER_EINSATZ_VERSION : '—',
			__( 'Datenbankschema', 'feuer-einsatz' )  => (string) get_option( 'feuer_einsatz_schema_version', '—' ) . ' / ' . Schema::VERSION,
			'PHP'                                      => PHP_VERSION,
			'WordPress'                                => (string) get_bloginfo( 'version' ),
		);
		foreach ( $rows as $label => $value ) {
			echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . esc_html( $value ) . '</td></tr>';
		}
		$private_root = Path_Policy::private_root();
		echo '<tr><th scope="row">' . esc_html__( 'Geschützter Speicher', 'feuer-einsatz' ) . '</th><td>' . ( is_wp_error( $private_root ) ? '<span class="feuer-einsatz-status is-error">' . esc_html__( 'Fehler', 'feuer-einsatz' ) . '</span> ' . esc_html( $private_root->get_error_message() ) : '<code>' . esc_html( (string) $private_root ) . '</code>' ) . '</td></tr>';
		$missing = array();
		foreach ( Schema::table_names() as $table ) {
			$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
			if ( '' !== $wpdb->last_error || $found !== $table ) {
				$missing[] = $table;
			}
		}
		echo '<tr><th scope="row">' . esc_html__( 'Plugin-Tabellen', 'feuer-einsatz' ) . '</th><td>';
		if ( $missing ) {
			echo '<span class="feuer-einsatz-status is-error">' . esc_html__( 'Fehler', 'feuer-einsatz' ) . '</span> ' . esc_html( sprintf( /* translators: %s: table names */ __( 'Fehlen oder nicht lesbar: %s. Plugin nach Prüfung der Datenbankrechte erneut aktivieren; bestehende Daten werden dabei nicht gelöscht.', 'feuer-einsatz' ), implode( ', ', $missing ) ) );
		} else {
			echo '<span class="feuer-einsatz-status is-ok">' . esc_html__( 'In Ordnung', 'feuer-einsatz' ) . '</span> ' . esc_html( sprintf( /* translators: %d: number of tables */ __( 'Alle %d Tabellen vorhanden.', 'feuer-einsatz' ), count( Schema::table_names() ) ) );
		}
		echo '</td></tr></tbody></table>';
	}
}
