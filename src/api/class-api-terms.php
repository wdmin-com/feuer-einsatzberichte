<?php
/**
 * /kategorien and /organisationen.
 *
 * Category slugs are never changed through the API: the old keyword pages
 * /einsaetze/{slug}/ of the public site depend on them.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Api;

use FeuerEinsatz\Organizations\Organization_Service;
use FeuerEinsatz\Reports\Category_Identity;
use FeuerEinsatz\Reports\Category_Taxonomy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Api_Terms {
	/** GET /kategorien */
	public static function list_categories() {
		$terms = get_terms( array( 'taxonomy' => Category_Taxonomy::NAME, 'hide_empty' => false, 'orderby' => 'name', 'order' => 'ASC' ) );
		if ( is_wp_error( $terms ) ) {
			return $terms;
		}
		return new \WP_REST_Response( array( 'items' => array_map( array( self::class, 'category' ), $terms ) ), 200 );
	}

	/** POST /kategorien {name, parent} */
	public static function create_category( \WP_REST_Request $request ) {
		$body = Api_Rest::body( $request );
		$name = isset( $body['name'] ) && is_scalar( $body['name'] ) ? trim( sanitize_text_field( (string) $body['name'] ) ) : '';
		if ( '' === $name || mb_strlen( $name ) > 191 ) {
			return Api_Rest::bad_request( 'category_name_required', __( 'name fehlt oder ist länger als 191 Zeichen.', 'feuer-einsatz' ) );
		}
		$parent = self::parent( $body, 0 );
		if ( is_wp_error( $parent ) ) {
			return $parent;
		}
		$existing = term_exists( $name, Category_Taxonomy::NAME, $parent );
		if ( $existing ) {
			$term = get_term( (int) ( is_array( $existing ) ? $existing['term_id'] : $existing ), Category_Taxonomy::NAME );
			return new \WP_Error( 'feuer_einsatz_api_category_conflict', __( 'Diese Kategorie gibt es bereits.', 'feuer-einsatz' ), array( 'status' => 409, 'category' => $term instanceof \WP_Term ? self::category( $term ) : null ) );
		}
		$created = wp_insert_term( $name, Category_Taxonomy::NAME, array( 'parent' => $parent ) );
		if ( is_wp_error( $created ) ) {
			return $created;
		}
		$uuid = ( new Category_Identity() )->ensure( (int) $created['term_id'] );
		if ( is_wp_error( $uuid ) ) {
			return $uuid;
		}
		return new \WP_REST_Response( self::category( get_term( (int) $created['term_id'], Category_Taxonomy::NAME ) ), 201 );
	}

	/** PATCH /kategorien/{id} {name, parent}; the slug stays. */
	public static function update_category( \WP_REST_Request $request ) {
		$term = get_term( (int) $request['id'], Category_Taxonomy::NAME );
		if ( ! $term instanceof \WP_Term ) {
			return new \WP_Error( 'feuer_einsatz_category_not_found', __( 'Diese Kategorie wurde nicht gefunden.', 'feuer-einsatz' ), array( 'status' => 404 ) );
		}
		$body = Api_Rest::body( $request );
		if ( array_key_exists( 'slug', $body ) && (string) $body['slug'] !== $term->slug ) {
			return Api_Rest::bad_request( 'category_slug_fixed', __( 'Der slug einer Kategorie bleibt fest, weil öffentliche Adressen /einsaetze/{slug}/ davon abhängen.', 'feuer-einsatz' ) );
		}
		$args = array( 'slug' => $term->slug );
		if ( array_key_exists( 'name', $body ) ) {
			$name = is_scalar( $body['name'] ) ? trim( sanitize_text_field( (string) $body['name'] ) ) : '';
			if ( '' === $name || mb_strlen( $name ) > 191 ) {
				return Api_Rest::bad_request( 'category_name_required', __( 'name darf nicht leer und höchstens 191 Zeichen lang sein.', 'feuer-einsatz' ) );
			}
			$args['name'] = $name;
		}
		if ( array_key_exists( 'parent', $body ) ) {
			$parent = self::parent( $body, (int) $term->term_id );
			if ( is_wp_error( $parent ) ) {
				return $parent;
			}
			$args['parent'] = $parent;
		}
		$updated = wp_update_term( (int) $term->term_id, Category_Taxonomy::NAME, $args );
		if ( is_wp_error( $updated ) ) {
			return $updated;
		}
		( new Category_Identity() )->ensure( (int) $term->term_id );
		return new \WP_REST_Response( self::category( get_term( (int) $term->term_id, Category_Taxonomy::NAME ) ), 200 );
	}

	/** GET /organisationen */
	public static function list_organizations() {
		$service = new Organization_Service();
		$rows    = $service->list_all();
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}
		$items = array();
		foreach ( $rows as $row ) {
			$items[] = array(
				'id'       => (int) $row['id'],
				'uuid'     => (string) $row['uuid'],
				'name'     => (string) $row['name'],
				'color'    => (string) $row['color'],
				'archived' => 1 === (int) $row['is_archived'],
			);
		}
		return new \WP_REST_Response( array( 'enabled' => $service->is_enabled(), 'items' => $items ), 200 );
	}

	/** @return array<string, mixed> */
	public static function category( $term ): array {
		if ( ! $term instanceof \WP_Term ) {
			return array();
		}
		$uuid = get_term_meta( (int) $term->term_id, Category_Identity::META_KEY, true );
		return array(
			'id'      => (int) $term->term_id,
			'uuid'    => is_string( $uuid ) && '' !== $uuid ? $uuid : null,
			'name'    => (string) $term->name,
			'slug'    => (string) $term->slug,
			'parent'  => (int) $term->parent,
			'reports' => (int) $term->count,
		);
	}

	/** @return int|\WP_Error */
	private static function parent( array $body, int $self_id ) {
		if ( ! isset( $body['parent'] ) || '' === $body['parent'] || 0 === (int) $body['parent'] ) {
			return 0;
		}
		$parent = is_scalar( $body['parent'] ) ? absint( $body['parent'] ) : 0;
		$term   = $parent > 0 ? get_term( $parent, Category_Taxonomy::NAME ) : null;
		if ( ! $term instanceof \WP_Term || $parent === $self_id || ( $self_id > 0 && in_array( $self_id, get_ancestors( $parent, Category_Taxonomy::NAME, 'taxonomy' ), true ) ) ) {
			return Api_Rest::bad_request( 'category_parent_invalid', __( 'parent muss eine andere vorhandene Kategorie sein (keine Unterkategorie von sich selbst).', 'feuer-einsatz' ) );
		}
		return $parent;
	}
}
