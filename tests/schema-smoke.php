<?php
/**
 * Confirms that incomplete schema creation does not claim success.
 *
 * @package FeuerEinsatz
 */

define( 'ABSPATH', __DIR__ . '/fixtures/' );
define( 'ARRAY_A', 'ARRAY_A' );

$feuer_einsatz_test_options = array();

class Feuer_Einsatz_Schema_Test_DB {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public bool $omit_lehrgang = true;
	public bool $omit_unique_identity = false;
	public array $tables = array();
	public array $indexes = array();
	public array $archive_rows = array();

	public function get_charset_collate(): string {
		return 'DEFAULT CHARACTER SET utf8mb4';
	}

	public function esc_like( string $value ): string {
		return $value;
	}

	public function prepare( string $query, string $value ): string {
		return str_replace( '%s', "'{$value}'", $query );
	}

	public function get_var( string $query ): ?string {
		preg_match( "/LIKE '([^']+)'/", $query, $matches );
		$name = $matches[1] ?? '';
		return isset( $this->tables[ $name ] ) ? $name : null;
	}

	public function get_row( string $query, string $output ): ?array {
		unset( $query, $output );
		return array( 'Field' => 'post_id', 'Type' => 'bigint(20) unsigned', 'Null' => 'YES' );
	}

	public function query( string $query ): int {
		unset( $query );
		return 0;
	}

	public function get_col( string $query, int $column ): array {
		unset( $column );
		preg_match( '/SHOW COLUMNS FROM ([a-z0-9_]+)/', $query, $matches );
		return $this->tables[ $matches[1] ?? '' ] ?? array();
	}

	public function get_results( string $query, string $output ): array {
		unset( $output );
		if ( str_contains( $query, 'SELECT uuid, file_path, file_key' ) ) {
			return array_values( array_filter( $this->archive_rows, static fn( array $row ): bool => empty( $row['file_key'] ) ) );
		}
		preg_match( '/SHOW INDEX FROM ([a-z0-9_]+)/', $query, $matches );
		$table = $matches[1] ?? '';
		$rows = array();
		foreach ( $this->indexes[ $table ] ?? array() as $key => $columns ) {
			foreach ( $columns as $index => $column ) {
				$rows[] = array(
					'Key_name'     => $key,
					'Non_unique'   => '0',
					'Seq_in_index' => (string) ( $index + 1 ),
					'Column_name'  => $column,
				);
			}
		}
		return $rows;
	}

	public function update( string $table, array $data, array $where ): int {
		if ( 'wp_feuer_einsatz_archives' === $table && isset( $this->archive_rows[ $where['uuid'] ] ) ) {
			$this->archive_rows[ $where['uuid'] ] = array_merge( $this->archive_rows[ $where['uuid'] ], $data );
			return 1;
		}
		return 0;
	}
}

function get_option( string $name, mixed $default = false ): mixed {
	global $feuer_einsatz_test_options;
	return $feuer_einsatz_test_options[ $name ] ?? $default;
}

function update_option( string $name, mixed $value, bool $autoload ): bool {
	global $feuer_einsatz_test_options;
	unset( $autoload );
	$feuer_einsatz_test_options[ $name ] = $value;
	return true;
}

require dirname( __DIR__ ) . '/src/infrastructure/class-schema.php';

$wpdb = new Feuer_Einsatz_Schema_Test_DB();

try {
	\FeuerEinsatz\Infrastructure\Schema::install();
	throw new RuntimeException( 'Incomplete people table was accepted.' );
} catch ( RuntimeException $exception ) {
	if ( 'Incomplete people table was accepted.' === $exception->getMessage() ) {
		throw $exception;
	}
}

if ( isset( $feuer_einsatz_test_options['feuer_einsatz_schema_version'] ) ) {
	throw new RuntimeException( 'Incomplete schema was marked installed.' );
}

$wpdb->omit_lehrgang = false;
$wpdb->omit_unique_identity = true;
unset( $wpdb->indexes['wp_feuer_einsatz_people']['source_identity'] );

try {
	\FeuerEinsatz\Infrastructure\Schema::install();
	throw new RuntimeException( 'Missing unique participant identity was accepted.' );
} catch ( RuntimeException $exception ) {
	if ( 'Missing unique participant identity was accepted.' === $exception->getMessage() ) {
		throw $exception;
	}
}

if ( isset( $feuer_einsatz_test_options['feuer_einsatz_schema_version'] ) ) {
	throw new RuntimeException( 'Schema without unique identity was marked installed.' );
}

$wpdb->omit_unique_identity = false;
$wpdb->tables['wp_feuer_einsatz_people'][] = 'sentinel_existing_data';
$wpdb->archive_rows['legacy-archive'] = array( 'uuid' => 'legacy-archive', 'file_path' => 'Old-Backup.zip', 'file_key' => null );
\FeuerEinsatz\Infrastructure\Schema::install();
\FeuerEinsatz\Infrastructure\Schema::install();

if ( \FeuerEinsatz\Infrastructure\Schema::VERSION !== $feuer_einsatz_test_options['feuer_einsatz_schema_version'] || 8 !== count( $wpdb->tables ) || ! in_array( 'sentinel_existing_data', $wpdb->tables['wp_feuer_einsatz_people'], true ) || hash( 'sha256', 'old-backup.zip' ) !== $wpdb->archive_rows['legacy-archive']['file_key'] ) {
	throw new RuntimeException( 'Complete or repeated schema installation failed.' );
}

echo "Schema smoke checks passed.\n";
