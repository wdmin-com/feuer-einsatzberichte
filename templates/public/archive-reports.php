<?php
/**
 * Public report archive.
 *
 * @package FeuerEinsatz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

get_header();
echo '<main id="primary" class="feuer-einsatz-public"><div class="feuer-einsatz-public-inner"><h1>' . esc_html__( 'Einsatzberichte', 'feuer-einsatz' ) . '</h1>';
if ( have_posts() ) {
	echo '<ul class="feuer-einsatz-public-list">';
	while ( have_posts() ) {
		the_post();
		echo '<li><a href="' . esc_url( get_permalink() ) . '">' . esc_html( get_the_title() ) . '</a> <time datetime="' . esc_attr( get_the_date( DATE_W3C ) ) . '">' . esc_html( get_the_date() ) . '</time></li>';
	}
	echo '</ul>';
	the_posts_pagination();
} else {
	echo '<p>' . esc_html__( 'Derzeit sind keine Einsatzberichte veröffentlicht.', 'feuer-einsatz' ) . '</p>';
}
echo '</div></main>';
get_footer();
