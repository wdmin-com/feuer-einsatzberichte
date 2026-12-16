<?php
/**
 * One settings page with tabs, ordered by how often they are needed:
 * Allgemein (with the setup state of everything), Öffentliche Seite, Karten,
 * Sicherung, Integrationen, API-Zugang, KI-Assistent, Berechtigungen, System.
 * Plugin options save through the Settings API; Karten, KI and Google Drive
 * keep their own checked handlers.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Settings;

use FeuerEinsatz\Admin\System_Checks;
use FeuerEinsatz\Backup\Backup_Settings;
use FeuerEinsatz\Infrastructure\Schema;
use FeuerEinsatz\People\Mannschaft_Reader;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Settings_Page {
	public const PAGE = 'feuer-einsatz-settings';

	/** Old stand-alone screens that now live in a tab. */
	public const LEGACY_PAGES = array(
		'feuer-einsatz-maps'        => 'maps',
		'feuer-einsatz-ai'          => 'ai',
		'feuer-einsatz-sync'        => 'integration',
		'feuer-einsatz-diagnostics' => 'system',
	);

	/** Tab keys that were merged into another tab. */
	private const TAB_ALIASES = array( 'media' => 'public' );

	public static function tabs(): array {
		return array(
			'general'     => __( 'Allgemein', 'feuer-einsatz' ),
			'manage'      => __( 'Verwaltung', 'feuer-einsatz' ),
			'public'      => __( 'Öffentliche Seite', 'feuer-einsatz' ),
			'maps'        => __( 'Karten', 'feuer-einsatz' ),
			'archives'    => __( 'Sicherung', 'feuer-einsatz' ),
			'integration' => __( 'Integrationen', 'feuer-einsatz' ),
			'api'         => __( 'API-Zugang', 'feuer-einsatz' ),
			'ai'          => __( 'KI-Assistent', 'feuer-einsatz' ),
			'access'      => __( 'Berechtigungen', 'feuer-einsatz' ),
			'system'      => __( 'System', 'feuer-einsatz' ),
		);
	}

	public static function register(): void {
		add_action( 'admin_init', array( self::class, 'register_settings' ) );
		add_action( 'admin_init', array( self::class, 'legacy_title' ) );
		add_action( 'admin_init', array( self::class, 'redirect_legacy' ), 1 );
	}

	/**
	 * Old screen addresses (bookmarks, redirects of older handlers) open the matching tab,
	 * so the menu and the tab row show where the user is. Message arguments are kept.
	 */
	public static function redirect_legacy(): void {
		global $plugin_page;
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) : 'GET';
		if ( 'GET' !== $method || ! is_string( $plugin_page ) || ! isset( self::LEGACY_PAGES[ $plugin_page ] ) || wp_doing_ajax() ) {
			return;
		}
		$args = array();
		foreach ( $_GET as $key => $value ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( is_scalar( $value ) && ! in_array( $key, array( 'page', 'tab' ), true ) ) {
				$args[ sanitize_key( (string) $key ) ] = sanitize_text_field( wp_unslash( (string) $value ) );
			}
		}
		$args = array_merge( array( 'page' => self::PAGE, 'tab' => self::LEGACY_PAGES[ $plugin_page ] ), $args );
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/** Hidden legacy screens have no menu title; give the browser tab one. */
	public static function legacy_title(): void {
		global $title, $plugin_page;
		if ( is_string( $plugin_page ) && isset( self::LEGACY_PAGES[ $plugin_page ] ) && empty( $title ) ) {
			$title = __( 'Einstellungen', 'feuer-einsatz' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		}
	}

	public static function register_settings(): void {
		// The media options are edited on the "Öffentliche Seite" tab, so they share its group.
		foreach ( array( Settings::GENERAL => 'general', Settings::PUBLIC => 'public', Settings::MEDIA => 'public', Settings::ACCESS => 'access' ) as $option => $tab ) {
			register_setting(
				'feuer_einsatz_' . $tab,
				$option,
				array(
					'type'              => 'object',
					'sanitize_callback' => static fn( $value ) => Settings::sanitize( $option, $value ),
					'default'           => Settings::defaults( $option ),
					'show_in_rest'      => false,
				)
			);
		}
		register_setting( 'feuer_einsatz_general', 'feuer_einsatz_feature_organizations_enabled', array( 'type' => 'integer', 'sanitize_callback' => static fn( $v ) => empty( $v ) ? 0 : 1, 'default' => 1, 'show_in_rest' => false ) );
		register_setting( 'feuer_einsatz_general', \FeuerEinsatz\Core\Advisor::SETTINGS, array( 'type' => 'object', 'sanitize_callback' => array( \FeuerEinsatz\Core\Advisor::class, 'sanitize' ), 'default' => \FeuerEinsatz\Core\Advisor::defaults(), 'show_in_rest' => false ) );
		register_setting( 'feuer_einsatz_archives', Backup_Settings::OPTION, array( 'type' => 'object', 'sanitize_callback' => array( Backup_Settings::class, 'sanitize' ), 'default' => Backup_Settings::defaults(), 'show_in_rest' => false ) );
	}

	public static function current_tab(): string {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( (string) $_GET['page'] ) ) : '';
		if ( isset( self::LEGACY_PAGES[ $page ] ) ) {
			return self::LEGACY_PAGES[ $page ];
		}
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( (string) $_GET['tab'] ) ) : 'general';
		$tab = self::TAB_ALIASES[ $tab ] ?? $tab;
		return isset( self::tabs()[ $tab ] ) ? $tab : 'general';
	}

	public static function tab_url( string $tab ): string {
		return add_query_arg( array( 'page' => self::PAGE, 'tab' => $tab ), admin_url( 'admin.php' ) );
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sie dürfen die Einstellungen nicht ändern.', 'feuer-einsatz' ), 403 );
		}
		$current = self::current_tab();
		echo '<div class="wrap feuer-einsatz-settings">';
		$tabs = array();
		foreach ( self::tabs() as $tab => $label ) {
			$tabs[ $tab ] = array( 'label' => $label, 'url' => self::tab_url( $tab ) );
		}
		\FeuerEinsatz\Admin\Admin_Ui::page_header( __( 'Einstellungen', 'feuer-einsatz' ), array( 'tabs' => $tabs, 'current' => $current, 'tabs_label' => __( 'Bereiche der Einstellungen', 'feuer-einsatz' ) ) );
		// options.php stores its own "saved" message and any sanitize errors; show them once.
		settings_errors();
		echo '<div class="feuer-einsatz-tab-panel">';
		match ( $current ) {
			'general'     => self::tab_general(),
			'manage'      => self::tab_manage(),
			'public'      => self::tab_public(),
			'maps'        => \FeuerEinsatz\Maps\Maps_Admin::render_section(),
			'archives'    => self::tab_archives(),
			'integration' => self::tab_integration(),
			'api'         => \FeuerEinsatz\Api\Api_Keys_Admin::render_section(),
			'ai'          => \FeuerEinsatz\Ai\Ai_Admin::render_section(),
			'access'      => self::tab_access(),
			'system'      => \FeuerEinsatz\Core\Diagnostics::render_section(),
		};
		echo '</div></div>';
	}

	/** Administration screens that are not in the side menu. */
	private static function tab_manage(): void {
		$items = array(
			array( __( 'Teilnehmer', 'feuer-einsatz' ), __( 'Lokale Teilnehmer anlegen und pflegen, Verbindung zu Feuer-Mannschaft.', 'feuer-einsatz' ), 'admin.php?page=feuer-einsatz-local-people', 'manage_options' ),
			array( __( 'Kräfte vor Ort', 'feuer-einsatz' ), __( 'Organisationen und Fahrzeuge, die an Einsätzen teilnehmen können.', 'feuer-einsatz' ), 'admin.php?page=feuer-einsatz-organizations', 'manage_options' ),
			array( __( 'Kategorien', 'feuer-einsatz' ), __( 'Einsatzarten wie Brand oder Technische Hilfe anlegen und umbenennen.', 'feuer-einsatz' ), 'edit-tags.php?taxonomy=' . \FeuerEinsatz\Reports\Category_Taxonomy::NAME . '&post_type=' . \FeuerEinsatz\Reports\Report_Type::NAME, 'manage_categories' ),
			array( __( 'Sicherung & Wiederherstellung', 'feuer-einsatz' ), __( 'Sicherungen erstellen, prüfen und wiederherstellen, Daten aus dem alten Plugin übernehmen.', 'feuer-einsatz' ), 'admin.php?page=feuer-einsatz-backup', 'manage_options' ),
			array( __( 'Datenlöschung auf Anfrage', 'feuer-einsatz' ), __( 'Daten einer Person löschen und die Bestätigung als PDF erstellen.', 'feuer-einsatz' ), 'admin.php?page=feuer-einsatz-privacy', 'manage_options' ),
			array( __( 'Einrichtung', 'feuer-einsatz' ), __( 'Schritt für Schritt prüfen, ob alles Nötige eingestellt ist.', 'feuer-einsatz' ), 'admin.php?page=feuer-einsatz-setup', 'manage_options' ),
		);
		echo '<ul class="fe-manage-grid">';
		foreach ( $items as [ $title, $text, $path, $cap ] ) {
			if ( ! current_user_can( $cap ) ) {
				continue;
			}
			echo '<li class="fe-manage-card"><h2><a href="' . esc_url( admin_url( $path ) ) . '">' . esc_html( $title ) . '</a></h2><p>' . esc_html( $text ) . '</p></li>';
		}
		echo '</ul>';
	}

	private static function open_form( string $group ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'options.php' ) ) . '">';
		settings_fields( 'feuer_einsatz_' . $group );
	}

	private static function open_table( string $heading = '' ): void {
		if ( '' !== $heading ) {
			echo '<h2>' . esc_html( $heading ) . '</h2>';
		}
		echo '<table class="form-table" role="presentation"><tbody>';
	}

	private static function close_table(): void {
		echo '</tbody></table>';
	}

	private static function close_form(): void {
		submit_button( __( 'Einstellungen speichern', 'feuer-einsatz' ) );
		echo '</form>';
	}

	private static function row( string $label, string $id, string $control, string $help = '' ): void {
		echo '<tr><th scope="row">' . ( '' !== $id ? '<label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>' : esc_html( $label ) ) . '</th><td>' . $control; // phpcs:ignore WordPress.Security.EscapeOutput -- controls are built with esc_* below.
		if ( '' !== $help ) {
			echo '<p class="description">' . esc_html( $help ) . '</p>';
		}
		echo '</td></tr>';
	}

	private static function checkbox( string $name, bool $checked, string $label ): string {
		return '<input type="hidden" name="' . esc_attr( $name ) . '" value="0"><label><input type="checkbox" name="' . esc_attr( $name ) . '" value="1"' . checked( $checked, true, false ) . '> ' . esc_html( $label ) . '</label>';
	}

	private static function tab_general(): void {
		// Setup state first: it answers "is everything set up?" before any field.
		$checks = System_Checks::all();
		$links  = array( 'maps' => 'maps', 'ai' => 'ai', 'drive' => 'integration', 'mannschaft' => 'integration', 'backup' => 'archives' );
		echo '<h2>' . esc_html__( 'Stand der Einrichtung', 'feuer-einsatz' ) . '</h2><table class="widefat striped feuer-einsatz-status-table"><tbody>';
		foreach ( array( 'storage', 'backup', 'maps', 'mannschaft', 'drive', 'ai' ) as $key ) {
			$check = $checks[ $key ];
			$url   = isset( $links[ $key ] ) ? self::tab_url( $links[ $key ] ) : '';
			echo '<tr><th scope="row">' . esc_html( $check['label'] ) . '</th><td>' . System_Checks::badge( $check['state'] ) . '</td><td>' . esc_html( $check['text'] ) . ( '' !== $url ? ' <a href="' . esc_url( $url ) . '">' . esc_html__( 'Einstellen', 'feuer-einsatz' ) . '</a>' : '' ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- badge is escaped.
		}
		echo '</tbody></table><p class="description"><a class="button" href="' . esc_url( \FeuerEinsatz\Admin\Setup_Wizard::url() ) . '">' . esc_html__( 'Einrichtung prüfen', 'feuer-einsatz' ) . '</a> <a href="' . esc_url( self::tab_url( 'system' ) ) . '">' . esc_html__( 'Alle Systemprüfungen', 'feuer-einsatz' ) . '</a></p>';

		$s = Settings::all( Settings::GENERAL );
		self::open_form( 'general' );
		self::open_table( __( 'Einsätze', 'feuer-einsatz' ) );
		self::row( __( 'Standardort', 'feuer-einsatz' ), 'fe-default-city', '<input class="regular-text" id="fe-default-city" name="' . esc_attr( Settings::GENERAL ) . '[default_city]" value="' . esc_attr( $s['default_city'] ) . '" maxlength="100">', __( 'Wird bei neuen Einsätzen als Ort vorausgefüllt.', 'feuer-einsatz' ) );
		self::row( __( 'Kürzel vor der Einsatznummer', 'feuer-einsatz' ), 'fe-number-prefix', '<input class="small-text" id="fe-number-prefix" name="' . esc_attr( Settings::GENERAL ) . '[number_prefix]" value="' . esc_attr( $s['number_prefix'] ) . '" maxlength="12" pattern="[A-Za-z0-9-]*">', __( 'Optional, z. B. „FFL“. Erscheint in Dateinamen der externen Sicherung.', 'feuer-einsatz' ) );
		self::row( __( 'Kräfte vor Ort', 'feuer-einsatz' ), '', self::checkbox( 'feuer_einsatz_feature_organizations_enabled', (bool) get_option( 'feuer_einsatz_feature_organizations_enabled', 1 ), __( 'Beteiligte Organisationen erfassen und anzeigen', 'feuer-einsatz' ) ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=feuer-einsatz-organizations' ) ) . '">' . esc_html__( 'Organisationen verwalten', 'feuer-einsatz' ) . '</a>' );
		self::close_table();
		self::open_table( __( 'Hinweise und Wochenübersicht', 'feuer-einsatz' ) );
		\FeuerEinsatz\Core\Advisor::settings_rows();
		self::close_table();
		self::close_form();
	}

	private static function tab_public(): void {
		$s = Settings::all( Settings::PUBLIC );
		$o = Settings::PUBLIC;
		$m = Settings::all( Settings::MEDIA );
		$mo = Settings::MEDIA;
		self::open_form( 'public' );
		self::open_table( __( 'Was auf der Einsatzseite erscheint', 'feuer-einsatz' ) );
		self::row( __( 'Karte', 'feuer-einsatz' ), '', self::checkbox( $o . '[show_map]', $s['show_map'], __( 'Karte zeigen', 'feuer-einsatz' ) ), __( 'Gezeigt wird nur die freigegebene Darstellung (Straße, Abschnitt oder Umkreis), nie der genaue Einsatzort.', 'feuer-einsatz' ) );
		$select = '<select id="fe-map-display" name="' . esc_attr( $o ) . '[map_display]">';
		foreach ( array( 'interactive' => __( 'Interaktive Karte nach Klick', 'feuer-einsatz' ), 'static' => __( 'Nur Kartenbild (keine Anfragen an Kartendienste)', 'feuer-einsatz' ), 'static_then_interactive' => __( 'Kartenbild, interaktiv nach Klick', 'feuer-einsatz' ) ) as $value => $label ) {
			$select .= '<option value="' . esc_attr( $value ) . '"' . selected( $s['map_display'], $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		self::row( __( 'Kartendarstellung', 'feuer-einsatz' ), 'fe-map-display', $select . '</select>' );
		self::row( __( 'Fotos', 'feuer-einsatz' ), '', self::checkbox( $o . '[show_photos]', $s['show_photos'], __( 'Fotos zeigen', 'feuer-einsatz' ) ), __( 'Öffentlich sind nur bearbeitete Kopien ohne Standort- und Kameradaten.', 'feuer-einsatz' ) );
		self::row( __( 'Weitere Angaben', 'feuer-einsatz' ), '', self::checkbox( $o . '[show_categories]', $s['show_categories'], __( 'Kategorien zeigen', 'feuer-einsatz' ) ) . '<br>' . self::checkbox( $o . '[show_organizations]', $s['show_organizations'], __( 'Kräfte vor Ort zeigen', 'feuer-einsatz' ) ) );
		self::row( __( 'Einsätze pro Seite', 'feuer-einsatz' ), 'fe-per-page', '<input type="number" class="small-text" id="fe-per-page" min="5" max="100" name="' . esc_attr( $o ) . '[per_page]" value="' . esc_attr( (string) $s['per_page'] ) . '">', __( 'In der öffentlichen Einsatzliste.', 'feuer-einsatz' ) );
		self::close_table();
		echo '<p class="description">' . esc_html__( 'Karte und Fotos sind Standardwerte; sie lassen sich in jedem Einsatz einzeln ein- oder ausblenden.', 'feuer-einsatz' ) . '</p>';
		self::open_table( __( 'Fotos', 'feuer-einsatz' ) );
		self::row( __( 'Höchstens je Einsatz', 'feuer-einsatz' ), 'fe-max-photos', '<input type="number" class="small-text" id="fe-max-photos" min="1" max="100" name="' . esc_attr( $mo ) . '[max_photos]" value="' . esc_attr( (string) $m['max_photos'] ) . '"> ' . esc_html__( 'Fotos', 'feuer-einsatz' ) );
		self::row( __( 'Größe der öffentlichen Kopie', 'feuer-einsatz' ), 'fe-max-px', '<input type="number" class="small-text" id="fe-max-px" min="640" max="4000" step="10" name="' . esc_attr( $mo ) . '[public_max_px]" value="' . esc_attr( (string) $m['public_max_px'] ) . '"> ' . esc_html__( 'Pixel an der längsten Kante', 'feuer-einsatz' ) );
		self::row( __( 'JPEG-Qualität', 'feuer-einsatz' ), 'fe-quality', '<input type="number" class="small-text" id="fe-quality" min="50" max="95" name="' . esc_attr( $mo ) . '[jpeg_quality]" value="' . esc_attr( (string) $m['jpeg_quality'] ) . '"> %', __( 'Gilt für neu hochgeladene Fotos; vorhandene Kopien bleiben unverändert.', 'feuer-einsatz' ) );
		self::close_table();
		self::close_form();
	}

	private static function tab_archives(): void {
		$backup = System_Checks::all()['backup'];
		echo '<p>' . System_Checks::badge( $backup['state'] ) . ' ' . esc_html( $backup['text'] ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=feuer-einsatz-backup' ) ) . '">' . esc_html__( 'Sicherung & Wiederherstellung öffnen', 'feuer-einsatz' ) . '</a></p>'; // phpcs:ignore WordPress.Security.EscapeOutput -- badge is escaped.
		self::open_form( 'archives' );
		self::open_table();
		\FeuerEinsatz\Backup\Backup_Settings_Form::rows();
		self::close_table();
		self::close_form();
	}

	private static function tab_integration(): void {
		echo '<h2>' . esc_html__( 'Feuer-Mannschaft', 'feuer-einsatz' ) . '</h2>';
		self::mannschaft_status();
		\FeuerEinsatz\Sync\Google_Drive_Admin::render_section();
		if ( class_exists( \FeuerEinsatz\Sync\Remote_Admin::class ) ) {
			\FeuerEinsatz\Sync\Remote_Admin::render_section();
		}
	}

	public static function mannschaft_status(): void {
		global $wpdb;
		$available = Mannschaft_Reader::is_available();
		$people    = Schema::table_names()['people'];
		$last      = $wpdb->get_var( $wpdb->prepare( "SELECT MAX(last_synced_at) FROM {$people} WHERE source_plugin = %s", 'feuer_mannschaft' ) );
		$linked    = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$people} WHERE source_plugin = %s", 'feuer_mannschaft' ) );
		$error     = get_option( 'feuer_einsatz_mannschaft_sync_error' );
		echo '<table class="widefat striped feuer-einsatz-status-table"><tbody>';
		echo '<tr><th scope="row">' . esc_html__( 'Verbindung', 'feuer-einsatz' ) . '</th><td>' . ( $available ? '<span class="feuer-einsatz-status is-ok">' . esc_html__( 'aktiv', 'feuer-einsatz' ) . '</span>' : '<span class="feuer-einsatz-status ' . ( $linked > 0 ? 'is-warning' : 'is-off' ) . '">' . esc_html__( 'nicht aktiv', 'feuer-einsatz' ) . '</span> ' . esc_html__( 'Lokale Teilnehmer bleiben nutzbar.', 'feuer-einsatz' ) ) . '</td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Verknüpfte Profile', 'feuer-einsatz' ) . '</th><td>' . esc_html( number_format_i18n( $linked ) ) . '</td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Letzter Abgleich', 'feuer-einsatz' ) . '</th><td>' . esc_html( $last ? get_date_from_gmt( (string) $last, 'd.m.Y H:i' ) : '—' ) . '</td></tr>';
		if ( is_array( $error ) || ( is_string( $error ) && '' !== $error ) ) {
			echo '<tr><th scope="row">' . esc_html__( 'Letzter Fehler', 'feuer-einsatz' ) . '</th><td><span class="feuer-einsatz-status is-warning">' . esc_html__( 'Prüfen', 'feuer-einsatz' ) . '</span> ' . esc_html( is_array( $error ) ? (string) ( $error['message'] ?? wp_json_encode( $error ) ) : $error ) . '</td></tr>';
		}
		echo '</tbody></table>';
		if ( $available && current_user_can( 'edit_posts' ) ) {
			echo '<p><a href="' . esc_url( admin_url( 'edit.php?post_type=feuer_mannschaft' ) ) . '">' . esc_html__( 'Profile in Feuer-Mannschaft verwalten', 'feuer-einsatz' ) . '</a></p>';
		}
	}

	private static function tab_access(): void {
		$s     = Settings::all( Settings::ACCESS );
		$o     = Settings::ACCESS;
		$roles = wp_roles()->get_names();
		self::open_form( 'access' );
		self::open_table();
		foreach ( array( 'edit_roles' => array( __( 'Einsätze anlegen und bearbeiten', 'feuer-einsatz' ), __( 'Es gelten zusätzlich die WordPress-Rechte der Rolle, z. B. bearbeiten Autoren nur eigene Einsätze. Veröffentlichen erfordert das Recht „Beiträge veröffentlichen“.', 'feuer-einsatz' ) ), 'statistics_roles' => array( __( 'Statistik ansehen', 'feuer-einsatz' ), '' ) ) as $key => [ $label, $help ] ) {
			$boxes = '<fieldset><legend class="screen-reader-text">' . esc_html( $label ) . '</legend>';
			foreach ( $roles as $role => $name ) {
				$is_admin = 'administrator' === $role;
				$boxes   .= '<label class="feuer-einsatz-role"><input type="checkbox" name="' . esc_attr( $o . '[' . $key . '][]' ) . '" value="' . esc_attr( $role ) . '"' . checked( in_array( $role, $s[ $key ], true ), true, false ) . disabled( $is_admin, true, false ) . '> ' . esc_html( translate_user_role( $name ) ) . '</label><br>';
			}
			$boxes .= '</fieldset>';
			self::row( $label, '', $boxes, $help );
		}
		self::close_table();
		self::close_form();
		echo '<p class="description">' . esc_html__( 'Einstellungen, Sicherungen, Archive und Integrationen sind immer nur Administratoren zugänglich.', 'feuer-einsatz' ) . '</p>';
	}
}
