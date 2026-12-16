<?php
/**
 * Read-only CLI probe for a legacy archive.
 *
 * Run: php tests/archive-inspect.php /absolute/path/to/archive.zip
 *
 * @package FeuerEinsatz
 */

if ( 2 !== $argc ) {
	fwrite( STDERR, "Archive path required.\n" );
	exit( 2 );
}

define( 'ABSPATH', dirname( __DIR__ ) . DIRECTORY_SEPARATOR );

class WP_Error {
	public function __construct( public string $code, public string $message ) {}
}

function __( string $message, string $domain ): string {
	unset( $domain );
	return $message;
}

function is_wp_error( mixed $value ): bool {
	return $value instanceof WP_Error;
}

require dirname( __DIR__ ) . '/src/archives/class-legacy-archive-inspector.php';

$result = \FeuerEinsatz\Archives\Legacy_Archive_Inspector::inspect( $argv[1] );

if ( is_wp_error( $result ) ) {
	fwrite( STDERR, $result->code . ': ' . $result->message . "\n" );
	exit( 1 );
}

echo wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ) . "\n";

function wp_json_encode( mixed $value, int $options = 0 ): string {
	return (string) json_encode( $value, $options );
}
