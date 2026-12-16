<?php
/** Regression check: public map data cannot contain the incident coordinate. */
namespace {
	define( 'ABSPATH', __DIR__ );
	class WP_Error {
		public function __construct( public string $code, public string $message ) {}
		public function get_error_message(): string { return $this->message; }
	}
	$GLOBALS['mode'] = 'street';
	$GLOBALS['status'] = 'publish';
	$GLOBALS['station'] = array();
	$GLOBALS['include_pedestrian'] = 1;
	function __( string $text, string $domain ): string { return $text; }
	function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
	function get_post( int $id ): object { return (object) array( 'post_type' => 'feuer_einsatz', 'post_status' => $GLOBALS['status'] ); }
	function current_user_can( string $capability, int $id = 0 ): bool { return true; }
	function sanitize_text_field( string $text ): string { return $text; }
	function sanitize_key( string $value ): string { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( $value ) ); }
	function absint( $value ): int { return abs( (int) $value ); }
	function get_option( string $name, $default = null ) { return 'feuer_einsatz_public_station' === $name ? $GLOBALS['station'] : ( 'feuer_einsatz_map_include_pedestrian' === $name ? $GLOBALS['include_pedestrian'] : $default ); }
	function get_post_meta( int $id, string $key, bool $single = true ) {
		if ( '_feuer_einsatz_public_place_mode' === $key ) return $GLOBALS['mode'];
		if ( '_feuer_einsatz_private_place' === $key ) return array( 'street' => 'Teststraße', 'city' => 'Hamburg', 'house_number' => '123', 'latitude' => '53.555123', 'longitude' => '9.905234' );
		if ( '_feuer_einsatz_map_length_meters' === $key ) return 100;
		if ( '_feuer_einsatz_map_radius_meters' === $key ) return 250;
		return '';
	}
}
namespace FeuerEinsatz\Reports {
	class Report_Type { public const NAME = 'feuer_einsatz'; }
}
namespace FeuerEinsatz\Maps {
	class Geometry_Repository {
		public function get( int $id, string $street, string $city ): array {
			return array( 'geometry' => array( array( 'kind' => 'road', 'points' => array( array( 'lat' => 53.55, 'lng' => 9.9 ), array( 'lat' => 53.56, 'lng' => 9.91 ) ) ), array( 'kind' => 'pedestrian', 'points' => array( array( 'lat' => 53.54, 'lng' => 9.9 ), array( 'lat' => 53.54, 'lng' => 9.91 ) ) ) ) );
		}
	}
}
namespace {
	require dirname( __DIR__ ) . '/src/places/class-public-place-service.php';
	require dirname( __DIR__ ) . '/src/maps/class-highlight-service.php';
	require dirname( __DIR__ ) . '/src/maps/class-public-center-service.php';
	require dirname( __DIR__ ) . '/src/maps/class-station-service.php';
	require dirname( __DIR__ ) . '/src/maps/class-public-map-projector.php';
	$map = ( new \FeuerEinsatz\Maps\Public_Map_Projector() )->for_report( 7 );
	if ( ! is_array( $map ) || count( $map['lines'] ) !== 2 ) throw new \RuntimeException( 'Street map missing.' );
	$GLOBALS['include_pedestrian'] = 0;
	$without_paths = ( new \FeuerEinsatz\Maps\Public_Map_Projector() )->for_report( 7 );
	if ( ! is_array( $without_paths ) || count( $without_paths['lines'] ) !== 1 || 'road' !== $without_paths['lines'][0]['kind'] ) throw new \RuntimeException( 'Pedestrian setting was ignored.' );
	$GLOBALS['include_pedestrian'] = 1;
	$json = json_encode( $map );
	if ( str_contains( $json, '53.555123' ) || str_contains( $json, '9.905234' ) || str_contains( $json, '123' ) ) throw new \RuntimeException( 'Private place leaked.' );
	$GLOBALS['mode'] = 'segment';
	$segment = ( new \FeuerEinsatz\Maps\Public_Map_Projector() )->for_report( 7 );
	if ( ! is_array( $segment ) || 'segment' !== $segment['mode'] || count( $segment['lines'] ) !== 1 ) throw new \RuntimeException( 'Segment projection failed.' );
	$segment_json = json_encode( $segment );
	if ( str_contains( $segment_json, '53.555123' ) || str_contains( $segment_json, '9.905234' ) || str_contains( $segment_json, '123' ) ) throw new \RuntimeException( 'Private point leaked in segment.' );
	$GLOBALS['mode'] = 'radius';
	$radius = ( new \FeuerEinsatz\Maps\Public_Map_Projector() )->for_report( 7 );
	if ( ! is_array( $radius ) || 'radius' !== $radius['mode'] || 250 !== $radius['circle']['radius_meters'] || $radius['lines'] ) throw new \RuntimeException( 'Radius projection failed.' );
	$radius_json = json_encode( $radius );
	if ( str_contains( $radius_json, '53.555123' ) || str_contains( $radius_json, '9.905234' ) || str_contains( $radius_json, '123' ) ) throw new \RuntimeException( 'Private point leaked in radius.' );
	$GLOBALS['mode'] = 'hidden';
	if ( null !== ( new \FeuerEinsatz\Maps\Public_Map_Projector() )->for_report( 7 ) ) throw new \RuntimeException( 'Hidden map was exposed.' );
	$GLOBALS['station'] = array( 'show' => true, 'label' => 'FF Lurup', 'lat' => 53.59, 'lng' => 9.88 );
	$station_only = ( new \FeuerEinsatz\Maps\Public_Map_Projector() )->for_report( 7 );
	if ( ! is_array( $station_only ) || 'station' !== $station_only['mode'] || $station_only['lines'] || ! isset( $station_only['station'] ) ) throw new \RuntimeException( 'Station disappeared with hidden incident.' );
	$GLOBALS['station'] = array();
	$GLOBALS['mode'] = 'street';
	$GLOBALS['status'] = 'draft';
	if ( null !== ( new \FeuerEinsatz\Maps\Public_Map_Projector() )->for_report( 7 ) ) throw new \RuntimeException( 'Draft map was exposed.' );
	echo "Public map privacy OK\n";
}
