<?php
/**
 * Incident statistics in the WordPress administration: period, key figures,
 * breakdowns, data quality and CSV export.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Statistics;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * View over the statistics service.
 */
final class Statistics_Admin {
	public const PAGE          = 'feuer-einsatz-statistics';
	public const EXPORT_ACTION = 'feuer_einsatz_statistics_csv';
	private const PEOPLE_SHOWN = 20;

	public static function register(): void {
		add_action( 'admin_post_' . self::EXPORT_ACTION, array( self::class, 'export_csv' ) );
	}

	/** @return array{from: string, to: string, year: int, custom: bool, filters: array<string, int>} */
	private static function request(): array {
		$this_year = (int) current_time( 'Y' );
		$year      = isset( $_GET['year'] ) ? absint( wp_unslash( $_GET['year'] ) ) : 0;
		$from      = isset( $_GET['from'] ) && is_scalar( $_GET['from'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['from'] ) ) : '';
		$to        = isset( $_GET['to'] ) && is_scalar( $_GET['to'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['to'] ) ) : '';
		$custom    = '' !== $from || '' !== $to;
		if ( $custom ) {
			$from = '' !== $from ? $from : substr( $to, 0, 4 ) . '-01-01';
			$to   = '' !== $to ? $to : substr( $from, 0, 4 ) . '-12-31';
			$year = (int) substr( $from, 0, 4 );
		} else {
			$year = $year >= 1900 && $year <= 2100 ? $year : $this_year;
			$from = $year . '-01-01';
			$to   = $year . '-12-31';
		}
		$filters = array();
		foreach ( array( 'category', 'organization', 'person' ) as $key ) {
			if ( ! empty( $_GET[ $key ] ) ) {
				$filters[ $key ] = absint( wp_unslash( $_GET[ $key ] ) );
			}
		}
		return array( 'from' => $from, 'to' => $to, 'year' => $year, 'custom' => $custom, 'filters' => array_filter( $filters ) );
	}

	/** The comparison span: the same days one year earlier, cut off at today so a running year is compared fairly. */
	private static function comparison_range( string $from, string $to ): array {
		$today = current_time( 'Y-m-d' );
		$end   = $to > $today && $from <= $today ? $today : $to;
		[ $prev_from, $prev_to ] = Statistics_Service::previous_year( $from, $end );
		return array( 'from' => $prev_from, 'to' => $prev_to, 'current_to' => $end, 'cut' => $end !== $to );
	}

	private static function date_label( string $date, string $format = 'j. F Y' ): string {
		return date_i18n( $format, (int) strtotime( $date . ' 12:00:00' ) );
	}

	private static function period_label( string $from, string $to ): string {
		if ( substr( $from, 5 ) === '01-01' && substr( $to, 5 ) === '12-31' && substr( $from, 0, 4 ) === substr( $to, 0, 4 ) ) {
			return sprintf( /* translators: %s: year */ __( 'Jahr %s', 'feuer-einsatz' ), substr( $from, 0, 4 ) );
		}
		return self::date_label( $from ) . ' – ' . self::date_label( $to );
	}

	private static function url( array $args ): string {
		return add_query_arg( array_merge( array( 'page' => self::PAGE ), $args ), admin_url( 'admin.php' ) );
	}

	public static function render(): void {
		if ( ! current_user_can( 'feuer_einsatz_view_statistics' ) ) {
			wp_die( esc_html__( 'Sie dürfen die Einsatzstatistik nicht öffnen.', 'feuer-einsatz' ) );
		}
		$req     = self::request();
		$service = new Statistics_Service();
		$data    = $service->detailed( $req['from'], $req['to'], $req['filters'] );

		echo '<div class="wrap feuer-einsatz-statistics">';
		$actions = array();
		if ( ! is_wp_error( $data ) ) {
			$csv       = wp_nonce_url( add_query_arg( array_merge( array( 'action' => self::EXPORT_ACTION, 'from' => $req['from'], 'to' => $req['to'] ), $req['filters'] ), admin_url( 'admin-post.php' ) ), self::EXPORT_ACTION );
			$actions[] = array( 'label' => __( 'Als CSV herunterladen', 'feuer-einsatz' ), 'url' => $csv );
		}
		\FeuerEinsatz\Admin\Admin_Ui::page_header( __( 'Einsatzstatistik', 'feuer-einsatz' ), array( 'actions' => $actions ) );
		self::render_filters( $req );

		if ( is_wp_error( $data ) ) {
			echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Die Statistik konnte nicht geladen werden.', 'feuer-einsatz' ) . '</strong></p><ul>';
			foreach ( $data->get_error_messages() as $message ) {
				echo '<li>' . esc_html( $message ) . '</li>';
			}
			echo '</ul></div></div>';
			return;
		}

		echo '<p class="feuer-einsatz-period">' . esc_html( self::period_label( $req['from'], $req['to'] ) ) . ( $req['filters'] ? ' · ' . esc_html__( 'gefiltert', 'feuer-einsatz' ) . ' <a href="' . esc_url( self::url( $req['custom'] ? array( 'from' => $req['from'], 'to' => $req['to'] ) : array( 'year' => $req['year'] ) ) ) . '">' . esc_html__( 'Filter entfernen', 'feuer-einsatz' ) . '</a>' : '' ) . '</p>';
		self::render_unpublished_notice( $service, $req );

		if ( 0 === $data['reports'] ) {
			echo '<div class="feuer-einsatz-empty"><p><strong>' . esc_html__( 'Für diesen Zeitraum gibt es keine veröffentlichten Einsätze.', 'feuer-einsatz' ) . '</strong></p><p>' . esc_html__( 'Wählen Sie ein anderes Jahr oder entfernen Sie die Filter. Gezählt werden nur veröffentlichte Einsätze.', 'feuer-einsatz' ) . '</p></div></div>';
			return;
		}

		$cmp      = self::comparison_range( $req['from'], $req['to'] );
		// Periods over one year overlap their own "previous year"; they are compared year by year in the chart instead.
		$span     = ( (int) strtotime( $req['to'] ) - (int) strtotime( $req['from'] ) ) / DAY_IN_SECONDS;
		$previous = $span > 366 ? null : $service->detailed( $cmp['from'], $cmp['to'], $req['filters'] );
		$previous = is_wp_error( $previous ) ? null : $previous;
		$current  = $data;
		if ( $cmp['cut'] ) {
			// Same days as the comparison period; the running year must not be compared with a full year.
			$cut = $service->detailed( $req['from'], $cmp['current_to'], $req['filters'] );
			$current = is_wp_error( $cut ) ? $data : $cut;
		}
		self::render_kpis( $data, $current, $previous, $cmp );
		self::render_timeline( $data, $req );

		echo '<div class="feuer-einsatz-grid">';
		self::section(
			__( 'Nach Kategorie', 'feuer-einsatz' ),
			Chart::bars( $data['by_category'], $data['reports'], __( 'Einsätze nach Kategorie', 'feuer-einsatz' ) ),
			__( 'Anteil an allen Einsätzen. Ein Einsatz mit mehreren Kategorien zählt in jeder; die Summe kann daher über 100 % liegen.', 'feuer-einsatz' ) . ( $data['quality']['without_category'] > 0 ? ' ' . sprintf( /* translators: %s: count */ __( 'Ohne Kategorie: %s.', 'feuer-einsatz' ), number_format_i18n( $data['quality']['without_category'] ) ) : '' )
		);
		if ( $data['by_organization'] ) {
			self::section( __( 'Kräfte vor Ort', 'feuer-einsatz' ), Chart::bars( $data['by_organization'], $data['reports'], __( 'Einsätze nach beteiligten Organisationen', 'feuer-einsatz' ) ), __( 'Anteil der Einsätze, an denen die Organisation beteiligt war.', 'feuer-einsatz' ) );
		}
		self::section( __( 'Nach Wochentag', 'feuer-einsatz' ), Chart::columns( self::weekday_points( $data ), __( 'Einsätze nach Wochentag', 'feuer-einsatz' ) ) );
		$with_time = $data['reports'] - $data['quality']['without_time'];
		self::section(
			__( 'Nach Tageszeit', 'feuer-einsatz' ),
			$with_time > 0 ? Chart::columns( self::hour_points( $data ), __( 'Einsätze nach Alarmierungszeit in Drei-Stunden-Abschnitten', 'feuer-einsatz' ) ) : '<p class="feuer-einsatz-muted">' . esc_html__( 'Für keinen Einsatz im Zeitraum ist eine Uhrzeit erfasst.', 'feuer-einsatz' ) . '</p>',
			sprintf( /* translators: 1: reports with time, 2: all reports */ __( 'Grundlage: %1$s von %2$s Einsätzen mit erfasster Uhrzeit.', 'feuer-einsatz' ), number_format_i18n( $with_time ), number_format_i18n( $data['reports'] ) )
		);
		echo '</div>';

		self::render_people( $data );
		self::render_quality( $data );
		echo '<p class="description feuer-einsatz-footnote">' . esc_html__( 'Gezählt werden veröffentlichte Einsätze nach ihrem Einsatzdatum; fehlt es, gilt das Veröffentlichungsdatum. Teilnahmen sind historische Zuordnungen und ändern sich nicht, wenn ein Profil später geändert wird.', 'feuer-einsatz' ) . '</p></div>';
	}

	private static function render_filters( array $req ): void {
		$this_year = (int) current_time( 'Y' );
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" class="feuer-einsatz-filterbar"><input type="hidden" name="page" value="' . esc_attr( self::PAGE ) . '">';
		echo '<label for="fe-stat-year">' . esc_html__( 'Jahr', 'feuer-einsatz' ) . '</label> <select id="fe-stat-year" name="year">';
		if ( $req['custom'] ) {
			echo '<option value="" selected disabled>' . esc_html__( 'Eigener Zeitraum', 'feuer-einsatz' ) . '</option>';
		}
		for ( $y = $this_year; $y >= $this_year - 9; $y-- ) {
			echo '<option value="' . esc_attr( (string) $y ) . '"' . selected( ! $req['custom'] && $req['year'] === $y, true, false ) . '>' . esc_html( (string) $y ) . '</option>';
		}
		echo '</select>';
		$terms = get_terms( array( 'taxonomy' => \FeuerEinsatz\Reports\Category_Taxonomy::NAME, 'hide_empty' => false ) );
		if ( is_array( $terms ) && $terms ) {
			echo '<label for="fe-stat-cat">' . esc_html__( 'Kategorie', 'feuer-einsatz' ) . '</label> <select id="fe-stat-cat" name="category"><option value="0">' . esc_html__( 'Alle', 'feuer-einsatz' ) . '</option>';
			foreach ( $terms as $term ) {
				echo '<option value="' . esc_attr( (string) $term->term_id ) . '"' . selected( $req['filters']['category'] ?? 0, (int) $term->term_id, false ) . '>' . esc_html( $term->name ) . '</option>';
			}
			echo '</select>';
		}
		$orgs = ( new \FeuerEinsatz\Organizations\Organization_Service() )->list_all();
		if ( is_array( $orgs ) && $orgs ) {
			echo '<label for="fe-stat-org">' . esc_html__( 'Kräfte vor Ort', 'feuer-einsatz' ) . '</label> <select id="fe-stat-org" name="organization"><option value="0">' . esc_html__( 'Alle', 'feuer-einsatz' ) . '</option>';
			foreach ( $orgs as $org ) {
				echo '<option value="' . esc_attr( (string) $org['id'] ) . '"' . selected( $req['filters']['organization'] ?? 0, (int) $org['id'], false ) . '>' . esc_html( $org['name'] ) . '</option>';
			}
			echo '</select>';
		}
		if ( ! empty( $req['filters']['person'] ) ) {
			echo '<input type="hidden" name="person" value="' . esc_attr( (string) $req['filters']['person'] ) . '">';
		}
		echo '<button class="button" type="submit">' . esc_html__( 'Anzeigen', 'feuer-einsatz' ) . '</button></form>';
		echo '<details class="feuer-einsatz-custom-range"' . ( $req['custom'] ? ' open' : '' ) . '><summary>' . esc_html__( 'Eigenen Zeitraum wählen', 'feuer-einsatz' ) . '</summary><form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" class="feuer-einsatz-filterbar"><input type="hidden" name="page" value="' . esc_attr( self::PAGE ) . '">';
		foreach ( $req['filters'] as $key => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $key ) . '" value="' . esc_attr( (string) $value ) . '">';
		}
		echo '<label for="fe-stat-from">' . esc_html__( 'Von', 'feuer-einsatz' ) . '</label> <input id="fe-stat-from" type="date" name="from" required value="' . esc_attr( $req['from'] ) . '"> <label for="fe-stat-to">' . esc_html__( 'Bis', 'feuer-einsatz' ) . '</label> <input id="fe-stat-to" type="date" name="to" required value="' . esc_attr( $req['to'] ) . '"> <button class="button" type="submit">' . esc_html__( 'Zeitraum anzeigen', 'feuer-einsatz' ) . '</button>';
		echo ' <a href="' . esc_url( self::url( array( 'from' => ( $this_year - 4 ) . '-01-01', 'to' => $this_year . '-12-31' ) ) ) . '">' . esc_html__( 'Letzte 5 Jahre', 'feuer-einsatz' ) . '</a></form></details>';
	}

	private static function render_unpublished_notice( Statistics_Service $service, array $req ): void {
		$open = $service->unpublished( $req['from'], $req['to'] );
		if ( is_wp_error( $open ) || 0 === array_sum( $open ) ) {
			return;
		}
		$parts = array();
		if ( $open['draft'] > 0 ) {
			$parts[] = sprintf( /* translators: %s: count */ _n( '%s Entwurf', '%s Entwürfe', $open['draft'], 'feuer-einsatz' ), number_format_i18n( $open['draft'] ) );
		}
		if ( $open['pending'] > 0 ) {
			$parts[] = sprintf( /* translators: %s: count */ __( '%s zur Prüfung', 'feuer-einsatz' ), number_format_i18n( $open['pending'] ) );
		}
		if ( $open['private'] > 0 ) {
			$parts[] = sprintf( /* translators: %s: count */ __( '%s privat', 'feuer-einsatz' ), number_format_i18n( $open['private'] ) );
		}
		echo '<div class="notice notice-info inline"><p>' . esc_html( sprintf( /* translators: %s: list of counts */ __( 'Nicht mitgezählt, weil noch nicht veröffentlicht: %s.', 'feuer-einsatz' ), implode( ', ', $parts ) ) ) . ' <a href="' . esc_url( add_query_arg( array( 'page' => 'feuer-einsatzberichte', 'status' => $open['pending'] > 0 ? 'pending' : 'draft' ), admin_url( 'admin.php' ) ) ) . '">' . esc_html__( 'Einsätze öffnen', 'feuer-einsatz' ) . '</a></p></div>';
	}

	private static function render_kpis( array $data, array $current, ?array $previous, array $cmp ): void {
		$compare_to = $cmp['cut']
			? sprintf( /* translators: %s: day and month */ __( 'Vorjahr bis %s', 'feuer-einsatz' ), self::date_label( $cmp['current_to'], 'j.n.' ) )
			: __( 'Vorjahreszeitraum', 'feuer-einsatz' );
		$cmp_value = static fn( string $key ) => null === $previous ? null : (float) $previous[ $key ];
		$cur_value = static fn( string $key ) => null === $previous ? null : (float) $current[ $key ];
		echo '<div class="feuer-einsatz-kpis">';
		echo Chart::kpi( __( 'Einsätze', 'feuer-einsatz' ), number_format_i18n( $data['reports'] ), $cur_value( 'reports' ), $cmp_value( 'reports' ), $compare_to, null === $previous ? '' : number_format_i18n( $previous['reports'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in Chart.
		echo Chart::kpi( __( 'Teilnahmen', 'feuer-einsatz' ), number_format_i18n( $data['assignments'] ), $cur_value( 'assignments' ), $cmp_value( 'assignments' ), $compare_to, null === $previous ? '' : number_format_i18n( $previous['assignments'] ), __( 'Jede Zuordnung einer Person zu einem Einsatz', 'feuer-einsatz' ) ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo Chart::kpi( __( 'Eingesetzte Personen', 'feuer-einsatz' ), number_format_i18n( $data['people'] ), $cur_value( 'people' ), $cmp_value( 'people' ), $compare_to, null === $previous ? '' : number_format_i18n( $previous['people'] ), __( 'Verschiedene Personen mit mindestens einem Einsatz', 'feuer-einsatz' ) ); // phpcs:ignore WordPress.Security.EscapeOutput
		$avg      = null === $data['avg_crew'] ? '—' : number_format_i18n( $data['avg_crew'], 1 );
		$prev_avg = null === $previous || null === $previous['avg_crew'] || null === $current['avg_crew'] ? null : (float) $previous['avg_crew'];
		echo Chart::kpi( __( 'Ø Personen je Einsatz', 'feuer-einsatz' ), $avg, null === $prev_avg ? null : (float) $current['avg_crew'], $prev_avg, $compare_to, null === $prev_avg ? '' : number_format_i18n( $prev_avg, 1 ), sprintf( /* translators: %s: count */ __( 'Bei %s Einsätzen mit erfasster Besatzung', 'feuer-einsatz' ), number_format_i18n( $data['staffed_reports'] ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo '</div>';
	}

	private static function render_timeline( array $data, array $req ): void {
		$months = count( $data['by_month'] );
		if ( $months > 24 ) {
			$points = array();
			foreach ( $data['by_year'] as $year => $count ) {
				$points[] = array( 'label' => (string) $year, 'long' => (string) $year, 'value' => (int) $count );
			}
			self::section( __( 'Einsätze pro Jahr', 'feuer-einsatz' ), Chart::columns( $points, __( 'Einsätze pro Jahr', 'feuer-einsatz' ) ), '', 'feuer-einsatz-section-wide' );
			return;
		}
		$previous = array();
		if ( $months <= 12 ) {
			[ $prev_from, $prev_to ] = Statistics_Service::previous_year( $req['from'], $req['to'] );
			$prev = ( new Statistics_Service() )->detailed( $prev_from, $prev_to, $req['filters'] );
			$previous = is_wp_error( $prev ) ? array() : $prev['by_month'];
		}
		$points = array();
		$today  = current_time( 'Y-m' );
		foreach ( $data['by_month'] as $month => $count ) {
			$prev_key = ( (int) substr( $month, 0, 4 ) - 1 ) . substr( $month, 4 );
			$point    = array(
				'label' => date_i18n( $months > 12 ? 'M y' : 'M', (int) strtotime( $month . '-15' ) ),
				'long'  => date_i18n( 'F Y', (int) strtotime( $month . '-15' ) ),
				'value' => $month > $today ? 0 : (int) $count,
			);
			if ( $previous ) {
				$point['previous'] = (int) ( $previous[ $prev_key ] ?? 0 );
			}
			$points[] = $point;
		}
		$title = __( 'Einsätze pro Monat', 'feuer-einsatz' );
		$chart = $previous
			? Chart::columns( $points, $title, self::period_label( $req['from'], $req['to'] ), __( 'Vorjahr', 'feuer-einsatz' ) )
			: Chart::columns( $points, $title );
		self::section( $title, $chart, '', 'feuer-einsatz-section-wide' );
	}

	/** @return array<int, array{label: string, long: string, value: int}> */
	private static function weekday_points( array $data ): array {
		$points = array();
		foreach ( $data['by_weekday'] as $day => $count ) {
			$time     = (int) strtotime( 'monday this week +' . ( (int) $day - 1 ) . ' days 12:00' );
			$points[] = array( 'label' => date_i18n( 'D', $time ), 'long' => date_i18n( 'l', $time ), 'value' => (int) $count );
		}
		return $points;
	}

	/** Three-hour blocks: 24 single hours are too thin to read with typical yearly numbers. */
	private static function hour_points( array $data ): array {
		$points = array();
		for ( $start = 0; $start < 24; $start += 3 ) {
			$count = 0;
			for ( $h = $start; $h < $start + 3; $h++ ) {
				$count += (int) $data['by_hour'][ $h ];
			}
			$label    = sprintf( '%02d–%02d', $start, $start + 3 );
			$points[] = array( 'label' => $label, 'long' => sprintf( /* translators: 1: start hour, 2: end hour */ __( '%1$02d:00 bis %2$02d:59 Uhr', 'feuer-einsatz' ), $start, $start + 2 ), 'value' => $count );
		}
		return $points;
	}

	private static function render_people( array $data ): void {
		echo '<div class="feuer-einsatz-grid">';
		$people = $data['by_person'];
		if ( $people ) {
			$rows = array();
			foreach ( $people as $index => $person ) {
				$rows[] = '<tr><td class="num feuer-einsatz-muted">' . esc_html( (string) ( $index + 1 ) ) . '</td><th scope="row">' . esc_html( $person['name'] ) . '</th><td class="num">' . esc_html( number_format_i18n( $person['reports'] ) ) . '</td><td class="num">' . esc_html( number_format_i18n( 100 * $person['reports'] / max( 1, $data['reports'] ), 0 ) ) . ' %</td><td>' . esc_html( $person['main_function'] ) . '</td></tr>';
			}
			$head  = '<table class="widefat striped feuer-einsatz-people"><thead><tr><th scope="col" class="num">#</th><th scope="col">' . esc_html__( 'Name', 'feuer-einsatz' ) . '</th><th scope="col" class="num">' . esc_html__( 'Einsätze', 'feuer-einsatz' ) . '</th><th scope="col" class="num">' . esc_html__( 'Beteiligung', 'feuer-einsatz' ) . '</th><th scope="col">' . esc_html__( 'Häufigste Funktion', 'feuer-einsatz' ) . '</th></tr></thead><tbody>';
			$table = $head . implode( '', array_slice( $rows, 0, self::PEOPLE_SHOWN ) ) . '</tbody></table>';
			if ( count( $rows ) > self::PEOPLE_SHOWN ) {
				$table .= '<details class="feuer-einsatz-more"><summary>' . esc_html( sprintf( /* translators: %d: number of further people */ __( 'Alle anzeigen (%d weitere)', 'feuer-einsatz' ), count( $rows ) - self::PEOPLE_SHOWN ) ) . '</summary>' . $head . implode( '', array_slice( $rows, self::PEOPLE_SHOWN ) ) . '</tbody></table></details>';
			}
			self::section( __( 'Einsatzbeteiligung je Person', 'feuer-einsatz' ), $table, __( 'Beteiligung: Anteil der Einsätze im Zeitraum, bei denen die Person zugeordnet war.', 'feuer-einsatz' ) );
		} else {
			self::section( __( 'Einsatzbeteiligung je Person', 'feuer-einsatz' ), '<p class="feuer-einsatz-muted">' . esc_html__( 'Für keinen Einsatz im Zeitraum sind Teilnehmer erfasst.', 'feuer-einsatz' ) . '</p>' );
		}
		self::section( __( 'Funktionen', 'feuer-einsatz' ), Chart::bars( $data['by_function'], $data['assignments'], __( 'Teilnahmen nach Funktion', 'feuer-einsatz' ) ), __( 'Anteil an allen Teilnahmen. Gezählt wird die beim Einsatz gespeicherte Funktion.', 'feuer-einsatz' ) );
		echo '</div>';
	}

	private static function render_quality( array $data ): void {
		$q     = $data['quality'];
		$items = array(
			'without_own_date' => _n( '%s Einsatz ohne Einsatzdatum – gezählt nach Veröffentlichungsdatum', '%s Einsätze ohne Einsatzdatum – gezählt nach Veröffentlichungsdatum', $q['without_own_date'], 'feuer-einsatz' ),
			'without_time'     => _n( '%s Einsatz ohne Uhrzeit – fehlt bei „Nach Tageszeit“', '%s Einsätze ohne Uhrzeit – fehlen bei „Nach Tageszeit“', $q['without_time'], 'feuer-einsatz' ),
			'without_category' => _n( '%s Einsatz ohne Kategorie', '%s Einsätze ohne Kategorie', $q['without_category'], 'feuer-einsatz' ),
			'without_people'   => _n( '%s Einsatz ohne erfasste Teilnehmer – fehlt bei Teilnahmen und Personen', '%s Einsätze ohne erfasste Teilnehmer – fehlen bei Teilnahmen und Personen', $q['without_people'], 'feuer-einsatz' ),
		);
		echo '<section class="feuer-einsatz-section"><h2>' . esc_html__( 'Vollständigkeit der Daten', 'feuer-einsatz' ) . '</h2>';
		if ( 0 === array_sum( $q ) ) {
			echo '<p><span class="feuer-einsatz-status is-ok">' . esc_html__( 'Vollständig', 'feuer-einsatz' ) . '</span> ' . esc_html__( 'Alle Einsätze im Zeitraum haben Datum, Uhrzeit, Kategorie und Teilnehmer.', 'feuer-einsatz' ) . '</p></section>';
			return;
		}
		echo '<ul class="feuer-einsatz-checklist">';
		foreach ( $items as $key => $text ) {
			if ( $q[ $key ] > 0 ) {
				echo '<li><span class="feuer-einsatz-status is-warning">' . esc_html__( 'Lücke', 'feuer-einsatz' ) . '</span> ' . esc_html( sprintf( $text, number_format_i18n( $q[ $key ] ) ) ) . '</li>';
			}
		}
		echo '</ul><p class="description">' . esc_html__( 'Diese Angaben werden im Einsatz ergänzt. Veröffentlichte Einsätze können dafür auf „Entwurf“ zurückgesetzt werden.', 'feuer-einsatz' ) . '</p></section>';
	}

	private static function section( string $title, string $body, string $note = '', string $class = '' ): void {
		echo '<section class="feuer-einsatz-section ' . esc_attr( $class ) . '"><h2>' . esc_html( $title ) . '</h2>' . $body; // phpcs:ignore WordPress.Security.EscapeOutput -- body is built from escaped parts.
		if ( '' !== $note ) {
			echo '<p class="description">' . esc_html( $note ) . '</p>';
		}
		echo '</section>';
	}

	public static function export_csv(): void {
		if ( ! current_user_can( 'feuer_einsatz_view_statistics' ) ) {
			wp_die( esc_html__( 'Sie dürfen die Einsatzstatistik nicht exportieren.', 'feuer-einsatz' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::EXPORT_ACTION );
		$req  = self::request();
		$data = ( new Statistics_Service() )->detailed( $req['from'], $req['to'], $req['filters'] );
		if ( is_wp_error( $data ) ) {
			wp_die( esc_html( $data->get_error_message() ) );
		}
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="einsatzstatistik-' . $req['from'] . '-' . $req['to'] . '.csv"' );
		echo self::csv( $data ); // phpcs:ignore WordPress.Security.EscapeOutput -- CSV download.
		exit;
	}

	/** @param array<string, mixed> $data */
	public static function csv( array $data ): string {
		$h = fopen( 'php://temp', 'w+' );
		fwrite( $h, "\xEF\xBB\xBF" );
		$put = static function ( array $row ) use ( $h ): void {
			$row = array_map( static fn( $v ) => is_string( $v ) && preg_match( '/^[=+\-@\t\r]/', $v ) ? "'" . $v : $v, $row );
			fputcsv( $h, $row, ';', '"', '' );
		};
		$put( array( __( 'Bereich', 'feuer-einsatz' ), __( 'Wert', 'feuer-einsatz' ), __( 'Anzahl', 'feuer-einsatz' ), __( 'Anteil in %', 'feuer-einsatz' ) ) );
		$put( array( __( 'Zeitraum', 'feuer-einsatz' ), $data['from'] . ' – ' . $data['to'], '', '' ) );
		$put( array( __( 'Summe', 'feuer-einsatz' ), __( 'Veröffentlichte Einsätze', 'feuer-einsatz' ), $data['reports'], '' ) );
		$put( array( __( 'Summe', 'feuer-einsatz' ), __( 'Teilnahmen', 'feuer-einsatz' ), $data['assignments'], '' ) );
		$put( array( __( 'Summe', 'feuer-einsatz' ), __( 'Eingesetzte Personen', 'feuer-einsatz' ), $data['people'], '' ) );
		$put( array( __( 'Summe', 'feuer-einsatz' ), __( 'Ø Personen je Einsatz (mit Besatzung)', 'feuer-einsatz' ), null === $data['avg_crew'] ? '' : number_format( $data['avg_crew'], 1, ',', '' ), '' ) );
		$share = static fn( int $count, int $base ): string => $base > 0 ? number_format( 100 * $count / $base, 1, ',', '' ) : '';
		foreach ( $data['by_month'] as $month => $count ) {
			$put( array( __( 'Monat', 'feuer-einsatz' ), $month, $count, $share( $count, $data['reports'] ) ) );
		}
		foreach ( $data['by_weekday'] as $day => $count ) {
			$put( array( __( 'Wochentag', 'feuer-einsatz' ), date_i18n( 'l', (int) strtotime( 'monday this week +' . ( (int) $day - 1 ) . ' days 12:00' ) ), $count, $share( $count, $data['reports'] ) ) );
		}
		foreach ( $data['by_hour'] as $hour => $count ) {
			$put( array( __( 'Stunde', 'feuer-einsatz' ), sprintf( '%02d:00–%02d:59', $hour, $hour ), $count, $share( $count, $data['reports'] - $data['quality']['without_time'] ) ) );
		}
		foreach ( array( 'by_category' => __( 'Kategorie', 'feuer-einsatz' ), 'by_organization' => __( 'Kräfte vor Ort', 'feuer-einsatz' ) ) as $key => $title ) {
			foreach ( $data[ $key ] as $label => $count ) {
				$put( array( $title, (string) $label, $count, $share( $count, $data['reports'] ) ) );
			}
		}
		foreach ( $data['by_function'] as $label => $count ) {
			$put( array( __( 'Funktion', 'feuer-einsatz' ), (string) $label, $count, $share( $count, $data['assignments'] ) ) );
		}
		foreach ( $data['by_person'] as $person ) {
			$put( array( __( 'Person', 'feuer-einsatz' ), $person['name'], $person['reports'], $share( $person['reports'], $data['reports'] ) ) );
		}
		foreach ( $data['quality'] as $key => $count ) {
			$put( array( __( 'Datenqualität', 'feuer-einsatz' ), $key, $count, $share( $count, $data['reports'] ) ) );
		}
		rewind( $h );
		$out = (string) stream_get_contents( $h );
		fclose( $h );
		return $out;
	}
}
