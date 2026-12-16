<?php
/**
 * Public single report: no private address, coordinate or internal metadata.
 *
 * @package FeuerEinsatz
 */

use FeuerEinsatz\Places\Public_Place_Service;
use FeuerEinsatz\Reports\Category_Taxonomy;
use FeuerEinsatz\Media\Photo_Service;
use FeuerEinsatz\Maps\Public_Map_Projector;
use FeuerEinsatz\Maps\Public_Map_View;
use FeuerEinsatz\Settings\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

get_header();
echo '<main id="primary" class="feuer-einsatz-public"><div class="feuer-einsatz-public-inner">';
while ( have_posts() ) {
	the_post();
	$report_id = get_the_ID();
	echo '<article><header><h1>' . esc_html( get_the_title() ) . '</h1><p><time datetime="' . esc_attr( get_the_date( DATE_W3C ) ) . '">' . esc_html( get_the_date() ) . '</time></p></header>';
	$place = ( new Public_Place_Service() )->for_report( $report_id );
	if ( 'available' === $place['status'] ) {
		echo '<p class="feuer-einsatz-public-place">' . esc_html( $place['label'] ) . '</p>';
	} elseif ( 'unavailable' === $place['status'] && 'hidden' !== $place['mode'] ) {
		echo '<p class="feuer-einsatz-public-place">' . esc_html__( 'Der Einsatzort ist derzeit nicht öffentlich verfügbar.', 'feuer-einsatz' ) . '</p>';
	}
	if ( Settings::report_shows( $report_id, 'map' ) ) {
		$map = ( new Public_Map_Projector() )->for_report( $report_id );
		echo Public_Map_View::render( $map );
	}
	$terms = Settings::get( Settings::PUBLIC, 'show_categories' ) ? get_the_terms( $report_id, Category_Taxonomy::NAME ) : array();
	if ( is_array( $terms ) && $terms ) {
		echo '<p class="feuer-einsatz-public-categories">' . esc_html( implode( ', ', wp_list_pluck( $terms, 'name' ) ) ) . '</p>';
	}
	echo '<div class="feuer-einsatz-public-content">';
	the_content();
	echo '</div>';
	$photo_urls = Settings::report_shows( $report_id, 'photos' ) ? ( new Photo_Service() )->public_photos( $report_id ) : array();
	if ( is_wp_error( $photo_urls ) ) {
		echo '<div class="feuer-einsatz-public-error" role="alert"><strong>' . esc_html__( 'Die Fotos konnten nicht angezeigt werden:', 'feuer-einsatz' ) . '</strong><ul><li>' . implode( '</li><li>', array_map( 'esc_html', $photo_urls->get_error_messages() ) ) . '</li></ul></div>';
	} elseif ( $photo_urls ) {
		echo '<div class="feuer-einsatz-photo-grid">';
		foreach ( $photo_urls as $photo ) {
			$alt = trim( $photo['alt'] );
			if ( '' === $alt ) {
				$alt = '' !== trim( $photo['caption'] ) ? $photo['caption'] : __( 'Foto zum Einsatz', 'feuer-einsatz' );
			}
			echo '<figure><img src="' . esc_url( $photo['url'] ) . '" alt="' . esc_attr( $alt ) . '" loading="lazy">';
			if ( '' !== $photo['caption'] ) echo '<figcaption>' . esc_html( $photo['caption'] ) . '</figcaption>';
			echo '</figure>';
		}
		echo '</div>';
	}
	echo '</article>';
}
echo '</div></main>';
get_footer();
