<?php
/** Read-only planning of report identity and permalink collisions. */
namespace FeuerEinsatz\Archives;

use FeuerEinsatz\Infrastructure\Schema;
use FeuerEinsatz\Reports\Report_Type;
use FeuerEinsatz\Reports\Category_Taxonomy;
use WP_Error;
use ZipArchive;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Report_Plan_Batch {
	/** @return array<int, array<string, mixed>>|WP_Error */
	public function plan( ZipArchive $zip, array $descriptor ) {
		global $wpdb;
		if ( 'reports' !== ( $descriptor['kind'] ?? null ) ) return self::error( 'part_invalid', 'Für den Einsatzplan wurde keine Einsatzportion angegeben.' );
		$records = ( new Portable_Record_Reader() )->read_part( $zip, $descriptor );
		if ( is_wp_error( $records ) ) return $records;
		$table = Schema::table_names()['reports'];
		$seen = array();
		$results = array();
		foreach ( $records as $record ) {
			$uuid = strtolower( $record['uuid'] );
			$data = $record['data'];
			if ( isset( $seen[ $uuid ] ) ) return self::error( 'duplicate_uuid', 'Eine Einsatzportion enthält dieselbe dauerhafte ID mehrfach. Der Importplan wurde gestoppt.' );
			$seen[ $uuid ] = true;
			if ( ! is_string( $data['title'] ?? null ) || '' === trim( $data['title'] ) || ! is_string( $data['content'] ?? null ) || ! is_string( $data['status'] ?? null ) || ! in_array( $data['status'], array( 'draft', 'pending', 'publish', 'private', 'future', 'trash' ), true ) || ( isset( $data['slug'] ) && ! is_string( $data['slug'] ) ) ) return self::error( 'record_invalid', 'Ein archivierter Einsatz enthält einen ungültigen Titel, Inhalt, Status oder Slug. Der Importplan wurde gestoppt.' );
			$local_id = $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$table} WHERE uuid = %s LIMIT 1", $uuid ) );
			if ( '' !== $wpdb->last_error ) return self::error( 'identity_read_failed', 'Die dauerhafte Einsatz-ID konnte nicht verglichen werden. Prüfen Sie die Datenbank und das Serverprotokoll.' );
			$decision = array( 'uuid' => $uuid, 'source_title' => $data['title'], 'source_slug' => $data['slug'] ?? '', 'source_status' => $data['status'] );
			$restore_payload = ( new Report_Restore_Validator() )->validate( $record );
			$decision['restore_payload'] = is_wp_error( $restore_payload )
				? array( 'status' => 'incomplete_or_invalid', 'errors' => $restore_payload->get_error_messages() )
				: array( 'status' => 'fields_validated', 'note' => __( 'Die Einsatzfelder wurden geprüft. Zuordnungen, Medien, Kommentare und die Wiederherstellung selbst sind damit noch nicht geprüft oder freigegeben.', 'feuer-einsatz' ) );
			$author = $this->plan_author( $data );
			if ( is_wp_error( $author ) ) return $author;
			$decision['author'] = $author;
			if ( null !== $local_id ) {
				$post = get_post( (int) $local_id );
				if ( ! $post instanceof \WP_Post || Report_Type::NAME !== $post->post_type ) return self::error( 'identity_orphaned', 'Eine dauerhafte Einsatz-ID verweist auf einen fehlenden oder ungültigen Bericht. Prüfen Sie die Plugin-Datenbank.' );
				$fingerprint = $this->fingerprint( $post );
				if ( is_wp_error( $fingerprint ) ) return $fingerprint;
				$decision += array( 'action' => 'conflict_existing', 'local_id' => (int) $local_id, 'local_title' => (string) $post->post_title, 'local_status' => (string) $post->post_status, 'local_slug' => (string) $post->post_name );
				$decision['local_fingerprint'] = $fingerprint;
			} else {
				$slug = $data['slug'] ?? '';
				$collision = '' !== $slug ? get_page_by_path( $slug, OBJECT, Report_Type::NAME ) : null;
				$decision['action'] = $collision instanceof \WP_Post ? 'conflict_slug' : 'create';
				if ( $collision instanceof \WP_Post ) {
					$fingerprint = $this->fingerprint( $collision );
					if ( is_wp_error( $fingerprint ) ) return $fingerprint;
					$decision['local_id'] = (int) $collision->ID;
					$decision['local_fingerprint'] = $fingerprint;
				}
			}
			$results[] = $decision;
		}
		return $results;
	}

	/** @return string|WP_Error */
	private function fingerprint( \WP_Post $post ) {
		global $wpdb;
		$meta = $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d ORDER BY meta_id ASC", (int) $post->ID ), ARRAY_A );
		if ( '' !== $wpdb->last_error || ! is_array( $meta ) ) return self::error( 'local_meta_read_failed', 'Die Metadaten des vorhandenen Einsatzes konnten für den Archivvergleich nicht vollständig gelesen werden. Prüfen Sie Datenbankverbindung und Serverprotokoll.' );
		$categories = wp_get_object_terms( (int) $post->ID, Category_Taxonomy::NAME, array( 'fields' => 'ids' ) );
		if ( is_wp_error( $categories ) ) return $categories;
		if ( ! is_array( $categories ) ) return self::error( 'local_categories_read_failed', 'Die Kategorien des vorhandenen Einsatzes konnten für den Archivvergleich nicht vollständig gelesen werden.' );
		$categories = array_map( 'intval', $categories );
		sort( $categories, SORT_NUMERIC );
		$json = wp_json_encode( array( 'post' => $post->to_array(), 'meta' => $meta, 'category_ids' => $categories ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( ! is_string( $json ) ) return self::error( 'local_fingerprint_failed', 'Der vorhandene Einsatz konnte nicht vollständig für den Archivvergleich aufbereitet werden. Prüfen Sie die Zeichencodierung seiner Daten.' );
		return hash( 'sha256', $json );
	}

	/** IDs and logins can both be reused on another installation, so matching needs confirmation. */
	private function plan_author( array $data ) {
		if ( ! array_key_exists( 'author_source_id', $data ) && ! array_key_exists( 'author_login', $data ) ) {
			return array( 'action' => 'missing_in_archive' );
		}
		$id = $data['author_source_id'] ?? null;
		$login = $data['author_login'] ?? null;
		if ( ! is_int( $id ) || $id < 0 || ! is_string( $login ) ) {
			return self::error( 'author_invalid', 'Die Autorendaten eines archivierten Einsatzes sind ungültig. Der Wiederherstellungsplan wurde gestoppt.' );
		}
		if ( 0 === $id && '' === $login ) return array( 'action' => 'no_author' );
		if ( 0 === $id || '' === $login ) return array( 'action' => 'conflict_unresolved', 'source_id' => $id, 'source_login' => $login );
		$by_id = get_userdata( $id );
		if ( $by_id instanceof \WP_User && $by_id->user_login === $login ) {
			return array( 'action' => 'conflict_unresolved', 'source_id' => $id, 'source_login' => $login, 'candidate_local_id' => $id );
		}
		$by_login = get_user_by( 'login', $login );
		$result = array( 'action' => 'conflict_unresolved', 'source_id' => $id, 'source_login' => $login );
		if ( $by_login instanceof \WP_User ) $result['candidate_local_id'] = (int) $by_login->ID;
		return $result;
	}

	private static function error( string $code, string $message ): WP_Error {
		return new WP_Error( 'feuer_einsatz_archive_report_plan_' . $code, __( $message, 'feuer-einsatz' ) );
	}
}
