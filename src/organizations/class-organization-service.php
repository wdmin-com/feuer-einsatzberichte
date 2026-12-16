<?php
/**
 * Application operations for local organizations.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Organizations;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Validates organization changes and delegates storage to its repository.
 */
final class Organization_Service {
	private const FEATURE_OPTION = 'feuer_einsatz_feature_organizations_enabled';

	/**
	 * Checks whether the report editor and public layer may use this feature.
	 *
	 * @return bool
	 */
	public function is_enabled(): bool {
		return 1 === (int) get_option( self::FEATURE_OPTION, 1 );
	}

	/**
	 * Changes the feature toggle for administrators.
	 *
	 * @param bool $enabled Desired state.
	 * @return true|WP_Error
	 */
	public function set_enabled( bool $enabled ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'feuer_einsatz_organization_forbidden', __( 'Sie dürfen diese Funktion nicht konfigurieren.', 'feuer-einsatz' ) );
		}
		update_option( self::FEATURE_OPTION, $enabled ? 1 : 0, false );
		$saved_enabled = 1 === (int) get_option( self::FEATURE_OPTION, -1 );
		return $saved_enabled === $enabled
			? true
			: new WP_Error( 'feuer_einsatz_organization_setting_failed', __( 'Die Einstellung konnte nicht gespeichert werden.', 'feuer-einsatz' ) );
	}

	/**
	 * Lists organizations for a caller that has already passed its screen capability check.
	 *
	 * @param bool $active_only Active records only.
	 * @return array<int, array<string, mixed>>|WP_Error
	 */
	public function list_all( bool $active_only = false ) {
		return ( new Organization_Repository() )->list_all( $active_only );
	}

	/**
	 * Creates or updates an organization.
	 *
	 * @param int                  $organization_id Existing ID or zero.
	 * @param array<string, mixed> $input Submitted fields.
	 * @return int|WP_Error
	 */
	public function save( int $organization_id, array $input ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'feuer_einsatz_organization_forbidden', __( 'Sie dürfen Organisationen nicht verwalten.', 'feuer-einsatz' ) );
		}

		$name = isset( $input['name'] ) && is_scalar( $input['name'] ) ? sanitize_text_field( trim( (string) $input['name'] ) ) : '';
		if ( '' === $name || ! preg_match( '/^.{1,100}$/us', $name ) ) {
			return new WP_Error( 'feuer_einsatz_organization_name_invalid', __( 'Bitte geben Sie einen Namen mit höchstens 100 Zeichen ein.', 'feuer-einsatz' ) );
		}

		if ( $organization_id > 0 ) {
			$existing = ( new Organization_Repository() )->find( $organization_id );
			if ( is_wp_error( $existing ) ) {
				return $existing;
			}
			if ( ! $existing ) {
				return new WP_Error( 'feuer_einsatz_organization_missing', __( 'Die Organisation wurde nicht gefunden.', 'feuer-einsatz' ) );
			}
		}
		$color = ! isset( $input['color'] ) ? '#0a4b78' : ( is_scalar( $input['color'] ) ? sanitize_hex_color( (string) $input['color'] ) : false );
		$link  = isset( $input['post_link'] ) && is_scalar( $input['post_link'] ) ? esc_url_raw( (string) $input['post_link'], array( 'http', 'https' ) ) : '';
		if ( false === $color ) {
			return new WP_Error( 'feuer_einsatz_organization_color_invalid', __( 'Die Farbe der Organisation ist ungültig. Wählen Sie einen vollständigen Hex-Farbwert wie #0a4b78.', 'feuer-einsatz' ) );
		}
		if ( isset( $input['post_link'] ) && ( ! is_scalar( $input['post_link'] ) || ( '' !== trim( (string) $input['post_link'] ) && '' === $link ) ) ) {
			return new WP_Error( 'feuer_einsatz_organization_link_invalid', __( 'Der Link zum Beschreibungspost ist ungültig. Geben Sie eine vollständige HTTP- oder HTTPS-Adresse ein oder lassen Sie das Feld leer.', 'feuer-einsatz' ) );
		}
		if ( isset( $input['sort_order'] ) && ( ! is_scalar( $input['sort_order'] ) || ! preg_match( '/^-?[0-9]+$/D', (string) $input['sort_order'] ) || (int) $input['sort_order'] < -100000 || (int) $input['sort_order'] > 100000 ) ) {
			return new WP_Error( 'feuer_einsatz_organization_order_invalid', __( 'Die Sortierung muss eine ganze Zahl zwischen -100000 und 100000 sein. Korrigieren Sie das Feld und speichern Sie erneut.', 'feuer-einsatz' ) );
		}

		return ( new Organization_Repository() )->save(
			$organization_id,
			array(
				'name'       => $name,
				'color'      => $color,
				'post_link'  => $link,
				'is_archived' => ! empty( $input['is_archived'] ) ? 1 : 0,
				'sort_order' => isset( $input['sort_order'] ) ? (int) $input['sort_order'] : 0,
			)
		);
	}
}
