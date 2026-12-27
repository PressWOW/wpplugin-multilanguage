<?php
/**
 * WordPress hook adapter for field synchronization.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Sync;

use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use WP_Post;

/**
 * Registers synchronization entry points without coupling execution to hooks.
 */
final class Sync_Hooks implements Hookable {

	public function __construct(
		private Sync_Engine $engine,
		private Field_Registry $fields,
		private Content_Mode_Registry $modes
	) {}

	public function register_hooks(): void {
		add_action( 'save_post', array( $this, 'post_saved' ), 30, 3 );
		add_action( 'edited_term', array( $this, 'term_saved' ), 30, 3 );
	}

	public function post_saved( mixed $post_id, mixed $post = null, mixed $update = false ): void {
		if ( is_numeric( $post_id ) && $post instanceof WP_Post ) {
			$this->engine->post_saved( (int) $post_id, $post, (bool) $update );
		}
	}

	public function term_saved( mixed $term_id, mixed $term_taxonomy_id = 0, mixed $taxonomy = '' ): void {
		if ( is_numeric( $term_id ) && is_numeric( $term_taxonomy_id ) && is_string( $taxonomy ) ) {
			$this->engine->term_saved( (int) $term_id, (int) $term_taxonomy_id, $taxonomy );
		}
	}

	/**
	 * Synchronize one explicitly registered assignment after core finalization.
	 */
	public function post_taxonomy_assignment_changed(
		int $object_id,
		string $taxonomy
	): void {
		$post_type = get_post_type( $object_id );
		if ( ! is_string( $post_type ) || ! $this->modes->is_linked_post_type( $post_type ) ) {
			return;
		}

		$key   = 'taxonomy_assignment:' . $taxonomy;
		$field = $this->fields->post_fields( $post_type )[ $key ] ?? null;
		if ( ! $field instanceof Field_Definition || ! $field->link_default() ) {
			return;
		}

		$this->engine->post_taxonomy_assignment_changed( $object_id, $key );
	}
}
