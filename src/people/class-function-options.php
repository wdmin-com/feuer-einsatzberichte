<?php
/**
 * Incident function choices from a Mannschaft profile.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\People;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps profile qualifications separate from historical incident assignments.
 */
final class Function_Options {
	public const DEFAULT_FUNCTION = 'Mannschaft';

	/**
	 * Builds choices for a new assignment.
	 *
	 * @param array<string, mixed> $profile Local normalized profile snapshot.
	 * @return array<int, string>
	 */
	public static function from_profile( array $profile ): array {
		$choices = array( self::DEFAULT_FUNCTION );
		$seen    = array( Choice_Label::comparison_key( self::DEFAULT_FUNCTION ) => true );

		foreach ( array( 'function_values', 'education_values', 'lehrgang_values' ) as $field ) {
			$values = $profile[ $field ] ?? array();

			if ( ! is_array( $values ) ) {
				continue;
			}

			foreach ( $values as $value ) {
				if ( ! is_scalar( $value ) ) {
					continue;
				}

				$label = sanitize_text_field( (string) $value );
				$label = trim( $label );

				if ( ! Choice_Label::is_valid( $label ) ) {
					continue;
				}

				$key = Choice_Label::comparison_key( $label );

				if ( isset( $seen[ $key ] ) ) {
					continue;
				}

				$seen[ $key ] = true;
				$choices[]     = $label;
			}
		}

		return $choices;
	}
}
