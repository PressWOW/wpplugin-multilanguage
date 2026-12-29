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

final class Post_Status_Counts_Integration_Test extends Integration_Test_Case {

	private Test_Language_Runtime $languages;
	private Content_Mode_Registry $modes;
	private Scoped_Context $scoped;
	private Post_Status_Counts $counts;
	private Test_Linked_Mode_Runtime $activator;

	public function set_up(): void {
		parent::set_up();
		$this->seed_languages( array( 'en', 'de' ), 'en', array( 'post' => Content_Mode::LINKED ) );
		$this->languages = Test_Service_Factory::languages();
		$this->modes     = Test_Service_Factory::modes( settings_repository: $this->languages->settings );
		$this->scoped    = new Scoped_Context( new Language_Context( 'de', false, 'admin' ) );
		$context         = new Language_Query_Context( $this->languages->catalog, $this->languages->availability, new Context_Resolver( fn( string $code ): bool => null !== $this->languages->catalog->get( $code ), fn(): string => $this->languages->catalog->default()?->code ?? '', new Query_Guard() ), $this->scoped );
		$this->activator = Test_Service_Factory::linked_activator( $this->languages, Job_Store_Test_Factory::create(), settings_repository: $this->languages->settings, modes: $this->modes );
		$this->counts    = new Post_Status_Counts( $this->modes, $context, $this->activator->coordination_repository(), Test_Service_Factory::database() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		set_current_screen( 'edit-post' );
	}

	public function tear_down(): void {
		set_current_screen( 'front' );
		unregister_post_type( 'briefing' );
		parent::tear_down();
	}

	public function test_selected_language_filters_statuses_private_permissions_cpts_and_bypasses(): void {
		$current = get_current_user_id();
		$editor  = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->seed_posts( array( array( 'publish', 'en' ), array( 'publish', 'de' ), array( 'publish', 'de' ), array( 'draft', 'en' ), array( 'draft', 'de' ), array( 'private', 'de', $current ), array( 'private', 'de', $editor ), array( 'private', 'en', $current ) ) );
		$core     = wp_count_posts( 'post', 'readable' );
		$filtered = $this->counts->filter( $core, 'post', 'readable' );
		self::assertSame( array( 2, 1, 1 ), array( (int) $filtered->publish, (int) $filtered->draft, (int) $filtered->private ) );

		register_post_type( 'briefing', array( 'show_ui' => true ) );
		$this->modes->set_post_mode( 'briefing', Content_Mode::LINKED );
		$this->seed_posts( array( array( 'publish', 'en', 0, 'briefing' ), array( 'publish', 'de', 0, 'briefing' ) ) );
		$cpt_core = wp_count_posts( 'briefing', 'readable' );
		set_current_screen( 'edit-briefing' );
		self::assertSame( 1, (int) $this->counts->filter( $cpt_core, 'briefing', 'readable' )->publish );
		set_current_screen( 'dashboard' );
		self::assertSame( $cpt_core, $this->counts->filter( $cpt_core, 'briefing', 'readable' ) );
		set_current_screen( 'edit-post' );
		$this->scoped->replace( new Language_Context( null, true, 'admin' ) );
		self::assertSame( $core, $this->counts->filter( $core, 'post', 'readable' ) );
		self::assertSame( array( 3, 2 ), array( (int) $core->publish, (int) $core->draft ) );
	}

	/** @dataProvider mine_count_scenarios */
	public function test_mine_count_handles_authors_cpts_aliases_and_backfill( string $scenario ): void {
		$screen    = 'edit-post';
		$post_type = 'post';
		$initial   = 3;
		if ( 'author_and_statuses' === $scenario ) {
			$current = get_current_user_id();
			$other   = self::factory()->user->create( array( 'role' => 'author' ) );
			$this->seed_posts( array( array( 'publish', 'de', $current ), array( 'publish', 'de', $current ), array( 'publish', 'de', $other ), array( 'publish', 'en', $current ), array( 'trash', 'de', $current ) ) );
			$initial = 4;
		} elseif ( 'linked_cpt' === $scenario ) {
			register_post_type( 'briefing', array( 'show_ui' => true ) );
			$this->modes->set_post_mode( 'briefing', Content_Mode::LINKED );
			$this->seed_posts( array( array( 'publish', 'de', 0, 'briefing' ), array( 'publish', 'de', 0, 'briefing' ), array( 'publish', 'en', 0, 'briefing' ) ) );
			$screen    = 'edit-briefing';
			$post_type = 'briefing';
		} elseif ( 'staged_alias' === $scenario ) {
			$this->languages->mutations->plan_code_change( 'de', 'it', 'mine-count-alias' );
			$this->seed_posts( array( array( 'publish', 'de' ), array( 'publish', 'it' ), array( 'publish', 'en' ) ) );
		} elseif ( 'backfill_default' === $scenario ) {
			$this->activator->transition_post_type( 'post', Content_Mode::INTEGRATED );
			$this->activator->transition_post_type( 'post', Content_Mode::LINKED );
			self::assertTrue( $this->activator->is_backfilling_post_type( 'post' ) );
			$this->scoped->replace( new Language_Context( 'en', false, 'admin' ) );
			$this->seed_posts( array( array( 'publish', 'en' ), array( 'publish', '' ), array( 'publish', 'de' ) ) );
		}

		$filtered = $this->filter_views_on( $screen, $this->views( $initial, $post_type ) );
		self::assertStringContainsString( '<span class="count">(2)</span>', $filtered['mine'] );
		if ( 'author_and_statuses' === $scenario ) {
			self::assertStringContainsString( '<span class="count">(4)</span>', $filtered['all'] );
		}
	}

	/** @return array<int, array{string}> */
	public function mine_count_scenarios(): array {
		return array_map( static fn( string $scenario ): array => array( $scenario ), array( 'author_and_statuses', 'linked_cpt', 'staged_alias', 'backfill_default' ) );
	}

	public function test_view_filters_bypass_non_edit_off_types_unauthenticated_and_all_languages(): void {
		$this->post( 'publish', 'de' );
		$without_mine = array( 'all' => $this->views( 1 )['all'] );
		self::assertSame( $without_mine, $this->counts->filter_views( $without_mine ) );
		$views = $this->views( 3 );
		$this->scoped->replace( new Language_Context( null, true, 'admin' ) );
		self::assertSame( $views, $this->filter_views_on( 'edit-post', $views ) );
		$this->scoped->replace( new Language_Context( 'de', false, 'admin' ) );
		wp_set_current_user( 0 );
		self::assertSame( $views, $this->counts->filter_views( $views ) );
		$this->register_view_filter_on( 'dashboard' );
		self::assertFalse( has_filter( 'views_dashboard', array( $this->counts, 'filter_views' ) ) );
		$this->modes->set_post_mode( 'post', null );
		$this->register_view_filter_on( 'edit-post' );
		self::assertFalse( has_filter( 'views_edit-post', array( $this->counts, 'filter_views' ) ) );
	}

	public function test_sticky_view_filters_selected_linked_posts_and_bypasses_other_states(): void {
		$german = $this->post( 'publish', 'de' );
		update_option( 'sticky_posts', array( $this->post( 'publish', 'en' ), $german ) );
		$views        = array( 'sticky' => '<a href="edit.php?show_sticky=1">Sticky <span class="count">(2)</span></a>' );
		$bypass_views = array( 'sticky' => '<a href="edit.php?show_sticky=1">Sticky <span class="count">(1)</span></a>' );
		self::assertSame( $bypass_views['sticky'], $this->counts->filter_views( $views )['sticky'] );
		unstick_post( $german );
		self::assertArrayNotHasKey( 'sticky', $this->counts->filter_views( $views ) );
		foreach ( array( array( true, Content_Mode::LINKED ), array( false, Content_Mode::INTEGRATED ), array( false, null ) ) as [ $all, $mode ] ) {
			$this->scoped->replace( new Language_Context( $all ? null : 'de', $all, 'admin' ) );
			$this->modes->set_post_mode( 'post', $mode );
			self::assertSame( $bypass_views, $this->counts->filter_views( $bypass_views ) );
		}
	}

	private function seed_posts( array $specs ): void {
		foreach ( $specs as $spec ) {
			$this->post( $spec[0], $spec[1], $spec[2] ?? 0, $spec[3] ?? 'post' );
		}
	}

	private function post( string $post_status, string $language, int $author = 0, string $post_type = 'post' ): int {
		global $wpdb;
		$post_author = 0 < $author ? $author : get_current_user_id();
		$post_id     = self::factory()->post->create( compact( 'post_type', 'post_status', 'post_author' ) );
		if ( '' === $language ) {
			$wpdb->update( $wpdb->posts, array( 'language' => null ), array( 'ID' => $post_id ) );
			clean_post_cache( $post_id );
		} else {
			$this->set_post_language( $post_id, $language );
		}
		return $post_id;
	}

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
		return get_current_screen();
	}

	private function views( int $mine_count, string $post_type = 'post' ): array {
		return array_combine( array( 'all', 'mine' ), array( sprintf( '<a href="edit.php?post_type=%1$s">All <span class="count">(%2$d)</span></a>', $post_type, $mine_count ), sprintf( '<a href="edit.php?post_type=%1$s&amp;author=%2$d">Mine <span class="count">(%3$d)</span></a>', $post_type, get_current_user_id(), $mine_count ) ) );
	}
}
