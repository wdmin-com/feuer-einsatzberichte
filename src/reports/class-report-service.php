<?php
/**
 * Application operations for creating and editing reports.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Reports;

use FeuerEinsatz\Places\Place_Service;
use FeuerEinsatz\Places\Public_Place_Service;
use FeuerEinsatz\Organizations\Organization_Service;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps report writes behind a small, permission checked boundary.
 */
final class Report_Service {
	/**
	 * Publishes a reviewed pending report without exposing private place metadata.
	 *
	 * @param int $report_id Pending report ID.
	 * @return true|\WP_Error
	 */
	public function publish( int $report_id ) {
		$report = $report_id > 0 ? get_post( $report_id ) : null;
		if ( ! $report || Report_Type::NAME !== $report->post_type || 'pending' !== $report->post_status ) {
			return new \WP_Error( 'feuer_einsatz_publish_status_invalid', __( 'Der Einsatz kann nur aus dem Status „Zur Prüfung“ veröffentlicht werden. Laden Sie die Übersicht neu und prüfen Sie den aktuellen Status.', 'feuer-einsatz' ) );
		}
		if ( ! current_user_can( 'edit_post', $report_id ) || ! current_user_can( 'publish_posts' ) ) {
			return new \WP_Error( 'feuer_einsatz_publish_forbidden', __( 'Ihr Benutzerkonto darf diesen Einsatz nicht veröffentlichen. Bitten Sie eine Person mit Veröffentlichungsrecht um die Prüfung.', 'feuer-einsatz' ) );
		}
		if ( '' === trim( $report->post_title ) ) {
			return new \WP_Error( 'feuer_einsatz_publish_title_missing', __( 'Der Einsatz kann ohne Titel nicht veröffentlicht werden. Ergänzen Sie den Titel und speichern Sie den Entwurf erneut.', 'feuer-einsatz' ) );
		}
		$mode = get_post_meta( $report_id, '_feuer_einsatz_public_place_mode', true );
		if ( ! in_array( $mode, array( 'hidden', 'street', 'segment', 'radius' ), true ) ) {
			return new \WP_Error( 'feuer_einsatz_publish_place_unreviewed', __( 'Der öffentliche Einsatzort hat keinen unterstützten Modus. Wählen Sie im Editor einen angebotenen Kartenmodus, speichern Sie und prüfen Sie die Vorschau vor der Veröffentlichung.', 'feuer-einsatz' ) );
		}
		$result = wp_update_post( array( 'ID' => $report_id, 'post_status' => 'publish' ), true );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( ! $result || 'publish' !== get_post_status( $report_id ) ) {
			return new \WP_Error( 'feuer_einsatz_publish_failed', __( 'WordPress konnte die Veröffentlichung nicht bestätigen. Prüfen Sie den aktuellen Status und das WordPress-Serverprotokoll, bevor Sie es erneut versuchen.', 'feuer-einsatz' ) );
		}
		return true;
	}
	/**
	 * Creates a draft report or updates an existing unpublished report.
	 *
	 * @param array<string, mixed> $input Report fields.
	 * @param int                  $report_id Existing report ID, or zero to create.
	 * @return int|\WP_Error Saved report ID or a WordPress error.
	 */
	public function save( array $input, int $report_id = 0 ): int|\WP_Error {
		if ( ! function_exists( 'current_user_can' ) || ! function_exists( 'wp_insert_post' ) ) {
			return new \WP_Error( 'feuer_einsatz_unavailable', __( 'Der Einsatz kann derzeit nicht gespeichert werden.', 'feuer-einsatz' ) );
		}

		if ( $report_id > 0 ) {
			$report = get_post( $report_id );
			if ( ! $report || Report_Type::NAME !== $report->post_type ) {
				return new \WP_Error( 'feuer_einsatz_not_found', __( 'Der Einsatz wurde nicht gefunden.', 'feuer-einsatz' ) );
			}

			if ( ! current_user_can( 'edit_post', $report_id ) ) {
				return new \WP_Error( 'feuer_einsatz_forbidden', __( 'Sie dürfen diesen Einsatz nicht bearbeiten.', 'feuer-einsatz' ) );
			}

			if ( ! in_array( $report->post_status, array( 'draft', 'pending', 'private', 'publish' ), true ) ) {
				return new \WP_Error( 'feuer_einsatz_status_not_editable', __( 'Dieser Einsatz kann in seinem aktuellen Status nicht mit dem Entwurfsformular geändert werden. Stellen Sie einen Einsatz aus dem Papierkorb zuerst wieder her; veröffentlichte Einsätze benötigen den dafür vorgesehenen Bearbeitungsweg.', 'feuer-einsatz' ) );
			}
		} elseif ( ! current_user_can( 'edit_posts' ) ) {
			return new \WP_Error( 'feuer_einsatz_forbidden', __( 'Sie dürfen keine Einsätze erstellen.', 'feuer-einsatz' ) );
		}

		$post_data = array( 'post_type' => Report_Type::NAME );
		$fields    = array(
			'title'   => array( 'post_title', 'sanitize_text_field' ),
			'content' => array( 'post_content', 'wp_kses_post' ),
			'excerpt' => array( 'post_excerpt', 'sanitize_textarea_field' ),
		);

		foreach ( $fields as $input_key => $field ) {
			if ( ! array_key_exists( $input_key, $input ) || ! is_scalar( $input[ $input_key ] ) ) {
				continue;
			}

			$post_data[ $field[0] ] = call_user_func( $field[1], (string) $input[ $input_key ] );
		}
		if ( ! $report_id && ! isset( $post_data['post_title'] ) ) {
			return new \WP_Error( 'feuer_einsatz_title_required', __( 'Der neue Einsatz braucht einen Titel. Geben Sie im Feld „Titel“ eine Bezeichnung ein und speichern Sie erneut.', 'feuer-einsatz' ) );
		}
		if ( isset( $post_data['post_title'] ) && '' === trim( $post_data['post_title'] ) ) {
			return new \WP_Error( 'feuer_einsatz_title_required', __( 'Der Titel darf nicht leer sein. Geben Sie eine Bezeichnung ein und speichern Sie erneut.', 'feuer-einsatz' ) );
		}

		$place = null;
		$public_place_mode = null;
		$map_length = null;
		$map_radius = null;
		if ( array_key_exists( 'public_place_mode', $input ) ) {
			$public_place_mode = is_scalar( $input['public_place_mode'] ) ? sanitize_key( (string) $input['public_place_mode'] ) : '';
			if ( ! in_array( $public_place_mode, Public_Place_Service::MODES, true ) ) {
				return new \WP_Error( 'feuer_einsatz_public_place_mode_invalid', __( 'Die Einstellung für den öffentlichen Einsatzort ist ungültig. Wählen Sie einen der angebotenen Modi und speichern Sie erneut.', 'feuer-einsatz' ) );
			}
		}
		if ( array_key_exists( 'map_length_meters', $input ) ) {
			$raw_length = $input['map_length_meters'];
			if ( ! is_scalar( $raw_length ) || ! preg_match( '/^[0-9]+$/D', (string) $raw_length ) || (int) $raw_length < 20 || (int) $raw_length > 5000 ) {
				return new \WP_Error( 'feuer_einsatz_map_length_invalid', __( 'Die Länge des öffentlichen Straßenabschnitts muss eine ganze Zahl zwischen 20 und 5000 Metern sein.', 'feuer-einsatz' ) );
			}
			$map_length = (int) $raw_length;
		}
		if ( array_key_exists( 'map_radius_meters', $input ) ) {
			$raw_radius = $input['map_radius_meters'];
			if ( ! is_scalar( $raw_radius ) || ! preg_match( '/^[0-9]+$/D', (string) $raw_radius ) || (int) $raw_radius < 100 || (int) $raw_radius > 5000 ) {
				return new \WP_Error( 'feuer_einsatz_map_radius_invalid', __( 'Der öffentliche Radius muss eine ganze Zahl zwischen 100 und 5000 Metern sein. Kleinere Kreise würden den Einsatzort zu genau eingrenzen.', 'feuer-einsatz' ) );
			}
			$map_radius = (int) $raw_radius;
		}
		if ( isset( $input['place'] ) ) {
			if ( ! is_array( $input['place'] ) ) {
				return new \WP_Error( 'feuer_einsatz_place_invalid', __( 'Der Einsatzort ist ungültig.', 'feuer-einsatz' ) );
			}
			if ( $report_id > 0 && ! array_key_exists( 'district', $input['place'] ) ) {
				$previous_place = ( new Place_Service() )->get_private( $report_id );
				if ( is_wp_error( $previous_place ) ) return $previous_place;
				$input['place']['district'] = $previous_place['district'] ?? '';
			}
			$place = Place_Service::normalize( $input['place'] );
			if ( is_wp_error( $place ) ) {
				return $place;
			}
		}

		$organization_ids = null;
		if ( isset( $input['organization_ids'] ) ) {
			if ( ! ( new Organization_Service() )->is_enabled() ) {
				return new \WP_Error( 'feuer_einsatz_organizations_disabled', __( 'Die Funktion Kräfte vor Ort ist deaktiviert.', 'feuer-einsatz' ) );
			}
			if ( ! is_array( $input['organization_ids'] ) ) {
				return new \WP_Error( 'feuer_einsatz_organizations_invalid', __( 'Die Auswahl der Organisationen ist ungültig.', 'feuer-einsatz' ) );
			}
			$organization_ids = array();
			foreach ( $input['organization_ids'] as $candidate_id ) {
				if ( ! is_scalar( $candidate_id ) || ! preg_match( '/^[1-9][0-9]*$/D', (string) $candidate_id ) ) {
					return new \WP_Error( 'feuer_einsatz_organizations_invalid', __( 'Die Auswahl „Kräfte vor Ort“ enthält eine ungültige ID. Laden Sie das Formular neu und wählen Sie die Einträge erneut aus.', 'feuer-einsatz' ) );
				}
				$organization_ids[] = absint( $candidate_id );
			}
			$organization_ids = array_values( array_unique( $organization_ids ) );
			$organizations    = ( new Organization_Service() )->list_all();
			if ( is_wp_error( $organizations ) ) {
				return $organizations;
			}
			$known_ids   = array();
			$active_ids  = array();
			foreach ( $organizations as $organization ) {
				$known_ids[] = (int) $organization['id'];
				if ( 0 === (int) $organization['is_archived'] ) {
					$active_ids[] = (int) $organization['id'];
				}
			}
			$previous_ids = $report_id > 0 ? get_post_meta( $report_id, '_feuer_einsatz_organization_ids', true ) : array();
			$previous_ids = is_array( $previous_ids ) ? array_map( 'absint', $previous_ids ) : array();
			foreach ( $organization_ids as $organization_id ) {
				if ( ! in_array( $organization_id, $known_ids, true ) || ( ! in_array( $organization_id, $active_ids, true ) && ! in_array( $organization_id, $previous_ids, true ) ) ) {
					return new \WP_Error( 'feuer_einsatz_organization_unavailable', __( 'Eine ausgewählte Organisation ist nicht verfügbar.', 'feuer-einsatz' ) );
				}
			}
		}
		if ( array_key_exists( 'category_ids', $input ) ) {
			if ( ! is_array( $input['category_ids'] ) ) {
				return new \WP_Error( 'feuer_einsatz_category_selection_invalid', __( 'Die Kategorieauswahl hat ein ungültiges Format. Laden Sie das Formular neu und wählen Sie die Kategorien erneut aus.', 'feuer-einsatz' ) );
			}
			foreach ( $input['category_ids'] as $candidate_id ) {
				if ( ! is_scalar( $candidate_id ) || ! preg_match( '/^[1-9][0-9]*$/D', (string) $candidate_id ) ) {
					return new \WP_Error( 'feuer_einsatz_category_id_invalid', __( 'Die Kategorieauswahl enthält eine ungültige ID. Laden Sie das Formular neu und wählen Sie die Kategorien erneut aus.', 'feuer-einsatz' ) );
				}
				$term = get_term( absint( $candidate_id ), Category_Taxonomy::NAME );
				if ( is_wp_error( $term ) ) {
					return $term;
				}
				if ( ! $term instanceof \WP_Term ) {
					return new \WP_Error( 'feuer_einsatz_category_invalid', __( 'Eine ausgewählte Kategorie existiert nicht mehr. Laden Sie das Formular neu und wählen Sie eine vorhandene Kategorie.', 'feuer-einsatz' ) );
				}
			}
			$new_category = isset( $input['new_category'] ) && is_scalar( $input['new_category'] ) ? sanitize_text_field( trim( (string) $input['new_category'] ) ) : '';
			if ( '' !== $new_category && ! current_user_can( 'manage_categories' ) ) {
				return new \WP_Error( 'feuer_einsatz_category_forbidden', __( 'Sie dürfen keine Kategorien anlegen. Entfernen Sie den neuen Kategorienamen und speichern Sie erneut.', 'feuer-einsatz' ) );
			}
			if ( '' !== $new_category ) {
				$existing_term = term_exists( $new_category, Category_Taxonomy::NAME );
				if ( is_wp_error( $existing_term ) ) {
					return $existing_term;
				}
			}
		}

		if ( $report_id > 0 ) {
			// Keep the current status: wp_insert_post would otherwise reset it to draft.
			$post_data['ID']          = $report_id;
			$post_data['post_status'] = get_post_status( $report_id );
		} else {
			$post_data['post_status'] = 'draft';
		}

		$result = wp_insert_post( $post_data, true );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( ! is_int( $result ) || $result < 1 ) {
			return new \WP_Error( 'feuer_einsatz_post_save_failed', __( 'WordPress hat keinen gültigen Einsatzbericht gespeichert. Prüfen Sie die Datenbankverbindung und das Serverprotokoll; es wurden keine zugehörigen Orts- oder Organisationsdaten geschrieben.', 'feuer-einsatz' ) );
		}
		$identity = ( new Report_Identity() )->ensure( $result );
		if ( is_wp_error( $identity ) ) {
			return self::partial_save_error( $identity, $result );
		}
		$number = ( new Report_Number() )->ensure( (int) $result );
		if ( is_wp_error( $number ) ) return self::partial_save_error( $number, $result );
		if ( is_array( $place ) ) {
			$place_result = ( new Place_Service() )->save_private( (int) $result, $place );
			if ( is_wp_error( $place_result ) ) {
				return self::partial_save_error( $place_result, $result );
			}
		}
		if ( null !== $public_place_mode ) {
			update_post_meta( $result, '_feuer_einsatz_public_place_mode', $public_place_mode );
			if ( $public_place_mode !== get_post_meta( $result, '_feuer_einsatz_public_place_mode', true ) ) {
				return self::partial_save_error( new \WP_Error( 'feuer_einsatz_public_place_mode_save_failed', __( 'Die Einstellung für den öffentlichen Einsatzort konnte nicht gespeichert werden. Prüfen Sie die Schreibrechte der WordPress-Datenbank und das Serverprotokoll.', 'feuer-einsatz' ) ), $result );
			}
		}
		if ( null !== $map_length ) {
			update_post_meta( $result, '_feuer_einsatz_map_length_meters', $map_length );
			if ( $map_length !== (int) get_post_meta( $result, '_feuer_einsatz_map_length_meters', true ) ) {
				return self::partial_save_error( new \WP_Error( 'feuer_einsatz_map_length_save_failed', __( 'Die Abschnittslänge konnte nicht gespeichert werden. Prüfen Sie die Datenbankverbindung und speichern Sie den Bericht erneut.', 'feuer-einsatz' ) ), $result );
			}
		}
		if ( null !== $map_radius ) {
			update_post_meta( $result, '_feuer_einsatz_map_radius_meters', $map_radius );
			if ( $map_radius !== (int) get_post_meta( $result, '_feuer_einsatz_map_radius_meters', true ) ) {
				return self::partial_save_error( new \WP_Error( 'feuer_einsatz_map_radius_save_failed', __( 'Der öffentliche Radius konnte nicht gespeichert werden. Prüfen Sie die Datenbankverbindung und speichern Sie den Bericht erneut.', 'feuer-einsatz' ) ), $result );
			}
		}
		if ( is_array( $organization_ids ) ) {
			update_post_meta( (int) $result, '_feuer_einsatz_organization_ids', $organization_ids );
			if ( $organization_ids !== get_post_meta( (int) $result, '_feuer_einsatz_organization_ids', true ) ) {
				return self::partial_save_error( new \WP_Error( 'feuer_einsatz_organization_link_failed', __( 'Die Auswahl „Kräfte vor Ort“ konnte nicht gespeichert werden. Prüfen Sie die Schreibrechte der WordPress-Datenbank und das Serverprotokoll.', 'feuer-einsatz' ) ), $result );
			}
		}

		if ( array_key_exists( 'category_ids', $input ) ) {
			if ( ! is_array( $input['category_ids'] ) ) {
				return new \WP_Error( 'feuer_einsatz_category_selection_invalid', __( 'Die Kategorieauswahl hat ein ungültiges Format. Laden Sie das Formular neu und wählen Sie die Kategorien erneut aus.', 'feuer-einsatz' ) );
			}
			$category_ids = array();
			foreach ( $input['category_ids'] as $candidate_id ) {
				if ( ! is_scalar( $candidate_id ) || ! preg_match( '/^[1-9][0-9]*$/D', (string) $candidate_id ) ) {
					return new \WP_Error( 'feuer_einsatz_category_id_invalid', __( 'Die Kategorieauswahl enthält eine ungültige ID. Laden Sie das Formular neu und wählen Sie die Kategorien erneut aus.', 'feuer-einsatz' ) );
				}
				$category_ids[] = absint( $candidate_id );
			}
			$category_ids = array_values( array_unique( $category_ids ) );
			$term_ids     = array();

			foreach ( $category_ids as $category_id ) {
				$term = get_term( $category_id, Category_Taxonomy::NAME );
				if ( is_wp_error( $term ) ) {
					return self::partial_save_error( $term, $result );
				}
				if ( ! $term instanceof \WP_Term ) {
					return self::partial_save_error( new \WP_Error( 'feuer_einsatz_category_invalid', __( 'Eine ausgewählte Kategorie ist inzwischen nicht mehr verfügbar. Laden Sie das Formular neu und prüfen Sie die Kategorieauswahl.', 'feuer-einsatz' ) ), $result );
				}
				$term_ids[] = $category_id;
			}

			$new_category = isset( $input['new_category'] ) && is_scalar( $input['new_category'] ) ? sanitize_text_field( trim( (string) $input['new_category'] ) ) : '';
			if ( '' !== $new_category ) {
				if ( ! current_user_can( 'manage_categories' ) ) {
					return self::partial_save_error( new \WP_Error( 'feuer_einsatz_category_forbidden', __( 'Die Berechtigung zum Anlegen einer Kategorie ist während des Speicherns entfallen. Prüfen Sie Ihre Benutzerrechte.', 'feuer-einsatz' ) ), $result );
				}

				$existing_term = term_exists( $new_category, Category_Taxonomy::NAME );
				if ( is_wp_error( $existing_term ) ) {
					return self::partial_save_error( $existing_term, $result );
				} elseif ( is_array( $existing_term ) ) {
					$term_ids[] = (int) $existing_term['term_id'];
				} elseif ( is_int( $existing_term ) ) {
					$term_ids[] = $existing_term;
				} else {
					$created_term = wp_insert_term( $new_category, Category_Taxonomy::NAME );
					if ( is_wp_error( $created_term ) ) {
						return self::partial_save_error( $created_term, $result );
					}
					$term_ids[] = (int) $created_term['term_id'];
				}
			}

			$term_ids = array_values( array_unique( $term_ids ) );
			$identity = new Category_Identity();
			foreach ( $term_ids as $term_id ) {
				$uuid = $identity->ensure( (int) $term_id );
				if ( is_wp_error( $uuid ) ) {
					return self::partial_save_error( $uuid, $result );
				}
			}
			$assigned_terms = wp_set_object_terms( (int) $result, $term_ids, Category_Taxonomy::NAME );
			if ( is_wp_error( $assigned_terms ) ) {
				return self::partial_save_error( $assigned_terms, $result );
			}
		}

		return (int) $result;
	}

	/**
	 * Makes a partial write explicit and gives the editor a usable report ID.
	 *
	 * @param \WP_Error $error Failure in related data.
	 * @param int       $report_id Report already written by WordPress.
	 * @return \WP_Error
	 */
	private static function partial_save_error( \WP_Error $error, int $report_id ): \WP_Error {
		$error->add( 'feuer_einsatz_partial_save', sprintf( /* translators: %d: ID of an already saved report */ __( 'Der Einsatzbericht mit der ID %d wurde bereits gespeichert, aber nicht alle zugehörigen Daten. Prüfen Sie Ort, Kräfte vor Ort und Kategorien in diesem Bericht.', 'feuer-einsatz' ), $report_id ), $report_id );
		return $error;
	}
}
