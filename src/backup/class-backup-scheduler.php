<?php
/**
 * Scheduled backups and e-mail notifications about backup and restore results.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Backup;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Backup_Scheduler {
	public const HOOK        = 'feuer_einsatz_scheduled_backup';
	public const HOOK_PROBE  = 'feuer_einsatz_restore_probe';
	public const LAST_RUN    = 'feuer_einsatz_backup_last_run';
	public const FINGERPRINT = 'feuer_einsatz_backup_fingerprint';
	public const PROBE       = 'feuer_einsatz_restore_probe';
	/** A restore test is repeated after this many days. */
	public const PROBE_DAYS  = 30;
	/** Minimum free space before an automatic backup starts. */
	private const MIN_FREE   = 20 * 1024 * 1024;

	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'run' ) );
		add_action( self::HOOK_PROBE, array( self::class, 'run_probe' ) );
		add_action( 'init', array( self::class, 'ensure_scheduled' ), 40 );
		add_action( 'update_option_' . Backup_Settings::OPTION, array( self::class, 'reschedule' ) );
		add_action( 'add_option_' . Backup_Settings::OPTION, array( self::class, 'reschedule' ) );
		add_action( 'feuer_einsatz_backup_finished', array( self::class, 'notify_backup' ), 10, 2 );
		add_action( 'feuer_einsatz_restore_finished', array( self::class, 'notify_restore' ) );
	}

	/** Timestamp of the last automatic run (created, unchanged or failed), or null. */
	public static function last_run(): ?array {
		$last = get_option( self::LAST_RUN );
		return is_array( $last ) && isset( $last['at'] ) ? $last : null;
	}

	/** When the next automatic backup is due; may lie in the past when it is overdue. */
	public static function due(): ?int {
		$last = self::last_run();
		return Backup_Schedule::next_run( Backup_Settings::all(), time(), $last ? (int) $last['at'] : null, wp_timezone() );
	}

	/**
	 * Keeps exactly one single event at the next due time. An event that WP-Cron could not run
	 * stays in the past and runs at the next cron start ("nachholen").
	 */
	public static function ensure_scheduled(): void {
		$due  = self::due();
		$next = wp_next_scheduled( self::HOOK );
		if ( null === $due ) {
			if ( $next ) {
				wp_clear_scheduled_hook( self::HOOK );
			}
			return;
		}
		$now = time();
		if ( $next && ( $due <= $now ? $next <= $now + 300 : abs( $next - $due ) < 60 ) ) {
			return;
		}
		wp_clear_scheduled_hook( self::HOOK );
		wp_schedule_single_event( max( $due, $now + 60 ), self::HOOK );
	}

	public static function reschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
		self::ensure_scheduled();
	}

	/** Cron entry point of the automatic backup. */
	public static function run(): void {
		$settings = Backup_Settings::all();
		if ( 'off' === $settings['schedule'] ) {
			return;
		}
		$result = self::perform( $settings );
		$entry  = array( 'at' => time() );
		if ( is_wp_error( $result ) ) {
			$entry += array( 'result' => 'failed', 'message' => implode( ' ', $result->get_error_messages() ) );
		} else {
			$entry += array( 'result' => $result['result'], 'file' => (string) ( $result['file'] ?? '' ) );
		}
		update_option( self::LAST_RUN, $entry, false );
		self::reschedule();
		if ( ! is_wp_error( $result ) && $settings['probe'] && self::probe_due() && ! wp_next_scheduled( self::HOOK_PROBE ) ) {
			wp_schedule_single_event( time() + 300, self::HOOK_PROBE );
		}
	}

	/**
	 * Space check, "nothing changed" check, then the verified snapshot.
	 *
	 * @return array{result:string, file?:string}|WP_Error
	 */
	public static function perform( array $settings ) {
		$items = Backup_Store::all();
		if ( is_wp_error( $items ) ) {
			do_action( 'feuer_einsatz_backup_finished', $items, 'scheduled' );
			return $items;
		}
		$space = self::space_check( $items );
		if ( is_wp_error( $space ) ) {
			do_action( 'feuer_einsatz_backup_finished', $space, 'scheduled' );
			return $space;
		}
		$fingerprint = '';
		$newest      = $items[0] ?? null;
		if ( $settings['skip_unchanged'] ) {
			$current = ( new Snapshot_Writer() )->fingerprint();
			if ( ! is_wp_error( $current ) ) {
				$fingerprint = $current;
				$stored      = get_option( self::FINGERPRINT );
				// Only skip while a verified backup exists that holds exactly this state.
				if ( is_array( $stored ) && hash_equals( (string) ( $stored['hash'] ?? '' ), $current ) && $newest && ! empty( $newest['verified'] ) && self::exists( (string) ( $stored['file'] ?? '' ), $items ) ) {
					return array( 'result' => 'unchanged', 'file' => (string) $stored['file'] );
				}
			}
		}
		$created = ( new Snapshot_Writer() )->create( 'scheduled' );
		if ( is_wp_error( $created ) ) {
			return $created;
		}
		if ( '' !== $fingerprint ) {
			update_option( self::FINGERPRINT, array( 'hash' => $fingerprint, 'file' => (string) $created['file'] ), false );
		} else {
			delete_option( self::FINGERPRINT );
		}
		do_action( 'feuer_einsatz_scheduled_backup_created', $created );
		return array( 'result' => 'created', 'file' => (string) $created['file'] );
	}

	private static function exists( string $file, array $items ): bool {
		foreach ( $items as $item ) {
			if ( $file === (string) ( $item['file'] ?? '' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Refuses to start when the free space is less than twice the last backup (at least 20 MB).
	 *
	 * @return true|WP_Error
	 */
	public static function space_check( array $items ) {
		$dir = Backup_Store::directory( 'backups' );
		if ( is_wp_error( $dir ) ) {
			return $dir;
		}
		$free = function_exists( 'disk_free_space' ) ? @disk_free_space( $dir ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( false === $free ) {
			return true; // Not measurable on this host; the backup itself reports a full disk.
		}
		$need = max( self::MIN_FREE, 2 * (int) ( $items[0]['size'] ?? 0 ) );
		if ( $free < $need ) {
			return new WP_Error( 'feuer_einsatz_backup_space', sprintf( /* translators: 1: free space, 2: needed space */ __( 'Zu wenig freier Speicherplatz für die Sicherung: %1$s frei, mindestens %2$s nötig. Löschen Sie alte Sicherungen oder vergrößern Sie den Speicher.', 'feuer-einsatz' ), size_format( (int) $free ), size_format( $need ) ) );
		}
		return true;
	}

	public static function probe_due(): bool {
		$probe = get_option( self::PROBE );
		return ! is_array( $probe ) || empty( $probe['ok'] ) || (int) ( $probe['at'] ?? 0 ) < time() - self::PROBE_DAYS * DAY_IN_SECONDS;
	}

	/**
	 * "Probe-Wiederherstellung": reads the newest backup completely (checksums) and builds a
	 * restore plan against this site without writing anything.
	 *
	 * @return array<string, mixed> Stored result.
	 */
	public static function run_probe(): array {
		$items = Backup_Store::all();
		$entry = array( 'at' => time(), 'ok' => false, 'file' => '', 'message' => '' );
		if ( is_wp_error( $items ) || ! $items ) {
			$entry['message'] = is_wp_error( $items ) ? $items->get_error_message() : __( 'Es gibt noch keine Sicherung.', 'feuer-einsatz' );
		} else {
			$file          = (string) $items[0]['file'];
			$entry['file'] = $file;
			$plan          = ( new Restore_Engine() )->plan( $file );
			if ( is_wp_error( $plan ) ) {
				$entry['message'] = implode( ' ', $plan->get_error_messages() );
			} elseif ( ! empty( $plan['conflicts'] ) ) {
				$entry['message'] = implode( ' ', (array) $plan['conflicts'] );
			} else {
				$rows = 0;
				foreach ( (array) $plan['summary'] as $table ) {
					$rows += (int) $table['insert'] + (int) $table['update'] + (int) $table['delete'] + (int) $table['unchanged'];
				}
				$entry['ok']      = true;
				$entry['message'] = sprintf( /* translators: %s: number of records */ __( 'Die Sicherung ist lesbar und passt zu dieser Website (%s Datensätze geprüft).', 'feuer-einsatz' ), number_format_i18n( $rows ) );
			}
		}
		update_option( self::PROBE, $entry, false );
		if ( ! $entry['ok'] ) {
			self::mail( __( 'Probe-Wiederherstellung fehlgeschlagen', 'feuer-einsatz' ), sprintf( /* translators: 1: file, 2: reason */ __( "Die monatliche Probe-Wiederherstellung der Sicherung %1\$s ist fehlgeschlagen. Es wurde nichts verändert.\n\nUrsache: %2\$s\n\nÖffnen Sie im Dashboard: Einsatzberichte → Sicherung.", 'feuer-einsatz' ), '' !== $entry['file'] ? $entry['file'] : '—', $entry['message'] ) );
		}
		return $entry;
	}

	/** @param array|WP_Error $result */
	public static function notify_backup( $result, string $reason ): void {
		if ( is_wp_error( $result ) ) {
			update_option( 'feuer_einsatz_last_backup_error', array( 'at' => gmdate( 'Y-m-d H:i:s' ), 'reason' => $reason, 'message' => $result->get_error_message() ), false );
			self::mail(
				__( 'Sicherung der Einsatzberichte fehlgeschlagen', 'feuer-einsatz' ),
				sprintf( __( "Die Sicherung (%1\$s) auf %2\$s ist fehlgeschlagen.\n\nUrsache: %3\$s\n\nÖffnen Sie im Dashboard: Einsatzberichte → Sicherung.", 'feuer-einsatz' ), Backup_Admin::reason_label( $reason ), home_url( '/' ), implode( ' ', $result->get_error_messages() ) )
			);
			return;
		}
		delete_option( 'feuer_einsatz_last_backup_error' );
		if ( Backup_Settings::get( 'notify_success' ) && in_array( $reason, array( 'scheduled', 'pre-update' ), true ) ) {
			self::mail( __( 'Sicherung der Einsatzberichte erstellt', 'feuer-einsatz' ), sprintf( __( "Die Sicherung %1\$s wurde erstellt und geprüft (%2\$s).", 'feuer-einsatz' ), (string) $result['file'], size_format( (int) $result['size'] ) ) );
		}
	}

	/** @param array|WP_Error $result */
	public static function notify_restore( $result ): void {
		if ( is_wp_error( $result ) ) {
			self::mail( __( 'Wiederherstellung der Einsatzberichte fehlgeschlagen', 'feuer-einsatz' ), implode( "\n", $result->get_error_messages() ) );
			return;
		}
		self::mail( __( 'Einsatzberichte wurden wiederhergestellt', 'feuer-einsatz' ), sprintf( __( "Aus der Sicherung %1\$s wurde wiederhergestellt. Kontrolle: %2\$s\nVorheriger Stand: %3\$s", 'feuer-einsatz' ), (string) $result['snapshot'], (string) $result['verification'], (string) $result['safety_snapshot'] ) );
	}

	public static function mail( string $subject, string $body ): void {
		$to = Backup_Settings::get( 'notify_email' ) ?: get_option( 'admin_email' );
		if ( is_email( $to ) ) {
			wp_mail( $to, '[' . wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) . '] ' . $subject, $body . "\n\n-- \n" . \FeuerEinsatz\Core\Author_Info::credit_line() );
		}
	}

	/** Admin notice when the last backup failed. */
	public static function admin_notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$error = get_option( 'feuer_einsatz_last_backup_error' );
		if ( is_array( $error ) ) {
			echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Einsatzberichte: Die letzte Sicherung ist fehlgeschlagen.', 'feuer-einsatz' ) . '</strong> ' . esc_html( (string) $error['message'] ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=' . Backup_Admin::PAGE ) ) . '">' . esc_html__( 'Zur Sicherung', 'feuer-einsatz' ) . '</a></p></div>';
		}
	}
}
