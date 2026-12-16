<?php
// Seed test data via plugin services where possible.
global $wpdb;
$t = \FeuerEinsatz\Infrastructure\Schema::table_names();
$cat = wp_insert_term( 'Brand', 'feuer_einsatz_category' );
$cat2 = wp_insert_term( 'Technische Hilfe', 'feuer_einsatz_category' );
for ( $i = 1; $i <= 5; $i++ ) {
	$id = wp_insert_post( array( 'post_type' => 'feuer_einsatz', 'post_title' => "Einsatz $i", 'post_content' => "Text $i", 'post_status' => 'publish' ) );
	update_post_meta( $id, '_feuer_einsatz_event_date', '2026-0' . $i . '-1' . $i . ' 10:00:00' );
	wp_set_object_terms( $id, array( (int) $cat['term_id'] ), 'feuer_einsatz_category' );
	( new \FeuerEinsatz\Reports\Report_Identity() )->ensure( $id );
}
$now = current_time( 'mysql', true );
$wpdb->insert( $t['people'], array( 'uuid' => wp_generate_uuid4(), 'source_plugin' => 'local', 'first_name' => 'Anna', 'last_name' => 'Muster', 'created_at' => $now, 'updated_at' => $now ) );
$wpdb->insert( $t['organizations'], array( 'uuid' => wp_generate_uuid4(), 'name' => 'RTW', 'created_at' => $now, 'updated_at' => $now ) );
echo "seeded\n";
