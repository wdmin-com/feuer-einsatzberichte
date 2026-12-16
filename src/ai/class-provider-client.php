<?php
/** Administrator-only HTTP client for provider testing and draft generation. */
namespace FeuerEinsatz\Ai;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Provider_Client {
	/** @return string|WP_Error */
	public function generate( string $provider, string $model, string $api_key, array $input, string $ollama_base = '' ) {
		if ( ! current_user_can( 'manage_options' ) ) return self::forbidden();
		return $this->request_description( $provider, $model, $api_key, $input, $ollama_base );
	}

	/** @return string|WP_Error */
	public function generate_for_report( int $report_id, string $provider, string $model, string $api_key, array $input, string $ollama_base = '' ) {
		if ( ! Report_Access::allowed( $report_id ) ) return new WP_Error( 'feuer_einsatz_ai_forbidden', __( 'Sie dürfen für diesen Einsatz keinen KI-Entwurf erstellen.', 'feuer-einsatz' ) );
		return $this->request_description( $provider, $model, $api_key, $input, $ollama_base );
	}

	private function request_description( string $provider, string $model, string $api_key, array $input, string $ollama_base ) {
		$prompt = ( new Description_Prompt() )->build( $input );
		if ( is_wp_error( $prompt ) ) return $prompt;
		return $this->request_prompt( $provider, $model, $api_key, $prompt, $ollama_base, true );
	}

	/** @return string|WP_Error */
	public function answer_question( string $provider, string $model, string $api_key, $question, string $ollama_base = '' ) {
		if ( ! current_user_can( 'manage_options' ) ) return self::forbidden();
		$prompt = ( new Assistant_Prompt() )->build( $question );
		if ( is_wp_error( $prompt ) ) return $prompt;
		return $this->request_prompt( $provider, $model, $api_key, $prompt, $ollama_base, false );
	}

	private function request_prompt( string $provider, string $model, string $api_key, array $prompt, string $ollama_base, bool $draft ) {
		$request = ( new Provider_Request() )->build( $provider, $model, $api_key, $prompt, $ollama_base );
		if ( is_wp_error( $request ) ) return $request;
		$body = wp_json_encode( $request['body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( ! is_string( $body ) ) return new WP_Error( 'feuer_einsatz_ai_request_encode_failed', __( 'Die KI-Anfrage konnte nicht als JSON erstellt werden. Prüfen Sie die Eingaben und den Zeichensatz.', 'feuer-einsatz' ) );
		$response = $this->request( $request['url'], array( 'method' => 'POST', 'headers' => $request['headers'], 'body' => $body ), 'ollama' === $provider );
		if ( is_wp_error( $response ) ) return $response;
		return ( new Provider_Response() )->description( $provider, wp_remote_retrieve_response_code( $response ), wp_remote_retrieve_body( $response ), $draft );
	}

	/** @return array<int, string>|WP_Error */
	public function ollama_models( string $base_url, string $api_key = '' ) {
		if ( ! current_user_can( 'manage_options' ) ) return self::forbidden();
		$request = ( new Provider_Request() )->ollama_models( $base_url, $api_key );
		if ( is_wp_error( $request ) ) return $request;
		$response = $this->request( $request['url'], array( 'method' => 'GET', 'headers' => $request['headers'] ), true );
		if ( is_wp_error( $response ) ) return $response;
		return ( new Provider_Response() )->ollama_models( wp_remote_retrieve_response_code( $response ), wp_remote_retrieve_body( $response ) );
	}

	/** @return array<string, mixed>|WP_Error */
	private function request( string $url, array $args, bool $ollama ) {
		$args['timeout'] = 60;
		$args['redirection'] = 0;
		$args['limit_response_size'] = 2097153;
		$args['sslverify'] = true;
		// Only administrators can supply an Ollama endpoint, which may be on a private network.
		$response = $ollama ? wp_remote_request( $url, $args ) : wp_safe_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) return new WP_Error( 'feuer_einsatz_ai_connection_failed', sprintf( __( 'Die Verbindung zum KI-Dienst ist fehlgeschlagen: %s', 'feuer-einsatz' ), implode( ' ', $response->get_error_messages() ) ) );
		return $response;
	}

	private static function forbidden(): WP_Error { return new WP_Error( 'feuer_einsatz_ai_forbidden', __( 'Sie dürfen die KI-Verbindung nicht verwalten oder testen. Administratorrechte sind erforderlich.', 'feuer-einsatz' ) ); }
}
