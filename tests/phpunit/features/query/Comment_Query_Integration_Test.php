<?php
/**
 * Comment language query integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Context\Language_Context;
use PressWOW\MultiLanguage\Context\Query_Guard;
use PressWOW\MultiLanguage\Query\Comment_Query_Filter;

require_once __DIR__ . '/Query_Test_Case.php';

/**
 * Verifies global comment query isolation and cache domains.
 */
final class Comment_Query_Integration_Test extends PWMLANG_Query_Test_Case {
	private Comment_Query_Filter $filter;

	public function set_up(): void {
		parent::set_up();
		remove_all_actions( 'pre_get_comments' );
		remove_all_filters( 'comments_clauses' );
		$this->filter = new Comment_Query_Filter(
			$this->query_context( new Language_Context( 'en', false, 'default' ) ),
			new Query_Guard(),
			$GLOBALS['wpdb'],
			Test_Service_Factory::modes()
		);
		$this->filter->register_hooks();
	}

	public function test_empty_activation_does_not_filter_comments(): void {
		delete_option( 'pwmlang_settings' );
		$post  = self::factory()->post->create();
		$first = self::factory()->comment->create( array( 'comment_post_ID' => $post ) );
		$last  = self::factory()->comment->create( array( 'comment_post_ID' => $post ) );
		$this->set_comment_language( $first, 'en' );
		$this->set_comment_language( $last, 'de' );

		$query = new WP_Comment_Query();
		self::assertSameSets( array( $first, $last ), $query->query( array( 'fields' => 'ids' ) ) );
		self::assertStringStartsWith( 'core:pwmlang:all:public:types:', $query->query_vars['cache_domain'] );
	}

	public function test_comments_follow_language_and_default_reads_include_unassigned_rows(): void {
		$post = self::factory()->post->create();
		$en   = self::factory()->comment->create( array( 'comment_post_ID' => $post ) );
		$de   = self::factory()->comment->create( array( 'comment_post_ID' => $post ) );
		$null = self::factory()->comment->create( array( 'comment_post_ID' => $post ) );
		$this->set_comment_language( $en, 'en' );
		$this->set_comment_language( $de, 'de' );
		$this->set_comment_language( $null, null );

		$query = new WP_Comment_Query();
		self::assertSameSets(
			array( $en, $null ),
			$query->query(
				array(
					'language' => 'en',
					'fields'   => 'ids',
				)
			)
		);
		self::assertStringStartsWith( 'core:pwmlang:en:public:types:', $query->query_vars['cache_domain'] );
		self::assertSame(
			array( $de ),
			( new WP_Comment_Query() )->query(
				array(
					'language' => 'de',
					'fields'   => 'ids',
				)
			)
		);
	}

	public function test_comment_cache_domain_is_derived_and_all_requires_comment_moderation(): void {
		$post = self::factory()->post->create();
		$en   = self::factory()->comment->create( array( 'comment_post_ID' => $post ) );
		$de   = self::factory()->comment->create( array( 'comment_post_ID' => $post ) );
		$this->set_comment_language( $en, 'en' );
		$this->set_comment_language( $de, 'de' );

		$subscriber = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $subscriber );
		set_current_screen( 'edit-comments.php' );
		$query  = new WP_Comment_Query();
		$result = $query->query(
			array(
				'language'     => 'all',
				'fields'       => 'ids',
				'cache_domain' => 'presswow-seo',
			)
		);
		self::assertContains( $en, $result );
		self::assertNotContains( $de, $result );
		self::assertStringStartsWith( 'presswow-seo:pwmlang:en:public:types:', $query->query_vars['cache_domain'] );
	}

	public function test_comment_all_and_inactive_contexts_follow_the_same_boundary_rules(): void {
		$post = self::factory()->post->create();
		$en   = self::factory()->comment->create( array( 'comment_post_ID' => $post ) );
		$fr   = self::factory()->comment->create( array( 'comment_post_ID' => $post ) );
		$this->set_comment_language( $en, 'en' );
		$this->set_comment_language( $fr, 'fr' );

		$frontend_all = ( new WP_Comment_Query() )->query(
			array(
				'language' => 'all',
				'fields'   => 'ids',
			)
		);
		self::assertContains( $en, $frontend_all );
		self::assertNotContains( $fr, $frontend_all );
		self::assertEmpty(
			( new WP_Comment_Query() )->query(
				array(
					'language' => 'fr',
					'fields'   => 'ids',
				)
			)
		);

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		set_current_screen( 'edit-comments.php' );
		$query = new WP_Comment_Query();
		$all   = $query->query(
			array(
				'language' => 'all',
				'fields'   => 'ids',
			)
		);
		self::assertContains( $en, $all );
		self::assertContains( $fr, $all );
		self::assertStringStartsWith( 'core:pwmlang:all:admin:types:', $query->query_vars['cache_domain'] );
		self::assertContains(
			$fr,
			( new WP_Comment_Query() )->query(
				array(
					'language' => 'fr',
					'fields'   => 'ids',
				)
			)
		);
	}

	public function test_invalid_explicit_comment_languages_fail_closed_instead_of_becoming_all_languages(): void {
		$post = self::factory()->post->create();
		$en   = self::factory()->comment->create( array( 'comment_post_ID' => $post ) );
		$de   = self::factory()->comment->create( array( 'comment_post_ID' => $post ) );
		$this->set_comment_language( $en, 'en' );
		$this->set_comment_language( $de, 'de' );

		foreach ( array( 'zz', 'e!', array( 'en' ) ) as $invalid ) {
			$query = new WP_Comment_Query();
			self::assertSame(
				array(),
				$query->query(
					array(
						'language' => $invalid,
						'fields'   => 'ids',
					)
				),
				'Invalid explicit comment language broadened visibility: ' . wp_json_encode( $invalid )
			);
			self::assertStringContainsString( ':pwmlang:invalid:', $query->query_vars['cache_domain'] );
		}
	}

	public function test_invalid_explicit_comment_feed_language_adds_a_deny_predicate(): void {
		$query                         = new WP_Query();
		$query->query_vars['language'] = 'zz';

		self::assertStringContainsString( '1 = 0', $this->filter->filter_feed_where( 'WHERE 1 = 1', $query ) );
	}

	public function test_comment_language_aliases_share_canonical_storage_while_authorized_all_remains_explicit(): void {
		$languages = Test_Service_Factory::languages();
		$post      = self::factory()->post->create();
		$canonical = self::factory()->comment->create( array( 'comment_post_ID' => $post ) );
		$alias     = self::factory()->comment->create( array( 'comment_post_ID' => $post ) );
		$languages->plan_code_change( 'de', 'it', 'comment-query-alias' );
		$this->set_comment_language( $canonical, 'de' );
		$this->set_comment_language( $alias, 'it' );

		self::assertSameSets(
			array( $canonical, $alias ),
			( new WP_Comment_Query() )->query(
				array(
					'language' => 'it',
					'fields'   => 'ids',
				)
			)
		);

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		set_current_screen( 'edit-comments.php' );
		self::assertSameSets(
			array( $canonical, $alias ),
			( new WP_Comment_Query() )->query(
				array(
					'language' => 'all',
					'fields'   => 'ids',
				)
			)
		);
	}

	public function test_comment_query_plan_uses_language_composite_index(): void {
		global $wpdb;
		$sql = $wpdb->prepare(
			'EXPLAIN SELECT comment_ID FROM %i WHERE language = %s AND comment_approved = %s ORDER BY comment_date_gmt DESC, comment_ID DESC LIMIT 10',
			$wpdb->comments,
			'en',
			'1'
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$plan = $wpdb->get_row( $sql, ARRAY_A );
		self::assertStringContainsString( 'pwmlang_language_approved_date', (string) $plan['key'] );
	}

	public function test_mode_change_between_prepare_and_sql_uses_one_snapshot_without_cache_leakage(): void {
		$post = self::factory()->post->create();
		$en   = self::factory()->comment->create( array( 'comment_post_ID' => $post ) );
		$de   = self::factory()->comment->create( array( 'comment_post_ID' => $post ) );
		$this->set_comment_language( $en, 'en' );
		$this->set_comment_language( $de, 'de' );

		$interleave = static function (): void {
			$settings                            = get_option( 'pwmlang_settings', array() );
			$settings['post_type_modes']['post'] = 'integrated';
			update_option( 'pwmlang_settings', $settings, false );
		};
		add_action( 'pre_get_comments', $interleave, 2 );
		try {
			$linked_query = new WP_Comment_Query();
			$linked_ids   = $linked_query->query(
				array(
					'language' => 'en',
					'fields'   => 'ids',
				)
			);
		} finally {
			remove_action( 'pre_get_comments', $interleave, 2 );
		}
		self::assertSame( array( $en ), $linked_ids );

		$integrated_query = new WP_Comment_Query();
		$integrated_ids   = $integrated_query->query(
			array(
				'language' => 'en',
				'fields'   => 'ids',
			)
		);
		self::assertSameSets( array( $en, $de ), $integrated_ids );
		self::assertNotSame(
			$linked_query->query_vars['cache_domain'],
			$integrated_query->query_vars['cache_domain']
		);

		$settings                            = get_option( 'pwmlang_settings', array() );
		$settings['post_type_modes']['post'] = 'linked';
		update_option( 'pwmlang_settings', $settings, false );
		$linked_again = ( new WP_Comment_Query() )->query(
			array(
				'language' => 'en',
				'fields'   => 'ids',
			)
		);
		self::assertSame( array( $en ), $linked_again );
	}
}
