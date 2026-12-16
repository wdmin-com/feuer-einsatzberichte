<?php
/** Checks bounded category identity job checkpoints and continuation. */
namespace {
	define( 'ABSPATH', __DIR__ );
	define( 'ARRAY_A', 'ARRAY_A' );
	class WP_Error {
		public function __construct( public string $code, public string $message ) {}
	}
	class WP_Term {
		public function __construct( public int $term_id ) {}
	}
	class Category_Backfill_DB {
		public string $terms = 'wp_terms';
		public string $term_taxonomy = 'wp_term_taxonomy';
		public string $last_error = '';
		public function prepare( string $query, ...$args ): string {
			return vsprintf( str_replace( array( '%s', '%d' ), array( "'%s'", '%d' ), $query ), $args );
		}
		public function get_col( string $query ): array {
			preg_match( '/t\.term_id > (\d+)/', $query, $match );
			return array_values( array_filter( array( 3, 5 ), static fn( int $id ): bool => $id > (int) ( $match[1] ?? 0 ) ) );
		}
	}
	$wpdb = new Category_Backfill_DB();
	function __( string $text, string $domain ): string { return $text; }
	function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
	function absint( $value ): int { return abs( (int) $value ); }
	function get_term( int $term_id, string $taxonomy ): ?WP_Term { return in_array( $term_id, array( 3, 5 ), true ) && 'feuer_einsatz_category' === $taxonomy ? new WP_Term( $term_id ) : null; }
	function get_term_meta( int $term_id, string $key, bool $single ) { return $GLOBALS['term_meta'][ $term_id ][ $key ] ?? ''; }
	function add_term_meta( int $term_id, string $key, string $value, bool $unique ) { $GLOBALS['term_meta'][ $term_id ][ $key ] = $value; return 1; }
	function wp_generate_uuid4(): string { return '12345678-1234-4234-8234-123456789abc'; }
}
namespace FeuerEinsatz\Reports {
	class Report_Type { public const NAME = 'feuer_einsatz'; }
	class Report_Identity {}
}
namespace FeuerEinsatz\Jobs {
	class Job_Repository {
		public array $checkpoint = array();
		public int $saved = 0;
		public int $yielded = 0;
		public int $finished = 0;
		public function owned_checkpoint( string $uuid, string $token ): array { return $this->checkpoint; }
		public function status( string $uuid ): array { return array( 'progress_total' => 2 ); }
		public function checkpoint( string $uuid, string $token, string $stage, int $done, int $total, array $checkpoint ): bool {
			$this->checkpoint = $checkpoint;
			++$this->saved;
			return true;
		}
		public function yield_batch( string $uuid, string $token ): bool { ++$this->yielded; return true; }
		public function finish( string $uuid, string $token, bool $success, string $stage ): bool { ++$this->finished; return true; }
	}
}
namespace {
	require dirname( __DIR__ ) . '/src/reports/class-category-taxonomy.php';
	require dirname( __DIR__ ) . '/src/reports/class-category-identity.php';
	require dirname( __DIR__ ) . '/src/jobs/class-job-runner.php';
	$repo = new \FeuerEinsatz\Jobs\Job_Repository();
	$method = new \ReflectionMethod( \FeuerEinsatz\Jobs\Job_Runner::class, 'run_category_identity_batch' );
	if ( true !== $method->invoke( null, $repo, 'job', 'token' ) || 2 !== $repo->saved || 1 !== $repo->yielded || array( 'term_id' => 5, 'done' => 2 ) !== $repo->checkpoint ) throw new \RuntimeException( 'Category batch did not save both checkpoints.' );
	if ( true !== $method->invoke( null, $repo, 'job', 'token' ) || 1 !== $repo->finished || 2 !== count( $GLOBALS['term_meta'] ) ) throw new \RuntimeException( 'Category job did not finish without duplicate writes.' );
	echo "Category backfill checkpoints OK\n";
}
