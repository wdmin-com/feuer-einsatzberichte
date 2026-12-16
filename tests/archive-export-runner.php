<?php
/** Checks export-stage checkpoints, media cursor and final package dispatch. */
namespace {
	define( 'ABSPATH', __DIR__ );
	class WP_Error {
		public function __construct( public string $code, public string $message ) {}
		public function get_error_message(): string { return $this->message; }
	}
	function __( string $text, string $domain ): string { return $text; }
	function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
	function current_user_can( string $capability ): bool { return true; }
}
namespace FeuerEinsatz\Infrastructure {
	class Schema { public static function table_names(): array { return array( 'jobs' => 'wp_jobs' ); } }
}
namespace FeuerEinsatz\Jobs {
	class Job_Repository {
		public array $state;
		public int $total = 10;
		public int $yielded = 0;
		public bool $finished = false;
		public function owned_checkpoint( string $uuid, string $token ): array { return $this->state; }
		public function status( string $uuid ): array { return array( 'progress_total' => $this->total ); }
		public function checkpoint( string $uuid, string $token, string $stage, int $done, int $total, array $checkpoint ): bool { $this->state = $checkpoint; return true; }
		public function yield_batch( string $uuid, string $token ): bool { ++$this->yielded; return true; }
		public function finish( string $uuid, string $token, bool $success, string $stage ): bool { $this->finished = $success && 'archive_ready' === $stage; return $this->finished; }
	}
}
namespace FeuerEinsatz\Archives {
	class Archive_Path_Policy { public static function root(): string { return $GLOBALS['archive_root']; } }
	class Archive_Export_Source {
		public const KINDS = array( 'categories', 'people', 'organizations', 'reports', 'assignments', 'media_records', 'settings', 'number_reservations' );
		public function count( string $kind ): int { return ! empty( $GLOBALS['source_changed'] ) && 'reports' === $kind ? 2 : 1; }
		public function batch( string $kind, int $cursor, int $limit ): array { return $cursor > 0 ? array() : array( array( 'source_id' => 1, 'uuid' => '12345678-1234-4234-8234-123456789abc', 'data' => array() ) ); }
	}
	class Archive_Part_Store {
		public function work_directory( string $uuid ): string { return $GLOBALS['archive_root'] . DIRECTORY_SEPARATOR . 'work'; }
		public function existing_records( string $work, string $kind, int $index ): array { return array( 'count' => 1, 'last_source_id' => 1 ); }
		public function write_records( string $work, string $kind, int $index, array $records, bool $must_exist = false ) { return ! empty( $GLOBALS['changed_record'] ) ? new \WP_Error( 'retry_source_changed', 'Record changed.' ) : array( 'count' => count( $records ), 'last_source_id' => 1 ); }
	}
	class Archive_Export_Media {
		public function next( string $uuid, int $cursor ): ?array { return $cursor > 0 ? null : array( 'last_source_id' => 1, 'files' => array( array(), array() ) ); }
	}
	class Archive_Export_Parts { public function all( string $work ): \Generator { if ( false ) yield array(); } }
	class Portable_Archive_Writer {
		public function package_for_job( string $work, string $basename, iterable $parts, array $expected_counts, callable $before_publish ): array { if ( true !== $before_publish() ) throw new \RuntimeException( 'Export lease was lost before publication.' ); $GLOBALS['packaged_counts'] = $expected_counts; return array( 'file' => $basename ); }
	}
	class Archive_Inspector { public static function inspect( string $file ): array { return array( 'format_version' => 4, 'counts' => $GLOBALS['packaged_counts'] ); } }
	class Archive_Export_Resume_Verifier { public function verify( string $file, iterable $parts ) { $GLOBALS['resume_verified'] = true; return ! empty( $GLOBALS['resume_mismatch'] ) ? new \WP_Error( 'resume_mismatch', 'Existing ZIP does not match.' ) : true; } }
}
namespace {
	$GLOBALS['archive_root'] = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'feuer_export_runner_' . getmypid();
	mkdir( $GLOBALS['archive_root'] );
	require dirname( __DIR__ ) . '/src/archives/class-archive-export-runner.php';
	$expected = array_fill_keys( array_merge( \FeuerEinsatz\Archives\Archive_Export_Source::KINDS, array( 'media_files' ) ), 1 );
	$expected['media_files'] = 2;
	$repo = new \FeuerEinsatz\Jobs\Job_Repository();
	$repo->state = array( 'kind_index' => 0, 'cursor' => 0, 'part_index' => 0, 'media_cursor' => 0, 'done' => 0, 'counts' => array_fill_keys( array_keys( $expected ), 0 ), 'expected' => $expected );
	$verification_state = null;
	for ( $i = 0; $i < 40 && ! $repo->finished; ++$i ) {
		$result = \FeuerEinsatz\Archives\Archive_Export_Runner::run_batch( $repo, '12345678-1234-4234-8234-123456789abc', str_repeat( 'a', 64 ) );
		if ( is_wp_error( $result ) ) throw new \RuntimeException( $result->message );
		if ( 1 === ( $repo->state['verify_part'] ?? 0 ) && null === $verification_state ) $verification_state = $repo->state;
	}
	if ( ! $repo->finished || 10 !== $repo->state['done'] || 35 !== $repo->yielded || 2 !== $GLOBALS['packaged_counts']['media_files'] ) throw new \RuntimeException( 'Export runner did not complete all sections and media checkpoints.' );
	$existing = $GLOBALS['archive_root'] . DIRECTORY_SEPARATOR . 'feuer-einsatz-12345678-1234-4234-8234-123456789abc.zip';
	file_put_contents( $existing, 'test placeholder' );
	$GLOBALS['resume_mismatch'] = true;
	$resumed = \FeuerEinsatz\Archives\Archive_Export_Runner::run_batch( $repo, '12345678-1234-4234-8234-123456789abc', str_repeat( 'a', 64 ) );
	if ( ! $resumed instanceof WP_Error || 'resume_mismatch' !== $resumed->code || empty( $GLOBALS['resume_verified'] ) ) throw new \RuntimeException( 'A mismatched existing archive was accepted on retry.' );
	$GLOBALS['resume_mismatch'] = false;
	if ( true !== \FeuerEinsatz\Archives\Archive_Export_Runner::run_batch( $repo, '12345678-1234-4234-8234-123456789abc', str_repeat( 'a', 64 ) ) ) throw new \RuntimeException( 'A verified existing archive could not be resumed.' );
	unlink( $existing );
	$GLOBALS['source_changed'] = true;
	$changed = \FeuerEinsatz\Archives\Archive_Export_Runner::run_batch( $repo, '12345678-1234-4234-8234-123456789abc', str_repeat( 'a', 64 ) );
	if ( ! $changed instanceof WP_Error || ! str_contains( $changed->code, 'source_changed_before_package' ) ) throw new \RuntimeException( 'Changed source counts were accepted before packaging.' );
	$GLOBALS['source_changed'] = false;
	$repo->state = $verification_state;
	$repo->state['verify_cursor'] = 0;
	$repo->state['verify_part'] = 0;
	$repo->state['verify_count'] = 0;
	$GLOBALS['changed_record'] = true;
	$changed = \FeuerEinsatz\Archives\Archive_Export_Runner::run_batch( $repo, '12345678-1234-4234-8234-123456789abc', str_repeat( 'a', 64 ) );
	if ( ! $changed instanceof WP_Error || 'retry_source_changed' !== $changed->code ) throw new \RuntimeException( 'Changed record was accepted during source verification.' );
	$GLOBALS['changed_record'] = false;
	$repo->state['verify_count'] = 1;
	$invalid = \FeuerEinsatz\Archives\Archive_Export_Runner::run_batch( $repo, '12345678-1234-4234-8234-123456789abc', str_repeat( 'a', 64 ) );
	if ( ! $invalid instanceof WP_Error || ! str_contains( $invalid->code, 'verification_checkpoint_invalid' ) ) throw new \RuntimeException( 'Inconsistent verification checkpoint was accepted.' );
	rmdir( $GLOBALS['archive_root'] );
	echo "Archive export job stages OK\n";
}
