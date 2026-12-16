<?php
/** Checks old incident keyword references against staged archive identities. */
namespace FeuerEinsatz\Archives;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Legacy_Reference_Check {
	/** @return true|WP_Error */
	public function check( string $job, string $hash, string $section, array $records, bool $check_hierarchy = false, bool $check_standard = false, bool $check_media = false, bool $check_people = false, bool $check_organizations = false ) {
		if ( ! in_array( $section, array( 'reports', 'keyword_terms', 'terms', 'attachments', 'participants', 'stats', 'organizations' ), true ) || count( $records ) > 25 ) return self::error( 'page', 'Die Archivportion für die Prüfung der Zuordnungen ist ungültig.' );
		if ( in_array( $section, array( 'attachments', 'stats', 'organizations' ), true ) ) return true;
		if ( 'participants' === $section && ! $check_people ) return self::error( 'people_scope', 'Die Archivaufgabe ist nicht für die Prüfung alter Teilnehmerzuordnungen freigegeben.' );
		$identities = new Archive_Plan_Identities();
		foreach ( $records as $record ) {
			$data = is_array( $record ) ? ( $record['value'] ?? null ) : null;
			if ( ! is_array( $data ) ) return self::error( 'record', 'Eine Archivportion enthält einen ungültigen Datensatz.' );
			$source_id = $data[ in_array( $section, array( 'reports', 'participants' ), true ) ? 'id' : 'term_id' ] ?? null;
			if ( ! self::valid_id( $source_id ) ) return self::error( 'source_id', 'Ein alter Einsatzbericht oder eine Kategorie besitzt eine ungültige Quell-ID.' );
			if ( 'reports' === $section ) {
				$references = $data['stichworte'] ?? null;
				if ( ! is_array( $references ) ) return self::error( 'references', 'Die Kategoriezuordnungen eines alten Einsatzes sind ungültig.' );
				$groups = array( 'keyword_terms' => $references );
				if ( $check_standard ) {
					if ( ! is_array( $data['categories'] ?? null ) ) return self::error( 'references', 'Die WordPress-Kategoriezuordnungen eines alten Einsatzes sind ungültig.' );
					$groups['terms'] = $data['categories'];
				}
				if ( $check_media ) {
					if ( ! is_array( $data['meta'] ?? null ) ) return self::error( 'media_references', 'Die Medienzuordnungen eines alten Einsatzes sind ungültig.' );
					$groups['attachments'] = array();
					foreach ( $data['meta'] as $meta ) {
						if ( ! is_array( $meta ) || ! is_string( $meta['key'] ?? null ) || ! array_key_exists( 'value', $meta ) ) return self::error( 'media_references', 'Ein Metadateneintrag eines alten Einsatzes ist ungültig.' );
						if ( ! in_array( $meta['key'], array( '_thumbnail_id', '_feu_einsatz_generated_map_thumbnail_id', '_feu_einsatz_gallery' ), true ) ) continue;
						$value = $meta['value'];
						if ( '_feu_einsatz_gallery' === $meta['key'] && ! is_array( $value ) ) return self::error( 'media_references', 'Eine Galeriezuordnung eines alten Einsatzes ist keine gültige Liste.' );
						$values = is_array( $value ) ? $value : array( $value );
						foreach ( $values as $id ) if ( null !== $id && '' !== $id && 0 !== $id && '0' !== $id ) $groups['attachments'][] = $id;
					}
				}
				if ( $check_organizations ) {
					if ( ! is_array( $data['meta'] ?? null ) ) return self::error( 'organization_references', 'Die Organisationszuordnungen eines alten Einsatzes sind ungültig.' );
					$groups['organizations'] = array();
					foreach ( $data['meta'] as $meta ) {
						if ( ! is_array( $meta ) || ! is_string( $meta['key'] ?? null ) || ! array_key_exists( 'value', $meta ) ) return self::error( 'organization_references', 'Ein Metadateneintrag eines alten Einsatzes ist ungültig.' );
						if ( '_feu_einsatz_organisationen' !== $meta['key'] ) continue;
						if ( ! is_array( $meta['value'] ) ) return new WP_Error( 'feuer_einsatz_legacy_reference_organizations_invalid', sprintf( __( 'Die Organisationsliste des alten Einsatzes %s ist ungültig. Der Teilplan wurde gestoppt.', 'feuer-einsatz' ), (string) $source_id ) );
						foreach ( $meta['value'] as $id ) $groups['organizations'][] = $id;
					}
				}
			} elseif ( 'participants' === $section ) {
				$groups = array();
				foreach ( array( 'category_ids' => 'terms', 'gallery_ids' => 'attachments' ) as $field => $target ) {
					$value = $data[$field] ?? null;
					if ( null === $value || '' === $value ) { $groups[$target] = array(); continue; }
					$decoded = is_string( $value ) ? json_decode( $value, true ) : null;
					if ( ! is_array( $decoded ) || ! array_is_list( $decoded ) ) return new WP_Error( 'feuer_einsatz_legacy_reference_people_list', sprintf( __( 'Die Liste %1$s des alten Teilnehmers %2$s ist ungültig. Der Teilplan wurde gestoppt.', 'feuer-einsatz' ), $field, (string) $source_id ) );
					$groups[$target] = $decoded;
				}
				$primary = $data['primary_image_id'] ?? null;
				if ( null !== $primary && '' !== $primary && 0 !== $primary && '0' !== $primary ) $groups['attachments'][] = $primary;
			} else {
				$parent = $data['parent'] ?? null;
				$groups = array( $section => 0 === $parent || '0' === $parent ? array() : array( $parent ) );
				if ( $check_standard && 'keyword_terms' === $section ) {
					$mapped = $data['legacy_category_id'] ?? 0;
					if ( null !== $mapped && 0 !== $mapped && '0' !== $mapped && '' !== $mapped ) $groups['terms'] = array( $mapped );
				}
			}
			foreach ( $groups as $target => $references ) foreach ( $references as $reference ) {
				if ( ! self::valid_id( $reference ) ) return new WP_Error( 'feuer_einsatz_legacy_reference_invalid', sprintf( __( 'Die Zuordnung von Datensatz %1$s in Sektion %2$s zu Sektion %3$s enthält eine ungültige ID. Der Teilplan wurde gestoppt.', 'feuer-einsatz' ), (string) $source_id, $section, $target ) );
				$found = $identities->contains( $job, $hash, 'reports', Legacy_Archive_Plan_Runner::reservation_uuid( (string) $reference, $target ) );
				if ( is_wp_error( $found ) ) return $found;
				if ( ! $found ) return new WP_Error( 'feuer_einsatz_legacy_reference_missing', sprintf( __( 'Datensatz %1$s in Sektion %2$s verweist auf die fehlende ID %3$s in Sektion %4$s. Der Teilplan wurde gestoppt; prüfen Sie das Quellarchiv.', 'feuer-einsatz' ), (string) $source_id, $section, (string) $reference, $target ) );
			}
			if ( in_array( $section, array( 'keyword_terms', 'terms' ), true ) && $check_hierarchy ) {
				$node = Legacy_Archive_Plan_Runner::reservation_uuid( (string) $source_id, $section );
				$visited = array();
				while ( '' !== $node ) {
					if ( isset( $visited[$node] ) ) return new WP_Error( 'feuer_einsatz_legacy_reference_cycle', sprintf( __( 'Die Hierarchie der alten Einsatzkategorie %s enthält einen Zyklus. Der Teilplan wurde gestoppt; korrigieren Sie das Quellarchiv.', 'feuer-einsatz' ), (string) $source_id ) );
					if ( count( $visited ) >= 1000 ) return self::error( 'hierarchy_depth', 'Eine Kategoriehierarchie überschreitet die Prüfgrenze von 1.000 Ebenen. Der Teilplan wurde gestoppt.' );
					$visited[$node] = true;
					$node = $identities->category_parent( $job, $hash, $node );
					if ( is_wp_error( $node ) ) return $node;
				}
			}
		}
		return true;
	}
	private static function valid_id( $id ): bool { return ( is_int( $id ) || is_string( $id ) ) && 1 === preg_match( '/^[1-9][0-9]{0,18}$/D', (string) $id ); }
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_legacy_reference_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
