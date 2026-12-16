<?php
/**
 * Read-only category identity and slug conflict planning for imports.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Archives;

use FeuerEinsatz\Reports\Category_Identity;
use FeuerEinsatz\Reports\Category_Taxonomy;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Term_Match_Planner {
	/** Plans a category record as stored in a format 3 archive. */
	public function plan_record( array $record ) {
		if ( ! is_string( $record['uuid'] ?? null ) || ! is_array( $record['data'] ?? null ) || array_key_exists( 'uuid', $record['data'] ) ) {
			return new WP_Error( 'feuer_einsatz_archive_term_record_invalid', __( 'Der Archivdatensatz der Kategorie enthält keine eindeutige UUID und Datenstruktur. Der Importplan wurde gestoppt.', 'feuer-einsatz' ) );
		}
		return $this->plan_one( array_merge( $record['data'], array( 'uuid' => $record['uuid'] ) ) );
	}

	/**
	 * Plans one archive category without modifying any WordPress term.
	 * A caller may invoke this in bounded batches while reading an archive.
	 *
	 * @param array<string, mixed> $source Imported category identity and fields.
	 * @return array<string, mixed>|WP_Error
	 */
	public function plan_one( array $source ) {
		$uuid = $source['uuid'] ?? null;
		$taxonomy = $source['taxonomy'] ?? null;
		$slug = $source['slug'] ?? null;
		$name = $source['name'] ?? null;
		$description = $source['description'] ?? '';
		$parent_uuid = $source['parent_uuid'] ?? '';
		if ( ! is_string( $uuid ) || 1 !== preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/iD', $uuid ) || Category_Taxonomy::NAME !== $taxonomy || ! is_string( $slug ) || '' === $slug || $slug !== sanitize_title( $slug ) || ! is_string( $name ) || '' === trim( $name ) || ! is_string( $description ) || ! is_string( $parent_uuid ) || ( '' !== $parent_uuid && 1 !== preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/iD', $parent_uuid ) ) ) {
			return new WP_Error( 'feuer_einsatz_archive_term_invalid', __( 'Eine Archivkategorie hat keine gültige UUID, Taxonomie, Bezeichnung, Slug oder Eltern-UUID. Der Importplan wurde gestoppt; prüfen Sie das Archivformat.', 'feuer-einsatz' ) );
		}
		if ( '' !== $parent_uuid && 0 === strcasecmp( $uuid, $parent_uuid ) ) {
			return new WP_Error( 'feuer_einsatz_archive_term_self_parent', __( 'Eine Archivkategorie verweist auf sich selbst als übergeordnete Kategorie. Der Importplan wurde gestoppt; korrigieren Sie die Kategoriehierarchie im Quellarchiv.', 'feuer-einsatz' ) );
		}
		$taxonomies = array_values( get_taxonomies( array(), 'names' ) );
		$matches = get_terms( array( 'taxonomy' => $taxonomies, 'hide_empty' => false, 'meta_key' => Category_Identity::META_KEY, 'meta_value' => $uuid, 'number' => 2 ) );
		if ( is_wp_error( $matches ) ) {
			return $matches;
		}
		if ( ! is_array( $matches ) ) {
			return new WP_Error( 'feuer_einsatz_archive_term_read_failed', __( 'Bestehende Kategorien konnten beim Vergleich der dauerhaften IDs nicht gelesen werden. Prüfen Sie die WordPress-Datenbank und das Serverprotokoll.', 'feuer-einsatz' ) );
		}
		if ( count( $matches ) > 1 ) {
			return array( 'action' => 'conflict_duplicate_uuid', 'uuid' => $uuid, 'taxonomy' => $taxonomy, 'slug' => $slug, 'local_ids' => array_map( static fn( $term ): int => (int) $term->term_id, $matches ) );
		}
		if ( $matches ) {
			$term = reset( $matches );
			if ( ! $term instanceof \WP_Term ) {
				return new WP_Error( 'feuer_einsatz_archive_term_shape_invalid', __( 'Eine bestehende Kategorie konnte nicht sicher gelesen werden. Der Importplan wurde gestoppt.', 'feuer-einsatz' ) );
			}
			if ( $term->taxonomy !== $taxonomy ) {
				return array( 'action' => 'conflict_taxonomy', 'uuid' => $uuid, 'taxonomy' => $taxonomy, 'slug' => $slug, 'local_id' => (int) $term->term_id );
			}
			$local_parent_uuid = '';
			if ( (int) $term->parent > 0 ) {
				$local_parent_uuid = get_term_meta( (int) $term->parent, Category_Identity::META_KEY, true );
				if ( ! is_string( $local_parent_uuid ) ) {
					$local_parent_uuid = '';
				}
			}
			$same = $term->slug === $slug && $term->name === $name && $term->description === $description && 0 === strcasecmp( $local_parent_uuid, $parent_uuid );
			return array( 'action' => $same ? 'skip_identical' : 'conflict_local_change', 'uuid' => $uuid, 'taxonomy' => $taxonomy, 'slug' => $slug, 'local_id' => (int) $term->term_id, 'local_name' => (string) $term->name, 'local_slug' => (string) $term->slug, 'local_description' => (string) $term->description, 'local_parent_id' => (int) $term->parent, 'local_parent_uuid' => $local_parent_uuid );
		}
		$collisions = get_terms( array( 'taxonomy' => $taxonomy, 'hide_empty' => false, 'slug' => $slug, 'number' => 2 ) );
		if ( is_wp_error( $collisions ) ) {
			return $collisions;
		}
		if ( ! is_array( $collisions ) ) {
			return new WP_Error( 'feuer_einsatz_archive_term_slug_read_failed', __( 'Bestehende Kategorie-Slugs konnten nicht verglichen werden. Prüfen Sie die WordPress-Datenbank und das Serverprotokoll.', 'feuer-einsatz' ) );
		}
		if ( $collisions ) {
			$candidates = array();
			foreach ( $collisions as $term ) {
				if ( ! $term instanceof \WP_Term || $term->taxonomy !== $taxonomy ) {
					return new WP_Error( 'feuer_einsatz_archive_term_shape_invalid', __( 'Eine bestehende Kategorie konnte nicht sicher gelesen werden. Der Importplan wurde gestoppt.', 'feuer-einsatz' ) );
				}
				$candidates[] = array( 'id' => (int) $term->term_id, 'name' => (string) $term->name, 'slug' => (string) $term->slug, 'description' => (string) $term->description, 'parent_id' => (int) $term->parent );
			}
			return array( 'action' => 'conflict_slug', 'uuid' => $uuid, 'taxonomy' => $taxonomy, 'slug' => $slug, 'local_ids' => array_column( $candidates, 'id' ), 'local_candidates' => $candidates );
		}
		return array( 'action' => 'create', 'uuid' => $uuid, 'taxonomy' => $taxonomy, 'slug' => $slug, 'parent_uuid' => $parent_uuid );
	}
}
