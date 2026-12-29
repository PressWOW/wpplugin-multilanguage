<?php
/**
 * Pending post-language remapping store integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Content\Pending_Remapping_Migrator;

final class Pending_Remapping_Store_Integration_Test extends Integration_Test_Case {

	public function test_create_read_replace_and_delete_preserve_exact_state_semantics(): void {
		global $wpdb;
		$post_id = self::factory()->post->create();
		$store   = new Pending_Remapping_Migrator( $wpdb );
		$state   = array(
			'operation_id'  => wp_generate_uuid4(),
			'old_language'  => 'en',
			'new_language'  => 'fr',
			'terms_done'    => false,
			'comments_done' => false,
		);
		$store->create( $post_id, $state );
		self::assertSame( $state, $store->read( $post_id ) );

		$next = array_merge( $state, array( 'terms_done' => true ) );
		foreach ( array( array( array_merge( $state, array( 'old_language' => 'de' ) ), $next ), array( $state, array_merge( $next, array( 'operation_id' => wp_generate_uuid4() ) ) ) ) as $pair ) {
			self::assertFalse( $store->replace( $post_id, $pair[0], $pair[1] ) );
			self::assertSame( $state, $store->read( $post_id ) );
		}
		self::assertTrue( $store->replace( $post_id, $state, $next ) );
		self::assertSame( $next, $store->read( $post_id ) );
		self::assertFalse( $store->delete( $post_id, $state ) );
		self::assertSame( $next, $store->read( $post_id ) );
		self::assertTrue( $store->delete( $post_id, $next ) );
		self::assertNull( $store->read( $post_id ) );
	}

	public function test_read_treats_malformed_serialized_state_as_unavailable(): void {
		global $wpdb;
		$post_id = self::factory()->post->create();
		add_post_meta( $post_id, Pending_Remapping_Migrator::META_KEY, 'not-a-pending-state', true );
		self::assertNull( ( new Pending_Remapping_Migrator( $wpdb ) )->read( $post_id ) );
	}
}
