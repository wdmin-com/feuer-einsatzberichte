<?php
/**
 * Pure rules of a participant erasure: what is removed, which mentions are found,
 * which statistics stay. No database access, so the rules are testable without WordPress.
 *
 * Decision (assumption, see docs/PRIVACY_ERASURE_RU.md):
 * - removed: first and last name, job and rank title, functions, education and course
 *   lists, the link to the Mannschaft profile, the name copy on every assignment and
 *   full-name mentions in report texts and photo texts;
 * - kept without personal data: the participant row with its internal number, status
 *   "erased", and the assignments (report, function), so the statistics per participant
 *   keep counting under "Gelöschter Teilnehmer #<Nummer>".
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Privacy;

use FeuerEinsatz\Statistics\Statistics_Service;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Erasure_Plan {
	public const STATUS      = 'erased';
	public const SOURCE      = 'erased';
	public const REPLACEMENT = '[Name entfernt]';

	/** Fields of the participant row that hold personal data, with their German label. */
	public const PERSON_FIELDS = array(
		'first_name'       => 'Vorname',
		'last_name'        => 'Nachname',
		'job_title'        => 'Dienststellung',
		'rank_title'       => 'Dienstgrad',
		'function_values'  => 'Funktionen',
		'education_values' => 'Ausbildungen',
		'lehrgang_values'  => 'Lehrgänge',
	);

	/** Values written to the participant row. */
	public static function erased_row( string $now ): array {
		return array(
			'first_name'       => '',
			'last_name'        => '',
			'job_title'        => '',
			'rank_title'       => '',
			'function_values'  => '[]',
			'education_values' => '[]',
			'lehrgang_values'  => '[]',
			'profile_status'   => self::STATUS,
			'source_plugin'    => self::SOURCE,
			'source_id'        => null,
			'source_hash'      => '',
			'last_synced_at'   => null,
			'updated_at'       => $now,
		);
	}

	/**
	 * Name spellings that count as a mention. Only full names: a first or last name
	 * alone is too common to replace automatically.
	 *
	 * @return array<int, string>
	 */
	public static function name_variants( string $first, string $last ): array {
		$first = trim( preg_replace( '/\s+/u', ' ', $first ) );
		$last  = trim( preg_replace( '/\s+/u', ' ', $last ) );
		if ( '' === $first || '' === $last ) {
			return array();
		}
		$variants = array( $first . ' ' . $last, $last . ', ' . $first, $last . ' ' . $first );
		return array_values( array_unique( array_filter( $variants, static fn( $v ) => mb_strlen( $v ) >= 5 ) ) );
	}

	/** Regular expression matching any variant as a whole word, case-insensitive. */
	public static function pattern( array $variants ): ?string {
		if ( ! $variants ) {
			return null;
		}
		usort( $variants, static fn( $a, $b ) => mb_strlen( $b ) <=> mb_strlen( $a ) );
		$parts = array_map(
			static fn( $v ) => str_replace( array( '\\ ', ' ' ), '\s+', preg_quote( $v, '/' ) ),
			$variants
		);
		return '/(?<![\p{L}\p{N}])(?:' . implode( '|', $parts ) . ')(?![\p{L}\p{N}])/iu';
	}

	/**
	 * Replaces mentions. Works on HTML too, because names never contain "<" or ">".
	 *
	 * @return array{0: string, 1: int} New text and number of replacements.
	 */
	public static function replace( string $text, ?string $pattern, string $replacement = self::REPLACEMENT ): array {
		if ( null === $pattern || '' === $text ) {
			return array( $text, 0 );
		}
		$count = 0;
		$new   = preg_replace( $pattern, $replacement, $text, -1, $count );
		return null === $new ? array( $text, 0 ) : array( $new, (int) $count );
	}

	/**
	 * Lists the kinds of personal data that are present and will be removed.
	 *
	 * @param array<string, mixed> $person    Hydrated participant row.
	 * @param int                  $assigned  Assignments carrying a name copy.
	 * @param int                  $mentions  Full-name mentions in texts.
	 * @return array<int, string> German labels for the letter.
	 */
	public static function erased_items( array $person, int $assigned, int $mentions ): array {
		$items = array();
		$name  = array_filter( array( (string) ( $person['first_name'] ?? '' ), (string) ( $person['last_name'] ?? '' ) ), static fn( $v ) => '' !== trim( $v ) );
		if ( $name ) {
			$items[] = 'Vor- und Nachname im Teilnehmerverzeichnis';
		}
		foreach ( array( 'job_title', 'rank_title', 'function_values', 'education_values', 'lehrgang_values' ) as $field ) {
			$value = $person[ $field ] ?? '';
			if ( ( is_array( $value ) && $value ) || ( is_string( $value ) && '' !== trim( $value ) && '[]' !== trim( $value ) ) ) {
				$items[] = self::PERSON_FIELDS[ $field ];
			}
		}
		if ( 'mannschaft' === ( $person['source_plugin'] ?? '' ) ) {
			$items[] = 'Verknüpfung mit dem Mannschaftsprofil';
		}
		if ( $assigned > 0 ) {
			$items[] = sprintf( 'Name bei %d Einsatzzuordnung%s', $assigned, 1 === $assigned ? '' : 'en' );
		}
		if ( $mentions > 0 ) {
			$items[] = sprintf( '%d Nennung%s des vollständigen Namens in Einsatzberichten oder Fototexten', $mentions, 1 === $mentions ? '' : 'en' );
		}
		return $items;
	}

	/**
	 * Statistics of one participant, counted with the same rules as the statistics page.
	 *
	 * @param array<int, array{report_id: int, date: string, own_date?: bool, function: string, published: bool}> $assignments
	 * @return array{reports: int, assignments: int, first: string, last: string, by_year: array<int, int>, by_function: array<string, int>}
	 */
	public static function statistics( int $person_id, array $assignments ): array {
		$reports = array();
		foreach ( $assignments as $a ) {
			if ( empty( $a['published'] ) || ! Statistics_Service::valid_date( (string) $a['date'] ) ) {
				continue; // The statistics count published reports only.
			}
			$id = (int) $a['report_id'];
			if ( ! isset( $reports[ $id ] ) ) {
				$reports[ $id ] = array( 'id' => $id, 'date' => (string) $a['date'], 'own_date' => (bool) ( $a['own_date'] ?? true ), 'time' => '', 'categories' => array(), 'orgs' => array(), 'people' => array() );
			}
			$reports[ $id ]['people'][] = array( 'id' => $person_id, 'name' => '', 'function' => (string) $a['function'] );
		}
		$empty = array( 'reports' => 0, 'assignments' => 0, 'first' => '', 'last' => '', 'by_year' => array(), 'by_function' => array() );
		if ( ! $reports ) {
			return $empty;
		}
		$dates = array_column( $reports, 'date' );
		sort( $dates );
		$first = $dates[0];
		$last  = $dates[ count( $dates ) - 1 ];
		$data  = Statistics_Service::aggregate( array_values( $reports ), $first, $last, array( 'person' => $person_id ) );
		return array(
			'reports'     => (int) $data['reports'],
			'assignments' => (int) $data['assignments'],
			'first'       => $first,
			'last'        => $last,
			'by_year'     => array_filter( $data['by_year'] ),
			'by_function' => $data['by_function'],
		);
	}

	/** Label of an erased participant in statistics and lists. */
	public static function label( int $person_id ): string {
		return sprintf( 'Gelöschter Teilnehmer #%d', $person_id );
	}

	/** Key under which an erased external profile is blocked from being copied again. */
	public static function source_key( string $plugin, int $source_id ): string {
		return hash( 'sha256', $plugin . ':' . $source_id );
	}
}
