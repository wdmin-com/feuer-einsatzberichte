<?php
/**
 * Route table and shared helpers of the private REST API v1.
 *
 * Namespace feuer-einsatz/v1. The older public routes /reports and
 * /reports/{id} (Reports\Public_Api) stay unchanged next to these.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Api;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Api_Rest {
	public const NAMESPACE   = 'feuer-einsatz/v1';
	public const API_VERSION = '1.0';

	public static function register(): void {
		Api_Access::register();
		Api_Keys::register();
		Api_Modified_Time::register();
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	public static function routes(): void {
		$scope = static fn( string $cap ) => static fn() => Api_Access::require_scope( $cap );
		$id    = array( 'id' => array( 'validate_callback' => static fn( $v ) => is_numeric( $v ) && (int) $v > 0 ) );

		self::route( '/info', 'GET', array( self::class, 'info' ), static fn() => Api_Access::require_scope( '' ) );

		// Einsätze.
		self::route( '/einsaetze', 'GET', array( Api_Reports::class, 'list' ), $scope( Api_Access::REPORTS_READ ), Api_Reports::list_args() );
		self::route( '/einsaetze', 'POST', array( Api_Reports::class, 'create' ), $scope( Api_Access::REPORTS_WRITE ) );
		self::route( '/einsaetze/(?P<id>\d+)', 'GET', array( Api_Reports::class, 'get' ), $scope( Api_Access::REPORTS_READ ), $id );
		self::route( '/einsaetze/(?P<id>\d+)', 'PATCH', array( Api_Reports::class, 'update' ), $scope( Api_Access::REPORTS_WRITE ), $id );
		self::route( '/einsaetze/(?P<id>\d+)', 'DELETE', array( Api_Reports::class, 'trash' ), $scope( Api_Access::REPORTS_WRITE ), $id );
		self::route( '/einsaetze/(?P<id>\d+)/status', 'POST', array( Api_Reports::class, 'change_status' ), $scope( Api_Access::REPORTS_WRITE ), $id );
		self::route( '/einsaetze/(?P<id>\d+)/teilnehmer', 'GET', array( Api_Reports::class, 'list_participants' ), $scope( Api_Access::REPORTS_READ ), $id );
		self::route( '/einsaetze/(?P<id>\d+)/teilnehmer', 'POST', array( Api_Reports::class, 'add_participant' ), $scope( Api_Access::REPORTS_WRITE ), $id );
		self::route( '/einsaetze/(?P<id>\d+)/teilnehmer/(?P<assignment_id>\d+)', 'DELETE', array( Api_Reports::class, 'remove_participant' ), $scope( Api_Access::REPORTS_WRITE ), $id );

		// Mannschaft.
		self::route( '/mannschaft', 'GET', array( Api_People::class, 'list' ), $scope( Api_Access::PEOPLE_READ ) );
		self::route( '/mannschaft', 'POST', array( Api_People::class, 'create' ), $scope( Api_Access::PEOPLE_WRITE ) );
		self::route( '/mannschaft/(?P<id>\d+)', 'GET', array( Api_People::class, 'get' ), $scope( Api_Access::PEOPLE_READ ), $id );
		self::route( '/mannschaft/(?P<id>\d+)', 'PATCH', array( Api_People::class, 'update' ), $scope( Api_Access::PEOPLE_WRITE ), $id );
		self::route( '/mannschaft/(?P<id>\d+)/status', 'POST', array( Api_People::class, 'set_status' ), $scope( Api_Access::PEOPLE_WRITE ), $id );

		// Kategorien und Organisationen.
		self::route( '/kategorien', 'GET', array( Api_Terms::class, 'list_categories' ), $scope( Api_Access::REPORTS_READ ) );
		self::route( '/kategorien', 'POST', array( Api_Terms::class, 'create_category' ), $scope( Api_Access::CATEGORIES_WRITE ) );
		self::route( '/kategorien/(?P<id>\d+)', 'PATCH', array( Api_Terms::class, 'update_category' ), $scope( Api_Access::CATEGORIES_WRITE ), $id );
		self::route( '/organisationen', 'GET', array( Api_Terms::class, 'list_organizations' ), $scope( Api_Access::REPORTS_READ ) );

		// Statistik und Synchronisierung.
		self::route( '/statistik', 'GET', array( Api_Statistics::class, 'get' ), $scope( Api_Access::STATISTICS_READ ) );
		self::route( '/aenderungen', 'GET', array( Api_Changes::class, 'list' ), static function ( \WP_REST_Request $request ) {
			$type = (string) $request->get_param( 'typ' );
			return Api_Access::require_scope( 'mannschaft' === $type ? Api_Access::PEOPLE_READ : Api_Access::REPORTS_READ );
		} );
	}

	/**
	 * @param callable             $callback Route callback.
	 * @param callable             $permission Permission callback.
	 * @param array<string, mixed> $args Route arguments.
	 */
	private static function route( string $path, string $method, callable $callback, callable $permission, array $args = array() ): void {
		register_rest_route(
			self::NAMESPACE,
			$path,
			array(
				'methods'             => $method,
				'callback'            => static function ( \WP_REST_Request $request ) use ( $callback ) {
					$result = $callback( $request );
					return is_wp_error( $result ) ? self::error( $result ) : $result;
				},
				'permission_callback' => $permission,
				'args'                => $args,
			)
		);
	}

	/** GET /info: version and the scopes of the signed-in account. */
	public static function info(): \WP_REST_Response {
		$user = wp_get_current_user();
		$key  = Api_Keys::current();
		return new \WP_REST_Response(
			array(
				'api_version'    => self::API_VERSION,
				'plugin_version' => defined( 'FEUER_EINSATZ_VERSION' ) ? FEUER_EINSATZ_VERSION : '',
				'user'           => array( 'id' => (int) $user->ID, 'login' => (string) $user->user_login, 'name' => (string) $user->display_name ),
				'scopes'         => Api_Access::current_scopes(),
				'auth'           => $key ? 'api_key' : 'wordpress',
				'key'            => $key ? array( 'name' => (string) $key['name'], 'access' => (string) $key['access'], 'hint' => (string) $key['hint'] ) : null,
				'server_time'    => gmdate( 'Y-m-d\TH:i:s\Z' ),
			),
			200
		);
	}

	/**
	 * Gives a service error an HTTP status; the error codes stay as the services named them.
	 */
	public static function error( \WP_Error $error ): \WP_Error {
		$code = (string) $error->get_error_code();
		$data = $error->get_error_data( $code );
		if ( is_array( $data ) && isset( $data['status'] ) ) {
			return $error;
		}
		$status = self::status_for( $code );
		$extra  = array( 'status' => $status );
		$saved  = absint( $error->get_error_data( 'feuer_einsatz_partial_save' ) );
		if ( $saved > 0 ) {
			$extra['report_id'] = $saved;
		}
		$messages = $error->get_error_messages();
		$out      = new \WP_Error( $code, implode( ' ', array_unique( $messages ) ), $extra );
		return $out;
	}

	public static function status_for( string $code ): int {
		if ( str_contains( $code, 'identity_conflict' ) || str_contains( $code, 'identity_corrupt' ) ) {
			return 500;
		}
		if ( str_contains( $code, 'forbidden' ) ) {
			return 403;
		}
		if ( str_contains( $code, 'not_found' ) || 1 === preg_match( '/(report|person|post|identity)_missing$/', $code ) ) {
			return 404;
		}
		if ( str_contains( $code, 'conflict' ) || str_contains( $code, 'not_editable' ) || str_contains( $code, 'locked' ) || str_ends_with( $code, 'status_invalid' ) || str_contains( $code, 'disabled' ) ) {
			return 409;
		}
		if ( 'feuer_einsatz_unavailable' === $code ) {
			return 503;
		}
		if ( str_contains( $code, '_failed' ) ) {
			return 500;
		}
		return 400;
	}

	/** Reads the JSON (or form) body as an array. */
	public static function body( \WP_REST_Request $request ): array {
		$json = $request->get_json_params();
		if ( is_array( $json ) ) {
			return $json;
		}
		$body = $request->get_body_params();
		return is_array( $body ) ? $body : array();
	}

	public static function bad_request( string $code, string $message, int $status = 400 ): \WP_Error {
		return new \WP_Error( 'feuer_einsatz_api_' . $code, $message, array( 'status' => $status ) );
	}

	/** MySQL GMT datetime to ISO 8601 UTC, '' stays null. */
	public static function iso( ?string $gmt ): ?string {
		if ( null === $gmt || '' === $gmt || str_starts_with( $gmt, '0000' ) ) {
			return null;
		}
		return str_replace( ' ', 'T', $gmt ) . 'Z';
	}

	/** ISO 8601 (any zone) to MySQL GMT datetime, or null when invalid. */
	public static function gmt_from_iso( string $value ): ?string {
		$value = trim( $value );
		if ( '' === $value || ! preg_match( '/^\d{4}-\d{2}-\d{2}([T ]\d{2}:\d{2}(:\d{2})?)?(Z|[+-]\d{2}:?\d{2})?$/D', $value ) ) {
			return null;
		}
		try {
			$date = new \DateTimeImmutable( $value, new \DateTimeZone( 'UTC' ) );
		} catch ( \Exception $e ) {
			return null;
		}
		return $date->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/** Paging numbers from a request: page from 1, per_page 1..100. */
	public static function paging( \WP_REST_Request $request, int $default = 20 ): array {
		$page     = max( 1, min( 100000, absint( $request->get_param( 'page' ) ?: 1 ) ) );
		$per_page = max( 1, min( 100, absint( $request->get_param( 'per_page' ) ?: $default ) ) );
		return array( $page, $per_page );
	}

	/** List answer with WordPress' usual X-WP-Total headers. */
	public static function list_response( array $items, int $total, int $page, int $per_page, array $extra = array() ): \WP_REST_Response {
		$pages    = (int) ceil( $total / max( 1, $per_page ) );
		$response = new \WP_REST_Response( array_merge( array( 'items' => $items, 'page' => $page, 'per_page' => $per_page, 'total' => $total, 'total_pages' => $pages ), $extra ), 200 );
		$response->header( 'X-WP-Total', (string) $total );
		$response->header( 'X-WP-TotalPages', (string) $pages );
		return $response;
	}
}
