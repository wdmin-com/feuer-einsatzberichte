<?php
/**
 * Editor-triggered street geometry retrieval with bounded Nominatim requests.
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

final class Street_Geometry_Resolver {
	private const DEFAULT_ENDPOINT = 'https://nominatim.openstreetmap.org/search';
	private const MAX_PAGES = 4;
	private const RESULTS_PER_PAGE = 50;

	/**
	 * Resolves the whole named street, never sending the private house number or coordinate.
	 *
	 * @return true|WP_Error
	 */
	public function resolve_for_editor( int $report_id ) {
		$post = get_post( $report_id );
		if ( ! $post || Report_Type::NAME !== $post->post_type || 'draft' !== $post->post_status ) {
			return new WP_Error( 'feuer_einsatz_resolve_report_invalid', __( 'Straßengeometrie kann nur für einen vorhandenen Entwurf ermittelt werden. Öffnen Sie den Entwurf erneut.', 'feuer-einsatz' ) );
		}
		if ( ! current_user_can( 'edit_post', $report_id ) ) {
			return new WP_Error( 'feuer_einsatz_resolve_forbidden', __( 'Sie dürfen die Straßengeometrie dieses Einsatzes nicht ermitteln.', 'feuer-einsatz' ) );
		}
		$place = ( new Place_Service() )->get_private( $report_id );
		if ( is_wp_error( $place ) ) {
			return $place;
		}
		$street = trim( $place['street'] );
		$city = trim( $place['city'] );
		if ( '' === $street || '' === $city ) {
			return new WP_Error( 'feuer_einsatz_resolve_address_missing', __( 'Speichern Sie zuerst Straße und Ort des Entwurfs. Ohne beide Angaben kann die echte Straßenlinie nicht ermittelt werden.', 'feuer-einsatz' ) );
		}
		if ( preg_match( '/\p{N}/u', $street ) || preg_match( '/\p{N}/u', $city ) ) {
			return new WP_Error( 'feuer_einsatz_resolve_address_private', __( 'Straße oder Ort enthalten Ziffern und könnten eine Hausnummer verraten. Verschieben Sie die Hausnummer in das separate interne Feld; für Straßennamen mit Ziffern ist eine gesonderte geprüfte öffentliche Bezeichnung nötig.', 'feuer-einsatz' ) );
		}
		$endpoint = esc_url_raw( (string) get_option( 'feuer_einsatz_nominatim_endpoint', self::DEFAULT_ENDPOINT ) );
		if ( ! str_starts_with( $endpoint, 'https://' ) || ! wp_http_validate_url( $endpoint ) ) {
			return new WP_Error( 'feuer_einsatz_resolve_endpoint_invalid', __( 'Die konfigurierte Nominatim-Adresse ist keine gültige HTTPS-URL. Korrigieren Sie die Geoservice-Einstellung vor dem Abruf.', 'feuer-einsatz' ) );
		}
		$lock = self::acquire_lock();
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}
		try {
			$lines = $this->fetch_all( $endpoint, $street, $city );
			if ( is_wp_error( $lines ) ) {
				return $lines;
			}
			return ( new Geometry_Repository() )->save( $report_id, $street, $city, $lines, 'nominatim_street_v1' );
		} finally {
			self::release_lock( $lock );
		}
	}

	/** @return array<int, array<string, mixed>>|WP_Error */
	private function fetch_all( string $endpoint, string $street, string $city ) {
		$seen = array();
		$excluded = array();
		$lines = array();
		for ( $page = 0; $page < self::MAX_PAGES; ++$page ) {
			self::wait_for_rate_slot();
			$args = array( 'q' => $street . ', ' . $city, 'format' => 'jsonv2', 'limit' => self::RESULTS_PER_PAGE, 'dedupe' => 0, 'polygon_geojson' => 1, 'addressdetails' => 1, 'countrycodes' => 'de' );
			if ( $excluded ) {
				$args['exclude_place_ids'] = implode( ',', array_keys( $excluded ) );
			}
			$url = add_query_arg( $args, $endpoint );
			$response = wp_safe_remote_get( $url, array( 'timeout' => 6, 'redirection' => 0, 'user-agent' => 'FeuerEinsatz/' . FEUER_EINSATZ_VERSION . ' (+' . home_url( '/' ) . ')' ) );
			if ( is_wp_error( $response ) ) {
				return new WP_Error( 'feuer_einsatz_resolve_http_failed', sprintf( __( 'Nominatim konnte auf Seite %1$d nicht erreicht werden: %2$s. Die bisherige Geometrie bleibt erhalten.', 'feuer-einsatz' ), $page + 1, $response->get_error_message() ) );
			}
			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( 200 !== $code ) {
				return new WP_Error( 'feuer_einsatz_resolve_http_status', sprintf( __( 'Nominatim antwortete auf Seite %1$d mit HTTP %2$d. Warten Sie bei 429 und starten Sie den Abruf später erneut; die bisherige Geometrie bleibt erhalten.', 'feuer-einsatz' ), $page + 1, $code ) );
			}
			$body = wp_remote_retrieve_body( $response );
			if ( ! is_string( $body ) || strlen( $body ) > 4194304 ) {
				return new WP_Error( 'feuer_einsatz_resolve_response_large', __( 'Die Antwort des Geoservices ist leer oder größer als 4 MiB. Die Straßenlinie wurde aus Speichergründen nicht übernommen.', 'feuer-einsatz' ) );
			}
			$items = json_decode( $body, true, 64 );
			if ( ! is_array( $items ) || ! array_is_list( $items ) ) {
				return new WP_Error( 'feuer_einsatz_resolve_json_invalid', __( 'Der Geoservice lieferte keine gültige Ergebnisliste. Die bisherige Straßenlinie bleibt erhalten.', 'feuer-einsatz' ) );
			}
			$new_place_ids = 0;
			foreach ( $items as $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}
				$place_id = isset( $item['place_id'] ) && is_numeric( $item['place_id'] ) ? (int) $item['place_id'] : 0;
				if ( $place_id > 0 && ! isset( $excluded[ $place_id ] ) ) {
					$excluded[ $place_id ] = true;
					++$new_place_ids;
				}
				$type = isset( $item['osm_type'] ) ? (string) $item['osm_type'] : '';
				$osm_id = isset( $item['osm_id'] ) && is_numeric( $item['osm_id'] ) ? (int) $item['osm_id'] : 0;
				if ( ! in_array( $type, array( 'way', 'relation' ), true ) || $osm_id < 1 || ! self::matches_street( $item, $street, $city ) ) {
					continue;
				}
				$key = $type . ':' . $osm_id;
				if ( isset( $seen[ $key ] ) ) {
					continue;
				}
				$seen[ $key ] = true;
				$segments = self::from_geojson( $item['geojson'] ?? null );
				if ( is_wp_error( $segments ) ) {
					return $segments;
				}
				foreach ( $segments as $line ) {
					$lines[] = $line;
				}
			}
			if ( count( $items ) < self::RESULTS_PER_PAGE ) {
				return $lines ? $lines : new WP_Error( 'feuer_einsatz_resolve_no_lines', __( 'Nominatim fand für diese Straße und diesen Ort keine überprüfbaren LineString-Straßenwege. Prüfen Sie die Schreibweise oder wählen Sie einen anderen Geoservice.', 'feuer-einsatz' ) );
			}
			if ( 0 === $new_place_ids ) {
				return new WP_Error( 'feuer_einsatz_resolve_page_stalled', __( 'Die Seitennummerierung von Nominatim lieferte keine neuen Objekt-IDs. Eine unvollständige Straße wird nicht gespeichert.', 'feuer-einsatz' ) );
			}
		}
		return new WP_Error( 'feuer_einsatz_resolve_page_limit', __( 'Nominatim lieferte auch auf der vierten Seite 50 Ergebnisse. Die Straße könnte unvollständig sein und wurde deshalb nicht als ganze Straße gespeichert.', 'feuer-einsatz' ) );
	}

	private static function matches_street( array $item, string $street, string $city ): bool {
		$name = isset( $item['name'] ) && is_string( $item['name'] ) ? $item['name'] : '';
		if ( '' === $name && isset( $item['display_name'] ) && is_string( $item['display_name'] ) ) {
			$name = explode( ',', $item['display_name'], 2 )[0];
		}
		$address = isset( $item['address'] ) && is_array( $item['address'] ) ? $item['address'] : array();
		$place_city = $address['city'] ?? $address['town'] ?? $address['municipality'] ?? $address['state'] ?? '';
		$normalize = static fn( string $value ): string => strtolower( trim( remove_accents( preg_replace( '/\s+/u', ' ', $value ) ) ) );
		return $normalize( $name ) === $normalize( $street ) && ( ! is_string( $place_city ) || '' === $place_city || $normalize( $place_city ) === $normalize( $city ) );
	}

	/** @return array<int, array<string, mixed>>|WP_Error */
	private static function from_geojson( $geojson ) {
		if ( ! is_array( $geojson ) || ! isset( $geojson['type'], $geojson['coordinates'] ) || ! is_array( $geojson['coordinates'] ) ) {
			return array();
		}
		$segments = 'LineString' === $geojson['type'] ? array( $geojson['coordinates'] ) : ( 'MultiLineString' === $geojson['type'] ? $geojson['coordinates'] : array() );
		$lines = array();
		foreach ( $segments as $segment ) {
			if ( ! is_array( $segment ) || count( $segment ) > 12000 ) {
				return new WP_Error( 'feuer_einsatz_resolve_segment_limit', __( 'Ein Straßensegment des Geoservices ist beschädigt oder enthält mehr als 12.000 Punkte. Die Straße wurde nicht unvollständig gespeichert.', 'feuer-einsatz' ) );
			}
			$points = array();
			foreach ( $segment as $point ) {
				if ( ! is_array( $point ) || ! isset( $point[0], $point[1] ) || ! is_numeric( $point[0] ) || ! is_numeric( $point[1] ) ) {
					return new WP_Error( 'feuer_einsatz_resolve_point_invalid', __( 'Ein Straßenpunkt des Geoservices ist unvollständig. Die Straße wurde nicht unvollständig gespeichert.', 'feuer-einsatz' ) );
				}
				$lon = (float) $point[0];
				$lat = (float) $point[1];
				if ( ! is_finite( $lat ) || ! is_finite( $lon ) || abs( $lat ) > 90 || abs( $lon ) > 180 ) {
					return new WP_Error( 'feuer_einsatz_resolve_point_range', __( 'Ein Straßenpunkt des Geoservices liegt außerhalb gültiger Koordinaten. Die Straße wurde nicht gespeichert.', 'feuer-einsatz' ) );
				}
				$points[] = array( 'lat' => $lat, 'lng' => $lon );
			}
			if ( count( $points ) > 1 ) {
				$lines[] = array( 'kind' => 'road', 'points' => $points );
			}
		}
		return $lines;
	}

	/** @return string|WP_Error */
	private static function acquire_lock() {
		global $wpdb;
		$name = 'feuer_einsatz_nominatim_' . substr( hash( 'sha256', DB_NAME . ':' . $wpdb->prefix ), 0, 20 );
		$claimed = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) );
		return '1' === (string) $claimed ? $name : new WP_Error( 'feuer_einsatz_resolve_busy', __( 'Ein anderer Kartenabruf läuft bereits oder die Datenbank-Sperre ist nicht verfügbar. Warten Sie, bis dieser Abruf beendet ist, und versuchen Sie es erneut.', 'feuer-einsatz' ) );
	}

	private static function release_lock( string $name ): void {
		global $wpdb;
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
	}

	private static function wait_for_rate_slot(): void {
		$last = (float) get_option( 'feuer_einsatz_nominatim_last_request', 0 );
		$wait = 1.1 - ( microtime( true ) - $last );
		if ( $wait > 0 ) {
			usleep( (int) ( $wait * 1000000 ) );
		}
		update_option( 'feuer_einsatz_nominatim_last_request', microtime( true ), false );
	}
}
