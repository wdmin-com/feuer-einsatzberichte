<?php
/** A matching slug cannot authorize overwriting a different category. */
define( 'ABSPATH', __DIR__ );
class WP_Error {
	public function __construct( public string $code, public string $message ) {}
}
class WP_Term {
	public string $description = '';
	public function __construct( public int $term_id, public string $taxonomy, public string $slug, public string $name, public int $parent = 0 ) {}
}
function __( string $text, string $domain ): string { return $text; }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function wp_convert_hr_to_bytes( string $value ): int { return -1; }
function sanitize_title( string $value ): string { return strtolower( $value ); }
function get_taxonomies( array $args = array(), string $output = 'names' ): array { return array( 'category' => 'category', 'feuer_einsatz_category' => 'feuer_einsatz_category' ); }
function get_term_meta( int $term_id, string $key, bool $single ) { return $GLOBALS['parent_uuid'][ $term_id ] ?? ''; }
function get_terms( array $args ): array {
	if ( isset( $args['meta_key'] ) ) return $GLOBALS['uuid_matches'];
	return $GLOBALS['slug_matches'];
}
require dirname( __DIR__ ) . '/src/reports/class-category-taxonomy.php';
require dirname( __DIR__ ) . '/src/reports/class-category-identity.php';
require dirname( __DIR__ ) . '/src/archives/class-term-match-planner.php';
require dirname( __DIR__ ) . '/src/archives/class-archive-part-store.php';
require dirname( __DIR__ ) . '/src/archives/class-portable-record-reader.php';
require dirname( __DIR__ ) . '/src/archives/class-category-plan-batch.php';
require dirname( __DIR__ ) . '/src/archives/class-archive-plan-batch.php';
require dirname( __DIR__ ) . '/src/archives/class-portable-index-page.php';
require dirname( __DIR__ ) . '/src/archives/class-archive-plan-page.php';
$source = array( 'uuid' => '12345678-1234-4234-8234-123456789abc', 'taxonomy' => 'feuer_einsatz_category', 'slug' => 'brand', 'name' => 'Brand', 'parent_uuid' => '' );
$planner = new \FeuerEinsatz\Archives\Term_Match_Planner();
$self_parent = $source;
$self_parent['parent_uuid'] = strtoupper( $source['uuid'] );
if ( ! is_wp_error( $planner->plan_one( $self_parent ) ) ) throw new RuntimeException( 'Self-referencing category was accepted.' );
$GLOBALS['uuid_matches'] = array();
$GLOBALS['slug_matches'] = array( new WP_Term( 7, 'feuer_einsatz_category', 'brand', 'Fremder Begriff' ) );
$slug_conflict = $planner->plan_one( $source );
if ( 'conflict_slug' !== $slug_conflict['action'] || 'Fremder Begriff' !== $slug_conflict['local_candidates'][0]['name'] ) throw new RuntimeException( 'Slug collision or candidate details were lost.' );
$record_line = json_encode( array( 'uuid' => $source['uuid'], 'data' => array_diff_key( $source, array( 'uuid' => true ) ) ) ) . "\n";
$file = tempnam( sys_get_temp_dir(), 'feuer_category_' );
$zip = new ZipArchive();
$zip->open( $file, ZipArchive::CREATE | ZipArchive::OVERWRITE );
$zip->addFromString( 'records/categories/000001.ndjson', $record_line );
$zip->close();
$zip->open( $file );
$descriptor = array( 'kind' => 'categories', 'path' => 'records/categories/000001.ndjson', 'count' => 1, 'sha256' => hash( 'sha256', $record_line ) );
$dispatcher = new \FeuerEinsatz\Archives\Archive_Plan_Batch();
$batch = $dispatcher->plan( $zip, $descriptor );
if ( ! is_wp_error( $dispatcher->plan( $zip, array( 'kind' => 'unknown' ) ) ) ) throw new RuntimeException( 'Unsupported section was presented as planned.' );
$index_stream = tmpfile();
fwrite( $index_stream, json_encode( $descriptor ) . "\n" );
$page_planner = new \FeuerEinsatz\Archives\Archive_Plan_Page();
$page = $page_planner->plan( $zip, $index_stream, 0 );
if ( is_wp_error( $page ) || 'conflict_slug' !== $page['decisions'][0]['action'] || $page['offset'] <= 0 ) throw new RuntimeException( 'Category plan page was not created.' );
$last_page = $page_planner->plan( $zip, $index_stream, $page['offset'] );
if ( is_wp_error( $last_page ) || ! $last_page['done'] ) throw new RuntimeException( 'Plan did not resume at the next index entry.' );
fclose( $index_stream );
$bad_index = tmpfile();
$bad_descriptor = $descriptor; $bad_descriptor['sha256'] = str_repeat( '0', 64 );
fwrite( $bad_index, json_encode( $bad_descriptor ) . "\n" );
if ( ! is_wp_error( $page_planner->plan( $zip, $bad_index, 0 ) ) ) throw new RuntimeException( 'Failed plan returned a usable checkpoint.' );
fclose( $bad_index );
$media_index = tmpfile();
fwrite( $media_index, json_encode( array( 'kind' => 'media', 'path' => '../photo.jpg', 'size' => 1, 'sha256' => str_repeat( 'a', 64 ) ) ) . "\n" );
if ( ! is_wp_error( $page_planner->plan( $zip, $media_index, 0 ) ) ) throw new RuntimeException( 'Unsafe media descriptor was skipped.' );
fclose( $media_index );
$bad_descriptor = $descriptor;
$bad_descriptor['sha256'] = str_repeat( '0', 64 );
if ( ! is_wp_error( ( new \FeuerEinsatz\Archives\Category_Plan_Batch() )->plan( $zip, $bad_descriptor ) ) ) throw new RuntimeException( 'Corrupted category part was planned.' );
$zip->close();
$zip->open( $file, ZipArchive::OVERWRITE );
$upper_record = json_encode( array( 'uuid' => strtoupper( $source['uuid'] ), 'data' => array_diff_key( $source, array( 'uuid' => true ) ) ) ) . "\n";
$zip->addFromString( 'records/categories/000001.ndjson', $record_line . $upper_record );
$zip->close();
$zip->open( $file );
$descriptor['count'] = 2;
$descriptor['sha256'] = hash( 'sha256', $record_line . $upper_record );
if ( ! is_wp_error( ( new \FeuerEinsatz\Archives\Category_Plan_Batch() )->plan( $zip, $descriptor ) ) ) throw new RuntimeException( 'Duplicate category UUID was planned.' );
$zip->close();
unlink( $file );
if ( is_wp_error( $batch ) || 'conflict_slug' !== $batch[0]['action'] || 'Brand' !== $batch[0]['source_name'] || '' !== $batch[0]['source_parent_uuid'] ) throw new RuntimeException( 'Archive category conflict or source details were not planned.' );
$GLOBALS['slug_matches'] = array();
if ( 'create' !== $planner->plan_one( $source )['action'] ) throw new RuntimeException( 'New category was not planned for creation.' );
$record = array( 'uuid' => $source['uuid'], 'data' => array_diff_key( $source, array( 'uuid' => true ) ) );
if ( 'create' !== $planner->plan_record( $record )['action'] ) throw new RuntimeException( 'Exported category record could not be planned.' );
$record['data']['uuid'] = 'another';
if ( ! is_wp_error( $planner->plan_record( $record ) ) ) throw new RuntimeException( 'Ambiguous category identity was accepted.' );
$GLOBALS['uuid_matches'] = array( new WP_Term( 8, 'feuer_einsatz_category', 'brand', 'Brand' ) );
if ( 'skip_identical' !== $planner->plan_one( $source )['action'] ) throw new RuntimeException( 'Identical UUID was not recognized.' );
$GLOBALS['uuid_matches'][0]->parent = 9;
$GLOBALS['parent_uuid'][9] = strtoupper( '22345678-1234-4234-8234-123456789abc' );
$child = $source;
$child['parent_uuid'] = strtolower( $GLOBALS['parent_uuid'][9] );
if ( 'skip_identical' !== $planner->plan_one( $child )['action'] ) throw new RuntimeException( 'Parent UUID letter case created a false conflict.' );
$GLOBALS['uuid_matches'][0]->parent = 0;
$GLOBALS['uuid_matches'][0]->description = 'Lokal geändert';
if ( 'conflict_local_change' !== $planner->plan_one( $source )['action'] ) throw new RuntimeException( 'Local description edit was silently ignored.' );
$GLOBALS['uuid_matches'] = array( new WP_Term( 8, 'feuer_einsatz_category', 'brand', 'Lokal geändert' ) );
$local_conflict = $planner->plan_one( $source );
if ( 'conflict_local_change' !== $local_conflict['action'] || 'Lokal geändert' !== $local_conflict['local_name'] ) throw new RuntimeException( 'Local edit or comparison details were lost.' );
$GLOBALS['uuid_matches'] = array( new WP_Term( 9, 'category', 'brand', 'Brand' ) );
if ( 'conflict_taxonomy' !== $planner->plan_one( $source )['action'] ) throw new RuntimeException( 'Different taxonomy was silently mapped.' );
$GLOBALS['uuid_matches'] = array( new WP_Term( 8, 'feuer_einsatz_category', 'brand', 'Brand' ), new WP_Term( 10, 'feuer_einsatz_category', 'brand', 'Brand' ) );
if ( 'conflict_duplicate_uuid' !== $planner->plan_one( $source )['action'] ) throw new RuntimeException( 'Duplicate local UUID was silently accepted.' );
echo "Term match conflict plan OK\n";
