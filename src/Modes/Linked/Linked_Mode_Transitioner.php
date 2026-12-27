<?php
/**
 * Typed linked-mode transitions.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Modes\Linked;

use Closure;
use DomainException;
use PressWOW\MultiLanguage\Modes\Configuration\Taxonomy_Registry;
use PressWOW\MultiLanguage\Modes\Configuration\Type_Registry;
use PressWOW\MultiLanguage\Modes\Content_Mode;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use RuntimeException;
use wpdb;

/** Owns the one transition algorithm and per-type lock shared by post types and taxonomies. */
final class Linked_Mode_Transitioner {

	private ?Closure $after_lock_acquire;

	public function __construct(
		private Content_Mode_Registry $modes,
		private Type_Registry $post_types,
		private Taxonomy_Registry $taxonomies,
		private wpdb $wpdb,
		private Linked_Backfill_Coordinator $backfills,
		?callable $after_lock_acquire = null
	) {
		$this->after_lock_acquire = null === $after_lock_acquire ? null : Closure::fromCallable( $after_lock_acquire );
	}

	public function transition( Linked_Object_Type $type, ?Content_Mode $next, bool $registration_opt_in = false ): void {
		if ( Content_Mode::LINKED === $next && ! $this->is_linked( $type ) ) {
			$this->activate( $type, $registration_opt_in );
			return;
		}
		if ( $this->is_linked( $type ) && Content_Mode::LINKED !== $next ) {
			$this->leave( $type, $next );
			return;
		}

		$this->set_mode( $type, $next );
	}

	public function assert_transition_allowed( Linked_Object_Type $type, ?Content_Mode $next, bool $registration_opt_in = false ): void {
		$this->assert_configurable( $type );
		if ( Content_Mode::LINKED === $next && ! $this->is_linked( $type ) ) {
			$this->assert_eligible( $type, $registration_opt_in );
			$this->backfills->assert_activation_ready();
		}
	}

	public function transition_is_needed( Linked_Object_Type $type, ?Content_Mode $next ): bool {
		$current = $type->is_post_type()
		? $this->modes->post_mode( $type->identifier() )
		: $this->modes->taxonomy_mode( $type->identifier() );

		return $current !== $next;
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
		$name  = 'pwmlang_type_' . md5( $this->wpdb->prefix . '|' . $type->kind() . '|' . $type->identifier() );
		$query = $this->wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, 5 );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		if ( 1 !== (int) $this->wpdb->get_var( $query ) ) {
			throw new RuntimeException( 'The multilingual content type is busy.' );
		}

		try {
			if ( null !== $this->after_lock_acquire ) {
				( $this->after_lock_acquire )( $type->kind(), $type->identifier() );
			}

			return $operation();
		} finally {
			$release = $this->wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
			$this->wpdb->get_var( $release );
		}
	}

	private function assert_eligible( Linked_Object_Type $type, bool $registration_opt_in ): void {
		if ( $type->is_post_type() ) {
			if ( ! $this->post_types->can_enable( $type->identifier(), $registration_opt_in ) ) {
				throw new DomainException( 'Multilingual translation editing requires a registered Gutenberg post type.' );
			}
			return;
		}

		if ( ! $this->taxonomies->can_enable( $type->identifier() ) && ! $registration_opt_in ) {
			throw new DomainException( 'The taxonomy is not available for multilingual editing.' );
		}
	}

	private function assert_configurable( Linked_Object_Type $type ): void {
		$configurable = $type->is_post_type()
		? $this->post_types->can_configure( $type->identifier() )
		: $this->taxonomies->can_configure( $type->identifier() );
		if ( ! $configurable ) {
			throw new DomainException( 'The content type is not available for multilingual configuration.' );
		}
	}

	private function is_linked( Linked_Object_Type $type ): bool {
		return $type->is_post_type()
		? $this->modes->is_linked_post_type( $type->identifier() )
		: $this->modes->is_linked_taxonomy( $type->identifier() );
	}

	private function set_mode( Linked_Object_Type $type, ?Content_Mode $mode ): void {
		if ( $type->is_post_type() ) {
			$this->modes->set_post_mode( $type->identifier(), $mode );
			return;
		}

		$this->modes->set_taxonomy_mode( $type->identifier(), $mode );
	}
}
