<?php
/**
 * User-scoped admin feedback for failed actions.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Core;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Carries complete, human-readable errors across Post/Redirect/Get flows.
 */
final class Admin_Notices {
	private const TRANSIENT_PREFIX = 'feuer_einsatz_admin_error_';

	/**
	 * Stores every safe message from a WordPress error for the current user.
	 *
	 * @param WP_Error $error Error to show.
	 * @return string Opaque notice token.
	 */
	public static function store_error( WP_Error $error ): string {
		$token    = str_replace( '-', '', wp_generate_uuid4() );
		$messages = array_values( array_unique( array_filter( $error->get_error_messages(), 'is_string' ) ) );
		$codes    = array_values( array_unique( array_map( 'sanitize_key', $error->get_error_codes() ) ) );
		if ( empty( $messages ) ) {
			$messages = array( __( 'Der Vorgang ist fehlgeschlagen. Es wurde keine genauere Fehlerbeschreibung zurückgegeben.', 'feuer-einsatz' ) );
		}

		set_transient( self::TRANSIENT_PREFIX . get_current_user_id() . '_' . $token, array( 'codes' => $codes, 'messages' => $messages ), DAY_IN_SECONDS );
		return $token;
	}

	/**
	 * Reads a persistent error notice owned by the current user.
	 *
	 * @param string $token Notice token from a redirect URL.
	 * @return array{codes: array<int, string>, messages: array<int, string>}
	 */
	public static function get_error( string $token ): array {
		if ( ! preg_match( '/^[a-f0-9]{32}$/iD', $token ) ) {
			return array( 'codes' => array(), 'messages' => array() );
		}

		$key      = self::TRANSIENT_PREFIX . get_current_user_id() . '_' . $token;
		$notice   = get_transient( $key );

		if ( ! is_array( $notice ) ) {
			return array( 'codes' => array(), 'messages' => array() );
		}

		return array(
			'codes'    => isset( $notice['codes'] ) && is_array( $notice['codes'] ) ? array_values( array_filter( $notice['codes'], 'is_string' ) ) : array(),
			'messages' => isset( $notice['messages'] ) && is_array( $notice['messages'] ) ? array_values( array_filter( $notice['messages'], 'is_string' ) ) : array(),
		);
	}
}
