<?php
/** Read-only review of legacy reports against the target site's URLs. */
namespace FeuerEinsatz\Archives;

use FeuerEinsatz\Reports\Report_Type;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Legacy_Report_Plan {
	/**
	 * Accepts a checked page of legacy key/value records. Source IDs alone do
	 * not identify a site; matching slugs are candidates, never automatic
	 * identity matches. Cross-page duplicates and reference mapping remain the
	 * responsibility of the complete plan coordinator.
	 * @return array<int,array<string,mixed>>|WP_Error
	 */
	public function plan( array $records ) {
		if ( ! current_user_can( 'manage_options' ) ) return self::error( 'forbidden', 'Sie dürfen alte Einsatzberichte nicht für die Wiederherstellung prüfen.' );
		return $this->build( $records );
	}

	/** Cron has no logged-in user; a current job lease authorizes this read-only batch. */
	public function plan_for_job( array $records, \FeuerEinsatz\Jobs\Job_Repository $repository, string $uuid, string $token ) {
		$owned = $repository->owned_checkpoint( $uuid, $token );
		if ( is_wp_error( $owned ) ) return $owned;
		if ( ! is_array( $owned ) || 2 !== ( $owned['format_version'] ?? null ) ) return self::error( 'job_invalid', 'Die Archivaufgabe ist nicht für die Prüfung alter Einsatzberichte freigegeben.' );
		return $this->build( $records );
	}

	private function build( array $records ) {
		global $wpdb;
		if ( count( $records ) > 25 ) return self::error( 'page_size', 'Eine Prüfportion darf höchstens 25 alte Einsatzberichte enthalten.' );
		$seen = array(); $decisions = array();
		foreach ( $records as $record ) {
			$data = is_array( $record ) ? ( $record['value'] ?? null ) : null;
			$post = is_array( $data ) ? ( $data['post'] ?? null ) : null;
			$id = is_array( $data ) ? ( $data['id'] ?? null ) : null;
			if ( ( ! is_int( $id ) && ! is_string( $id ) ) || 1 !== preg_match( '/^[1-9][0-9]{0,18}$/D', (string) $id ) || ! is_array( $post ) || ! is_string( $post['post_title'] ?? null ) || '' === trim( $post['post_title'] ) || ! is_string( $post['post_name'] ?? null ) || ! is_string( $post['post_content'] ?? null ) || ! in_array( $post['post_status'] ?? null, array( 'draft', 'pending', 'publish', 'private', 'future', 'trash' ), true ) || ! in_array( $post['post_type'] ?? null, array( 'post', 'einsatzbericht' ), true ) || ! is_array( $data['categories'] ?? null ) || ! is_array( $data['stichworte'] ?? null ) || ! is_array( $data['meta'] ?? null ) ) return self::error( 'record_invalid', 'Ein alter Einsatzbericht enthält eine ungültige ID, einen unvollständigen Beitrag oder fehlende Zuordnungen. Die Prüfportion wurde gestoppt.' );
			$id = (string) $id;
			if ( isset( $seen[ $id ] ) ) return self::error( 'duplicate_id', 'Eine Prüfportion enthält dieselbe Quell-ID mehrfach. Die Zuordnung wurde nicht durchgeführt.' );
			$seen[ $id ] = true;
			$slug = $post['post_name'];
			$candidates = array();
			if ( '' !== $slug ) {
				$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_name = %s ORDER BY ID ASC LIMIT 3", Report_Type::NAME, $slug ) );
				if ( '' !== $wpdb->last_error || ! is_array( $ids ) ) return self::error( 'slug_read', 'Die vorhandenen Einsatz-URLs konnten nicht vollständig geprüft werden. Prüfen Sie die Datenbankverbindung und das Serverprotokoll.' );
				$candidates = array_map( 'intval', $ids );
			}
			$decisions[] = array( 'source_id' => $id, 'title' => $post['post_title'], 'slug' => $slug, 'source_status' => $post['post_status'], 'action' => $candidates ? 'conflict_slug' : 'requires_review', 'candidate_ids' => $candidates, 'author_login' => is_string( $post['author_login'] ?? null ) ? $post['author_login'] : '', 'review' => array( 'source_identity', 'author', 'categories', 'organizations', 'participants', 'media', 'comments', 'metadata', 'public_location' ) );
		}
		return $decisions;
	}

	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_legacy_report_plan_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
