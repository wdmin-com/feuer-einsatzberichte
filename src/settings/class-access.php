<?php
/**
 * Applies the role choices of the "Zugriff" tab.
 *
 * @package FeuerEinsatz
 */

namespace FeuerEinsatz\Settings;

use FeuerEinsatz\Reports\Report_Type;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Access {
	public static function register(): void {
		add_filter( 'map_meta_cap', array( self::class, 'map_meta_cap' ), 10, 4 );
	}

	public static function user_in( string $key, ?\WP_User $user = null ): bool {
		$user = $user ?? wp_get_current_user();
		if ( ! $user instanceof \WP_User || ! $user->exists() ) {
			return false;
		}
		if ( is_super_admin( $user->ID ) || in_array( 'administrator', (array) $user->roles, true ) ) {
			return true;
		}
		// An integration account inside its own API request (scope checked by the API).
		$api_scope = array( 'edit_roles' => \FeuerEinsatz\Api\Api_Access::REPORTS_WRITE, 'statistics_roles' => \FeuerEinsatz\Api\Api_Access::STATISTICS_READ )[ $key ] ?? '';
		if ( '' !== $api_scope && \FeuerEinsatz\Api\Api_Access::active_for( (int) $user->ID, $api_scope ) ) {
			return true;
		}
		return (bool) array_intersect( (array) $user->roles, (array) Settings::get( Settings::ACCESS, $key ) );
	}

	/** Denies report editing for roles not chosen in the settings; WordPress' own checks still apply on top. */
	public static function map_meta_cap( array $caps, string $cap, int $user_id, array $args ): array {
		if ( in_array( $cap, array( 'edit_post', 'delete_post', 'publish_post' ), true ) && ! empty( $args[0] ) ) {
			$post = get_post( (int) $args[0] );
			if ( $post instanceof \WP_Post && Report_Type::NAME === $post->post_type && ! self::user_in( 'edit_roles', get_userdata( $user_id ) ?: null ) ) {
				$caps[] = 'do_not_allow';
			}
		}
		if ( 'feuer_einsatz_view_statistics' === $cap ) {
			$caps = self::user_in( 'statistics_roles', get_userdata( $user_id ) ?: null ) ? array( 'read' ) : array( 'do_not_allow' );
		}
		if ( 'feuer_einsatz_edit_reports' === $cap ) {
			$caps = self::user_in( 'edit_roles', get_userdata( $user_id ) ?: null ) ? array( 'edit_posts' ) : array( 'do_not_allow' );
		}
		return $caps;
	}
}
