<?php
namespace {
	define( 'ABSPATH', __DIR__ );
	class WP_Error { public function __construct( public string $code, public string $message ) {} }
	function __( string $text, string $domain ): string { return $text; }
	function current_user_can( string $capability ): bool { return $GLOBALS['allowed']; }
	function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
	class Legacy_Plan_DB {
		public string $posts = 'wp_posts'; public string $last_error = ''; public array $ids = array();
		public function prepare( string $sql, ...$args ): string { return $sql; }
		public function get_col( string $sql ): array { return $this->ids; }
	}
	$wpdb = new Legacy_Plan_DB();
}
namespace FeuerEinsatz\Reports { class Report_Type { public const NAME = 'feuer_einsatz'; } }
namespace {
	require dirname( __DIR__ ) . '/src/archives/class-legacy-report-plan.php';
	$record = array( 'key' => 0, 'value' => array( 'id' => 42, 'post' => array( 'post_type' => 'einsatzbericht', 'post_title' => 'Brand', 'post_name' => 'brand', 'post_content' => 'Text', 'post_status' => 'publish', 'author_login' => 'editor' ), 'categories' => array(), 'stichworte' => array(), 'meta' => array() ) );
	$planner = new \FeuerEinsatz\Archives\Legacy_Report_Plan();
	$GLOBALS['allowed'] = false;
	if ( ! is_wp_error( $planner->plan( array( $record ) ) ) ) throw new \RuntimeException( 'Unauthorized review succeeded.' );
	$GLOBALS['allowed'] = true;
	$plan = $planner->plan( array( $record ) );
	if ( is_wp_error( $plan ) || 'requires_review' !== $plan[0]['action'] || ! in_array( 'source_identity', $plan[0]['review'], true ) ) throw new \RuntimeException( 'Unmatched source incorrectly treated as safe to import.' );
	$wpdb->ids = array( '12', '13' ); $plan = $planner->plan( array( $record ) );
	if ( 'conflict_slug' !== $plan[0]['action'] || array( 12, 13 ) !== $plan[0]['candidate_ids'] ) throw new \RuntimeException( 'Slug conflict not reported.' );
	if ( ! is_wp_error( $planner->plan( array( $record, $record ) ) ) ) throw new \RuntimeException( 'Duplicate ID accepted.' );
	$bad = $record; unset( $bad['value']['meta'] );
	if ( ! is_wp_error( $planner->plan( array( $bad ) ) ) ) throw new \RuntimeException( 'Incomplete metadata accepted.' );
	echo "Legacy report plan OK\n";
}
