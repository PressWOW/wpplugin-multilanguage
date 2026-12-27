<?php
/**
 * Content mode and linked object type value tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\MultiLanguage\Modes\Content_Mode;
use PressWOW\MultiLanguage\Modes\Linked\Linked_Object_Type;

final class Content_Mode_Test extends TestCase {

	public function test_values_are_explicit_and_stable(): void {
		self::assertSame( 'linked', Content_Mode::LINKED->value );
		self::assertSame( 'integrated', Content_Mode::INTEGRATED->value );
	}

	public function test_object_type_carries_kind_identifier_and_settings_section(): void {
		$post = Linked_Object_Type::post_type( 'attachment' );
		$term = Linked_Object_Type::taxonomy( 'category' );

		self::assertSame( 'post', $post->kind() );
		self::assertSame( 'attachment', $post->identifier() );
		self::assertSame( 'post_type_modes', $post->mode_section() );
		self::assertSame( 'term', $term->kind() );
		self::assertSame( 'category', $term->identifier() );
		self::assertSame( 'taxonomy_modes', $term->mode_section() );
	}

	public function test_object_type_rejects_noncanonical_identifiers(): void {
		$this->expectException( DomainException::class );

		Linked_Object_Type::post_type( 'Bad Type' );
	}
}
