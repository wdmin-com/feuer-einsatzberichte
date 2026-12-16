<?php
/**
 * Proves that scheduled tasks really run: every cron start of the plugin leaves a time stamp.
 * Without it the plugin cannot tell "WP-Cron is configured" from "WP-Cron works".
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Cron_Heartbeat {
	public const OPTION     = 'feuer_einsatz_cron_heartbeat';
	public const FIRST_SEEN = 'feuer_einsatz_first_seen';
	/** The job queue runs every five minutes; after this long without a beat cron is considered stopped. */
	public const STALE      = 45 * 60;

	public static function register(): void {
		// Priority 0: before the job itself, so even a failing job proves that cron started.
		add_action( \FeuerEinsatz\Jobs\Job_Runner::HOOK, array( self::class, 'beat' ), 0 );
		add_action( \FeuerEinsatz\Backup\Backup_Scheduler::HOOK, array( self::class, 'beat' ), 0 );
		add_action( Advisor::DAILY, array( self::class, 'beat' ), 0 );
		add_action( 'admin_init', array( self::class, 'remember_first_seen' ) );
	}

	/** Start of the observation window: before it ends, a missing heartbeat is not yet an error. */
	public static function remember_first_seen(): void {
		if ( false === get_option( self::FIRST_SEEN ) ) {
			add_option( self::FIRST_SEEN, time(), '', false );
		}
	}

	public static function beat(): void {
		$last = (int) get_option( self::OPTION, 0 );
		if ( time() - $last >= 60 ) {
			update_option( self::OPTION, time(), false );
		}
	}

	public static function last(): int {
		return (int) get_option( self::OPTION, 0 );
	}

	/**
	 * @return array{state: string, age: int|null} state: ok | waiting (too early to say) | stale | never
	 */
	public static function status( ?int $now = null ): array {
		$now   = $now ?? time();
		$last  = self::last();
		$first = (int) get_option( self::FIRST_SEEN, $now );
		if ( $last > 0 ) {
			$age = $now - $last;
			return array( 'state' => $age <= self::STALE ? 'ok' : 'stale', 'age' => $age );
		}
		return array( 'state' => $now - $first <= self::STALE ? 'waiting' : 'never', 'age' => null );
	}
}
