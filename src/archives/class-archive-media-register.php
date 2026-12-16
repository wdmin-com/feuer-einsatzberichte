<?php
/** Registers already verified archive photo files and their WordPress attachment. */
namespace FeuerEinsatz\Archives;

use FeuerEinsatz\Infrastructure\Schema;
use FeuerEinsatz\Media\Path_Policy;
use FeuerEinsatz\Reports\Report_Type;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Archive_Media_Register {
	/** Caller must own an authorized restore job, verify the archive and run outside another transaction. @return array|WP_Error */
	public function register_for_job( array $record, int $report_id, array $paths ) {
		global $wpdb;
		$uuid = $record['uuid'] ?? null; $data = $record['data'] ?? null; $attachment = is_array( $data ) ? ( $data['attachment'] ?? null ) : null;
		if ( $report_id < 1 || ! is_string( $uuid ) || 1 !== preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D', $uuid ) || ! is_array( $data ) || 'photo' !== ( $data['role'] ?? null ) || ! is_string( $data['report_uuid'] ?? null ) || ! is_array( $attachment ) || ! self::datetime( $data['created_at'] ?? null ) ) return self::error( 'input', 'Der archivierte Fotodatensatz oder sein WordPress-Anhang ist unvollständig. Es wurde kein Medium registriert.' );
		foreach ( array( 'title', 'caption', 'description', 'alt_text' ) as $key ) if ( ! is_string( $attachment[$key] ?? null ) ) return self::error( 'input', 'Die archivierten Angaben zum WordPress-Anhang sind ungültig. Es wurde kein Medium registriert.' );
		foreach ( array( 'original', 'public' ) as $kind ) if ( ! is_int( $data[$kind . '_size'] ?? null ) || $data[$kind . '_size'] < 1 || ! is_string( $data[$kind . '_sha256'] ?? null ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $data[$kind . '_sha256'] ) ) return self::error( 'input', 'Die Größe oder Prüfsumme eines archivierten Fotos ist ungültig.' );
		$original = $paths['original_path'] ?? null; $public = $paths['public_path'] ?? null;
		if ( ! is_string( $original ) || 1 !== preg_match( '#^photos/' . $report_id . '/' . preg_quote( $uuid, '#' ) . '\.(jpg|jpeg|png|webp)$#D', $original ) || $public !== 'public/photos/' . $report_id . '/' . $uuid . '.jpg' ) return self::error( 'paths_invalid', 'Die Fotopfade stimmen nicht mit der Einsatz- und Fotoidentität überein. Es wurde kein Medium registriert.' );
		$private_root = Path_Policy::private_root(); $public_root = Path_Policy::public_root(); if ( is_wp_error( $private_root ) ) return $private_root; if ( is_wp_error( $public_root ) ) return $public_root;
		foreach ( array( 'original' => array( $private_root, $original ), 'public' => array( $public_root, $public ) ) as $kind => $location ) {
			$file = Path_Policy::resolve_existing( $location[0], $location[1] );
			if ( is_wp_error( $file ) || is_link( $file ) || filesize( $file ) !== $data[$kind . '_size'] || ! hash_equals( $data[$kind . '_sha256'], hash_file( 'sha256', $file ) ?: '' ) ) return self::error( 'files_invalid', 'Eine vorbereitete Fotodatei fehlt oder stimmt nicht mit Größe und SHA-256-Prüfsumme überein. Es wurde kein Medium registriert.' );
			if ( 'public' === $kind ) $public_file = $file;
		}
		$info = @getimagesize( $public_file ); if ( ! is_array( $info ) || ( $info['mime'] ?? null ) !== 'image/jpeg' || (int) $info[0] < 1 || (int) $info[1] < 1 ) return self::error( 'image_invalid', 'Die öffentliche Fotokopie ist kein lesbares JPEG-Bild.' );
		$uploads = wp_upload_dir( null, false ); if ( ! empty( $uploads['error'] ) || empty( $uploads['baseurl'] ) ) return self::error( 'uploads_invalid', 'Die öffentliche Upload-Adresse konnte nicht ermittelt werden.' );
		$relative = Path_Policy::PUBLIC_SUBDIRECTORY . '/' . $public; $url = trailingslashit( $uploads['baseurl'] ) . $relative;
		$metadata = array( 'width' => (int) $info[0], 'height' => (int) $info[1], 'file' => $relative, 'filesize' => $data['public_size'], 'sizes' => array(), 'image_meta' => array() );
		$tables = Schema::table_names(); $lock = 'fe_media_' . substr( hash( 'sha256', $wpdb->prefix . ':' . $uuid ), 0, 40 );
		$held = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ); if ( '' !== $wpdb->last_error || '1' !== (string) $held ) return self::error( 'busy', 'Das Foto wird bereits bearbeitet oder die Datenbanksperre ist nicht verfügbar.' );
		try {
			foreach ( array( $wpdb->posts, $wpdb->postmeta, $tables['media'], $tables['reports'] ) as $table ) { $status = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $wpdb->esc_like( $table ) ), ARRAY_A ); if ( '' !== $wpdb->last_error || ! is_array( $status ) || ( $status['Name'] ?? null ) !== $table || 0 !== strcasecmp( (string) ( $status['Engine'] ?? '' ), 'InnoDB' ) ) return self::error( 'transaction_unavailable', 'Eine benötigte Tabelle unterstützt keine geprüfte InnoDB-Transaktion. Es wurde kein Medium registriert.' ); }
			if ( false === $wpdb->query( 'START TRANSACTION' ) ) return self::error( 'transaction_start', 'Die Datenbanktransaktion für das Foto konnte nicht gestartet werden.' );
			$open = true;
			try {
				$target = $wpdb->get_row( $wpdb->prepare( "SELECT r.post_id, r.origin, p.post_type, p.post_status FROM {$tables['reports']} r INNER JOIN {$wpdb->posts} p ON p.ID = r.post_id WHERE r.post_id = %d AND r.uuid = %s FOR UPDATE", $report_id, $data['report_uuid'] ), ARRAY_A );
				if ( '' !== $wpdb->last_error || ! is_array( $target ) || 'archive-stage' !== $target['origin'] || Report_Type::NAME !== $target['post_type'] || 'draft' !== $target['post_status'] ) return $this->rollback_error( self::error( 'target_invalid', 'Der vorbereitete Zielbericht fehlt oder stimmt nicht mit der archivierten Einsatz-UUID überein.' ), $open );
				$existing = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$tables['media']} WHERE uuid = %s FOR UPDATE", $uuid ), ARRAY_A );
				if ( '' !== $wpdb->last_error ) return $this->rollback_error( self::error( 'read_failed', 'Die vorhandene Fotoidentität konnte nicht gelesen werden.' ), $open );
				if ( is_array( $existing ) ) {
					$verified = $this->matches( $existing, $record, $report_id, $paths, $relative, $metadata );
					if ( is_wp_error( $verified ) ) return $this->rollback_error( $verified, $open );
					$rolled = $wpdb->query( 'ROLLBACK' ); $open = false;
					return false === $rolled ? self::error( 'rollback_unconfirmed', 'Die Prüfung des vorhandenen Fotos konnte nicht sicher beendet werden.' ) : array( 'id' => (int) $existing['id'], 'attachment_id' => (int) $existing['attachment_id'], 'action' => 'unchanged' );
				}
				$now = current_time( 'mysql' ); $gmt = current_time( 'mysql', true );
				$post = array( 'post_author' => 0, 'post_date' => $now, 'post_date_gmt' => $gmt, 'post_content' => $attachment['description'], 'post_title' => $attachment['title'], 'post_excerpt' => $attachment['caption'], 'post_status' => 'inherit', 'comment_status' => 'closed', 'ping_status' => 'closed', 'post_password' => '', 'post_name' => '', 'to_ping' => '', 'pinged' => '', 'post_modified' => $now, 'post_modified_gmt' => $gmt, 'post_content_filtered' => '', 'post_parent' => $report_id, 'guid' => $url, 'menu_order' => 0, 'post_type' => 'attachment', 'post_mime_type' => 'image/jpeg', 'comment_count' => 0 );
				if ( 1 !== $wpdb->insert( $wpdb->posts, $post ) || (int) $wpdb->insert_id < 1 ) return $this->rollback_error( self::error( 'attachment_write', 'Der WordPress-Anhang konnte nicht gespeichert werden.' ), $open );
				$attachment_id = (int) $wpdb->insert_id;
				foreach ( array( '_wp_attached_file' => $relative, '_wp_attachment_image_alt' => $attachment['alt_text'], '_wp_attachment_metadata' => serialize( $metadata ) ) as $key => $value ) if ( 1 !== $wpdb->insert( $wpdb->postmeta, array( 'post_id' => $attachment_id, 'meta_key' => $key, 'meta_value' => $value ) ) ) return $this->rollback_error( self::error( 'attachment_meta_write', 'Die Metadaten des WordPress-Anhangs konnten nicht gespeichert werden.' ), $open );
				$media = array( 'uuid' => $uuid, 'report_id' => $report_id, 'attachment_id' => $attachment_id, 'media_role' => 'photo', 'original_path' => $original, 'public_path' => $public, 'original_sha256' => $data['original_sha256'], 'public_sha256' => $data['public_sha256'], 'original_size' => $data['original_size'], 'public_size' => $data['public_size'], 'status' => 'ready', 'created_at' => $data['created_at'] );
				if ( 1 !== $wpdb->insert( $tables['media'], $media ) || (int) $wpdb->insert_id < 1 ) return $this->rollback_error( self::error( 'media_write', 'Der Fotoeintrag des Plugins konnte nicht gespeichert werden.' ), $open );
				$id = (int) $wpdb->insert_id; $actual = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$tables['media']} WHERE uuid = %s AND id = %d", $uuid, $id ), ARRAY_A );
				if ( '' !== $wpdb->last_error || ! is_array( $actual ) ) return $this->rollback_error( self::error( 'verification_failed', 'Das registrierte Foto konnte nicht vollständig gelesen werden.' ), $open );
				$verified = $this->matches( $actual, $record, $report_id, $paths, $relative, $metadata ); if ( is_wp_error( $verified ) ) return $this->rollback_error( $verified, $open );
				$committed = $wpdb->query( 'COMMIT' ); $open = false; clean_post_cache( $attachment_id ); wp_cache_delete( $attachment_id, 'post_meta' );
				return false === $committed ? self::error( 'commit_unconfirmed', 'Der Abschluss der Fototransaktion konnte nicht bestätigt werden. Prüfen Sie Foto-UUID und Datenbank, bevor Sie fortfahren.' ) : array( 'id' => $id, 'attachment_id' => $attachment_id, 'action' => 'created' );
			} finally { if ( $open ) $wpdb->query( 'ROLLBACK' ); }
		} finally { $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); }
	}
	private function matches( array $row, array $record, int $report_id, array $paths, string $relative, array $metadata ) {
		global $wpdb; $d = $record['data']; $a = $d['attachment'];
		$expected = array( 'uuid' => $record['uuid'], 'report_id' => $report_id, 'media_role' => 'photo', 'original_path' => $paths['original_path'], 'public_path' => $paths['public_path'], 'original_sha256' => $d['original_sha256'], 'public_sha256' => $d['public_sha256'], 'original_size' => $d['original_size'], 'public_size' => $d['public_size'], 'status' => 'ready', 'created_at' => $d['created_at'] );
		foreach ( $expected as $key => $value ) if ( ! isset( $row[$key] ) || (string) $row[$key] !== (string) $value ) return self::error( 'conflict', 'Ein vorhandenes Foto mit dieser UUID stimmt nicht vollständig mit dem Archiv überein. Es wurde nichts überschrieben.' );
		$id = (int) ( $row['attachment_id'] ?? 0 );
		$post = $wpdb->get_row( $wpdb->prepare( "SELECT post_parent, post_type, post_status, post_mime_type, post_title, post_excerpt, post_content FROM {$wpdb->posts} WHERE ID = %d", $id ), ARRAY_A );
		$meta = $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key IN (%s,%s,%s)", $id, '_wp_attached_file', '_wp_attachment_image_alt', '_wp_attachment_metadata' ), ARRAY_A );
		if ( '' !== $wpdb->last_error || ! is_array( $post ) || ! is_array( $meta ) || count( $meta ) !== 3 || (int) $post['post_parent'] !== $report_id || 'attachment' !== $post['post_type'] || 'inherit' !== $post['post_status'] || 'image/jpeg' !== $post['post_mime_type'] || $a['title'] !== $post['post_title'] || $a['caption'] !== $post['post_excerpt'] || $a['description'] !== $post['post_content'] ) return self::error( 'attachment_conflict', 'Der WordPress-Anhang des Fotos fehlt oder stimmt nicht mit dem Archiv überein. Es wurde nichts überschrieben.' );
		$expected_meta = array( '_wp_attached_file' => $relative, '_wp_attachment_image_alt' => $a['alt_text'], '_wp_attachment_metadata' => serialize( $metadata ) );
		foreach ( $meta as $item ) { $key = $item['meta_key']; if ( ! array_key_exists( $key, $expected_meta ) || $expected_meta[$key] !== $item['meta_value'] ) return self::error( 'attachment_conflict', 'Die WordPress-Metadaten des Fotos stimmen nicht mit dem Archiv überein. Es wurde nichts überschrieben.' ); unset( $expected_meta[$key] ); }
		return ! $expected_meta ? true : self::error( 'attachment_conflict', 'Die WordPress-Metadaten des Fotos sind unvollständig. Es wurde nichts überschrieben.' );
	}
	private function rollback_error( WP_Error $error, bool &$open ): WP_Error { global $wpdb; $rolled = $wpdb->query( 'ROLLBACK' ); $open = false; if ( false === $rolled ) $error->add( 'feuer_einsatz_media_register_rollback_unconfirmed', __( 'Das Zurückrollen der Fototransaktion konnte nicht bestätigt werden. Prüfen Sie die Datenbank vor einem erneuten Versuch.', 'feuer-einsatz' ) ); return $error; }
	private static function datetime( $value ): bool { if ( ! is_string( $value ) || 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})$/D', $value, $m ) ) return false; return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) && (int) $m[4] < 24 && (int) $m[5] < 60 && (int) $m[6] < 60; }
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_media_register_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
