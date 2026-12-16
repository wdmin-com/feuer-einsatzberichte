<?php
/**
 * Administrative screen and HTTP entry point for report drafts.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Reports;

use FeuerEinsatz\Core\Admin_Notices;
use FeuerEinsatz\Core\Diagnostics;
use FeuerEinsatz\People\Assignment_Service;
use FeuerEinsatz\People\Function_Options;
use FeuerEinsatz\People\People_Repository;
use FeuerEinsatz\People\Mannschaft_Sync;
use FeuerEinsatz\Places\Place_Service;
use FeuerEinsatz\Places\Public_Place_Service;
use FeuerEinsatz\Organizations\Organization_Service;
use FeuerEinsatz\Statistics\Statistics_Admin;
use FeuerEinsatz\Media\Photo_Service;
use FeuerEinsatz\Media\Path_Policy;
use FeuerEinsatz\Jobs\Jobs_Admin;
use FeuerEinsatz\Maps\Geometry_Repository;
use FeuerEinsatz\Maps\Street_Geometry_Resolver;
use FeuerEinsatz\Maps\Maps_Admin;
use FeuerEinsatz\Maps\Public_Map_Projector;
use FeuerEinsatz\Maps\Public_Map_View;
use FeuerEinsatz\Maps\Overpass_Geometry_Resolver;
use FeuerEinsatz\Archives\Archive_Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Provides a minimal editor without exposing report routes publicly.
 */
final class Admin_Controller {
	private const PAGE_SLUG = 'feuer-einsatzberichte';

	/**
	 * Registers admin-only hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'add_menu' ) );
		add_filter( 'parent_file', array( self::class, 'parent_file' ) );
		add_action( 'admin_notices', array( Mannschaft_Sync::class, 'render_admin_error' ) );
		add_action( 'admin_post_feuer_einsatz_save_organization', array( self::class, 'save_organization' ) );
		add_action( 'admin_post_feuer_einsatz_save_organization_settings', array( self::class, 'save_organization_settings' ) );
		add_action( 'admin_post_feuer_einsatz_save', array( self::class, 'save' ) );
		add_action( 'admin_post_feuer_einsatz_assign', array( self::class, 'assign' ) );
		add_action( 'admin_post_feuer_einsatz_remove_assignment', array( self::class, 'remove_assignment' ) );
		add_action( 'admin_post_feuer_einsatz_trash', array( self::class, 'trash' ) );
		add_action( 'admin_post_feuer_einsatz_restore', array( self::class, 'restore' ) );
		add_action( 'admin_post_feuer_einsatz_change_status', array( self::class, 'change_status' ) );
		add_action( 'admin_post_feuer_einsatz_publish', array( self::class, 'publish' ) );
		add_action( 'admin_post_feuer_einsatz_upload_photo', array( self::class, 'upload_photo' ) );
		add_action( 'admin_post_feuer_einsatz_resolve_street', array( self::class, 'resolve_street' ) );
		add_action( 'admin_post_feuer_einsatz_resolve_overpass', array( self::class, 'resolve_overpass' ) );
		add_action( 'admin_post_feuer_einsatz_create_local_person', array( self::class, 'create_local_person' ) );
		add_action( 'admin_post_feuer_einsatz_update_local_person', array( self::class, 'update_local_person' ) );
		add_action( 'admin_post_feuer_einsatz_set_local_person_status', array( self::class, 'set_local_person_status' ) );
		add_action( 'admin_post_feuer_einsatz_duplicate', array( self::class, 'duplicate' ) );
		add_action( 'admin_post_feuer_einsatz_download_report_text', array( \FeuerEinsatz\Sync\Report_Text_Download::class, 'handle' ) );
		add_action( 'admin_post_feuer_einsatz_verify_archive', array( Archive_Admin::class, 'verify_request' ) );
		add_action( 'admin_post_feuer_einsatz_plan_archive', array( Archive_Admin::class, 'plan_request' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue_admin_assets' ) );
	}

	/**
	 * Enqueues the organization picker styles only on plugin screens.
	 *
	 * @param string $hook Current admin screen hook.
	 * @return void
	 */
	public static function enqueue_admin_assets( string $hook ): void {
		$page = isset( $_GET['page'] ) && is_scalar( $_GET['page'] ) ? sanitize_key( wp_unslash( (string) $_GET['page'] ) ) : '';
		// Decided by the page parameter: hook names depend on the translated menu title.
		if ( ! str_starts_with( $page, 'feuer-einsatz' ) ) {
			return;
		}

		wp_enqueue_style( 'feuer-einsatz-admin', plugins_url( 'assets/css/admin.css', FEUER_EINSATZ_FILE ), array(), FEUER_EINSATZ_VERSION );
		// The editor's live map needs Leaflet, which is printed before this script.
		wp_enqueue_script( 'feuer-einsatz-admin-ui', plugins_url( 'assets/js/admin-ui.js', FEUER_EINSATZ_FILE ), self::PAGE_SLUG === $page ? array( 'feuer-einsatz-leaflet' ) : array(), FEUER_EINSATZ_VERSION, true );
		if ( self::PAGE_SLUG === $page ) {
			wp_enqueue_style( 'feuer-einsatz-public', plugins_url( 'assets/css/public.css', FEUER_EINSATZ_FILE ), array(), FEUER_EINSATZ_VERSION );
			wp_enqueue_style( 'feuer-einsatz-leaflet', plugins_url( 'assets/vendor/leaflet/leaflet.css', FEUER_EINSATZ_FILE ), array(), '1.9.4' );
			wp_enqueue_script( 'feuer-einsatz-leaflet', plugins_url( 'assets/vendor/leaflet/leaflet.js', FEUER_EINSATZ_FILE ), array(), '1.9.4', true );
			wp_enqueue_script( 'feuer-einsatz-public-map', plugins_url( 'assets/js/public-map.js', FEUER_EINSATZ_FILE ), array( 'feuer-einsatz-leaflet' ), FEUER_EINSATZ_VERSION, true );
			wp_enqueue_script( 'feuer-einsatz-ai-editor', plugins_url( 'assets/js/ai-editor.js', FEUER_EINSATZ_FILE ), array(), FEUER_EINSATZ_VERSION, true );
		}
	}

	/**
	 * Persists the organization feature toggle.
	 *
	 * @return void
	 */
	public static function save_organization_settings(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sie dürfen diese Funktion nicht konfigurieren.', 'feuer-einsatz' ) );
		}
		check_admin_referer( 'feuer_einsatz_save_organization_settings' );
		$enabled = isset( $_POST['organizations_enabled'] );
		$result  = ( new Organization_Service() )->set_enabled( $enabled );
		$args = array( 'page' => 'feuer-einsatz-organizations', 'organization_message' => is_wp_error( $result ) ? 'error' : 'settings_saved' );
		if ( is_wp_error( $result ) ) {
			$args['organization_error_notice'] = Admin_Notices::store_error( $result );
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Adds the independent plugin menu.
	 *
	 * @return void
	 */
	public static function add_menu(): void {
		$menu = \FeuerEinsatz\Admin\Overview_Page::PAGE;
		add_menu_page(
			__( 'Einsatzberichte', 'feuer-einsatz' ),
			__( 'Einsatzberichte', 'feuer-einsatz' ),
			'feuer_einsatz_edit_reports',
			$menu,
			array( \FeuerEinsatz\Admin\Overview_Page::class, 'render' ),
			\FeuerEinsatz\Admin\Admin_Ui::menu_icon(),
			26
		);
		// The side menu holds only the seven main screens. Administration screens stay registered
		// (so their addresses keep working) but are removed from the menu by Admin_Ui::hide_managed_pages()
		// and reached through Einstellungen › Verwaltung.
		add_submenu_page( $menu, __( 'Übersicht', 'feuer-einsatz' ), __( 'Übersicht', 'feuer-einsatz' ), 'feuer_einsatz_edit_reports', $menu, array( \FeuerEinsatz\Admin\Overview_Page::class, 'render' ) );
		add_submenu_page( $menu, __( 'Neuer Einsatz', 'feuer-einsatz' ), __( 'Neuer Einsatz', 'feuer-einsatz' ), 'feuer_einsatz_edit_reports', 'admin.php?page=' . self::PAGE_SLUG . '&new=1' );
		add_submenu_page( $menu, __( 'Einsätze', 'feuer-einsatz' ), __( 'Alle Einsätze', 'feuer-einsatz' ), 'feuer_einsatz_edit_reports', self::PAGE_SLUG, array( self::class, 'render' ) );
		add_submenu_page( $menu, __( 'Statistik', 'feuer-einsatz' ), __( 'Statistik', 'feuer-einsatz' ), 'feuer_einsatz_view_statistics', 'feuer-einsatz-statistics', array( Statistics_Admin::class, 'render' ) );
		add_submenu_page( $menu, __( 'Einstellungen', 'feuer-einsatz' ), __( 'Einstellungen', 'feuer-einsatz' ), 'manage_options', \FeuerEinsatz\Settings\Settings_Page::PAGE, array( \FeuerEinsatz\Settings\Settings_Page::class, 'render' ) );
		add_submenu_page( $menu, __( 'Logs', 'feuer-einsatz' ), __( 'Logs', 'feuer-einsatz' ), 'manage_options', \FeuerEinsatz\Admin\Logs_Page::PAGE, array( \FeuerEinsatz\Admin\Logs_Page::class, 'render' ) );
		add_submenu_page( $menu, __( 'Archive', 'feuer-einsatz' ), __( 'Archive', 'feuer-einsatz' ), 'manage_options', 'feuer-einsatz-archives', array( Archive_Admin::class, 'render' ) );
		// Reached through Einstellungen › Verwaltung.
		add_submenu_page( $menu, __( 'Kategorien', 'feuer-einsatz' ), __( 'Kategorien', 'feuer-einsatz' ), 'manage_categories', 'edit-tags.php?taxonomy=' . Category_Taxonomy::NAME . '&post_type=' . Report_Type::NAME );
		add_submenu_page( $menu, __( 'Teilnehmer', 'feuer-einsatz' ), __( 'Teilnehmer', 'feuer-einsatz' ), 'manage_options', 'feuer-einsatz-local-people', array( self::class, 'render_local_people' ) );
		add_submenu_page( $menu, __( 'Kräfte vor Ort', 'feuer-einsatz' ), __( 'Kräfte vor Ort', 'feuer-einsatz' ), 'manage_options', 'feuer-einsatz-organizations', array( self::class, 'render_organizations' ) );
		add_submenu_page( $menu, __( 'Sicherung & Wiederherstellung', 'feuer-einsatz' ), __( 'Sicherung', 'feuer-einsatz' ), 'manage_options', \FeuerEinsatz\Backup\Backup_Admin::PAGE, array( \FeuerEinsatz\Backup\Backup_Admin::class, 'render' ) );
		add_submenu_page( $menu, __( 'Hintergrundaufgaben', 'feuer-einsatz' ), __( 'Hintergrundaufgaben', 'feuer-einsatz' ), 'manage_options', 'feuer-einsatz-jobs', array( Jobs_Admin::class, 'render' ) );
		add_submenu_page( $menu, __( 'Einrichtung', 'feuer-einsatz' ), __( 'Einrichtung', 'feuer-einsatz' ), 'manage_options', \FeuerEinsatz\Admin\Setup_Wizard::PAGE, array( \FeuerEinsatz\Admin\Setup_Wizard::class, 'render' ) );
		// Former stand-alone screens (Karten, KI, Synchronisierung, Diagnose): still reachable, shown as settings tabs.
		foreach ( array_keys( \FeuerEinsatz\Settings\Settings_Page::LEGACY_PAGES ) as $legacy ) {
			add_submenu_page( '', __( 'Einstellungen', 'feuer-einsatz' ), '', 'manage_options', $legacy, array( \FeuerEinsatz\Settings\Settings_Page::class, 'render' ) );
		}
	}

	/** Keeps the plugin menu open on the category screen and the hidden legacy screens. */
	public static function parent_file( $parent_file ) {
		global $submenu_file, $plugin_page;
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && 'edit-tags' === $screen->base && Category_Taxonomy::NAME === $screen->taxonomy ) {
			$submenu_file = 'edit-tags.php?taxonomy=' . Category_Taxonomy::NAME . '&post_type=' . Report_Type::NAME; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
			return \FeuerEinsatz\Admin\Overview_Page::PAGE;
		}
		if ( is_string( $plugin_page ) && isset( \FeuerEinsatz\Settings\Settings_Page::LEGACY_PAGES[ $plugin_page ] ) ) {
			$submenu_file = \FeuerEinsatz\Settings\Settings_Page::PAGE; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
			return \FeuerEinsatz\Admin\Overview_Page::PAGE;
		}
		if ( isset( $_GET['page'], $_GET['new'] ) && self::PAGE_SLUG === $_GET['page'] ) {
			$submenu_file = 'admin.php?page=' . self::PAGE_SLUG . '&new=1'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		}
		return $parent_file;
	}

	/**
	 * Creates a participant owned only by this plugin.
	 *
	 * @return void
	 */
	public static function create_local_person(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sie dürfen keine lokalen Teilnehmer anlegen.', 'feuer-einsatz' ) );
		}
		check_admin_referer( 'feuer_einsatz_create_local_person' );
		$input = array();
		foreach ( array( 'first_name', 'last_name', 'job_title', 'rank_title' ) as $field ) {
			$input[ $field ] = isset( $_POST[ $field ] ) && is_scalar( $_POST[ $field ] ) ? wp_unslash( (string) $_POST[ $field ] ) : '';
		}
		$raw_functions = isset( $_POST['function_values'] ) && is_scalar( $_POST['function_values'] ) ? wp_unslash( (string) $_POST['function_values'] ) : '';
		$input['function_values'] = preg_split( '/\r\n|\r|\n/u', $raw_functions ) ?: array();
		$result = ( new People_Repository() )->create_local( $input );
		$args = array( 'page' => 'feuer-einsatz-local-people', 'local_person_message' => is_wp_error( $result ) ? 'error' : 'created' );
		if ( is_wp_error( $result ) ) {
			$args['local_person_error_notice'] = Admin_Notices::store_error( $result );
		} else {
			$args['person_id'] = $result;
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Updates a local participant without changing historical assignments.
	 *
	 * @return void
	 */
	public static function update_local_person(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sie dürfen lokale Teilnehmer nicht bearbeiten.', 'feuer-einsatz' ) );
		}
		$person_id = isset( $_POST['person_id'] ) ? absint( wp_unslash( $_POST['person_id'] ) ) : 0;
		check_admin_referer( 'feuer_einsatz_update_local_person_' . $person_id );
		$input = array();
		foreach ( array( 'first_name', 'last_name', 'job_title', 'rank_title' ) as $field ) {
			$input[ $field ] = isset( $_POST[ $field ] ) && is_scalar( $_POST[ $field ] ) ? wp_unslash( (string) $_POST[ $field ] ) : '';
		}
		$raw_functions = isset( $_POST['function_values'] ) && is_scalar( $_POST['function_values'] ) ? wp_unslash( (string) $_POST['function_values'] ) : '';
		$input['function_values'] = preg_split( '/\r\n|\r|\n/u', $raw_functions ) ?: array();
		$result = ( new People_Repository() )->update_local( $person_id, $input );
		$args = array( 'page' => 'feuer-einsatz-local-people', 'edit_local_id' => $person_id, 'local_person_message' => is_wp_error( $result ) ? 'error' : 'updated' );
		if ( is_wp_error( $result ) ) {
			$args['local_person_error_notice'] = Admin_Notices::store_error( $result );
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Changes availability of a local participant without deleting history.
	 *
	 * @return void
	 */
	public static function set_local_person_status(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sie dürfen lokale Teilnehmer nicht verwalten.', 'feuer-einsatz' ) );
		}
		$person_id = isset( $_POST['person_id'] ) ? absint( wp_unslash( $_POST['person_id'] ) ) : 0;
		$status = isset( $_POST['profile_status'] ) && is_scalar( $_POST['profile_status'] ) ? sanitize_key( wp_unslash( (string) $_POST['profile_status'] ) ) : '';
		check_admin_referer( 'feuer_einsatz_set_local_person_status_' . $person_id . '_' . $status );
		$result = ( new People_Repository() )->set_local_status( $person_id, $status );
		$args = array( 'page' => 'feuer-einsatz-local-people', 'local_person_message' => is_wp_error( $result ) ? 'error' : 'status_saved' );
		if ( is_wp_error( $result ) ) {
			$args['local_person_error_notice'] = Admin_Notices::store_error( $result );
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Shows local participants and an independent creation form.
	 *
	 * @return void
	 */
	public static function render_local_people(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sie dürfen lokale Teilnehmer nicht verwalten.', 'feuer-einsatz' ) );
		}
		echo '<div class="wrap">';
		\FeuerEinsatz\Admin\Admin_Ui::page_header( __( 'Teilnehmer', 'feuer-einsatz' ) );
		echo '<h2>' . esc_html__( 'Verbindung zu Feuer-Mannschaft', 'feuer-einsatz' ) . '</h2>';
		\FeuerEinsatz\Settings\Settings_Page::mannschaft_status();
		echo '<h2>' . esc_html__( 'Lokale Teilnehmer', 'feuer-einsatz' ) . '</h2>';
		self::render_error_notices( 'local_person_error_notice' );
		if ( isset( $_GET['local_person_message'] ) && 'created' === sanitize_key( wp_unslash( $_GET['local_person_message'] ) ) ) {
			echo '<div class="notice notice-success"><p>' . esc_html__( 'Lokaler Teilnehmer wurde angelegt und kann Entwürfen zugeordnet werden.', 'feuer-einsatz' ) . '</p></div>';
		} elseif ( isset( $_GET['local_person_message'] ) && 'status_saved' === sanitize_key( wp_unslash( $_GET['local_person_message'] ) ) ) {
			echo '<div class="notice notice-success"><p>' . esc_html__( 'Der lokale Teilnehmerstatus wurde gespeichert.', 'feuer-einsatz' ) . '</p></div>';
		} elseif ( isset( $_GET['local_person_message'] ) && 'updated' === sanitize_key( wp_unslash( $_GET['local_person_message'] ) ) ) {
			echo '<div class="notice notice-success"><p>' . esc_html__( 'Die lokale Teilnehmerkarte wurde gespeichert.', 'feuer-einsatz' ) . '</p></div>';
		}
		$edit_id = isset( $_GET['edit_local_id'] ) ? absint( wp_unslash( $_GET['edit_local_id'] ) ) : 0;
		$editing = $edit_id > 0 ? ( new People_Repository() )->find_by_id( $edit_id ) : null;
		if ( is_wp_error( $editing ) ) {
			self::render_inline_error( $editing );
			$editing = null;
		} elseif ( $edit_id > 0 && ( ! is_array( $editing ) || 'local' !== $editing['source_plugin'] ) ) {
			self::render_inline_error( new \WP_Error( 'feuer_einsatz_local_person_missing', __( 'Diese lokale Teilnehmerkarte wurde nicht gefunden. Wählen Sie einen Eintrag aus der Liste.', 'feuer-einsatz' ) ) );
			$editing = null;
		}
		echo '<p>' . esc_html__( 'Diese Teilnehmer bleiben auch ohne Feuer-Mannschaft verfügbar. Ihre bisherigen Einsatzzuteilungen bleiben als historische Einträge erhalten.', 'feuer-einsatz' ) . '</p>';
		echo '<h2>' . esc_html( $editing ? __( 'Teilnehmer bearbeiten', 'feuer-einsatz' ) : __( 'Teilnehmer anlegen', 'feuer-einsatz' ) ) . '</h2><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( $editing ? 'feuer_einsatz_update_local_person' : 'feuer_einsatz_create_local_person' ) . '"><input type="hidden" name="person_id" value="' . esc_attr( (string) ( $editing['id'] ?? 0 ) ) . '">';
		wp_nonce_field( $editing ? 'feuer_einsatz_update_local_person_' . (int) $editing['id'] : 'feuer_einsatz_create_local_person' );
		echo '<table class="form-table"><tbody>';
		foreach ( array( 'first_name' => __( 'Vorname', 'feuer-einsatz' ), 'last_name' => __( 'Nachname', 'feuer-einsatz' ), 'job_title' => __( 'Dienststellung', 'feuer-einsatz' ), 'rank_title' => __( 'Dienstgrad', 'feuer-einsatz' ) ) as $field => $label ) {
			$limit = in_array( $field, array( 'first_name', 'last_name' ), true ) ? 150 : 191;
			echo '<tr><th><label for="feuer-einsatz-' . esc_attr( $field ) . '">' . esc_html( $label ) . '</label></th><td><input class="regular-text" id="feuer-einsatz-' . esc_attr( $field ) . '" name="' . esc_attr( $field ) . '" maxlength="' . esc_attr( (string) $limit ) . '" value="' . esc_attr( $editing[ $field ] ?? '' ) . '"></td></tr>';
		}
		echo '<tr><th><label for="feuer-einsatz-functions">' . esc_html__( 'Verfügbare Funktionen', 'feuer-einsatz' ) . '</label></th><td><textarea class="large-text" id="feuer-einsatz-functions" name="function_values" rows="4">' . esc_textarea( is_array( $editing ) ? implode( "\n", $editing['function_values'] ) : '' ) . '</textarea><p class="description">' . esc_html__( 'Eine Funktion pro Zeile. „Mannschaft“ ist immer verfügbar.', 'feuer-einsatz' ) . '</p></td></tr></tbody></table><p><button class="button button-primary" type="submit">' . esc_html( $editing ? __( 'Änderungen speichern', 'feuer-einsatz' ) : __( 'Teilnehmer anlegen', 'feuer-einsatz' ) ) . '</button></p></form>';
		$after_id = isset( $_GET['local_after'] ) ? absint( wp_unslash( $_GET['local_after'] ) ) : 0;
		$people = ( new People_Repository() )->list_local( $after_id, 51 );
		if ( is_wp_error( $people ) ) {
			self::render_inline_error( $people );
		} else {
			$has_more = count( $people ) > 50;
			$people = array_slice( $people, 0, 50 );
			echo '<h2>' . esc_html__( 'Lokale Teilnehmer', 'feuer-einsatz' ) . '</h2><table class="widefat striped"><thead><tr><th>' . esc_html__( 'Name', 'feuer-einsatz' ) . '</th><th>' . esc_html__( 'Dienststellung', 'feuer-einsatz' ) . '</th><th>' . esc_html__( 'Status', 'feuer-einsatz' ) . '</th><th>' . esc_html__( 'Aktion', 'feuer-einsatz' ) . '</th></tr></thead><tbody>';
			foreach ( $people as $person ) {
				$next_status = 'active' === $person['profile_status'] ? 'archived' : 'active';
				$edit_url = add_query_arg( array( 'page' => 'feuer-einsatz-local-people', 'edit_local_id' => (int) $person['id'] ), admin_url( 'admin.php' ) );
				echo '<tr><td><a href="' . esc_url( $edit_url ) . '">' . esc_html( trim( $person['first_name'] . ' ' . $person['last_name'] ) ) . '</a></td><td>' . esc_html( $person['job_title'] ) . '</td><td>' . esc_html( $person['profile_status'] ) . '</td><td><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="feuer_einsatz_set_local_person_status"><input type="hidden" name="person_id" value="' . esc_attr( (string) $person['id'] ) . '"><input type="hidden" name="profile_status" value="' . esc_attr( $next_status ) . '">';
				wp_nonce_field( 'feuer_einsatz_set_local_person_status_' . (int) $person['id'] . '_' . $next_status );
				echo '<button class="button" type="submit">' . esc_html( 'active' === $next_status ? __( 'Aktivieren', 'feuer-einsatz' ) : __( 'Archivieren', 'feuer-einsatz' ) ) . '</button></form></td></tr>';
			}
			echo '</tbody></table>';
			if ( $has_more && $people ) {
				$last = end( $people );
				$next_url = add_query_arg( array( 'page' => 'feuer-einsatz-local-people', 'local_after' => (int) $last['id'] ), admin_url( 'admin.php' ) );
				echo '<p><a class="button" href="' . esc_url( $next_url ) . '">' . esc_html__( 'Weitere Teilnehmer laden', 'feuer-einsatz' ) . '</a></p>';
			}
			if ( $after_id > 0 ) {
				echo '<p><a href="' . esc_url( add_query_arg( 'page', 'feuer-einsatz-local-people', admin_url( 'admin.php' ) ) ) . '">' . esc_html__( 'Zur ersten Seite', 'feuer-einsatz' ) . '</a></p>';
			}
		}
		echo '</div>';
	}

	/**
	 * Persists an organization through the organization service.
	 *
	 * @return void
	 */
	public static function save_organization(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sie dürfen Organisationen nicht verwalten.', 'feuer-einsatz' ) );
		}
		$organization_id = isset( $_POST['organization_id'] ) ? absint( wp_unslash( $_POST['organization_id'] ) ) : 0;
		check_admin_referer( 'feuer_einsatz_save_organization_' . $organization_id );
		$result = ( new Organization_Service() )->save(
			$organization_id,
			array(
				'name'       => isset( $_POST['name'] ) && is_scalar( $_POST['name'] ) ? wp_unslash( (string) $_POST['name'] ) : '',
				'color'      => isset( $_POST['color'] ) && is_scalar( $_POST['color'] ) ? wp_unslash( (string) $_POST['color'] ) : '',
				'post_link'  => isset( $_POST['post_link'] ) && is_scalar( $_POST['post_link'] ) ? wp_unslash( (string) $_POST['post_link'] ) : '',
				'is_archived' => isset( $_POST['is_archived'] ) ? 1 : 0,
				'sort_order' => isset( $_POST['sort_order'] ) && is_scalar( $_POST['sort_order'] ) ? wp_unslash( (string) $_POST['sort_order'] ) : 0,
			)
		);
		$args = array( 'page' => 'feuer-einsatz-organizations', 'organization_message' => is_wp_error( $result ) ? 'error' : 'saved' );
		if ( ! is_wp_error( $result ) ) {
			$args['organization_id'] = (int) $result;
		} else {
			$args['organization_error_notice'] = Admin_Notices::store_error( $result );
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Renders the organization list and editor.
	 *
	 * @return void
	 */
	public static function render_organizations(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sie dürfen Organisationen nicht verwalten.', 'feuer-einsatz' ) );
		}
		$organization_id = isset( $_GET['organization_id'] ) ? absint( wp_unslash( $_GET['organization_id'] ) ) : 0;
		$editing          = null;
		$service           = new Organization_Service();
		if ( $organization_id > 0 ) {
			$rows = $service->list_all();
			if ( is_wp_error( $rows ) ) {
				wp_die( esc_html( $rows->get_error_message() ) );
			} else {
				foreach ( $rows as $row ) {
					if ( (int) $row['id'] === $organization_id ) {
						$editing = $row;
						break;
					}
				}
			}
			if ( ! $editing ) {
				wp_die( esc_html__( 'Die Organisation wurde nicht gefunden.', 'feuer-einsatz' ) );
			}
		}

		echo '<div class="wrap">';
		\FeuerEinsatz\Admin\Admin_Ui::page_header( __( 'Kräfte vor Ort', 'feuer-einsatz' ), array( 'lead' => __( 'Organisationen und Fahrzeuge verwalten, die an Einsätzen teilnehmen können.', 'feuer-einsatz' ) ) );
		// The on/off switch lives in Einstellungen › Allgemein; here only its state, to avoid two places for one setting.
		echo '<p class="feuer-einsatz-feature-toggle">' . ( $service->is_enabled() ? '<span class="feuer-einsatz-status is-ok">' . esc_html__( 'Eingeschaltet', 'feuer-einsatz' ) . '</span> ' . esc_html__( 'Organisationen können in Einsätzen ausgewählt werden.', 'feuer-einsatz' ) : '<span class="feuer-einsatz-status is-off">' . esc_html__( 'Ausgeschaltet', 'feuer-einsatz' ) . '</span> ' . esc_html__( 'Organisationen werden in Einsätzen nicht angeboten.', 'feuer-einsatz' ) ) . ' <a href="' . esc_url( add_query_arg( array( 'page' => 'feuer-einsatz-settings', 'tab' => 'general' ), admin_url( 'admin.php' ) ) ) . '">' . esc_html__( 'In den Einstellungen ändern', 'feuer-einsatz' ) . '</a></p>';
		$message = isset( $_GET['organization_message'] ) ? sanitize_key( wp_unslash( $_GET['organization_message'] ) ) : '';
		$has_error_notice = self::render_error_notices( 'organization_error_notice' );
		if ( 'saved' === $message ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Organisation wurde gespeichert.', 'feuer-einsatz' ) . '</p></div>';
		} elseif ( 'error' === $message ) {
			if ( ! $has_error_notice ) {
				echo '<div class="notice notice-error"><p>' . esc_html__( 'Die Organisation wurde nicht gespeichert. Die ausführliche Fehlerbeschreibung ist abgelaufen oder nicht verfügbar. Prüfen Sie die Eingaben und versuchen Sie es erneut.', 'feuer-einsatz' ) . '</p></div>';
			}
		} elseif ( 'settings_saved' === $message ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Einstellung wurde gespeichert.', 'feuer-einsatz' ) . '</p></div>';
		}
		echo '<h2>' . esc_html( $editing ? __( 'Organisation bearbeiten', 'feuer-einsatz' ) : __( 'Organisation hinzufügen', 'feuer-einsatz' ) ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="feuer_einsatz_save_organization"><input type="hidden" name="organization_id" value="' . esc_attr( (string) ( $editing['id'] ?? 0 ) ) . '">';
		wp_nonce_field( 'feuer_einsatz_save_organization_' . (int) ( $editing['id'] ?? 0 ) );
		echo '<table class="form-table"><tbody><tr><th><label for="feuer-einsatz-org-name">' . esc_html__( 'Name', 'feuer-einsatz' ) . '</label></th><td><input class="regular-text" required maxlength="100" id="feuer-einsatz-org-name" name="name" value="' . esc_attr( $editing['name'] ?? '' ) . '"></td></tr><tr><th><label for="feuer-einsatz-org-color">' . esc_html__( 'Farbe', 'feuer-einsatz' ) . '</label></th><td><input type="color" id="feuer-einsatz-org-color" name="color" value="' . esc_attr( $editing['color'] ?? '#0a4b78' ) . '"></td></tr><tr><th><label for="feuer-einsatz-org-link">' . esc_html__( 'Link zum Beschreibungspost', 'feuer-einsatz' ) . '</label></th><td><input class="regular-text" type="url" id="feuer-einsatz-org-link" name="post_link" value="' . esc_attr( $editing['post_link'] ?? '' ) . '"></td></tr><tr><th><label for="feuer-einsatz-org-order">' . esc_html__( 'Sortierung', 'feuer-einsatz' ) . '</label></th><td><input type="number" id="feuer-einsatz-org-order" name="sort_order" value="' . esc_attr( (string) ( $editing['sort_order'] ?? 0 ) ) . '"></td></tr><tr><th>' . esc_html__( 'Status', 'feuer-einsatz' ) . '</th><td><label><input type="checkbox" name="is_archived" value="1"' . checked( (int) ( $editing['is_archived'] ?? 0 ), 1, false ) . '> ' . esc_html__( 'Archiviert', 'feuer-einsatz' ) . '</label><p class="description">' . esc_html__( 'Archivierte Organisationen bleiben in bestehenden Berichten erhalten, können aber nicht neu ausgewählt werden.', 'feuer-einsatz' ) . '</p></td></tr></tbody></table><p><button class="button button-primary">' . esc_html__( 'Speichern', 'feuer-einsatz' ) . '</button></p></form>';
		$organizations = $service->list_all();
		if ( is_wp_error( $organizations ) ) {
			self::render_inline_error( $organizations );
		} elseif ( ! empty( $organizations ) ) {
			echo '<h2>' . esc_html__( 'Vorhandene Organisationen', 'feuer-einsatz' ) . '</h2><table class="widefat striped"><thead><tr><th>' . esc_html__( 'Name', 'feuer-einsatz' ) . '</th><th>' . esc_html__( 'Farbe', 'feuer-einsatz' ) . '</th><th>' . esc_html__( 'Status', 'feuer-einsatz' ) . '</th><th>' . esc_html__( 'Sortierung', 'feuer-einsatz' ) . '</th></tr></thead><tbody>';
			foreach ( $organizations as $organization ) {
				$edit_url = add_query_arg( array( 'page' => 'feuer-einsatz-organizations', 'organization_id' => (int) $organization['id'] ), admin_url( 'admin.php' ) );
				echo '<tr><td><a href="' . esc_url( $edit_url ) . '">' . esc_html( $organization['name'] ) . '</a>' . ( '' !== $organization['post_link'] ? ' · <a href="' . esc_url( $organization['post_link'] ) . '" target="_blank" rel="noopener">' . esc_html__( 'Beitrag öffnen', 'feuer-einsatz' ) . '</a>' : '' ) . '</td><td><span aria-hidden="true" style="display:inline-block;width:1em;height:1em;background:' . esc_attr( $organization['color'] ) . '"></span> ' . esc_html( $organization['color'] ) . '</td><td>' . esc_html( 1 === (int) $organization['is_archived'] ? __( 'Archiviert', 'feuer-einsatz' ) : __( 'Aktiv', 'feuer-einsatz' ) ) . '</td><td>' . esc_html( (string) $organization['sort_order'] ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}
		echo '</div>';
	}

	/**
	 * Saves a draft through the application service.
	 *
	 * @return void
	 */
	public static function save(): void {
		$report_id = isset( $_POST['report_id'] ) ? absint( wp_unslash( $_POST['report_id'] ) ) : 0;
		check_admin_referer( 'feuer_einsatz_save_' . $report_id );

		$input = array();
		foreach ( array( 'title', 'content', 'excerpt', 'new_category' ) as $field ) {
			if ( isset( $_POST[ $field ] ) && is_scalar( $_POST[ $field ] ) ) {
				$input[ $field ] = wp_unslash( (string) $_POST[ $field ] );
			}
		}
		if ( isset( $_POST['category_ids'] ) ) {
			$input['category_ids'] = wp_unslash( $_POST['category_ids'] );
		} elseif ( isset( $_POST['category_ids_present'] ) ) {
			$input['category_ids'] = array();
		}
		if ( isset( $_POST['organization_ids'] ) ) {
			$input['organization_ids'] = wp_unslash( $_POST['organization_ids'] );
		} elseif ( isset( $_POST['organization_ids_present'] ) ) {
			$input['organization_ids'] = array();
		}
		if ( isset( $_POST['place'] ) && ! is_array( $_POST['place'] ) ) {
			$input['place'] = wp_unslash( $_POST['place'] );
		} elseif ( isset( $_POST['place'] ) ) {
			$input['place'] = array();
			foreach ( array( 'label', 'street', 'house_number', 'postal_code', 'city', 'district', 'event_date', 'event_time', 'latitude', 'longitude' ) as $place_field ) {
				if ( isset( $_POST['place'][ $place_field ] ) && is_scalar( $_POST['place'][ $place_field ] ) ) {
					$input['place'][ $place_field ] = wp_unslash( (string) $_POST['place'][ $place_field ] );
				}
			}
		}
		if ( isset( $_POST['public_place_mode'] ) ) {
			$input['public_place_mode'] = wp_unslash( $_POST['public_place_mode'] );
		}
		if ( isset( $_POST['map_length_meters'] ) ) {
			$input['map_length_meters'] = wp_unslash( $_POST['map_length_meters'] );
		}
		if ( isset( $_POST['map_radius_meters'] ) ) {
			$input['map_radius_meters'] = wp_unslash( $_POST['map_radius_meters'] );
		}

		$result = ( new Report_Service() )->save( $input, $report_id );
		if ( is_wp_error( $result ) ) {
			$saved_report_id = absint( $result->get_error_data( 'feuer_einsatz_partial_save' ) );
			$error_token = Admin_Notices::store_error( $result );
			$url = add_query_arg(
				array(
					'page'                  => self::PAGE_SLUG,
					'report_id'             => $saved_report_id > 0 ? $saved_report_id : $report_id,
					'feuer_einsatz_message' => 'error',
					'feuer_einsatz_error_notice' => $error_token,
				),
				admin_url( 'admin.php' )
			);
			wp_safe_redirect( $url );
			exit;
		}

		if ( isset( $_POST['team_present'] ) && is_array( $_POST['team'] ?? null ) ) {
			self::sync_team( (int) $result, wp_unslash( $_POST['team'] ) );
		} elseif ( isset( $_POST['team_present'] ) ) {
			self::sync_team( (int) $result, array() );
		}

		foreach ( array( 'map', 'photos' ) as $toggle_key ) {
			if ( isset( $_POST[ 'public_' . $toggle_key ] ) && is_scalar( $_POST[ 'public_' . $toggle_key ] ) ) {
				$toggle_value = sanitize_key( wp_unslash( (string) $_POST[ 'public_' . $toggle_key ] ) );
				update_post_meta( (int) $result, '_feuer_einsatz_public_' . $toggle_key, in_array( $toggle_value, array( 'show', 'hide' ), true ) ? $toggle_value : '' );
			}
		}
		\FeuerEinsatz\Maps\Static_Map::store( (int) $result );

		$url = add_query_arg(
			array(
				'page'                  => self::PAGE_SLUG,
				'report_id'             => $result,
				'feuer_einsatz_message' => 'saved',
			),
			admin_url( 'admin.php' )
		);
		wp_safe_redirect( $url );
		exit;
	}


	/**
	 * Brings the draft's participants in line with the team picker: selected
	 * members get their function, unselected ones are removed. Only drafts change.
	 *
	 * @param int   $report_id Report ID.
	 * @param array $team      person_id => function label, from the posted form.
	 * @return void
	 */
	private static function sync_team( int $report_id, array $team ): void {
		if ( 'draft' !== get_post_status( $report_id ) ) {
			return;
		}
		$service = new Assignment_Service();
		$current = $service->list_for_report( $report_id, 100 );
		if ( is_wp_error( $current ) ) {
			return;
		}
		$by_person = array();
		foreach ( $current as $assignment ) {
			$by_person[ (int) $assignment['person_id'] ] = $assignment;
		}
		foreach ( $by_person as $person_id => $assignment ) {
			if ( ! array_key_exists( (string) $person_id, $team ) ) {
				$service->remove_from_draft( $report_id, (int) $assignment['id'] );
			}
		}
		foreach ( $team as $person_id => $function ) {
			$person_id = absint( $person_id );
			if ( ! $person_id ) {
				continue;
			}
			$function = sanitize_text_field( (string) $function );
			if ( isset( $by_person[ $person_id ] ) && (string) $by_person[ $person_id ]['function_label'] === $function ) {
				continue;
			}
			if ( isset( $by_person[ $person_id ] ) ) {
				$service->remove_from_draft( $report_id, (int) $by_person[ $person_id ]['id'] );
			}
			$service->assign( $report_id, $person_id, $function );
		}
	}

	/**
	 * Adds one participant to a report through the assignment service.
	 *
	 * @return void
	 */
	public static function assign(): void {
		$report_id = isset( $_POST['report_id'] ) ? absint( wp_unslash( $_POST['report_id'] ) ) : 0;
		$person_id = isset( $_POST['person_id'] ) ? absint( wp_unslash( $_POST['person_id'] ) ) : 0;
		check_admin_referer( 'feuer_einsatz_assign_' . $report_id . '_' . $person_id );

		$report = get_post( $report_id );
		if ( ! $report || Report_Type::NAME !== $report->post_type || 'draft' !== $report->post_status ) {
			$error = new \WP_Error( 'feuer_einsatz_assignment_locked', __( 'Der Teilnehmer kann nicht zugeordnet werden, weil der Einsatz nicht gefunden wurde oder kein Entwurf mehr ist. Öffnen Sie den Entwurf erneut und prüfen Sie seinen aktuellen Status.', 'feuer-einsatz' ) );
			wp_safe_redirect( add_query_arg( array( 'page' => self::PAGE_SLUG, 'feuer_einsatz_message' => 'assignment_error', 'feuer_einsatz_error_notice' => Admin_Notices::store_error( $error ) ), admin_url( 'admin.php' ) ) );
			exit;
		}

		$function = isset( $_POST['function_label'] ) && is_scalar( $_POST['function_label'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['function_label'] ) ) : '';
		$result   = ( new Assignment_Service() )->assign( $report_id, $person_id, $function );
		$message  = is_wp_error( $result ) ? 'assignment_error' : 'assignment_added';
		$args     = array( 'page' => self::PAGE_SLUG, 'report_id' => $report_id, 'feuer_einsatz_message' => $message );
		if ( is_wp_error( $result ) ) {
			$args['feuer_einsatz_error_notice'] = Admin_Notices::store_error( $result );
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Removes an assignment from an editable draft.
	 *
	 * @return void
	 */
	public static function remove_assignment(): void {
		$report_id     = isset( $_POST['report_id'] ) ? absint( wp_unslash( $_POST['report_id'] ) ) : 0;
		$assignment_id = isset( $_POST['assignment_id'] ) ? absint( wp_unslash( $_POST['assignment_id'] ) ) : 0;
		check_admin_referer( 'feuer_einsatz_remove_assignment_' . $report_id . '_' . $assignment_id );

		$result  = ( new Assignment_Service() )->remove_from_draft( $report_id, $assignment_id );
		$message = is_wp_error( $result ) || ! $result ? 'assignment_error' : 'assignment_removed';
		$args    = array( 'page' => self::PAGE_SLUG, 'report_id' => $report_id, 'feuer_einsatz_message' => $message );
		if ( is_wp_error( $result ) ) {
			$args['feuer_einsatz_error_notice'] = Admin_Notices::store_error( $result );
		} elseif ( ! $result ) {
			$args['feuer_einsatz_error_notice'] = Admin_Notices::store_error( new \WP_Error( 'feuer_einsatz_assignment_missing', __( 'Diese Zuordnung ist nicht mehr vorhanden. Laden Sie die Seite neu und prüfen Sie die aktuelle Teilnehmerliste.', 'feuer-einsatz' ) ) );
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Moves an unpublished report to the WordPress trash.
	 *
	 * @return void
	 */
	public static function trash(): void {
		$report_id = isset( $_POST['report_id'] ) ? absint( wp_unslash( $_POST['report_id'] ) ) : 0;
		check_admin_referer( 'feuer_einsatz_trash_' . $report_id );
		$report = get_post( $report_id );
		if ( ! $report || Report_Type::NAME !== $report->post_type || 'draft' !== $report->post_status || ! current_user_can( 'delete_post', $report_id ) ) {
			wp_die( esc_html__( 'Dieser Entwurf kann nicht gelöscht werden.', 'feuer-einsatz' ) );
		}

		$trashed = wp_trash_post( $report_id );
		$args    = array( 'page' => self::PAGE_SLUG, 'feuer_einsatz_message' => $trashed ? 'trashed' : 'error' );
		if ( ! $trashed ) {
			$args['feuer_einsatz_error_notice'] = Admin_Notices::store_error( new \WP_Error( 'feuer_einsatz_trash_failed', __( 'Der Entwurf konnte nicht in den Papierkorb verschoben werden. Prüfen Sie, ob der Entwurf noch vorhanden ist und Ihr Benutzerkonto Löschrechte hat.', 'feuer-einsatz' ) ) );
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Restores a report from the WordPress trash.
	 *
	 * @return void
	 */
	public static function restore(): void {
		$report_id = isset( $_POST['report_id'] ) ? absint( wp_unslash( $_POST['report_id'] ) ) : 0;
		check_admin_referer( 'feuer_einsatz_restore_' . $report_id );
		$report = get_post( $report_id );
		if ( ! $report || Report_Type::NAME !== $report->post_type || 'trash' !== $report->post_status || ! current_user_can( 'delete_post', $report_id ) ) {
			$error = new \WP_Error( 'feuer_einsatz_restore_forbidden', __( 'Der Einsatz konnte nicht wiederhergestellt werden: Er befindet sich nicht mehr im Papierkorb oder Ihr Benutzerkonto hat keine Berechtigung für diesen Einsatz. Laden Sie die Liste neu und prüfen Sie den Status.', 'feuer-einsatz' ) );
			wp_safe_redirect( add_query_arg( array( 'page' => self::PAGE_SLUG, 'status' => 'trash', 'feuer_einsatz_message' => 'error', 'feuer_einsatz_error_notice' => Admin_Notices::store_error( $error ) ), admin_url( 'admin.php' ) ) );
			exit;
		}
		$restored = wp_untrash_post( $report_id );
		$args = array( 'page' => self::PAGE_SLUG, 'status' => 'trash', 'feuer_einsatz_message' => $restored ? 'restored' : 'error' );
		if ( ! $restored ) {
			$args['feuer_einsatz_error_notice'] = Admin_Notices::store_error( new \WP_Error( 'feuer_einsatz_restore_failed', __( 'WordPress konnte den Einsatz nicht aus dem Papierkorb wiederherstellen. Prüfen Sie den Status des Einsatzes, die Schreibrechte der WordPress-Datenbank und das Serverprotokoll.', 'feuer-einsatz' ) ) );
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Moves an editable report between draft and pending review.
	 *
	 * @return void
	 */
	public static function change_status(): void {
		$report_id = isset( $_POST['report_id'] ) ? absint( wp_unslash( $_POST['report_id'] ) ) : 0;
		$target = isset( $_POST['target_status'] ) && is_scalar( $_POST['target_status'] ) ? sanitize_key( wp_unslash( (string) $_POST['target_status'] ) ) : '';
		check_admin_referer( 'feuer_einsatz_change_status_' . $report_id . '_' . $target );
		$report = get_post( $report_id );
		$allowed = $report && Report_Type::NAME === $report->post_type && current_user_can( 'edit_post', $report_id ) && ( ( 'draft' === $report->post_status && 'pending' === $target ) || ( 'pending' === $report->post_status && 'draft' === $target ) );
		if ( ! $allowed ) {
			$error = new \WP_Error( 'feuer_einsatz_status_invalid', __( 'Der Status konnte nicht geändert werden. Der Einsatz ist nicht vorhanden, Sie dürfen ihn nicht bearbeiten oder sein aktueller Status erlaubt diesen Wechsel nicht. Laden Sie die Übersicht neu und prüfen Sie den Status.', 'feuer-einsatz' ) );
		} else {
			$result = wp_update_post( array( 'ID' => $report_id, 'post_status' => $target ), true );
			$error = is_wp_error( $result ) ? $result : ( $result && $target === get_post_status( $report_id ) ? null : new \WP_Error( 'feuer_einsatz_status_save_failed', __( 'WordPress konnte den neuen Status nicht speichern. Prüfen Sie die Schreibrechte der Datenbank und das Serverprotokoll.', 'feuer-einsatz' ) ) );
		}
		$args = array( 'page' => self::PAGE_SLUG, 'feuer_einsatz_message' => $error ? 'error' : ( 'pending' === $target ? 'submitted' : 'returned_to_draft' ) );
		if ( $error ) {
			$args['feuer_einsatz_error_notice'] = Admin_Notices::store_error( $error );
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Publishes a reviewed report after explicit confirmation of its public text.
	 *
	 * @return void
	 */
	public static function publish(): void {
		$report_id = isset( $_POST['report_id'] ) ? absint( wp_unslash( $_POST['report_id'] ) ) : 0;
		check_admin_referer( 'feuer_einsatz_publish_' . $report_id );
		if ( ! isset( $_POST['public_content_reviewed'] ) || '1' !== (string) wp_unslash( $_POST['public_content_reviewed'] ) ) {
			$result = new \WP_Error( 'feuer_einsatz_public_content_unreviewed', __( 'Die Veröffentlichung wurde abgebrochen. Prüfen Sie den öffentlichen Berichtstext auf genaue Adressen und personenbezogene Daten und bestätigen Sie die Prüfung.', 'feuer-einsatz' ) );
		} else {
			$result = ( new Report_Service() )->publish( $report_id );
		}
		$args = array( 'page' => self::PAGE_SLUG, 'feuer_einsatz_message' => is_wp_error( $result ) ? 'error' : 'published' );
		if ( is_wp_error( $result ) ) {
			$args['feuer_einsatz_error_notice'] = Admin_Notices::store_error( $result );
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Retrieves real named street geometry only after an editor action.
	 *
	 * @return void
	 */
	public static function resolve_street(): void {
		$report_id = isset( $_POST['report_id'] ) ? absint( wp_unslash( $_POST['report_id'] ) ) : 0;
		check_admin_referer( 'feuer_einsatz_resolve_street_' . $report_id );
		$result = ( new Street_Geometry_Resolver() )->resolve_for_editor( $report_id );
		$args = array( 'page' => self::PAGE_SLUG, 'report_id' => $report_id );
		if ( is_wp_error( $result ) ) {
			$args['feuer_einsatz_message'] = 'error';
			$args['feuer_einsatz_error_notice'] = Admin_Notices::store_error( $result );
		} else {
			$args['feuer_einsatz_message'] = 'geometry_saved';
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Retrieves real street geometry from the independent Overpass source.
	 */
	public static function resolve_overpass(): void {
		$report_id = isset( $_POST['report_id'] ) ? absint( wp_unslash( $_POST['report_id'] ) ) : 0;
		check_admin_referer( 'feuer_einsatz_resolve_overpass_' . $report_id );
		$result = ( new Overpass_Geometry_Resolver() )->resolve_for_editor( $report_id );
		$args = array( 'page' => self::PAGE_SLUG, 'report_id' => $report_id );
		if ( is_wp_error( $result ) ) {
			$args['feuer_einsatz_message'] = 'error';
			$args['feuer_einsatz_error_notice'] = Admin_Notices::store_error( $result );
		} else {
			$args['feuer_einsatz_message'] = 'geometry_saved';
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Uploads one private original and a public processed copy.
	 *
	 * @return void
	 */
	public static function upload_photo(): void {
		$report_id = isset( $_POST['report_id'] ) ? absint( wp_unslash( $_POST['report_id'] ) ) : 0;
		check_admin_referer( 'feuer_einsatz_upload_photo_' . $report_id );
		$file = isset( $_FILES['photo'] ) && is_array( $_FILES['photo'] ) ? $_FILES['photo'] : array();
		$result = ( new Photo_Service() )->upload( $report_id, $file );
		$report = get_post( $report_id );
		$show_editor = $report && Report_Type::NAME === $report->post_type && 'draft' === $report->post_status && current_user_can( 'edit_post', $report_id );
		$args = array( 'page' => self::PAGE_SLUG, 'feuer_einsatz_message' => is_wp_error( $result ) ? 'error' : 'photo_uploaded' );
		if ( $show_editor ) {
			$args['report_id'] = $report_id;
		}
		if ( is_wp_error( $result ) ) {
			$args['feuer_einsatz_error_notice'] = Admin_Notices::store_error( $result );
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Copies report content, categories, organizations and private place into a draft.
	 *
	 * @return void
	 */
	public static function duplicate(): void {
		$report_id = isset( $_POST['report_id'] ) ? absint( wp_unslash( $_POST['report_id'] ) ) : 0;
		check_admin_referer( 'feuer_einsatz_duplicate_' . $report_id );
		$source = get_post( $report_id );
		if ( ! $source || Report_Type::NAME !== $source->post_type || ! current_user_can( 'edit_post', $report_id ) || ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html__( 'Dieser Einsatz kann nicht dupliziert werden.', 'feuer-einsatz' ) );
		}
		$place = ( new Place_Service() )->get_private( $report_id );
		if ( is_wp_error( $place ) ) {
			self::duplicate_error( $place );
		}

		$new_id = wp_insert_post(
			array(
				'post_type'    => Report_Type::NAME,
				'post_status'  => 'draft',
				'post_title'   => sprintf( /* translators: %s: report title */ __( '%s (Kopie)', 'feuer-einsatz' ), $source->post_title ),
				'post_content' => $source->post_content,
				'post_excerpt' => $source->post_excerpt,
			),
			true
		);
		if ( is_wp_error( $new_id ) ) {
			self::duplicate_error( $new_id );
		}

		$terms = wp_get_object_terms( $report_id, Category_Taxonomy::NAME, array( 'fields' => 'ids' ) );
		$terms_result = is_wp_error( $terms ) ? $terms : wp_set_object_terms( (int) $new_id, $terms, Category_Taxonomy::NAME );
		if ( is_wp_error( $terms_result ) ) {
			self::duplicate_error( $terms_result, (int) $new_id );
		}
		$place_result = ( new Place_Service() )->save_private( (int) $new_id, $place );
		if ( is_wp_error( $place_result ) ) {
			self::duplicate_error( $place_result, (int) $new_id );
		}
		$organization_ids = get_post_meta( $report_id, '_feuer_einsatz_organization_ids', true );
		if ( is_array( $organization_ids ) ) {
			$organization_ids = array_values( array_unique( array_filter( array_map( 'absint', $organization_ids ) ) ) );
			update_post_meta( (int) $new_id, '_feuer_einsatz_organization_ids', $organization_ids );
			if ( $organization_ids !== get_post_meta( (int) $new_id, '_feuer_einsatz_organization_ids', true ) ) {
				self::duplicate_error( new \WP_Error( 'feuer_einsatz_duplicate_organizations_failed', __( 'Die Kräfte vor Ort konnten nicht in den neuen Entwurf übernommen werden. Prüfen Sie die Schreibrechte der WordPress-Datenbank und das Serverprotokoll.', 'feuer-einsatz' ) ), (int) $new_id );
			}
		}
		wp_safe_redirect( add_query_arg( array( 'page' => self::PAGE_SLUG, 'report_id' => (int) $new_id, 'feuer_einsatz_message' => 'duplicated' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Reports a failed duplication and removes the incomplete copy.
	 *
	 * @param \WP_Error $error Complete failure description.
	 * @param int       $new_id Incomplete copy, if already created.
	 * @return never
	 */
	private static function duplicate_error( \WP_Error $error, int $new_id = 0 ): never {
		if ( $new_id > 0 ) {
			if ( ! wp_delete_post( $new_id, true ) ) {
				$error->add( 'feuer_einsatz_duplicate_cleanup_failed', sprintf( /* translators: %d: ID of an incomplete draft */ __( 'Der unvollständige Entwurf mit der ID %d konnte nicht entfernt werden. Öffnen Sie die Entwurfsliste und löschen Sie ihn manuell.', 'feuer-einsatz' ), $new_id ) );
			}
		}
		wp_safe_redirect( add_query_arg( array( 'page' => self::PAGE_SLUG, 'feuer_einsatz_message' => 'error', 'feuer_einsatz_error_notice' => Admin_Notices::store_error( $error ) ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Renders the report list or an editor for a single report.
	 *
	 * @return void
	 */
	public static function render(): void {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html__( 'Sie dürfen diese Seite nicht öffnen.', 'feuer-einsatz' ) );
		}

		$report_id = isset( $_GET['report_id'] ) ? absint( wp_unslash( $_GET['report_id'] ) ) : 0;
		$report    = $report_id > 0 ? get_post( $report_id ) : null;

		if ( $report_id > 0 && ( ! $report || Report_Type::NAME !== $report->post_type || ! current_user_can( 'edit_post', $report_id ) || in_array( $report->post_status, array( 'future', 'trash' ), true ) ) ) {
			wp_die( esc_html__( 'Der Einsatz wurde nicht gefunden oder Sie dürfen ihn nicht bearbeiten.', 'feuer-einsatz' ) );
		}

		echo '<div class="wrap">';
		$is_list = 0 === $report_id && ! ( isset( $_GET['new'] ) && current_user_can( 'edit_posts' ) );
		if ( $is_list ) {
			\FeuerEinsatz\Admin\Admin_Ui::page_header( __( 'Einsatzberichte', 'feuer-einsatz' ), array( 'actions' => array( array( 'label' => __( 'Neuen Einsatz anlegen', 'feuer-einsatz' ), 'url' => self::editor_url(), 'primary' => true ) ) ) );
		} else {
			// Editor: the report title as heading, the sections as jump links.
			$sections = array( 'details' => __( 'Einsatzdetails', 'feuer-einsatz' ), 'place' => __( 'Einsatzort', 'feuer-einsatz' ) );
			if ( $report ) {
				$sections['team'] = __( 'Mannschaft', 'feuer-einsatz' );
			}
			$sections['forces'] = __( 'Kräfte vor Ort', 'feuer-einsatz' );
			if ( $report ) {
				$sections['photos'] = __( 'Fotos', 'feuer-einsatz' );
			}
			$sections['categories'] = __( 'Kategorien', 'feuer-einsatz' );
			$tabs = array();
			foreach ( $sections as $key => $label ) {
				$tabs[ $key ] = array( 'label' => $label, 'url' => '#fe-sec-' . $key );
			}
			$heading = $report ? ( '' !== trim( $report->post_title ) ? $report->post_title : __( '(ohne Titel)', 'feuer-einsatz' ) ) : __( 'Neuer Einsatz', 'feuer-einsatz' );
			echo '<p class="fe-backlink"><a href="' . esc_url( add_query_arg( 'page', self::PAGE_SLUG, admin_url( 'admin.php' ) ) ) . '">‹ ' . esc_html__( 'Alle Einsätze', 'feuer-einsatz' ) . '</a></p>';
			\FeuerEinsatz\Admin\Admin_Ui::page_header( $heading, array( 'tabs' => $tabs, 'current' => 'details', 'tabs_label' => __( 'Abschnitte des Einsatzes', 'feuer-einsatz' ) ) );
		}
		self::render_notice();

		if ( $report_id > 0 ) {
			self::render_form( $report );
		} elseif ( isset( $_GET['new'] ) && current_user_can( 'edit_posts' ) ) {
			self::render_form( null );
		} else {
			self::render_list();
		}

		echo '</div>';
	}

	/**
	 * Renders the draft list.
	 *
	 * @return void
	 */
	private static function render_list(): void {
		global $wpdb;

		$search      = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$status      = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : 'any';
		$status      = in_array( $status, array( 'any', 'draft', 'pending', 'private', 'publish', 'trash' ), true ) ? $status : 'any';
		$category_id = isset( $_GET['category_id'] ) ? absint( wp_unslash( $_GET['category_id'] ) ) : 0;
		if ( $category_id > 0 ) {
			$selected_category = get_term( $category_id, Category_Taxonomy::NAME );
			if ( is_wp_error( $selected_category ) ) {
				self::render_inline_error( $selected_category );
				return;
			}
			if ( ! $selected_category instanceof \WP_Term ) {
				self::render_inline_error( new \WP_Error( 'feuer_einsatz_category_filter_missing', __( 'Die ausgewählte Kategorie wurde nicht gefunden. Entfernen Sie den Kategoriefilter und laden Sie die Liste erneut.', 'feuer-einsatz' ) ) );
				return;
			}
		}
		$paged       = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1;
		$args        = array(
			'post_type'      => Report_Type::NAME,
			'post_status'    => 'any' === $status ? array( 'draft', 'pending', 'private', 'publish' ) : $status,
			'posts_per_page' => 20,
			'paged'          => $paged,
			'orderby'        => 'modified',
			'order'          => 'DESC',
			'perm'           => 'editable',
		);
		if ( '' !== $search ) {
			$args['s'] = $search;
		}
		if ( $category_id > 0 ) {
			$args['tax_query'] = array(
				array(
					'taxonomy' => Category_Taxonomy::NAME,
					'field'    => 'term_id',
					'terms'    => $category_id,
				),
			);
		}
		$query   = new \WP_Query( $args );
		if ( '' !== $wpdb->last_error ) {
			self::render_inline_error( new \WP_Error( 'feuer_einsatz_reports_read_failed', __( 'Die Einsatzberichte konnten nicht aus der WordPress-Datenbank geladen werden. Prüfen Sie die Datenbankverbindung und das WordPress-Serverprotokoll; die Liste ist unvollständig.', 'feuer-einsatz' ) ) );
			return;
		}
		$reports = $query->posts;

		$counts = wp_count_posts( Report_Type::NAME );
		echo '<ul class="subsubsub"><li>' . esc_html__( 'Entwürfe:', 'feuer-einsatz' ) . ' <strong>' . esc_html( (string) ( $counts->draft ?? 0 ) ) . '</strong> | ' . esc_html__( 'Zur Prüfung:', 'feuer-einsatz' ) . ' <strong>' . esc_html( (string) ( $counts->pending ?? 0 ) ) . '</strong> | ' . esc_html__( 'Privat:', 'feuer-einsatz' ) . ' <strong>' . esc_html( (string) ( $counts->private ?? 0 ) ) . '</strong> | ' . esc_html__( 'Veröffentlicht:', 'feuer-einsatz' ) . ' <strong>' . esc_html( (string) ( $counts->publish ?? 0 ) ) . '</strong> | ' . esc_html__( 'Papierkorb:', 'feuer-einsatz' ) . ' <strong>' . esc_html( (string) ( $counts->trash ?? 0 ) ) . '</strong></li></ul>';

		$categories = get_terms( array( 'taxonomy' => Category_Taxonomy::NAME, 'hide_empty' => false ) );
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '"><input type="hidden" name="page" value="' . esc_attr( self::PAGE_SLUG ) . '"><p class="search-box"><label class="screen-reader-text" for="feuer-einsatz-search">' . esc_html__( 'Einsätze suchen', 'feuer-einsatz' ) . '</label><input id="feuer-einsatz-search" type="search" name="s" value="' . esc_attr( $search ) . '"><select name="status"><option value="any">' . esc_html__( 'Alle Status', 'feuer-einsatz' ) . '</option>';
		foreach ( array( 'draft' => __( 'Entwurf', 'feuer-einsatz' ), 'pending' => __( 'Zur Prüfung', 'feuer-einsatz' ), 'private' => __( 'Privat', 'feuer-einsatz' ), 'publish' => __( 'Veröffentlicht', 'feuer-einsatz' ), 'trash' => __( 'Papierkorb', 'feuer-einsatz' ) ) as $key => $label ) {
			echo '<option value="' . esc_attr( $key ) . '"' . selected( $status, $key, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select><select name="category_id"><option value="0">' . esc_html__( 'Alle Kategorien', 'feuer-einsatz' ) . '</option>';
		if ( is_array( $categories ) && ! is_wp_error( $categories ) ) {
			foreach ( $categories as $category ) {
				echo '<option value="' . esc_attr( (string) $category->term_id ) . '"' . selected( $category_id, (int) $category->term_id, false ) . '>' . esc_html( $category->name ) . '</option>';
			}
		}
		echo '</select><button class="button">' . esc_html__( 'Filtern', 'feuer-einsatz' ) . '</button></p></form>';
		if ( is_wp_error( $categories ) ) {
			self::render_inline_error( $categories );
		}
		if ( empty( $reports ) ) {
			echo '<p>' . esc_html( 'trash' === $status ? __( 'Im Papierkorb sind keine Einsätze vorhanden.', 'feuer-einsatz' ) : __( 'Für diese Auswahl wurden keine Einsätze gefunden.', 'feuer-einsatz' ) ) . '</p>';
			return;
		}

		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Titel', 'feuer-einsatz' ) . '</th><th>' . esc_html__( 'Zuletzt geändert', 'feuer-einsatz' ) . '</th><th>' . esc_html__( 'Status', 'feuer-einsatz' ) . '</th><th>' . esc_html__( 'Aktionen', 'feuer-einsatz' ) . '</th></tr></thead><tbody>';
		foreach ( $reports as $item ) {
			$title = '' !== $item->post_title ? $item->post_title : __( '(ohne Titel)', 'feuer-einsatz' );
			$status_object = get_post_status_object( $item->post_status );
			$title_url = 'publish' === $item->post_status ? get_permalink( $item ) : self::editor_url( (int) $item->ID );
			$modified = get_post_modified_time( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), false, $item, true );
			if ( false === $modified ) $modified = __( 'Änderungsdatum nicht verfügbar', 'feuer-einsatz' );
			echo '<tr><td>' . ( 'trash' === $item->post_status ? esc_html( $title ) : '<a href="' . esc_url( $title_url ) . '">' . esc_html( $title ) . '</a>' ) . '</td><td>' . esc_html( $modified ) . '</td><td>' . esc_html( $status_object ? $status_object->label : $item->post_status ) . '</td><td>';
			if ( 'trash' === $item->post_status ) {
				if ( current_user_can( 'delete_post', $item->ID ) ) {
					echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="feuer_einsatz_restore"><input type="hidden" name="report_id" value="' . esc_attr( (string) $item->ID ) . '">';
					wp_nonce_field( 'feuer_einsatz_restore_' . (int) $item->ID );
					echo '<button class="button">' . esc_html__( 'Wiederherstellen', 'feuer-einsatz' ) . '</button></form>';
				}
			} else {
				echo '<form style="display:inline" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="feuer_einsatz_duplicate"><input type="hidden" name="report_id" value="' . esc_attr( (string) $item->ID ) . '">';
				wp_nonce_field( 'feuer_einsatz_duplicate_' . (int) $item->ID );
				echo '<button class="button">' . esc_html__( 'Duplizieren', 'feuer-einsatz' ) . '</button></form> ';
				if ( in_array( $item->post_status, array( 'draft', 'pending' ), true ) && current_user_can( 'edit_post', $item->ID ) ) {
					$target_status = 'draft' === $item->post_status ? 'pending' : 'draft';
					echo '<form style="display:inline" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="feuer_einsatz_change_status"><input type="hidden" name="report_id" value="' . esc_attr( (string) $item->ID ) . '"><input type="hidden" name="target_status" value="' . esc_attr( $target_status ) . '">';
					wp_nonce_field( 'feuer_einsatz_change_status_' . (int) $item->ID . '_' . $target_status );
					echo '<button class="button" type="submit">' . esc_html( 'pending' === $target_status ? __( 'Zur Prüfung geben', 'feuer-einsatz' ) : __( 'Zurück zum Entwurf', 'feuer-einsatz' ) ) . '</button></form> ';
				}
				if ( 'pending' === $item->post_status && current_user_can( 'edit_post', $item->ID ) && current_user_can( 'publish_posts' ) ) {
					echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="feuer_einsatz_publish"><input type="hidden" name="report_id" value="' . esc_attr( (string) $item->ID ) . '">';
					wp_nonce_field( 'feuer_einsatz_publish_' . (int) $item->ID );
					echo '<label><input type="checkbox" name="public_content_reviewed" value="1" required> ' . esc_html__( 'Öffentlichen Text auf genaue Adressen und Personendaten geprüft', 'feuer-einsatz' ) . '</label> <button class="button button-primary" type="submit">' . esc_html__( 'Veröffentlichen', 'feuer-einsatz' ) . '</button></form>';
				}
			}
			if ( 'draft' === $item->post_status && current_user_can( 'delete_post', $item->ID ) ) {
				echo '<form style="display:inline" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="feuer_einsatz_trash"><input type="hidden" name="report_id" value="' . esc_attr( (string) $item->ID ) . '">';
				wp_nonce_field( 'feuer_einsatz_trash_' . (int) $item->ID );
				echo '<button class="button" onclick="return confirm(\'' . esc_js( __( 'Diesen Entwurf in den Papierkorb verschieben?', 'feuer-einsatz' ) ) . '\')">' . esc_html__( 'In Papierkorb', 'feuer-einsatz' ) . '</button></form>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		if ( $query->max_num_pages > 1 ) {
			echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post(
				paginate_links(
					array(
						'base'      => add_query_arg( array( 'page' => self::PAGE_SLUG, 'paged' => '%#%' ), admin_url( 'admin.php' ) ),
						'format'    => '',
						'current'   => $paged,
						'total'     => (int) $query->max_num_pages,
						'add_args'  => array_filter( array( 's' => $search, 'status' => 'any' !== $status ? $status : '', 'category_id' => $category_id ?: '' ), static fn ( $value ): bool => '' !== (string) $value ),
						'prev_text' => __( '‹ Zurück', 'feuer-einsatz' ),
						'next_text' => __( 'Weiter ›', 'feuer-einsatz' ),
					)
				)
			) . '</div></div>';
		}
	}

	/**
	 * Renders the title, body and excerpt form.
	 *
	 * @param \WP_Post|null $report Existing report, or null for a new draft.
	 * @return void
	 */
	private static function render_form( ?\WP_Post $report ): void {
		$report_id = $report ? (int) $report->ID : 0;
		$place     = $report ? ( new Place_Service() )->get_private( $report_id ) : array( 'label' => '', 'street' => '', 'house_number' => '', 'postal_code' => '', 'city' => (string) \FeuerEinsatz\Settings\Settings::get( \FeuerEinsatz\Settings\Settings::GENERAL, 'default_city' ), 'district' => '', 'event_date' => '', 'event_time' => '', 'latitude' => '', 'longitude' => '' );
		$place_read_error = is_wp_error( $place ) ? $place : null;
		$public_place_mode = $report ? get_post_meta( $report_id, '_feuer_einsatz_public_place_mode', true ) : 'hidden';
		$public_place_mode = in_array( $public_place_mode, Public_Place_Service::MODES, true ) ? $public_place_mode : 'hidden';
		$map_length = $report ? (int) get_post_meta( $report_id, '_feuer_einsatz_map_length_meters', true ) : 100;
		$map_length = $map_length >= 20 && $map_length <= 5000 ? $map_length : 100;
		$map_radius = $report ? (int) get_post_meta( $report_id, '_feuer_einsatz_map_radius_meters', true ) : 250;
		$map_radius = $map_radius >= 100 && $map_radius <= 5000 ? $map_radius : 250;
		$location_mode = $report ? (string) get_post_meta( $report_id, '_feuer_einsatz_location_mode', true ) : '';
		$location_mode = 'point' === $location_mode ? 'point' : 'address';
		$form       = 'feuer-einsatz-report-form';
		$f          = ' form="' . $form . '"';
		$status     = $report ? $report->post_status : 'new';
		// Published reports open in the same editor (as in 3.3.61): saving keeps them
		// published. Participants and photos change only in drafts.
		$team_edit  = ! $report || 'draft' === $status;

		// The main form stays empty: every field names it with form="…", so the
		// layout can hold separate forms (photos, map, status) without nesting.
		echo '<form id="' . esc_attr( $form ) . '" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="feuer_einsatz_save">';
		echo '<input type="hidden" name="report_id" value="' . esc_attr( (string) $report_id ) . '">';
		wp_nonce_field( 'feuer_einsatz_save_' . $report_id );
		echo '</form>';

		// Sticky action bar.
		$status_object = $report ? get_post_status_object( $report->post_status ) : null;
		$status_label  = self::status_label( $status, $status_object );
		$modified      = $report ? get_post_modified_time( 'U', true, $report ) : false;
		echo '<div class="fe-editor-bar" data-fe-editor-bar><div class="fe-editor-bar__status"><span class="fe-status-pill is-' . esc_attr( $status ) . '"><span class="fe-status-dot" aria-hidden="true"></span>';
		if ( $modified ) {
			/* translators: 1: status, 2: date and time of the last save. */
			echo esc_html( sprintf( __( '%1$s · %2$s', 'feuer-einsatz' ), $status_label, wp_date( 'd.m.Y · H:i', (int) $modified ) ) );
		} else {
			echo esc_html( $status_label );
		}
		echo '</span><span class="fe-editor-bar__dirty" data-fe-dirty hidden>' . esc_html__( 'Ungespeicherte Änderungen', 'feuer-einsatz' ) . '</span></div>';
		echo '<div class="fe-editor-bar__actions"><button class="button button-primary" type="submit"' . $f . '>' . esc_html( $report ? __( 'Änderungen speichern', 'feuer-einsatz' ) : __( 'Entwurf anlegen', 'feuer-einsatz' ) ) . '</button></div></div>';

		echo '<div class="fe-editor"><div class="fe-editor__main">';

		// ---- Einsatzdetails: place, date, live map --------------------------
		echo '<section class="feuer-einsatz-section fe-card" id="fe-sec-details"><h2>' . esc_html__( 'Einsatzdetails', 'feuer-einsatz' ) . '</h2>';
		if ( $place_read_error ) {
			self::render_inline_error( $place_read_error );
			echo '<p>' . esc_html__( 'Die Ortsfelder sind gesperrt, damit vorhandene Adressdaten durch ein leeres Formular nicht überschrieben werden.', 'feuer-einsatz' ) . '</p>';
		} else {
			echo '<div class="fe-callout"><p class="fe-eyebrow">' . esc_html__( 'Einsatzort & Karte', 'feuer-einsatz' ) . '</p><h3>' . esc_html__( 'Ort für diesen Einsatz festlegen', 'feuer-einsatz' ) . '</h3><p class="fe-hint">' . esc_html__( 'Standardmäßig wird die Adresse verwendet. Bei besonderen Lagen (Autobahn, Wald, Gelände) setzen Sie den Einsatzort direkt auf der Karte.', 'feuer-einsatz' ) . '</p><div class="fe-choices fe-choices--2">';
			foreach ( array( 'address' => array( __( 'Adresse', 'feuer-einsatz' ), __( 'Straße, Hausnummer und Ort verwenden', 'feuer-einsatz' ) ), 'point' => array( __( 'Punkt auf Karte wählen', 'feuer-einsatz' ), __( 'Adresse behalten und den tatsächlichen Einsatzort anklicken', 'feuer-einsatz' ) ) ) as $mode => $labels ) {
				echo '<label class="fe-choice"><input type="radio" name="location_mode" value="' . esc_attr( $mode ) . '"' . checked( $location_mode, $mode, false ) . $f . ' data-fe-location-mode><span class="fe-choice__card fe-choice__card--row"><span class="fe-choice__icon fe-choice__icon--' . esc_attr( 'point' === $mode ? 'pin' : 'house' ) . '" aria-hidden="true"></span><span><strong>' . esc_html( $labels[0] ) . '</strong><small>' . esc_html( $labels[1] ) . '</small></span></span></label>';
			}
			echo '</div></div>';
			echo '<div class="fe-row fe-row--street"><div class="fe-field"><label class="fe-label" for="feuer-einsatz-place-street">' . esc_html__( 'Straße', 'feuer-einsatz' ) . '</label><input class="fe-input" id="feuer-einsatz-place-street" name="place[street]" type="text" autocomplete="off" value="' . esc_attr( $place['street'] ) . '"' . $f . '></div>';
			echo '<div class="fe-field"><label class="fe-label" for="feuer-einsatz-place-house-number">' . esc_html__( 'Hausnummer', 'feuer-einsatz' ) . '</label><input class="fe-input" id="feuer-einsatz-place-house-number" name="place[house_number]" type="text" value="' . esc_attr( $place['house_number'] ) . '"' . $f . '></div>';
			echo '<div class="fe-field"><label class="fe-label" for="feuer-einsatz-place-postal">' . esc_html__( 'PLZ', 'feuer-einsatz' ) . '</label><input class="fe-input" id="feuer-einsatz-place-postal" name="place[postal_code]" type="text" inputmode="numeric" value="' . esc_attr( $place['postal_code'] ) . '"' . $f . '></div></div>';
			echo '<p class="fe-hint">' . esc_html__( 'Die Straße ist für Karte, Titelvorschlag und Statistik relevant. Die Hausnummer wird nur intern verwendet und nie veröffentlicht.', 'feuer-einsatz' ) . '</p>';
			echo '<div class="fe-row fe-row--place"><div class="fe-field"><label class="fe-label" for="feuer-einsatz-place-district">' . esc_html__( 'Stadtteil', 'feuer-einsatz' ) . '</label><input class="fe-input" id="feuer-einsatz-place-district" name="place[district]" type="text" maxlength="100" placeholder="' . esc_attr__( 'z. B. Lurup', 'feuer-einsatz' ) . '" value="' . esc_attr( $place['district'] ) . '"' . $f . '></div>';
			echo '<div class="fe-field"><label class="fe-label" for="feuer-einsatz-place-city">' . esc_html__( 'Stadt', 'feuer-einsatz' ) . '</label><input class="fe-input" id="feuer-einsatz-place-city" name="place[city]" type="text" value="' . esc_attr( $place['city'] ) . '"' . $f . '></div>';
			echo '<div class="fe-field"><label class="fe-label" for="feuer-einsatz-event-date">' . esc_html__( 'Datum', 'feuer-einsatz' ) . '</label><input class="fe-input" type="date" id="feuer-einsatz-event-date" name="place[event_date]" value="' . esc_attr( $place['event_date'] ) . '"' . $f . '></div>';
			echo '<div class="fe-field"><label class="fe-label" for="feuer-einsatz-event-time">' . esc_html__( 'Uhrzeit', 'feuer-einsatz' ) . '</label><input class="fe-input" type="time" id="feuer-einsatz-event-time" name="place[event_time]" value="' . esc_attr( $place['event_time'] ) . '"' . $f . '></div></div>';
			echo '<p class="fe-hint">' . esc_html__( 'Der Stadtteil wird intern gespeichert und nicht automatisch veröffentlicht. Datum und Uhrzeit gehören zusammen.', 'feuer-einsatz' ) . '</p>';

			// Advanced: label, coordinates, public area.
			echo '<details class="fe-disclosure"' . ( 'hidden' !== $public_place_mode ? '' : '' ) . '><summary>' . esc_html__( 'Erweiterter Einsatzbereich, Koordinaten und Datenschutz', 'feuer-einsatz' ) . '</summary>';
			echo '<div class="fe-row fe-row--3"><div class="fe-field"><label class="fe-label" for="feuer-einsatz-place-label">' . esc_html__( 'Ortsbezeichnung', 'feuer-einsatz' ) . '</label><input class="fe-input" id="feuer-einsatz-place-label" name="place[label]" type="text" placeholder="' . esc_attr__( 'z. B. Schule, A7', 'feuer-einsatz' ) . '" value="' . esc_attr( $place['label'] ) . '"' . $f . '></div>';
			echo '<div class="fe-field"><label class="fe-label" for="feuer-einsatz-place-lat">' . esc_html__( 'Breitengrad', 'feuer-einsatz' ) . '</label><input class="fe-input" id="feuer-einsatz-place-lat" name="place[latitude]" type="text" inputmode="decimal" value="' . esc_attr( $place['latitude'] ) . '"' . $f . '></div>';
			echo '<div class="fe-field"><label class="fe-label" for="feuer-einsatz-place-lon">' . esc_html__( 'Längengrad', 'feuer-einsatz' ) . '</label><input class="fe-input" id="feuer-einsatz-place-lon" name="place[longitude]" type="text" inputmode="decimal" value="' . esc_attr( $place['longitude'] ) . '"' . $f . '></div></div>';
			$modes = array(
				'hidden'  => array( __( 'Verbergen', 'feuer-einsatz' ), __( 'Kein Ort auf der Karte', 'feuer-einsatz' ) ),
				'street'  => array( __( 'Ganze Straße', 'feuer-einsatz' ), __( 'Die Straße wird markiert', 'feuer-einsatz' ) ),
				'segment' => array( __( 'Straßenabschnitt', 'feuer-einsatz' ), __( 'Nur ein Stück der Straße', 'feuer-einsatz' ) ),
				'radius'  => array( __( 'Ungefährer Radius', 'feuer-einsatz' ), __( 'Kreis um einen verschobenen Punkt', 'feuer-einsatz' ) ),
			);
			echo '<fieldset class="fe-choice-group"><legend class="fe-label">' . esc_html__( 'Öffentlicher Einsatzbereich', 'feuer-einsatz' ) . '</legend><div class="fe-choices">';
			foreach ( $modes as $mode => $mode_label ) {
				echo '<label class="fe-choice"><input type="radio" name="public_place_mode" value="' . esc_attr( $mode ) . '"' . checked( $public_place_mode, $mode, false ) . $f . ' data-fe-mode><span class="fe-choice__card"><span class="fe-choice__icon fe-choice__icon--' . esc_attr( $mode ) . '" aria-hidden="true"></span><strong>' . esc_html( $mode_label[0] ) . '</strong><small>' . esc_html( $mode_label[1] ) . '</small></span></label>';
			}
			echo '</div><div class="fe-row fe-row--2"><div class="fe-field" data-fe-show-for="segment"><label class="fe-label" for="feuer-einsatz-map-length">' . esc_html__( 'Länge des Abschnitts', 'feuer-einsatz' ) . '</label><span class="fe-input-unit"><input class="fe-input" id="feuer-einsatz-map-length" name="map_length_meters" type="number" min="20" max="5000" step="1" value="' . esc_attr( (string) $map_length ) . '"' . $f . '><span>m</span></span></div>';
			echo '<div class="fe-field" data-fe-show-for="radius"><label class="fe-label" for="feuer-einsatz-map-radius">' . esc_html__( 'Öffentlicher Radius', 'feuer-einsatz' ) . '</label><span class="fe-input-unit"><input class="fe-input" id="feuer-einsatz-map-radius" name="map_radius_meters" type="number" min="100" max="5000" step="1" value="' . esc_attr( (string) $map_radius ) . '"' . $f . '><span>m</span></span></div></div>';
			echo '<p class="fe-hint">' . esc_html__( 'Der Radius verwendet einen gerundeten, verschobenen Mittelpunkt (mindestens 100 m). Der genaue interne Einsatzpunkt wird nie öffentlich übertragen.', 'feuer-einsatz' ) . '</p></fieldset></details>';

			// Live map.
			$lines = array();
			$geometry_note = '';
			if ( $report ) {
				$geometry = ( new Geometry_Repository() )->get( $report_id, $place['street'], $place['city'] );
				if ( is_wp_error( $geometry ) ) {
					$geometry_note = $geometry->get_error_message();
				} else {
					foreach ( $geometry['geometry'] as $line ) {
						$points = array();
						foreach ( (array) ( $line['points'] ?? array() ) as $point ) {
							$points[] = array( (float) $point['lat'], (float) $point['lng'] );
						}
						if ( $points ) {
							$lines[] = $points;
						}
					}
					/* translators: 1: number of lines, 2: data source. */
					$geometry_note = sprintf( __( '%1$d Straßenlinien gespeichert (Quelle: %2$s).', 'feuer-einsatz' ), count( $lines ), $geometry['source'] );
				}
			}
			$map_data = array( 'lat' => $place['latitude'], 'lng' => $place['longitude'], 'lines' => $lines, 'mode' => $location_mode );
			echo '<div class="fe-livemap" id="fe-sec-map"><div class="fe-livemap__head"><div><p class="fe-eyebrow">' . esc_html__( 'Live-Kartenvorschau', 'feuer-einsatz' ) . '</p><h3>' . esc_html__( 'Markierung für diesen Einsatzort', 'feuer-einsatz' ) . '</h3><p class="fe-hint" data-fe-map-hint>' . esc_html( '' !== $geometry_note ? $geometry_note : __( 'Rot: interner Einsatzpunkt (nur hier sichtbar). Blau: gespeicherte Straßenlinie.', 'feuer-einsatz' ) ) . '</p></div>';
			if ( $report && 'draft' === $status ) {
				echo '<div class="fe-inline-actions">';
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="feuer_einsatz_resolve_street"><input type="hidden" name="report_id" value="' . esc_attr( (string) $report_id ) . '">';
				wp_nonce_field( 'feuer_einsatz_resolve_street_' . $report_id );
				echo '<button class="button button-small" type="submit" title="' . esc_attr__( 'Gesendet werden nur Straßenname und Ort, nie Hausnummer oder Koordinaten.', 'feuer-einsatz' ) . '">' . esc_html__( 'Straße suchen', 'feuer-einsatz' ) . '</button></form>';
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="feuer_einsatz_resolve_overpass"><input type="hidden" name="report_id" value="' . esc_attr( (string) $report_id ) . '">';
				wp_nonce_field( 'feuer_einsatz_resolve_overpass_' . $report_id );
				echo '<button class="button button-small" type="submit" title="' . esc_attr__( 'Unabhängiger Abruf echter Straßenwege über Overpass. Auch hier werden weder Hausnummer noch Koordinaten gesendet.', 'feuer-einsatz' ) . '">' . esc_html__( 'Über Overpass', 'feuer-einsatz' ) . '</button></form></div>';
			}
			echo '</div><div class="fe-livemap__canvas" data-fe-livemap="' . esc_attr( (string) wp_json_encode( $map_data ) ) . '"><p class="fe-livemap__empty">' . esc_html__( 'Karte wird geladen …', 'feuer-einsatz' ) . '</p></div><p class="fe-hint fe-livemap__foot" data-fe-point-hint' . ( 'point' === $location_mode ? '' : ' hidden' ) . '>' . esc_html__( 'Klicken Sie in die Karte, um den Einsatzpunkt zu setzen. Der Punkt lässt sich verschieben.', 'feuer-einsatz' ) . '</p></div>';
		}

		// Darstellung auf der Karte.
		$public_map_toggle    = $report ? (string) get_post_meta( $report_id, '_feuer_einsatz_public_map', true ) : '';
		$public_photos_toggle = $report ? (string) get_post_meta( $report_id, '_feuer_einsatz_public_photos', true ) : '';
		echo '<div class="fe-display" id="fe-sec-display"><span class="fe-display__icon" aria-hidden="true"></span><div class="fe-display__text"><strong>' . esc_html__( 'Darstellung auf der Webseite', 'feuer-einsatz' ) . '</strong><span class="fe-hint">' . esc_html__( 'Gilt nur für diesen Bericht. „Standard“ übernimmt die Einstellungen.', 'feuer-einsatz' ) . '</span></div>';
		foreach ( array( 'map' => array( __( 'Karte', 'feuer-einsatz' ), $public_map_toggle ), 'photos' => array( __( 'Fotos', 'feuer-einsatz' ), $public_photos_toggle ) ) as $toggle_key => $toggle ) {
			echo '<div class="fe-field fe-field--tight"><label class="fe-label" for="feuer-einsatz-public-' . esc_attr( $toggle_key ) . '">' . esc_html( $toggle[0] ) . '</label><select class="fe-input" id="feuer-einsatz-public-' . esc_attr( $toggle_key ) . '" name="public_' . esc_attr( $toggle_key ) . '"' . $f . '><option value=""' . selected( $toggle[1], '', false ) . '>' . esc_html__( 'Standard', 'feuer-einsatz' ) . '</option><option value="show"' . selected( $toggle[1], 'show', false ) . '>' . esc_html__( 'Anzeigen', 'feuer-einsatz' ) . '</option><option value="hide"' . selected( $toggle[1], 'hide', false ) . '>' . esc_html__( 'Verbergen', 'feuer-einsatz' ) . '</option></select></div>';
		}
		echo '</div></section>';

		// ---- Grunddaten: title and text ------------------------------------
		echo '<section class="feuer-einsatz-section fe-card" id="fe-sec-basics"><h2>' . esc_html__( 'Grunddaten', 'feuer-einsatz' ) . '</h2>';
		echo '<div class="fe-field"><label class="fe-label" for="feuer-einsatz-title">' . esc_html__( 'Titel', 'feuer-einsatz' ) . '</label><input class="fe-input fe-input--title" id="feuer-einsatz-title" name="title" type="text" value="' . esc_attr( $report ? $report->post_title : '' ) . '" required' . $f . '>';
		echo '<p class="fe-suggest"><span class="fe-hint">' . esc_html__( 'Vorschlag aus Einsatzstichwort und Straße:', 'feuer-einsatz' ) . ' <em data-fe-title-suggestion></em></span><button type="button" class="button-link" data-fe-apply-title>' . esc_html__( 'Titelvorschlag übernehmen', 'feuer-einsatz' ) . '</button></p></div>';
		echo '<div class="fe-field"><span class="fe-label">' . esc_html__( 'Berichtstext', 'feuer-einsatz' ) . '</span>';
		wp_editor(
			$report ? $report->post_content : '',
			'feuer-einsatz-content',
			array(
				'textarea_name' => 'content',
				'textarea_rows' => 12,
				'media_buttons' => false,
				'teeny'         => true,
				'quicktags'     => array( 'buttons' => 'strong,em,ul,ol,li,link' ),
				'tinymce'       => array( 'toolbar1' => 'formatselect,bold,italic,bullist,numlist,link,unlink,undo,redo', 'block_formats' => 'Absatz=p;Überschrift=h3', 'wpautop' => true ),
			)
		);
		echo '<p class="fe-suggest"><span class="fe-hint">' . esc_html__( 'Aus Einsatzstichwort, Straße, Stadtteil und Datum entsteht ein bearbeitbarer Textvorschlag.', 'feuer-einsatz' ) . '</span><button type="button" class="button-link" data-fe-apply-text>' . esc_html__( 'Textvorschlag übernehmen', 'feuer-einsatz' ) . '</button></p></div>';
		if ( $report && in_array( $report->post_status, array( 'draft', 'pending' ), true ) ) {
			\FeuerEinsatz\Ai\Ai_Admin::render_editor( $report_id );
		}
		echo '<div class="fe-field"><label class="fe-label" for="feuer-einsatz-excerpt">' . esc_html__( 'Kurzbeschreibung', 'feuer-einsatz' ) . '</label><textarea class="fe-input" id="feuer-einsatz-excerpt" name="excerpt" rows="2"' . $f . '>' . esc_textarea( $report ? $report->post_excerpt : '' ) . '</textarea><p class="fe-hint">' . esc_html__( 'Optional. Erscheint in der Einsatzliste und als Vorschau in Suchmaschinen.', 'feuer-einsatz' ) . '</p></div>';
		echo '</section>';

		// ---- Mannschaft -----------------------------------------------------
		self::render_team( $report_id, $team_edit, $f );

		// ---- Kräfte vor Ort -------------------------------------------------
		$organization_service = new Organization_Service();
		$organizations         = $organization_service->list_all();
		$organizations_enabled = $organization_service->is_enabled();
		$selected_organizations = $report_id > 0 ? get_post_meta( $report_id, '_feuer_einsatz_organization_ids', true ) : array();
		$selected_organizations = is_array( $selected_organizations ) ? array_map( 'absint', $selected_organizations ) : array();
		echo '<section class="feuer-einsatz-section fe-card" id="fe-sec-forces"><h2>' . esc_html__( 'Kräfte vor Ort', 'feuer-einsatz' ) . ' <span class="fe-count" data-fe-forces-count>' . esc_html( (string) count( $selected_organizations ) ) . '</span></h2>';
		if ( ! $organizations_enabled ) {
			echo '<p class="fe-hint">' . esc_html__( 'Die Funktion Kräfte vor Ort ist deaktiviert; bestehende Zuordnungen bleiben erhalten.', 'feuer-einsatz' ) . '</p>';
		} elseif ( is_array( $organizations ) && ! is_wp_error( $organizations ) ) {
			echo '<p class="fe-hint fe-hint--top">' . esc_html__( 'Organisationen direkt über die Schaltflächen zu- oder abwählen.', 'feuer-einsatz' ) . '</p><div class="fe-chips"><input type="hidden" name="organization_ids_present" value="1"' . $f . '>';
			foreach ( $organizations as $organization ) {
				$organization_id = (int) $organization['id'];
				if ( 1 === (int) $organization['is_archived'] && ! in_array( $organization_id, $selected_organizations, true ) ) {
					continue;
				}
				$organization_label = $organization['name'] . ( 1 === (int) $organization['is_archived'] ? ' (' . __( 'archiviert', 'feuer-einsatz' ) . ')' : '' );
				echo '<label class="feuer-einsatz-org-choice' . ( 1 === (int) $organization['is_archived'] ? ' is-archived' : '' ) . '"><input type="checkbox" name="organization_ids[]" value="' . esc_attr( (string) $organization_id ) . '"' . checked( in_array( $organization_id, $selected_organizations, true ), true, false ) . disabled( 1 === (int) $organization['is_archived'] && ! in_array( $organization_id, $selected_organizations, true ), true, false ) . $f . '><span class="feuer-einsatz-org-chip" style="--feuer-einsatz-org-color:' . esc_attr( $organization['color'] ) . '"><span class="feuer-einsatz-org-swatch" aria-hidden="true"></span><span>' . esc_html( $organization_label ) . '</span><span class="fe-chip-check" aria-hidden="true">✓</span></span></label>';
			}
			echo '</div>';
		} else {
			if ( is_wp_error( $organizations ) ) {
				self::render_inline_error( $organizations );
			}
			echo '<p class="fe-hint">' . esc_html__( 'Die bestehende Auswahl bleibt unverändert, bis die Organisationsliste wieder geladen werden kann.', 'feuer-einsatz' ) . '</p>';
		}
		if ( current_user_can( 'manage_options' ) ) {
			echo '<p class="fe-card__foot"><a href="' . esc_url( add_query_arg( 'page', 'feuer-einsatz-organizations', admin_url( 'admin.php' ) ) ) . '">' . esc_html__( 'Kräfte vor Ort verwalten', 'feuer-einsatz' ) . '</a></p>';
		}
		echo '</section>';

		// ---- Kartenbild + Fotos ----------------------------------------------
		if ( $report ) {
			echo '<section class="feuer-einsatz-section fe-card" id="fe-sec-mapimage"><h2>' . esc_html__( 'Kartenbild', 'feuer-einsatz' ) . '</h2><p class="fe-hint fe-hint--top">' . esc_html__( 'Das Kartenbild wird beim Speichern automatisch aus dem öffentlichen Einsatzbereich erzeugt.', 'feuer-einsatz' ) . '</p>';
			$static_url = \FeuerEinsatz\Maps\Static_Map::url( $report_id );
			if ( '' !== $static_url ) {
				echo '<img class="fe-mapimage" src="' . esc_url( $static_url ) . '" alt="' . esc_attr__( 'Aktuelles Kartenbild', 'feuer-einsatz' ) . '">';
			} else {
				$map_preview = ( new Public_Map_Projector() )->for_editor_preview( $report_id );
				echo null === $map_preview ? '<p class="fe-empty">' . esc_html__( 'Kein Kartenbild: Der öffentliche Einsatzbereich ist auf „Verbergen“ gestellt oder die Karte ist ausgeblendet.', 'feuer-einsatz' ) . '</p>' : Public_Map_View::render( $map_preview );
			}
			echo '</section>';

			echo '<section class="feuer-einsatz-section fe-card" id="fe-sec-photos"><h2>' . esc_html__( 'Fotos', 'feuer-einsatz' ) . '</h2><p class="fe-hint fe-hint--top">' . esc_html__( 'Die Bilder erscheinen im Bericht als Galerie.', 'feuer-einsatz' ) . '</p>';
			$photo_urls = ( new Photo_Service() )->public_urls( $report_id );
			if ( is_wp_error( $photo_urls ) ) {
				self::render_inline_error( $photo_urls );
			} elseif ( $photo_urls ) {
				echo '<div class="fe-photo-grid">';
				foreach ( $photo_urls as $photo_url ) {
					echo '<img src="' . esc_url( $photo_url ) . '" alt="' . esc_attr__( 'Foto zum Einsatz', 'feuer-einsatz' ) . '" loading="lazy">';
				}
				echo '</div>';
			}
			if ( 'draft' === $status ) {
				$private_root = Path_Policy::private_root();
				if ( is_wp_error( $private_root ) ) {
					self::render_inline_error( $private_root );
				} else {
					echo '<form class="fe-dropzone" method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-fe-dropzone><input type="hidden" name="action" value="feuer_einsatz_upload_photo"><input type="hidden" name="report_id" value="' . esc_attr( (string) $report_id ) . '">';
					wp_nonce_field( 'feuer_einsatz_upload_photo_' . $report_id );
					echo '<span class="fe-dropzone__icon" aria-hidden="true"></span><strong>' . esc_html__( 'Fotos hinzufügen', 'feuer-einsatz' ) . '</strong><span class="fe-hint">' . esc_html__( 'Foto hierher ziehen oder auswählen. JPEG, PNG oder WebP bis 8 MiB.', 'feuer-einsatz' ) . '</span><label class="button" for="feuer-einsatz-photo">' . esc_html__( 'Foto auswählen', 'feuer-einsatz' ) . '</label><input class="screen-reader-text" id="feuer-einsatz-photo" type="file" name="photo" accept="image/jpeg,image/png,image/webp" required data-fe-autosubmit></form>';
				}
			} elseif ( ! $photo_urls ) {
				echo '<p class="fe-empty">' . esc_html__( 'Keine Fotos.', 'feuer-einsatz' ) . '</p>';
			}
			echo '</section>';
		} else {
			echo '<section class="feuer-einsatz-section fe-card fe-card--muted"><h2>' . esc_html__( 'Kartenbild und Fotos', 'feuer-einsatz' ) . '</h2><p class="fe-hint">' . esc_html__( 'Nach dem ersten Speichern können Sie hier Fotos hochladen; das Kartenbild entsteht automatisch.', 'feuer-einsatz' ) . '</p></section>';
		}

		// ---- Weitere Aktionen -------------------------------------------------
		if ( $report && current_user_can( 'manage_options' ) ) {
			echo '<details class="feuer-einsatz-section fe-card fe-more" id="fe-sec-more"><summary><h2>' . esc_html__( 'Weitere Aktionen', 'feuer-einsatz' ) . '</h2></summary>';
			echo '<p class="fe-hint fe-hint--top">' . esc_html__( 'Die Textdatei enthält interne Angaben einschließlich Adresse und Teilnehmern. Sie ist keine vollständige Sicherung und enthält keine Kartengrafik.', 'feuer-einsatz' ) . '</p><div class="fe-inline-actions"><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="feuer_einsatz_download_report_text"><input type="hidden" name="report_id" value="' . esc_attr( (string) $report_id ) . '">';
			wp_nonce_field( 'feuer_einsatz_download_report_text_' . $report_id );
			echo '<button class="button" type="submit">' . esc_html__( 'Textdatei herunterladen', 'feuer-einsatz' ) . '</button></form>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="feuer_einsatz_drive_report_text"><input type="hidden" name="report_id" value="' . esc_attr( (string) $report_id ) . '">';
			wp_nonce_field( 'feuer_einsatz_drive_report_text' );
			echo '<button class="button" type="submit">' . esc_html__( 'Textkopie zu Google Drive übertragen', 'feuer-einsatz' ) . '</button></form></div><p class="fe-hint">' . esc_html__( 'Übertragen wird der zuletzt gespeicherte Stand einschließlich privater Einsatz- und Teilnehmerdaten. Speichern Sie Änderungen vor der Übertragung.', 'feuer-einsatz' ) . '</p></details>';
		}
		echo '</div>'; // main

		// ---- Sidebar ------------------------------------------------------------
		echo '<aside class="fe-editor__side">';
		self::render_categories_box( $report, $f );
		self::render_publish_box( $report, $status_label, $f );
		echo '</aside></div>';
	}

	/**
	 * Human status label (German, independent of the WordPress core language).
	 */
	private static function status_label( string $status, $status_object ): string {
		$labels = array(
			'new'     => __( 'Neu', 'feuer-einsatz' ),
			'draft'   => __( 'Entwurf', 'feuer-einsatz' ),
			'pending' => __( 'Zur Prüfung', 'feuer-einsatz' ),
			'publish' => __( 'Veröffentlicht', 'feuer-einsatz' ),
			'future'  => __( 'Geplant', 'feuer-einsatz' ),
			'private' => __( 'Privat', 'feuer-einsatz' ),
		);
		if ( isset( $labels[ $status ] ) ) {
			return $labels[ $status ];
		}
		return $status_object ? (string) $status_object->label : $status;
	}

	/**
	 * Sidebar box with frequently used and further categories.
	 */
	private static function render_categories_box( ?\WP_Post $report, string $f ): void {
		$report_id = $report ? (int) $report->ID : 0;
		if ( $report ) {
			$selected_terms = wp_get_object_terms( $report_id, Category_Taxonomy::NAME, array( 'fields' => 'ids' ) );
			$selected_terms_error = is_wp_error( $selected_terms ) ? $selected_terms : null;
			$categories_loaded = is_array( $selected_terms );
			$selected_terms    = $categories_loaded ? array_map( 'intval', $selected_terms ) : array();
		} else {
			$selected_terms    = array();
			$selected_terms_error = null;
			$categories_loaded = true;
		}
		$terms = get_terms( array( 'taxonomy' => Category_Taxonomy::NAME, 'hide_empty' => false ) );
		$terms_error = is_wp_error( $terms ) ? $terms : null;
		$categories_loaded = $categories_loaded && is_array( $terms ) && ! is_wp_error( $terms );
		echo '<section class="feuer-einsatz-section fe-card fe-card--compact" id="fe-sec-categories"><h2>' . esc_html__( 'Einsatzstichworte', 'feuer-einsatz' ) . ' <span class="fe-count" data-fe-category-count>' . esc_html( (string) count( $selected_terms ) ) . '</span></h2>';
		if ( $categories_loaded ) {
			echo '<input type="hidden" name="category_ids_present" value="1"' . $f . '>';
			$by_use = $terms;
			usort( $by_use, static fn( $a, $b ) => (int) $b->count <=> (int) $a->count );
			$frequent_ids = array_map( static fn( $t ) => (int) $t->term_id, array_slice( array_filter( $by_use, static fn( $t ) => (int) $t->count > 0 ), 0, 6 ) );
			$render_term = static function ( $term ) use ( $selected_terms, $f ): void {
				echo '<label class="fe-check" data-fe-term="' . esc_attr( mb_strtolower( $term->name ) ) . '"><input type="checkbox" name="category_ids[]" value="' . esc_attr( (string) $term->term_id ) . '" data-fe-term-name="' . esc_attr( $term->name ) . '"' . checked( in_array( (int) $term->term_id, $selected_terms, true ), true, false ) . $f . '><span>' . esc_html( $term->name ) . '</span>' . ( (int) $term->count > 0 ? '<small>' . esc_html( number_format_i18n( (int) $term->count ) ) . '</small>' : '' ) . '</label>';
			};
			if ( $frequent_ids ) {
				echo '<h3 class="fe-subhead">' . esc_html__( 'Häufig genutzt', 'feuer-einsatz' ) . '</h3><div class="fe-checklist">';
				foreach ( $by_use as $term ) {
					if ( in_array( (int) $term->term_id, $frequent_ids, true ) ) {
						$render_term( $term );
					}
				}
				echo '</div>';
			}
			$rest = array_filter( $terms, static fn( $t ) => ! in_array( (int) $t->term_id, $frequent_ids, true ) );
			if ( $rest ) {
				echo '<h3 class="fe-subhead">' . ( $frequent_ids ? esc_html__( 'Weitere Einsatzstichworte', 'feuer-einsatz' ) : esc_html__( 'Alle Einsatzstichworte', 'feuer-einsatz' ) ) . '</h3>';
				echo '<input class="fe-input fe-input--search" type="search" placeholder="' . esc_attr__( 'Stichwort filtern …', 'feuer-einsatz' ) . '" aria-label="' . esc_attr__( 'Stichwort filtern', 'feuer-einsatz' ) . '" data-fe-filter="#fe-category-rest">';
				echo '<div class="fe-checklist fe-checklist--scroll" id="fe-category-rest">';
				foreach ( $rest as $term ) {
					$render_term( $term );
				}
				echo '</div>';
			}
		} else {
			if ( $selected_terms_error ) {
				self::render_inline_error( $selected_terms_error );
			}
			if ( $terms_error ) {
				self::render_inline_error( $terms_error );
			}
			echo '<p class="fe-hint">' . esc_html__( 'Kategorien konnten nicht geladen werden; die bestehende Auswahl bleibt unverändert.', 'feuer-einsatz' ) . '</p>';
		}
		if ( current_user_can( 'manage_categories' ) ) {
			echo '<div class="fe-field fe-field--tight"><label class="fe-label" for="feuer-einsatz-new-category">' . esc_html__( 'Neues Stichwort', 'feuer-einsatz' ) . '</label><input class="fe-input" id="feuer-einsatz-new-category" name="new_category" type="text"' . $f . '></div>';
		}
		echo '</section>';
	}

	/**
	 * Sidebar box: number, status and the review and publish steps.
	 */
	private static function render_publish_box( ?\WP_Post $report, string $status_label, string $f ): void {
		echo '<section class="feuer-einsatz-section fe-card fe-card--compact" id="fe-sec-publish"><h2>' . esc_html__( 'Veröffentlichung', 'feuer-einsatz' ) . '</h2>';
		if ( ! $report ) {
			echo '<p class="fe-hint fe-hint--top">' . esc_html__( 'Der Einsatz wird zuerst als Entwurf angelegt. Danach können Sie ihn zur Prüfung geben und veröffentlichen.', 'feuer-einsatz' ) . '</p><button class="button button-primary fe-side-save" type="submit"' . $f . '>' . esc_html__( 'Entwurf anlegen', 'feuer-einsatz' ) . '</button></section>';
			return;
		}
		$report_id = (int) $report->ID;
		$status    = $report->post_status;
		echo '<p><span class="fe-status-pill is-' . esc_attr( $status ) . '"><span class="fe-status-dot" aria-hidden="true"></span>' . esc_html( $status_label ) . '</span></p>';
		$number = ( new Report_Number() )->get( $report_id );
		echo '<dl class="fe-facts"><dt>' . esc_html__( 'Einsatznummer', 'feuer-einsatz' ) . '</dt><dd>';
		if ( is_wp_error( $number ) ) {
			self::render_inline_error( $number );
		} else {
			echo '<span class="fe-number">' . esc_html( null === $number ? __( 'beim nächsten Speichern', 'feuer-einsatz' ) : (string) $number ) . '</span>';
		}
		echo '</dd>';
		if ( 'publish' === $status ) {
			echo '<dt>' . esc_html__( 'Adresse', 'feuer-einsatz' ) . '</dt><dd><a class="fe-url" href="' . esc_url( (string) get_permalink( $report ) ) . '" target="_blank" rel="noopener">' . esc_html( (string) wp_parse_url( (string) get_permalink( $report ), PHP_URL_PATH ) ) . '</a></dd>';
		}
		echo '</dl>';

		// Workflow steps, as in the list: draft → review → published.
		echo '<ol class="fe-steps">';
		foreach ( array( 'draft' => __( 'Entwurf', 'feuer-einsatz' ), 'pending' => __( 'Prüfung', 'feuer-einsatz' ), 'publish' => __( 'Veröffentlicht', 'feuer-einsatz' ) ) as $step => $label ) {
			$order = array( 'draft' => 0, 'pending' => 1, 'publish' => 2 );
			$state = ( $order[ $status ] ?? 0 ) > $order[ $step ] ? 'is-done' : ( $status === $step ? 'is-current' : '' );
			echo '<li class="' . esc_attr( $state ) . '">' . esc_html( $label ) . '</li>';
		}
		echo '</ol>';
		if ( current_user_can( 'edit_post', $report_id ) && in_array( $status, array( 'draft', 'pending' ), true ) ) {
			$target = 'draft' === $status ? 'pending' : 'draft';
			if ( 'pending' === $status && current_user_can( 'publish_post', $report_id ) ) {
				echo '<form class="fe-publish" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="feuer_einsatz_publish"><input type="hidden" name="report_id" value="' . esc_attr( (string) $report_id ) . '">';
				wp_nonce_field( 'feuer_einsatz_publish_' . $report_id );
				echo '<label class="fe-check fe-check--plain"><input type="checkbox" name="public_content_reviewed" value="1" required><span>' . esc_html__( 'Öffentlichen Text auf genaue Adressen und Personendaten geprüft', 'feuer-einsatz' ) . '</span></label><button class="button button-primary fe-side-save" type="submit">' . esc_html__( 'Veröffentlichen', 'feuer-einsatz' ) . '</button></form>';
			}
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="feuer_einsatz_change_status"><input type="hidden" name="report_id" value="' . esc_attr( (string) $report_id ) . '"><input type="hidden" name="target_status" value="' . esc_attr( $target ) . '">';
			wp_nonce_field( 'feuer_einsatz_change_status_' . $report_id . '_' . $target );
			echo '<button class="button fe-side-save" type="submit">' . esc_html( 'pending' === $target ? __( 'Zur Prüfung geben', 'feuer-einsatz' ) : __( 'Zurück zum Entwurf', 'feuer-einsatz' ) ) . '</button></form>';
			if ( 'draft' === $status ) {
				echo '<p class="fe-hint">' . esc_html__( 'Speichern Sie Änderungen, bevor Sie den Einsatz zur Prüfung geben.', 'feuer-einsatz' ) . '</p>';
			}
		}
		echo '</section>';
	}

	/**
	 * Team picker as in 3.3.x: tiles toggle a member, the rows below set the
	 * function. Everything is saved with the report form.
	 */
	private static function render_team( int $report_id, bool $editable, string $f ): void {
		$assignments = $report_id > 0 ? ( new Assignment_Service() )->list_for_report( $report_id, 100 ) : array();
		$people      = $editable ? ( new People_Repository() )->list_active( '', 100, 0 ) : array();
		$count       = is_array( $assignments ) ? count( $assignments ) : 0;
		echo '<section class="feuer-einsatz-section fe-card" id="fe-sec-team"><h2>' . esc_html__( 'Mannschaft', 'feuer-einsatz' ) . ' <span class="fe-count" data-fe-team-count>' . esc_html( (string) $count ) . '</span></h2>';
		if ( is_wp_error( $assignments ) || is_wp_error( $people ) ) {
			if ( is_wp_error( $assignments ) ) {
				self::render_inline_error( $assignments );
			}
			if ( is_wp_error( $people ) ) {
				self::render_inline_error( $people );
			}
			echo '</section>';
			return;
		}
		$initials = static function ( string $name ): string {
			$parts = preg_split( '/[\s,]+/u', trim( $name ) ) ?: array();
			$out   = '';
			foreach ( array_slice( array_filter( $parts ), 0, 2 ) as $part ) {
				$out .= mb_strtoupper( mb_substr( $part, 0, 1 ) );
			}
			return '' !== $out ? $out : '?';
		};
		$current = array();
		foreach ( $assignments as $assignment ) {
			$current[ (int) $assignment['person_id'] ] = $assignment;
		}

		if ( ! $editable ) {
			if ( ! $current ) {
				echo '<p class="fe-empty">' . esc_html__( 'Keine Teilnehmer zugeordnet.', 'feuer-einsatz' ) . '</p>';
			} else {
				echo '<p class="fe-hint fe-hint--top">' . esc_html__( 'Die Mannschaft kann nur im Entwurf geändert werden.', 'feuer-einsatz' ) . '</p><div class="fe-people">';
				foreach ( $current as $assignment ) {
					$name = '' !== (string) $assignment['person_name_snapshot'] ? (string) $assignment['person_name_snapshot'] : sprintf( __( 'Teilnehmer #%d', 'feuer-einsatz' ), (int) $assignment['person_id'] );
					echo '<div class="fe-person is-selected"><span class="fe-avatar" aria-hidden="true">' . esc_html( $initials( $name ) ) . '</span><span class="fe-person__text"><strong>' . esc_html( $name ) . '</strong><small>' . esc_html( (string) $assignment['function_label'] ) . '</small></span></div>';
				}
				echo '</div>';
			}
			echo '</section>';
			return;
		}
		if ( empty( $people ) && ! $current ) {
			echo '<p class="fe-empty">' . esc_html__( 'Keine aktiven Teilnehmer verfügbar.', 'feuer-einsatz' ) . '</p></section>';
			return;
		}

		echo '<input type="hidden" name="team_present" value="1"' . $f . '>';
		echo '<div class="fe-subhead-row"><p class="fe-hint">' . esc_html__( 'Mannschaftsmitglieder per Klick auswählen. Die Funktion im Einsatz erscheint sofort direkt darunter.', 'feuer-einsatz' ) . '</p><input class="fe-input fe-input--search" type="search" placeholder="' . esc_attr__( 'Name suchen …', 'feuer-einsatz' ) . '" aria-label="' . esc_attr__( 'Mannschaft durchsuchen', 'feuer-einsatz' ) . '" data-fe-filter="#fe-team-grid"></div>';

		// Members: active people plus anyone already assigned (e.g. archived later).
		$members = array();
		foreach ( $people as $person ) {
			$members[ (int) $person['id'] ] = array( 'name' => trim( $person['last_name'] . ', ' . $person['first_name'], ', ' ), 'functions' => Function_Options::from_profile( $person ), 'standard' => array_values( array_filter( (array) ( $person['function_values'] ?? array() ), 'is_scalar' ) ) );
		}
		foreach ( $current as $person_id => $assignment ) {
			if ( ! isset( $members[ $person_id ] ) ) {
				$members[ $person_id ] = array( 'name' => (string) $assignment['person_name_snapshot'], 'functions' => array( (string) $assignment['function_label'] ), 'standard' => array(), 'archived' => true );
			}
		}
		echo '<div class="fe-team-grid" id="fe-team-grid">';
		foreach ( $members as $person_id => $member ) {
			$selected = isset( $current[ $person_id ] );
			$standard = $member['standard'];
			$summary  = $standard ? implode( ' / ', array_slice( $standard, 0, 2 ) ) . ( count( $standard ) > 2 ? ' +' . ( count( $standard ) - 2 ) : '' ) : __( 'Mannschaft', 'feuer-einsatz' );
			echo '<button type="button" class="fe-member' . ( $selected ? ' is-selected' : '' ) . '" data-fe-member="' . esc_attr( (string) $person_id ) . '" data-fe-term="' . esc_attr( mb_strtolower( $member['name'] ) ) . '" aria-pressed="' . ( $selected ? 'true' : 'false' ) . '"><span class="fe-avatar" aria-hidden="true">' . esc_html( $initials( $member['name'] ) ) . '</span><span class="fe-person__text"><strong>' . esc_html( $member['name'] ) . '</strong><small>' . esc_html( $summary ) . '</small></span></button>';
		}
		echo '</div>';

		// Function rows: one per member; hidden ones are disabled and not sent.
		echo '<div class="fe-team-rows" data-fe-team-rows>';
		foreach ( $members as $person_id => $member ) {
			$selected  = isset( $current[ $person_id ] );
			$functions = $member['functions'];
			$default   = $selected ? (string) $current[ $person_id ]['function_label'] : ( $member['standard'][0] ?? ( $functions[0] ?? 'Mannschaft' ) );
			if ( ! in_array( $default, $functions, true ) ) {
				array_unshift( $functions, $default );
			}
			$standard = $member['standard'];
			echo '<div class="fe-team-row" data-fe-row="' . esc_attr( (string) $person_id ) . '"' . ( $selected ? '' : ' hidden' ) . '><span class="fe-avatar" aria-hidden="true">' . esc_html( $initials( $member['name'] ) ) . '</span><span class="fe-person__text"><strong>' . esc_html( $member['name'] ) . '</strong><small>' . esc_html( $standard ? __( 'Standard:', 'feuer-einsatz' ) . ' ' . implode( ' / ', $standard ) : __( 'Standard: Mannschaft', 'feuer-einsatz' ) ) . '</small></span>';
			/* translators: %s: participant name. */
			echo '<select class="fe-input fe-team-row__select" name="team[' . esc_attr( (string) $person_id ) . ']" aria-label="' . esc_attr( sprintf( __( 'Funktion von %s', 'feuer-einsatz' ), $member['name'] ) ) . '"' . ( $selected ? '' : ' disabled' ) . $f . '>';
			foreach ( $functions as $function ) {
				echo '<option value="' . esc_attr( $function ) . '"' . selected( $default, $function, false ) . '>' . esc_html( $function ) . '</option>';
			}
			echo '</select><span class="fe-team-row__chips">';
			foreach ( array_slice( $functions, 0, 6 ) as $function ) {
				echo '<button type="button" class="fe-fn' . ( $function === $default ? ' is-active' : '' ) . '" data-fe-fn="' . esc_attr( $function ) . '">' . esc_html( $function ) . '</button>';
			}
			/* translators: %s: participant name. */
			echo '</span><button type="button" class="fe-icon-button" data-fe-unselect="' . esc_attr( (string) $person_id ) . '" aria-label="' . esc_attr( sprintf( __( '%s entfernen', 'feuer-einsatz' ), $member['name'] ) ) . '">×</button></div>';
		}
		echo '</div><p class="fe-hint fe-team-note">' . esc_html__( 'Archivierte Mannschaftsmitglieder bleiben in bestehenden Einsätzen erhalten. Änderungen werden mit „Änderungen speichern“ übernommen.', 'feuer-einsatz' ) . '</p>';
		echo '</section>';
	}

	/**
	 * Shows action results and complete error details.
	 *
	 * @return void
	 */
	private static function render_notice(): void {
		$message = isset( $_GET['feuer_einsatz_message'] ) ? sanitize_key( wp_unslash( $_GET['feuer_einsatz_message'] ) ) : '';
		$has_error_notice = self::render_error_notices( 'feuer_einsatz_error_notice' );
		if ( 'saved' === $message ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Der Entwurf wurde gespeichert.', 'feuer-einsatz' ) . '</p></div>';
		} elseif ( 'error' === $message ) {
			if ( ! $has_error_notice ) {
				echo '<div class="notice notice-error"><p>' . esc_html__( 'Der Vorgang wurde nicht abgeschlossen. Die ausführliche Fehlerbeschreibung ist abgelaufen oder nicht verfügbar. Wiederholen Sie den Vorgang; wenn er erneut fehlschlägt, kopieren Sie die vollständige Fehlermeldung.', 'feuer-einsatz' ) . '</p></div>';
			}
		} elseif ( 'assignment_added' === $message ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Teilnehmer wurde hinzugefügt.', 'feuer-einsatz' ) . '</p></div>';
		} elseif ( 'assignment_error' === $message ) {
			if ( ! $has_error_notice ) {
				echo '<div class="notice notice-error"><p>' . esc_html__( 'Die Teilnehmerzuordnung wurde nicht geändert. Die ausführliche Fehlerbeschreibung ist abgelaufen oder nicht verfügbar. Laden Sie die Seite neu und prüfen Sie, ob der Teilnehmer bereits zugeordnet ist.', 'feuer-einsatz' ) . '</p></div>';
			}
		} elseif ( 'assignment_removed' === $message ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Zuordnung wurde entfernt.', 'feuer-einsatz' ) . '</p></div>';
		} elseif ( 'trashed' === $message ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Entwurf wurde in den Papierkorb verschoben.', 'feuer-einsatz' ) . '</p></div>';
		} elseif ( 'restored' === $message ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Einsatz wurde aus dem Papierkorb wiederhergestellt.', 'feuer-einsatz' ) . '</p></div>';
		} elseif ( 'submitted' === $message ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Einsatz wurde zur Prüfung gegeben.', 'feuer-einsatz' ) . '</p></div>';
		} elseif ( 'returned_to_draft' === $message ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Einsatz wurde in einen Entwurf zurückgesetzt.', 'feuer-einsatz' ) . '</p></div>';
		} elseif ( 'published' === $message ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Einsatz wurde veröffentlicht.', 'feuer-einsatz' ) . '</p></div>';
		} elseif ( 'photo_uploaded' === $message ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Das Foto wurde gespeichert; öffentlich wird nur die verarbeitete Kopie verwendet.', 'feuer-einsatz' ) . '</p></div>';
		} elseif ( 'geometry_saved' === $message ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Die echte Straßengeometrie wurde gespeichert. Prüfen Sie vor der Veröffentlichung die öffentliche Kartenvorschau.', 'feuer-einsatz' ) . '</p></div>';
		} elseif ( 'duplicated' === $message ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Kopie wurde als neuer Entwurf angelegt.', 'feuer-einsatz' ) . '</p></div>';
		}
	}

	/**
	 * Displays every complete error message stored for the current user.
	 *
	 * @param string $query_key Query parameter containing the token.
	 * @return bool Whether the redirect contained an error token.
	 */
	private static function render_error_notices( string $query_key ): bool {
		if ( ! isset( $_GET[ $query_key ] ) || ! is_scalar( $_GET[ $query_key ] ) ) {
			return false;
		}

		$token    = sanitize_text_field( wp_unslash( (string) $_GET[ $query_key ] ) );
		$notice   = Admin_Notices::get_error( $token );
		$messages = $notice['messages'];
		echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Der Vorgang ist fehlgeschlagen. Vollständige Fehlerbeschreibung:', 'feuer-einsatz' ) . '</strong></p>';
		if ( empty( $messages ) ) {
			echo '<p>' . esc_html__( 'Die gespeicherte Fehlerbeschreibung ist abgelaufen oder nicht verfügbar. Wiederholen Sie den Vorgang. Wenn er erneut fehlschlägt, kopieren Sie die vollständige Fehlermeldung sofort.', 'feuer-einsatz' ) . '</p>';
		} else {
			echo '<ul>';
			foreach ( $messages as $error_message ) {
				echo '<li>' . esc_html( $error_message ) . '</li>';
			}
			echo '</ul>';
			if ( ! empty( $notice['codes'] ) ) {
				echo '<p>' . esc_html__( 'Fehlerkennung:', 'feuer-einsatz' ) . ' <code>' . esc_html( implode( ', ', $notice['codes'] ) ) . '</code></p>';
			}
		}
		echo '</div>';
		return true;
	}

	/**
	 * Prints all full messages from an error on the current screen.
	 *
	 * @param \WP_Error $error Error to display.
	 * @return void
	 */
	private static function render_inline_error( \WP_Error $error ): void {
		echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Der Bereich konnte nicht verarbeitet werden. Fehlerbeschreibung:', 'feuer-einsatz' ) . '</strong></p><ul>';
		foreach ( $error->get_error_messages() as $error_message ) {
			echo '<li>' . esc_html( $error_message ) . '</li>';
		}
		echo '</ul></div>';
	}

	/**
	 * Builds a URL to the list or editor.
	 *
	 * @param int $report_id Optional report ID.
	 * @return string
	 */
	private static function editor_url( int $report_id = 0 ): string {
		$args = array( 'page' => self::PAGE_SLUG );
		if ( $report_id > 0 ) {
			$args['report_id'] = $report_id;
		} else {
			$args['new'] = 1;
		}
		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}
}
