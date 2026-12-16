<?php
/**
 * Shared rules for labels offered as incident functions.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\People;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Validates Unicode labels against the database character limit.
 */
final class Choice_Label {
	/**
	 * Accepts one to 191 Unicode characters.
	 *
	 * @param string $label Sanitized label.
	 * @return bool
	 */
	public static function is_valid( string $label ): bool {
		return 1 === preg_match( '/^.{1,191}$/us', $label );
	}

	/**
	 * Builds a comparison key, including German casing without mbstring.
	 *
	 * @param string $label Sanitized label.
	 * @return string
	 */
	public static function comparison_key( string $label ): string {
		if ( function_exists( 'mb_strtolower' ) ) {
			return mb_strtolower( $label, 'UTF-8' );
		}

		return strtr(
			strtolower( $label ),
			array(
				'Ä' => 'ä',
				'Ö' => 'ö',
				'Ü' => 'ü',
				'ẞ' => 'ß',
			)
		);
	}
}
