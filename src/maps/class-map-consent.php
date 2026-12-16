<?php
/**
 * Abstimmung der öffentlichen Karte mit dem Plugin Feuer-Cookie.
 *
 * Welche Einwilligung die Karte braucht, hängt von den Karteneinstellungen ab:
 * - „Nur Kartenbild“ (static): keine, das SVG entsteht lokal ohne Anfragen an Kartendienste.
 * - OpenStreetMap: Dienst leaflet_osm (Kartenkacheln von tile.openstreetmap.org).
 *   Leaflet selbst liegt lokal in assets/vendor und braucht keine Einwilligung.
 * - Google Maps: Dienst google_maps (Skript und Kacheln von maps.googleapis.com / maps.gstatic.com).
 *
 * Die Entscheidung fällt im Browser über window.FeuerCookieConsent, damit
 * zwischengespeicherte Seiten für alle Besucher gleich bleiben.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Maps;

use FeuerEinsatz\Settings\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Map_Consent {
	/** Plugin-Kennung, unter der Feuer-Cookie die Ressourcen der Einsatzberichte führt. */
	public const PLUGIN = 'feuer-einsatzberichte';

	/** @var array<string, array{resource:string, service:string, label:string, domains:array<int,string>, recipient:string, privacy_url:string}> */
	private const PROVIDERS = array(
		'osm'    => array(
			'resource' => 'openstreetmap-tiles',
			'service'  => 'leaflet_osm',
			'label'       => 'OpenStreetMap',
			'domains'     => array( 'tile.openstreetmap.org' ),
			'recipient'   => 'die OpenStreetMap Foundation (Vereinigtes Königreich)',
			'privacy_url' => 'https://osmfoundation.org/wiki/Privacy_Policy',
		),
		'google' => array(
			'resource' => 'google-maps',
			'service'  => 'google_maps',
			'label'       => 'Google Maps',
			'domains'     => array( 'maps.googleapis.com', 'maps.gstatic.com' ),
			'recipient'   => 'Google (Google Ireland Limited, Irland; eine Weitergabe in die USA ist möglich)',
			'privacy_url' => 'https://policies.google.com/privacy',
		),
	);

	public static function register(): void {
		add_filter( 'feuer_cookie_analytics_feuer_plugin_integrations', array( self::class, 'integrations' ) );
		add_filter( 'feuer_cookie_registered_services', array( self::class, 'services' ), 20 );
	}

	/** Feuer-Cookie mit der Schnittstelle für Schwester-Plugins ist aktiv. */
	public static function cookie_plugin_active(): bool {
		return function_exists( 'feuer_cookie_analytics_consent_allows' ) || class_exists( 'Feuer_Cookie_Sister_Plugins', false );
	}

	/**
	 * Kartenanbieter, für den Besucher eine Einwilligung brauchen, oder '' (Kartenbild / Fehler).
	 */
	public static function active_provider(): string {
		$display = (string) Settings::get( Settings::PUBLIC, 'map_display' );
		if ( 'static' === $display ) {
			return '';
		}
		$provider = ( new Map_Provider_Settings() )->get();
		if ( is_wp_error( $provider ) ) {
			return '';
		}
		return isset( self::PROVIDERS[ $provider['provider'] ] ) ? (string) $provider['provider'] : '';
	}

	/**
	 * Angaben für public-map.js oder null, wenn keine Abstimmung nötig ist.
	 *
	 * @return array{plugin:string, resource:string, service:string, label:string, recipient:string, privacy_url:string}|null
	 */
	public static function client_config( string $provider ): ?array {
		if ( ! isset( self::PROVIDERS[ $provider ] ) || ! self::cookie_plugin_active() ) {
			return null;
		}
		if ( function_exists( 'is_admin' ) && is_admin() ) {
			// Vorschau im Editor: Feuer-Cookie läuft im Backend nicht, der Klick bleibt die Freigabe.
			return null;
		}
		$entry   = self::PROVIDERS[ $provider ];
		$service = $entry['service'];
		if ( class_exists( 'Feuer_Cookie_Sister_Plugins', false ) && method_exists( 'Feuer_Cookie_Sister_Plugins', 'resource_map' ) ) {
			$map = \Feuer_Cookie_Sister_Plugins::resource_map();
			if ( ! empty( $map[ self::PLUGIN ][ $entry['resource'] ]['vendor'] ) ) {
				$service = (string) $map[ self::PLUGIN ][ $entry['resource'] ]['vendor'];
			}
		}
		return array(
			'plugin'   => self::PLUGIN,
			'resource' => $entry['resource'],
			'service'  => $service,
			'label'       => $entry['label'],
			'recipient'   => __( $entry['recipient'], 'feuer-einsatz' ),
			'privacy_url' => $entry['privacy_url'],
		);
	}

	/**
	 * Meldet die Ressource des gewählten Anbieters bei Feuer-Cookie an.
	 *
	 * @param mixed $integrations Vorhandene Anmeldungen.
	 * @return mixed
	 */
	public static function integrations( $integrations ) {
		if ( ! is_array( $integrations ) ) {
			return $integrations;
		}
		$provider = self::active_provider();
		if ( '' === $provider ) {
			return $integrations;
		}
		$entry      = self::PROVIDERS[ $provider ];
		$definition = isset( $integrations[ self::PLUGIN ] ) && is_array( $integrations[ self::PLUGIN ] ) ? $integrations[ self::PLUGIN ] : array();
		$resources  = isset( $definition['resources'] ) && is_array( $definition['resources'] ) ? $definition['resources'] : array();
		$resources[ $entry['resource'] ] = array(
			'domain'   => $entry['domains'][0],
			'category' => 'maps',
		);
		$definition['name']      = 'Feuer-Einsatzberichte';
		$definition['resources'] = $resources;
		$integrations[ self::PLUGIN ] = $definition;
		return $integrations;
	}

	/**
	 * Zeigt den Kartendienst des gewählten Anbieters im Einwilligungsdialog.
	 *
	 * @param mixed $services Dienste von Feuer-Cookie.
	 * @return mixed
	 */
	public static function services( $services ) {
		if ( ! is_array( $services ) ) {
			return $services;
		}
		$provider = self::active_provider();
		if ( 'osm' === $provider && isset( $services['leaflet_osm'] ) && is_array( $services['leaflet_osm'] ) ) {
			$services['leaflet_osm']['always_visible'] = true;
		}
		if ( 'google' === $provider && ! isset( $services['google_maps'] ) ) {
			$services['google_maps'] = array(
				'label'                    => 'Google Maps',
				'category'                 => 'maps',
				'provider'                 => 'Google Ireland Limited',
				'purpose'                  => 'Interaktive Karte in den Einsatzberichten.',
				'legal_basis'              => '§ 25 Abs. 1 TDDDG, Art. 6 Abs. 1 lit. a DSGVO',
				'description'              => 'Bei Freigabe lädt die Einsatzkarte Skripte und Kartenbilder von Google. Dabei wird Ihre IP-Adresse an Google übermittelt.',
				'privacy_url'              => 'https://policies.google.com/privacy',
				'domains'                  => self::PROVIDERS['google']['domains'],
				'cookies'                  => array(),
				'loads_external_resources' => true,
				'always_visible'           => true,
				'required'                 => false,
			);
		}
		return $services;
	}
}
