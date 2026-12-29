<?php
/**
 * Shared language-query fixtures.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Context\{Context_Resolver, Language_Context, Query_Guard, Scoped_Context};
use PressWOW\MultiLanguage\Query\Language_Query_Context;

abstract class PWMLANG_Query_Test_Case extends Integration_Test_Case {

	use After_Commit_Assertion_Trait;

	public function set_up(): void {
		parent::set_up();
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::finish_request();
		set_current_screen( 'front' );
		$this->set_language_settings();
		wp_cache_flush();
	}

	public function tear_down(): void {
		set_current_screen( 'front' );
		parent::tear_down();
	}

	protected function set_language_settings( array $post_types = array( 'post' ), array $taxonomies = array( 'category' ) ): void {
		$this->seed_languages( array( self::language( 'en', 'en_US', 'EN', 'EN', position: 0, flag: '' ), self::language( 'de', 'de_DE', 'DE', 'DE', position: 1, flag: '' ), self::language( 'fr', 'fr_FR', 'FR', 'FR', position: 2, active: false, flag: '' ) ), 'en', array_fill_keys( $post_types, 'linked' ), array_fill_keys( $taxonomies, 'linked' ) );
	}

	protected function seed_post( ?string $language, string $post_type = 'post', array $args = array() ): int {
		$id = self::factory()->post->create( array_merge( array( 'post_type' => $post_type ), $args ) );
		$this->set_post_language( $id, $language );
		return $id;
	}

	protected function seed_term( string $taxonomy, ?string $language, array $args = array() ): int {
		$id = self::factory()->term->create( array_merge( array( 'taxonomy' => $taxonomy ), $args ) );
		$this->set_term_language( $id, $taxonomy, $language );
		return $id;
	}

	protected function set_comment_language( int $comment_id, ?string $language ): void {
		$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->comments, array( 'language' => $language ), array( 'comment_ID' => $comment_id ) );
		clean_comment_cache( $comment_id );
	}

	protected function start_backfill( string $kind, string $type ): void {
		$job = \PressWOW\MultiLanguage\Jobs\Job::create( 'type-backfill', array_combine( array( 'object_kind', 'object_type', 'language', 'generation' ), array( $kind, $type, 'en', 'generation' ) ) );
		( Job_Store_Test_Factory::create() )->save( $job );
		$settings                                       = get_option( Test_Language_Runtime::OPTION );
		$settings['type_backfills'][ $kind ][ $type ]   = $job->id();
		$settings['type_generations'][ $kind ][ $type ] = 'generation';
		update_option( Test_Language_Runtime::OPTION, $settings, false );
	}

	protected function query_context( Language_Context $initial ): Language_Query_Context {
		$languages = Test_Service_Factory::languages();
		return new Language_Query_Context( $languages->catalog, $languages->availability, new Context_Resolver( static fn( string $c ): bool => null !== $languages->catalog->get( $c ), static fn(): string => $languages->catalog->default()?->code ?? '', new Query_Guard() ), new Scoped_Context( $initial ) );
	}
}
