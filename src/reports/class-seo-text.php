<?php
/**
 * Plain-text helpers for search engine metadata (no WordPress calls, unit-tested).
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Reports;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds titles and descriptions from text that is already visible on the page.
 */
final class Seo_Text {
	/** Google shows about 155–160 characters of a description. */
	public const DESCRIPTION_MAX = 155;
	/** Titles longer than this lose the site name. */
	public const TITLE_MAX = 65;
	/** Article headline limit of the Rich Results Test. */
	public const HEADLINE_MAX = 110;

	/**
	 * Markup and entities to one line of plain text.
	 *
	 * @param string $text HTML or text.
	 * @return string
	 */
	public static function clean( string $text ): string {
		$text = preg_replace( '#<(script|style)\b[^>]*>.*?</\1>#is', ' ', $text ) ?? $text;
		// Tags become spaces, so words of neighbouring blocks do not run together.
		$text = preg_replace( '/<[^>]*>/', ' ', $text ) ?? $text;
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = preg_replace( '/[\s\p{Z}\x{00AD}\x{200B}]+/u', ' ', $text ) ?? $text;
		return trim( $text );
	}

	/**
	 * Shortens at a word boundary and marks the cut with an ellipsis.
	 *
	 * @param string $text Plain text.
	 * @param int    $max  Maximum length in characters including the ellipsis.
	 * @return string
	 */
	public static function shorten( string $text, int $max ): string {
		$text = trim( $text );
		if ( mb_strlen( $text ) <= $max ) {
			return $text;
		}
		$cut   = mb_substr( $text, 0, $max - 1 );
		$space = mb_strrpos( $cut, ' ' );
		if ( false !== $space && $space > (int) ( $max * 0.6 ) ) {
			$cut = mb_substr( $cut, 0, $space );
		}
		return rtrim( $cut, " \t,;:.–-" ) . '…';
	}

	/**
	 * Description of one report: when, keyword and public place, then the start of the visible text.
	 *
	 * @param string $date     Incident date as d.m.Y or ''.
	 * @param string $time     Time HH:MM or ''.
	 * @param string $keyword  Keyword shown on the page or ''.
	 * @param string $place    Public place label shown on the page or ''.
	 * @param string $text     Visible report text (excerpt or content).
	 * @param string $fallback Title, used when there is no text.
	 * @return string
	 */
	public static function report_description( string $date, string $time, string $keyword, string $place, string $text, string $fallback ): string {
		$lead = '' !== $date ? 'Einsatz vom ' . $date . ( '' !== $time ? ' um ' . $time . ' Uhr' : '' ) : 'Einsatz';
		if ( '' !== $keyword ) {
			$lead .= ' (' . $keyword . ')';
		}
		if ( '' !== $place ) {
			$lead .= ' in ' . $place;
		}
		$text = self::clean( $text );
		if ( '' === $text ) {
			$text = self::clean( $fallback );
		}
		$lead .= '.';
		return self::shorten( '' !== $text ? $lead . ' ' . $text : $lead, self::DESCRIPTION_MAX );
	}

	/**
	 * Whether "title – site" still fits the visible title length.
	 *
	 * @param string $title Page title.
	 * @param string $site  Site name.
	 * @return bool
	 */
	public static function site_fits( string $title, string $site ): bool {
		return mb_strlen( $title ) + 3 + mb_strlen( $site ) <= self::TITLE_MAX;
	}
}
