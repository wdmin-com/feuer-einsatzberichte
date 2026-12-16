<?php
/**
 * Updates from the developer website: address, manifest checks, update entry,
 * details window without the folder address, SHA-256 check of the package.
 *
 * Run: php tests/plugin-updater.php
 */
namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'HOUR_IN_SECONDS', 3600 );
	define( 'FEUER_EINSATZ_VERSION', '3.5.0-rc.8' );
	define( 'FEUER_EINSATZ_FILE', '/srv/wp/wp-content/plugins/feuer-einsatzberichte/feuer-einsatzberichte.php' );
	class WP_Error { public function __construct( public string $code = '', public string $message = '' ) {} public function get_error_message(): string { return $this->message; } }
	function is_wp_error( $x ): bool { return $x instanceof WP_Error; }
	function __( string $t, string $d = '' ): string { return $t; }
	function esc_url( string $u ): string { return $u; }
	function esc_html( string $t ): string { return htmlspecialchars( $t ); }
	function wp_kses_post( string $h ): string { return strip_tags( $h, '<p><ul><li><strong>' ); }
	function wp_parse_url( string $u, int $c = -1 ) { return parse_url( $u, $c ); }
	function trailingslashit( string $s ): string { return rtrim( $s, '/' ) . '/'; }
	function plugin_basename( string $f ): string { return 'feuer-einsatzberichte/feuer-einsatzberichte.php'; }
	$GLOBALS['filters'] = array(); $GLOBALS['tr'] = array(); $GLOBALS['http'] = array(); $GLOBALS['reqs'] = array();
	function add_filter( ...$a ) {} function add_action( ...$a ) {}
	function apply_filters( string $n, $v ) { return $GLOBALS['filters'][ $n ] ?? $v; }
	function get_site_transient( string $k ) { return $GLOBALS['tr'][ $k ] ?? false; }
	function set_site_transient( string $k, $v, int $e ) { $GLOBALS['tr'][ $k ] = $v; return true; }
	function delete_site_transient( string $k ) { unset( $GLOBALS['tr'][ $k ] ); }
	function wp_remote_get( string $u, array $a ) { $GLOBALS['reqs'][] = array( $u, $a ); return $GLOBALS['http'][ $u ] ?? new WP_Error( 'x', 'down' ); }
	function wp_remote_retrieve_response_code( $r ) { return $r['code']; }
	function wp_remote_retrieve_body( $r ) { return $r['body']; }
	function wp_tempnam( string $n ): string { return tempnam( sys_get_temp_dir(), 'fe' ); }
	function wp_safe_remote_get( string $u, array $a ) { $GLOBALS['dl'][] = $a['user-agent']; if ( ! isset( $GLOBALS['zips'][ $u ] ) ) return array( 'code' => 404, 'body' => 'Not Found: ' . $u ); file_put_contents( $a['filename'], $GLOBALS['zips'][ $u ] ); return array( 'code' => 200, 'body' => '' ); }
	function wp_delete_file( string $f ) { @unlink( $f ); }
	require dirname( __DIR__ ) . '/src/core/class-author-info.php';
	require dirname( __DIR__ ) . '/src/updates/class-plugin-updater.php';
	use FeuerEinsatz\Updates\Plugin_Updater as U;

	$fail = 0;
	$ok = static function ( string $what, bool $c ) use ( &$fail ): void { if ( ! $c ) { $fail++; echo "FAIL {$what}\n"; } };

	$base = 'https://wdmin.com/projekt/plugins/feuer-einsatzberichte/';
	$ok( 'base url', $base === U::base_url() );
	$GLOBALS['filters']['feuer_einsatz_update_base_url'] = 'https://evil.example/x/';
	$ok( 'foreign host refused', '' === U::base_url() );
	$GLOBALS['filters']['feuer_einsatz_update_base_url'] = 'http://wdmin.com/x/';
	$ok( 'http refused', '' === U::base_url() );
	unset( $GLOBALS['filters']['feuer_einsatz_update_base_url'] );
	$ok( 'user@host refused', ! U::allowed_url( 'https://a@wdmin.com/x.zip' ) );

	$pkg  = 'PK-fake-zip-3.5.1';
	$good = array( 'slug' => 'feuer-einsatzberichte', 'version' => '3.5.1', 'package_url' => $base . 'feuer-einsatzberichte.zip', 'package_hash' => hash( 'sha256', $pkg ), 'package_hash_algorithm' => 'sha256', 'requires' => '7.1.5', 'requires_php' => '8.3', 'sections' => array( 'changelog' => '<ul><li>neu</li></ul><script>x</script>' ) );
	$ok( 'valid manifest', null !== U::validate( $good ) );
	foreach ( array( 'slug' => 'feuer-cookie', 'version' => 'neu', 'package_url' => 'https://example.org/a.zip', 'package_hash' => 'abc', 'package_hash_algorithm' => 'md5' ) as $k => $bad ) {
		$ok( "invalid $k", null === U::validate( array( $k => $bad ) + $good ) );
	}
	$ok( 'no script in sections', ! str_contains( U::validate( $good )['sections']['changelog'], 'script' ) );

	// Server down: nothing offered, failure cached.
	$t = (object) array( 'response' => array(), 'no_update' => array() );
	$r = U::inject_update( $t );
	$ok( 'down: no update', array() === $r->response );
	$ok( 'down: request anonymous', 'Feuer-Einsatz/3.5.0-rc.8' === $GLOBALS['reqs'][0][1]['user-agent'] && $GLOBALS['reqs'][0][0] === $base . 'update.json' );

	// Newer version.
	U::forget();
	$GLOBALS['http'][ $base . 'update.json' ] = array( 'code' => 200, 'body' => json_encode( $good ) );
	$r = U::inject_update( (object) array( 'response' => array(), 'no_update' => array() ) );
	$item = $r->response['feuer-einsatzberichte/feuer-einsatzberichte.php'] ?? null;
	$ok( 'update offered', $item && '3.5.1' === $item->new_version && $base . 'feuer-einsatzberichte.zip' === $item->package );
	$ok( 'update url shows only site', 'https://wdmin.com/' === $item->url );
	$n = count( $GLOBALS['reqs'] );
	U::inject_update( (object) array( 'response' => array(), 'no_update' => array() ) );
	$ok( 'cached', $n === count( $GLOBALS['reqs'] ) );

	// Same version: no update.
	U::forget();
	$GLOBALS['http'][ $base . 'update.json' ] = array( 'code' => 200, 'body' => json_encode( array( 'version' => '3.5.0-rc.8' ) + $good ) );
	$r = U::inject_update( (object) array( 'response' => array(), 'no_update' => array() ) );
	$ok( 'same version: no_update', array() === $r->response && isset( $r->no_update['feuer-einsatzberichte/feuer-einsatzberichte.php'] ) );

	// Details window hides the folder.
	U::forget();
	$GLOBALS['http'][ $base . 'update.json' ] = array( 'code' => 200, 'body' => json_encode( $good ) );
	$info = U::plugin_information( false, 'plugin_information', (object) array( 'slug' => 'feuer-einsatzberichte' ) );
	$ok( 'details no folder', ! str_contains( json_encode( $info ), 'projekt' ) && '' === $info->download_link );
	$ok( 'details other plugin untouched', false === U::plugin_information( false, 'plugin_information', (object) array( 'slug' => 'akismet' ) ) );

	// Package check.
	$hx = array( 'plugin' => 'feuer-einsatzberichte/feuer-einsatzberichte.php' );
	$GLOBALS['zips'][ $base . 'feuer-einsatzberichte.zip' ] = $pkg;
	$f = U::verify_package( false, $base . 'feuer-einsatzberichte.zip', null, $hx );
	$ok( 'good package passes', is_string( $f ) && $pkg === file_get_contents( $f ) );
	$ok( 'download anonymous', array( 'Feuer-Einsatz/3.5.0-rc.8' ) === array_unique( $GLOBALS['dl'] ) );
	$GLOBALS['zips'][ $base . 'feuer-einsatzberichte.zip' ] = 'tampered';
	$e = U::verify_package( false, $base . 'feuer-einsatzberichte.zip', null, $hx );
	$ok( 'tampered refused', is_wp_error( $e ) && ! str_contains( $e->get_error_message(), 'projekt' ) );
	unset( $GLOBALS['zips'][ $base . 'feuer-einsatzberichte.zip' ] );
	$e = U::verify_package( false, $base . 'feuer-einsatzberichte.zip', null, $hx );
	$ok( 'download error hides address', is_wp_error( $e ) && ! str_contains( $e->get_error_message(), 'projekt' ) );
	$e = U::verify_package( false, $base . 'alt/feuer-einsatz-3.4.zip', null, $hx );
	$ok( 'other package for us refused', is_wp_error( $e ) );
	$ok( 'other plugin untouched', false === U::verify_package( false, 'https://downloads.wordpress.org/x.zip', null, array( 'plugin' => 'akismet/akismet.php' ) ) );

	echo $fail ? "$fail failed\n" : "plugin-updater OK\n";
	exit( $fail ? 1 : 0 );
}
