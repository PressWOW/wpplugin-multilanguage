<?php
/**
 * Comment language query integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Context\{Language_Context, Query_Guard};
use PressWOW\MultiLanguage\Query\Comment_Query_Filter;

require_once __DIR__ . '/Query_Test_Case.php';

final class Comment_Query_Integration_Test extends PWMLANG_Query_Test_Case {

	private Comment_Query_Filter $filter;

	public function set_up(): void {
		parent::set_up();
		remove_all_actions( 'pre_get_comments' );
		remove_all_filters( 'comments_clauses' );
		$this->filter = new Comment_Query_Filter( $this->query_context( new Language_Context( 'en', false, 'default' ) ), new Query_Guard(), $GLOBALS['wpdb'], Test_Service_Factory::modes() );
		$this->filter->register_hooks();
	}

	/** @dataProvider comment_query_cases */
	public function test_comment_query_visibility_and_cache_domains( array $languages, ?string $setup, mixed $language, ?string $cache_domain, array $expected_keys, ?string $domain_match ): void {
		if ( 'unconfigured' === $setup ) {
			delete_option( 'pwmlang_settings' );
		}
		$seeded = $this->seed_comments( self::factory()->post->create(), $languages );
		if ( in_array( $setup, array( 'subscriber', 'editor' ), true ) ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => $setup ) ) );
			set_current_screen( 'edit-comments.php' );
		}

		$args                   = ( null !== $language ? array( 'language' => $language ) : array() ) + ( null !== $cache_domain ? array( 'cache_domain' => $cache_domain ) : array() );
		list( $result, $query ) = $this->comment_query( $args );

		self::assertSameSets( array_map( static fn( string $k ): int => $seeded[ $k ], $expected_keys ), $result );
		if ( null !== $domain_match && str_starts_with( $domain_match, ':' ) ) {
			self::assertStringContainsString( $domain_match, $query->query_vars['cache_domain'] );
		} elseif ( null !== $domain_match ) {
			self::assertStringStartsWith( $domain_match, $query->query_vars['cache_domain'] );
		}
	}

	/** @return array<string, array{array<int, ?string>, ?string, mixed, ?string, array<int, string>, ?string}> */
	public static function comment_query_cases(): array {
		return array(
			'empty activation unfiltered'       => array( array( 'en', 'de' ), 'unconfigured', null, null, array( 'en', 'de' ), 'core:pwmlang:all:public:types:' ),
			'default includes unassigned null'  => array( array( 'en', 'de', null ), null, 'en', null, array( 'en', '' ), 'core:pwmlang:en:public:types:' ),
			'non-default excludes null'         => array( array( 'en', 'de', null ), null, 'de', null, array( 'de' ), null ),
			'subscriber all denied with domain' => array( array( 'en', 'de' ), 'subscriber', 'all', 'presswow-seo', array( 'en' ), 'presswow-seo:pwmlang:en:public:types:' ),
			'frontend all stays default'        => array( array( 'en', 'fr' ), null, 'all', null, array( 'en' ), null ),
			'frontend inactive empty'           => array( array( 'en', 'fr' ), null, 'fr', null, array(), null ),
			'admin editor all bypasses'         => array( array( 'en', 'fr' ), 'editor', 'all', null, array( 'en', 'fr' ), 'core:pwmlang:all:admin:types:' ),
			'admin editor inactive allowed'     => array( array( 'en', 'fr' ), 'editor', 'fr', null, array( 'fr' ), null ),
			'invalid code fails closed'         => array( array( 'en', 'de' ), null, 'zz', null, array(), ':pwmlang:invalid:' ),
			'invalid syntax fails closed'       => array( array( 'en', 'de' ), null, 'e!', null, array(), ':pwmlang:invalid:' ),
			'invalid array fails closed'        => array( array( 'en', 'de' ), null, array( 'en' ), null, array(), ':pwmlang:invalid:' ),
		);
	}

	public function test_invalid_feed_language_and_canonical_alias_resolution(): void {
		$query                         = new WP_Query();
		$query->query_vars['language'] = 'zz';
		self::assertStringContainsString( '1 = 0', $this->filter->filter_feed_where( 'WHERE 1 = 1', $query ) );

		Test_Service_Factory::languages()->mutations->plan_code_change( 'de', 'it', 'comment-query-alias' );
		$seeded = $this->seed_comments( self::factory()->post->create(), array( 'de', 'it' ) );
		self::assertSameSets( array_values( $seeded ), $this->comment_query( array( 'language' => 'it' ) )[0] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		set_current_screen( 'edit-comments.php' );
		self::assertSameSets( array_values( $seeded ), $this->comment_query( array( 'language' => 'all' ) )[0] );
	}

	public function test_comment_query_plan_uses_language_composite_index(): void {
		$post   = self::factory()->post->create();
		$seeded = $this->seed_comments( $post, array( 'en', 'de' ), array( 'comment_approved' => '1' ) );
		wp_cache_flush();

		list( $ids, $query ) = $this->comment_query(
			array(
				'post_id'  => $post,
				'language' => 'de',
				'status'   => 'approve',
				'number'   => 10,
			)
		);
		self::assertSame( array( $seeded['de'] ), $ids );
		self::assertNotSame( '', trim( $query->request ) );
		self::assertStringNotContainsString( 'force index', strtolower( $query->request ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Explains the real WP_Comment_Query SQL generated above.
		$plan = $GLOBALS['wpdb']->get_row( 'EXPLAIN ' . $query->request, ARRAY_A );
		self::assertIsArray( $plan );
		self::assertStringContainsString( 'pwmlang_language_approved_date', (string) ( $plan['possible_keys'] ?? '' ) );
	}

	public function test_mode_change_between_prepare_and_sql_uses_one_snapshot_without_cache_leakage(): void {
		$seeded   = $this->seed_comments( self::factory()->post->create(), array( 'en', 'de' ) );
		$set_mode = static function ( string $mode ): void {
			$settings                            = get_option( 'pwmlang_settings', array() );
			$settings['post_type_modes']['post'] = $mode;
			update_option( 'pwmlang_settings', $settings, false );
		};

		list( $linked_ids, $linked_query )         = $this->with_filter( 'pre_get_comments', static fn() => $set_mode( 'integrated' ), fn(): array => $this->comment_query( array( 'language' => 'en' ) ), 2 );
		list( $integrated_ids, $integrated_query ) = $this->comment_query( array( 'language' => 'en' ) );
		self::assertSame( array( $seeded['en'] ), $linked_ids );
		self::assertSameSets( array_values( $seeded ), $integrated_ids );
		self::assertNotSame( $linked_query->query_vars['cache_domain'], $integrated_query->query_vars['cache_domain'] );

		$set_mode( 'linked' );
		self::assertSame( array( $seeded['en'] ), $this->comment_query( array( 'language' => 'en' ) )[0] );
	}

	/** @return array<string, int> */
	private function seed_comments( int $post_id, array $languages, array $extra = array() ): array {
		$ids = array();
		foreach ( $languages as $language ) {
			$id = self::factory()->comment->create( array_merge( array( 'comment_post_ID' => $post_id ), $extra ) );
			$this->set_comment_language( $id, $language );
			$ids[ (string) $language ] = $id;
		}
		return $ids;
	}

	/** @return array{array<int, int>, WP_Comment_Query} */
	private function comment_query( array $args ): array {
		$query = new WP_Comment_Query();
		return array( (array) $query->query( array_merge( array( 'fields' => 'ids' ), $args ) ), $query );
	}
}
