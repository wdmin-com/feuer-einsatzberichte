<?php
/** Applies UUID-mapped categories to an already staged archive report. */
namespace FeuerEinsatz\Archives;

use FeuerEinsatz\Infrastructure\Schema;
use FeuerEinsatz\Reports\Category_Taxonomy;
use FeuerEinsatz\Reports\Report_Type;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Report_Categories_Restore {
	/** Caller must verify the archive and review the mapping. @return array{action:string,count:int}|WP_Error */
	public function restore( array $record, int $target_id, int $author_id ) {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) ) return self::error( 'forbidden', 'Sie dürfen archivierte Einsatzkategorien nicht wiederherstellen.' );
		$mapping = ( new Report_Restore_Mapping() )->resolve( $record, $author_id );
		if ( is_wp_error( $mapping ) ) return $mapping;
		if ( $target_id < 1 ) return self::error( 'target_invalid', 'Der Zielbericht für die Kategorien ist ungültig. Es wurden keine Kategorien zugeordnet.' );
		$lock = 'fe_cats_' . substr( hash( 'sha256', $wpdb->prefix . ':' . $target_id ), 0, 40 );
		$held = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) );
		if ( '' !== $wpdb->last_error || '1' !== (string) $held ) return self::error( 'busy', 'Die Kategorien dieses Einsatzes werden bereits bearbeitet oder die Datenbanksperre ist nicht verfügbar.' );
		try {
			$table = Schema::table_names()['reports'];
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT r.post_id, r.origin, p.post_type, p.post_status, p.post_author FROM {$table} r INNER JOIN {$wpdb->posts} p ON p.ID = r.post_id WHERE r.post_id = %d AND r.uuid = %s", $target_id, $record['uuid'] ), ARRAY_A );
			if ( '' !== $wpdb->last_error ) return self::error( 'target_read', 'Der vorbereitete Zielbericht konnte nicht geprüft werden. Prüfen Sie Datenbankverbindung und Serverprotokoll.' );
			if ( ! is_array( $row ) || 'archive-stage' !== $row['origin'] || Report_Type::NAME !== $row['post_type'] || 'draft' !== $row['post_status'] || (int) $row['post_author'] !== $author_id ) return self::error( 'target_mismatch', 'Die Ziel-ID gehört nicht zum passenden vorbereiteten Archiv-Entwurf mit dem gewählten Autor. Es wurden keine Kategorien zugeordnet.' );
			$expected = array_map( 'intval', $mapping['category_ids'] ); sort( $expected, SORT_NUMERIC );
			$existing = $this->ids( $target_id ); if ( is_wp_error( $existing ) ) return $existing;
			if ( $existing === $expected ) return array( 'action' => 'unchanged', 'count' => count( $expected ) );
			if ( $existing ) return self::error( 'conflict', 'Der vorbereitete Einsatz hat bereits abweichende Kategorien. Es wurden keine vorhandenen Zuordnungen entfernt oder überschrieben.' );
			$assigned = wp_set_object_terms( $target_id, $expected, Category_Taxonomy::NAME, true );
			if ( is_wp_error( $assigned ) ) { $assigned->add( 'feuer_einsatz_report_categories_partial', __( 'Die Kategoriezuordnung wurde nicht bestätigt und kann teilweise geschrieben worden sein. Prüfen Sie den Entwurf vor einem erneuten Versuch.', 'feuer-einsatz' ) ); return $assigned; }
			$confirmed = $this->ids( $target_id );
			if ( is_wp_error( $confirmed ) ) { $confirmed->add( 'feuer_einsatz_report_categories_partial', __( 'Die Kategoriezuordnung kann bereits geschrieben worden sein. Prüfen Sie den Entwurf vor einem erneuten Versuch.', 'feuer-einsatz' ) ); return $confirmed; }
			$remapped = ( new Report_Restore_Mapping() )->resolve( $record, $author_id );
			if ( is_wp_error( $remapped ) ) { $remapped->add( 'feuer_einsatz_report_categories_partial', __( 'Die Kategoriezuordnung kann bereits geschrieben worden sein. Prüfen Sie den Entwurf vor einem erneuten Versuch.', 'feuer-einsatz' ) ); return $remapped; }
			$now = array_map( 'intval', $remapped['category_ids'] ); sort( $now, SORT_NUMERIC );
			if ( $confirmed !== $expected || $now !== $expected ) return self::error( 'verification_failed', 'Die gespeicherten Kategorien oder ihre UUID-Zuordnungen stimmen nicht vollständig mit dem Archiv überein. Änderungen können bereits gespeichert sein; prüfen Sie den Entwurf vor einem erneuten Versuch.' );
			return array( 'action' => 'created', 'count' => count( $expected ) );
		} finally { $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); }
	}
	private function ids( int $target_id ) {
		$ids = wp_get_object_terms( $target_id, Category_Taxonomy::NAME, array( 'fields' => 'ids' ) );
		if ( is_wp_error( $ids ) ) return $ids;
		if ( ! is_array( $ids ) ) return self::error( 'read_failed', 'Die vorhandenen Einsatzkategorien konnten nicht vollständig gelesen werden.' );
		$ids = array_map( 'intval', $ids ); sort( $ids, SORT_NUMERIC ); return $ids;
	}
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_report_categories_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
