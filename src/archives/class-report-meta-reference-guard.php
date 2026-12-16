<?php
/** Stops restoration of unremapped WordPress attachment references. */
namespace FeuerEinsatz\Archives;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Report_Meta_Reference_Guard {
	/** Caller must provide a validated report record. @return true|WP_Error */
	public function check( array $record ) {
		$blocked = array();
		foreach ( $record['data']['wordpress_meta'] as $row ) {
			$key = $row['meta_key']; $value = $row['meta_value'];
			if ( in_array( $key, array( '_thumbnail_id', '_feu_einsatz_generated_map_thumbnail_id' ), true ) ) {
				if ( null !== $value && '' !== $value && '0' !== $value ) $blocked[$key] = true;
			} elseif ( '_feu_einsatz_gallery' === $key ) {
				$empty = null === $value || '' === $value || 'a:0:{}' === $value;
				if ( ! $empty ) $blocked[$key] = true;
			}
		}
		if ( $blocked ) return new WP_Error( 'feuer_einsatz_report_meta_media_mapping_required', sprintf( __( 'Die archivierten Metadaten enthalten Medienzuordnungen (%s), deren ursprüngliche WordPress-IDs auf der Zielwebsite andere Dateien bezeichnen können. Eine geprüfte Zuordnung der Anhänge ist erforderlich; die Metadaten wurden nicht übernommen.', 'feuer-einsatz' ), implode( ', ', array_keys( $blocked ) ) ) );
		return true;
	}
}
