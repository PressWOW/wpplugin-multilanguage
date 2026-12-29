<?php
/**
 * Registered post-field copying through the public translation-creation route.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Database\After_Commit_Publications;

/** Proves consumer fields are resolved at mutation time for private linked types. */
final class Post_Translation_Field_Copy_REST_Integration_Test extends Integration_Test_Case {

	use After_Commit_Assertion_Trait;

	private const POST_TYPE = 'pwml_copy_item';
	private const META_KEY  = '_pwml_copy_setting';

	private int $source_id     = 0;
	private bool $mapper_fails = false;
	private bool $write_fails  = false;

	/** @var array<int, array{source: int, target: int, language: string, translations: array<string, int>}> */
	private array $copy_contexts = array();

	public function set_up(): void {
		parent::set_up();
		register_post_type( self::POST_TYPE, array_combine( array( 'public', 'show_ui', 'show_in_rest', 'supports' ), array( false, true, true, array( 'title', 'editor' ) ) ) );
		array_map( static fn( WP_Post $p ) => wp_delete_post( $p->ID, true ), $this->all_type_posts() );
		$this->seed_languages( array( 'en', 'de' ), 'en', array( self::POST_TYPE => 'linked' ), array(), array( 'post' => array( self::POST_TYPE => array_fill_keys( array( 'copy', 'link' ), array() ) ) ) );
		wp_cache_flush();
		$this->ensure_rest_server();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down(): void {
		remove_filter( 'pwmlang_post_fields', array( $this, 'register_fields' ), 10 );
		remove_filter( 'update_post_metadata', array( $this, 'fail_target_write' ), 10 );
		if ( 0 < $this->source_id ) {
			wp_delete_post( $this->source_id, true );
			$this->source_id = 0;
		}
		unregister_post_type( self::POST_TYPE );
		parent::tear_down();
	}

	public function test_autocommit_rest_creation_copies_exact_registered_values_and_publishes_before_success(): void {
		$this->seed_source( 'consumer setting' );
		update_post_meta( $this->source_id, '_pwml_copy_empty', '' );
		update_post_meta( $this->source_id, '_pwml_copy_false', false );
		$events   = array();
		$listener = static function ( string $kind, int $source, int $target, string $language, string $taxonomy ) use ( &$events ): void {
			$events[] = array( $kind, $source, $target, $language, $taxonomy, get_post_meta( $target, self::META_KEY, true ) );
		};
		add_action( 'pwmlang_translation_created', $listener, PHP_INT_MAX, 5 );
		try {
			self::assertSame( 'linked', pwmlang_get_post_type_mode( self::POST_TYPE ) );
			self::assertTrue( current_user_can( 'edit_post', $this->source_id ) );
			$this->run_autocommit(
				function ( int &$target_id ) use ( &$events ): void {
					$target_id = $this->assert_create_status( 201 );
					self::assertSame( 'consumer setting', get_post_meta( $target_id, self::META_KEY, true ) );
					foreach ( array( '_pwml_copy_empty', '_pwml_copy_false' ) as $key ) {
						self::assertTrue( metadata_exists( 'post', $target_id, $key ) );
						self::assertSame( '', get_post_meta( $target_id, $key, true ) );
					}
					self::assertSame( 'de', pwmlang_get_post_language( $target_id ) );
					self::assertNotEmpty( $this->copy_contexts );
					foreach ( $this->copy_contexts as $ctx ) {
						self::assertSame( array_combine( array( 'source', 'target', 'language', 'translations' ), array( $this->source_id, $target_id, 'de', array_combine( array( 'de', 'en' ), array( $target_id, $this->source_id ) ) ) ), $ctx, 'Copy and link mapping must run after target language and translation-group persistence.' );
					}
					self::assertSame( array( array( 'post', $this->source_id, $target_id, 'de', '', 'consumer setting' ) ), $events );
				}
			);
		} finally {
			remove_action( 'pwmlang_translation_created', $listener, PHP_INT_MAX );
		}
	}

	/** @dataProvider blocked_creation_provider */
	public function test_denial_and_inactive_modes_do_not_create_or_copy_linked_translations( string $role, string $mode ): void {
		$this->seed_source( 'must not copy' );
		if ( 'administrator' !== $role ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
		}
		if ( 'linked' !== $mode ) {
			$settings                                       = get_option( Test_Language_Runtime::OPTION, array() );
			$settings['post_type_modes'][ self::POST_TYPE ] = $mode;
			update_option( Test_Language_Runtime::OPTION, $settings, false );
			wp_cache_flush();
		}
		$this->assert_create_status( 404, 'pwmlang_forbidden' );
		self::assertCount( 1, $this->all_type_posts() );
		self::assertSame( array(), pwmlang_get_post_translations( $this->source_id ) );
	}

	/** @return array<string, array{string, string}> */
	public function blocked_creation_provider(): array {
		return array(
			'unauthorized subscriber' => array( 'subscriber', 'linked' ),
			'integrated mode'         => array( 'administrator', 'integrated' ),
			'off mode'                => array( 'administrator', 'off' ),
		);
	}

	public function test_caller_transaction_defers_created_event_and_discards_it_with_the_rolled_back_target(): void {
		global $wpdb;

		$this->seed_source( 'rolled back' );
		try {
			$events = $this->record_created(
				function () use ( $wpdb ): void {
					$target_id = $this->assert_create_status( 201 );
					self::assertSame( 'rolled back', get_post_meta( $target_id, self::META_KEY, true ) );
					self::assertGreaterThan( 0, After_Commit_Publications::pending_publications( $wpdb ) );
					$wpdb->query( 'ROLLBACK' );
					After_Commit_Publications::discard_deferred( $wpdb );
					clean_post_cache( $target_id );
					self::assertNull( get_post( $target_id ) );
					$this->source_id = 0;
				}
			);
			self::assertSame( array(), $events );
		} finally {
			After_Commit_Publications::discard_deferred( $wpdb );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	/** @dataProvider copy_failure_provider */
	public function test_failed_registered_field_copy_leaves_no_partial_target_and_can_retry( string $failure ): void {
		$this->seed_source( 'retry value' );
		$this->mapper_fails = 'mapper' === $failure;
		$this->write_fails  = 'write' === $failure;
		if ( $this->write_fails ) {
			add_filter( 'update_post_metadata', array( $this, 'fail_target_write' ), 10, 5 );
		}
		$this->run_autocommit(
			function ( int &$target_id ): void {
				self::assertSame( array(), $this->record_created( fn(): int => $this->assert_create_status( 500 ) ) );
				self::assertCount( 1, $this->all_type_posts() );
				self::assertSame( array( 'en' => $this->source_id ), pwmlang_get_post_translations( $this->source_id ) );

				$this->mapper_fails = false;
				$this->write_fails  = false;
				$retry_events       = $this->record_created(
					function () use ( &$target_id ): void {
						$target_id = $this->assert_create_status( 201 );
					}
				);
				self::assertSame( 'retry value', get_post_meta( $target_id, self::META_KEY, true ) );
				self::assertCount( 1, $retry_events );
			}
		);
	}

	/** @return array<string, array{string}> */
	public function copy_failure_provider(): array {
		return array(
			'mapper failure' => array( 'mapper' ),
			'write failure'  => array( 'write' ),
		);
	}

	/** @param array<string, mixed> $fields */
	public function register_fields( array $fields, string $post_type ): array {
		if ( self::POST_TYPE === $post_type ) {
			$keys                       = array( 'key', 'label', 'storage', 'meta_key', 'copy', 'link' );
			$fields['consumer.setting'] = array_combine( $keys, array( 'consumer.setting', 'Consumer setting', 'post_meta', self::META_KEY, true, true ) ) + array( 'mapper' => array( $this, 'map_value' ) );
			foreach ( array( 'empty', 'false' ) as $suffix ) {
				$fields[ 'consumer.' . $suffix ] = array_combine( $keys, array( 'consumer.' . $suffix, 'Consumer ' . $suffix, 'post_meta', '_pwml_copy_' . $suffix, true, false ) ) + array( 'validator' => static fn(): bool => false );
			}
		}
		return $fields;
	}

	public function map_value( mixed $value, int $source_id, int $target_id, string $target_language ): mixed {
		$this->copy_contexts[] = array_combine( array( 'source', 'target', 'language', 'translations' ), array( $source_id, $target_id, pwmlang_get_post_language( $target_id ), pwmlang_get_post_translations( $target_id ) ) );
		if ( pwmlang_get_post_language( $target_id ) !== $target_language || $this->mapper_fails ) {
			throw new RuntimeException( $this->mapper_fails ? 'Synthetic consumer mapper failure.' : 'Target language was unavailable during registered-field mapping.' );
		}
		return $value;
	}

	public function fail_target_write( mixed $check, int $object_id, string $meta_key ): mixed {
		return ( $this->write_fails && self::META_KEY === $meta_key && $this->source_id !== $object_id ) ? false : $check;
	}

	private function assert_create_status( int $status, string $code = '' ): int {
		$response = $this->rest_json( 'POST', '/pwmlang/v1/translations/posts/' . $this->source_id . '/create', array( 'language' => 'de' ) );
		self::assertSame( $status, $response->get_status(), wp_json_encode( $response->get_data() ) );
		if ( '' !== $code ) {
			self::assertSame( $code, $response->get_data()['code'] );
		}
		return (int) ( $response->get_data()['id'] ?? 0 );
	}

	private function seed_source( string $meta_value ): void {
		$this->source_id = self::factory()->post->create( array_combine( array( 'post_type', 'post_status', 'post_title' ), array( self::POST_TYPE, 'publish', 'Private consumer source' ) ) );
		$this->set_post_language( $this->source_id, 'en' );
		update_post_meta( $this->source_id, self::META_KEY, $meta_value );
		// Register after the provider runtime graph already exists to exercise consumer load order.
		add_filter( 'pwmlang_post_fields', array( $this, 'register_fields' ), 10, 2 );
	}

	/** @return array<int, array{hook: string, args: array<int, mixed>}> */
	private function record_created( callable $callback ): array {
		return $this->record_actions( array( 'pwmlang_translation_created' ), $callback );
	}

	private function run_autocommit( callable $body ): void {
		$target_id = 0;
		$this->without_test_transaction(
			function () use ( $body, &$target_id ): void {
				$body( $target_id );
			},
			function () use ( &$target_id ): void {
				array_map( static fn( int $id ) => wp_delete_post( $id, true ), array_filter( array( $target_id, $this->source_id ) ) );
				$this->source_id = 0;
			}
		);
	}

	/** @return array<int, WP_Post> */
	private function all_type_posts(): array {
		return get_posts( array_combine( array( 'post_type', 'post_status', 'numberposts' ), array( self::POST_TYPE, 'any', -1 ) ) );
	}
}
