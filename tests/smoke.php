<?php
/**
 * Minimal CLI smoke checks without a WordPress installation.
 *
 * Run: php tests/smoke.php
 *
 * @package FeuerEinsatz
 */

define( 'ABSPATH', dirname( __DIR__ ) . DIRECTORY_SEPARATOR );
define( 'FEUER_MANNSCHAFT_VERSION', '2.7.16' );

$feuer_einsatz_actions    = array();
$feuer_einsatz_post_types = array();
$feuer_einsatz_taxonomies = array();
$feuer_einsatz_options    = array();
$feuer_einsatz_scheduled  = array();
$feuer_einsatz_cron       = false;
$feuer_einsatz_mannschaft_available = true;
$feuer_einsatz_can_edit_report = true;

class WP_Error {
	public function __construct( public string $code, public string $message ) {}

	public function get_error_code(): string {
		return $this->code;
	}
	public function get_error_message(): string {
		return $this->message;
	}
}

class WP_Post {
	public string $post_type = 'feuer_mannschaft';
	public string $post_status = 'publish';
}

class Feuer_Einsatz_Test_DB {
	public string $prefix = 'wp_';
	public string $posts = 'wp_posts';
	public string $last_error = '';
	public int $insert_id = 0;
	public int $fail_source_id = 0;
	public bool $fail_read = false;
	public string $last_query = '';
	public array $rows = array(
		42 => array(
			'id'               => '7',
			'source_id'        => 42,
			'function_values'  => '["AGT"]',
			'education_values' => '["Gruppenführer"]',
			'lehrgang_values'  => '["Maschinist"]',
		),
	);
	public array $assignments = array();

	public function prepare( string $query, mixed ...$args ): string {
		return sprintf( str_replace( array( '%s', '%d' ), array( "'%s'", '%d' ), $query ), ...$args );
	}

	public function get_row( string $query, string $output ): ?array {
		unset( $output );
		$this->last_error = $this->fail_read ? 'simulated database read error' : '';
		if ( $this->fail_read ) {
			return null;
		}
		if ( preg_match( '/WHERE id = (\d+)/', $query, $id_match ) ) {
			foreach ( $this->rows as $row ) {
				if ( (int) $row['id'] === (int) $id_match[1] ) {
					return $row;
				}
			}
			return null;
		}
		preg_match( '/source_id = (\d+)/', $query, $matches );
		return $this->rows[ (int) ( $matches[1] ?? 0 ) ] ?? null;
	}

	public function get_results( string $query, string $output ): array {
		unset( $output );
		$this->last_query = $query;
		$this->last_error = $this->fail_read ? 'simulated database read error' : '';
		if ( $this->fail_read ) {
			return array();
		}
		if ( str_contains( $query, '_assignments' ) ) {
			preg_match( '/report_id = (\d+)/', $query, $report_match );
			preg_match( '/id > (\d+)/', $query, $cursor_match );
			preg_match( '/LIMIT (\d+)/', $query, $limit_match );
			$rows = array_values( array_filter( $this->assignments, static fn ( array $row ): bool => (int) $row['report_id'] === (int) ( $report_match[1] ?? 0 ) && (int) $row['id'] > (int) ( $cursor_match[1] ?? 0 ) ) );
			return array_slice( $rows, 0, (int) ( $limit_match[1] ?? 50 ) );
		}
		preg_match( '/id > (\d+)/', $query, $cursor_match );
		preg_match( '/LIMIT (\d+)/', $query, $limit_match );
		$cursor = (int) ( $cursor_match[1] ?? 0 );
		$limit  = (int) ( $limit_match[1] ?? 50 );
		$rows   = array_values( array_filter( $this->rows, static fn ( array $row ): bool => 'active' === ( $row['profile_status'] ?? '' ) && (int) $row['id'] > $cursor ) );
		return array_slice( $rows, 0, $limit );
	}

	public function esc_like( string $text ): string {
		return addcslashes( $text, '_%\\' );
	}

	public function get_col( string $query ): array {
		preg_match( '/ID > (\d+)/', $query, $matches );
		$cursor = (int) ( $matches[1] ?? 0 );
		return array_values( array_filter( array( 42, 43 ), static fn ( int $id ): bool => $id > $cursor ) );
	}

	public function update( string $table, array $data, array $where ): int {
		unset( $table );
		foreach ( $this->rows as $source_id => $row ) {
			if ( (int) $row['id'] === (int) $where['id'] ) {
				$this->rows[ $source_id ] = array_merge( $row, $data );
				return 1;
			}
		}
		return 0;
	}

	public function insert( string $table, array $data ): int|false {
		if ( str_ends_with( $table, '_assignments' ) ) {
			foreach ( $this->assignments as $assignment ) {
				if ( $assignment['report_id'] === $data['report_id'] && $assignment['person_id'] === $data['person_id'] ) {
					return false;
				}
			}
			$this->insert_id = 9 + count( $this->assignments );
			$data['id'] = $this->insert_id;
			$this->assignments[] = $data;
			return 1;
		}
		if ( $this->fail_source_id === $data['source_id'] ) {
			return false;
		}
		$this->insert_id = 8;
		$data['id'] = $this->insert_id;
		$this->rows[ $data['source_id'] ] = $data;
		return 1;
	}
}

function plugin_dir_path( string $path ): string {
	return dirname( $path ) . DIRECTORY_SEPARATOR;
}

function register_activation_hook( string $file, callable $callback ): void {
	unset( $file, $callback );
}

function add_action( string $hook, callable $callback, int $priority = 10 ): void {
	global $feuer_einsatz_actions;
	$feuer_einsatz_actions[ $hook ][] = array( $callback, $priority );
}

function add_filter( string $hook, callable $callback, int $priority = 10 ): void {
	add_action( $hook, $callback, $priority );
}

function add_shortcode( string $tag, callable $callback ): void {
	global $feuer_einsatz_shortcodes;
	$feuer_einsatz_shortcodes[ $tag ] = $callback;
}

function register_post_type( string $name, array $args ): void {
	global $feuer_einsatz_post_types;
	$feuer_einsatz_post_types[ $name ] = $args;
}

function add_rewrite_rule( string $regex, string $query, string $after = 'bottom' ): void {
	global $feuer_einsatz_rewrite_rules;
	$feuer_einsatz_rewrite_rules[ $regex ] = array( $query, $after );
}

function flush_rewrite_rules( bool $hard = true ): void {
	global $feuer_einsatz_rewrite_flushed;
	$feuer_einsatz_rewrite_flushed = true;
}

function register_taxonomy( string $name, string $type, array $args ): void {
	global $feuer_einsatz_taxonomies;
	$feuer_einsatz_taxonomies[ $name ] = array( $type, $args );
}

function __( string $text, string $domain ): string {
	unset( $domain );
	return $text;
}

function sanitize_text_field( string $text ): string {
	return trim( strip_tags( $text ) );
}

function trailingslashit( string $path ): string {
	return rtrim( $path, '/\\' ) . DIRECTORY_SEPARATOR;
}

function wp_normalize_path( string $path ): string {
	return str_replace( '\\', '/', $path );
}

function is_wp_error( mixed $value ): bool {
	return $value instanceof WP_Error;
}

function post_type_exists( string $type ): bool {
	global $feuer_einsatz_mannschaft_available;
	return 'feuer_mannschaft' === $type && $feuer_einsatz_mannschaft_available;
}

function wp_doing_cron(): bool {
	global $feuer_einsatz_cron;
	return $feuer_einsatz_cron;
}

function wp_next_scheduled( string $hook ): int|false {
	global $feuer_einsatz_scheduled;
	return $feuer_einsatz_scheduled[ $hook ] ?? false;
}

function wp_schedule_single_event( int $timestamp, string $hook ): bool {
	global $feuer_einsatz_scheduled;
	$feuer_einsatz_scheduled[ $hook ] = $timestamp;
	return true;
}

function wp_schedule_event( int $timestamp, string $recurrence, string $hook ): bool {
	global $feuer_einsatz_scheduled;
	$feuer_einsatz_scheduled[ $hook ] = $timestamp;
	return true;
}

function wp_clear_scheduled_hook( string $hook ): int {
	global $feuer_einsatz_scheduled;
	$had = isset( $feuer_einsatz_scheduled[ $hook ] ) ? 1 : 0;
	unset( $feuer_einsatz_scheduled[ $hook ] );
	return $had;
}

function wp_timezone(): DateTimeZone {
	return new DateTimeZone( 'Europe/Berlin' );
}

function absint( mixed $value ): int {
	return abs( (int) $value );
}

function sanitize_key( string $value ): string {
	return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', $value ) );
}

function current_time( string $type, bool $gmt ): string {
	unset( $type, $gmt );
	return '2026-11-28 12:00:00';
}

function wp_generate_uuid4(): string {
	return '00000000-0000-4000-8000-000000000008';
}

function get_option( string $name, mixed $default = false ): mixed {
	global $feuer_einsatz_options;
	return $feuer_einsatz_options[ $name ] ?? $default;
}

function update_option( string $name, mixed $value, bool $autoload = false ): bool {
	global $feuer_einsatz_options;
	unset( $autoload );
	$feuer_einsatz_options[ $name ] = $value;
	return true;
}

function delete_option( string $name ): bool {
	global $feuer_einsatz_options;
	unset( $feuer_einsatz_options[ $name ] );
	return true;
}

function get_post( int $post_id ): ?WP_Post {
	if ( 100 === $post_id ) {
		$post = new WP_Post();
		$post->post_type = 'feuer_einsatz';
		return $post;
	}
	return in_array( $post_id, array( 42, 43 ), true ) ? new WP_Post() : null;
}

function current_user_can( string $capability, int $post_id ): bool {
	global $feuer_einsatz_can_edit_report;
	return 'edit_post' === $capability && 100 === $post_id && $feuer_einsatz_can_edit_report;
}

function wp_is_post_revision( int $post_id ): bool {
	unset( $post_id );
	return false;
}

function wp_is_post_autosave( int $post_id ): bool {
	unset( $post_id );
	return false;
}

function get_post_meta( int $post_id, string $key, bool $single ): mixed {
	unset( $post_id, $single );
	$meta = array(
		'_feuer_mannschaft_first_name' => 'Max',
		'_feuer_mannschaft_last_name' => 'Muster',
		'_feuer_mannschaft_function' => array( 'AGT' ),
		'_feuer_mannschaft_education' => 'Gruppenführer, AGT',
		'_feuer_mannschaft_lehrgang' => "Maschinist\nAGT\n" . str_repeat( 'ü', 100 ),
	);
	return $meta[ $key ] ?? '';
}

function wp_json_encode( mixed $value, int $options = 0 ): string {
	return (string) json_encode( $value, $options );
}

define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );

require dirname( __DIR__ ) . '/feuer-einsatzberichte.php';

if ( empty( $feuer_einsatz_actions['plugins_loaded'] ) ) {
	throw new RuntimeException( 'Plugin bootstrap hook missing.' );
}

foreach ( $feuer_einsatz_actions['plugins_loaded'] as $hook ) {
	call_user_func( $hook[0] );
}

if ( empty( $feuer_einsatz_actions['init'] ) ) {
	throw new RuntimeException( 'Content registration hooks missing.' );
}

foreach ( $feuer_einsatz_actions['init'] as $hook ) {
	call_user_func( $hook[0] );
}

if ( ! isset( $feuer_einsatz_post_types['feuer_einsatz'], $feuer_einsatz_taxonomies['feuer_einsatz_category'] ) ) {
	throw new RuntimeException( 'Content identities were not registered.' );
}

if ( ! $feuer_einsatz_post_types['feuer_einsatz']['publicly_queryable'] || $feuer_einsatz_post_types['feuer_einsatz']['show_in_rest'] ) {
	throw new RuntimeException( 'Published report routes or REST restrictions are incorrect.' );
}

// Old addresses: /einsaetze/ stays the site's page, reports and keyword pages below it.
if ( false !== $feuer_einsatz_post_types['feuer_einsatz']['has_archive'] || 'einsaetze' !== $feuer_einsatz_post_types['feuer_einsatz']['rewrite']['slug'] ) {
	throw new RuntimeException( 'The report post type must not take over /einsaetze/.' );
}
foreach ( array( '^einsaetze/([^/]+)/page/?([0-9]{1,})/?$', '^einsaetze/([^/]+)/([^/]+)/?$', '^einsaetze/([^/]+)/?$' ) as $feuer_rule ) {
	if ( 'top' !== ( $feuer_einsatz_rewrite_rules[ $feuer_rule ][1] ?? '' ) ) {
		throw new RuntimeException( 'Old address rule missing: ' . $feuer_rule );
	}
}
if ( isset( $feuer_einsatz_rewrite_rules['^einsaetze/?$'] ) || empty( $feuer_einsatz_taxonomies['feuer_einsatz_category'][1]['publicly_queryable'] ) ) {
	throw new RuntimeException( 'Keyword pages or the overview page are routed incorrectly.' );
}
foreach ( array( 'feu_einsatz_liste', 'feu_einsatz_seite', 'feu_einsatz_gebiet', 'feu_einsatz_anzahl', 'feuer_einsatz_liste' ) as $feuer_tag ) {
	if ( ! isset( $feuer_einsatz_shortcodes[ $feuer_tag ] ) ) {
		throw new RuntimeException( 'Shortcode missing: ' . $feuer_tag );
	}
}

$choices = \FeuerEinsatz\People\Function_Options::from_profile(
	array(
		'function_values'  => array( 'AGT', 'AGT' ),
		'education_values' => array( 'Gruppenführer', 'Mannschaft' ),
		'lehrgang_values'  => array( 'Maschinist', 'AGT' ),
	)
);

if ( array( 'Mannschaft', 'AGT', 'Gruppenführer', 'Maschinist' ) !== $choices ) {
	throw new RuntimeException( 'Incident function options are incorrect.' );
}

$unicode_label = str_repeat( 'ü', 100 );
$unicode_max   = str_repeat( 'ü', 191 );
$unicode_over  = str_repeat( 'ü', 192 );
$unicode_choices = \FeuerEinsatz\People\Function_Options::from_profile(
	array(
		'function_values' => array( 'Übungsleiter', $unicode_label, $unicode_max, $unicode_over ),
		'lehrgang_values' => array( 'übungsleiter' ),
	)
);

if ( array( 'Mannschaft', 'Übungsleiter', $unicode_label, $unicode_max ) !== $unicode_choices ) {
	throw new RuntimeException( 'Unicode label length or German case folding is incorrect.' );
}

$profile = \FeuerEinsatz\People\Mannschaft_Reader::read( 42 );

if ( is_wp_error( $profile ) || array( 'Mannschaft', 'AGT', 'Gruppenführer', 'Maschinist', $unicode_label ) !== \FeuerEinsatz\People\Function_Options::from_profile( $profile ) ) {
	throw new RuntimeException( 'Current Mannschaft profile mapping is incorrect.' );
}

define( 'ARRAY_A', 'ARRAY_A' );
$wpdb  = new Feuer_Einsatz_Test_DB();
$local = ( new \FeuerEinsatz\People\People_Repository() )->find_mannschaft( 42 );

if ( ! is_array( $local ) || array( 'Mannschaft', 'AGT', 'Gruppenführer', 'Maschinist' ) !== \FeuerEinsatz\People\Function_Options::from_profile( $local ) ) {
	throw new RuntimeException( 'Offline participant choices were not restored from the local snapshot.' );
}

$reconcile_hook = \FeuerEinsatz\People\Mannschaft_Sync::RECONCILE_HOOK;
if ( ! isset( $feuer_einsatz_scheduled[ $reconcile_hook ] ) ) {
	throw new RuntimeException( 'Initial Mannschaft reconciliation was not scheduled.' );
}

unset( $feuer_einsatz_scheduled[ $reconcile_hook ] );
$feuer_einsatz_cron = true;
\FeuerEinsatz\People\Mannschaft_Sync::ensure_scheduled();
if ( isset( $feuer_einsatz_scheduled[ $reconcile_hook ] ) ) {
	throw new RuntimeException( 'Cron request scheduled a duplicate reconciliation.' );
}
$wpdb->fail_source_id = 43;
\FeuerEinsatz\People\Mannschaft_Sync::reconcile_batch();

if ( isset( $wpdb->rows[43] ) || 42 !== $feuer_einsatz_options['feuer_einsatz_mannschaft_sync_cursor'] || 43 !== $feuer_einsatz_options['feuer_einsatz_mannschaft_sync_error']['source_id'] ) {
	throw new RuntimeException( 'Failed profile save did not preserve the reconciliation cursor and error.' );
}

unset( $feuer_einsatz_scheduled[ $reconcile_hook ] );
$wpdb->fail_source_id = 0;
\FeuerEinsatz\People\Mannschaft_Sync::reconcile_batch();
$feuer_einsatz_cron = false;

if ( ! isset( $wpdb->rows[43] ) || 0 !== $feuer_einsatz_options['feuer_einsatz_mannschaft_sync_cursor'] || isset( $feuer_einsatz_options['feuer_einsatz_mannschaft_sync_error'] ) || $feuer_einsatz_scheduled[ $reconcile_hook ] < time() + HOUR_IN_SECONDS - 5 ) {
	throw new RuntimeException( 'Initial Mannschaft profiles were not reconciled or periodic scan was not scheduled.' );
}

$cached_profile = $wpdb->rows[43];
unset( $feuer_einsatz_scheduled[ $reconcile_hook ] );
$feuer_einsatz_mannschaft_available = false;
\FeuerEinsatz\People\Mannschaft_Sync::ensure_scheduled();
\FeuerEinsatz\People\Mannschaft_Sync::reconcile_batch();
if ( isset( $feuer_einsatz_scheduled[ $reconcile_hook ] ) || $cached_profile !== $wpdb->rows[43] ) {
	throw new RuntimeException( 'Disconnected Mannschaft changed the local profile or scheduled a scan.' );
}
$feuer_einsatz_mannschaft_available = true;
\FeuerEinsatz\People\Mannschaft_Sync::ensure_scheduled();
if ( ! isset( $feuer_einsatz_scheduled[ $reconcile_hook ] ) ) {
	throw new RuntimeException( 'Mannschaft reconnection did not schedule a scan.' );
}

$repository = new \FeuerEinsatz\People\People_Repository();
$first_page = $repository->list_active( '', 1 );
$second_page = $repository->list_active( '', 1, (int) $first_page[0]['id'] );
if ( 1 !== count( $first_page ) || 1 !== count( $second_page ) || $first_page[0]['id'] === $second_page[0]['id'] || ! in_array( 'Maschinist', $second_page[0]['lehrgang_values'], true ) ) {
	throw new RuntimeException( 'Local participant list pagination or qualification hydration failed.' );
}

$repository->list_active( '%_', 200 );
if ( ! str_contains( $wpdb->last_query, "LIKE '%\\%\\_%'" ) || ! str_contains( $wpdb->last_query, 'LIMIT 100' ) ) {
	throw new RuntimeException( 'Participant search was not escaped or its page size was not capped.' );
}

$wpdb->fail_read = true;
if ( ! is_wp_error( $repository->list_active() ) || ! is_wp_error( $repository->find_mannschaft( 42 ) ) ) {
	throw new RuntimeException( 'Database read failures were hidden as empty participant results.' );
}
$wpdb->fail_read = false;

$feuer_einsatz_mannschaft_available = false;
$assignment_service = new \FeuerEinsatz\People\Assignment_Service();
$assignment_id = $assignment_service->assign( 100, 8, 'AGT' );
if ( 9 !== $assignment_id || 'Max Muster' !== $wpdb->assignments[0]['person_name_snapshot'] || 'AGT' !== $wpdb->assignments[0]['function_label'] ) {
	throw new RuntimeException( 'Offline report assignment did not save a historical snapshot.' );
}

$wpdb->rows[43]['first_name'] = 'Changed';
if ( 'Max Muster' !== $wpdb->assignments[0]['person_name_snapshot'] || ! is_wp_error( $assignment_service->assign( 100, 8, 'Unknown role' ) ) || ! is_wp_error( $assignment_service->assign( 100, 8, 'AGT' ) ) ) {
	throw new RuntimeException( 'Historical name changed or an unavailable role was accepted.' );
}

$default_assignment = $assignment_service->assign( 100, 7 );
if ( 10 !== $default_assignment || 'Mannschaft' !== $wpdb->assignments[1]['function_label'] ) {
	throw new RuntimeException( 'Default Mannschaft function was not assigned.' );
}

$assignment_page = $assignment_service->list_for_report( 100, 1 );
$next_assignment_page = $assignment_service->list_for_report( 100, 1, (int) $assignment_page[0]['id'] );
if ( 1 !== count( $assignment_page ) || 1 !== count( $next_assignment_page ) || 'Max Muster' !== $assignment_page[0]['person_name_snapshot'] || 'AGT' !== $assignment_page[0]['function_label'] || 'Mannschaft' !== $next_assignment_page[0]['function_label'] ) {
	throw new RuntimeException( 'Historical assignments were not read independently from current profiles.' );
}

$wpdb->fail_read = true;
if ( ! is_wp_error( $assignment_service->list_for_report( 100 ) ) ) {
	throw new RuntimeException( 'Assignment database error was hidden as an empty list.' );
}
$wpdb->fail_read = false;

$feuer_einsatz_can_edit_report = false;
if ( ! is_wp_error( $assignment_service->assign( 100, 8, 'AGT' ) ) || ! is_wp_error( $assignment_service->list_for_report( 100 ) ) ) {
	throw new RuntimeException( 'Assignment access without report capability was accepted.' );
}

$root     = dirname( __DIR__ );
$existing = \FeuerEinsatz\Media\Path_Policy::resolve_existing( $root, 'feuer-einsatzberichte.php' );
$invalid  = \FeuerEinsatz\Media\Path_Policy::resolve_existing( $root, '../feuer-einsatz/feuer-einsatzberichte.php' );

if ( is_wp_error( $existing ) || ! is_wp_error( $invalid ) ) {
	throw new RuntimeException( 'Media path boundary failed.' );
}

echo "Smoke checks passed.\n";
