<?php
/**
 * Privileged authoritative post translation-group API contract.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Modes\Content_Mode;

final class Authoritative_Post_Translations_API_Integration_Test extends Integration_Test_Case {

	use After_Commit_Assertion_Trait;

	private const POST_TYPE = 'pwml_private_group';

	private int $administrator_id = 0;

	public function set_up(): void {
		parent::set_up();
		register_post_type(
			self::POST_TYPE,
			array_combine( array( 'public', 'publicly_queryable', 'show_ui', 'map_meta_cap', 'supports' ), array( false, false, true, true, array( 'title', 'multilanguage' ) ) )
		);
		$this->seed_languages(
			array( self::language( 'en', position: 0, active: true ), self::language( 'de', position: 1, active: true ), self::language( 'it', position: 2, active: false ) ),
			'en',
			array( self::POST_TYPE => Content_Mode::LINKED )
		);
		$this->administrator_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->administrator_id );
	}

	public function tear_down(): void {
		unregister_post_type( self::POST_TYPE );
		parent::tear_down();
	}

	public function test_returns_exact_active_and_inactive_members_tracks_reactivation_and_deletion(): void {
		$group  = $this->group( array( 'en', 'de', 'it' ) );
		$active = array_combine( array( 'de', 'en' ), array( $group['de'], $group['en'] ) );

		self::assertSame( $group, pwmlang_get_authoritative_post_translations( $group['en'] ) );
		self::assertSame( $active, pwmlang_get_post_translations( $group['en'] ) );

		$settings                              = get_option( Test_Language_Runtime::OPTION );
		$settings['languages']['it']['active'] = true;
		update_option( Test_Language_Runtime::OPTION, $settings, false );
		wp_cache_flush();
		self::assertSame( $group, pwmlang_get_authoritative_post_translations( $group['en'] ) );
		self::assertSame( $group, pwmlang_get_post_translations( $group['en'] ) );

		wp_delete_post( $group['it'], true );
		self::assertSame( $active, pwmlang_get_authoritative_post_translations( $group['en'] ) );
	}

	public function test_excludes_an_inactive_candidate_from_another_group_and_tracks_group_changes(): void {
		global $wpdb;

		$source_group = $this->group( array( 'en', 'de' ) );
		$stale        = $this->group( array( 'it' ) )['it'];
		self::assertArrayNotHasKey( 'it', pwmlang_get_authoritative_post_translations( $source_group['en'] ) );
		self::assertSame( array( 'it' => $stale ), pwmlang_get_authoritative_post_translations( $stale ) );

		$table    = $wpdb->prefix . 'pwmlang_post_translations';
		$group_id = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT group_id FROM %i WHERE post_id = %d', $table, $source_group['en'] ) );
		$wpdb->update( $table, array( 'group_id' => $group_id ), array( 'post_id' => $stale ) );

		$expected = array_combine( array( 'de', 'en', 'it' ), array( $source_group['de'], $source_group['en'], $stale ) );
		self::assertSame( $expected, pwmlang_get_authoritative_post_translations( $source_group['en'] ) );
	}

	public function test_private_group_requires_manage_options_and_edit_authority_for_every_member(): void {
		$group = $this->group( array( 'en', 'it' ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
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

		$this->with_filter(
			'user_has_cap',
			static function (): never {
				throw new RuntimeException( 'capability failure' );
			},
			static fn() => self::assertSame( array(), pwmlang_get_authoritative_post_translations( $group['en'] ) )
		);
		self::assertSame( $group, pwmlang_get_authoritative_post_translations( $group['en'] ) );

		$wpdb->update( $wpdb->prefix . 'pwmlang_post_translations', array( 'language' => 'fr' ), array( 'post_id' => $group['it'] ) );
		self::assertSame( array(), pwmlang_get_authoritative_post_translations( $group['en'] ) );
	}

	/**
	 * @param array<int, string> $languages Language codes.
	 * @return array<string, int>
	 */
	private function group( array $languages ): array {
		$members = array();
		foreach ( $languages as $language ) {
			$members[ $language ] = self::factory()->post->create( array_combine( array( 'post_type', 'post_status' ), array( self::POST_TYPE, 'private' ) ) );
		}
		$this->seed_post_group( $members );
		ksort( $members );
		return $members;
	}
}
