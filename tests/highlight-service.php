<?php
/** Minimal executable regression checks for the original map-mode semantics. */
define( 'ABSPATH', __DIR__ );
class WP_Error {
	public function __construct( public string $code, public string $message ) {}
}
function __( string $text, string $domain ): string { return $text; }
function absint( $value ): int { return abs( (int) $value ); }
function sanitize_key( string $value ): string { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( $value ) ); }
require dirname( __DIR__ ) . '/src/maps/class-highlight-service.php';

use FeuerEinsatz\Maps\Highlight_Service;

$street = array( array( 'kind' => 'road', 'points' => array( array( 'lat' => 53.5500, 'lng' => 9.9000 ), array( 'lat' => 53.5500, 'lng' => 9.9010 ), array( 'lat' => 53.5500, 'lng' => 9.9020 ) ) ) );
$anchor = array( 'lat' => 53.5500, 'lng' => 9.9010 );
$full = Highlight_Service::apply( $street, $anchor, array( 'mode' => 'full', 'include_pedestrian' => true ) );
if ( $full instanceof WP_Error || 'full' !== $full['mode'] || 3 !== count( $full['geometry'][0]['points'] ) ) { throw new RuntimeException( 'Full street was changed.' ); }
$segment = Highlight_Service::apply( $street, $anchor, array( 'mode' => 'length', 'length_meters' => 50, 'include_pedestrian' => true ) );
if ( $segment instanceof WP_Error || 'length' !== $segment['mode'] || 1 !== count( $segment['geometry'] ) ) { throw new RuntimeException( 'Segment mode failed.' ); }
$points = $segment['geometry'][0]['points'];
if ( count( $points ) < 2 || ( $points[ count( $points ) - 1 ]['lng'] - $points[0]['lng'] ) >= 0.001 ) { throw new RuntimeException( 'Segment was not cropped.' ); }
$radius = Highlight_Service::apply( $street, $anchor, array( 'mode' => 'radius', 'radius_meters' => 120, 'include_pedestrian' => true ) );
if ( $radius instanceof WP_Error || $radius['geometry'] || 120 !== $radius['radius_meters'] ) { throw new RuntimeException( 'Radius must not add a street line.' ); }
$far = Highlight_Service::apply( $street, array( 'lat' => 53.56, 'lng' => 9.91 ), array( 'mode' => 'length', 'include_pedestrian' => true ) );
if ( ! $far instanceof WP_Error || 'feuer_einsatz_map_segment_far' !== $far->code ) { throw new RuntimeException( 'Remote street branch was accepted.' ); }
echo "Highlight semantics OK\n";
