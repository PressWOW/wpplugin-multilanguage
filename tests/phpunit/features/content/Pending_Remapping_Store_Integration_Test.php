<?php
/**
 * Pending post-language remapping store integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Content\Pending_Remapping_Migrator;

/**
 * Verifies exact persistence semantics for retryable post-language remapping.
 */
final class Pending_Remapping_Store_Integration_Test extends WP_UnitTestCase {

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

		$wrong = $state;
		$wrong['old_language'] = 'de';
		$next                  = $state;
		$next['terms_done']    = true;
		self::assertFalse( $store->replace( $post_id, $wrong, $next ) );
		self::assertSame( $state, $store->read( $post_id ) );

		$different_operation                 = $next;
		$different_operation['operation_id'] = wp_generate_uuid4();
		self::assertFalse( $store->replace( $post_id, $state, $different_operation ) );
		self::assertSame( $state, $store->read( $post_id ) );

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
		$wpdb->insert(
			$wpdb->postmeta,
			array(
				'post_id'    => $post_id,
				'meta_key'   => Pending_Remapping_Migrator::META_KEY,
				'meta_value' => 'not-a-pending-state',
			)
		);

		self::assertNull( ( new Pending_Remapping_Migrator( $wpdb ) )->read( $post_id ) );
	}

	public function test_exact_row_replacement_can_recover_legacy_state_without_an_operation_id(): void {
		global $wpdb;

		$post_id = self::factory()->post->create();
		$state   = array(
			'old_language' => 'de',
			'new_language' => 'en',
		);
		$wpdb->insert(
			$wpdb->postmeta,
			array(
				'post_id'    => $post_id,
				'meta_key'   => Pending_Remapping_Migrator::META_KEY,
				'meta_value' => maybe_serialize( $state ),
			)
		);
		$meta_id              = (int) $wpdb->insert_id;
		$next                 = $state;
		$next['old_language'] = 'it';
		$store                = new Pending_Remapping_Migrator( $wpdb );

		self::assertTrue( $store->replace_row( $meta_id, $post_id, $state, $next ) );
		self::assertSame( $next, $store->read_row( $meta_id, $post_id ) );
	}
}
