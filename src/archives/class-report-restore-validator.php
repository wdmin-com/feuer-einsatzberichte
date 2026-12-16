<?php
/** Validates the full report payload before any future restore operation. */
namespace FeuerEinsatz\Archives;

use FeuerEinsatz\Reports\Report_Type;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Report_Restore_Validator {
	/** @return true|WP_Error */
	public function validate( array $record ) {
		$data = $record['data'] ?? null;
		$source_id = $record['source_id'] ?? null;
		if ( ! self::uuid( $record['uuid'] ?? null ) || ! is_int( $source_id ) || $source_id < 1 || ! is_array( $data ) ) return self::error( 'identity_invalid', 'Der archivierte Einsatz enthält keine gültige dauerhafte ID, Quell-ID oder Datenstruktur.' );
		$fields = array( 'report_number', 'title', 'slug', 'content', 'excerpt', 'status', 'author_source_id', 'author_login', 'password', 'date_local', 'modified_local', 'comment_status', 'ping_status', 'menu_order', 'trash_previous_status', 'desired_slug', 'date_gmt', 'modified_gmt', 'wordpress_post', 'wordpress_meta', 'private_place', 'street_geometry', 'public_place_mode', 'map_length_meters', 'map_radius_meters', 'event_date', 'category_uuids', 'organization_uuids' );
		$missing = array_diff( $fields, array_keys( $data ) );
		$unknown = array_diff( array_keys( $data ), $fields );
		if ( $missing || $unknown ) return new WP_Error( 'feuer_einsatz_report_restore_fields_incomplete', sprintf( __( 'Der archivierte Einsatz kann nicht vollständig geprüft werden. Fehlende Felder: %1$s. Unbekannte Felder: %2$s. Die Wiederherstellung wurde nicht begonnen.', 'feuer-einsatz' ), $missing ? implode( ', ', $missing ) : '–', $unknown ? implode( ', ', array_map( 'strval', $unknown ) ) : '–' ) );
		$number = $data['report_number'];
		if ( null !== $number && ( ! is_array( $number ) || count( $number ) !== 3 || ! is_string( $number['number'] ?? null ) || 1 !== preg_match( '/^[1-9][0-9]{0,19}$/D', $number['number'] ) || ! is_string( $number['report_uuid'] ?? null ) || 0 !== strcasecmp( $number['report_uuid'], $record['uuid'] ) || ! self::datetime( $number['created_at'] ?? null, false ) ) ) return self::field_error( 'report_number' );
		foreach ( array( 'title', 'slug', 'content', 'excerpt', 'password', 'author_login', 'comment_status', 'ping_status', 'trash_previous_status', 'desired_slug' ) as $field ) if ( ! is_string( $data[ $field ] ?? null ) ) return self::field_error( $field );
		if ( '' === trim( $data['title'] ) || ! in_array( $data['status'] ?? null, array( 'draft', 'pending', 'publish', 'private', 'future', 'trash' ), true ) || ! in_array( $data['comment_status'], array( 'open', 'closed' ), true ) || ! in_array( $data['ping_status'], array( 'open', 'closed' ), true ) || ! is_int( $data['author_source_id'] ?? null ) || $data['author_source_id'] < 0 || ! is_int( $data['menu_order'] ?? null ) ) return self::error( 'fields_invalid', 'Der archivierte Einsatz enthält einen ungültigen Titel, Status, Autor oder ungültige Veröffentlichungseinstellungen.' );
		foreach ( array( 'date_local', 'modified_local', 'date_gmt', 'modified_gmt' ) as $field ) if ( ! self::datetime( $data[ $field ] ?? null, str_ends_with( $field, '_gmt' ) ) ) return self::field_error( $field );
		$post = $data['wordpress_post'] ?? null;
		if ( ! is_array( $post ) || ! isset( $post['ID'] ) || (string) $source_id !== (string) $post['ID'] || ( $post['post_type'] ?? null ) !== Report_Type::NAME ) return self::error( 'post_incomplete', 'Die vollständigen WordPress-Felder des archivierten Einsatzes fehlen oder stimmen nicht mit seiner Identität überein. Das Archiv kann nicht verlustfrei automatisch übernommen werden.' );
		$post_fields = array( 'ID', 'post_author', 'post_date', 'post_date_gmt', 'post_content', 'post_title', 'post_excerpt', 'post_status', 'comment_status', 'ping_status', 'post_password', 'post_name', 'to_ping', 'pinged', 'post_modified', 'post_modified_gmt', 'post_content_filtered', 'post_parent', 'guid', 'menu_order', 'post_type', 'post_mime_type', 'comment_count' );
		$post_missing = array_diff( $post_fields, array_keys( $post ) );
		// WP_Post::to_array() can include runtime properties added by WordPress.
		// They remain in the archive and require explicit review during mapping.
		$post_optional = array( 'filter', 'ancestors', 'page_template', 'post_category', 'tags_input' );
		$post_unknown = array_diff( array_keys( $post ), array_merge( $post_fields, $post_optional ) );
		if ( $post_missing || $post_unknown ) return new WP_Error( 'feuer_einsatz_report_restore_post_fields_incomplete', sprintf( __( 'Die WordPress-Felder des archivierten Einsatzes können nicht vollständig geprüft werden. Fehlende Felder: %1$s. Unbekannte Felder: %2$s. Die Wiederherstellung wurde nicht begonnen.', 'feuer-einsatz' ), $post_missing ? implode( ', ', $post_missing ) : '–', $post_unknown ? implode( ', ', array_map( 'strval', $post_unknown ) ) : '–' ) );
		foreach ( array( 'to_ping', 'pinged', 'post_content_filtered', 'guid', 'post_mime_type' ) as $field ) if ( ! is_string( $post[ $field ] ?? null ) ) return self::field_error( $field );
		foreach ( array( 'post_parent', 'comment_count' ) as $field ) if ( ! isset( $post[ $field ] ) || ! is_scalar( $post[ $field ] ) || 1 !== preg_match( '/^(0|[1-9][0-9]*)$/D', (string) $post[ $field ] ) ) return self::field_error( $field );
		$mirrors = array( 'post_title' => 'title', 'post_name' => 'slug', 'post_content' => 'content', 'post_excerpt' => 'excerpt', 'post_status' => 'status', 'post_password' => 'password', 'post_date' => 'date_local', 'post_modified' => 'modified_local', 'post_date_gmt' => 'date_gmt', 'post_modified_gmt' => 'modified_gmt', 'comment_status' => 'comment_status', 'ping_status' => 'ping_status' );
		foreach ( $mirrors as $post_field => $field ) if ( ! is_string( $post[ $post_field ] ?? null ) || $post[ $post_field ] !== $data[ $field ] ) return self::field_error( $post_field );
		if ( ! isset( $post['post_author'], $post['menu_order'] ) || (string) $post['post_author'] !== (string) $data['author_source_id'] || (string) $post['menu_order'] !== (string) $data['menu_order'] ) return self::error( 'post_mismatch', 'Autoren-ID oder Reihenfolge der WordPress-Felder stimmen nicht mit den archivierten Einsatzdaten überein.' );
		$meta = $data['wordpress_meta'] ?? null;
		if ( ! is_array( $meta ) || ! array_is_list( $meta ) ) return self::error( 'meta_missing', 'Die vollständige WordPress-Metadatenliste des Einsatzes fehlt oder ist ungültig. Eine verlustfreie Übernahme ist nicht möglich.' );
		foreach ( $meta as $item ) {
			if ( ! is_array( $item ) || count( $item ) !== 2 || ! array_key_exists( 'meta_key', $item ) || ! array_key_exists( 'meta_value', $item ) || ( null !== $item['meta_key'] && ( ! is_string( $item['meta_key'] ) || 1 !== preg_match( '/^.{0,255}$/us', $item['meta_key'] ) ) ) || ( null !== $item['meta_value'] && ! is_string( $item['meta_value'] ) ) ) return self::error( 'meta_invalid', 'Eine WordPress-Metadatenzeile des archivierten Einsatzes ist unvollständig, enthält zusätzliche Felder oder ist ungültig. Die Wiederherstellung wurde nicht begonnen.' );
		}
		foreach ( array( 'category_uuids', 'organization_uuids' ) as $field ) {
			$list = $data[ $field ] ?? null;
			if ( ! is_array( $list ) || ! array_is_list( $list ) ) return self::field_error( $field );
			$seen = array();
			foreach ( $list as $uuid ) {
				if ( ! self::uuid( $uuid ) || isset( $seen[ strtolower( $uuid ) ] ) ) return self::field_error( $field );
				$seen[ strtolower( $uuid ) ] = true;
			}
		}
		return true;
	}
	private static function uuid( $value ): bool { return is_string( $value ) && 1 === preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/iD', $value ); }
	private static function datetime( $value, bool $allow_zero ): bool {
		if ( $allow_zero && '0000-00-00 00:00:00' === $value ) return true;
		if ( ! is_string( $value ) || 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})$/D', $value, $parts ) ) return false;
		return checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] ) && (int) $parts[4] < 24 && (int) $parts[5] < 60 && (int) $parts[6] < 60;
	}
	private static function field_error( string $field ): WP_Error { return new WP_Error( 'feuer_einsatz_report_restore_field_invalid', sprintf( __( 'Das archivierte Einsatzfeld %s fehlt, ist ungültig oder widerspricht einem anderen Feld. Die Wiederherstellung wurde nicht begonnen.', 'feuer-einsatz' ), $field ) ); }
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_report_restore_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
