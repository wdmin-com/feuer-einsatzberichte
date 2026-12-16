<?php
/**
 * Safe place information for public consumers.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Places;

use FeuerEinsatz\Reports\Report_Type;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Never returns an exact address or coordinate from private report metadata.
 */
final class Public_Place_Service {
	public const MODES = array( 'hidden', 'street', 'district', 'segment', 'radius' );

	/**
	 * Returns a safe public representation or an unavailable state.
	 *
	 * @param int $report_id Published report ID.
	 * @return array{status: string, mode: string, label: string}
	 */
	public function for_report( int $report_id ): array {
		return $this->build( $report_id, false );
	}

	/**
	 * Uses the same safe public label in a permission-checked editor preview.
	 *
	 * @return array{status: string, mode: string, label: string}
	 */
	public function for_editor_preview( int $report_id ): array {
		return $this->build( $report_id, true );
	}

	private function build( int $report_id, bool $preview ): array {
		$unavailable = array( 'status' => 'unavailable', 'mode' => 'hidden', 'label' => '' );
		$post = $report_id > 0 ? get_post( $report_id ) : null;
		if ( ! $post || Report_Type::NAME !== $post->post_type || ( $preview ? ( ! current_user_can( 'edit_post', $report_id ) || ! in_array( $post->post_status, array( 'draft', 'pending', 'publish' ), true ) ) : 'publish' !== $post->post_status ) ) {
			return $unavailable;
		}

		$mode = get_post_meta( $report_id, '_feuer_einsatz_public_place_mode', true );
		if ( ! is_string( $mode ) || ! in_array( $mode, self::MODES, true ) ) {
			return $unavailable;
		}
		if ( 'hidden' === $mode ) {
			return array( 'status' => 'hidden', 'mode' => 'hidden', 'label' => '' );
		}
		if ( 'radius' === $mode ) {
			return array( 'status' => 'available', 'mode' => 'radius', 'label' => __( 'Ungefährer Einsatzbereich', 'feuer-einsatz' ) );
		}
		if ( ! in_array( $mode, array( 'street', 'segment' ), true ) ) {
			return array( 'status' => 'unavailable', 'mode' => $mode, 'label' => '' );
		}

		$private = get_post_meta( $report_id, '_feuer_einsatz_private_place', true );
		if ( ! is_array( $private ) || ! isset( $private['street'], $private['city'] ) || ! is_string( $private['street'] ) || ! is_string( $private['city'] ) ) {
			return array( 'status' => 'unavailable', 'mode' => $mode, 'label' => '' );
		}
		$street = trim( sanitize_text_field( $private['street'] ) );
		$city = trim( sanitize_text_field( $private['city'] ) );
		if ( '' === $street || '' === $city || preg_match( '/\p{N}/u', $street ) || preg_match( '/\p{N}/u', $city ) ) {
			return array( 'status' => 'unavailable', 'mode' => $mode, 'label' => '' );
		}

		return array( 'status' => 'available', 'mode' => $mode, 'label' => $street . ', ' . $city );
	}
}
