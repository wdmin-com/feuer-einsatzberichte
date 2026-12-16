<?php
/**
 * Developer details shown wherever the plugin introduces itself.
 *
 * @package FeuerEinsatz
 * @author  Walter Färber <https://wdmin.com/>
 */

namespace FeuerEinsatz\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Single source for the developer name and website.
 */
final class Author_Info {
	public const NAME = 'Walter Färber';
	public const URL  = 'https://wdmin.com/';
	public const HOST = 'wdmin.com';

	/**
	 * Registers the footer line on the plugin's admin screens.
	 *
	 * The Plugins screen already shows name and links from the plugin header.
	 */
	public static function register(): void {
		add_filter( 'admin_footer_text', array( self::class, 'footer_text' ), 20 );
	}

	/**
	 * One line naming plugin, version and developer, e.g. for mails and footers.
	 */
	public static function credit_line(): string {
		return sprintf(
			/* translators: 1: plugin version, 2: developer name, 3: developer website */
			__( 'Feuer Einsatzberichte %1$s · Entwickelt von %2$s · %3$s', 'feuer-einsatz' ),
			FEUER_EINSATZ_VERSION,
			self::NAME,
			self::HOST
		);
	}

	/**
	 * Replaces the WordPress footer text on the plugin's own admin screens.
	 *
	 * @param string $text Default footer text.
	 */
	public static function footer_text( $text ) {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$id     = $screen ? (string) $screen->id : '';
		if ( false === strpos( $id, 'feuer-einsatz' ) && false === strpos( $id, 'feuer_einsatz' ) ) {
			return $text;
		}
		return sprintf(
			/* translators: 1: plugin version, 2: link to the developer website with the developer name, 3: link to the developer website */
			esc_html__( 'Feuer Einsatzberichte %1$s · Entwickelt von %2$s · %3$s', 'feuer-einsatz' ),
			esc_html( FEUER_EINSATZ_VERSION ),
			'<a href="' . esc_url( self::URL ) . '" target="_blank" rel="noopener">' . esc_html( self::NAME ) . '</a>',
			'<a href="' . esc_url( self::URL ) . '" target="_blank" rel="noopener">' . esc_html( self::HOST ) . '</a>'
		);
	}
}
