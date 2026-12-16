<?php
/** Validates a complete portable WordPress comment before restore planning. */
namespace FeuerEinsatz\Archives;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Archive_Comment_Validator {
	/** @return true|WP_Error */
	public function validate( array $record ) {
		$id = $record['source_id'] ?? null; $data = $record['data'] ?? null;
		if ( ! is_int( $id ) || $id < 1 || ! self::uuid( $record['uuid'] ?? null ) || ! is_array( $data ) || array_diff( array_keys( $data ), array( 'report_uuid', 'wordpress_comment', 'wordpress_meta', 'author_login' ) ) || count( $data ) !== 4 || ! self::uuid( $data['report_uuid'] ?? null ) || ! is_string( $data['author_login'] ?? null ) ) return self::error( 'Die archivierte Kommentaridentität, Einsatzzuordnung oder Datenstruktur ist ungültig. Es wurde nichts wiederhergestellt.' );
		$row = $data['wordpress_comment'];
		$fields = array( 'comment_ID', 'comment_post_ID', 'comment_author', 'comment_author_email', 'comment_author_url', 'comment_author_IP', 'comment_date', 'comment_date_gmt', 'comment_content', 'comment_karma', 'comment_approved', 'comment_agent', 'comment_type', 'comment_parent', 'user_id' );
		if ( ! is_array( $row ) || array_diff( $fields, array_keys( $row ) ) || array_diff( array_keys( $row ), $fields ) || (string) $id !== (string) $row['comment_ID'] ) return self::error( 'Die WordPress-Felder des archivierten Kommentars sind unvollständig, unbekannt oder widersprüchlich. Es wurde nichts wiederhergestellt.' );
		foreach ( $fields as $field ) if ( ! is_string( $row[$field] ) && ! is_int( $row[$field] ) ) return self::error( 'Ein WordPress-Feld des archivierten Kommentars hat einen ungültigen Datentyp. Es wurde nichts wiederhergestellt.' );
		foreach ( array( 'comment_ID', 'comment_post_ID', 'comment_parent', 'user_id' ) as $field ) if ( 1 !== preg_match( '/^(0|[1-9][0-9]{0,19})$/D', (string) $row[$field] ) ) return self::error( 'Eine ID des archivierten Kommentars ist ungültig. Es wurde nichts wiederhergestellt.' );
		if ( '0' === (string) $row['comment_post_ID'] || (string) $row['comment_parent'] === (string) $id || ( '0' === (string) $row['user_id'] && '' !== $data['author_login'] ) || ( '0' !== (string) $row['user_id'] && '' === $data['author_login'] ) ) return self::error( 'Beitrags-, Eltern- oder Autorenreferenz des archivierten Kommentars ist ungültig. Es wurde nichts wiederhergestellt.' );
		$meta = $data['wordpress_meta']; if ( ! is_array( $meta ) || ! array_is_list( $meta ) ) return self::error( 'Die vollständige Metadatenliste des archivierten Kommentars fehlt. Es wurde nichts wiederhergestellt.' );
		foreach ( $meta as $item ) if ( ! is_array( $item ) || count( $item ) !== 2 || ! array_key_exists( 'meta_key', $item ) || ! array_key_exists( 'meta_value', $item ) || ( null !== $item['meta_key'] && ! is_string( $item['meta_key'] ) ) || ( null !== $item['meta_value'] && ! is_string( $item['meta_value'] ) ) ) return self::error( 'Eine Metadatenzeile des archivierten Kommentars ist unvollständig oder ungültig. Es wurde nichts wiederhergestellt.' );
		return true;
	}
	private static function uuid( $value ): bool { return is_string( $value ) && 1 === preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/iD', $value ); }
	private static function error( string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_archive_comment_invalid', __( $message, 'feuer-einsatz' ) ); }
}
