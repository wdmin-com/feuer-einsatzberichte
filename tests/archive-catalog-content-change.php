<?php
namespace {
	define( 'ABSPATH', __DIR__ ); define( 'ARRAY_A', 'ARRAY_A' );
	class WP_Error { public function __construct( public string $code, public string $message ) {} }
	function __( string $text, string $domain ): string { return $text; }
	function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
	function current_user_can( string $cap ): bool { return true; }
	function current_time( string $type, bool $gmt = false ): string { return gmdate( 'Y-m-d H:i:s' ); }
	class Catalog_DB {
		public string $last_error = ''; public int $writes = 0; public array $last_data = array();
		public function prepare( string $query, ...$args ): string { return $query; }
		public function get_row( string $query, string $format ): array { return $GLOBALS['row']; }
		public function update( string $table, array $data, array $where ): int { ++$this->writes; $this->last_data = $data; return 1; }
	}
	$wpdb = new Catalog_DB();
}
namespace FeuerEinsatz\Infrastructure { class Schema { public static function table_names(): array { return array( 'archives' => 'archives' ); } } }
namespace FeuerEinsatz\Archives {
	class Archive_Path_Policy { public static function existing_zip( string $name ): string { return $GLOBALS['archive_file']; } }
	class Archive_Inspector {
		public static function inspect( string $path ): array {
			file_put_contents( $path, 'BBBB' );
			touch( $path, $GLOBALS['archive_time'] );
			return array( 'format_version' => 3 );
		}
	}
}
namespace {
	require dirname( __DIR__ ) . '/src/archives/class-archive-catalog.php';
	$archive_file = tempnam( sys_get_temp_dir(), 'feuer_change_' );
	file_put_contents( $archive_file, 'AAAA' );
	$archive_time = time() - 120; touch( $archive_file, $archive_time );
	$row = array( 'uuid' => '12345678-1234-4234-8234-123456789abc', 'file_path' => 'archive.zip', 'status' => 'discovered', 'file_size' => 4, 'file_mtime' => gmdate( 'Y-m-d H:i:s', $archive_time ) );
	$result = ( new \FeuerEinsatz\Archives\Archive_Catalog() )->verify( $row['uuid'] );
	if ( ! is_wp_error( $result ) || 'feuer_einsatz_archive_verify_changed' !== $result->code || 0 !== $wpdb->writes ) throw new \RuntimeException( 'Changed archive was accepted or marked verified.' );
	file_put_contents( $archive_file, 'AAAA' ); touch( $archive_file, $archive_time );
	$row['status'] = 'verified';
	$result = ( new \FeuerEinsatz\Archives\Archive_Catalog() )->verify( $row['uuid'] );
	if ( ! is_wp_error( $result ) || 1 !== $wpdb->writes || 'discovered' !== $wpdb->last_data['status'] || '' !== $wpdb->last_data['sha256'] ) throw new \RuntimeException( 'Previous verification was not cleared before reinspection.' );
	unlink( $archive_file );
	echo "Archive change during verification rejected\n";
}
