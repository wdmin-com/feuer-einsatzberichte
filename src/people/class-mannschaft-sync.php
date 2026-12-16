<?php
/**
 * Keeps a resilient local participant snapshot in step with Mannschaft.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\People;

use WP_Post;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Responds to profile updates without changing old report assignments.
 */
final class Mannschaft_Sync {
	public const RECONCILE_HOOK = 'feuer_einsatz_mannschaft_reconcile';

	private const ERROR_OPTION = 'feuer_einsatz_mannschaft_sync_error';
	private const CURSOR_OPTION = 'feuer_einsatz_mannschaft_sync_cursor';
	private const BATCH_SIZE    = 50;

	/**
	 * Copies the profile after Mannschaft has saved its own post meta.
	 *
	 * @param int     $post_id Profile ID.
	 * @param WP_Post $post Saved post.
	 * @param bool    $update Whether the post existed before.
	 * @return void
	 */
	public static function on_save( int $post_id, WP_Post $post, bool $update ): void {
		unset( $update );

		if ( 'feuer_mannschaft' !== $post->post_type || 'auto-draft' === $post->post_status || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}

		self::sync_one( $post_id );
	}

	/**
	 * Schedules an initial or continuing scan of existing profiles.
	 *
	 * @return void
	 */
	public static function ensure_scheduled(): void {
		if ( ! wp_doing_cron() && Mannschaft_Reader::is_available() && ! wp_next_scheduled( self::RECONCILE_HOOK ) ) {
			self::schedule_after( MINUTE_IN_SECONDS );
		}
	}

	/**
	 * Reconciles a bounded batch and remembers the last successful source ID.
	 *
	 * @return void
	 */
	public static function reconcile_batch(): void {
		global $wpdb;

		if ( ! Mannschaft_Reader::is_available() ) {
			return;
		}

		$cursor = absint( get_option( self::CURSOR_OPTION, 0 ) );
		$ids    = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND ID > %d AND post_status NOT IN (%s, %s) ORDER BY ID ASC LIMIT %d",
				'feuer_mannschaft',
				$cursor,
				'trash',
				'auto-draft',
				self::BATCH_SIZE
			)
		);

		if ( '' !== $wpdb->last_error || ! is_array( $ids ) ) {
			self::record_error(
				'feuer_einsatz_mannschaft_query_failed',
				0,
				__( 'Der Abgleich konnte die Mannschaftsprofile nicht aus der WordPress-Datenbank lesen. Der Abgleich wird in fünf Minuten erneut versucht. Bleibt der Fehler bestehen, prüfen Sie die WordPress-Datenbank und das Serverprotokoll.', 'feuer-einsatz' )
			);
			self::schedule_after( 5 * MINUTE_IN_SECONDS );
			return;
		}

		foreach ( $ids as $id ) {
			$source_id = absint( $id );
			$result    = self::sync_one( $source_id );

			if ( is_wp_error( $result ) ) {
				self::schedule_after( 5 * MINUTE_IN_SECONDS );
				return;
			}

			update_option( self::CURSOR_OPTION, $source_id, false );
		}

		if ( self::BATCH_SIZE === count( $ids ) ) {
			self::schedule_after( MINUTE_IN_SECONDS );
			return;
		}

		update_option( self::CURSOR_OPTION, 0, false );
		self::schedule_after( HOUR_IN_SECONDS );
	}

	/**
	 * Refreshes one local snapshot from the current Mannschaft profile.
	 *
	 * @param int $post_id External profile ID.
	 * @return int|WP_Error Local participant ID or failure.
	 */
	public static function sync_one( int $post_id ) {
		if ( \FeuerEinsatz\Privacy\Erasure_Log::is_blocked( 'mannschaft', $post_id ) ) {
			return 0; // Erased on request: the profile must not be copied in again.
		}

		$profile = Mannschaft_Reader::read( $post_id );

		if ( is_wp_error( $profile ) ) {
			self::record_error( $profile->get_error_code(), $post_id, $profile->get_error_message() );
			return $profile;
		}

		$result = ( new People_Repository() )->upsert_mannschaft( $profile );

		if ( is_wp_error( $result ) ) {
			self::record_error( $result->get_error_code(), $post_id, $result->get_error_message() );
			return $result;
		}

		$error = get_option( self::ERROR_OPTION, array() );
		if ( is_array( $error ) && ( 0 === (int) ( $error['source_id'] ?? 0 ) || $post_id === (int) ( $error['source_id'] ?? 0 ) ) ) {
			delete_option( self::ERROR_OPTION );
		}

		return $result;
	}

	/**
	 * Keeps the local record when Mannschaft deletes a profile.
	 *
	 * @param int $post_id Post being deleted.
	 * @return void
	 */
	public static function before_delete( int $post_id ): void {
		if ( 'feuer_mannschaft' === get_post_type( $post_id ) ) {
			$result = ( new People_Repository() )->mark_mannschaft_missing( $post_id );
			if ( is_wp_error( $result ) ) {
				self::record_error( $result->get_error_code(), $post_id, $result->get_error_message() );
			}
		}
	}

	/**
	 * Shows an unresolved synchronization error on every admin screen.
	 *
	 * @return void
	 */
	public static function render_admin_error(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$error = get_option( self::ERROR_OPTION, array() );
		if ( ! is_array( $error ) || ( empty( $error['message'] ) && empty( $error['code'] ) ) ) {
			return;
		}

		$message     = ! empty( $error['message'] )
			? (string) $error['message']
			: __( 'Ein früherer Plugin-Stand hat nur eine Fehlerkennung gespeichert und keine Beschreibung. Speichern Sie das betroffene Mannschaft-Profil erneut, um den Abgleich neu auszuführen und eine vollständige Fehlermeldung zu erhalten.', 'feuer-einsatz' );
		$occurred_at = isset( $error['time'] ) ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $error['time'] ) : __( 'unbekannt', 'feuer-einsatz' );
		echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Die Synchronisierung mit Feuer-Mannschaft ist fehlgeschlagen.', 'feuer-einsatz' ) . '</strong></p>';
		echo '<p>' . esc_html( $message ) . '</p>';
		if ( ! empty( $error['code'] ) ) {
			echo '<p>' . esc_html__( 'Fehlerkennung:', 'feuer-einsatz' ) . ' <code>' . esc_html( (string) $error['code'] ) . '</code></p>';
		}
		if ( ! empty( $error['source_id'] ) ) {
			echo '<p>' . esc_html__( 'Mannschaft-Profil-ID:', 'feuer-einsatz' ) . ' ' . esc_html( (string) absint( $error['source_id'] ) ) . '</p>';
		}
		echo '<p>' . esc_html( sprintf( /* translators: %s: date and time of error */ __( 'Zeitpunkt: %s. Der nächste automatische Abgleich versucht, den Fehler erneut zu beheben.', 'feuer-einsatz' ), $occurred_at ) ) . '</p></div>';
	}

	/**
	 * Stores a full, human-readable error and time, never profile fields.
	 *
	 * @param string $code Error code.
	 * @param string $message Full human-readable description.
	 * @return void
	 */
	private static function record_error( string $code, int $source_id, string $message ): void {
		$message = sanitize_text_field( $message );
		if ( '' === $message ) {
			$message = __( 'Der Profilabgleich ist fehlgeschlagen. Es wurde keine weitere Fehlerbeschreibung bereitgestellt.', 'feuer-einsatz' );
		}
		update_option(
			self::ERROR_OPTION,
			array(
				'code'      => sanitize_key( $code ),
				'message'   => sanitize_text_field( $message ),
				'time'      => time(),
				'source_id' => absint( $source_id ),
			),
			false
		);
	}

	/**
	 * Avoids duplicate scheduled scans.
	 *
	 * @param int $delay Delay in seconds.
	 * @return void
	 */
	private static function schedule_after( int $delay ): void {
		if ( ! wp_next_scheduled( self::RECONCILE_HOOK ) ) {
			wp_schedule_single_event( time() + $delay, self::RECONCILE_HOOK );
		}
	}
}
