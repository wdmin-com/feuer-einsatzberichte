<?php
/** Coordinates retryable preparation of a report from a verified archive. */
namespace FeuerEinsatz\Archives;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Report_Restore_Preparation {
	/**
	 * Caller must verify the archive, confirm its plan and review all mappings.
	 * This prepares a draft only; supplied media must already be restored. It does not restore assignments,
	 * comments, all post fields or publication state. No transaction may already
	 * be open on the WordPress DB connection.
	 * @return array{id:int,stage:string,metadata:string,categories:string,number:string}|WP_Error
	 */
	public function prepare( array $record, int $author_id, array $media_records = array() ) {
		if ( ! current_user_can( 'manage_options' ) ) return self::error( 'forbidden', 'Sie dürfen archivierte Einsätze nicht für die Wiederherstellung vorbereiten.' );
		$mapping = ( new Report_Restore_Mapping() )->resolve( $record, $author_id );
		if ( is_wp_error( $mapping ) ) return $mapping;
		if ( ! $media_records ) { $references = ( new Report_Meta_Reference_Guard() )->check( $record ); if ( is_wp_error( $references ) ) return $references; }
		$metadata = ( new Report_Organization_Meta_Map() )->map( $record );
		if ( is_wp_error( $metadata ) ) return $metadata;
		$stage = ( new Report_Restore_Stage() )->create( $record, $author_id );
		if ( is_wp_error( $stage ) ) return $stage;
		$id = $stage['id'];
		$meta = ( new Report_Meta_Restore() )->restore( $record, $id, $media_records );
		if ( is_wp_error( $meta ) ) return $this->partial( $meta, $id, 'Metadaten' );
		$categories = ( new Report_Categories_Restore() )->restore( $record, $id, $author_id );
		if ( is_wp_error( $categories ) ) return $this->partial( $categories, $id, 'Kategorien' );
		$number = 'not_present';
		if ( null !== $record['data']['report_number'] ) {
			$restored = ( new Report_Number_Restore() )->restore( $record, $id );
			if ( is_wp_error( $restored ) ) return $this->partial( $restored, $id, 'Einsatznummer' );
			$number = $restored['action'];
		}
		return array( 'id' => $id, 'stage' => $stage['action'], 'metadata' => $meta['action'], 'categories' => $categories['action'], 'number' => $number );
	}
	private function partial( WP_Error $error, int $id, string $step ): WP_Error {
		$error->add( 'feuer_einsatz_report_preparation_partial', sprintf( __( 'Die Vorbereitung wurde beim Schritt %1$s gestoppt. Der nicht veröffentlichte Entwurf mit der WordPress-ID %2$d und möglicherweise bereits gespeicherte Teilschritte bleiben erhalten. Prüfen Sie den vollständigen Fehler und den Entwurf vor einem erneuten Versuch.', 'feuer-einsatz' ), $step, $id ) );
		return $error;
	}
	private static function error( string $code, string $message ): WP_Error { return new WP_Error( 'feuer_einsatz_report_preparation_' . $code, __( $message, 'feuer-einsatz' ) ); }
}
