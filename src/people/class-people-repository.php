<?php
/**
 * Local participant snapshots used when Mannschaft is unavailable.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\People;

use FeuerEinsatz\Infrastructure\Schema;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Owns local participant persistence, never the Mannschaft profile itself.
 */
final class People_Repository {
	/**
	 * Creates an independent participant without a Mannschaft source identity.
	 *
	 * @param array<string, mixed> $input Validated local fields.
	 * @return int|WP_Error
	 */
	public function create_local( array $input ) {
		global $wpdb;
		foreach ( array( 'first_name' => 150, 'last_name' => 150, 'job_title' => 191, 'rank_title' => 191 ) as $field => $limit ) {
			$value = $input[ $field ] ?? '';
			if ( ! is_scalar( $value ) || 1 !== preg_match( '/^.{0,' . $limit . '}$/us', sanitize_text_field( (string) $value ) ) ) {
				return new WP_Error( 'feuer_einsatz_local_person_field_invalid', sprintf( /* translators: 1: field name, 2: maximum characters */ __( 'Das Feld %1$s darf höchstens %2$d Zeichen enthalten. Kürzen Sie den Wert und speichern Sie erneut.', 'feuer-einsatz' ), $field, $limit ) );
			}
		}

		$first_name = self::text( $input['first_name'] ?? '', 150 );
		$last_name  = self::text( $input['last_name'] ?? '', 150 );
		if ( '' === trim( $first_name . $last_name ) ) {
			return new WP_Error( 'feuer_einsatz_local_person_name_required', __( 'Der lokale Teilnehmer braucht mindestens einen Vor- oder Nachnamen. Ergänzen Sie einen Namen und speichern Sie erneut.', 'feuer-einsatz' ) );
		}
		$now = current_time( 'mysql', true );
		if ( isset( $input['function_values'] ) && ! is_array( $input['function_values'] ) ) {
			return new WP_Error( 'feuer_einsatz_local_person_functions_invalid', __( 'Die Funktionen müssen als Liste übermittelt werden. Laden Sie das Formular neu und geben Sie eine Funktion pro Zeile ein.', 'feuer-einsatz' ) );
		}
		foreach ( $input['function_values'] ?? array() as $function ) {
			if ( ! is_scalar( $function ) || ( '' !== trim( (string) $function ) && ! Choice_Label::is_valid( sanitize_text_field( trim( (string) $function ) ) ) ) ) {
				return new WP_Error( 'feuer_einsatz_local_person_function_invalid', __( 'Eine Funktion ist ungültig oder länger als 191 Zeichen. Korrigieren Sie die Zeile und speichern Sie erneut.', 'feuer-einsatz' ) );
			}
		}
		$choices = self::choices( $input['function_values'] ?? array() );
		$inserted = $wpdb->insert(
			Schema::table_names()['people'],
			array(
				'uuid'             => wp_generate_uuid4(),
				'source_plugin'    => 'local',
				'source_id'        => null,
				'first_name'       => $first_name,
				'last_name'        => $last_name,
				'job_title'        => self::text( $input['job_title'] ?? '', 191 ),
				'rank_title'       => self::text( $input['rank_title'] ?? '', 191 ),
				'function_values'  => wp_json_encode( $choices ),
				'education_values' => '[]',
				'lehrgang_values'  => '[]',
				'profile_status'   => 'active',
				'source_hash'      => '',
				'created_at'       => $now,
				'updated_at'       => $now,
			)
		);
		if ( false === $inserted || (int) $wpdb->insert_id < 1 ) {
			return new WP_Error( 'feuer_einsatz_local_person_save_failed', __( 'Der lokale Teilnehmer konnte nicht in der Plugin-Datenbank angelegt werden. Prüfen Sie die Schreibrechte des Datenbankbenutzers und das WordPress-Serverprotokoll.', 'feuer-einsatz' ) );
		}

		return (int) $wpdb->insert_id;
	}

	/**
	 * Updates current local profile fields without changing assignment snapshots.
	 *
	 * @param int                  $person_id Local participant ID.
	 * @param array<string, mixed> $input Submitted fields.
	 * @return int|WP_Error
	 */
	public function update_local( int $person_id, array $input ) {
		global $wpdb;
		$existing = $this->find_by_id( $person_id );
		if ( is_wp_error( $existing ) ) {
			return $existing;
		}
		if ( ! is_array( $existing ) || 'local' !== $existing['source_plugin'] ) {
			return new WP_Error( 'feuer_einsatz_local_person_missing', __( 'Die lokale Teilnehmerkarte wurde nicht gefunden. Externe Mannschaft-Profile können hier nicht bearbeitet werden.', 'feuer-einsatz' ) );
		}
		foreach ( array( 'first_name' => 150, 'last_name' => 150, 'job_title' => 191, 'rank_title' => 191 ) as $field => $limit ) {
			if ( ! isset( $input[ $field ] ) || ! is_scalar( $input[ $field ] ) || 1 !== preg_match( '/^.{0,' . $limit . '}$/us', sanitize_text_field( (string) $input[ $field ] ) ) ) {
				return new WP_Error( 'feuer_einsatz_local_person_field_invalid', sprintf( /* translators: 1: field name, 2: maximum characters */ __( 'Das Feld %1$s darf höchstens %2$d Zeichen enthalten. Korrigieren Sie den Wert und speichern Sie erneut.', 'feuer-einsatz' ), $field, $limit ) );
			}
		}
		$first_name = self::text( $input['first_name'], 150 );
		$last_name = self::text( $input['last_name'], 150 );
		if ( '' === trim( $first_name . $last_name ) ) {
			return new WP_Error( 'feuer_einsatz_local_person_name_required', __( 'Die lokale Teilnehmerkarte braucht mindestens einen Vor- oder Nachnamen.', 'feuer-einsatz' ) );
		}
		if ( ! isset( $input['function_values'] ) || ! is_array( $input['function_values'] ) ) {
			return new WP_Error( 'feuer_einsatz_local_person_functions_invalid', __( 'Die Funktionen müssen als Liste übermittelt werden. Laden Sie das Formular neu und geben Sie eine Funktion pro Zeile ein.', 'feuer-einsatz' ) );
		}
		foreach ( $input['function_values'] as $function ) {
			if ( ! is_scalar( $function ) || ( '' !== trim( (string) $function ) && ! Choice_Label::is_valid( sanitize_text_field( trim( (string) $function ) ) ) ) ) {
				return new WP_Error( 'feuer_einsatz_local_person_function_invalid', __( 'Eine Funktion ist ungültig oder länger als 191 Zeichen. Korrigieren Sie die Zeile und speichern Sie erneut.', 'feuer-einsatz' ) );
			}
		}
		$updated = $wpdb->update( Schema::table_names()['people'], array( 'first_name' => $first_name, 'last_name' => $last_name, 'job_title' => self::text( $input['job_title'], 191 ), 'rank_title' => self::text( $input['rank_title'], 191 ), 'function_values' => wp_json_encode( self::choices( $input['function_values'] ) ), 'updated_at' => current_time( 'mysql', true ) ), array( 'id' => $person_id, 'source_plugin' => 'local' ) );
		if ( false === $updated ) {
			return new WP_Error( 'feuer_einsatz_local_person_update_failed', __( 'Die lokale Teilnehmerkarte konnte nicht gespeichert werden. Prüfen Sie die Schreibrechte der Plugin-Datenbank und das WordPress-Serverprotokoll.', 'feuer-einsatz' ) );
		}
		return $person_id;
	}

	/**
	 * Lists local participants independently of Mannschaft availability.
	 *
	 * @param int $after_id Last ID from the previous page.
	 * @param int $limit Maximum rows, capped at 100.
	 * @return array<int, array<string, mixed>>|WP_Error
	 */
	public function list_local( int $after_id = 0, int $limit = 50 ) {
		global $wpdb;
		$table = Schema::table_names()['people'];
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, first_name, last_name, job_title, profile_status FROM {$table} WHERE source_plugin = %s AND id > %d ORDER BY id ASC LIMIT %d", 'local', max( 0, $after_id ), max( 1, min( 100, $limit ) ) ), ARRAY_A );
		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
			return new WP_Error( 'feuer_einsatz_local_people_read_failed', __( 'Die lokalen Teilnehmer konnten nicht aus der Plugin-Datenbank gelesen werden. Prüfen Sie die Datenbankverbindung und das WordPress-Serverprotokoll.', 'feuer-einsatz' ) );
		}
		return $rows;
	}

	/**
	 * Archives or reactivates only a locally owned participant.
	 *
	 * @param int    $person_id Local participant ID.
	 * @param string $status active or archived.
	 * @return true|WP_Error
	 */
	public function set_local_status( int $person_id, string $status ) {
		global $wpdb;
		if ( $person_id < 1 || ! in_array( $status, array( 'active', 'archived' ), true ) ) {
			return new WP_Error( 'feuer_einsatz_local_person_status_invalid', __( 'Der Teilnehmerstatus ist ungültig. Laden Sie die Liste neu und versuchen Sie es erneut.', 'feuer-einsatz' ) );
		}
		$person = $this->find_by_id( $person_id );
		if ( is_wp_error( $person ) ) {
			return $person;
		}
		if ( ! $person || 'local' !== $person['source_plugin'] ) {
			return new WP_Error( 'feuer_einsatz_local_person_missing', __( 'Diese lokale Teilnehmerkarte wurde nicht gefunden. Externe Mannschaft-Profile können hier nicht geändert werden.', 'feuer-einsatz' ) );
		}
		$updated = $wpdb->update( Schema::table_names()['people'], array( 'profile_status' => $status, 'updated_at' => current_time( 'mysql', true ) ), array( 'id' => $person_id, 'source_plugin' => 'local' ) );
		if ( false === $updated ) {
			return new WP_Error( 'feuer_einsatz_local_person_status_save_failed', __( 'Der lokale Teilnehmerstatus konnte nicht gespeichert werden. Prüfen Sie die Schreibrechte der Plugin-Datenbank und das WordPress-Serverprotokoll.', 'feuer-einsatz' ) );
		}
		$verified = $this->find_by_id( $person_id );
		if ( is_wp_error( $verified ) ) {
			return $verified;
		}
		if ( ! is_array( $verified ) || $status !== ( $verified['profile_status'] ?? null ) ) {
			return new WP_Error( 'feuer_einsatz_local_person_status_unverified', __( 'Der neue Teilnehmerstatus konnte nach dem Speichern nicht bestätigt werden. Laden Sie die Liste neu und prüfen Sie den angezeigten Status.', 'feuer-einsatz' ) );
		}
		return true;
	}
	/**
	 * Finds a local participant by its stable internal ID.
	 *
	 * @param int $person_id Local participant ID.
	 * @return array<string, mixed>|WP_Error|null
	 */
	public function find_by_id( int $person_id ) {
		global $wpdb;

		if ( $person_id < 1 ) {
			return null;
		}

		$table = Schema::table_names()['people'];
		$row   = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d LIMIT 1", $person_id ),
			ARRAY_A
		);

		if ( '' !== $wpdb->last_error ) {
			return new WP_Error( 'feuer_einsatz_person_read_failed', __( 'Teilnehmerdaten konnten nicht aus der Plugin-Datenbank gelesen werden. Prüfen Sie, ob die Plugin-Tabellen vorhanden und erreichbar sind, und kontrollieren Sie das WordPress-Serverprotokoll.', 'feuer-einsatz' ) );
		}

		return is_array( $row ) ? self::hydrate( $row ) : null;
	}

	/**
	 * Finds a locally cached external participant.
	 *
	 * @param int $source_id Mannschaft profile ID.
	 * @return array<string, mixed>|WP_Error|null
	 */
	public function find_mannschaft( int $source_id ) {
		global $wpdb;

		if ( $source_id < 1 ) {
			return null;
		}

		$table = Schema::table_names()['people'];
		$row   = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE source_plugin = %s AND source_id = %d LIMIT 1",
				'mannschaft',
				$source_id
			),
			ARRAY_A
		);

		if ( '' !== $wpdb->last_error ) {
			return new WP_Error( 'feuer_einsatz_person_read_failed', __( 'Teilnehmerdaten konnten nicht aus der Plugin-Datenbank gelesen werden. Prüfen Sie, ob die Plugin-Tabellen vorhanden und erreichbar sind, und kontrollieren Sie das WordPress-Serverprotokoll.', 'feuer-einsatz' ) );
		}

		if ( ! is_array( $row ) ) {
			return null;
		}

		return self::hydrate( $row );
	}

	/**
	 * Lists active local snapshots for a future report assignment picker.
	 *
	 * The HTTP caller must check the capability to view participants.
	 *
	 * @param string $search Search term for name or job title.
	 * @param int    $limit Maximum rows, capped at 100.
	 * @param int    $after_id Last local ID from the previous page.
	 * @return array<int, array<string, mixed>>|WP_Error
	 */
	public function list_active( string $search = '', int $limit = 50, int $after_id = 0 ) {
		global $wpdb;

		$table    = Schema::table_names()['people'];
		$search   = self::text( $search, 100 );
		$limit    = max( 1, min( 100, $limit ) );
		$after_id = max( 0, $after_id );
		$columns  = 'id, source_plugin, source_id, first_name, last_name, job_title, rank_title, function_values, education_values, lehrgang_values, profile_status, last_synced_at';

		if ( '' === $search ) {
			$query = $wpdb->prepare(
				"SELECT {$columns} FROM {$table} WHERE profile_status = %s AND id > %d ORDER BY id ASC LIMIT %d",
				'active',
				$after_id,
				$limit
			);
		} else {
			$like  = '%' . $wpdb->esc_like( $search ) . '%';
			$query = $wpdb->prepare(
				"SELECT {$columns} FROM {$table} WHERE profile_status = %s AND id > %d AND (first_name LIKE %s OR last_name LIKE %s OR job_title LIKE %s) ORDER BY id ASC LIMIT %d",
				'active',
				$after_id,
				$like,
				$like,
				$like,
				$limit
			);
		}

		$rows = $wpdb->get_results( $query, ARRAY_A );

		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
			return new WP_Error( 'feuer_einsatz_people_list_failed', __( 'Die Teilnehmerliste konnte nicht aus der Plugin-Datenbank gelesen werden. Prüfen Sie, ob die Plugin-Tabellen vorhanden und erreichbar sind, und kontrollieren Sie das WordPress-Serverprotokoll.', 'feuer-einsatz' ) );
		}

		return array_map( array( self::class, 'hydrate' ), $rows );
	}

	/**
	 * Restores the stored choice arrays from JSON.
	 *
	 * @param array<string, mixed> $row Database row.
	 * @return array<string, mixed>
	 */
	private static function hydrate( array $row ): array {
		foreach ( array( 'function_values', 'education_values', 'lehrgang_values' ) as $field ) {
			$decoded       = json_decode( (string) ( $row[ $field ] ?? '' ), true );
			$row[ $field ] = is_array( $decoded ) ? $decoded : array();
		}

		return $row;
	}

	/**
	 * Saves a minimal profile snapshot without touching historical assignments.
	 *
	 * @param array<string, mixed> $profile Normalized Mannschaft profile.
	 * @return int|WP_Error Local participant ID.
	 */
	public function upsert_mannschaft( array $profile ) {
		global $wpdb;

		$source_id = absint( $profile['source_id'] ?? 0 );

		if ( $source_id < 1 || 'mannschaft' !== ( $profile['source_plugin'] ?? null ) ) {
			return new WP_Error( 'feuer_einsatz_person_invalid', __( 'Ungültige Teilnehmerdaten.', 'feuer-einsatz' ) );
		}

		$existing = $this->find_mannschaft( $source_id );
		if ( is_wp_error( $existing ) ) {
			return $existing;
		}
		$now      = current_time( 'mysql', true );
		$status   = sanitize_key( (string) ( $profile['profile_status'] ?? 'inactive' ) );

		if ( ! in_array( $status, array( 'active', 'archived', 'inactive' ), true ) ) {
			return new WP_Error( 'feuer_einsatz_person_status_invalid', __( 'Ungültiger Profilstatus.', 'feuer-einsatz' ) );
		}

		$data = array(
			'first_name'       => self::text( $profile['first_name'] ?? '', 150 ),
			'last_name'        => self::text( $profile['last_name'] ?? '', 150 ),
			'job_title'        => self::text( $profile['job_title'] ?? '', 191 ),
			'rank_title'       => self::text( $profile['rank_title'] ?? '', 191 ),
			'function_values'  => wp_json_encode( self::choices( $profile['function_values'] ?? array() ) ),
			'education_values' => wp_json_encode( self::choices( $profile['education_values'] ?? array() ) ),
			'lehrgang_values'  => wp_json_encode( self::choices( $profile['lehrgang_values'] ?? array() ) ),
			'profile_status'   => $status,
			'source_hash'      => (string) ( $profile['source_hash'] ?? '' ),
			'last_synced_at'   => $now,
			'updated_at'       => $now,
		);

		if ( ! preg_match( '/^[a-f0-9]{64}$/D', $data['source_hash'] ) ) {
			return new WP_Error( 'feuer_einsatz_person_hash_invalid', __( 'Ungültiger Profilprüfwert.', 'feuer-einsatz' ) );
		}

		$table = Schema::table_names()['people'];

		if ( $existing ) {
			$updated = $wpdb->update( $table, $data, array( 'id' => (int) $existing['id'] ) );
			return false === $updated ? new WP_Error( 'feuer_einsatz_person_save_failed', __( 'Das Teilnehmerprofil konnte nicht in der Plugin-Datenbank gespeichert werden. Prüfen Sie die Schreibrechte des Datenbankbenutzers und das WordPress-Serverprotokoll.', 'feuer-einsatz' ) ) : (int) $existing['id'];
		}

		$data['uuid']          = wp_generate_uuid4();
		$data['source_plugin'] = 'mannschaft';
		$data['source_id']     = $source_id;
		$data['created_at']    = $now;

		if ( false === $wpdb->insert( $table, $data ) ) {
			$existing = $this->find_mannschaft( $source_id );
			if ( is_wp_error( $existing ) ) {
				return $existing;
			}
			return $existing ? $this->upsert_mannschaft( $profile ) : new WP_Error( 'feuer_einsatz_person_save_failed', __( 'Das Teilnehmerprofil konnte nicht in der Plugin-Datenbank angelegt werden. Prüfen Sie die Schreibrechte des Datenbankbenutzers und das WordPress-Serverprotokoll.', 'feuer-einsatz' ) );
		}

		return (int) $wpdb->insert_id;
	}

	/**
	 * Marks a removed external profile without deleting the local snapshot.
	 *
	 * @param int $source_id Mannschaft profile ID.
	 * @return bool|WP_Error
	 */
	public function mark_mannschaft_missing( int $source_id ) {
		global $wpdb;

		$existing = $this->find_mannschaft( $source_id );
		if ( is_wp_error( $existing ) ) {
			return $existing;
		}

		if ( ! $existing ) {
			return true;
		}

		$updated = $wpdb->update(
			Schema::table_names()['people'],
			array(
				'profile_status' => 'missing',
				'updated_at'     => current_time( 'mysql', true ),
			),
			array( 'id' => (int) $existing['id'] )
		);

		return false === $updated ? new WP_Error( 'feuer_einsatz_person_save_failed', __( 'Der Status des entfernten Teilnehmerprofils konnte nicht in der Plugin-Datenbank gespeichert werden. Prüfen Sie die Schreibrechte des Datenbankbenutzers und das WordPress-Serverprotokoll.', 'feuer-einsatz' ) ) : true;
	}

	/**
	 * Limits a stored text field to its database column width.
	 *
	 * @param mixed $value Input value.
	 * @param int   $limit Maximum characters.
	 * @return string
	 */
	private static function text( $value, int $limit ): string {
		$clean = is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '';
		if ( preg_match( '/^(.{0,' . $limit . '})/us', $clean, $matches ) ) {
			return $matches[1];
		}

		return '';
	}

	/**
	 * Normalizes a profile choice list before storing its JSON snapshot.
	 *
	 * @param mixed $values Input choices.
	 * @return array<int, string>
	 */
	private static function choices( $values ): array {
		if ( ! is_array( $values ) ) {
			return array();
		}

		$out = array();
		foreach ( $values as $value ) {
			$label = self::text( $value, 191 );
			if ( '' !== $label ) {
				$out[] = $label;
			}
		}

		return array_values( array_unique( $out ) );
	}
}
