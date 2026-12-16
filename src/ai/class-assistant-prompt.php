<?php
/** Builds a bounded help request grounded in the current plugin's capabilities. */
namespace FeuerEinsatz\Ai;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Assistant_Prompt {
	/** @return array{system:string,user:string}|WP_Error */
	public function build( $question ) {
		if ( ! is_string( $question ) || ! preg_match( '//u', $question ) || strlen( $question ) > 4000 ) return self::error( 'question_invalid', 'Die Frage ist ungültig oder länger als 4.000 Bytes. Bitte formulieren Sie sie erneut.' );
		$question = trim( wp_strip_all_tags( $question ) );
		if ( '' === $question ) return self::error( 'question_empty', 'Geben Sie eine Frage zum Einsatzberichte-Plugin ein.' );
		$context = 'Feuer Einsatzberichte verwaltet Einsatzberichte, Einsatzkategorien, lokale Teilnehmer und Zuordnungen zu Feuer-Mannschaft, beteiligte Organisationen wie Polizei und Rettungsdienst, Karten und Statistiken. Der Editor kann nach Auswahl von Kategorien und Stichwörtern einen KI-Entwurf erstellen. Die Redaktion prüft ihn. Die Karten verwenden OpenStreetMap; für Straßen können Nominatim und Overpass auf Anforderung genutzt werden. Archive können geprüft und teilweise geplant werden. Der Export ist noch kein konsistenter Datenbankschnappschuss. Vollständige Archivwiederherstellung, automatische Sicherung vor Updates und Versionsrollback sind noch nicht fertig. Das aktive Plugin blockiert deshalb sein Standard-Update. Eine manuelle Dateiersetzung wird dadurch nicht geschützt. Es gibt eine KI-Einstellungsseite für OpenAI, Claude, DeepSeek und lokales oder entferntes Ollama. API-Schlüssel werden in wp-config.php konfiguriert. Entwickelt wird das Plugin von Walter Färber, Website: wdmin.com. Du hast keinen Zugriff auf die Website, ihre Berichte, Datenbank oder Einstellungen und kannst keine Aktionen durchführen.';
		return array( 'system' => 'Du bist der Admin-Helfer für das WordPress-Plugin Feuer Einsatzberichte. Antworte in der Sprache der Frage, konkret und knapp. Verwende nur den folgenden Produktkontext. Benenne fehlende Informationen und erfinde keine Funktionen oder abgeschlossenen Aktionen. Frage keine Zugangsdaten ab. Produktkontext: ' . $context, 'user' => $question );
	}
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_ai_assistant_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
