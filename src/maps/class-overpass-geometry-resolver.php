<?php
/**
 * Explicit Overpass fallback for real, city-bound street ways.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Maps;

use FeuerEinsatz\Places\Place_Service;
use FeuerEinsatz\Reports\Report_Type;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Overpass_Geometry_Resolver {
	private const DEFAULT_ENDPOINT = 'https://overpass-api.de/api/interpreter';

	/** @return true|WP_Error */
	public function resolve_for_editor( int $report_id ) {
		$post = get_post( $report_id );
		if ( ! $post || Report_Type::NAME !== $post->post_type || 'draft' !== $post->post_status || ! current_user_can( 'edit_post', $report_id ) ) {
			return new WP_Error( 'feuer_einsatz_overpass_report_invalid', __( 'Overpass kann nur für einen Entwurf mit Bearbeitungsrecht aufgerufen werden. Öffnen Sie den Entwurf erneut.', 'feuer-einsatz' ) );
		}
		$place = ( new Place_Service() )->get_private( $report_id );
		if ( is_wp_error( $place ) ) {
			return $place;
		}
		$street = trim( $place['street'] );
		$city = trim( $place['city'] );
		if ( '' === $street || '' === $city || preg_match( '/\p{N}/u', $street ) || preg_match( '/\p{N}/u', $city ) ) {
			return new WP_Error( 'feuer_einsatz_overpass_address_invalid', __( 'Für Overpass müssen Straße und Ort ohne Hausnummer gespeichert sein. Korrigieren Sie die Ortsfelder des Entwurfs.', 'feuer-einsatz' ) );
		}
		$endpoint = esc_url_raw( (string) get_option( 'feuer_einsatz_overpass_endpoint', self::DEFAULT_ENDPOINT ) );
		if ( ! str_starts_with( $endpoint, 'https://' ) || ! wp_http_validate_url( $endpoint ) ) {
			return new WP_Error( 'feuer_einsatz_overpass_endpoint_invalid', __( 'Die konfigurierte Overpass-Adresse ist keine gültige öffentliche HTTPS-URL. Prüfen Sie die Kartendienst-Einstellungen.', 'feuer-einsatz' ) );
		}
		global $wpdb;
		$lock_name = 'feuer_einsatz_overpass_' . substr( hash( 'sha256', DB_NAME . ':' . $wpdb->prefix ), 0, 20 );
		$claimed = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock_name ) );
		if ( '1' !== (string) $claimed ) {
			return new WP_Error( 'feuer_einsatz_overpass_busy', __( 'Ein weiterer Overpass-Abruf läuft bereits oder die Datenbank-Sperre ist nicht verfügbar. Versuchen Sie es später erneut.', 'feuer-einsatz' ) );
		}
		try {
			$last = (int) get_option( 'feuer_einsatz_overpass_last_request', 0 );
			if ( time() - $last < 30 ) {
				return new WP_Error( 'feuer_einsatz_overpass_cooldown', __( 'Der letzte Overpass-Abruf liegt weniger als 30 Sekunden zurück. Warten Sie vor einem weiteren Versuch, um den öffentlichen Dienst nicht zu überlasten.', 'feuer-einsatz' ) );
			}
			update_option( 'feuer_einsatz_overpass_last_request', time(), false );
			$city_literal = wp_json_encode( $city, JSON_UNESCAPED_UNICODE );
			$street_literal = wp_json_encode( $street, JSON_UNESCAPED_UNICODE );
			if ( ! is_string( $city_literal ) || ! is_string( $street_literal ) ) {
				return new WP_Error( 'feuer_einsatz_overpass_query_invalid', __( 'Straße oder Ort konnten nicht sicher für Overpass kodiert werden. Die bisherige Geometrie bleibt erhalten.', 'feuer-einsatz' ) );
			}
			$query = '[out:json][timeout:12];area["ISO3166-1"="DE"]["admin_level"="2"]->.country;area(area.country)["name"=' . $city_literal . ']["boundary"="administrative"]->.city;(way(area.city)["name"=' . $street_literal . ']["highway"];relation(area.city)["name"=' . $street_literal . ']["highway"];);out geom;';
			$response = wp_safe_remote_post( $endpoint, array( 'timeout' => 16, 'redirection' => 0, 'user-agent' => 'FeuerEinsatz/' . FEUER_EINSATZ_VERSION . ' (+' . home_url( '/' ) . ')', 'body' => array( 'data' => $query ) ) );
			if ( is_wp_error( $response ) ) {
				return new WP_Error( 'feuer_einsatz_overpass_http_failed', sprintf( __( 'Overpass konnte nicht erreicht werden: %s. Die bisherige Straßenlinie bleibt erhalten.', 'feuer-einsatz' ), $response->get_error_message() ) );
			}
			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( 200 !== $code ) {
				return new WP_Error( 'feuer_einsatz_overpass_http_status', sprintf( __( 'Overpass antwortete mit HTTP %d. Bei 429 oder 504 warten Sie vor dem nächsten Versuch; die bisherige Geometrie bleibt erhalten.', 'feuer-einsatz' ), $code ) );
			}
			$body = wp_remote_retrieve_body( $response );
			if ( ! is_string( $body ) || strlen( $body ) > 8388608 ) {
				return new WP_Error( 'feuer_einsatz_overpass_response_large', __( 'Die Overpass-Antwort ist leer oder größer als 8 MiB. Aus Speichergründen wurde keine Geometrie übernommen.', 'feuer-einsatz' ) );
			}
			$payload = json_decode( $body, true, 64 );
			if ( ! is_array( $payload ) || ! isset( $payload['elements'] ) || ! is_array( $payload['elements'] ) ) {
				return new WP_Error( 'feuer_einsatz_overpass_json_invalid', __( 'Overpass lieferte keine gültige Elementliste. Die bisherige Geometrie bleibt erhalten.', 'feuer-einsatz' ) );
			}
			$lines = self::extract_lines( $payload['elements'] );
			if ( is_wp_error( $lines ) ) {
				return $lines;
			}
			return ( new Geometry_Repository() )->save( $report_id, $street, $city, $lines, 'overpass_city_v1' );
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
		}
	}

	/** @return array<int, array<string, mixed>>|WP_Error */
	private static function extract_lines( array $elements ) {
		$lines = array();
		$seen = array();
		foreach ( $elements as $element ) {
			if ( ! is_array( $element ) || ! isset( $element['type'], $element['id'] ) ) {
				continue;
			}
			$highway = isset( $element['tags']['highway'] ) ? sanitize_key( (string) $element['tags']['highway'] ) : '';
			$kind = in_array( $highway, array( 'pedestrian', 'footway', 'path', 'steps', 'corridor', 'cycleway', 'track' ), true ) ? 'pedestrian' : 'road';
			$parts = array();
			if ( 'way' === $element['type'] && isset( $element['geometry'] ) ) {
				$parts[] = array( 'key' => 'way:' . $element['id'], 'points' => $element['geometry'] );
			} elseif ( 'relation' === $element['type'] && isset( $element['members'] ) && is_array( $element['members'] ) ) {
				foreach ( $element['members'] as $member ) {
					if ( is_array( $member ) && 'way' === ( $member['type'] ?? '' ) && 'inner' !== ( $member['role'] ?? '' ) && isset( $member['geometry'] ) ) {
						$parts[] = array( 'key' => 'way:' . ( $member['ref'] ?? '' ), 'points' => $member['geometry'] );
					}
				}
			}
			foreach ( $parts as $part ) {
				if ( isset( $seen[ $part['key'] ] ) || ! is_array( $part['points'] ) ) {
					continue;
				}
				$points = array();
				foreach ( $part['points'] as $point ) {
					if ( ! is_array( $point ) || ! isset( $point['lat'], $point['lon'] ) || ! is_numeric( $point['lat'] ) || ! is_numeric( $point['lon'] ) || ! is_finite( (float) $point['lat'] ) || ! is_finite( (float) $point['lon'] ) || abs( (float) $point['lat'] ) > 90 || abs( (float) $point['lon'] ) > 180 ) {
						return new WP_Error( 'feuer_einsatz_overpass_point_invalid', __( 'Overpass lieferte einen ungültigen Straßenpunkt. Die Linie wurde nicht teilweise gespeichert.', 'feuer-einsatz' ) );
					}
					$points[] = array( 'lat' => (float) $point['lat'], 'lng' => (float) $point['lon'] );
				}
				if ( count( $points ) > 1 ) {
					$seen[ $part['key'] ] = true;
					$lines[] = array( 'highway' => $highway, 'kind' => $kind, 'points' => $points );
				}
			}
		}
		return $lines ?: new WP_Error( 'feuer_einsatz_overpass_no_lines', __( 'Overpass fand keine echten Straßenwege mit diesem Namen innerhalb des Ortsgebiets. Prüfen Sie die Schreibweise oder den Geodatenbestand.', 'feuer-einsatz' ) );
	}
}
