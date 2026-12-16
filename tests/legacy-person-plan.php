<?php
namespace {
	define( 'ABSPATH', __DIR__ );
	class WP_Error { public function __construct( public string $code, public string $message ) {} }
	function __( string $text, string $domain ): string { return $text; }
	function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
}
namespace FeuerEinsatz\Jobs {
	class Job_Repository { public function owned_checkpoint( string $uuid, string $token ): array { return array( 'format_version' => 2 ); } }
}
namespace {
	require dirname( __DIR__ ) . '/src/archives/class-legacy-person-plan.php';
	$record = array( 'value' => array( 'id' => '42', 'vorname' => 'Test', 'nachname' => 'Person', 'entry_date' => '2001-02-03', 'description' => 'Unchanged test text', 'category_ids' => '[1,2]', 'gallery_ids' => '[3]', 'primary_image_id' => '3', 'external_provider' => 'mannschaft', 'external_id' => '9', 'future_field' => array( 'preserve' => true ) ) );
	$planner = new \FeuerEinsatz\Archives\Legacy_Person_Plan();
	$result = $planner->plan_for_job( array( $record ), new \FeuerEinsatz\Jobs\Job_Repository(), 'test', 'test' );
	if ( is_wp_error( $result ) || $result[0]['source_fields'] !== $record['value'] ) throw new \RuntimeException( 'Original participant data was altered or omitted.' );
	if ( ! in_array( 'job_title', $result[0]['missing_source_fields'], true ) || ! in_array( 'future_field', $result[0]['unrecognized_source_fields'], true ) ) throw new \RuntimeException( 'Missing or unknown source fields were not exposed.' );
	if ( 'requires_review' !== $result[0]['action'] ) throw new \RuntimeException( 'Participant was presented as ready for restoration.' );
	$duplicate = $planner->plan_for_job( array( $record, $record ), new \FeuerEinsatz\Jobs\Job_Repository(), 'test', 'test' );
	if ( ! is_wp_error( $duplicate ) ) throw new \RuntimeException( 'Duplicate source IDs were accepted.' );
	echo "Legacy participant plan preserves source fields.\n";
}
