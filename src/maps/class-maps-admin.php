<?php
/**
 * Operator-controlled geometry service configuration.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Maps;

use FeuerEinsatz\Core\Admin_Notices;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Maps_Admin {
	private const PAGE = 'feuer-einsatz-maps';
	private const OPTION = 'feuer_einsatz_nominatim_endpoint';
	private const DEFAULT_ENDPOINT = 'https://nominatim.openstreetmap.org/search';
	private const OVERPASS_OPTION = 'feuer_einsatz_overpass_endpoint';
	private const DEFAULT_OVERPASS = 'https://overpass-api.de/api/interpreter';
	public const PEDESTRIAN_OPTION = 'feuer_einsatz_map_include_pedestrian';

	public static function register(): void {
		add_action( 'admin_post_feuer_einsatz_save_map_source', array( self::class, 'save_source' ) );
		add_action( 'admin_post_feuer_einsatz_save_station', array( self::class, 'save_station' ) );
		add_action( 'admin_post_feuer_einsatz_save_map_highlight', array( self::class, 'save_highlight' ) );
		add_action( 'admin_post_feuer_einsatz_save_map_provider', array( self::class, 'save_provider' ) );
		add_action( 'admin_post_feuer_einsatz_save_maps', array( self::class, 'save_all' ) );
	}

	/**
	 * Saves the whole Karten tab in one go through the same services as the single forms.
	 * Every part is tried; all failures are reported together.
	 */
	public static function save_all(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sie dürfen die Karteneinstellungen nicht ändern.', 'feuer-einsatz' ) );
		}
		check_admin_referer( 'feuer_einsatz_save_maps' );
		$errors   = new WP_Error();
		$provider = isset( $_POST['provider'] ) && is_string( $_POST['provider'] ) ? wp_unslash( $_POST['provider'] ) : '';
		$result   = ( new Map_Provider_Settings() )->save( $provider );
		if ( is_wp_error( $result ) ) {
			$errors->merge_from( $result );
		}
		$station = array( 'show' => isset( $_POST['station_show'] ) );
		foreach ( array( 'label', 'lat', 'lng' ) as $field ) {
			$station[ $field ] = isset( $_POST[ 'station_' . $field ] ) && is_scalar( $_POST[ 'station_' . $field ] ) ? wp_unslash( (string) $_POST[ 'station_' . $field ] ) : '';
		}
		$result = ( new Station_Service() )->save( $station );
		if ( is_wp_error( $result ) ) {
			$errors->merge_from( $result );
		}
		$pedestrian = isset( $_POST['include_pedestrian'] ) ? 1 : 0;
		update_option( self::PEDESTRIAN_OPTION, $pedestrian, false );
		if ( $pedestrian !== (int) get_option( self::PEDESTRIAN_OPTION, 1 ) ) {
			$errors->add( 'feuer_einsatz_map_highlight_save_failed', __( 'Die Einstellung für Fußwege konnte nicht gespeichert werden. Prüfen Sie die Datenbankverbindung und das Serverprotokoll.', 'feuer-einsatz' ) );
		}
		$nominatim = isset( $_POST['nominatim_endpoint'] ) && is_scalar( $_POST['nominatim_endpoint'] ) ? trim( wp_unslash( (string) $_POST['nominatim_endpoint'] ) ) : '';
		$overpass  = isset( $_POST['overpass_endpoint'] ) && is_scalar( $_POST['overpass_endpoint'] ) ? trim( wp_unslash( (string) $_POST['overpass_endpoint'] ) ) : '';
		if ( $nominatim !== (string) get_option( self::OPTION, self::DEFAULT_ENDPOINT ) || $overpass !== (string) get_option( self::OVERPASS_OPTION, self::DEFAULT_OVERPASS ) ) {
			$valid = static fn( string $raw ): bool => '' !== $raw && esc_url_raw( $raw ) === $raw && str_starts_with( $raw, 'https://' ) && (bool) wp_http_validate_url( $raw );
			if ( ! $valid( $nominatim ) || ! $valid( $overpass ) ) {
				$errors->add( 'feuer_einsatz_map_source_invalid', __( 'Nominatim und Overpass benötigen jeweils eine vollständige, öffentlich erreichbare HTTPS-URL ihres Endpunkts. Die Geodienste wurden nicht geändert.', 'feuer-einsatz' ) );
			} else {
				update_option( self::OPTION, $nominatim, false );
				update_option( self::OVERPASS_OPTION, $overpass, false );
				if ( $nominatim !== get_option( self::OPTION ) || $overpass !== get_option( self::OVERPASS_OPTION ) ) {
					$errors->add( 'feuer_einsatz_map_source_save_failed', __( 'Mindestens eine Geoservice-Adresse konnte nicht gespeichert werden. Prüfen Sie die angezeigten Werte, die Datenbank und das Serverprotokoll.', 'feuer-einsatz' ) );
				}
			}
		}
		$args = array( 'page' => self::PAGE );
		if ( $errors->has_errors() ) {
			$args['map_error_notice'] = Admin_Notices::store_error( $errors );
		} else {
			$args['map_message'] = 'all_saved';
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function save_provider(): void {
		if ( ! current_user_can( 'manage_options' ) ) wp_die( esc_html__( 'Sie dürfen den Kartenanbieter nicht ändern.', 'feuer-einsatz' ) );
		check_admin_referer( 'feuer_einsatz_save_map_provider' );
		$provider = isset( $_POST['provider'] ) && is_string( $_POST['provider'] ) ? wp_unslash( $_POST['provider'] ) : '';
		$result = ( new Map_Provider_Settings() )->save( $provider );
		$args = array( 'page' => self::PAGE );
		if ( is_wp_error( $result ) ) $args['map_error_notice'] = Admin_Notices::store_error( $result );
		else $args['map_message'] = 'provider_saved';
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function save_highlight(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sie dürfen die Kartendarstellung nicht ändern.', 'feuer-einsatz' ) );
		}
		check_admin_referer( 'feuer_einsatz_save_map_highlight' );
		$value = isset( $_POST['include_pedestrian'] ) ? 1 : 0;
		update_option( self::PEDESTRIAN_OPTION, $value, false );
		$args = array( 'page' => self::PAGE );
		if ( $value !== (int) get_option( self::PEDESTRIAN_OPTION, 1 ) ) {
			$args['map_error_notice'] = Admin_Notices::store_error( new WP_Error( 'feuer_einsatz_map_highlight_save_failed', __( 'Die Einstellung für Fußwege konnte nicht gespeichert werden. Prüfen Sie die Datenbankverbindung und das Serverprotokoll.', 'feuer-einsatz' ) ) );
		} else {
			$args['map_message'] = 'highlight_saved';
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function save_station(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sie dürfen die öffentliche Feuerwehr-Kartenmarkierung nicht ändern.', 'feuer-einsatz' ) );
		}
		check_admin_referer( 'feuer_einsatz_save_station' );
		$input = array( 'show' => isset( $_POST['station_show'] ) );
		foreach ( array( 'label', 'lat', 'lng' ) as $field ) {
			$input[ $field ] = isset( $_POST[ 'station_' . $field ] ) && is_scalar( $_POST[ 'station_' . $field ] ) ? wp_unslash( (string) $_POST[ 'station_' . $field ] ) : '';
		}
		$result = ( new Station_Service() )->save( $input );
		$args = array( 'page' => self::PAGE );
		if ( is_wp_error( $result ) ) {
			$args['map_error_notice'] = Admin_Notices::store_error( $result );
		} else {
			$args['map_message'] = 'station_saved';
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function save_source(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sie dürfen den Kartendienst nicht ändern.', 'feuer-einsatz' ) );
		}
		check_admin_referer( 'feuer_einsatz_save_map_source' );
		$raw = isset( $_POST['nominatim_endpoint'] ) && is_scalar( $_POST['nominatim_endpoint'] ) ? trim( wp_unslash( (string) $_POST['nominatim_endpoint'] ) ) : '';
		$url = esc_url_raw( $raw );
		$overpass_raw = isset( $_POST['overpass_endpoint'] ) && is_scalar( $_POST['overpass_endpoint'] ) ? trim( wp_unslash( (string) $_POST['overpass_endpoint'] ) ) : '';
		$overpass_url = esc_url_raw( $overpass_raw );
		if ( '' === $raw || $url !== $raw || ! str_starts_with( $url, 'https://' ) || ! wp_http_validate_url( $url ) || '' === $overpass_raw || $overpass_url !== $overpass_raw || ! str_starts_with( $overpass_url, 'https://' ) || ! wp_http_validate_url( $overpass_url ) ) {
			$result = new WP_Error( 'feuer_einsatz_map_source_invalid', __( 'Nominatim und Overpass benötigen jeweils eine vollständige, öffentlich erreichbare HTTPS-URL ihres Endpunkts. Lokale oder unsichere Adressen werden nicht gespeichert.', 'feuer-einsatz' ) );
		} else {
			update_option( self::OPTION, $url, false );
			update_option( self::OVERPASS_OPTION, $overpass_url, false );
			$result = $url === get_option( self::OPTION ) && $overpass_url === get_option( self::OVERPASS_OPTION ) ? true : new WP_Error( 'feuer_einsatz_map_source_save_failed', __( 'Mindestens eine Geoservice-Adresse konnte nicht in der WordPress-Datenbank gespeichert werden. Eine Teiländerung ist möglich; prüfen Sie beide angezeigten Werte sowie Datenbank und Serverprotokoll.', 'feuer-einsatz' ) );
		}
		$args = array( 'page' => self::PAGE );
		if ( is_wp_error( $result ) ) {
			$args['map_error_notice'] = Admin_Notices::store_error( $result );
		} else {
			$args['map_message'] = 'saved';
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/** Stand-alone page; the settings page shows render_section() in its Karten tab. */
	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sie dürfen die Karteneinstellungen nicht anzeigen.', 'feuer-einsatz' ) );
		}
		echo '<div class="wrap">';
		\FeuerEinsatz\Admin\Admin_Ui::page_header( __( 'Karten', 'feuer-einsatz' ) );
		self::render_section();
		echo '</div>';
	}

	public static function render_section(): void {
		if ( isset( $_GET['map_error_notice'] ) && is_scalar( $_GET['map_error_notice'] ) ) {
			$notice = Admin_Notices::get_error( sanitize_text_field( wp_unslash( (string) $_GET['map_error_notice'] ) ) );
			echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Nicht alles wurde gespeichert:', 'feuer-einsatz' ) . '</strong></p><ul>';
			foreach ( $notice['messages'] ?: array( __( 'Die gespeicherte Fehlerbeschreibung ist nicht mehr verfügbar. Versuchen Sie es erneut.', 'feuer-einsatz' ) ) as $message ) {
				echo '<li>' . esc_html( $message ) . '</li>';
			}
			echo '</ul></div>';
		}
		$message = isset( $_GET['map_message'] ) ? sanitize_key( wp_unslash( (string) $_GET['map_message'] ) ) : '';
		if ( '' !== $message ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Die Karteneinstellungen wurden gespeichert. Bereits ermittelte Straßenlinien bleiben unverändert.', 'feuer-einsatz' ) . '</p></div>';
		}
		$selected = get_option( Map_Provider_Settings::OPTION, 'osm' );
		$has_key  = \FeuerEinsatz\Admin\System_Checks::constant_set( \FeuerEinsatz\Admin\System_Checks::MAPS_KEY );
		$station  = get_option( 'feuer_einsatz_public_station', array() );
		$station  = is_array( $station ) ? $station : array();

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="feuer_einsatz_save_maps">';
		wp_nonce_field( 'feuer_einsatz_save_maps' );
		echo '<h2>' . esc_html__( 'Öffentliche Karte', 'feuer-einsatz' ) . '</h2><table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row"><label for="feuer-einsatz-map-provider">' . esc_html__( 'Kartenanbieter', 'feuer-einsatz' ) . '</label></th><td><select id="feuer-einsatz-map-provider" name="provider"><option value="osm"' . selected( $selected, 'osm', false ) . '>OpenStreetMap</option><option value="google"' . selected( $selected, 'google', false ) . '>Google Maps</option></select>';
		echo '<p class="description">' . esc_html__( 'OpenStreetMap braucht keinen Schlüssel.', 'feuer-einsatz' ) . ' ' . esc_html__( 'Google-Maps-Schlüssel in wp-config.php:', 'feuer-einsatz' ) . ' ' . ( $has_key ? '<span class="feuer-einsatz-status is-ok">' . esc_html__( 'vorhanden', 'feuer-einsatz' ) . '</span>' : '<span class="feuer-einsatz-status ' . ( 'google' === $selected ? 'is-error' : 'is-off' ) . '">' . esc_html__( 'fehlt', 'feuer-einsatz' ) . '</span>' ) . '</p>';
		echo '<details class="feuer-einsatz-help"><summary>' . esc_html__( 'Google Maps einrichten', 'feuer-einsatz' ) . '</summary><p>' . esc_html__( 'Tragen Sie den Browser-Schlüssel als FEUER_EINSATZ_GOOGLE_MAPS_BROWSER_KEY in wp-config.php ein. Der Schlüssel ist im Browser sichtbar: Beschränken Sie ihn in Google Cloud auf Ihre Website und die Maps JavaScript API. Google kann Kosten berechnen.', 'feuer-einsatz' ) . '</p></details></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Straßenhervorhebung', 'feuer-einsatz' ) . '</th><td><label><input type="checkbox" name="include_pedestrian" value="1"' . checked( 1, (int) get_option( self::PEDESTRIAN_OPTION, 1 ), false ) . '> ' . esc_html__( 'Fußwege mit hervorheben', 'feuer-einsatz' ) . '</label></td></tr>';
		echo '</tbody></table>';

		echo '<h2>' . esc_html__( 'Feuerwehr auf der Karte', 'feuer-einsatz' ) . '</h2><table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row">' . esc_html__( 'Anzeige', 'feuer-einsatz' ) . '</th><td><label><input type="checkbox" name="station_show" value="1"' . checked( ! empty( $station['show'] ), true, false ) . '> ' . esc_html__( 'Standort der Feuerwehr auf öffentlichen Karten zeigen', 'feuer-einsatz' ) . '</label></td></tr>';
		echo '<tr><th scope="row"><label for="feuer-einsatz-station-label">' . esc_html__( 'Name', 'feuer-einsatz' ) . '</label></th><td><input class="regular-text" id="feuer-einsatz-station-label" name="station_label" maxlength="150" value="' . esc_attr( (string) ( $station['label'] ?? '' ) ) . '"></td></tr>';
		echo '<tr><th scope="row"><label for="feuer-einsatz-station-lat">' . esc_html__( 'Breitengrad', 'feuer-einsatz' ) . '</label></th><td><input id="feuer-einsatz-station-lat" name="station_lat" inputmode="decimal" value="' . esc_attr( (string) ( $station['lat'] ?? '' ) ) . '" placeholder="53.5511"></td></tr>';
		echo '<tr><th scope="row"><label for="feuer-einsatz-station-lng">' . esc_html__( 'Längengrad', 'feuer-einsatz' ) . '</label></th><td><input id="feuer-einsatz-station-lng" name="station_lng" inputmode="decimal" value="' . esc_attr( (string) ( $station['lng'] ?? '' ) ) . '" placeholder="9.9937"><p class="description">' . esc_html__( 'Dezimalgrad mit Punkt. Die Markierung ist unabhängig vom Einsatzort.', 'feuer-einsatz' ) . '</p></td></tr>';
		echo '</tbody></table>';

		echo '<details class="feuer-einsatz-advanced"><summary>' . esc_html__( 'Erweitert: Geodienste für Straßenlinien', 'feuer-einsatz' ) . '</summary><p class="description">' . esc_html__( 'Straßenlinien werden nur auf ausdrücklichen Abruf im Editor ermittelt und lokal gespeichert. Ändern Sie die Adressen nur für einen eigenen oder vertraglich erlaubten Server.', 'feuer-einsatz' ) . '</p><table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row"><label for="feuer-einsatz-nominatim-endpoint">' . esc_html__( 'Nominatim-Suchendpunkt', 'feuer-einsatz' ) . '</label></th><td><input class="large-text" id="feuer-einsatz-nominatim-endpoint" type="url" name="nominatim_endpoint" value="' . esc_attr( (string) get_option( self::OPTION, self::DEFAULT_ENDPOINT ) ) . '" required></td></tr>';
		echo '<tr><th scope="row"><label for="feuer-einsatz-overpass-endpoint">' . esc_html__( 'Overpass-Endpunkt', 'feuer-einsatz' ) . '</label></th><td><input class="large-text" id="feuer-einsatz-overpass-endpoint" type="url" name="overpass_endpoint" value="' . esc_attr( (string) get_option( self::OVERPASS_OPTION, self::DEFAULT_OVERPASS ) ) . '" required></td></tr>';
		echo '</tbody></table></details>';
		echo '<p class="submit"><button class="button button-primary" type="submit">' . esc_html__( 'Karteneinstellungen speichern', 'feuer-einsatz' ) . '</button></p></form>';
	}
}
