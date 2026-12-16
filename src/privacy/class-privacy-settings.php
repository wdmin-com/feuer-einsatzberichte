<?php
/**
 * Settings of the data erasure letter: where the data was visible and the letter texts.
 *
 * Nothing is guessed: empty site, section or link block the letter, the admin page
 * shows a warning instead of filling in invented values.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Privacy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Privacy_Settings {
	public const OPTION = 'feuer_einsatz_privacy_settings';

	/** Placeholders the letter texts may use. */
	public const PLACEHOLDERS = array( '{site}', '{section}', '{url}', '{request_date}', '{erasure_date}' );

	public static function defaults(): array {
		return array(
			'site_name'         => '',
			'section_name'      => '',
			'section_url'       => '',
			'sender'            => '',
			'intro'             => 'Sie haben uns am {request_date} gebeten, Ihre personenbezogenen Daten zu löschen. Mit diesem Schreiben bestätigen wir, welche Daten wir am {erasure_date} aus dem Bereich „{section}“ der Website {site} ({url}) gelöscht haben.',
			'retained'          => 'Die Anzahl Ihrer Einsätze bleibt in der Einsatzstatistik erhalten, jedoch ohne Ihren Namen und ohne weitere Angaben zu Ihrer Person. Die Einsätze werden dort nur noch unter einer internen Nummer gezählt.',
			'backups'           => 'Ältere Sicherungskopien der Website können die gelöschten Daten noch enthalten, bis sie planmäßig ersetzt werden.',
			'closing'           => 'Bei Fragen zu diesem Schreiben wenden Sie sich bitte an uns.',
			'signature'         => '',
			'texts_reviewed'    => false,
			'replace_mentions'  => true,
		);
	}

	public static function all(): array {
		$saved = function_exists( 'get_option' ) ? get_option( self::OPTION, array() ) : array();
		return self::sanitize( is_array( $saved ) ? $saved : array(), false );
	}

	/**
	 * @param array<string, mixed> $input  Raw form or stored values.
	 * @param bool                 $form   True for a submitted form: unchecked boxes mean false.
	 */
	public static function sanitize( $input, bool $form = true ): array {
		$input    = is_array( $input ) ? $input : array();
		$defaults = self::defaults();
		$line     = static fn( string $key, int $max ) => isset( $input[ $key ] ) && is_scalar( $input[ $key ] ) ? mb_substr( trim( preg_replace( '/\s+/u', ' ', strip_tags( (string) $input[ $key ] ) ) ), 0, $max ) : $defaults[ $key ];
		$block    = static function ( string $key, int $max ) use ( $input, $defaults ): string {
			if ( ! isset( $input[ $key ] ) || ! is_scalar( $input[ $key ] ) ) {
				return $defaults[ $key ];
			}
			$text = str_replace( array( "\r\n", "\r" ), "\n", strip_tags( (string) $input[ $key ] ) );
			$text = implode( "\n", array_map( 'trim', explode( "\n", $text ) ) );
			return mb_substr( trim( preg_replace( "/\n{3,}/", "\n\n", $text ) ), 0, $max );
		};
		$bool = static fn( string $key ) => $form ? ! empty( $input[ $key ] ) : ( array_key_exists( $key, $input ) ? (bool) $input[ $key ] : $defaults[ $key ] );
		$url  = $line( 'section_url', 500 );
		if ( '' !== $url && ! preg_match( '#^https?://[^\s/]+#i', $url ) ) {
			$url = '';
		}
		return array(
			'site_name'        => $line( 'site_name', 150 ),
			'section_name'     => $line( 'section_name', 150 ),
			'section_url'      => $url,
			'sender'           => $block( 'sender', 600 ),
			'intro'            => $block( 'intro', 2000 ),
			'retained'         => $block( 'retained', 2000 ),
			'backups'          => $block( 'backups', 2000 ),
			'closing'          => $block( 'closing', 2000 ),
			'signature'        => $block( 'signature', 300 ),
			'texts_reviewed'   => $bool( 'texts_reviewed' ),
			'replace_mentions' => $bool( 'replace_mentions' ),
		);
	}

	/**
	 * Lists what is still missing before a letter can be created.
	 *
	 * @return array<string, string> Field key => German label.
	 */
	public static function missing( array $settings ): array {
		$labels = array(
			'site_name'    => 'Name der Website',
			'section_name' => 'Bereich auf der Website',
			'section_url'  => 'Link zum Bereich',
			'sender'       => 'Absender',
		);
		$missing = array();
		foreach ( $labels as $key => $label ) {
			if ( '' === trim( (string) ( $settings[ $key ] ?? '' ) ) ) {
				$missing[ $key ] = $label;
			}
		}
		return $missing;
	}
}
