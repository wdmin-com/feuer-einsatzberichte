<?php
/** Read-only matching of participating organizations by portable identity. */
namespace FeuerEinsatz\Archives;

use FeuerEinsatz\Infrastructure\Schema;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Organization_Match_Planner {
	/** @return array<string, mixed>|WP_Error */
	public function plan_record( array $record ) {
		global $wpdb;
		$uuid = $record['uuid'] ?? null;
		$data = $record['data'] ?? null;
		if ( is_array( $data ) ) {
			$fields = array( 'name', 'color', 'post_link', 'is_archived', 'sort_order', 'created_at', 'updated_at' );
			$missing = array_diff( $fields, array_keys( $data ) );
			$unknown = array_diff( array_keys( $data ), $fields );
			if ( $missing || $unknown ) return new WP_Error( 'feuer_einsatz_archive_organization_fields_incomplete', sprintf( __( 'Die archivierte Organisation kann nicht vollständig verglichen werden. Fehlende Felder: %1$s. Unbekannte Felder: %2$s. Der Importplan wurde gestoppt.', 'feuer-einsatz' ), $missing ? implode( ', ', $missing ) : '–', $unknown ? implode( ', ', array_map( 'strval', $unknown ) ) : '–' ) );
		}
		if ( ! is_string( $uuid ) || 1 !== preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/iD', $uuid ) || ! is_array( $data ) || ! is_string( $data['name'] ?? null ) || ! preg_match( '/^.{1,100}$/us', trim( $data['name'] ) ) || ! is_string( $data['color'] ?? null ) || ! preg_match( '/^#(?:[a-f0-9]{3}|[a-f0-9]{6})$/iD', $data['color'] ) || ! is_string( $data['post_link'] ?? null ) || ! is_scalar( $data['is_archived'] ?? null ) || ! in_array( (string) $data['is_archived'], array( '0', '1' ), true ) || ! is_scalar( $data['sort_order'] ?? null ) || ! preg_match( '/^-?[0-9]+$/D', (string) $data['sort_order'] ) || (int) $data['sort_order'] < -100000 || (int) $data['sort_order'] > 100000 ) {
			return new WP_Error( 'feuer_einsatz_archive_organization_invalid', __( 'Eine archivierte Organisation enthält eine ungültige UUID, Bezeichnung, Farbe oder Einstellung. Der Importplan wurde gestoppt.', 'feuer-einsatz' ) );
		}
		if ( ! preg_match( '/^.{0,255}$/us', $data['post_link'] ) || ( '' !== trim( $data['post_link'] ) && '' === esc_url_raw( $data['post_link'], array( 'http', 'https' ) ) ) ) {
			return new WP_Error( 'feuer_einsatz_archive_organization_link_invalid', __( 'Eine archivierte Organisation enthält keinen gültigen HTTP- oder HTTPS-Link. Korrigieren Sie den Link vor der Übernahme.', 'feuer-einsatz' ) );
		}
		$table = Schema::table_names()['organizations'];
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, uuid, name, color, post_link, is_archived, sort_order, created_at, updated_at FROM {$table} WHERE uuid = %s LIMIT 1", $uuid ), ARRAY_A );
		if ( '' !== $wpdb->last_error ) return new WP_Error( 'feuer_einsatz_archive_organization_read_failed', __( 'Die bestehende Organisation konnte nicht verglichen werden. Prüfen Sie die Datenbank und das Serverprotokoll.', 'feuer-einsatz' ) );
		if ( ! is_array( $row ) ) return array( 'action' => 'create', 'uuid' => $uuid, 'source_name' => $data['name'] );
		$same = $row['name'] === $data['name'] && 0 === strcasecmp( $row['color'], $data['color'] ) && $row['post_link'] === $data['post_link'] && (int) $row['is_archived'] === (int) $data['is_archived'] && (int) $row['sort_order'] === (int) $data['sort_order'] && ( ! array_key_exists( 'created_at', $data ) || ( $row['created_at'] ?? null ) === $data['created_at'] ) && ( ! array_key_exists( 'updated_at', $data ) || ( $row['updated_at'] ?? null ) === $data['updated_at'] );
		return array( 'action' => $same ? 'skip_identical' : 'conflict_local_change', 'uuid' => $uuid, 'source_name' => $data['name'], 'local_id' => (int) $row['id'], 'local' => $row );
	}
}
