<?php
/** Public photos retain verified bytes and only their own attachment metadata. */
namespace {
	define( 'ABSPATH', __DIR__ );
	define( 'ARRAY_A', 'ARRAY_A' );
	class WP_Error { public function __construct( public string $code, public string $message ) {} }
	class WP_Post { public function __construct( public string $post_type, public string $post_status, public int $post_parent = 0, public string $post_excerpt = '' ) {} }
	class Photo_DB {
		public string $last_error = '';
		public function prepare( string $query, ...$args ): string { return $query; }
		public function get_results( string $query, string $format ): array { return array( array( 'public_path' => 'public/photos/7/12345678-1234-4234-8234-123456789abc.jpg', 'public_sha256' => hash( 'sha256', 'photo' ), 'attachment_id' => 9 ) ); }
	}
	$wpdb = new Photo_DB();
	function __( string $text, string $domain ): string { return $text; }
	function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
	function get_post( int $id ): WP_Post { return 7 === $id ? new WP_Post( 'feuer_einsatz', 'publish' ) : new WP_Post( 'attachment', 'inherit', $GLOBALS['parent'], 'Caption' ); }
	function get_post_meta( int $id, string $key, bool $single ): string { return 'Alternative text'; }
	function current_user_can( string $capability, int $id ): bool { return false; }
	function wp_upload_dir( $time = null, bool $create = false ): array { return array( 'baseurl' => 'https://example.test/uploads', 'error' => false ); }
	function trailingslashit( string $path ): string { return rtrim( $path, '/\\' ) . '/'; }
}
namespace FeuerEinsatz\Infrastructure {
	class Schema { public static function table_names(): array { return array( 'media' => 'media' ); } }
}
namespace FeuerEinsatz\Reports {
	class Report_Type { public const NAME = 'feuer_einsatz'; }
}
namespace FeuerEinsatz\Media {
	class Path_Policy {
		public const PUBLIC_SUBDIRECTORY = 'feuer-einsatzberichte-file';
		public static function public_root(): string { return dirname( $GLOBALS['photo_file'] ); }
		public static function resolve_existing( string $root, string $relative ): string { return $GLOBALS['photo_file']; }
	}
}
namespace {
	require dirname( __DIR__ ) . '/src/media/class-photo-service.php';
	$GLOBALS['photo_file'] = tempnam( sys_get_temp_dir(), 'feuer_photo_' );
	file_put_contents( $GLOBALS['photo_file'], 'photo' );
	$GLOBALS['parent'] = 7;
	$service = new \FeuerEinsatz\Media\Photo_Service();
	$photos = $service->public_photos( 7 );
	if ( is_wp_error( $photos ) || 'Alternative text' !== $photos[0]['alt'] || 'Caption' !== $photos[0]['caption'] || array( $photos[0]['url'] ) !== $service->public_urls( 7 ) ) throw new \RuntimeException( 'Public photo metadata or URL was lost.' );
	$GLOBALS['parent'] = 8;
	$photos = $service->public_photos( 7 );
	if ( '' !== $photos[0]['alt'] || '' !== $photos[0]['caption'] ) throw new \RuntimeException( 'Another report’s attachment metadata was exposed.' );
	file_put_contents( $GLOBALS['photo_file'], 'changed' );
	if ( ! is_wp_error( $service->public_photos( 7 ) ) ) throw new \RuntimeException( 'Damaged public photo was accepted.' );
	unlink( $GLOBALS['photo_file'] );
	echo "Public photo metadata and integrity OK\n";
}
