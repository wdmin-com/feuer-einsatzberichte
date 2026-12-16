<?php
/**
 * Read-only REST representation of published reports.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Reports;

use FeuerEinsatz\Places\Public_Place_Service;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * All place fields come from the public place service.
 */
final class Public_Api {
	/**
	 * Registers routes after WordPress REST initialization.
	 *
	 * @return void
	 */
	public static function register(): void {
		register_rest_route(
			'feuer-einsatz/v1',
			'/reports',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'list_reports' ),
				'permission_callback' => '__return_true',
				'args'                => array( 'page' => array( 'default' => 1, 'sanitize_callback' => 'absint' ) ),
			)
		);
		register_rest_route(
			'feuer-einsatz/v1',
			'/reports/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'get_report' ),
				'permission_callback' => '__return_true',
				'args'                => array( 'id' => array( 'required' => true, 'sanitize_callback' => 'absint' ) ),
			)
		);
	}

	/**
	 * Returns a bounded page of public report summaries.
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function list_reports( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		global $wpdb;
		$page = max( 1, min( 10000, absint( $request->get_param( 'page' ) ) ) );
		$query = new \WP_Query( array( 'post_type' => Report_Type::NAME, 'post_status' => 'publish', 'posts_per_page' => 20, 'paged' => $page, 'ignore_sticky_posts' => true ) );
		if ( '' !== $wpdb->last_error ) {
			return new \WP_Error( 'feuer_einsatz_public_reports_read_failed', __( 'Die veröffentlichten Einsatzberichte konnten derzeit nicht aus der Datenbank geladen werden. Versuchen Sie es später erneut.', 'feuer-einsatz' ), array( 'status' => 503 ) );
		}
		$items = array();
		foreach ( $query->posts as $post ) {
			$items[] = self::representation( $post );
		}
		return new \WP_REST_Response( array( 'items' => $items, 'page' => $page, 'total_pages' => (int) $query->max_num_pages ), 200 );
	}

	/**
	 * Returns one published report without private metadata.
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function get_report( \WP_REST_Request $request ) {
		$post = get_post( absint( $request->get_param( 'id' ) ) );
		if ( ! $post || Report_Type::NAME !== $post->post_type || 'publish' !== $post->post_status ) {
			return new \WP_Error( 'feuer_einsatz_public_report_missing', __( 'Dieser veröffentlichte Einsatzbericht wurde nicht gefunden.', 'feuer-einsatz' ), array( 'status' => 404 ) );
		}
		return new \WP_REST_Response( self::representation( $post ), 200 );
	}

	/**
	 * Builds one strict allowlist of public fields.
	 *
	 * @param \WP_Post $post Published report.
	 * @return array<string, mixed>
	 */
	private static function representation( \WP_Post $post ): array {
		return array(
			'id'      => (int) $post->ID,
			'title'   => get_the_title( $post ),
			'excerpt' => get_the_excerpt( $post ),
			'date'    => get_the_date( DATE_W3C, $post ),
			'url'     => get_permalink( $post ),
			'place'   => ( new Public_Place_Service() )->for_report( (int) $post->ID ),
		);
	}
}
