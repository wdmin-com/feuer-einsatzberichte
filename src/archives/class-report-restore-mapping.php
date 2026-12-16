<?php
/** Read-only resolution of archived report references on the target site. */
namespace FeuerEinsatz\Archives;

use FeuerEinsatz\Infrastructure\Schema;
use FeuerEinsatz\Reports\Category_Identity;
use FeuerEinsatz\Reports\Category_Taxonomy;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Report_Restore_Mapping {
	/**
	 * The author ID is an explicit caller choice, not an automatic match.
	 * This only returns a draft mapping and review items; it writes no data.
	 * @return array<string,mixed>|WP_Error
	 */
	public function resolve( array $record, int $author_id ) {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) ) return self::error( 'forbidden', 'Sie dürfen die Zuordnung archivierter Einsätze nicht prüfen.' );
		$valid = ( new Report_Restore_Validator() )->validate( $record );
		if ( is_wp_error( $valid ) ) return $valid;
		$data = $record['data'];
		if ( $author_id < 0 || ( $data['author_source_id'] > 0 && $author_id < 1 ) || ( 0 === $data['author_source_id'] && 0 !== $author_id ) ) return self::error( 'author_required', 'Der archivierte Autor benötigt eine ausdrückliche Zuordnung zu einem gültigen Benutzer der Zielwebsite. Ohne diese Zuordnung wurde nichts wiederhergestellt.' );
		if ( $author_id > 0 && ! get_userdata( $author_id ) instanceof \WP_User ) return self::error( 'author_missing', 'Der ausgewählte Zielbenutzer für den archivierten Einsatz existiert nicht mehr. Wählen Sie den Autor erneut aus.' );
		$categories = array();
		$taxonomies = array_values( get_taxonomies( array(), 'names' ) );
		foreach ( $data['category_uuids'] as $uuid ) {
			$terms = get_terms( array( 'taxonomy' => $taxonomies, 'hide_empty' => false, 'meta_key' => Category_Identity::META_KEY, 'meta_value' => $uuid, 'number' => 2 ) );
			if ( is_wp_error( $terms ) ) return $terms;
			if ( ! is_array( $terms ) || 1 !== count( $terms ) || ! $terms[0] instanceof \WP_Term || Category_Taxonomy::NAME !== $terms[0]->taxonomy ) return new WP_Error( 'feuer_einsatz_report_mapping_category_ambiguous', sprintf( __( 'Die Einsatzkategorie mit der UUID %s fehlt auf der Zielwebsite oder ist nicht eindeutig. Stellen Sie sie wieder her oder lösen Sie den Konflikt.', 'feuer-einsatz' ), $uuid ) );
			$term_id = (int) $terms[0]->term_id;
			$stored = get_term_meta( $term_id, Category_Identity::META_KEY, false );
			if ( ! is_array( $stored ) || 1 !== count( $stored ) || ! is_string( $stored[0] ) || 0 !== strcasecmp( $uuid, $stored[0] ) ) return new WP_Error( 'feuer_einsatz_report_mapping_category_ambiguous', sprintf( __( 'Die Einsatzkategorie mit der UUID %s besitzt fehlende oder mehrfache Identitätsmetadaten. Prüfen Sie die Zielkategorie.', 'feuer-einsatz' ), $uuid ) );
			$categories[] = $term_id;
		}
		$organizations = array();
		$table = Schema::table_names()['organizations'];
		foreach ( $data['organization_uuids'] as $uuid ) {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, uuid FROM {$table} WHERE uuid = %s LIMIT 1", $uuid ), ARRAY_A );
			if ( '' !== $wpdb->last_error ) return self::error( 'organization_read_failed', 'Die Zielorganisationen konnten nicht vollständig geprüft werden. Prüfen Sie Datenbankverbindung und Serverprotokoll.' );
			if ( ! is_array( $row ) || (int) $row['id'] < 1 || 0 !== strcasecmp( $uuid, (string) $row['uuid'] ) ) return new WP_Error( 'feuer_einsatz_report_mapping_organization_missing', sprintf( __( 'Die beteiligte Organisation mit der UUID %s fehlt auf der Zielwebsite. Stellen Sie sie wieder her oder lösen Sie den Konflikt.', 'feuer-einsatz' ), $uuid ) );
			$organizations[] = (int) $row['id'];
		}
		$safe_keys = array( '_feuer_einsatz_private_place', '_feuer_einsatz_street_geometry_v1', '_feuer_einsatz_public_place_mode', '_feuer_einsatz_map_length_meters', '_feuer_einsatz_map_radius_meters', '_feuer_einsatz_event_date' );
		$review = array();
		if ( null !== $data['report_number'] ) $review['report_number'] = true;
		foreach ( $data['wordpress_meta'] as $item ) {
			$key = $item['meta_key'];
			if ( ! is_string( $key ) || ! in_array( $key, $safe_keys, true ) ) $review[ is_string( $key ) ? $key : '(NULL)' ] = true;
		}
		if ( (int) $data['wordpress_post']['post_parent'] > 0 ) $review['post_parent'] = true;
		if ( (int) $data['wordpress_post']['comment_count'] > 0 ) $review['comments'] = true;
		if ( '' !== $data['wordpress_post']['guid'] ) $review['guid'] = true;
		foreach ( array( 'filter', 'ancestors', 'page_template', 'post_category', 'tags_input' ) as $field ) if ( array_key_exists( $field, $data['wordpress_post'] ) ) $review['wordpress_post.' . $field] = true;
		return array( 'author_id' => $author_id, 'category_ids' => $categories, 'organization_ids' => $organizations, 'review_fields' => array_keys( $review ) );
	}
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_report_mapping_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
