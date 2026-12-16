<?php
/** Internal restoration of one explicitly mapped legacy participant assignment. */
namespace FeuerEinsatz\Archives;

use FeuerEinsatz\Infrastructure\Schema;
use FeuerEinsatz\Reports\Report_Type;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Legacy_Assignment_Restore {
	/**
	 * The caller must provide a verified record, an independently verified backup,
	 * a persistent source namespace and reviewed source-to-target mappings.
	 * The old row has no historical name; $reviewed_name is a reviewed snapshot,
	 * not a claim that the source recorded the person's historical name. The DB
	 * connection must not already own a transaction. This is not a full restore.
	 * @return array{id:int,action:string,uuid:string}|WP_Error
	 */
	public function create( array $record, string $source_namespace, array $report_mapping, array $person_mapping, string $reviewed_name ) {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) ) return self::error( 'forbidden', 'Sie dürfen alte Teilnehmerzuordnungen nicht wiederherstellen.' );
		$data = $record['value'] ?? null;
		$fields = array( 'id', 'post_id', 'teilnehmer_id', 'funktion', 'created_at' );
		if ( ! self::valid_uuid( $source_namespace ) || ! is_array( $data ) || array_diff( array_keys( $data ), $fields ) || array_diff( $fields, array_keys( $data ) ) || ! self::valid_id( $data['id'] ?? null ) || ! self::valid_id( $data['post_id'] ?? null ) || ! self::valid_id( $data['teilnehmer_id'] ?? null ) || ! is_string( $data['funktion'] ?? null ) || ! is_string( $data['created_at'] ?? null ) ) return self::error( 'record', 'Die alte Statistikzeile, Quellwebsite oder ihre Felder sind ungültig oder unvollständig. Es wurde nichts gespeichert.' );
		if ( ! self::mapping_matches( $report_mapping, $data['post_id'] ) || ! self::mapping_matches( $person_mapping, $data['teilnehmer_id'] ) ) return self::error( 'mapping', 'Die ausdrücklich geprüfte Zuordnung von Einsatz und Teilnehmer fehlt oder gehört zu anderen Quell-IDs. Es wurde nichts gespeichert.' );
		$uuid = self::identity( strtolower( $source_namespace ), (string) $data['id'] );
		$portable = array( 'uuid' => $uuid, 'data' => array( 'report_uuid' => strtolower( $report_mapping['target_uuid'] ), 'person_uuid' => strtolower( $person_mapping['target_uuid'] ), 'function_label' => $data['funktion'], 'person_name_snapshot' => $reviewed_name, 'created_at' => $data['created_at'] ) );
		$tables = Schema::table_names(); $required = array( $tables['reports'], $tables['people'], $tables['assignments'], $wpdb->posts );
		$engines = $wpdb->get_results( $wpdb->prepare( 'SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (%s,%s,%s,%s)', ...$required ), ARRAY_A );
		if ( '' !== $wpdb->last_error || ! is_array( $engines ) || count( $engines ) !== count( $required ) ) return self::error( 'engine', 'Die beteiligten Tabellen konnten nicht vollständig auf Transaktionsunterstützung geprüft werden. Es wurde nichts gespeichert.' );
		foreach ( $engines as $engine ) if ( ! is_string( $engine['ENGINE'] ?? null ) || 0 !== strcasecmp( $engine['ENGINE'], 'InnoDB' ) ) return self::error( 'engine', 'Die Wiederherstellung benötigt InnoDB für Einsätze, Teilnehmer und Zuordnungen. Es wurde nichts gespeichert.' );
		$lock_name = 'feuer_legacy_assignment_' . substr( hash( 'sha256', $wpdb->prefix ), 0, 32 );
		$locked = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock_name ) );
		if ( '' !== $wpdb->last_error || '1' !== (string) $locked ) return self::error( 'busy', 'Die Wiederherstellung historischer Zuordnungen ist belegt oder die Datenbanksperre ist nicht verfügbar.' );
		try {
			if ( false === $wpdb->query( 'START TRANSACTION' ) ) return self::error( 'transaction', 'Die Datenbanktransaktion für die Zuordnung konnte nicht gestartet werden. Es wurde nichts gespeichert.' );
			try {
				$report = $wpdb->get_var( $wpdb->prepare( "SELECT r.post_id FROM {$tables['reports']} r INNER JOIN {$wpdb->posts} p ON p.ID = r.post_id WHERE r.uuid = %s AND p.post_type = %s FOR UPDATE", $portable['data']['report_uuid'], Report_Type::NAME ) );
				if ( '' !== $wpdb->last_error ) return $this->rollback( self::error( 'report_read', 'Der zugeordnete Einsatz konnte nicht gesperrt und geprüft werden.' ) );
				$person = $wpdb->get_row( $wpdb->prepare( "SELECT id, source_plugin FROM {$tables['people']} WHERE uuid = %s FOR UPDATE", $portable['data']['person_uuid'] ), ARRAY_A );
				if ( '' !== $wpdb->last_error ) return $this->rollback( self::error( 'person_read', 'Der zugeordnete Teilnehmer konnte nicht gesperrt und geprüft werden.' ) );
				if ( null === $report || ! is_array( $person ) ) return $this->rollback( self::error( 'mapping_missing', 'Der ausdrücklich zugeordnete Einsatz oder Teilnehmer fehlt. Es wurde nichts gespeichert.' ) );
				$result = ( new Assignment_Restore_Service() )->create( $portable );
				if ( is_wp_error( $result ) ) return $this->rollback( $result );
				if ( false === $wpdb->query( 'COMMIT' ) ) return $this->rollback( new WP_Error( 'feuer_einsatz_legacy_assignment_commit_unknown', sprintf( __( 'Der Abschluss der Zuordnung mit UUID %1$s und lokaler ID %2$d konnte nicht bestätigt werden. Der tatsächliche Zustand ist ungewiss; prüfen Sie ihn vor einem erneuten Versuch.', 'feuer-einsatz' ), $uuid, (int) $result['id'] ) ) );
				return array( 'id' => $result['id'], 'action' => $result['action'], 'uuid' => $uuid );
			} catch ( \Throwable $exception ) {
				return $this->rollback( new WP_Error( 'feuer_einsatz_legacy_assignment_exception', sprintf( __( 'Die Wiederherstellung der alten Zuordnung wurde unterbrochen: %s. Prüfen Sie Datenbankzustand und Serverprotokoll.', 'feuer-einsatz' ), $exception->getMessage() ) ) );
			}
		} finally { $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) ); }
	}
	private static function mapping_matches( array $mapping, $source ): bool { return self::valid_id( $mapping['source_id'] ?? null ) && (string) $mapping['source_id'] === (string) $source && self::valid_uuid( $mapping['target_uuid'] ?? null ); }
	private static function valid_id( $id ): bool { return ( is_int( $id ) || is_string( $id ) ) && 1 === preg_match( '/^[1-9][0-9]{0,18}$/D', (string) $id ); }
	private static function valid_uuid( $uuid ): bool { return is_string( $uuid ) && 1 === preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/iD', $uuid ); }
	private static function identity( string $namespace, string $id ): string { $hex = hash( 'sha256', 'feuer-einsatz:legacy-assignment:' . $namespace . ':' . $id ); return substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-4' . substr( $hex, 13, 3 ) . '-8' . substr( $hex, 17, 3 ) . '-' . substr( $hex, 20, 12 ); }
	private function rollback( WP_Error $error ): WP_Error { global $wpdb; if ( false === $wpdb->query( 'ROLLBACK' ) ) $error->add( 'feuer_einsatz_legacy_assignment_rollback_failed', __( 'Die Datenbank konnte die Zuordnung nicht sicher zurückrollen. Prüfen Sie den tatsächlichen Zustand und das Serverprotokoll.', 'feuer-einsatz' ) ); return $error; }
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_legacy_assignment_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
