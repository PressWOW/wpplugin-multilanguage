<?php
declare( strict_types=1 );

use PressWOW\MultiLanguage\Jobs\Language_Delete_Migrator;

final class Language_Delete_Migrators_Integration_Test extends Integration_Test_Case {

	public function test_slug_allocator_resolves_post_and_term_route_collisions(): void {
		global $wpdb;
		$post_source = $this->seed_slug_object( 'post', 'fr', 'migrated-route' );
		$this->seed_slug_object( 'post', 'en', 'migrated-route' );
		$term_source = $this->seed_slug_object( 'term', 'fr', 'migrated-term' );
		$this->seed_slug_object( 'term', 'en', 'migrated-term' );
		$migrator = new Language_Delete_Migrator( $wpdb );

		self::assertSame( array( true, true ), array( $migrator->allocate_post_slug( $post_source, 'en' ), $migrator->allocate_term_slug( $term_source, 'en' ) ) );
		self::assertSame( array( 'migrated-route-2', 'migrated-term-2' ), array( $this->db_val( $wpdb->posts, 'post_name', 'ID', $post_source ), $this->db_val( $wpdb->terms, 'slug', 'term_id', $term_source ) ) );
	}

	public function test_post_and_term_migrators_detach_occupied_group_slots_and_reassign_core_rows(): void {
		global $wpdb;
		$post_source = self::factory()->post->create();
		$post_target = self::factory()->post->create();
		$this->seed_post_group( array_combine( array( 'fr', 'en' ), array( $post_source, $post_target ) ) );

		$term_source = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$term_target = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		self::assertInstanceOf( WP_Term::class, $term_source );
		self::assertInstanceOf( WP_Term::class, $term_target );
		$this->seed_term_group( 'category', array_combine( array( 'fr', 'en' ), array( $term_source->term_id, $term_target->term_id ) ) );

		$migrator = new Language_Delete_Migrator( $wpdb );
		self::assertSame( array( true, true, true, true ), array( $migrator->migrate_post( $post_source, 'fr', 'en' ), $migrator->migrate_term( $term_source->term_id, 'fr', 'en' ), $migrator->migrate_post( $post_source, 'fr', 'en' ), $migrator->migrate_term( $term_source->term_id, 'fr', 'en' ) ) );
		self::assertSame(
			array( 'en', 'en', 0, 0 ),
			array(
				$this->db_val( $wpdb->posts, 'language', 'ID', $post_source ),
				$this->db_val( $wpdb->terms, 'language', 'term_id', $term_source->term_id ),
				(int) $this->db_val( $wpdb->prefix . 'pwmlang_post_translations', 'COUNT(*)', 'post_id', $post_source ),
				(int) $this->db_val( $wpdb->prefix . 'pwmlang_term_translations', 'COUNT(*)', 'term_id', $term_source->term_id ),
			)
		);
	}

	public function test_comment_migrator_is_repeat_safe(): void {
		global $wpdb;
		$comment_id = self::factory()->comment->create( array( 'comment_post_ID' => self::factory()->post->create() ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct comment language fixture setup.
		$wpdb->update( $wpdb->comments, array( 'language' => 'fr' ), array( 'comment_ID' => $comment_id ) );
		$migrator = new Language_Delete_Migrator( $wpdb );

		self::assertSame( array( true, true ), array( $migrator->migrate_comment( $comment_id, 'fr', 'en' ), $migrator->migrate_comment( $comment_id, 'fr', 'en' ) ) );
		self::assertSame( 'en', $this->db_val( $wpdb->comments, 'language', 'comment_ID', $comment_id ) );
	}

	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Direct test fixture and state helpers.
	private function seed_slug_object( string $kind, string $language, string $slug ): int {
		global $wpdb;
		if ( 'post' === $kind ) {
			$id = self::factory()->post->create( array( 'post_name' => $slug ) );
			$wpdb->update( $wpdb->posts, array_combine( array( 'language', 'post_name' ), array( $language, $slug ) ), array( 'ID' => $id ) );
			return $id;
		}
		$term = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		self::assertInstanceOf( WP_Term::class, $term );
		$wpdb->update( $wpdb->terms, array_combine( array( 'language', 'slug' ), array( $language, $slug ) ), array( 'term_id' => $term->term_id ) );
		return (int) $term->term_id;
	}

	private function db_val( string $table, string $column, string $id_col, int $id ): ?string {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( "SELECT {$column} FROM %i WHERE {$id_col} = %d", $table, $id ) );
	}
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
}
