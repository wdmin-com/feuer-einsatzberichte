<?php
/**
 * A restore only writes files that the snapshot's own rows reference and
 * whose type WordPress accepts; a planted .php file blocks the restore.
 *
 * Run: php tests/restore-file-scope.php
 */
namespace FeuerEinsatz\Media {
	final class Path_Policy {
		public static function private_root() { return '/srv/private'; }
		public static function public_root() { return '/srv/www/wp-content/uploads/feuer-einsatz'; }
	}
}
namespace FeuerEinsatz\Backup {
	final class Snapshot_Reader {
		public function __construct( private array $tables = array() ) {}
		public function rows( string $t ): \Generator { foreach ( $this->tables[ $t ] ?? array() as $r ) yield $r; }
	}
}
namespace {
	define( 'ABSPATH', __DIR__ );
	class WP_Error { public function __construct( public string $code = '', public string $message = '' ) {} }
	function __( string $t, string $d = '' ): string { return $t; }
	function is_wp_error( $v ): bool { return $v instanceof WP_Error; }
	function wp_upload_dir( $a = null, $b = true ) { return array( 'basedir' => '/srv/www/wp-content/uploads' ); }
	function wp_normalize_path( string $p ): string { return str_replace( '\\', '/', $p ); }
	function trailingslashit( string $p ): string { return rtrim( $p, '/\\' ) . '/'; }
	function maybe_unserialize( $v ) { return is_string( $v ) && false !== ( $u = @unserialize( $v ) ) ? $u : $v; }
	function get_allowed_mime_types() { return array( 'jpg|jpeg|jpe' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'pdf' => 'application/pdf' ); }
	function wp_check_filetype( string $name, $mimes ) {
		foreach ( $mimes as $exts => $type ) if ( preg_match( '!\.(' . $exts . ')$!i', $name, $m ) ) return array( 'ext' => $m[1], 'type' => $type );
		return array( 'ext' => false, 'type' => false );
	}
	require dirname( __DIR__ ) . '/src/backup/class-snapshot-scope.php';
	require dirname( __DIR__ ) . '/src/backup/class-restore-engine.php';
	use FeuerEinsatz\Backup\Restore_Engine;
	use FeuerEinsatz\Backup\Snapshot_Reader;

	$rows = array(
		'fe_media' => array( array( 'uuid' => 'u1', 'original_path' => 'originals/1/a.jpg', 'public_path' => 'public/photos/1/a.jpg', 'original_sha256' => '', 'public_sha256' => '' ) ),
		'postmeta' => array(
			array( 'post_id' => 5, 'meta_key' => '_wp_attached_file', 'meta_value' => '2026/12/plan.pdf' ),
			array( 'post_id' => 6, 'meta_key' => '_wp_attached_file', 'meta_value' => '2026/12/foto.jpg' ),
			array( 'post_id' => 6, 'meta_key' => '_wp_attachment_metadata', 'meta_value' => serialize( array( 'sizes' => array( 'thumbnail' => array( 'file' => 'foto-150x150.jpg' ) ) ) ) ),
		),
	);
	$ok_files = array(
		'private/originals/1/a.jpg' => array(), 'public/public/photos/1/a.jpg' => array(),
		'uploads/2026/12/plan.pdf' => array(), 'uploads/2026/12/foto.jpg' => array(), 'uploads/2026/12/foto-150x150.jpg' => array(),
		'public/public/maps/12/map.svg' => array(),
	);
	$check = new ReflectionMethod( Restore_Engine::class, 'unexpected_files' );
	$engine = ( new ReflectionClass( Restore_Engine::class ) )->newInstanceWithoutConstructor();
	$bad = $check->invoke( $engine, new Snapshot_Reader( $rows ), array( 'files' => $ok_files ) );
	if ( array() !== $bad ) throw new RuntimeException( 'Legitimate files rejected: ' . implode( ', ', $bad ) );

	$cases = array(
		'uploads/2026/12/shell.php',              // Not referenced by any attachment.
		'uploads/2026/12/foto.jpg.php',           // Looks like an image, is code.
		'public/public/maps/12/map.php',          // Not a map image.
		'public/public/maps/x/../../evil.svg',    // Not a generated map path.
		'private/originals/1/other.jpg',          // Not referenced by a photo row.
	);
	foreach ( $cases as $key ) {
		$bad = $check->invoke( $engine, new Snapshot_Reader( $rows ), array( 'files' => $ok_files + array( $key => array() ) ) );
		if ( array( $key ) !== $bad ) throw new RuntimeException( 'Unexpected file accepted: ' . $key );
	}
	// An attachment row that itself points to a .php file is still refused by type.
	$rows['postmeta'][] = array( 'post_id' => 7, 'meta_key' => '_wp_attached_file', 'meta_value' => '2026/12/x.php' );
	$bad = $check->invoke( $engine, new Snapshot_Reader( $rows ), array( 'files' => $ok_files + array( 'uploads/2026/12/x.php' => array() ) ) );
	if ( array( 'uploads/2026/12/x.php' ) !== $bad ) throw new RuntimeException( 'Referenced .php file accepted.' );
	echo "Restore file scope OK\n";
}
