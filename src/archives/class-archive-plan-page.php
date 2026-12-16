<?php
/** Plans one descriptor from a staged, verified archive index. */
namespace FeuerEinsatz\Archives;

use WP_Error;
use ZipArchive;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Archive_Plan_Page {
	/**
	 * The caller must bind both the staged index and ZIP to the same verified
	 * archive digest before using or persisting the returned checkpoint.
	 *
	 * @return array{offset: int, done: bool, kind: string, decisions: array}|WP_Error
	 */
	public function plan( ZipArchive $zip, $index_stream, int $offset ) {
		$page = ( new Portable_Index_Page() )->read( $index_stream, $offset, 1 );
		if ( is_wp_error( $page ) ) return $page;
		if ( $page['done'] ) return array( 'offset' => $page['offset'], 'done' => true, 'kind' => '', 'decisions' => array() );
		$descriptor = $page['descriptors'][0];
		$kind = $descriptor['kind'];
		if ( 'media' === $kind ) {
			$path = $descriptor['path'];
			$size = $descriptor['size'] ?? null;
			if ( ! preg_match( '#^media/[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}/[A-Za-z0-9._-]+$#D', $path ) || ! is_int( $size ) || $size < 0 ) {
				return new WP_Error( 'feuer_einsatz_archive_plan_media_descriptor_invalid', __( 'Ein Mediendatei-Eintrag im Archivindex enthält einen ungültigen Pfad oder eine ungültige Größe. Der Plan wurde gestoppt.', 'feuer-einsatz' ) );
			}
			$stat = $zip->statName( $path );
			if ( ! is_array( $stat ) || (int) $stat['size'] !== $size ) {
				return new WP_Error( 'feuer_einsatz_archive_plan_media_missing', sprintf( __( 'Die Mediendatei %s fehlt im Archiv oder ihre Größe stimmt nicht. Der Plan wurde gestoppt.', 'feuer-einsatz' ), $path ) );
			}
			// Contents are checked against the verified index and media records.
			return array( 'offset' => $page['offset'], 'done' => false, 'kind' => $kind, 'decisions' => array() );
		}
		$decisions = ( new Archive_Plan_Batch() )->plan( $zip, $descriptor );
		if ( is_wp_error( $decisions ) ) return $decisions;
		return array( 'offset' => $page['offset'], 'done' => false, 'kind' => $kind, 'decisions' => $decisions );
	}
}
