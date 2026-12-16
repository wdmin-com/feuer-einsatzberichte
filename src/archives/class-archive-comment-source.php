<?php
/** Bounded, loss-aware reads of WordPress comments belonging to reports. */
namespace FeuerEinsatz\Archives;

use FeuerEinsatz\Reports\Report_Type;
use FeuerEinsatz\Reports\Report_Identity;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Archive_Comment_Source {
	/** @return int|WP_Error */
	public function count() {
		global $wpdb;
		$count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->comments} c INNER JOIN {$wpdb->posts} p ON p.ID = c.comment_post_ID WHERE p.post_type = %s AND p.post_status <> 'auto-draft'", Report_Type::NAME ) );
		return '' !== $wpdb->last_error || null === $count ? self::error( 'count_failed', 'Die Anzahl der WordPress-Kommentare zu Einsätzen konnte nicht gelesen werden. Prüfen Sie die Datenbankverbindung und das Serverprotokoll.' ) : (int) $count;
	}

	/**
	 * Source site UUID is the stable archive namespace; identities must not be
	 * derived from an unrelated target site's numeric comment IDs.
	 * @return array|WP_Error
	 */
	public function batch( string $site_uuid, int $after_id, int $limit = 25 ) {
		global $wpdb;
		if ( 1 !== preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/iD', $site_uuid ) || $after_id < 0 || $limit < 1 || $limit > 25 ) return self::error( 'input', 'Die Quellwebsite, Startposition oder Portionsgröße für den Kommentar-Export ist ungültig.' );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT c.* FROM {$wpdb->comments} c INNER JOIN {$wpdb->posts} p ON p.ID = c.comment_post_ID WHERE p.post_type = %s AND p.post_status <> 'auto-draft' AND c.comment_ID > %d ORDER BY c.comment_ID ASC LIMIT %d", Report_Type::NAME, $after_id, $limit ), ARRAY_A );
		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) return self::error( 'read_failed', 'Die WordPress-Kommentare zu Einsätzen konnten nicht vollständig gelesen werden. Prüfen Sie die Datenbankverbindung und das Serverprotokoll.' );
		$result = array();
		foreach ( $rows as $row ) {
			$id = (int) ( $row['comment_ID'] ?? 0 ); $post_id = (int) ( $row['comment_post_ID'] ?? 0 );
			if ( $id < 1 || $post_id < 1 ) return self::error( 'identity_invalid', 'Ein Einsatzkommentar besitzt keine gültige Kommentar- oder Beitrags-ID. Der Export wurde gestoppt.' );
			$report_uuid = ( new Report_Identity() )->ensure( $post_id ); if ( is_wp_error( $report_uuid ) ) return $report_uuid;
			$meta = $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM {$wpdb->commentmeta} WHERE comment_id = %d ORDER BY meta_id ASC", $id ), ARRAY_A );
			if ( '' !== $wpdb->last_error || ! is_array( $meta ) ) return self::error( 'meta_read_failed', 'Die Metadaten eines Einsatzkommentars konnten nicht vollständig gelesen werden. Der Export wurde gestoppt; prüfen Sie Datenbank und Serverprotokoll.' );
			$user = (int) ( $row['user_id'] ?? 0 ) > 0 ? get_userdata( (int) $row['user_id'] ) : false;
			if ( (int) ( $row['user_id'] ?? 0 ) > 0 && ! $user instanceof \WP_User ) return self::error( 'author_missing', 'Ein Einsatzkommentar verweist auf einen nicht vorhandenen WordPress-Benutzer. Klären Sie die Autorenreferenz vor dem Export.' );
			$hex = hash( 'sha256', 'feuer-einsatz:comment:' . strtolower( $site_uuid ) . ':' . $id );
			$uuid = substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-4' . substr( $hex, 13, 3 ) . '-8' . substr( $hex, 17, 3 ) . '-' . substr( $hex, 20, 12 );
			$result[] = array( 'source_id' => $id, 'uuid' => $uuid, 'data' => array( 'report_uuid' => $report_uuid, 'wordpress_comment' => $row, 'wordpress_meta' => $meta, 'author_login' => $user instanceof \WP_User ? (string) $user->user_login : '' ) );
		}
		return $result;
	}
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_archive_comments_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
