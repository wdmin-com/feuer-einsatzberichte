<?php
/**
 * Reads the supported profile fields from the separate Mannschaft plugin.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\People;

use WP_Error;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Adapter for the current Feuer-Mannschaft profile post type.
 */
final class Mannschaft_Reader {
	private const POST_TYPE = 'feuer_mannschaft';
	private const META_PREFIX = '_feuer_mannschaft_';

	/**
	 * Checks whether the external plugin registered its profile type.
	 *
	 * @return bool
	 */
	public static function is_available(): bool {
		return defined( 'FEUER_MANNSCHAFT_VERSION' ) && post_type_exists( self::POST_TYPE );
	}

	/**
	 * Reads only the fields needed for report assignments.
	 *
	 * HTTP callers must check their own capability before calling this adapter.
	 *
	 * @param int $post_id Mannschaft profile ID.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function read( int $post_id ) {
		if ( $post_id < 1 || ! self::is_available() ) {
			return new WP_Error( 'feuer_einsatz_mannschaft_unavailable', __( 'Mannschaft ist nicht verfügbar.', 'feuer-einsatz' ) );
		}

		$post = get_post( $post_id );

		if ( ! $post instanceof WP_Post || self::POST_TYPE !== $post->post_type ) {
			return new WP_Error( 'feuer_einsatz_mannschaft_profile_missing', __( 'Das Mannschaftsprofil wurde nicht gefunden.', 'feuer-einsatz' ) );
		}

		$profile = array(
			'source_plugin'    => 'mannschaft',
			'source_id'        => $post_id,
			'first_name'       => self::text_meta( $post_id, 'first_name' ),
			'last_name'        => self::text_meta( $post_id, 'last_name' ),
			'job_title'        => self::text_meta( $post_id, 'job_title' ),
			'rank_title'       => self::text_meta( $post_id, 'rank' ),
			'function_values'  => self::list_meta( $post_id, 'function' ),
			'education_values' => self::list_meta( $post_id, 'education' ),
			'lehrgang_values'  => self::list_meta( $post_id, 'lehrgang' ),
			'profile_status'   => 'publish' === $post->post_status ? 'active' : ( 'feuer_archived' === $post->post_status ? 'archived' : 'inactive' ),
		);

		$profile['source_hash'] = hash( 'sha256', (string) wp_json_encode( $profile, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );

		return $profile;
	}

	/**
	 * Reads a scalar profile field.
	 *
	 * @param int    $post_id Profile ID.
	 * @param string $field Field suffix.
	 * @return string
	 */
	private static function text_meta( int $post_id, string $field ): string {
		$value = get_post_meta( $post_id, self::META_PREFIX . $field, true );
		return is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '';
	}

	/**
	 * Reads an array of choices without collapsing separate qualifications.
	 *
	 * @param int    $post_id Profile ID.
	 * @param string $field Field suffix.
	 * @return array<int, string>
	 */
	private static function list_meta( int $post_id, string $field ): array {
		$value = get_post_meta( $post_id, self::META_PREFIX . $field, true );
		$items = is_array( $value ) ? $value : array( $value );
		$out   = array();

		foreach ( $items as $item ) {
			if ( ! is_scalar( $item ) ) {
				continue;
			}

			$parts = in_array( $field, array( 'education', 'lehrgang' ), true ) ? preg_split( '/\r\n|\r|\n|,/', (string) $item ) : array( $item );

			foreach ( $parts as $part ) {
				$label = sanitize_text_field( trim( (string) $part ) );

				if ( Choice_Label::is_valid( $label ) ) {
					$out[] = $label;
				}
			}
		}

		return array_values( array_unique( $out ) );
	}
}
