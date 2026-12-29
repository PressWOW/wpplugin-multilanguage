<?php
/**
 * Shared term integration fixtures.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Context\Language_Context;
use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Database\After_Commit_Publications;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Database\Group_Lock;
use PressWOW\MultiLanguage\Database\Term_Identity_Reader;
use PressWOW\MultiLanguage\Database\Transaction;
use PressWOW\MultiLanguage\Languages\Language_Mutation_Barrier;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Sync\Field_Registry;
use PressWOW\MultiLanguage\Sync\Sync_Engine;
use PressWOW\MultiLanguage\Sync\Sync_Plan;
use PressWOW\MultiLanguage\Sync\Taxonomy_Assignment_Mapper;
use PressWOW\MultiLanguage\Terms\Authoritative_Relationship_Query_Authorization;
use PressWOW\MultiLanguage\Terms\Term_Assignment_Coordinator;
use PressWOW\MultiLanguage\Terms\Term_Assignment_Lock;
use PressWOW\MultiLanguage\Terms\Term_Collision_Filter;
use PressWOW\MultiLanguage\Terms\Term_Language_Hooks;
use PressWOW\MultiLanguage\Terms\Term_Translation_Creation_Service;
use PressWOW\MultiLanguage\Terms\Term_Translation_Mutation_Commands;
use PressWOW\MultiLanguage\Translations\Term_Translations;

/**
 * Builds isolated term integration service collaborators.
 */
abstract class Term_Test_Case extends Integration_Test_Case {

	use After_Commit_Assertion_Trait;

	protected wpdb $db;
	protected Test_Language_Runtime $languages;
	protected Content_Mode_Registry $types;
	protected Term_Translations $translations;
	protected Term_Language_Hooks $lifecycle;
	protected Term_Assignment_Coordinator $assignments;
	protected Authoritative_Relationship_Query_Authorization $relationship_query_authorization;
	protected Term_Translation_Creation_Service $creator;
	protected Term_Translation_Mutation_Commands $term_mutations;
	protected Term_Collision_Filter $collisions;

	public function set_up(): void {
		global $wpdb;

		parent::set_up();
		$this->db = $wpdb;
		wp_cache_flush();
		foreach ( array( 'pwmlang_post_translations', 'pwmlang_term_translations' ) as $table ) {
			$this->db->query( "DELETE FROM {$this->db->prefix}{$table}" );
		}

		$copy_fields = array_combine( array( 'copy', 'link' ), array( array( 'name', 'slug', 'description', 'parent' ), array() ) );
		$this->seed_languages( array( 'de', 'en', 'fr' ), 'de', array( 'post' => 'linked' ), array_fill_keys( array( 'category', 'post_tag' ), 'linked' ), array( 'term' => array( 'category' => $copy_fields ) ) );

		$this->languages                        = Test_Service_Factory::languages();
		$this->types                            = Test_Service_Factory::modes( $this->db );
		$term_repository                        = Explicit_Dependency_Test_Factory::terms( $this->db );
		$this->translations                     = Translation_Service_Test_Factory::terms( $term_repository, $this->languages->catalog, $this->languages->availability, new Cache_Versions(), $this->db );
		$assignment_lock                        = new Term_Assignment_Lock( $this->db );
		$this->relationship_query_authorization = new Authoritative_Relationship_Query_Authorization();
		$this->assignments                      = $this->build_assignment_coordinator( lock: $assignment_lock, auth: $this->relationship_query_authorization );
		$this->lifecycle                        = $this->build_language_hooks( assignment_lock: $assignment_lock );
		$this->collisions                       = new Term_Collision_Filter( $this->types, $this->lifecycle );

		$term_id_mapper = function ( int $term_id, string $taxonomy, string $language ): ?int {
			$source = $this->term_taxonomy_id( $term_id, $taxonomy );
			$target = 0 < $source ? $this->translations->get_translation( $source, $language ) : null;
			if ( null === $target ) {
				return null;
			}
			$mapped_id = (int) $this->db->get_var( $this->db->prepare( 'SELECT term_id FROM %i WHERE term_taxonomy_id = %d', $this->db->term_taxonomy, $target ) );
			return 0 < $mapped_id ? $mapped_id : null;
		};
		$sync           = new Sync_Engine( new Sync_Plan( new Field_Registry( $this->db, new Term_Identity_Reader( $this->db ), term_id_mapper: $term_id_mapper ), Explicit_Dependency_Test_Factory::settings( $this->db ) ), Explicit_Dependency_Test_Factory::posts( $this->db ), $term_repository, $this->languages->catalog, $this->languages->availability, new Group_Lock( $this->db ), $this->db );

		$this->creator        = new Term_Translation_Creation_Service( $this->types, $this->translations, $sync, $this->lifecycle, $assignment_lock );
		$this->term_mutations = new Term_Translation_Mutation_Commands( $this->types, $this->translations, $term_repository, $this->assignments, $this->lifecycle, $assignment_lock );
		foreach ( array( $this->collisions, $this->assignments, $this->translations ) as $service ) {
			$service->register_hooks();
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down(): void {
		$groups = array(
			array( $this->lifecycle, array( array( 'pre_insert_term', 'begin_request_insert', PHP_INT_MIN ), array( 'created_term', 'term_created', 1 ), array( 'edited_term', 'term_edited', 1 ), array( 'created_term', 'finish_request_write', PHP_INT_MAX ), array( 'edited_term', 'finish_request_write', PHP_INT_MAX ) ) ),
			array( $this->collisions, array( array( 'pre_insert_term', 'reject_direct_collision', PHP_INT_MIN + 1 ), array( 'pre_insert_term', 'release_rejected_insert', PHP_INT_MAX ), array( 'term_exists_default_query_args', 'scope_exists_query', 10 ), array( 'wp_insert_term_duplicate_term_check', 'filter_confidence_check', 10 ), array( 'pre_get_terms', 'scope_core_query', 0 ), array( 'terms_clauses', 'scope_collision_query', 1 ), array( 'wp_unique_term_slug', 'restore_cross_language_slug', PHP_INT_MAX ), array( 'shutdown', 'release_all_locks', PHP_INT_MAX ) ) ),
			array( $this->assignments, array( array( 'wp_get_object_terms_args', 'expose_authoritative_relationships', PHP_INT_MIN ), array( 'pre_get_terms', 'scope_assignment_query', 0 ), array( 'rest_api_init', 'register_rest_validation', 10 ), array( 'rest_request_after_callbacks', 'finish_rest_assignment', PHP_INT_MAX ), array( 'pwmlang_new_post_language', 'filter_new_post_language', PHP_INT_MIN ), array( 'rest_pre_insert_post', 'validate_rest_assignments', 10 ), array( 'add_term_relationship', 'guard_core_relationship', PHP_INT_MIN ), array( 'added_term_relationship', 'remove_blocked_relationship', PHP_INT_MAX ), array( 'delete_term_relationships', 'guard_core_removal', PHP_INT_MIN ), array( 'set_object_terms', 'finish_core_assignment', PHP_INT_MAX ), array( 'term_exists_default_query_args', 'expose_exact_term_identity', 0 ), array( 'shutdown', 'release_all_locks', PHP_INT_MAX ) ) ),
			array( $this->translations, array( array( 'delete_term', 'delete_term', 10 ) ) ),
		);
		foreach ( $groups as $group ) {
			foreach ( $group[1] as $hook ) {
				remove_filter( $hook[0], array( $group[0], $hook[1] ), $hook[2] );
			}
		}
		parent::tear_down();
	}

	protected function build_language_hooks( ?Term_Translations $translations = null, ?Transaction $transaction = null, ?Term_Assignment_Lock $assignment_lock = null, ?callable $before_created_initialization = null ): Term_Language_Hooks {
		return new Term_Language_Hooks( $this->types, $this->languages->catalog, $this->languages->availability, new Language_Mutation_Barrier( $this->db ), $translations ?? $this->translations, $transaction ?? $this->term_transaction(), $assignment_lock ?? new Term_Assignment_Lock( $this->db ), $this->assignments, $this->db, before_created_initialization: $before_created_initialization );
	}

	protected function term_transaction( ?callable $transaction_support = null, ?callable $transaction_state = null ): Transaction {
		return new Transaction( $this->db, array( $this->db->terms, $this->db->term_taxonomy, $this->db->term_relationships, $this->db->prefix . 'pwmlang_term_translations' ), $transaction_support, $transaction_state );
	}

	protected function build_assignment_coordinator( ?Scoped_Context $context = null, ?Transaction $transaction = null, ?Term_Assignment_Lock $lock = null, ?Authoritative_Relationship_Query_Authorization $auth = null ): Term_Assignment_Coordinator {
		return new Term_Assignment_Coordinator( $this->types, new Taxonomy_Assignment_Mapper( $this->db, $this->languages->availability ), $this->languages->catalog, $this->languages->availability, $context ?? new Scoped_Context( new Language_Context( null, false, 'test' ) ), $this->db, $transaction ?? $this->term_transaction(), $lock ?? new Term_Assignment_Lock( $this->db ), $auth ?? new Authoritative_Relationship_Query_Authorization() );
	}

	/** @return array<string, int|string> */
	protected function term_args( ?string $name = null, ?string $slug = null, ?string $description = null, ?int $parent_id = null, ?string $language = null ): array {
		return array_filter( array_combine( array( 'name', 'slug', 'description', 'parent', 'pwmlang_language' ), array( $name, $slug, $description, $parent_id, $language ) ), static fn( mixed $value ): bool => null !== $value );
	}

	/** @return array{term_id:int,term_taxonomy_id:int} */
	protected function insert_term( string $name, string $taxonomy, string $language, ?string $slug = null, ?int $parent_id = null, ?string $description = null ): array {
		$args   = $this->term_args( slug: $slug, description: $description, parent_id: $parent_id, language: $language );
		$result = $this->lifecycle->with_language( $language, static fn(): array|WP_Error => wp_insert_term( $name, $taxonomy, $args ) );
		self::assertIsArray( $result );
		return array_map( 'intval', $result );
	}

	protected function create_post_in_language( string $language ): int {
		$post_id = self::factory()->post->create();
		$this->set_post_language( $post_id, $language );
		return $post_id;
	}

	protected function link_terms( array $source, array $target, string $language, string $taxonomy = 'category' ): void {
		$this->translations->replace( $source['term_taxonomy_id'], $target['term_taxonomy_id'], $target['term_id'], $taxonomy, $language );
	}

	protected function term_language( int $term_id ): string {
		return (string) $this->db->get_var( $this->db->prepare( 'SELECT language FROM %i WHERE term_id = %d', $this->db->terms, $term_id ) );
	}

	protected function term_by_taxonomy_id( int $term_taxonomy_id, string $taxonomy ): WP_Term {
		$term = get_term( (int) $this->db->get_var( $this->db->prepare( 'SELECT term_id FROM %i WHERE term_taxonomy_id = %d AND taxonomy = %s', $this->db->term_taxonomy, $term_taxonomy_id, $taxonomy ) ), $taxonomy );
		self::assertInstanceOf( WP_Term::class, $term );
		return $term;
	}

	/** @return array<int, int> */
	protected function assigned_term_ids( int $post_id, string $taxonomy = 'category' ): array {
		return array_map( 'intval', $this->db->get_col( $this->db->prepare( 'SELECT tt.term_id FROM %i AS tr INNER JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id = %d AND tt.taxonomy = %s ORDER BY tt.term_id', $this->db->term_relationships, $this->db->term_taxonomy, $post_id, $taxonomy ) ) );
	}

	protected function assert_wp_error_code( mixed $result, string $code ): void {
		self::assertWPError( $result );
		self::assertSame( $code, $result->get_error_code() );
	}

	protected function assert_throws_runtime( string $message, callable $callback ): RuntimeException {
		try {
			$callback();
			self::fail( 'Expected RuntimeException: ' . $message );
		} catch ( RuntimeException $error ) {
			self::assertSame( $message, $error->getMessage() );
			return $error;
		}
	}

	protected function runtime_service( string $class_name ): object {
		foreach ( pwmlang_test_runtime_services() as $service ) {
			if ( $service instanceof $class_name ) {
				return $service;
			}
		}
		self::fail( 'Runtime service not found: ' . $class_name );
	}

	protected function assignment_lock_name( string $key ): string {
		return 'pwmlang-assign-' . substr( hash( 'sha256', $key ), 0, 48 );
	}

	protected function assert_lock_free( string $lock_name, ?wpdb $observer = null ): void {
		$observer ??= new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		self::assertSame( 1, (int) $observer->get_var( $observer->prepare( 'SELECT GET_LOCK(%s, %d)', $lock_name, 0 ) ) );
		$observer->get_var( $observer->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
	}

	protected function assert_collision_lock_free( string $taxonomy, int $parent_id, string $language, ?wpdb $observer = null ): void {
		$this->assert_lock_free( Term_Language_Hooks::collision_lock_name( $taxonomy, $parent_id, $language ), $observer );
	}

	protected function commit_for_race(): void {
		$this->db->query( 'COMMIT' );
		After_Commit_Publications::flush_deferred( $this->db );
		$this->db->query( 'COMMIT' );
	}

	protected function worker_args( array $operation, string $ready, string $release, string $result ): array {
		return array( ABSPATH, dirname( __DIR__, 4 ), DB_HOST, DB_USER, DB_PASSWORD, DB_NAME, $this->db->prefix, (string) get_current_user_id(), wp_json_encode( $operation, JSON_THROW_ON_ERROR ), $ready, $release, $result );
	}

	protected function read_worker_outcome( string $file ): array {
		self::assertFileExists( $file );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading local IPC worker output file.
		return json_decode( (string) file_get_contents( $file ), true, 512, JSON_THROW_ON_ERROR );
	}
}
