<?php
/** Administrator-managed AI settings; API keys remain outside the database. */
namespace FeuerEinsatz\Ai;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Provider_Settings {
	private const OPTION = 'feuer_einsatz_ai_settings';
	private const DEFAULTS = array( 'enabled' => false, 'provider' => 'ollama', 'model' => '', 'ollama_base' => 'http://127.0.0.1:11434' );

	/** @return array<string, mixed>|WP_Error */
	public function get() {
		if ( ! current_user_can( 'manage_options' ) ) return self::error( 'forbidden', 'Sie dürfen die KI-Einstellungen nicht anzeigen oder ändern.' );
		return $this->read();
	}

	/** @return array<string, mixed>|WP_Error */
	public function get_for_report( int $report_id ) {
		if ( ! Report_Access::allowed( $report_id ) ) return self::error( 'forbidden', 'Sie dürfen für diesen Einsatz keinen KI-Entwurf erstellen.' );
		return $this->read();
	}

	private function read() {
		$stored = get_option( self::OPTION, self::DEFAULTS );
		if ( ! is_array( $stored ) || ! is_bool( $stored['enabled'] ?? null ) || ! in_array( $stored['provider'] ?? null, array( 'openai', 'claude', 'deepseek', 'ollama' ), true ) || ! is_string( $stored['model'] ?? null ) || ! is_string( $stored['ollama_base'] ?? null ) ) return self::error( 'settings_corrupt', 'Die gespeicherten KI-Einstellungen sind ungültig. Speichern Sie die Einstellungen erneut.' );
		return array_intersect_key( $stored, self::DEFAULTS );
	}

	/** @return true|WP_Error */
	public function save( array $input ) {
		if ( ! current_user_can( 'manage_options' ) ) return self::error( 'forbidden', 'Sie dürfen die KI-Einstellungen nicht anzeigen oder ändern.' );
		$provider = $input['provider'] ?? null;
		$model = $input['model'] ?? null;
		$base = $input['ollama_base'] ?? null;
		$enabled = $input['enabled'] ?? false;
		if ( ! is_bool( $enabled ) || ! is_string( $provider ) || ! in_array( $provider, array( 'openai', 'claude', 'deepseek', 'ollama' ), true ) || ! is_string( $model ) || ! is_string( $base ) ) return self::error( 'settings_invalid', 'Die KI-Einstellungen enthalten einen ungültigen Anbieter, Modellnamen oder Aktivierungsstatus.' );
		$model = trim( $model );
		$base = rtrim( trim( $base ), '/' );
		if ( strlen( $model ) > 200 || preg_match( '/[\x00-\x1f\x7f]/', $model ) || ( $enabled && '' === $model ) ) return self::error( 'model_invalid', 'Geben Sie beim Aktivieren einen gültigen Modellnamen mit höchstens 200 Zeichen an.' );
		$validated = ( new Provider_Request() )->ollama_models( $base );
		if ( is_wp_error( $validated ) ) return $validated;
		$settings = array( 'enabled' => $enabled, 'provider' => $provider, 'model' => $model, 'ollama_base' => $base );
		update_option( self::OPTION, $settings, false );
		return $settings === get_option( self::OPTION ) ? true : self::error( 'save_failed', 'Die KI-Einstellungen konnten nicht vollständig gespeichert werden. Prüfen Sie die Datenbankverbindung und das Serverprotokoll.' );
	}

	/** @return string|WP_Error */
	public function key( string $provider ) {
		if ( ! current_user_can( 'manage_options' ) ) return self::error( 'forbidden', 'Sie dürfen KI-Zugangsdaten nicht verwenden.' );
		return $this->read_key( $provider );
	}

	/** @return string|WP_Error */
	public function key_for_report( int $report_id, string $provider ) {
		if ( ! Report_Access::allowed( $report_id ) ) return self::error( 'forbidden', 'Sie dürfen für diesen Einsatz keine KI-Verbindung verwenden.' );
		return $this->read_key( $provider );
	}

	private function read_key( string $provider ) {
		$names = array( 'openai' => 'FEUER_EINSATZ_OPENAI_API_KEY', 'claude' => 'FEUER_EINSATZ_CLAUDE_API_KEY', 'deepseek' => 'FEUER_EINSATZ_DEEPSEEK_API_KEY' );
		if ( 'ollama' === $provider ) {
			if ( ! defined( 'FEUER_EINSATZ_OLLAMA_API_KEY' ) ) return '';
			return is_string( FEUER_EINSATZ_OLLAMA_API_KEY ) ? FEUER_EINSATZ_OLLAMA_API_KEY : self::error( 'ollama_key_invalid', 'Das Ollama-Zugangstoken in der WordPress-Konfiguration muss eine Zeichenkette sein.' );
		}
		if ( ! isset( $names[ $provider ] ) || ! defined( $names[ $provider ] ) || ! is_string( constant( $names[ $provider ] ) ) || '' === trim( constant( $names[ $provider ] ) ) ) return self::error( 'key_missing', 'Der API-Schlüssel für den gewählten Anbieter fehlt. Hinterlegen Sie ihn als Konstante in der geschützten WordPress-Konfiguration.' );
		return constant( $names[ $provider ] );
	}

	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_ai_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
