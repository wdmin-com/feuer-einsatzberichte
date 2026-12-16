<?php
/**
 * "Einrichtung": guided setup on first activation, and a check that can be run again at any time.
 * Each step shows its own state (In Ordnung / Prüfen / Fehler / Nicht eingerichtet) and how to fix it.
 * Fields save through the existing settings sanitizers; the page never blocks the plugin.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Admin;

use FeuerEinsatz\Backup\Backup_Settings;
use FeuerEinsatz\Backup\Backup_Store;
use FeuerEinsatz\Infrastructure\Schema;
use FeuerEinsatz\Reports\Category_Taxonomy;
use FeuerEinsatz\Settings\Settings;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Setup_Wizard {
	public const PAGE     = 'feuer-einsatz-setup';
	public const STATE    = 'feuer_einsatz_setup_state';
	public const REDIRECT = 'feuer_einsatz_setup_redirect';
	public const MAIL     = 'feuer_einsatz_mail_test';

	/** Suggested categories for a volunteer fire brigade; created only on request. */
	public const DEFAULT_CATEGORIES = array( 'Brand', 'Technische Hilfe', 'Fehlalarm', 'Unwetter', 'Gefahrgut', 'Rettungsdienst', 'Sonstiges' );

	public static function register(): void {
		add_action( 'admin_init', array( self::class, 'maybe_redirect' ), 1 );
		add_action( 'admin_post_feuer_einsatz_setup', array( self::class, 'handle' ) );
	}

	public static function url( string $step = '' ): string {
		$args = array( 'page' => self::PAGE );
		if ( '' !== $step ) {
			$args['step'] = $step;
		}
		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/** Called on activation: the next admin page view opens the setup once. */
	public static function on_activation(): void {
		if ( ( defined( 'WP_CLI' ) && WP_CLI ) || ! empty( self::state()['completed_at'] ) ) {
			return;
		}
		update_option( self::REDIRECT, 1, false );
	}

	public static function maybe_redirect(): void {
		if ( ! get_option( self::REDIRECT ) || ! current_user_can( 'manage_options' ) || wp_doing_ajax() || ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) || is_network_admin() || isset( $_GET['activate-multi'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		delete_option( self::REDIRECT );
		wp_safe_redirect( self::url() );
		exit;
	}

	private static function state(): array {
		$state = get_option( self::STATE, array() );
		return is_array( $state ) ? $state : array();
	}

	private static function update_state( array $changes ): void {
		update_option( self::STATE, array_merge( self::state(), $changes ), false );
	}

	/** Step keys with their titles, in order. */
	public static function steps(): array {
		return array(
			'system'      => __( 'System', 'feuer-einsatz' ),
			'feuerwehr'   => __( 'Feuerwehr', 'feuer-einsatz' ),
			'karten'      => __( 'Karten', 'feuer-einsatz' ),
			'teilnehmer'  => __( 'Teilnehmer', 'feuer-einsatz' ),
			'kategorien'  => __( 'Kategorien und Kräfte vor Ort', 'feuer-einsatz' ),
			'oeffentlich' => __( 'Öffentliche Seite', 'feuer-einsatz' ),
			'sicherung'   => __( 'Sicherung', 'feuer-einsatz' ),
			'optional'    => __( 'Optional', 'feuer-einsatz' ),
			'abschluss'   => __( 'Abschluss', 'feuer-einsatz' ),
		);
	}

	/* --- Checks per step --------------------------------------------------- */

	/**
	 * Every check of every step.
	 *
	 * @return array<string, array<int, array{label:string, state:string, text:string, url:string, action:string}>>
	 */
	public static function checks(): array {
		$system = System_Checks::all();
		return array(
			'system'      => array( $system['database'], $system['storage'], $system['cron'], self::https_check(), self::mail_check(), self::space_check() ),
			'feuerwehr'   => array( self::station_check(), self::general_check() ),
			'karten'      => array( $system['maps'] ),
			'teilnehmer'  => array( $system['mannschaft'], self::people_check() ),
			'kategorien'  => array( self::category_check(), self::organization_check() ),
			'oeffentlich' => array( self::permalink_check(), self::public_page_check() ),
			'sicherung'   => array( $system['backup'], self::remote_check() ),
			'optional'    => array( $system['ai'], $system['drive'] ),
		);
	}

	/** Worst state of a list of checks; "Nicht eingerichtet" (optional parts) only when nothing else is set up. */
	public static function worst( array $checks ): string {
		$rank  = array( System_Checks::ERROR => 3, System_Checks::WARNING => 2, System_Checks::OK => 1 );
		$worst = '';
		foreach ( $checks as $check ) {
			$state = $check['state'];
			if ( isset( $rank[ $state ] ) && ( '' === $worst || $rank[ $state ] > $rank[ $worst ] ) ) {
				$worst = $state;
			}
		}
		return '' === $worst ? System_Checks::OFF : $worst;
	}

	/**
	 * Done / open counts for the "Hinweise" and the final page.
	 *
	 * @return array{done:int, total:int, open:int, errors:int, states:array<string,string>}
	 */
	public static function summary( ?array $checks = null ): array {
		$checks  = $checks ?? self::checks();
		$skipped = (array) ( self::state()['skipped'] ?? array() );
		$states  = array();
		$done    = 0;
		$errors  = 0;
		foreach ( $checks as $step => $list ) {
			$state = self::worst( $list );
			if ( 'optional' === $step && System_Checks::ERROR !== $state ) {
				$state = System_Checks::OK;
			}
			$states[ $step ] = $state;
			if ( System_Checks::ERROR === $state ) {
				++$errors;
			}
			if ( in_array( $state, array( System_Checks::OK, System_Checks::OFF ), true ) || ( isset( $skipped[ $step ] ) && System_Checks::ERROR !== $state ) ) {
				++$done;
			}
		}
		return array( 'done' => $done, 'total' => count( $checks ), 'open' => count( $checks ) - $done, 'errors' => $errors, 'states' => $states );
	}

	private static function check( string $label, string $state, string $text, string $url = '', string $action = '' ): array {
		return array( 'label' => $label, 'state' => $state, 'text' => $text, 'url' => $url, 'action' => $action );
	}

	private static function https_check(): array {
		$label = __( 'Verschlüsselte Verbindung (HTTPS)', 'feuer-einsatz' );
		return str_starts_with( (string) home_url( '/' ), 'https://' )
			? self::check( $label, System_Checks::OK, __( 'Die Website nutzt HTTPS.', 'feuer-einsatz' ) )
			: self::check( $label, System_Checks::WARNING, __( 'Die Website-Adresse beginnt nicht mit https://. Anmeldedaten und Einsatzdaten werden unverschlüsselt übertragen; Google- und Microsoft-Anmeldungen verlangen HTTPS.', 'feuer-einsatz' ) );
	}

	private static function mail_check(): array {
		$label = __( 'E-Mail-Versand', 'feuer-einsatz' );
		$test  = get_option( self::MAIL );
		if ( ! is_array( $test ) ) {
			return self::check( $label, System_Checks::WARNING, __( 'Noch nicht getestet. Ohne funktionierenden Versand erfahren Sie nicht, wenn eine Sicherung fehlschlägt.', 'feuer-einsatz' ), self::url( 'system' ), __( 'Test-E-Mail senden', 'feuer-einsatz' ) );
		}
		$when = wp_date( 'd.m.Y H:i', (int) $test['at'] );
		return ! empty( $test['ok'] )
			? self::check( $label, System_Checks::OK, sprintf( /* translators: 1: address, 2: date */ __( 'Test-E-Mail an %1$s am %2$s übergeben. Bitte den Eingang prüfen.', 'feuer-einsatz' ), (string) $test['to'], $when ) )
			: self::check( $label, System_Checks::ERROR, sprintf( /* translators: 1: date, 2: error */ __( 'Test vom %1$s fehlgeschlagen: %2$s Ein SMTP-Plugin oder die Mail-Einstellungen des Hosters prüfen.', 'feuer-einsatz' ), $when, (string) $test['message'] ), self::url( 'system' ), __( 'Erneut testen', 'feuer-einsatz' ) );
	}

	private static function space_check(): array {
		$label = __( 'Freier Speicherplatz', 'feuer-einsatz' );
		$dir   = Backup_Store::directory( 'backups' );
		if ( is_wp_error( $dir ) ) {
			return self::check( $label, System_Checks::OFF, __( 'Erst messbar, wenn der geschützte Speicher eingerichtet ist.', 'feuer-einsatz' ) );
		}
		$free = function_exists( 'disk_free_space' ) ? @disk_free_space( $dir ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( false === $free ) {
			return self::check( $label, System_Checks::OFF, __( 'Der Server gibt den freien Speicher nicht an.', 'feuer-einsatz' ) );
		}
		$items = Backup_Store::all();
		$size  = ! is_wp_error( $items ) && $items ? (int) $items[0]['size'] : 0;
		$need  = max( 100 * 1024 * 1024, 5 * $size );
		return $free >= $need
			? self::check( $label, System_Checks::OK, sprintf( /* translators: %s: size */ __( '%s frei im geschützten Speicher.', 'feuer-einsatz' ), size_format( (int) $free ) ) )
			: self::check( $label, System_Checks::WARNING, sprintf( /* translators: %s: size */ __( 'Nur %s frei. Für mehrere Sicherungen mehr Speicher vorsehen.', 'feuer-einsatz' ), size_format( (int) $free ) ) );
	}

	private static function station_check(): array {
		$label   = __( 'Feuerwehrhaus auf der Karte', 'feuer-einsatz' );
		$station = get_option( 'feuer_einsatz_public_station', array() );
		return is_array( $station ) && ! empty( $station['show'] ) && '' !== (string) ( $station['label'] ?? '' )
			? self::check( $label, System_Checks::OK, sprintf( /* translators: %s: name */ __( '„%s“ wird auf öffentlichen Karten angezeigt.', 'feuer-einsatz' ), (string) $station['label'] ) )
			: self::check( $label, System_Checks::WARNING, __( 'Nicht eingetragen. Mit Feuerwehrhaus sehen Besucher, wo der Einsatz im Verhältnis zur Wache lag.', 'feuer-einsatz' ) );
	}

	private static function general_check(): array {
		$label = __( 'Standardort und Kürzel', 'feuer-einsatz' );
		$s     = Settings::all( Settings::GENERAL );
		$saved = ! empty( self::state()['saved']['feuerwehr'] ) || false !== get_option( Settings::GENERAL, false );
		$text  = sprintf( /* translators: 1: city, 2: prefix */ __( 'Standardort: %1$s · Kürzel: %2$s', 'feuer-einsatz' ), $s['default_city'], '' !== $s['number_prefix'] ? $s['number_prefix'] : '—' );
		return $saved ? self::check( $label, System_Checks::OK, $text ) : self::check( $label, System_Checks::WARNING, $text . ' ' . __( '(Voreinstellung, noch nicht bestätigt)', 'feuer-einsatz' ) );
	}

	private static function count_table( string $key ): int {
		global $wpdb;
		$table = Schema::table_names()[ $key ];
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	private static function people_check(): array {
		$label = __( 'Teilnehmer', 'feuer-einsatz' );
		$count = self::count_table( 'people' );
		$url   = admin_url( 'admin.php?page=feuer-einsatz-local-people' );
		return $count > 0
			? self::check( $label, System_Checks::OK, sprintf( /* translators: %s: count */ __( '%s Teilnehmer vorhanden.', 'feuer-einsatz' ), number_format_i18n( $count ) ), $url, __( 'Teilnehmer öffnen', 'feuer-einsatz' ) )
			: self::check( $label, System_Checks::WARNING, __( 'Noch keine Teilnehmer. Ohne sie lassen sich Einsätzen keine Personen zuordnen.', 'feuer-einsatz' ), $url, __( 'Teilnehmer anlegen', 'feuer-einsatz' ) );
	}

	private static function category_check(): array {
		$label = __( 'Kategorien', 'feuer-einsatz' );
		$count = (int) wp_count_terms( array( 'taxonomy' => Category_Taxonomy::NAME, 'hide_empty' => false ) );
		return $count > 0
			? self::check( $label, System_Checks::OK, sprintf( /* translators: %s: count */ __( '%s Kategorien angelegt.', 'feuer-einsatz' ), number_format_i18n( $count ) ) )
			: self::check( $label, System_Checks::WARNING, __( 'Noch keine Kategorien. Unten lässt sich ein Grundstock mit einem Klick anlegen.', 'feuer-einsatz' ) );
	}

	private static function organization_check(): array {
		$label = __( 'Kräfte vor Ort', 'feuer-einsatz' );
		if ( ! get_option( 'feuer_einsatz_feature_organizations_enabled', 1 ) ) {
			return self::check( $label, System_Checks::OFF, __( 'Ausgeschaltet.', 'feuer-einsatz' ) );
		}
		$count = self::count_table( 'organizations' );
		$url   = admin_url( 'admin.php?page=feuer-einsatz-organizations' );
		return $count > 0
			? self::check( $label, System_Checks::OK, sprintf( /* translators: %s: count */ __( '%s Organisationen angelegt.', 'feuer-einsatz' ), number_format_i18n( $count ) ), $url, __( 'Organisationen verwalten', 'feuer-einsatz' ) )
			: self::check( $label, System_Checks::OFF, __( 'Noch keine Organisationen (z. B. Rettungsdienst, Polizei, Nachbarwehren). Optional.', 'feuer-einsatz' ), $url, __( 'Organisationen anlegen', 'feuer-einsatz' ) );
	}

	private static function permalink_check(): array {
		$label = __( 'Permalinks', 'feuer-einsatz' );
		return '' !== (string) get_option( 'permalink_structure' )
			? self::check( $label, System_Checks::OK, __( 'Sprechende Adressen sind eingeschaltet.', 'feuer-einsatz' ) )
			: self::check( $label, System_Checks::ERROR, __( 'Einfache Permalinks (?p=123) sind eingestellt; die Einsatzadressen /einsaetze/… funktionieren so nicht.', 'feuer-einsatz' ), admin_url( 'options-permalink.php' ), __( 'Permalinks einstellen', 'feuer-einsatz' ) );
	}

	/** A published page that shows the report overview by shortcode. Nothing is created automatically. */
	private static function public_page_check(): array {
		global $wpdb;
		$label = __( 'Seite mit der Einsatzübersicht', 'feuer-einsatz' );
		$page  = $wpdb->get_row( "SELECT ID, post_title FROM {$wpdb->posts} WHERE post_type = 'page' AND post_status = 'publish' AND ( post_content LIKE '%[feuer\\_einsatz\\_liste%' OR post_content LIKE '%[feu\\_einsatz\\_liste%' OR post_content LIKE '%[feu\\_einsatz\\_seite%' ) ORDER BY ID ASC LIMIT 1" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( $page ) {
			return self::check( $label, System_Checks::OK, sprintf( /* translators: 1: title, 2: address */ __( '„%1$s“ (%2$s) zeigt die Einsätze.', 'feuer-einsatz' ), $page->post_title, wp_make_link_relative( (string) get_permalink( (int) $page->ID ) ) ), (string) get_permalink( (int) $page->ID ), __( 'Ansehen', 'feuer-einsatz' ) );
		}
		return self::check( $label, System_Checks::WARNING, __( 'Keine veröffentlichte Seite mit [feu_einsatz_liste] oder [feuer_einsatz_liste] gefunden. Die Einsatzübersicht erscheint erst, wenn eine Seite einen dieser Shortcodes enthält (beim Umzug vom alten Plugin: die bisherige Seite /einsaetze/).', 'feuer-einsatz' ), admin_url( 'edit.php?post_type=page' ), __( 'Seiten öffnen', 'feuer-einsatz' ) );
	}

	private static function remote_check(): array {
		$label = __( 'Kopie außerhalb des Servers', 'feuer-einsatz' );
		if ( ! class_exists( \FeuerEinsatz\Remote\Remote_Sync::class ) ) {
			return self::check( $label, System_Checks::OFF, __( 'Nicht verfügbar.', 'feuer-einsatz' ) );
		}
		$targets = \FeuerEinsatz\Remote\Remote_Sync::targets();
		$send    = ! empty( \FeuerEinsatz\Remote\Remote_Settings::all()['send_backups'] );
		$url     = System_Checks::settings_url( 'integration' );
		if ( ! $targets ) {
			return self::check( $label, System_Checks::WARNING, __( 'Sicherungen liegen nur auf diesem Server. Fällt er aus, sind Daten und Sicherungen verloren. Google Drive, OneDrive oder FTP einrichten.', 'feuer-einsatz' ), $url, __( 'Ziel einrichten', 'feuer-einsatz' ) );
		}
		$names = implode( ', ', array_map( static fn( $t ) => $t->label(), $targets ) );
		return $send
			? self::check( $label, System_Checks::OK, sprintf( /* translators: %s: targets */ __( 'Jede Sicherung wird automatisch übertragen nach: %s.', 'feuer-einsatz' ), $names ), $url, __( 'Einstellen', 'feuer-einsatz' ) )
			: self::check( $label, System_Checks::WARNING, sprintf( /* translators: %s: targets */ __( '%s ist verbunden, aber „Sicherungen übertragen“ ist ausgeschaltet.', 'feuer-einsatz' ), $names ), $url, __( 'Einschalten', 'feuer-einsatz' ) );
	}

	/* --- Saving ------------------------------------------------------------ */

	public static function handle(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sie dürfen die Einrichtung nicht ändern.', 'feuer-einsatz' ), 403 );
		}
		check_admin_referer( 'feuer_einsatz_setup' );
		$step = isset( $_POST['step'] ) ? sanitize_key( wp_unslash( (string) $_POST['step'] ) ) : 'system';
		$step = isset( self::steps()[ $step ] ) ? $step : 'system';
		$do   = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( (string) $_POST['do'] ) ) : 'save';
		$result = self::apply( $step, $do, wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- each field is sanitized by its settings class.
		$args   = array( 'step' => $step );
		if ( $result instanceof WP_Error ) {
			$args['setup_error'] = \FeuerEinsatz\Core\Admin_Notices::store_error( $result );
		} else {
			$args['setup_message'] = $result;
			if ( in_array( $do, array( 'save_next', 'skip' ), true ) ) {
				$keys         = array_keys( self::steps() );
				$args['step'] = $keys[ min( count( $keys ) - 1, (int) array_search( $step, $keys, true ) + 1 ) ];
			}
		}
		wp_safe_redirect( add_query_arg( $args, self::url() ) );
		exit;
	}

	/**
	 * Applies one form submission.
	 *
	 * @param array<string, mixed> $post Unslashed request fields.
	 * @return string|WP_Error Message key.
	 */
	public static function apply( string $step, string $do, array $post ) {
		if ( 'skip' === $do ) {
			$state            = self::state();
			$state['skipped'] = array_merge( (array) ( $state['skipped'] ?? array() ), array( $step => time() ) );
			update_option( self::STATE, $state, false );
			return 'skipped';
		}
		if ( 'finish' === $do ) {
			self::update_state( array( 'completed_at' => time() ) );
			return 'finished';
		}
		switch ( $step ) {
			case 'system':
				return 'mail' === $do ? self::send_test_mail() : 'saved';
			case 'feuerwehr':
				$general = Settings::sanitize( Settings::GENERAL, array_merge( Settings::all( Settings::GENERAL ), array_intersect_key( (array) ( $post['general'] ?? array() ), array_flip( array( 'default_city', 'number_prefix' ) ) ) ) );
				update_option( Settings::GENERAL, $general );
				$station = (array) ( $post['station'] ?? array() );
				if ( ! empty( $station['show'] ) || '' !== trim( (string) ( $station['label'] ?? '' ) ) ) {
					$saved = ( new \FeuerEinsatz\Maps\Station_Service() )->save( $station );
					if ( is_wp_error( $saved ) ) {
						return $saved;
					}
				}
				self::mark_saved( 'feuerwehr' );
				return 'saved';
			case 'teilnehmer':
				if ( 'sync' === $do ) {
					if ( ! class_exists( \FeuerEinsatz\People\Mannschaft_Reader::class ) || ! \FeuerEinsatz\People\Mannschaft_Reader::is_available() ) {
						return new WP_Error( 'feuer_einsatz_setup_no_mannschaft', __( 'Feuer-Mannschaft ist nicht aktiv; es gibt nichts abzugleichen.', 'feuer-einsatz' ) );
					}
					wp_clear_scheduled_hook( \FeuerEinsatz\People\Mannschaft_Sync::RECONCILE_HOOK );
					wp_schedule_single_event( time(), \FeuerEinsatz\People\Mannschaft_Sync::RECONCILE_HOOK );
					return 'sync_started';
				}
				return 'saved';
			case 'kategorien':
				return self::create_categories( (array) ( $post['categories'] ?? array() ) );
			case 'sicherung':
				if ( 'backup' === $do ) {
					$created = ( new \FeuerEinsatz\Backup\Snapshot_Writer() )->create( 'manual', __( 'Erste Sicherung (Einrichtung)', 'feuer-einsatz' ) );
					return is_wp_error( $created ) ? $created : 'backup_created';
				}
				update_option( Backup_Settings::OPTION, Backup_Settings::sanitize( (array) ( $post[ Backup_Settings::OPTION ] ?? array() ) ) );
				self::mark_saved( 'sicherung' );
				return 'saved';
			case 'optional':
				update_option( \FeuerEinsatz\Core\Advisor::SETTINGS, \FeuerEinsatz\Core\Advisor::sanitize( (array) ( $post[ \FeuerEinsatz\Core\Advisor::SETTINGS ] ?? array() ) ) );
				return 'saved';
		}
		return 'saved';
	}

	private static function mark_saved( string $step ): void {
		$state          = self::state();
		$state['saved'] = array_merge( (array) ( $state['saved'] ?? array() ), array( $step => time() ) );
		update_option( self::STATE, $state, false );
	}

	/** @return string|WP_Error */
	private static function send_test_mail() {
		$to    = Backup_Settings::get( 'notify_email' ) ?: (string) get_option( 'admin_email' );
		$error = '';
		$catch = static function ( $wp_error ) use ( &$error ): void {
			$error = $wp_error instanceof WP_Error ? $wp_error->get_error_message() : '';
		};
		add_action( 'wp_mail_failed', $catch );
		$ok = is_email( $to ) && wp_mail( $to, '[' . wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) . '] ' . __( 'Test-E-Mail der Einsatzberichte', 'feuer-einsatz' ), __( 'Diese Nachricht bestätigt, dass Ihre Website E-Mails versenden kann. So erfahren Sie zuverlässig, wenn eine Sicherung fehlschlägt.', 'feuer-einsatz' ) . "\n\n-- \n" . \FeuerEinsatz\Core\Author_Info::credit_line() );
		remove_action( 'wp_mail_failed', $catch );
		$message = $ok ? '' : ( '' !== $error ? $error : ( is_email( $to ) ? __( 'wp_mail() hat den Versand abgelehnt.', 'feuer-einsatz' ) : __( 'Keine gültige Empfängeradresse.', 'feuer-einsatz' ) ) );
		update_option( self::MAIL, array( 'at' => time(), 'ok' => (bool) $ok, 'to' => (string) $to, 'message' => $message ), false );
		return $ok ? 'mail_sent' : new WP_Error( 'feuer_einsatz_setup_mail_failed', __( 'Die Test-E-Mail konnte nicht versendet werden:', 'feuer-einsatz' ) . ' ' . $message );
	}

	/** @return string|WP_Error */
	private static function create_categories( array $selected ) {
		$created = 0;
		foreach ( $selected as $name ) {
			$name = sanitize_text_field( (string) $name );
			if ( ! in_array( $name, self::DEFAULT_CATEGORIES, true ) || term_exists( $name, Category_Taxonomy::NAME ) ) {
				continue;
			}
			$term = wp_insert_term( $name, Category_Taxonomy::NAME );
			if ( is_wp_error( $term ) ) {
				return $term;
			}
			++$created;
		}
		return $created > 0 ? 'categories_created' : 'saved';
	}

	/* --- Page -------------------------------------------------------------- */

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sie dürfen diese Seite nicht öffnen.', 'feuer-einsatz' ) );
		}
		$steps   = self::steps();
		$current = isset( $_GET['step'] ) ? sanitize_key( wp_unslash( (string) $_GET['step'] ) ) : 'system'; // phpcs:ignore WordPress.Security.NonceVerification
		$current = isset( $steps[ $current ] ) ? $current : 'system';
		$checks  = self::checks();
		$summary = self::summary( $checks );

		echo '<div class="wrap feuer-einsatz-setup">';
		Admin_Ui::page_header( __( 'Einrichtung', 'feuer-einsatz' ), array( 'lead' => __( 'Schritt für Schritt alles Nötige einstellen. Die Seite lässt sich jederzeit wieder öffnen, um zu prüfen, ob alle Angaben vollständig sind.', 'feuer-einsatz' ) ) );
		$percent = $summary['total'] > 0 ? (int) round( 100 * $summary['done'] / $summary['total'] ) : 0;
		echo '<div class="fe-progress"><p class="fe-progress__label"><strong>' . esc_html( sprintf( /* translators: 1: done, 2: total */ __( '%1$d von %2$d Schritten erledigt.', 'feuer-einsatz' ), $summary['done'], $summary['total'] ) ) . '</strong></p><span class="fe-progress__track" aria-hidden="true"><span class="fe-progress__bar" style="width:' . (int) $percent . '%"></span></span></div>';
		self::notices();

		echo '<nav aria-label="' . esc_attr__( 'Schritte der Einrichtung', 'feuer-einsatz' ) . '"><ol class="feuer-einsatz-steps">';
		$n = 0;
		foreach ( $steps as $key => $title ) {
			++$n;
			$state = $summary['states'][ $key ] ?? '';
			$classes = trim( ( $key === $current ? 'is-current ' : '' ) . ( '' !== $state ? 'is-state-' . sanitize_html_class( $state ) : '' ) );
			echo '<li' . ( '' !== $classes ? ' class="' . esc_attr( $classes ) . '"' : '' ) . '><a href="' . esc_url( self::url( $key ) ) . '"' . ( $key === $current ? ' aria-current="step"' : '' ) . '><span class="feuer-einsatz-step-number">' . (int) $n . '</span> ' . esc_html( $title ) . '</a>';
			if ( '' !== $state ) {
				echo ' ' . System_Checks::badge( $state ); // phpcs:ignore WordPress.Security.EscapeOutput -- badge is escaped.
			}
			echo '</li>';
		}
		echo '</ol></nav>';

		echo '<section class="feuer-einsatz-section"><h2>' . esc_html( (string) ( array_search( $current, array_keys( $steps ), true ) + 1 ) . '. ' . $steps[ $current ] ) . '</h2>';
		if ( isset( $checks[ $current ] ) ) {
			self::render_checks( $checks[ $current ] );
		}
		$method = 'step_' . $current;
		self::$method( $summary );
		echo '</section></div>';
	}

	private static function notices(): void {
		$token = isset( $_GET['setup_error'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['setup_error'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( '' !== $token ) {
			$notice = \FeuerEinsatz\Core\Admin_Notices::get_error( $token );
			echo '<div class="notice notice-error"><p>' . esc_html( implode( ' ', $notice['messages'] ?: array( __( 'Der Vorgang ist fehlgeschlagen.', 'feuer-einsatz' ) ) ) ) . '</p></div>';
			return;
		}
		$texts = array(
			'saved'              => __( 'Gespeichert.', 'feuer-einsatz' ),
			'skipped'            => __( 'Schritt übersprungen. Er bleibt in der Liste und kann jederzeit nachgeholt werden.', 'feuer-einsatz' ),
			'mail_sent'          => __( 'Test-E-Mail versendet. Bitte den Posteingang (und den Spam-Ordner) prüfen.', 'feuer-einsatz' ),
			'sync_started'       => __( 'Der Abgleich mit Feuer-Mannschaft läuft im Hintergrund an.', 'feuer-einsatz' ),
			'categories_created' => __( 'Die gewählten Kategorien wurden angelegt.', 'feuer-einsatz' ),
			'backup_created'     => __( 'Die erste Sicherung wurde erstellt und vollständig geprüft.', 'feuer-einsatz' ),
			'finished'           => __( 'Einrichtung abgeschlossen. Diese Seite bleibt unter „Einrichtung“ erreichbar.', 'feuer-einsatz' ),
		);
		$key = isset( $_GET['setup_message'] ) ? sanitize_key( wp_unslash( (string) $_GET['setup_message'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( isset( $texts[ $key ] ) ) {
			echo '<div class="notice notice-success"><p>' . esc_html( $texts[ $key ] ) . '</p></div>';
		}
	}

	private static function render_checks( array $checks ): void {
		echo '<table class="widefat striped feuer-einsatz-status-table"><tbody>';
		foreach ( $checks as $check ) {
			echo '<tr><th scope="row">' . esc_html( $check['label'] ) . '</th><td>' . System_Checks::badge( $check['state'] ) . '</td><td>' . esc_html( $check['text'] ); // phpcs:ignore WordPress.Security.EscapeOutput -- badge is escaped.
			if ( '' !== $check['url'] && '' !== $check['action'] && ! str_contains( $check['url'], 'page=' . self::PAGE ) ) {
				echo ' <a href="' . esc_url( $check['url'] ) . '">' . esc_html( $check['action'] ) . '</a>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}

	private static function open_form( string $step ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="feuer_einsatz_setup"><input type="hidden" name="step" value="' . esc_attr( $step ) . '">';
		wp_nonce_field( 'feuer_einsatz_setup' );
	}

	/** Save / skip buttons that end every step form. */
	private static function close_form( bool $save = true ): void {
		echo '<p class="submit">';
		if ( $save ) {
			echo '<button type="submit" name="do" value="save_next" class="button button-primary">' . esc_html__( 'Speichern und weiter', 'feuer-einsatz' ) . '</button> ';
			echo '<button type="submit" name="do" value="save" class="button">' . esc_html__( 'Speichern', 'feuer-einsatz' ) . '</button> ';
		} else {
			echo '<button type="submit" name="do" value="save_next" class="button button-primary">' . esc_html__( 'Weiter', 'feuer-einsatz' ) . '</button> ';
		}
		echo '<button type="submit" name="do" value="skip" class="button-link">' . esc_html__( 'Überspringen', 'feuer-einsatz' ) . '</button></p></form>';
	}

	private static function action_button( string $step, string $do, string $label, string $class = 'button' ): void {
		self::open_form( $step );
		echo '<p><button type="submit" name="do" value="' . esc_attr( $do ) . '" class="' . esc_attr( $class ) . '">' . esc_html( $label ) . '</button></p></form>';
	}

	private static function step_system( array $summary ): void {
		self::action_button( 'system', 'mail', __( 'Test-E-Mail senden', 'feuer-einsatz' ) );
		echo '<p class="description">' . esc_html( sprintf( /* translators: %s: address */ __( 'Empfänger: %s (änderbar im Schritt „Sicherung“).', 'feuer-einsatz' ), Backup_Settings::get( 'notify_email' ) ?: (string) get_option( 'admin_email' ) ) ) . '</p>';
		self::open_form( 'system' );
		self::close_form( false );
	}

	private static function step_feuerwehr( array $summary ): void {
		$general = Settings::all( Settings::GENERAL );
		$station = get_option( 'feuer_einsatz_public_station', array() );
		$station = is_array( $station ) ? $station : array();
		self::open_form( 'feuerwehr' );
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row"><label for="fe-setup-city">' . esc_html__( 'Standardort', 'feuer-einsatz' ) . '</label></th><td><input class="regular-text" id="fe-setup-city" name="general[default_city]" value="' . esc_attr( $general['default_city'] ) . '" maxlength="100"><p class="description">' . esc_html__( 'Wird bei neuen Einsätzen als Ort vorausgefüllt.', 'feuer-einsatz' ) . '</p></td></tr>';
		echo '<tr><th scope="row"><label for="fe-setup-prefix">' . esc_html__( 'Kürzel vor der Einsatznummer', 'feuer-einsatz' ) . '</label></th><td><input class="small-text" id="fe-setup-prefix" name="general[number_prefix]" value="' . esc_attr( $general['number_prefix'] ) . '" maxlength="12" pattern="[A-Za-z0-9-]*"><p class="description">' . esc_html__( 'Optional, z. B. „FFL“.', 'feuer-einsatz' ) . '</p></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Feuerwehrhaus', 'feuer-einsatz' ) . '</th><td><input type="hidden" name="station[show]" value="0"><label><input type="checkbox" name="station[show]" value="1"' . checked( ! empty( $station['show'] ), true, false ) . '> ' . esc_html__( 'Auf öffentlichen Karten anzeigen', 'feuer-einsatz' ) . '</label>';
		echo '<p><label for="fe-setup-station">' . esc_html__( 'Name', 'feuer-einsatz' ) . '</label><br><input class="regular-text" id="fe-setup-station" name="station[label]" value="' . esc_attr( (string) ( $station['label'] ?? '' ) ) . '" maxlength="150"></p>';
		echo '<p><label for="fe-setup-lat">' . esc_html__( 'Breitengrad', 'feuer-einsatz' ) . '</label> <input class="regular-text" style="width:10em" id="fe-setup-lat" name="station[lat]" inputmode="decimal" value="' . esc_attr( ! empty( $station['lat'] ) ? (string) $station['lat'] : '' ) . '"> <label for="fe-setup-lng">' . esc_html__( 'Längengrad', 'feuer-einsatz' ) . '</label> <input class="regular-text" style="width:10em" id="fe-setup-lng" name="station[lng]" inputmode="decimal" value="' . esc_attr( ! empty( $station['lng'] ) ? (string) $station['lng'] : '' ) . '"></p>';
		echo '<p class="description">' . esc_html__( 'Koordinaten z. B. aus OpenStreetMap: Rechtsklick auf das Feuerwehrhaus → „Adresse anzeigen“. Beispiel: 53.5866, 9.8835.', 'feuer-einsatz' ) . '</p></td></tr>';
		echo '</tbody></table>';
		self::close_form();
	}

	private static function step_karten( array $summary ): void {
		echo '<p>' . esc_html__( 'OpenStreetMap funktioniert ohne Schlüssel. Für Google Maps wird ein Browser-Schlüssel in wp-config.php eingetragen.', 'feuer-einsatz' ) . ' <a href="' . esc_url( System_Checks::settings_url( 'maps' ) ) . '">' . esc_html__( 'Karten einstellen', 'feuer-einsatz' ) . '</a></p>';
		self::open_form( 'karten' );
		self::close_form( false );
	}

	private static function step_teilnehmer( array $summary ): void {
		if ( class_exists( \FeuerEinsatz\People\Mannschaft_Reader::class ) && \FeuerEinsatz\People\Mannschaft_Reader::is_available() ) {
			self::action_button( 'teilnehmer', 'sync', __( 'Jetzt mit Feuer-Mannschaft abgleichen', 'feuer-einsatz' ) );
		} else {
			echo '<p>' . esc_html__( 'Ohne das Plugin Feuer-Mannschaft werden Teilnehmer hier im Plugin gepflegt.', 'feuer-einsatz' ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=feuer-einsatz-local-people' ) ) . '">' . esc_html__( 'Teilnehmer öffnen', 'feuer-einsatz' ) . '</a></p>';
		}
		self::open_form( 'teilnehmer' );
		self::close_form( false );
	}

	private static function step_kategorien( array $summary ): void {
		self::open_form( 'kategorien' );
		$missing = array_values( array_filter( self::DEFAULT_CATEGORIES, static fn( $n ) => ! term_exists( $n, Category_Taxonomy::NAME ) ) );
		if ( $missing ) {
			echo '<fieldset><legend><strong>' . esc_html__( 'Vorschläge anlegen', 'feuer-einsatz' ) . '</strong></legend><p>';
			$none = 0 === (int) wp_count_terms( array( 'taxonomy' => Category_Taxonomy::NAME, 'hide_empty' => false ) );
			foreach ( $missing as $name ) {
				echo '<label style="margin-right:16px"><input type="checkbox" name="categories[]" value="' . esc_attr( $name ) . '"' . checked( $none, true, false ) . '> ' . esc_html( $name ) . '</label> ';
			}
			echo '</p><p class="description">' . esc_html__( 'Namen lassen sich später unter „Kategorien“ ändern; nicht passende einfach abwählen.', 'feuer-einsatz' ) . '</p></fieldset>';
		}
		echo '<p><a href="' . esc_url( admin_url( 'edit-tags.php?taxonomy=' . Category_Taxonomy::NAME . '&post_type=' . \FeuerEinsatz\Reports\Report_Type::NAME ) ) . '">' . esc_html__( 'Kategorien verwalten', 'feuer-einsatz' ) . '</a> · <a href="' . esc_url( admin_url( 'admin.php?page=feuer-einsatz-organizations' ) ) . '">' . esc_html__( 'Kräfte vor Ort verwalten', 'feuer-einsatz' ) . '</a></p>';
		self::close_form( (bool) $missing );
	}

	private static function step_oeffentlich( array $summary ): void {
		echo '<p>' . esc_html__( 'Was Besucher auf der Einsatzseite sehen (Karte, Fotos, Kategorien, Kräfte vor Ort), steht unter „Öffentliche Seite“. Adressen und Shortcodes bestehender Seiten werden von der Einrichtung nicht verändert.', 'feuer-einsatz' ) . ' <a href="' . esc_url( System_Checks::settings_url( 'public' ) ) . '">' . esc_html__( 'Öffentliche Seite einstellen', 'feuer-einsatz' ) . '</a></p>';
		self::open_form( 'oeffentlich' );
		self::close_form( false );
	}

	private static function step_sicherung( array $summary ): void {
		$items = Backup_Store::all();
		if ( ! is_wp_error( $items ) && ! $items ) {
			self::action_button( 'sicherung', 'backup', __( 'Erste Sicherung jetzt erstellen', 'feuer-einsatz' ), 'button button-primary' );
		}
		self::open_form( 'sicherung' );
		echo '<table class="form-table" role="presentation"><tbody>';
		\FeuerEinsatz\Backup\Backup_Settings_Form::rows();
		echo '</tbody></table>';
		self::close_form();
	}

	private static function step_optional( array $summary ): void {
		echo '<p>' . esc_html__( 'Diese Funktionen sind freiwillig: KI-Assistent für Einsatztexte, Google Drive, OneDrive, FTP und Kalender.', 'feuer-einsatz' ) . ' <a href="' . esc_url( System_Checks::settings_url( 'ai' ) ) . '">' . esc_html__( 'KI-Assistent', 'feuer-einsatz' ) . '</a> · <a href="' . esc_url( System_Checks::settings_url( 'integration' ) ) . '">' . esc_html__( 'Integrationen', 'feuer-einsatz' ) . '</a></p>';
		self::open_form( 'optional' );
		echo '<h3>' . esc_html__( 'Hinweise und Wochenübersicht', 'feuer-einsatz' ) . '</h3><table class="form-table" role="presentation"><tbody>';
		\FeuerEinsatz\Core\Advisor::settings_rows();
		echo '</tbody></table>';
		self::close_form();
	}

	private static function step_abschluss( array $summary ): void {
		$steps = self::steps();
		echo '<table class="widefat striped feuer-einsatz-status-table"><tbody>';
		foreach ( $summary['states'] as $key => $state ) {
			echo '<tr><th scope="row"><a href="' . esc_url( self::url( $key ) ) . '">' . esc_html( $steps[ $key ] ) . '</a></th><td>' . System_Checks::badge( $state ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput -- badge is escaped.
		}
		echo '</tbody></table>';
		$state = self::state();
		if ( ! empty( $state['completed_at'] ) ) {
			echo '<p>' . esc_html( sprintf( /* translators: %s: date */ __( 'Abgeschlossen am %s.', 'feuer-einsatz' ), wp_date( 'd.m.Y H:i', (int) $state['completed_at'] ) ) ) . '</p>';
		}
		echo '<p>' . ( $summary['open'] > 0
			? esc_html( sprintf( /* translators: %d: count */ _n( 'Noch %d Schritt ist offen. Sie können trotzdem abschließen; die Übersicht erinnert unter „Hinweise“ daran.', 'Noch %d Schritte sind offen. Sie können trotzdem abschließen; die Übersicht erinnert unter „Hinweise“ daran.', $summary['open'], 'feuer-einsatz' ), $summary['open'] ) )
			: esc_html__( 'Alles ist eingerichtet.', 'feuer-einsatz' ) ) . '</p>';
		self::open_form( 'abschluss' );
		echo '<p class="submit"><button type="submit" name="do" value="finish" class="button button-primary">' . esc_html__( 'Einrichtung abschließen', 'feuer-einsatz' ) . '</button> <a class="button" href="' . esc_url( admin_url( 'admin.php?page=feuer-einsatz-overview' ) ) . '">' . esc_html__( 'Zur Übersicht', 'feuer-einsatz' ) . '</a></p></form>';
	}
}
