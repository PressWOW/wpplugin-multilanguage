<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Modes\Integrated;

use WP_Query;

final class Projection_Context {

	private const LIFECYCLE_HOOKS = '|content_save_pre|title_save_pre|excerpt_save_pre|wp_insert_post_data|pre_post_update|wp_insert_post|wp_after_insert_post|save_post|edit_attachment|post_updated|transition_post_status|before_delete_post|delete_post|pre_insert_term|wp_insert_term_data|wp_update_term_data|created_term|edited_term|delete_term|';

	public function is_frontend(): bool {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || wp_installing() || wp_is_rest_endpoint() || wp_is_serving_rest_request() || ( defined( 'WP_CLI' ) && WP_CLI ) || ( defined( 'WP_IMPORTING' ) && WP_IMPORTING ) || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) ) {
			return false;
		}
		$query      = $GLOBALS['wp_query'] ?? null;
		$rest_route = $query instanceof WP_Query ? $query->get( 'rest_route', '' ) : '';
		if ( is_string( $rest_route ) && '' !== trim( $rest_route ) ) {
			return false;
		}
		global $wp_current_filter;
		if ( ! is_array( $wp_current_filter ) ) {
			return true;
		}
		return ! array_any( $wp_current_filter, static fn( mixed $current ): bool => is_string( $current ) && ( ( ! str_contains( $current, '|' ) && str_contains( self::LIFECYCLE_HOOKS, '|' . $current . '|' ) ) || 1 === preg_match( '/^(?:save_post|created|edited|delete)_[a-z0-9_-]+$/D', $current ) ) );
	}
}
