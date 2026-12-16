<?php
/**
 * Typed access to the plugin's own settings with defaults and sanitizing.
 * Each tab of the settings page owns one option (or an existing legacy option).
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Settings {
	public const GENERAL = 'feuer_einsatz_general_settings';
	public const PUBLIC  = 'feuer_einsatz_public_settings';
	public const MEDIA   = 'feuer_einsatz_media_settings';
	public const ACCESS  = 'feuer_einsatz_access_settings';

	public static function defaults( string $option ): array {
		return match ( $option ) {
			self::GENERAL => array( 'default_city' => 'Hamburg', 'number_prefix' => '' ),
			self::PUBLIC  => array( 'show_map' => true, 'show_photos' => true, 'map_display' => 'interactive', 'show_organizations' => true, 'show_categories' => true, 'per_page' => 10 ),
			self::MEDIA   => array( 'max_photos' => 20, 'public_max_px' => 1600, 'jpeg_quality' => 85 ),
			self::ACCESS  => array( 'edit_roles' => array( 'administrator', 'editor', 'author' ), 'statistics_roles' => array( 'administrator', 'editor', 'author' ) ),
			default       => array(),
		};
	}

	public static function get( string $option, string $key ) {
		$all = self::all( $option );
		return $all[ $key ] ?? null;
	}

	public static function all( string $option ): array {
		$saved = get_option( $option, array() );
		return self::sanitize( $option, is_array( $saved ) ? $saved : array() );
	}

	public static function sanitize( string $option, $input ): array {
		$input    = is_array( $input ) ? $input : array();
		$defaults = self::defaults( $option );
		$bool     = static fn( string $key ) => array_key_exists( $key, $input ) ? ! empty( $input[ $key ] ) && '0' !== $input[ $key ] : $defaults[ $key ];
		$int      = static fn( string $key, int $min, int $max ) => isset( $input[ $key ] ) && is_numeric( $input[ $key ] ) ? min( $max, max( $min, (int) $input[ $key ] ) ) : $defaults[ $key ];
		$roles    = static function ( string $key ) use ( $input, $defaults ): array {
			if ( ! isset( $input[ $key ] ) || ! is_array( $input[ $key ] ) ) {
				return $defaults[ $key ];
			}
			$known  = function_exists( 'wp_roles' ) ? array_keys( wp_roles()->roles ) : array();
			$chosen = array_values( array_intersect( array_map( 'sanitize_key', $input[ $key ] ), $known ) );
			return array_values( array_unique( array_merge( array( 'administrator' ), $chosen ) ) );
		};
		return match ( $option ) {
			self::GENERAL => array(
				'default_city'  => isset( $input['default_city'] ) ? mb_substr( sanitize_text_field( (string) $input['default_city'] ), 0, 100 ) : $defaults['default_city'],
				'number_prefix' => isset( $input['number_prefix'] ) ? preg_replace( '/[^A-Za-z0-9-]/', '', mb_substr( (string) $input['number_prefix'], 0, 12 ) ) : $defaults['number_prefix'],
			),
			self::PUBLIC => array(
				'show_map'           => $bool( 'show_map' ),
				'show_photos'        => $bool( 'show_photos' ),
				'map_display'        => isset( $input['map_display'] ) && in_array( $input['map_display'], array( 'interactive', 'static', 'static_then_interactive' ), true ) ? $input['map_display'] : $defaults['map_display'],
				'show_organizations' => $bool( 'show_organizations' ),
				'show_categories'    => $bool( 'show_categories' ),
				'per_page'           => $int( 'per_page', 5, 100 ),
			),
			self::MEDIA => array(
				'max_photos'    => $int( 'max_photos', 1, 100 ),
				'public_max_px' => $int( 'public_max_px', 640, 4000 ),
				'jpeg_quality'  => $int( 'jpeg_quality', 50, 95 ),
			),
			self::ACCESS => array(
				'edit_roles'       => $roles( 'edit_roles' ),
				'statistics_roles' => $roles( 'statistics_roles' ),
			),
			default => array(),
		};
	}

	/** Per-report override of the public map/photo switches: '' = default, 'show', 'hide'. */
	public static function report_shows( int $report_id, string $what ): bool {
		$default = (bool) self::get( self::PUBLIC, 'map' === $what ? 'show_map' : 'show_photos' );
		$value   = (string) get_post_meta( $report_id, '_feuer_einsatz_public_' . ( 'map' === $what ? 'map' : 'photos' ), true );
		return 'show' === $value ? true : ( 'hide' === $value ? false : $default );
	}
}
