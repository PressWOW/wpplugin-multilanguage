<?php
/**
 * Integrated frontend projection boundary.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Modes\Integrated;

/**
 * Allows projection only during public presentation.
 */
final class Projection_Context {

	/**
	 * Whether field values may be projected for the current request.
	 */
	public function is_frontend(): bool {
		if (
			is_admin()
			|| $this->is_rest_request()
			|| ( defined( 'WP_CLI' ) && WP_CLI )
			|| wp_doing_ajax()
			|| wp_doing_cron()
			|| ( defined( 'WP_IMPORTING' ) && WP_IMPORTING )
			|| ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST )
			|| wp_installing()
			|| $this->is_lifecycle_callback()
		) {
			return false;
		}

		return true;
	}

	/**
	 * Detect REST requests before and after core defines REST_REQUEST.
	 */
	private function is_rest_request(): bool {
		if ( function_exists( 'wp_is_rest_endpoint' ) && wp_is_rest_endpoint() ) {
			return true;
		}

		// WordPress before 6.5 has no internal REST-dispatch predicate.
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return true;
		}
		if ( function_exists( 'wp_is_serving_rest_request' ) && wp_is_serving_rest_request() ) {
			return true;
		}
		$query = $GLOBALS['wp_query'] ?? null;
		if ( ! $query instanceof \WP_Query ) {
			return false;
		}

		$rest_route = $query->get( 'rest_route', '' );

		return is_string( $rest_route ) && '' !== trim( $rest_route );
	}

	/**
	 * Whether the current callback belongs to validation or object lifecycle work.
	 */
	private function is_lifecycle_callback(): bool {
		$hooks = array(
			'content_save_pre',
			'title_save_pre',
			'excerpt_save_pre',
			'wp_insert_post_data',
			'pre_post_update',
			'wp_insert_post',
			'wp_after_insert_post',
			'save_post',
			'edit_attachment',
			'post_updated',
			'transition_post_status',
			'before_delete_post',
			'delete_post',
			'pre_insert_term',
			'wp_insert_term_data',
			'wp_update_term_data',
			'created_term',
			'edited_term',
			'delete_term',
		);

		foreach ( $hooks as $hook ) {
			if ( doing_filter( $hook ) ) {
				return true;
			}
		}

		global $wp_current_filter;
		if ( is_array( $wp_current_filter ) ) {
			foreach ( $wp_current_filter as $current ) {
				if (
					is_string( $current )
					&& 1 === preg_match( '/^(?:save_post_|created_|edited_|delete_)[a-z0-9_-]+$/D', $current )
				) {
					return true;
				}
			}
		}

		return false;
	}
}
