<?php
/**
 * Keeps one calendar entry per published report in Google Calendar and/or Outlook.
 * Re-sync control: an entry is only changed when its content hash changes; the event ID is
 * derived from the report UUID (Google) or sent as transactionId (Outlook), so a retry after
 * a timeout never creates a duplicate. Unpublished or deleted reports lose their entry.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Remote;

use FeuerEinsatz\Places\Public_Place_Service;
use FeuerEinsatz\Reports\Category_Taxonomy;
use FeuerEinsatz\Reports\Report_Type;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Calendar_Sync {
	public const HOOK = 'feuer_einsatz_calendar_sync';
	public const META = '_feuer_einsatz_calendar';
	private const RETRY = array( 300, 1800, 7200 );

	public static function register(): void {
		add_action( 'save_post_' . Report_Type::NAME, array( self::class, 'queue' ), 61 );
		add_action( 'before_delete_post', array( self::class, 'on_delete' ), 10, 1 );
		add_action( self::HOOK, array( self::class, 'run' ), 10, 2 );
	}

	/** @return array<int, string> */
	public static function providers(): array {
		$s = Remote_Settings::all();
		$out = array();
		if ( ! empty( $s['google_calendar_enabled'] ) && is_array( Oauth_Client::stored( 'google' ) ) ) $out[] = 'google';
		if ( ! empty( $s['outlook_enabled'] ) && is_array( Oauth_Client::stored( 'microsoft' ) ) ) $out[] = 'outlook';
		return $out;
	}

	public static function queue( int $post_id ): void {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) || ! self::providers() ) return;
		if ( ! wp_next_scheduled( self::HOOK, array( $post_id, 0 ) ) ) wp_schedule_single_event( time() + 60, self::HOOK, array( $post_id, 0 ) );
	}

	public static function on_delete( int $post_id ): void {
		if ( Report_Type::NAME !== get_post_type( $post_id ) ) return;
		$state = get_post_meta( $post_id, self::META, true );
		if ( is_array( $state ) && $state ) self::remove_all( $post_id, $state );
	}

	/**
	 * Builds the calendar payload. Never includes the exact address unless chosen in the settings.
	 *
	 * @return array<string, string>|null
	 */
	public static function payload( int $report_id ): ?array {
		$post = get_post( $report_id );
		if ( ! $post || 'publish' !== $post->post_status ) return null;
		$place = get_post_meta( $report_id, '_feuer_einsatz_private_place', true );
		$place = is_array( $place ) ? $place : array();
		$date = (string) ( $place['event_date'] ?? '' );
		$time = (string) ( $place['event_time'] ?? '' );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $date ) ) {
			$date = get_the_date( 'Y-m-d', $post );
			$time = get_the_date( 'H:i', $post );
		}
		if ( ! preg_match( '/^\d{2}:\d{2}$/D', $time ) ) $time = '00:00';
		$tz = wp_timezone();
		$start = new \DateTimeImmutable( $date . ' ' . $time, $tz );
		$end = $start->modify( '+' . (int) Remote_Settings::all()['calendar_minutes'] . ' minutes' );
		$mode = (string) Remote_Settings::all()['calendar_address'];
		$location = '';
		if ( 'full' === $mode ) {
			$location = trim( trim( ( $place['street'] ?? '' ) . ' ' . ( $place['house_number'] ?? '' ) ) . ', ' . trim( ( $place['postal_code'] ?? '' ) . ' ' . ( $place['city'] ?? '' ) ), ', ' );
		} elseif ( 'public' === $mode ) {
			$public = ( new Public_Place_Service() )->for_report( $report_id );
			$location = 'available' === ( $public['status'] ?? '' ) ? (string) $public['label'] : '';
		}
		$terms = get_the_terms( $report_id, Category_Taxonomy::NAME );
		global $wpdb;
		$tables = \FeuerEinsatz\Infrastructure\Schema::table_names();
		$number = $wpdb->get_var( $wpdb->prepare( "SELECT number FROM {$tables['report_numbers']} WHERE post_id = %d LIMIT 1", $report_id ) );
		$uuid   = (string) $wpdb->get_var( $wpdb->prepare( "SELECT uuid FROM {$tables['reports']} WHERE post_id = %d LIMIT 1", $report_id ) );
		$lines = array();
		if ( is_array( $terms ) && $terms ) $lines[] = __( 'Kategorie:', 'feuer-einsatz' ) . ' ' . implode( ', ', wp_list_pluck( $terms, 'name' ) );
		$excerpt = trim( wp_strip_all_tags( '' !== $post->post_excerpt ? $post->post_excerpt : wp_trim_words( $post->post_content, 60 ) ) );
		if ( '' !== $excerpt ) $lines[] = $excerpt;
		$lines[] = get_permalink( $post );
		$zone = $tz->getName();
		if ( 1 === preg_match( '/^[+-]\d{2}:\d{2}$/D', $zone ) ) {
			// Calendars need a named zone; a fixed UTC offset is converted to UTC.
			$utc   = new \DateTimeZone( 'UTC' );
			$start = $start->setTimezone( $utc );
			$end   = $end->setTimezone( $utc );
			$zone  = 'UTC';
		}
		return array(
			'uuid'     => '' !== $uuid ? $uuid : 'post-' . $report_id . '-' . substr( hash( 'sha256', home_url() ), 0, 12 ),
			'title'    => html_entity_decode( get_the_title( $post ), ENT_QUOTES, 'UTF-8' ) . ( is_scalar( $number ) && '' !== (string) $number ? ' (' . $number . ')' : '' ),
			'body'     => implode( "\n\n", $lines ),
			'location' => $location,
			'start'    => $start->format( 'Y-m-d\TH:i:s' ),
			'end'      => $end->format( 'Y-m-d\TH:i:s' ),
			'timezone' => $zone,
		);
	}

	/** @return array<string, string>|WP_Error */
	public static function run( int $report_id, int $attempt = 0, bool $force = false ) {
		$payload = self::payload( $report_id );
		$state = get_post_meta( $report_id, self::META, true );
		$state = is_array( $state ) ? $state : array();
		if ( null === $payload ) {
			if ( $state ) self::remove_all( $report_id, $state );
			return array( 'removed' => 'yes' );
		}
		$hash = hash( 'sha256', (string) wp_json_encode( $payload ) );
		$result = array();
		$failed = false;
		foreach ( self::providers() as $provider ) {
			if ( ! $force && ( $state[ $provider ]['hash'] ?? '' ) === $hash && ! empty( $state[ $provider ]['id'] ) ) {
				$result[ $provider ] = 'unchanged';
				continue;
			}
			$r = 'google' === $provider ? self::google( $payload, $state['google']['id'] ?? '' ) : self::outlook( $payload, $state['outlook']['id'] ?? '' );
			Remote_Sync::log( 'google' === $provider ? 'Google Calendar' : 'Outlook', get_the_title( $report_id ), $r );
			if ( is_wp_error( $r ) ) {
				$failed = true;
				$state[ $provider ]['error'] = $r->get_error_message();
				$result[ $provider ] = $r->get_error_message();
				continue;
			}
			$state[ $provider ] = array( 'id' => $r, 'hash' => $hash, 'at' => gmdate( 'Y-m-d H:i:s' ) );
			$result[ $provider ] = 'synced';
		}
		update_post_meta( $report_id, self::META, $state );
		if ( $failed && isset( self::RETRY[ $attempt ] ) ) wp_schedule_single_event( time() + self::RETRY[ $attempt ], self::HOOK, array( $report_id, $attempt + 1 ) );
		return $result;
	}

	public static function google_event_id( string $uuid ): string {
		return 'fe' . substr( hash( 'sha256', $uuid ), 0, 40 );
	}

	/** @param array<string, string> $p @return string|WP_Error Event ID */
	private static function google( array $p, string $id ) {
		$calendar = rawurlencode( (string) Remote_Settings::all()['google_calendar_id'] );
		$base = 'https://www.googleapis.com/calendar/v3/calendars/' . $calendar . '/events';
		$event = array(
			'summary' => $p['title'], 'description' => $p['body'], 'location' => $p['location'],
			'start' => array( 'dateTime' => $p['start'], 'timeZone' => $p['timezone'] ),
			'end' => array( 'dateTime' => $p['end'], 'timeZone' => $p['timezone'] ),
			'extendedProperties' => array( 'private' => array( 'feuerEinsatzUuid' => $p['uuid'] ) ),
		);
		$id = '' !== $id ? $id : self::google_event_id( $p['uuid'] );
		$r = Oauth_Client::api( 'google', 'PUT', $base . '/' . $id, $event );
		if ( is_wp_error( $r ) && 404 === (int) ( $r->get_error_data()['status'] ?? 0 ) ) {
			$event['id'] = $id;
			$r = Oauth_Client::api( 'google', 'POST', $base, $event );
			if ( is_wp_error( $r ) && 409 === (int) ( $r->get_error_data()['status'] ?? 0 ) ) {
				// Exists but was cancelled (deleted): restore it by updating with status confirmed.
				unset( $event['id'] );
				$event['status'] = 'confirmed';
				$r = Oauth_Client::api( 'google', 'PUT', $base . '/' . $id, $event );
			}
		}
		return is_wp_error( $r ) ? $r : (string) ( $r['body']['id'] ?? $id );
	}

	/** @param array<string, string> $p @return string|WP_Error Event ID */
	private static function outlook( array $p, string $id ) {
		$event = array(
			'subject' => $p['title'],
			'body' => array( 'contentType' => 'text', 'content' => $p['body'] ),
			'start' => array( 'dateTime' => $p['start'], 'timeZone' => $p['timezone'] ),
			'end' => array( 'dateTime' => $p['end'], 'timeZone' => $p['timezone'] ),
			'location' => array( 'displayName' => $p['location'] ),
			'showAs' => 'free',
			'isReminderOn' => false,
		);
		$headers = array( 'Prefer' => 'outlook.timezone="' . $p['timezone'] . '"' );
		if ( '' !== $id ) {
			$r = Oauth_Client::api( 'microsoft', 'PATCH', 'https://graph.microsoft.com/v1.0/me/events/' . rawurlencode( $id ), $event, $headers );
			if ( ! is_wp_error( $r ) ) return $id;
			if ( 404 !== (int) ( $r->get_error_data()['status'] ?? 0 ) ) return $r;
		}
		$event['transactionId'] = $p['uuid'];
		$r = Oauth_Client::api( 'microsoft', 'POST', 'https://graph.microsoft.com/v1.0/me/events', $event, $headers );
		return is_wp_error( $r ) ? $r : (string) ( $r['body']['id'] ?? '' );
	}

	/** @param array<string, mixed> $state */
	private static function remove_all( int $report_id, array $state ): void {
		foreach ( $state as $provider => $info ) {
			if ( empty( $info['id'] ) ) continue;
			$r = 'google' === $provider
				? Oauth_Client::api( 'google', 'DELETE', 'https://www.googleapis.com/calendar/v3/calendars/' . rawurlencode( (string) Remote_Settings::all()['google_calendar_id'] ) . '/events/' . rawurlencode( (string) $info['id'] ) )
				: Oauth_Client::api( 'microsoft', 'DELETE', 'https://graph.microsoft.com/v1.0/me/events/' . rawurlencode( (string) $info['id'] ) );
			$gone = ! is_wp_error( $r ) || in_array( (int) ( $r->get_error_data()['status'] ?? 0 ), array( 404, 410 ), true );
			Remote_Sync::log( 'google' === $provider ? 'Google Calendar' : 'Outlook', sprintf( __( 'Eintrag entfernt: %s', 'feuer-einsatz' ), get_the_title( $report_id ) ), $gone ? true : $r );
			if ( $gone ) unset( $state[ $provider ] );
		}
		update_post_meta( $report_id, self::META, $state );
	}
}
