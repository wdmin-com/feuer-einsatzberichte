<?php
/** Checks whether the current user may request a draft for this incident. */
namespace FeuerEinsatz\Ai;

use FeuerEinsatz\Reports\Report_Type;

if ( ! defined( 'ABSPATH' ) ) exit;

final class Report_Access {
	public static function allowed( int $report_id ): bool {
		$post = $report_id > 0 ? get_post( $report_id ) : null;
		return $post instanceof \WP_Post && Report_Type::NAME === $post->post_type && in_array( $post->post_status, array( 'draft', 'pending' ), true ) && current_user_can( 'edit_post', $report_id );
	}
}
