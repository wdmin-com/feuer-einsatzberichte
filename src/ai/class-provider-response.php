<?php
/** Parses non-streaming provider responses without publishing generated text. */
namespace FeuerEinsatz\Ai;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Provider_Response {
	/** @return string|WP_Error */
	public function description( string $provider, int $status, string $body, bool $draft = true ) {
		if ( ! in_array( $provider, array( 'openai', 'claude', 'deepseek', 'ollama' ), true ) || strlen( $body ) > 2097152 ) return self::error( 'response_invalid', 'Die Antwort des KI-Dienstes ist ungültig oder größer als 2 MiB. Prüfen Sie den Anbieter und versuchen Sie es erneut.' );
		$data = json_decode( $body, true );
		if ( ! is_array( $data ) && ( $status < 200 || $status >= 300 ) ) {
			$detail = trim( wp_strip_all_tags( $body ) );
			if ( '' === $detail ) $detail = __( 'Der Anbieter hat keine weitere Fehlerbeschreibung geliefert.', 'feuer-einsatz' );
			return new WP_Error( 'feuer_einsatz_ai_provider_error', sprintf( __( 'Der KI-Dienst meldet HTTP %1$d: %2$s', 'feuer-einsatz' ), $status, $detail ) );
		}
		if ( ! is_array( $data ) ) return self::error( 'response_invalid_json', 'Der KI-Dienst hat keine gültige JSON-Antwort geliefert. Prüfen Sie den Dienst und versuchen Sie es erneut.' );
		if ( $status < 200 || $status >= 300 || isset( $data['error'] ) ) {
			$detail = is_array( $data['error'] ?? null ) ? ( $data['error']['message'] ?? '' ) : ( $data['error'] ?? '' );
			if ( ! is_string( $detail ) || '' === trim( $detail ) ) $detail = __( 'Der Anbieter hat keine weitere Fehlerbeschreibung geliefert.', 'feuer-einsatz' );
			return new WP_Error( 'feuer_einsatz_ai_provider_error', sprintf( __( 'Der KI-Dienst meldet HTTP %1$d: %2$s', 'feuer-einsatz' ), $status, $detail ) );
		}
		$text = null;
		if ( 'claude' === $provider ) {
			if ( 'end_turn' !== ( $data['stop_reason'] ?? null ) ) return self::error( 'response_incomplete', 'Der KI-Dienst hat die Antwort nicht regulär abgeschlossen. Fordern Sie den Entwurf erneut an.' );
			if ( ! is_array( $data['content'] ?? null ) ) return self::error( 'response_invalid', 'Der KI-Dienst hat keine gültigen Textbausteine geliefert. Prüfen Sie die Verbindung und versuchen Sie es erneut.' );
			$pieces = array();
			foreach ( $data['content'] ?? array() as $item ) if ( is_array( $item ) && 'text' === ( $item['type'] ?? null ) && is_string( $item['text'] ?? null ) ) $pieces[] = $item['text'];
			$text = implode( "\n", $pieces );
		} elseif ( 'ollama' === $provider ) {
			if ( true !== ( $data['done'] ?? null ) || ( isset( $data['done_reason'] ) && 'stop' !== $data['done_reason'] ) ) return self::error( 'response_incomplete', 'Ollama hat die Antwort nicht regulär abgeschlossen. Prüfen Sie das Modell und fordern Sie den Entwurf erneut an.' );
			$text = $data['message']['content'] ?? null;
		} else {
			$choice = $data['choices'][0] ?? null;
			if ( ! is_array( $choice ) || 'stop' !== ( $choice['finish_reason'] ?? null ) ) return self::error( 'response_incomplete', 'Der KI-Dienst hat die Antwort nicht regulär abgeschlossen. Fordern Sie den Entwurf erneut an.' );
			$text = $choice['message']['content'] ?? null;
		}
		if ( $draft ) return ( new Description_Prompt() )->validate_response( $text );
		if ( ! is_string( $text ) || ! preg_match( '//u', $text ) ) return self::error( 'response_invalid', 'Der KI-Dienst hat keinen gültigen Antworttext geliefert.' );
		$text = trim( wp_strip_all_tags( $text ) );
		if ( '' === $text || strlen( $text ) > 40000 ) return self::error( 'assistant_response_invalid', 'Die KI-Antwort ist leer oder zu lang. Formulieren Sie die Frage erneut.' );
		return $text;
	}

	/** @return array<int, string>|WP_Error */
	public function ollama_models( int $status, string $body ) {
		if ( strlen( $body ) > 2097152 ) return self::error( 'ollama_models_too_large', 'Die Antwort der Ollama-Modellliste überschreitet 2 MiB. Prüfen Sie den Dienst und seine Modellliste.' );
		$data = json_decode( $body, true );
		if ( $status < 200 || $status >= 300 ) {
			$detail = is_array( $data ) && is_string( $data['error'] ?? null ) && '' !== trim( $data['error'] ) ? $data['error'] : __( 'Der Dienst hat keine weitere Fehlerbeschreibung geliefert.', 'feuer-einsatz' );
			return new WP_Error( 'feuer_einsatz_ai_ollama_models_failed', sprintf( __( 'Die Ollama-Modellliste konnte nicht geladen werden (HTTP %1$d): %2$s', 'feuer-einsatz' ), $status, $detail ) );
		}
		if ( ! is_array( $data ) || ! is_array( $data['models'] ?? null ) ) return self::error( 'ollama_models_invalid', 'Ollama hat keine gültige Modellliste geliefert. Prüfen Sie den Dienst und seine API-Version.' );
		$models = array();
		foreach ( $data['models'] as $model ) {
			$name = is_array( $model ) ? ( $model['name'] ?? null ) : null;
			if ( ! is_string( $name ) || '' === trim( $name ) || strlen( $name ) > 200 || preg_match( '/[\x00-\x1f\x7f]/', $name ) ) return self::error( 'ollama_model_invalid', 'Die Ollama-Modellliste enthält einen ungültigen Modellnamen. Prüfen Sie den Dienst.' );
			$models[] = $name;
		}
		return array_values( array_unique( $models ) );
	}

	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_ai_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
