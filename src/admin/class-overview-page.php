<?php
/**
 * Start page of the plugin ("Übersicht"): what needs doing, how the year goes,
 * what happened last and whether the system needs attention.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Admin;

use FeuerEinsatz\Infrastructure\Schema;
use FeuerEinsatz\Reports\Category_Taxonomy;
use FeuerEinsatz\Reports\Report_Type;
use FeuerEinsatz\Statistics\Chart;
use FeuerEinsatz\Statistics\Statistics_Service;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Overview_Page {
	public const PAGE         = 'feuer-einsatz-overview';
	private const LIST_PAGE   = 'feuer-einsatzberichte';
	private const OPEN_SHOWN  = 6;
	private const RECENT_SHOWN = 6;

	private static function list_url( array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => self::LIST_PAGE ), $args ), admin_url( 'admin.php' ) );
	}

	public static function render(): void {
		if ( ! current_user_can( 'feuer_einsatz_edit_reports' ) ) {
			wp_die( esc_html__( 'Sie dürfen diese Seite nicht öffnen.', 'feuer-einsatz' ) );
		}
		echo '<div class="wrap feuer-einsatz-overview">';
		Admin_Ui::page_header( __( 'Übersicht', 'feuer-einsatz' ), array( 'actions' => array( array( 'label' => __( 'Neuen Einsatz anlegen', 'feuer-einsatz' ), 'url' => self::list_url( array( 'new' => 1 ) ), 'primary' => true ) ) ) );

		// Hinweise: system problems, missing data, backups and suggestions in one place, most urgent first.
		\FeuerEinsatz\Core\Advisor::render_block();

		echo '<div class="feuer-einsatz-grid">';
		self::render_open_work();
		self::render_year();
		echo '</div>';
		self::render_recent();

		echo '</div>';
	}

	/** Drafts and reports waiting for review, with what is still missing. */
	private static function render_open_work(): void {
		global $wpdb;
		$counts  = wp_count_posts( Report_Type::NAME );
		$drafts  = (int) ( $counts->draft ?? 0 );
		$pending = (int) ( $counts->pending ?? 0 );
		echo '<section class="feuer-einsatz-section"><h2>' . esc_html__( 'Zu erledigen', 'feuer-einsatz' ) . '</h2>';
		echo '<ul class="feuer-einsatz-counters">';
		echo '<li><a href="' . esc_url( self::list_url( array( 'status' => 'pending' ) ) ) . '"><strong>' . esc_html( number_format_i18n( $pending ) ) . '</strong> ' . esc_html__( 'warten auf Prüfung', 'feuer-einsatz' ) . '</a></li>';
		echo '<li><a href="' . esc_url( self::list_url( array( 'status' => 'draft' ) ) ) . '"><strong>' . esc_html( number_format_i18n( $drafts ) ) . '</strong> ' . esc_html( _n( 'Entwurf', 'Entwürfe', $drafts, 'feuer-einsatz' ) ) . '</a></li>';
		echo '</ul>';
		if ( 0 === $drafts + $pending ) {
			echo '<p class="feuer-einsatz-muted">' . esc_html__( 'Keine offenen Einsätze. Alles ist veröffentlicht.', 'feuer-einsatz' ) . '</p></section>';
			return;
		}
		$query = new \WP_Query(
			array(
				'post_type'      => Report_Type::NAME,
				'post_status'    => array( 'pending', 'draft' ),
				'posts_per_page' => 30,
				'orderby'        => 'modified',
				'order'          => 'DESC',
				'perm'           => 'editable',
				'no_found_rows'  => true,
			)
		);
		$posts = $query->posts;
		if ( ! $posts ) {
			echo '</section>';
			return;
		}
		usort( $posts, static fn( $a, $b ) => ( 'pending' === $b->post_status ) <=> ( 'pending' === $a->post_status ) );
		$ids    = array_map( static fn( $p ) => (int) $p->ID, $posts );
		$table  = Schema::table_names()['assignments'];
		$in     = implode( ',', $ids );
		$staffed = array();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integer list.
		foreach ( (array) $wpdb->get_col( "SELECT DISTINCT report_id FROM {$table} WHERE report_id IN ({$in})" ) as $id ) {
			$staffed[ (int) $id ] = true;
		}
		update_object_term_cache( $ids, Report_Type::NAME );
		echo '<table class="widefat striped feuer-einsatz-open"><thead><tr><th scope="col">' . esc_html__( 'Einsatz', 'feuer-einsatz' ) . '</th><th scope="col">' . esc_html__( 'Status', 'feuer-einsatz' ) . '</th><th scope="col">' . esc_html__( 'Es fehlt', 'feuer-einsatz' ) . '</th></tr></thead><tbody>';
		foreach ( array_slice( $posts, 0, self::OPEN_SHOWN ) as $post ) {
			$missing = array();
			if ( '' === (string) get_post_meta( $post->ID, '_feuer_einsatz_event_date', true ) ) {
				$missing[] = __( 'Datum', 'feuer-einsatz' );
			}
			$terms = get_the_terms( $post->ID, Category_Taxonomy::NAME );
			if ( ! is_array( $terms ) || ! $terms ) {
				$missing[] = __( 'Kategorie', 'feuer-einsatz' );
			}
			if ( ! isset( $staffed[ (int) $post->ID ] ) ) {
				$missing[] = __( 'Teilnehmer', 'feuer-einsatz' );
			}
			$title  = '' !== $post->post_title ? $post->post_title : __( '(ohne Titel)', 'feuer-einsatz' );
			$status = get_post_status_object( $post->post_status );
			echo '<tr><td><a href="' . esc_url( self::list_url( array( 'report_id' => (int) $post->ID ) ) ) . '">' . esc_html( $title ) . '</a></td><td>' . esc_html( $status ? $status->label : $post->post_status ) . '</td><td>' . ( $missing ? esc_html( implode( ', ', $missing ) ) : '<span class="feuer-einsatz-muted">' . esc_html__( 'nichts', 'feuer-einsatz' ) . '</span>' ) . '</td></tr>';
		}
		echo '</tbody></table>';
		if ( count( $posts ) > self::OPEN_SHOWN ) {
			echo '<p><a href="' . esc_url( self::list_url( array( 'status' => 'pending' === $posts[0]->post_status ? 'pending' : 'draft' ) ) ) . '">' . esc_html__( 'Alle offenen Einsätze', 'feuer-einsatz' ) . '</a></p>';
		}
		echo '</section>';
	}

	/** The running year against the same days last year. */
	private static function render_year(): void {
		if ( ! current_user_can( 'feuer_einsatz_view_statistics' ) ) {
			return;
		}
		$today   = current_time( 'Y-m-d' );
		$year    = substr( $today, 0, 4 );
		$service = new Statistics_Service();
		$current = $service->detailed( $year . '-01-01', $today );
		[ $prev_from, $prev_to ] = Statistics_Service::previous_year( $year . '-01-01', $today );
		$previous = $service->detailed( $prev_from, $prev_to );
		echo '<section class="feuer-einsatz-section"><h2>' . esc_html( sprintf( /* translators: %s: year */ __( 'Einsatzjahr %s', 'feuer-einsatz' ), $year ) ) . '</h2>';
		if ( is_wp_error( $current ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( $current->get_error_message() ) . '</p></div></section>';
			return;
		}
		$previous   = is_wp_error( $previous ) ? null : $previous;
		$compare_to = sprintf( /* translators: %s: day and month */ __( 'Vorjahr bis %s', 'feuer-einsatz' ), date_i18n( 'j.n.', (int) strtotime( $today . ' 12:00' ) ) );
		$month_key  = substr( $today, 0, 7 );
		$prev_month = ( (int) $year - 1 ) . substr( $month_key, 4 );
		echo '<div class="feuer-einsatz-kpis is-compact">';
		echo Chart::kpi( __( 'Einsätze seit 1. Januar', 'feuer-einsatz' ), number_format_i18n( $current['reports'] ), null === $previous ? null : (float) $current['reports'], null === $previous ? null : (float) $previous['reports'], $compare_to, null === $previous ? '' : number_format_i18n( $previous['reports'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in Chart.
		$month_now  = (int) ( $current['by_month'][ $month_key ] ?? 0 );
		$month_prev = null === $previous ? null : (int) ( $previous['by_month'][ $prev_month ] ?? 0 );
		echo Chart::kpi( sprintf( /* translators: %s: month name */ __( 'Einsätze im %s', 'feuer-einsatz' ), date_i18n( 'F', (int) strtotime( $today . ' 12:00' ) ) ), number_format_i18n( $month_now ), null === $month_prev ? null : (float) $month_now, null === $month_prev ? null : (float) $month_prev, $compare_to, null === $month_prev ? '' : number_format_i18n( $month_prev ) ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo Chart::kpi( __( 'Teilnahmen seit 1. Januar', 'feuer-einsatz' ), number_format_i18n( $current['assignments'] ), null === $previous ? null : (float) $current['assignments'], null === $previous ? null : (float) $previous['assignments'], $compare_to, null === $previous ? '' : number_format_i18n( $previous['assignments'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo '</div>';
		$points = array();
		foreach ( $current['by_month'] as $month => $count ) {
			$prev_key = ( (int) substr( $month, 0, 4 ) - 1 ) . substr( $month, 4 );
			$points[] = array(
				'label'    => date_i18n( 'M', (int) strtotime( $month . '-15' ) ),
				'long'     => date_i18n( 'F Y', (int) strtotime( $month . '-15' ) ),
				'value'    => (int) $count,
				'previous' => null === $previous ? 0 : (int) ( $previous['by_month'][ $prev_key ] ?? 0 ),
			);
		}
		echo Chart::columns( $points, __( 'Einsätze pro Monat im laufenden Jahr und im Vorjahr', 'feuer-einsatz' ), $year, __( 'Vorjahr', 'feuer-einsatz' ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in Chart.
		echo '<p class="description">' . esc_html__( 'Nur veröffentlichte Einsätze.', 'feuer-einsatz' ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=feuer-einsatz-statistics' ) ) . '">' . esc_html__( 'Zur Statistik', 'feuer-einsatz' ) . '</a></p></section>';
	}

	/** The last incidents by their incident date. */
	private static function render_recent(): void {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID AS id, COALESCE(NULLIF(d.meta_value, ''), DATE(p.post_date)) AS event_date
				FROM {$wpdb->posts} p
				LEFT JOIN {$wpdb->postmeta} d ON d.post_id = p.ID AND d.meta_key = %s
				WHERE p.post_type = %s AND p.post_status IN (%s, %s, %s)
				ORDER BY event_date DESC, p.ID DESC
				LIMIT %d",
				'_feuer_einsatz_event_date',
				Report_Type::NAME,
				'publish',
				'pending',
				'draft',
				self::RECENT_SHOWN
			),
			ARRAY_A
		);
		echo '<section class="feuer-einsatz-section"><h2>' . esc_html__( 'Letzte Einsätze', 'feuer-einsatz' ) . '</h2>';
		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'Die letzten Einsätze konnten nicht geladen werden. Prüfen Sie die Datenbankverbindung und das Serverprotokoll.', 'feuer-einsatz' ) . '</p></div></section>';
			return;
		}
		if ( ! $rows ) {
			echo '<div class="feuer-einsatz-empty"><p>' . esc_html__( 'Noch keine Einsätze erfasst.', 'feuer-einsatz' ) . '</p><p><a class="button button-primary" href="' . esc_url( self::list_url( array( 'new' => 1 ) ) ) . '">' . esc_html__( 'Ersten Einsatz anlegen', 'feuer-einsatz' ) . '</a></p></div></section>';
			return;
		}
		$ids = array_map( static fn( $r ) => (int) $r['id'], $rows );
		update_object_term_cache( $ids, Report_Type::NAME );
		_prime_post_caches( $ids, false, false );
		echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Datum', 'feuer-einsatz' ) . '</th><th scope="col">' . esc_html__( 'Einsatz', 'feuer-einsatz' ) . '</th><th scope="col">' . esc_html__( 'Kategorie', 'feuer-einsatz' ) . '</th><th scope="col" class="feuer-einsatz-hide-narrow">' . esc_html__( 'Status', 'feuer-einsatz' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$post = get_post( (int) $row['id'] );
			if ( ! $post instanceof \WP_Post ) {
				continue;
			}
			$title  = '' !== $post->post_title ? $post->post_title : __( '(ohne Titel)', 'feuer-einsatz' );
			$url    = 'publish' === $post->post_status ? get_permalink( $post ) : ( current_user_can( 'edit_post', $post->ID ) ? self::list_url( array( 'report_id' => (int) $post->ID ) ) : '' );
			$terms  = get_the_terms( $post->ID, Category_Taxonomy::NAME );
			$status = get_post_status_object( $post->post_status );
			echo '<tr><td>' . esc_html( date_i18n( 'd.m.Y', (int) strtotime( (string) $row['event_date'] . ' 12:00' ) ) ) . '</td><td>' . ( '' !== $url ? '<a href="' . esc_url( (string) $url ) . '">' . esc_html( $title ) . '</a>' : esc_html( $title ) ) . '</td><td>' . esc_html( is_array( $terms ) ? implode( ', ', wp_list_pluck( $terms, 'name' ) ) : '—' ) . '</td><td class="feuer-einsatz-hide-narrow">' . esc_html( $status ? $status->label : $post->post_status ) . '</td></tr>';
		}
		echo '</tbody></table><p><a href="' . esc_url( self::list_url() ) . '">' . esc_html__( 'Alle Einsätze', 'feuer-einsatz' ) . '</a></p></section>';
	}

	private static function render_problems( array $checks, string $title ): void {
		echo '<section class="feuer-einsatz-section feuer-einsatz-problems"><h2>' . esc_html( $title ) . '</h2><ul class="feuer-einsatz-checklist">';
		foreach ( $checks as $check ) {
			echo '<li>' . System_Checks::badge( $check['state'] ) . ' <strong>' . esc_html( $check['label'] ) . ':</strong> ' . esc_html( $check['text'] ); // phpcs:ignore WordPress.Security.EscapeOutput -- badge is escaped.
			if ( '' !== $check['url'] ) {
				echo ' <a href="' . esc_url( $check['url'] ) . '">' . esc_html( $check['action'] ) . '</a>';
			}
			echo '</li>';
		}
		echo '</ul></section>';
	}
}
