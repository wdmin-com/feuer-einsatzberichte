<?php
/**
 * Minimal PDF writer for plain text letters (A4, Helvetica, WinAnsi encoding).
 *
 * No external library: the PDF uses only the built-in fonts every PDF reader has,
 * so nothing is embedded and German umlauts and ß work through WinAnsiEncoding.
 * Character widths are the Adobe Core 14 font metrics (Helvetica, Helvetica-Bold).
 * Characters outside Windows-1252 are written as "?".
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Privacy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Pdf_Writer {
	private const PAGE_W = 595.28;
	private const PAGE_H = 841.89;
	private const MARGIN_X = 62.0;
	private const MARGIN_TOP = 64.0;
	private const MARGIN_BOTTOM = 70.0;

	/** Widths of code points 32..255 in 1/1000 em. */
	private const WIDTHS = array(
		'F1' => array( 278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556, 1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556, 333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556, 556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584, 761, 556, 0, 222, 556, 333, 1000, 556, 556, 333, 1000, 667, 333, 1000, 0, 611, 0, 0, 222, 222, 333, 333, 350, 556, 1000, 333, 1000, 500, 333, 944, 0, 500, 667, 278, 333, 556, 556, 556, 556, 260, 556, 333, 737, 370, 556, 584, 333, 737, 333, 400, 584, 333, 333, 333, 556, 537, 278, 333, 333, 365, 556, 834, 834, 834, 611, 667, 667, 667, 667, 667, 667, 1000, 722, 667, 667, 667, 667, 278, 278, 278, 278, 722, 722, 778, 778, 778, 778, 778, 584, 778, 722, 722, 722, 722, 667, 667, 611, 556, 556, 556, 556, 556, 556, 889, 500, 556, 556, 556, 556, 278, 278, 278, 278, 556, 556, 556, 556, 556, 556, 556, 584, 611, 556, 556, 556, 556, 500, 556, 500 ),
		'F2' => array( 278, 333, 474, 556, 556, 889, 722, 238, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 333, 333, 584, 584, 584, 611, 975, 722, 722, 722, 722, 667, 611, 778, 722, 278, 556, 722, 611, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 333, 278, 333, 584, 556, 333, 556, 611, 556, 611, 556, 333, 611, 611, 278, 278, 556, 278, 889, 611, 611, 611, 611, 389, 556, 333, 611, 556, 778, 556, 556, 500, 389, 280, 389, 584, 761, 556, 0, 278, 556, 500, 1000, 556, 556, 333, 1000, 667, 333, 1000, 0, 611, 0, 0, 278, 278, 500, 500, 350, 556, 1000, 333, 1000, 556, 333, 944, 0, 500, 667, 278, 333, 556, 556, 556, 556, 280, 556, 333, 737, 370, 556, 584, 333, 737, 333, 400, 584, 333, 333, 333, 611, 556, 278, 333, 333, 365, 556, 834, 834, 834, 611, 722, 722, 722, 722, 722, 722, 1000, 722, 667, 667, 667, 667, 278, 278, 278, 278, 722, 722, 778, 778, 778, 778, 778, 584, 778, 722, 722, 722, 722, 667, 667, 611, 556, 556, 556, 556, 556, 556, 889, 556, 556, 556, 556, 556, 278, 278, 278, 278, 611, 611, 611, 611, 611, 611, 611, 584, 611, 611, 611, 611, 611, 556, 611, 556 ),
	);

	/** @var array<int, string> Content stream of each page. */
	private array $pages = array();
	private string $current = '';
	private float $y = 0.0;
	private string $title;
	private string $footer;

	public function __construct( string $title = '', string $footer = '' ) {
		$this->title  = $title;
		$this->footer = $footer;
		$this->new_page();
	}

	/** Converts UTF-8 to Windows-1252; unknown characters become "?". */
	public static function encode( string $text ): string {
		$text = str_replace( array( "\r\n", "\r", "\t" ), array( "\n", "\n", ' ' ), $text );
		$out  = '';
		foreach ( preg_split( '//u', $text, -1, PREG_SPLIT_NO_EMPTY ) ?: array() as $char ) {
			$converted = @iconv( 'UTF-8', 'Windows-1252//IGNORE', $char ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			$out      .= ( false === $converted || '' === $converted ) ? '?' : $converted;
		}
		return $out;
	}

	/** Width of an already encoded string in points. */
	public static function width( string $encoded, string $font, float $size ): float {
		$sum = 0;
		$len = strlen( $encoded );
		for ( $i = 0; $i < $len; $i++ ) {
			$code = ord( $encoded[ $i ] );
			$sum += $code >= 32 ? self::WIDTHS[ $font ][ $code - 32 ] : 0;
		}
		return $sum * $size / 1000;
	}

	/**
	 * Splits UTF-8 text into lines that fit the width. Explicit line breaks are kept.
	 *
	 * @return array<int, string> Encoded lines.
	 */
	public static function wrap( string $text, string $font, float $size, float $max ): array {
		$lines = array();
		foreach ( explode( "\n", self::encode( $text ) ) as $paragraph ) {
			$line = '';
			foreach ( explode( ' ', $paragraph ) as $word ) {
				$candidate = '' === $line ? $word : $line . ' ' . $word;
				if ( self::width( $candidate, $font, $size ) <= $max ) {
					$line = $candidate;
					continue;
				}
				if ( '' !== $line ) {
					$lines[] = $line;
				}
				// A single word longer than the line (for example a URL) is cut hard.
				while ( self::width( $word, $font, $size ) > $max && strlen( $word ) > 1 ) {
					$cut = strlen( $word );
					while ( $cut > 1 && self::width( substr( $word, 0, $cut ), $font, $size ) > $max ) {
						--$cut;
					}
					$lines[] = substr( $word, 0, $cut );
					$word    = substr( $word, $cut );
				}
				$line = $word;
			}
			$lines[] = $line;
		}
		return $lines;
	}

	public function heading( string $text, float $size = 13.0 ): void {
		$this->space( 6 );
		$this->text( $text, 'F2', $size );
		$this->space( 2 );
	}

	public function paragraph( string $text, bool $bold = false, float $size = 10.0 ): void {
		$this->text( $text, $bold ? 'F2' : 'F1', $size );
		$this->space( 5 );
	}

	/** A list item with a hanging indent. */
	public function bullet( string $text, float $size = 10.0 ): void {
		$indent = 12.0;
		$lines  = self::wrap( $text, 'F1', $size, self::PAGE_W - 2 * self::MARGIN_X - $indent );
		foreach ( $lines as $i => $line ) {
			$this->ensure( $size * 1.35 );
			if ( 0 === $i ) {
				$this->put( self::MARGIN_X, self::encode( '•' ), 'F1', $size );
			}
			$this->put( self::MARGIN_X + $indent, $line, 'F1', $size );
			$this->y -= $size * 1.35;
		}
		$this->space( 2 );
	}

	/** Label and value in two columns. */
	public function field( string $label, string $value, float $size = 10.0 ): void {
		$label_w = 150.0;
		$lines   = self::wrap( $value, 'F1', $size, self::PAGE_W - 2 * self::MARGIN_X - $label_w );
		foreach ( $lines as $i => $line ) {
			$this->ensure( $size * 1.35 );
			if ( 0 === $i ) {
				$this->put( self::MARGIN_X, self::encode( $label ), 'F2', $size );
			}
			$this->put( self::MARGIN_X + $label_w, $line, 'F1', $size );
			$this->y -= $size * 1.35;
		}
		$this->space( 1 );
	}

	public function rule(): void {
		$this->ensure( 10 );
		$this->current .= sprintf( "0.6 G 0.5 w %.2F %.2F m %.2F %.2F l S 0 G\n", self::MARGIN_X, $this->y, self::PAGE_W - self::MARGIN_X, $this->y );
		$this->y       -= 10;
	}

	public function space( float $points ): void {
		$this->y -= $points;
	}

	private function text( string $text, string $font, float $size ): void {
		foreach ( self::wrap( $text, $font, $size, self::PAGE_W - 2 * self::MARGIN_X ) as $line ) {
			$this->ensure( $size * 1.35 );
			$this->put( self::MARGIN_X, $line, $font, $size );
			$this->y -= $size * 1.35;
		}
	}

	private function put( float $x, string $encoded, string $font, float $size ): void {
		if ( '' === $encoded ) {
			return;
		}
		$this->current .= sprintf( "BT /%s %.1F Tf %.2F %.2F Td (%s) Tj ET\n", $font, $size, $x, $this->y - $size, self::escape( $encoded ) );
	}

	private function ensure( float $height ): void {
		if ( $this->y - $height < self::MARGIN_BOTTOM ) {
			$this->new_page();
		}
	}

	private function new_page(): void {
		if ( '' !== $this->current || $this->pages ) {
			$this->pages[] = $this->current;
		}
		$this->current = '';
		$this->y       = self::PAGE_H - self::MARGIN_TOP;
	}

	private static function escape( string $encoded ): string {
		return strtr( $encoded, array( '\\' => '\\\\', '(' => '\\(', ')' => '\\)' ) );
	}

	/** Returns the finished document. */
	public function output( ?\DateTimeInterface $created = null ): string {
		$pages   = array_merge( $this->pages, array( $this->current ) );
		$count   = count( $pages );
		$objects = array();
		// 1 catalog, 2 pages, 3 font regular, 4 font bold, 5 info, then page + content pairs.
		$kids = array();
		foreach ( $pages as $i => $stream ) {
			$page_no = $i + 1;
			$footer  = trim( $this->footer . '   ' . sprintf( 'Seite %d von %d', $page_no, $count ) );
			$enc     = self::encode( $footer );
			$stream .= sprintf( "0.4 g BT /F1 8.0 Tf %.2F %.2F Td (%s) Tj ET 0 g\n", self::MARGIN_X, 36.0, self::escape( $enc ) );
			$page_id    = 6 + 2 * $i;
			$content_id = $page_id + 1;
			$kids[]     = $page_id . ' 0 R';
			$objects[ $page_id ]    = sprintf( '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents %d 0 R >>', self::PAGE_W, self::PAGE_H, $content_id );
			$objects[ $content_id ] = '<< /Length ' . strlen( $stream ) . " >>\nstream\n" . $stream . "endstream";
		}
		$objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
		$objects[2] = '<< /Type /Pages /Kids [' . implode( ' ', $kids ) . '] /Count ' . $count . ' >>';
		$objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
		$objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
		$date       = ( $created ?? new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) ) )->format( 'YmdHis' );
		$objects[5] = '<< /Title (' . self::escape( self::encode( $this->title ) ) . ') /Producer (Feuer Einsatzberichte) /CreationDate (D:' . $date . 'Z) >>';
		ksort( $objects );

		$pdf     = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
		$offsets = array();
		foreach ( $objects as $id => $body ) {
			$offsets[ $id ] = strlen( $pdf );
			$pdf           .= $id . " 0 obj\n" . $body . "\nendobj\n";
		}
		$xref = strlen( $pdf );
		$size = max( array_keys( $objects ) ) + 1;
		$pdf .= "xref\n0 {$size}\n0000000000 65535 f \n";
		for ( $id = 1; $id < $size; $id++ ) {
			$pdf .= sprintf( "%010d 00000 n \n", $offsets[ $id ] );
		}
		$pdf .= "trailer\n<< /Size {$size} /Root 1 0 R /Info 5 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
		return $pdf;
	}
}
