<?php
/**
 * Search engine and social media metadata for report pages, keyword pages and the overview.
 *
 * One complete, consistent set per page: title, description, canonical, robots, Open Graph,
 * Twitter card and schema.org JSON-LD (Article on reports, CollectionPage on lists). Only
 * what the page itself shows is published: no house number, exact point, private place data
 * or names of members. Public addresses are not changed; the canonical address is the
 * report's own permalink (Legacy_Routes).
 *
 * The site's theme "feuerwehr-theme" prints its own generic tags (ff_output_automatic_seo);
 * on these pages that output is replaced, everywhere else it stays. With a dedicated SEO
 * plugin (Yoast, Rank Math, AIOSEO, SEOPress, The SEO Framework) this class stays silent.
 * Filter "feuer_einsatz_seo_enabled" switches it off.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Reports;

use FeuerEinsatz\Media\Photo_Service;
use FeuerEinsatz\Places\Public_Place_Service;
use FeuerEinsatz\Settings\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Prints the metadata and keeps the sitemap to public report and keyword addresses.
 */
final class Seo {
	private const OVERVIEW_SHORTCODES = array( 'feu_einsatz_liste', 'feu_einsatz_seite' );
	private const LANGUAGE            = 'de-DE';
	private const OG_LOCALE           = 'de_DE';

	/** @var array<string, mixed>|null Data of the current page. */
	private static ?array $page = null;

	/**
	 * Registers hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		// After Legacy_Routes::redirect (priority 1), so redirected requests never get here.
		add_action( 'template_redirect', array( self::class, 'setup' ), 20 );
		add_filter( 'wp_sitemaps_taxonomies', array( self::class, 'sitemap_taxonomies' ) );
		add_filter( 'wp_sitemaps_taxonomies_query_args', array( self::class, 'sitemap_term_args' ), 10, 2 );
		add_filter( 'wp_sitemaps_posts_query_args', array( self::class, 'sitemap_post_args' ), 10, 2 );
		add_filter( 'wp_robots', array( self::class, 'attachment_robots' ) );
	}

	/**
	 * Whether this class prints metadata on this site.
	 *
	 * @return bool
	 */
	public static function enabled(): bool {
		$plugin = defined( 'WPSEO_VERSION' ) || defined( 'RANK_MATH_VERSION' ) || defined( 'AIOSEO_VERSION' ) || defined( 'SEOPRESS_VERSION' ) || defined( 'THE_SEO_FRAMEWORK_VERSION' );
		/**
		 * Whether Feuer Einsatzberichte prints its own SEO metadata on report pages.
		 *
		 * @param bool $enabled False when a dedicated SEO plugin is active.
		 */
		return (bool) apply_filters( 'feuer_einsatz_seo_enabled', ! $plugin );
	}

	/**
	 * Decides which page this is and hooks the output for it.
	 *
	 * @return void
	 */
	public static function setup(): void {
		self::$page = null;
		if ( is_admin() || is_feed() || is_embed() || is_404() || ! self::enabled() ) {
			return;
		}
		$page = null;
		if ( is_singular( Report_Type::NAME ) ) {
			$page = self::report_page();
		} elseif ( is_tax( Category_Taxonomy::NAME ) ) {
			$page = self::keyword_page();
		} elseif ( is_singular() && self::is_overview( get_queried_object() ) ) {
			$page = self::overview_page();
		}
		if ( null === $page ) {
			return;
		}
		self::$page = $page;
		// The theme's generic tags would be a second, conflicting set (two descriptions, two og:title …).
		if ( function_exists( 'ff_output_automatic_seo' ) ) {
			remove_action( 'wp_head', 'ff_output_automatic_seo', 2 );
		}
		add_filter( 'document_title_parts', array( self::class, 'title_parts' ), 20 );
		add_filter( 'get_canonical_url', array( self::class, 'canonical_filter' ), 10, 2 );
		add_filter( 'wp_robots', array( self::class, 'robots' ), 20 );
		add_action( 'wp_head', array( self::class, 'head' ), 2 );
	}

	/**
	 * Data of the current page (tests and the integration check).
	 *
	 * @return array<string, mixed>|null
	 */
	public static function current(): ?array {
		return self::$page;
	}

	/**
	 * @param array<string, string> $parts Title parts.
	 * @return array<string, string>
	 */
	public static function title_parts( $parts ): array {
		$parts = is_array( $parts ) ? $parts : array();
		if ( null === self::$page ) {
			return $parts;
		}
		$parts['title'] = self::$page['title'];
		unset( $parts['page'], $parts['tagline'] );
		$site = isset( $parts['site'] ) ? (string) $parts['site'] : '';
		if ( '' !== $site && ! Seo_Text::site_fits( self::$page['title'], Seo_Text::clean( $site ) ) ) {
			unset( $parts['site'] );
		}
		return $parts;
	}

	/**
	 * Canonical of the overview page carries the year and page that select its content.
	 *
	 * @param string   $url  Canonical URL.
	 * @param \WP_Post $post Post.
	 * @return string
	 */
	public static function canonical_filter( $url, $post ) {
		if ( null !== self::$page && $post instanceof \WP_Post && (int) $post->ID === (int) get_queried_object_id() ) {
			// noindex and a canonical pointing elsewhere contradict each other: a noindex page gets none.
			return self::$page['index'] ? self::$page['canonical'] : '';
		}
		return $url;
	}

	/**
	 * @param array<string, mixed> $robots Robots directives.
	 * @return array<string, mixed>
	 */
	public static function robots( $robots ): array {
		$robots = is_array( $robots ) ? $robots : array();
		if ( null !== self::$page && ! self::$page['index'] ) {
			unset( $robots['index'], $robots['max-image-preview'] );
			$robots['noindex'] = true;
			$robots['follow']  = true;
		}
		return $robots;
	}

	/**
	 * Old attachment pages of report photos show the bare photo without the report: never index them.
	 *
	 * @param array<string, mixed> $robots Robots directives.
	 * @return array<string, mixed>
	 */
	public static function attachment_robots( $robots ): array {
		$robots = is_array( $robots ) ? $robots : array();
		if ( is_attachment() ) {
			$attachment = get_queried_object();
			$parent     = $attachment instanceof \WP_Post && $attachment->post_parent ? get_post( (int) $attachment->post_parent ) : null;
			if ( $parent instanceof \WP_Post && Report_Type::NAME === $parent->post_type ) {
				unset( $robots['index'], $robots['max-image-preview'] );
				$robots['noindex'] = true;
				$robots['follow']  = true;
			}
		}
		return $robots;
	}

	/**
	 * Prints description, canonical (lists without core canonical), Open Graph, Twitter and JSON-LD.
	 *
	 * @return void
	 */
	public static function head(): void {
		$page = self::$page;
		if ( null === $page ) {
			return;
		}
		$out   = array();
		$out[] = '<meta name="description" content="' . esc_attr( $page['description'] ) . '">';
		if ( ! is_singular() && $page['index'] ) {
			// WordPress prints rel=canonical only for single posts and pages.
			$out[] = '<link rel="canonical" href="' . esc_url( $page['canonical'] ) . '">';
		}
		$og = array(
			'og:locale'      => self::OG_LOCALE,
			'og:type'        => 'report' === $page['kind'] ? 'article' : 'website',
			'og:site_name'   => self::site_name(),
			'og:title'       => $page['social_title'],
			'og:description' => $page['description'],
			'og:url'         => $page['canonical'],
		);
		if ( 'report' === $page['kind'] ) {
			$og['article:published_time'] = $page['published'];
			$og['article:modified_time']  = $page['modified'];
			if ( '' !== $page['keyword'] ) {
				$og['article:section'] = $page['keyword'];
			}
		}
		$image = $page['image'];
		if ( $image ) {
			$og['og:image'] = $image['url'];
			if ( $image['width'] && $image['height'] ) {
				$og['og:image:width']  = (string) $image['width'];
				$og['og:image:height'] = (string) $image['height'];
			}
			$og['og:image:alt'] = $image['alt'];
		}
		foreach ( $og as $property => $content ) {
			if ( '' === (string) $content ) {
				continue;
			}
			$value = 'og:url' === $property || 'og:image' === $property ? esc_url( $content ) : esc_attr( $content );
			$out[] = '<meta property="' . esc_attr( $property ) . '" content="' . $value . '">';
		}
		$out[] = '<meta name="twitter:card" content="' . ( $image ? 'summary_large_image' : 'summary' ) . '">';
		$out[] = '<meta name="twitter:title" content="' . esc_attr( $page['social_title'] ) . '">';
		$out[] = '<meta name="twitter:description" content="' . esc_attr( $page['description'] ) . '">';
		if ( $image ) {
			$out[] = '<meta name="twitter:image" content="' . esc_url( $image['url'] ) . '">';
			if ( '' !== $image['alt'] ) {
				$out[] = '<meta name="twitter:image:alt" content="' . esc_attr( $image['alt'] ) . '">';
			}
		}
		$json = wp_json_encode( array( '@context' => 'https://schema.org', '@graph' => self::graph( $page ) ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP );
		if ( is_string( $json ) ) {
			$out[] = '<script type="application/ld+json">' . $json . '</script>';
		}
		echo "\n<!-- Feuer Einsatzberichte SEO -->\n" . implode( "\n", $out ) . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
	}

	/**
	 * Adds the public keyword pages /einsaetze/{stichwort}/ to the WordPress sitemap.
	 *
	 * @param array<string, \WP_Taxonomy> $taxonomies Taxonomies in the sitemap.
	 * @return array<string, \WP_Taxonomy>
	 */
	public static function sitemap_taxonomies( $taxonomies ) {
		$taxonomies = is_array( $taxonomies ) ? $taxonomies : array();
		$taxonomy   = get_taxonomy( Category_Taxonomy::NAME );
		if ( self::enabled() && $taxonomy instanceof \WP_Taxonomy && get_option( 'permalink_structure' ) ) {
			$taxonomies[ Category_Taxonomy::NAME ] = $taxonomy;
		}
		return $taxonomies;
	}

	/**
	 * Leaves out keywords whose address belongs to a report with the same slug.
	 *
	 * @param array<string, mixed> $args     Term query arguments.
	 * @param string               $taxonomy Taxonomy.
	 * @return array<string, mixed>
	 */
	public static function sitemap_term_args( $args, $taxonomy ) {
		if ( Category_Taxonomy::NAME !== $taxonomy || ! is_array( $args ) ) {
			return $args;
		}
		global $wpdb;
		$taken = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT t.term_id FROM {$wpdb->terms} t INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id AND tt.taxonomy = %s INNER JOIN {$wpdb->posts} p ON p.post_name = t.slug AND p.post_type = %s AND p.post_status = 'publish'",
				Category_Taxonomy::NAME,
				Report_Type::NAME
			)
		);
		if ( $taken ) {
			$args['exclude'] = array_merge( (array) ( $args['exclude'] ?? array() ), array_map( 'intval', $taken ) );
		}
		$args['hide_empty'] = true;
		return $args;
	}

	/**
	 * Reports in the sitemap: published, without password, newest change first.
	 *
	 * @param array<string, mixed> $args      Post query arguments.
	 * @param string               $post_type Post type.
	 * @return array<string, mixed>
	 */
	public static function sitemap_post_args( $args, $post_type ) {
		if ( Report_Type::NAME !== $post_type || ! is_array( $args ) ) {
			return $args;
		}
		$args['post_status']  = array( 'publish' );
		$args['has_password'] = false;
		return $args;
	}

	/**
	 * Whether a post shows the old overview shortcode.
	 *
	 * @param mixed $post Queried object.
	 * @return bool
	 */
	private static function is_overview( $post ): bool {
		if ( ! $post instanceof \WP_Post || Report_Type::NAME === $post->post_type ) {
			return false;
		}
		foreach ( self::OVERVIEW_SHORTCODES as $tag ) {
			if ( has_shortcode( $post->post_content, $tag ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private static function report_page(): ?array {
		$post = get_queried_object();
		if ( ! $post instanceof \WP_Post || 'publish' !== $post->post_status || is_preview() ) {
			return null;
		}
		$id        = (int) $post->ID;
		$title     = Seo_Text::clean( get_the_title( $post ) );
		$rows      = Public_Overview::rows();
		$row       = $rows[ $id ] ?? null;
		$date      = is_array( $row ) ? self::german_date( (string) $row['date'] ) : get_the_date( 'd.m.Y', $post );
		$time      = is_array( $row ) ? (string) $row['time'] : '';
		$keyword   = '';
		if ( Settings::get( Settings::PUBLIC, 'show_categories' ) && is_array( $row ) && is_array( $row['category'] ) ) {
			$keyword = Seo_Text::clean( (string) $row['category']['name'] );
		}
		$place     = ( new Public_Place_Service() )->for_report( $id );
		$place     = 'available' === $place['status'] && in_array( $place['mode'], array( 'street', 'segment' ), true ) ? $place['label'] : '';
		$protected = post_password_required( $post );
		$text      = $protected ? '' : ( '' !== trim( $post->post_excerpt ) ? $post->post_excerpt : strip_shortcodes( $post->post_content ) );
		$canonical = (string) wp_get_canonical_url( $post );
		$image     = $protected ? null : self::report_image( $id );
		return array(
			'kind'         => 'report',
			'id'           => $id,
			'title'        => $title . self::title_suffix( $id, $date, $time, is_array( $row ) ? (string) $row['number'] : '', $rows ),
			'social_title' => $title,
			'headline'     => Seo_Text::shorten( $title, Seo_Text::HEADLINE_MAX ),
			'description'  => $protected ? 'Dieser Einsatzbericht ist passwortgeschützt.' : Seo_Text::report_description( $date, $time, $keyword, $place, $text, $title ),
			'canonical'    => '' !== $canonical ? $canonical : (string) get_permalink( $post ),
			'index'        => ! $protected,
			'keyword'      => $keyword,
			'published'    => (string) get_post_time( DATE_W3C, true, $post ),
			'modified'     => (string) get_post_modified_time( DATE_W3C, true, $post ),
			'image'        => $image,
		);
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private static function keyword_page(): ?array {
		$term = get_queried_object();
		if ( ! $term instanceof \WP_Term ) {
			return null;
		}
		$paged = max( 1, (int) get_query_var( 'paged' ) );
		$link  = get_term_link( $term );
		if ( is_wp_error( $link ) ) {
			return null;
		}
		$canonical = $paged > 1 ? trailingslashit( $link ) . user_trailingslashit( 'page/' . $paged, 'paged' ) : $link;
		$name      = Seo_Text::clean( $term->name );
		$long      = Seo_Text::clean( $term->description );
		$label     = '' !== $long && mb_strtolower( $long ) !== mb_strtolower( $name ) && mb_strlen( $long ) <= 40 ? $name . ' (' . $long . ')' : $name;
		$count     = (int) $GLOBALS['wp_query']->found_posts;
		$latest    = '';
		$ids       = wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' );
		$rows      = Public_Overview::rows();
		if ( 1 === $paged && $ids && isset( $rows[ (int) $ids[0] ] ) ) {
			$latest = self::german_date( (string) $rows[ (int) $ids[0] ]['date'] );
		}
		$pages = max( 1, (int) $GLOBALS['wp_query']->max_num_pages );
		$title = 'Einsatzstichwort ' . $label . ( $paged > 1 ? ' – Seite ' . $paged : '' );
		$desc  = sprintf( '%d veröffentlichte Einsatzberichte mit dem Stichwort %s', $count, $label ) . ( '' !== $latest ? ', zuletzt am ' . $latest : '' ) . '.';
		if ( $paged > 1 ) {
			$desc .= sprintf( ' Seite %d von %d.', $paged, $pages );
		}
		return array(
			'kind'         => 'keyword',
			'title'        => $title,
			'social_title' => $title,
			'name'         => $name,
			'description'  => Seo_Text::shorten( $desc, Seo_Text::DESCRIPTION_MAX ),
			'canonical'    => $canonical,
			'index'        => $count > 0,
			'image'        => null,
		);
	}

	/**
	 * Overview page with ?jahr= and ?feu_page=: each valid selection is its own indexable address,
	 * anything else points to the address it shows.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function overview_page(): ?array {
		$post = get_queried_object();
		if ( ! $post instanceof \WP_Post || 'publish' !== $post->post_status || is_preview() ) {
			return null;
		}
		$base  = (string) get_permalink( $post );
		$year  = Public_Overview::requested_year();
		$rows  = Public_Overview::rows();
		$total = 0;
		foreach ( $rows as $row ) {
			if ( ! $year || (int) $row['year'] === $year ) {
				++$total;
			}
		}
		$pages = Public_Overview::page_count( $total );
		$asked = isset( $_GET['feu_page'] ) ? absint( wp_unslash( $_GET['feu_page'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		// A year without reports shows only "keine Einsatzberichte": not a search result of its own.
		// An unknown year or a page past the end shows the same as a valid address: canonical to that one.
		$index = ! ( $year && 0 === $total );
		$page  = min( max( 1, $asked ), $pages );
		$args  = array();
		if ( $year ) {
			$args['jahr'] = $year;
		}
		if ( $page > 1 ) {
			$args['feu_page'] = $page;
		}
		$canonical = $args ? add_query_arg( $args, $base ) : $base;
		$name      = Seo_Text::clean( get_the_title( $post ) );
		$title     = $name . ( $year ? ' ' . $year : '' ) . ( $page > 1 ? ' – Seite ' . $page : '' );
		$intro     = '' !== trim( $post->post_excerpt ) && ! $args ? Seo_Text::clean( $post->post_excerpt ) : '';
		if ( '' === $intro ) {
			if ( $year ) {
				$intro = $total > 0
					? sprintf( '%d veröffentlichte Einsatzberichte aus dem Jahr %d, neueste zuerst.', $total, $year )
					: sprintf( 'Für das Jahr %d sind keine Einsatzberichte veröffentlicht.', $year );
			} else {
				$intro = sprintf( 'Alle %d veröffentlichten Einsatzberichte, neueste zuerst, mit Statistik nach Jahr und Stichwort.', count( $rows ) );
			}
			if ( $pages > 1 && $page > 1 ) {
				$intro .= sprintf( ' Seite %d von %d.', $page, $pages );
			}
		}
		return array(
			'kind'         => 'overview',
			'title'        => $title,
			'social_title' => $title,
			'name'         => $name,
			'description'  => Seo_Text::shorten( $intro, Seo_Text::DESCRIPTION_MAX ),
			'canonical'    => $canonical,
			'index'        => $index,
			'image'        => null,
		);
	}

	/**
	 * First public photo of a report, only when the page shows its photos.
	 *
	 * @param int $id Report ID.
	 * @return array{url: string, alt: string, width: int, height: int}|null
	 */
	private static function report_image( int $id ): ?array {
		if ( ! Settings::report_shows( $id, 'photos' ) ) {
			return null;
		}
		$photos = ( new Photo_Service() )->public_photos( $id );
		if ( is_wp_error( $photos ) || ! $photos ) {
			return null;
		}
		$photo   = $photos[0];
		$width   = 0;
		$height  = 0;
		$uploads = wp_upload_dir( null, false );
		if ( empty( $uploads['error'] ) && str_starts_with( $photo['url'], (string) $uploads['baseurl'] ) ) {
			$file = (string) $uploads['basedir'] . substr( $photo['url'], strlen( (string) $uploads['baseurl'] ) );
			$size = is_file( $file ) ? getimagesize( $file ) : false;
			if ( is_array( $size ) ) {
				$width  = (int) $size[0];
				$height = (int) $size[1];
			}
		}
		$alt = Seo_Text::clean( '' !== trim( $photo['alt'] ) ? $photo['alt'] : $photo['caption'] );
		return array(
			'url'    => $photo['url'],
			'alt'    => '' !== $alt ? $alt : 'Foto zum Einsatz',
			'width'  => $width,
			'height' => $height,
		);
	}

	/**
	 * schema.org graph: Organization, WebSite, WebPage (or CollectionPage), Article, BreadcrumbList.
	 *
	 * @param array<string, mixed> $page Page data.
	 * @return array<int, array<string, mixed>>
	 */
	private static function graph( array $page ): array {
		$home         = home_url( '/' );
		$organization = self::organization();
		$website      = array(
			'@type'     => 'WebSite',
			'@id'       => $home . '#website',
			'url'       => $home,
			'name'      => self::site_name(),
			'publisher' => array( '@id' => $organization['@id'] ),
			'inLanguage' => self::LANGUAGE,
		);
		$canonical = $page['canonical'];
		$webpage   = array(
			'@type'       => 'report' === $page['kind'] ? 'WebPage' : 'CollectionPage',
			'@id'         => $canonical . '#webpage',
			'url'         => $canonical,
			'name'        => $page['social_title'],
			'description' => $page['description'],
			'isPartOf'    => array( '@id' => $website['@id'] ),
			'breadcrumb'  => array( '@id' => $canonical . '#breadcrumb' ),
			'inLanguage'  => self::LANGUAGE,
		);
		if ( $page['image'] ) {
			$webpage['primaryImageOfPage'] = array( '@type' => 'ImageObject', 'url' => $page['image']['url'] );
		}
		$graph = array( $organization, $website, $webpage );
		if ( 'report' === $page['kind'] ) {
			$author  = array( '@type' => 'Organization', 'name' => $organization['name'], 'url' => $organization['url'] );
			$article = array(
				'@type'            => 'Article',
				'@id'              => $canonical . '#article',
				'mainEntityOfPage' => array( '@id' => $webpage['@id'] ),
				'headline'         => $page['headline'],
				'description'      => $page['description'],
				'url'              => $canonical,
				'datePublished'    => $page['published'],
				'dateModified'     => $page['modified'],
				'author'           => $author,
				'publisher'        => $author + ( isset( $organization['logo'] ) ? array( 'logo' => $organization['logo'] ) : array() ),
				'inLanguage'       => self::LANGUAGE,
			);
			if ( '' !== $page['keyword'] ) {
				$article['articleSection'] = $page['keyword'];
			}
			if ( $page['image'] ) {
				$image = array( '@type' => 'ImageObject', 'url' => $page['image']['url'] );
				if ( $page['image']['width'] && $page['image']['height'] ) {
					$image['width']  = $page['image']['width'];
					$image['height'] = $page['image']['height'];
				}
				$article['image'] = array( $image );
			}
			$graph[] = $article;
		}
		$graph[] = self::breadcrumbs( $page );
		return $graph;
	}

	/**
	 * Start › Einsätze › page. The overview link appears only when that page exists.
	 *
	 * @param array<string, mixed> $page Page data.
	 * @return array<string, mixed>
	 */
	private static function breadcrumbs( array $page ): array {
		$items    = array( array( 'Startseite', home_url( '/' ) ) );
		$overview = get_page_by_path( Legacy_Routes::BASE );
		if ( 'overview' === $page['kind'] ) {
			$items[] = array( $page['name'], $page['canonical'] );
		} else {
			if ( $overview instanceof \WP_Post && 'publish' === $overview->post_status ) {
				$items[] = array( Seo_Text::clean( get_the_title( $overview ) ), (string) get_permalink( $overview ) );
			}
			$items[] = array( 'report' === $page['kind'] ? $page['social_title'] : 'Stichwort ' . $page['name'], $page['canonical'] );
		}
		$list = array();
		foreach ( $items as $index => $item ) {
			$list[] = array( '@type' => 'ListItem', 'position' => $index + 1, 'name' => $item[0], 'item' => $item[1] );
		}
		return array( '@type' => 'BreadcrumbList', '@id' => $page['canonical'] . '#breadcrumb', 'itemListElement' => $list );
	}

	/**
	 * The site's organization, with the theme's contact details when the theme provides them.
	 *
	 * @return array<string, mixed>
	 */
	private static function organization(): array {
		$home = home_url( '/' );
		$org  = array( '@type' => 'Organization', '@id' => $home . '#organization', 'name' => self::site_name(), 'url' => $home );
		$logo = '';
		$logo_id = (int) get_theme_mod( 'custom_logo' );
		if ( $logo_id ) {
			$logo = (string) wp_get_attachment_image_url( $logo_id, 'full' );
		}
		if ( function_exists( 'ff_theme_options' ) ) {
			if ( '' === $logo && defined( 'FF_THEME_URI' ) ) {
				$logo = FF_THEME_URI . '/assets/images/brandlogo.png';
			}
			$settings = ff_theme_options();
			if ( is_array( $settings ) ) {
				if ( ! empty( $settings['contact_phone'] ) ) {
					$org['telephone'] = (string) $settings['contact_phone'];
				}
				if ( ! empty( $settings['contact_email'] ) ) {
					$org['email'] = (string) $settings['contact_email'];
				}
				if ( ! empty( $settings['contact_instagram'] ) ) {
					$org['sameAs'] = array( (string) $settings['contact_instagram'] );
				}
			}
		}
		if ( '' === $logo ) {
			$logo = (string) get_site_icon_url( 512 );
		}
		if ( '' !== $logo ) {
			$org['logo'] = array( '@type' => 'ImageObject', 'url' => $logo );
		}
		return $org;
	}

	/**
	 * "(date)" after the report title; with the time, and if needed the number, when another
	 * report has the same title on the same day (one title per address, no duplicates).
	 *
	 * @param array<int, array<string, mixed>> $rows Published reports.
	 */
	private static function title_suffix( int $id, string $date, string $time, string $number, array $rows ): string {
		if ( '' === $date ) {
			return '';
		}
		$title = (string) ( $rows[ $id ]['title'] ?? '' );
		$day   = (string) ( $rows[ $id ]['date'] ?? '' );
		$same_day = $same_time = false;
		foreach ( $rows as $other_id => $other ) {
			if ( $other_id === $id || $other['title'] !== $title || $other['date'] !== $day ) {
				continue;
			}
			$same_day = true;
			if ( $other['time'] === $time ) {
				$same_time = true;
			}
		}
		if ( $same_day && '' !== $time ) {
			$date .= ', ' . $time . ' Uhr';
		}
		if ( ( $same_time || ( $same_day && '' === $time ) ) && '' !== $number ) {
			$date = 'Nr. ' . $number . ', ' . $date;
		}
		return ' (' . $date . ')';
	}

	private static function site_name(): string {
		return Seo_Text::clean( (string) get_bloginfo( 'name' ) );
	}

	private static function german_date( string $date ): string {
		$parsed = \DateTimeImmutable::createFromFormat( '!Y-m-d', substr( $date, 0, 10 ) );
		return $parsed ? $parsed->format( 'd.m.Y' ) : '';
	}
}
