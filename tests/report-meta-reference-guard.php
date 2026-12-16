<?php
define( 'ABSPATH', __DIR__ );
class WP_Error { public function __construct( public string $code, public string $message ) {} }
function __( string $s, string $domain ): string { return $s; }
function is_wp_error( $v ): bool { return $v instanceof WP_Error; }
require dirname( __DIR__ ) . '/src/archives/class-report-meta-reference-guard.php';
$guard = new \FeuerEinsatz\Archives\Report_Meta_Reference_Guard();
$record = array( 'data' => array( 'wordpress_meta' => array( array( 'meta_key' => '_thumbnail_id', 'meta_value' => '0' ), array( 'meta_key' => '_feu_einsatz_gallery', 'meta_value' => 'a:0:{}' ) ) ) );
if ( true !== $guard->check( $record ) ) throw new RuntimeException( 'Empty references were rejected.' );
$record['data']['wordpress_meta'][0]['meta_value'] = '123'; $record['data']['wordpress_meta'][1]['meta_value'] = 'a:1:{i:0;i:456;}';
$result = $guard->check( $record );
if ( ! is_wp_error( $result ) || ! str_contains( $result->message, '_thumbnail_id' ) || ! str_contains( $result->message, '_feu_einsatz_gallery' ) ) throw new RuntimeException( 'Unmapped attachment references were accepted or hidden.' );
echo "Unmapped media references rejected OK\n";
