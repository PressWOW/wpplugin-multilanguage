<?php
/**
 * WordPress auto-draft promotion for editor mutations.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Editor;

use Closure;
use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;

/** Allows Gutenberg to persist a pristine linked post as an untitled draft. */
final class Auto_Draft_Promotion implements Hookable {

	private Closure $is_rest_request;

	public function __construct( private Content_Mode_Registry $modes, ?Closure $is_rest_request = null ) {
		$this->is_rest_request = $is_rest_request ?? static fn(): bool => function_exists( 'wp_is_serving_rest_request' ) && wp_is_serving_rest_request();
	}

	public function register_hooks(): void {
		add_filter( 'wp_insert_post_empty_content', array( $this, 'allow_pristine_promotion' ), 10, 2 );
	}

	/**
	 * Permit only the REST update that turns an existing linked auto-draft into
	 * WordPress's canonical durable, untitled draft.
	 */
	public function allow_pristine_promotion( mixed $maybe_empty, mixed $postarr = array() ): mixed {
		if ( ! $maybe_empty || ! is_array( $postarr ) || ! ( $this->is_rest_request )() ) {
			return $maybe_empty;
		}

		$post_id = absint( $postarr['ID'] ?? 0 );
		$post    = $post_id > 0 ? get_post( $post_id ) : null;
		if (
			! $post instanceof \WP_Post
			|| 'auto-draft' !== $post->post_status
			|| 'draft' !== ( $postarr['post_status'] ?? '' )
			|| ( $postarr['post_type'] ?? '' ) !== $post->post_type
			|| ! $this->modes->is_linked_post_type( $post->post_type )
			|| ! current_user_can( 'edit_post', $post_id )
		) {
			return $maybe_empty;
		}

		return false;
	}
}
