<?php
/** Internal, conflict-aware creation of an archived category. */
namespace FeuerEinsatz\Archives;

use FeuerEinsatz\Reports\Category_Identity;
use FeuerEinsatz\Reports\Category_Taxonomy;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Category_Restore_Service {
	/**
	 * Creates one category or returns an identical existing one.
	 * The caller must supply a verified archive record and must not have an
	 * existing transaction on the WordPress connection. This internal method
	 * is not a complete restore workflow; a backup, conflict resolution and
	 * protection against external concurrent writers are still required.
	 *
	 * @return array{id:int,action:string}|WP_Error
	 */
	public function create( array $record ) {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) ) return self::error( 'forbidden', 'Sie dürfen archivierte Einsatzkategorien nicht wiederherstellen.' );
		$planner = new Term_Match_Planner();
		$initial = $planner->plan_record( $record );
		if ( is_wp_error( $initial ) ) return $initial;
		if ( 'skip_identical' === $initial['action'] ) return array( 'id' => (int) $initial['local_id'], 'action' => 'unchanged' );
		if ( 'create' !== $initial['action'] ) return self::conflict( $initial );
		$tables = array( $wpdb->terms, $wpdb->term_taxonomy, $wpdb->termmeta );
		$sql = $wpdb->prepare( 'SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (%s,%s,%s)', ...$tables );
		$engines = $wpdb->get_results( $sql, ARRAY_A );
		if ( '' !== $wpdb->last_error || ! is_array( $engines ) || 3 !== count( $engines ) ) return self::error( 'engine_read_failed', 'Die Speicherverfahren der WordPress-Kategorietabellen konnten nicht vollständig geprüft werden. Es wurde keine Kategorie geschrieben.' );
		foreach ( $engines as $engine ) if ( ! isset( $engine['ENGINE'] ) || 0 !== strcasecmp( (string) $engine['ENGINE'], 'InnoDB' ) ) return self::error( 'engine_unsupported', 'Die Wiederherstellung benötigt transaktionale InnoDB-Tabellen für WordPress-Kategorien und Metadaten. Es wurde keine Kategorie geschrieben.' );
		$lock_name = 'feuer_cat_' . substr( hash( 'sha256', $wpdb->prefix ), 0, 40 );
		$locked = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock_name ) );
		if ( '' !== $wpdb->last_error || '1' !== (string) $locked ) return self::error( 'busy', 'Die Kategorie-Wiederherstellung ist bereits belegt oder die Datenbanksperre ist nicht verfügbar. Versuchen Sie es nach Prüfung der Aufgaben erneut.' );
		try {
			if ( false === $wpdb->query( 'START TRANSACTION' ) ) return self::error( 'transaction_failed', 'Die Datenbanktransaktion für die Kategorie konnte nicht gestartet werden. Es wurde keine Kategorie geschrieben.' );
			$term_id = 0;
			try {
				$decision = $planner->plan_record( $record );
				if ( is_wp_error( $decision ) ) return $this->rollback( $decision, $term_id );
				if ( 'skip_identical' === $decision['action'] ) {
					if ( false === $wpdb->query( 'ROLLBACK' ) ) return self::error( 'rollback_failed', 'Die lesende Kategorie-Transaktion konnte nicht beendet werden. Prüfen Sie die Datenbankverbindung.' );
					return array( 'id' => (int) $decision['local_id'], 'action' => 'unchanged' );
				}
				if ( 'create' !== $decision['action'] ) return $this->rollback( self::conflict( $decision ), $term_id );
				$data = $record['data'];
				$parent = 0;
				if ( '' !== ( $data['parent_uuid'] ?? '' ) ) {
					$parents = get_terms( array( 'taxonomy' => Category_Taxonomy::NAME, 'hide_empty' => false, 'meta_key' => Category_Identity::META_KEY, 'meta_value' => $data['parent_uuid'], 'number' => 2 ) );
					if ( is_wp_error( $parents ) ) return $this->rollback( $parents, $term_id );
					if ( ! is_array( $parents ) || 1 !== count( $parents ) || ! $parents[0] instanceof \WP_Term ) return $this->rollback( self::error( 'parent_missing', 'Die übergeordnete Kategorie ist nicht eindeutig vorhanden. Stellen Sie sie zuerst wieder her oder lösen Sie den Konflikt.' ), $term_id );
					$parent = (int) $parents[0]->term_id;
				}
				$created = wp_insert_term( $data['name'], Category_Taxonomy::NAME, array( 'slug' => $data['slug'], 'description' => $data['description'] ?? '', 'parent' => $parent ) );
				if ( is_wp_error( $created ) ) return $this->rollback( $created, $term_id );
				$term_id = (int) ( $created['term_id'] ?? 0 );
				if ( $term_id < 1 ) return $this->rollback( self::error( 'create_failed', 'WordPress hat keine gültige ID für die neue Kategorie zurückgegeben.' ), $term_id );
				$meta = add_term_meta( $term_id, Category_Identity::META_KEY, strtolower( $record['uuid'] ), true );
				if ( is_wp_error( $meta ) ) return $this->rollback( $meta, $term_id );
				if ( ! $meta ) return $this->rollback( self::error( 'identity_write_failed', 'Die dauerhafte ID der neuen Kategorie konnte nicht gespeichert werden.' ), $term_id );
				$confirmed = $planner->plan_record( $record );
				if ( is_wp_error( $confirmed ) ) return $this->rollback( $confirmed, $term_id );
				if ( 'skip_identical' !== $confirmed['action'] || (int) $confirmed['local_id'] !== $term_id ) return $this->rollback( self::error( 'verification_failed', 'Die gespeicherte Kategorie stimmt nicht vollständig mit dem Archiv überein. Die Wiederherstellung wurde abgebrochen.' ), $term_id );
				if ( false === $wpdb->query( 'COMMIT' ) ) return $this->rollback( self::error( 'commit_failed', 'Der Datenbankabschluss der Kategorie konnte nicht bestätigt werden. Prüfen Sie die Kategorie und das Serverprotokoll, bevor Sie erneut starten.' ), $term_id );
				return array( 'id' => $term_id, 'action' => 'created' );
			} catch ( \Throwable $exception ) {
				return $this->rollback( new WP_Error( 'feuer_einsatz_category_restore_exception', sprintf( __( 'Die Kategorie-Wiederherstellung wurde durch einen Fehler unterbrochen: %s. Prüfen Sie den Datenbankzustand und das Serverprotokoll.', 'feuer-einsatz' ), $exception->getMessage() ) ), $term_id );
			}
		} finally { $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) ); }
	}

	private function rollback( WP_Error $error, int $term_id ): WP_Error {
		global $wpdb;
		if ( false === $wpdb->query( 'ROLLBACK' ) ) $error->add( 'feuer_einsatz_category_restore_rollback_failed', __( 'Die Datenbank konnte die Kategorieänderung nicht sicher zurückrollen. Prüfen Sie den Datenbankzustand und das Serverprotokoll, bevor Sie fortfahren.', 'feuer-einsatz' ) );
		if ( $term_id > 0 ) { clean_term_cache( $term_id, Category_Taxonomy::NAME ); wp_cache_delete( $term_id, 'term_meta' ); }
		return $error;
	}

	private static function conflict( array $decision ): WP_Error { return new WP_Error( 'feuer_einsatz_category_restore_conflict', sprintf( __( 'Die Kategorie %1$s kann wegen des Konflikts %2$s nicht automatisch erstellt werden. Keine vorhandene Kategorie wurde überschrieben.', 'feuer-einsatz' ), $decision['uuid'] ?? '', $decision['action'] ?? 'unknown' ) ); }
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_category_restore_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
