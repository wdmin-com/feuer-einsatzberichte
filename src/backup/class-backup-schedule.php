<?php
/**
 * Calendar arithmetic of the automatic backup: "alle N Tage / Wochen / Monate".
 * Pure functions without WordPress calls, so they can be tested on their own.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Backup;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Backup_Schedule {
	public const UNITS = array( 'day', 'week', 'month' );

	/**
	 * When the next automatic backup is due.
	 *
	 * Without a previous run the first matching slot after $now is returned. With a previous run
	 * the slot N units after it is returned, even if that lies in the past: the caller runs an
	 * overdue backup as soon as possible ("nachholen") instead of silently skipping it.
	 *
	 * @param array<string, mixed> $s   Sanitized backup settings.
	 * @param int|null             $last Timestamp of the last automatic run, or null.
	 * @return int|null Timestamp, or null when the schedule is off.
	 */
	public static function next_run( array $s, int $now, ?int $last, \DateTimeZone $tz ): ?int {
		if ( 'off' === ( $s['schedule'] ?? 'off' ) ) {
			return null;
		}
		$unit  = in_array( $s['unit'] ?? '', self::UNITS, true ) ? $s['unit'] : 'day';
		$every = max( 1, (int) ( $s['every'] ?? 1 ) );
		[ $hour, $minute ] = self::time_parts( (string) ( $s['time'] ?? '03:00' ) );
		$weekday  = min( 7, max( 1, (int) ( $s['weekday'] ?? 7 ) ) );
		$monthday = min( 28, max( 1, (int) ( $s['monthday'] ?? 1 ) ) );
		$now_dt   = ( new \DateTimeImmutable( '@' . $now ) )->setTimezone( $tz );

		if ( null === $last ) {
			$candidate = self::first_slot( $unit, $now_dt, $hour, $minute, $weekday, $monthday );
			return $candidate->getTimestamp();
		}

		$base = ( new \DateTimeImmutable( '@' . $last ) )->setTimezone( $tz );
		switch ( $unit ) {
			case 'week':
				// Monday of the week of the last run, plus N weeks, then the chosen weekday.
				$monday    = $base->setTime( 0, 0 )->modify( '-' . ( (int) $base->format( 'N' ) - 1 ) . ' days' );
				$candidate = $monday->modify( '+' . $every . ' weeks' )->modify( '+' . ( $weekday - 1 ) . ' days' )->setTime( $hour, $minute );
				break;
			case 'month':
				$first     = $base->setDate( (int) $base->format( 'Y' ), (int) $base->format( 'n' ), 1 )->setTime( 0, 0 );
				$target    = $first->modify( '+' . $every . ' months' );
				$candidate = $target->setDate( (int) $target->format( 'Y' ), (int) $target->format( 'n' ), $monthday )->setTime( $hour, $minute );
				break;
			default:
				$candidate = $base->setTime( $hour, $minute )->modify( '+' . $every . ' days' );
		}
		return $candidate->getTimestamp();
	}

	/** First slot strictly after $now that matches the weekday / day of month. */
	private static function first_slot( string $unit, \DateTimeImmutable $now, int $hour, int $minute, int $weekday, int $monthday ): \DateTimeImmutable {
		$today = $now->setTime( $hour, $minute );
		if ( 'week' === $unit ) {
			$diff      = ( $weekday - (int) $now->format( 'N' ) + 7 ) % 7;
			$candidate = $today->modify( '+' . $diff . ' days' );
			return $candidate > $now ? $candidate : $candidate->modify( '+7 days' );
		}
		if ( 'month' === $unit ) {
			$candidate = $today->setDate( (int) $now->format( 'Y' ), (int) $now->format( 'n' ), $monthday );
			if ( $candidate > $now ) {
				return $candidate;
			}
			$next = $now->setDate( (int) $now->format( 'Y' ), (int) $now->format( 'n' ), 1 )->modify( '+1 month' );
			return $next->setDate( (int) $next->format( 'Y' ), (int) $next->format( 'n' ), $monthday )->setTime( $hour, $minute );
		}
		return $today > $now ? $today : $today->modify( '+1 day' );
	}

	/** Longest normal gap between two automatic backups, plus one day of grace. */
	public static function max_age( array $s ): int {
		$every = max( 1, (int) ( $s['every'] ?? 1 ) );
		$days  = match ( $s['unit'] ?? 'day' ) {
			'week'  => 7 * $every,
			'month' => 31 * $every,
			default => $every,
		};
		return ( $days + 1 ) * 86400;
	}

	/** @return array{0:int,1:int} */
	public static function time_parts( string $time ): array {
		if ( 1 === preg_match( '/^([01]\d|2[0-3]):([0-5]\d)$/D', $time, $m ) ) {
			return array( (int) $m[1], (int) $m[2] );
		}
		return array( 3, 0 );
	}

	/**
	 * Grandfather-father-son retention for automatic backups.
	 * Keeps the newest backup of each of the last D days, W weeks and M months.
	 *
	 * @param array<int, array{file:string, created_at:string}> $items Newest first.
	 * @param array{keep_daily:int, keep_weekly:int, keep_monthly:int} $s
	 * @return array<int, string> File names to keep.
	 */
	public static function gfs_keep( array $items, array $s, \DateTimeZone $tz ): array {
		$keep    = array();
		$buckets = array(
			'D' => array( 'Y-m-d', max( 1, (int) $s['keep_daily'] ) ),
			'W' => array( 'o-W', max( 0, (int) $s['keep_weekly'] ) ),
			'M' => array( 'Y-m', max( 0, (int) $s['keep_monthly'] ) ),
		);
		foreach ( $buckets as [ $format, $limit ] ) {
			$seen = array();
			foreach ( $items as $item ) {
				$ts  = strtotime( (string) $item['created_at'] . ' UTC' );
				$key = ( new \DateTimeImmutable( '@' . (int) $ts ) )->setTimezone( $tz )->format( $format );
				if ( isset( $seen[ $key ] ) ) {
					continue;
				}
				if ( count( $seen ) >= $limit ) {
					break;
				}
				$seen[ $key ] = true;
				$keep[ (string) $item['file'] ] = true;
			}
		}
		return array_keys( $keep );
	}
}
