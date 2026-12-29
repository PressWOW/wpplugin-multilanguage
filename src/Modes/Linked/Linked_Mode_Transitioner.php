<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Modes\Linked;

use Closure;
use DomainException;
use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Modes\Configuration\Taxonomy_Registry;
use PressWOW\MultiLanguage\Modes\Configuration\Type_Registry;
use PressWOW\MultiLanguage\Modes\Content_Mode;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use RuntimeException;
use wpdb;

final class Linked_Mode_Transitioner implements Hookable {

	private ?Closure $after_lock_acquire;

	public function __construct( private Content_Mode_Registry $modes, private Type_Registry $post_types, private Taxonomy_Registry $taxonomies, private wpdb $wpdb, private Linked_Backfill_Coordinator $backfills, ?callable $after_lock_acquire = null ) {
		$this->after_lock_acquire = null === $after_lock_acquire ? null : $after_lock_acquire( ... );
	}

	public function register_hooks(): void {
		add_action( 'init', array( $this, 'synchronize_registration_opt_ins' ), 100 );
	}

	public function synchronize_registration_opt_ins(): void {
		if ( ! $this->backfills->has_active_default() ) {
			return;
		}
		foreach ( $this->post_types->registration_opt_ins() as $post_type ) {
			if ( null === $this->modes->post_mode( $post_type ) && $this->post_types->can_enable( $post_type ) ) {
				$this->activate( Linked_Object_Type::post_type( $post_type ) );
			}
		}
		foreach ( $this->taxonomies->registration_opt_ins() as $taxonomy ) {
			if ( null === $this->modes->taxonomy_mode( $taxonomy ) ) {
				$this->activate( Linked_Object_Type::taxonomy( $taxonomy ), true );
			}
		}
	}

	public function transition( Linked_Object_Type $type, ?Content_Mode $next, bool $registration_opt_in = false ): void {
		$is_linked = Content_Mode::LINKED === $this->mode_of( $type );
		if ( Content_Mode::LINKED === $next && ! $is_linked ) {
			$this->activate( $type, $registration_opt_in );
		} elseif ( $is_linked && Content_Mode::LINKED !== $next ) {
			$this->leave( $type, $next );
		} elseif ( $type->is_post_type() ) {
			$this->modes->set_post_mode( $type->identifier(), $next );
		} else {
			$this->modes->set_taxonomy_mode( $type->identifier(), $next );
		}
	}

	public function assert_transition_allowed( Linked_Object_Type $type, ?Content_Mode $next, bool $registration_opt_in = false ): void {
		if ( ! ( $type->is_post_type() ? $this->post_types->can_configure( $type->identifier() ) : $this->taxonomies->can_configure( $type->identifier() ) ) ) {
			throw new DomainException( 'The content type is not available for multilingual configuration.' );
		}
		if ( Content_Mode::LINKED === $next && Content_Mode::LINKED !== $this->mode_of( $type ) ) {
			$this->assert_eligible( $type, $registration_opt_in );
			$this->backfills->assert_activation_ready();
		}
	}

	public function transition_is_needed( Linked_Object_Type $type, ?Content_Mode $next ): bool {
		return $this->mode_of( $type ) !== $next;
	}

	public function activate( Linked_Object_Type $type, bool $registration_opt_in = false ): string {
		return $this->with_type_lock(
			$type,
			function () use ( $type, $registration_opt_in ): string {
				$this->assert_eligible( $type, $registration_opt_in );
				return $this->backfills->activate( $type, $type->is_post_type() && $registration_opt_in );
			}
		);
	}

	public function leave( Linked_Object_Type $type, ?Content_Mode $next ): void {
		$this->with_type_lock(
			$type,
			function () use ( $type, $next ): void {
				$this->backfills->leave( $type, $next );
			}
		);
	}

	/**
	 * @template T
	 * @param callable(): T $operation Operation protected by the named lock.
	 * @return T
	 */
	private function with_type_lock( Linked_Object_Type $type, callable $operation ): mixed {
		$wpdb = $this->wpdb;
		$name = 'pwmlang_type_' . md5( $wpdb->prefix . '|' . $type->kind() . '|' . $type->identifier() );
		if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, 5 ) ) ) {
			throw new RuntimeException( 'The multilingual content type is busy.' );
		}
		try {
			if ( null !== $this->after_lock_acquire ) {
				( $this->after_lock_acquire )( $type->kind(), $type->identifier() );
			}
			return $operation();
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		}
	}

	private function assert_eligible( Linked_Object_Type $type, bool $registration_opt_in ): void {
		if ( $type->is_post_type() && ! $this->post_types->can_enable( $type->identifier(), $registration_opt_in ) ) {
			throw new DomainException( 'Multilingual translation editing requires a registered Gutenberg post type.' );
		}
		if ( ! $type->is_post_type() && ! $this->taxonomies->can_enable( $type->identifier() ) && ! $registration_opt_in ) {
			throw new DomainException( 'The taxonomy is not available for multilingual editing.' );
		}
	}

	private function mode_of( Linked_Object_Type $type ): ?Content_Mode {
		return $type->is_post_type() ? $this->modes->post_mode( $type->identifier() ) : $this->modes->taxonomy_mode( $type->identifier() );
	}
}
