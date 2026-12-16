<?php
/**
 * Coarse, deliberately displaced public center for a radius map.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Maps;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Public_Center_Service {
	/**
	 * Snaps to a 100 m cell and keeps the disclosed center at least 20 m away.
	 * The allowed public radius starts at 100 m so the circle still contains the incident.
	 *
	 * @return array{lat: float, lng: float}|WP_Error
	 */
	public static function approximate( $latitude, $longitude ) {
		if ( ! is_numeric( $latitude ) || ! is_numeric( $longitude ) || ! is_finite( (float) $latitude ) || ! is_finite( (float) $longitude ) || abs( (float) $latitude ) > 90 || abs( (float) $longitude ) > 180 ) {
			return new WP_Error( 'feuer_einsatz_public_center_invalid', __( 'Die internen Einsatzkoordinaten fehlen oder sind ungültig. Ein öffentlicher Radius kann nicht berechnet werden.', 'feuer-einsatz' ) );
		}
		$latitude = (float) $latitude;
		$longitude = (float) $longitude;
		$lat_step = 100 / 111320;
		$public_lat = round( $latitude / $lat_step ) * $lat_step;
		$lng_step = min( 360, 100 / max( 1, 111320 * cos( deg2rad( $public_lat ) ) ) );
		$public_lng = round( $longitude / $lng_step ) * $lng_step;
		if ( self::distance( $latitude, $longitude, $public_lat, $public_lng ) < 20 ) {
			$public_lat += $latitude >= $public_lat ? -$lat_step / 2 : $lat_step / 2;
			$lng_step = min( 360, 100 / max( 1, 111320 * cos( deg2rad( $public_lat ) ) ) );
			$public_lng = round( $longitude / $lng_step ) * $lng_step;
		}
		$public_lat = round( max( -90, min( 90, $public_lat ) ), 6 );
		$public_lng = round( max( -180, min( 180, $public_lng ) ), 6 );
		$distance = self::distance( $latitude, $longitude, $public_lat, $public_lng );
		if ( $distance < 20 || $distance >= 100 ) {
			return new WP_Error( 'feuer_einsatz_public_center_unsafe', __( 'Der gerundete öffentliche Mittelpunkt wäre zu nah am genauen Einsatzort oder läge außerhalb des gewählten Mindestkreises. Die Karte bleibt verborgen.', 'feuer-einsatz' ) );
		}
		return array( 'lat' => $public_lat, 'lng' => $public_lng );
	}

	private static function distance( float $lat1, float $lng1, float $lat2, float $lng2 ): float {
		$lat_delta = deg2rad( $lat2 - $lat1 );
		$lng_delta = deg2rad( $lng2 - $lng1 );
		$h = sin( $lat_delta / 2 ) ** 2 + cos( deg2rad( $lat1 ) ) * cos( deg2rad( $lat2 ) ) * sin( $lng_delta / 2 ) ** 2;
		return 12742000 * atan2( sqrt( $h ), sqrt( max( 0, 1 - $h ) ) );
	}
}
