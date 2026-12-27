<?php
/**
 * Shared language-query fixtures.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Languages\Flag_Registry;
use PressWOW\MultiLanguage\Languages\Language_Validator;
use PressWOW\MultiLanguage\Jobs\Job;
use PressWOW\MultiLanguage\Jobs\Job_Store;
use PressWOW\MultiLanguage\Context\Context_Resolver;
use PressWOW\MultiLanguage\Context\Language_Context;
use PressWOW\MultiLanguage\Context\Query_Guard;
use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Query\Language_Query_Context;

/**
 * Builds deterministic registry and core-column fixtures.
 */
abstract class PWMLANG_Query_Test_Case extends WP_UnitTestCase {

	public function set_up(): void {
		global $wp_rest_server;

		parent::set_up();
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::finish_request();
		$wp_rest_server = null;
		wp_set_current_user( 0 );
		set_current_screen( 'front' );
		$this->set_language_settings();
		wp_cache_flush();
	}

	public function tear_down(): void {
		delete_option( Test_Language_Runtime::OPTION );
		wp_set_current_user( 0 );
		set_current_screen( 'front' );
		parent::tear_down();
	}

	/**
	 * Persist a complete, valid registry snapshot without starting backfill jobs.
	 *
	 * @param array<int, string> $post_types Enabled post types.
	 * @param array<int, string> $taxonomies Enabled taxonomies.
	 */
	protected function set_language_settings(
		array $post_types = array( 'post' ),
		array $taxonomies = array( 'category' )
	): void {
		update_option(
			Test_Language_Runtime::OPTION,
			array(
				'languages'        => array(
					'en' => $this->language( 'en', true, 0 ),
					'de' => $this->language( 'de', true, 1 ),
					'fr' => $this->language( 'fr', false, 2 ),
				),
				'default_language' => 'en',
				'post_type_modes'  => array_fill_keys( $post_types, 'linked' ),
				'taxonomy_modes'   => array_fill_keys( $taxonomies, 'linked' ),
				'type_backfills'   => array(),
				'type_generations' => array(),
			),
			false
		);
	}

	/**
	 * Build one persisted language row.
	 *
	 * @return array<string, mixed>
	 */
	private function language( string $code, bool $active, int $position ): array {
		return array(
			'code'        => $code,
			'locale'      => 'en' === $code ? 'en_US' : $code . '_' . strtoupper( $code ),
			'name'        => strtoupper( $code ),
			'native_name' => strtoupper( $code ),
			'direction'   => 'ltr',
			'position'    => $position,
			'active'      => $active,
			'flag'        => '',
		);
	}

	protected function set_post_language( int $post_id, ?string $language ): void {
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'language' => $language ), array( 'ID' => $post_id ) );
		clean_post_cache( $post_id );
	}

	protected function set_term_language( int $term_id, ?string $language ): void {
		global $wpdb;
		$wpdb->update( $wpdb->terms, array( 'language' => $language ), array( 'term_id' => $term_id ) );
		clean_term_cache( $term_id );
	}

	protected function set_comment_language( int $comment_id, ?string $language ): void {
		global $wpdb;
		$wpdb->update( $wpdb->comments, array( 'language' => $language ), array( 'comment_ID' => $comment_id ) );
		clean_comment_cache( $comment_id );
	}

	/**
	 * Mark a type's backfill as durably pending.
	 */
	protected function start_backfill( string $kind, string $type ): void {
		$job = Job::create(
			'type-backfill',
			array(
				'object_kind' => $kind,
				'object_type' => $type,
				'language'    => 'en',
				'generation'  => 'generation',
			)
		);
		( Job_Store_Test_Factory::create() )->save( $job );
		$settings                                       = get_option( Test_Language_Runtime::OPTION );
		$settings['type_backfills'][ $kind ][ $type ]   = $job->id();
		$settings['type_generations'][ $kind ][ $type ] = 'generation';
		update_option( Test_Language_Runtime::OPTION, $settings, false );
	}

	protected function query_context( Language_Context $initial ): Language_Query_Context {
		$languages = Test_Service_Factory::languages();
		$guard     = new Query_Guard();
		$resolver  = new Context_Resolver(
			static fn( string $code ): bool => null !== $languages->get( $code ),
			static fn(): string => $languages->default()?->code ?? '',
			$guard
		);

		return new Language_Query_Context( $languages->catalog, $languages->availability, $resolver, new Scoped_Context( $initial ) );
	}
}
