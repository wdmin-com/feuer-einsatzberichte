<?php
/** Builds provider-specific requests without storing credentials or sending data. */
namespace FeuerEinsatz\Ai;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Provider_Request {
	/** @return array{url: string, headers: array<string, string>}|WP_Error */
	public function ollama_models( string $base_url, string $api_key = '' ) {
		$base = $this->ollama_base( $base_url );
		if ( is_wp_error( $base ) ) return $base;
		$headers = $this->ollama_headers( $base, $api_key, array( 'Accept' => 'application/json' ) );
		return is_wp_error( $headers ) ? $headers : array( 'url' => $base . '/api/tags', 'headers' => $headers );
	}

	/** @return array{url: string, headers: array<string, string>, body: array<string, mixed>}|WP_Error */
	public function build( string $provider, string $model, string $api_key, array $prompt, string $ollama_base = '' ) {
		if ( ! in_array( $provider, array( 'openai', 'claude', 'deepseek', 'ollama' ), true ) || '' === trim( $model ) || strlen( $model ) > 200 || preg_match( '/[\x00-\x1f\x7f]/', $model ) || ! is_string( $prompt['system'] ?? null ) || ! is_string( $prompt['user'] ?? null ) ) return self::error( 'configuration_invalid', 'KI-Anbieter, Modell oder Eingabetext ist ungültig. Prüfen Sie die Einstellungen und versuchen Sie es erneut.' );
		if ( 'ollama' !== $provider && ( '' === trim( $api_key ) || strlen( $api_key ) > 4096 || preg_match( '/[\x00-\x1f\x7f]/', $api_key ) ) ) return self::error( 'key_missing', 'Für den gewählten KI-Anbieter fehlt ein gültiger API-Schlüssel. Hinterlegen Sie ihn in den geschützten Einstellungen.' );
		$messages = array( array( 'role' => 'system', 'content' => $prompt['system'] ), array( 'role' => 'user', 'content' => $prompt['user'] ) );
		$headers = array( 'Content-Type' => 'application/json' );
		if ( 'ollama' === $provider ) {
			$base = $this->ollama_base( $ollama_base );
			if ( is_wp_error( $base ) ) return $base;
			$headers = $this->ollama_headers( $base, $api_key, $headers );
			if ( is_wp_error( $headers ) ) return $headers;
			return array( 'url' => $base . '/api/chat', 'headers' => $headers, 'body' => array( 'model' => trim( $model ), 'messages' => $messages, 'stream' => false ) );
		}
		if ( 'claude' === $provider ) {
			$headers['x-api-key'] = $api_key;
			$headers['anthropic-version'] = '2023-06-01';
			return array( 'url' => 'https://api.anthropic.com/v1/messages', 'headers' => $headers, 'body' => array( 'model' => trim( $model ), 'max_tokens' => 1024, 'system' => $prompt['system'], 'messages' => array( $messages[1] ) ) );
		}
		$headers['Authorization'] = 'Bearer ' . $api_key;
		return array( 'url' => 'openai' === $provider ? 'https://api.openai.com/v1/chat/completions' : 'https://api.deepseek.com/chat/completions', 'headers' => $headers, 'body' => array( 'model' => trim( $model ), 'messages' => $messages, 'stream' => false ) );
	}

	/** @return array<string, string>|WP_Error */
	private function ollama_headers( string $base, string $api_key, array $headers ) {
		if ( '' === $api_key ) return $headers;
		if ( ! str_starts_with( $base, 'https://' ) || strlen( $api_key ) > 4096 || preg_match( '/[\x00-\x1f\x7f]/', $api_key ) || '' === trim( $api_key ) ) return self::error( 'ollama_key_invalid', 'Ein Ollama-Zugangstoken darf nur mit einer gültigen HTTPS-Adresse und ohne Steuerzeichen verwendet werden.' );
		$headers['Authorization'] = 'Bearer ' . $api_key;
		return $headers;
	}

	/** @return string|WP_Error */
	private function ollama_base( string $base ) {
		$base = rtrim( trim( $base ), '/' );
		$parts = wp_parse_url( $base );
		if ( ! is_array( $parts ) || ! in_array( $parts['scheme'] ?? '', array( 'http', 'https' ), true ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) || ( isset( $parts['path'] ) && '' !== $parts['path'] ) || preg_match( '/[\x00-\x20\x7f]/', $base ) ) return self::error( 'ollama_url_invalid', 'Die Ollama-Adresse muss eine vollständige HTTP- oder HTTPS-Basisadresse ohne Pfad, Zugangsdaten oder Abfrage sein.' );
		if ( 'http' === $parts['scheme'] ) {
			$host = strtolower( trim( $parts['host'], '[]' ) );
			$private_ip = filter_var( $host, FILTER_VALIDATE_IP ) && ! filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
			if ( 'localhost' !== $host && ! $private_ip ) return self::error( 'ollama_https_required', 'Für entfernte öffentliche Ollama-Adressen ist HTTPS erforderlich. HTTP ist für localhost und private IP-Adressen zulässig.' );
		}
		return $base;
	}

	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_ai_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
