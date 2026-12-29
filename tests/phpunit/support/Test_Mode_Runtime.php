<?php
/**
 * Test-only bundle pairing Content_Mode_Registry with Test_Linked_Mode_Runtime.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;

/** Pairs Content_Mode_Registry and linked-mode transition helpers for integration tests. */
final class Test_Mode_Runtime {

	public function __construct(
		public readonly Content_Mode_Registry $modes,
		public readonly Test_Linked_Mode_Runtime $activator
	) {}
}
