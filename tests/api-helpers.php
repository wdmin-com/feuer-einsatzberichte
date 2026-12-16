<?php
/**
 * REST API v1 helpers without WordPress: HTTP status mapping, dates, sync
 * cursor and the scope/elevation rules of Api_Access.
 *
 * Run: php tests/api-helpers.php
 *
 * @package FeuerEinsatz
 */

define( 'ABSPATH', dirname( __DIR__ ) . DIRECTORY_SEPARATOR );
function __( $text ) { return $text; }
function apply_filters( $hook, $value ) { return $value; }
class WP_User {
	public function __construct( public int $ID, public array $allcaps = array(), public array $roles = array() ) {}
}
require dirname( __DIR__ ) . '/src/api/class-api-access.php';
require dirname( __DIR__ ) . '/src/api/class-api-rest.php';
require dirname( __DIR__ ) . '/src/api/class-api-changes.php';
require dirname( __DIR__ ) . '/src/api/class-api-keys.php';

use FeuerEinsatz\Api\Api_Access;
use FeuerEinsatz\Api\Api_Changes;
use FeuerEinsatz\Api\Api_Rest;
use FeuerEinsatz\Api\Api_Keys;

$failures = 0;
function check( bool $ok, string $label ): void {
	global $failures;
	echo ( $ok ? 'ok   ' : 'FAIL ' ) . $label . PHP_EOL;
	if ( ! $ok ) ++$failures;
}

// Service error codes keep their names; the API only adds the HTTP status.
check( 403 === Api_Rest::status_for( 'feuer_einsatz_publish_forbidden' ), 'forbidden -> 403' );
check( 404 === Api_Rest::status_for( 'feuer_einsatz_report_not_found' ) && 404 === Api_Rest::status_for( 'feuer_einsatz_local_person_missing' ), 'not_found and _missing -> 404' );
check( 409 === Api_Rest::status_for( 'feuer_einsatz_status_not_editable' ) && 409 === Api_Rest::status_for( 'feuer_einsatz_assignment_locked' ) && 409 === Api_Rest::status_for( 'feuer_einsatz_publish_status_invalid' ), 'not editable, locked, wrong status -> 409' );
check( 409 === Api_Rest::status_for( 'feuer_einsatz_organizations_disabled' ), 'switched-off feature -> 409' );
check( 500 === Api_Rest::status_for( 'feuer_einsatz_report_number_identity_conflict' ), 'broken number identity is a server problem, not a client conflict' );
check( 500 === Api_Rest::status_for( 'feuer_einsatz_post_save_failed' ), 'failed write -> 500' );
check( 503 === Api_Rest::status_for( 'feuer_einsatz_unavailable' ), 'service unavailable -> 503' );
check( 400 === Api_Rest::status_for( 'feuer_einsatz_publish_title_missing' ), 'missing title is a validation error, not 404' );
check( 400 === Api_Rest::status_for( 'feuer_einsatz_title_required' ) && 400 === Api_Rest::status_for( 'feuer_einsatz_event_time_invalid' ), 'validation -> 400' );

// Dates.
check( '2026-12-01 00:00:00' === Api_Rest::gmt_from_iso( '2026-12-01T00:00:00Z' ), 'ISO UTC to MySQL GMT' );
check( '2026-11-30 23:00:00' === Api_Rest::gmt_from_iso( '2026-12-01T00:00:00+01:00' ), 'ISO with offset is converted to UTC' );
check( '2026-12-01 00:00:00' === Api_Rest::gmt_from_iso( '2026-12-01' ), 'bare date means midnight UTC' );
check( null === Api_Rest::gmt_from_iso( 'yesterday' ) && null === Api_Rest::gmt_from_iso( '2026-12-01; DROP' ), 'free text is rejected' );
check( '2026-12-13T15:00:00Z' === Api_Rest::iso( '2026-12-13 15:00:00' ) && null === Api_Rest::iso( '0000-00-00 00:00:00' ) && null === Api_Rest::iso( null ), 'MySQL GMT to ISO, zero date is null' );

// Sync cursor.
$cursor = Api_Changes::encode( '2026-12-13 15:00:00', 42 );
check( array( '2026-12-13 15:00:00', 42 ) === Api_Changes::decode( $cursor ), 'cursor round trip' );
check( 1 === preg_match( '/^[A-Za-z0-9_-]+$/D', $cursor ), 'cursor is URL safe' );
check( null === Api_Changes::decode( 'abc' ) && null === Api_Changes::decode( base64_encode( "2026-12-13 15:00:00|1' OR 1" ) ), 'foreign cursor is rejected' );

// Scopes: administrators hold all; integration roles only theirs.
$admin = Api_Access::user_has_cap( array( 'manage_options' => true ), array(), array(), new WP_User( 1 ) );
check( count( array_filter( array_intersect_key( $admin, array_flip( Api_Access::SCOPES ) ) ) ) === count( Api_Access::SCOPES ), 'administrator holds every API scope' );
$editor = Api_Access::user_has_cap( array( 'edit_posts' => true, 'edit_others_posts' => true ), array(), array(), new WP_User( 2 ) );
check( empty( $editor[ Api_Access::REPORTS_READ ] ), 'a normal WordPress editor gets no API scope automatically' );
$roles = Api_Access::role_scopes();
check( ! in_array( Api_Access::REPORTS_WRITE, $roles[ Api_Access::ROLE_READER ], true ) && ! in_array( Api_Access::PEOPLE_WRITE, $roles[ Api_Access::ROLE_READER ], true ), 'reader role cannot write' );
check( ! in_array( Api_Access::REPORTS_PUBLISH, $roles[ Api_Access::ROLE_EDITOR ], true ), 'writer role cannot publish: publishing stays with people' );

// Outside an API request the integration role holds no post capability.
$bot = Api_Access::user_has_cap( array( 'read' => true, Api_Access::REPORTS_WRITE => true ), array(), array(), new WP_User( 5 ) );
check( empty( $bot['edit_posts'] ) && empty( $bot['edit_others_posts'] ), 'bot role has no edit_posts outside its API request' );
check( false === Api_Access::active_for( 5, Api_Access::REPORTS_WRITE ), 'no elevation before a request' );

// Generated API keys.
check( 31 === strlen( Api_Keys::ALPHABET ) && strlen( count_chars( Api_Keys::ALPHABET, 3 ) ) === 31, 'key alphabet: 31 distinct symbols' );
check( false === strpbrk( Api_Keys::ALPHABET, '01ILO' ), 'no look-alike symbols 0, 1, I, L, O' );
$generated = array();
for ( $i = 0; $i < 2000; $i++ ) {
	$generated[] = Api_Keys::generate();
}
check( 2000 === count( array_unique( $generated ) ), '2000 generated keys are all different' );
check( 0 === count( array_filter( $generated, static fn( $k ) => 16 !== strlen( $k ) || strspn( $k, Api_Keys::ALPHABET ) !== 16 ) ), 'every key has exactly 16 symbols from the alphabet' );
$all = implode( '', $generated );
check( 31 === count( array_unique( str_split( $all ) ) ), 'all 31 symbols occur (no truncated range)' );
check( 'ABCDEFGH23456789' === Api_Keys::normalize( 'abcd-efgh 2345-6789' ), 'key accepted in lower case and with dashes or spaces' );
check( null === Api_Keys::normalize( 'ABCDEFGH2345678' ) && null === Api_Keys::normalize( 'ABCDEFGH234567890' ) && null === Api_Keys::normalize( 'ABCDEFGH2345678O' ), 'wrong length or foreign symbol is rejected before any lookup' );
check( 64 === strlen( Api_Keys::hash( 'ABCDEFGH23456789' ) ) && ! str_contains( Api_Keys::hash( 'ABCDEFGH23456789' ), 'ABCDEFGH' ), 'only a SHA-256 hash is stored' );

echo PHP_EOL . ( $failures ? "$failures FAILED" : 'all passed' ) . PHP_EOL;
exit( $failures ? 1 : 0 );
