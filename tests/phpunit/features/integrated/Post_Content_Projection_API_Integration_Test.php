<?php
/** @package PressWOW\MultiLanguage\Tests */

declare( strict_types=1 );

final class Post_Content_Projection_API_Integration_Test extends Integration_Test_Case {

	use After_Commit_Assertion_Trait;

	private const BLOCK_CONTENT = '<!-- wp:pwforms/textfield {"label":"[en]English field[/en][de]Deutsches Feld[/de]"} /-->[raw_probe]';
	private const DE_CONTENT    = '<!-- wp:pwforms/textfield {"label":"Deutsches Feld"} /-->[raw_probe]';
	private int $administrator_id;

	public function set_up(): void {
		parent::set_up();
		foreach ( array( 'pwml_private_record', 'pwml_private_linked' ) as $post_type ) {
			register_post_type(
				$post_type,
				array(
					'public'             => false,
					'publicly_queryable' => false,
					'show_ui'            => true,
					'show_in_rest'       => true,
					'supports'           => array( 'editor', 'multilanguage' ),
				)
			);
		}
		$this->seed_languages(
			array( self::language( 'en', position: 0 ), self::language( 'de', position: 1 ), self::language( 'fr', position: 2, active: false ) ),
			default: 'en',
			post_type_modes: array(
				'post'                => 'integrated',
				'page'                => 'linked',
				'pwml_private_record' => 'integrated',
				'pwml_private_linked' => 'linked',
			)
		);
		wp_cache_flush();
		$this->administrator_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->administrator_id );
	}

	public function tear_down(): void {
		unregister_post_type( 'pwml_private_record' );
		unregister_post_type( 'pwml_private_linked' );
		parent::tear_down();
	}

	public function test_projects_raw_serialized_blocks_with_nesting_and_without_rendering_filters(): void {
		$post_id = $this->post( 'post', 'publish', self::BLOCK_CONTENT );
		$german  = pwmlang_with_language( 'de', static fn(): string => pwmlang_get_projected_post_content( $post_id ) );
		$english = pwmlang_with_language( 'de', static fn(): string => pwmlang_get_projected_post_content( $post_id, 'en' ) );
		$blocks  = parse_blocks( $german );
		self::assertSame( array( self::DE_CONTENT, '<!-- wp:pwforms/textfield {"label":"English field"} /-->[raw_probe]', 'pwforms/textfield', 'Deutsches Feld' ), array( $german, $english, $blocks[0]['blockName'], $blocks[0]['attrs']['label'] ) );

		$nested = pwmlang_with_language(
			'de',
			static function () use ( $post_id ): array {
				$before = pwmlang_get_projected_post_content( $post_id );
				try {
					pwmlang_with_language( 'en', static fn(): never => throw new RuntimeException( pwmlang_get_projected_post_content( $post_id ) ) );
				} catch ( RuntimeException $e ) {
					self::assertStringContainsString( 'English field', $e->getMessage() );
				}
				return array( $before, pwmlang_get_projected_post_content( $post_id ) );
			}
		);
		self::assertSame( $nested[0], $nested[1] );
		self::assertStringContainsString( 'Deutsches Feld', $nested[1] );

		add_shortcode( 'raw_probe', static fn(): string => 'rendered shortcode' );
		try {
			$raw = $this->with_filter( 'the_content', static fn(): never => throw new RuntimeException( 'the_content must not run' ), static fn(): string => pwmlang_get_projected_post_content( $post_id, 'de' ), PHP_INT_MAX );
		} finally {
			remove_shortcode( 'raw_probe' );
		}
		self::assertSame( self::DE_CONTENT, $raw );
		self::assertStringNotContainsString( 'rendered shortcode', $raw );
		self::assertStringNotContainsString( 'wp-block-', $raw );
	}

	public function test_rejects_invalid_or_forbidden_posts_keeps_non_integrated_raw_and_handles_cap_failures(): void {
		$public_id  = $this->post( 'post', 'publish', self::BLOCK_CONTENT );
		$private_id = $this->post( 'post', 'private', self::BLOCK_CONTENT );
		$linked_raw = '[en]Exact linked English[/en][de]Exact linked German[/de]';
		$off_raw    = '[en]Exact off English[/en][de]Exact off German[/de]';
		$linked_id  = $this->post( 'page', 'publish', $linked_raw );
		$off_id     = $this->post( 'attachment', 'publish', $off_raw );

		foreach ( array( array( $public_id, 'DE' ), array( $public_id, 'fr' ), array( PHP_INT_MAX, 'de' ) ) as $case ) {
			self::assertSame( '', pwmlang_get_projected_post_content( $case[0], $case[1] ) );
		}
		wp_set_current_user( 0 );
		self::assertSame( '', pwmlang_get_projected_post_content( $private_id, 'de' ) );
		wp_set_current_user( $this->administrator_id );
		self::assertStringContainsString( 'Deutsches Feld', pwmlang_get_projected_post_content( $private_id, 'de' ) );

		self::assertTrue( pwmlang_set_post_language( $linked_id, 'en' ) );
		self::assertSame( array( $linked_raw, $off_raw ), array( pwmlang_get_projected_post_content( $linked_id, 'de' ), pwmlang_get_projected_post_content( $off_id, 'de' ) ) );

		$nested  = null;
		$content = $this->with_filter(
			'map_meta_cap',
			static function ( array $caps, string $cap, int $user_id, array $args ) use ( $public_id, &$nested ): array {
				unset( $user_id );
				if ( 'edit_post' === $cap && (int) ( $args[0] ?? 0 ) === $public_id && null === $nested ) {
					$nested = pwmlang_get_projected_post_content( $public_id, 'de' );
				}
				return $caps;
			},
			static fn(): string => pwmlang_get_projected_post_content( $public_id, 'de' ),
			10,
			4
		);
		self::assertSame( '', $nested );
		self::assertStringContainsString( 'Deutsches Feld', $content );

		$thrown = $this->with_filter( 'map_meta_cap', static fn(): never => throw new RuntimeException( 'capability filter failed' ), static fn(): string => pwmlang_get_projected_post_content( $public_id, 'de' ), PHP_INT_MAX, 4 );
		self::assertSame( '', $thrown );
		self::assertStringContainsString( 'Deutsches Feld', pwmlang_get_projected_post_content( $public_id, 'de' ) );
	}

	public function test_consumer_authorization_contract_fail_closed_and_unregistered_types(): void {
		$published_id = $this->post( 'pwml_private_record', 'publish', self::BLOCK_CONTENT );
		$draft_id     = $this->post( 'pwml_private_record', 'draft', self::BLOCK_CONTENT );
		$trashed_id   = $this->post( 'pwml_private_record', 'trash', self::BLOCK_CONTENT );
		$linked_id    = $this->post( 'pwml_private_linked', 'publish', self::BLOCK_CONTENT );
		$public_id    = $this->post( 'post', 'publish', self::BLOCK_CONTENT );
		$missing_id   = $this->post( 'pwml_missing_type', 'publish', self::BLOCK_CONTENT );
		$this->set_post_language( $linked_id, 'en' );
		wp_set_current_user( 0 );

		self::assertSame( '', pwmlang_get_projected_post_content( $published_id, 'de' ) );
		$this->with_filter(
			'pwmlang_can_read_projected_post_content',
			static fn(): bool => true,
			static function () use ( $published_id, $draft_id, $trashed_id, $linked_id ): void {
				self::assertSame(
					array( self::DE_CONTENT, '', '', '' ),
					array( pwmlang_get_projected_post_content( $published_id, 'de' ), pwmlang_get_projected_post_content( $draft_id, 'de' ), pwmlang_get_projected_post_content( $trashed_id, 'de' ), pwmlang_get_projected_post_content( $linked_id, 'de' ) )
				);
			},
			10,
			4
		);

		foreach ( array( static fn(): bool => false, static fn(): string => 'yes', static fn(): never => throw new RuntimeException( 'authorization failed' ) ) as $cb ) {
			self::assertSame( '', $this->with_filter( 'pwmlang_can_read_projected_post_content', $cb, static fn(): string => pwmlang_get_projected_post_content( $public_id, 'de' ), 10, 4 ) );
		}

		$nested  = null;
		$content = $this->with_filter(
			'pwmlang_can_read_projected_post_content',
			static function ( bool $allowed, WP_Post $post ) use ( $published_id, &$nested ): bool {
				if ( null === $nested ) {
					$nested = pwmlang_get_projected_post_content( $published_id, 'de' );
				}
				return $allowed || 'pwml_private_record' === $post->post_type;
			},
			static fn(): string => pwmlang_get_projected_post_content( $published_id, 'de' ),
			10,
			4
		);
		self::assertSame( '', $nested );
		self::assertStringContainsString( 'Deutsches Feld', $content );

		$called = false;
		$result = $this->with_filter(
			'pwmlang_can_read_projected_post_content',
			static function () use ( &$called ): bool {
				$called = true;
				return true;
			},
			static fn(): string => pwmlang_get_projected_post_content( $missing_id, 'de' ),
			10,
			4
		);
		self::assertSame( array( '', false ), array( $result, $called ) );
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
