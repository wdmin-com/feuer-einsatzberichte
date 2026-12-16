<?php
/** Stable category identity survives edits and refuses corrupt metadata. */
define( 'ABSPATH', __DIR__ );

class WP_Error {
	public function __construct( public string $code, public string $message ) {}
}
class WP_Term {
	public function __construct( public int $term_id ) {}
}
function __( string $text, string $domain ): string { return $text; }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function get_term( int $term_id, string $taxonomy ): ?WP_Term { return 7 === $term_id && 'feuer_einsatz_category' === $taxonomy ? new WP_Term( 7 ) : null; }
function get_term_meta( int $term_id, string $key, bool $single ) { return $GLOBALS['term_meta'][ $term_id ][ $key ] ?? ''; }
function add_term_meta( int $term_id, string $key, string $value, bool $unique ) {
	if ( isset( $GLOBALS['term_meta'][ $term_id ][ $key ] ) ) return false;
	$GLOBALS['term_meta'][ $term_id ][ $key ] = $value;
	return 1;
}
function wp_generate_uuid4(): string { return '12345678-1234-4234-8234-123456789abc'; }

require dirname( __DIR__ ) . '/src/reports/class-category-taxonomy.php';
require dirname( __DIR__ ) . '/src/reports/class-category-identity.php';
$identity = new \FeuerEinsatz\Reports\Category_Identity();
$first = $identity->ensure( 7 );
if ( '12345678-1234-4234-8234-123456789abc' !== $first || $first !== $identity->ensure( 7 ) ) throw new RuntimeException( 'Category identity changed after repeat call.' );
$GLOBALS['term_meta'][7][\FeuerEinsatz\Reports\Category_Identity::META_KEY] = 'invalid';
if ( ! $identity->ensure( 7 ) instanceof WP_Error ) throw new RuntimeException( 'Corrupt category identity was overwritten.' );
if ( ! $identity->ensure( 8 ) instanceof WP_Error ) throw new RuntimeException( 'Missing category received identity.' );
echo "Category identity OK\n";
