<?php
/** Export rows preserve UUID relationships instead of local WordPress IDs. */
namespace {
	define( 'ABSPATH', __DIR__ );
	define( 'ARRAY_A', 'ARRAY_A' );
	class WP_Error {
		public function __construct( public string $code, public string $message ) {}
	}
	class WP_Term {
		public int $term_id = 5;
		public int $parent = 0;
		public string $slug = 'brand';
		public string $name = 'Brand';
		public string $description = '';
	}
	class WP_User { public string $user_login = 'editor'; }
	class WP_Post {
		public string $post_type = 'feuer_einsatz';
		public int $post_parent = 0;
		public string $post_title = 'Einsatz';
		public string $post_name = 'einsatz';
		public string $comment_status = 'closed';
		public string $ping_status = 'closed';
		public int $menu_order = 2;
		public string $post_content = 'Text';
		public string $post_excerpt = 'Kurz';
		public string $post_status = 'publish';
		public int $post_author = 4;
		public string $post_password = 'protected';
		public string $post_date = '2026-12-01 11:00:00';
		public string $post_modified = '2026-12-01 12:00:00';
		public string $post_date_gmt = '2026-12-01 10:00:00';
		public string $post_modified_gmt = '2026-12-01 11:00:00';
		public function to_array(): array { return get_object_vars( $this ); }
	}
	class Export_Source_DB {
		public string $last_error = '';
		public string $posts = 'wp_posts';
		public string $terms = 'wp_terms';
		public string $term_taxonomy = 'wp_term_taxonomy';
		public string $termmeta = 'wp_termmeta';
		public string $postmeta = 'wp_postmeta';
		public function prepare( string $query, ...$args ): string { if ( str_contains( $query, 'wp_posts' ) && str_contains( $query, "'trash'" ) ) throw new \RuntimeException( 'Trashed reports were excluded from the archive.' ); return vsprintf( str_replace( array( '%s', '%d' ), array( "'%s'", '%d' ), $query ), $args ); }
		public function get_results( string $query, string $mode ): array {
			if ( str_contains( $query, 'wp_postmeta' ) ) { $this->last_error = ! empty( $GLOBALS['meta_failure'] ) ? 'Database unavailable' : ''; return array( array( 'meta_key' => '_custom', 'meta_value' => 'first' ), array( 'meta_key' => '_custom', 'meta_value' => 'second' ) ); }
			if ( str_contains( $query, 'wp_term_taxonomy tt' ) ) return array( array( 'id' => 5 ) );
			if ( str_contains( $query, 'wp_posts WHERE' ) ) return array( array( 'id' => 7 ) );
			if ( str_contains( $query, 'wp_people WHERE' ) ) return array( array( 'id' => 2, 'uuid' => '22345678-1234-4234-8234-123456789abc', 'first_name' => 'Max', 'last_name' => 'Muster' ) );
			if ( str_contains( $query, 'wp_organizations WHERE' ) ) return array( array( 'id' => 3, 'uuid' => '32345678-1234-4234-8234-123456789abc', 'name' => 'Polizei' ) );
			if ( str_contains( $query, 'wp_assignments WHERE' ) ) return array( array( 'id' => 4, 'report_id' => 7, 'person_id' => 2, 'function_label' => 'Mannschaft', 'person_name_snapshot' => 'Max Muster', 'created_at' => '2026-12-01 10:00:00' ) );
			if ( str_contains( $query, 'wp_media WHERE' ) ) return array( array( 'id' => 6, 'uuid' => '62345678-1234-4234-8234-123456789abc', 'report_id' => 7, 'attachment_id' => 9, 'status' => 'ready', 'original_path' => 'photos/7/image.jpg', 'media_role' => 'photo', 'original_sha256' => str_repeat( 'a', 64 ), 'public_sha256' => str_repeat( 'b', 64 ), 'original_size' => 5, 'public_size' => 4, 'created_at' => '2026-12-01 10:00:00' ) );
			return array();
		}
		public function get_row( string $query, string $mode ) { return null; }
		public function get_var( string $query ) {
			if ( str_contains( $query, 'COUNT(DISTINCT term_id)' ) ) return ! empty( $GLOBALS['duplicate_category'] ) ? '2' : '1';
			if ( str_contains( $query, 'COUNT(*)' ) && str_contains( $query, 'wp_termmeta' ) ) return ! empty( $GLOBALS['multiple_category_ids'] ) ? '2' : '1';
			if ( str_contains( $query, 'COUNT(*)' ) ) return '1';
			if ( str_contains( $query, 'wp_organizations' ) ) return '32345678-1234-4234-8234-123456789abc';
			if ( str_contains( $query, 'wp_people' ) ) return '22345678-1234-4234-8234-123456789abc';
			return null;
		}
	}
	$wpdb = new Export_Source_DB();
	function __( string $text, string $domain ): string { return $text; }
	function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
	function absint( $value ): int { return abs( (int) $value ); }
	function get_term( int $term_id, string $taxonomy ): WP_Term { return new WP_Term(); }
	function get_post( int $post_id ): ?WP_Post { if ( 9 === $post_id && ! empty( $GLOBALS['missing_attachment'] ) ) return null; $post = new WP_Post(); if ( 9 === $post_id ) { $post->post_type = 'attachment'; $post->post_parent = ! empty( $GLOBALS['wrong_parent'] ) ? 8 : 7; } if ( ! empty( $GLOBALS['auto_draft'] ) ) $post->post_status = 'auto-draft'; return $post; }
	function get_userdata( int $id ) { return 4 === $id ? new WP_User() : false; }
	function wp_get_object_terms( int $post_id, string $taxonomy, array $args ): array { return array( 5 ); }
	function get_post_meta( int $post_id, string $key, bool $single ) { return match ( $key ) { '_feuer_einsatz_organization_ids' => array( 3 ), '_feuer_einsatz_street_geometry_v1' => array( 'version' => 1 ), default => '' }; }
	function get_option( string $key, $default = null ) { if ( 'feuer_einsatz_site_uuid' === $key ) return '72345678-1234-4234-8234-123456789abc'; return $GLOBALS['options'][ $key ] ?? $default; }
}
namespace FeuerEinsatz\Infrastructure {
	class Schema {
		public static function table_names(): array { return array( 'people' => 'wp_people', 'organizations' => 'wp_organizations', 'assignments' => 'wp_assignments', 'media' => 'wp_media', 'report_numbers' => 'wp_report_numbers' ); }
	}
}
namespace FeuerEinsatz\Reports {
	class Report_Type { public const NAME = 'feuer_einsatz'; }
	class Category_Taxonomy { public const NAME = 'feuer_einsatz_category'; }
	class Report_Identity { public function ensure( int $id ): string { return '72345678-1234-4234-8234-123456789abc'; } }
	class Category_Identity { public const META_KEY = '_feuer_einsatz_uuid'; public function ensure( int $id ): string { return '52345678-1234-4234-8234-123456789abc'; } }
}
namespace FeuerEinsatz\People {
	class Assignment_Identity { public function ensure( int $id ): string { return '42345678-1234-4234-8234-123456789abc'; } }
}
namespace {
	require dirname( __DIR__ ) . '/src/archives/class-archive-export-source.php';
	$source = new \FeuerEinsatz\Archives\Archive_Export_Source();
	$category = $source->batch( 'categories', 0 )[0];
	$GLOBALS['duplicate_category'] = true;
	if ( ! is_wp_error( $source->batch( 'categories', 0 ) ) ) throw new \RuntimeException( 'Duplicate category UUID was accepted.' );
	$GLOBALS['duplicate_category'] = false;
	$GLOBALS['multiple_category_ids'] = true;
	if ( ! is_wp_error( $source->batch( 'categories', 0 ) ) ) throw new \RuntimeException( 'Multiple category UUID values were accepted.' );
	$GLOBALS['multiple_category_ids'] = false;
	$report = $source->batch( 'reports', 0 )[0];
	$assignment = $source->batch( 'assignments', 0 )[0];
	$media = $source->batch( 'media_records', 0 )[0];
	if ( '52345678-1234-4234-8234-123456789abc' !== $category['uuid'] || $category['uuid'] !== $report['data']['category_uuids'][0] || '32345678-1234-4234-8234-123456789abc' !== $report['data']['organization_uuids'][0] ) throw new \RuntimeException( 'Report relationships were exported as local IDs.' );
	if ( $report['uuid'] !== $assignment['data']['report_uuid'] || '22345678-1234-4234-8234-123456789abc' !== $assignment['data']['person_uuid'] ) throw new \RuntimeException( 'Assignment UUID relationship is broken.' );
	if ( $report['uuid'] !== $media['data']['report_uuid'] || 'media/62345678-1234-4234-8234-123456789abc/public.jpg' !== $media['data']['public_file'] ) throw new \RuntimeException( 'Media UUID relationship is broken.' );
	if ( 9 !== $media['data']['attachment']['source_id'] || 'Kurz' !== $media['data']['attachment']['caption'] || 'Text' !== $media['data']['attachment']['description'] ) throw new \RuntimeException( 'Attachment identity or metadata was omitted.' );
	$GLOBALS['missing_attachment'] = true;
	if ( ! is_wp_error( $source->batch( 'media_records', 0 ) ) ) throw new \RuntimeException( 'Missing attachment was accepted.' );
	$GLOBALS['missing_attachment'] = false;
	$GLOBALS['wrong_parent'] = true;
	if ( ! is_wp_error( $source->batch( 'media_records', 0 ) ) ) throw new \RuntimeException( 'Attachment linked to another report was accepted.' );
	$GLOBALS['wrong_parent'] = false;
	if ( array( 'version' => 1 ) !== $report['data']['street_geometry'] ) throw new \RuntimeException( 'Stored map geometry was omitted.' );
	if ( 'einsatz' !== $report['data']['slug'] || 'closed' !== $report['data']['comment_status'] || 2 !== $report['data']['menu_order'] ) throw new \RuntimeException( 'Report publication fields were omitted.' );
	if ( 4 !== $report['data']['author_source_id'] || 'editor' !== $report['data']['author_login'] || 'protected' !== $report['data']['password'] || '2026-12-01 11:00:00' !== $report['data']['date_local'] ) throw new \RuntimeException( 'Report author or publication metadata was omitted.' );
	if ( 'Einsatz' !== $report['data']['wordpress_post']['post_title'] || 'protected' !== $report['data']['wordpress_post']['post_password'] ) throw new \RuntimeException( 'Full WordPress post fields were omitted.' );
	if ( array( array( 'meta_key' => '_custom', 'meta_value' => 'first' ), array( 'meta_key' => '_custom', 'meta_value' => 'second' ) ) !== $report['data']['wordpress_meta'] ) throw new \RuntimeException( 'Repeated WordPress metadata values were omitted or reordered.' );
	$GLOBALS['meta_failure'] = true;
	if ( ! is_wp_error( $source->batch( 'reports', 0 ) ) ) throw new \RuntimeException( 'Report metadata database failure was silently accepted.' );
	$GLOBALS['meta_failure'] = false; $wpdb->last_error = '';
	if ( 1 !== $source->count( 'reports' ) || 1 !== count( $source->batch( 'settings', 0 ) ) ) throw new \RuntimeException( 'Export section counts or settings are invalid.' );
	$settings = $source->batch( 'settings', 0 )[0]['data'];
	if ( 'https://nominatim.openstreetmap.org/search' !== $settings['nominatim_endpoint'] || 'https://overpass-api.de/api/interpreter' !== $settings['overpass_endpoint'] ) throw new \RuntimeException( 'Geocoding endpoints were omitted from settings.' );
	$GLOBALS['options']['feuer_einsatz_ai_settings'] = array( 'enabled' => true, 'provider' => 'ollama', 'model' => 'test', 'ollama_base' => 'http://127.0.0.1:11434', 'api_key' => 'should-not-export' );
	$settings = $source->batch( 'settings', 0 )[0]['data'];
	if ( 'test' !== $settings['ai_settings']['model'] || isset( $settings['ai_settings']['api_key'] ) ) throw new \RuntimeException( 'AI settings were lost or an unexpected secret was exported.' );
	$GLOBALS['auto_draft'] = true;
	if ( ! is_wp_error( $source->batch( 'assignments', 0 ) ) || ! is_wp_error( $source->batch( 'media_records', 0 ) ) ) throw new \RuntimeException( 'References to excluded automatic drafts were accepted.' );
	echo "Archive export UUID relationships OK\n";
}
