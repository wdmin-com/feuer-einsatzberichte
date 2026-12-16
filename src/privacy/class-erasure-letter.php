<?php
/**
 * Builds the written confirmation of an erasure as PDF. Pure: takes the stored
 * erasure record, the letter settings and the recipient typed in for this letter.
 *
 * The recipient is never stored: after the erasure the plugin no longer knows the name.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Privacy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Erasure_Letter {
	/** German date, e.g. 11.12.2026. Accepts Y-m-d or Y-m-d H:i:s. */
	public static function date( string $value ): string {
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})/', $value, $m ) ) {
			return $value;
		}
		return $m[3] . '.' . $m[2] . '.' . $m[1];
	}

	public static function fill( string $template, array $record ): string {
		$site = (array) ( $record['site'] ?? array() );
		return strtr(
			$template,
			array(
				'{site}'         => (string) ( $site['name'] ?? '' ),
				'{section}'      => (string) ( $site['section'] ?? '' ),
				'{url}'          => (string) ( $site['url'] ?? '' ),
				'{request_date}' => self::date( (string) ( $record['request_date'] ?? '' ) ),
				'{erasure_date}' => self::date( (string) ( $record['erased_at'] ?? '' ) ),
			)
		);
	}

	/**
	 * @param array<string, mixed> $record    Erasure record from Erasure_Log.
	 * @param array<string, mixed> $settings  Privacy_Settings::all().
	 * @param array{name?: string, address?: string, letter_date?: string} $recipient
	 * @return string PDF bytes.
	 */
	public static function pdf( array $record, array $settings, array $recipient, string $footer = '' ): string {
		$site   = (array) ( $record['site'] ?? array() );
		$title  = 'Bestätigung der Datenlöschung';
		$pdf    = new Pdf_Writer( $title, $footer );
		$draft  = empty( $settings['texts_reviewed'] );

		if ( $draft ) {
			$pdf->paragraph( 'ENTWURF – die Textvorlagen wurden noch nicht als geprüft markiert.', true, 9 );
		}
		if ( '' !== trim( (string) ( $settings['sender'] ?? '' ) ) ) {
			$pdf->paragraph( (string) $settings['sender'], false, 9 );
			$pdf->space( 8 );
		}
		$address = trim( (string) ( $recipient['name'] ?? '' ) . "\n" . (string) ( $recipient['address'] ?? '' ) );
		if ( '' !== $address ) {
			$pdf->paragraph( $address );
			$pdf->space( 10 );
		}
		$letter_date = (string) ( $recipient['letter_date'] ?? '' );
		$pdf->paragraph( 'Datum: ' . self::date( '' !== $letter_date ? $letter_date : (string) ( $record['erased_at'] ?? '' ) ) );
		$pdf->heading( $title, 15 );
		$pdf->rule();

		$pdf->paragraph( self::fill( (string) $settings['intro'], $record ) );

		$pdf->heading( 'Angaben zur Anfrage' );
		$pdf->field( 'Anfrage vom', self::date( (string) ( $record['request_date'] ?? '' ) ) );
		if ( '' !== (string) ( $record['reference'] ?? '' ) ) {
			$pdf->field( 'Aktenzeichen', (string) $record['reference'] );
		}
		$pdf->field( 'Gelöscht am', self::date( (string) ( $record['erased_at'] ?? '' ) ) );
		$pdf->field( 'Vorgangsnummer', (string) ( $record['id'] ?? '' ) );

		$pdf->heading( 'Wo die Daten zu sehen waren' );
		$pdf->field( 'Website', (string) ( $site['name'] ?? '' ) );
		$pdf->field( 'Bereich', (string) ( $site['section'] ?? '' ) );
		$pdf->field( 'Link', (string) ( $site['url'] ?? '' ) );
		$pdf->space( 4 );
		$reports = (array) ( $record['reports'] ?? array() );
		$public  = array_values( array_filter( $reports, static fn( $r ) => ! empty( $r['published'] ) && ! empty( $r['mentioned'] ) ) );
		if ( $public ) {
			$pdf->paragraph( 'Ihr Name stand in folgenden veröffentlichten Einsatzberichten. Er wurde dort durch „' . Erasure_Plan::REPLACEMENT . '“ ersetzt:' );
			foreach ( $public as $report ) {
				$pdf->bullet( self::date( (string) $report['date'] ) . ' · ' . (string) $report['title'] . ( '' !== (string) ( $report['url'] ?? '' ) ? ' · ' . (string) $report['url'] : '' ) );
			}
		}

		$pdf->heading( 'Gelöschte Daten' );
		$items = (array) ( $record['erased'] ?? array() );
		foreach ( $items ?: array( 'Es waren keine weiteren personenbezogenen Daten gespeichert.' ) as $item ) {
			$pdf->bullet( (string) $item );
		}
		if ( '' !== trim( (string) ( $record['manual_note'] ?? '' ) ) ) {
			$pdf->paragraph( 'Zusätzlich von Hand entfernt:', true );
			$pdf->paragraph( (string) $record['manual_note'] );
		}

		$stats = (array) ( $record['statistics'] ?? array() );
		$pdf->heading( 'Was ohne Bezug zu Ihrer Person erhalten bleibt' );
		$pdf->paragraph( self::fill( (string) $settings['retained'], $record ) );
		if ( ! empty( $stats['reports'] ) ) {
			$pdf->field( 'Einsätze', (string) (int) $stats['reports'] );
			$pdf->field( 'Zeitraum', self::date( (string) $stats['first'] ) . ' – ' . self::date( (string) $stats['last'] ) );
			$years = array();
			foreach ( (array) $stats['by_year'] as $year => $count ) {
				$years[] = $year . ': ' . (int) $count;
			}
			if ( $years ) {
				$pdf->field( 'Je Jahr', implode( ', ', $years ) );
			}
			$functions = array();
			foreach ( (array) $stats['by_function'] as $function => $count ) {
				$functions[] = $function . ': ' . (int) $count;
			}
			if ( $functions ) {
				$pdf->field( 'Funktionen', implode( ', ', $functions ) );
			}
		}
		$pdf->space( 4 );
		if ( '' !== trim( (string) $settings['backups'] ) ) {
			$pdf->paragraph( self::fill( (string) $settings['backups'], $record ) );
		}

		$pdf->space( 6 );
		$pdf->paragraph( self::fill( (string) $settings['closing'], $record ) );
		if ( '' !== trim( (string) ( $settings['signature'] ?? '' ) ) ) {
			$pdf->space( 14 );
			$pdf->paragraph( (string) $settings['signature'] );
		}
		return $pdf->output();
	}
}
