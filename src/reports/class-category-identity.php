<?php
/**
 * Stable UUIDs for incident categories, independent of slugs and term IDs.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Reports;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Category_Identity {
	public const META_KEY = '_feuer_einsatz_uuid';

	/** @return string|WP_Error */
	public function ensure( int $term_id ) {
		$term = $term_id > 0 ? get_term( $term_id, Category_Taxonomy::NAME ) : null;
		if ( is_wp_error( $term ) ) {
			return $term;
		}
		if ( ! $term instanceof \WP_Term ) {
			return new WP_Error( 'feuer_einsatz_category_identity_missing', __( 'Die dauerhafte Kategorie-ID kann keiner gültigen Einsatzkategorie zugeordnet werden.', 'feuer-einsatz' ) );
		}
		$existing = get_term_meta( $term_id, self::META_KEY, true );
		if ( is_string( $existing ) && self::valid_uuid( $existing ) ) {
			return $existing;
		}
		if ( is_string( $existing ) && '' !== $existing ) {
			return new WP_Error( 'feuer_einsatz_category_identity_corrupt', __( 'Die Einsatzkategorie hat bereits eine ungültige dauerhafte ID. Sie wurde nicht überschrieben; prüfen Sie die Kategorie-Metadaten vor einem Export.', 'feuer-einsatz' ) );
		}
		$uuid = wp_generate_uuid4();
		$inserted = add_term_meta( $term_id, self::META_KEY, $uuid, true );
		$stored = get_term_meta( $term_id, self::META_KEY, true );
		if ( ! $inserted && is_string( $stored ) && self::valid_uuid( $stored ) ) {
			return $stored;
		}
		return $inserted && $uuid === $stored ? $uuid : new WP_Error( 'feuer_einsatz_category_identity_write_failed', __( 'Die dauerhafte Kategorie-ID konnte nicht gespeichert oder bestätigt werden. Prüfen Sie die WordPress-Datenbank und ihre Term-Metadaten; diese Kategorie darf noch nicht exportiert werden.', 'feuer-einsatz' ) );
	}

	private static function valid_uuid( string $uuid ): bool {
		return 1 === preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/iD', $uuid );
	}
}
