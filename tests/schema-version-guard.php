<?php
define( 'ABSPATH', __DIR__ . '/missing-wordpress/' );
$GLOBALS['schema_version'] = '7';
function get_option( string $name, $default = false ) { return $GLOBALS['schema_version']; }
require dirname( __DIR__ ) . '/src/infrastructure/class-schema.php';
foreach ( array( '99', '5.1', '', array( '5' ) ) as $version ) {
	$GLOBALS['schema_version'] = $version;
	try {
		\FeuerEinsatz\Infrastructure\Schema::install();
		throw new RuntimeException( 'Unsupported schema version was accepted.' );
	} catch ( RuntimeException $error ) {
		if ( ! str_contains( $error->getMessage(), 'Die Datenbank wurde nicht geändert' ) ) throw $error;
	}
}
echo "Schema version guard OK\n";
