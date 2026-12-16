<?php
define( 'ABSPATH', __DIR__ );
class WP_Error { public function __construct( ...$args ) {} }
function __( $message, $domain = '' ) { return $message; }
require __DIR__ . '/../src/archives/class-archive-public-jpeg-check.php';

$image = imagecreatetruecolor( 4, 4 ); ob_start(); imagejpeg( $image ); $jpeg = ob_get_clean(); imagedestroy( $image );
$check = new FeuerEinsatz\Archives\Archive_Public_Jpeg_Check(); $file = tempnam( sys_get_temp_dir(), 'fe-jpeg-' );
try {
	$cases = array(
		'clean' => array( $jpeg, true ),
		'exif' => array( substr( $jpeg, 0, 2 ) . "\xff\xe1\x00\x08Exif\0\0" . substr( $jpeg, 2 ), false ),
		'comment' => array( substr( $jpeg, 0, 2 ) . "\xff\xfe\x00\x06test" . substr( $jpeg, 2 ), false ),
		'empty-app0' => array( substr( $jpeg, 0, 2 ) . "\xff\xe0\x00\x02" . substr( $jpeg, 2 ), false ),
		'empty-comment' => array( substr( $jpeg, 0, 2 ) . "\xff\xfe\x00\x02" . substr( $jpeg, 2 ), false ),
		'no-scan' => array( "\xff\xd8\xff\xd9", false ),
		'trailing' => array( $jpeg . 'private', false ),
		'truncated' => array( substr( $jpeg, 0, -2 ), false ),
	);
	foreach ( $cases as $name => $case ) { file_put_contents( $file, $case[0] ); $result = $check->check( $file ); if ( $case[1] !== ( true === $result ) ) throw new RuntimeException( 'JPEG check failed: ' . $name ); }
	for ( $length = 0; $length < strlen( $jpeg ); ++$length ) {
		file_put_contents( $file, substr( $jpeg, 0, $length ) );
		if ( true === $check->check( $file ) ) throw new RuntimeException( 'Truncated JPEG was accepted at byte ' . $length );
	}
} finally { unlink( $file ); }
echo "Public JPEG metadata checks passed.\n";
