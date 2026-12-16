<?php
/**
 * Who may use the private REST API v1, and with which scope.
 *
 * Scopes are separate WordPress capabilities, so reading and writing are
 * granted independently. Administrators hold all scopes. Two roles are
 * provided for integration accounts (Telegram bot, Nextcloud sync) that
 * sign in with a WordPress application password:
 * - feuer_einsatz_api_reader: read reports, Mannschaft and statistics;
 * - feuer_einsatz_api_editor: additionally create and change reports,
 *   participants, local Mannschaft entries and categories. Publishing stays
 *   with people (scope reports_publish is not part of the role).
 *
 * These roles hold no WordPress capability beyond "read". While one of their
 * API requests runs, the post capabilities the plugin's own services check
 * are granted for exactly that request (see elevate()).
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Api;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Api_Access {
	public const REPORTS_READ     = 'feuer_einsatz_api_reports_read';
	public const REPORTS_WRITE    = 'feuer_einsatz_api_reports_write';
	public const REPORTS_PUBLISH  = 'feuer_einsatz_api_reports_publish';
	public const PEOPLE_READ      = 'feuer_einsatz_api_people_read';
	public const PEOPLE_WRITE     = 'feuer_einsatz_api_people_write';
	public const CATEGORIES_WRITE = 'feuer_einsatz_api_categories_write';
	public const STATISTICS_READ  = 'feuer_einsatz_api_statistics_read';

	public const ROLE_READER = 'feuer_einsatz_api_reader';
	public const ROLE_EDITOR = 'feuer_einsatz_api_editor';

	private const ROLES_VERSION        = '1';
	private const ROLES_VERSION_OPTION = 'feuer_einsatz_api_roles_version';

	/** Scope names as they appear in API answers and docs. */
	public const SCOPES = array(
		'reports_read'     => self::REPORTS_READ,
		'reports_write'    => self::REPORTS_WRITE,
		'reports_publish'  => self::REPORTS_PUBLISH,
		'people_read'      => self::PEOPLE_READ,
		'people_write'     => self::PEOPLE_WRITE,
		'categories_write' => self::CATEGORIES_WRITE,
		'statistics_read'  => self::STATISTICS_READ,
	);

	/** WordPress capabilities the plugin services check, per scope, granted only during an API request. */
	private const ELEVATION = array(
		self::REPORTS_WRITE    => array( 'read', 'edit_posts', 'edit_others_posts', 'edit_private_posts', 'read_private_posts', 'delete_posts', 'delete_others_posts', 'delete_private_posts' ),
		self::REPORTS_PUBLISH  => array( 'publish_posts', 'edit_published_posts' ),
		self::CATEGORIES_WRITE => array( 'manage_categories' ),
	);

	/** @var array<int, string> Scopes of the running API request, empty outside of it. */
	private static array $active = array();
	private static int $active_user = 0;

	public static function register(): void {
		add_filter( 'user_has_cap', array( self::class, 'user_has_cap' ), 20, 4 );
		add_action( 'init', array( self::class, 'ensure_roles' ), 12 );
		add_filter( 'rest_request_after_callbacks', array( self::class, 'end_request' ), 999 );
	}

	/** @return array<string, array<int, string>> Role => scope capabilities. */
	public static function role_scopes(): array {
		return array(
			self::ROLE_READER => array( self::REPORTS_READ, self::PEOPLE_READ, self::STATISTICS_READ ),
			self::ROLE_EDITOR => array( self::REPORTS_READ, self::REPORTS_WRITE, self::PEOPLE_READ, self::PEOPLE_WRITE, self::CATEGORIES_WRITE, self::STATISTICS_READ ),
		);
	}

	/** Creates or updates the two integration roles once per roles version. */
	public static function ensure_roles(): void {
		if ( self::ROLES_VERSION === get_option( self::ROLES_VERSION_OPTION ) || ! function_exists( 'add_role' ) ) {
			return;
		}
		$labels = array(
			self::ROLE_READER => __( 'Einsatzberichte-API (lesen)', 'feuer-einsatz' ),
			self::ROLE_EDITOR => __( 'Einsatzberichte-API (schreiben)', 'feuer-einsatz' ),
		);
		foreach ( self::role_scopes() as $role_name => $scopes ) {
			$caps = array( 'read' => true );
			foreach ( $scopes as $scope ) {
				$caps[ $scope ] = true;
			}
			remove_role( $role_name );
			add_role( $role_name, $labels[ $role_name ], $caps );
		}
		update_option( self::ROLES_VERSION_OPTION, self::ROLES_VERSION, false );
	}

	/**
	 * Administrators hold every scope; integration accounts get the service
	 * capabilities only while their own API request runs.
	 *
	 * @param array<string, bool> $allcaps All capabilities of the user.
	 * @param array<int, string>  $caps Required primitive capabilities.
	 * @param array<int, mixed>   $args Requested capability and arguments.
	 * @param \WP_User            $user User being checked.
	 * @return array<string, bool>
	 */
	public static function user_has_cap( array $allcaps, array $caps, array $args, $user ): array {
		if ( ! empty( $allcaps['manage_options'] ) ) {
			foreach ( self::SCOPES as $scope ) {
				$allcaps[ $scope ] = true;
			}
		}
		if ( self::$active && $user instanceof \WP_User && $user->ID === self::$active_user ) {
			foreach ( self::$active as $scope ) {
				foreach ( self::ELEVATION[ $scope ] ?? array() as $cap ) {
					$allcaps[ $cap ] = true;
				}
			}
		}
		return $allcaps;
	}

	/** @return array<int, string> Scope names (keys of SCOPES) the current user holds. */
	public static function current_scopes(): array {
		$out = array();
		foreach ( self::SCOPES as $name => $cap ) {
			if ( current_user_can( $cap ) ) {
				$out[] = $name;
			}
		}
		return $out;
	}

	/**
	 * Permission check for a route; on success starts the request elevation.
	 *
	 * @param string $scope Required scope capability; '' accepts any API scope.
	 * @return true|\WP_Error
	 */
	public static function require_scope( string $scope ) {
		if ( ! self::enabled() ) {
			return new \WP_Error( 'feuer_einsatz_api_disabled', __( 'Die Einsatzberichte-API ist auf dieser Website ausgeschaltet.', 'feuer-einsatz' ), array( 'status' => 503 ) );
		}
		if ( ! is_user_logged_in() ) {
			return new \WP_Error( 'feuer_einsatz_api_unauthenticated', __( 'Anmeldung erforderlich. Verwenden Sie einen WordPress-Benutzernamen mit Anwendungspasswort (HTTP Basic Auth über HTTPS).', 'feuer-einsatz' ), array( 'status' => 401 ) );
		}
		if ( '' === $scope ? ! self::current_scopes() : ! current_user_can( $scope ) ) {
			return new \WP_Error( 'feuer_einsatz_api_forbidden', sprintf( /* translators: %s: scope name */ __( 'Diesem Zugang fehlt die API-Berechtigung „%s“. Für Schreibzugriff unter Einstellungen → API-Zugang einen Schlüssel „Lesen und schreiben“ erzeugen.', 'feuer-einsatz' ), '' === $scope ? 'API' : (string) array_search( $scope, self::SCOPES, true ) ), array( 'status' => 403 ) );
		}
		self::elevate();
		return true;
	}

	/** Grants the scope's service capabilities for the rest of this request. */
	public static function elevate(): void {
		$user = wp_get_current_user();
		self::$active_user = (int) $user->ID;
		self::$active      = array();
		// Only scopes the account really holds; computed before elevation applies.
		foreach ( self::SCOPES as $cap ) {
			if ( ! empty( $user->allcaps[ $cap ] ) || user_can( $user, $cap ) ) {
				self::$active[] = $cap;
			}
		}
	}

	/** True while an API request of the given user runs with the given scope. */
	public static function active_for( int $user_id, string $scope ): bool {
		return self::$active_user === $user_id && in_array( $scope, self::$active, true );
	}

	/** Ends the elevation after the route callback. */
	public static function end_request( $response ) {
		self::$active      = array();
		self::$active_user = 0;
		return $response;
	}

	public static function enabled(): bool {
		/**
		 * Filters whether the private API v1 answers at all.
		 *
		 * @param bool $enabled Default true.
		 */
		return (bool) apply_filters( 'feuer_einsatz_api_enabled', true );
	}
}
