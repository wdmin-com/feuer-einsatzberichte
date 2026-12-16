<?php
/**
 * Keeps post_modified_gmt of Einsatz posts filled.
 *
 * WordPress copies post_date_gmt into post_modified_gmt when a post is inserted
 * with an explicit post_date. Drafts have no post_date_gmt (0000-00-00), so a new
 * draft had no GMT modification time. The API needs it for modified_gmt,
 * expected_modified and the change feed (/aenderungen).
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Api;

use FeuerEinsatz\Reports\Report_Type;

defined( 'ABSPATH' ) || exit;

final class Api_Modified_Time {

	public const ZERO          = '0000-00-00 00:00:00';
	public const REPAIR_OPTION = 'feuer_einsatz_modified_gmt_repaired';

	public static function register(): void {
		add_filter( 'wp_insert_post_data', array( self::class, 'fill' ), 99, 1 );
		// Only where modified_gmt is read: the admin and the REST API.
		add_action( 'admin_init', array( self::class, 'repair' ) );
		add_action( 'rest_api_init', array( self::class, 'repair' ), 1 );
	}

	/**
	 * @param array<string, mixed> $data Slashed post data.
	 * @return array<string, mixed>
	 */
	public static function fill( $data ) {
		if ( ! is_array( $data ) || Report_Type::NAME !== ( $data['post_type'] ?? '' ) ) {
			return $data;
		}
		if ( self::ZERO === (string) ( $data['post_modified_gmt'] ?? self::ZERO ) && ! empty( $data['post_modified'] ) && self::ZERO !== $data['post_modified'] ) {
			$data['post_modified_gmt'] = get_gmt_from_date( (string) $data['post_modified'] );
		}
		return $data;
	}

	/**
	 * One-time repair of posts saved before this fix.
	 */
	public static function repair(): void {
		if ( get_option( self::REPAIR_OPTION ) ) {
			return;
		}
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_modified FROM {$wpdb->posts} WHERE post_type = %s AND post_modified_gmt = %s AND post_modified <> %s", Report_Type::NAME, self::ZERO, self::ZERO ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( (array) $rows as $row ) {
			$wpdb->update( $wpdb->posts, array( 'post_modified_gmt' => get_gmt_from_date( (string) $row['post_modified'] ) ), array( 'ID' => (int) $row['ID'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			clean_post_cache( (int) $row['ID'] );
		}
		update_option( self::REPAIR_OPTION, 1, true );
	}
}
