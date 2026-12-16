<?php
/**
 * Defines which database rows and files belong to Einsatzberichte.
 *
 * A snapshot stores these rows unchanged (same IDs), so restoring it on the
 * same site keeps report IDs, slugs and therefore public URLs.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Backup;

use FeuerEinsatz\Infrastructure\Schema;
use FeuerEinsatz\Media\Path_Policy;
use FeuerEinsatz\Reports\Category_Taxonomy;
use FeuerEinsatz\Reports\Report_Type;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Snapshot_Scope {
	/** Options that are operational state or secrets and never part of a snapshot. */
	private const EXCLUDED_OPTIONS = array(
		'feuer_einsatz_schema_version',
		'feuer_einsatz_google_drive_credentials',
		'feuer_einsatz_onedrive_credentials',
		'feuer_einsatz_calendar_credentials',
		'feuer_einsatz_ftp_password',
		'feuer_einsatz_restore_history',
		'feuer_einsatz_legacy_import_history',
		'feuer_einsatz_backup_lock',
		'feuer_einsatz_backup_state',
		'feuer_einsatz_last_backup_error',
		'feuer_einsatz_version_rollback',
		'feuer_einsatz_mannschaft_sync_cursor',
		'feuer_einsatz_mannschaft_sync_error',
		'feuer_einsatz_overpass_last_request',
		'feuer_einsatz_nominatim_last_request',
		'feuer_einsatz_backup_last_run',
		'feuer_einsatz_backup_fingerprint',
		'feuer_einsatz_restore_probe',
		'feuer_einsatz_cron_heartbeat',
		'feuer_einsatz_first_seen',
		'feuer_einsatz_mail_test',
		'feuer_einsatz_setup_redirect',
		'feuer_einsatz_hints_cache',
		'feuer_einsatz_hints_state',
		'feuer_einsatz_digest_last',
		'feuer_einsatz_remote_log',
	);

	/** Substrings that mark an option as secret or transient state. */
	private const EXCLUDED_OPTION_PARTS = array( 'credential', 'token', 'secret', 'password', 'oauth', '_lock', '_seal_', 'transfer_state', '_sync_state' );

	/**
	 * Logical table definitions. Keys are stable names stored in snapshots.
	 *
	 * @return array<string, array{table:string, pk:array<int,string>, where:string, ignore:array<int,string>, label:string}>
	 */
	public static function tables(): array {
		global $wpdb;
		$plugin   = Schema::table_names();
		$type     = esc_sql( Report_Type::NAME );
		$taxonomy = esc_sql( Category_Taxonomy::NAME );
		$reports  = "SELECT r.ID FROM {$wpdb->posts} r WHERE r.post_type = '{$type}'";
		$posts    = "post_type = '{$type}' OR ( post_type IN ('attachment','revision') AND post_parent IN ( SELECT x.ID FROM ( {$reports} ) x ) ) OR ID IN ( SELECT m.attachment_id FROM {$plugin['media']} m WHERE m.attachment_id IS NOT NULL AND m.attachment_id > 0 )";
		$owned    = "SELECT p.ID FROM {$wpdb->posts} p WHERE {$posts}";
		$tt       = "SELECT t.term_taxonomy_id FROM {$wpdb->term_taxonomy} t WHERE t.taxonomy = '{$taxonomy}'";
		$terms    = "SELECT t.term_id FROM {$wpdb->term_taxonomy} t WHERE t.taxonomy = '{$taxonomy}'";
		$comments = "SELECT c.comment_ID FROM {$wpdb->comments} c WHERE c.comment_post_ID IN ( SELECT y.ID FROM ( {$reports} ) y )";
		return array(
			'posts'              => array( 'table' => $wpdb->posts, 'pk' => array( 'ID' ), 'where' => $posts, 'ignore' => array(), 'label' => 'Einsätze und Medien (WordPress)' ),
			'postmeta'           => array( 'table' => $wpdb->postmeta, 'pk' => array( 'meta_id' ), 'where' => "post_id IN ( SELECT z.ID FROM ( {$owned} ) z )", 'ignore' => array(), 'label' => 'Einsatz-Metadaten' ),
			'comments'           => array( 'table' => $wpdb->comments, 'pk' => array( 'comment_ID' ), 'where' => "comment_post_ID IN ( SELECT y.ID FROM ( {$reports} ) y )", 'ignore' => array(), 'label' => 'Kommentare' ),
			'commentmeta'        => array( 'table' => $wpdb->commentmeta, 'pk' => array( 'meta_id' ), 'where' => "comment_id IN ( SELECT w.comment_ID FROM ( {$comments} ) w )", 'ignore' => array(), 'label' => 'Kommentar-Metadaten' ),
			'terms'              => array( 'table' => $wpdb->terms, 'pk' => array( 'term_id' ), 'where' => "term_id IN ( {$terms} )", 'ignore' => array(), 'label' => 'Kategorien' ),
			'term_taxonomy'      => array( 'table' => $wpdb->term_taxonomy, 'pk' => array( 'term_taxonomy_id' ), 'where' => "taxonomy = '{$taxonomy}'", 'ignore' => array(), 'label' => 'Kategorie-Struktur' ),
			'termmeta'           => array( 'table' => $wpdb->termmeta, 'pk' => array( 'meta_id' ), 'where' => "term_id IN ( {$terms} )", 'ignore' => array(), 'label' => 'Kategorie-Metadaten' ),
			'term_relationships' => array( 'table' => $wpdb->term_relationships, 'pk' => array( 'object_id', 'term_taxonomy_id' ), 'where' => "term_taxonomy_id IN ( {$tt} )", 'ignore' => array(), 'label' => 'Kategorie-Zuordnungen' ),
			'options'            => array( 'table' => $wpdb->options, 'pk' => array( 'option_name' ), 'where' => self::options_where(), 'ignore' => array( 'option_id' ), 'label' => 'Einstellungen' ),
			'fe_reports'         => array( 'table' => $plugin['reports'], 'pk' => array( 'post_id' ), 'where' => '1=1', 'ignore' => array(), 'label' => 'Einsatz-IDs' ),
			'fe_report_numbers'  => array( 'table' => $plugin['report_numbers'], 'pk' => array( 'number' ), 'where' => '1=1', 'ignore' => array(), 'label' => 'Einsatznummern' ),
			'fe_people'          => array( 'table' => $plugin['people'], 'pk' => array( 'id' ), 'where' => '1=1', 'ignore' => array(), 'label' => 'Teilnehmer' ),
			'fe_assignments'     => array( 'table' => $plugin['assignments'], 'pk' => array( 'id' ), 'where' => '1=1', 'ignore' => array(), 'label' => 'Teilnehmer-Zuordnungen' ),
			'fe_organizations'   => array( 'table' => $plugin['organizations'], 'pk' => array( 'id' ), 'where' => '1=1', 'ignore' => array(), 'label' => 'Kräfte vor Ort' ),
			'fe_media'           => array( 'table' => $plugin['media'], 'pk' => array( 'id' ), 'where' => '1=1', 'ignore' => array(), 'label' => 'Fotos' ),
		);
	}

	public static function is_excluded_option( string $name ): bool {
		if ( in_array( $name, self::EXCLUDED_OPTIONS, true ) || ! str_starts_with( $name, 'feuer_einsatz_' ) ) {
			return true;
		}
		foreach ( self::EXCLUDED_OPTION_PARTS as $part ) {
			if ( str_contains( $name, $part ) ) {
				return true;
			}
		}
		return false;
	}

	private static function options_where(): string {
		global $wpdb;
		$parts = array( "option_name LIKE 'feuer\\_einsatz\\_%'" );
		foreach ( self::EXCLUDED_OPTIONS as $name ) {
			$parts[] = "option_name <> '" . esc_sql( $name ) . "'";
		}
		foreach ( self::EXCLUDED_OPTION_PARTS as $part ) {
			$parts[] = "option_name NOT LIKE '%" . esc_sql( $wpdb->esc_like( $part ) ) . "%'";
		}
		return implode( ' AND ', $parts );
	}

	/** Stable key of a row inside one logical table. */
	public static function row_key( array $definition, array $row ): string {
		$values = array();
		foreach ( $definition['pk'] as $column ) {
			$values[] = (string) ( $row[ $column ] ?? '' );
		}
		return implode( "\x1f", $values );
	}

	/** Content hash of a row, ignoring auto-assigned columns. */
	public static function row_hash( array $definition, array $row ): string {
		foreach ( $definition['ignore'] as $column ) {
			unset( $row[ $column ] );
		}
		ksort( $row );
		$normalized = array();
		foreach ( $row as $column => $value ) {
			$normalized[ $column ] = null === $value ? null : (string) $value;
		}
		return hash( 'sha256', (string) wp_json_encode( $normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
	}

	/**
	 * Files referenced by snapshot rows. Keys are archive paths, values absolute paths.
	 *
	 * @param array<int, array<string, mixed>> $media_rows    Plugin media rows.
	 * @param array<int, array<string, mixed>> $postmeta_rows Owned postmeta rows.
	 * @return array{files: array<string, array{path:string, expected_sha256:string}>, problems: array<int, string>}
	 */
	public static function files( array $media_rows, array $postmeta_rows ): array {
		$files    = array();
		$problems = array();
		$private  = Path_Policy::private_root();
		$public   = Path_Policy::public_root();
		foreach ( $media_rows as $row ) {
			foreach ( array( 'original_path' => array( $private, 'private/', 'original_sha256' ), 'public_path' => array( $public, 'public/', 'public_sha256' ) ) as $column => $info ) {
				$relative = (string) ( $row[ $column ] ?? '' );
				if ( '' === $relative ) {
					continue;
				}
				if ( is_wp_error( $info[0] ) || ! self::safe_relative( $relative ) ) {
					$problems[] = sprintf( 'Foto %1$s: Pfad %2$s ist nicht sicher auflösbar.', (string) ( $row['uuid'] ?? '' ), $relative );
					continue;
				}
				$files[ $info[1] . $relative ] = array( 'path' => trailingslashit( $info[0] ) . $relative, 'expected_sha256' => (string) ( $row[ $info[2] ] ?? '' ) );
			}
		}
		$uploads = wp_upload_dir( null, false );
		$basedir = empty( $uploads['basedir'] ) ? '' : (string) $uploads['basedir'];
		$attached = array();
		foreach ( $postmeta_rows as $row ) {
			if ( '_wp_attached_file' === ( $row['meta_key'] ?? '' ) ) {
				$attached[ (int) $row['post_id'] ]['file'] = (string) $row['meta_value'];
			} elseif ( '_wp_attachment_metadata' === ( $row['meta_key'] ?? '' ) ) {
				$attached[ (int) $row['post_id'] ]['meta'] = maybe_unserialize( (string) $row['meta_value'] );
			}
		}
		foreach ( $attached as $post_id => $info ) {
			$file = (string) ( $info['file'] ?? '' );
			if ( '' === $file || '' === $basedir ) {
				continue;
			}
			if ( ! self::safe_relative( $file ) ) {
				$problems[] = sprintf( 'Medium %1$d: Pfad %2$s ist nicht sicher auflösbar.', $post_id, $file );
				continue;
			}
			$names = array( $file );
			$meta  = $info['meta'] ?? null;
			$dir   = dirname( $file );
			if ( is_array( $meta ) ) {
				foreach ( (array) ( $meta['sizes'] ?? array() ) as $size ) {
					if ( is_array( $size ) && ! empty( $size['file'] ) ) {
						$names[] = ( '.' === $dir ? '' : $dir . '/' ) . basename( (string) $size['file'] );
					}
				}
				if ( ! empty( $meta['original_image'] ) ) {
					$names[] = ( '.' === $dir ? '' : $dir . '/' ) . basename( (string) $meta['original_image'] );
				}
			}
			foreach ( $names as $name ) {
				if ( ! self::safe_relative( $name ) ) {
					continue;
				}
				$path = wp_normalize_path( trailingslashit( $basedir ) . $name );
				if ( ! in_array( $path, array_map( static fn( $f ) => wp_normalize_path( $f['path'] ), $files ), true ) ) {
					$files[ 'uploads/' . $name ] = array( 'path' => $path, 'expected_sha256' => '' );
				}
			}
		}
		foreach ( self::extra_public_files() as $key => $path ) {
			$files[ $key ] = array( 'path' => $path, 'expected_sha256' => '' );
		}
		ksort( $files );
		return array( 'files' => $files, 'problems' => $problems );
	}

	/** Generated public files (static map images) below the public root. */
	private static function extra_public_files(): array {
		$public = Path_Policy::public_root();
		if ( is_wp_error( $public ) || ! is_dir( $public . '/public/maps' ) ) {
			return array();
		}
		$found    = array();
		$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $public . '/public/maps', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $iterator as $file ) {
			if ( $file->isFile() && ! $file->isLink() ) {
				$relative = ltrim( str_replace( '\\', '/', substr( $file->getPathname(), strlen( $public ) ) ), '/' );
				if ( self::safe_relative( $relative ) ) {
					$found[ 'public/' . $relative ] = $file->getPathname();
				}
			}
		}
		return $found;
	}

	/** Resolves an archive file key back to the absolute target path on this site. */
	public static function target_path( string $key ) {
		if ( ! self::safe_relative( $key ) ) {
			return new \WP_Error( 'feuer_einsatz_backup_path_invalid', __( 'Ein Dateipfad in der Sicherung ist ungültig.', 'feuer-einsatz' ) );
		}
		[ $area, $relative ] = array_pad( explode( '/', $key, 2 ), 2, '' );
		if ( '' === $relative ) {
			return new \WP_Error( 'feuer_einsatz_backup_path_invalid', __( 'Ein Dateipfad in der Sicherung ist ungültig.', 'feuer-einsatz' ) );
		}
		if ( 'private' === $area ) {
			$root = Path_Policy::private_root();
		} elseif ( 'public' === $area ) {
			$root = Path_Policy::public_root();
		} elseif ( 'uploads' === $area ) {
			$uploads = wp_upload_dir( null, false );
			$root    = empty( $uploads['basedir'] ) ? new \WP_Error( 'feuer_einsatz_uploads_unavailable', __( 'Das Upload-Verzeichnis ist nicht verfügbar.', 'feuer-einsatz' ) ) : (string) $uploads['basedir'];
		} else {
			return new \WP_Error( 'feuer_einsatz_backup_path_area', __( 'Ein Dateibereich in der Sicherung ist unbekannt.', 'feuer-einsatz' ) );
		}
		return is_wp_error( $root ) ? $root : trailingslashit( $root ) . $relative;
	}

	public static function safe_relative( string $relative ): bool {
		return '' !== $relative && strlen( $relative ) <= 400 && ! str_starts_with( $relative, '/' ) && 1 !== preg_match( '#(^|/)\.\.?(/|$)|[\\\\:\x00-\x1f]#', $relative );
	}
}
