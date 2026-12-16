<?php
/**
 * /mannschaft: participants. Profiles from the Mannschaft plugin are read-only
 * here (they are kept in that plugin and synced automatically); local
 * participants can be created, changed and archived.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Api;

use FeuerEinsatz\Infrastructure\Schema;
use FeuerEinsatz\People\People_Repository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Api_People {
	private const COLUMNS = 'id, uuid, source_plugin, source_id, first_name, last_name, job_title, rank_title, function_values, education_values, lehrgang_values, profile_status, last_synced_at, created_at, updated_at';

	/** GET /mannschaft?status=active|archived|all&source=local|mannschaft&search=&updated_after= */
	public static function list( \WP_REST_Request $request ) {
		global $wpdb;
		list( $page, $per_page ) = Api_Rest::paging( $request, 50 );
		$table  = Schema::table_names()['people'];
		$where  = array( "profile_status <> 'erased'" );
		$params = array();
		$status = (string) ( $request->get_param( 'status' ) ?: 'active' );
		if ( in_array( $status, array( 'active', 'archived' ), true ) ) {
			$where[]  = 'profile_status = %s';
			$params[] = $status;
		} elseif ( 'all' !== $status ) {
			return Api_Rest::bad_request( 'status_invalid_filter', __( 'status erlaubt active, archived oder all.', 'feuer-einsatz' ) );
		}
		$source = (string) $request->get_param( 'source' );
		if ( '' !== $source ) {
			if ( ! in_array( $source, array( 'local', 'mannschaft' ), true ) ) {
				return Api_Rest::bad_request( 'source_invalid', __( 'source erlaubt local oder mannschaft.', 'feuer-einsatz' ) );
			}
			$where[]  = 'source_plugin = %s';
			$params[] = $source;
		}
		$search = trim( sanitize_text_field( (string) $request->get_param( 'search' ) ) );
		if ( '' !== $search ) {
			$like     = '%' . $wpdb->esc_like( mb_substr( $search, 0, 100 ) ) . '%';
			$where[]  = '(first_name LIKE %s OR last_name LIKE %s OR job_title LIKE %s OR CONCAT(first_name, \' \', last_name) LIKE %s)';
			$params   = array_merge( $params, array( $like, $like, $like, $like ) );
		}
		$updated_after = (string) $request->get_param( 'updated_after' );
		if ( '' !== $updated_after ) {
			$gmt = Api_Rest::gmt_from_iso( $updated_after );
			if ( null === $gmt ) {
				return Api_Rest::bad_request( 'date_invalid', __( 'updated_after muss ein Datum im Format ISO 8601 sein.', 'feuer-einsatz' ) );
			}
			$where[]  = 'updated_at > %s';
			$params[] = $gmt;
		}
		$sql_where = implode( ' AND ', $where );
		// phpcs:ignore WordPress.DB.PreparedSQL -- table name and fixed clauses; values prepared.
		$count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$sql_where}";
		$total     = (int) $wpdb->get_var( $params ? $wpdb->prepare( $count_sql, ...$params ) : $count_sql );
		$rows      = $wpdb->get_results( $wpdb->prepare( 'SELECT ' . self::COLUMNS . " FROM {$table} WHERE {$sql_where} ORDER BY last_name ASC, first_name ASC, id ASC LIMIT %d OFFSET %d", ...array_merge( $params, array( $per_page, ( $page - 1 ) * $per_page ) ) ), ARRAY_A );
		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
			return new \WP_Error( 'feuer_einsatz_people_list_failed', __( 'Die Teilnehmerliste konnte nicht gelesen werden.', 'feuer-einsatz' ), array( 'status' => 500 ) );
		}
		return Api_Rest::list_response( array_map( array( self::class, 'representation' ), $rows ), $total, $page, $per_page );
	}

	/** GET /mannschaft/{id} */
	public static function get( \WP_REST_Request $request ) {
		$row = self::find( (int) $request['id'] );
		return is_wp_error( $row ) ? $row : new \WP_REST_Response( self::representation( $row ), 200 );
	}

	/** POST /mannschaft: a local participant (not in the Mannschaft plugin). */
	public static function create( \WP_REST_Request $request ) {
		$input = self::input( Api_Rest::body( $request ), array() );
		if ( is_wp_error( $input ) ) {
			return $input;
		}
		$id = ( new People_Repository() )->create_local( $input );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$row      = self::find( (int) $id );
		$response = new \WP_REST_Response( is_wp_error( $row ) ? array( 'id' => (int) $id ) : self::representation( $row ), 201 );
		$response->header( 'Location', rest_url( Api_Rest::NAMESPACE . '/mannschaft/' . (int) $id ) );
		return $response;
	}

	/** PATCH /mannschaft/{id}: only local participants. */
	public static function update( \WP_REST_Request $request ) {
		$row = self::find( (int) $request['id'] );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		if ( 'local' !== $row['source_plugin'] ) {
			return self::external_profile();
		}
		$input = self::input( Api_Rest::body( $request ), $row );
		if ( is_wp_error( $input ) ) {
			return $input;
		}
		$result = ( new People_Repository() )->update_local( (int) $row['id'], $input );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$row = self::find( (int) $row['id'] );
		return is_wp_error( $row ) ? $row : new \WP_REST_Response( self::representation( $row ), 200 );
	}

	/** POST /mannschaft/{id}/status {status: active|archived} */
	public static function set_status( \WP_REST_Request $request ) {
		$row = self::find( (int) $request['id'] );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		if ( 'local' !== $row['source_plugin'] ) {
			return self::external_profile();
		}
		$body   = Api_Rest::body( $request );
		$status = isset( $body['status'] ) && is_scalar( $body['status'] ) ? sanitize_key( (string) $body['status'] ) : '';
		if ( ! in_array( $status, array( 'active', 'archived' ), true ) ) {
			return Api_Rest::bad_request( 'person_status_value', __( 'status erlaubt active oder archived.', 'feuer-einsatz' ) );
		}
		$result = ( new People_Repository() )->set_local_status( (int) $row['id'], $status );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$row = self::find( (int) $row['id'] );
		return is_wp_error( $row ) ? $row : new \WP_REST_Response( self::representation( $row ), 200 );
	}

	/** @return array<string, mixed> */
	public static function representation( array $row ): array {
		$list = static function ( $value ): array {
			$decoded = is_array( $value ) ? $value : json_decode( (string) $value, true );
			return is_array( $decoded ) ? array_values( array_map( 'strval', $decoded ) ) : array();
		};
		$local = 'local' === (string) $row['source_plugin'];
		return array(
			'id'           => (int) $row['id'],
			'uuid'         => (string) $row['uuid'],
			'source'       => $local ? 'local' : (string) $row['source_plugin'],
			'source_id'    => null !== $row['source_id'] && '' !== (string) $row['source_id'] ? (int) $row['source_id'] : null,
			'editable'     => $local,
			'first_name'   => (string) $row['first_name'],
			'last_name'    => (string) $row['last_name'],
			'job_title'    => (string) $row['job_title'],
			'rank_title'   => (string) $row['rank_title'],
			'functions'    => $list( $row['function_values'] ),
			'education'    => $list( $row['education_values'] ),
			'courses'      => $list( $row['lehrgang_values'] ),
			'status'       => (string) $row['profile_status'],
			'synced_gmt'   => Api_Rest::iso( $row['last_synced_at'] ?? null ),
			'created_gmt'  => Api_Rest::iso( $row['created_at'] ?? null ),
			'updated_gmt'  => Api_Rest::iso( $row['updated_at'] ?? null ),
		);
	}

	/** @return array<string, mixed>|\WP_Error */
	private static function find( int $id ) {
		global $wpdb;
		$table = Schema::table_names()['people'];
		$row   = $id > 0 ? $wpdb->get_row( $wpdb->prepare( 'SELECT ' . self::COLUMNS . " FROM {$table} WHERE id = %d", $id ), ARRAY_A ) : null;
		if ( '' !== $wpdb->last_error ) {
			return new \WP_Error( 'feuer_einsatz_person_read_failed', __( 'Die Teilnehmerdaten konnten nicht gelesen werden.', 'feuer-einsatz' ), array( 'status' => 500 ) );
		}
		if ( ! is_array( $row ) || 'erased' === $row['profile_status'] ) {
			return new \WP_Error( 'feuer_einsatz_person_not_found', __( 'Dieser Teilnehmer wurde nicht gefunden.', 'feuer-einsatz' ), array( 'status' => 404 ) );
		}
		return $row;
	}

	/**
	 * Builds the repository input; on PATCH missing fields keep their stored value.
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function input( array $body, array $stored ) {
		$input = array();
		foreach ( array( 'first_name', 'last_name', 'job_title', 'rank_title' ) as $field ) {
			if ( array_key_exists( $field, $body ) ) {
				if ( ! is_scalar( $body[ $field ] ) && null !== $body[ $field ] ) {
					return Api_Rest::bad_request( 'person_field_type', sprintf( /* translators: %s: field */ __( '%s muss Text sein.', 'feuer-einsatz' ), $field ) );
				}
				$input[ $field ] = (string) $body[ $field ];
			} else {
				$input[ $field ] = (string) ( $stored[ $field ] ?? '' );
			}
		}
		if ( array_key_exists( 'functions', $body ) ) {
			if ( ! is_array( $body['functions'] ) ) {
				return Api_Rest::bad_request( 'person_functions_type', __( 'functions muss eine Liste von Texten sein.', 'feuer-einsatz' ) );
			}
			$input['function_values'] = array_values( $body['functions'] );
		} else {
			$stored_functions         = json_decode( (string) ( $stored['function_values'] ?? '[]' ), true );
			$input['function_values'] = is_array( $stored_functions ) ? $stored_functions : array();
		}
		return $input;
	}

	private static function external_profile(): \WP_Error {
		return new \WP_Error( 'feuer_einsatz_api_person_not_editable', __( 'Dieses Profil kommt aus dem Mannschaft-Plugin und wird dort gepflegt; Änderungen kommen automatisch hierher. Über die API lassen sich nur lokale Teilnehmer ändern.', 'feuer-einsatz' ), array( 'status' => 409 ) );
	}
}
