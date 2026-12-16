<?php
/**
 * One public map markup contract for visitors and editor preview.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Maps;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Public_Map_View {
	/** @param array<string, mixed>|WP_Error|null $map */
	public static function render( $map ): string {
		if ( null === $map ) {
			return '';
		}
		if ( is_wp_error( $map ) ) {
			return '<div class="feuer-einsatz-map-unavailable" role="alert"><strong>' . esc_html__( 'Die Karte konnte nicht angezeigt werden:', 'feuer-einsatz' ) . '</strong><ul><li>' . implode( '</li><li>', array_map( 'esc_html', $map->get_error_messages() ) ) . '</li></ul></div>';
		}
		$display = (string) \FeuerEinsatz\Settings\Settings::get( \FeuerEinsatz\Settings\Settings::PUBLIC, 'map_display' );
		$static  = 'interactive' !== $display ? '<figure class="feuer-einsatz-static-map">' . Static_Map::svg( $map ) . '</figure>' : '';
		if ( 'static' === $display ) {
			return '<section class="feuer-einsatz-map is-static" aria-label="' . esc_attr__( 'Öffentliche Einsatzkarte', 'feuer-einsatz' ) . '"><p>' . esc_html( (string) $map['label'] ) . '</p>' . $static . '</section>';
		}
		$provider = ( new Map_Provider_Settings() )->get();
		if ( is_wp_error( $provider ) && '' !== $static ) {
			return '<section class="feuer-einsatz-map is-static" aria-label="' . esc_attr__( 'Öffentliche Einsatzkarte', 'feuer-einsatz' ) . '"><p>' . esc_html( (string) $map['label'] ) . '</p>' . $static . '</section>';
		}
		if ( is_wp_error( $provider ) ) return '<div class="feuer-einsatz-map-unavailable" role="alert"><strong>' . esc_html__( 'Die Karte konnte nicht angezeigt werden:', 'feuer-einsatz' ) . '</strong><ul><li>' . implode( '</li><li>', array_map( 'esc_html', $provider->get_error_messages() ) ) . '</li></ul></div>';
		$map['provider'] = $provider['provider'];
		if ( 'google' === $provider['provider'] ) $map['google_key'] = $provider['google_key'];
		$map['display']  = $display;
		$consent         = Map_Consent::client_config( $provider['provider'] );
		if ( null !== $consent ) $map['consent'] = $consent;
		$json = wp_json_encode( $map, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
		if ( ! is_string( $json ) ) {
			return '<p class="feuer-einsatz-map-unavailable">' . esc_html__( 'Die öffentlichen Kartendaten konnten nicht sicher serialisiert werden. Die Karte bleibt ausgeblendet.', 'feuer-einsatz' ) . '</p>';
		}
		$station_error = isset( $map['station_error'] ) && is_string( $map['station_error'] ) && '' !== $map['station_error'] ? '<p class="feuer-einsatz-map-unavailable">' . esc_html( $map['station_error'] ) . '</p>' : '';
		$notice = 'google' === $provider['provider'] ? __( 'Beim Laden wird eine Verbindung zu Google Maps hergestellt.', 'feuer-einsatz' ) : __( 'Beim Laden werden Kartenkacheln von OpenStreetMap abgerufen.', 'feuer-einsatz' );
		return '<section class="feuer-einsatz-map" aria-label="' . esc_attr__( 'Öffentliche Einsatzkarte', 'feuer-einsatz' ) . '"><p>' . esc_html( $map['label'] ) . '</p>' . $static . $station_error . '<button class="feuer-einsatz-map-open" type="button">' . esc_html__( 'Interaktive Karte laden', 'feuer-einsatz' ) . '</button>' . self::consent_controls( $consent ) . '<p class="feuer-einsatz-map-status" role="status">' . esc_html( $notice ) . '</p><div class="feuer-einsatz-map-canvas" hidden></div><script type="application/json">' . $json . '</script></section>';
	}

	/**
	 * Bedienelemente für Feuer-Cookie. Der versteckte Knopf wird von Feuer-Cookie selbst
	 * gebunden (data-feuer-cookie-allow-service) und speichert die Freigabe dieses Dienstes.
	 *
	 * @param array<string, string>|null $consent Ausgabe von Map_Consent::client_config().
	 */
	private static function consent_controls( ?array $consent ): string {
		if ( null === $consent ) {
			return '';
		}
		$label     = (string) $consent['label'];
		$recipient = (string) ( $consent['recipient'] ?? $label );
		$links     = '<a href="' . esc_url( (string) ( $consent['privacy_url'] ?? '' ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( sprintf( /* translators: %s: map service */ __( 'Datenschutzhinweise von %s', 'feuer-einsatz' ), $label ) ) . '</a>';
		$own       = function_exists( 'get_privacy_policy_url' ) ? (string) get_privacy_policy_url() : '';
		if ( '' !== $own ) {
			$links .= ' · <a href="' . esc_url( $own ) . '">' . esc_html__( 'Unsere Datenschutzerklärung', 'feuer-einsatz' ) . '</a>';
		}
		$icon = '<svg class="feuer-einsatz-map-consent-icon" viewBox="0 0 24 24" width="24" height="24" aria-hidden="true" focusable="false"><path fill="currentColor" d="M12 1.5 3.5 5v6.2c0 5.2 3.6 10 8.5 11.3 4.9-1.3 8.5-6.1 8.5-11.3V5L12 1.5Zm0 2.2 6.5 2.7v4.8c0 4.1-2.7 7.9-6.5 9.2-3.8-1.3-6.5-5.1-6.5-9.2V6.4L12 3.7Zm0 3.8a3 3 0 0 0-3 3V12h-.5a.5.5 0 0 0-.5.5v4a.5.5 0 0 0 .5.5h7a.5.5 0 0 0 .5-.5v-4a.5.5 0 0 0-.5-.5H15v-1.5a3 3 0 0 0-3-3Zm0 1.5a1.5 1.5 0 0 1 1.5 1.5V12h-3v-1.5A1.5 1.5 0 0 1 12 9Z"/></svg>';
		return '<button class="feuer-einsatz-map-consent-allow" type="button" hidden data-feuer-cookie-allow-service="' . esc_attr( $consent['service'] ) . '">' . esc_html( sprintf( /* translators: %s: map service */ __( '%s erlauben', 'feuer-einsatz' ), $label ) ) . '</button>'
			. '<div class="feuer-einsatz-map-consent" hidden>'
			. '<div class="feuer-einsatz-map-consent-badge">' . $icon . '</div>'
			. '<div class="feuer-einsatz-map-consent-body">'
			. '<p class="feuer-einsatz-map-consent-title">' . esc_html__( 'Die Karte wurde nicht geladen', 'feuer-einsatz' ) . '</p>'
			. '<p>' . esc_html( sprintf( /* translators: 1: map service, 2: recipient */ __( 'Die interaktive Karte stammt von %1$s. Beim Laden werden Daten wie Ihre IP-Adresse und technische Angaben zu Ihrem Browser an %2$s übermittelt.', 'feuer-einsatz' ), $label, $recipient ) ) . '</p>'
			. '<p>' . esc_html__( 'Dieser Datenübermittlung haben Sie in den Cookie-Einstellungen noch nicht zugestimmt. Ohne Ihre Zustimmung laden wir die Karte deshalb nicht.', 'feuer-einsatz' ) . '</p>'
			. '<div class="feuer-einsatz-map-consent-actions">'
			. '<button class="feuer-einsatz-map-consent-accept" type="button">' . esc_html__( 'Karte erlauben und laden', 'feuer-einsatz' ) . '</button>'
			. '<button class="feuer-einsatz-map-consent-settings" type="button">' . esc_html__( 'Cookie-Einstellungen', 'feuer-einsatz' ) . '</button>'
			. '</div>'
			. '<p class="feuer-einsatz-map-consent-note">' . esc_html( sprintf( /* translators: %s: map service */ __( 'Mit „Karte erlauben und laden“ stimmen Sie nur %s zu. Ihre Entscheidung können Sie jederzeit in den Cookie-Einstellungen ändern oder widerrufen.', 'feuer-einsatz' ), $label ) ) . ' ' . $links . '</p>'
			. '</div></div>';
	}
}
