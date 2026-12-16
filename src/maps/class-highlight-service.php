<?php
/**
 * Real-street highlight calculations shared by future map consumers.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Maps;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Highlight_Service {
	/**
	 * Applies the original full/length/radius meaning to verified street lines.
	 * Points use associative lat/lng coordinates internally; no private anchor is returned.
	 *
	 * @param array<int, mixed> $geometry Source road segments.
	 * @param array<string, mixed>|null $anchor Private incident coordinate, used only in this calculation.
	 * @param array<string, mixed> $settings Highlight mode, lengths and pedestrian option.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function apply( array $geometry, ?array $anchor, array $settings ) {
		$mode = isset( $settings['mode'] ) && in_array( $settings['mode'], array( 'full', 'length', 'radius' ), true ) ? $settings['mode'] : 'full';
		$lines = self::normalize_lines( $geometry );
		if ( array_key_exists( 'include_pedestrian', $settings ) && ! $settings['include_pedestrian'] ) {
			$lines = array_values( array_filter( $lines, static fn( array $line ): bool => 'pedestrian' !== $line['kind'] ) );
		}
		if ( 'radius' === $mode ) {
			if ( ! self::valid_point( $anchor ) ) {
				return new WP_Error( 'feuer_einsatz_map_radius_anchor_missing', __( 'Für den Radius fehlt eine gültige interne Einsatzkoordinate. Speichern Sie die Adresse beziehungsweise Koordinaten und versuchen Sie es erneut.', 'feuer-einsatz' ) );
			}
			return array( 'mode' => 'radius', 'geometry' => array(), 'radius_meters' => self::distance_setting( $settings['radius_meters'] ?? 100 ) );
		}
		if ( ! $lines ) {
			return new WP_Error( 'feuer_einsatz_map_geometry_missing', __( 'Für diese Straße liegt keine überprüfte Liniengeometrie vor. Die Karte kann die Straße oder einen Abschnitt nicht korrekt hervorheben.', 'feuer-einsatz' ) );
		}
		if ( 'full' === $mode ) {
			return array( 'mode' => 'full', 'geometry' => $lines, 'radius_meters' => 0 );
		}
		if ( ! self::valid_point( $anchor ) ) {
			return new WP_Error( 'feuer_einsatz_map_segment_anchor_missing', __( 'Für den Straßenabschnitt fehlt eine gültige interne Einsatzkoordinate. Der Abschnitt wurde nicht durch einen Kreis oder eine andere Form ersetzt.', 'feuer-einsatz' ) );
		}
		$origin = array( 'lat' => (float) $anchor['lat'], 'lng' => (float) $anchor['lng'] );
		$nearest = null;
		foreach ( $lines as $line_index => $line ) {
			foreach ( $line['points'] as $index => $point ) {
				if ( ! isset( $line['points'][ $index + 1 ] ) ) {
					continue;
				}
				$candidate = self::closest( $origin, $point, $line['points'][ $index + 1 ] );
				$distance = self::distance( $origin, $candidate['point'] );
				if ( null === $nearest || $distance < $nearest['distance'] ) {
					$nearest = array( 'line' => $line_index, 'segment' => $index, 'ratio' => $candidate['ratio'], 'distance' => $distance );
				}
			}
		}
		if ( null === $nearest || $nearest['distance'] > 150 ) {
			return new WP_Error( 'feuer_einsatz_map_segment_far', __( 'Die vorhandene Straßengeometrie liegt mehr als 150 m vom Einsatzanker entfernt. Der Abschnitt würde eine falsche Stelle zeigen; prüfen oder erneuern Sie die Geodaten.', 'feuer-einsatz' ) );
		}
		$line = self::crop( $lines[ $nearest['line'] ], $nearest['segment'], $nearest['ratio'], self::distance_setting( $settings['length_meters'] ?? 100 ) );
		return array( 'mode' => 'length', 'geometry' => array( $line ), 'radius_meters' => 0 );
	}

	private static function distance_setting( $value ): int {
		$meters = is_numeric( $value ) ? absint( $value ) : 100;
		return max( 20, min( 5000, $meters ?: 100 ) );
	}

	/** @return array<int, array<string, mixed>> */
	private static function normalize_lines( array $geometry ): array {
		$lines = array();
		foreach ( $geometry as $segment ) {
			if ( ! is_array( $segment ) ) {
				continue;
			}
			$source = isset( $segment['points'] ) && is_array( $segment['points'] ) ? $segment['points'] : $segment;
			$points = array();
			foreach ( $source as $point ) {
				if ( ! is_array( $point ) ) {
					continue;
				}
				$lat = $point['lat'] ?? $point['latitude'] ?? $point[0] ?? null;
				$lng = $point['lng'] ?? $point['lon'] ?? $point['longitude'] ?? $point[1] ?? null;
				if ( ! is_numeric( $lat ) || ! is_numeric( $lng ) || ! self::valid_point( array( 'lat' => $lat, 'lng' => $lng ) ) ) {
					continue;
				}
				$normalized = array( 'lat' => (float) $lat, 'lng' => (float) $lng );
				if ( ! $points || end( $points ) !== $normalized ) {
					$points[] = $normalized;
				}
			}
			if ( count( $points ) < 2 ) {
				continue;
			}
			$highway = isset( $segment['highway'] ) ? sanitize_key( (string) $segment['highway'] ) : '';
			$kind = isset( $segment['kind'] ) ? sanitize_key( (string) $segment['kind'] ) : '';
			if ( ! in_array( $kind, array( 'road', 'pedestrian' ), true ) ) {
				$kind = in_array( $highway, array( 'pedestrian', 'footway', 'path', 'steps', 'corridor', 'cycleway', 'track' ), true ) ? 'pedestrian' : 'road';
			}
			$lines[] = array( 'points' => $points, 'highway' => $highway, 'kind' => $kind );
		}
		return $lines;
	}

	private static function valid_point( ?array $point ): bool {
		return is_array( $point ) && isset( $point['lat'], $point['lng'] ) && is_numeric( $point['lat'] ) && is_numeric( $point['lng'] ) && is_finite( (float) $point['lat'] ) && is_finite( (float) $point['lng'] ) && abs( (float) $point['lat'] ) <= 90 && abs( (float) $point['lng'] ) <= 180;
	}

	private static function distance( array $a, array $b ): float {
		$lat_delta = deg2rad( $b['lat'] - $a['lat'] );
		$lng_delta = deg2rad( $b['lng'] - $a['lng'] );
		$h = sin( $lat_delta / 2 ) ** 2 + cos( deg2rad( $a['lat'] ) ) * cos( deg2rad( $b['lat'] ) ) * sin( $lng_delta / 2 ) ** 2;
		return 12742000 * atan2( sqrt( $h ), sqrt( max( 0, 1 - $h ) ) );
	}

	/** @return array{ratio: float, point: array{lat: float, lng: float}} */
	private static function closest( array $origin, array $a, array $b ): array {
		$lat_scale = 111320;
		$lng_scale = max( 1, $lat_scale * cos( deg2rad( $origin['lat'] ) ) );
		$ax = ( $a['lng'] - $origin['lng'] ) * $lng_scale;
		$ay = ( $a['lat'] - $origin['lat'] ) * $lat_scale;
		$dx = ( $b['lng'] - $a['lng'] ) * $lng_scale;
		$dy = ( $b['lat'] - $a['lat'] ) * $lat_scale;
		$denominator = $dx * $dx + $dy * $dy;
		$ratio = $denominator > 0 ? max( 0, min( 1, -( $ax * $dx + $ay * $dy ) / $denominator ) ) : 0.0;
		return array( 'ratio' => $ratio, 'point' => self::interpolate( $a, $b, $ratio ) );
	}

	private static function interpolate( array $a, array $b, float $ratio ): array {
		return array( 'lat' => $a['lat'] + ( $b['lat'] - $a['lat'] ) * $ratio, 'lng' => $a['lng'] + ( $b['lng'] - $a['lng'] ) * $ratio );
	}

	private static function crop( array $line, int $segment, float $ratio, int $length ): array {
		$points = $line['points'];
		$anchor = self::interpolate( $points[ $segment ], $points[ $segment + 1 ], $ratio );
		$backward = array( $anchor );
		$current = $anchor;
		$remaining = $length / 2;
		for ( $index = $segment; $index >= 0 && $remaining > 0; --$index ) {
			$target = $points[ $index ];
			$distance = self::distance( $current, $target );
			if ( $distance > $remaining ) {
				$backward[] = self::interpolate( $current, $target, $remaining / $distance );
				break;
			}
			$backward[] = $target;
			$remaining -= $distance;
			$current = $target;
		}
		$forward = array( $anchor );
		$current = $anchor;
		$remaining = $length / 2;
		for ( $index = $segment + 1, $count = count( $points ); $index < $count && $remaining > 0; ++$index ) {
			$target = $points[ $index ];
			$distance = self::distance( $current, $target );
			if ( $distance > $remaining ) {
				$forward[] = self::interpolate( $current, $target, $remaining / $distance );
				break;
			}
			$forward[] = $target;
			$remaining -= $distance;
			$current = $target;
		}
		$line['points'] = array_values( array_reduce( array_merge( array_reverse( $backward ), array_slice( $forward, 1 ) ), static function ( array $carry, array $point ): array {
			if ( ! $carry || end( $carry ) !== $point ) {
				$carry[] = $point;
			}
			return $carry;
		}, array() ) );
		return $line;
	}
}
