<?php
/** @package PressWOW\MultiLanguage\Tests */

declare( strict_types=1 );

abstract class Integrated_Projection_Test_Case extends Integration_Test_Case {

	/** @var array<int, array{string, callable, int, int}> */
	private array $removed_projectors = array();

	public function tear_down(): void {
		$this->restore_registered_projectors();
		parent::tear_down();
	}

	/**
	 * @param class-string       $projector_class Projector class to detach.
	 * @param array<int, string> $hooks           Filter hook names.
	 */
	protected function remove_registered_projectors( string $projector_class, array $hooks ): void {
		global $wp_filter;

		foreach ( $hooks as $hook ) {
			foreach ( $wp_filter[ $hook ]->callbacks ?? array() as $priority => $callbacks ) {
				foreach ( $callbacks as $cb ) {
					$fn = $cb['function'] ?? null;
					if ( is_array( $fn ) && $fn[0] instanceof $projector_class ) {
						$this->removed_projectors[] = array( $hook, $fn, $priority, (int) ( $cb['accepted_args'] ?? 1 ) );
						remove_filter( $hook, $fn, $priority );
					}
				}
			}
		}
	}

	protected function restore_registered_projectors(): void {
		foreach ( $this->removed_projectors as $cb ) {
			add_filter( $cb[0], $cb[1], $cb[2], $cb[3] );
		}
		$this->removed_projectors = array();
	}
}
