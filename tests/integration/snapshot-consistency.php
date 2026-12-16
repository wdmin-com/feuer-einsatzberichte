<?php
// While the backup is running, a second DB connection changes a report title and its meta and commits.
$ids = get_posts( array( 'post_type' => 'feuer_einsatz', 'numberposts' => 1, 'fields' => 'ids', 'orderby' => 'ID', 'order' => 'ASC' ) );
$id = $ids[0];
update_post_meta( $id, '_feuer_einsatz_event_date', '2026-01-01 00:00:00' );
$before_title = get_post( $id )->post_title;
add_action( 'feuer_einsatz_backup_table_dumped', function ( $name ) use ( $id ) {
	if ( 'posts' !== $name ) return;
	$other = new mysqli( DB_HOST, DB_USER, DB_PASSWORD, DB_NAME );
	$other->query( "UPDATE wp_posts SET post_title = 'WÄHREND SICHERUNG' WHERE ID = $id" );
	$other->query( "UPDATE wp_postmeta SET meta_value = '2099-12-31 23:59:00' WHERE post_id = $id AND meta_key = '_feuer_einsatz_event_date'" );
	$other->query( "INSERT INTO wp_posts (post_type, post_title, post_status, post_content, post_excerpt, to_ping, pinged, post_content_filtered, post_date, post_date_gmt, post_modified, post_modified_gmt) VALUES ('feuer_einsatz','NEU WÄHREND SICHERUNG','publish','','','','','',NOW(),NOW(),NOW(),NOW())" );
	echo "concurrent commit: " . ( $other->error ?: 'ok' ) . "\n";
	$other->close();
} );
$s = ( new \FeuerEinsatz\Backup\Snapshot_Writer() )->create( 'manual', 'Konsistenztest' );
$path = \FeuerEinsatz\Backup\Backup_Store::snapshot_path( $s['file'] );
$r = ( new \FeuerEinsatz\Backup\Snapshot_Reader() )->open( $path, true );
foreach ( $r->rows( 'posts' ) as $row ) if ( (int) $row['ID'] === $id ) echo "snapshot title: {$row['post_title']} (vorher: $before_title)\n";
foreach ( $r->rows( 'postmeta' ) as $row ) if ( (int) $row['post_id'] === $id && '_feuer_einsatz_event_date' === $row['meta_key'] ) echo "snapshot meta: {$row['meta_value']}\n";
$n = 0; foreach ( $r->rows( 'posts' ) as $row ) if ( 'NEU WÄHREND SICHERUNG' === $row['post_title'] ) $n++;
echo "new post in snapshot: $n\n";
wp_cache_flush();
echo "live title now: " . get_post( $id )->post_title . "\n";
