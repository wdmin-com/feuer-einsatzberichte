<?php
/**
 * Form rows of the backup schedule; shared by the "Sicherung" settings tab and the "Einrichtung" page.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Backup;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Backup_Settings_Form {
	/** Prints form-table rows; field names are OPTION[key] so options.php and own handlers both work. */
	public static function rows( bool $with_notifications = true ): void {
		$s = Backup_Settings::all();
		$o = Backup_Settings::OPTION;
		$n = static fn( string $key ): string => esc_attr( $o . '[' . $key . ']' );

		$on = '<input type="hidden" name="' . $n( 'schedule' ) . '" value="off"><label><input type="checkbox" name="' . $n( 'schedule' ) . '" value="on"' . checked( 'on', $s['schedule'], false ) . '> ' . esc_html__( 'Daten automatisch sichern', 'feuer-einsatz' ) . '</label>';
		self::row( __( 'Automatische Sicherung', 'feuer-einsatz' ), '', $on, __( 'Vor jedem Plugin-Update wird zusätzlich immer gesichert.', 'feuer-einsatz' ) );

		$units = array( 'day' => __( 'Tage', 'feuer-einsatz' ), 'week' => __( 'Wochen', 'feuer-einsatz' ), 'month' => __( 'Monate', 'feuer-einsatz' ) );
		$unit  = '<select id="fe-backup-unit" name="' . $n( 'unit' ) . '">';
		foreach ( $units as $value => $label ) {
			$unit .= '<option value="' . esc_attr( $value ) . '"' . selected( $s['unit'], $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		$unit .= '</select>';
		$every = esc_html__( 'alle', 'feuer-einsatz' ) . ' <input type="number" class="small-text" id="fe-backup-every" min="1" max="30" name="' . $n( 'every' ) . '" value="' . esc_attr( (string) $s['every'] ) . '" aria-label="' . esc_attr__( 'Anzahl', 'feuer-einsatz' ) . '"> ' . $unit;
		$every .= ' &nbsp; ' . esc_html__( 'um', 'feuer-einsatz' ) . ' <input type="time" id="fe-backup-time" name="' . $n( 'time' ) . '" value="' . esc_attr( $s['time'] ) . '" aria-label="' . esc_attr__( 'Uhrzeit', 'feuer-einsatz' ) . '"> ' . esc_html__( 'Uhr', 'feuer-einsatz' );
		self::row( __( 'Rhythmus', 'feuer-einsatz' ), 'fe-backup-every', $every, __( 'Bei Wochen: alle 1–12 Wochen; bei Monaten: alle 1–12 Monate; bei Tagen: alle 1–30 Tage.', 'feuer-einsatz' ) );

		$weekday = '<select id="fe-backup-weekday" name="' . $n( 'weekday' ) . '">';
		for ( $d = 1; $d <= 7; $d++ ) {
			$weekday .= '<option value="' . $d . '"' . selected( (int) $s['weekday'], $d, false ) . '>' . esc_html( Backup_Settings::weekday_label( $d ) ) . '</option>';
		}
		$weekday .= '</select>';
		$monthday = '<input type="number" class="small-text" id="fe-backup-monthday" min="1" max="28" name="' . $n( 'monthday' ) . '" value="' . esc_attr( (string) $s['monthday'] ) . '">';
		self::row( __( 'Tag', 'feuer-einsatz' ), 'fe-backup-weekday', esc_html__( 'Wochentag (bei Wochen):', 'feuer-einsatz' ) . ' ' . $weekday . ' &nbsp; <label for="fe-backup-monthday">' . esc_html__( 'Tag im Monat (bei Monaten):', 'feuer-einsatz' ) . '</label> ' . $monthday, __( 'Tag 1–28, damit jeder Monat ihn hat.', 'feuer-einsatz' ) );

		self::row( __( 'Nur bei Änderungen', 'feuer-einsatz' ), '', self::checkbox( $o . '[skip_unchanged]', (bool) $s['skip_unchanged'], __( 'Keine neue Sicherung anlegen, wenn sich seit der letzten nichts geändert hat', 'feuer-einsatz' ) ) );

		$retention  = '<label><input type="radio" name="' . $n( 'retention' ) . '" value="count"' . checked( 'count', $s['retention'], false ) . '> ' . esc_html__( 'Feste Anzahl:', 'feuer-einsatz' ) . '</label> <input type="number" class="small-text" min="3" max="100" name="' . $n( 'keep_backups' ) . '" value="' . esc_attr( (string) $s['keep_backups'] ) . '" aria-label="' . esc_attr__( 'Anzahl Sicherungen je Art', 'feuer-einsatz' ) . '"> ' . esc_html__( 'Sicherungen je Art', 'feuer-einsatz' ) . '<br>';
		$retention .= '<label><input type="radio" name="' . $n( 'retention' ) . '" value="gfs"' . checked( 'gfs', $s['retention'], false ) . '> ' . esc_html__( 'Gestaffelt: automatische Sicherungen der letzten', 'feuer-einsatz' ) . '</label> ';
		$retention .= '<input type="number" class="small-text" min="1" max="60" name="' . $n( 'keep_daily' ) . '" value="' . esc_attr( (string) $s['keep_daily'] ) . '" aria-label="' . esc_attr__( 'Tage', 'feuer-einsatz' ) . '"> ' . esc_html__( 'Tage,', 'feuer-einsatz' ) . ' ';
		$retention .= '<input type="number" class="small-text" min="0" max="52" name="' . $n( 'keep_weekly' ) . '" value="' . esc_attr( (string) $s['keep_weekly'] ) . '" aria-label="' . esc_attr__( 'Wochen', 'feuer-einsatz' ) . '"> ' . esc_html__( 'Wochen und', 'feuer-einsatz' ) . ' ';
		$retention .= '<input type="number" class="small-text" min="0" max="60" name="' . $n( 'keep_monthly' ) . '" value="' . esc_attr( (string) $s['keep_monthly'] ) . '" aria-label="' . esc_attr__( 'Monate', 'feuer-einsatz' ) . '"> ' . esc_html__( 'Monate (je eine)', 'feuer-einsatz' );
		self::row( __( 'Aufbewahren', 'feuer-einsatz' ), '', $retention, __( 'Manuelle Sicherungen und Sicherungen vor Updates werden nach der festen Anzahl je Art aufbewahrt. „Jahresabschluss“-Sicherungen werden nie automatisch gelöscht.', 'feuer-einsatz' ) );

		self::row( __( 'Probe-Wiederherstellung', 'feuer-einsatz' ), '', self::checkbox( $o . '[probe]', (bool) $s['probe'], sprintf( /* translators: %d: days */ __( 'Alle %d Tage die neueste Sicherung testweise einlesen, ohne etwas zu ändern', 'feuer-einsatz' ), Backup_Scheduler::PROBE_DAYS ) ) );

		if ( $with_notifications ) {
			self::row( __( 'Benachrichtigung an', 'feuer-einsatz' ), 'fe-notify', '<input type="email" class="regular-text" id="fe-notify" name="' . $n( 'notify_email' ) . '" value="' . esc_attr( $s['notify_email'] ) . '" placeholder="' . esc_attr( (string) get_option( 'admin_email' ) ) . '">', __( 'Fehler werden immer gemeldet. Leer: Administrator-Adresse der Website.', 'feuer-einsatz' ) );
			self::row( __( 'Erfolgsmeldungen', 'feuer-einsatz' ), '', self::checkbox( $o . '[notify_success]', (bool) $s['notify_success'], __( 'Auch erfolgreiche automatische Sicherungen melden', 'feuer-einsatz' ) ) );
		}
	}

	private static function row( string $label, string $id, string $control, string $help = '' ): void {
		echo '<tr><th scope="row">' . ( '' !== $id ? '<label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>' : esc_html( $label ) ) . '</th><td>' . $control; // phpcs:ignore WordPress.Security.EscapeOutput -- controls are escaped above.
		if ( '' !== $help ) {
			echo '<p class="description">' . esc_html( $help ) . '</p>';
		}
		echo '</td></tr>';
	}

	private static function checkbox( string $name, bool $checked, string $label ): string {
		return '<input type="hidden" name="' . esc_attr( $name ) . '" value="0"><label><input type="checkbox" name="' . esc_attr( $name ) . '" value="1"' . checked( $checked, true, false ) . '> ' . esc_html( $label ) . '</label>';
	}
}
