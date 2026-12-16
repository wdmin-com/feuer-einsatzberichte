<?php
global $wpdb;
$t = \FeuerEinsatz\Infrastructure\Schema::table_names();
$rid = get_posts( array( 'post_type' => 'feuer_einsatz', 'numberposts' => 1, 'fields' => 'ids' ) )[0];
$uuid = wp_generate_uuid4();
$priv = \FeuerEinsatz\Media\Path_Policy::private_root(); $pub = \FeuerEinsatz\Media\Path_Policy::public_root();
$pr = "photos/$rid/$uuid.jpg"; $pu = "public/photos/$rid/$uuid.jpg";
wp_mkdir_p( dirname( "$priv/$pr" ) ); wp_mkdir_p( dirname( "$pub/$pu" ) );
$im = imagecreatetruecolor( 40, 30 ); imagejpeg( $im, "$priv/$pr" ); imagejpeg( $im, "$pub/$pu", 50 );
$att = wp_insert_attachment( array( 'post_mime_type' => 'image/jpeg', 'post_title' => 'Foto', 'post_status' => 'inherit', 'post_parent' => $rid ), "$pub/$pu", $rid );
require_once ABSPATH . 'wp-admin/includes/image.php';
wp_update_attachment_metadata( $att, wp_generate_attachment_metadata( $att, "$pub/$pu" ) );
$wpdb->insert( $t['media'], array( 'uuid' => $uuid, 'report_id' => $rid, 'attachment_id' => $att, 'media_role' => 'photo', 'original_path' => $pr, 'public_path' => $pu, 'original_sha256' => hash_file( 'sha256', "$priv/$pr" ), 'public_sha256' => hash_file( 'sha256', "$pub/$pu" ), 'original_size' => filesize( "$priv/$pr" ), 'public_size' => filesize( "$pub/$pu" ), 'status' => 'ready', 'created_at' => current_time( 'mysql', true ) ) );
$s = ( new \FeuerEinsatz\Backup\Snapshot_Writer() )->create( 'manual', 'mit Foto' );
echo $s['file'], ' files=', $s['file_count'], ' problems=', count( $s['problems'] ), "\n";
// destroy: delete photo files and media row
unlink( "$priv/$pr" ); unlink( "$pub/$pu" ); $wpdb->query( "DELETE FROM {$t['media']}" ); wp_delete_attachment( $att, true );
$e = new \FeuerEinsatz\Backup\Restore_Engine();
$plan = $e->plan( $s['file'] ); print_r( $plan['files'] ); print_r( $plan['conflicts'] );
$r = $e->apply( $plan['id'] );
echo is_wp_error( $r ) ? implode( "\n", $r->get_error_messages() ) : 'verified=' . var_export( $r['verified'], true );
echo "\nfiles back: ", is_file( "$priv/$pr" ) ? 'priv ' : '-', is_file( "$pub/$pu" ) ? 'pub ' : '-', get_post( $att ) ? 'att' : '-', "\n";
