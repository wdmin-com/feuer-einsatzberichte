<?php
/**
 * /einsaetze: reports through the plugin's own report, place and assignment services.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Api;

use FeuerEinsatz\Infrastructure\Schema;
use FeuerEinsatz\People\Assignment_Service;
use FeuerEinsatz\Places\Place_Service;
use FeuerEinsatz\Reports\Category_Taxonomy;
use FeuerEinsatz\Reports\Report_Service;
use FeuerEinsatz\Reports\Report_Type;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Api_Reports {
	public const STATUSES = array( 'draft', 'pending', 'publish', 'private', 'future', 'trash' );

	/** Fields passed 1:1 to Report_Service::save(). */
	private const SERVICE_FIELDS = array( 'title', 'content', 'excerpt', 'place', 'public_place_mode', 'map_length_meters', 'map_radius_meters', 'category_ids', 'new_category', 'organization_ids' );

	public static function list_args(): array {
		return array(
			'status'         => array( 'type' => 'string' ),
			'search'         => array( 'type' => 'string' ),
			'category'       => array( 'type' => 'integer' ),
			'modified_after' => array( 'type' => 'string' ),
			'from'           => array( 'type' => 'string' ),
			'to'             => array( 'type' => 'string' ),
			'orderby'        => array( 'type' => 'string', 'enum' => array( 'modified', 'date', 'id' ) ),
			'order'          => array( 'type' => 'string', 'enum' => array( 'asc', 'desc' ) ),
		);
	}

	/** GET /einsaetze */
	public static function list( \WP_REST_Request $request ) {
		list( $page, $per_page ) = Api_Rest::paging( $request );
		$statuses = array_values( array_diff( self::STATUSES, array( 'trash' ) ) );
		$raw      = trim( (string) $request->get_param( 'status' ) );
		if ( '' !== $raw && 'any' !== $raw ) {
			$statuses = array_values( array_unique( array_map( 'sanitize_key', explode( ',', $raw ) ) ) );
			if ( array_diff( $statuses, self::STATUSES ) ) {
				return Api_Rest::bad_request( 'status_invalid_filter', __( 'Unbekannter Status im Filter. Erlaubt: draft, pending, publish, private, future, trash (durch Komma getrennt).', 'feuer-einsatz' ) );
			}
		}
		$orderby = array( 'modified' => 'modified', 'date' => 'date', 'id' => 'ID' )[ (string) $request->get_param( 'orderby' ) ] ?? 'modified';
		$args    = array(
			'post_type'           => Report_Type::NAME,
			'post_status'         => $statuses,
			'posts_per_page'      => $per_page,
			'paged'               => $page,
			'orderby'             => array( $orderby => 'asc' === $request->get_param( 'order' ) ? 'ASC' : 'DESC', 'ID' => 'asc' === $request->get_param( 'order' ) ? 'ASC' : 'DESC' ),
			'ignore_sticky_posts' => true,
			'suppress_filters'    => true,
		);
		$search = trim( (string) $request->get_param( 'search' ) );
		if ( '' !== $search ) {
			$args['s'] = mb_substr( sanitize_text_field( $search ), 0, 100 );
		}
		$category = absint( $request->get_param( 'category' ) );
		if ( $category > 0 ) {
			$args['tax_query'] = array( array( 'taxonomy' => Category_Taxonomy::NAME, 'field' => 'term_id', 'terms' => $category ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
		}
		$modified_after = (string) $request->get_param( 'modified_after' );
		if ( '' !== $modified_after ) {
			$gmt = Api_Rest::gmt_from_iso( $modified_after );
			if ( null === $gmt ) {
				return Api_Rest::bad_request( 'date_invalid', __( 'modified_after muss ein Datum im Format ISO 8601 sein, z. B. 2026-12-01T00:00:00Z.', 'feuer-einsatz' ) );
			}
			$args['date_query'] = array( array( 'column' => 'post_modified_gmt', 'after' => $gmt, 'inclusive' => false ) );
		}
		$meta = array();
		foreach ( array( 'from' => '>=', 'to' => '<=' ) as $param => $compare ) {
			$value = (string) $request->get_param( $param );
			if ( '' === $value ) {
				continue;
			}
			if ( ! \FeuerEinsatz\Statistics\Statistics_Service::valid_date( $value ) ) {
				return Api_Rest::bad_request( 'date_invalid', __( 'from und to müssen Daten im Format JJJJ-MM-TT sein.', 'feuer-einsatz' ) );
			}
			$meta[] = array( 'key' => '_feuer_einsatz_event_date', 'value' => $value, 'compare' => $compare, 'type' => 'DATE' );
		}
		if ( $meta ) {
			$args['meta_query'] = array_merge( array( 'relation' => 'AND' ), $meta ); // phpcs:ignore WordPress.DB.SlowDBQuery
		}
		$query = new \WP_Query( $args );
		$items = array();
		foreach ( $query->posts as $post ) {
			$items[] = self::representation( $post );
		}
		return Api_Rest::list_response( $items, (int) $query->found_posts, $page, $per_page );
	}

	/** GET /einsaetze/{id} */
	public static function get( \WP_REST_Request $request ) {
		$post = self::find( (int) $request['id'] );
		return is_wp_error( $post ) ? $post : new \WP_REST_Response( self::representation( $post ), 200 );
	}

	/** POST /einsaetze: creates a draft (optionally submitted for review). */
	public static function create( \WP_REST_Request $request ) {
		$body     = Api_Rest::body( $request );
		$external = self::external_from( $body );
		if ( is_wp_error( $external ) ) {
			return $external;
		}
		if ( $external ) {
			$existing = self::find_by_external( $external['source'], $external['id'] );
			if ( is_wp_error( $existing ) ) {
				return $existing;
			}
			if ( $existing ) {
				// Same external message sent again: no duplicate, answer with the report.
				$response = new \WP_REST_Response( self::representation( $existing ), 200 );
				$response->header( 'X-Feuer-Einsatz-Duplicate', '1' );
				return $response;
			}
		}
		$target = isset( $body['status'] ) && is_scalar( $body['status'] ) ? sanitize_key( (string) $body['status'] ) : 'draft';
		if ( ! in_array( $target, array( 'draft', 'pending' ), true ) ) {
			return Api_Rest::bad_request( 'create_status_invalid', __( 'Neue Einsätze entstehen als Entwurf (draft) oder zur Prüfung (pending). Veröffentlichen Sie anschließend über /einsaetze/{id}/status.', 'feuer-einsatz' ) );
		}
		$participants = $body['participants'] ?? array();
		if ( ! is_array( $participants ) ) {
			return Api_Rest::bad_request( 'participants_invalid', __( 'participants muss eine Liste aus Objekten {person_id, function} sein.', 'feuer-einsatz' ) );
		}
		$toggles = self::toggles_from( $body );
		if ( is_wp_error( $toggles ) ) {
			return $toggles;
		}
		$input = array_intersect_key( $body, array_flip( self::SERVICE_FIELDS ) );
		if ( ! isset( $input['place'] ) || ! is_array( $input['place'] ) ) {
			$input['place'] = isset( $input['place'] ) ? $input['place'] : array();
		}
		if ( is_array( $input['place'] ) && ! isset( $input['place']['city'] ) ) {
			$input['place']['city'] = (string) \FeuerEinsatz\Settings\Settings::get( \FeuerEinsatz\Settings\Settings::GENERAL, 'default_city' );
		}
		if ( ! array_key_exists( 'public_place_mode', $input ) ) {
			$input['public_place_mode'] = 'street'; // As in the editor: street visible, house number hidden.
		}
		$id = ( new Report_Service() )->save( $input, 0 );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$after = self::after_save( $id, $toggles );
		if ( $external ) {
			global $wpdb;
			$wpdb->update( Schema::table_names()['reports'], array( 'origin' => $external['source'], 'origin_id' => $external['id'] ), array( 'post_id' => $id ) );
		}
		foreach ( $participants as $participant ) {
			$result = self::assign( $id, is_array( $participant ) ? $participant : array() );
			if ( is_wp_error( $result ) ) {
				return self::partial( $result, $id );
			}
		}
		if ( 'pending' === $target ) {
			$result = self::set_status( $id, 'pending', false );
			if ( is_wp_error( $result ) ) {
				return self::partial( $result, $id );
			}
		}
		if ( is_wp_error( $after ) ) {
			return self::partial( $after, $id );
		}
		$response = new \WP_REST_Response( self::representation( get_post( $id ) ), 201 );
		$response->header( 'Location', rest_url( Api_Rest::NAMESPACE . '/einsaetze/' . $id ) );
		return $response;
	}

	/** PATCH /einsaetze/{id}: only the given fields change. */
	public static function update( \WP_REST_Request $request ) {
		$post = self::find( (int) $request['id'] );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		if ( ! in_array( $post->post_status, array( 'draft', 'pending', 'private' ), true ) ) {
			return self::not_editable( $post );
		}
		$body = Api_Rest::body( $request );
		if ( isset( $body['expected_modified'] ) ) {
			$expected = Api_Rest::gmt_from_iso( is_scalar( $body['expected_modified'] ) ? (string) $body['expected_modified'] : '' );
			if ( null === $expected || $expected !== $post->post_modified_gmt ) {
				return new \WP_Error( 'feuer_einsatz_api_conflict', __( 'Der Einsatz wurde inzwischen geändert. Laden Sie ihn neu, übernehmen Sie Ihre Änderung und senden Sie sie mit dem neuen modified_gmt.', 'feuer-einsatz' ), array( 'status' => 409, 'modified_gmt' => Api_Rest::iso( $post->post_modified_gmt ) ) );
			}
		}
		$toggles = self::toggles_from( $body );
		if ( is_wp_error( $toggles ) ) {
			return $toggles;
		}
		$input = array_intersect_key( $body, array_flip( self::SERVICE_FIELDS ) );
		if ( isset( $input['place'] ) && is_array( $input['place'] ) ) {
			// PATCH: given place fields replace stored ones, the rest stays.
			$stored         = get_post_meta( $post->ID, '_feuer_einsatz_private_place', true );
			$input['place'] = array_merge( is_array( $stored ) ? $stored : array(), $input['place'] );
		}
		if ( ! $input && ! $toggles ) {
			return Api_Rest::bad_request( 'nothing_to_change', __( 'Die Anfrage enthält kein änderbares Feld.', 'feuer-einsatz' ) );
		}
		if ( $input ) {
			// Report_Service writes through wp_insert_post(), which does not merge:
			// fields left out would be emptied. PATCH keeps them, and keeps status,
			// author and date as they are (the editor form always sends everything).
			foreach ( array( 'title' => 'post_title', 'content' => 'post_content', 'excerpt' => 'post_excerpt' ) as $field => $column ) {
				if ( ! array_key_exists( $field, $input ) ) {
					$input[ $field ] = (string) $post->{$column};
				}
			}
			$keep = static function ( array $data, array $postarr ) use ( $post ): array {
				if ( (int) ( $postarr['ID'] ?? 0 ) === (int) $post->ID ) {
					foreach ( array( 'post_status', 'post_author', 'post_date', 'post_date_gmt' ) as $column ) {
						$data[ $column ] = $post->{$column};
					}
				}
				return $data;
			};
			add_filter( 'wp_insert_post_data', $keep, 99, 2 );
			$id = ( new Report_Service() )->save( $input, (int) $post->ID );
			remove_filter( 'wp_insert_post_data', $keep, 99 );
			if ( is_wp_error( $id ) ) {
				return 'feuer_einsatz_status_not_editable' === $id->get_error_code() ? self::not_editable( $post ) : $id;
			}
		} elseif ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return new \WP_Error( 'feuer_einsatz_forbidden', __( 'Sie dürfen diesen Einsatz nicht bearbeiten.', 'feuer-einsatz' ), array( 'status' => 403 ) );
		}
		$after = self::after_save( (int) $post->ID, $toggles );
		if ( is_wp_error( $after ) ) {
			return $after;
		}
		clean_post_cache( $post->ID );
		return new \WP_REST_Response( self::representation( get_post( $post->ID ) ), 200 );
	}

	/** DELETE /einsaetze/{id}: drafts go to the trash, as in the list view. */
	public static function trash( \WP_REST_Request $request ) {
		$post = self::find( (int) $request['id'] );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		if ( 'draft' !== $post->post_status ) {
			return new \WP_Error( 'feuer_einsatz_api_trash_status_invalid', __( 'Nur Entwürfe können gelöscht (in den Papierkorb verschoben) werden. Einsätze zur Prüfung zuerst mit Status draft zurückgeben.', 'feuer-einsatz' ), array( 'status' => 409 ) );
		}
		if ( ! current_user_can( 'delete_post', $post->ID ) ) {
			return new \WP_Error( 'feuer_einsatz_api_trash_forbidden', __( 'Sie dürfen diesen Entwurf nicht löschen.', 'feuer-einsatz' ), array( 'status' => 403 ) );
		}
		if ( ! wp_trash_post( $post->ID ) ) {
			return new \WP_Error( 'feuer_einsatz_trash_failed', __( 'Der Entwurf konnte nicht in den Papierkorb verschoben werden.', 'feuer-einsatz' ), array( 'status' => 500 ) );
		}
		return new \WP_REST_Response( self::representation( get_post( $post->ID ) ), 200 );
	}

	/** POST /einsaetze/{id}/status {status, public_content_reviewed} */
	public static function change_status( \WP_REST_Request $request ) {
		$post = self::find( (int) $request['id'] );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$body   = Api_Rest::body( $request );
		$target = isset( $body['status'] ) && is_scalar( $body['status'] ) ? sanitize_key( (string) $body['status'] ) : '';
		$result = self::set_status( (int) $post->ID, $target, ! empty( $body['public_content_reviewed'] ) && true === filter_var( $body['public_content_reviewed'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		clean_post_cache( $post->ID );
		return new \WP_REST_Response( self::representation( get_post( $post->ID ) ), 200 );
	}

	/** GET /einsaetze/{id}/teilnehmer */
	public static function list_participants( \WP_REST_Request $request ) {
		$post = self::find( (int) $request['id'] );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		return new \WP_REST_Response( array( 'items' => self::participants( (int) $post->ID ) ), 200 );
	}

	/** POST /einsaetze/{id}/teilnehmer {person_id, function} */
	public static function add_participant( \WP_REST_Request $request ) {
		$post = self::find( (int) $request['id'] );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$result = self::assign( (int) $post->ID, Api_Rest::body( $request ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return new \WP_REST_Response( array( 'assignment_id' => (int) $result, 'items' => self::participants( (int) $post->ID ) ), 201 );
	}

	/** DELETE /einsaetze/{id}/teilnehmer/{assignment_id} */
	public static function remove_participant( \WP_REST_Request $request ) {
		$post = self::find( (int) $request['id'] );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$result = ( new Assignment_Service() )->remove_from_draft( (int) $post->ID, absint( $request['assignment_id'] ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( ! $result ) {
			return new \WP_Error( 'feuer_einsatz_assignment_not_found', __( 'Diese Zuordnung gibt es bei diesem Einsatz nicht.', 'feuer-einsatz' ), array( 'status' => 404 ) );
		}
		return new \WP_REST_Response( array( 'items' => self::participants( (int) $post->ID ) ), 200 );
	}

	/**
	 * The full private representation (exact place, participants). Only for API scopes.
	 *
	 * @return array<string, mixed>
	 */
	public static function representation( \WP_Post $post ): array {
		global $wpdb;
		$id     = (int) $post->ID;
		$tables = Schema::table_names();
		$ident  = $wpdb->get_row( $wpdb->prepare( "SELECT r.uuid, r.origin, r.origin_id, n.number FROM {$tables['reports']} r LEFT JOIN {$tables['report_numbers']} n ON n.post_id = r.post_id WHERE r.post_id = %d", $id ), ARRAY_A );
		$stored = get_post_meta( $id, '_feuer_einsatz_private_place', true );
		$place  = Place_Service::normalize( is_array( $stored ) ? $stored : array() );
		if ( is_wp_error( $place ) ) {
			$place = is_array( $stored ) ? array_map( 'strval', $stored ) : array();
		}
		$categories = array();
		$terms      = get_the_terms( $id, Category_Taxonomy::NAME );
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			$categories[] = array( 'id' => (int) $term->term_id, 'name' => (string) $term->name, 'slug' => (string) $term->slug );
		}
		$orgs   = get_post_meta( $id, '_feuer_einsatz_organization_ids', true );
		$origin = is_array( $ident ) ? (string) $ident['origin'] : '';
		$toggle = static function ( string $key ) use ( $id ): string {
			$value = (string) get_post_meta( $id, '_feuer_einsatz_public_' . $key, true );
			return in_array( $value, array( 'show', 'hide' ), true ) ? $value : 'default';
		};
		$length = get_post_meta( $id, '_feuer_einsatz_map_length_meters', true );
		$radius = get_post_meta( $id, '_feuer_einsatz_map_radius_meters', true );
		return array(
			'id'           => $id,
			'uuid'         => is_array( $ident ) ? (string) $ident['uuid'] : null,
			'number'       => is_array( $ident ) && null !== $ident['number'] ? (string) $ident['number'] : null,
			'status'       => (string) $post->post_status,
			'title'        => (string) $post->post_title,
			'content'      => (string) $post->post_content,
			'excerpt'      => (string) $post->post_excerpt,
			'author_id'    => (int) $post->post_author,
			'created_gmt'  => Api_Rest::iso( str_starts_with( (string) $post->post_date_gmt, '0000' ) ? get_gmt_from_date( $post->post_date ) : $post->post_date_gmt ),
			'modified_gmt' => Api_Rest::iso( $post->post_modified_gmt ),
			'place'        => $place,
			'public'       => array(
				'place_mode'        => (string) get_post_meta( $id, '_feuer_einsatz_public_place_mode', true ),
				'map_length_meters' => '' === $length ? null : (int) $length,
				'map_radius_meters' => '' === $radius ? null : (int) $radius,
				'map'               => $toggle( 'map' ),
				'photos'            => $toggle( 'photos' ),
				'url'               => 'publish' === $post->post_status ? get_permalink( $post ) : null,
			),
			'categories'       => $categories,
			'organization_ids' => is_array( $orgs ) ? array_values( array_map( 'intval', $orgs ) ) : array(),
			'participants'     => self::participants( $id ),
			'external'         => '' !== $origin && 'local' !== $origin ? array( 'source' => $origin, 'id' => (string) $ident['origin_id'] ) : null,
		);
	}

	/** @return array<int, array<string, mixed>> */
	private static function participants( int $report_id ): array {
		global $wpdb;
		$tables = Schema::table_names();
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT a.id, a.person_id, a.function_label, a.person_name_snapshot, p.profile_status, p.first_name, p.last_name FROM {$tables['assignments']} a LEFT JOIN {$tables['people']} p ON p.id = a.person_id WHERE a.report_id = %d ORDER BY a.id ASC LIMIT 500", $report_id ), ARRAY_A );
		$out    = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$erased = 'erased' === (string) $row['profile_status'];
			$name   = trim( (string) $row['person_name_snapshot'] );
			if ( '' === $name && ! $erased ) {
				$name = trim( (string) $row['first_name'] . ' ' . (string) $row['last_name'] );
			}
			$out[] = array(
				'assignment_id' => (int) $row['id'],
				'person_id'     => (int) $row['person_id'],
				'name'          => $erased ? '' : $name,
				'function'      => (string) $row['function_label'],
				'erased'        => $erased,
			);
		}
		return $out;
	}

	/** @return \WP_Post|\WP_Error */
	private static function find( int $id ) {
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! $post instanceof \WP_Post || Report_Type::NAME !== $post->post_type || 'auto-draft' === $post->post_status ) {
			return new \WP_Error( 'feuer_einsatz_report_not_found', __( 'Dieser Einsatz wurde nicht gefunden.', 'feuer-einsatz' ), array( 'status' => 404 ) );
		}
		return $post;
	}

	/**
	 * Status changes allowed by the editor: draft <-> pending, pending -> publish (reviewed), trash -> draft.
	 *
	 * @return true|\WP_Error
	 */
	private static function set_status( int $id, string $target, bool $reviewed ) {
		$post    = get_post( $id );
		$current = $post ? (string) $post->post_status : '';
		if ( $current === $target ) {
			return true;
		}
		if ( 'publish' === $target ) {
			if ( ! current_user_can( Api_Access::REPORTS_PUBLISH ) ) {
				return new \WP_Error( 'feuer_einsatz_api_publish_forbidden', __( 'Diesem Benutzerkonto fehlt die API-Berechtigung „reports_publish“. Veröffentlichen Sie den Einsatz im Editor oder mit einem Administratorkonto.', 'feuer-einsatz' ), array( 'status' => 403 ) );
			}
			if ( ! $reviewed ) {
				return new \WP_Error( 'feuer_einsatz_public_content_unreviewed', __( 'Veröffentlichen nur mit public_content_reviewed: true – bestätigt, dass der öffentliche Text keine genauen Adressen und keine personenbezogenen Daten enthält.', 'feuer-einsatz' ), array( 'status' => 400 ) );
			}
			return ( new Report_Service() )->publish( $id );
		}
		if ( 'draft' === $target && 'trash' === $current ) {
			if ( ! current_user_can( 'delete_post', $id ) ) {
				return new \WP_Error( 'feuer_einsatz_restore_forbidden', __( 'Sie dürfen diesen Einsatz nicht wiederherstellen.', 'feuer-einsatz' ), array( 'status' => 403 ) );
			}
			$restored = wp_untrash_post( $id );
			if ( ! $restored ) {
				return new \WP_Error( 'feuer_einsatz_restore_failed', __( 'WordPress konnte den Einsatz nicht aus dem Papierkorb holen.', 'feuer-einsatz' ), array( 'status' => 500 ) );
			}
			if ( 'draft' !== get_post_status( $id ) ) {
				wp_update_post( array( 'ID' => $id, 'post_status' => 'draft' ) );
			}
			return true;
		}
		$allowed = ( 'draft' === $current && 'pending' === $target ) || ( 'pending' === $current && 'draft' === $target );
		if ( ! $allowed ) {
			return new \WP_Error( 'feuer_einsatz_api_status_invalid', sprintf( /* translators: 1: current status, 2: target status */ __( 'Der Wechsel von „%1$s“ nach „%2$s“ ist nicht erlaubt. Möglich: draft → pending, pending → draft, pending → publish, trash → draft.', 'feuer-einsatz' ), $current, $target ), array( 'status' => 409 ) );
		}
		if ( ! current_user_can( 'edit_post', $id ) ) {
			return new \WP_Error( 'feuer_einsatz_status_forbidden', __( 'Sie dürfen diesen Einsatz nicht bearbeiten.', 'feuer-einsatz' ), array( 'status' => 403 ) );
		}
		$result = wp_update_post( array( 'ID' => $id, 'post_status' => $target ), true );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return $target === get_post_status( $id ) ? true : new \WP_Error( 'feuer_einsatz_status_save_failed', __( 'WordPress konnte den neuen Status nicht speichern.', 'feuer-einsatz' ), array( 'status' => 500 ) );
	}

	/** @return int|\WP_Error */
	private static function assign( int $report_id, array $participant ) {
		$post = get_post( $report_id );
		if ( ! $post || 'draft' !== $post->post_status ) {
			return new \WP_Error( 'feuer_einsatz_assignment_locked', __( 'Teilnehmer lassen sich nur in Entwürfen zuordnen, wie im Editor. Geben Sie den Einsatz zuerst mit Status draft zurück.', 'feuer-einsatz' ), array( 'status' => 409 ) );
		}
		$person_id = isset( $participant['person_id'] ) && is_scalar( $participant['person_id'] ) ? absint( $participant['person_id'] ) : 0;
		$function  = isset( $participant['function'] ) && is_scalar( $participant['function'] ) ? (string) $participant['function'] : '';
		if ( $person_id < 1 ) {
			return Api_Rest::bad_request( 'person_id_missing_value', __( 'person_id fehlt. IDs liefert GET /mannschaft.', 'feuer-einsatz' ) );
		}
		$result = ( new Assignment_Service() )->assign( $report_id, $person_id, $function );
		if ( is_wp_error( $result ) && 'feuer_einsatz_assignment_save_failed' === $result->get_error_code() ) {
			global $wpdb;
			$table = Schema::table_names()['assignments'];
			if ( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE report_id = %d AND person_id = %d", $report_id, $person_id ) ) ) {
				return new \WP_Error( 'feuer_einsatz_api_participant_conflict', __( 'Diese Person ist dem Einsatz bereits zugeordnet.', 'feuer-einsatz' ), array( 'status' => 409 ) );
			}
		}
		return $result;
	}

	/** @return array{map?: string, photos?: string}|\WP_Error */
	private static function toggles_from( array $body ) {
		$out = array();
		foreach ( array( 'public_map' => 'map', 'public_photos' => 'photos' ) as $field => $key ) {
			if ( ! array_key_exists( $field, $body ) ) {
				continue;
			}
			$value = is_scalar( $body[ $field ] ) ? sanitize_key( (string) $body[ $field ] ) : '';
			if ( ! in_array( $value, array( 'show', 'hide', 'default' ), true ) ) {
				return Api_Rest::bad_request( 'toggle_invalid', sprintf( /* translators: %s: field name */ __( '%s erlaubt show, hide oder default.', 'feuer-einsatz' ), $field ) );
			}
			$out[ $key ] = 'default' === $value ? '' : $value;
		}
		return $out;
	}

	/** Public map/photo switches and the stored static map, as after saving in the editor. */
	private static function after_save( int $id, array $toggles ) {
		foreach ( $toggles as $key => $value ) {
			update_post_meta( $id, '_feuer_einsatz_public_' . $key, $value );
		}
		$map = \FeuerEinsatz\Maps\Static_Map::store( $id );
		return is_wp_error( $map ) ? $map : true;
	}

	/** @return array{source: string, id: string}|null|\WP_Error */
	private static function external_from( array $body ) {
		if ( ! isset( $body['external'] ) ) {
			return null;
		}
		$ext    = $body['external'];
		$source = is_array( $ext ) && isset( $ext['source'] ) && is_scalar( $ext['source'] ) ? strtolower( trim( (string) $ext['source'] ) ) : '';
		$id     = is_array( $ext ) && isset( $ext['id'] ) && is_scalar( $ext['id'] ) ? trim( (string) $ext['id'] ) : '';
		if ( ! preg_match( '/^[a-z0-9][a-z0-9_-]{0,39}$/D', $source ) || in_array( $source, array( 'local', 'archive-stage' ), true ) || '' === $id || strlen( $id ) > 191 || preg_match( '/[\x00-\x1f]/', $id ) ) {
			return Api_Rest::bad_request( 'external_invalid', __( 'external braucht source (a–z, 0–9, - oder _, bis 40 Zeichen, nicht „local“) und id (bis 191 Zeichen), z. B. {"source":"telegram","id":"chat42-msg1001"}.', 'feuer-einsatz' ) );
		}
		return array( 'source' => $source, 'id' => $id );
	}

	/** @return \WP_Post|null|\WP_Error */
	private static function find_by_external( string $source, string $id ) {
		global $wpdb;
		$table   = Schema::table_names()['reports'];
		$post_id = $wpdb->get_var( $wpdb->prepare( "SELECT r.post_id FROM {$table} r INNER JOIN {$wpdb->posts} p ON p.ID = r.post_id WHERE r.origin = %s AND r.origin_id = %s ORDER BY r.post_id ASC LIMIT 1", $source, $id ) );
		if ( '' !== $wpdb->last_error ) {
			return new \WP_Error( 'feuer_einsatz_api_external_read_failed', __( 'Die externe Kennung konnte nicht geprüft werden.', 'feuer-einsatz' ), array( 'status' => 500 ) );
		}
		$post = $post_id ? get_post( (int) $post_id ) : null;
		return $post instanceof \WP_Post ? $post : null;
	}

	private static function not_editable( \WP_Post $post ): \WP_Error {
		return new \WP_Error( 'feuer_einsatz_status_not_editable', __( 'Veröffentlichte Einsätze und Einsätze im Papierkorb lassen sich wie im Editor nicht ändern. Änderbar sind Entwürfe (draft), Einsätze zur Prüfung (pending) und private Einsätze.', 'feuer-einsatz' ), array( 'status' => 409, 'report_status' => (string) $post->post_status ) );
	}

	private static function partial( \WP_Error $error, int $id ): \WP_Error {
		$error->add( 'feuer_einsatz_partial_save', sprintf( /* translators: %d: report ID */ __( 'Der Einsatz %d wurde angelegt, aber nicht alles wurde übernommen.', 'feuer-einsatz' ), $id ), $id );
		return $error;
	}
}
