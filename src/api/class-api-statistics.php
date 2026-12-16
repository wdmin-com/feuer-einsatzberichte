<?php
/**
 * /statistik: the same numbers as the Statistik page (Statistics_Service).
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Api;

use FeuerEinsatz\Statistics\Statistics_Service;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Api_Statistics {
	/** GET /statistik?from=&to=&year=&category=&organization=&person=&compare=previous_year */
	public static function get( \WP_REST_Request $request ) {
		$year = (string) $request->get_param( 'year' );
		$from = (string) $request->get_param( 'from' );
		$to   = (string) $request->get_param( 'to' );
		if ( '' !== $year ) {
			if ( ! preg_match( '/^\d{4}$/D', $year ) ) {
				return Api_Rest::bad_request( 'statistics_year_invalid', __( 'year muss eine vierstellige Jahreszahl sein.', 'feuer-einsatz' ) );
			}
			$from = $year . '-01-01';
			$to   = $year . '-12-31';
		} elseif ( '' === $from && '' === $to ) {
			$from = wp_date( 'Y' ) . '-01-01';
			$to   = wp_date( 'Y-m-d' );
		}
		$filters = array();
		foreach ( array( 'category', 'organization', 'person' ) as $key ) {
			$value = absint( $request->get_param( $key ) );
			if ( $value > 0 ) {
				$filters[ $key ] = $value;
			}
		}
		$service = new Statistics_Service();
		$data    = $service->detailed( $from, $to, $filters );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$out                = self::shape( $data );
		$out['filters']     = (object) $filters;
		$unpublished        = $service->unpublished( $from, $to );
		$out['unpublished'] = is_wp_error( $unpublished ) ? null : $unpublished;
		if ( 'previous_year' === $request->get_param( 'compare' ) ) {
			list( $prev_from, $prev_to ) = Statistics_Service::previous_year( $from, $to );
			$previous                    = $service->detailed( $prev_from, $prev_to, $filters );
			$out['previous_year']        = is_wp_error( $previous ) ? null : self::shape( $previous );
		}
		return new \WP_REST_Response( $out, 200 );
	}

	/** Lists keyed by name become [{name, reports}] so JSON clients get stable arrays. */
	private static function shape( array $data ): array {
		foreach ( array( 'by_category', 'by_organization', 'by_function' ) as $key ) {
			$list = array();
			foreach ( (array) $data[ $key ] as $name => $count ) {
				$list[] = array( 'name' => (string) $name, 'count' => (int) $count );
			}
			$data[ $key ] = $list;
		}
		foreach ( array( 'by_month', 'by_year', 'by_weekday' ) as $key ) {
			$map = array();
			foreach ( (array) $data[ $key ] as $name => $count ) {
				$map[ (string) $name ] = (int) $count;
			}
			$data[ $key ] = (object) $map;
		}
		$data['by_hour']  = array_values( array_map( 'intval', (array) $data['by_hour'] ) );
		$data['avg_crew'] = null === $data['avg_crew'] ? null : round( (float) $data['avg_crew'], 2 );
		return $data;
	}
}
