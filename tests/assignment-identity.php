<?php
/** Existing participant assignments receive a stable UUID once. */
define( 'ABSPATH', __DIR__ );
class WP_Error {
	public function __construct( public string $code, public string $message ) {}
}
class Assignment_Identity_DB {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public array $rows = array( 7 => null );
	public function prepare( string $query, ...$args ): string { return vsprintf( str_replace( array( '%s', '%d' ), array( "'%s'", '%d' ), $query ), $args ); }
	public function get_var( string $query ) {
		preg_match( '/id = (\d+)/', $query, $match );
		return $this->rows[ (int) ( $match[1] ?? 0 ) ] ?? null;
	}
	public function query( string $query ): int {
		preg_match( "/SET uuid = '([^']+)' WHERE id = (\d+)/", $query, $match );
		$id = (int) ( $match[2] ?? 0 );
		if ( array_key_exists( $id, $this->rows ) && null === $this->rows[ $id ] ) { $this->rows[ $id ] = $match[1]; return 1; }
		return 0;
	}
}
$wpdb = new Assignment_Identity_DB();
function __( string $text, string $domain ): string { return $text; }
function wp_generate_uuid4(): string { return '12345678-1234-4234-8234-123456789abc'; }
require dirname( __DIR__ ) . '/src/infrastructure/class-schema.php';
require dirname( __DIR__ ) . '/src/people/class-assignment-identity.php';
$identity = new \FeuerEinsatz\People\Assignment_Identity();
$first = $identity->ensure( 7 );
if ( '12345678-1234-4234-8234-123456789abc' !== $first || $first !== $identity->ensure( 7 ) ) throw new RuntimeException( 'Assignment identity changed after repeat call.' );
$wpdb->rows[7] = 'invalid';
if ( ! $identity->ensure( 7 ) instanceof WP_Error ) throw new RuntimeException( 'Corrupt assignment UUID was overwritten.' );
if ( ! $identity->ensure( 8 ) instanceof WP_Error ) throw new RuntimeException( 'Missing assignment received UUID.' );
echo "Assignment identity OK\n";
