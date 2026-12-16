<?php
/**
 * Karte und Feuer-Cookie: welche Einwilligung je Kartendarstellung und Anbieter verlangt wird.
 * Aufruf: php tests/map-consent.php
 */
namespace {
	define( 'ABSPATH', __DIR__ );
	define( 'FEUER_EINSATZ_GOOGLE_MAPS_BROWSER_KEY', 'abcdefghijk' );
	class WP_Error {
		public function __construct( public string $code = '', public string $message = '' ) {}
		public function get_error_messages(): array { return array( $this->message ); }
	}
	$GLOBALS['options'] = array();
	$GLOBALS['admin']   = false;
	function __( $text, $domain = '' ) { return $text; }
	function esc_html__( $text, $domain = '' ) { return $text; }
	function esc_attr__( $text, $domain = '' ) { return $text; }
	function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES ); }
	function esc_attr( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES ); }
	function esc_url( $url ) { return htmlspecialchars( (string) $url, ENT_QUOTES ); }
	function get_privacy_policy_url() { return 'https://ff.example/datenschutz/'; }
	function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
	function is_admin(): bool { return $GLOBALS['admin']; }
	function get_option( $name, $default = false ) { return $GLOBALS['options'][ $name ] ?? $default; }
	function wp_json_encode( $data, $flags = 0 ) { return json_encode( $data, $flags ); }
	$GLOBALS['filters'] = array();
	function add_filter( $hook, $callback, $priority = 10 ) { $GLOBALS['filters'][ $hook ][] = $callback; }
}
namespace FeuerEinsatz\Settings {
	final class Settings {
		public const PUBLIC = 'feuer_einsatz_public_settings';
		public static function get( string $option, string $key ) { return $GLOBALS['options'][ $option ][ $key ] ?? 'interactive'; }
	}
}
namespace FeuerEinsatz\Maps {
	final class Static_Map { public static function svg( array $map ): string { return '<svg data-test="static"></svg>'; } }
}
namespace {
	require __DIR__ . '/../src/maps/class-map-provider-settings.php';
	require __DIR__ . '/../src/maps/class-map-consent.php';
	require __DIR__ . '/../src/maps/class-public-map-view.php';

	use FeuerEinsatz\Maps\Map_Consent;
	use FeuerEinsatz\Maps\Public_Map_View;

	function check( bool $ok, string $message ): void {
		if ( ! $ok ) { fwrite( STDERR, "FEHLER: $message\n" ); exit( 1 ); }
		echo "ok - $message\n";
	}
	function setup( string $display, string $provider ): void {
		$GLOBALS['options'] = array( 'feuer_einsatz_public_settings' => array( 'map_display' => $display ), 'feuer_einsatz_map_provider' => $provider );
	}
	function config_of( string $html ): ?array {
		if ( ! preg_match( '#<script type="application/json">(.*?)</script>#s', $html, $m ) ) return null;
		return json_decode( $m[1], true );
	}
	$map = array( 'label' => 'Teststraße', 'mode' => 'street', 'lines' => array( array( 'kind' => 'road', 'points' => array( array( 53.5, 9.9 ), array( 53.6, 9.9 ) ) ) ) );

	Map_Consent::register();
	check( isset( $GLOBALS['filters']['feuer_cookie_registered_services'], $GLOBALS['filters']['feuer_cookie_analytics_feuer_plugin_integrations'] ), 'Filter für Feuer-Cookie angemeldet' );

	// Ohne Feuer-Cookie: Markup wie bisher, keine Abstimmung.
	setup( 'interactive', 'osm' );
	$html = Public_Map_View::render( $map );
	check( null === ( config_of( $html )['consent'] ?? null ) && false === strpos( $html, 'data-feuer-cookie-allow-service' ), 'ohne Feuer-Cookie keine Abstimmung' );
	check( false === strpos( $html, 'tile.openstreetmap.org' ), 'keine Kachel-URL im HTML' );

	// Feuer-Cookie aktiv (Schnittstelle der Schwester-Plugins vorhanden).
	eval( 'final class Feuer_Cookie_Sister_Plugins { public static function resource_map() { return array( "feuer-einsatzberichte" => array( "openstreetmap-tiles" => array( "vendor" => "leaflet_osm", "category" => "maps" ) ) ); } }' );
	check( Map_Consent::cookie_plugin_active(), 'Feuer-Cookie erkannt' );

	$base_services = array( 'leaflet_osm' => array( 'label' => 'Leaflet / OpenStreetMap', 'category' => 'maps', 'always_visible' => false ) );

	// 1. Nur Kartenbild: nichts Externes, keine Abstimmung, kein Dienst.
	setup( 'static', 'osm' );
	$html = Public_Map_View::render( $map );
	check( false !== strpos( $html, 'data-test="static"' ) && null === config_of( $html ) && false === strpos( $html, 'feuer-einsatz-map-open' ), 'static: nur SVG, kein Ladeknopf, keine Daten für JS' );
	check( '' === Map_Consent::active_provider(), 'static: kein Anbieter braucht Einwilligung' );
	check( array() === Map_Consent::integrations( array() ), 'static: keine Ressource bei Feuer-Cookie' );
	check( ! isset( Map_Consent::services( $base_services )['google_maps'] ), 'static: kein Google-Dienst im Dialog' );
	setup( 'static', 'google' );
	check( '' === Map_Consent::active_provider() && null === config_of( Public_Map_View::render( $map ) ), 'static mit Google: ebenfalls nichts Externes' );

	// 2. Interaktiv, OpenStreetMap.
	foreach ( array( 'interactive', 'static_then_interactive' ) as $display ) {
		setup( $display, 'osm' );
		$html   = Public_Map_View::render( $map );
		$config = config_of( $html );
		check( 'leaflet_osm' === ( $config['consent']['service'] ?? '' ) && 'openstreetmap-tiles' === $config['consent']['resource'] && $display === $config['display'], "$display/osm: Einwilligung leaflet_osm verlangt" );
		check( false !== strpos( $html, 'data-feuer-cookie-allow-service="leaflet_osm"' ), "$display/osm: Freigabeknopf für leaflet_osm" );
		check( false !== strpos( $html, 'Die Karte wurde nicht geladen' ) && false !== strpos( $html, 'an die OpenStreetMap Foundation (Vereinigtes Königreich) übermittelt' ) && false !== strpos( $html, 'noch nicht zugestimmt' ) && false !== strpos( $html, 'https://osmfoundation.org/wiki/Privacy_Policy' ) && false !== strpos( $html, 'https://ff.example/datenschutz/' ), "$display/osm: Hinweiskasten erklärt Datenübermittlung und fehlende Zustimmung" );
		check( ( 'static_then_interactive' === $display ) === ( false !== strpos( $html, 'data-test="static"' ) ), "$display/osm: Kartenbild nur bei static_then_interactive" );
		$services = Map_Consent::services( $base_services );
		check( true === $services['leaflet_osm']['always_visible'] && ! isset( $services['google_maps'] ), "$display/osm: OpenStreetMap im Dialog, kein Google" );
		$integrations = Map_Consent::integrations( array() );
		check( 'tile.openstreetmap.org' === $integrations['feuer-einsatzberichte']['resources']['openstreetmap-tiles']['domain'], "$display/osm: Ressource angemeldet" );
	}

	// 3. Interaktiv, Google Maps.
	foreach ( array( 'interactive', 'static_then_interactive' ) as $display ) {
		setup( $display, 'google' );
		$html   = Public_Map_View::render( $map );
		$config = config_of( $html );
		check( 'google_maps' === ( $config['consent']['service'] ?? '' ) && 'google-maps' === $config['consent']['resource'], "$display/google: Einwilligung google_maps verlangt" );
		check( false !== strpos( $html, 'data-feuer-cookie-allow-service="google_maps"' ) && false === strpos( $html, 'maps.googleapis.com' ), "$display/google: Freigabeknopf, kein Google-Skript im HTML" );
		check( false !== strpos( $html, 'Die interaktive Karte stammt von Google Maps' ) && false !== strpos( $html, 'Weitergabe in die USA' ) && false !== strpos( $html, 'https://policies.google.com/privacy' ), "$display/google: Hinweiskasten nennt Google und USA" );
		$services = Map_Consent::services( $base_services );
		check( isset( $services['google_maps'] ) && 'maps' === $services['google_maps']['category'] && in_array( 'maps.googleapis.com', $services['google_maps']['domains'], true ) && true === $services['google_maps']['always_visible'], "$display/google: Dienst Google Maps in Kategorie Karten" );
		check( false === $services['leaflet_osm']['always_visible'], "$display/google: OpenStreetMap-Eintrag von Feuer-Cookie unverändert" );
		$integrations = Map_Consent::integrations( array( 'feuer-einsatzberichte' => array( 'resources' => array( 'other' => array( 'domain' => 'x.example' ) ) ) ) );
		check( isset( $integrations['feuer-einsatzberichte']['resources']['google-maps'], $integrations['feuer-einsatzberichte']['resources']['other'] ), "$display/google: Ressource ergänzt, fremde Einträge bleiben" );
	}

	// 4. Google ohne Schlüssel: Karte fällt auf Kartenbild zurück bzw. zeigt Fehler, nichts zu erlauben.
	setup( 'interactive', 'google' );
	$saved = $GLOBALS['options'];
	$GLOBALS['options']['feuer_einsatz_map_provider'] = 'unbekannt';
	check( '' === Map_Consent::active_provider(), 'ungültiger Anbieter: keine Einwilligung angemeldet' );
	$GLOBALS['options'] = $saved;

	// 5. Vorschau im Editor (Backend): keine Abstimmung, Klick bleibt die Freigabe.
	$GLOBALS['admin'] = true;
	setup( 'interactive', 'osm' );
	$html = Public_Map_View::render( $map );
	check( ! isset( config_of( $html )['consent'] ) && false === strpos( $html, 'data-feuer-cookie-allow-service' ), 'Backend-Vorschau ohne Feuer-Cookie-Abstimmung' );
	$GLOBALS['admin'] = false;

	echo "Alle Kartenvarianten geprüft.\n";
}
