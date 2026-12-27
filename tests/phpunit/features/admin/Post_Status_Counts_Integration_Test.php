<?php
/**
 * Language-aware post status count integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Admin\Post_Status_Counts;
use PressWOW\MultiLanguage\Context\Context_Resolver;
use PressWOW\MultiLanguage\Context\Language_Context;
use PressWOW\MultiLanguage\Context\Query_Guard;
use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Modes\Content_Mode;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Query\Language_Query_Context;

final class Post_Status_Counts_Integration_Test extends WP_UnitTestCase {

	private Test_Language_Runtime $languages;
	private Content_Mode_Registry $modes;
	private Scoped_Context $scoped;
	private Post_Status_Counts $counts;
	private Test_Linked_Mode_Runtime $activator;

	public function set_up(): void {
		parent::set_up();
		delete_option( Test_Language_Runtime::OPTION );
		pwmlang_activate();
		$this->languages = Test_Service_Factory::languages();
		$this->languages->add( $this->language( 'en', 0 ) );
		$this->languages->add( $this->language( 'de', 1 ) );
		$this->languages->set_default( 'en' );
		$this->modes = Test_Service_Factory::modes( settings_repository: $this->languages->settings );
		$this->modes->set_post_mode( 'post', Content_Mode::LINKED );
		$this->scoped = new Scoped_Context( new Language_Context( 'de', false, 'admin' ) );
		$guard        = new Query_Guard();
		$context      = new Language_Query_Context(
			$this->languages->catalog,
			$this->languages->availability,
			new Context_Resolver(
				fn( string $code ): bool => null !== $this->languages->get( $code ),
				fn(): string => $this->languages->default()?->code ?? '',
				$guard
			),
			$this->scoped
		);
		$jobs         = Job_Store_Test_Factory::create();
		$this->activator = Test_Service_Factory::linked_activator(
			$this->languages,
			$jobs,
			settings_repository: $this->languages->settings,
			modes: $this->modes
		);
		$this->counts = new Post_Status_Counts( $this->modes, $context, $this->activator->coordination_repository(), Test_Service_Factory::database() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		set_current_screen( 'edit-post' );
	}

	public function tear_down(): void {
		set_current_screen( 'front' );
		wp_set_current_user( 0 );
		unregister_post_type( 'briefing' );
		parent::tear_down();
	}

	public function test_selected_language_filters_every_status_and_all_languages_preserves_core_counts(): void {
		$this->post( 'publish', 'en' );
		$this->post( 'publish', 'de' );
		$this->post( 'publish', 'de' );
		$this->post( 'draft', 'en' );
		$this->post( 'draft', 'de' );
		$core = wp_count_posts( 'post', 'readable' );

		$filtered = $this->counts->filter( $core, 'post', 'readable' );
		self::assertSame( 2, (int) $filtered->publish );
		self::assertSame( 1, (int) $filtered->draft );

		$this->scoped->replace( new Language_Context( null, true, 'admin' ) );
		self::assertSame( $core, $this->counts->filter( $core, 'post', 'readable' ) );
		self::assertSame( 3, (int) $core->publish );
		self::assertSame( 2, (int) $core->draft );
	}

	public function test_readable_counts_keep_core_private_post_permissions(): void {
		$current_user = get_current_user_id();
		$this->post( 'private', 'de', $current_user );
		$this->post( 'private', 'de', self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->post( 'private', 'en', $current_user );

		$filtered = $this->counts->filter( wp_count_posts( 'post', 'readable' ), 'post', 'readable' );
		self::assertSame( 1, (int) $filtered->private );
	}

	public function test_counts_apply_consistently_to_linked_custom_post_type_list_screens_only(): void {
		register_post_type( 'briefing', array( 'show_ui' => true ) );
		$this->modes->set_post_mode( 'briefing', Content_Mode::LINKED );
		$this->post( 'publish', 'en', 0, 'briefing' );
		$this->post( 'publish', 'de', 0, 'briefing' );
		$core = wp_count_posts( 'briefing', 'readable' );

		set_current_screen( 'edit-briefing' );
		self::assertSame( 1, (int) $this->counts->filter( $core, 'briefing', 'readable' )->publish );

		set_current_screen( 'dashboard' );
		self::assertSame( $core, $this->counts->filter( $core, 'briefing', 'readable' ) );
	}

	public function test_registers_the_status_and_screen_hooks(): void {
		$this->counts->register_hooks();
		try {
			self::assertSame( 10, has_filter( 'wp_count_posts', array( $this->counts, 'filter' ) ) );
			self::assertSame( 10, has_action( 'current_screen', array( $this->counts, 'register_screen_hooks' ) ) );
		} finally {
			remove_filter( 'wp_count_posts', array( $this->counts, 'filter' ), 10 );
			remove_action( 'current_screen', array( $this->counts, 'register_screen_hooks' ), 10 );
		}
	}

	public function test_mine_count_uses_the_current_author_language_and_core_list_statuses(): void {
		$current = get_current_user_id();
		$other   = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->post( 'publish', 'de', $current );
		$this->post( 'publish', 'de', $current );
		$this->post( 'publish', 'de', $other );
		$this->post( 'publish', 'en', $current );
		$this->post( 'trash', 'de', $current );

		$filtered = $this->filter_views_on( 'edit-post', $this->views( 4 ) );

		self::assertStringContainsString( 'Mine <span class="count">(2)</span>', $filtered['mine'] );
		self::assertStringContainsString( 'All <span class="count">(4)</span>', $filtered['all'] );
	}

	public function test_mine_count_supports_linked_custom_post_types(): void {
		register_post_type( 'briefing', array( 'show_ui' => true ) );
		$this->modes->set_post_mode( 'briefing', Content_Mode::LINKED );
		$this->post( 'publish', 'de', 0, 'briefing' );
		$this->post( 'publish', 'de', 0, 'briefing' );
		$this->post( 'publish', 'en', 0, 'briefing' );

		$filtered = $this->filter_views_on( 'edit-briefing', $this->views( 3, 'briefing' ) );

		self::assertStringContainsString( 'Mine <span class="count">(2)</span>', $filtered['mine'] );
	}

	public function test_mine_count_includes_a_staged_inactive_storage_alias(): void {
		$this->languages->plan_code_change( 'de', 'it', 'mine-count-alias' );
		$this->post( 'publish', 'de' );
		$this->post( 'publish', 'it' );
		$this->post( 'publish', 'en' );

		$filtered = $this->filter_views_on( 'edit-post', $this->views( 3 ) );

		self::assertStringContainsString( 'Mine <span class="count">(2)</span>', $filtered['mine'] );
	}

	public function test_default_language_mine_count_keeps_unassigned_posts_visible_during_backfill(): void {
		$this->activator->transition_post_type( 'post', Content_Mode::INTEGRATED );
		$this->activator->transition_post_type( 'post', Content_Mode::LINKED );
		self::assertTrue( $this->activator->is_backfilling_post_type( 'post' ) );
		$this->scoped->replace( new Language_Context( 'en', false, 'admin' ) );
		$this->post( 'publish', 'en' );
		$this->post( 'publish', '' );
		$this->post( 'publish', 'de' );

		$filtered = $this->filter_views_on( 'edit-post', $this->views( 3 ) );

		self::assertStringContainsString( 'Mine <span class="count">(2)</span>', $filtered['mine'] );
	}

	public function test_all_languages_and_missing_mine_markup_remain_unchanged(): void {
		$this->post( 'publish', 'de' );
		$without_mine = array( 'all' => $this->views( 1 )['all'] );
		self::assertSame( $without_mine, $this->counts->filter_views( $without_mine ) );

		$this->scoped->replace( new Language_Context( null, true, 'admin' ) );
		$views = $this->views( 3 );
		self::assertSame( $views, $this->filter_views_on( 'edit-post', $views ) );
	}

	public function test_non_edit_screens_and_off_post_types_do_not_register_the_view_filter(): void {
		$this->register_view_filter_on( 'dashboard' );
		self::assertFalse( has_filter( 'views_dashboard', array( $this->counts, 'filter_views' ) ) );

		$this->modes->set_post_mode( 'post', null );
		$this->register_view_filter_on( 'edit-post' );
		self::assertFalse( has_filter( 'views_edit-post', array( $this->counts, 'filter_views' ) ) );
	}

	public function test_mine_count_remains_unchanged_without_an_authenticated_user(): void {
		wp_set_current_user( 0 );
		$views = $this->views( 3 );

		self::assertSame( $views, $this->counts->filter_views( $views ) );
	}

	public function test_sticky_view_uses_only_sticky_posts_in_the_selected_language(): void {
		$english = $this->post( 'publish', 'en' );
		$german  = $this->post( 'publish', 'de' );
		update_option( 'sticky_posts', array( $english, $german ) );

		$views = array(
			'sticky' => '<a href="edit.php?show_sticky=1">Sticky <span class="count">(2)</span></a>',
		);
		self::assertSame(
			'<a href="edit.php?show_sticky=1">Sticky <span class="count">(1)</span></a>',
			$this->counts->filter_views( $views )['sticky']
		);

		unstick_post( $german );
		self::assertArrayNotHasKey( 'sticky', $this->counts->filter_views( $views ) );
	}

	public function test_sticky_view_preserves_core_behavior_outside_a_selected_linked_posts_screen(): void {
		$english = $this->post( 'publish', 'en' );
		update_option( 'sticky_posts', array( $english ) );
		$views = array(
			'sticky' => '<a href="edit.php?show_sticky=1">Sticky <span class="count">(1)</span></a>',
		);

		$this->scoped->replace( new Language_Context( null, true, 'admin' ) );
		self::assertSame( $views, $this->counts->filter_views( $views ) );

		$this->scoped->replace( new Language_Context( 'de', false, 'admin' ) );
		$this->modes->set_post_mode( 'post', Content_Mode::INTEGRATED );
		self::assertSame( $views, $this->counts->filter_views( $views ) );

		$this->modes->set_post_mode( 'post', null );
		self::assertSame( $views, $this->counts->filter_views( $views ) );
	}

	private function post( string $status, string $language, int $author = 0, string $post_type = 'post' ): int {
		global $wpdb;
		$post_id = self::factory()->post->create(
			array(
				'post_type'   => $post_type,
				'post_status' => $status,
				'post_author' => 0 < $author ? $author : get_current_user_id(),
			)
		);
		$wpdb->update( $wpdb->posts, array( 'language' => '' === $language ? null : $language ), array( 'ID' => $post_id ) );
		clean_post_cache( $post_id );

		return $post_id;
	}

	/**
	 * @param array<string, string> $views Core list-table views.
	 * @return array<string, string>
	 */
	private function filter_views_on( string $screen_id, array $views ): array {
		$screen = $this->register_view_filter_on( $screen_id );
		try {
			return apply_filters( 'views_' . $screen->id, $views );
		} finally {
			remove_filter( 'views_' . $screen->id, array( $this->counts, 'filter_views' ), 10 );
		}
	}

	private function register_view_filter_on( string $screen_id ): WP_Screen {
		add_action( 'current_screen', array( $this->counts, 'register_screen_hooks' ) );
		try {
			set_current_screen( $screen_id );
		} finally {
			remove_action( 'current_screen', array( $this->counts, 'register_screen_hooks' ) );
		}
		$screen = get_current_screen();
		self::assertInstanceOf( WP_Screen::class, $screen );

		return $screen;
	}

	/** @return array<string, string> */
	private function views( int $mine_count, string $post_type = 'post' ): array {
		return array(
			'all'  => sprintf( '<a href="edit.php?post_type=%1$s">All <span class="count">(%2$d)</span></a>', $post_type, $mine_count ),
			'mine' => sprintf( '<a href="edit.php?post_type=%1$s&amp;author=%2$d">Mine <span class="count">(%3$d)</span></a>', $post_type, get_current_user_id(), $mine_count ),
		);
	}

	/** @return array<string, mixed> */
	private function language( string $code, int $position ): array {
		return array(
			'code'        => $code,
			'locale'      => 'en' === $code ? 'en_US' : 'de_DE',
			'name'        => strtoupper( $code ),
			'native_name' => strtoupper( $code ),
			'direction'   => 'ltr',
			'position'    => $position,
			'active'      => true,
			'flag'        => $code,
		);
	}
}
