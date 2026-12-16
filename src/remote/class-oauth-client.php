<?php
/**
 * OAuth 2.0 authorization-code flow with PKCE for Microsoft (OneDrive, Outlook) and Google Calendar.
 * Client IDs and secrets come from wp-config.php; refresh tokens are stored encrypted (Secret_Box).
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Remote;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Oauth_Client {
	private const STATE = 'feuer_einsatz_oauth_state_';

	/** @var array<string, string> */
	private static array $tokens = array();

	/** @return array<string, string> */
	public static function provider( string $name ): array {
		if ( 'microsoft' === $name ) {
			$tenant = defined( 'FEUER_EINSATZ_MICROSOFT_TENANT' ) ? (string) constant( 'FEUER_EINSATZ_MICROSOFT_TENANT' ) : 'common';
			$tenant = 1 === preg_match( '/^[A-Za-z0-9.-]{1,100}$/D', $tenant ) ? $tenant : 'common';
			return array(
				'label'     => 'Microsoft (OneDrive, Outlook)',
				'authorize' => 'https://login.microsoftonline.com/' . $tenant . '/oauth2/v2.0/authorize',
				'token'     => 'https://login.microsoftonline.com/' . $tenant . '/oauth2/v2.0/token',
				'scope'     => 'offline_access User.Read Files.ReadWrite.AppFolder Calendars.ReadWrite',
				'id_const'  => 'FEUER_EINSATZ_MICROSOFT_CLIENT_ID',
				'secret_const' => 'FEUER_EINSATZ_MICROSOFT_CLIENT_SECRET',
				'option'    => 'feuer_einsatz_onedrive_credentials',
			);
		}
		return array(
			'label'     => 'Google Calendar',
			'authorize' => 'https://accounts.google.com/o/oauth2/v2/auth',
			'token'     => 'https://oauth2.googleapis.com/token',
			'scope'     => 'openid email https://www.googleapis.com/auth/calendar.events',
			'id_const'  => 'FEUER_EINSATZ_GOOGLE_CLIENT_ID',
			'secret_const' => 'FEUER_EINSATZ_GOOGLE_CLIENT_SECRET',
			'option'    => 'feuer_einsatz_calendar_credentials',
		);
	}

	public static function redirect_uri( string $name ): string {
		return admin_url( 'admin-post.php?action=feuer_einsatz_oauth_' . $name );
	}

	/** @return array{id: string, secret: string}|WP_Error */
	private static function client( string $name ) {
		$p = self::provider( $name );
		$id = defined( $p['id_const'] ) ? (string) constant( $p['id_const'] ) : '';
		$secret = defined( $p['secret_const'] ) ? (string) constant( $p['secret_const'] ) : '';
		if ( '' === $id || '' === $secret ) {
			return new WP_Error( 'feuer_einsatz_oauth_config', sprintf( __( 'In wp-config.php fehlen %1$s und %2$s. Legen Sie dafür eine App-Registrierung beim Anbieter an.', 'feuer-einsatz' ), $p['id_const'], $p['secret_const'] ) );
		}
		return array( 'id' => $id, 'secret' => $secret );
	}

	public static function configured( string $name ): bool {
		return ! is_wp_error( self::client( $name ) ) && Secret_Box::available();
	}

	/** @return string|WP_Error */
	public static function authorization_url( string $name ) {
		$client = self::client( $name );
		if ( is_wp_error( $client ) ) return $client;
		if ( ! Secret_Box::available() ) return new WP_Error( 'feuer_einsatz_oauth_key', __( 'In wp-config.php fehlt FEUER_EINSATZ_CREDENTIAL_KEY; ohne ihn können keine Zugangsdaten gespeichert werden.', 'feuer-einsatz' ) );
		$p = self::provider( $name );
		$state = bin2hex( random_bytes( 32 ) );
		$verifier = rtrim( strtr( base64_encode( random_bytes( 48 ) ), '+/', '-_' ), '=' );
		set_transient( self::STATE . $state, array( 'provider' => $name, 'verifier' => $verifier, 'user' => get_current_user_id() ), 15 * MINUTE_IN_SECONDS );
		$args = array( 'client_id' => $client['id'], 'redirect_uri' => self::redirect_uri( $name ), 'response_type' => 'code', 'scope' => $p['scope'], 'state' => $state, 'code_challenge' => rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' ), 'code_challenge_method' => 'S256' );
		if ( 'google' === $name ) {
			$args['access_type'] = 'offline';
			$args['prompt']      = 'consent';
		}
		return $p['authorize'] . '?' . http_build_query( $args, '', '&', PHP_QUERY_RFC3986 );
	}

	/** @return true|WP_Error */
	public static function finish( string $name, string $state, string $code ) {
		$saved = 1 === preg_match( '/^[a-f0-9]{64}$/D', $state ) ? get_transient( self::STATE . $state ) : false;
		delete_transient( self::STATE . $state );
		if ( ! is_array( $saved ) || $name !== $saved['provider'] || get_current_user_id() !== (int) $saved['user'] ) {
			return new WP_Error( 'feuer_einsatz_oauth_state', __( 'Die Anmeldung ist abgelaufen oder gehört nicht zu dieser Sitzung. Starten Sie die Verbindung erneut.', 'feuer-einsatz' ) );
		}
		$client = self::client( $name );
		if ( is_wp_error( $client ) ) return $client;
		$p = self::provider( $name );
		$response = self::token_request( $p['token'], array( 'grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => self::redirect_uri( $name ), 'client_id' => $client['id'], 'client_secret' => $client['secret'], 'code_verifier' => $saved['verifier'] ) );
		if ( is_wp_error( $response ) ) return $response;
		if ( empty( $response['refresh_token'] ) ) return new WP_Error( 'feuer_einsatz_oauth_refresh_missing', __( 'Der Anbieter hat keinen dauerhaften Zugang (Refresh-Token) erteilt. Entfernen Sie den Zugriff im Konto und verbinden Sie erneut.', 'feuer-einsatz' ) );
		self::$tokens[ $name ] = (string) $response['access_token'];
		$account = self::account( $name );
		return Secret_Box::put( $p['option'], $name, array( 'refresh_token' => (string) $response['refresh_token'], 'account' => $account, 'connected_at' => gmdate( 'c' ) ) );
	}

	private static function account( string $name ): string {
		$url = 'microsoft' === $name ? 'https://graph.microsoft.com/v1.0/me?$select=userPrincipalName,mail' : 'https://openidconnect.googleapis.com/v1/userinfo';
		$r = self::api( $name, 'GET', $url );
		if ( is_wp_error( $r ) ) return '';
		return (string) ( $r['body']['mail'] ?? $r['body']['userPrincipalName'] ?? $r['body']['email'] ?? '' );
	}

	/** @return array<string, mixed>|null|WP_Error */
	public static function stored( string $name ) {
		return Secret_Box::get( self::provider( $name )['option'], $name );
	}

	public static function disconnect( string $name ): void {
		Secret_Box::remove( self::provider( $name )['option'] );
		unset( self::$tokens[ $name ] );
	}

	/** @return string|WP_Error */
	public static function access_token( string $name ) {
		if ( isset( self::$tokens[ $name ] ) ) return self::$tokens[ $name ];
		$stored = self::stored( $name );
		if ( is_wp_error( $stored ) ) return $stored;
		if ( null === $stored ) return new WP_Error( 'feuer_einsatz_oauth_not_connected', sprintf( __( '%s ist nicht verbunden.', 'feuer-einsatz' ), self::provider( $name )['label'] ) );
		$client = self::client( $name );
		if ( is_wp_error( $client ) ) return $client;
		$p = self::provider( $name );
		$response = self::token_request( $p['token'], array( 'grant_type' => 'refresh_token', 'refresh_token' => (string) $stored['refresh_token'], 'client_id' => $client['id'], 'client_secret' => $client['secret'] ) );
		if ( is_wp_error( $response ) ) return $response;
		if ( ! empty( $response['refresh_token'] ) && $response['refresh_token'] !== $stored['refresh_token'] ) {
			$stored['refresh_token'] = (string) $response['refresh_token'];
			Secret_Box::put( $p['option'], $name, $stored );
		}
		self::$tokens[ $name ] = (string) $response['access_token'];
		return self::$tokens[ $name ];
	}

	/** @return array<string, mixed>|WP_Error */
	private static function token_request( string $url, array $body ) {
		$r = wp_remote_post( $url, array( 'timeout' => 20, 'body' => $body, 'headers' => array( 'Accept' => 'application/json' ) ) );
		if ( is_wp_error( $r ) ) return new WP_Error( 'feuer_einsatz_oauth_http', sprintf( __( 'Der Anmeldedienst ist nicht erreichbar: %s', 'feuer-einsatz' ), $r->get_error_message() ) );
		$json = json_decode( (string) wp_remote_retrieve_body( $r ), true );
		$code = (int) wp_remote_retrieve_response_code( $r );
		if ( 200 !== $code || ! is_array( $json ) || empty( $json['access_token'] ) ) {
			$reason = is_array( $json ) ? (string) ( $json['error_description'] ?? $json['error'] ?? '' ) : '';
			return new WP_Error( 'feuer_einsatz_oauth_token', sprintf( __( 'Der Anmeldedienst hat den Zugang abgelehnt (HTTP %1$d) %2$s. Verbinden Sie das Konto erneut.', 'feuer-einsatz' ), $code, mb_substr( $reason, 0, 300 ) ) );
		}
		return $json;
	}

	/**
	 * Authorized JSON API call. Retries once on 401 with a fresh token and on 429/5xx after a short pause.
	 *
	 * @param array<string, mixed>|string|null $body
	 * @param array<string, string>            $headers
	 * @return array{code: int, body: mixed, headers: array<string, string>}|WP_Error
	 */
	public static function api( string $name, string $method, string $url, $body = null, array $headers = array() ) {
		for ( $attempt = 1; $attempt <= 3; $attempt++ ) {
			$token = self::access_token( $name );
			if ( is_wp_error( $token ) ) return $token;
			$args = array( 'method' => $method, 'timeout' => 60, 'headers' => array_merge( array( 'Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json' ), $headers ) );
			if ( is_array( $body ) ) {
				$args['body'] = wp_json_encode( $body );
				$args['headers']['Content-Type'] = 'application/json';
			} elseif ( is_string( $body ) ) {
				$args['body'] = $body;
			}
			$r = wp_remote_request( $url, $args );
			if ( is_wp_error( $r ) ) {
				if ( $attempt < 3 ) continue;
				return new WP_Error( 'feuer_einsatz_api_http', sprintf( __( 'Der Dienst ist nicht erreichbar: %s', 'feuer-einsatz' ), $r->get_error_message() ) );
			}
			$code = (int) wp_remote_retrieve_response_code( $r );
			if ( 401 === $code && $attempt < 3 ) {
				unset( self::$tokens[ $name ] );
				continue;
			}
			if ( ( 429 === $code || $code >= 500 ) && $attempt < 3 ) {
				sleep( min( 5, max( 1, (int) wp_remote_retrieve_header( $r, 'retry-after' ) ) ) );
				continue;
			}
			$raw = (string) wp_remote_retrieve_body( $r );
			$json = json_decode( $raw, true );
			$hdrs = array();
			foreach ( (array) wp_remote_retrieve_headers( $r ) as $k => $v ) $hdrs[ strtolower( (string) $k ) ] = is_array( $v ) ? (string) reset( $v ) : (string) $v;
			if ( $code >= 400 ) {
				$message = is_array( $json ) ? (string) ( $json['error']['message'] ?? $json['error_description'] ?? '' ) : '';
				return new WP_Error( 'feuer_einsatz_api_status', sprintf( __( 'Der Dienst meldet einen Fehler (HTTP %1$d): %2$s', 'feuer-einsatz' ), $code, mb_substr( $message, 0, 300 ) ), array( 'status' => $code ) );
			}
			return array( 'code' => $code, 'body' => null === $json ? $raw : $json, 'headers' => $hdrs );
		}
		return new WP_Error( 'feuer_einsatz_api_retry', __( 'Der Dienst hat nach mehreren Versuchen nicht geantwortet.', 'feuer-einsatz' ) );
	}
}
