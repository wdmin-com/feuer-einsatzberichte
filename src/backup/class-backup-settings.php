<?php
/**
 * Settings of the backup module (schedule, retention, notifications).
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Backup;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Backup_Settings {
	public const OPTION = 'feuer_einsatz_backup_settings';

	public static function defaults(): array {
		return array(
			'schedule'       => 'on',
			'unit'           => 'day',
			'every'          => 1,
			'time'           => '03:00',
			'weekday'        => 7,
			'monthday'       => 1,
			'skip_unchanged' => true,
			'retention'      => 'count',
			'keep_backups'   => 10,
			'keep_daily'     => 7,
			'keep_weekly'    => 4,
			'keep_monthly'   => 12,
			'probe'          => true,
			'notify_email'   => '',
			'notify_success' => false,
		);
	}

	public static function all(): array {
		$saved = get_option( self::OPTION, array() );
		return self::sanitize( is_array( $saved ) ? $saved : array() );
	}

	public static function get( string $key ) {
		return self::all()[ $key ] ?? null;
	}

	public static function sanitize( $input ): array {
		$input    = is_array( $input ) ? $input : array();
		$defaults = self::defaults();
		// Settings saved by 3.5.0-rc.2 and older: schedule "daily" / "weekly" without unit.
		if ( isset( $input['schedule'] ) && in_array( $input['schedule'], array( 'daily', 'weekly' ), true ) && ! isset( $input['unit'] ) ) {
			$input['unit']  = 'weekly' === $input['schedule'] ? 'week' : 'day';
			$input['every'] = 1;
		}
		$schedule = isset( $input['schedule'] ) && 'off' === $input['schedule'] ? 'off' : 'on';
		$unit     = isset( $input['unit'] ) && in_array( $input['unit'], Backup_Schedule::UNITS, true ) ? $input['unit'] : $defaults['unit'];
		$every    = isset( $input['every'] ) ? (int) $input['every'] : $defaults['every'];
		$time     = isset( $input['time'] ) && 1 === preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/D', (string) $input['time'] ) ? (string) $input['time'] : $defaults['time'];
		$keep     = isset( $input['keep_backups'] ) ? (int) $input['keep_backups'] : $defaults['keep_backups'];
		$email    = isset( $input['notify_email'] ) && '' !== (string) $input['notify_email'] ? sanitize_email( (string) $input['notify_email'] ) : '';
		$int      = static fn( string $key, int $min, int $max ): int => isset( $input[ $key ] ) && is_numeric( $input[ $key ] ) ? min( $max, max( $min, (int) $input[ $key ] ) ) : $defaults[ $key ];
		// Unchecked checkboxes are absent from a submitted form; '0' is sent by the hidden fallback field.
		$bool     = static fn( string $key ): bool => array_key_exists( $key, $input ) ? ! empty( $input[ $key ] ) && '0' !== $input[ $key ] : $defaults[ $key ];
		return array(
			'schedule'       => $schedule,
			'unit'           => $unit,
			'every'          => min( 'day' === $unit ? 30 : 12, max( 1, $every ) ),
			'time'           => $time,
			'weekday'        => $int( 'weekday', 1, 7 ),
			'monthday'       => $int( 'monthday', 1, 28 ),
			'skip_unchanged' => $bool( 'skip_unchanged' ),
			'retention'      => isset( $input['retention'] ) && 'gfs' === $input['retention'] ? 'gfs' : 'count',
			'keep_backups'   => min( 100, max( 3, $keep ) ),
			'keep_daily'     => $int( 'keep_daily', 1, 60 ),
			'keep_weekly'    => $int( 'keep_weekly', 0, 52 ),
			'keep_monthly'   => $int( 'keep_monthly', 0, 60 ),
			'probe'          => $bool( 'probe' ),
			'notify_email'   => '' !== $email && is_email( $email ) ? $email : '',
			'notify_success' => ! empty( $input['notify_success'] ),
		);
	}

	/** Human-readable schedule, e.g. "alle 2 Wochen, Sonntag, 03:00". */
	public static function describe( ?array $s = null ): string {
		$s = $s ?? self::all();
		if ( 'off' === $s['schedule'] ) {
			return __( 'aus', 'feuer-einsatz' );
		}
		$n    = (int) $s['every'];
		$text = match ( $s['unit'] ) {
			'week'  => 1 === $n ? __( 'wöchentlich', 'feuer-einsatz' ) : sprintf( /* translators: %d: number of weeks */ __( 'alle %d Wochen', 'feuer-einsatz' ), $n ),
			'month' => 1 === $n ? __( 'monatlich', 'feuer-einsatz' ) : sprintf( /* translators: %d: number of months */ __( 'alle %d Monate', 'feuer-einsatz' ), $n ),
			default => 1 === $n ? __( 'täglich', 'feuer-einsatz' ) : sprintf( /* translators: %d: number of days */ __( 'alle %d Tage', 'feuer-einsatz' ), $n ),
		};
		if ( 'week' === $s['unit'] ) {
			$text .= ', ' . self::weekday_label( (int) $s['weekday'] );
		} elseif ( 'month' === $s['unit'] ) {
			$text .= ', ' . sprintf( /* translators: %d: day of month */ __( 'am %d.', 'feuer-einsatz' ), (int) $s['monthday'] );
		}
		return $text . ', ' . $s['time'] . ' ' . __( 'Uhr', 'feuer-einsatz' );
	}

	public static function weekday_label( int $day ): string {
		$names = array( 1 => __( 'Montag', 'feuer-einsatz' ), 2 => __( 'Dienstag', 'feuer-einsatz' ), 3 => __( 'Mittwoch', 'feuer-einsatz' ), 4 => __( 'Donnerstag', 'feuer-einsatz' ), 5 => __( 'Freitag', 'feuer-einsatz' ), 6 => __( 'Samstag', 'feuer-einsatz' ), 7 => __( 'Sonntag', 'feuer-einsatz' ) );
		return $names[ $day ] ?? $names[7];
	}
}
