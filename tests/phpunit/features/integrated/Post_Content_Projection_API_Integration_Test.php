<?php
/**
 * Public raw post-content projection contract.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

final class Post_Content_Projection_API_Integration_Test extends WP_UnitTestCase {

	private const BLOCK_CONTENT = '<!-- wp:pwforms/textfield {"label":"[en]English field[/en][de]Deutsches Feld[/de]"} /-->[raw_probe]';

	private int $administrator_id;

	public function set_up(): void {
		parent::set_up();
		register_post_type(
			'pwml_private_record',
			array(
				'public'             => false,
				'publicly_queryable' => false,
				'show_ui'            => true,
				'show_in_rest'       => true,
				'supports'           => array( 'editor', 'multilanguage' ),
			)
		);
		register_post_type(
			'pwml_other_private',
			array(
				'public'             => false,
				'publicly_queryable' => false,
				'show_ui'            => true,
				'show_in_rest'       => true,
				'supports'           => array( 'editor', 'multilanguage' ),
			)
		);
		update_option(
			Test_Language_Runtime::OPTION,
			array(
				'languages'        => array(
					'en' => $this->language( 'en', 0, true ),
					'de' => $this->language( 'de', 1, true ),
					'fr' => $this->language( 'fr', 2, false ),
				),
				'default_language' => 'en',
				'post_type_modes'  => array(
					'post'                => 'integrated',
					'page'                => 'linked',
					'pwml_private_record' => 'integrated',
					'pwml_other_private'  => 'integrated',
				),
				'taxonomy_modes'   => array(),
			),
			false
		);
		wp_cache_flush();
		$this->administrator_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->administrator_id );
	}

	public function tear_down(): void {
		wp_set_current_user( 0 );
		delete_option( Test_Language_Runtime::OPTION );
		wp_cache_flush();
		unregister_post_type( 'pwml_private_record' );
		unregister_post_type( 'pwml_other_private' );
		parent::tear_down();
	}

	public function test_projects_raw_serialized_blocks_for_current_and_explicit_languages(): void {
		$post_id = $this->post( 'post', 'publish', self::BLOCK_CONTENT );

		$german  = pwmlang_with_language(
			'de',
			static fn(): string => pwmlang_get_projected_post_content( $post_id )
		);
		$english = pwmlang_with_language(
			'de',
			static fn(): string => pwmlang_get_projected_post_content( $post_id, 'en' )
		);

		self::assertSame( '<!-- wp:pwforms/textfield {"label":"Deutsches Feld"} /-->[raw_probe]', $german );
		self::assertSame( '<!-- wp:pwforms/textfield {"label":"English field"} /-->[raw_probe]', $english );
		$blocks = parse_blocks( $german );
		self::assertSame( 'pwforms/textfield', $blocks[0]['blockName'] );
		self::assertSame( 'Deutsches Feld', $blocks[0]['attrs']['label'] );
	}

	public function test_explicit_projection_is_nested_and_exception_safe(): void {
		$post_id = $this->post( 'post', 'publish', self::BLOCK_CONTENT );

		$result = pwmlang_with_language(
			'de',
			static function () use ( $post_id ): array {
				$before = pwmlang_get_projected_post_content( $post_id );
				try {
					pwmlang_with_language(
						'en',
						static function () use ( $post_id ): never {
							self::assertStringContainsString( 'English field', pwmlang_get_projected_post_content( $post_id ) );
							throw new RuntimeException( 'projection callback failed' );
						}
					);
				} catch ( RuntimeException $exception ) {
					self::assertSame( 'projection callback failed', $exception->getMessage() );
				}

				return array( $before, pwmlang_get_projected_post_content( $post_id ) );
			}
		);

		self::assertSame( $result[0], $result[1] );
		self::assertStringContainsString( 'Deutsches Feld', $result[1] );
	}

	public function test_rejects_invalid_inactive_missing_and_forbidden_posts_with_an_exact_empty_string(): void {
		$public_id  = $this->post( 'post', 'publish', self::BLOCK_CONTENT );
		$private_id = $this->post( 'post', 'private', self::BLOCK_CONTENT );

		self::assertSame( '', pwmlang_get_projected_post_content( $public_id, 'DE' ) );
		self::assertSame( '', pwmlang_get_projected_post_content( $public_id, 'fr' ) );
		self::assertSame( '', pwmlang_get_projected_post_content( PHP_INT_MAX, 'de' ) );

		wp_set_current_user( 0 );
		self::assertSame( '', pwmlang_get_projected_post_content( $private_id, 'de' ) );
		wp_set_current_user( $this->administrator_id );
		self::assertStringContainsString( 'Deutsches Feld', pwmlang_get_projected_post_content( $private_id, 'de' ) );
	}

	public function test_linked_and_off_modes_return_the_exact_object_raw_content_without_translation(): void {
		$linked_content = '[en]Exact linked English[/en][de]Exact linked German[/de]';
		$off_content    = '[en]Exact off English[/en][de]Exact off German[/de]';
		$linked_id      = $this->post( 'page', 'publish', $linked_content );
		$off_id         = $this->post( 'attachment', 'publish', $off_content );

		self::assertTrue( pwmlang_set_post_language( $linked_id, 'en' ) );
		self::assertSame( $linked_content, pwmlang_get_projected_post_content( $linked_id, 'de' ) );
		self::assertSame( $off_content, pwmlang_get_projected_post_content( $off_id, 'de' ) );
	}

	public function test_does_not_run_the_content_filters_blocks_or_shortcodes(): void {
		$post_id = $this->post( 'post', 'publish', self::BLOCK_CONTENT );
		add_shortcode( 'raw_probe', static fn(): string => 'rendered shortcode' );
		$throw = static function (): never {
			throw new RuntimeException( 'the_content must not run' );
		};
		add_filter( 'the_content', $throw, PHP_INT_MAX );

		try {
			$content = pwmlang_get_projected_post_content( $post_id, 'de' );
		} finally {
			remove_filter( 'the_content', $throw, PHP_INT_MAX );
			remove_shortcode( 'raw_probe' );
		}

		self::assertSame( '<!-- wp:pwforms/textfield {"label":"Deutsches Feld"} /-->[raw_probe]', $content );
		self::assertStringNotContainsString( 'rendered shortcode', $content );
		self::assertStringNotContainsString( 'wp-block-', $content );
	}

	public function test_capability_filter_recursion_and_exceptions_fail_safely_without_leaking_state(): void {
		$post_id = $this->post( 'post', 'publish', self::BLOCK_CONTENT );
		$nested  = null;
		$recurse = static function ( array $caps, string $cap, int $user_id, array $args ) use ( $post_id, &$nested ): array {
			unset( $user_id );
			if ( 'edit_post' === $cap && (int) ( $args[0] ?? 0 ) === $post_id && null === $nested ) {
				$nested = pwmlang_get_projected_post_content( $post_id, 'de' );
			}

			return $caps;
		};
		add_filter( 'map_meta_cap', $recurse, 10, 4 );
		$content = pwmlang_get_projected_post_content( $post_id, 'de' );
		remove_filter( 'map_meta_cap', $recurse, 10 );

		self::assertSame( '', $nested );
		self::assertStringContainsString( 'Deutsches Feld', $content );

		$throw = static function (): never {
			throw new RuntimeException( 'capability filter failed' );
		};
		add_filter( 'map_meta_cap', $throw, PHP_INT_MAX, 4 );
		self::assertSame( '', pwmlang_get_projected_post_content( $post_id, 'de' ) );
		remove_filter( 'map_meta_cap', $throw, PHP_INT_MAX );

		self::assertStringContainsString( 'Deutsches Feld', pwmlang_get_projected_post_content( $post_id, 'de' ) );
	}

	public function test_consumer_authorization_can_expose_only_published_integrated_private_records(): void {
		$published_id = $this->post( 'pwml_private_record', 'publish', self::BLOCK_CONTENT );
		$draft_id     = $this->post( 'pwml_private_record', 'draft', self::BLOCK_CONTENT );
		$unrelated_id = $this->post( 'pwml_other_private', 'publish', self::BLOCK_CONTENT );
		wp_set_current_user( 0 );

		self::assertSame( '', pwmlang_get_projected_post_content( $published_id, 'de' ) );
		$authorize = static function ( bool $allowed, WP_Post $post, int $post_id, string $language ) use ( $published_id ): bool {
			return $allowed || (
				'pwml_private_record' === $post->post_type
				&& $published_id === $post_id
				&& 'de' === $language
			);
		};
		add_filter( 'pwmlang_can_read_projected_post_content', $authorize, 10, 4 );
		try {
			self::assertSame(
				'<!-- wp:pwforms/textfield {"label":"Deutsches Feld"} /-->[raw_probe]',
				pwmlang_get_projected_post_content( $published_id, 'de' )
			);
			self::assertSame( '', pwmlang_get_projected_post_content( $draft_id, 'de' ) );
			self::assertSame( '', pwmlang_get_projected_post_content( $unrelated_id, 'de' ) );
		} finally {
			remove_filter( 'pwmlang_can_read_projected_post_content', $authorize, 10 );
		}
	}

	public function test_consumer_authorization_false_invalid_throwing_and_recursive_callbacks_fail_closed(): void {
		$post_id   = $this->post( 'pwml_private_record', 'publish', self::BLOCK_CONTENT );
		$public_id = $this->post( 'post', 'publish', self::BLOCK_CONTENT );
		wp_set_current_user( 0 );

		$false = static fn(): bool => false;
		add_filter( 'pwmlang_can_read_projected_post_content', $false, 10, 4 );
		self::assertSame( '', pwmlang_get_projected_post_content( $public_id, 'de' ) );
		remove_filter( 'pwmlang_can_read_projected_post_content', $false, 10 );

		$invalid = static fn(): string => 'yes';
		add_filter( 'pwmlang_can_read_projected_post_content', $invalid, 10, 4 );
		self::assertSame( '', pwmlang_get_projected_post_content( $public_id, 'de' ) );
		remove_filter( 'pwmlang_can_read_projected_post_content', $invalid, 10 );

		$throw = static function (): never {
			throw new RuntimeException( 'authorization failed' );
		};
		add_filter( 'pwmlang_can_read_projected_post_content', $throw, 10, 4 );
		self::assertSame( '', pwmlang_get_projected_post_content( $public_id, 'de' ) );
		remove_filter( 'pwmlang_can_read_projected_post_content', $throw, 10 );

		$nested  = null;
		$recurse = static function ( bool $allowed, WP_Post $post ) use ( $post_id, &$nested ): bool {
			if ( null === $nested ) {
				$nested = pwmlang_get_projected_post_content( $post_id, 'de' );
			}

			return $allowed || 'pwml_private_record' === $post->post_type;
		};
		add_filter( 'pwmlang_can_read_projected_post_content', $recurse, 10, 4 );
		$content = pwmlang_get_projected_post_content( $post_id, 'de' );
		remove_filter( 'pwmlang_can_read_projected_post_content', $recurse, 10 );

		self::assertSame( '', $nested );
		self::assertStringContainsString( 'Deutsches Feld', $content );
	}

	public function test_consumer_authorization_does_not_run_for_an_unregistered_post_type(): void {
		$post_id = $this->post( 'pwml_missing_type', 'publish', self::BLOCK_CONTENT );
		$called  = false;
		$grant   = static function () use ( &$called ): bool {
			$called = true;

			return true;
		};
		add_filter( 'pwmlang_can_read_projected_post_content', $grant, 10, 4 );
		try {
			self::assertSame( '', pwmlang_get_projected_post_content( $post_id, 'de' ) );
		} finally {
			remove_filter( 'pwmlang_can_read_projected_post_content', $grant, 10 );
		}

		self::assertFalse( $called );
	}

	/** @return array<string,mixed> */
	private function language( string $code, int $position, bool $active ): array {
		return array(
			'code'        => $code,
			'locale'      => $code . '_' . strtoupper( $code ),
			'name'        => strtoupper( $code ),
			'native_name' => strtoupper( $code ),
			'direction'   => 'ltr',
			'position'    => $position,
			'active'      => $active,
			'flag'        => $code,
		);
	}

	private function post( string $post_type, string $status, string $content ): int {
		return self::factory()->post->create(
			array(
				'post_type'    => $post_type,
				'post_status'  => $status,
				'post_content' => $content,
			)
		);
	}
}
