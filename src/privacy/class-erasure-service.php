<?php
/**
 * Erases one participant's personal data on request and records what was done.
 *
 * The participant row and the assignments stay (without name) so the statistics
 * per participant keep counting. See Erasure_Plan for the rules.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Privacy;

use FeuerEinsatz\Infrastructure\Schema;
use FeuerEinsatz\People\People_Repository;
use FeuerEinsatz\Reports\Report_Type;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Erasure_Service {
	private const EVENT_DATE_META = '_feuer_einsatz_event_date';
	private const ALT_META        = '_wp_attachment_image_alt';

	/**
	 * Shows what an erasure would do, without changing anything.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	public function plan( int $person_id ) {
		global $wpdb;
		$person = ( new People_Repository() )->find_by_id( $person_id );
		if ( is_wp_error( $person ) ) {
			return $person;
		}
		if ( ! is_array( $person ) ) {
			return self::error( 'missing', __( 'Der Teilnehmer wurde nicht gefunden. Wählen Sie einen Eintrag aus der Liste.', 'feuer-einsatz' ) );
		}
		if ( Erasure_Plan::STATUS === ( $person['profile_status'] ?? '' ) ) {
			return self::error( 'already', __( 'Die Daten dieses Teilnehmers wurden bereits gelöscht.', 'feuer-einsatz' ) );
		}
		$tables = Schema::table_names();
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT id, report_id, function_label, person_name_snapshot FROM {$tables['assignments']} WHERE person_id = %d ORDER BY id ASC", $person_id ), ARRAY_A );
		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
			return self::error( 'assignments', __( 'Die Einsatzzuordnungen des Teilnehmers konnten nicht gelesen werden. Es wurde nichts gelöscht.', 'feuer-einsatz' ) );
		}

		$reports     = array();
		$assignments = array();
		foreach ( $rows as $row ) {
			$report_id = (int) $row['report_id'];
			$info      = $reports[ $report_id ] ?? self::report_info( $report_id );
			$info['assigned']       = true;
			$reports[ $report_id ]  = $info;
			$assignments[] = array(
				'report_id' => $report_id,
				'date'      => $info['date'],
				'own_date'  => $info['own_date'],
				'function'  => trim( (string) $row['function_label'] ),
				'published' => $info['published'],
			);
		}

		$variants = Erasure_Plan::name_variants( (string) $person['first_name'], (string) $person['last_name'] );
		$mentions = $this->find_mentions( $variants );
		if ( is_wp_error( $mentions ) ) {
			return $mentions;
		}
		$mention_count = 0;
		foreach ( $mentions as $hit ) {
			$mention_count += $hit['count'];
			$report_id      = (int) $hit['report_id'];
			if ( $report_id > 0 ) {
				$info = $reports[ $report_id ] ?? self::report_info( $report_id );
				$info['mentioned']     = true;
				$reports[ $report_id ] = $info;
			}
		}
		$named = count( array_filter( $rows, static fn( $r ) => '' !== trim( (string) $r['person_name_snapshot'] ) ) );

		uasort( $reports, static fn( $a, $b ) => strcmp( (string) $a['date'], (string) $b['date'] ) );
		return array(
			'person'      => $person,
			'assignments' => $assignments,
			'named'       => $named,
			'reports'     => array_values( $reports ),
			'variants'    => $variants,
			'mentions'    => $mentions,
			'mention_count' => $mention_count,
			'statistics'  => Erasure_Plan::statistics( $person_id, $assignments ),
		);
	}

	/**
	 * Performs the erasure in one database transaction and records it.
	 *
	 * @param array{request_date: string, reference?: string, manual_note?: string, replace_mentions?: bool} $request
	 * @return array<string, mixed>|WP_Error The stored erasure record.
	 */
	public function erase( int $person_id, array $request ) {
		global $wpdb;
		$request_date = (string) ( $request['request_date'] ?? '' );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $request_date ) || ! checkdate( (int) substr( $request_date, 5, 2 ), (int) substr( $request_date, 8, 2 ), (int) substr( $request_date, 0, 4 ) ) ) {
			return self::error( 'request_date', __( 'Geben Sie das Datum der Löschanfrage an.', 'feuer-einsatz' ) );
		}
		$plan = $this->plan( $person_id );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$person  = $plan['person'];
		$replace = ! empty( $request['replace_mentions'] );
		$pattern = Erasure_Plan::pattern( $plan['variants'] );
		$tables  = Schema::table_names();
		$now     = current_time( 'mysql', true );

		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			return self::error( 'transaction', __( 'Die Datenbanktransaktion konnte nicht gestartet werden. Es wurde nichts gelöscht.', 'feuer-einsatz' ) );
		}
		$open     = true;
		$replaced = 0;
		$changed  = array();
		try {
			$ok = false !== $wpdb->update( $tables['people'], Erasure_Plan::erased_row( $now ), array( 'id' => $person_id ) );
			$ok = $ok && false !== $wpdb->update( $tables['assignments'], array( 'person_name_snapshot' => '' ), array( 'person_id' => $person_id ) );
			if ( $ok && $replace ) {
				foreach ( $plan['mentions'] as $hit ) {
					$result = $this->replace_hit( $hit, $pattern );
					if ( false === $result ) {
						$ok = false;
						break;
					}
					$replaced += $result;
					$changed[ (int) $hit['post_id'] ] = true;
				}
			}
			if ( ! $ok || '' !== $wpdb->last_error ) {
				$wpdb->query( 'ROLLBACK' );
				$open = false;
				return self::error( 'write', __( 'Die Löschung konnte nicht gespeichert werden und wurde vollständig zurückgenommen. Prüfen Sie die Datenbank und versuchen Sie es erneut.', 'feuer-einsatz' ) );
			}
			if ( false === $wpdb->query( 'COMMIT' ) ) {
				$open = false;
				return self::error( 'commit', __( 'Der Abschluss der Löschung konnte nicht bestätigt werden. Prüfen Sie den Teilnehmer, bevor Sie es erneut versuchen.', 'feuer-einsatz' ) );
			}
			$open = false;
		} finally {
			if ( $open ) {
				$wpdb->query( 'ROLLBACK' );
			}
		}

		foreach ( array_keys( $changed ) as $post_id ) {
			clean_post_cache( $post_id );
			wp_cache_delete( $post_id, 'post_meta' );
		}
		if ( 'mannschaft' === ( $person['source_plugin'] ?? '' ) ) {
			Erasure_Log::block_source( 'mannschaft', (int) $person['source_id'] );
		}

		$settings = Privacy_Settings::all();
		$reports  = array();
		foreach ( $plan['reports'] as $report ) {
			$fresh = self::report_info( (int) $report['report_id'] ); // Title after the replacement.
			$reports[] = array(
				'report_id' => (int) $report['report_id'],
				'title'     => $fresh['title'],
				'date'      => $report['date'],
				'url'       => $report['url'],
				'published' => $report['published'],
				'assigned'  => ! empty( $report['assigned'] ),
				'mentioned' => ! empty( $report['mentioned'] ) && $replace,
			);
			if ( $report['published'] && class_exists( '\FeuerEinsatz\Remote\Remote_Sync' ) ) {
				\FeuerEinsatz\Remote\Remote_Sync::on_report_change( (int) $report['report_id'] ); // Remote text copies list the participants.
			}
		}
		$record = array(
			'id'            => wp_generate_uuid4(),
			'erased_at'     => current_time( 'mysql' ),
			'request_date'  => $request_date,
			'reference'     => mb_substr( sanitize_text_field( (string) ( $request['reference'] ?? '' ) ), 0, 100 ),
			'person_id'     => $person_id,
			'source'        => (string) $person['source_plugin'],
			'erased'        => Erasure_Plan::erased_items( $person, (int) $plan['named'], $replace ? $replaced : 0 ),
			'mentions_left' => $replace ? 0 : (int) $plan['mention_count'],
			'reports'       => $reports,
			'statistics'    => $plan['statistics'],
			'manual_note'   => mb_substr( sanitize_textarea_field( (string) ( $request['manual_note'] ?? '' ) ), 0, 2000 ),
			'site'          => array( 'name' => $settings['site_name'], 'section' => $settings['section_name'], 'url' => $settings['section_url'] ),
			'user_id'       => get_current_user_id(),
		);
		if ( ! Erasure_Log::add( $record ) ) {
			return self::error( 'log', __( 'Die Daten wurden gelöscht, aber das Protokoll konnte nicht gespeichert werden. Notieren Sie Datum und Teilnehmernummer für die Bestätigung.', 'feuer-einsatz' ) );
		}
		return $record;
	}

	/** Lists people that can still be erased, optionally filtered by name. */
	public function search( string $term, int $limit = 30 ) {
		global $wpdb;
		$table = Schema::table_names()['people'];
		$term  = mb_substr( sanitize_text_field( $term ), 0, 100 );
		$limit = max( 1, min( 100, $limit ) );
		if ( '' === $term ) {
			$sql = $wpdb->prepare( "SELECT id, source_plugin, first_name, last_name, job_title, profile_status FROM {$table} WHERE profile_status <> %s ORDER BY last_name, first_name, id LIMIT %d", Erasure_Plan::STATUS, $limit );
		} else {
			$like = '%' . $wpdb->esc_like( $term ) . '%';
			$sql  = $wpdb->prepare( "SELECT id, source_plugin, first_name, last_name, job_title, profile_status FROM {$table} WHERE profile_status <> %s AND (first_name LIKE %s OR last_name LIKE %s OR CONCAT(first_name, ' ', last_name) LIKE %s) ORDER BY last_name, first_name, id LIMIT %d", Erasure_Plan::STATUS, $like, $like, $like, $limit );
		}
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
			return self::error( 'search', __( 'Die Teilnehmerliste konnte nicht gelesen werden.', 'feuer-einsatz' ) );
		}
		return $rows;
	}

	/** @return array{report_id: int, title: string, date: string, own_date: bool, published: bool, url: string, assigned?: bool, mentioned?: bool} */
	private static function report_info( int $report_id ): array {
		$post  = get_post( $report_id );
		$own   = $post ? (string) get_post_meta( $report_id, self::EVENT_DATE_META, true ) : '';
		$valid = (bool) preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $own );
		$pub   = $post && 'publish' === $post->post_status;
		return array(
			'report_id' => $report_id,
			'title'     => $post ? wp_strip_all_tags( (string) $post->post_title ) : sprintf( __( 'Einsatz #%d (nicht mehr vorhanden)', 'feuer-einsatz' ), $report_id ),
			'date'      => $valid ? $own : ( $post ? substr( (string) $post->post_date, 0, 10 ) : '' ),
			'own_date'  => $valid,
			'published' => $pub,
			'url'       => $pub ? (string) get_permalink( $post ) : '',
		);
	}

	/**
	 * Finds full-name mentions in reports, their revisions and their photos.
	 *
	 * @return array<int, array{post_id: int, report_id: int, kind: string, fields: array<string, int>, alt: int, count: int}>|WP_Error
	 */
	private function find_mentions( array $variants ) {
		global $wpdb;
		$pattern = Erasure_Plan::pattern( $variants );
		if ( null === $pattern ) {
			return array();
		}
		$likes = array();
		$args  = array();
		foreach ( $variants as $variant ) {
			$like    = '%' . $wpdb->esc_like( $variant ) . '%';
			$likes[] = '(p.post_title LIKE %s OR p.post_content LIKE %s OR p.post_excerpt LIKE %s OR alt.meta_value LIKE %s)';
			array_push( $args, $like, $like, $like, $like );
		}
		$sql = "SELECT p.ID, p.post_type, p.post_parent, p.post_title, p.post_content, p.post_excerpt, alt.meta_value AS alt
			FROM {$wpdb->posts} p
			LEFT JOIN {$wpdb->posts} parent ON parent.ID = p.post_parent
			LEFT JOIN {$wpdb->postmeta} alt ON alt.post_id = p.ID AND alt.meta_key = %s
			WHERE ( p.post_type = %s OR ( p.post_type IN (%s, %s) AND parent.post_type = %s ) )
			AND (" . implode( ' OR ', $likes ) . ')
			ORDER BY p.ID ASC LIMIT 2000';
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( array( self::ALT_META, Report_Type::NAME, 'revision', 'attachment', Report_Type::NAME ), $args ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- placeholders only.
		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
			return self::error( 'mentions', __( 'Die Einsatzberichte konnten nicht nach dem Namen durchsucht werden. Es wurde nichts gelöscht.', 'feuer-einsatz' ) );
		}
		$hits = array();
		foreach ( $rows as $row ) {
			$fields = array();
			foreach ( array( 'post_title', 'post_content', 'post_excerpt' ) as $field ) {
				[ , $count ] = Erasure_Plan::replace( (string) $row[ $field ], $pattern );
				if ( $count > 0 ) {
					$fields[ $field ] = $count;
				}
			}
			[ , $alt ] = Erasure_Plan::replace( (string) ( $row['alt'] ?? '' ), $pattern );
			$total     = array_sum( $fields ) + $alt;
			if ( 0 === $total ) {
				continue;
			}
			$hits[] = array(
				'post_id'   => (int) $row['ID'],
				'report_id' => Report_Type::NAME === $row['post_type'] ? (int) $row['ID'] : (int) $row['post_parent'],
				'kind'      => (string) $row['post_type'],
				'fields'    => $fields,
				'alt'       => $alt,
				'count'     => $total,
			);
		}
		return $hits;
	}

	/** @return int|false Number of replacements, false on a database error. */
	private function replace_hit( array $hit, ?string $pattern ) {
		global $wpdb;
		$post_id = (int) $hit['post_id'];
		$row     = $wpdb->get_row( $wpdb->prepare( "SELECT post_title, post_content, post_excerpt FROM {$wpdb->posts} WHERE ID = %d", $post_id ), ARRAY_A );
		if ( ! is_array( $row ) ) {
			return false;
		}
		$data  = array();
		$total = 0;
		foreach ( $row as $field => $value ) {
			[ $new, $count ] = Erasure_Plan::replace( (string) $value, $pattern );
			if ( $count > 0 ) {
				$data[ $field ] = $new;
				$total         += $count;
			}
		}
		if ( $data && false === $wpdb->update( $wpdb->posts, $data, array( 'ID' => $post_id ) ) ) {
			return false;
		}
		if ( $hit['alt'] > 0 ) {
			$alt             = (string) get_post_meta( $post_id, self::ALT_META, true );
			[ $new, $count ] = Erasure_Plan::replace( $alt, $pattern );
			if ( $count > 0 && false === $wpdb->update( $wpdb->postmeta, array( 'meta_value' => $new ), array( 'post_id' => $post_id, 'meta_key' => self::ALT_META ) ) ) {
				return false;
			}
			$total += $count;
		}
		return $total;
	}

	private static function error( string $code, string $message ): WP_Error {
		return new WP_Error( 'feuer_einsatz_erasure_' . $code, $message );
	}
}
