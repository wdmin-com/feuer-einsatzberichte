<?php
/**
 * `wp feuer-einsatz doctor`: the checks of the "Einrichtung" page on the command line.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Setup_Cli {
	/**
	 * Prints every setup and system check. Exit code 1 when a check reports an error.
	 *
	 * ## EXAMPLES
	 *
	 *     wp feuer-einsatz doctor --user=1
	 *
	 * @param array<int, string>    $args       Unused.
	 * @param array<string, string> $assoc_args Unused.
	 */
	public static function doctor( array $args = array(), array $assoc_args = array() ): void {
		$steps   = Setup_Wizard::steps();
		$checks  = Setup_Wizard::checks();
		$summary = Setup_Wizard::summary( $checks );
		$rows    = array();
		foreach ( $checks as $step => $list ) {
			foreach ( $list as $check ) {
				$rows[] = array( 'Schritt' => $steps[ $step ], 'Prüfung' => $check['label'], 'Status' => System_Checks::state_label( $check['state'] ), 'Hinweis' => $check['text'] );
			}
		}
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'Schritt', 'Prüfung', 'Status', 'Hinweis' ) );
		\WP_CLI::log( sprintf( 'Einrichtung: %d von %d Schritten erledigt.', $summary['done'], $summary['total'] ) );
		if ( $summary['errors'] > 0 ) {
			\WP_CLI::error( sprintf( '%d Schritt(e) mit Fehler.', $summary['errors'] ) );
		}
		\WP_CLI::success( 'Keine Fehler.' );
	}
}
