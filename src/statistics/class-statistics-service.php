<?php
/**
 * Counts published incidents for a period and breaks them down.
 *
 * Reading (database) and counting (aggregate) are separate, so the counting
 * rules can be tested without WordPress.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Statistics;

use FeuerEinsatz\Infrastructure\Schema;
use FeuerEinsatz\Reports\Category_Taxonomy;
use FeuerEinsatz\Reports\Report_Type;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Statistics over published reports and their historical participant assignments.
 */
final class Statistics_Service {
	private const EVENT_DATE_META = '_feuer_einsatz_event_date';
	private const PLACE_META      = '_feuer_einsatz_private_place';
	private const ORG_META        = '_feuer_einsatz_organization_ids';

	/**
	 * Returns annual counts. Undated reports use their WordPress publication date.
	 *
	 * @param int $year Calendar year.
	 * @return array{reports: int, assignments: int, people: int}|WP_Error
	 */
	public function annual( int $year ) {
		if ( $year < 1900 || $year > 2100 ) {
			return new WP_Error( 'feuer_einsatz_statistics_year_invalid', __( 'Das Statistikjahr muss zwischen 1900 und 2100 liegen. Wählen Sie ein gültiges Jahr.', 'feuer-einsatz' ) );
		}
		$data = $this->detailed( sprintf( '%04d-01-01', $year ), sprintf( '%04d-12-31', $year ) );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		return array( 'reports' => $data['reports'], 'assignments' => $data['assignments'], 'people' => $data['people'] );
	}

	/**
	 * Detailed breakdown for a date range (inclusive dates, Y-m-d).
	 *
	 * @param array{category?: int, organization?: int, person?: int} $filters
	 * @return array<string, mixed>|WP_Error
	 */
	public function detailed( string $from, string $to, array $filters = array() ) {
		if ( ! self::valid_date( $from ) || ! self::valid_date( $to ) || $from > $to ) {
			return new WP_Error( 'feuer_einsatz_statistics_range_invalid', __( 'Der Zeitraum ist ungültig. Geben Sie ein Start- und Enddatum an, wobei der Start nicht nach dem Ende liegen darf.', 'feuer-einsatz' ) );
		}
		$reports = $this->read_reports( $from, $to );
		if ( is_wp_error( $reports ) ) {
			return $reports;
		}
		return self::aggregate( $reports, $from, $to, $filters );
	}

	/**
	 * Counts reports in the period that are not published yet and therefore not in the statistics.
	 *
	 * @return array{draft: int, pending: int, private: int}|WP_Error
	 */
	public function unpublished( string $from, string $to ) {
		global $wpdb;
		if ( ! self::valid_date( $from ) || ! self::valid_date( $to ) ) {
			return new WP_Error( 'feuer_einsatz_statistics_range_invalid', __( 'Der Zeitraum ist ungültig.', 'feuer-einsatz' ) );
		}
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.post_status AS status, COUNT(*) AS total
				FROM {$wpdb->posts} p
				LEFT JOIN {$wpdb->postmeta} d ON d.post_id = p.ID AND d.meta_key = %s
				WHERE p.post_type = %s AND p.post_status IN (%s, %s, %s)
				AND COALESCE(NULLIF(d.meta_value, ''), DATE(p.post_date)) >= %s
				AND COALESCE(NULLIF(d.meta_value, ''), DATE(p.post_date)) <= %s
				GROUP BY p.post_status",
				self::EVENT_DATE_META,
				Report_Type::NAME,
				'draft',
				'pending',
				'private',
				$from,
				$to
			),
			ARRAY_A
		);
		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
			return new WP_Error( 'feuer_einsatz_statistics_read_failed', __( 'Die noch nicht veröffentlichten Einsätze konnten nicht gezählt werden. Prüfen Sie die Datenbankverbindung und das Serverprotokoll.', 'feuer-einsatz' ) );
		}
		$out = array( 'draft' => 0, 'pending' => 0, 'private' => 0 );
		foreach ( $rows as $row ) {
			$out[ (string) $row['status'] ] = (int) $row['total'];
		}
		return $out;
	}

	/**
	 * Same calendar span one year earlier. 29 February becomes 28 February.
	 *
	 * @return array{0: string, 1: string}
	 */
	public static function previous_year( string $from, string $to ): array {
		return array( self::shift_year( $from, -1 ), self::shift_year( $to, -1 ) );
	}

	public static function shift_year( string $date, int $years ): string {
		$year  = (int) substr( $date, 0, 4 ) + $years;
		$month = (int) substr( $date, 5, 2 );
		$day   = (int) substr( $date, 8, 2 );
		while ( $day > 28 && ! checkdate( $month, $day, $year ) ) {
			--$day;
		}
		return sprintf( '%04d-%02d-%02d', $year, $month, $day );
	}

	public static function valid_date( string $date ): bool {
		return (bool) preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $date ) && checkdate( (int) substr( $date, 5, 2 ), (int) substr( $date, 8, 2 ), (int) substr( $date, 0, 4 ) );
	}

	/**
	 * Reads the published reports of the period with everything the counting needs.
	 *
	 * @return array<int, array<string, mixed>>|WP_Error
	 */
	private function read_reports( string $from, string $to ) {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID AS id, NULLIF(d.meta_value, '') AS own_date, DATE(p.post_date) AS post_date
				FROM {$wpdb->posts} p
				LEFT JOIN {$wpdb->postmeta} d ON d.post_id = p.ID AND d.meta_key = %s
				WHERE p.post_type = %s AND p.post_status = %s
				AND COALESCE(NULLIF(d.meta_value, ''), DATE(p.post_date)) >= %s
				AND COALESCE(NULLIF(d.meta_value, ''), DATE(p.post_date)) <= %s
				ORDER BY p.ID ASC",
				self::EVENT_DATE_META,
				Report_Type::NAME,
				'publish',
				$from,
				$to
			),
			ARRAY_A
		);
		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
			return new WP_Error( 'feuer_einsatz_statistics_read_failed', __( 'Die Statistik konnte nicht aus der WordPress-Datenbank gelesen werden. Prüfen Sie die Plugin-Tabellen, die Datenbankverbindung und das Serverprotokoll.', 'feuer-einsatz' ) );
		}
		$reports = array();
		foreach ( $rows as $row ) {
			$id = (int) $row['id'];
			if ( isset( $reports[ $id ] ) ) {
				continue; // A duplicated date meta row must not count a report twice.
			}
			$own = is_string( $row['own_date'] ) && self::valid_date( $row['own_date'] );
			$reports[ $id ] = array(
				'id'         => $id,
				'date'       => $own ? (string) $row['own_date'] : (string) $row['post_date'],
				'own_date'   => $own,
				'time'       => '',
				'categories' => array(),
				'orgs'       => array(),
				'people'     => array(),
			);
		}
		if ( ! $reports ) {
			return array();
		}
		$ids = array_keys( $reports );
		update_meta_cache( 'post', $ids );
		update_object_term_cache( $ids, Report_Type::NAME );

		$org_names = array();
		$org_rows  = ( new \FeuerEinsatz\Organizations\Organization_Service() )->list_all();
		if ( is_array( $org_rows ) ) {
			foreach ( $org_rows as $org ) {
				$org_names[ (int) $org['id'] ] = (string) $org['name'];
			}
		}
		foreach ( $ids as $id ) {
			$place = get_post_meta( $id, self::PLACE_META, true );
			$time  = is_array( $place ) && isset( $place['event_time'] ) ? (string) $place['event_time'] : '';
			$reports[ $id ]['time'] = preg_match( '/^([01]\d|2[0-3]):[0-5]\d/', $time ) ? substr( $time, 0, 5 ) : '';
			$terms = get_the_terms( $id, Category_Taxonomy::NAME );
			if ( is_array( $terms ) ) {
				foreach ( $terms as $term ) {
					$reports[ $id ]['categories'][ (int) $term->term_id ] = (string) $term->name;
				}
			}
			$orgs = get_post_meta( $id, self::ORG_META, true );
			foreach ( is_array( $orgs ) ? $orgs : array() as $org_id ) {
				$org_id = absint( $org_id );
				if ( $org_id > 0 ) {
					/* translators: %d: organization ID */
					$reports[ $id ]['orgs'][ $org_id ] = $org_names[ $org_id ] ?? sprintf( __( 'Organisation #%d', 'feuer-einsatz' ), $org_id );
				}
			}
		}

		$tables = Schema::table_names();
		$in     = implode( ',', array_map( 'intval', $ids ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integer list and plugin table names.
		$assignments = $wpdb->get_results( "SELECT a.report_id, a.person_id, a.function_label, pe.profile_status AS person_status, COALESCE(NULLIF(TRIM(CONCAT(pe.first_name, ' ', pe.last_name)), ''), a.person_name_snapshot) AS name FROM {$tables['assignments']} a LEFT JOIN {$tables['people']} pe ON pe.id = a.person_id WHERE a.report_id IN ({$in}) ORDER BY a.id ASC", ARRAY_A );
		if ( '' !== $wpdb->last_error || ! is_array( $assignments ) ) {
			return new WP_Error( 'feuer_einsatz_statistics_assignments_failed', __( 'Die Teilnehmerzuordnungen konnten nicht gelesen werden. Prüfen Sie die Plugin-Tabellen und das Serverprotokoll.', 'feuer-einsatz' ) );
		}
		foreach ( $assignments as $a ) {
			$report_id = (int) $a['report_id'];
			if ( isset( $reports[ $report_id ] ) ) {
				$reports[ $report_id ]['people'][] = array( 'id' => (int) $a['person_id'], 'name' => trim( (string) $a['name'] ), 'function' => trim( (string) $a['function_label'] ), 'erased' => 'erased' === (string) $a['person_status'] );
			}
		}
		return array_values( $reports );
	}

	/**
	 * Counts reports. Pure: no WordPress calls except translation.
	 *
	 * Rules:
	 * - a report counts once in the totals, but in every category and organization it has;
	 * - a participation is one assignment; a person counts once per report even if assigned twice;
	 * - the average crew is taken only over reports with at least one recorded participant;
	 * - time of day only over reports with a recorded time.
	 *
	 * @param array<int, array<string, mixed>> $reports
	 * @param array<string, int>                $filters
	 * @return array<string, mixed>
	 */
	public static function aggregate( array $reports, string $from, string $to, array $filters = array() ): array {
		$result = array(
			'from'            => $from,
			'to'              => $to,
			'reports'         => 0,
			'assignments'     => 0,
			'people'          => 0,
			'staffed_reports' => 0,
			'avg_crew'        => null,
			'by_month'        => array(),
			'by_year'         => array(),
			'by_weekday'      => array_fill( 1, 7, 0 ),
			'by_hour'         => array_fill( 0, 24, 0 ),
			'by_category'     => array(),
			'by_organization' => array(),
			'by_function'     => array(),
			'by_person'       => array(),
			'quality'         => array( 'without_own_date' => 0, 'without_time' => 0, 'without_category' => 0, 'without_people' => 0 ),
		);
		$cursor = new \DateTimeImmutable( substr( $from, 0, 7 ) . '-01' );
		$end    = new \DateTimeImmutable( substr( $to, 0, 7 ) . '-01' );
		for ( $i = 0; $cursor <= $end && $i < 1200; $i++, $cursor = $cursor->modify( '+1 month' ) ) {
			$result['by_month'][ $cursor->format( 'Y-m' ) ] = 0;
		}
		for ( $year = (int) substr( $from, 0, 4 ); $year <= (int) substr( $to, 0, 4 ); $year++ ) {
			$result['by_year'][ $year ] = 0;
		}
		$persons = array();
		foreach ( $reports as $report ) {
			$date = (string) $report['date'];
			if ( $date < $from || $date > $to ) {
				continue;
			}
			$categories = (array) $report['categories'];
			$orgs       = (array) $report['orgs'];
			$people     = (array) $report['people'];
			if ( ! empty( $filters['category'] ) && ! isset( $categories[ (int) $filters['category'] ] ) ) {
				continue;
			}
			if ( ! empty( $filters['organization'] ) && ! isset( $orgs[ (int) $filters['organization'] ] ) ) {
				continue;
			}
			if ( ! empty( $filters['person'] ) && ! in_array( (int) $filters['person'], array_map( static fn( $p ) => (int) $p['id'], $people ), true ) ) {
				continue;
			}
			++$result['reports'];
			$month = substr( $date, 0, 7 );
			$result['by_month'][ $month ] = ( $result['by_month'][ $month ] ?? 0 ) + 1;
			$year = (int) substr( $date, 0, 4 );
			$result['by_year'][ $year ] = ( $result['by_year'][ $year ] ?? 0 ) + 1;
			++$result['by_weekday'][ (int) ( new \DateTimeImmutable( $date ) )->format( 'N' ) ];
			if ( empty( $report['own_date'] ) ) {
				++$result['quality']['without_own_date'];
			}
			if ( '' !== (string) $report['time'] ) {
				++$result['by_hour'][ (int) substr( (string) $report['time'], 0, 2 ) ];
			} else {
				++$result['quality']['without_time'];
			}
			if ( ! $categories ) {
				++$result['quality']['without_category'];
			}
			foreach ( $categories as $name ) {
				$result['by_category'][ $name ] = ( $result['by_category'][ $name ] ?? 0 ) + 1;
			}
			foreach ( $orgs as $name ) {
				$result['by_organization'][ $name ] = ( $result['by_organization'][ $name ] ?? 0 ) + 1;
			}
			if ( ! $people ) {
				++$result['quality']['without_people'];
				continue;
			}
			++$result['staffed_reports'];
			$seen_here = array();
			foreach ( $people as $person ) {
				++$result['assignments'];
				$function = '' !== (string) $person['function'] ? (string) $person['function'] : __( 'Ohne Funktion', 'feuer-einsatz' );
				$result['by_function'][ $function ] = ( $result['by_function'][ $function ] ?? 0 ) + 1;
				$pid = (int) $person['id'];
				if ( ! isset( $persons[ $pid ] ) ) {
					if ( ! empty( $person['erased'] ) ) {
						/* translators: %d: participant ID */
						$label = sprintf( __( 'Gelöschter Teilnehmer #%d', 'feuer-einsatz' ), $pid ); // Erased on request: counted, never named.
					} else {
						/* translators: %d: participant ID */
						$label = '' !== (string) $person['name'] ? (string) $person['name'] : sprintf( __( 'Teilnehmer #%d', 'feuer-einsatz' ), $pid );
					}
					$persons[ $pid ] = array( 'id' => $pid, 'name' => $label, 'erased' => ! empty( $person['erased'] ), 'reports' => 0, 'functions' => array() );
				}
				$persons[ $pid ]['functions'][ $function ] = ( $persons[ $pid ]['functions'][ $function ] ?? 0 ) + 1;
				if ( ! isset( $seen_here[ $pid ] ) ) {
					$seen_here[ $pid ] = true;
					++$persons[ $pid ]['reports'];
				}
			}
		}
		$result['people']   = count( $persons );
		$result['avg_crew'] = $result['staffed_reports'] > 0 ? $result['assignments'] / $result['staffed_reports'] : null;
		foreach ( array( 'by_category', 'by_organization', 'by_function' ) as $key ) {
			$values = $result[ $key ];
			uksort( $values, static fn( $a, $b ) => $values[ $b ] <=> $values[ $a ] ?: strcoll( (string) $a, (string) $b ) );
			$result[ $key ] = $values;
		}
		foreach ( $persons as $pid => $person ) {
			$functions = $person['functions'];
			uksort( $functions, static fn( $a, $b ) => $functions[ $b ] <=> $functions[ $a ] ?: strcoll( (string) $a, (string) $b ) );
			$persons[ $pid ]['main_function'] = (string) array_key_first( $functions );
			unset( $persons[ $pid ]['functions'] );
		}
		usort( $persons, static fn( $a, $b ) => $b['reports'] <=> $a['reports'] ?: strcoll( $a['name'], $b['name'] ) );
		$result['by_person'] = $persons;
		return $result;
	}
}
