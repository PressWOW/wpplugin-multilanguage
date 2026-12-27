<?php
/**
 * Linked-mode registration opt-in hook adapter.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Modes\Linked;

use Closure;
use PressWOW\MultiLanguage\Modes\Configuration\Type_Registry;
use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Modes\Configuration\Taxonomy_Registry;

/** Materializes code registration opt-ins after WordPress registration. */
final class Registration_Opt_In_Activator implements Hookable {

	private Closure $has_active_default;

	/** @param callable(): bool $has_active_default Active default reader. */
	public function __construct(
		private Content_Mode_Registry $modes,
		private Type_Registry $post_types,
		private Taxonomy_Registry $taxonomies,
		private Linked_Mode_Transitioner $transitions,
		callable $has_active_default
	) {
		$this->has_active_default = Closure::fromCallable( $has_active_default );
	}

	public function register_hooks(): void {
		add_action( 'init', array( $this, 'synchronize' ), 100 );
	}

	public function synchronize(): void {
		if ( ! ( $this->has_active_default )() ) {
			return;
		}

		foreach ( $this->post_types->registration_opt_ins() as $post_type ) {
			if ( null === $this->modes->post_mode( $post_type ) && $this->post_types->can_enable( $post_type ) ) {
				$this->transitions->activate( Linked_Object_Type::post_type( $post_type ) );
			}
		}

		foreach ( $this->taxonomies->registration_opt_ins() as $taxonomy ) {
			if ( null === $this->modes->taxonomy_mode( $taxonomy ) ) {
				$this->transitions->activate( Linked_Object_Type::taxonomy( $taxonomy ), true );
			}
		}
	}
}
