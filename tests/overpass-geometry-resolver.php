<?php
/** Focused Overpass query and geometry parsing regression check. */
namespace {
	define( 'ABSPATH', __DIR__ );
	define( 'DB_NAME', 'test' );
	define( 'FEUER_EINSATZ_VERSION', '3.5.0' );
	class WP_Error {
		public function __construct( public string $code, public string $message ) {}
		public function get_error_message(): string { return $this->message; }
	}
	class Fake_Wpdb {
		public string $prefix = 'wp_';
		public function prepare( string $sql, ...$values ): string { return $sql; }
		public function get_var( string $sql ): string { return '1'; }
	}
	$wpdb = new Fake_Wpdb();
	$GLOBALS['posted_query'] = '';
	$GLOBALS['saved_geometry'] = null;
	function __( string $text, string $domain ): string { return $text; }
	function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
	function get_post( int $id ): object { return (object) array( 'post_type' => 'feuer_einsatz', 'post_status' => 'draft' ); }
	function current_user_can( string $capability, int $id = 0 ): bool { return true; }
	function get_option( string $name, $default = null ) { return $default; }
	function update_option( string $name, $value, bool $autoload = false ): bool { return true; }
	function esc_url_raw( string $url ): string { return $url; }
	function wp_http_validate_url( string $url ): bool { return true; }
	function home_url( string $path = '' ): string { return 'https://example.test/'; }
	function wp_json_encode( $value, int $flags = 0 ): string { return json_encode( $value, $flags ); }
	function sanitize_key( string $value ): string { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( $value ) ); }
	function wp_safe_remote_post( string $url, array $args ): array {
		$GLOBALS['posted_query'] = $args['body']['data'];
		return array( 'code' => 200, 'body' => json_encode( array( 'elements' => array( array(
			'type' => 'way', 'id' => 42, 'tags' => array( 'highway' => 'residential' ),
			'geometry' => array( array( 'lat' => 53.5, 'lon' => 9.9 ), array( 'lat' => 53.51, 'lon' => 9.91 ) ),
		) ) ) ) );
	}
	function wp_remote_retrieve_response_code( array $response ): int { return $response['code']; }
	function wp_remote_retrieve_body( array $response ): string { return $response['body']; }
}
namespace FeuerEinsatz\Reports { class Report_Type { public const NAME = 'feuer_einsatz'; } }
namespace FeuerEinsatz\Places {
	class Place_Service {
		public function get_private( int $id ): array { return array( 'street' => 'Teststraße', 'city' => 'Hamburg', 'house_number' => '123', 'latitude' => '53.501', 'longitude' => '9.902' ); }
	}
}
namespace FeuerEinsatz\Maps {
	class Geometry_Repository {
		public function save( int $id, string $street, string $city, array $lines, string $source ): bool {
			$GLOBALS['saved_geometry'] = compact( 'id', 'street', 'city', 'lines', 'source' );
			return true;
		}
	}
}
namespace {
	require dirname( __DIR__ ) . '/src/maps/class-overpass-geometry-resolver.php';
	$result = ( new \FeuerEinsatz\Maps\Overpass_Geometry_Resolver() )->resolve_for_editor( 7 );
	if ( true !== $result || 1 !== count( $GLOBALS['saved_geometry']['lines'] ?? array() ) ) throw new \RuntimeException( 'Overpass line was not stored.' );
	$query = $GLOBALS['posted_query'];
	if ( ! str_contains( $query, 'area(area.country)' ) || ! str_contains( $query, 'out geom' ) ) throw new \RuntimeException( 'City-bound geometry query missing.' );
	if ( str_contains( $query, '123' ) || str_contains( $query, '53.501' ) || str_contains( $query, '9.902' ) ) throw new \RuntimeException( 'Private incident details leaked to Overpass.' );
	echo "Overpass lookup privacy OK\n";
}
