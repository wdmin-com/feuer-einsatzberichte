<?php
namespace {
	define( 'ABSPATH', __DIR__ );
	class WP_Error { public function __construct( public string $code, public string $message ) {} }
	function __( string $text, string $domain ): string { return $text; }
	function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
}
namespace FeuerEinsatz\Jobs { class Job_Repository { public function owned_checkpoint( string $uuid, string $token ) { return array( 'format_version' => 2 ); } } }
namespace FeuerEinsatz\Archives {
	class Legacy_Archive_Plan_Runner { public static function reservation_uuid( string $id, string $section ): string { return $section . ':' . $id; } }
	class Archive_Plan_Identities { public function contains( string $job, string $hash, string $kind, string $uuid ) { return in_array( $uuid, array( 'reports:1', 'participants:2' ), true ); } }
}
namespace {
	require dirname( __DIR__ ) . '/src/archives/class-legacy-assignment-plan.php';
	$planner = new \FeuerEinsatz\Archives\Legacy_Assignment_Plan(); $repo = new \FeuerEinsatz\Jobs\Job_Repository();
	$row = array( 'value' => array( 'id' => 3, 'post_id' => 1, 'teilnehmer_id' => 2, 'funktion' => 'Mannschaft', 'created_at' => '2026-01-01 10:00:00' ) );
	$result = $planner->plan_for_job( array( $row ), $repo, 'job', 'token', 'hash' );
	if ( is_wp_error( $result ) || 'requires_review' !== $result[0]['action'] ) throw new \RuntimeException( 'Valid assignment rejected.' );
	$row['value']['post_id'] = 999;
	$result = $planner->plan_for_job( array( $row ), $repo, 'job', 'token', 'hash' );
	if ( is_wp_error( $result ) || 'conflict_missing_reference' !== $result[0]['action'] || '999' !== $result[0]['missing_references']['reports'] ) throw new \RuntimeException( 'Missing historical report silently discarded.' );
	echo "Legacy assignment plan OK\n";
}
