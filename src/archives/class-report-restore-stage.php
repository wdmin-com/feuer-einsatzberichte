<?php
/** Creates an unpublished, identity-bound staging report for a verified archive. */
namespace FeuerEinsatz\Archives;

use FeuerEinsatz\Infrastructure\Schema;
use FeuerEinsatz\Reports\Report_Type;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Report_Restore_Stage {
	/**
	 * Caller must verify the archive, review the author mapping and run outside
	 * any existing DB transaction. This is only a staging draft: metadata,
	 * relations, publication state and media still need restoration.
	 * @return array{id:int,action:string}|WP_Error
	 */
	public function create( array $record, int $author_id ) {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) ) return self::error( 'forbidden', 'Sie dürfen archivierte Einsätze nicht für die Wiederherstellung vorbereiten.' );
		$valid = ( new Report_Restore_Validator() )->validate( $record );
		if ( is_wp_error( $valid ) ) return $valid;
		$data = $record['data'];
		if ( $author_id < 0 || ( $data['author_source_id'] > 0 && $author_id < 1 ) || ( 0 === $data['author_source_id'] && 0 !== $author_id ) || ( $author_id > 0 && ! get_userdata( $author_id ) instanceof \WP_User ) ) return self::error( 'author_invalid', 'Die ausdrückliche Zuordnung des archivierten Autors fehlt oder der ausgewählte Zielbenutzer existiert nicht. Es wurde kein Einsatz vorbereitet.' );
		$payload = wp_json_encode( array( 'version' => 1, 'record' => $record, 'author_id' => $author_id ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( ! is_string( $payload ) ) return self::error( 'encode_failed', 'Der archivierte Einsatz konnte nicht für die Identitätsprüfung aufbereitet werden. Es wurde nichts gespeichert.' );
		$fingerprint = hash( 'sha256', $payload ); $uuid = strtolower( $record['uuid'] );
		$lock = 'fe_stage_' . substr( hash( 'sha256', $wpdb->prefix . ':' . $uuid ), 0, 40 );
		$held = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) );
		if ( '' !== $wpdb->last_error || '1' !== (string) $held ) return self::error( 'busy', 'Dieser Einsatz wird bereits vorbereitet oder die Datenbanksperre ist nicht verfügbar.' );
		try {
			$tables = Schema::table_names();
			foreach ( array( $wpdb->posts, $tables['reports'] ) as $table ) {
				$status = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $wpdb->esc_like( $table ) ), ARRAY_A );
				if ( '' !== $wpdb->last_error || ! is_array( $status ) || ( $status['Name'] ?? null ) !== $table || 0 !== strcasecmp( (string) ( $status['Engine'] ?? '' ), 'InnoDB' ) ) return self::error( 'transactions_unavailable', 'Die Einsatz- oder WordPress-Beitragstabelle unterstützt keine geprüfte InnoDB-Transaktion oder ihr Status konnte nicht gelesen werden. Es wurde kein Einsatz vorbereitet.' );
			}
			if ( false === $wpdb->query( 'START TRANSACTION' ) ) return self::error( 'transaction_start', 'Die Datenbanktransaktion für den Einsatz konnte nicht gestartet werden. Es wurde nichts gespeichert.' );
			$open = true;
			try {
				$post = $data['wordpress_post'];
				$values = array( 'post_author' => $author_id, 'post_date' => $data['date_local'], 'post_date_gmt' => $data['date_gmt'], 'post_content' => $data['content'], 'post_title' => $data['title'], 'post_excerpt' => $data['excerpt'], 'post_status' => 'draft', 'comment_status' => $data['comment_status'], 'ping_status' => $data['ping_status'], 'post_password' => $data['password'], 'post_name' => '', 'to_ping' => $post['to_ping'], 'pinged' => $post['pinged'], 'post_modified' => $data['modified_local'], 'post_modified_gmt' => $data['modified_gmt'], 'post_content_filtered' => $post['post_content_filtered'], 'post_parent' => 0, 'guid' => '', 'menu_order' => $data['menu_order'], 'post_type' => Report_Type::NAME, 'post_mime_type' => $post['post_mime_type'], 'comment_count' => 0 );
				$existing = $wpdb->get_row( $wpdb->prepare( "SELECT r.post_id, r.origin, r.origin_id, p.* FROM {$tables['reports']} r LEFT JOIN {$wpdb->posts} p ON p.ID = r.post_id WHERE r.uuid = %s LIMIT 1 FOR UPDATE", $uuid ), ARRAY_A );
				if ( '' !== $wpdb->last_error ) return $this->rollback_error( self::error( 'read_failed', 'Die vorhandene Einsatzidentität konnte nicht geprüft werden.' ), $open );
				if ( is_array( $existing ) ) {
					$same = 'archive-stage' === $existing['origin'] && hash_equals( $fingerprint, (string) $existing['origin_id'] ) && $this->matches( $existing, $values );
					if ( ! $same ) return $this->rollback_error( self::error( 'conflict', 'Die archivierte UUID ist bereits anders belegt oder der vorbereitete Entwurf wurde verändert. Es wurde kein vorhandener Einsatz überschrieben.' ), $open );
					$rolled = $wpdb->query( 'ROLLBACK' ); $open = false;
					return false === $rolled ? self::error( 'rollback_unconfirmed', 'Die Prüfung des vorhandenen Entwurfs konnte nicht sicher beendet werden. Prüfen Sie die Datenbankverbindung.' ) : array( 'id' => (int) $existing['post_id'], 'action' => 'unchanged' );
				}
				if ( 1 !== $wpdb->insert( $wpdb->posts, $values ) || (int) $wpdb->insert_id < 1 ) return $this->rollback_error( self::error( 'post_write_failed', 'Der Entwurf konnte nicht gespeichert werden. Prüfen Sie Datenbankverbindung und Serverprotokoll.' ), $open );
				$id = (int) $wpdb->insert_id;
				if ( 1 !== $wpdb->insert( $tables['reports'], array( 'post_id' => $id, 'uuid' => $uuid, 'origin' => 'archive-stage', 'origin_id' => $fingerprint, 'created_at' => current_time( 'mysql', true ) ) ) ) return $this->rollback_error( self::error( 'identity_write_failed', 'Die archivierte Einsatzidentität konnte nicht mit dem Entwurf verbunden werden. Prüfen Sie die Nummerntabelle, Datenbankverbindung und das Serverprotokoll.' ), $open );
				$check = $wpdb->get_row( $wpdb->prepare( "SELECT r.post_id, r.origin, r.origin_id, p.* FROM {$tables['reports']} r INNER JOIN {$wpdb->posts} p ON p.ID = r.post_id WHERE r.uuid = %s AND r.post_id = %d", $uuid, $id ), ARRAY_A );
				if ( '' !== $wpdb->last_error || ! is_array( $check ) || 'archive-stage' !== $check['origin'] || ! hash_equals( $fingerprint, (string) $check['origin_id'] ) || ! $this->matches( $check, $values ) ) return $this->rollback_error( self::error( 'verification_failed', 'Der vorbereitete Entwurf oder seine Identität konnte nicht vollständig bestätigt werden.' ), $open );
				$committed = $wpdb->query( 'COMMIT' ); $open = false; clean_post_cache( $id );
				return false === $committed ? self::error( 'commit_unconfirmed', 'Der Abschluss der Einsatztransaktion konnte nicht bestätigt werden. Der tatsächliche Zustand ist ungewiss; prüfen Sie die UUID vor einem erneuten Versuch.' ) : array( 'id' => $id, 'action' => 'created' );
			} finally { if ( $open ) $wpdb->query( 'ROLLBACK' ); }
		} finally { $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); }
	}
	private function matches( array $actual, array $expected ): bool {
		foreach ( $expected as $key => $value ) if ( ! array_key_exists( $key, $actual ) || null === $actual[$key] || (string) $actual[$key] !== (string) $value ) return false;
		return true;
	}
	private function rollback_error( WP_Error $error, bool &$open ): WP_Error {
		global $wpdb; $rolled = $wpdb->query( 'ROLLBACK' ); $open = false;
		if ( false === $rolled ) $error->add( 'feuer_einsatz_report_stage_rollback_unconfirmed', __( 'Das Zurückrollen der Einsatztransaktion konnte nicht bestätigt werden. Der tatsächliche Zustand ist ungewiss; prüfen Sie die Datenbank vor einem erneuten Versuch.', 'feuer-einsatz' ) );
		return $error;
	}
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_report_stage_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
