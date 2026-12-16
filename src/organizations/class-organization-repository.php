<?php
/**
 * Persistence for local fire service organizations.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Organizations;

use FeuerEinsatz\Infrastructure\Schema;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads and writes only the organizations table owned by this plugin.
 */
final class Organization_Repository {
	/**
	 * Returns organizations ordered for admin selectors.
	 *
	 * @param bool $active_only Include active records only.
	 * @return array<int, array<string, mixed>>|WP_Error
	 */
	public function list_all( bool $active_only = false ) {
		global $wpdb;

		$table = Schema::table_names()['organizations'];
		$where = $active_only ? ' WHERE is_archived = 0' : '';
		$rows  = $wpdb->get_results( "SELECT id, uuid, name, color, post_link, is_archived, sort_order FROM {$table}{$where} ORDER BY is_archived ASC, sort_order ASC, name ASC", ARRAY_A );
		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
			return new WP_Error( 'feuer_einsatz_organizations_read_failed', __( 'Die Organisationen konnten nicht aus der Plugin-Datenbank geladen werden. Prüfen Sie, ob die Organisationstabelle vorhanden und erreichbar ist, und kontrollieren Sie das WordPress-Serverprotokoll.', 'feuer-einsatz' ) );
		}

		return $rows;
	}

	/**
	 * Finds one organization by its local ID.
	 *
	 * @param int $organization_id Organization ID.
	 * @return array<string, mixed>|WP_Error|null
	 */
	public function find( int $organization_id ) {
		global $wpdb;

		$table = Schema::table_names()['organizations'];
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT id, uuid, name, color, post_link, is_archived, sort_order FROM {$table} WHERE id = %d LIMIT 1", $organization_id ), ARRAY_A );
		if ( '' !== $wpdb->last_error ) {
			return new WP_Error( 'feuer_einsatz_organization_read_failed', __( 'Die Organisation konnte nicht aus der Plugin-Datenbank geladen werden. Prüfen Sie, ob die Organisationstabelle vorhanden und erreichbar ist, und kontrollieren Sie das WordPress-Serverprotokoll.', 'feuer-einsatz' ) );
		}

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Inserts or updates an organization.
	 *
	 * @param int                  $organization_id Existing ID or zero.
	 * @param array<string, mixed> $data Normalized fields.
	 * @return int|WP_Error
	 */
	public function save( int $organization_id, array $data ) {
		global $wpdb;

		$table = Schema::table_names()['organizations'];
		$now   = current_time( 'mysql', true );
		if ( $organization_id > 0 ) {
			$updated = $wpdb->update(
				$table,
				array(
					'name'       => $data['name'],
					'color'      => $data['color'],
					'post_link'  => $data['post_link'],
					'is_archived' => $data['is_archived'],
					'sort_order' => $data['sort_order'],
					'updated_at' => $now,
				),
				array( 'id' => $organization_id )
			);
			if ( false === $updated ) {
				return new WP_Error( 'feuer_einsatz_organization_save_failed', __( 'Die Änderungen an der Organisation konnten nicht in der Plugin-Datenbank gespeichert werden. Prüfen Sie die Schreibrechte des Datenbankbenutzers und das WordPress-Serverprotokoll.', 'feuer-einsatz' ) );
			}
			return $organization_id;
		}

		$inserted = $wpdb->insert(
			$table,
			array(
				'uuid'       => wp_generate_uuid4(),
				'name'       => $data['name'],
				'color'      => $data['color'],
				'post_link'  => $data['post_link'],
				'is_archived' => $data['is_archived'],
				'sort_order' => $data['sort_order'],
				'created_at' => $now,
				'updated_at' => $now,
			)
		);

		return false === $inserted
			? new WP_Error( 'feuer_einsatz_organization_save_failed', __( 'Die Organisation konnte nicht in der Plugin-Datenbank angelegt werden. Prüfen Sie die Schreibrechte des Datenbankbenutzers und das WordPress-Serverprotokoll.', 'feuer-einsatz' ) )
			: (int) $wpdb->insert_id;
	}
}
