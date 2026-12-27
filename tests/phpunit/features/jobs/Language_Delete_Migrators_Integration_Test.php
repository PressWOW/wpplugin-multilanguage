<?php
/**
 * Language-deletion object migrator integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Jobs\Language_Delete_Migrator;

/**
 * Verifies the object-level migration and slug allocation used by the language-deletion job.
 */
final class Language_Delete_Migrators_Integration_Test extends WP_UnitTestCase {

	public function test_slug_allocator_resolves_post_and_term_route_collisions(): void {
		global $wpdb;

		$post_source = self::factory()->post->create( array( 'post_name' => 'migrated-route' ) );
		$post_target = self::factory()->post->create( array( 'post_name' => 'migrated-route' ) );
		$wpdb->update(
			$wpdb->posts,
			array(
				'language'  => 'fr',
				'post_name' => 'migrated-route',
			),
			array( 'ID' => $post_source )
		);
		$wpdb->update(
			$wpdb->posts,
			array(
				'language'  => 'en',
				'post_name' => 'migrated-route',
			),
			array( 'ID' => $post_target )
		);

		$term_source = self::factory()->term->create_and_get(
			array(
				'taxonomy' => 'category',
				'slug'     => 'migrated-term',
			)
		);
		$term_target = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$wpdb->update(
			$wpdb->terms,
			array(
				'language' => 'fr',
				'slug'     => 'migrated-term',
			),
			array( 'term_id' => $term_source->term_id )
		);
		$wpdb->update(
			$wpdb->terms,
			array(
				'language' => 'en',
				'slug'     => 'migrated-term',
			),
			array( 'term_id' => $term_target->term_id )
		);

		$migrator = new Language_Delete_Migrator( $wpdb );

		self::assertTrue( $migrator->allocate_post_slug( $post_source, 'en' ) );
		self::assertTrue( $migrator->allocate_term_slug( $term_source->term_id, 'en' ) );
		self::assertSame( 'migrated-route-2', $wpdb->get_var( $wpdb->prepare( 'SELECT post_name FROM %i WHERE ID = %d', $wpdb->posts, $post_source ) ) );
		self::assertSame( 'migrated-term-2', $wpdb->get_var( $wpdb->prepare( 'SELECT slug FROM %i WHERE term_id = %d', $wpdb->terms, $term_source->term_id ) ) );
	}

	public function test_post_and_term_migrators_detach_occupied_group_slots_and_reassign_core_rows(): void {
		global $wpdb;

		$post_source = self::factory()->post->create();
		$post_target = self::factory()->post->create();
		$post_group  = wp_generate_uuid4();
		foreach ( array(
			$post_source => 'fr',
			$post_target => 'en',
		) as $post_id => $language ) {
			$wpdb->update( $wpdb->posts, array( 'language' => $language ), array( 'ID' => $post_id ) );
			$wpdb->insert(
				$wpdb->prefix . 'pwmlang_post_translations',
				array(
					'group_id'   => $post_group,
					'post_id'    => $post_id,
					'language'   => $language,
					'created_at' => current_time( 'mysql', true ),
				)
			);
		}

		$term_source = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$term_target = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$term_group  = wp_generate_uuid4();
		foreach ( array( array( $term_source, 'fr' ), array( $term_target, 'en' ) ) as list( $term, $language ) ) {
			$wpdb->update( $wpdb->terms, array( 'language' => $language ), array( 'term_id' => $term->term_id ) );
			$wpdb->insert(
				$wpdb->prefix . 'pwmlang_term_translations',
				array(
					'group_id'         => $term_group,
					'term_taxonomy_id' => $term->term_taxonomy_id,
					'term_id'          => $term->term_id,
					'taxonomy'         => 'category',
					'language'         => $language,
					'created_at'       => current_time( 'mysql', true ),
				)
			);
		}

		$migrator = new Language_Delete_Migrator( $wpdb );

		self::assertTrue( $migrator->migrate_post( $post_source, 'fr', 'en' ) );
		self::assertTrue( $migrator->migrate_term( $term_source->term_id, 'fr', 'en' ) );
		self::assertTrue( $migrator->migrate_post( $post_source, 'fr', 'en' ) );
		self::assertTrue( $migrator->migrate_term( $term_source->term_id, 'fr', 'en' ) );
		self::assertSame( 'en', $wpdb->get_var( $wpdb->prepare( 'SELECT language FROM %i WHERE ID = %d', $wpdb->posts, $post_source ) ) );
		self::assertSame( 'en', $wpdb->get_var( $wpdb->prepare( 'SELECT language FROM %i WHERE term_id = %d', $wpdb->terms, $term_source->term_id ) ) );
		self::assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE post_id = %d', $wpdb->prefix . 'pwmlang_post_translations', $post_source ) ) );
		self::assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE term_id = %d', $wpdb->prefix . 'pwmlang_term_translations', $term_source->term_id ) ) );
	}

	public function test_comment_migrator_is_repeat_safe(): void {
		global $wpdb;

		$post_id    = self::factory()->post->create();
		$comment_id = self::factory()->comment->create( array( 'comment_post_ID' => $post_id ) );
		$wpdb->update( $wpdb->comments, array( 'language' => 'fr' ), array( 'comment_ID' => $comment_id ) );
		$migrator = new Language_Delete_Migrator( $wpdb );

		self::assertTrue( $migrator->migrate_comment( $comment_id, 'fr', 'en' ) );
		self::assertTrue( $migrator->migrate_comment( $comment_id, 'fr', 'en' ) );
		self::assertSame( 'en', $wpdb->get_var( $wpdb->prepare( 'SELECT language FROM %i WHERE comment_ID = %d', $wpdb->comments, $comment_id ) ) );
	}
}
