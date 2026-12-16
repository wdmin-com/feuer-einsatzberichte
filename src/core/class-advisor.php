<?php
/**
 * "Hinweise": the plugin looks at its own data and the system once a day, notices what needs
 * attention and proposes one concrete action. Rules are deterministic and need no AI.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Core;

use FeuerEinsatz\Admin\System_Checks;
use FeuerEinsatz\Backup\Backup_Scheduler;
use FeuerEinsatz\Backup\Backup_Store;
use FeuerEinsatz\Infrastructure\Schema;
use FeuerEinsatz\Reports\Category_Taxonomy;
use FeuerEinsatz\Reports\Report_Type;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Advisor {
	public const DAILY    = 'feuer_einsatz_advisor_daily';
	public const WEEKLY   = 'feuer_einsatz_weekly_digest';
	public const SETTINGS = 'feuer_einsatz_advisor_settings';
	public const CACHE    = 'feuer_einsatz_hints_cache';
	public const STATE    = 'feuer_einsatz_hints_state';
	public const DIGEST   = 'feuer_einsatz_digest_last';
	private const LIST_PAGE = 'feuer-einsatzberichte';
	/** Cached hints are recomputed when an admin opens the overview and they are older than this. */
	private const FRESH    = 15 * 60;

	public static function register(): void {
		add_action( self::DAILY, array( self::class, 'run_daily' ) );
		add_action( self::WEEKLY, array( self::class, 'send_digest' ) );
		add_action( 'init', array( self::class, 'ensure_scheduled' ), 45 );
		add_action( 'admin_bar_menu', array( self::class, 'admin_bar' ), 90 );
		add_action( 'admin_post_feuer_einsatz_hint', array( self::class, 'handle_hint' ) );
		add_filter( 'site_status_tests', array( self::class, 'site_health_tests' ) );
		// Anything that changes what the rules see makes the cached hints stale.
		foreach ( array( 'feuer_einsatz_backup_finished', 'save_post_' . Report_Type::NAME, 'feuer_einsatz_restore_finished', 'update_option_feuer_einsatz_setup_state', 'update_option_feuer_einsatz_backup_settings' ) as $hook ) {
			add_action( $hook, array( self::class, 'invalidate' ) );
		}
	}

	/* --- Settings ------------------------------------------------------- */

	public static function defaults(): array {
		return array( 'stale_days' => 5, 'digest' => 'weekly', 'digest_email' => '', 'digest_weekday' => 1 );
	}

	public static function settings(): array {
		$saved = get_option( self::SETTINGS, array() );
		return self::sanitize( is_array( $saved ) ? $saved : array() );
	}

	public static function sanitize( $input ): array {
		$input = is_array( $input ) ? $input : array();
		$d     = self::defaults();
		$email = isset( $input['digest_email'] ) ? sanitize_email( (string) $input['digest_email'] ) : '';
		return array(
			'stale_days'     => isset( $input['stale_days'] ) && is_numeric( $input['stale_days'] ) ? min( 60, max( 1, (int) $input['stale_days'] ) ) : $d['stale_days'],
			'digest'         => isset( $input['digest'] ) && 'off' === $input['digest'] ? 'off' : 'weekly',
			'digest_email'   => '' !== $email && is_email( $email ) ? $email : '',
			'digest_weekday' => isset( $input['digest_weekday'] ) && is_numeric( $input['digest_weekday'] ) ? min( 7, max( 1, (int) $input['digest_weekday'] ) ) : $d['digest_weekday'],
		);
	}

	public static function ensure_scheduled(): void {
		if ( ! wp_next_scheduled( self::DAILY ) ) {
			$start = ( new \DateTimeImmutable( 'tomorrow 06:00', wp_timezone() ) )->getTimestamp();
			wp_schedule_event( $start, 'daily', self::DAILY );
		}
		$s = self::settings();
		if ( 'off' === $s['digest'] ) {
			wp_clear_scheduled_hook( self::WEEKLY );
		} elseif ( ! wp_next_scheduled( self::WEEKLY ) ) {
			$now   = new \DateTimeImmutable( 'now', wp_timezone() );
			$diff  = ( $s['digest_weekday'] - (int) $now->format( 'N' ) + 7 ) % 7;
			$start = $now->setTime( 7, 0 )->modify( '+' . $diff . ' days' );
			$start = $start > $now ? $start : $start->modify( '+7 days' );
			wp_schedule_event( $start->getTimestamp(), 'weekly', self::WEEKLY );
		}
	}

	/* --- Computing hints ------------------------------------------------- */

	public static function run_daily(): void {
		self::refresh();
	}

	/**
	 * All current hints, computed fresh and cached.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function refresh(): array {
		$hints = array();
		foreach ( array( 'system_hints', 'setup_hint', 'backup_hints', 'remote_hints', 'incomplete_hint', 'stale_hint', 'duplicate_hint', 'alt_text_hint', 'year_end_hint' ) as $rule ) {
			try {
				foreach ( self::$rule() as $hint ) {
					$hints[] = $hint + array( 'audience' => 'admin', 'details' => array(), 'actions' => array() );
				}
			} catch ( \Throwable $e ) {
				// A broken rule must never hide the others or break the dashboard.
				$hints[] = self::hint( 'rule_' . $rule, 'warning', __( 'Eine Prüfung konnte nicht ausgeführt werden', 'feuer-einsatz' ), $e->getMessage(), $e->getMessage() );
			}
		}
		$order = array( 'error' => 0, 'warning' => 1, 'info' => 2 );
		usort( $hints, static fn( $a, $b ) => ( $order[ $a['severity'] ] ?? 3 ) <=> ( $order[ $b['severity'] ] ?? 3 ) );
		update_option( self::CACHE, array( 'at' => time(), 'hints' => $hints ), false );
		return $hints;
	}

	public static function invalidate(): void {
		delete_option( self::CACHE );
	}

	/** Cached hints; recomputed when older than $max_age seconds (0: never recompute). */
	public static function cached( int $max_age = 0 ): array {
		$cache = get_option( self::CACHE );
		if ( ! is_array( $cache ) || ! isset( $cache['hints'] ) || ( $max_age > 0 && (int) $cache['at'] < time() - $max_age ) ) {
			return $max_age > 0 ? self::refresh() : array();
		}
		return (array) $cache['hints'];
	}

	/**
	 * Hints the current user may see and has not hidden.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function visible( ?array $hints = null, bool $include_hidden = false ): array {
		$hints    = $hints ?? self::cached();
		$is_admin = current_user_can( 'manage_options' );
		$state    = self::state();
		$out      = array();
		foreach ( $hints as $hint ) {
			if ( 'admin' === $hint['audience'] && ! $is_admin ) {
				continue;
			}
			$hidden = self::is_hidden( $hint, $state );
			if ( $hidden && ! $include_hidden ) {
				continue;
			}
			$hint['hidden'] = $hidden;
			$out[] = $hint;
		}
		return $out;
	}

	private static function state(): array {
		$state = get_option( self::STATE, array() );
		return is_array( $state ) ? $state : array();
	}

	/** Hidden until the snooze ends, or until the hint's content changes (new signature). */
	public static function is_hidden( array $hint, array $state ): bool {
		$entry = $state[ $hint['id'] ] ?? null;
		if ( ! is_array( $entry ) || ( $entry['sig'] ?? '' ) !== $hint['sig'] ) {
			return false;
		}
		$until = (int) ( $entry['until'] ?? 0 );
		return 0 === $until || $until > time();
	}

	/** @param array<int, array{0:string,1:string}> $details  @param array<int, array<string, string>> $actions */
	private static function hint( string $id, string $severity, string $title, string $text, string $sig, array $actions = array(), array $details = array(), string $audience = 'admin' ): array {
		return array( 'id' => $id, 'severity' => $severity, 'title' => $title, 'text' => $text, 'sig' => md5( $sig ), 'actions' => $actions, 'details' => $details, 'audience' => $audience );
	}

	private static function link( string $label, string $url ): array {
		return array( 'label' => $label, 'url' => $url );
	}

	private static function edit_url( int $id ): string {
		return add_query_arg( array( 'page' => self::LIST_PAGE, 'report_id' => $id ), admin_url( 'admin.php' ) );
	}

	/** System checks that need attention become hints, so there is one place to look. */
	private static function system_hints(): array {
		$out = array();
		foreach ( System_Checks::problems() as $key => $check ) {
			$severity = System_Checks::ERROR === $check['state'] ? 'error' : 'warning';
			$actions  = '' !== $check['url'] ? array( self::link( '' !== $check['action'] ? $check['action'] : __( 'Öffnen', 'feuer-einsatz' ), $check['url'] ) ) : array();
			// The date inside the text changes daily; the signature keeps only the kind of problem.
			$out[] = self::hint( 'system_' . $key, $severity, $check['label'], $check['text'], $key . $check['state'], $actions );
		}
		return $out;
	}

	private static function setup_hint(): array {
		if ( ! class_exists( \FeuerEinsatz\Admin\Setup_Wizard::class ) ) {
			return array();
		}
		$summary = \FeuerEinsatz\Admin\Setup_Wizard::summary();
		if ( $summary['open'] <= 0 ) {
			return array();
		}
		return array( self::hint( 'setup', $summary['errors'] > 0 ? 'warning' : 'info', __( 'Einrichtung noch nicht vollständig', 'feuer-einsatz' ), sprintf( /* translators: 1: done steps, 2: all steps */ __( '%1$d von %2$d Schritten sind erledigt. Die Seite „Einrichtung“ zeigt, was noch fehlt.', 'feuer-einsatz' ), $summary['done'], $summary['total'] ), (string) $summary['open'], array( self::link( __( 'Einrichtung öffnen', 'feuer-einsatz' ), \FeuerEinsatz\Admin\Setup_Wizard::url() ) ) ) );
	}

	private static function backup_hints(): array {
		$out = array();
		$run = Backup_Scheduler::last_run();
		if ( $run && 'failed' === ( $run['result'] ?? '' ) ) {
			$out[] = self::hint( 'backup_failed', 'error', __( 'Die letzte automatische Sicherung ist fehlgeschlagen', 'feuer-einsatz' ), (string) ( $run['message'] ?? '' ), 'failed' . (int) $run['at'], array( self::link( __( 'Jetzt sichern', 'feuer-einsatz' ), admin_url( 'admin.php?page=feuer-einsatz-backup' ) ) ) );
		}
		$probe = get_option( Backup_Scheduler::PROBE );
		if ( is_array( $probe ) && empty( $probe['ok'] ) ) {
			$out[] = self::hint( 'probe_failed', 'error', __( 'Probe-Wiederherstellung fehlgeschlagen', 'feuer-einsatz' ), (string) $probe['message'], 'probe' . (int) $probe['at'], array( self::link( __( 'Sicherung öffnen', 'feuer-einsatz' ), admin_url( 'admin.php?page=feuer-einsatz-backup' ) ) ) );
		} elseif ( \FeuerEinsatz\Backup\Backup_Settings::get( 'probe' ) && ( ! is_array( $probe ) || (int) $probe['at'] < time() - ( Backup_Scheduler::PROBE_DAYS + 15 ) * DAY_IN_SECONDS ) ) {
			$items = Backup_Store::all();
			if ( ! is_wp_error( $items ) && $items ) {
				$out[] = self::hint( 'probe_due', 'info', __( 'Sicherung testweise einlesen?', 'feuer-einsatz' ), __( 'Eine Sicherung ist erst dann verlässlich, wenn sie sich wiederherstellen lässt. Die Probe prüft die neueste Sicherung und ändert nichts.', 'feuer-einsatz' ), 'probe_due', array( self::link( __( 'Probe starten', 'feuer-einsatz' ), admin_url( 'admin.php?page=feuer-einsatz-backup' ) ) ) );
			}
		}
		$items = Backup_Store::all();
		if ( ! is_wp_error( $items ) && $items ) {
			$dir  = Backup_Store::directory( 'backups' );
			$free = is_string( $dir ) && function_exists( 'disk_free_space' ) ? @disk_free_space( $dir ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors
			$size = max( 1, (int) $items[0]['size'] );
			if ( false !== $free && $free < 5 * $size ) {
				$out[] = self::hint( 'backup_space', $free < 2 * $size ? 'error' : 'warning', __( 'Speicherplatz für Sicherungen wird knapp', 'feuer-einsatz' ), sprintf( /* translators: 1: free space, 2: count */ __( 'Noch %1$s frei, das reicht für etwa %2$d weitere Sicherungen. Weniger Sicherungen aufbewahren oder Speicher vergrößern.', 'feuer-einsatz' ), size_format( (int) $free ), (int) floor( $free / $size ) ), 'space' . (int) floor( $free / $size ), array( self::link( __( 'Aufbewahrung einstellen', 'feuer-einsatz' ), System_Checks::settings_url( 'archives' ) ) ) );
			}
		}
		return $out;
	}

	/** The newest log entry of each external target; a failure becomes a hint. */
	private static function remote_hints(): array {
		if ( ! class_exists( \FeuerEinsatz\Remote\Remote_Sync::class ) ) {
			return array();
		}
		$log  = get_option( \FeuerEinsatz\Remote\Remote_Sync::LOG, array() );
		$seen = array();
		$out  = array();
		foreach ( is_array( $log ) ? $log : array() as $entry ) {
			$target = (string) ( $entry['target'] ?? '' );
			if ( isset( $seen[ $target ] ) ) {
				continue;
			}
			$seen[ $target ] = true;
			if ( empty( $entry['ok'] ) ) {
				$out[] = self::hint( 'remote_' . sanitize_key( $target ), 'warning', sprintf( /* translators: %s: target such as FTP */ __( 'Externe Kopie (%s) fehlgeschlagen', 'feuer-einsatz' ), '-' === $target ? __( 'Vorbereitung', 'feuer-einsatz' ) : $target ), (string) ( $entry['what'] ?? '' ) . ': ' . (string) ( $entry['message'] ?? '' ), $target . (string) ( $entry['at'] ?? '' ), array( self::link( __( 'Integrationen öffnen', 'feuer-einsatz' ), System_Checks::settings_url( 'integration' ) ) ) );
			}
		}
		return $out;
	}

	/** Published reports that are missing date, category or participants. */
	private static function incomplete_hint(): array {
		global $wpdb;
		$type    = Report_Type::NAME;
		$tax     = Category_Taxonomy::NAME;
		$assign  = Schema::table_names()['assignments'];
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names from the schema.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, p.post_title,
					( SELECT COUNT(*) FROM {$wpdb->term_relationships} tr JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id = p.ID AND tt.taxonomy = %s ) AS cats,
					( SELECT COUNT(*) FROM {$assign} a WHERE a.report_id = p.ID ) AS people,
					( SELECT m.meta_value FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = '_feuer_einsatz_event_date' LIMIT 1 ) AS event_date
				FROM {$wpdb->posts} p WHERE p.post_type = %s AND p.post_status = 'publish' ORDER BY p.post_date DESC LIMIT 500",
				$tax,
				$type
			),
			ARRAY_A
		);
		// phpcs:enable
		$missing = array();
		foreach ( (array) $rows as $row ) {
			$what = array();
			if ( '' === (string) $row['event_date'] ) {
				$what[] = __( 'Datum', 'feuer-einsatz' );
			}
			if ( 0 === (int) $row['cats'] ) {
				$what[] = __( 'Kategorie', 'feuer-einsatz' );
			}
			if ( 0 === (int) $row['people'] ) {
				$what[] = __( 'Teilnehmer', 'feuer-einsatz' );
			}
			if ( $what ) {
				$missing[] = array( (int) $row['ID'], ( '' !== $row['post_title'] ? $row['post_title'] : __( '(ohne Titel)', 'feuer-einsatz' ) ) . ' – ' . __( 'es fehlt:', 'feuer-einsatz' ) . ' ' . implode( ', ', $what ) );
			}
		}
		if ( ! $missing ) {
			return array();
		}
		$details = array_map( static fn( $m ) => array( $m[1], self::edit_url( $m[0] ) ), array_slice( $missing, 0, 10 ) );
		return array( self::hint( 'incomplete', 'warning', sprintf( /* translators: %d: count */ _n( '%d veröffentlichter Einsatz ist unvollständig', '%d veröffentlichte Einsätze sind unvollständig', count( $missing ), 'feuer-einsatz' ), count( $missing ) ), __( 'Vollständige Einsätze machen Statistik und Jahresbericht verlässlich.', 'feuer-einsatz' ), implode( ',', array_column( $missing, 0 ) ), array(), $details, 'editor' ) );
	}

	/** Drafts and reports waiting for review that nobody touched for a while. */
	private static function stale_hint(): array {
		$days  = (int) self::settings()['stale_days'];
		$query = new \WP_Query(
			array(
				'post_type'      => Report_Type::NAME,
				'post_status'    => array( 'draft', 'pending' ),
				'posts_per_page' => 50,
				'orderby'        => 'modified',
				'order'          => 'ASC',
				'no_found_rows'  => true,
				'date_query'     => array( array( 'column' => 'post_modified_gmt', 'before' => gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ) ),
			)
		);
		if ( ! $query->posts ) {
			return array();
		}
		$details = array();
		foreach ( array_slice( $query->posts, 0, 10 ) as $post ) {
			$age       = (int) floor( ( time() - (int) strtotime( $post->post_modified_gmt . ' UTC' ) ) / DAY_IN_SECONDS );
			$state     = 'pending' === $post->post_status ? __( 'wartet auf Prüfung', 'feuer-einsatz' ) : __( 'Entwurf', 'feuer-einsatz' );
			$details[] = array( sprintf( /* translators: 1: title, 2: state, 3: days */ __( '%1$s (%2$s, seit %3$d Tagen unverändert)', 'feuer-einsatz' ), '' !== $post->post_title ? $post->post_title : __( '(ohne Titel)', 'feuer-einsatz' ), $state, $age ), self::edit_url( (int) $post->ID ) );
		}
		$count = count( $query->posts );
		return array( self::hint( 'stale', 'warning', sprintf( /* translators: 1: count, 2: days */ _n( '%1$d Einsatz liegt seit über %2$d Tagen unbearbeitet', '%1$d Einsätze liegen seit über %2$d Tagen unbearbeitet', $count, 'feuer-einsatz' ), $count, $days ), __( 'Jetzt prüfen und veröffentlichen oder verwerfen?', 'feuer-einsatz' ), implode( ',', wp_list_pluck( $query->posts, 'ID' ) ), array(), $details, 'editor' ) );
	}

	/**
	 * Two reports on the same day in the same street (and within an hour, when times are known).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function duplicate_hint(): array {
		$query = new \WP_Query(
			array(
				'post_type'      => Report_Type::NAME,
				'post_status'    => array( 'publish', 'pending', 'draft', 'private', 'future' ),
				'posts_per_page' => 400,
				'orderby'        => 'date',
				'order'          => 'DESC',
				'no_found_rows'  => true,
				'fields'         => 'ids',
			)
		);
		$rows = array();
		update_meta_cache( 'post', array_map( 'intval', $query->posts ) ); // One query instead of two per report.
		foreach ( $query->posts as $id ) {
			$place = get_post_meta( (int) $id, '_feuer_einsatz_private_place', true );
			$date  = (string) get_post_meta( (int) $id, '_feuer_einsatz_event_date', true );
			$place = is_array( $place ) ? $place : array();
			$rows[] = array( 'id' => (int) $id, 'date' => $date, 'time' => (string) ( $place['event_time'] ?? '' ), 'street' => (string) ( $place['street'] ?? '' ) );
		}
		$pairs = self::find_duplicates( $rows );
		if ( ! $pairs ) {
			return array();
		}
		$details = array();
		foreach ( array_slice( $pairs, 0, 10 ) as [ $a, $b ] ) {
			$details[] = array( sprintf( /* translators: 1: first title, 2: second title */ __( '„%1$s“ und „%2$s“', 'feuer-einsatz' ), get_the_title( $a ), get_the_title( $b ) ), self::edit_url( $b ) );
		}
		$sig = implode( ',', array_map( static fn( $p ) => $p[0] . '-' . $p[1], $pairs ) );
		return array( self::hint( 'duplicates', 'warning', sprintf( /* translators: %d: count */ _n( '%d möglicher doppelter Einsatz', '%d mögliche doppelte Einsätze', count( $pairs ), 'feuer-einsatz' ), count( $pairs ) ), __( 'Gleicher Tag, gleiche Straße und ähnliche Uhrzeit. Doppelt erfasst? Wenn nicht, den Hinweis ausblenden.', 'feuer-einsatz' ), $sig, array(), $details, 'editor' ) );
	}

	/**
	 * Pure duplicate detection, testable without WordPress.
	 *
	 * @param array<int, array{id:int, date:string, time:string, street:string}> $rows
	 * @return array<int, array{0:int, 1:int}> Pairs of report IDs.
	 */
	public static function find_duplicates( array $rows ): array {
		$groups = array();
		foreach ( $rows as $row ) {
			$street = trim( preg_replace( '/\s+/u', ' ', mb_strtolower( str_replace( array( 'straße', 'str.' ), 'str', mb_strtolower( $row['street'] ) ) ) ) );
			if ( '' === $row['date'] || '' === $street ) {
				continue;
			}
			$groups[ $row['date'] . '|' . $street ][] = $row;
		}
		$pairs = array();
		foreach ( $groups as $group ) {
			$count = count( $group );
			for ( $i = 0; $i < $count; $i++ ) {
				for ( $j = $i + 1; $j < $count; $j++ ) {
					$a = $group[ $i ];
					$b = $group[ $j ];
					if ( '' !== $a['time'] && '' !== $b['time'] && abs( self::minutes( $a['time'] ) - self::minutes( $b['time'] ) ) > 60 ) {
						continue;
					}
					$pairs[] = array( min( $a['id'], $b['id'] ), max( $a['id'], $b['id'] ) );
				}
			}
		}
		sort( $pairs );
		return $pairs;
	}

	private static function minutes( string $time ): int {
		[ $h, $m ] = array_map( 'intval', explode( ':', $time . ':0' ) );
		return $h * 60 + $m;
	}

	/** Photos of reports without alternative text (screen readers, search engines). */
	private static function alt_text_hint(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT a.ID FROM {$wpdb->posts} a JOIN {$wpdb->posts} r ON r.ID = a.post_parent AND r.post_type = %s AND r.post_status = 'publish'
				LEFT JOIN {$wpdb->postmeta} m ON m.post_id = a.ID AND m.meta_key = '_wp_attachment_image_alt'
				WHERE a.post_type = 'attachment' AND a.post_mime_type LIKE 'image/%%' AND ( m.meta_value IS NULL OR m.meta_value = '' ) LIMIT 500",
				Report_Type::NAME
			)
		);
		if ( ! $ids ) {
			return array();
		}
		$count = count( $ids );
		return array( self::hint( 'alt_text', 'info', sprintf( /* translators: %d: count */ _n( '%d Foto ohne Alternativtext', '%d Fotos ohne Alternativtext', $count, 'feuer-einsatz' ), $count ), __( 'Ein kurzer Alternativtext hilft Menschen mit Screenreader und der Suche. Er wird in der Mediathek beim Foto eingetragen.', 'feuer-einsatz' ), (string) $count, array( self::link( __( 'Mediathek öffnen', 'feuer-einsatz' ), admin_url( 'upload.php?mode=list' ) ) ), array(), 'editor' ) );
	}

	/** In January: offer the year-end backup and the statistics of the past year. */
	private static function year_end_hint(): array {
		$now = new \DateTimeImmutable( 'now', wp_timezone() );
		if ( 1 !== (int) $now->format( 'n' ) ) {
			return array();
		}
		$year  = (int) $now->format( 'Y' );
		$items = Backup_Store::all();
		if ( ! is_wp_error( $items ) ) {
			foreach ( $items as $item ) {
				if ( 'year-end' === ( $item['reason'] ?? '' ) && str_starts_with( (string) $item['created_at'], (string) $year ) ) {
					return array();
				}
			}
		}
		$previous = $year - 1;
		return array(
			self::hint(
				'year_end_' . $previous,
				'info',
				sprintf( /* translators: %d: year */ __( 'Jahresabschluss %d', 'feuer-einsatz' ), $previous ),
				__( 'Eine Jahresabschluss-Sicherung hält den Stand des abgeschlossenen Jahres dauerhaft fest; sie wird nie automatisch gelöscht. Die Statistik des Vorjahres eignet sich für den Jahresbericht.', 'feuer-einsatz' ),
				'year' . $previous,
				array(
					array( 'label' => __( 'Jahresabschluss-Sicherung anlegen', 'feuer-einsatz' ), 'post' => 'feuer_einsatz_backup_create', 'nonce' => 'feuer_einsatz_backup_create', 'fields' => array( 'reason' => 'year-end' ) ),
					self::link( sprintf( /* translators: %d: year */ __( 'Statistik %d', 'feuer-einsatz' ), $previous ), admin_url( 'admin.php?page=feuer-einsatz-statistics&year=' . $previous ) ),
				)
			),
		);
	}

	/* --- Output ---------------------------------------------------------- */

	/** The "Hinweise" block on the overview. */
	public static function render_block(): void {
		$all     = self::visible( self::cached( self::FRESH ), true );
		$visible = array_values( array_filter( $all, static fn( $h ) => empty( $h['hidden'] ) ) );
		$hidden  = count( $all ) - count( $visible );
		$show_hidden = isset( $_GET['hints'] ) && 'all' === $_GET['hints']; // phpcs:ignore WordPress.Security.NonceVerification
		$list    = $show_hidden ? $all : $visible;
		if ( isset( $_GET['fe_done'] ) && 'backup' === $_GET['fe_done'] ) { // phpcs:ignore WordPress.Security.NonceVerification
			echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Die Sicherung wurde erstellt und geprüft.', 'feuer-einsatz' ) . '</p></div>';
		}
		if ( ! $list ) {
			if ( current_user_can( 'manage_options' ) ) {
				echo '<p class="feuer-einsatz-system-ok">' . System_Checks::badge( System_Checks::OK ) . ' ' . esc_html__( 'Keine Hinweise. Daten und System sind in Ordnung.', 'feuer-einsatz' ) . ' <a href="' . esc_url( System_Checks::settings_url( 'system' ) ) . '">' . esc_html__( 'Alle Prüfungen ansehen', 'feuer-einsatz' ) . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput -- badge is escaped.
				if ( $hidden ) {
					echo ' · <a href="' . esc_url( add_query_arg( 'hints', 'all' ) ) . '">' . esc_html( sprintf( /* translators: %d: count */ _n( '%d ausgeblendeter Hinweis', '%d ausgeblendete Hinweise', $hidden, 'feuer-einsatz' ), $hidden ) ) . '</a>';
				}
				echo '</p>';
			}
			return;
		}
		echo '<section class="feuer-einsatz-section feuer-einsatz-hints" aria-labelledby="fe-hints-title"><h2 id="fe-hints-title">' . esc_html__( 'Hinweise', 'feuer-einsatz' ) . '</h2><ul class="feuer-einsatz-hint-list">';
		foreach ( $list as $hint ) {
			$badge = 'error' === $hint['severity'] ? System_Checks::ERROR : ( 'warning' === $hint['severity'] ? System_Checks::WARNING : System_Checks::OFF );
			echo '<li class="feuer-einsatz-hint feuer-einsatz-hint-' . esc_attr( $hint['severity'] ) . '">';
			echo '<p><strong>' . esc_html( $hint['title'] ) . '</strong> ' . ( 'info' === $hint['severity'] ? '' : System_Checks::badge( $badge ) ) . '<br>' . esc_html( $hint['text'] ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput -- badge is escaped.
			if ( $hint['details'] ) {
				echo '<ul class="feuer-einsatz-hint-details">';
				foreach ( $hint['details'] as [ $label, $url ] ) {
					echo '<li>' . ( '' !== $url ? '<a href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>' : esc_html( $label ) ) . '</li>';
				}
				echo '</ul>';
			}
			echo '<p class="feuer-einsatz-hint-actions">';
			foreach ( $hint['actions'] as $action ) {
				if ( isset( $action['post'] ) ) {
					echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="feuer-einsatz-inline-action"><input type="hidden" name="action" value="' . esc_attr( $action['post'] ) . '"><input type="hidden" name="return" value="' . esc_attr( admin_url( 'admin.php?page=feuer-einsatz-overview' ) ) . '">';
					foreach ( (array) ( $action['fields'] ?? array() ) as $name => $value ) {
						echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '">';
					}
					wp_nonce_field( $action['nonce'] );
					echo '<button type="submit" class="button button-primary">' . esc_html( $action['label'] ) . '</button></form> ';
				} else {
					echo '<a class="button" href="' . esc_url( $action['url'] ) . '">' . esc_html( $action['label'] ) . '</a> ';
				}
			}
			if ( ! empty( $hint['hidden'] ) ) {
				self::hint_button( $hint['id'], 'show', __( 'Wieder anzeigen', 'feuer-einsatz' ) );
			} else {
				self::hint_button( $hint['id'], 'snooze', __( 'In 7 Tagen erinnern', 'feuer-einsatz' ) );
				self::hint_button( $hint['id'], 'dismiss', __( 'Ausblenden', 'feuer-einsatz' ) );
			}
			echo '</p></li>';
		}
		echo '</ul>';
		if ( $hidden && ! $show_hidden ) {
			echo '<p class="description"><a href="' . esc_url( add_query_arg( 'hints', 'all' ) ) . '">' . esc_html( sprintf( /* translators: %d: count */ _n( '%d ausgeblendeter Hinweis', '%d ausgeblendete Hinweise', $hidden, 'feuer-einsatz' ), $hidden ) ) . '</a></p>';
		}
		echo '<p class="description">' . esc_html__( 'Ein ausgeblendeter Hinweis erscheint wieder, sobald sich an seinem Inhalt etwas ändert.', 'feuer-einsatz' ) . '</p></section>';
	}

	private static function hint_button( string $id, string $do, string $label ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="feuer-einsatz-inline-action"><input type="hidden" name="action" value="feuer_einsatz_hint"><input type="hidden" name="hint" value="' . esc_attr( $id ) . '"><input type="hidden" name="do" value="' . esc_attr( $do ) . '">';
		wp_nonce_field( 'feuer_einsatz_hint' );
		echo '<button type="submit" class="button-link">' . esc_html( $label ) . '</button></form> ';
	}

	public static function handle_hint(): void {
		if ( ! current_user_can( 'feuer_einsatz_edit_reports' ) && ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sie dürfen Hinweise nicht ändern.', 'feuer-einsatz' ), 403 );
		}
		check_admin_referer( 'feuer_einsatz_hint' );
		$id = isset( $_POST['hint'] ) ? sanitize_key( wp_unslash( (string) $_POST['hint'] ) ) : '';
		$do = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( (string) $_POST['do'] ) ) : '';
		$hints = array_column( self::visible( null, true ), null, 'id' );
		if ( isset( $hints[ $id ] ) ) {
			$state = self::state();
			if ( 'show' === $do ) {
				unset( $state[ $id ] );
			} else {
				$state[ $id ] = array( 'sig' => $hints[ $id ]['sig'], 'until' => 'snooze' === $do ? time() + 7 * DAY_IN_SECONDS : 0 );
			}
			update_option( self::STATE, $state, false );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=feuer-einsatz-overview' ) );
		exit;
	}

	/** Count in the admin bar; reads only the cache, never computes on a page view. */
	public static function admin_bar( $bar ): void {
		if ( ! is_admin_bar_showing() || ! current_user_can( 'feuer_einsatz_edit_reports' ) ) {
			return;
		}
		$visible = array_filter( self::visible(), static fn( $h ) => 'info' !== $h['severity'] );
		if ( ! $visible ) {
			return;
		}
		$count = count( $visible );
		$bar->add_node(
			array(
				'id'    => 'feuer-einsatz-hints',
				'title' => '<span class="ab-icon dashicons dashicons-warning" aria-hidden="true"></span><span class="ab-label">' . esc_html( sprintf( /* translators: %d: count */ _n( '%d Hinweis', '%d Hinweise', $count, 'feuer-einsatz' ), $count ) ) . '</span>',
				'href'  => admin_url( 'admin.php?page=feuer-einsatz-overview' ),
				'meta'  => array( 'title' => __( 'Einsatzberichte: Hinweise ansehen', 'feuer-einsatz' ) ),
			)
		);
	}

	/* --- Weekly summary ---------------------------------------------------- */

	/** @return array{to:string, subject:string, body:string}|null */
	public static function digest(): ?array {
		$s  = self::settings();
		$to = '' !== $s['digest_email'] ? $s['digest_email'] : (string) get_option( 'admin_email' );
		if ( ! is_email( $to ) ) {
			return null;
		}
		global $wpdb;
		$since    = gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS );
		$new      = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_status NOT IN ('auto-draft','trash') AND post_date_gmt >= %s", Report_Type::NAME, $since ) );
		$counts   = wp_count_posts( Report_Type::NAME );
		$hints    = array_filter( self::refresh(), static fn( $h ) => ! self::is_hidden( $h, self::state() ) );
		$backup   = System_Checks::all()['backup'];
		$lines    = array();
		$lines[]  = sprintf( /* translators: %d: count */ __( 'Neue Einsätze in den letzten 7 Tagen: %d', 'feuer-einsatz' ), $new );
		$lines[]  = sprintf( /* translators: 1: pending, 2: drafts */ __( 'Offen: %1$d warten auf Prüfung, %2$d Entwürfe', 'feuer-einsatz' ), (int) ( $counts->pending ?? 0 ), (int) ( $counts->draft ?? 0 ) );
		$lines[]  = __( 'Sicherung:', 'feuer-einsatz' ) . ' ' . $backup['text'];
		$lines[]  = '';
		if ( $hints ) {
			$lines[] = __( 'Hinweise:', 'feuer-einsatz' );
			foreach ( $hints as $hint ) {
				$lines[] = '- ' . $hint['title'] . ': ' . $hint['text'];
			}
		} else {
			$lines[] = __( 'Keine Hinweise. Daten und System sind in Ordnung.', 'feuer-einsatz' );
		}
		$lines[] = '';
		$lines[] = __( 'Übersicht:', 'feuer-einsatz' ) . ' ' . admin_url( 'admin.php?page=feuer-einsatz-overview' );
		$lines[] = __( 'Diese Wochenübersicht abbestellen: Einsatzberichte → Einstellungen → Allgemein.', 'feuer-einsatz' );
		return array(
			'to'      => $to,
			'subject' => '[' . wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) . '] ' . __( 'Wochenübersicht Einsatzberichte', 'feuer-einsatz' ),
			'body'    => implode( "\n", $lines ) . "\n\n-- \n" . Author_Info::credit_line(),
		);
	}

	public static function send_digest(): bool {
		if ( 'off' === self::settings()['digest'] ) {
			return false;
		}
		$mail = self::digest();
		$sent = $mail && wp_mail( $mail['to'], $mail['subject'], $mail['body'] );
		update_option( self::DIGEST, array( 'at' => time(), 'ok' => (bool) $sent ), false );
		return (bool) $sent;
	}

	/* --- Settings form (tab "Allgemein") ------------------------------------ */

	public static function settings_rows(): void {
		$s = self::settings();
		$o = self::SETTINGS;
		echo '<tr><th scope="row"><label for="fe-stale-days">' . esc_html__( 'Liegengebliebene Einsätze', 'feuer-einsatz' ) . '</label></th><td>' . esc_html__( 'Hinweis nach', 'feuer-einsatz' ) . ' <input type="number" class="small-text" id="fe-stale-days" min="1" max="60" name="' . esc_attr( $o ) . '[stale_days]" value="' . esc_attr( (string) $s['stale_days'] ) . '"> ' . esc_html__( 'Tagen ohne Änderung an einem Entwurf oder einem Einsatz, der auf Prüfung wartet', 'feuer-einsatz' ) . '</td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Wochenübersicht per E-Mail', 'feuer-einsatz' ) . '</th><td><input type="hidden" name="' . esc_attr( $o ) . '[digest]" value="off"><label><input type="checkbox" name="' . esc_attr( $o ) . '[digest]" value="weekly"' . checked( 'weekly', $s['digest'], false ) . '> ' . esc_html__( 'Einmal pro Woche neue Einsätze, offene Arbeit, Sicherung und Hinweise zusammenfassen', 'feuer-einsatz' ) . '</label>';
		echo '<p><label for="fe-digest-day">' . esc_html__( 'Versand am', 'feuer-einsatz' ) . '</label> <select id="fe-digest-day" name="' . esc_attr( $o ) . '[digest_weekday]">';
		for ( $d = 1; $d <= 7; $d++ ) {
			echo '<option value="' . (int) $d . '"' . selected( (int) $s['digest_weekday'], $d, false ) . '>' . esc_html( \FeuerEinsatz\Backup\Backup_Settings::weekday_label( $d ) ) . '</option>';
		}
		echo '</select> ' . esc_html__( 'um 7 Uhr', 'feuer-einsatz' ) . '</p>';
		echo '<p><label for="fe-digest-email">' . esc_html__( 'Empfänger', 'feuer-einsatz' ) . '</label> <input type="email" class="regular-text" id="fe-digest-email" name="' . esc_attr( $o ) . '[digest_email]" value="' . esc_attr( $s['digest_email'] ) . '" placeholder="' . esc_attr( (string) get_option( 'admin_email' ) ) . '"></p>';
		echo '<p class="description">' . esc_html__( 'Leer: Administrator-Adresse der Website.', 'feuer-einsatz' ) . '</p></td></tr>';
	}

	/* --- Site Health ------------------------------------------------------- */

	public static function site_health_tests( array $tests ): array {
		$tests['direct']['feuer_einsatz'] = array( 'label' => __( 'Einsatzberichte', 'feuer-einsatz' ), 'test' => array( self::class, 'site_health_result' ) );
		return $tests;
	}

	public static function site_health_result(): array {
		$problems = System_Checks::problems();
		$errors   = array_filter( $problems, static fn( $c ) => System_Checks::ERROR === $c['state'] );
		$status   = $errors ? 'critical' : ( $problems ? 'recommended' : 'good' );
		$items    = '';
		foreach ( $problems as $check ) {
			$items .= '<li><strong>' . esc_html( $check['label'] ) . ':</strong> ' . esc_html( $check['text'] ) . '</li>';
		}
		return array(
			'label'       => 'good' === $status ? __( 'Einsatzberichte: alle Prüfungen in Ordnung', 'feuer-einsatz' ) : __( 'Einsatzberichte: Einrichtung oder Betrieb prüfen', 'feuer-einsatz' ),
			'status'      => $status,
			'badge'       => array( 'label' => __( 'Einsatzberichte', 'feuer-einsatz' ), 'color' => 'good' === $status ? 'blue' : 'red' ),
			'description' => '' !== $items ? '<ul>' . $items . '</ul>' : '<p>' . esc_html__( 'Datenbank, Speicher, Sicherung und zeitgesteuerte Abläufe arbeiten.', 'feuer-einsatz' ) . '</p>',
			'actions'     => '<p><a href="' . esc_url( admin_url( 'admin.php?page=feuer-einsatz-setup' ) ) . '">' . esc_html__( 'Einrichtung prüfen', 'feuer-einsatz' ) . '</a></p>',
			'test'        => 'feuer_einsatz',
		);
	}
}
