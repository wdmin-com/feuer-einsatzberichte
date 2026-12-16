<?php
/**
 * Non-secret settings of the external copies and calendar sync.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Remote;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Remote_Settings {
	public const OPTION = 'feuer_einsatz_remote_settings';

	/** @return array<string, mixed> */
	public static function defaults(): array {
		return array(
			'ftp_enabled'      => false,
			'ftp_host'         => '',
			'ftp_port'         => 21,
			'ftp_user'         => '',
			'ftp_path'         => '/feuer-einsatz',
			'ftp_tls'          => true,
			'ftp_passive'      => true,
			'onedrive_enabled' => false,
			'gdrive_enabled'   => false,
			'onedrive_folder'  => 'Feuer Einsatzberichte',
			'send_backups'     => true,
			'send_reports'     => true,
			'remote_keep'      => 10,
			'google_calendar_enabled' => false,
			'google_calendar_id'      => 'primary',
			'outlook_enabled'  => false,
			'calendar_address' => 'public',
			'calendar_minutes' => 60,
			'run_as'           => 0,
		);
	}

	/** @return array<string, mixed> */
	public static function all(): array {
		$stored = get_option( self::OPTION, array() );
		return array_merge( self::defaults(), is_array( $stored ) ? $stored : array() );
	}

	/** @param array<string, mixed> $input */
	public static function sanitize( array $input ): array {
		$d = self::defaults();
		$path = '/' . trim( preg_replace( '#[^A-Za-z0-9._/ -]#', '', (string) ( $input['ftp_path'] ?? $d['ftp_path'] ) ), '/' );
		$path = str_contains( $path, '..' ) ? $d['ftp_path'] : $path;
		$host = strtolower( trim( (string) ( $input['ftp_host'] ?? '' ) ) );
		$host = 1 === preg_match( '/^[a-z0-9.-]{1,253}$|^\[[0-9a-f:]+\]$/D', $host ) ? $host : '';
		return array(
			'ftp_enabled'      => ! empty( $input['ftp_enabled'] ),
			'ftp_host'         => $host,
			'ftp_port'         => max( 1, min( 65535, (int) ( $input['ftp_port'] ?? 21 ) ) ),
			'ftp_user'         => mb_substr( sanitize_text_field( (string) ( $input['ftp_user'] ?? '' ) ), 0, 190 ),
			'ftp_path'         => '/' === $path ? '/feuer-einsatz' : $path,
			'ftp_tls'          => ! empty( $input['ftp_tls'] ),
			'ftp_passive'      => ! empty( $input['ftp_passive'] ),
			'onedrive_enabled' => ! empty( $input['onedrive_enabled'] ),
			'gdrive_enabled'   => ! empty( $input['gdrive_enabled'] ),
			'onedrive_folder'  => trim( preg_replace( '#[^\p{L}\p{N} ._-]#u', '', (string) ( $input['onedrive_folder'] ?? $d['onedrive_folder'] ) ) ) ?: $d['onedrive_folder'],
			'send_backups'     => ! empty( $input['send_backups'] ),
			'send_reports'     => ! empty( $input['send_reports'] ),
			'remote_keep'      => max( 1, min( 100, (int) ( $input['remote_keep'] ?? 10 ) ) ),
			'google_calendar_enabled' => ! empty( $input['google_calendar_enabled'] ),
			'google_calendar_id'      => 1 === preg_match( '/^[A-Za-z0-9._@#-]{1,200}$/D', (string) ( $input['google_calendar_id'] ?? '' ) ) ? (string) $input['google_calendar_id'] : 'primary',
			'outlook_enabled'  => ! empty( $input['outlook_enabled'] ),
			'calendar_address' => in_array( $input['calendar_address'] ?? '', array( 'public', 'full', 'none' ), true ) ? $input['calendar_address'] : 'public',
			'calendar_minutes' => max( 15, min( 1440, (int) ( $input['calendar_minutes'] ?? 60 ) ) ),
			'run_as'           => (int) ( $input['run_as'] ?? 0 ),
		);
	}
}
