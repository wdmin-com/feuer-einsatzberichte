<?php
/** Administrator controls for the optional AI connection. */
namespace FeuerEinsatz\Ai;

use FeuerEinsatz\Core\Admin_Notices;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Ai_Admin {
	private const PAGE = 'feuer-einsatz-ai';

	public static function register(): void {
		add_action( 'admin_post_feuer_einsatz_ai_save', array( self::class, 'save' ) );
		add_action( 'admin_post_feuer_einsatz_ai_models', array( self::class, 'models' ) );
		add_action( 'wp_ajax_feuer_einsatz_ai_generate', array( self::class, 'generate' ) );
		add_action( 'wp_ajax_feuer_einsatz_ai_question', array( self::class, 'question' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	public static function enqueue(): void {
		$page = isset( $_GET['page'] ) && is_scalar( $_GET['page'] ) ? sanitize_key( wp_unslash( (string) $_GET['page'] ) ) : '';
		$tab = isset( $_GET['tab'] ) && is_scalar( $_GET['tab'] ) ? sanitize_key( wp_unslash( (string) $_GET['tab'] ) ) : '';
		if ( ( self::PAGE === $page || ( 'feuer-einsatz-settings' === $page && 'ai' === $tab ) ) && current_user_can( 'manage_options' ) ) wp_enqueue_script( 'feuer-einsatz-ai-assistant', plugins_url( 'assets/js/ai-assistant.js', FEUER_EINSATZ_FILE ), array(), FEUER_EINSATZ_VERSION, true );
	}

	public static function question(): void {
		if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( array( 'messages' => array( __( 'Sie dürfen den KI-Assistenten nicht verwalten. Administratorrechte sind erforderlich.', 'feuer-einsatz' ) ) ), 403 );
		if ( ! check_ajax_referer( 'feuer_einsatz_ai_question', 'nonce', false ) ) wp_send_json_error( array( 'messages' => array( __( 'Die Sicherheitsprüfung ist fehlgeschlagen. Laden Sie die Seite neu und versuchen Sie es erneut.', 'feuer-einsatz' ) ) ), 403 );
		$settings = ( new Provider_Settings() )->get();
		if ( is_wp_error( $settings ) ) self::ajax_error( $settings );
		if ( ! $settings['enabled'] ) wp_send_json_error( array( 'messages' => array( __( 'Der KI-Assistent ist nicht aktiviert. Aktivieren und speichern Sie ihn zuerst.', 'feuer-einsatz' ) ) ), 400 );
		$key = ( new Provider_Settings() )->key( $settings['provider'] );
		if ( is_wp_error( $key ) ) self::ajax_error( $key );
		$question = isset( $_POST['question'] ) && is_string( $_POST['question'] ) ? wp_unslash( $_POST['question'] ) : '';
		$answer = ( new Provider_Client() )->answer_question( $settings['provider'], $settings['model'], $key, $question, $settings['ollama_base'] );
		if ( is_wp_error( $answer ) ) self::ajax_error( $answer );
		wp_send_json_success( array( 'text' => $answer ) );
	}

	public static function generate(): void {
		$report_id = isset( $_POST['report_id'] ) && is_scalar( $_POST['report_id'] ) ? absint( wp_unslash( $_POST['report_id'] ) ) : 0;
		if ( ! check_ajax_referer( 'feuer_einsatz_ai_generate_' . $report_id, 'nonce', false ) ) wp_send_json_error( array( 'messages' => array( __( 'Die Sicherheitsprüfung ist fehlgeschlagen. Laden Sie den Editor neu und versuchen Sie es erneut.', 'feuer-einsatz' ) ) ), 403 );
		if ( ! Report_Access::allowed( $report_id ) ) wp_send_json_error( array( 'messages' => array( __( 'Der Einsatz ist nicht mehr als bearbeitbarer Entwurf verfügbar. Laden Sie den Editor neu.', 'feuer-einsatz' ) ) ), 403 );
		$settings = ( new Provider_Settings() )->get_for_report( $report_id );
		if ( is_wp_error( $settings ) ) self::ajax_error( $settings );
		if ( ! $settings['enabled'] ) wp_send_json_error( array( 'messages' => array( __( 'Der KI-Assistent ist nicht aktiviert. Prüfen Sie die KI-Einstellungen.', 'feuer-einsatz' ) ) ), 400 );
		$key = ( new Provider_Settings() )->key_for_report( $report_id, $settings['provider'] );
		if ( is_wp_error( $key ) ) self::ajax_error( $key );
		$category_ids = isset( $_POST['category_ids'] ) && is_array( $_POST['category_ids'] ) ? wp_unslash( $_POST['category_ids'] ) : array();
		if ( count( $category_ids ) > 20 ) wp_send_json_error( array( 'messages' => array( __( 'Für einen KI-Entwurf sind höchstens 20 Kategorien zulässig.', 'feuer-einsatz' ) ) ), 400 );
		$names = array();
		foreach ( $category_ids as $id ) {
			if ( ! is_scalar( $id ) || ! ctype_digit( (string) $id ) || (int) $id < 1 ) wp_send_json_error( array( 'messages' => array( __( 'Eine ausgewählte Kategorie ist ungültig. Laden Sie den Editor neu.', 'feuer-einsatz' ) ) ), 400 );
			$term = get_term( (int) $id, \FeuerEinsatz\Reports\Category_Taxonomy::NAME );
			if ( is_wp_error( $term ) ) self::ajax_error( $term );
			if ( ! $term instanceof \WP_Term ) wp_send_json_error( array( 'messages' => array( __( 'Eine ausgewählte Kategorie wurde nicht gefunden. Laden Sie den Editor neu.', 'feuer-einsatz' ) ) ), 400 );
			$names[] = $term->name;
		}
		$keywords = isset( $_POST['keywords'] ) && is_array( $_POST['keywords'] ) ? wp_unslash( $_POST['keywords'] ) : array();
		$input = array( 'category' => implode( ', ', $names ), 'keywords' => $keywords, 'date' => self::posted( 'date' ), 'time' => self::posted( 'time' ), 'street' => self::posted( 'street' ), 'city' => self::posted( 'city' ) );
		$result = ( new Provider_Client() )->generate_for_report( $report_id, $settings['provider'], $settings['model'], $key, $input, $settings['ollama_base'] );
		if ( is_wp_error( $result ) ) self::ajax_error( $result );
		wp_send_json_success( array( 'text' => $result ) );
	}

	private static function ajax_error( \WP_Error $error ): void {
		wp_send_json_error( array( 'messages' => $error->get_error_messages() ), 400 );
	}

	public static function render_editor( int $report_id ): void {
		if ( ! Report_Access::allowed( $report_id ) ) return;
		$settings = ( new Provider_Settings() )->get_for_report( $report_id );
		if ( is_wp_error( $settings ) ) {
			echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Der KI-Assistent konnte nicht geladen werden. Vollständige Fehlerbeschreibung:', 'feuer-einsatz' ) . '</strong></p><ul>';
			foreach ( $settings->get_error_messages() as $message ) echo '<li>' . esc_html( $message ) . '</li>';
			echo '</ul></div>';
			return;
		}
		if ( ! $settings['enabled'] ) return;
		echo '<section class="feuer-ai-editor" data-url="' . esc_url( admin_url( 'admin-ajax.php' ) ) . '" data-report="' . esc_attr( (string) $report_id ) . '" data-nonce="' . esc_attr( wp_create_nonce( 'feuer_einsatz_ai_generate_' . $report_id ) ) . '">';
		echo '<h3>' . esc_html__( 'KI-Entwurf', 'feuer-einsatz' ) . '</h3><p>' . esc_html__( 'Ausgewählte Kategorien und Stichwörter werden an den eingestellten KI-Dienst gesendet. Übermitteln Sie nur freigegebene Angaben und prüfen Sie alle Aussagen vor der Veröffentlichung.', 'feuer-einsatz' ) . '</p>';
		echo '<p><label><input type="checkbox" data-ai-location> ' . esc_html__( 'Straße und Ort senden', 'feuer-einsatz' ) . '</label> <label><input type="checkbox" data-ai-datetime> ' . esc_html__( 'Datum und Uhrzeit senden', 'feuer-einsatz' ) . '</label></p>';
		echo '<p>' . esc_html__( 'Zutreffende Stichwörter auswählen:', 'feuer-einsatz' ) . '</p><div class="feuer-ai-keywords">';
		foreach ( array( 'Brand', 'Rauch', 'Technische Hilfe', 'Verkehrsunfall', 'Wasserschaden', 'Erkundung', 'Absicherung', 'Fehlalarm' ) as $tag ) echo '<label><input type="checkbox" data-ai-keyword value="' . esc_attr( $tag ) . '"> ' . esc_html( $tag ) . '</label> ';
		echo '</div><p><label for="feuer-ai-extra">' . esc_html__( 'Weitere zutreffende Stichwörter, durch Komma getrennt', 'feuer-einsatz' ) . '</label><br><input id="feuer-ai-extra" class="regular-text" type="text" maxlength="1000"></p>';
		echo '<p><strong>' . esc_html__( 'Hinweise für den Entwurf', 'feuer-einsatz' ) . '</strong></p><p data-ai-guidance aria-live="polite">' . esc_html__( 'Wählen Sie eine Einsatzkategorie oder zutreffende Stichwörter. Ergänzen Sie nur bestätigte Angaben.', 'feuer-einsatz' ) . '</p>';
		echo '<p><button type="button" class="button" data-ai-generate>' . esc_html__( 'KI-Entwurf erstellen', 'feuer-einsatz' ) . '</button></p><div data-ai-status role="status" aria-live="polite"></div>';
		echo '<div data-ai-result hidden><label for="feuer-ai-preview">' . esc_html__( 'Entwurf zur Prüfung', 'feuer-einsatz' ) . '</label><textarea id="feuer-ai-preview" class="large-text" rows="6"></textarea><p><button type="button" class="button" data-ai-insert>' . esc_html__( 'Entwurf in Bericht übernehmen', 'feuer-einsatz' ) . '</button></p></div></section>';
	}

	public static function save(): void {
		self::authorize( 'feuer_einsatz_ai_save' );
		$input = array( 'enabled' => isset( $_POST['enabled'] ), 'provider' => self::posted( 'provider' ), 'model' => self::posted( 'model' ), 'ollama_base' => self::posted( 'ollama_base' ) );
		$result = ( new Provider_Settings() )->save( $input );
		self::redirect( $result, 'saved' );
	}

	public static function models(): void {
		self::authorize( 'feuer_einsatz_ai_models' );
		$settings = ( new Provider_Settings() )->get();
		if ( is_wp_error( $settings ) ) self::redirect( $settings, '' );
		$key = ( new Provider_Settings() )->key( 'ollama' );
		if ( is_wp_error( $key ) ) self::redirect( $key, '' );
		$models = ( new Provider_Client() )->ollama_models( $settings['ollama_base'], $key );
		if ( is_wp_error( $models ) ) self::redirect( $models, '' );
		set_transient( 'feuer_einsatz_ai_models_' . get_current_user_id(), $models, 10 * MINUTE_IN_SECONDS );
		self::redirect( true, 'models' );
	}

	private static function posted( string $key ): string {
		return isset( $_POST[ $key ] ) && is_scalar( $_POST[ $key ] ) ? trim( wp_unslash( (string) $_POST[ $key ] ) ) : '';
	}

	private static function authorize( string $action ): void {
		if ( ! current_user_can( 'manage_options' ) ) wp_die( esc_html__( 'Sie dürfen KI-Einstellungen nicht verwalten.', 'feuer-einsatz' ) );
		check_admin_referer( $action );
	}

	private static function redirect( $result, string $message ): void {
		$args = array( 'page' => self::PAGE );
		if ( is_wp_error( $result ) ) $args['ai_error_notice'] = Admin_Notices::store_error( $result );
		else $args['ai_message'] = $message;
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/** Stand-alone page; the settings page shows render_section() in its KI-Assistent tab. */
	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) wp_die( esc_html__( 'Sie dürfen KI-Einstellungen nicht anzeigen.', 'feuer-einsatz' ) );
		echo '<div class="wrap">';
		\FeuerEinsatz\Admin\Admin_Ui::page_header( __( 'KI-Assistent', 'feuer-einsatz' ) );
		self::render_section();
		echo '</div>';
	}

	public static function render_section(): void {
		if ( ! current_user_can( 'manage_options' ) ) return;
		if ( isset( $_GET['ai_error_notice'] ) && is_scalar( $_GET['ai_error_notice'] ) ) {
			$notice = Admin_Notices::get_error( sanitize_text_field( wp_unslash( (string) $_GET['ai_error_notice'] ) ) );
			$messages = $notice['messages'] ?: array( __( 'Die Fehlerbeschreibung ist nicht mehr verfügbar. Wiederholen Sie die Aktion.', 'feuer-einsatz' ) );
			echo '<div class="notice notice-error"><ul>';
			foreach ( $messages as $message ) echo '<li>' . esc_html( $message ) . '</li>';
			echo '</ul></div>';
		}
		$message = isset( $_GET['ai_message'] ) && is_scalar( $_GET['ai_message'] ) ? sanitize_key( wp_unslash( (string) $_GET['ai_message'] ) ) : '';
		if ( 'saved' === $message ) echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Die KI-Einstellungen wurden gespeichert.', 'feuer-einsatz' ) . '</p></div>';
		$settings = ( new Provider_Settings() )->get();
		if ( is_wp_error( $settings ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html( implode( ' ', $settings->get_error_messages() ) ) . '</p></div>';
			return;
		}
		$providers = array( 'openai' => 'OpenAI', 'claude' => 'Claude', 'deepseek' => 'DeepSeek', 'ollama' => 'Ollama' );
		$keys      = \FeuerEinsatz\Admin\System_Checks::AI_KEYS;
		$models    = get_transient( 'feuer_einsatz_ai_models_' . get_current_user_id() );
		echo '<p>' . esc_html__( 'Der Assistent schreibt auf Wunsch einen Textentwurf im Einsatz-Editor. Dabei werden nur die Angaben gesendet, die die Redaktion dort ausdrücklich auswählt; der Entwurf wird vor der Veröffentlichung geprüft.', 'feuer-einsatz' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="feuer_einsatz_ai_save">';
		wp_nonce_field( 'feuer_einsatz_ai_save' );
		echo '<table class="form-table" role="presentation"><tbody><tr><th scope="row">' . esc_html__( 'Status', 'feuer-einsatz' ) . '</th><td><label><input type="checkbox" name="enabled" value="1"' . checked( true, $settings['enabled'], false ) . '> ' . esc_html__( 'KI-Assistent im Editor anbieten', 'feuer-einsatz' ) . '</label></td></tr>';
		echo '<tr><th scope="row"><label for="feuer-ai-provider">' . esc_html__( 'Anbieter', 'feuer-einsatz' ) . '</label></th><td><select id="feuer-ai-provider" name="provider">';
		foreach ( $providers as $value => $label ) echo '<option value="' . esc_attr( $value ) . '"' . selected( $settings['provider'], $value, false ) . '>' . esc_html( $label ) . '</option>';
		echo '</select><p class="description">' . esc_html__( 'Schlüssel in wp-config.php:', 'feuer-einsatz' ) . ' ';
		$states = array();
		foreach ( $providers as $value => $label ) {
			$set      = \FeuerEinsatz\Admin\System_Checks::constant_set( $keys[ $value ] );
			$state    = $set ? __( 'vorhanden', 'feuer-einsatz' ) : ( 'ollama' === $value ? __( 'nicht nötig', 'feuer-einsatz' ) : __( 'fehlt', 'feuer-einsatz' ) );
			$class    = $set || 'ollama' === $value ? 'is-ok' : ( $value === $settings['provider'] ? 'is-error' : 'is-off' );
			$states[] = esc_html( $label ) . ' <span class="feuer-einsatz-status ' . esc_attr( $class ) . '">' . esc_html( $state ) . '</span>';
		}
		echo implode( ' · ', $states ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput -- parts escaped above.
		echo '<details class="feuer-einsatz-help"><summary>' . esc_html__( 'Schlüssel hinterlegen', 'feuer-einsatz' ) . '</summary><p>' . esc_html__( 'Schlüssel werden nicht in der Datenbank gespeichert, sondern in wp-config.php eingetragen:', 'feuer-einsatz' ) . '</p><ul class="feuer-einsatz-code-list">';
		foreach ( $keys as $value => $constant ) echo '<li><code>' . esc_html( $constant ) . '</code> – ' . esc_html( $providers[ $value ] ) . ( 'ollama' === $value ? ' ' . esc_html__( '(optional, nur mit HTTPS)', 'feuer-einsatz' ) : '' ) . '</li>';
		echo '</ul></details></td></tr>';
		echo '<tr><th scope="row"><label for="feuer-ai-model">' . esc_html__( 'Modell', 'feuer-einsatz' ) . '</label></th><td><input class="regular-text" id="feuer-ai-model" name="model" list="feuer-ai-models" value="' . esc_attr( $settings['model'] ) . '"><datalist id="feuer-ai-models">';
		if ( is_array( $models ) ) foreach ( $models as $model ) if ( is_string( $model ) ) echo '<option value="' . esc_attr( $model ) . '"></option>';
		echo '</datalist><p class="description">' . esc_html__( 'Name wie beim Anbieter, z. B. ein Modell aus dessen Liste.', 'feuer-einsatz' ) . '</p></td></tr>';
		echo '<tr><th scope="row"><label for="feuer-ai-ollama">' . esc_html__( 'Ollama-Adresse', 'feuer-einsatz' ) . '</label></th><td><input class="regular-text" type="url" id="feuer-ai-ollama" name="ollama_base" value="' . esc_attr( $settings['ollama_base'] ) . '"><p class="description">' . esc_html__( 'Nur für Ollama. Vom WordPress-Server aus erreichbar; private Adressen per HTTP, öffentliche per HTTPS.', 'feuer-einsatz' ) . '</p></td></tr></tbody></table>';
		echo '<p class="submit"><button class="button button-primary">' . esc_html__( 'KI-Einstellungen speichern', 'feuer-einsatz' ) . '</button></p></form>';
		if ( 'ollama' === $settings['provider'] ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="feuer-einsatz-inline-form"><input type="hidden" name="action" value="feuer_einsatz_ai_models">';
			wp_nonce_field( 'feuer_einsatz_ai_models' );
			echo '<button class="button">' . esc_html__( 'Modelle von Ollama laden', 'feuer-einsatz' ) . '</button>';
			if ( 'models' === $message && is_array( $models ) ) echo ' <span>' . esc_html( sprintf( /* translators: %d: number of models */ __( '%d Modelle geladen – im Feld „Modell“ auswählbar.', 'feuer-einsatz' ), count( $models ) ) ) . '</span>';
			echo '</form>';
		}
		if ( $settings['enabled'] ) {
			echo '<details class="feuer-einsatz-advanced"><summary>' . esc_html__( 'Verbindung testen: Frage zum Plugin stellen', 'feuer-einsatz' ) . '</summary><section class="feuer-ai-assistant" data-url="' . esc_url( admin_url( 'admin-ajax.php' ) ) . '" data-nonce="' . esc_attr( wp_create_nonce( 'feuer_einsatz_ai_question' ) ) . '"><p class="description">' . esc_html__( 'Die Frage wird an den eingestellten Dienst gesendet. Keine Zugangs- oder Einsatzdaten eingeben. Der Assistent kann nichts ändern.', 'feuer-einsatz' ) . '</p><label for="feuer-ai-question">' . esc_html__( 'Ihre Frage', 'feuer-einsatz' ) . '</label><br><textarea id="feuer-ai-question" class="large-text" rows="3" maxlength="4000"></textarea><p><button type="button" class="button" data-ai-ask>' . esc_html__( 'Frage stellen', 'feuer-einsatz' ) . '</button></p><div data-ai-answer role="status" aria-live="polite" class="feuer-einsatz-answer"></div></section></details>';
		}
	}
}
