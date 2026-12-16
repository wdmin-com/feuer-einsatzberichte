<?php
/**
 * REST API v1 on a real WordPress: scopes, roles, reports, participants,
 * Mannschaft, categories, statistics and the sync cursor.
 *
 * Only on a test site (creates users, reports and categories).
 * Run: wp eval-file tests/integration/api.php --user=1
 *
 * @package FeuerEinsatz
 */

use FeuerEinsatz\Api\Api_Access;

$failures = 0;
$check    = static function ( bool $ok, string $label ) use ( &$failures ): void {
	echo ( $ok ? 'ok   ' : 'FAIL ' ) . $label . PHP_EOL;
	if ( ! $ok ) {
		++$failures;
	}
};
$call = static function ( int $user_id, string $method, string $route, array $body = array(), array $query = array() ): WP_REST_Response {
	wp_set_current_user( $user_id );
	$request = new WP_REST_Request( $method, '/feuer-einsatz/v1' . $route );
	if ( $body ) {
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $body ) );
	}
	foreach ( $query as $key => $value ) {
		$request->set_param( $key, $value );
	}
	$response = rest_do_request( $request );
	return $response instanceof WP_REST_Response ? $response : rest_ensure_response( $response );
};
$data = static fn( WP_REST_Response $r ) => (array) json_decode( wp_json_encode( $r->get_data() ), true );

$suffix   = substr( md5( uniqid( '', true ) ), 0, 6 );
$admin_id = 1;
$bot_id   = wp_insert_user( array( 'user_login' => 'api-bot-' . $suffix, 'user_pass' => wp_generate_password(), 'role' => Api_Access::ROLE_EDITOR ) );
$sync_id  = wp_insert_user( array( 'user_login' => 'api-sync-' . $suffix, 'user_pass' => wp_generate_password(), 'role' => Api_Access::ROLE_READER ) );
$red_id   = wp_insert_user( array( 'user_login' => 'api-red-' . $suffix, 'user_pass' => wp_generate_password(), 'role' => 'editor' ) );
$check( is_int( $bot_id ) && is_int( $sync_id ) && is_int( $red_id ), 'test users created' );

// Access.
$check( 401 === $call( 0, 'GET', '/einsaetze' )->get_status(), 'anonymous: 401' );
$check( 403 === $call( $red_id, 'GET', '/einsaetze' )->get_status(), 'WordPress editor without API role: 403' );
$info = $data( $call( $sync_id, 'GET', '/info' ) );
$check( array( 'reports_read', 'people_read', 'statistics_read' ) === $info['scopes'], 'reader role scopes' );
$check( 403 === $call( $sync_id, 'POST', '/einsaetze', array( 'title' => 'x' ) )->get_status(), 'reader cannot create' );
$public = rest_do_request( new WP_REST_Request( 'GET', '/feuer-einsatz/v1/reports' ) );
$check( 200 === $public->get_status(), 'old public /reports answers anonymously' );

// Category and participant.
$cat = $call( $bot_id, 'POST', '/kategorien', array( 'name' => 'API-Test ' . $suffix ) );
$check( 201 === $cat->get_status(), 'bot creates a category' );
$cat_id = (int) $data( $cat )['id'];
$slug   = (string) $data( $cat )['slug'];
$check( 409 === $call( $bot_id, 'POST', '/kategorien', array( 'name' => 'API-Test ' . $suffix ) )->get_status(), 'same category twice: 409' );
$renamed = $data( $call( $bot_id, 'PATCH', '/kategorien/' . $cat_id, array( 'name' => 'API-Test umbenannt ' . $suffix ) ) );
$check( $slug === $renamed['slug'] && str_contains( $renamed['name'], 'umbenannt' ), 'rename keeps the slug (public addresses)' );
$check( 400 === $call( $bot_id, 'PATCH', '/kategorien/' . $cat_id, array( 'slug' => 'neu' ) )->get_status(), 'slug change is refused' );

$person = $data( $call( $bot_id, 'POST', '/mannschaft', array( 'first_name' => 'Api', 'last_name' => 'Test' . $suffix, 'functions' => array( 'Maschinist' ) ) ) );
$check( ! empty( $person['id'] ) && true === $person['editable'], 'bot creates a local participant' );

// Report: create, idempotent repeat, edit, workflow.
$payload = array(
	'title'        => 'API-Einsatz ' . $suffix,
	'content'      => '<p>Test</p>',
	'place'        => array( 'street' => 'Teststraße', 'house_number' => '1', 'event_date' => '2026-12-12', 'event_time' => '10:30' ),
	'category_ids' => array( $cat_id ),
	'participants' => array( array( 'person_id' => $person['id'], 'function' => 'Maschinist' ) ),
	'external'     => array( 'source' => 'telegram', 'id' => 'test-' . $suffix ),
);
$created = $call( $bot_id, 'POST', '/einsaetze', $payload );
$report  = $data( $created );
$check( 201 === $created->get_status() && 'draft' === $report['status'], 'bot creates a draft' );
$check( is_string( $report['modified_gmt'] ?? null ) && 200 === $call( $bot_id, 'PATCH', '/einsaetze/' . $report['id'], array( 'excerpt' => 'kurz', 'expected_modified' => $report['modified_gmt'] ) )->get_status(), 'new draft has modified_gmt and accepts it as expected_modified' );
$check( ! empty( $report['uuid'] ) && ! empty( $report['number'] ), 'report gets UUID and permanent number like in the editor' );
$check( 'street' === $report['public']['place_mode'] && '1' === $report['place']['house_number'], 'default public mode street, exact address kept private' );
$check( 1 === count( $report['participants'] ) && 'Maschinist' === $report['participants'][0]['function'], 'participant assigned with function' );
$again = $call( $bot_id, 'POST', '/einsaetze', $payload );
$check( 200 === $again->get_status() && (int) $data( $again )['id'] === (int) $report['id'], 'same external id again: no duplicate' );
$id = (int) $report['id'];

$check( 409 === $call( $bot_id, 'PATCH', '/einsaetze/' . $id, array( 'title' => 'x', 'expected_modified' => '2000-01-01T00:00:00Z' ) )->get_status(), 'stale expected_modified: 409' );
$patched = $data( $call( $bot_id, 'PATCH', '/einsaetze/' . $id, array( 'excerpt' => 'Kurz', 'place' => array( 'postal_code' => '22547' ), 'expected_modified' => $report['modified_gmt'] ) ) );
$check( 'Kurz' === $patched['excerpt'] && '22547' === $patched['place']['postal_code'] && 'Teststraße' === $patched['place']['street'], 'PATCH changes only given fields, place merged' );
$check( 400 === $call( $bot_id, 'PATCH', '/einsaetze/' . $id, array( 'place' => array( 'event_time' => '25:00' ) ) )->get_status(), 'service validation applies (time 25:00)' );

$check( 'pending' === $data( $call( $bot_id, 'POST', '/einsaetze/' . $id . '/status', array( 'status' => 'pending' ) ) )['status'], 'bot submits for review' );
$check( 'API-Einsatz ' . $suffix === $patched['title'] && '<p>Test</p>' === $patched['content'], 'PATCH without title/content keeps them' );
$pending = $data( $call( $bot_id, 'PATCH', '/einsaetze/' . $id, array( 'excerpt' => 'Kurz 2' ) ) );
$check( 'pending' === $pending['status'] && (int) $report['author_id'] === (int) $pending['author_id'], 'PATCH keeps status pending and the author' );
$check( 409 === $call( $bot_id, 'POST', '/einsaetze/' . $id . '/teilnehmer', array( 'person_id' => $person['id'] ) )->get_status(), 'participants only in drafts' );
$check( 403 === $call( $bot_id, 'POST', '/einsaetze/' . $id . '/status', array( 'status' => 'publish', 'public_content_reviewed' => true ) )->get_status(), 'bot cannot publish' );
$check( 400 === $call( $admin_id, 'POST', '/einsaetze/' . $id . '/status', array( 'status' => 'publish' ) )->get_status(), 'publish needs public_content_reviewed' );
$published = $data( $call( $admin_id, 'POST', '/einsaetze/' . $id . '/status', array( 'status' => 'publish', 'public_content_reviewed' => true ) ) );
if ( empty( $published['status'] ) ) { echo 'publish error: ' . wp_json_encode( $published ) . PHP_EOL; }
$check( 'publish' === $published['status'] && ! empty( $published['public']['url'] ), 'admin publishes, public URL returned' );
$check( 409 === $call( $bot_id, 'PATCH', '/einsaetze/' . $id, array( 'title' => 'x' ) )->get_status(), 'published report is not editable (as in editor)' );
$check( 409 === $call( $bot_id, 'DELETE', '/einsaetze/' . $id )->get_status(), 'published report cannot be deleted' );

// Reader sees it, incl. statistics.
$list = $data( $call( $sync_id, 'GET', '/einsaetze', array(), array( 'search' => 'API-Einsatz ' . $suffix ) ) );
$check( 1 === (int) $list['total'], 'reader lists with search' );
$stats = $data( $call( $sync_id, 'GET', '/statistik', array(), array( 'from' => '2026-12-12', 'to' => '2026-12-12', 'category' => $cat_id ) ) );
$check( 1 === (int) $stats['reports'] && 1 === (int) $stats['assignments'], 'statistics count the published report like the Statistik page' );

// Draft trash and restore.
$draft = $data( $call( $bot_id, 'POST', '/einsaetze', array( 'title' => 'API-Entwurf ' . $suffix ) ) );
$check( 'trash' === $data( $call( $bot_id, 'DELETE', '/einsaetze/' . $draft['id'] ) )['status'], 'draft to trash' );
$check( 'draft' === $data( $call( $bot_id, 'POST', '/einsaetze/' . $draft['id'] . '/status', array( 'status' => 'draft' ) ) )['status'], 'restore from trash' );

// Sync cursor sees both reports.
$seen   = array();
$cursor = '';
for ( $i = 0; $i < 50; $i++ ) {
	$page = $data( $call( $sync_id, 'GET', '/aenderungen', array(), array_filter( array( 'typ' => 'einsaetze', 'limit' => 1, 'cursor' => $cursor ) ) ) );
	foreach ( $page['items'] as $item ) {
		$seen[] = (int) $item['id'];
	}
	$cursor = (string) $page['next_cursor'];
	if ( ! $page['has_more'] ) {
		break;
	}
}
$check( in_array( $id, $seen, true ) && in_array( (int) $draft['id'], $seen, true ) && count( $seen ) === count( array_unique( $seen ) ), 'change feed pages through every report once' );

// No leak: outside its API request the bot has no post rights.
$check( ! user_can( $bot_id, 'edit_posts' ) && ! user_can( $bot_id, 'manage_categories' ), 'bot holds no post/category rights outside the API' );
wp_set_current_user( $bot_id );
$wp_posts = rest_do_request( new WP_REST_Request( 'POST', '/wp/v2/posts' ) );
$check( in_array( $wp_posts->get_status(), array( 401, 403 ), true ), 'bot cannot use /wp/v2/posts' );

// Generated API keys: service user, revoke, regenerate.
wp_set_current_user( $admin_id );
$created_key = FeuerEinsatz\Api\Api_Keys::create( 'Test-Schlüssel ' . $suffix, 'write' );
$check( is_array( $created_key ) && 16 === strlen( $created_key['key'] ), 'admin generates a 16-symbol key' );
$record = FeuerEinsatz\Api\Api_Keys::find( $created_key['key'] );
$key_user = get_userdata( (int) $record['user_id'] );
$check( $key_user && in_array( Api_Access::ROLE_EDITOR, (array) $key_user->roles, true ), 'key acts as its own service user with the writer role' );
$check( ! str_contains( (string) wp_json_encode( get_option( FeuerEinsatz\Api\Api_Keys::OPTION ) ), $created_key['key'] ), 'plain key is not stored' );
$check( null !== FeuerEinsatz\Api\Api_Keys::find( strtolower( $created_key['key'] ) ), 'key found case-insensitively' );
$regen = FeuerEinsatz\Api\Api_Keys::regenerate( $created_key['id'] );
$check( null === FeuerEinsatz\Api\Api_Keys::find( $created_key['key'] ) && null !== FeuerEinsatz\Api\Api_Keys::find( $regen['key'] ), 'regenerate: old key stops, new key works' );
FeuerEinsatz\Api\Api_Keys::revoke( $created_key['id'] );
clean_user_cache( (int) $record['user_id'] );
$check( null === FeuerEinsatz\Api\Api_Keys::find( $regen['key'] ) && array() === array_values( (array) get_userdata( (int) $record['user_id'] )->roles ), 'revoke: key stops and the service user loses its role' );
$keys = FeuerEinsatz\Api\Api_Keys::all();
unset( $keys[ $created_key['id'] ] );
update_option( FeuerEinsatz\Api\Api_Keys::OPTION, $keys, false );

// Cleanup.
wp_set_current_user( $admin_id );
wp_delete_post( $id, true );
wp_delete_post( (int) $draft['id'], true );
wp_delete_term( $cat_id, 'feuer_einsatz_category' );
require_once ABSPATH . 'wp-admin/includes/user.php';
foreach ( array( $bot_id, $sync_id, $red_id, (int) $record['user_id'] ) as $uid ) {
	wp_delete_user( $uid );
}
echo PHP_EOL . ( $failures ? "$failures FAILED" : 'all passed' ) . PHP_EOL;
