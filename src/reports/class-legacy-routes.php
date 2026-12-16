<?php
/**
 * Public addresses compatible with the old plugin (feuer-einsatzberichte 3.3.x).
 *
 * Old site: /einsaetze/ is a normal page with the overview shortcode, reports live at
 * /einsaetze/{slug}/ or /einsaetze/{stichwort}/{slug}/, keyword pages at /einsaetze/{stichwort}/
 * (paged /einsaetze/{stichwort}/page/N/), short links ?p={old ID}. These addresses stay valid.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Reports;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Resolves /einsaetze/... to a report or a keyword page and builds the same addresses.
 */
final class Legacy_Routes {
	public const BASE        = 'einsaetze';
	public const PREFIX_META = '_feuer_einsatz_url_prefix';
	public const LEGACY_META = '_feuer_einsatz_legacy_id';
	public const PRIMARY_META = '_feuer_einsatz_primary_category';
	public const VERSION     = '1';
	private const VERSION_OPTION = 'feuer_einsatz_rewrite_version';
	private const PATH_VAR   = 'feuer_einsatz_path';
	private const CHILD_VAR  = 'feuer_einsatz_child';

	/**
	 * Registers hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'add_rules' ), 12 );
		add_action( 'init', array( self::class, 'maybe_flush' ), 99 );
		add_filter( 'query_vars', array( self::class, 'query_vars' ) );
		add_filter( 'request', array( self::class, 'resolve' ) );
		add_filter( 'post_type_link', array( self::class, 'report_link' ), 10, 2 );
		add_filter( 'term_link', array( self::class, 'term_link' ), 10, 3 );
		add_action( 'template_redirect', array( self::class, 'redirect' ), 1 );
	}

	/**
	 * Adds the old address patterns ahead of the generic post type rules.
	 *
	 * @return void
	 */
	public static function add_rules(): void {
		$base = self::BASE;
		add_rewrite_rule( "^{$base}/([^/]+)/page/?([0-9]{1,})/?$", 'index.php?' . self::PATH_VAR . '=$matches[1]&paged=$matches[2]', 'top' );
		add_rewrite_rule( "^{$base}/([^/]+)/([^/]+)/?$", 'index.php?' . self::PATH_VAR . '=$matches[1]&' . self::CHILD_VAR . '=$matches[2]', 'top' );
		add_rewrite_rule( "^{$base}/([^/]+)/?$", 'index.php?' . self::PATH_VAR . '=$matches[1]', 'top' );
	}

	/**
	 * Rebuilds rewrite rules once after an update that changed them.
	 *
	 * @return void
	 */
	public static function maybe_flush(): void {
		if ( self::VERSION === get_option( self::VERSION_OPTION ) ) {
			return;
		}
		flush_rewrite_rules( false );
		update_option( self::VERSION_OPTION, self::VERSION, true );
	}

	/**
	 * @param array<int, string> $vars Public query vars.
	 * @return array<int, string>
	 */
	public static function query_vars( array $vars ): array {
		$vars[] = self::PATH_VAR;
		$vars[] = self::CHILD_VAR;
		return $vars;
	}

	/**
	 * Turns a matched old address into a report or keyword page query.
	 *
	 * @param array<string, mixed> $vars Query vars.
	 * @return array<string, mixed>
	 */
	public static function resolve( array $vars ): array {
		if ( ! isset( $vars[ self::PATH_VAR ] ) ) {
			return $vars;
		}
		$first = sanitize_title( (string) $vars[ self::PATH_VAR ] );
		$child = isset( $vars[ self::CHILD_VAR ] ) ? sanitize_title( (string) $vars[ self::CHILD_VAR ] ) : '';
		$paged = isset( $vars['paged'] ) ? absint( $vars['paged'] ) : 0;
		unset( $vars[ self::PATH_VAR ], $vars[ self::CHILD_VAR ] );
		if ( '' === $child ) {
			if ( 0 === $paged && self::report_exists( $first ) ) {
				return self::single( $vars, $first );
			}
			if ( self::term( $first ) ) {
				$vars[ Category_Taxonomy::NAME ] = $first;
				if ( $paged > 1 ) {
					$vars['paged'] = $paged;
				}
				return $vars;
			}
			// Nothing under this address: WordPress answers 404, as the old plugin did.
			return '' !== $first ? self::single( $vars, $first ) : array( 'error' => '404' );
		}
		if ( self::term( $first ) && self::report_exists( $child ) ) {
			return self::single( $vars, $child );
		}
		return array( 'error' => '404' );
	}

	/**
	 * Builds /einsaetze/{stichwort}/{slug}/ for reports that had that address on the old site.
	 *
	 * @param string   $link Default link.
	 * @param mixed  $post Post (filters may pass anything).
	 * @return string
	 */
	public static function report_link( $link, $post ) {
		if ( ! $post instanceof \WP_Post || Report_Type::NAME !== $post->post_type || '' === $post->post_name || ! get_option( 'permalink_structure' ) ) {
			return $link;
		}
		if ( in_array( $post->post_status, array( 'draft', 'pending', 'auto-draft' ), true ) ) {
			return $link;
		}
		$prefix = sanitize_title( (string) get_post_meta( $post->ID, self::PREFIX_META, true ) );
		if ( '' === $prefix || ! self::term( $prefix ) ) {
			return $link;
		}
		return home_url( user_trailingslashit( self::BASE . '/' . $prefix . '/' . $post->post_name ) );
	}

	/**
	 * Keyword pages keep the old address /einsaetze/{slug}/.
	 *
	 * @param string   $link     Default link.
	 * @param mixed    $term     Term (filters may pass anything).
	 * @param string   $taxonomy Taxonomy.
	 * @return string
	 */
	public static function term_link( $link, $term, $taxonomy ) {
		if ( Category_Taxonomy::NAME !== $taxonomy || ! $term instanceof \WP_Term || ! get_option( 'permalink_structure' ) ) {
			return $link;
		}
		return home_url( user_trailingslashit( self::BASE . '/' . $term->slug ) );
	}

	/**
	 * Short links of old report IDs and the one canonical address of each report.
	 *
	 * @return void
	 */
	public static function redirect(): void {
		if ( is_404() ) {
			$old_id = absint( get_query_var( 'p' ) );
			if ( $old_id < 1 && isset( $_GET['p'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$old_id = absint( wp_unslash( $_GET['p'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			}
			$target = $old_id > 0 ? self::report_by_legacy_id( $old_id ) : 0;
			if ( $target > 0 ) {
				wp_safe_redirect( get_permalink( $target ), 301, 'Feuer Einsatzberichte' );
				exit;
			}
			return;
		}
		if ( ! is_singular( Report_Type::NAME ) || is_preview() || ! get_option( 'permalink_structure' ) ) {
			return;
		}
		$post = get_queried_object();
		if ( ! $post instanceof \WP_Post || 'publish' !== $post->post_status ) {
			return;
		}
		$canonical = (string) wp_parse_url( (string) get_permalink( $post ), PHP_URL_PATH );
		$requested = (string) wp_parse_url( isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '', PHP_URL_PATH ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( '' === $canonical || '' === $requested || ! empty( $_GET ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		if ( untrailingslashit( rawurldecode( $requested ) ) !== untrailingslashit( rawurldecode( $canonical ) ) ) {
			wp_safe_redirect( get_permalink( $post ), 301, 'Feuer Einsatzberichte' );
			exit;
		}
	}

	/**
	 * The public address of a report relative to the site, e.g. "einsaetze/feu/feu-niekampsweg/".
	 *
	 * @param int $report_id Report ID.
	 * @return string
	 */
	public static function relative_url( int $report_id ): string {
		$path = (string) wp_parse_url( (string) get_permalink( $report_id ), PHP_URL_PATH );
		$home = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		return ltrim( '' !== $home && str_starts_with( $path, $home ) ? substr( $path, strlen( $home ) ) : $path, '/' );
	}

	/**
	 * @param array<string, mixed> $vars Query vars.
	 * @param string               $slug Report slug.
	 * @return array<string, mixed>
	 */
	private static function single( array $vars, string $slug ): array {
		unset( $vars['paged'] );
		$vars['post_type']      = Report_Type::NAME;
		$vars[ Report_Type::NAME ] = $slug;
		$vars['name']           = $slug;
		return $vars;
	}

	private static function report_exists( string $slug ): bool {
		global $wpdb;
		if ( '' === $slug ) {
			return false;
		}
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_name = %s AND post_status NOT IN ('trash', 'auto-draft') LIMIT 1", Report_Type::NAME, $slug ) );
	}

	private static function term( string $slug ): bool {
		if ( '' === $slug ) {
			return false;
		}
		$term = get_term_by( 'slug', $slug, Category_Taxonomy::NAME );
		return $term instanceof \WP_Term;
	}

	private static function report_by_legacy_id( int $old_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s WHERE m.meta_value = %s AND p.post_type = %s AND p.post_status = 'publish' ORDER BY p.ID ASC LIMIT 1",
				self::LEGACY_META,
				(string) $old_id,
				Report_Type::NAME
			)
		);
	}
}
