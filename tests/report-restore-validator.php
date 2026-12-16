<?php
namespace {
	define( 'ABSPATH', __DIR__ );
	class WP_Error { public function __construct( public string $code, public string $message ) {} }
	function __( string $text, string $domain ): string { return $text; }
	function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
}
namespace FeuerEinsatz\Reports { class Report_Type { public const NAME = 'feuer_einsatz'; } }
namespace {
	require dirname( __DIR__ ) . '/src/archives/class-report-restore-validator.php';
	$post = array( 'ID' => 7, 'post_type' => 'feuer_einsatz', 'post_author' => 1, 'post_title' => 'Test', 'post_name' => '', 'post_content' => 'Text', 'post_excerpt' => '', 'post_status' => 'draft', 'post_password' => '', 'post_date' => '2026-12-01 10:00:00', 'post_modified' => '2026-12-01 11:00:00', 'post_date_gmt' => '0000-00-00 00:00:00', 'post_modified_gmt' => '0000-00-00 00:00:00', 'comment_status' => 'closed', 'ping_status' => 'closed', 'menu_order' => 0, 'to_ping' => '', 'pinged' => '', 'post_content_filtered' => '', 'guid' => 'http://example.test/?p=7', 'post_mime_type' => '', 'post_parent' => 0, 'comment_count' => 0 );
	$data = array( 'title' => 'Test', 'slug' => '', 'content' => 'Text', 'excerpt' => '', 'status' => 'draft', 'password' => '', 'author_source_id' => 1, 'author_login' => 'editor', 'date_local' => $post['post_date'], 'modified_local' => $post['post_modified'], 'date_gmt' => $post['post_date_gmt'], 'modified_gmt' => $post['post_modified_gmt'], 'comment_status' => 'closed', 'ping_status' => 'closed', 'menu_order' => 0, 'trash_previous_status' => '', 'desired_slug' => '', 'wordpress_post' => $post, 'wordpress_meta' => array( array( 'meta_key' => '_custom', 'meta_value' => 'first' ), array( 'meta_key' => '_custom', 'meta_value' => 'second' ) ), 'private_place' => '', 'street_geometry' => '', 'public_place_mode' => '', 'map_length_meters' => '', 'map_radius_meters' => '', 'event_date' => '', 'category_uuids' => array(), 'organization_uuids' => array() );
	$record = array( 'source_id' => 7, 'uuid' => '12345678-1234-4234-8234-123456789abc', 'data' => $data );
	$record['data']['report_number'] = null;
	$validator = new \FeuerEinsatz\Archives\Report_Restore_Validator();
	if ( true !== $validator->validate( $record ) ) throw new \RuntimeException( 'Valid complete report rejected.' );
	$bad = $record; unset( $bad['data']['private_place'] ); $bad['data']['future_field'] = 'value';
	$error = $validator->validate( $bad );
	if ( ! is_wp_error( $error ) || ! str_contains( $error->message, 'private_place' ) || ! str_contains( $error->message, 'future_field' ) ) throw new \RuntimeException( 'Missing or unknown report data was accepted.' );
	$bad = $record; unset( $bad['data']['wordpress_meta'] );
	if ( ! is_wp_error( $validator->validate( $bad ) ) ) throw new \RuntimeException( 'Missing metadata accepted.' );
	$bad = $record; $bad['data']['wordpress_post']['post_content'] = 'Different';
	if ( ! is_wp_error( $validator->validate( $bad ) ) ) throw new \RuntimeException( 'Inconsistent post content accepted.' );
	$bad = $record; $bad['data']['wordpress_post']['future_field'] = 'value';
	if ( ! is_wp_error( $validator->validate( $bad ) ) ) throw new \RuntimeException( 'Unknown WordPress post field accepted.' );
	$bad = $record; $bad['data']['wordpress_meta'][0]['extra'] = 'value';
	if ( ! is_wp_error( $validator->validate( $bad ) ) ) throw new \RuntimeException( 'Unknown metadata row field accepted.' );
	$bad = $record; $bad['data']['wordpress_meta'][0]['meta_value'] = array();
	if ( ! is_wp_error( $validator->validate( $bad ) ) ) throw new \RuntimeException( 'Invalid raw metadata accepted.' );
	$bad = $record; $bad['data']['category_uuids'] = array( $record['uuid'], strtoupper( $record['uuid'] ) );
	if ( ! is_wp_error( $validator->validate( $bad ) ) ) throw new \RuntimeException( 'Duplicate category reference accepted.' );
	$bad = $record; $bad['data']['date_local'] = '2026-02-31 10:00:00';
	if ( ! is_wp_error( $validator->validate( $bad ) ) ) throw new \RuntimeException( 'Invalid local date accepted.' );
	echo "Report restore validation OK\n";
}
