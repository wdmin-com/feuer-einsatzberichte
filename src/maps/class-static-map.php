<?php
/**
 * Static map image built only from the public map projection (no tiles, no external requests).
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Maps;

use FeuerEinsatz\Media\Path_Policy;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Static_Map {
	public const WIDTH  = 640;
	public const HEIGHT = 400;

	/**
	 * Renders an SVG document from the public projection. Never receives private coordinates.
	 *
	 * @param array<string, mixed> $map Output of Public_Map_Projector.
	 */
	public static function svg( array $map ): string {
		$points = array();
		foreach ( (array) ( $map['lines'] ?? array() ) as $line ) {
			foreach ( (array) ( $line['points'] ?? array() ) as $p ) {
				if ( is_array( $p ) && 2 === count( $p ) ) $points[] = array( (float) $p[0], (float) $p[1] );
			}
		}
		$circle = isset( $map['circle']['center'] ) ? $map['circle'] : null;
		if ( $circle ) {
			$lat = (float) $circle['center'][0];
			$lng = (float) $circle['center'][1];
			$dlat = (float) $circle['radius_meters'] / 111320;
			$dlng = $dlat / max( 0.1, cos( deg2rad( $lat ) ) );
			$points[] = array( $lat - $dlat, $lng - $dlng );
			$points[] = array( $lat + $dlat, $lng + $dlng );
		}
		$station = isset( $map['station']['center'] ) ? $map['station'] : null;
		if ( $station ) $points[] = array( (float) $station['center'][0], (float) $station['center'][1] );
		$w = self::WIDTH;
		$h = self::HEIGHT;
		$out = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $w . ' ' . $h . '" width="' . $w . '" height="' . $h . '" role="img" aria-label="' . esc_attr( (string) ( $map['label'] ?? '' ) ) . '">';
		$out .= '<rect width="100%" height="100%" fill="#f2efe9"/>';
		if ( ! $points ) {
			return $out . '</svg>';
		}
		$lats = array_column( $points, 0 );
		$lngs = array_column( $points, 1 );
		$lat0 = ( min( $lats ) + max( $lats ) ) / 2;
		$k = cos( deg2rad( $lat0 ) );
		$min_x = min( $lngs ) * $k;
		$max_x = max( $lngs ) * $k;
		$min_y = -max( $lats );
		$max_y = -min( $lats );
		$span = max( $max_x - $min_x, $max_y - $min_y, 0.002 );
		$pad = 40;
		$scale = min( ( $w - 2 * $pad ) / max( $max_x - $min_x, $span * 0.25 ), ( $h - 2 * $pad ) / max( $max_y - $min_y, $span * 0.25 ) );
		$cx = ( $min_x + $max_x ) / 2;
		$cy = ( $min_y + $max_y ) / 2;
		$project = static function ( float $lat, float $lng ) use ( $k, $scale, $cx, $cy, $w, $h ): array {
			return array( round( $w / 2 + ( $lng * $k - $cx ) * $scale, 1 ), round( $h / 2 + ( -$lat - $cy ) * $scale, 1 ) );
		};
		foreach ( (array) ( $map['lines'] ?? array() ) as $line ) {
			$coords = array();
			foreach ( (array) ( $line['points'] ?? array() ) as $p ) {
				if ( ! is_array( $p ) || 2 !== count( $p ) ) continue;
				$xy = $project( (float) $p[0], (float) $p[1] );
				$coords[] = $xy[0] . ',' . $xy[1];
			}
			if ( count( $coords ) < 2 ) continue;
			$highlight = isset( $line['kind'] ) && 'context' !== $line['kind'];
			$out .= '<polyline points="' . implode( ' ', $coords ) . '" fill="none" stroke="' . ( $highlight ? '#c62828' : '#9e9e9e' ) . '" stroke-width="' . ( $highlight ? 7 : 4 ) . '" stroke-linecap="round" stroke-linejoin="round"/>';
		}
		if ( $circle ) {
			$c = $project( (float) $circle['center'][0], (float) $circle['center'][1] );
			$r = round( (float) $circle['radius_meters'] / 111320 * $scale, 1 );
			$out .= '<circle cx="' . $c[0] . '" cy="' . $c[1] . '" r="' . $r . '" fill="#c62828" fill-opacity="0.18" stroke="#c62828" stroke-width="3"/>';
		}
		if ( $station ) {
			$s = $project( (float) $station['center'][0], (float) $station['center'][1] );
			$out .= '<rect x="' . ( $s[0] - 8 ) . '" y="' . ( $s[1] - 8 ) . '" width="16" height="16" fill="#1a237e" stroke="#fff" stroke-width="2"/>';
			$out .= '<text x="' . ( $s[0] + 12 ) . '" y="' . ( $s[1] + 5 ) . '" font-family="sans-serif" font-size="14" fill="#1a237e">' . esc_html( (string) $station['label'] ) . '</text>';
		}
		// Scale bar: 100 m / 500 m / 1 km, whichever fits.
		foreach ( array( 1000, 500, 200, 100, 50 ) as $meters ) {
			$px = $meters / 111320 * $scale;
			if ( $px <= 160 ) break;
		}
		$px = round( $px, 1 );
		$out .= '<g font-family="sans-serif" font-size="12" fill="#333"><rect x="16" y="' . ( $h - 28 ) . '" width="' . $px . '" height="4" fill="#333"/><text x="16" y="' . ( $h - 34 ) . '">' . esc_html( $meters >= 1000 ? ( $meters / 1000 ) . ' km' : $meters . ' m' ) . '</text>';
		$out .= '<text x="' . ( $w - 8 ) . '" y="' . ( $h - 10 ) . '" text-anchor="end">' . esc_html__( 'Geometrie: © OpenStreetMap-Mitwirkende', 'feuer-einsatz' ) . '</text></g>';
		return $out . '</svg>';
	}

	/**
	 * Writes the static map for a published report to the public folder and returns its path.
	 *
	 * @return string|WP_Error|null Null when the report has no public map.
	 */
	public static function store( int $report_id ) {
		$map = ( new Public_Map_Projector() )->for_report( $report_id );
		$dir = self::directory( $report_id );
		if ( is_wp_error( $dir ) ) return $dir;
		$file = $dir . '/map.svg';
		if ( null !== $map && ! is_wp_error( $map ) && ! \FeuerEinsatz\Settings\Settings::report_shows( $report_id, 'map' ) ) {
			$map = null;
		}
		if ( null === $map || is_wp_error( $map ) ) {
			if ( is_file( $file ) ) @unlink( $file ); // phpcs:ignore
			return is_wp_error( $map ) ? $map : null;
		}
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return new WP_Error( 'feuer_einsatz_static_map_dir', __( 'Der Ordner für statische Karten konnte nicht angelegt werden. Prüfen Sie die Schreibrechte im Upload-Ordner.', 'feuer-einsatz' ) );
		}
		$svg = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . self::svg( $map );
		$tmp = $file . '.tmp';
		if ( false === file_put_contents( $tmp, $svg ) || ! rename( $tmp, $file ) ) { // phpcs:ignore
			return new WP_Error( 'feuer_einsatz_static_map_write', __( 'Die statische Karte konnte nicht gespeichert werden. Prüfen Sie die Schreibrechte im Upload-Ordner.', 'feuer-einsatz' ) );
		}
		return $file;
	}

	/** @return string|WP_Error */
	public static function directory( int $report_id ) {
		$root = Path_Policy::public_root();
		if ( is_wp_error( $root ) ) return $root;
		return rtrim( $root, '/' ) . '/public/maps/' . $report_id;
	}

	public static function url( int $report_id ): string {
		$uploads = wp_get_upload_dir();
		$dir = self::directory( $report_id );
		if ( is_wp_error( $dir ) || ! is_file( $dir . '/map.svg' ) ) return '';
		return str_replace( wp_normalize_path( $uploads['basedir'] ), $uploads['baseurl'], wp_normalize_path( $dir ) ) . '/map.svg?v=' . filemtime( $dir . '/map.svg' );
	}

	public static function register(): void {
		add_action( 'save_post_feuer_einsatz', array( self::class, 'on_save' ), 50 );
		add_action( 'transition_post_status', array( self::class, 'on_transition' ), 50, 3 );
	}

	public static function on_save( int $post_id ): void {
		if ( wp_is_post_revision( $post_id ) ) return;
		self::store( $post_id );
	}

	/** @param \WP_Post $post */
	public static function on_transition( string $new, string $old, $post ): void {
		if ( $post instanceof \WP_Post && 'feuer_einsatz' === $post->post_type && 'publish' === $old && 'publish' !== $new ) {
			self::store( (int) $post->ID );
		}
	}
}
