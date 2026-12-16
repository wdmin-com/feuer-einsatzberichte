<?php
/**
 * Public report routes and list shortcode.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Reports;

use FeuerEinsatz\Statistics\Statistics_Service;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Uses published WordPress posts without loading administrative classes.
 */
final class Public_Controller {
	private const LEGACY_OVERVIEW = array( 'feu_einsatz_liste', 'feu_einsatz_seite' );
	private const OWN_SHORTCODES  = array( 'feuer_einsatz_liste', 'feu_einsatz_liste', 'feu_einsatz_seite', 'feu_einsatz_sidebar', 'feu_einsatz_letzte', 'feu_einsatz_alarm_liste' );
	/**
	 * Registers public integrations.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_filter( 'template_include', array( self::class, 'template' ) );
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue_assets' ) );
		add_shortcode( 'feuer_einsatz_liste', array( self::class, 'list_shortcode' ) );
		// Shortcodes of the old plugin keep working on existing pages.
		foreach ( self::LEGACY_OVERVIEW as $tag ) {
			add_shortcode( $tag, array( self::class, 'overview_shortcode' ) );
		}
		add_shortcode( 'feu_einsatz_sidebar', array( self::class, 'sidebar_shortcode' ) );
		add_shortcode( 'feu_einsatz_letzte', array( self::class, 'list_shortcode' ) );
		add_shortcode( 'feu_einsatz_alarm_liste', array( self::class, 'list_shortcode' ) );
		add_shortcode( 'feu_einsatz_gebiet', array( self::class, 'area_shortcode' ) );
		add_shortcode( 'feu_einsatz_anzahl', array( self::class, 'count_shortcode' ) );
		add_shortcode( 'feu_einsatz_aktuell', array( self::class, 'current_count_shortcode' ) );
		add_shortcode( 'feu_einsatz_vorjahr', array( self::class, 'previous_count_shortcode' ) );
	}

	/**
	 * Loads public styles only for this plugin's report routes.
	 *
	 * @return void
	 */
	public static function enqueue_assets(): void {
		if ( is_singular( Report_Type::NAME ) || is_post_type_archive( Report_Type::NAME ) || is_tax( Category_Taxonomy::NAME ) || self::page_has_shortcode() ) {
			wp_enqueue_style( 'feuer-einsatz-public', plugins_url( 'assets/css/public.css', FEUER_EINSATZ_FILE ), array(), FEUER_EINSATZ_VERSION );
		}
		if ( is_singular( Report_Type::NAME ) ) {
			wp_enqueue_style( 'feuer-einsatz-leaflet', plugins_url( 'assets/vendor/leaflet/leaflet.css', FEUER_EINSATZ_FILE ), array(), '1.9.4' );
			wp_enqueue_script( 'feuer-einsatz-leaflet', plugins_url( 'assets/vendor/leaflet/leaflet.js', FEUER_EINSATZ_FILE ), array(), '1.9.4', true );
			wp_enqueue_script( 'feuer-einsatz-public-map', plugins_url( 'assets/js/public-map.js', FEUER_EINSATZ_FILE ), array( 'feuer-einsatz-leaflet' ), FEUER_EINSATZ_VERSION, true );
		}
	}

	/**
	 * Selects plugin templates for its public post type.
	 *
	 * @param string $template Theme template.
	 * @return string
	 */
	public static function template( string $template ): string {
		if ( is_singular( Report_Type::NAME ) ) {
			$plugin_template = FEUER_EINSATZ_DIR . 'templates/public/single-report.php';
			return is_file( $plugin_template ) ? $plugin_template : $template;
		}
		if ( is_tax( Category_Taxonomy::NAME ) ) {
			$plugin_template = FEUER_EINSATZ_DIR . 'templates/public/category-reports.php';
			return is_file( $plugin_template ) ? $plugin_template : $template;
		}
		if ( is_post_type_archive( Report_Type::NAME ) ) {
			$plugin_template = FEUER_EINSATZ_DIR . 'templates/public/archive-reports.php';
			return is_file( $plugin_template ) ? $plugin_template : $template;
		}
		return $template;
	}

	/**
	 * Lists recent published reports; never reads private post metadata.
	 *
	 * @param array<string, mixed> $attributes Shortcode attributes.
	 * @return string
	 */
	public static function list_shortcode( $attributes = array() ): string {
		$attributes = shortcode_atts( array( 'limit' => 10 ), is_array( $attributes ) ? $attributes : array(), 'feuer_einsatz_liste' );
		$limit = max( 1, min( 50, absint( $attributes['limit'] ) ) );
		$query = new \WP_Query( array( 'post_type' => Report_Type::NAME, 'post_status' => 'publish', 'posts_per_page' => $limit, 'no_found_rows' => true, 'ignore_sticky_posts' => true ) );
		if ( ! $query->have_posts() ) {
			return '<p>' . esc_html__( 'Derzeit sind keine Einsatzberichte veröffentlicht.', 'feuer-einsatz' ) . '</p>';
		}
		$html = '<ul class="feuer-einsatz-public-list">';
		foreach ( $query->posts as $post ) {
			$html .= '<li><a href="' . esc_url( get_permalink( $post ) ) . '">' . esc_html( get_the_title( $post ) ) . '</a></li>';
		}
		return $html . '</ul>';
	}

	/**
	 * Overview of the old plugin ([feu_einsatz_liste], [feu_einsatz_seite]) with ?jahr= and ?feu_page=.
	 *
	 * @return string
	 */
	public static function overview_shortcode(): string {
		return Public_Overview::render();
	}

	/**
	 * Year filter and keyword counts alone.
	 *
	 * @return string
	 */
	public static function sidebar_shortcode(): string {
		return Public_Overview::render_sidebar();
	}

	/**
	 * Old area page shortcode. The old page under /einsaetze/einsatzgebiet/ was not reachable;
	 * the tag stays registered so it never shows as raw text.
	 *
	 * @return string
	 */
	public static function area_shortcode(): string {
		return '';
	}

	/**
	 * Whether the current page shows one of this plugin's shortcodes.
	 *
	 * @return bool
	 */
	private static function page_has_shortcode(): bool {
		if ( ! is_singular() ) {
			return false;
		}
		$post = get_queried_object();
		if ( ! $post instanceof \WP_Post ) {
			return false;
		}
		foreach ( self::OWN_SHORTCODES as $tag ) {
			if ( has_shortcode( $post->post_content, $tag ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Legacy annual count shortcode using the incident date.
	 *
	 * @param array<string, mixed> $attributes Shortcode attributes.
	 * @return string
	 */
	public static function count_shortcode( $attributes = array() ): string {
		$attributes = shortcode_atts( array( 'zeitraum' => 'aktuell' ), is_array( $attributes ) ? $attributes : array(), 'feu_einsatz_anzahl' );
		$period = sanitize_key( (string) $attributes['zeitraum'] );
		$year = (int) current_time( 'Y' );
		if ( in_array( $period, array( 'vorjahr', 'previous', 'last' ), true ) ) {
			--$year;
		}
		$counts = ( new Statistics_Service() )->annual( $year );
		return is_wp_error( $counts ) ? '<span class="feuer-einsatz-public-error" role="alert">' . implode( ' ', array_map( 'esc_html', $counts->get_error_messages() ) ) . '</span>' : (string) $counts['reports'];
	}

	/**
	 * Legacy current-year shortcode.
	 *
	 * @return string
	 */
	public static function current_count_shortcode(): string {
		return self::count_shortcode( array( 'zeitraum' => 'aktuell' ) );
	}

	/**
	 * Legacy previous-year shortcode.
	 *
	 * @return string
	 */
	public static function previous_count_shortcode(): string {
		return self::count_shortcode( array( 'zeitraum' => 'vorjahr' ) );
	}
}
