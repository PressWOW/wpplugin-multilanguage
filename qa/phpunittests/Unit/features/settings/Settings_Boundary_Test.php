<?php
/**
 * Settings boundary contracts.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\MultiLanguage\REST\Settings_REST_Schema;
use PressWOW\MultiLanguage\Settings\Settings_Authorization;

final class Settings_Boundary_Test extends TestCase {

	public function test_authorization_rejects_direct_command_use_without_capability(): void {
		$this->expectException( DomainException::class );
		( new Settings_Authorization( static fn(): bool => false ) )->assert_allowed();
	}

	public function test_rest_schema_has_the_established_actions_and_response_shape(): void {
		$schema = new Settings_REST_Schema();
		$args   = $schema->mutation_args();

		self::assertSame(
			array( 'add_language', 'update_language', 'activate_language', 'set_default', 'reorder_languages', 'change_code', 'delete_language', 'set_post_type_mode', 'set_taxonomy_mode' ),
			$args['action']['enum']
		);
		self::assertSame(
			array( 'languages', 'default_language', 'post_type_modes', 'taxonomy_modes' ),
			$schema->item_schema()['required']
		);
	}
}
