<?php
/**
 * Public keyword page /einsaetze/{stichwort}/ (paged /page/N/), as on the old site.
 *
 * @package FeuerEinsatz
 */

use FeuerEinsatz\Reports\Public_Overview;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

get_header();
$feuer_term = get_queried_object();
$feuer_ids  = array_map( 'intval', wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' ) );
echo '<main id="primary" class="feuer-einsatz-public"><div class="container py-4 feuer-public-calls feuer-public-calls-keyword">';
/* translators: %s: keyword name, e.g. FEU */
echo '<header class="feu-einsatz-overview-header mb-4"><div class="feu-einsatz-overview-header-row"><div><h1 class="mb-2">' . esc_html( sprintf( __( 'Einsatzstichwort: %s', 'feuer-einsatz' ), $feuer_term instanceof WP_Term ? $feuer_term->name : '' ) ) . '</h1>';
echo '</div></div></header><div class="feuer-calls-lower-layout"><div class="feuer-calls-grid">';
if ( $feuer_ids ) {
	echo Public_Overview::rows_for( $feuer_ids ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped per field.
} else {
	echo '<p class="feuer-calls-empty">' . esc_html__( 'Zu diesem Stichwort sind keine Einsatzberichte veröffentlicht.', 'feuer-einsatz' ) . '</p>';
}
echo '</div></div>';
$feuer_links = paginate_links( array( 'type' => 'array', 'mid_size' => 2, 'prev_text' => __( '‹ Zurück', 'feuer-einsatz' ), 'next_text' => __( 'Weiter >', 'feuer-einsatz' ) ) );
if ( is_array( $feuer_links ) && $feuer_links ) {
	echo '<nav aria-label="' . esc_attr__( 'Seitennavigation', 'feuer-einsatz' ) . '" class="mt-4 feuer-calls-pagination"><ul class="page-numbers"><li>' . implode( '</li><li>', $feuer_links ) . '</li></ul></nav>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core markup.
}
echo '</div></main>';
get_footer();
