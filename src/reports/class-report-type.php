<?php
/**
 * Report post type identity.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Reports;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers storage for report content without exposing unreviewed routes.
 */
final class Report_Type {
	public const NAME = 'feuer_einsatz';

	/**
	 * Registers the post type.
	 *
	 * @return void
	 */
	public static function register(): void {
		register_post_type(
			self::NAME,
			array(
				'labels'             => array(
					'name'          => __( 'Einsatzberichte', 'feuer-einsatz' ),
					'singular_name' => __( 'Einsatzbericht', 'feuer-einsatz' ),
				),
				'public'             => true,
				'publicly_queryable' => true,
				'show_ui'            => false,
				'show_in_rest'       => false,
				// /einsaetze/ itself stays the site's own page (overview shortcode), as with the old plugin.
				'has_archive'        => false,
				'rewrite'            => array( 'slug' => Legacy_Routes::BASE, 'with_front' => false, 'feeds' => false ),
				'query_var'          => true,
				'supports'           => array( 'title', 'editor', 'excerpt', 'thumbnail', 'revisions' ),
			)
		);
	}
}
