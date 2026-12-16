<?php
/** Focused privacy and resolver-flow regression check with an HTTP fixture. */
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
	$GLOBALS['captured_urls'] = array();
	$GLOBALS['saved_geometry'] = null;
	function __( string $text, string $domain ): string { return $text; }
	function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
	function get_post( int $id ): object { return (object) array( 'post_type' => 'feuer_einsatz', 'post_status' => 'draft' ); }
	function current_user_can( string $capability, int $id = 0 ): bool { return true; }
	function get_option( string $name, $default = null ) { return $default; }
	function update_option( string $name, $value, bool $autoload = false ): bool { return true; }
	function esc_url_raw( string $url ): string { return $url; }
	function wp_http_validate_url( string $url ): bool { return true; }
	function home_url( string $path = '' ): string { return 'https://example.test/' . ltrim( $path, '/' ); }
	function add_query_arg( array $args, string $url ): string { return $url . '?' . http_build_query( $args ); }
	function wp_safe_remote_get( string $url, array $args ): array {
		$GLOBALS['captured_urls'][] = array( 'url' => $url, 'args' => $args );
		return array( 'code' => 200, 'body' => json_encode( array( array(
			'place_id' => 123,
			'osm_type' => 'way',
			'osm_id' => 456,
			'name' => 'Teststraße',
			'address' => array( 'city' => 'Hamburg' ),
			'geojson' => array( 'type' => 'LineString', 'coordinates' => array( array( 9.9, 53.5 ), array( 9.901, 53.5 ) ) ),
		) ) ) );
	}
	function wp_remote_retrieve_response_code( array $response ): int { return $response['code']; }
	function wp_remote_retrieve_body( array $response ): string { return $response['body']; }
	function remove_accents( string $value ): string { return str_replace( 'ß', 'ss', $value ); }
}
namespace FeuerEinsatz\Reports {
	class Report_Type { public const NAME = 'feuer_einsatz'; }
}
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
	require dirname( __DIR__ ) . '/src/maps/class-street-geometry-resolver.php';
	$result = ( new \FeuerEinsatz\Maps\Street_Geometry_Resolver() )->resolve_for_editor( 7 );
	if ( true !== $result || 1 !== count( $GLOBALS['captured_urls'] ) || 1 !== count( $GLOBALS['saved_geometry']['lines'] ?? array() ) ) {
		throw new \RuntimeException( 'Resolver did not persist a verified line.' );
	}
	$request = $GLOBALS['captured_urls'][0];
	if ( str_contains( $request['url'], '123' ) || str_contains( $request['url'], '53.501' ) || str_contains( $request['url'], '9.902' ) ) {
		throw new \RuntimeException( 'Private incident details leaked to Nominatim.' );
	}
	if ( ! str_contains( $request['url'], 'dedupe=0' ) || ! str_contains( $request['url'], 'polygon_geojson=1' ) ) {
		throw new \RuntimeException( 'Original street lookup semantics were lost.' );
	}
	echo "Street lookup privacy OK\n";
}
