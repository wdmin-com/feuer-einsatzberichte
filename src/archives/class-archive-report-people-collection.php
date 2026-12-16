<?php
/** Incrementally collects the profiles referenced by one sealed report search. */
namespace FeuerEinsatz\Archives;

use WP_Error;
use ZipArchive;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Archive_Report_People_Collection {
	/** Caller must own the job lease and persist each returned state. @return array|WP_Error */
	public function next( string $job, string $archive, array $collection, $state ) {
		$hash = $collection['archive_sha256'] ?? null; $index_hash = $collection['index_sha256'] ?? null; $assignments = $collection['assignments'] ?? null;
		if ( ! is_string( $hash ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $hash ) || ! is_string( $index_hash ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $index_hash ) || ! is_array( $assignments ) || ! array_is_list( $assignments ) || count( $assignments ) > 1000 ) return self::error( 'input', 'Die Archivdaten für die Teilnehmerprofilsuche sind ungültig.' );
		$wanted = array(); foreach ( $assignments as $assignment ) { $id = $assignment['data']['person_uuid'] ?? null; if ( ! is_string( $id ) || 1 !== preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/iD', $id ) || isset( $wanted[strtolower( $id )] ) ) return self::error( 'input', 'Die archivierten Teilnehmerzuordnungen enthalten ungültige oder doppelte Personen-IDs.' ); $wanted[strtolower( $id )] = true; }
		if ( null === $state ) $state = array( 'offset' => 0, 'done' => false, 'people' => array() );
		if ( ! is_array( $state ) || count( $state ) !== 3 || ! is_int( $state['offset'] ?? null ) || $state['offset'] < 0 || ! is_bool( $state['done'] ?? null ) || ! is_array( $state['people'] ?? null ) || ! array_is_list( $state['people'] ) || count( $state['people'] ) > count( $wanted ) ) return self::error( 'state', 'Der gespeicherte Stand der Teilnehmerprofilsuche ist ungültig. Starten Sie die Suche erneut.' );
		$index = ( new Portable_Index_Stage() )->stage( $job, $archive, $hash ); if ( is_wp_error( $index ) ) return $index;
		if ( ! hash_equals( $index_hash, $index['sha256'] ) ) return self::error( 'index_changed', 'Der Archivindex der Teilnehmerprofilsuche wurde verändert.' );
		$size = filesize( $index['path'] ); if ( false === $size || $state['offset'] > $size || ( $state['done'] && $state['offset'] !== $size ) ) return self::error( 'state', 'Der gespeicherte Stand der Teilnehmerprofilsuche ist unvollständig.' );
		if ( ! $state['done'] ) {
			$stream = fopen( $index['path'], 'rb' ); if ( false === $stream ) return self::error( 'index_open', 'Der Archivindex konnte für die Teilnehmerprofilsuche nicht geöffnet werden.' );
			$zip = new ZipArchive(); if ( true !== $zip->open( $archive, ZipArchive::CHECKCONS ) ) { fclose( $stream ); return self::error( 'archive_open', 'Das Archiv konnte für die Teilnehmerprofilsuche nicht geöffnet werden.' ); }
			try { $page = ( new Archive_People_Scan() )->next( $zip, $stream, $state['offset'], array_keys( $wanted ) ); } finally { $zip->close(); fclose( $stream ); }
			if ( is_wp_error( $page ) ) return $page;
			$state['offset'] = $page['offset']; $state['done'] = $page['done']; $state['people'] = array_merge( $state['people'], $page['people'] );
		}
		$seen = array(); foreach ( $state['people'] as $person ) { $id = is_array( $person ) ? ( $person['uuid'] ?? null ) : null; if ( ! is_string( $id ) || ! isset( $wanted[strtolower( $id )] ) || isset( $seen[strtolower( $id )] ) ) return self::error( 'duplicate', 'Ein archiviertes Teilnehmerprofil ist doppelt oder gehört nicht zu diesem Einsatz. Die Suche wurde gestoppt.' ); $seen[strtolower( $id )] = true; }
		$json = wp_json_encode( $state['people'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ); if ( ! is_string( $json ) || strlen( $json ) > 8388608 ) return self::error( 'too_large', 'Die archivierten Teilnehmerprofile überschreiten 8 MiB oder enthalten ungültiges UTF-8. Die Suche wurde gestoppt.' );
		if ( $state['done'] && count( $seen ) !== count( $wanted ) ) return self::error( 'missing', 'Mindestens ein Teilnehmerprofil der historischen Zuordnungen fehlt im Archiv. Es wurde keine Wiederherstellung begonnen.' );
		$actual = is_link( $archive ) ? false : hash_file( 'sha256', $archive ); $actual_index = is_link( $index['path'] ) ? false : hash_file( 'sha256', $index['path'] );
		if ( ! is_string( $actual ) || ! hash_equals( $hash, $actual ) || ! is_string( $actual_index ) || ! hash_equals( $index_hash, $actual_index ) ) return self::error( 'archive_changed', 'Das Archiv oder sein Index wurde während der Teilnehmerprofilsuche verändert. Starten Sie die Suche erneut.' );
		return $state;
	}
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_archive_people_collection_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
