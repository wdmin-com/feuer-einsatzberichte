<?php
namespace {
	define( 'ABSPATH', __DIR__ ); define( 'ARRAY_A', 'ARRAY_A' ); define( 'OBJECT', 'OBJECT' );
	class WP_Error { public function __construct( public string $code, public string $message ) {} public function get_error_messages(): array { return array( $this->message ); } }
	class WP_Post { public string $post_content = 'Local text'; public function __construct( public int $ID, public string $post_type, public string $post_title, public string $post_status, public string $post_name ) {} public function to_array(): array { return get_object_vars( $this ); } }
	class WP_User { public function __construct( public int $ID, public string $user_login ) {} }
	function __( string $text, string $domain ): string { return $text; }
	function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
	function wp_convert_hr_to_bytes( string $value ): int { return -1; }
	function get_post( int $id ): ?WP_Post { return $GLOBALS['post'] ?? null; }
	function get_page_by_path( string $slug, string $output, string $type ): ?WP_Post { return $GLOBALS['collision'] ?? null; }
	function get_userdata( int $id ) { return $GLOBALS['users_by_id'][ $id ] ?? false; }
	function get_user_by( string $field, string $login ) { return $GLOBALS['users_by_login'][ $login ] ?? false; }
	function wp_get_object_terms( int $id, string $taxonomy, array $args ): array { return $GLOBALS['categories'] ?? array(); }
	function wp_json_encode( $value, int $flags = 0 ) { return json_encode( $value, $flags ); }
	class Report_Plan_DB {
		public string $last_error = ''; public string $postmeta = 'postmeta'; public $id = null; public array $meta = array();
		public function prepare( string $query, ...$args ): string { return $query; }
		public function get_var( string $query ) { return $this->id; }
		public function get_results( string $query, string $format ): array { return $this->meta; }
	}
	$wpdb = new Report_Plan_DB();
}
namespace FeuerEinsatz\Infrastructure { class Schema { public static function table_names(): array { return array( 'reports' => 'reports' ); } } }
namespace FeuerEinsatz\Reports { class Report_Type { public const NAME = 'feuer_einsatz'; } class Category_Taxonomy { public const NAME = 'feuer_einsatz_category'; } }
namespace {
	require dirname( __DIR__ ) . '/src/archives/class-archive-part-store.php';
	require dirname( __DIR__ ) . '/src/archives/class-portable-record-reader.php';
	require dirname( __DIR__ ) . '/src/archives/class-report-restore-validator.php';
	require dirname( __DIR__ ) . '/src/archives/class-report-plan-batch.php';
	$record = array( 'uuid' => '12345678-1234-4234-8234-123456789abc', 'data' => array( 'title' => 'Einsatz', 'content' => 'Text', 'status' => 'publish', 'slug' => 'einsatz' ) );
	$line = json_encode( $record ) . "\n";
	$file = tempnam( sys_get_temp_dir(), 'feuer_report_' );
	$zip = new \ZipArchive(); $zip->open( $file, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ); $zip->addFromString( 'records/reports/000001.ndjson', $line ); $zip->close(); $zip->open( $file );
	$descriptor = array( 'kind' => 'reports', 'path' => 'records/reports/000001.ndjson', 'count' => 1, 'sha256' => hash( 'sha256', $line ) );
	$planner = new \FeuerEinsatz\Archives\Report_Plan_Batch();
	$initial = $planner->plan( $zip, $descriptor )[0];
	if ( 'create' !== $initial['action'] || 'missing_in_archive' !== $initial['author']['action'] ) throw new \RuntimeException( 'New report or legacy author state not planned.' );
	if ( 'incomplete_or_invalid' !== $initial['restore_payload']['status'] || empty( $initial['restore_payload']['errors'][0] ) ) throw new \RuntimeException( 'Incomplete report payload not reported with a full explanation.' );
	$GLOBALS['collision'] = new \WP_Post( 3, 'feuer_einsatz', 'Other', 'publish', 'einsatz' );
	if ( 'conflict_slug' !== $planner->plan( $zip, $descriptor )[0]['action'] ) throw new \RuntimeException( 'Slug collision ignored.' );
	$wpdb->id = 4; $GLOBALS['post'] = new \WP_Post( 4, 'feuer_einsatz', 'Local', 'publish', 'local' );
	$existing = $planner->plan( $zip, $descriptor )[0];
	if ( 'conflict_existing' !== $existing['action'] || empty( $existing['local_fingerprint'] ) ) throw new \RuntimeException( 'Existing report silently overwritten or fingerprint absent.' );
	$GLOBALS['post']->post_content = 'Changed text';
	if ( $existing['local_fingerprint'] === $planner->plan( $zip, $descriptor )[0]['local_fingerprint'] ) throw new \RuntimeException( 'Changed report content not detected.' );
	$GLOBALS['post']->post_content = 'Local text'; $wpdb->meta = array( array( 'meta_key' => '_private', 'meta_value' => 'changed' ) );
	if ( $existing['local_fingerprint'] === $planner->plan( $zip, $descriptor )[0]['local_fingerprint'] ) throw new \RuntimeException( 'Changed report metadata not detected.' );
	$wpdb->meta = array(); $GLOBALS['categories'] = array( 9 );
	if ( $existing['local_fingerprint'] === $planner->plan( $zip, $descriptor )[0]['local_fingerprint'] ) throw new \RuntimeException( 'Changed category assignment not detected.' );
	$GLOBALS['post'] = null;
	if ( ! is_wp_error( $planner->plan( $zip, $descriptor ) ) ) throw new \RuntimeException( 'Orphaned identity accepted.' );
	$wpdb->id = null; $GLOBALS['collision'] = null;
	$zip->close();
	$record['data']['author_source_id'] = 4; $record['data']['author_login'] = 'editor';
	$line = json_encode( $record ) . "\n";
	$zip->open( $file, \ZipArchive::OVERWRITE ); $zip->addFromString( 'records/reports/000001.ndjson', $line ); $zip->close(); $zip->open( $file );
	$descriptor['sha256'] = hash( 'sha256', $line );
	$GLOBALS['users_by_id'][4] = new \WP_User( 4, 'editor' );
	$author = $planner->plan( $zip, $descriptor )[0]['author'];
	if ( 'conflict_unresolved' !== $author['action'] || 4 !== $author['candidate_local_id'] ) throw new \RuntimeException( 'Author identity silently assumed across sites.' );
	unset( $GLOBALS['users_by_id'][4] );
	$GLOBALS['users_by_login']['editor'] = new \WP_User( 8, 'editor' );
	$author = $planner->plan( $zip, $descriptor )[0]['author'];
	if ( 'conflict_unresolved' !== $author['action'] || 8 !== $author['candidate_local_id'] ) throw new \RuntimeException( 'Moved author candidate not reported.' );
	unset( $GLOBALS['users_by_login']['editor'] );
	$author = $planner->plan( $zip, $descriptor )[0]['author'];
	if ( 'conflict_unresolved' !== $author['action'] || isset( $author['candidate_local_id'] ) ) throw new \RuntimeException( 'Missing author not reported.' );
	$zip->close();
	$post = array( 'ID' => 7, 'post_type' => 'feuer_einsatz', 'post_author' => 4, 'post_title' => 'Einsatz', 'post_name' => 'einsatz', 'post_content' => 'Text', 'post_excerpt' => '', 'post_status' => 'publish', 'post_password' => '', 'post_date' => '2026-12-01 10:00:00', 'post_modified' => '2026-12-01 11:00:00', 'post_date_gmt' => '2026-12-01 09:00:00', 'post_modified_gmt' => '2026-12-01 10:00:00', 'comment_status' => 'closed', 'ping_status' => 'closed', 'menu_order' => 0, 'to_ping' => '', 'pinged' => '', 'post_content_filtered' => '', 'guid' => '', 'post_mime_type' => '', 'post_parent' => 0, 'comment_count' => 0 );
	$record['source_id'] = 7;
	$record['data']['report_number'] = null;
	$record['data'] += array( 'excerpt' => '', 'password' => '', 'date_local' => $post['post_date'], 'modified_local' => $post['post_modified'], 'date_gmt' => $post['post_date_gmt'], 'modified_gmt' => $post['post_modified_gmt'], 'comment_status' => 'closed', 'ping_status' => 'closed', 'menu_order' => 0, 'trash_previous_status' => '', 'desired_slug' => '', 'wordpress_post' => $post, 'wordpress_meta' => array(), 'private_place' => '', 'street_geometry' => '', 'public_place_mode' => '', 'map_length_meters' => '', 'map_radius_meters' => '', 'event_date' => '', 'category_uuids' => array(), 'organization_uuids' => array() );
	$line = json_encode( $record ) . "\n";
	$zip->open( $file, \ZipArchive::OVERWRITE ); $zip->addFromString( 'records/reports/000001.ndjson', $line ); $zip->close(); $zip->open( $file );
	$descriptor['sha256'] = hash( 'sha256', $line );
	$payload = $planner->plan( $zip, $descriptor )[0]['restore_payload'];
	if ( 'fields_validated' !== $payload['status'] || empty( $payload['note'] ) ) throw new \RuntimeException( 'Complete report fields not distinguished from a finished restore.' );
	$zip->close();
	$record['data']['wordpress_post']['post_content'] = 'Contradictory content';
	$line = json_encode( $record ) . "\n";
	$zip->open( $file, \ZipArchive::OVERWRITE ); $zip->addFromString( 'records/reports/000001.ndjson', $line ); $zip->close(); $zip->open( $file );
	$descriptor['sha256'] = hash( 'sha256', $line );
	$payload = $planner->plan( $zip, $descriptor )[0]['restore_payload'];
	if ( 'incomplete_or_invalid' !== $payload['status'] || empty( $payload['errors'][0] ) ) throw new \RuntimeException( 'Contradictory report fields not reported.' );
	$zip->close(); unlink( $file );
	echo "Report archive plan OK\n";
}
