<?php
/**
 * Private report place data.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Places;

use FeuerEinsatz\Reports\Report_Type;
use WP_Error;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps exact addresses and coordinates behind report editing permissions.
 */
final class Place_Service {
	private const META_KEY = '_feuer_einsatz_private_place';

	/**
	 * Normalizes and validates private place fields.
	 *
	 * @param array<string, mixed> $place Raw fields.
	 * @return array<string, string>|WP_Error
	 */
	public static function normalize( array $place ) {
		$normalized = array(
			'label'       => self::text( $place['label'] ?? '', 191 ),
			'street'      => self::text( $place['street'] ?? '', 191 ),
			'house_number' => self::text( $place['house_number'] ?? '', 30 ),
			'postal_code' => self::text( $place['postal_code'] ?? '', 20 ),
			'city'        => self::text( $place['city'] ?? 'Hamburg', 100 ),
			'district'    => self::text( $place['district'] ?? '', 100 ),
			'event_date'  => trim( self::text( $place['event_date'] ?? '', 10 ) ),
			'event_time'  => trim( self::text( $place['event_time'] ?? '', 5 ) ),
			'latitude'    => trim( self::text( $place['latitude'] ?? '', 30 ) ),
			'longitude'   => trim( self::text( $place['longitude'] ?? '', 30 ) ),
		);

		if ( ( '' === $normalized['event_date'] ) !== ( '' === $normalized['event_time'] ) ) {
			return new WP_Error( 'feuer_einsatz_event_datetime_incomplete', __( 'Bitte geben Sie Datum und Uhrzeit gemeinsam ein.', 'feuer-einsatz' ) );
		}
		if ( '' !== $normalized['event_date'] ) {
			$date_parts = array();
			if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/D', $normalized['event_date'], $date_parts ) || ! checkdate( (int) $date_parts[2], (int) $date_parts[3], (int) $date_parts[1] ) ) {
				return new WP_Error( 'feuer_einsatz_event_date_invalid', __( 'Bitte geben Sie ein gültiges Einsatzdatum ein.', 'feuer-einsatz' ) );
			}
			if ( ! preg_match( '/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $normalized['event_time'] ) ) {
				return new WP_Error( 'feuer_einsatz_event_time_invalid', __( 'Bitte geben Sie eine gültige Einsatzzeit ein.', 'feuer-einsatz' ) );
			}
		}

		if ( ( '' === $normalized['latitude'] ) !== ( '' === $normalized['longitude'] ) ) {
			return new WP_Error( 'feuer_einsatz_place_coordinates_incomplete', __( 'Bitte geben Sie Breitengrad und Längengrad gemeinsam ein.', 'feuer-einsatz' ) );
		}

		if ( '' !== $normalized['latitude'] ) {
			$latitude  = filter_var( $normalized['latitude'], FILTER_VALIDATE_FLOAT );
			$longitude = filter_var( $normalized['longitude'], FILTER_VALIDATE_FLOAT );
			if ( false === $latitude || false === $longitude || $latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180 ) {
				return new WP_Error( 'feuer_einsatz_place_coordinates_invalid', __( 'Die Koordinaten liegen außerhalb des gültigen Bereichs.', 'feuer-einsatz' ) );
			}

			$normalized['latitude']  = number_format( (float) $latitude, 7, '.', '' );
			$normalized['longitude'] = number_format( (float) $longitude, 7, '.', '' );
		}

		return $normalized;
	}

	/**
	 * Stores exact place data after checking report edit permission.
	 *
	 * @param int                  $report_id Report post ID.
	 * @param array<string, mixed> $place Place fields.
	 * @return true|WP_Error
	 */
	public function save_private( int $report_id, array $place ) {
		$report = $report_id > 0 ? get_post( $report_id ) : null;
		if ( ! $report instanceof WP_Post || Report_Type::NAME !== $report->post_type ) {
			return new WP_Error( 'feuer_einsatz_place_report_missing', __( 'Der Einsatz wurde nicht gefunden.', 'feuer-einsatz' ) );
		}
		if ( ! current_user_can( 'edit_post', $report_id ) ) {
			return new WP_Error( 'feuer_einsatz_place_forbidden', __( 'Keine Berechtigung zum Bearbeiten dieses Einsatzortes.', 'feuer-einsatz' ) );
		}

		if ( ! array_key_exists( 'district', $place ) ) {
			$existing = get_post_meta( $report_id, self::META_KEY, true );
			if ( is_array( $existing ) && array_key_exists( 'district', $existing ) ) $place['district'] = $existing['district'];
		}
		$normalized = self::normalize( $place );
		if ( is_wp_error( $normalized ) ) {
			return $normalized;
		}

		update_post_meta( $report_id, self::META_KEY, $normalized );
		if ( $normalized !== get_post_meta( $report_id, self::META_KEY, true ) ) {
			return new WP_Error( 'feuer_einsatz_place_save_failed', __( 'Der interne Einsatzort konnte nicht gespeichert werden. Prüfen Sie die Schreibrechte der WordPress-Datenbank und das Serverprotokoll.', 'feuer-einsatz' ) );
		}
		update_post_meta( $report_id, '_feuer_einsatz_event_date', $normalized['event_date'] );
		if ( $normalized['event_date'] !== get_post_meta( $report_id, '_feuer_einsatz_event_date', true ) ) {
			return new WP_Error( 'feuer_einsatz_event_date_index_failed', __( 'Der Einsatzort wurde gespeichert, aber sein Datum konnte für die Statistik nicht aktualisiert werden. Prüfen Sie die Schreibrechte der WordPress-Datenbank und speichern Sie den Bericht erneut.', 'feuer-einsatz' ) );
		}
		return true;
	}

	/**
	 * Reads the exact place only for an authorized report editor.
	 *
	 * @param int $report_id Report post ID.
	 * @return array<string, string>|WP_Error
	 */
	public function get_private( int $report_id ) {
		$report = $report_id > 0 ? get_post( $report_id ) : null;
		if ( ! $report instanceof WP_Post || Report_Type::NAME !== $report->post_type ) {
			return new WP_Error( 'feuer_einsatz_place_report_missing', __( 'Der Einsatz wurde nicht gefunden.', 'feuer-einsatz' ) );
		}
		if ( ! current_user_can( 'edit_post', $report_id ) ) {
			return new WP_Error( 'feuer_einsatz_place_forbidden', __( 'Keine Berechtigung zum Anzeigen dieses Einsatzortes.', 'feuer-einsatz' ) );
		}

		$place = get_post_meta( $report_id, self::META_KEY, true );
		if ( ! is_array( $place ) ) {
			return array(
				'label'       => '',
				'street'      => '',
				'house_number' => '',
				'postal_code' => '',
				'city'        => 'Hamburg',
				'district'    => '',
				'event_date'  => '',
				'event_time'  => '',
				'latitude'    => '',
				'longitude'   => '',
			);
		}

		return self::normalize( $place );
	}

	/**
	 * Sanitizes one short text field and limits Unicode characters.
	 *
	 * @param mixed $value Raw value.
	 * @param int   $limit Maximum characters.
	 * @return string
	 */
	private static function text( $value, int $limit ): string {
		$clean = is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '';
		if ( preg_match( '/^(.{0,' . $limit . '})/us', $clean, $matches ) ) {
			return $matches[1];
		}
		return '';
	}
}
