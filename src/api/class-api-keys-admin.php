<?php
/**
 * Settings tab "API-Zugang": generate, regenerate and revoke API keys.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Api;

use FeuerEinsatz\Settings\Settings_Page;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Api_Keys_Admin {
	public const TAB = 'api';

	public static function register(): void {
		foreach ( array( 'create', 'regenerate', 'revoke' ) as $action ) {
			add_action( 'admin_post_feuer_einsatz_api_key_' . $action, array( self::class, 'handle_' . $action ) );
		}
	}

	public static function handle_create(): void {
		self::guard( 'create' );
		$name   = isset( $_POST['key_name'] ) && is_scalar( $_POST['key_name'] ) ? wp_unslash( (string) $_POST['key_name'] ) : '';
		$access = isset( $_POST['key_access'] ) && is_scalar( $_POST['key_access'] ) ? sanitize_key( wp_unslash( (string) $_POST['key_access'] ) ) : '';
		self::finish( Api_Keys::create( $name, $access ), 'created' );
	}

	public static function handle_regenerate(): void {
		$id = self::guard( 'regenerate' );
		self::finish( Api_Keys::regenerate( $id ), 'regenerated' );
	}

	public static function handle_revoke(): void {
		$id = self::guard( 'revoke' );
		self::finish( Api_Keys::revoke( $id ), 'revoked' );
	}

	private static function guard( string $action ): string {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sie dürfen API-Schlüssel nicht verwalten.', 'feuer-einsatz' ), 403 );
		}
		$id = isset( $_POST['key_id'] ) && is_scalar( $_POST['key_id'] ) ? sanitize_key( wp_unslash( (string) $_POST['key_id'] ) ) : '';
		check_admin_referer( 'feuer_einsatz_api_key_' . $action . ( 'create' === $action ? '' : '_' . $id ) );
		return $id;
	}

	/** The plain key goes to a one-time, per-user transient and is shown once after the redirect. */
	private static function finish( $result, string $message ): never {
		$args = array( 'page' => Settings_Page::PAGE, 'tab' => self::TAB );
		if ( is_wp_error( $result ) ) {
			$args['api_key_error'] = \FeuerEinsatz\Core\Admin_Notices::store_error( $result );
		} else {
			$args['api_key_message'] = $message;
			if ( is_array( $result ) && isset( $result['key'] ) ) {
				set_transient( self::reveal_key(), array( 'id' => $result['id'], 'key' => $result['key'] ), 120 );
			}
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	private static function reveal_key(): string {
		return 'feuer_einsatz_api_key_reveal_' . get_current_user_id();
	}

	public static function render_section(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$view = isset( $_GET['view'] ) && 'doku' === $_GET['view'] ? 'doku' : 'keys'; // phpcs:ignore WordPress.Security.NonceVerification
		self::subnav( $view );
		if ( 'doku' === $view ) {
			Api_Docs::render();
			return;
		}

		$reveal = get_transient( self::reveal_key() );
		delete_transient( self::reveal_key() );
		$keys = Api_Keys::all();

		self::notices( is_array( $reveal ) ? $reveal : null, $keys );

		echo '<div class="feuer-einsatz-section">';
		echo '<h2>' . esc_html__( 'Zugang für externe Programme', 'feuer-einsatz' ) . '</h2>';
		echo '<p>' . esc_html__( 'Mit einem API-Schlüssel können Programme wie ein Telegram-Bot oder eine Nextcloud-Synchronisierung Einsätze, Mannschaft, Kategorien und Statistik lesen oder Einsätze anlegen. Der Schlüssel wird vom Plugin erzeugt und nur einmal angezeigt.', 'feuer-einsatz' ) . '</p>';
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row">' . esc_html__( 'Adresse', 'feuer-einsatz' ) . '</th><td><code>' . esc_html( rest_url( Api_Rest::NAMESPACE . '/' ) ) . '</code></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Schlüssel senden', 'feuer-einsatz' ) . '</th><td><code>' . esc_html( Api_Keys::HEADER ) . ': ABCD…</code><p class="description">' . esc_html__( 'Als HTTP-Kopfzeile, nur über HTTPS. Alternativ: Authorization: Bearer ABCD…', 'feuer-einsatz' ) . '</p></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Anleitung', 'feuer-einsatz' ) . '</th><td><a href="' . esc_url( add_query_arg( array( 'page' => Settings_Page::PAGE, 'tab' => self::TAB, 'view' => 'doku' ), admin_url( 'admin.php' ) ) ) . '">' . esc_html__( 'Dokumentation der API mit Beispielen', 'feuer-einsatz' ) . '</a></td></tr>';
		echo '</tbody></table>';
		echo '</div>';

		echo '<div class="feuer-einsatz-section">';
		echo '<h2>' . esc_html__( 'Neuen Schlüssel erzeugen', 'feuer-einsatz' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'feuer_einsatz_api_key_create' );
		echo '<input type="hidden" name="action" value="feuer_einsatz_api_key_create">';
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row"><label for="fe-api-key-name">' . esc_html__( 'Name', 'feuer-einsatz' ) . '</label></th><td><input class="regular-text" id="fe-api-key-name" name="key_name" maxlength="60" required placeholder="' . esc_attr__( 'z. B. Telegram-Bot', 'feuer-einsatz' ) . '"><p class="description">' . esc_html__( 'Wofür der Schlüssel ist. Wird bei Einsätzen, die das Programm anlegt, als Autor angezeigt.', 'feuer-einsatz' ) . '</p></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Zugriff', 'feuer-einsatz' ) . '</th><td><fieldset>';
		echo '<label><input type="radio" name="key_access" value="read" checked> ' . esc_html__( 'Lesen – Einsätze, Mannschaft, Kategorien, Statistik', 'feuer-einsatz' ) . '</label><br>';
		echo '<label><input type="radio" name="key_access" value="write"> ' . esc_html__( 'Lesen und schreiben – zusätzlich Einsätze anlegen und ändern, Teilnehmer, lokale Mannschaft, Kategorien', 'feuer-einsatz' ) . '</label>';
		echo '<p class="description">' . esc_html__( 'Veröffentlichen kann ein Schlüssel nicht: Neue Einsätze kommen als Entwurf oder „Zur Prüfung“ an und werden hier freigegeben.', 'feuer-einsatz' ) . '</p>';
		echo '</fieldset></td></tr>';
		echo '</tbody></table>';
		submit_button( __( 'Schlüssel erzeugen', 'feuer-einsatz' ) );
		echo '</form></div>';

		echo '<div class="feuer-einsatz-section">';
		echo '<h2>' . esc_html__( 'Vorhandene Schlüssel', 'feuer-einsatz' ) . '</h2>';
		if ( ! $keys ) {
			echo '<p>' . esc_html__( 'Noch kein Schlüssel. Erzeugen Sie oben den ersten.', 'feuer-einsatz' ) . '</p></div>';
			return;
		}
		echo '<div class="feuer-einsatz-api-docs__scroll"><table class="widefat striped"><thead><tr>';
		foreach ( array( __( 'Name', 'feuer-einsatz' ), __( 'Zugriff', 'feuer-einsatz' ), __( 'Schlüssel', 'feuer-einsatz' ), __( 'Erzeugt', 'feuer-einsatz' ), __( 'Zuletzt benutzt', 'feuer-einsatz' ), __( 'Status', 'feuer-einsatz' ), __( 'Aktionen', 'feuer-einsatz' ) ) as $head ) {
			echo '<th scope="col">' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		$date = static fn( string $gmt ): string => '' === $gmt ? '—' : get_date_from_gmt( $gmt, 'd.m.Y H:i' );
		foreach ( $keys as $key ) {
			$id      = (string) $key['id'];
			$revoked = '' !== (string) $key['revoked_gmt'];
			echo '<tr>';
			echo '<td>' . esc_html( (string) $key['name'] ) . '</td>';
			echo '<td>' . esc_html( 'write' === $key['access'] ? __( 'Lesen und schreiben', 'feuer-einsatz' ) : __( 'Lesen', 'feuer-einsatz' ) ) . '</td>';
			echo '<td><code>…' . esc_html( (string) $key['hint'] ) . '</code></td>';
			echo '<td>' . esc_html( $date( (string) $key['created_gmt'] ) ) . '</td>';
			echo '<td>' . esc_html( $date( (string) $key['last_used_gmt'] ) ) . '</td>';
			echo '<td>' . ( $revoked ? '<span class="feuer-einsatz-status is-off">' . esc_html__( 'widerrufen', 'feuer-einsatz' ) . '</span>' : '<span class="feuer-einsatz-status is-ok">' . esc_html__( 'aktiv', 'feuer-einsatz' ) . '</span>' ) . '</td>';
			echo '<td>';
			/* translators: %s: key name */
			self::action_button( 'regenerate', $id, $revoked ? __( 'Neu erzeugen und aktivieren', 'feuer-einsatz' ) : __( 'Neu erzeugen', 'feuer-einsatz' ), sprintf( __( 'Für „%s“ einen neuen Schlüssel erzeugen? Der bisherige Schlüssel funktioniert danach sofort nicht mehr.', 'feuer-einsatz' ), (string) $key['name'] ) );
			if ( ! $revoked ) {
				/* translators: %s: key name */
				self::action_button( 'revoke', $id, __( 'Widerrufen', 'feuer-einsatz' ), sprintf( __( 'Schlüssel „%s“ widerrufen? Das Programm verliert sofort den Zugang.', 'feuer-einsatz' ), (string) $key['name'] ), true );
			}
			echo '</td></tr>';
		}
		echo '</tbody></table></div></div>';
	}

	private static function subnav( string $view ): void {
		$base  = array( 'page' => Settings_Page::PAGE, 'tab' => self::TAB );
		$items = array(
			'keys' => array( __( 'Schlüssel', 'feuer-einsatz' ), add_query_arg( $base, admin_url( 'admin.php' ) ) ),
			'doku' => array( __( 'Dokumentation', 'feuer-einsatz' ), add_query_arg( $base + array( 'view' => 'doku' ), admin_url( 'admin.php' ) ) ),
		);
		$links = array();
		foreach ( $items as $key => $item ) {
			$current = $key === $view;
			$links[] = '<li><a href="' . esc_url( $item[1] ) . '"' . ( $current ? ' class="current" aria-current="page"' : '' ) . '>' . esc_html( $item[0] ) . '</a></li>';
		}
		echo '<ul class="subsubsub feuer-einsatz-api-subnav">' . implode( ' | ', $links ) . '</ul><div class="clear"></div>';
	}

	private static function action_button( string $action, string $id, string $label, string $confirm, bool $danger = false ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin:0 6px 4px 0" onsubmit="return confirm(' . esc_attr( wp_json_encode( $confirm ) ) . ');">';
		wp_nonce_field( 'feuer_einsatz_api_key_' . $action . '_' . $id );
		echo '<input type="hidden" name="action" value="feuer_einsatz_api_key_' . esc_attr( $action ) . '"><input type="hidden" name="key_id" value="' . esc_attr( $id ) . '">';
		echo '<button type="submit" class="button' . ( $danger ? ' button-link-delete' : '' ) . '">' . esc_html( $label ) . '</button></form>';
	}

	private static function notices( ?array $reveal, array $keys ): void {
		if ( isset( $_GET['api_key_error'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			$error = \FeuerEinsatz\Core\Admin_Notices::get_error( sanitize_key( wp_unslash( (string) $_GET['api_key_error'] ) ) );
			echo '<div class="notice notice-error"><p>' . esc_html( $error['messages'] ? implode( ' ', $error['messages'] ) : __( 'Die Aktion ist fehlgeschlagen.', 'feuer-einsatz' ) ) . '</p></div>';
		}
		$message = isset( $_GET['api_key_message'] ) ? sanitize_key( wp_unslash( (string) $_GET['api_key_message'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( 'revoked' === $message ) {
			echo '<div class="notice notice-success"><p>' . esc_html__( 'Der Schlüssel wurde widerrufen.', 'feuer-einsatz' ) . '</p></div>';
		}
		if ( $reveal && in_array( $message, array( 'created', 'regenerated' ), true ) ) {
			$name = (string) ( $keys[ $reveal['id'] ]['name'] ?? '' );
			echo '<div class="notice notice-success feuer-einsatz-api-key-reveal"><p><strong>';
			/* translators: %s: key name */
			echo esc_html( sprintf( __( 'Neuer API-Schlüssel für „%s“:', 'feuer-einsatz' ), $name ) );
			echo '</strong></p><p><code id="fe-api-key-value" style="font-size:1.4em;letter-spacing:.08em;padding:6px 10px;user-select:all">' . esc_html( (string) $reveal['key'] ) . '</code> ';
			echo '<button type="button" class="button" onclick="navigator.clipboard&&navigator.clipboard.writeText(document.getElementById(\'fe-api-key-value\').textContent).then(()=>{this.textContent=' . esc_attr( wp_json_encode( __( 'Kopiert', 'feuer-einsatz' ) ) ) . '})">' . esc_html__( 'Kopieren', 'feuer-einsatz' ) . '</button></p>';
			echo '<p>' . esc_html__( 'Kopieren Sie den Schlüssel jetzt in das Programm. Er wird nur dieses eine Mal angezeigt; gespeichert ist nur eine Prüfsumme. Verloren? Dann „Neu erzeugen“.', 'feuer-einsatz' ) . '</p></div>';
		} elseif ( in_array( $message, array( 'created', 'regenerated' ), true ) ) {
			echo '<div class="notice notice-info"><p>' . esc_html__( 'Der Schlüssel wurde bereits angezeigt. Aus Sicherheitsgründen erscheint er nur einmal; bei Bedarf „Neu erzeugen“.', 'feuer-einsatz' ) . '</p></div>';
		}
	}
}
