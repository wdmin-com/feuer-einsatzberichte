<?php
/**
 * Server-rendered charts for the admin screens: column charts, bar lists and key figures.
 * Plain HTML and CSS, no external library; every chart has a table view for screen readers.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Statistics;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Chart {
	/**
	 * A key figure with an optional comparison value.
	 *
	 * @param string     $label      What is counted.
	 * @param string     $value      Formatted value.
	 * @param float|null $current    Raw current value for the comparison.
	 * @param float|null $previous   Raw comparison value, null for none.
	 * @param string     $compare_to Label of the comparison, e.g. "Vorjahr bis 11.12.".
	 * @param string     $previous_text Formatted comparison value.
	 * @param string     $note       Optional small note under the value.
	 */
	public static function kpi( string $label, string $value, ?float $current = null, ?float $previous = null, string $compare_to = '', string $previous_text = '', string $note = '' ): string {
		$html = '<div class="feuer-einsatz-kpi"><p class="feuer-einsatz-kpi-label">' . esc_html( $label ) . '</p><p class="feuer-einsatz-kpi-value">' . esc_html( $value ) . '</p>';
		if ( null !== $current && null !== $previous ) {
			$html .= '<p class="feuer-einsatz-kpi-compare">' . esc_html( self::delta_text( $current, $previous ) ) . ' <span>' . esc_html( sprintf( /* translators: 1: comparison period, 2: value */ __( '%1$s: %2$s', 'feuer-einsatz' ), $compare_to, $previous_text ) ) . '</span></p>';
		}
		if ( '' !== $note ) {
			$html .= '<p class="feuer-einsatz-kpi-note">' . esc_html( $note ) . '</p>';
		}
		return $html . '</div>';
	}

	/** Change as arrow and percentage; percentages are not shown for a base of zero. */
	public static function delta_text( float $current, float $previous ): string {
		if ( abs( $current - $previous ) < 0.05 ) {
			return '= ' . __( 'unverändert', 'feuer-einsatz' );
		}
		$arrow = $current > $previous ? '▲' : '▼';
		if ( $previous <= 0 ) {
			return $arrow . ' ' . sprintf( /* translators: %s: absolute difference */ __( '%s mehr', 'feuer-einsatz' ), number_format_i18n( $current - $previous, self::decimals( $current - $previous ) ) );
		}
		$percent = ( $current - $previous ) / $previous * 100;
		return $arrow . ' ' . ( $percent > 0 ? '+' : '−' ) . number_format_i18n( abs( $percent ), 0 ) . ' %';
	}

	private static function decimals( float $value ): int {
		return abs( $value - round( $value ) ) > 0.001 ? 1 : 0;
	}

	/**
	 * Vertical columns, e.g. per month. Optional second, lighter series for comparison.
	 *
	 * @param array<int, array{label: string, long: string, value: int, previous?: int}> $points
	 * @param string $caption       Accessible summary.
	 * @param string $series_label  Name of the main series (legend), '' for a single series.
	 * @param string $compare_label Name of the comparison series.
	 */
	public static function columns( array $points, string $caption, string $series_label = '', string $compare_label = '' ): string {
		$has_previous = '' !== $compare_label;
		$max          = 1;
		foreach ( $points as $point ) {
			$max = max( $max, (int) $point['value'], $has_previous ? (int) ( $point['previous'] ?? 0 ) : 0 );
		}
		$html = '<figure class="feuer-einsatz-chart">';
		if ( $has_previous ) {
			$html .= '<div class="feuer-einsatz-legend" aria-hidden="true"><span><i class="feuer-einsatz-swatch is-previous"></i>' . esc_html( $compare_label ) . '</span><span><i class="feuer-einsatz-swatch"></i>' . esc_html( $series_label ) . '</span></div>';
		}
		$html .= '<div class="feuer-einsatz-columns" style="--fe-columns:' . esc_attr( (string) max( 1, count( $points ) ) ) . '" aria-hidden="true">';
		foreach ( $points as $point ) {
			$value = (int) $point['value'];
			$tip   = $point['long'] . ': ' . number_format_i18n( $value );
			if ( $has_previous ) {
				$tip .= ' · ' . $compare_label . ': ' . number_format_i18n( (int) ( $point['previous'] ?? 0 ) );
			}
			$html .= '<div class="feuer-einsatz-column" title="' . esc_attr( $tip ) . '"><span class="feuer-einsatz-column-value">' . esc_html( $value > 0 ? number_format_i18n( $value ) : '' ) . '</span><div class="feuer-einsatz-column-plot">';
			if ( $has_previous ) {
				$html .= '<span class="feuer-einsatz-column-bar is-previous" style="height:' . esc_attr( self::percent( (int) ( $point['previous'] ?? 0 ), $max ) ) . '"></span>';
			}
			$html .= '<span class="feuer-einsatz-column-bar" style="height:' . esc_attr( self::percent( $value, $max ) ) . '"></span></div><span class="feuer-einsatz-column-label">' . esc_html( $point['label'] ) . '</span></div>';
		}
		$html .= '</div>';
		$html .= '<details class="feuer-einsatz-chart-table"><summary>' . esc_html__( 'Als Tabelle anzeigen', 'feuer-einsatz' ) . '</summary><table class="widefat striped"><caption class="screen-reader-text">' . esc_html( $caption ) . '</caption><thead><tr><th scope="col">' . esc_html__( 'Zeitraum', 'feuer-einsatz' ) . '</th><th scope="col" class="num">' . esc_html( '' !== $series_label ? $series_label : __( 'Anzahl', 'feuer-einsatz' ) ) . '</th>' . ( $has_previous ? '<th scope="col" class="num">' . esc_html( $compare_label ) . '</th>' : '' ) . '</tr></thead><tbody>';
		foreach ( $points as $point ) {
			$html .= '<tr><td>' . esc_html( $point['long'] ) . '</td><td class="num">' . esc_html( number_format_i18n( (int) $point['value'] ) ) . '</td>' . ( $has_previous ? '<td class="num">' . esc_html( number_format_i18n( (int) ( $point['previous'] ?? 0 ) ) ) . '</td>' : '' ) . '</tr>';
		}
		$html .= '</tbody></table></details><figcaption class="screen-reader-text">' . esc_html( $caption ) . '</figcaption></figure>';
		return $html;
	}

	/**
	 * Horizontal bars with count and share, sorted by the caller.
	 *
	 * @param array<string, int> $values Label => count.
	 * @param int                $base   What the share is taken of (0 = no share column).
	 * @param int                $limit  Rows shown before "Alle anzeigen".
	 */
	public static function bars( array $values, int $base, string $caption, int $limit = 10 ): string {
		if ( ! $values ) {
			return '<p class="feuer-einsatz-muted">' . esc_html__( 'Keine Angaben im Zeitraum.', 'feuer-einsatz' ) . '</p>';
		}
		$max  = max( 1, max( $values ) );
		$rows = array();
		foreach ( $values as $label => $count ) {
			$rows[] = '<tr><th scope="row">' . esc_html( (string) $label ) . '</th><td class="feuer-einsatz-bar-cell" aria-hidden="true"><span class="feuer-einsatz-bar" style="width:' . esc_attr( self::percent( (int) $count, $max ) ) . '"></span></td><td class="num">' . esc_html( number_format_i18n( (int) $count ) ) . '</td>' . ( $base > 0 ? '<td class="num feuer-einsatz-muted">' . esc_html( number_format_i18n( 100 * $count / $base, 0 ) ) . ' %</td>' : '' ) . '</tr>';
		}
		$head = '<table class="feuer-einsatz-bars"><caption class="screen-reader-text">' . esc_html( $caption ) . '</caption><thead class="screen-reader-text"><tr><th scope="col">' . esc_html__( 'Wert', 'feuer-einsatz' ) . '</th><th scope="col">' . esc_html__( 'Balken', 'feuer-einsatz' ) . '</th><th scope="col">' . esc_html__( 'Anzahl', 'feuer-einsatz' ) . '</th>' . ( $base > 0 ? '<th scope="col">' . esc_html__( 'Anteil', 'feuer-einsatz' ) . '</th>' : '' ) . '</tr></thead><tbody>';
		$html = $head . implode( '', array_slice( $rows, 0, $limit ) ) . '</tbody></table>';
		if ( count( $rows ) > $limit ) {
			$html .= '<details class="feuer-einsatz-more"><summary>' . esc_html( sprintf( /* translators: %d: number of further rows */ __( 'Alle anzeigen (%d weitere)', 'feuer-einsatz' ), count( $rows ) - $limit ) ) . '</summary>' . $head . implode( '', array_slice( $rows, $limit ) ) . '</tbody></table></details>';
		}
		return $html;
	}

	private static function percent( int $value, int $max ): string {
		return $value <= 0 ? '0' : max( 2, round( 100 * $value / max( 1, $max ), 1 ) ) . '%';
	}
}
