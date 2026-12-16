<?php
namespace { define( 'ABSPATH', __DIR__ ); class WP_Error { public function __construct( public string $code, public string $message ) {} public function get_error_messages(): array { return array( $this->message ); } } function __( string $s, string $domain ): string { return $s; } function is_wp_error( $v ): bool { return $v instanceof WP_Error; } }
namespace FeuerEinsatz\Archives {
	class Portable_Record_Reader { public function read_part( \ZipArchive $zip, array $descriptor ) { return $GLOBALS['records']; } }
	class Deleted_Number_Restore { public function restore_for_job( array $data ) { $n = $data['number']; if ( '43' === $n && $GLOBALS['fail'] ) return new \WP_Error( 'conflict', 'Synthetic conflict' ); if ( isset( $GLOBALS['applied'][$n] ) ) return array( 'action' => 'unchanged' ); $GLOBALS['applied'][$n] = true; return array( 'action' => 'created' ); } }
}
namespace {
	require dirname( __DIR__ ) . '/src/archives/class-deleted-number-restore-batch.php';
	$uuid1 = '12345678-1234-4234-8234-123456789abc'; $uuid2 = '22345678-1234-4234-8234-123456789abc'; $uuid3 = '32345678-1234-4234-8234-123456789abc';
	$GLOBALS['records'] = array( array( 'source_id' => 42, 'uuid' => $uuid1, 'data' => array( 'number' => '42', 'report_uuid' => $uuid1, 'status' => 'deleted', 'source_post_id' => null, 'created_at' => '2025-11-03 12:34:56' ) ), array( 'source_id' => 43, 'uuid' => $uuid2, 'data' => array( 'number' => '43', 'report_uuid' => $uuid2, 'status' => 'deleted', 'source_post_id' => null, 'created_at' => '2025-11-03 12:34:56' ) ), array( 'source_id' => 44, 'uuid' => $uuid3, 'data' => array( 'number' => '44', 'report_uuid' => $uuid3, 'status' => 'active', 'source_post_id' => '12', 'created_at' => '2025-11-03 12:34:56' ) ) );
	$GLOBALS['fail'] = true; $GLOBALS['applied'] = array(); $batch = new \FeuerEinsatz\Archives\Deleted_Number_Restore_Batch(); $zip = new ZipArchive(); $descriptor = array( 'kind' => 'number_reservations' );
	$GLOBALS['records'][1]['data']['created_at'] = '2025-02-31 12:34:56';
	if ( ! is_wp_error( $batch->restore_for_job( $zip, $descriptor ) ) || $GLOBALS['applied'] ) throw new RuntimeException( 'Invalid later record caused a partial write.' );
	$GLOBALS['records'][1]['data']['created_at'] = '2025-11-03 12:34:56';
	$first = $batch->restore_for_job( $zip, $descriptor ); if ( ! is_wp_error( $first ) || ! str_contains( $first->message, 'Synthetic conflict' ) || ! isset( $GLOBALS['applied'][42] ) ) throw new RuntimeException( 'Partial failure not reported.' );
	$GLOBALS['fail'] = false; $result = $batch->restore_for_job( $zip, $descriptor );
	if ( is_wp_error( $result ) || 1 !== $result['created'] || 1 !== $result['unchanged'] || 1 !== $result['active_skipped'] ) throw new RuntimeException( 'Retry was not idempotent.' );
	$GLOBALS['records'][1]['data']['report_uuid'] = $uuid1; if ( ! is_wp_error( $batch->restore_for_job( $zip, $descriptor ) ) ) throw new RuntimeException( 'Inconsistent report UUID accepted.' );
	echo "Deleted number batch retry OK\n";
}
