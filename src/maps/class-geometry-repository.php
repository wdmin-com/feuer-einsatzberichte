<?php
/**
 * Versioned, address-bound storage for real street geometry.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Maps;

use FeuerEinsatz\Reports\Report_Type;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Geometry_Repository {
	private const META_KEY = '_feuer_einsatz_street_geometry_v1';
	private const MAX_LINES = 500;
	private const MAX_POINTS = 12000;

	/**
	 * Saves independently sourced, verified real lines. No synthesized joins.
	 *
	 * @param int $report_id Report post ID.
	 * @param string $street Street name, without house number.
	 * @param string $city City name.
	 * @param array<int, mixed> $raw_lines Road segments.
	 * @param string $source A known, versioned source label.
	 * @return true|WP_Error
	 */
	public function save( int $report_id, string $street, string $city, array $raw_lines, string $source ) {
		$post = get_post( $report_id );
		if ( ! $post || Report_Type::NAME !== $post->post_type ) {
			return new WP_Error( 'feuer_einsatz_geometry_report_missing', __( 'Die Straßengeometrie konnte keinem gültigen Einsatzbericht zugeordnet werden.', 'feuer-einsatz' ) );
		}
		$address_key = self::address_key( $street, $city );
		if ( '' === $address_key || ! preg_match( '/^[a-z][a-z0-9_-]{0,59}$/D', $source ) ) {
			return new WP_Error( 'feuer_einsatz_geometry_identity_invalid', __( 'Straße, Ort oder die Version des Geodatenursprungs ist ungültig. Die bisherige Geometrie bleibt erhalten.', 'feuer-einsatz' ) );
		}
		if ( ! $raw_lines || count( $raw_lines ) > self::MAX_LINES ) {
			return new WP_Error( 'feuer_einsatz_geometry_line_count', __( 'Es wurden keine realen Straßenlinien oder mehr als 500 Linien geliefert. Die bisherige Geometrie bleibt erhalten.', 'feuer-einsatz' ) );
		}
		$normalized = Highlight_Service::apply( $raw_lines, null, array( 'mode' => 'full', 'include_pedestrian' => true ) );
		if ( is_wp_error( $normalized ) ) {
			return $normalized;
		}
		if ( count( $normalized['geometry'] ) !== count( $raw_lines ) ) {
			return new WP_Error( 'feuer_einsatz_geometry_segment_invalid', __( 'Mindestens eine gelieferte Straßenlinie ist ungültig oder hat weniger als zwei Punkte. Die bisherige Geometrie bleibt erhalten.', 'feuer-einsatz' ) );
		}
		$points = 0;
		foreach ( $normalized['geometry'] as $line ) {
			$points += count( $line['points'] );
		}
		if ( $points > self::MAX_POINTS ) {
			return new WP_Error( 'feuer_einsatz_geometry_point_count', __( 'Die Straßengeometrie enthält mehr als 12.000 Punkte. Vereinfachen Sie nur die Datendarstellung, ohne Straßenabschnitte zu erfinden.', 'feuer-einsatz' ) );
		}
		$payload = array(
			'version' => 1,
			'address_key' => $address_key,
			'source' => $source,
			'geometry' => $normalized['geometry'],
			'updated_at' => current_time( 'mysql', true ),
		);
		update_post_meta( $report_id, self::META_KEY, $payload );
		return $payload === get_post_meta( $report_id, self::META_KEY, true ) ? true : new WP_Error( 'feuer_einsatz_geometry_write_failed', __( 'Die Straßengeometrie wurde nicht vollständig in der WordPress-Datenbank gespeichert. Prüfen Sie die Schreibrechte und das Serverprotokoll; die Karte darf diese Daten nicht als aktuell ansehen.', 'feuer-einsatz' ) );
	}

	/**
	 * Reads only a valid cache for the report's current street and city.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public function get( int $report_id, string $street, string $city ) {
		$post = get_post( $report_id );
		if ( ! $post || Report_Type::NAME !== $post->post_type ) {
			return new WP_Error( 'feuer_einsatz_geometry_report_missing', __( 'Der Einsatzbericht für die Straßengeometrie wurde nicht gefunden.', 'feuer-einsatz' ) );
		}
		$expected = self::address_key( $street, $city );
		if ( '' === $expected ) {
			return new WP_Error( 'feuer_einsatz_geometry_address_missing', __( 'Straße oder Ort fehlen. Eine Straßenlinie kann ohne eindeutigen Adressbezug nicht ausgewählt werden.', 'feuer-einsatz' ) );
		}
		$payload = get_post_meta( $report_id, self::META_KEY, true );
		if ( ! is_array( $payload ) ) {
			return new WP_Error( 'feuer_einsatz_geometry_not_cached', __( 'Für diese Straße wurde noch keine überprüfte Liniengeometrie gespeichert. Ermitteln Sie die Straßengeometrie im Kartenbereich des Editors.', 'feuer-einsatz' ) );
		}
		if ( 1 !== (int) ( $payload['version'] ?? 0 ) || $expected !== ( $payload['address_key'] ?? '' ) || ! is_array( $payload['geometry'] ?? null ) ) {
			return new WP_Error( 'feuer_einsatz_geometry_stale', __( 'Die gespeicherte Straßenlinie gehört zu einer anderen Adresse oder einer unbekannten Cache-Version. Ermitteln Sie die Geometrie erneut; die alte Linie wird nicht gezeigt.', 'feuer-einsatz' ) );
		}
		$normalized = Highlight_Service::apply( $payload['geometry'], null, array( 'mode' => 'full', 'include_pedestrian' => true ) );
		if ( is_wp_error( $normalized ) || count( $normalized['geometry'] ) !== count( $payload['geometry'] ) ) {
			return new WP_Error( 'feuer_einsatz_geometry_corrupt', __( 'Die gespeicherte Straßenlinie ist beschädigt oder unvollständig. Sie wird nicht öffentlich verwendet; ermitteln Sie die Geometrie erneut.', 'feuer-einsatz' ) );
		}
		$payload['geometry'] = $normalized['geometry'];
		return $payload;
	}

	private static function address_key( string $street, string $city ): string {
		$street = trim( strtolower( remove_accents( $street ) ) );
		$city = trim( strtolower( remove_accents( $city ) ) );
		if ( '' === $street || '' === $city ) {
			return '';
		}
		return hash( 'sha256', wp_json_encode( array( preg_replace( '/\s+/u', ' ', $street ), preg_replace( '/\s+/u', ' ', $city ) ) ) );
	}
}
