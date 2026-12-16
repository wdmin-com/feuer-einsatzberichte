<?php
/**
 * Shared frame of the plugin's admin screens: page header, section tabs and menu icon.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders the white page header every plugin screen starts with.
 */
final class Admin_Ui {

	/** Body class that scopes the plugin's admin styles. */
	public const BODY_CLASS = 'feuer-einsatz-admin';

	/**
	 * Flame outline used as menu icon and in the page header (24×24, currentColor).
	 */
	private const FLAME_PATH = 'M12 2.5c.4 2.6-.6 4.4-2 6-1.5 1.7-3.5 3.4-3.5 6.6A5.5 5.5 0 0 0 12 20.6a5.5 5.5 0 0 0 5.5-5.5c0-2.2-1-3.9-2.2-5.2-.3 1.4-1 2.4-2.1 2.9.6-3.4-.2-7.3-1.2-10.3Zm0 10.4c.9 1.1 2 2.2 2 3.7a2 2 0 0 1-4 0c0-1.5 1-2.6 2-3.7Z';

	/**
	 * Administration screens that are not in the side menu. They keep their addresses and are
	 * reached through Einstellungen › Verwaltung (menu slug => true).
	 */
	public const MANAGED_PAGES = array(
		'feuer-einsatz-local-people'  => true,
		'feuer-einsatz-organizations' => true,
		'feuer-einsatz-backup'        => true,
		'feuer-einsatz-privacy'       => true,
		'feuer-einsatz-setup'         => true,
		'feuer-einsatz-jobs'          => true,
	);

	public static function register(): void {
		add_filter( 'admin_body_class', array( self::class, 'body_class' ) );
		// After WordPress checked access to the current screen (that check needs the menu entry), before the menu is printed.
		add_action( 'admin_head', array( self::class, 'hide_managed_pages' ), 1 );
		add_filter( 'parent_file', array( self::class, 'highlight_parent' ), 20 );
	}

	/** Address of the settings tab that lists the administration screens. */
	public static function manage_url(): string {
		return add_query_arg( array( 'page' => 'feuer-einsatz-settings', 'tab' => 'manage' ), admin_url( 'admin.php' ) );
	}

	private static function category_menu_slug(): string {
		return 'edit-tags.php?taxonomy=' . \FeuerEinsatz\Reports\Category_Taxonomy::NAME . '&post_type=' . \FeuerEinsatz\Reports\Report_Type::NAME;
	}

	/**
	 * Keeps the side menu to the main screens. Runs on admin_head: removing the entries during
	 * admin_menu would make WordPress refuse to open the screens.
	 */
	public static function hide_managed_pages(): void {
		$parent = Overview_Page::PAGE;
		foreach ( array_keys( self::MANAGED_PAGES ) as $slug ) {
			remove_submenu_page( $parent, $slug );
		}
		remove_submenu_page( $parent, self::category_menu_slug() );
	}

	/**
	 * On a screen without its own menu entry, "Einstellungen" (or "Logs" for jobs) stays marked.
	 *
	 * @param mixed $parent_file Current parent file.
	 * @return mixed
	 */
	public static function highlight_parent( $parent_file ) {
		global $submenu_file, $plugin_page;
		$screen      = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$is_category = $screen && 'edit-tags' === $screen->base && \FeuerEinsatz\Reports\Category_Taxonomy::NAME === $screen->taxonomy;
		if ( $is_category || ( is_string( $plugin_page ) && isset( self::MANAGED_PAGES[ $plugin_page ] ) ) ) {
			$submenu_file = 'feuer-einsatz-jobs' === $plugin_page ? Logs_Page::PAGE : 'feuer-einsatz-settings'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
			return Overview_Page::PAGE;
		}
		return $parent_file;
	}

	/**
	 * Marks the plugin's own screens so admin.css can style them without touching other pages.
	 *
	 * @param string $classes Space separated body classes.
	 * @return string
	 */
	public static function body_class( string $classes ): string {
		$page = isset( $_GET['page'] ) && is_scalar( $_GET['page'] ) ? sanitize_key( wp_unslash( (string) $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( str_starts_with( $page, 'feuer-einsatz' ) ) {
			$classes .= ' ' . self::BODY_CLASS;
		}
		return $classes;
	}

	/** Menu icon as data URI; WordPress recolours it to match the admin colour scheme. */
	public static function menu_icon(): string {
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><path fill="black" fill-rule="evenodd" d="' . self::FLAME_PATH . '"/></svg>';
		return 'data:image/svg+xml;base64,' . base64_encode( $svg ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- data URI for the menu icon.
	}

	/**
	 * Prints the page header. Call it directly after opening `<div class="wrap">`.
	 *
	 * Supported arguments:
	 * - lead:    one sentence under the title.
	 * - actions: list of [ 'label' => string, 'url' => string, 'primary' => bool ].
	 * - tabs:    map key => [ 'label' => string, 'url' => string ] for the section navigation.
	 * - current: key of the active tab.
	 * - tabs_label: accessible name of the tab navigation.
	 *
	 * @param string $title Page title (plain text).
	 * @param array  $args  See above.
	 * @return void
	 */
	public static function page_header( string $title, array $args = array() ): void {
		$lead    = (string) ( $args['lead'] ?? '' );
		$actions = (array) ( $args['actions'] ?? array() );
		$tabs    = (array) ( $args['tabs'] ?? array() );
		$current = (string) ( $args['current'] ?? '' );

		echo '<header class="fe-page-header' . ( $tabs ? ' has-tabs' : '' ) . '"><div class="fe-page-header__row"><div class="fe-page-header__titles">';
		$page = isset( $_GET['page'] ) && is_scalar( $_GET['page'] ) ? sanitize_key( wp_unslash( (string) $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		echo '<p class="fe-page-header__brand"><svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true" focusable="false"><path fill="currentColor" fill-rule="evenodd" d="' . esc_attr( self::FLAME_PATH ) . '"/></svg>' . esc_html__( 'Einsatzberichte', 'feuer-einsatz' );
		if ( isset( self::MANAGED_PAGES[ $page ] ) ) {
			// Breadcrumb back to where these screens are listed.
			echo '<span aria-hidden="true">›</span><a href="' . esc_url( self::manage_url() ) . '">' . esc_html__( 'Einstellungen', 'feuer-einsatz' ) . ' › ' . esc_html__( 'Verwaltung', 'feuer-einsatz' ) . '</a>';
		}
		echo '</p>';
		echo '<h1>' . esc_html( $title ) . '</h1>';
		if ( '' !== $lead ) {
			echo '<p class="fe-page-header__lead">' . esc_html( $lead ) . '</p>';
		}
		echo '</div>';
		if ( $actions ) {
			echo '<div class="fe-page-header__actions">';
			foreach ( $actions as $action ) {
				echo '<a class="button' . ( ! empty( $action['primary'] ) ? ' button-primary' : '' ) . '" href="' . esc_url( (string) $action['url'] ) . '">' . esc_html( (string) $action['label'] ) . '</a>';
			}
			echo '</div>';
		}
		echo '</div>';
		if ( $tabs ) {
			echo '<nav class="fe-tabs" aria-label="' . esc_attr( (string) ( $args['tabs_label'] ?? __( 'Bereiche', 'feuer-einsatz' ) ) ) . '">';
			foreach ( $tabs as $key => $tab ) {
				$active = (string) $key === $current;
				echo '<a class="fe-tab' . ( $active ? ' is-active' : '' ) . '" href="' . esc_url( (string) $tab['url'] ) . '"' . ( $active ? ' aria-current="page"' : '' ) . '>' . esc_html( (string) $tab['label'] ) . '</a>';
			}
			echo '</nav>';
		}
		echo '</header><hr class="wp-header-end">';
	}
}
