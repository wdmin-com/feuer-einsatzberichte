<?php
/**
 * /aenderungen: what changed since the last sync, for Nextcloud and similar.
 *
 * Paging uses a cursor (modification time + ID), so items with the same
 * timestamp are neither skipped nor repeated.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Api;

use FeuerEinsatz\Infrastructure\Schema;
use FeuerEinsatz\Reports\Report_Type;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Api_Changes {
	/** GET /aenderungen?typ=einsaetze|mannschaft&since=ISO&cursor=&limit= */
	public static function list( \WP_REST_Request $request ) {
		global $wpdb;
		$type  = (string) ( $request->get_param( 'typ' ) ?: 'einsaetze' );
		$limit = max( 1, min( 500, absint( $request->get_param( 'limit' ) ?: 200 ) ) );
		if ( ! in_array( $type, array( 'einsaetze', 'mannschaft' ), true ) ) {
			return Api_Rest::bad_request( 'changes_type_invalid', __( 'typ erlaubt einsaetze oder mannschaft.', 'feuer-einsatz' ) );
		}
		$after_time = '1970-01-01 00:00:00';
		$after_id   = 0;
		$cursor     = (string) $request->get_param( 'cursor' );
		if ( '' !== $cursor ) {
			$decoded = self::decode( $cursor );
			if ( null === $decoded ) {
				return Api_Rest::bad_request( 'cursor_invalid', __( 'cursor ist ungültig. Verwenden Sie next_cursor aus der letzten Antwort.', 'feuer-einsatz' ) );
			}
			list( $after_time, $after_id ) = $decoded;
		} elseif ( '' !== (string) $request->get_param( 'since' ) ) {
			$gmt = Api_Rest::gmt_from_iso( (string) $request->get_param( 'since' ) );
			if ( null === $gmt ) {
				return Api_Rest::bad_request( 'date_invalid', __( 'since muss ein Datum im Format ISO 8601 sein.', 'feuer-einsatz' ) );
			}
			$after_time = $gmt;
			$after_id   = PHP_INT_MAX; // Strictly after the given moment.
		}
		$tables = Schema::table_names();
		if ( 'einsaetze' === $type ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT p.ID AS id, p.post_status AS status, p.post_modified_gmt AS modified, r.uuid FROM {$wpdb->posts} p LEFT JOIN {$tables['reports']} r ON r.post_id = p.ID WHERE p.post_type = %s AND p.post_status NOT IN ('auto-draft', 'inherit') AND ( p.post_modified_gmt > %s OR ( p.post_modified_gmt = %s AND p.ID > %d ) ) ORDER BY p.post_modified_gmt ASC, p.ID ASC LIMIT %d", Report_Type::NAME, $after_time, $after_time, min( $after_id, PHP_INT_MAX ), $limit + 1 ), ARRAY_A );
		} else {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, profile_status AS status, updated_at AS modified, uuid FROM {$tables['people']} WHERE updated_at > %s OR ( updated_at = %s AND id > %d ) ORDER BY updated_at ASC, id ASC LIMIT %d", $after_time, $after_time, min( $after_id, PHP_INT_MAX ), $limit + 1 ), ARRAY_A );
		}
		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
			return new \WP_Error( 'feuer_einsatz_api_changes_read_failed', __( 'Die Änderungen konnten nicht gelesen werden.', 'feuer-einsatz' ), array( 'status' => 500 ) );
		}
		$has_more = count( $rows ) > $limit;
		$rows     = array_slice( $rows, 0, $limit );
		$items    = array();
		foreach ( $rows as $row ) {
			$items[] = array( 'id' => (int) $row['id'], 'uuid' => $row['uuid'] ? (string) $row['uuid'] : null, 'status' => (string) $row['status'], 'modified_gmt' => Api_Rest::iso( (string) $row['modified'] ) );
		}
		$last = end( $rows );
		return new \WP_REST_Response(
			array(
				'typ'         => $type,
				'items'       => $items,
				'has_more'    => $has_more,
				'next_cursor' => $last ? self::encode( (string) $last['modified'], (int) $last['id'] ) : ( '' !== $cursor ? $cursor : self::encode( $after_time, $after_id ) ),
				'server_time' => gmdate( 'Y-m-d\TH:i:s\Z' ),
			),
			200
		);
	}

	public static function encode( string $time, int $id ): string {
		return rtrim( strtr( base64_encode( $time . '|' . $id ), '+/', '-_' ), '=' );
	}

	/** @return array{0: string, 1: int}|null */
	public static function decode( string $cursor ): ?array {
		$raw = base64_decode( strtr( $cursor, '-_', '+/' ), true );
		if ( false === $raw || ! preg_match( '/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\|(\d{1,19})$/D', $raw, $m ) ) {
			return null;
		}
		return array( $m[1], (int) $m[2] );
	}
}
