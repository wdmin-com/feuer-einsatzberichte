<?php
/**
 * Imports a complete archive of the old Einsatzberichte plugin (archive format 1 or 2).
 *
 * Safety: the archive is checked first (Legacy_Archive_Inspector), a full snapshot of the
 * current data is taken before anything is written, and every imported object carries its
 * source identity, so running the import twice does not duplicate anything. The import is
 * undone by restoring the "vor Datenübernahme" snapshot on the Sicherung page.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Archives;

use FeuerEinsatz\Backup\Backup_Store;
use FeuerEinsatz\Backup\Snapshot_Writer;
use FeuerEinsatz\Infrastructure\Schema;
use FeuerEinsatz\Media\Photo_Service;
use FeuerEinsatz\Places\Place_Service;
use FeuerEinsatz\Reports\Category_Taxonomy;
use FeuerEinsatz\Reports\Legacy_Address;
use FeuerEinsatz\Reports\Legacy_Routes;
use FeuerEinsatz\Reports\Report_Number;
use FeuerEinsatz\Reports\Report_Type;
use WP_Error;
use ZipArchive;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Legacy_Importer {
	public const SOURCE_META  = '_feuer_einsatz_legacy_source';
	public const HISTORY      = 'feuer_einsatz_legacy_import_history';
	private const ORIGINAL    = '_feuer_einsatz_legacy_meta';
	private const MAX_LINE    = 67108864;

	private ZipArchive $zip;
	/** @var array<string, mixed> */
	private array $manifest = array();
	private int $format = 0;
	private string $site = '';
	/** @var array<string, mixed> */
	private array $result = array();
	/** @var array<string, bool> Source attachment IDs of map images the old plugin generated itself. */
	private array $map_images = array();
	private const PHOTO_MAX_BYTES = 8388608;
	private const PHOTO_SHRINK_PX = 3000;

	/**
	 * Reads the archive and reports what an import would do. Writes nothing.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public function analyze( string $file ) {
		$open = $this->open( $file );
		if ( is_wp_error( $open ) ) return $open;
		try {
			$summary = array( 'format' => $this->format, 'source_site' => $this->site, 'source_version' => (string) ( $this->manifest['plugin']['version'] ?? '' ), 'counts' => array(), 'already_imported' => 0, 'slug_conflicts' => array(), 'skipped_trash' => 0, 'photos' => 0, 'map_images_skipped' => 0, 'people_deleted' => 0, 'people_archived' => 0, 'geometries' => 0, 'warnings' => array() );
			$this->map_images = $this->map_image_ids();
			foreach ( array( 'reports', 'terms', 'keyword_terms', 'participants', 'stats', 'organizations', 'attachments', 'comments' ) as $section ) {
				$count = 0;
				foreach ( $this->records( $section ) as $value ) {
					if ( is_wp_error( $value ) ) return $value;
					++$count;
					if ( 'participants' === $section ) {
						if ( self::flag( $value, array( 'is_deleted', 'deleted' ) ) ) ++$summary['people_deleted'];
						elseif ( self::flag( $value, array( 'is_archived', 'archived' ) ) ) ++$summary['people_archived'];
					}
					if ( 'reports' !== $section ) continue;
					$id   = (string) ( $value['id'] ?? '' );
					$post = is_array( $value['post'] ?? null ) ? $value['post'] : array();
					if ( 'trash' === ( $post['post_status'] ?? '' ) ) {
						++$summary['skipped_trash'];
						continue;
					}
					if ( $this->find_imported( $id ) ) {
						++$summary['already_imported'];
					} elseif ( '' !== (string) ( $post['post_name'] ?? '' ) && $this->slug_taken( (string) $post['post_name'] ) ) {
						$summary['slug_conflicts'][] = (string) $post['post_name'];
					}
					$meta = self::meta_map( $value );
					$refs = self::photo_refs( $meta );
					foreach ( array_keys( $refs ) as $ref ) {
						if ( isset( $this->map_images[ $ref ] ) ) ++$summary['map_images_skipped'];
						else ++$summary['photos'];
					}
					if ( self::legacy_geometry( $meta ) ) ++$summary['geometries'];
				}
				$summary['counts'][ $section ] = $count;
			}
			if ( 0 === $summary['counts']['participants'] && 0 === $summary['counts']['stats'] && 0 === $summary['counts']['organizations'] ) {
				$summary['warnings'][] = __( 'Dieses Archiv enthält keine Teilnehmer, Teilnahmen und Kräfte vor Ort. Übernommen werden nur Einsatzberichte, Kategorien und Fotos.', 'feuer-einsatz' );
			}
			if ( $summary['people_deleted'] ) {
				$summary['warnings'][] = sprintf( __( '%d Teilnehmer wurden im alten Plugin gelöscht. Sie werden nicht übernommen, ihre Teilnahmen ebenfalls nicht.', 'feuer-einsatz' ), $summary['people_deleted'] );
			}
			if ( $summary['map_images_skipped'] ) {
				$summary['warnings'][] = sprintf( __( '%d Kartenbilder des alten Plugins werden nicht als Fotos übernommen. Die Karte erzeugt das neue Plugin selbst.', 'feuer-einsatz' ), $summary['map_images_skipped'] );
			}
			if ( $summary['slug_conflicts'] ) {
				$summary['warnings'][] = sprintf( __( '%d Einsätze haben eine Adresse (Slug), die auf dieser Website schon vergeben ist. Sie werden mit einer angepassten Adresse angelegt; vorhandene Einsätze werden nicht überschrieben.', 'feuer-einsatz' ), count( $summary['slug_conflicts'] ) );
			}
			return $summary;
		} finally {
			$this->zip->close();
		}
	}

	/**
	 * Imports everything that is not imported yet.
	 *
	 * @param array{with_media?: bool, snapshot?: bool, public_place?: string} $options
	 *        public_place: 'street' shows the street publicly as the old plugin did, 'hidden' hides it.
	 * @return array<string, mixed>|WP_Error
	 */
	public function import( string $file, array $options = array() ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'feuer_einsatz_legacy_import_forbidden', __( 'Nur Administratoren dürfen Daten aus dem alten Plugin übernehmen.', 'feuer-einsatz' ) );
		}
		$open = $this->open( $file );
		if ( is_wp_error( $open ) ) return $open;
		$this->zip->close();
		// One lock for the whole import: no second import, backup or restore can run in between.
		$lock = Backup_Store::lock( 'Datenübernahme' );
		if ( is_wp_error( $lock ) ) return $lock;
		try {
			return $this->import_locked( $file, $options );
		} finally {
			Backup_Store::unlock( $lock );
		}
	}

	/** @return array<string, mixed>|WP_Error */
	private function import_locked( string $file, array $options ) {
		$snapshot = null;
		if ( $options['snapshot'] ?? true ) {
			$snapshot = ( new Snapshot_Writer() )->create( 'pre-import', __( 'vor Datenübernahme aus dem alten Plugin', 'feuer-einsatz' ), false );
			if ( is_wp_error( $snapshot ) ) {
				$snapshot->add( 'feuer_einsatz_legacy_import_not_started', __( 'Die Datenübernahme wurde nicht gestartet, weil vorher keine Sicherung erstellt werden konnte.', 'feuer-einsatz' ) );
				return $snapshot;
			}
		}
		$open = $this->open( $file );
		if ( is_wp_error( $open ) ) return $open;
		if ( function_exists( 'set_time_limit' ) ) @set_time_limit( 0 ); // phpcs:ignore
		wp_raise_memory_limit( 'admin' );
		$this->result = array(
			'started_at' => gmdate( 'c' ), 'file' => basename( $file ), 'format' => $this->format, 'snapshot' => is_array( $snapshot ) ? (string) $snapshot['file'] : '',
			'created' => array( 'reports' => 0, 'categories' => 0, 'organizations' => 0, 'people' => 0, 'assignments' => 0, 'photos' => 0, 'photos_reduced' => 0, 'geometries' => 0, 'comments' => 0, 'settings' => 0 ),
			'skipped' => array( 'reports_existing' => 0, 'reports_trash' => 0, 'people_deleted' => 0, 'assignments' => 0, 'photos' => 0, 'map_images' => 0, 'comments' => 0 ),
			'warnings' => array(),
		);
		$public_place = in_array( $options['public_place'] ?? 'hidden', array( 'street', 'hidden' ), true ) ? (string) ( $options['public_place'] ?? 'hidden' ) : 'hidden';
		try {
			$this->map_images = $this->map_image_ids();
			$this->import_settings();
			$terms  = $this->import_terms();
			$orgs   = $this->import_organizations();
			$people = $this->import_people();
			$files  = $this->attachment_files();
			$reports = $this->import_reports( $terms, $orgs, $files, (bool) ( $options['with_media'] ?? true ), $public_place );
			$this->import_assignments( $reports, $people );
			$this->import_comments( $reports );
		} catch ( \Throwable $e ) {
			$this->result['warnings'][] = sprintf( __( 'Die Übernahme wurde unterbrochen: %s. Bereits übernommene Daten bleiben erhalten; ein erneuter Start setzt fort, ohne doppelt anzulegen. Zum Zurücksetzen stellen Sie die Sicherung „vor Datenübernahme“ wieder her.', 'feuer-einsatz' ), $e->getMessage() );
			$this->result['interrupted'] = true;
		} finally {
			$this->zip->close();
		}
		$this->result['finished_at'] = gmdate( 'c' );
		$history = get_option( self::HISTORY, array() );
		$history = is_array( $history ) ? $history : array();
		array_unshift( $history, $this->result );
		update_option( self::HISTORY, array_slice( $history, 0, 20 ), false );
		wp_cache_flush();
		return $this->result;
	}

	/** @return true|WP_Error */
	private function open( string $file ) {
		$info = Legacy_Archive_Inspector::inspect( $file );
		if ( is_wp_error( $info ) ) return $info;
		$this->zip = new ZipArchive();
		if ( true !== $this->zip->open( $file, ZipArchive::RDONLY ) ) {
			return new WP_Error( 'feuer_einsatz_legacy_open', __( 'Das Archiv konnte nicht geöffnet werden.', 'feuer-einsatz' ) );
		}
		$manifest = json_decode( (string) $this->zip->getFromName( 'manifest.json' ), true );
		$this->manifest = is_array( $manifest ) ? $manifest : array();
		$this->format = (int) $info['format_version'];
		$home = '';
		foreach ( array( array( 'site', 'home' ), array( 'site', 'url' ), array( 'site', 'home_url' ), array( 'site', 'site_url' ), array( 'home_url' ), array( 'site_url' ), array( 'home' ) ) as $path ) {
			$value = $this->manifest;
			foreach ( $path as $key ) $value = is_array( $value ) ? ( $value[ $key ] ?? null ) : null;
			if ( is_string( $value ) && '' !== $value ) { $home = $value; break; }
		}
		$this->site = '' !== $home ? untrailingslashit( preg_replace( '#^https?://#', '', $home ) ) : 'unbekannt';
		return true;
	}

	/**
	 * Yields the record values of one section, streamed line by line for format 2.
	 *
	 * @return \Generator<int, array<string, mixed>|WP_Error>
	 */
	private function records( string $section ): \Generator {
		if ( 1 === $this->format ) {
			// Older format 1 archives keep the plugin tables at the top level, newer ones under "tables".
			$source = $this->manifest[ $section ] ?? ( $this->manifest['tables'][ $section ] ?? array() );
			$source = is_array( $source ) ? $source : array();
			if ( 'reports' === $section ) {
				// Reports get their permanent number in import order, so import them by date.
				$position = 0;
				$keyed    = array();
				foreach ( $source as $entry ) $keyed[] = array( (string) ( $entry['post']['post_date'] ?? '' ), $position++, $entry );
				usort( $keyed, static fn( array $a, array $b ): int => array( $a[0], $a[1] ) <=> array( $b[0], $b[1] ) );
				$source = array_column( $keyed, 2 );
			}
			foreach ( $source as $entry ) {
				$value = is_array( $entry ) && array_key_exists( 'value', $entry ) && is_array( $entry['value'] ) ? $entry['value'] : $entry;
				Backup_Store::heartbeat();
				if ( is_array( $value ) ) yield $value;
			}
			return;
		}
		$path = (string) ( $this->manifest['records'][ $section ]['path'] ?? '' );
		if ( '' === $path ) return;
		$stream = $this->zip->getStream( $path );
		if ( false === $stream ) {
			yield new WP_Error( 'feuer_einsatz_legacy_section_read', sprintf( __( 'Die Archivsektion %s konnte nicht gelesen werden.', 'feuer-einsatz' ), $section ) );
			return;
		}
		try {
			$line_no = 0;
			while ( false !== ( $line = stream_get_line( $stream, self::MAX_LINE, "\n" ) ) ) {
				++$line_no;
				if ( '' === trim( $line ) ) continue;
				$record = json_decode( $line, true );
				if ( ! is_array( $record ) || ! is_array( $record['value'] ?? null ) ) {
					yield new WP_Error( 'feuer_einsatz_legacy_record_invalid', sprintf( __( 'Zeile %1$d der Archivsektion %2$s ist ungültig.', 'feuer-einsatz' ), $line_no, $section ) );
					return;
				}
				Backup_Store::heartbeat();
				yield $record['value'];
			}
		} finally {
			fclose( $stream );
		}
	}

	private function key( string $source_id ): string {
		return $this->site . '#' . $source_id;
	}

	private function find_imported( string $source_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s LIMIT 1", self::SOURCE_META, $this->key( $source_id ) ) );
	}

	private function slug_taken( string $slug ): bool {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_name = %s LIMIT 1", Report_Type::NAME, $slug ) );
	}

	private function warn( string $message ): void {
		if ( count( $this->result['warnings'] ) < 200 ) $this->result['warnings'][] = $message;
	}

	/** True when one of the old yes/no fields is set ("1", 1, true). */
	private static function flag( array $row, array $fields ): bool {
		foreach ( $fields as $field ) {
			if ( isset( $row[ $field ] ) && ! in_array( $row[ $field ], array( 0, '0', '', false, null ), true ) ) return true;
		}
		return false;
	}

	/** @return array<string, array<int, mixed>> Old post meta as key → values. */
	private static function meta_map( array $report ): array {
		$meta = array();
		foreach ( (array) ( $report['meta'] ?? array() ) as $entry ) {
			if ( is_array( $entry ) && is_string( $entry['key'] ?? null ) ) $meta[ $entry['key'] ][] = $entry['value'] ?? null;
		}
		return $meta;
	}

	/**
	 * Featured image and gallery of an old report.
	 *
	 * @param array<string, array<int, mixed>> $meta
	 * @return array<string, bool>
	 */
	private static function photo_refs( array $meta ): array {
		$ids = array();
		foreach ( array( '_thumbnail_id', '_feu_einsatz_gallery' ) as $key ) {
			$value = $meta[ $key ][0] ?? array();
			if ( is_string( $value ) && str_starts_with( trim( $value ), '[' ) ) {
				$decoded = json_decode( $value, true );
				$value   = is_array( $decoded ) ? $decoded : $value;
			}
			foreach ( (array) $value as $ref ) {
				$ref = is_scalar( $ref ) ? (string) $ref : '';
				if ( '' !== $ref && '0' !== $ref ) $ids[ $ref ] = true;
			}
		}
		return $ids;
	}

	/**
	 * Street lines the old plugin already fetched, so the new map needs no new lookup.
	 *
	 * @param array<string, array<int, mixed>> $meta
	 * @return array<int, mixed>
	 */
	private static function legacy_geometry( array $meta ): array {
		$lines = $meta['_feu_einsatz_street_geometry_final'][0] ?? null;
		if ( is_string( $lines ) ) $lines = json_decode( $lines, true );
		if ( ! is_array( $lines ) ) return array();
		$valid = array();
		foreach ( $lines as $line ) {
			if ( is_array( $line ) && is_array( $line['points'] ?? null ) && count( $line['points'] ) >= 2 ) $valid[] = $line;
		}
		return count( $valid ) <= 500 ? $valid : array();
	}

	/** @return array<string, bool> Attachment IDs of the map images the old plugin generated. */
	private function map_image_ids(): array {
		$ids = array();
		foreach ( $this->records( 'reports' ) as $report ) {
			if ( is_wp_error( $report ) ) continue;
			$ref = self::meta_map( $report )['_feu_einsatz_generated_map_thumbnail_id'][0] ?? '';
			if ( is_scalar( $ref ) && '' !== (string) $ref && '0' !== (string) $ref ) $ids[ (string) $ref ] = true;
		}
		foreach ( $this->records( 'attachments' ) as $attachment ) {
			if ( is_wp_error( $attachment ) ) continue;
			$file = basename( (string) ( $attachment['attached_file'] ?? '' ) );
			if ( str_starts_with( $file, 'feuer-einsatzberichte-map-' ) ) $ids[ (string) ( $attachment['id'] ?? '' ) ] = true;
		}
		return $ids;
	}

	/** Takes over the old settings that have a counterpart here, without overwriting saved settings. */
	private function import_settings(): void {
		if ( 1 !== $this->format || ! is_array( $this->manifest['options'] ?? null ) ) return;
		$old  = $this->manifest['options'];
		$city = trim( sanitize_text_field( (string) ( $old['feu_einsatz_area_station_city'] ?? '' ) ) );
		if ( '' === $city || false !== get_option( \FeuerEinsatz\Settings\Settings::GENERAL, false ) ) return;
		$general = \FeuerEinsatz\Settings\Settings::sanitize( \FeuerEinsatz\Settings\Settings::GENERAL, array( 'default_city' => $city ) );
		if ( update_option( \FeuerEinsatz\Settings\Settings::GENERAL, $general ) ) ++$this->result['created']['settings'];
	}

	/**
	 * Re-encodes a photo above the upload limit as a smaller JPEG.
	 *
	 * @return string|false Path of the smaller copy, or false when it cannot be made.
	 */
	private function shrink_photo( string $path ) {
		if ( ! function_exists( 'wp_get_image_editor' ) ) return false;
		$editor = wp_get_image_editor( $path );
		if ( is_wp_error( $editor ) ) return false;
		$target = preg_replace( '/\.[A-Za-z0-9]+$/', '', $path ) . '-reduced.jpg';
		$editor->resize( self::PHOTO_SHRINK_PX, self::PHOTO_SHRINK_PX, false );
		$editor->set_quality( 85 );
		$saved = $editor->save( $target, 'image/jpeg' );
		clearstatcache();
		if ( is_wp_error( $saved ) || ! is_file( $target ) || filesize( $target ) > self::PHOTO_MAX_BYTES ) {
			@unlink( $target ); // phpcs:ignore
			return false;
		}
		return $target;
	}

	/** @return array{terms: array<string, int>, keyword_terms: array<string, int>} */
	private function import_terms(): array {
		$map = array( 'terms' => array(), 'keyword_terms' => array() );
		$parents = array();
		foreach ( array( 'keyword_terms', 'terms' ) as $section ) {
			foreach ( $this->records( $section ) as $term ) {
				if ( is_wp_error( $term ) ) throw new \RuntimeException( $term->get_error_message() );
				$taxonomy = (string) ( $term['taxonomy'] ?? '' );
				if ( '' !== $taxonomy && ! in_array( $taxonomy, array( 'category', 'einsatz_stichwort', 'stichwort', 'feu_einsatz_stichwort' ), true ) && 'terms' === $section ) continue;
				$name = trim( (string) ( $term['name'] ?? '' ) );
				$id   = (string) ( $term['term_id'] ?? $term['id'] ?? '' );
				if ( '' === $name || '' === $id ) continue;
				if ( 'terms' === $section && in_array( strtolower( $name ), array( 'uncategorized', 'allgemein', 'unkategorisiert' ), true ) ) continue;
				$slug = sanitize_title( (string) ( $term['slug'] ?? $name ) );
				$found = get_term_by( 'slug', $slug, Category_Taxonomy::NAME ) ?: get_term_by( 'name', $name, Category_Taxonomy::NAME );
				if ( $found ) {
					$map[ $section ][ $id ] = (int) $found->term_id;
				} else {
					$created = wp_insert_term( $name, Category_Taxonomy::NAME, array( 'slug' => $slug, 'description' => (string) ( $term['description'] ?? '' ) ) );
					if ( is_wp_error( $created ) ) {
						$this->warn( sprintf( __( 'Kategorie „%1$s“ konnte nicht angelegt werden: %2$s', 'feuer-einsatz' ), $name, $created->get_error_message() ) );
						continue;
					}
					$map[ $section ][ $id ] = (int) $created['term_id'];
					++$this->result['created']['categories'];
				}
				$parent = (string) ( $term['parent'] ?? '0' );
				if ( '' !== $parent && '0' !== $parent ) $parents[] = array( $section, $id, $parent );
			}
		}
		foreach ( $parents as [ $section, $id, $parent ] ) {
			if ( isset( $map[ $section ][ $parent ] ) && $map[ $section ][ $parent ] !== $map[ $section ][ $id ] ) {
				$term = get_term( $map[ $section ][ $id ], Category_Taxonomy::NAME );
				if ( $term && ! is_wp_error( $term ) && 0 === (int) $term->parent ) wp_update_term( $term->term_id, Category_Taxonomy::NAME, array( 'parent' => $map[ $section ][ $parent ] ) );
			}
		}
		return $map;
	}

	/** @return array<string, int> */
	private function import_organizations(): array {
		global $wpdb;
		$table = Schema::table_names()['organizations'];
		$map = array();
		foreach ( $this->records( 'organizations' ) as $org ) {
			if ( is_wp_error( $org ) ) throw new \RuntimeException( $org->get_error_message() );
			$name = trim( sanitize_text_field( (string) ( $org['name'] ?? '' ) ) );
			$id   = (string) ( $org['id'] ?? '' );
			if ( '' === $name || '' === $id ) continue;
			$name = mb_substr( $name, 0, 100 );
			$existing = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE LOWER(name) = LOWER(%s) LIMIT 1", $name ) );
			if ( $existing ) {
				$map[ $id ] = (int) $existing;
				continue;
			}
			$color = sanitize_hex_color( (string) ( $org['color'] ?? '' ) ) ?: '#0a4b78';
			$now = current_time( 'mysql', true );
			$ok = $wpdb->insert( $table, array( 'uuid' => wp_generate_uuid4(), 'name' => $name, 'color' => $color, 'post_link' => esc_url_raw( (string) ( $org['post_link'] ?? '' ) ), 'is_archived' => ! empty( $org['is_archived'] ) ? 1 : 0, 'sort_order' => (int) ( $org['sort_order'] ?? 0 ), 'created_at' => $now, 'updated_at' => $now ) );
			if ( false === $ok ) {
				$this->warn( sprintf( __( 'Kraft vor Ort „%s“ konnte nicht angelegt werden.', 'feuer-einsatz' ), $name ) );
				continue;
			}
			$map[ $id ] = (int) $wpdb->insert_id;
			++$this->result['created']['organizations'];
		}
		return $map;
	}

	/** @return array<string, array{id: int, name: string}> */
	private function import_people(): array {
		global $wpdb;
		$table = Schema::table_names()['people'];
		$map = array();
		foreach ( $this->records( 'participants' ) as $person ) {
			if ( is_wp_error( $person ) ) throw new \RuntimeException( $person->get_error_message() );
			$id = (string) ( $person['id'] ?? '' );
			if ( '' === $id || ! ctype_digit( $id ) ) continue;
			$first = mb_substr( sanitize_text_field( (string) ( $person['vorname'] ?? $person['first_name'] ?? '' ) ), 0, 150 );
			$last  = mb_substr( sanitize_text_field( (string) ( $person['nachname'] ?? $person['last_name'] ?? '' ) ), 0, 150 );
			if ( '' === trim( $first . $last ) ) continue;
			// Deleted in the old plugin: not brought back, and their participations are skipped too.
			if ( self::flag( $person, array( 'is_deleted', 'deleted' ) ) ) {
				++$this->result['skipped']['people_deleted'];
				continue;
			}
			$name = trim( $first . ' ' . $last );
			$existing = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE source_plugin = %s AND source_id = %d LIMIT 1", 'legacy', (int) $id ) );
			// Same person already synced from the Mannschaft plugin on this site.
			$external = (string) ( $person['external_id'] ?? '' );
			if ( ! $existing && 'mannschaft' === ( $person['external_provider'] ?? '' ) && ctype_digit( $external ) ) {
				$existing = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE source_plugin = %s AND source_id = %d LIMIT 1", 'mannschaft', (int) $external ) );
			}
			// Same name entered on this site by hand. Two old records with one name stay two people.
			if ( ! $existing ) {
				$existing = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE first_name = %s AND last_name = %s AND source_plugin <> %s ORDER BY id ASC LIMIT 1", $first, $last, 'legacy' ) );
			}
			if ( $existing ) {
				$map[ $id ] = array( 'id' => (int) $existing, 'name' => $name );
				continue;
			}
			$now = current_time( 'mysql', true );
			$functions = array();
			foreach ( array( 'funktion', 'funktionen', 'function', 'member_function', 'default_functions' ) as $field ) {
				$value = $person[ $field ] ?? '';
				if ( is_string( $value ) && str_starts_with( trim( $value ), '[' ) ) {
					$decoded = json_decode( $value, true );
					$value   = is_array( $decoded ) ? $decoded : $value;
				}
				if ( ! empty( $value ) ) $functions = array_merge( $functions, array_map( 'trim', is_array( $value ) ? array_filter( $value, 'is_scalar' ) : explode( ',', (string) $value ) ) );
			}
			$functions = array_values( array_unique( array_filter( array_map( 'sanitize_text_field', $functions ) ) ) );
			$rank      = (string) ( $person['rank_title'] ?? $person['dienstgrad'] ?? $person['rank'] ?? '' );
			$status    = self::flag( $person, array( 'is_archived', 'archived' ) ) || ( isset( $person['aktiv'] ) && ! $person['aktiv'] ) ? 'archived' : 'active';
			$ok = $wpdb->insert( $table, array( 'uuid' => wp_generate_uuid4(), 'source_plugin' => 'legacy', 'source_id' => (int) $id, 'first_name' => $first, 'last_name' => $last, 'job_title' => mb_substr( sanitize_text_field( (string) ( $person['job_title'] ?? '' ) ), 0, 191 ), 'rank_title' => mb_substr( sanitize_text_field( $rank ), 0, 191 ), 'function_values' => wp_json_encode( $functions ), 'education_values' => '[]', 'lehrgang_values' => '[]', 'profile_status' => $status, 'source_hash' => '', 'created_at' => $now, 'updated_at' => $now ) );
			if ( false === $ok ) {
				$this->warn( sprintf( __( 'Teilnehmer „%s“ konnte nicht angelegt werden.', 'feuer-einsatz' ), $name ) );
				continue;
			}
			$map[ $id ] = array( 'id' => (int) $wpdb->insert_id, 'name' => $name );
			++$this->result['created']['people'];
		}
		return $map;
	}

	/** @return array<string, string> Source attachment ID → archive entry name of the original file. */
	private function attachment_files(): array {
		$map = array();
		foreach ( $this->records( 'attachments' ) as $attachment ) {
			if ( is_wp_error( $attachment ) ) throw new \RuntimeException( $attachment->get_error_message() );
			$id = (string) ( $attachment['id'] ?? '' );
			$candidates = array();
			if ( ! empty( $attachment['attached_file'] ) ) $candidates[] = (string) $attachment['attached_file'];
			foreach ( (array) ( $attachment['files'] ?? array() ) as $f ) {
				$candidates[] = is_array( $f ) ? (string) ( $f['path'] ?? $f['file'] ?? '' ) : (string) $f;
			}
			foreach ( $candidates as $candidate ) {
				$candidate = ltrim( str_replace( '\\', '/', $candidate ), '/' );
				foreach ( array( $candidate, 'uploads/' . $candidate ) as $entry ) {
					if ( '' !== $candidate && ! str_contains( $entry, '../' ) && false !== $this->zip->locateName( $entry ) ) {
						$map[ $id ] = $entry;
						break 2;
					}
				}
			}
		}
		return $map;
	}

	/**
	 * @param array{terms: array<string, int>, keyword_terms: array<string, int>} $terms
	 * @param array<string, int>    $orgs
	 * @param array<string, string> $files
	 * @param string                $public_place 'street' or 'hidden'.
	 * @return array<string, int> Source report ID → local report ID.
	 */
	private function import_reports( array $terms, array $orgs, array $files, bool $with_media, string $public_place = 'hidden' ): array {
		$map = array();
		$authors = array();
		foreach ( $this->records( 'reports' ) as $report ) {
			if ( is_wp_error( $report ) ) throw new \RuntimeException( $report->get_error_message() );
			$id   = (string) ( $report['id'] ?? '' );
			$post = is_array( $report['post'] ?? null ) ? $report['post'] : array();
			if ( '' === $id || '' === trim( (string) ( $post['post_title'] ?? '' ) ) ) {
				$this->warn( __( 'Ein Einsatz ohne Quell-ID oder Titel wurde übersprungen.', 'feuer-einsatz' ) );
				continue;
			}
			$existing = $this->find_imported( $id );
			if ( $existing ) {
				$map[ $id ] = $existing;
				++$this->result['skipped']['reports_existing'];
				continue;
			}
			$status = (string) ( $post['post_status'] ?? 'draft' );
			if ( 'trash' === $status ) {
				++$this->result['skipped']['reports_trash'];
				continue;
			}
			$status = in_array( $status, array( 'draft', 'pending', 'publish', 'private', 'future' ), true ) ? $status : 'draft';
			$login = (string) ( $post['author_login'] ?? '' );
			if ( ! isset( $authors[ $login ] ) ) {
				$user = '' !== $login ? get_user_by( 'login', $login ) : false;
				$authors[ $login ] = $user ? (int) $user->ID : get_current_user_id();
			}
			$meta = self::meta_map( $report );
			$postarr = array(
				'post_type'    => Report_Type::NAME,
				'post_status'  => $status,
				'post_title'   => wp_slash( (string) $post['post_title'] ),
				'post_content' => wp_slash( (string) ( $post['post_content'] ?? '' ) ),
				'post_excerpt' => wp_slash( (string) ( $post['post_excerpt'] ?? '' ) ),
				'post_name'    => sanitize_title( (string) ( $post['post_name'] ?? '' ) ),
				'post_author'  => $authors[ $login ],
				'comment_status' => (string) ( $post['comment_status'] ?? 'closed' ),
			);
			// Keep the old ID where it is free, so short links ?p=ID stay the same.
			if ( preg_match( '/^[1-9][0-9]{0,18}$/D', $id ) ) $postarr['import_id'] = (int) $id;
			foreach ( array( 'post_date', 'post_date_gmt', 'post_modified', 'post_modified_gmt' ) as $date_field ) {
				if ( ! empty( $post[ $date_field ] ) && preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', (string) $post[ $date_field ] ) ) $postarr[ $date_field ] = (string) $post[ $date_field ];
			}
			$new_id = wp_insert_post( $postarr, true );
			if ( is_wp_error( $new_id ) ) {
				$this->warn( sprintf( __( 'Einsatz „%1$s“ konnte nicht angelegt werden: %2$s', 'feuer-einsatz' ), (string) $post['post_title'], $new_id->get_error_message() ) );
				continue;
			}
			$map[ $id ] = (int) $new_id;
			update_post_meta( $new_id, self::SOURCE_META, $this->key( $id ) );
			update_post_meta( $new_id, self::ORIGINAL, wp_slash( $meta ) );
			++$this->result['created']['reports'];

			$term_ids = array();
			foreach ( array( 'stichworte' => 'keyword_terms', 'categories' => 'terms' ) as $field => $section ) {
				foreach ( (array) ( $report[ $field ] ?? array() ) as $ref ) {
					$ref = is_array( $ref ) ? (string) ( $ref['term_id'] ?? $ref['id'] ?? '' ) : (string) $ref;
					if ( isset( $terms[ $section ][ $ref ] ) ) $term_ids[] = $terms[ $section ][ $ref ];
				}
			}
			if ( $term_ids ) wp_set_object_terms( $new_id, array_values( array_unique( $term_ids ) ), Category_Taxonomy::NAME );
			$this->keep_address( (int) $new_id, $id, $report, $meta, $terms );

			$org_ids = array();
			$org_refs = $meta['_feu_einsatz_organisationen'][0] ?? array();
			if ( is_string( $org_refs ) ) {
				$decoded  = json_decode( $org_refs, true );
				$org_refs = is_array( $decoded ) ? $decoded : array_map( 'trim', explode( ',', $org_refs ) );
			}
			foreach ( (array) $org_refs as $ref ) {
				if ( ! is_scalar( $ref ) ) continue;
				if ( isset( $orgs[ (string) $ref ] ) ) $org_ids[] = $orgs[ (string) $ref ];
			}
			if ( $org_ids ) update_post_meta( $new_id, '_feuer_einsatz_organization_ids', array_values( array_unique( $org_ids ) ) );

			$place = $this->place_from_meta( $meta, (string) ( $post['post_date'] ?? '' ) );
			$place_saved = false;
			if ( $place ) {
				$saved = ( new Place_Service() )->save_private( (int) $new_id, $place );
				if ( is_wp_error( $saved ) ) $this->warn( sprintf( __( 'Einsatzort von „%1$s“ wurde nicht übernommen: %2$s', 'feuer-einsatz' ), (string) $post['post_title'], $saved->get_error_message() ) );
				else $place_saved = '' !== $place['street'];
			}
			// The street was public in the old plugin; keep it that way only when asked to.
			update_post_meta( $new_id, '_feuer_einsatz_public_place_mode', 'street' === $public_place && $place_saved ? 'street' : 'hidden' );
			$lines = $place_saved ? self::legacy_geometry( $meta ) : array();
			if ( $lines ) {
				$geometry = ( new \FeuerEinsatz\Maps\Geometry_Repository() )->save( (int) $new_id, $place['street'], $place['city'], $lines, 'legacy_import_v1' );
				if ( true === $geometry ) ++$this->result['created']['geometries'];
			}
			$number = ( new Report_Number() )->ensure( (int) $new_id );
			if ( is_wp_error( $number ) ) $this->warn( sprintf( __( 'Einsatznummer für „%1$s“ wurde nicht vergeben: %2$s', 'feuer-einsatz' ), (string) $post['post_title'], $number->get_error_message() ) );

			if ( $with_media ) $this->import_photos( (int) $new_id, $meta, $files, (string) $post['post_title'] );
		}
		return $map;
	}

	/**
	 * Remembers what the old public address needs: old ID (for ?p=), main keyword and,
	 * for reports shown at /einsaetze/{stichwort}/{slug}/, the keyword part of the address.
	 *
	 * @param array<string, mixed>               $report Old report record.
	 * @param array<string, array<int, mixed>>   $meta   Old meta.
	 * @param array<string, array<string, int>>  $terms  Old term ID => new term ID.
	 */
	private function keep_address( int $new_id, string $old_id, array $report, array $meta, array $terms ): void {
		if ( preg_match( '/^[1-9][0-9]{0,18}$/D', $old_id ) ) update_post_meta( $new_id, Legacy_Routes::LEGACY_META, $old_id );
		$keyword_ids = array();
		foreach ( (array) ( $report['stichworte'] ?? array() ) as $ref ) {
			$ref = is_array( $ref ) ? (string) ( $ref['term_id'] ?? $ref['id'] ?? '' ) : (string) $ref;
			if ( isset( $terms['keyword_terms'][ $ref ] ) ) $keyword_ids[] = $terms['keyword_terms'][ $ref ];
		}
		$primary_ref = (string) ( $meta['_feu_einsatz_primary_stichwort_id'][0] ?? '' );
		$primary = $terms['keyword_terms'][ $primary_ref ] ?? ( $keyword_ids[0] ?? 0 );
		if ( $primary ) update_post_meta( $new_id, Legacy_Routes::PRIMARY_META, (int) $primary );
		$prefix = Legacy_Address::prefix( $meta, $primary ? self::term_slug( (int) $primary ) : '' );
		if ( '' !== $prefix ) update_post_meta( $new_id, Legacy_Routes::PREFIX_META, $prefix );
	}

	private static function term_slug( int $term_id ): string {
		$term = get_term( $term_id, Category_Taxonomy::NAME );
		return $term && ! is_wp_error( $term ) ? (string) $term->slug : '';
	}

	/**
	 * Picks date, time and address from the old meta keys. Unknown keys stay in _feuer_einsatz_legacy_meta.
	 *
	 * @param array<string, array<int, mixed>> $meta
	 * @return array<string, string>|null
	 */
	private function place_from_meta( array $meta, string $post_date ): ?array {
		$find = static function ( array $patterns ) use ( $meta ): string {
			foreach ( $meta as $key => $values ) {
				$plain = strtolower( (string) $key );
				foreach ( $patterns as $pattern ) {
					if ( preg_match( $pattern, $plain ) && is_scalar( $values[0] ?? null ) && '' !== trim( (string) $values[0] ) ) return trim( (string) $values[0] );
				}
			}
			return '';
		};
		$date = $find( array( '/^_?feu_einsatz_(einsatz)?datum$/', '/^_?feu_einsatz_.*(datum|date)$/' ) );
		$time = $find( array( '/^_?feu_einsatz_(einsatz)?(uhrzeit|zeit|time)$/', '/^_?feu_einsatz_.*(uhrzeit|beginn|alarm)/' ) );
		if ( preg_match( '/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2})/', $date, $m ) ) {
			$date = $m[1];
			$time = '' !== $time ? $time : $m[2];
		} elseif ( preg_match( '/^(\d{1,2})\.(\d{1,2})\.(\d{4})$/', $date, $m ) ) {
			$date = sprintf( '%04d-%02d-%02d', $m[3], $m[2], $m[1] );
		}
		if ( preg_match( '/^(\d{1,2}):(\d{2})/', $time, $m ) ) $time = sprintf( '%02d:%02d', $m[1], $m[2] );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $date ) || ! preg_match( '/^\d{2}:\d{2}$/D', $time ) ) {
			if ( preg_match( '/^(\d{4}-\d{2}-\d{2}) (\d{2}:\d{2})/', $post_date, $m ) ) {
				$date = preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $date ) ? $date : $m[1];
				$time = preg_match( '/^\d{2}:\d{2}$/D', $time ) ? $time : $m[2];
			} else {
				$date = '';
				$time = '';
			}
		}
		$place = array(
			'label'        => $find( array( '/(einsatzort|ortsbezeichnung|location)$/' ) ),
			'street'       => $find( array( '/(strasse|straße|street)$/' ) ),
			'house_number' => $find( array( '/(hausnummer|hausnr|house_number)$/' ) ),
			'postal_code'  => $find( array( '/(plz|postleitzahl|postal_code|zip)$/' ) ),
			'city'         => $find( array( '/_(ort|stadt|city)$/' ) ),
			'district'     => $find( array( '/(stadtteil|ortsteil|district)$/' ) ),
			'event_date'   => $date,
			'event_time'   => $time,
			'latitude'     => $find( array( '/(lat|latitude|breitengrad)$/' ) ),
			'longitude'    => $find( array( '/(lng|lon|longitude|laengengrad|längengrad)$/' ) ),
		);
		if ( '' === $place['city'] ) $place['city'] = (string) \FeuerEinsatz\Settings\Settings::get( \FeuerEinsatz\Settings\Settings::GENERAL, 'default_city' );
		if ( ! is_numeric( $place['latitude'] ) || ! is_numeric( $place['longitude'] ) ) {
			$place['latitude']  = '';
			$place['longitude'] = '';
		}
		return '' === $date && '' === $place['street'] ? null : $place;
	}

	/**
	 * @param array<string, array<int, mixed>> $meta
	 * @param array<string, string>            $files
	 */
	private function import_photos( int $report_id, array $meta, array $files, string $title ): void {
		$ids = self::photo_refs( $meta );
		foreach ( array_keys( $ids ) as $ref ) {
			// Map images of the old plugin are not photos; the map is drawn anew.
			if ( isset( $this->map_images[ (string) $ref ] ) ) {
				unset( $ids[ $ref ] );
				++$this->result['skipped']['map_images'];
			}
		}
		if ( ! $ids ) return;
		$service = new Photo_Service();
		$tmp_dir = trailingslashit( get_temp_dir() ) . 'feuer-einsatz-import-' . wp_generate_password( 8, false );
		wp_mkdir_p( $tmp_dir );
		try {
			foreach ( array_keys( $ids ) as $ref ) {
				if ( ! isset( $files[ $ref ] ) ) {
					++$this->result['skipped']['photos'];
					$this->warn( sprintf( __( 'Foto %1$s zu „%2$s“ fehlt im Archiv.', 'feuer-einsatz' ), $ref, $title ) );
					continue;
				}
				$target = $tmp_dir . '/' . sanitize_file_name( basename( $files[ $ref ] ) );
				$in = $this->zip->getStream( $files[ $ref ] );
				$out = $in ? fopen( $target, 'wb' ) : false;
				if ( ! $in || ! $out ) {
					++$this->result['skipped']['photos'];
					continue;
				}
				stream_copy_to_stream( $in, $out );
				fclose( $in );
				fclose( $out );
				$source = $target;
				clearstatcache();
				if ( filesize( $target ) > self::PHOTO_MAX_BYTES ) {
					$reduced = $this->shrink_photo( $target );
					if ( false !== $reduced ) {
						$source = $reduced;
						++$this->result['created']['photos_reduced'];
					}
				}
				$added = $service->import_file( $report_id, $source );
				@unlink( $target ); // phpcs:ignore
				if ( $source !== $target ) @unlink( $source ); // phpcs:ignore
				if ( is_wp_error( $added ) ) {
					++$this->result['skipped']['photos'];
					$this->warn( sprintf( __( 'Foto %1$s zu „%2$s“ wurde nicht übernommen: %3$s', 'feuer-einsatz' ), basename( $files[ $ref ] ), $title, $added->get_error_message() ) );
					continue;
				}
				++$this->result['created']['photos'];
			}
		} finally {
			@rmdir( $tmp_dir ); // phpcs:ignore
		}
	}

	/**
	 * @param array<string, int>                             $reports
	 * @param array<string, array{id: int, name: string}>    $people
	 */
	private function import_assignments( array $reports, array $people ): void {
		global $wpdb;
		$table = Schema::table_names()['assignments'];
		foreach ( $this->records( 'stats' ) as $row ) {
			if ( is_wp_error( $row ) ) throw new \RuntimeException( $row->get_error_message() );
			$report = $reports[ (string) ( $row['post_id'] ?? $row['report_id'] ?? '' ) ] ?? 0;
			$person = $people[ (string) ( $row['teilnehmer_id'] ?? '' ) ] ?? null;
			if ( ! $report || ! $person ) {
				++$this->result['skipped']['assignments'];
				continue;
			}
			$exists = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE report_id = %d AND person_id = %d", $report, $person['id'] ) );
			if ( $exists ) {
				++$this->result['skipped']['assignments'];
				continue;
			}
			$created = (string) ( $row['created_at'] ?? '' );
			$function = mb_substr( sanitize_text_field( (string) ( $row['funktion'] ?? '' ) ), 0, 191 );
			$ok = $wpdb->insert( $table, array( 'uuid' => wp_generate_uuid4(), 'report_id' => $report, 'person_id' => $person['id'], 'function_label' => '' !== $function ? $function : 'Mannschaft', 'person_name_snapshot' => mb_substr( $person['name'], 0, 301 ), 'created_at' => preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $created ) ? $created : current_time( 'mysql', true ) ) );
			if ( false === $ok ) {
				++$this->result['skipped']['assignments'];
				continue;
			}
			++$this->result['created']['assignments'];
		}
	}

	/** @param array<string, int> $reports */
	private function import_comments( array $reports ): void {
		global $wpdb;
		$map = array();
		foreach ( $this->records( 'comments' ) as $comment ) {
			if ( is_wp_error( $comment ) ) throw new \RuntimeException( $comment->get_error_message() );
			$source_post = (string) ( $comment['comment_post_ID'] ?? $comment['post_id'] ?? '' );
			$source_id   = (string) ( $comment['comment_ID'] ?? $comment['id'] ?? '' );
			if ( ! isset( $reports[ $source_post ] ) || '' === $source_id ) {
				++$this->result['skipped']['comments'];
				continue;
			}
			$key = $this->key( 'c' . $source_id );
			$existing = (int) $wpdb->get_var( $wpdb->prepare( "SELECT comment_id FROM {$wpdb->commentmeta} WHERE meta_key = %s AND meta_value = %s LIMIT 1", self::SOURCE_META, $key ) );
			if ( $existing ) {
				$map[ $source_id ] = $existing;
				continue;
			}
			$data = array( 'comment_post_ID' => $reports[ $source_post ] );
			foreach ( array( 'comment_author', 'comment_author_email', 'comment_author_url', 'comment_content', 'comment_date', 'comment_date_gmt', 'comment_approved', 'comment_type' ) as $field ) {
				if ( isset( $comment[ $field ] ) && is_scalar( $comment[ $field ] ) ) $data[ $field ] = (string) $comment[ $field ];
			}
			$parent = (string) ( $comment['comment_parent'] ?? '0' );
			if ( isset( $map[ $parent ] ) ) $data['comment_parent'] = $map[ $parent ];
			$new = wp_insert_comment( wp_slash( $data ) );
			if ( ! $new ) {
				++$this->result['skipped']['comments'];
				continue;
			}
			add_comment_meta( $new, self::SOURCE_META, $key );
			$map[ $source_id ] = (int) $new;
			++$this->result['created']['comments'];
		}
	}

	/** @return array<int, array<string, mixed>> */
	public static function history(): array {
		$history = get_option( self::HISTORY, array() );
		return is_array( $history ) ? $history : array();
	}
}
