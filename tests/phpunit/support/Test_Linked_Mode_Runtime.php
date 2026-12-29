<?php
/**
 * Test-only bundle wrapping linked-mode transition and backfill collaborators.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Modes\Content_Mode;
use PressWOW\MultiLanguage\Modes\Linked\Backfill_Coordination_Repository;
use PressWOW\MultiLanguage\Modes\Linked\Linked_Backfill_Coordinator;
use PressWOW\MultiLanguage\Modes\Linked\Linked_Mode_Transitioner;
use PressWOW\MultiLanguage\Modes\Linked\Linked_Object_Type;

/** Wraps linked-mode transition, coordination, and backfill services for tests. */
final class Test_Linked_Mode_Runtime {

	public function __construct(
		private Linked_Mode_Transitioner $transitions,
		private Backfill_Coordination_Repository $coordination,
		private Linked_Backfill_Coordinator $backfills
	) {}

	public function transition_post_type( string $post_type, ?Content_Mode $mode ): void {
		$this->transitions->transition( Linked_Object_Type::post_type( $post_type ), $mode );
	}

	public function transition_taxonomy( string $taxonomy, ?Content_Mode $mode ): void {
		$this->transitions->transition( Linked_Object_Type::taxonomy( $taxonomy ), $mode );
	}

	public function activate_post_type( string $post_type, bool $internal = false ): string {
		return $this->transitions->activate( Linked_Object_Type::post_type( $post_type ), $internal );
	}

	public function activate_taxonomy( string $taxonomy, bool $opt_in = false ): string {
		return $this->transitions->activate( Linked_Object_Type::taxonomy( $taxonomy ), $opt_in );
	}

	public function leave_post_type( string $post_type, ?Content_Mode $mode ): void {
		$this->transitions->leave( Linked_Object_Type::post_type( $post_type ), $mode );
	}

	public function leave_taxonomy( string $taxonomy, ?Content_Mode $mode ): void {
		$this->transitions->leave( Linked_Object_Type::taxonomy( $taxonomy ), $mode );
	}

	public function is_internal_gutenberg_type( string $post_type ): bool {
		return $this->coordination->is_internal_gutenberg_type( $post_type );
	}

	public function is_backfilling_post_type( string $post_type ): bool {
		return $this->coordination->is_backfilling( Linked_Object_Type::post_type( $post_type ) );
	}

	public function is_backfilling_taxonomy( string $taxonomy ): bool {
		return $this->coordination->is_backfilling( Linked_Object_Type::taxonomy( $taxonomy ) );
	}

	public function backfill_job_id( string $type, string $kind = 'post' ): string {
		return $this->coordination->job_id( $this->object_type( $kind, $type ) );
	}

	public function generation( string $type, string $kind = 'post' ): string {
		return $this->coordination->generation( $this->object_type( $kind, $type ) );
	}

	public function synchronize_registration_opt_ins(): void {
		$this->transitions->synchronize_registration_opt_ins();
	}

	public function transitioner(): Linked_Mode_Transitioner {
		return $this->transitions;
	}

	public function coordination_repository(): Backfill_Coordination_Repository {
		return $this->coordination;
	}

	public function backfill_coordinator(): Linked_Backfill_Coordinator {
		return $this->backfills;
	}

	private function object_type( string $kind, string $type ): Linked_Object_Type {
		return 'term' === $kind ? Linked_Object_Type::taxonomy( $type ) : Linked_Object_Type::post_type( $type );
	}
}
