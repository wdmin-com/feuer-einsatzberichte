<?php
global $wpdb;
$snap = $args[0];
$ids = get_posts( array( 'post_type' => 'feuer_einsatz', 'numberposts' => -1, 'orderby' => 'ID', 'order' => 'ASC', 'fields' => 'ids', 'post_status' => 'any' ) );
wp_update_post( array( 'ID' => $ids[0], 'post_title' => 'GEÄNDERT' ) );
wp_delete_post( $ids[1], true );
$new = wp_insert_post( array( 'post_type' => 'feuer_einsatz', 'post_title' => 'Neu nach Sicherung', 'post_status' => 'publish' ) );
update_option( 'feuer_einsatz_map_provider', 'google' );
$e = new \FeuerEinsatz\Backup\Restore_Engine();
$plan = $e->plan( $snap );
if ( is_wp_error( $plan ) ) { print_r( $plan->get_error_messages() ); return; }
foreach ( $plan['summary'] as $n => $s ) if ( $s['insert'] + $s['update'] + $s['delete'] ) echo "$n ins={$s['insert']} upd={$s['update']} del={$s['delete']}\n";
print_r( $plan['warnings'] ); print_r( $plan['conflicts'] );
$r = $e->apply( $plan['id'] );
if ( is_wp_error( $r ) ) { print_r( $r->get_error_messages() ); return; }
echo "restored verified=" . var_export( $r['verified'], true ) . "\n";
echo "title0=" . get_post( $ids[0] )->post_title . " exists1=" . ( get_post( $ids[1] ) ? 'yes' : 'no' ) . " new=" . ( get_post( $new ) ? 'yes' : 'no' ) . " provider=" . get_option( 'feuer_einsatz_map_provider', 'unset' ) . "\n";
// someone edits after restore
wp_update_post( array( 'ID' => $ids[2], 'post_title' => 'Nach Restore bearbeitet' ) );
$rb = $e->rollback( $r['id'] );
if ( is_wp_error( $rb ) ) { print_r( $rb->get_error_messages() ); return; }
wp_cache_flush();
echo "rollback kept_rows={$rb['kept_rows']}\n";
echo "title0=" . get_post( $ids[0] )->post_title . " exists1=" . ( get_post( $ids[1] ) ? 'yes' : 'no' ) . " new=" . ( get_post( $new ) ? 'yes' : 'no' ) . " provider=" . get_option( 'feuer_einsatz_map_provider', 'unset' ) . " t2=" . get_post( $ids[2] )->post_title . "\n";
