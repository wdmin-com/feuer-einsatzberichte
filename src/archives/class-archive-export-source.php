<?php
/**
 * Bounded, identity-aware reads of plugin-owned data for portable exports.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Archives;

use FeuerEinsatz\Infrastructure\Schema;
use FeuerEinsatz\People\Assignment_Identity;
use FeuerEinsatz\Reports\Category_Identity;
use FeuerEinsatz\Reports\Category_Taxonomy;
use FeuerEinsatz\Reports\Report_Identity;
use FeuerEinsatz\Reports\Report_Type;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Archive_Export_Source {
	public const KINDS = array( 'categories', 'people', 'organizations', 'reports', 'assignments', 'media_records', 'settings', 'number_reservations' );

	/** @return int|WP_Error */
	public function count( string $kind ) {
		global $wpdb;
		if ( ! in_array( $kind, self::KINDS, true ) ) {
			return self::error( 'count_kind_invalid', 'Der Datentyp für die Zählung des Archivexports ist ungültig.' );
		}
		if ( 'settings' === $kind ) {
			return 1;
		}
		if ( 'number_reservations' === $kind ) return ( new Report_Number_Reservations_Source() )->count_for_job();
		$tables = Schema::table_names();
		if ( 'categories' === $kind ) {
			$query = $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->term_taxonomy} WHERE taxonomy = %s", Category_Taxonomy::NAME );
		} elseif ( 'reports' === $kind ) {
			$query = $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_status <> 'auto-draft'", Report_Type::NAME );
		} else {
			$table = $tables[ 'media_records' === $kind ? 'media' : $kind ];
			$query = "SELECT COUNT(*) FROM {$table}";
		}
		$count = $wpdb->get_var( $query );
		return '' !== $wpdb->last_error || null === $count ? self::error( 'count_failed', 'Die Anzahl einer Datensektion für den Archivexport konnte nicht ermittelt werden. Prüfen Sie die Datenbankverbindung und das Serverprotokoll.' ) : (int) $count;
	}

	/** @return array<int, array<string, mixed>>|WP_Error */
	public function batch( string $kind, int $after_id, int $limit = 25 ) {
		global $wpdb;
		if ( ! in_array( $kind, self::KINDS, true ) || $after_id < 0 || $limit < 1 || $limit > 25 ) {
			return self::error( 'batch_invalid', 'Typ, Startposition oder Portionsgröße des Archivexports ist ungültig. Die Aufgabe wurde gestoppt.' );
		}
		if ( 'settings' === $kind ) {
			return $after_id > 0 ? array() : $this->settings_record();
		}
		if ( 'number_reservations' === $kind ) {
			$rows = ( new Report_Number_Reservations_Source() )->batch_for_job( (string) $after_id, $limit );
			if ( is_wp_error( $rows ) ) return $rows;
			$records = array(); $max = (string) PHP_INT_MAX;
			foreach ( $rows as $row ) {
				$number = $row['number'];
				if ( strlen( $number ) > strlen( $max ) || ( strlen( $number ) === strlen( $max ) && strcmp( $number, $max ) > 0 ) ) return self::error( 'number_cursor_range', 'Eine reservierte Einsatznummer überschreitet den unterstützten Export-Cursor. Der Archivexport wurde gestoppt; keine Nummer wurde ausgelassen.' );
				$records[] = array( 'source_id' => (int) $number, 'uuid' => $row['report_uuid'], 'data' => $row );
			}
			return $records;
		}
		$tables = Schema::table_names();
		if ( 'categories' === $kind ) {
			$query = $wpdb->prepare( "SELECT t.term_id AS id FROM {$wpdb->terms} t INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id WHERE tt.taxonomy = %s AND t.term_id > %d ORDER BY t.term_id ASC LIMIT %d", Category_Taxonomy::NAME, $after_id, $limit );
		} elseif ( 'reports' === $kind ) {
			$query = $wpdb->prepare( "SELECT ID AS id FROM {$wpdb->posts} WHERE ID > %d AND post_type = %s AND post_status <> 'auto-draft' ORDER BY ID ASC LIMIT %d", $after_id, Report_Type::NAME, $limit );
		} else {
			$table = $tables[ $kind === 'media_records' ? 'media' : $kind ];
			$query = $wpdb->prepare( "SELECT * FROM {$table} WHERE id > %d ORDER BY id ASC LIMIT %d", $after_id, $limit );
		}
		$rows = $wpdb->get_results( $query, ARRAY_A );
		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
			return self::error( 'batch_read_failed', 'Eine Datenportion für den Archivexport konnte nicht gelesen werden. Prüfen Sie die WordPress- und Plugin-Datenbank sowie das Serverprotokoll.' );
		}
		$records = array();
		foreach ( $rows as $row ) {
			$record = match ( $kind ) {
				'categories' => $this->category( (int) $row['id'] ),
				'people' => $this->simple_row( $row, array( 'source_plugin', 'source_id', 'first_name', 'last_name', 'job_title', 'rank_title', 'function_values', 'education_values', 'lehrgang_values', 'profile_status', 'source_hash', 'last_synced_at', 'created_at', 'updated_at' ) ),
				'organizations' => $this->simple_row( $row, array( 'name', 'color', 'post_link', 'is_archived', 'sort_order', 'created_at', 'updated_at' ) ),
				'reports' => $this->report( (int) $row['id'] ),
				'assignments' => $this->assignment( $row ),
				'media_records' => $this->media_record( $row ),
		};
			if ( is_wp_error( $record ) ) {
				return $record;
			}
			$records[] = $record;
		}
		return $records;
	}

	/** @return array<string, mixed>|WP_Error */
	private function category( int $term_id ) {
		global $wpdb;
		$term = get_term( $term_id, Category_Taxonomy::NAME );
		if ( is_wp_error( $term ) ) {
			return $term;
		}
		if ( ! $term instanceof \WP_Term ) {
			return self::error( 'category_missing', 'Eine Einsatzkategorie verschwand während des Exports. Starten Sie den Export nach Prüfung der Kategorien erneut.' );
		}
		$identity = new Category_Identity();
		$uuid = $identity->ensure( $term_id );
		if ( is_wp_error( $uuid ) ) {
			return $uuid;
		}
		$identity_rows = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->termmeta} WHERE term_id = %d AND meta_key = %s", $term_id, Category_Identity::META_KEY ) );
		if ( '' !== $wpdb->last_error || null === $identity_rows ) {
			return self::error( 'category_uuid_check_failed', 'Die Kategorie-Metadaten konnten nicht auf mehrfache dauerhafte IDs geprüft werden. Der Export wurde gestoppt; prüfen Sie die WordPress-Datenbank.' );
		}
		if ( 1 !== (int) $identity_rows ) {
			return new WP_Error( 'feuer_einsatz_archive_export_category_uuid_ambiguous', sprintf( __( 'Die Einsatzkategorie %d besitzt mehrere oder keine gespeicherten dauerhaften IDs. Prüfen und korrigieren Sie ihre Metadaten vor dem Export.', 'feuer-einsatz' ), $term_id ) );
		}
		$duplicates = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT term_id) FROM {$wpdb->termmeta} WHERE meta_key = %s AND LOWER(meta_value) = %s", Category_Identity::META_KEY, strtolower( $uuid ) ) );
		if ( '' !== $wpdb->last_error || null === $duplicates ) {
			return self::error( 'category_uuid_check_failed', 'Die Eindeutigkeit einer Kategorie-UUID konnte nicht geprüft werden. Der Export wurde gestoppt; prüfen Sie die WordPress-Datenbank.' );
		}
		if ( 1 !== (int) $duplicates ) {
			return new WP_Error( 'feuer_einsatz_archive_export_category_uuid_duplicate', sprintf( __( 'Die dauerhafte ID der Einsatzkategorie %d ist nicht eindeutig. Prüfen Sie die Kategorie-Metadaten und korrigieren Sie den Konflikt vor dem Export.', 'feuer-einsatz' ), $term_id ) );
		}
		$parent_uuid = '';
		if ( (int) $term->parent > 0 ) {
			$parent_uuid = $identity->ensure( (int) $term->parent );
			if ( is_wp_error( $parent_uuid ) ) {
				return $parent_uuid;
			}
		}
		return array( 'source_id' => $term_id, 'uuid' => $uuid, 'data' => array( 'taxonomy' => Category_Taxonomy::NAME, 'slug' => (string) $term->slug, 'name' => (string) $term->name, 'description' => (string) $term->description, 'parent_uuid' => $parent_uuid ) );
	}

	/** @return array<string, mixed>|WP_Error */
	private function simple_row( array $row, array $fields ) {
		if ( ! self::valid_uuid( $row['uuid'] ?? null ) ) {
			return self::error( 'entity_uuid_invalid', 'Ein Teilnehmer oder eine beteiligte Organisation hat keine gültige dauerhafte UUID. Prüfen Sie die Plugin-Datenbank vor dem Export.' );
		}
		$data = array();
		foreach ( $fields as $field ) {
			$data[ $field ] = $row[ $field ] ?? null;
		}
		return array( 'source_id' => (int) $row['id'], 'uuid' => $row['uuid'], 'data' => $data );
	}

	/** @return array<string, mixed>|WP_Error */
	private function report( int $report_id ) {
		global $wpdb;
		$post = get_post( $report_id );
		if ( ! $post instanceof \WP_Post || Report_Type::NAME !== $post->post_type ) {
			return self::error( 'report_missing', 'Ein Einsatzbericht verschwand während des Exports. Starten Sie den Export nach Prüfung der Berichte erneut.' );
		}
		$uuid = ( new Report_Identity() )->ensure( $report_id );
		if ( is_wp_error( $uuid ) ) {
			return $uuid;
		}
		$term_ids = wp_get_object_terms( $report_id, Category_Taxonomy::NAME, array( 'fields' => 'ids' ) );
		if ( is_wp_error( $term_ids ) ) {
			return $term_ids;
		}
		$category_uuids = array();
		foreach ( $term_ids as $term_id ) {
			$category_uuid = ( new Category_Identity() )->ensure( (int) $term_id );
			if ( is_wp_error( $category_uuid ) ) {
				return $category_uuid;
			}
			$category_uuids[] = $category_uuid;
		}
		$organization_uuids = array();
		$organization_ids = get_post_meta( $report_id, '_feuer_einsatz_organization_ids', true );
		foreach ( is_array( $organization_ids ) ? $organization_ids : array() as $organization_id ) {
			$id = absint( $organization_id );
			$organization_uuid = $wpdb->get_var( $wpdb->prepare( 'SELECT uuid FROM ' . Schema::table_names()['organizations'] . ' WHERE id = %d LIMIT 1', $id ) );
			if ( '' !== $wpdb->last_error || ! self::valid_uuid( $organization_uuid ) ) {
				return self::error( 'report_organization_missing', 'Ein Einsatzbericht verweist auf eine beteiligte Organisation ohne gültige UUID. Korrigieren Sie die Zuordnung vor dem Export.' );
			}
			$organization_uuids[] = $organization_uuid;
		}
		$wordpress_meta = $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key NOT IN (%s, %s, %s) ORDER BY meta_id ASC", $report_id, '_feuer_einsatz_remote_files', '_feuer_einsatz_calendar', '_edit_lock' ), ARRAY_A );
		if ( '' !== $wpdb->last_error || ! is_array( $wordpress_meta ) ) return self::error( 'report_meta_read_failed', 'Die WordPress-Metadaten eines Einsatzberichts konnten nicht vollständig gelesen werden. Der Export wurde gestoppt; prüfen Sie Datenbankverbindung und Serverprotokoll.' );
		$number_row = $wpdb->get_row( $wpdb->prepare( 'SELECT number, report_uuid, created_at FROM ' . Schema::table_names()['report_numbers'] . ' WHERE post_id = %d', $report_id ), ARRAY_A );
		if ( '' !== $wpdb->last_error ) return self::error( 'report_number_read_failed', 'Die dauerhafte Einsatznummer konnte für den Archivexport nicht gelesen werden. Prüfen Sie die Nummerntabelle und das Serverprotokoll.' );
		if ( is_array( $number_row ) && ( ! is_string( $number_row['report_uuid'] ?? null ) || 0 !== strcasecmp( $uuid, $number_row['report_uuid'] ) || 1 !== preg_match( '/^[1-9][0-9]{0,19}$/D', (string) ( $number_row['number'] ?? '' ) ) ) ) return self::error( 'report_number_conflict', 'Die dauerhafte Einsatznummer widerspricht der Identität des Einsatzes. Prüfen Sie die Nummerntabelle vor dem Export.' );
		$author = (int) $post->post_author > 0 ? get_userdata( (int) $post->post_author ) : false;
		return array( 'source_id' => $report_id, 'uuid' => $uuid, 'data' => array( 'report_number' => $number_row, 'title' => $post->post_title, 'slug' => $post->post_name, 'content' => $post->post_content, 'excerpt' => $post->post_excerpt, 'status' => $post->post_status, 'author_source_id' => (int) $post->post_author, 'author_login' => $author instanceof \WP_User ? (string) $author->user_login : '', 'password' => $post->post_password, 'date_local' => $post->post_date, 'modified_local' => $post->post_modified, 'comment_status' => $post->comment_status, 'ping_status' => $post->ping_status, 'menu_order' => (int) $post->menu_order, 'trash_previous_status' => 'trash' === $post->post_status ? get_post_meta( $report_id, '_wp_trash_meta_status', true ) : '', 'desired_slug' => get_post_meta( $report_id, '_wp_desired_post_slug', true ), 'date_gmt' => $post->post_date_gmt, 'modified_gmt' => $post->post_modified_gmt, 'wordpress_post' => $post->to_array(), 'wordpress_meta' => $wordpress_meta, 'private_place' => get_post_meta( $report_id, '_feuer_einsatz_private_place', true ), 'street_geometry' => get_post_meta( $report_id, '_feuer_einsatz_street_geometry_v1', true ), 'public_place_mode' => get_post_meta( $report_id, '_feuer_einsatz_public_place_mode', true ), 'map_length_meters' => get_post_meta( $report_id, '_feuer_einsatz_map_length_meters', true ), 'map_radius_meters' => get_post_meta( $report_id, '_feuer_einsatz_map_radius_meters', true ), 'event_date' => get_post_meta( $report_id, '_feuer_einsatz_event_date', true ), 'category_uuids' => $category_uuids, 'organization_uuids' => $organization_uuids ) );
	}

	/** @return array<string, mixed>|WP_Error */
	private function assignment( array $row ) {
		global $wpdb;
		$uuid = ( new Assignment_Identity() )->ensure( (int) $row['id'] );
		if ( is_wp_error( $uuid ) ) {
			return $uuid;
		}
		$report_uuid = $this->referenced_report_uuid( (int) $row['report_id'] );
		if ( is_wp_error( $report_uuid ) ) {
			return $report_uuid;
		}
		$person_uuid = $wpdb->get_var( $wpdb->prepare( 'SELECT uuid FROM ' . Schema::table_names()['people'] . ' WHERE id = %d LIMIT 1', (int) $row['person_id'] ) );
		if ( '' !== $wpdb->last_error || ! self::valid_uuid( $person_uuid ) ) {
			return self::error( 'assignment_person_missing', 'Eine historische Teilnehmerzuordnung verweist auf eine Person ohne gültige UUID. Korrigieren Sie die Plugin-Daten vor dem Export.' );
		}
		return array( 'source_id' => (int) $row['id'], 'uuid' => $uuid, 'data' => array( 'report_uuid' => $report_uuid, 'person_uuid' => $person_uuid, 'function_label' => $row['function_label'], 'person_name_snapshot' => $row['person_name_snapshot'], 'created_at' => $row['created_at'] ) );
	}

	/** @return array<string, mixed>|WP_Error */
	private function media_record( array $row ) {
		if ( ! self::valid_uuid( $row['uuid'] ?? null ) ) {
			return self::error( 'media_uuid_invalid', 'Ein Medienobjekt hat keine gültige UUID. Prüfen Sie die Plugin-Datenbank vor dem Export.' );
		}
		$report_uuid = $this->referenced_report_uuid( (int) $row['report_id'] );
		if ( is_wp_error( $report_uuid ) ) {
			return $report_uuid;
		}
		$extension = strtolower( pathinfo( (string) $row['original_path'], PATHINFO_EXTENSION ) );
		if ( ! in_array( $extension, array( 'jpg', 'jpeg', 'png', 'webp' ), true ) || 'ready' !== $row['status'] ) {
			return self::error( 'media_state_invalid', 'Ein Medienobjekt ist nicht bereit oder besitzt ein unbekanntes Originalformat. Bereinigen Sie den Medienstatus vor dem Export.' );
		}
		$archive_original = 'media/' . $row['uuid'] . '/original.' . $extension;
		$archive_public = 'media/' . $row['uuid'] . '/public.jpg';
		$attachment_id = (int) ( $row['attachment_id'] ?? 0 );
		$attachment_data = null;
		if ( $attachment_id > 0 ) {
			$attachment = get_post( $attachment_id );
			if ( ! $attachment instanceof \WP_Post || 'attachment' !== $attachment->post_type ) {
				return new WP_Error( 'feuer_einsatz_archive_export_attachment_missing', sprintf( __( 'Das WordPress-Medium %d eines Einsatzfotos fehlt oder ist kein Anhang. Prüfen Sie die Medienzuordnung vor dem Archivexport.', 'feuer-einsatz' ), $attachment_id ) );
			}
			if ( (int) $attachment->post_parent !== (int) $row['report_id'] ) {
				return new WP_Error( 'feuer_einsatz_archive_export_attachment_parent_mismatch', sprintf( __( 'Das WordPress-Medium %1$d ist nicht mehr dem Einsatzbericht %2$d zugeordnet. Prüfen Sie die Medienzuordnung vor dem Archivexport.', 'feuer-einsatz' ), $attachment_id, (int) $row['report_id'] ) );
			}
			$attachment_data = array( 'source_id' => $attachment_id, 'title' => $attachment->post_title, 'caption' => $attachment->post_excerpt, 'description' => $attachment->post_content, 'alt_text' => get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ) );
		}
		return array( 'source_id' => (int) $row['id'], 'uuid' => $row['uuid'], 'data' => array( 'report_uuid' => $report_uuid, 'role' => $row['media_role'], 'original_file' => $archive_original, 'public_file' => $archive_public, 'original_sha256' => $row['original_sha256'], 'public_sha256' => $row['public_sha256'], 'original_size' => (int) $row['original_size'], 'public_size' => (int) $row['public_size'], 'attachment' => $attachment_data, 'created_at' => $row['created_at'] ) );
	}

	/** @return array<int, array<string, mixed>>|WP_Error */
	private function settings_record() {
		$site_uuid = get_option( 'feuer_einsatz_site_uuid', '' );
		if ( is_string( $site_uuid ) && '' !== $site_uuid && ! self::valid_uuid( $site_uuid ) ) {
			return self::error( 'site_uuid_corrupt', 'Die Quell-Site besitzt bereits eine ungültige dauerhafte ID. Sie wurde nicht ersetzt; prüfen Sie die WordPress-Option vor dem Export.' );
		}
		if ( ! self::valid_uuid( $site_uuid ) ) {
			$site_uuid = wp_generate_uuid4();
			update_option( 'feuer_einsatz_site_uuid', $site_uuid, false );
			if ( $site_uuid !== get_option( 'feuer_einsatz_site_uuid', '' ) ) {
				return self::error( 'site_uuid_save_failed', 'Die dauerhafte Quell-Site-ID konnte nicht gespeichert werden. Prüfen Sie die WordPress-Datenbank vor dem Export.' );
			}
		}
		$ai = get_option( 'feuer_einsatz_ai_settings', array( 'enabled' => false, 'provider' => 'ollama', 'model' => '', 'ollama_base' => 'http://127.0.0.1:11434' ) );
		if ( ! is_array( $ai ) || ! is_bool( $ai['enabled'] ?? null ) || ! is_string( $ai['provider'] ?? null ) || ! is_string( $ai['model'] ?? null ) || ! is_string( $ai['ollama_base'] ?? null ) ) return self::error( 'ai_settings_invalid', 'Die KI-Einstellungen konnten nicht sicher für das Archiv gelesen werden. Prüfen Sie die KI-Einstellungen vor dem Export.' );
		return array( array( 'source_id' => 1, 'uuid' => $site_uuid, 'data' => array( 'public_station' => get_option( 'feuer_einsatz_public_station', array() ), 'include_pedestrian' => (int) get_option( 'feuer_einsatz_map_include_pedestrian', 1 ), 'organizations_enabled' => (int) get_option( 'feuer_einsatz_feature_organizations_enabled', 1 ), 'nominatim_endpoint' => get_option( 'feuer_einsatz_nominatim_endpoint', 'https://nominatim.openstreetmap.org/search' ), 'overpass_endpoint' => get_option( 'feuer_einsatz_overpass_endpoint', 'https://overpass-api.de/api/interpreter' ), 'map_provider' => get_option( 'feuer_einsatz_map_provider', 'osm' ), 'ai_settings' => array_intersect_key( $ai, array_flip( array( 'enabled', 'provider', 'model', 'ollama_base' ) ) ) ) ) );
	}

	private static function valid_uuid( $value ): bool {
		return is_string( $value ) && 1 === preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/iD', $value );
	}

	/** @return string|WP_Error */
	private function referenced_report_uuid( int $report_id ) {
		$post = get_post( $report_id );
		if ( ! $post instanceof \WP_Post || Report_Type::NAME !== $post->post_type || 'auto-draft' === $post->post_status ) {
			return new WP_Error( 'feuer_einsatz_archive_export_report_reference_invalid', sprintf( __( 'Eine Teilnehmerzuordnung oder ein Medienobjekt verweist auf Bericht %d, der fehlt oder nur ein automatischer Entwurf ist. Prüfen und korrigieren Sie diese Zuordnung, bevor Sie den Export erneut starten.', 'feuer-einsatz' ), $report_id ) );
		}
		return ( new Report_Identity() )->ensure( $report_id );
	}

	private static function error( string $code, string $message ): WP_Error {
		return new WP_Error( 'feuer_einsatz_archive_export_' . $code, __( $message, 'feuer-einsatz' ) );
	}
}
