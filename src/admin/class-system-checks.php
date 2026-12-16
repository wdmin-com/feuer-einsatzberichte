<?php
/**
 * One list of read-only health checks, shown on the overview (problems only),
 * on the settings start tab (setup state) and on the System tab (everything).
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Admin;

use FeuerEinsatz\Infrastructure\Schema;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class System_Checks {
	public const OK      = 'ok';
	public const WARNING = 'warning';
	public const ERROR   = 'error';
	public const OFF     = 'off';

	/** Constants read from wp-config.php; values are never shown. */
	public const AI_KEYS = array(
		'openai'   => 'FEUER_EINSATZ_OPENAI_API_KEY',
		'claude'   => 'FEUER_EINSATZ_CLAUDE_API_KEY',
		'deepseek' => 'FEUER_EINSATZ_DEEPSEEK_API_KEY',
		'ollama'   => 'FEUER_EINSATZ_OLLAMA_API_KEY',
	);
	public const DRIVE_KEYS = array( 'FEUER_EINSATZ_GOOGLE_CLIENT_ID', 'FEUER_EINSATZ_GOOGLE_CLIENT_SECRET', 'FEUER_EINSATZ_CREDENTIAL_KEY' );
	public const MAPS_KEY   = 'FEUER_EINSATZ_GOOGLE_MAPS_BROWSER_KEY';

	public static function constant_set( string $name ): bool {
		return defined( $name ) && is_string( constant( $name ) ) && '' !== trim( (string) constant( $name ) );
	}

	public static function settings_url( string $tab ): string {
		return add_query_arg( array( 'page' => 'feuer-einsatz-settings', 'tab' => $tab ), admin_url( 'admin.php' ) );
	}

	/**
	 * @return array<string, array{label: string, state: string, text: string, url: string, action: string}>
	 */
	public static function all(): array {
		return array(
			'database'   => self::database(),
			'storage'    => self::storage(),
			'jobs'       => self::jobs(),
			'backup'     => self::backup(),
			'cron'       => self::cron(),
			'mannschaft' => self::mannschaft(),
			'maps'       => self::maps(),
			'ai'         => self::ai(),
			'drive'      => self::drive(),
		);
	}

	/** Only what needs attention. */
	public static function problems(): array {
		return array_filter( self::all(), static fn( array $check ): bool => in_array( $check['state'], array( self::WARNING, self::ERROR ), true ) );
	}

	public static function state_label( string $state ): string {
		return match ( $state ) {
			self::OK      => __( 'In Ordnung', 'feuer-einsatz' ),
			self::WARNING => __( 'Prüfen', 'feuer-einsatz' ),
			self::ERROR   => __( 'Fehler', 'feuer-einsatz' ),
			default       => __( 'Nicht eingerichtet', 'feuer-einsatz' ),
		};
	}

	public static function badge( string $state ): string {
		$class = match ( $state ) {
			self::OK      => 'is-ok',
			self::WARNING => 'is-warning',
			self::ERROR   => 'is-error',
			default       => 'is-off',
		};
		return '<span class="feuer-einsatz-status ' . esc_attr( $class ) . '">' . esc_html( self::state_label( $state ) ) . '</span>';
	}

	private static function check( string $label, string $state, string $text, string $url = '', string $action = '' ): array {
		return array( 'label' => $label, 'state' => $state, 'text' => $text, 'url' => $url, 'action' => $action );
	}

	private static function database(): array {
		$label = __( 'Datenbank', 'feuer-einsatz' );
		$saved = (string) get_option( 'feuer_einsatz_schema_version', '' );
		if ( Schema::VERSION !== $saved ) {
			return self::check( $label, self::ERROR, sprintf( /* translators: 1: stored version, 2: expected version */ __( 'Schema %1$s statt %2$s. Die Aktualisierung läuft beim nächsten Aufruf durch einen Administrator; bleibt der Hinweis, das Serverprotokoll prüfen.', 'feuer-einsatz' ), '' !== $saved ? $saved : '—', Schema::VERSION ), self::settings_url( 'system' ), __( 'Details', 'feuer-einsatz' ) );
		}
		return self::check( $label, self::OK, sprintf( /* translators: %s: schema version */ __( 'Schema %s ist aktuell.', 'feuer-einsatz' ), Schema::VERSION ), self::settings_url( 'system' ), __( 'Details', 'feuer-einsatz' ) );
	}

	private static function storage(): array {
		$label = __( 'Geschützter Fotospeicher', 'feuer-einsatz' );
		$root  = \FeuerEinsatz\Media\Path_Policy::private_root();
		if ( is_wp_error( $root ) ) {
			return self::check( $label, self::ERROR, $root->get_error_message() . ' ' . __( 'Ohne ihn können keine Fotos hochgeladen werden. FEUER_EINSATZ_PRIVATE_DIR in wp-config.php setzen.', 'feuer-einsatz' ), self::settings_url( 'system' ), __( 'Details', 'feuer-einsatz' ) );
		}
		return self::check( $label, self::OK, __( 'Eingerichtet, außerhalb des öffentlichen Webverzeichnisses.', 'feuer-einsatz' ) );
	}

	private static function jobs(): array {
		$label    = __( 'Hintergrundaufgaben', 'feuer-einsatz' );
		$url      = admin_url( 'admin.php?page=feuer-einsatz-jobs' );
		$failures = ( new \FeuerEinsatz\Jobs\Job_Repository() )->failures();
		if ( is_wp_error( $failures ) ) {
			return self::check( $label, self::ERROR, $failures->get_error_message(), $url, __( 'Aufgaben öffnen', 'feuer-einsatz' ) );
		}
		if ( $failures['count'] > 0 ) {
			return self::check( $label, self::ERROR, sprintf( /* translators: %s: count */ _n( '%s Aufgabe ist fehlgeschlagen.', '%s Aufgaben sind fehlgeschlagen.', $failures['count'], 'feuer-einsatz' ), number_format_i18n( $failures['count'] ) ), $url, __( 'Aufgaben öffnen', 'feuer-einsatz' ) );
		}
		return self::check( $label, self::OK, __( 'Keine fehlgeschlagenen Aufgaben.', 'feuer-einsatz' ), $url, __( 'Aufgaben öffnen', 'feuer-einsatz' ) );
	}

	private static function backup(): array {
		$label = __( 'Sicherung', 'feuer-einsatz' );
		$url   = admin_url( 'admin.php?page=feuer-einsatz-backup' );
		if ( ! class_exists( \FeuerEinsatz\Backup\Backup_Store::class ) ) {
			return self::check( $label, self::OFF, __( 'Nicht verfügbar.', 'feuer-einsatz' ) );
		}
		$settings = \FeuerEinsatz\Backup\Backup_Settings::all();
		$items    = \FeuerEinsatz\Backup\Backup_Store::all();
		if ( is_wp_error( $items ) ) {
			return self::check( $label, self::ERROR, $items->get_error_message(), $url, __( 'Sicherung öffnen', 'feuer-einsatz' ) );
		}
		$last = $items[0] ?? null;
		if ( null === $last ) {
			return self::check( $label, self::WARNING, __( 'Es gibt noch keine Sicherung.', 'feuer-einsatz' ), $url, __( 'Jetzt sichern', 'feuer-einsatz' ) );
		}
		$when = get_date_from_gmt( (string) $last['created_at'], 'd.m.Y H:i' );
		$age  = time() - (int) strtotime( (string) $last['created_at'] . ' UTC' );
		$max  = \FeuerEinsatz\Backup\Backup_Schedule::max_age( $settings );
		// "Nur bei Änderungen": a run that found nothing new also counts as an up-to-date backup.
		$run  = \FeuerEinsatz\Backup\Backup_Scheduler::last_run();
		if ( $run && in_array( $run['result'] ?? '', array( 'created', 'unchanged' ), true ) ) {
			$age = min( $age, time() - (int) $run['at'] );
		}
		if ( empty( $last['verified'] ) ) {
			return self::check( $label, self::WARNING, sprintf( /* translators: %s: date */ __( 'Letzte Sicherung vom %s ist nicht geprüft.', 'feuer-einsatz' ), $when ), $url, __( 'Sicherung öffnen', 'feuer-einsatz' ) );
		}
		if ( 'off' === $settings['schedule'] ) {
			return self::check( $label, self::WARNING, sprintf( /* translators: %s: date */ __( 'Automatische Sicherung ist ausgeschaltet. Letzte Sicherung: %s.', 'feuer-einsatz' ), $when ), self::settings_url( 'archives' ), __( 'Zeitplan einstellen', 'feuer-einsatz' ) );
		}
		if ( $age > $max ) {
			return self::check( $label, self::WARNING, sprintf( /* translators: %s: date */ __( 'Letzte Sicherung vom %s ist älter als geplant. Läuft WP-Cron?', 'feuer-einsatz' ), $when ), $url, __( 'Sicherung öffnen', 'feuer-einsatz' ) );
		}
		return self::check( $label, self::OK, sprintf( /* translators: %s: date */ __( 'Letzte geprüfte Sicherung: %s.', 'feuer-einsatz' ), $when ), $url, __( 'Sicherung öffnen', 'feuer-einsatz' ) );
	}

	private static function cron(): array {
		$label  = __( 'Zeitgesteuerte Abläufe (WP-Cron)', 'feuer-einsatz' );
		$off    = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
		$status = \FeuerEinsatz\Core\Cron_Heartbeat::status();
		$how    = $off
			? __( 'WP-Cron ist in wp-config.php abgeschaltet; ein Server-Cron muss wp-cron.php regelmäßig aufrufen (z. B. alle 5 Minuten).', 'feuer-einsatz' )
			: __( 'WP-Cron startet nur bei Website-Aufrufen. Bei wenig Besuchern oder Seiten-Cache einen Server-Cron einrichten, der wp-cron.php alle 5 Minuten aufruft.', 'feuer-einsatz' );
		switch ( $status['state'] ) {
			case 'ok':
				return self::check( $label, self::OK, sprintf( /* translators: %s: time */ __( 'Läuft. Letzte Ausführung: %s.', 'feuer-einsatz' ), wp_date( 'd.m.Y H:i', \FeuerEinsatz\Core\Cron_Heartbeat::last() ) ) );
			case 'waiting':
				return self::check( $label, self::OFF, __( 'Noch keine Ausführung beobachtet. Die Prüfung ist nach etwa einer Stunde aussagekräftig.', 'feuer-einsatz' ) );
			case 'stale':
				return self::check( $label, self::ERROR, sprintf( /* translators: 1: time, 2: advice */ __( 'Seit %1$s nicht mehr ausgeführt. Automatische Sicherungen, Abgleich und Hintergrundaufgaben stehen still. %2$s', 'feuer-einsatz' ), wp_date( 'd.m.Y H:i', \FeuerEinsatz\Core\Cron_Heartbeat::last() ), $how ) );
			default:
				return self::check( $label, self::ERROR, __( 'Zeitgesteuerte Abläufe wurden noch nie ausgeführt. Automatische Sicherungen und Hintergrundaufgaben laufen nicht.', 'feuer-einsatz' ) . ' ' . $how );
		}
	}

	private static function mannschaft(): array {
		global $wpdb;
		$label  = __( 'Feuer-Mannschaft', 'feuer-einsatz' );
		$url    = self::settings_url( 'integration' );
		$error  = get_option( 'feuer_einsatz_mannschaft_sync_error' );
		$people = Schema::table_names()['people'];
		$linked = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$people} WHERE source_plugin = %s", 'feuer_mannschaft' ) );
		if ( ! \FeuerEinsatz\People\Mannschaft_Reader::is_available() ) {
			return $linked > 0
				? self::check( $label, self::WARNING, sprintf( /* translators: %s: count */ __( 'Plugin ist nicht aktiv. %s verknüpfte Profile werden nicht mehr abgeglichen; lokale Teilnehmer bleiben nutzbar.', 'feuer-einsatz' ), number_format_i18n( $linked ) ), $url, __( 'Details', 'feuer-einsatz' ) )
				: self::check( $label, self::OFF, __( 'Nicht installiert (optional). Teilnehmer werden lokal gepflegt.', 'feuer-einsatz' ), $url, __( 'Details', 'feuer-einsatz' ) );
		}
		if ( is_array( $error ) || ( is_string( $error ) && '' !== $error ) ) {
			return self::check( $label, self::WARNING, __( 'Der letzte Profilabgleich hat einen Fehler gemeldet.', 'feuer-einsatz' ), $url, __( 'Details', 'feuer-einsatz' ) );
		}
		return self::check( $label, self::OK, sprintf( /* translators: %s: count */ __( 'Aktiv, %s Profile verknüpft.', 'feuer-einsatz' ), number_format_i18n( $linked ) ), $url, __( 'Details', 'feuer-einsatz' ) );
	}

	private static function maps(): array {
		$label    = __( 'Karten', 'feuer-einsatz' );
		$url      = self::settings_url( 'maps' );
		$provider = get_option( \FeuerEinsatz\Maps\Map_Provider_Settings::OPTION, 'osm' );
		if ( 'google' === $provider ) {
			return self::constant_set( self::MAPS_KEY )
				? self::check( $label, self::OK, __( 'Google Maps mit Browser-Schlüssel.', 'feuer-einsatz' ), $url, __( 'Einstellen', 'feuer-einsatz' ) )
				: self::check( $label, self::ERROR, __( 'Google Maps ist gewählt, aber der Schlüssel fehlt in wp-config.php. Öffentliche Karten werden nicht angezeigt.', 'feuer-einsatz' ), $url, __( 'Einstellen', 'feuer-einsatz' ) );
		}
		return self::check( $label, self::OK, __( 'OpenStreetMap, kein Schlüssel nötig.', 'feuer-einsatz' ), $url, __( 'Einstellen', 'feuer-einsatz' ) );
	}

	private static function ai(): array {
		$label    = __( 'KI-Assistent', 'feuer-einsatz' );
		$url      = self::settings_url( 'ai' );
		$settings = get_option( 'feuer_einsatz_ai_settings', array() );
		if ( ! is_array( $settings ) || empty( $settings['enabled'] ) ) {
			return self::check( $label, self::OFF, __( 'Ausgeschaltet (optional).', 'feuer-einsatz' ), $url, __( 'Einstellen', 'feuer-einsatz' ) );
		}
		$provider = (string) ( $settings['provider'] ?? '' );
		$names    = array( 'openai' => 'OpenAI', 'claude' => 'Claude', 'deepseek' => 'DeepSeek', 'ollama' => 'Ollama' );
		$name     = $names[ $provider ] ?? $provider;
		if ( 'ollama' !== $provider && ! self::constant_set( self::AI_KEYS[ $provider ] ?? '' ) ) {
			return self::check( $label, self::ERROR, sprintf( /* translators: 1: provider, 2: constant */ __( '%1$s ist gewählt, aber %2$s fehlt in wp-config.php.', 'feuer-einsatz' ), $name, self::AI_KEYS[ $provider ] ?? '' ), $url, __( 'Einstellen', 'feuer-einsatz' ) );
		}
		return self::check( $label, self::OK, trim( $name . ' · ' . (string) ( $settings['model'] ?? '' ), ' ·' ), $url, __( 'Einstellen', 'feuer-einsatz' ) );
	}

	private static function drive(): array {
		$label   = __( 'Google Drive', 'feuer-einsatz' );
		$url     = self::settings_url( 'integration' );
		$missing = array_values( array_filter( self::DRIVE_KEYS, static fn( string $name ): bool => ! self::constant_set( $name ) ) );
		if ( $missing ) {
			return self::check( $label, self::OFF, __( 'Nicht eingerichtet (optional).', 'feuer-einsatz' ), $url, __( 'Einrichten', 'feuer-einsatz' ) );
		}
		$token = get_option( 'feuer_einsatz_google_drive_credentials', null );
		return null === $token
			? self::check( $label, self::WARNING, __( 'Zugangsdaten sind hinterlegt, das Konto ist aber noch nicht verbunden.', 'feuer-einsatz' ), $url, __( 'Verbinden', 'feuer-einsatz' ) )
			: self::check( $label, self::OK, __( 'Konto verbunden.', 'feuer-einsatz' ), $url, __( 'Details', 'feuer-einsatz' ) );
	}
}
