<?php
/**
 * Privileged authoritative post translation-group API contract.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

final class Authoritative_Post_Translations_API_Integration_Test extends WP_UnitTestCase {

	private const POST_TYPE = 'pwml_private_group';

	private int $administrator_id;

	public function set_up(): void {
		parent::set_up();
		register_post_type(
			self::POST_TYPE,
			array(
				'public'             => false,
				'publicly_queryable' => false,
				'show_ui'            => true,
				'map_meta_cap'       => true,
				'supports'           => array( 'title', 'multilanguage' ),
			)
		);
		update_option(
			Test_Language_Runtime::OPTION,
			array(
				'languages'        => array(
					'en' => $this->language( 'en', 0, true ),
					'de' => $this->language( 'de', 1, true ),
					'it' => $this->language( 'it', 2, false ),
				),
				'default_language' => 'en',
				'post_type_modes'  => array( self::POST_TYPE => 'linked' ),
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
		unregister_post_type( self::POST_TYPE );
		parent::tear_down();
	}

	public function test_returns_exact_active_and_inactive_members_without_changing_public_visibility(): void {
		$group = $this->group( array( 'en', 'de', 'it' ) );

		self::assertSame( $group, pwmlang_get_authoritative_post_translations( $group['en'] ) );
		self::assertSame(
			array(
				'de' => $group['de'],
				'en' => $group['en'],
			),
			pwmlang_get_post_translations( $group['en'] )
		);
	}

	public function test_excludes_an_inactive_candidate_from_another_group_and_tracks_group_changes(): void {
		global $wpdb;

		$source_group = $this->group( array( 'en', 'de' ) );
		$other_group  = $this->group( array( 'it' ) );
		$stale        = $other_group['it'];

		self::assertArrayNotHasKey( 'it', pwmlang_get_authoritative_post_translations( $source_group['en'] ) );
		self::assertSame( array( 'it' => $stale ), pwmlang_get_authoritative_post_translations( $stale ) );

		$table = $wpdb->prefix . 'pwmlang_post_translations';
		$wpdb->update(
			$table,
			array( 'group_id' => $this->group_id( $source_group['en'] ) ),
			array( 'post_id' => $stale )
		);

		self::assertSame(
			array(
				'de' => $source_group['de'],
				'en' => $source_group['en'],
				'it' => $stale,
			),
			pwmlang_get_authoritative_post_translations( $source_group['en'] )
		);
	}

	public function test_language_reactivation_changes_only_the_existing_public_helper(): void {
		$group = $this->group( array( 'en', 'de', 'it' ) );

		self::assertSame( $group, pwmlang_get_authoritative_post_translations( $group['en'] ) );
		self::assertArrayNotHasKey( 'it', pwmlang_get_post_translations( $group['en'] ) );

		$settings                              = get_option( Test_Language_Runtime::OPTION );
		$settings['languages']['it']['active'] = true;
		update_option( Test_Language_Runtime::OPTION, $settings, false );
		wp_cache_flush();

		self::assertSame( $group, pwmlang_get_authoritative_post_translations( $group['en'] ) );
		self::assertSame( $group, pwmlang_get_post_translations( $group['en'] ) );
	}

	public function test_permanent_deletion_cleanup_removes_the_missing_member(): void {
		$group = $this->group( array( 'en', 'de', 'it' ) );

		wp_delete_post( $group['it'], true );

		self::assertSame(
			array(
				'de' => $group['de'],
				'en' => $group['en'],
			),
			pwmlang_get_authoritative_post_translations( $group['en'] )
		);
	}

	public function test_private_group_requires_manage_options_and_edit_authority_for_every_member(): void {
		$group  = $this->group( array( 'en', 'it' ) );
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor );
		self::assertTrue( current_user_can( 'edit_post', $group['en'] ) );
		self::assertSame( array(), pwmlang_get_authoritative_post_translations( $group['en'] ) );

		$repair_only = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$user        = get_user_by( 'id', $repair_only );
		self::assertInstanceOf( WP_User::class, $user );
		$user->add_cap( 'manage_options' );
		wp_set_current_user( $repair_only );
		self::assertFalse( current_user_can( 'edit_post', $group['en'] ) );
		self::assertSame( array(), pwmlang_get_authoritative_post_translations( $group['en'] ) );

		wp_set_current_user( $this->administrator_id );
		self::assertSame( $group, pwmlang_get_authoritative_post_translations( $group['en'] ) );
	}

	public function test_invalid_inputs_capability_exceptions_and_corrupt_provider_data_fail_closed(): void {
		global $wpdb;

		$group = $this->group( array( 'en', 'it' ) );
		$post  = self::factory()->post->create( array( 'post_type' => 'post' ) );
		foreach ( array( 0, -1, 99999999, $post ) as $invalid_id ) {
			self::assertSame( array(), pwmlang_get_authoritative_post_translations( $invalid_id ) );
		}

		$throwing_capability = static function (): never {
			throw new RuntimeException( 'capability failure' );
		};
		add_filter( 'user_has_cap', $throwing_capability );
		try {
			self::assertSame( array(), pwmlang_get_authoritative_post_translations( $group['en'] ) );
		} finally {
			remove_filter( 'user_has_cap', $throwing_capability );
		}
		self::assertSame( $group, pwmlang_get_authoritative_post_translations( $group['en'] ) );

		$wpdb->update(
			$wpdb->prefix . 'pwmlang_post_translations',
			array( 'language' => 'fr' ),
			array( 'post_id' => $group['it'] )
		);
		self::assertSame( array(), pwmlang_get_authoritative_post_translations( $group['en'] ) );
	}

	/**
	 * @param array<int, string> $languages Language codes.
	 * @return array<string, int>
	 */
	private function group( array $languages ): array {
		global $wpdb;

		$group_id = wp_generate_uuid4();
		$members  = array();
		foreach ( $languages as $language ) {
			$post_id = self::factory()->post->create(
				array(
					'post_type'   => self::POST_TYPE,
					'post_status' => 'private',
				)
			);
			$wpdb->delete(
				$wpdb->prefix . 'pwmlang_post_translations',
				array( 'post_id' => $post_id )
			);
			$wpdb->update( $wpdb->posts, array( 'language' => $language ), array( 'ID' => $post_id ) );
			$wpdb->insert(
				$wpdb->prefix . 'pwmlang_post_translations',
				array(
					'group_id'   => $group_id,
					'post_id'    => $post_id,
					'language'   => $language,
					'created_at' => current_time( 'mysql', true ),
				)
			);
			clean_post_cache( $post_id );
			$members[ $language ] = $post_id;
		}

		ksort( $members );

		return $members;
	}

	private function group_id( int $post_id ): string {
		global $wpdb;

		return (string) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT group_id FROM %i WHERE post_id = %d',
				$wpdb->prefix . 'pwmlang_post_translations',
				$post_id
			)
		);
	}

	/** @return array<string, mixed> */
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
}
