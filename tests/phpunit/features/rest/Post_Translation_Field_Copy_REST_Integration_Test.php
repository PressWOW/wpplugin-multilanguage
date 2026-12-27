<?php
/**
 * Registered post-field copying through the public translation-creation route.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Database\After_Commit_Publications;
use PressWOW\MultiLanguage\Database\Schema;

/** Proves consumer fields are resolved at mutation time for private linked types. */
final class Post_Translation_Field_Copy_REST_Integration_Test extends WP_UnitTestCase {

	private const POST_TYPE = 'pwml_copy_item';
	private const META_KEY  = '_pwml_copy_setting';

	private Test_Language_Runtime $languages;

	private int $source_id = 0;

	private bool $mapper_fails = false;

	private bool $write_fails = false;

	/** @var array<int, array{source: int, target: int, language: string, translations: array<string, int>}> */
	private array $copy_contexts = array();

	public function set_up(): void {
		global $wp_rest_server;

		parent::set_up();
		After_Commit_Publications::discard_deferred( $GLOBALS['wpdb'] );
		delete_option( Test_Language_Runtime::OPTION );
		delete_option( Schema::VERSION_OPTION );
		pwmlang_activate();
		register_post_type(
			self::POST_TYPE,
			array(
				'public'       => false,
				'show_ui'      => true,
				'show_in_rest' => true,
				'supports'     => array( 'title', 'editor' ),
			)
		);
		foreach (
			get_posts(
				array(
					'post_type'   => self::POST_TYPE,
					'post_status' => 'any',
					'numberposts' => -1,
				)
			) as $stale_post
		) {
			wp_delete_post( $stale_post->ID, true );
		}
		$this->languages = Test_Service_Factory::languages();
		$this->languages->add( $this->language( 'en', 0 ) );
		$this->languages->add( $this->language( 'de', 1 ) );
		$this->languages->set_default( 'en' );
		$settings                                       = get_option( Test_Language_Runtime::OPTION, array() );
		$settings['post_type_modes'][ self::POST_TYPE ] = 'linked';
		$settings['field_selections']['post'][ self::POST_TYPE ] = array(
			'copy' => array(),
			'link' => array(),
		);
		update_option( Test_Language_Runtime::OPTION, $settings, false );
		wp_cache_flush();

		$wp_rest_server = rest_get_server();
		do_action( 'rest_api_init' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down(): void {
		remove_filter( 'pwmlang_post_fields', array( $this, 'register_fields' ), 10 );
		remove_filter( 'update_post_metadata', array( $this, 'fail_target_write' ), 10 );
		if ( $this->source_id > 0 ) {
			wp_delete_post( $this->source_id, true );
		}
		unregister_post_type( self::POST_TYPE );
		parent::tear_down();
	}

	public function test_autocommit_rest_creation_copies_exact_registered_values_and_publishes_before_success(): void {
		global $wpdb;

		$this->create_source();
		update_post_meta( $this->source_id, self::META_KEY, 'consumer setting' );
		update_post_meta( $this->source_id, '_pwml_copy_empty', '' );
		update_post_meta( $this->source_id, '_pwml_copy_false', false );

		// Register after the provider runtime graph already exists to exercise consumer load order.
		add_filter( 'pwmlang_post_fields', array( $this, 'register_fields' ), 10, 2 );
		$events   = array();
		$listener = static function ( string $kind, int $source, int $target, string $language, string $taxonomy ) use ( &$events ): void {
			$events[] = array(
				'kind'     => $kind,
				'source'   => $source,
				'target'   => $target,
				'language' => $language,
				'taxonomy' => $taxonomy,
				'copied'   => get_post_meta( $target, self::META_KEY, true ),
			);
		};
		add_action( 'pwmlang_translation_created', $listener, PHP_INT_MAX, 5 );
		$target_id = 0;

		try {
			self::assertSame( 'linked', pwmlang_get_post_type_mode( self::POST_TYPE ) );
			self::assertTrue( current_user_can( 'edit_post', $this->source_id ) );
			$wpdb->query( 'COMMIT' );
			After_Commit_Publications::flush_deferred( $wpdb );
			$wpdb->query( 'SET autocommit = 1' );
			$response = $this->create_translation();
			self::assertSame( 201, $response->get_status(), wp_json_encode( $response->get_data() ) );
			$target_id = (int) $response->get_data()['id'];
			self::assertSame( 'consumer setting', get_post_meta( $target_id, self::META_KEY, true ) );
			self::assertTrue( metadata_exists( 'post', $target_id, '_pwml_copy_empty' ) );
			self::assertSame( '', get_post_meta( $target_id, '_pwml_copy_empty', true ) );
			self::assertTrue( metadata_exists( 'post', $target_id, '_pwml_copy_false' ) );
			self::assertSame( '', get_post_meta( $target_id, '_pwml_copy_false', true ) );
			self::assertSame( 'de', pwmlang_get_post_language( $target_id ) );
			self::assertNotEmpty( $this->copy_contexts );
			foreach ( $this->copy_contexts as $copy_context ) {
				self::assertSame( $this->source_id, $copy_context['source'] );
				self::assertSame( $target_id, $copy_context['target'] );
				self::assertSame( 'de', $copy_context['language'] );
				self::assertSame(
					array(
						'de' => $target_id,
						'en' => $this->source_id,
					),
					$copy_context['translations'],
					'Copy and link mapping must run after target language and translation-group persistence.'
				);
			}
			self::assertSame(
				array(
					array(
						'kind'     => 'post',
						'source'   => $this->source_id,
						'target'   => $target_id,
						'language' => 'de',
						'taxonomy' => '',
						'copied'   => 'consumer setting',
					),
				),
				$events
			);
		} finally {
			remove_action( 'pwmlang_translation_created', $listener, PHP_INT_MAX );
			After_Commit_Publications::discard_deferred( $wpdb );
			if ( $target_id > 0 ) {
				wp_delete_post( $target_id, true );
			}
			if ( $this->source_id > 0 ) {
				wp_delete_post( $this->source_id, true );
				$this->source_id = 0;
			}
			$wpdb->query( 'SET autocommit = 0' );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_private_rest_creation_denial_leaves_no_target_or_copy(): void {
		$this->create_source();
		update_post_meta( $this->source_id, self::META_KEY, 'must not copy' );
		add_filter( 'pwmlang_post_fields', array( $this, 'register_fields' ), 10, 2 );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$response = $this->create_translation();

		self::assertSame( 404, $response->get_status(), wp_json_encode( $response->get_data() ) );
		self::assertSame( 'pwmlang_forbidden', $response->get_data()['code'] );
		self::assertCount(
			1,
			get_posts(
				array(
					'post_type'   => self::POST_TYPE,
					'post_status' => 'any',
					'numberposts' => -1,
				)
			)
		);
		self::assertSame( array(), pwmlang_get_post_translations( $this->source_id ) );
	}

	/** @dataProvider inactive_mode_provider */
	public function test_integrated_and_off_modes_do_not_create_or_copy_linked_translations( string $mode ): void {
		$this->create_source();
		update_post_meta( $this->source_id, self::META_KEY, 'must not copy' );
		add_filter( 'pwmlang_post_fields', array( $this, 'register_fields' ), 10, 2 );
		$settings                                       = get_option( Test_Language_Runtime::OPTION, array() );
		$settings['post_type_modes'][ self::POST_TYPE ] = $mode;
		update_option( Test_Language_Runtime::OPTION, $settings, false );
		wp_cache_flush();

		$response = $this->create_translation();

		self::assertSame( 404, $response->get_status(), wp_json_encode( $response->get_data() ) );
		self::assertSame( 'pwmlang_forbidden', $response->get_data()['code'] );
		self::assertCount(
			1,
			get_posts(
				array(
					'post_type'   => self::POST_TYPE,
					'post_status' => 'any',
					'numberposts' => -1,
				)
			)
		);
	}

	/** @return array<string, array{string}> */
	public function inactive_mode_provider(): array {
		return array(
			'integrated' => array( 'integrated' ),
			'off'        => array( 'off' ),
		);
	}

	public function test_caller_transaction_defers_created_event_and_discards_it_with_the_rolled_back_target(): void {
		global $wpdb;

		$this->create_source();
		update_post_meta( $this->source_id, self::META_KEY, 'rolled back' );
		add_filter( 'pwmlang_post_fields', array( $this, 'register_fields' ), 10, 2 );
		$events   = 0;
		$listener = static function () use ( &$events ): void {
			++$events;
		};
		add_action( 'pwmlang_translation_created', $listener );

		try {
			$response  = $this->create_translation();
			$target_id = (int) $response->get_data()['id'];
			self::assertSame( 201, $response->get_status(), wp_json_encode( $response->get_data() ) );
			self::assertSame( 'rolled back', get_post_meta( $target_id, self::META_KEY, true ) );
			self::assertSame( 0, $events );
			self::assertGreaterThan( 0, After_Commit_Publications::pending_publications( $wpdb ) );

			$wpdb->query( 'ROLLBACK' );
			After_Commit_Publications::discard_deferred( $wpdb );
			clean_post_cache( $target_id );
			self::assertNull( get_post( $target_id ) );
			self::assertSame( 0, $events );
			$this->source_id = 0;
		} finally {
			remove_action( 'pwmlang_translation_created', $listener );
			After_Commit_Publications::discard_deferred( $wpdb );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	/** @dataProvider copy_failure_provider */
	public function test_failed_registered_field_copy_leaves_no_partial_target_and_can_retry( string $failure ): void {
		global $wpdb;

		$this->create_source();
		update_post_meta( $this->source_id, self::META_KEY, 'retry value' );
		add_filter( 'pwmlang_post_fields', array( $this, 'register_fields' ), 10, 2 );
		if ( 'mapper' === $failure ) {
			$this->mapper_fails = true;
		} else {
			$this->write_fails = true;
			add_filter( 'update_post_metadata', array( $this, 'fail_target_write' ), 10, 5 );
		}
		$wpdb->query( 'COMMIT' );
		After_Commit_Publications::flush_deferred( $wpdb );
		$wpdb->query( 'SET autocommit = 1' );
		$target_id = 0;
		$events    = 0;
		$listener  = static function () use ( &$events ): void {
			++$events;
		};
		add_action( 'pwmlang_translation_created', $listener );

		try {
			$failed = $this->create_translation();
			self::assertSame( 500, $failed->get_status(), wp_json_encode( $failed->get_data() ) );
			self::assertSame( 0, $events );
			self::assertCount(
				1,
				get_posts(
					array(
						'post_type'   => self::POST_TYPE,
						'post_status' => 'any',
						'numberposts' => -1,
					)
				)
			);
			self::assertSame( array( 'en' => $this->source_id ), pwmlang_get_post_translations( $this->source_id ) );

			$this->mapper_fails = false;
			$this->write_fails  = false;
			$retry              = $this->create_translation();
			self::assertSame( 201, $retry->get_status(), wp_json_encode( $retry->get_data() ) );
			$target_id = (int) $retry->get_data()['id'];
			self::assertSame( 'retry value', get_post_meta( $target_id, self::META_KEY, true ) );
			self::assertSame( 1, $events );
		} finally {
			remove_action( 'pwmlang_translation_created', $listener );
			After_Commit_Publications::discard_deferred( $wpdb );
			if ( $target_id > 0 ) {
				wp_delete_post( $target_id, true );
			}
			if ( $this->source_id > 0 ) {
				wp_delete_post( $this->source_id, true );
				$this->source_id = 0;
			}
			$wpdb->query( 'SET autocommit = 0' );
			$wpdb->query( 'START TRANSACTION' );
		}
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
			$fields['consumer.setting'] = array(
				'key'      => 'consumer.setting',
				'label'    => 'Consumer setting',
				'storage'  => 'post_meta',
				'meta_key' => self::META_KEY,
				'copy'     => true,
				'link'     => true,
				'mapper'   => array( $this, 'map_value' ),
			);
			foreach ( array( 'empty', 'false' ) as $suffix ) {
				$fields[ 'consumer.' . $suffix ] = array(
					'key'       => 'consumer.' . $suffix,
					'label'     => 'Consumer ' . $suffix,
					'storage'   => 'post_meta',
					'meta_key'  => '_pwml_copy_' . $suffix,
					'copy'      => true,
					'link'      => false,
					'validator' => static function ( mixed $value ): bool {
						unset( $value );

						return false;
					},
				);
			}
		}

		return $fields;
	}

	public function map_value( mixed $value, int $source_id, int $target_id, string $target_language ): mixed {
		$this->copy_contexts[] = array(
			'source'       => $source_id,
			'target'       => $target_id,
			'language'     => pwmlang_get_post_language( $target_id ),
			'translations' => pwmlang_get_post_translations( $target_id ),
		);
		if ( pwmlang_get_post_language( $target_id ) !== $target_language ) {
			throw new RuntimeException( 'Target language was unavailable during registered-field mapping.' );
		}
		if ( $this->mapper_fails ) {
			throw new RuntimeException( 'Synthetic consumer mapper failure.' );
		}

		return $value;
	}

	public function fail_target_write( mixed $check, int $object_id, string $meta_key ): mixed {
		if ( $this->write_fails && self::META_KEY === $meta_key && $this->source_id !== $object_id ) {
			return false;
		}

		return $check;
	}

	private function create_translation(): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/pwmlang/v1/translations/posts/' . $this->source_id . '/create' );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$request->set_body_params( array( 'language' => 'de' ) );

		return rest_do_request( $request );
	}

	private function create_source(): void {
		global $wpdb;

		$this->source_id = self::factory()->post->create(
			array(
				'post_type'   => self::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'Private consumer source',
			)
		);
		$wpdb->update( $wpdb->posts, array( 'language' => 'en' ), array( 'ID' => $this->source_id ) );
	}

	/** @return array<string, mixed> */
	private function language( string $code, int $position ): array {
		return array(
			'code'        => $code,
			'locale'      => $code . '_CH',
			'name'        => strtoupper( $code ),
			'native_name' => strtoupper( $code ),
			'direction'   => 'ltr',
			'position'    => $position,
			'active'      => true,
			'flag'        => $code,
		);
	}
}
