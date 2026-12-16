<?php
/** Read-only comparison of portable plugin settings. */
namespace FeuerEinsatz\Archives;

use WP_Error;
use ZipArchive;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Settings_Plan_Batch {
	/** @return array<int, array<string, mixed>>|WP_Error */
	public function plan( ZipArchive $zip, array $descriptor ) {
		if ( 'settings' !== ( $descriptor['kind'] ?? null ) ) return self::error( 'part_invalid', 'Für den Einstellungsplan wurde keine Einstellungsportion angegeben.' );
		$records = ( new Portable_Record_Reader() )->read_part( $zip, $descriptor );
		if ( is_wp_error( $records ) ) return $records;
		if ( 1 !== count( $records ) ) return self::error( 'record_count', 'Eine Einstellungsportion muss genau einen Datensatz enthalten. Der Importplan wurde gestoppt.' );
		$result = $this->plan_record( $records[0] );
		return is_wp_error( $result ) ? $result : array( $result );
	}

	/** @return array<string,mixed>|WP_Error */
	public function plan_record( array $record ) {
		if ( ! is_string( $record['uuid'] ?? null ) || 1 !== preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/iD', $record['uuid'] ) || ! is_array( $record['data'] ?? null ) ) return self::error( 'record_invalid', 'Der archivierte Einstellungsdatensatz enthält keine gültige UUID oder Datenstruktur.' );
		$data = $record['data'];
		$map = self::option_map();
		$missing = array_diff( array_keys( $map ), array_keys( $data ) );
		$unknown = array_diff( array_keys( $data ), array_keys( $map ) );
		if ( $missing || $unknown ) return new WP_Error( 'feuer_einsatz_archive_settings_plan_fields_incomplete', sprintf( __( 'Die archivierten Einstellungen können nicht vollständig verglichen werden. Fehlende Felder: %1$s. Unbekannte Felder: %2$s. Der Importplan wurde gestoppt; es wurden keine Einstellungen übernommen.', 'feuer-einsatz' ), $missing ? implode( ', ', $missing ) : '–', $unknown ? implode( ', ', array_map( 'strval', $unknown ) ) : '–' ) );
		$station = $data['public_station'] ?? null;
		if ( ! is_array( $station ) || ! in_array( $data['include_pedestrian'] ?? null, array( 0, 1 ), true ) || ! in_array( $data['organizations_enabled'] ?? null, array( 0, 1 ), true ) ) return self::error( 'settings_invalid', 'Die archivierten Karten- oder Organisationseinstellungen haben ein ungültiges Format.' );
		if ( ! in_array( $data['map_provider'], array( 'osm', 'google' ), true ) ) return self::error( 'map_provider_invalid', 'Der archivierte Kartenanbieter ist ungültig. Der Importplan wurde gestoppt.' );
		if ( ! empty( $station['show'] ) && ( ! is_string( $station['label'] ?? null ) || '' === trim( $station['label'] ) || strlen( $station['label'] ) > 150 || ! is_numeric( $station['lat'] ?? null ) || ! is_numeric( $station['lng'] ?? null ) || ! is_finite( (float) $station['lat'] ) || ! is_finite( (float) $station['lng'] ) || abs( (float) $station['lat'] ) > 90 || abs( (float) $station['lng'] ) > 180 ) ) return self::error( 'station_invalid', 'Die archivierte öffentliche Feuerwehrmarkierung enthält einen ungültigen Namen oder ungültige Koordinaten.' );
		if ( isset( $data['ai_settings'] ) ) {
			$ai = $data['ai_settings'];
			if ( ! is_array( $ai ) || ! is_bool( $ai['enabled'] ?? null ) || ! in_array( $ai['provider'] ?? null, array( 'openai', 'claude', 'deepseek', 'ollama' ), true ) || ! is_string( $ai['model'] ?? null ) || strlen( $ai['model'] ) > 200 || preg_match( '/[\x00-\x1f\x7f]/', $ai['model'] ) || $ai['model'] !== trim( $ai['model'] ) || ( $ai['enabled'] && '' === $ai['model'] ) || ! is_string( $ai['ollama_base'] ?? null ) || $ai['ollama_base'] !== rtrim( trim( $ai['ollama_base'] ), '/' ) || count( $ai ) !== 4 ) return self::error( 'ai_settings_invalid', 'Die archivierten KI-Einstellungen sind unvollständig oder ungültig. Der Importplan wurde gestoppt.' );
			$base = ( new \FeuerEinsatz\Ai\Provider_Request() )->ollama_models( $ai['ollama_base'] );
			if ( is_wp_error( $base ) ) return $base;
		}
		$changes = array();
		foreach ( $map as $key => $option ) {
			if ( str_ends_with( $key, '_endpoint' ) && ( ! is_string( $data[ $key ] ) || ! str_starts_with( $data[ $key ], 'https://' ) || ! wp_http_validate_url( $data[ $key ] ) ) ) return self::error( 'endpoint_invalid', 'Ein archivierter Geodienst-Endpunkt ist keine gültige öffentlich erreichbare HTTPS-Adresse.' );
			$local = get_option( $option[0], $option[1] );
			if ( in_array( $key, array( 'include_pedestrian', 'organizations_enabled' ), true ) ) $local = (int) $local;
			if ( $local !== $data[ $key ] ) $changes[ $key ] = array( 'local' => $local, 'source' => $data[ $key ] );
		}
		return array( 'uuid' => strtolower( $record['uuid'] ), 'action' => $changes ? 'conflict_settings' : 'skip_identical', 'changes' => $changes );
	}

	/** @return array<string,array{0:string,1:mixed}> */
	public static function option_map(): array {
		return array( 'public_station' => array( 'feuer_einsatz_public_station', array() ), 'include_pedestrian' => array( 'feuer_einsatz_map_include_pedestrian', 1 ), 'organizations_enabled' => array( 'feuer_einsatz_feature_organizations_enabled', 1 ), 'nominatim_endpoint' => array( 'feuer_einsatz_nominatim_endpoint', 'https://nominatim.openstreetmap.org/search' ), 'overpass_endpoint' => array( 'feuer_einsatz_overpass_endpoint', 'https://overpass-api.de/api/interpreter' ), 'map_provider' => array( 'feuer_einsatz_map_provider', 'osm' ), 'ai_settings' => array( 'feuer_einsatz_ai_settings', array( 'enabled' => false, 'provider' => 'ollama', 'model' => '', 'ollama_base' => 'http://127.0.0.1:11434' ) ) );
	}

	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_archive_settings_plan_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
