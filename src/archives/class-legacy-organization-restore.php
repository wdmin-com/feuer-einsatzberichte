<?php
/** Internal, conflict-aware restoration of one legacy organization. */
namespace FeuerEinsatz\Archives;

use FeuerEinsatz\Infrastructure\Schema;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Legacy_Organization_Restore {
	/**
	 * The caller must supply a verified archive record and a persistent,
	 * explicitly reviewed source namespace. This operation is not a complete
	 * restore workflow and requires an independently verified backup first.
	 * The WordPress database connection must not already own a transaction.
	 * The old format has no updated_at; it is initialized to created_at.
	 * @return array{id:int,action:string,uuid:string}|WP_Error
	 */
	public function create( array $record, string $source_namespace ) {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) ) return self::error( 'forbidden', 'Sie dürfen alte beteiligte Organisationen nicht wiederherstellen.' );
		if ( 1 !== preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/iD', $source_namespace ) ) return self::error( 'namespace', 'Die ausdrücklich zugeordnete dauerhafte ID der Quellwebsite fehlt oder ist ungültig. Es wurde nichts gespeichert.' );
		$data = $record['value'] ?? null;
		$id = is_array( $data ) ? ( $data['id'] ?? null ) : null;
		$fields = array( 'id', 'name', 'color', 'post_link', 'is_archived', 'sort_order', 'created_at' );
		if ( ! is_array( $data ) || ( ! is_int( $id ) && ! is_string( $id ) ) || 1 !== preg_match( '/^[1-9][0-9]{0,18}$/D', (string) $id ) || array_diff( array_keys( $data ), $fields ) || array_diff( $fields, array_keys( $data ) ) ) return self::error( 'record', 'Die alte Organisation enthält eine ungültige ID oder fehlende beziehungsweise unbekannte Felder. Es wurde nichts gespeichert.' );
		$uuid = self::identity( strtolower( $source_namespace ), (string) $id );
		$portable = array( 'uuid' => $uuid, 'data' => array( 'name' => $data['name'], 'color' => $data['color'], 'post_link' => $data['post_link'], 'is_archived' => $data['is_archived'], 'sort_order' => $data['sort_order'], 'created_at' => $data['created_at'], 'updated_at' => $data['created_at'] ) );
		$lock_name = 'feuer_legacy_org_' . substr( hash( 'sha256', $wpdb->prefix ), 0, 40 );
		$locked = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock_name ) );
		if ( '' !== $wpdb->last_error || '1' !== (string) $locked ) return self::error( 'busy', 'Die Wiederherstellung beteiligter Organisationen ist belegt oder die Datenbanksperre ist nicht verfügbar. Es wurde nichts gespeichert.' );
		try {
			$table = Schema::table_names()['organizations'];
			$engine = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table ) );
			if ( '' !== $wpdb->last_error || ! is_string( $engine ) || 0 !== strcasecmp( $engine, 'InnoDB' ) ) return self::error( 'engine', 'Die Organisationstabelle konnte nicht als transaktionale InnoDB-Tabelle bestätigt werden. Es wurde nichts gespeichert.' );
			if ( false === $wpdb->query( 'START TRANSACTION' ) ) return self::error( 'transaction', 'Die Datenbanktransaktion für die Organisation konnte nicht gestartet werden. Es wurde nichts gespeichert.' );
			try {
				$decision = ( new Organization_Match_Planner() )->plan_record( $portable );
				if ( is_wp_error( $decision ) ) return $this->rollback( $decision );
				if ( 'create' === $decision['action'] ) {
					$matches = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE name = %s ORDER BY id ASC LIMIT 1 FOR UPDATE", $data['name'] ) );
					if ( '' !== $wpdb->last_error || ! is_array( $matches ) ) return $this->rollback( self::error( 'read', 'Die vorhandenen Organisationsnamen konnten nicht geprüft werden. Es wurde nichts gespeichert.' ) );
					if ( $matches ) return $this->rollback( new WP_Error( 'feuer_einsatz_legacy_organization_name_conflict', sprintf( __( 'Für die alte Organisation %1$s existiert bereits eine Organisation mit demselben Namen (lokale ID %2$d). Ordnen Sie sie ausdrücklich zu; es wurde nichts überschrieben.', 'feuer-einsatz' ), $id, (int) $matches[0] ) ) );
				}
				$result = ( new Organization_Restore_Service() )->create( $portable );
				if ( is_wp_error( $result ) ) return $this->rollback( $result );
				if ( false === $wpdb->query( 'COMMIT' ) ) return $this->rollback( new WP_Error( 'feuer_einsatz_legacy_org_restore_commit_unknown', sprintf( __( 'Der Datenbankabschluss der Organisation mit UUID %1$s und lokaler ID %2$d konnte nicht bestätigt werden. Der tatsächliche Zustand ist ungewiss; prüfen Sie ihn vor einem erneuten Versuch.', 'feuer-einsatz' ), $uuid, (int) $result['id'] ) ) );
				return array( 'id' => $result['id'], 'action' => $result['action'], 'uuid' => $uuid );
			} catch ( \Throwable $exception ) {
				return $this->rollback( new WP_Error( 'feuer_einsatz_legacy_org_restore_exception', sprintf( __( 'Die Wiederherstellung der alten Organisation wurde durch einen Fehler unterbrochen: %s. Prüfen Sie Datenbankzustand und Serverprotokoll.', 'feuer-einsatz' ), $exception->getMessage() ) ) );
			}
		} finally { $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) ); }
	}

	private function rollback( WP_Error $error ): WP_Error {
		global $wpdb;
		if ( false === $wpdb->query( 'ROLLBACK' ) ) $error->add( 'feuer_einsatz_legacy_org_restore_rollback_failed', __( 'Die Datenbank konnte die Organisationsänderung nicht sicher zurückrollen. Prüfen Sie den tatsächlichen Zustand und das Serverprotokoll.', 'feuer-einsatz' ) );
		return $error;
	}

	private static function identity( string $namespace, string $id ): string {
		$hex = hash( 'sha256', 'feuer-einsatz:legacy-organization:' . $namespace . ':' . $id );
		return substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-4' . substr( $hex, 13, 3 ) . '-8' . substr( $hex, 17, 3 ) . '-' . substr( $hex, 20, 12 );
	}
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_legacy_org_restore_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
