<?php
/** Internal transactional restoration of one explicitly mapped archive comment. */
namespace FeuerEinsatz\Archives;

use FeuerEinsatz\Infrastructure\Schema;
use FeuerEinsatz\Reports\Report_Type;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Archive_Comment_Restore {
	/**
	 * Caller must review the archive and author/parent mappings, restore the
	 * unpublished report first, and run outside an existing DB transaction.
	 * Parent mapping is [source_id, target_id] or null for a top-level comment.
	 * @return array{id:int,action:string}|WP_Error
	 */
	public function create( array $record, int $report_id, int $author_id, ?array $parent_mapping = null ) {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) ) return self::error( 'forbidden', 'Sie dürfen archivierte Kommentare nicht wiederherstellen.' );
		$valid = ( new Archive_Comment_Validator() )->validate( $record ); if ( is_wp_error( $valid ) ) return $valid;
		$row = $record['data']['wordpress_comment']; $source_parent = (string) $row['comment_parent']; $source_user = (string) $row['user_id'];
		if ( $report_id < 1 || $author_id < 0 || ( '0' === $source_user && 0 !== $author_id ) || ( '0' !== $source_user && ( $author_id < 1 || ! get_userdata( $author_id ) instanceof \WP_User ) ) ) return self::error( 'author', 'Die ausdrücklich geprüfte Autoren- oder Einsatzzuordnung des Kommentars ist ungültig. Es wurde nichts gespeichert.' );
		if ( '0' === $source_parent ) { if ( null !== $parent_mapping ) return self::error( 'parent', 'Ein Kommentar ohne archivierten Elternkommentar darf keine Elternzuordnung erhalten.' ); $parent_id = 0; }
		else {
			if ( ! is_array( $parent_mapping ) || count( $parent_mapping ) !== 2 || ! isset( $parent_mapping['source_id'], $parent_mapping['target_id'] ) || (string) $parent_mapping['source_id'] !== $source_parent || ! is_int( $parent_mapping['target_id'] ) || $parent_mapping['target_id'] < 1 ) return self::error( 'parent', 'Die ausdrücklich geprüfte Zuordnung des archivierten Elternkommentars fehlt oder ist ungültig. Es wurde nichts gespeichert.' );
			$parent_id = $parent_mapping['target_id'];
		}
		$payload = wp_json_encode( array( 'record' => $record, 'report_id' => $report_id, 'author_id' => $author_id, 'parent_id' => $parent_id ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( ! is_string( $payload ) ) return self::error( 'payload', 'Der archivierte Kommentar konnte nicht für die Integritätsprüfung aufbereitet werden.' );
		$fingerprint = hash( 'sha256', $payload ); $option = 'feuer_einsatz_comment_restore_' . hash( 'sha256', strtolower( $record['uuid'] ) );
		$lock = 'fe_comment_' . substr( hash( 'sha256', $wpdb->prefix . ':' . $record['uuid'] ), 0, 40 );
		$held = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ); if ( '' !== $wpdb->last_error || '1' !== (string) $held ) return self::error( 'busy', 'Dieser Kommentar wird bereits wiederhergestellt oder die Datenbanksperre ist nicht verfügbar.' );
		try {
			$tables = Schema::table_names(); $required = array( $wpdb->comments, $wpdb->commentmeta, $wpdb->options, $wpdb->posts, $tables['reports'] );
			foreach ( $required as $table ) { $status = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $wpdb->esc_like( $table ) ), ARRAY_A ); if ( '' !== $wpdb->last_error || ! is_array( $status ) || ( $status['Name'] ?? null ) !== $table || 0 !== strcasecmp( (string) ( $status['Engine'] ?? '' ), 'InnoDB' ) ) return self::error( 'transaction_unavailable', 'Eine beteiligte WordPress- oder Plugin-Tabelle unterstützt keine geprüfte InnoDB-Transaktion. Es wurde kein Kommentar gespeichert.' ); }
			if ( false === $wpdb->query( 'START TRANSACTION' ) ) return self::error( 'transaction', 'Die Datenbanktransaktion für den Kommentar konnte nicht gestartet werden.' ); $open = true;
			try {
				$target = $wpdb->get_row( $wpdb->prepare( "SELECT r.post_id, r.origin, p.post_status FROM {$tables['reports']} r INNER JOIN {$wpdb->posts} p ON p.ID = r.post_id WHERE r.post_id = %d AND r.uuid = %s AND p.post_type = %s FOR UPDATE", $report_id, $record['data']['report_uuid'], Report_Type::NAME ), ARRAY_A );
				if ( '' !== $wpdb->last_error || ! is_array( $target ) || 'archive-stage' !== $target['origin'] || 'draft' !== $target['post_status'] ) return $this->rollback( self::error( 'target', 'Der Zielbericht ist kein passender unveröffentlichter Archiv-Entwurf. Es wurde kein Kommentar gespeichert.' ), $open );
				if ( $parent_id > 0 ) { $parent = $wpdb->get_var( $wpdb->prepare( "SELECT comment_ID FROM {$wpdb->comments} WHERE comment_ID = %d AND comment_post_ID = %d FOR UPDATE", $parent_id, $report_id ) ); if ( '' !== $wpdb->last_error || null === $parent ) return $this->rollback( self::error( 'parent_missing', 'Der zugeordnete Elternkommentar fehlt im Zielbericht. Es wurde kein Kommentar gespeichert.' ), $open ); }
				$expected = $row; unset( $expected['comment_ID'] ); $expected['comment_post_ID'] = $report_id; $expected['comment_parent'] = $parent_id; $expected['user_id'] = $author_id;
				$marker = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s FOR UPDATE", $option ) ); if ( '' !== $wpdb->last_error ) return $this->rollback( self::error( 'marker_read', 'Die Wiederherstellungsidentität des Kommentars konnte nicht gelesen werden.' ), $open );
				if ( null !== $marker ) {
					$existing = json_decode( (string) $marker, true ); if ( ! is_array( $existing ) || ! is_int( $existing['id'] ?? null ) || ! is_string( $existing['fingerprint'] ?? null ) || ! hash_equals( $fingerprint, $existing['fingerprint'] ) ) return $this->rollback( self::error( 'conflict', 'Die Kommentaridentität ist bereits anders belegt. Ein vorhandener Kommentar wurde nicht überschrieben.' ), $open );
					$id = $existing['id']; $same = $this->matches( $id, $expected, $record['data']['wordpress_meta'] ); if ( is_wp_error( $same ) ) return $this->rollback( $same, $open ); if ( ! $same ) return $this->rollback( self::error( 'conflict', 'Der bereits vorbereitete Kommentar oder seine Metadaten wurden verändert. Sie wurden nicht überschrieben.' ), $open );
					$rolled = $wpdb->query( 'ROLLBACK' ); $open = false; return false === $rolled ? self::error( 'rollback', 'Der Abschluss der Kommentarprüfung ist ungewiss. Prüfen Sie die Datenbankverbindung.' ) : array( 'id' => $id, 'action' => 'unchanged' );
				}
				if ( 1 !== $wpdb->insert( $wpdb->comments, $expected ) || (int) $wpdb->insert_id < 1 ) return $this->rollback( self::error( 'write', 'Der archivierte Kommentar konnte nicht gespeichert werden. Prüfen Sie die Datenbank und das Serverprotokoll.' ), $open ); $id = (int) $wpdb->insert_id;
				foreach ( $record['data']['wordpress_meta'] as $item ) if ( 1 !== $wpdb->insert( $wpdb->commentmeta, array( 'comment_id' => $id, 'meta_key' => $item['meta_key'], 'meta_value' => $item['meta_value'] ) ) ) return $this->rollback( self::error( 'meta_write', 'Eine Metadatenzeile des Kommentars konnte nicht gespeichert werden.' ), $open );
				$marker = wp_json_encode( array( 'id' => $id, 'fingerprint' => $fingerprint ) ); if ( ! is_string( $marker ) || 1 !== $wpdb->insert( $wpdb->options, array( 'option_name' => $option, 'option_value' => $marker, 'autoload' => 'no' ) ) ) return $this->rollback( self::error( 'marker_write', 'Die dauerhafte Wiederherstellungsidentität des Kommentars konnte nicht gespeichert werden.' ), $open );
				$same = $this->matches( $id, $expected, $record['data']['wordpress_meta'] ); if ( is_wp_error( $same ) || ! $same ) return $this->rollback( is_wp_error( $same ) ? $same : self::error( 'verification', 'Der gespeicherte Kommentar stimmt nicht vollständig mit dem Archiv überein.' ), $open );
				$count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->comments} WHERE comment_post_ID = %d AND comment_approved = '1'", $report_id ) ); if ( '' !== $wpdb->last_error || null === $count || false === $wpdb->update( $wpdb->posts, array( 'comment_count' => (int) $count ), array( 'ID' => $report_id ) ) ) return $this->rollback( self::error( 'count', 'Die Kommentaranzahl des Einsatzes konnte nicht aktualisiert werden.' ), $open );
				$committed = $wpdb->query( 'COMMIT' ); $open = false; clean_comment_cache( $id ); clean_post_cache( $report_id ); wp_cache_delete( $option, 'options' );
				return false === $committed ? self::error( 'commit_unknown', 'Der Abschluss der Kommentartransaktion ist ungewiss. Prüfen Sie Kommentar und Datenbank, bevor Sie erneut starten.' ) : array( 'id' => $id, 'action' => 'created' );
			} finally { if ( $open ) $wpdb->query( 'ROLLBACK' ); }
		} finally { $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); }
	}
	private function matches( int $id, array $expected, array $meta ) {
		global $wpdb; $actual = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->comments} WHERE comment_ID = %d", $id ), ARRAY_A );
		if ( '' !== $wpdb->last_error ) return self::error( 'read', 'Der vorbereitete Kommentar konnte nicht gelesen werden.' );
		if ( ! is_array( $actual ) ) return false;
		foreach ( $expected as $key => $value ) if ( ! array_key_exists( $key, $actual ) || (string) $actual[$key] !== (string) $value ) return false;
		$actual_meta = $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM {$wpdb->commentmeta} WHERE comment_id = %d ORDER BY meta_id ASC", $id ), ARRAY_A );
		return '' !== $wpdb->last_error || ! is_array( $actual_meta ) ? self::error( 'meta_read', 'Die vorbereiteten Kommentar-Metadaten konnten nicht gelesen werden.' ) : $actual_meta === $meta;
	}
	private function rollback( WP_Error $error, bool &$open ): WP_Error { global $wpdb; $ok = $wpdb->query( 'ROLLBACK' ); $open = false; if ( false === $ok ) $error->add( 'feuer_einsatz_comment_restore_rollback_unknown', __( 'Das Zurückrollen des Kommentars konnte nicht bestätigt werden. Prüfen Sie den Datenbankzustand.', 'feuer-einsatz' ) ); return $error; }
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_comment_restore_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
