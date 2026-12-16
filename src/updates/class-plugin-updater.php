<?php
/**
 * Offers new versions of this plugin from the developer website.
 *
 * WordPress asks the developer website for a small manifest (update.json) and shows the
 * update in Dashboard → Updates and the plugin list as usual. Before WordPress installs
 * the package, its SHA-256 is checked against the manifest; the backup of Update_Guard
 * still runs before the files are replaced.
 *
 * The address of the manifest is never shown in the admin: the details window, the
 * plugin list and error messages only name the developer website (Author_Info::URL).
 * Requests carry no address of this site, only "Feuer-Einsatz/<version>".
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Updates;

use FeuerEinsatz\Core\Author_Info;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Plugin_Updater {
	public const SLUG      = 'feuer-einsatzberichte';
	public const CACHE     = 'feuer_einsatz_update_manifest';
	public const CACHE_TTL = 6 * HOUR_IN_SECONDS;
	public const HOSTS     = array( 'wdmin.com', 'www.wdmin.com' );

	public static function register(): void {
		add_filter( 'pre_set_site_transient_update_plugins', array( self::class, 'inject_update' ) );
		add_filter( 'plugins_api', array( self::class, 'plugin_information' ), 20, 3 );
		add_filter( 'upgrader_pre_download', array( self::class, 'verify_package' ), 10, 4 );
		add_action( 'upgrader_process_complete', array( self::class, 'forget' ), 10, 0 );
	}

	/** Folder of this plugin on the developer website. Built here only, never printed. */
	public static function base_url(): string {
		$url = 'https://' . implode( '/', array( 'wdmin.com', 'projekt', 'plugins', self::SLUG ) ) . '/';
		/** Lets a test site point to a copy of the developer folder. Must stay on wdmin.com. */
		$url = (string) apply_filters( 'feuer_einsatz_update_base_url', $url );
		return self::allowed_url( $url ) ? trailingslashit( $url ) : '';
	}

	public static function allowed_url( string $url ): bool {
		$parts = wp_parse_url( $url );
		return is_array( $parts ) && 'https' === ( $parts['scheme'] ?? '' ) && in_array( strtolower( (string) ( $parts['host'] ?? '' ) ), self::HOSTS, true ) && ! isset( $parts['user'] ) && ! isset( $parts['port'] );
	}

	/**
	 * Checks a decoded manifest. Returns the fields WordPress needs, or null.
	 *
	 * @param mixed $data Decoded update.json.
	 */
	public static function validate( $data ): ?array {
		if ( ! is_array( $data ) ) return null;
		$version = (string) ( $data['version'] ?? '' );
		$package = (string) ( $data['package_url'] ?? '' );
		$hash    = strtolower( (string) ( $data['package_hash'] ?? '' ) );
		if ( self::SLUG !== ( $data['slug'] ?? '' ) || ! preg_match( '/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.]+)?$/', $version ) ) return null;
		if ( ! self::allowed_url( $package ) || ! preg_match( '/^[0-9a-f]{64}$/', $hash ) || 'sha256' !== strtolower( (string) ( $data['package_hash_algorithm'] ?? '' ) ) ) return null;
		$sections = array();
		foreach ( (array) ( $data['sections'] ?? array() ) as $key => $html ) {
			if ( in_array( $key, array( 'description', 'installation', 'changelog' ), true ) && is_string( $html ) ) $sections[ $key ] = wp_kses_post( $html );
		}
		return array(
			'version'      => $version,
			'package'      => $package,
			'hash'         => $hash,
			'requires'     => (string) ( $data['requires'] ?? '' ),
			'tested'       => (string) ( $data['tested'] ?? '' ),
			'requires_php' => (string) ( $data['requires_php'] ?? '' ),
			'last_updated' => (string) ( $data['last_updated'] ?? '' ),
			'sections'     => $sections,
		);
	}

	/** @return array|null Valid manifest, cached for six hours (a failed check for one hour). */
	public static function manifest( bool $fresh = false ): ?array {
		$cached = $fresh ? false : get_site_transient( self::CACHE );
		if ( is_array( $cached ) ) {
			return $cached['manifest'] ?? null;
		}
		$manifest = null;
		$base     = self::base_url();
		if ( '' !== $base ) {
			$response = wp_remote_get(
				$base . 'update.json',
				array(
					'timeout'     => 10,
					'redirection' => 2,
					'user-agent'  => self::user_agent(),
					'headers'     => array( 'Accept' => 'application/json' ),
				)
			);
			if ( ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response ) ) {
				$manifest = self::validate( json_decode( (string) wp_remote_retrieve_body( $response ), true ) );
			}
		}
		set_site_transient( self::CACHE, array( 'manifest' => $manifest ), $manifest ? self::CACHE_TTL : HOUR_IN_SECONDS );
		return $manifest;
	}

	/** No address of this site, unlike the WordPress default. */
	public static function user_agent(): string {
		return 'Feuer-Einsatz/' . FEUER_EINSATZ_VERSION;
	}

	public static function forget(): void {
		delete_site_transient( self::CACHE );
	}

	/** @param mixed $transient */
	public static function inject_update( $transient ) {
		if ( ! is_object( $transient ) ) return $transient;
		$file     = plugin_basename( FEUER_EINSATZ_FILE );
		$manifest = self::manifest();
		if ( ! $manifest ) return $transient;
		$item = (object) array(
			'id'           => Author_Info::URL,
			'slug'         => self::SLUG,
			'plugin'       => $file,
			'new_version'  => $manifest['version'],
			'url'          => Author_Info::URL,
			'package'      => $manifest['package'],
			'requires'     => $manifest['requires'],
			'tested'       => $manifest['tested'],
			'requires_php' => $manifest['requires_php'],
			'icons'        => array(),
			'banners'      => array(),
		);
		if ( version_compare( $manifest['version'], FEUER_EINSATZ_VERSION, '>' ) ) {
			$transient->response[ $file ] = $item;
			unset( $transient->no_update[ $file ] );
		} else {
			$transient->no_update[ $file ] = $item;
			unset( $transient->response[ $file ] );
		}
		return $transient;
	}

	/** Details window ("Details ansehen"). Shows the developer website only. */
	public static function plugin_information( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || ! is_object( $args ) || self::SLUG !== ( $args->slug ?? '' ) ) return $result;
		$manifest = self::manifest();
		return (object) array(
			'name'          => 'Feuer Einsatzberichte',
			'slug'          => self::SLUG,
			'version'       => $manifest['version'] ?? FEUER_EINSATZ_VERSION,
			'author'        => '<a href="' . esc_url( Author_Info::URL ) . '">' . esc_html( Author_Info::NAME ) . '</a>',
			'homepage'      => Author_Info::URL,
			'requires'      => $manifest['requires'] ?? '',
			'tested'        => $manifest['tested'] ?? '',
			'requires_php'  => $manifest['requires_php'] ?? '',
			'last_updated'  => $manifest['last_updated'] ?? '',
			'sections'      => $manifest['sections'] ?? array( 'description' => '' ),
			'download_link' => '',
		);
	}

	/**
	 * Downloads our package and checks its SHA-256 before WordPress unpacks it.
	 *
	 * @param mixed $reply
	 * @return mixed|string|WP_Error
	 */
	public static function verify_package( $reply, $package, $upgrader = null, $hook_extra = array() ) {
		if ( false !== $reply || ! is_string( $package ) || '' === $package ) return $reply;
		$ours = is_array( $hook_extra ) && plugin_basename( FEUER_EINSATZ_FILE ) === ( $hook_extra['plugin'] ?? '' );
		$manifest = self::manifest();
		if ( ! $ours && ( ! $manifest || $package !== $manifest['package'] ) ) return $reply;
		$fail = static fn(): WP_Error => new WP_Error(
			'feuer_einsatz_update_package',
			/* translators: %s: developer website */
			sprintf( __( 'Das Update von Feuer Einsatzberichte konnte nicht geprüft werden und wurde nicht installiert. Es wurde nichts verändert. Bitte später erneut versuchen oder das Paket von %s manuell hochladen.', 'feuer-einsatz' ), Author_Info::HOST )
		);
		if ( ! $manifest || $package !== $manifest['package'] || ! self::allowed_url( $package ) ) return $fail();
		if ( ! function_exists( 'wp_tempnam' ) ) require_once ABSPATH . 'wp-admin/includes/file.php';
		$file     = wp_tempnam( self::SLUG . '.zip' );
		$response = wp_safe_remote_get( $package, array( 'timeout' => 300, 'stream' => true, 'filename' => $file, 'user-agent' => self::user_agent() ) );
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) || ! is_file( $file ) ) {
			wp_delete_file( $file );
			return $fail();
		}
		if ( ! hash_equals( $manifest['hash'], (string) hash_file( 'sha256', $file ) ) ) {
			wp_delete_file( $file );
			return $fail();
		}
		return $file;
	}
}
