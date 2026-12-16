<?php
/**
 * Admin page "Datenlöschung": erase a participant on request, issue the written
 * confirmation as PDF and keep the letter settings.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Privacy;

use FeuerEinsatz\Reports\Report_Type;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Privacy_Admin {
	public const PAGE            = 'feuer-einsatz-privacy';
	public const ERASE_ACTION    = 'feuer_einsatz_erase_person';
	public const PDF_ACTION      = 'feuer_einsatz_erasure_pdf';
	public const SETTINGS_ACTION = 'feuer_einsatz_privacy_settings';

	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'add_menu' ), 20 );
		add_action( 'admin_post_' . self::ERASE_ACTION, array( self::class, 'handle_erase' ) );
		add_action( 'admin_post_' . self::PDF_ACTION, array( self::class, 'handle_pdf' ) );
		add_action( 'admin_post_' . self::SETTINGS_ACTION, array( self::class, 'handle_settings' ) );
	}

	public static function add_menu(): void {
		// Reached through Einstellungen › Verwaltung; hidden from the side menu by Admin_Ui.
		add_submenu_page( \FeuerEinsatz\Admin\Overview_Page::PAGE, __( 'Datenlöschung auf Anfrage', 'feuer-einsatz' ), __( 'Datenlöschung', 'feuer-einsatz' ), 'manage_options', self::PAGE, array( self::class, 'render' ) );
	}

	private static function url( array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => self::PAGE ), $args ), admin_url( 'admin.php' ) );
	}

	private static function guard(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sie dürfen Löschanfragen nicht bearbeiten.', 'feuer-einsatz' ) );
		}
	}

	public static function render(): void {
		self::guard();
		$settings = Privacy_Settings::all();
		echo '<div class="wrap feuer-einsatz-privacy">';
		\FeuerEinsatz\Admin\Admin_Ui::page_header( __( 'Datenlöschung auf Anfrage', 'feuer-einsatz' ) );
		echo '<p>' . esc_html__( 'Bittet ein Teilnehmer um Löschung seiner Daten, entfernen Sie hier Name und Profilangaben. Seine Einsätze zählen in der Statistik weiter, aber ohne Namen. Danach erstellen Sie die schriftliche Bestätigung als PDF.', 'feuer-einsatz' ) . '</p>';
		self::render_messages();

		$missing = Privacy_Settings::missing( $settings );
		if ( $missing ) {
			echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'Für die PDF-Bestätigung fehlen noch Angaben:', 'feuer-einsatz' ) . '</strong> ' . esc_html( implode( ', ', $missing ) ) . '. <a href="#feuer-einsatz-privacy-settings">' . esc_html__( 'Jetzt ausfüllen', 'feuer-einsatz' ) . '</a></p><p>' . esc_html__( 'Die Löschung selbst ist trotzdem möglich. Die Bestätigung können Sie später aus dem Protokoll erstellen.', 'feuer-einsatz' ) . '</p></div>';
		}
		if ( empty( $settings['texts_reviewed'] ) ) {
			echo '<div class="notice notice-info"><p>' . esc_html__( 'Die Textvorlagen der Bestätigung sind noch nicht als geprüft markiert. Bis dahin trägt jedes PDF den Hinweis „ENTWURF“.', 'feuer-einsatz' ) . '</p></div>';
		}

		$letter = isset( $_GET['letter'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['letter'] ) ) : '';
		if ( '' !== $letter ) {
			self::render_letter_form( $letter, $missing );
		} else {
			$person = isset( $_GET['person'] ) ? absint( wp_unslash( $_GET['person'] ) ) : 0;
			$person > 0 ? self::render_plan( $person, $settings ) : self::render_search();
		}
		self::render_log();
		self::render_settings( $settings );
		echo '</div>';
	}

	private static function render_messages(): void {
		$error = isset( $_GET['privacy_error'] ) ? sanitize_key( wp_unslash( $_GET['privacy_error'] ) ) : '';
		if ( '' !== $error ) {
			$stored = get_transient( 'feuer_einsatz_privacy_error_' . get_current_user_id() );
			delete_transient( 'feuer_einsatz_privacy_error_' . get_current_user_id() );
			echo '<div class="notice notice-error"><p>' . esc_html( is_string( $stored ) && '' !== $stored ? $stored : __( 'Die Aktion konnte nicht ausgeführt werden.', 'feuer-einsatz' ) ) . '</p></div>';
		}
		if ( isset( $_GET['saved'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Die Einstellungen der Bestätigung wurden gespeichert.', 'feuer-einsatz' ) . '</p></div>';
		}
		if ( isset( $_GET['erased'] ) ) {
			echo '<div class="notice notice-success"><p><strong>' . esc_html__( 'Die Daten wurden gelöscht.', 'feuer-einsatz' ) . '</strong> ' . esc_html__( 'Erstellen Sie jetzt die Bestätigung. Name und Anschrift des Empfängers geben Sie nur für das PDF ein, sie werden nicht gespeichert.', 'feuer-einsatz' ) . '</p></div>';
		}
	}

	private static function render_search(): void {
		$term = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['s'] ) ) : '';
		echo '<h2>' . esc_html__( '1. Teilnehmer auswählen', 'feuer-einsatz' ) . '</h2>';
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '"><input type="hidden" name="page" value="' . esc_attr( self::PAGE ) . '"><p><label for="feuer-einsatz-privacy-search">' . esc_html__( 'Name', 'feuer-einsatz' ) . '</label> <input type="search" id="feuer-einsatz-privacy-search" name="s" value="' . esc_attr( $term ) . '"> <button class="button" type="submit">' . esc_html__( 'Teilnehmer suchen', 'feuer-einsatz' ) . '</button></p></form>';
		$rows = ( new Erasure_Service() )->search( $term );
		if ( is_wp_error( $rows ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( $rows->get_error_message() ) . '</p></div>';
			return;
		}
		if ( ! $rows ) {
			echo '<p>' . esc_html( '' === $term ? __( 'Es sind keine Teilnehmer gespeichert.', 'feuer-einsatz' ) : __( 'Kein Teilnehmer passt zu diesem Namen. Prüfen Sie die Schreibweise.', 'feuer-einsatz' ) ) . '</p>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Name', 'feuer-einsatz' ) . '</th><th>' . esc_html__( 'Dienststellung', 'feuer-einsatz' ) . '</th><th>' . esc_html__( 'Herkunft', 'feuer-einsatz' ) . '</th><th>' . esc_html__( 'Aktion', 'feuer-einsatz' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$name = trim( $row['first_name'] . ' ' . $row['last_name'] );
			echo '<tr><td>' . esc_html( '' !== $name ? $name : sprintf( __( 'Teilnehmer #%d', 'feuer-einsatz' ), (int) $row['id'] ) ) . '</td><td>' . esc_html( $row['job_title'] ) . '</td><td>' . esc_html( 'mannschaft' === $row['source_plugin'] ? __( 'Feuer-Mannschaft', 'feuer-einsatz' ) : __( 'Lokal', 'feuer-einsatz' ) ) . '</td><td><a class="button" href="' . esc_url( self::url( array( 'person' => (int) $row['id'] ) ) ) . '">' . esc_html__( 'Löschung vorbereiten', 'feuer-einsatz' ) . '</a></td></tr>';
		}
		echo '</tbody></table>';
	}

	private static function render_plan( int $person_id, array $settings ): void {
		echo '<p><a href="' . esc_url( self::url() ) . '">' . esc_html__( '← Anderen Teilnehmer wählen', 'feuer-einsatz' ) . '</a></p>';
		$plan = ( new Erasure_Service() )->plan( $person_id );
		if ( is_wp_error( $plan ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( $plan->get_error_message() ) . '</p></div>';
			return;
		}
		$person = $plan['person'];
		$name   = trim( $person['first_name'] . ' ' . $person['last_name'] );
		echo '<h2>' . esc_html( sprintf( __( '2. Löschung prüfen: %s', 'feuer-einsatz' ), $name ) ) . '</h2>';

		echo '<h3>' . esc_html__( 'Wird gelöscht', 'feuer-einsatz' ) . '</h3><ul class="ul-disc">';
		foreach ( Erasure_Plan::erased_items( $person, (int) $plan['named'], (int) $plan['mention_count'] ) as $item ) {
			echo '<li>' . esc_html( $item ) . '</li>';
		}
		echo '</ul>';
		if ( 'mannschaft' === $person['source_plugin'] ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Dieser Teilnehmer kommt aus dem Plugin Feuer-Mannschaft. Das Profil dort verwaltet dieses Plugin nicht: Löschen Sie es zusätzlich in Feuer-Mannschaft. Nach der Löschung hier übernimmt der Abgleich dieses Profil nicht wieder.', 'feuer-einsatz' ) . '</p></div>';
		}
		if ( $plan['variants'] ) {
			echo '<p class="description">' . esc_html( sprintf( __( 'Gesucht wurde in Einsatzberichten, ihren älteren Fassungen und Fototexten nach: %s. Nur der Vorname oder nur der Nachname wird nicht gefunden. Prüfen Sie Texte und Fotos zusätzlich selbst.', 'feuer-einsatz' ), '„' . implode( '“, „', $plan['variants'] ) . '“' ) ) . '</p>';
		}

		echo '<h3>' . esc_html__( 'Betroffene Einsätze', 'feuer-einsatz' ) . '</h3>';
		if ( ! $plan['reports'] ) {
			echo '<p>' . esc_html__( 'Der Teilnehmer ist keinem Einsatz zugeordnet und wird in keinem Bericht genannt.', 'feuer-einsatz' ) . '</p>';
		} else {
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Datum', 'feuer-einsatz' ) . '</th><th>' . esc_html__( 'Einsatz', 'feuer-einsatz' ) . '</th><th>' . esc_html__( 'Zugeordnet', 'feuer-einsatz' ) . '</th><th>' . esc_html__( 'Name im Text', 'feuer-einsatz' ) . '</th></tr></thead><tbody>';
			foreach ( $plan['reports'] as $report ) {
				$title = '' !== $report['url'] ? '<a href="' . esc_url( $report['url'] ) . '" target="_blank" rel="noopener">' . esc_html( $report['title'] ) . '</a>' : esc_html( $report['title'] ) . ' <span class="description">(' . esc_html__( 'nicht veröffentlicht', 'feuer-einsatz' ) . ')</span>';
				echo '<tr><td>' . esc_html( Erasure_Letter::date( $report['date'] ) ) . '</td><td>' . $title . '</td><td>' . esc_html( ! empty( $report['assigned'] ) ? __( 'ja', 'feuer-einsatz' ) : '–' ) . '</td><td>' . esc_html( ! empty( $report['mentioned'] ) ? __( 'ja', 'feuer-einsatz' ) : '–' ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $title escaped above.
			}
			echo '</tbody></table>';
		}

		$stats = $plan['statistics'];
		echo '<h3>' . esc_html__( 'Bleibt ohne Namen in der Statistik', 'feuer-einsatz' ) . '</h3>';
		if ( $stats['reports'] > 0 ) {
			$counted = 1 === $stats['reports']
				? sprintf( __( '1 veröffentlichter Einsatz am %1$s. Er erscheint danach als „%2$s“.', 'feuer-einsatz' ), Erasure_Letter::date( $stats['first'] ), Erasure_Plan::label( $person_id ) )
				: sprintf( __( '%1$d veröffentlichte Einsätze von %2$s bis %3$s. Sie erscheinen danach als „%4$s“.', 'feuer-einsatz' ), $stats['reports'], Erasure_Letter::date( $stats['first'] ), Erasure_Letter::date( $stats['last'] ), Erasure_Plan::label( $person_id ) );
			echo '<p>' . esc_html( $counted ) . '</p>';
		} else {
			echo '<p>' . esc_html__( 'Keine veröffentlichten Einsätze, die Statistik ändert sich nicht.', 'feuer-einsatz' ) . '</p>';
		}

		echo '<h2>' . esc_html__( '3. Löschen', 'feuer-einsatz' ) . '</h2><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( self::ERASE_ACTION ) . '"><input type="hidden" name="person_id" value="' . esc_attr( (string) $person_id ) . '">';
		wp_nonce_field( self::ERASE_ACTION . '_' . $person_id );
		echo '<table class="form-table"><tbody>';
		echo '<tr><th><label for="feuer-einsatz-request-date">' . esc_html__( 'Anfrage vom', 'feuer-einsatz' ) . '</label></th><td><input type="date" id="feuer-einsatz-request-date" name="request_date" required max="' . esc_attr( current_time( 'Y-m-d' ) ) . '"></td></tr>';
		echo '<tr><th><label for="feuer-einsatz-reference">' . esc_html__( 'Aktenzeichen (optional)', 'feuer-einsatz' ) . '</label></th><td><input class="regular-text" id="feuer-einsatz-reference" name="reference" maxlength="100"><p class="description">' . esc_html__( 'Ihr internes Zeichen. Bitte keinen Namen eintragen, das Protokoll soll ohne Namen auskommen.', 'feuer-einsatz' ) . '</p></td></tr>';
		echo '<tr><th>' . esc_html__( 'Namen in Texten', 'feuer-einsatz' ) . '</th><td><label><input type="checkbox" name="replace_mentions" value="1"' . checked( ! empty( $settings['replace_mentions'] ), true, false ) . '> ' . esc_html( sprintf( __( 'Gefundene Namensnennungen durch „%s“ ersetzen', 'feuer-einsatz' ), Erasure_Plan::REPLACEMENT ) ) . '</label></td></tr>';
		echo '<tr><th><label for="feuer-einsatz-manual-note">' . esc_html__( 'Von Hand entfernt (optional)', 'feuer-einsatz' ) . '</label></th><td><textarea class="large-text" rows="3" id="feuer-einsatz-manual-note" name="manual_note" maxlength="2000"></textarea><p class="description">' . esc_html__( 'Zum Beispiel entfernte Fotos. Dieser Text erscheint in der Bestätigung.', 'feuer-einsatz' ) . '</p></td></tr>';
		echo '<tr><th>' . esc_html__( 'Bestätigung', 'feuer-einsatz' ) . '</th><td><label><input type="checkbox" name="confirm" value="1" required> ' . esc_html__( 'Die Daten werden endgültig gelöscht. Rückgängig machen ist nur über eine ältere Sicherung möglich.', 'feuer-einsatz' ) . '</label></td></tr>';
		echo '</tbody></table><p><button class="button button-primary" type="submit">' . esc_html( sprintf( __( 'Daten von %s endgültig löschen', 'feuer-einsatz' ), $name ) ) . '</button></p></form>';
	}

	private static function render_letter_form( string $id, array $missing ): void {
		$record = Erasure_Log::find( $id );
		echo '<p><a href="' . esc_url( self::url() ) . '">' . esc_html__( '← Zur Übersicht', 'feuer-einsatz' ) . '</a></p>';
		if ( ! $record ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'Dieser Vorgang steht nicht im Protokoll.', 'feuer-einsatz' ) . '</p></div>';
			return;
		}
		echo '<h2>' . esc_html__( 'Bestätigung als PDF erstellen', 'feuer-einsatz' ) . '</h2>';
		echo '<p>' . esc_html( sprintf( __( 'Vorgang %1$s, gelöscht am %2$s.', 'feuer-einsatz' ), $record['id'], Erasure_Letter::date( (string) $record['erased_at'] ) ) ) . '</p>';
		if ( $missing ) {
			echo '<p>' . esc_html__( 'Füllen Sie zuerst die fehlenden Angaben in den Einstellungen unten aus.', 'feuer-einsatz' ) . '</p>';
			return;
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( self::PDF_ACTION ) . '"><input type="hidden" name="record" value="' . esc_attr( $record['id'] ) . '">';
		wp_nonce_field( self::PDF_ACTION . '_' . $record['id'] );
		echo '<table class="form-table"><tbody>';
		echo '<tr><th><label for="feuer-einsatz-recipient">' . esc_html__( 'Empfänger', 'feuer-einsatz' ) . '</label></th><td><input class="regular-text" id="feuer-einsatz-recipient" name="recipient_name" maxlength="150" autocomplete="off"></td></tr>';
		echo '<tr><th><label for="feuer-einsatz-address">' . esc_html__( 'Anschrift', 'feuer-einsatz' ) . '</label></th><td><textarea class="regular-text" rows="3" id="feuer-einsatz-address" name="recipient_address" maxlength="400" autocomplete="off"></textarea><p class="description">' . esc_html__( 'Wird nur in das PDF geschrieben und nicht gespeichert. Leer lassen, wenn Sie das PDF per E-Mail senden.', 'feuer-einsatz' ) . '</p></td></tr>';
		echo '<tr><th><label for="feuer-einsatz-letter-date">' . esc_html__( 'Datum des Schreibens', 'feuer-einsatz' ) . '</label></th><td><input type="date" id="feuer-einsatz-letter-date" name="letter_date" value="' . esc_attr( current_time( 'Y-m-d' ) ) . '"></td></tr>';
		echo '</tbody></table><p><button class="button button-primary" type="submit">' . esc_html__( 'PDF herunterladen', 'feuer-einsatz' ) . '</button></p></form>';
	}

	public static function render_log(): void {
		$log = Erasure_Log::all();
		echo '<h2>' . esc_html__( 'Protokoll der Löschungen', 'feuer-einsatz' ) . '</h2>';
		if ( ! $log ) {
			echo '<p>' . esc_html__( 'Bisher wurden keine Daten auf Anfrage gelöscht.', 'feuer-einsatz' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Gelöscht am', 'feuer-einsatz' ) . '</th><th>' . esc_html__( 'Anfrage vom', 'feuer-einsatz' ) . '</th><th>' . esc_html__( 'Aktenzeichen', 'feuer-einsatz' ) . '</th><th>' . esc_html__( 'Teilnehmer', 'feuer-einsatz' ) . '</th><th>' . esc_html__( 'Einsätze in der Statistik', 'feuer-einsatz' ) . '</th><th>' . esc_html__( 'Aktion', 'feuer-einsatz' ) . '</th></tr></thead><tbody>';
		foreach ( array_slice( $log, 0, 100 ) as $record ) {
			echo '<tr><td>' . esc_html( Erasure_Letter::date( (string) $record['erased_at'] ) ) . '</td><td>' . esc_html( Erasure_Letter::date( (string) $record['request_date'] ) ) . '</td><td>' . esc_html( (string) ( $record['reference'] ?? '' ) ) . '</td><td>' . esc_html( Erasure_Plan::label( (int) $record['person_id'] ) ) . '</td><td>' . esc_html( (string) (int) ( $record['statistics']['reports'] ?? 0 ) ) . '</td><td><a class="button" href="' . esc_url( self::url( array( 'letter' => $record['id'] ) ) ) . '">' . esc_html__( 'Bestätigung (PDF)', 'feuer-einsatz' ) . '</a></td></tr>';
		}
		echo '</tbody></table>';
	}

	private static function render_settings( array $settings ): void {
		$archive = function_exists( 'get_post_type_archive_link' ) ? (string) get_post_type_archive_link( Report_Type::NAME ) : '';
		echo '<h2 id="feuer-einsatz-privacy-settings">' . esc_html__( 'Einstellungen der Bestätigung', 'feuer-einsatz' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( self::SETTINGS_ACTION ) . '">';
		wp_nonce_field( self::SETTINGS_ACTION );
		echo '<table class="form-table"><tbody>';
		$fields = array(
			'site_name'    => array( __( 'Name der Website', 'feuer-einsatz' ), get_bloginfo( 'name' ), __( 'So, wie er im Schreiben stehen soll.', 'feuer-einsatz' ) ),
			'section_name' => array( __( 'Bereich auf der Website', 'feuer-einsatz' ), __( 'Einsatzberichte', 'feuer-einsatz' ), __( 'Der Bereich, in dem die Einsätze zu sehen sind.', 'feuer-einsatz' ) ),
			'section_url'  => array( __( 'Link zum Bereich', 'feuer-einsatz' ), $archive, __( 'Vollständige Adresse mit https://.', 'feuer-einsatz' ) ),
		);
		foreach ( $fields as $key => [ $label, $example, $help ] ) {
			echo '<tr><th><label for="feuer-einsatz-privacy-' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label></th><td><input class="regular-text" type="' . ( 'section_url' === $key ? 'url' : 'text' ) . '" id="feuer-einsatz-privacy-' . esc_attr( $key ) . '" name="' . esc_attr( $key ) . '" value="' . esc_attr( $settings[ $key ] ) . '"><p class="description">' . esc_html( $help ) . ( '' !== $example ? ' ' . esc_html( sprintf( __( 'Beispiel: %s', 'feuer-einsatz' ), $example ) ) : '' ) . '</p></td></tr>';
		}
		$blocks = array(
			'sender'    => array( __( 'Absender', 'feuer-einsatz' ), 4, __( 'Name und Anschrift der Feuerwehr oder des Vereins, eine Angabe pro Zeile.', 'feuer-einsatz' ) ),
			'intro'     => array( __( 'Einleitung', 'feuer-einsatz' ), 4, '' ),
			'retained'  => array( __( 'Was erhalten bleibt', 'feuer-einsatz' ), 3, '' ),
			'backups'   => array( __( 'Sicherungskopien', 'feuer-einsatz' ), 3, __( 'Leer lassen, um den Absatz wegzulassen.', 'feuer-einsatz' ) ),
			'closing'   => array( __( 'Schluss', 'feuer-einsatz' ), 2, '' ),
			'signature' => array( __( 'Unterschrift', 'feuer-einsatz' ), 2, __( 'Name und Funktion der unterzeichnenden Person.', 'feuer-einsatz' ) ),
		);
		foreach ( $blocks as $key => [ $label, $rows, $help ] ) {
			echo '<tr><th><label for="feuer-einsatz-privacy-' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label></th><td><textarea class="large-text" rows="' . esc_attr( (string) $rows ) . '" id="feuer-einsatz-privacy-' . esc_attr( $key ) . '" name="' . esc_attr( $key ) . '">' . esc_textarea( $settings[ $key ] ) . '</textarea>' . ( '' !== $help ? '<p class="description">' . esc_html( $help ) . '</p>' : '' ) . '</td></tr>';
		}
		echo '<tr><th></th><td><p class="description">' . esc_html( sprintf( __( 'Platzhalter in den Texten: %s', 'feuer-einsatz' ), implode( ' ', Privacy_Settings::PLACEHOLDERS ) ) ) . '</p></td></tr>';
		echo '<tr><th>' . esc_html__( 'Vorgaben', 'feuer-einsatz' ) . '</th><td><label><input type="checkbox" name="replace_mentions" value="1"' . checked( ! empty( $settings['replace_mentions'] ), true, false ) . '> ' . esc_html__( 'Namensnennungen in Texten standardmäßig ersetzen', 'feuer-einsatz' ) . '</label><br><label><input type="checkbox" name="texts_reviewed" value="1"' . checked( ! empty( $settings['texts_reviewed'] ), true, false ) . '> ' . esc_html__( 'Die Textvorlagen wurden geprüft (PDF ohne Hinweis „ENTWURF“)', 'feuer-einsatz' ) . '</label></td></tr>';
		echo '</tbody></table><p><button class="button button-primary" type="submit">' . esc_html__( 'Einstellungen speichern', 'feuer-einsatz' ) . '</button></p></form>';
	}

	private static function fail( string $message, array $args = array() ): void {
		set_transient( 'feuer_einsatz_privacy_error_' . get_current_user_id(), $message, 5 * MINUTE_IN_SECONDS );
		wp_safe_redirect( self::url( array_merge( $args, array( 'privacy_error' => 1 ) ) ) );
		exit;
	}

	public static function handle_settings(): void {
		self::guard();
		check_admin_referer( self::SETTINGS_ACTION );
		update_option( Privacy_Settings::OPTION, Privacy_Settings::sanitize( wp_unslash( $_POST ), true ), false );
		wp_safe_redirect( self::url( array( 'saved' => 1 ) ) . '#feuer-einsatz-privacy-settings' );
		exit;
	}

	public static function handle_erase(): void {
		self::guard();
		$person_id = isset( $_POST['person_id'] ) ? absint( wp_unslash( $_POST['person_id'] ) ) : 0;
		check_admin_referer( self::ERASE_ACTION . '_' . $person_id );
		if ( empty( $_POST['confirm'] ) ) {
			self::fail( __( 'Bestätigen Sie, dass die Daten endgültig gelöscht werden sollen.', 'feuer-einsatz' ), array( 'person' => $person_id ) );
		}
		$result = ( new Erasure_Service() )->erase(
			$person_id,
			array(
				'request_date'     => isset( $_POST['request_date'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['request_date'] ) ) : '',
				'reference'        => isset( $_POST['reference'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['reference'] ) ) : '',
				'manual_note'      => isset( $_POST['manual_note'] ) ? sanitize_textarea_field( wp_unslash( (string) $_POST['manual_note'] ) ) : '',
				'replace_mentions' => ! empty( $_POST['replace_mentions'] ),
			)
		);
		if ( is_wp_error( $result ) ) {
			self::fail( $result->get_error_message(), array( 'person' => $person_id ) );
		}
		wp_safe_redirect( self::url( array( 'letter' => $result['id'], 'erased' => 1 ) ) );
		exit;
	}

	public static function handle_pdf(): void {
		self::guard();
		$id = isset( $_POST['record'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['record'] ) ) : '';
		check_admin_referer( self::PDF_ACTION . '_' . $id );
		$record   = Erasure_Log::find( $id );
		$settings = Privacy_Settings::all();
		if ( ! $record ) {
			self::fail( __( 'Dieser Vorgang steht nicht im Protokoll.', 'feuer-einsatz' ) );
		}
		if ( Privacy_Settings::missing( $settings ) ) {
			self::fail( __( 'Füllen Sie zuerst Website, Bereich, Link und Absender in den Einstellungen aus.', 'feuer-einsatz' ), array( 'letter' => $id ) );
		}
		// The site details of the time of erasure win; empty ones are filled from the current settings.
		foreach ( array( 'name' => 'site_name', 'section' => 'section_name', 'url' => 'section_url' ) as $key => $setting ) {
			if ( '' === (string) ( $record['site'][ $key ] ?? '' ) ) {
				$record['site'][ $key ] = $settings[ $setting ];
			}
		}
		$letter_date = isset( $_POST['letter_date'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['letter_date'] ) ) : '';
		$pdf = Erasure_Letter::pdf(
			$record,
			$settings,
			array(
				'name'        => isset( $_POST['recipient_name'] ) ? mb_substr( sanitize_text_field( wp_unslash( (string) $_POST['recipient_name'] ) ), 0, 150 ) : '',
				'address'     => isset( $_POST['recipient_address'] ) ? mb_substr( sanitize_textarea_field( wp_unslash( (string) $_POST['recipient_address'] ) ), 0, 400 ) : '',
				'letter_date' => preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $letter_date ) ? $letter_date : '',
			),
			'Vorgangsnummer ' . $record['id']
		);
		nocache_headers();
		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: attachment; filename="Loeschbestaetigung-' . substr( preg_replace( '/[^a-f0-9]/', '', $id ), 0, 8 ) . '.pdf"' );
		header( 'Content-Length: ' . strlen( $pdf ) );
		header( 'X-Content-Type-Options: nosniff' );
		echo $pdf; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- binary PDF.
		exit;
	}
}
