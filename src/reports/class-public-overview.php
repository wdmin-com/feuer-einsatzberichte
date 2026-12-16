<?php
/**
 * Overview of published reports with the old plugin's addresses and parameters.
 *
 * [feu_einsatz_liste] on the page /einsaetze/: ?jahr=YYYY filters by incident year, ?feu_page=N pages
 * (page 1: latest report large plus 6, then 8 per page), sidebar with years and keyword counts.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Reports;

use FeuerEinsatz\Maps\Static_Map;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders the public overview, its sidebar and keyword pages from published reports only.
 */
final class Public_Overview {
	public const FIRST_PAGE = 7;
	public const PER_PAGE   = 8;
	private const STATS_SHOWN = 10;
	private const PLACE_META  = '_feuer_einsatz_private_place';

	/** @var array<int, array<string, mixed>>|null */
	private static ?array $rows = null;

	/**
	 * Overview with featured report, list, pagination and sidebar.
	 *
	 * @return string
	 */
	public static function render(): string {
		$year  = self::requested_year();
		$items = self::filtered( $year );
		$total = count( $items );
		$pages = self::page_count( $total );
		$page  = min( max( 1, self::requested_page() ), $pages );
		$slice = 1 === $page ? array_slice( $items, 0, self::FIRST_PAGE ) : array_slice( $items, self::FIRST_PAGE + ( $page - 2 ) * self::PER_PAGE, self::PER_PAGE );

		$html  = '<div class="container py-4 feuer-public-calls">';
		$html .= '<header class="feu-einsatz-overview-header mb-4"><div class="feu-einsatz-overview-header-row"><div><h1 class="mb-2">' . esc_html__( 'Einsätze', 'feuer-einsatz' ) . '</h1>';
		/* translators: %d: year */
		$html .= '<p class="text-muted mb-0">' . esc_html( $year ? sprintf( __( 'Einsätze aus dem Jahr %d', 'feuer-einsatz' ), $year ) : __( 'Alle Einsätze', 'feuer-einsatz' ) ) . '</p></div></div></header>';
		if ( 1 === $page && $slice ) {
			$html .= self::featured( array_shift( $slice ) );
		}
		$html .= '<div class="feuer-calls-lower-layout"><div class="feuer-calls-grid">';
		foreach ( $slice as $row ) {
			$html .= self::row( $row );
		}
		if ( 0 === $total ) {
			$html .= '<p class="feuer-calls-empty">' . esc_html__( 'Für diese Auswahl sind keine Einsatzberichte veröffentlicht.', 'feuer-einsatz' ) . '</p>';
		}
		$html .= '</div></div>';
		$html .= self::pagination( $page, $pages, $year );
		$html .= '<aside class="feuer-public-calls-sidebar">' . self::sidebar_inner( $year ) . '</aside>';
		return $html . '</div>';
	}

	/**
	 * Sidebar alone ([feu_einsatz_sidebar]).
	 *
	 * @return string
	 */
	public static function render_sidebar(): string {
		return '<div class="feuer-public-calls feuer-public-calls-sidebar-only">' . self::sidebar_inner( self::requested_year() ) . '</div>';
	}

	/**
	 * Card rows for a list of report IDs (keyword pages).
	 *
	 * @param array<int, int> $ids Report IDs in display order.
	 * @return string
	 */
	public static function rows_for( array $ids ): string {
		$all  = self::rows();
		$html = '';
		foreach ( $ids as $id ) {
			if ( isset( $all[ $id ] ) ) {
				$html .= self::row( $all[ $id ] );
			}
		}
		return $html;
	}

	/**
	 * Number of pages for a result size.
	 *
	 * @param int $total Number of reports.
	 * @return int
	 */
	public static function page_count( int $total ): int {
		return $total <= self::FIRST_PAGE ? 1 : 1 + (int) ceil( ( $total - self::FIRST_PAGE ) / self::PER_PAGE );
	}

	/**
	 * The year asked for with ?jahr=, 0 for all years.
	 *
	 * @return int
	 */
	public static function requested_year(): int {
		$year = isset( $_GET['jahr'] ) ? absint( wp_unslash( $_GET['jahr'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return $year >= 1900 && $year <= 2100 ? $year : 0;
	}

	private static function requested_page(): int {
		return isset( $_GET['feu_page'] ) ? max( 1, absint( wp_unslash( $_GET['feu_page'] ) ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * Published reports, newest incident first, with per-year number "N/YYYY".
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function rows(): array {
		global $wpdb;
		if ( null !== self::$rows ) {
			return self::$rows;
		}
		$found = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, p.post_title, p.post_date, p.post_excerpt, p.post_content, d.meta_value AS event_date
				FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} d ON d.post_id = p.ID AND d.meta_key = %s
				WHERE p.post_type = %s AND p.post_status = 'publish'",
				'_feuer_einsatz_event_date',
				Report_Type::NAME
			),
			ARRAY_A
		);
		$rows = array();
		$ids  = array();
		foreach ( is_array( $found ) ? $found : array() as $row ) {
			$id = (int) $row['ID'];
			if ( isset( $rows[ $id ] ) ) {
				continue;
			}
			$ids[]       = $id;
			$rows[ $id ] = $row;
		}
		if ( $ids ) {
			update_meta_cache( 'post', $ids );
			update_object_term_cache( $ids, Report_Type::NAME );
		}
		$out = array();
		foreach ( $rows as $id => $row ) {
			$date  = is_string( $row['event_date'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $row['event_date'] ) ? $row['event_date'] : substr( (string) $row['post_date'], 0, 10 );
			$place = get_post_meta( $id, self::PLACE_META, true );
			$time  = is_array( $place ) && is_string( $place['event_time'] ?? null ) && preg_match( '/^\d{2}:\d{2}$/D', $place['event_time'] ) ? $place['event_time'] : substr( (string) $row['post_date'], 11, 5 );
			$out[ $id ] = array(
				'id'       => $id,
				'title'    => (string) $row['post_title'],
				'date'     => $date,
				'time'     => $time,
				'year'     => (int) substr( $date, 0, 4 ),
				'excerpt'  => (string) $row['post_excerpt'],
				'content'  => (string) $row['post_content'],
				'category' => self::category( $id ),
			);
		}
		uasort( $out, static fn( array $a, array $b ): int => array( $b['date'], $b['time'], $b['id'] ) <=> array( $a['date'], $a['time'], $a['id'] ) );
		// Numbers count up within a year in incident order.
		$per_year = array();
		foreach ( array_reverse( array_keys( $out ) ) as $id ) {
			$year                = $out[ $id ]['year'];
			$per_year[ $year ]   = ( $per_year[ $year ] ?? 0 ) + 1;
			$out[ $id ]['number'] = $per_year[ $year ] . '/' . $year;
		}
		self::$rows = $out;
		return $out;
	}

	/**
	 * Clears the per-request cache (tests, imports).
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$rows = null;
	}

	/**
	 * @param int $year Year or 0.
	 * @return array<int, array<string, mixed>>
	 */
	private static function filtered( int $year ): array {
		$rows = array_values( self::rows() );
		return $year ? array_values( array_filter( $rows, static fn( array $r ): bool => $r['year'] === $year ) ) : $rows;
	}

	/**
	 * Keyword shown on a card: the report's main keyword, else its first one.
	 *
	 * @param int $id Report ID.
	 * @return array{id: int, name: string}|null
	 */
	private static function category( int $id ): ?array {
		$primary = (int) get_post_meta( $id, Legacy_Routes::PRIMARY_META, true );
		$terms   = get_the_terms( $id, Category_Taxonomy::NAME );
		if ( ! is_array( $terms ) || ! $terms ) {
			return null;
		}
		foreach ( $terms as $term ) {
			if ( $primary && (int) $term->term_id === $primary ) {
				return array( 'id' => (int) $term->term_id, 'name' => (string) $term->name );
			}
		}
		// Prefer a keyword over a parent group such as "Einsätze".
		usort( $terms, static fn( $a, $b ): int => array( 0 === (int) $a->parent ? 1 : 0, $a->name ) <=> array( 0 === (int) $b->parent ? 1 : 0, $b->name ) );
		return array( 'id' => (int) $terms[0]->term_id, 'name' => (string) $terms[0]->name );
	}

	private static function excerpt( array $row ): string {
		$text = '' !== trim( $row['excerpt'] ) ? $row['excerpt'] : wp_strip_all_tags( strip_shortcodes( $row['content'] ) );
		return wp_trim_words( $text, 30, '…' );
	}

	private static function when( array $row ): string {
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', $row['date'] );
		$text = $date ? $date->format( 'd.m.Y' ) : $row['date'];
		/* translators: %s: time HH:MM */
		return '' !== $row['time'] ? $text . ' · ' . sprintf( __( '%s Uhr', 'feuer-einsatz' ), $row['time'] ) : $text;
	}

	private static function category_badge( array $row ): string {
		return $row['category'] ? '<span class="feuer-call-category">' . esc_html( $row['category']['name'] ) . '</span>' : '';
	}

	private static function featured( array $row ): string {
		$url   = get_permalink( $row['id'] );
		$image = Static_Map::url( $row['id'] );
		$html  = '<section class="feuer-calls-featured" aria-label="' . esc_attr__( 'Letzter Einsatz', 'feuer-einsatz' ) . '"><article class="feuer-call-featured">';
		$html .= '<a class="feuer-call-featured-media' . ( '' === $image ? ' is-placeholder' : '' ) . '" href="' . esc_url( $url ) . '" aria-label="' . esc_attr( $row['title'] ) . '">';
		if ( '' !== $image ) {
			$html .= '<img src="' . esc_url( $image ) . '" class="feuer-call-featured-image" alt="' . esc_attr( $row['title'] ) . '" decoding="async" loading="eager">';
		}
		$html .= '</a><div class="feuer-call-featured-body"><div class="feuer-call-eyebrow"><span>' . esc_html__( 'Letzter Einsatz', 'feuer-einsatz' ) . '</span>' . self::category_badge( $row ) . '</div>';
		$html .= '<p class="feuer-call-featured-number">' . esc_html__( 'Einsatz-Nr.', 'feuer-einsatz' ) . ' <strong>' . esc_html( $row['number'] ) . '</strong></p>';
		$html .= '<h2><a href="' . esc_url( $url ) . '">' . esc_html( $row['title'] ) . '</a></h2>';
		$html .= '<p class="feuer-call-featured-date">' . esc_html( self::when( $row ) ) . '</p>';
		$excerpt = self::excerpt( $row );
		if ( '' !== $excerpt ) {
			$html .= '<p class="feuer-call-featured-excerpt">' . esc_html( $excerpt ) . '</p>';
		}
		$html .= '<a class="feuer-call-read-more" href="' . esc_url( $url ) . '">' . esc_html__( 'Einsatz ansehen', 'feuer-einsatz' ) . '<span aria-hidden="true">→</span></a>';
		return $html . '</div></article></section>';
	}

	private static function row( array $row ): string {
		$url   = get_permalink( $row['id'] );
		$html  = '<article class="feuer-call-card feuer-call-row"><div class="feuer-call-number"><span>' . esc_html__( 'Einsatz-Nr.', 'feuer-einsatz' ) . '</span> <strong>' . esc_html( $row['number'] ) . '</strong></div>';
		$html .= '<div class="feuer-call-row-content">' . self::category_badge( $row ) . '<h2><a href="' . esc_url( $url ) . '">' . esc_html( $row['title'] ) . '</a></h2>';
		$excerpt = self::excerpt( $row );
		if ( '' !== $excerpt ) {
			$html .= '<p class="feu-einsatz-compact-excerpt">' . esc_html( $excerpt ) . '</p>';
		}
		return $html . '<p class="feuer-call-row-date">' . esc_html( self::when( $row ) ) . '</p></div></article>';
	}

	/**
	 * Old pagination: ?feu_page=N (&jahr=YYYY), first and last page, two pages around the current one.
	 */
	private static function pagination( int $page, int $pages, int $year ): string {
		if ( $pages < 2 ) {
			return '';
		}
		$link = static function ( int $n ) use ( $year ): string {
			$args = array( 'feu_page' => $n );
			if ( $year ) {
				$args['jahr'] = $year;
			}
			return add_query_arg( $args, self::base_url() );
		};
		$items = array();
		if ( $page > 1 ) {
			$items[] = '<a class="prev page-numbers" href="' . esc_url( $link( $page - 1 ) ) . '">' . esc_html__( '‹ Zurück', 'feuer-einsatz' ) . '</a>';
		}
		$dots = false;
		for ( $n = 1; $n <= $pages; $n++ ) {
			if ( $n === $page ) {
				$items[] = '<span aria-current="page" class="page-numbers current">' . $n . '</span>';
				$dots    = true;
			} elseif ( 1 === $n || $n === $pages || abs( $n - $page ) <= 2 ) {
				$items[] = '<a class="page-numbers" href="' . esc_url( $link( $n ) ) . '">' . $n . '</a>';
				$dots    = true;
			} elseif ( $dots ) {
				$items[] = '<span class="page-numbers dots">…</span>';
				$dots    = false;
			}
		}
		if ( $page < $pages ) {
			$items[] = '<a class="next page-numbers" href="' . esc_url( $link( $page + 1 ) ) . '">' . esc_html__( 'Weiter >', 'feuer-einsatz' ) . '</a>';
		}
		return '<nav aria-label="' . esc_attr__( 'Seitennavigation', 'feuer-einsatz' ) . '" class="mt-4 feuer-calls-pagination"><ul class="page-numbers"><li>' . implode( '</li><li>', $items ) . '</li></ul></nav>';
	}

	/**
	 * Address of the page the overview stands on, without paging parameters.
	 */
	private static function base_url(): string {
		$page = get_queried_object();
		if ( $page instanceof \WP_Post ) {
			return (string) get_permalink( $page );
		}
		return home_url( user_trailingslashit( Legacy_Routes::BASE ) );
	}

	private static function sidebar_inner( int $year ): string {
		$rows  = array_values( self::rows() );
		$years = array();
		foreach ( $rows as $row ) {
			$years[ $row['year'] ] = ( $years[ $row['year'] ] ?? 0 ) + 1;
		}
		krsort( $years );
		$html  = '<div class="sticky-top feu-einsatz-overview-sidebar"><section class="card feu-einsatz-sidebar-year border-0 shadow-sm mb-4"><div class="card-header bg-light"><h2 class="h5 mb-0">' . esc_html__( 'Jahr auswählen', 'feuer-einsatz' ) . '</h2></div><div class="card-body">';
		$html .= '<form method="get" action="' . esc_url( self::base_url() ) . '" class="feu-einsatz-overview-year-form"><label for="feu-einsatz-overview-sidebar-year-select" class="screen-reader-text">' . esc_html__( 'Jahr auswählen', 'feuer-einsatz' ) . '</label>';
		$html .= '<select name="jahr" id="feu-einsatz-overview-sidebar-year-select" class="form-select"><option value="">' . esc_html__( 'Alle Jahre', 'feuer-einsatz' ) . '</option>';
		foreach ( $years as $y => $count ) {
			$html .= '<option value="' . esc_attr( (string) $y ) . '"' . selected( $year, $y, false ) . '>' . esc_html( $y . ' (' . $count . ')' ) . '</option>';
		}
		$html .= '</select><button type="submit" class="btn btn-secondary btn-sm mt-3">' . esc_html__( 'Jahr anzeigen', 'feuer-einsatz' ) . '</button></form></div></section>';

		$pool   = $year ? array_filter( $rows, static fn( array $r ): bool => $r['year'] === $year ) : $rows;
		$counts = array();
		foreach ( $pool as $row ) {
			if ( $row['category'] ) {
				$counts[ $row['category']['name'] ] = ( $counts[ $row['category']['name'] ] ?? 0 ) + 1;
			}
		}
		uksort( $counts, static fn( $a, $b ): int => array( $counts[ $b ], (string) $a ) <=> array( $counts[ $a ], (string) $b ) );
		$all   = count( $pool );
		$items = array();
		foreach ( $counts as $name => $count ) {
			$share   = $all ? round( $count / $all * 100, 1 ) : 0;
			$share   = rtrim( rtrim( number_format( $share, 1, '.', '' ), '0' ), '.' );
			$items[] = '<div class="feu-einsatz-overview-stat-item"><div class="d-flex justify-content-between gap-3 mb-1"><span class="feu-einsatz-overview-stat-name">' . esc_html( (string) $name ) . '</span><span class="text-muted">' . esc_html( $count . ' (' . $share . '%)' ) . '</span></div><div class="progress feu-einsatz-overview-progress"><div class="progress-bar bg-secondary" style="width: ' . esc_attr( $share ) . '%;"></div></div></div>';
		}
		/* translators: %s: year or "Alle Jahre" */
		$html .= '<section class="card feu-einsatz-sidebar-stats border-0 shadow-sm"><div class="card-header bg-light"><h2 class="h5 mb-0">' . esc_html( sprintf( __( 'Statistik %s', 'feuer-einsatz' ), $year ? (string) $year : __( 'Alle Jahre', 'feuer-einsatz' ) ) ) . '</h2></div><div class="card-body"><div class="feu-einsatz-overview-stats">';
		$html .= implode( '', array_slice( $items, 0, self::STATS_SHOWN ) );
		if ( count( $items ) > self::STATS_SHOWN ) {
			$html .= '<details class="feu-einsatz-overview-stats-more"><summary>' . esc_html__( 'Weitere Stichworte', 'feuer-einsatz' ) . '</summary>' . implode( '', array_slice( $items, self::STATS_SHOWN ) ) . '</details>';
		}
		return $html . '</div></div></section></div>';
	}
}
