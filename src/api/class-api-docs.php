<?php
/**
 * In-admin documentation of the REST API (Einstellungen → API-Zugang → Dokumentation).
 *
 * The text is the shipped file assets/api/API_V1_DE.md (identical to docs/API_V1_DE.md,
 * checked by tests/api-docs.php). It is rendered with a small Markdown subset:
 * headings, paragraphs, lists, tables, fenced code, inline code and bold text.
 * Everything is escaped; no HTML from the file is passed through.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Api;

defined( 'ABSPATH' ) || exit;

final class Api_Docs {

	public const FILE        = 'assets/api/API_V1_DE.md';
	public const SAMPLE_BASE = 'https://example.org/wp-json/feuer-einsatz/v1';
	public const SAMPLE_HOME = 'https://example.org/';

	/**
	 * Absolute path of the shipped documentation file.
	 */
	public static function path(): string {
		return dirname( __DIR__, 2 ) . '/' . self::FILE;
	}

	/**
	 * Prints the documentation view.
	 */
	public static function render(): void {
		$file     = self::path();
		$markdown = is_readable( $file ) ? (string) file_get_contents( $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local plugin file.
		if ( '' === $markdown ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'Die Dokumentation fehlt in diesem Plugin-Paket (assets/api/API_V1_DE.md).', 'feuer-einsatz' ) . '</p></div>';
			return;
		}
		$markdown = self::localize( $markdown, untrailingslashit( rest_url( Api_Rest::NAMESPACE ) ), home_url( '/' ) );
		$html     = self::to_html( $markdown, $toc );

		echo '<div class="feuer-einsatz-section feuer-einsatz-api-docs">';
		if ( $toc ) {
			echo '<nav class="feuer-einsatz-api-docs__toc" aria-label="' . esc_attr__( 'Inhalt', 'feuer-einsatz' ) . '"><strong>' . esc_html__( 'Inhalt', 'feuer-einsatz' ) . '</strong><ol>';
			foreach ( $toc as $anchor => $title ) {
				echo '<li><a href="#' . esc_attr( $anchor ) . '">' . esc_html( (string) preg_replace( '/^\d+\.\s*/', '', $title ) ) . '</a></li>';
			}
			echo '</ol></nav>';
		}
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts in to_html().
		echo '</div>';
	}

	/**
	 * Replaces the sample site address with the address of this site.
	 */
	public static function localize( string $markdown, string $base, string $home ): string {
		return str_replace(
			array( self::SAMPLE_BASE, self::SAMPLE_HOME ),
			array( $base, trailingslashit( $home ) ),
			$markdown
		);
	}

	/**
	 * Converts the Markdown subset to HTML.
	 *
	 * @param string                    $markdown Source text.
	 * @param array<string,string>|null $toc      Receives anchor => title of level-2 headings.
	 */
	public static function to_html( string $markdown, ?array &$toc = null ): string {
		$toc   = array();
		$lines = preg_split( "/\r\n|\n|\r/", $markdown ) ?: array();
		$out   = array();
		$para  = array();
		$count = count( $lines );

		$flush = static function () use ( &$para, &$out ): void {
			if ( $para ) {
				$out[] = '<p>' . self::inline( implode( ' ', $para ) ) . '</p>';
				$para  = array();
			}
		};

		for ( $i = 0; $i < $count; $i++ ) {
			$line = $lines[ $i ];

			// Fenced code block.
			if ( preg_match( '/^```\s*([a-z]*)\s*$/', $line, $m ) ) {
				$flush();
				$code = array();
				for ( $i++; $i < $count && ! preg_match( '/^```\s*$/', $lines[ $i ] ); $i++ ) {
					$code[] = $lines[ $i ];
				}
				$lang  = '' !== $m[1] ? ' class="language-' . esc_attr( $m[1] ) . '"' : '';
				$out[] = '<pre class="feuer-einsatz-api-docs__code"><code' . $lang . '>' . esc_html( implode( "\n", $code ) ) . '</code></pre>';
				continue;
			}

			if ( '' === trim( $line ) ) {
				$flush();
				continue;
			}

			// Headings.
			if ( preg_match( '/^(#{1,4})\s+(.*)$/', $line, $m ) ) {
				$flush();
				$level = strlen( $m[1] );
				$text  = trim( $m[2] );
				if ( 1 === $level ) {
					continue; // The page header already carries the title.
				}
				$anchor = 'api-' . sanitize_title( (string) preg_replace( '/`/', '', $text ) );
				if ( 2 === $level ) {
					$toc[ $anchor ] = (string) preg_replace( '/`/', '', $text );
				}
				$out[] = sprintf( '<h%1$d id="%2$s">%3$s</h%1$d>', $level, esc_attr( $anchor ), self::inline( $text ) );
				continue;
			}

			// Table: header row followed by a separator row.
			if ( str_starts_with( $line, '|' ) && isset( $lines[ $i + 1 ] ) && preg_match( '/^\|[\s:|-]+\|\s*$/', $lines[ $i + 1 ] ) ) {
				$flush();
				$head  = self::cells( $line );
				$align = array_map(
					static function ( string $cell ): string {
						$cell = trim( $cell );
						return str_starts_with( $cell, ':' ) && str_ends_with( $cell, ':' ) ? 'center' : ( str_ends_with( $cell, ':' ) ? 'right' : '' );
					},
					self::cells( $lines[ $i + 1 ] )
				);
				$html  = '<div class="feuer-einsatz-api-docs__scroll"><table class="widefat striped feuer-einsatz-api-docs__table">';
				if ( implode( '', $head ) !== '' ) {
					$html .= '<thead><tr>';
					foreach ( $head as $k => $cell ) {
						$html .= '<th scope="col"' . self::align( $align[ $k ] ?? '' ) . '>' . self::inline( $cell ) . '</th>';
					}
					$html .= '</tr></thead>';
				}
				$html .= '<tbody>';
				for ( $i += 2; $i < $count && str_starts_with( $lines[ $i ], '|' ); $i++ ) {
					$html .= '<tr>';
					foreach ( self::cells( $lines[ $i ] ) as $k => $cell ) {
						$html .= '<td' . self::align( $align[ $k ] ?? '' ) . '>' . self::inline( $cell ) . '</td>';
					}
					$html .= '</tr>';
				}
				--$i;
				$out[] = $html . '</tbody></table></div>';
				continue;
			}

			// Lists (one level; indented lines continue the item).
			if ( preg_match( '/^(\d+\.|[-*])\s+/', $line, $m ) ) {
				$flush();
				$tag   = ctype_digit( $m[1][0] ) ? 'ol' : 'ul';
				$items = array();
				while ( $i < $count ) {
					if ( preg_match( '/^(\d+\.|[-*])\s+(.*)$/', $lines[ $i ], $item ) && ( 'ol' === $tag ) === ctype_digit( $item[1][0] ) ) {
						$items[] = $item[2];
					} elseif ( $items && preg_match( '/^\s{2,}\S/', $lines[ $i ] ) ) {
						$items[ count( $items ) - 1 ] .= ' ' . trim( $lines[ $i ] );
					} else {
						break;
					}
					$i++;
				}
				--$i;
				$out[] = '<' . $tag . '>' . implode( '', array_map( static fn( string $text ): string => '<li>' . self::inline( $text ) . '</li>', $items ) ) . '</' . $tag . '>';
				continue;
			}

			$para[] = trim( $line );
		}
		$flush();

		return implode( "\n", $out );
	}

	/**
	 * Inline formatting: `code`, **bold**. Everything else is escaped.
	 */
	private static function inline( string $text ): string {
		$parts = preg_split( '/(`[^`]*`)/', $text, -1, PREG_SPLIT_DELIM_CAPTURE ) ?: array( $text );
		$html  = '';
		foreach ( $parts as $part ) {
			if ( strlen( $part ) >= 2 && '`' === $part[0] && '`' === substr( $part, -1 ) ) {
				$html .= '<code>' . esc_html( substr( $part, 1, -1 ) ) . '</code>';
				continue;
			}
			$html .= (string) preg_replace( '/\*\*(.+?)\*\*/', '<strong>$1</strong>', esc_html( $part ) );
		}
		return $html;
	}

	/**
	 * @return list<string>
	 */
	private static function cells( string $row ): array {
		$row = trim( $row );
		$row = (string) preg_replace( '/^\||\|$/', '', $row );
		// Pipes inside `code` stay part of the cell.
		$cells = preg_split( '/\|(?=(?:[^`]*`[^`]*`)*[^`]*$)/', $row ) ?: array();
		return array_map( 'trim', $cells );
	}

	private static function align( string $align ): string {
		return '' === $align ? '' : ' style="text-align:' . $align . '"';
	}
}
