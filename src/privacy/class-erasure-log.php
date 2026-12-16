<?php
/**
 * Record of performed erasures, without names, so a confirmation can be issued again.
 *
 * Stored in one non-autoloaded option: erasures are rare, a table is not needed.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Privacy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Erasure_Log {
	public const OPTION         = 'feuer_einsatz_erasure_log';
	public const BLOCKED_OPTION = 'feuer_einsatz_erased_sources';
	private const MAX           = 1000;

	/** @return array<int, array<string, mixed>> Newest first. */
	public static function all(): array {
		$log = get_option( self::OPTION, array() );
		return is_array( $log ) ? array_values( array_filter( $log, 'is_array' ) ) : array();
	}

	public static function find( string $id ): ?array {
		foreach ( self::all() as $record ) {
			if ( (string) ( $record['id'] ?? '' ) === $id ) {
				return $record;
			}
		}
		return null;
	}

	public static function add( array $record ): bool {
		$log = self::all();
		array_unshift( $log, $record );
		$log = array_slice( $log, 0, self::MAX );
		update_option( self::OPTION, $log, false );
		return null !== self::find( (string) $record['id'] );
	}

	/** Prevents an erased external profile from being copied in again by the Mannschaft sync. */
	public static function block_source( string $plugin, int $source_id ): void {
		if ( $source_id < 1 ) {
			return;
		}
		$blocked   = self::blocked();
		$blocked[] = Erasure_Plan::source_key( $plugin, $source_id );
		update_option( self::BLOCKED_OPTION, array_values( array_unique( $blocked ) ), false );
	}

	public static function is_blocked( string $plugin, int $source_id ): bool {
		return in_array( Erasure_Plan::source_key( $plugin, $source_id ), self::blocked(), true );
	}

	/** @return array<int, string> */
	private static function blocked(): array {
		$blocked = get_option( self::BLOCKED_OPTION, array() );
		return is_array( $blocked ) ? array_values( array_filter( $blocked, 'is_string' ) ) : array();
	}
}
