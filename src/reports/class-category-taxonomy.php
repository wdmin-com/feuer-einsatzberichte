<?php
/**
 * Report taxonomy identity.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Reports;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers private report categories.
 */
final class Category_Taxonomy {
	public const NAME = 'feuer_einsatz_category';

	/**
	 * Registers the taxonomy.
	 *
	 * @return void
	 */
	public static function register(): void {
		register_taxonomy(
			self::NAME,
			Report_Type::NAME,
			array(
				'labels'             => array(
					'name'          => __( 'Einsatzkategorien', 'feuer-einsatz' ),
					'singular_name' => __( 'Einsatzkategorie', 'feuer-einsatz' ),
				),
				'hierarchical'       => true,
				'public'             => false,
				// Old keyword pages /einsaetze/{slug}/ stay reachable; Legacy_Routes builds their addresses.
				'publicly_queryable' => true,
				'query_var'          => self::NAME,
				'show_ui'            => true,
				'show_in_menu'       => false,
				'show_admin_column'  => false,
				'show_in_quick_edit' => false,
				'show_in_rest'       => false,
				'rewrite'            => false,
			)
		);
	}
}
