<?php
/**
 * Works out which form of address an old report had.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Reports;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Old plugin: "_feu_einsatz_url_scheme" = legacy → /einsaetze/{slug}/ (path in "_feu_einsatz_legacy_path");
 * any newer scheme → /einsaetze/{main keyword}/{slug}/.
 */
final class Legacy_Address {
	/**
	 * Keyword part of the old address, '' for /einsaetze/{slug}/.
	 *
	 * @param array<string, array<int, mixed>> $meta         Old meta (key => values).
	 * @param string                           $primary_slug Slug of the report's main keyword.
	 * @return string
	 */
	public static function prefix( array $meta, string $primary_slug ): string {
		$path = trim( (string) ( is_scalar( $meta['_feu_einsatz_legacy_path'][0] ?? null ) ? $meta['_feu_einsatz_legacy_path'][0] : '' ), '/' );
		if ( '' !== $path ) {
			$parts = explode( '/', $path );
			if ( Legacy_Routes::BASE === $parts[0] ) {
				array_shift( $parts );
			}
			return 2 === count( $parts ) ? sanitize_title( $parts[0] ) : '';
		}
		$scheme = strtolower( trim( (string) ( is_scalar( $meta['_feu_einsatz_url_scheme'][0] ?? null ) ? $meta['_feu_einsatz_url_scheme'][0] : '' ) ) );
		if ( '' === $scheme || 'legacy' === $scheme ) {
			return '';
		}
		return sanitize_title( $primary_slug );
	}
}
