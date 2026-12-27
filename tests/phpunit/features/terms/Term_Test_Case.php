<?php
/**
 * Shared term integration fixtures.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Context\Language_Context;
use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Database\Group_Lock;
use PressWOW\MultiLanguage\Database\Schema;
use PressWOW\MultiLanguage\Database\Term_Identity_Reader;
use PressWOW\MultiLanguage\Database\Transaction;
use PressWOW\MultiLanguage\Jobs\Job_Store;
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
abstract class Term_Test_Case extends WP_UnitTestCase {

	protected Test_Language_Runtime $languages;

	protected Content_Mode_Registry $types;

	protected Term_Translations $translations;

	protected Term_Language_Hooks $lifecycle;

	protected Term_Language_Hooks $language_hooks;

	protected Term_Assignment_Coordinator $assignments;

	protected Term_Assignment_Coordinator $assignment_coordinator;

	protected Authoritative_Relationship_Query_Authorization $relationship_query_authorization;

	protected Term_Translation_Creation_Service $creator;

	protected Term_Translation_Mutation_Commands $term_mutations;

	protected Term_Collision_Filter $collisions;

	public function set_up(): void {
		global $wpdb;

		parent::set_up();
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::discard_deferred( $wpdb );
		delete_option( Test_Language_Runtime::OPTION );
		delete_option( Job_Store::OPTION );
		delete_option( Sync_Engine::OPTION );
		delete_option( Schema::VERSION_OPTION );
		wp_cache_flush();
		pwmlang_activate();
		$wpdb->query( "DELETE FROM {$wpdb->prefix}pwmlang_post_translations" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}pwmlang_term_translations" );

		$this->languages = Test_Service_Factory::languages();
		foreach ( array( 'de', 'en', 'fr' ) as $position => $code ) {
			$this->languages->add(
				array(
					'code'        => $code,
					'locale'      => $code . '_CH',
					'name'        => strtoupper( $code ),
					'native_name' => strtoupper( $code ),
					'direction'   => 'ltr',
					'position'    => $position,
					'active'      => true,
					'flag'        => $code,
				)
			);
		}
		$this->languages->set_default( 'de' );
		$settings                                       = get_option( Test_Language_Runtime::OPTION, array() );
		$settings['post_type_modes']                    = array( 'post' => 'linked' );
		$settings['taxonomy_modes']                     = array(
			'category' => 'linked',
			'post_tag' => 'linked',
		);
		$settings['field_selections']['term']['category'] = array(
			'copy' => array( 'name', 'slug', 'description', 'parent' ),
			'link' => array(),
		);
		update_option( Test_Language_Runtime::OPTION, $settings, false );

		$this->types        = Test_Service_Factory::modes( $wpdb );
		$term_repository    = Explicit_Dependency_Test_Factory::terms( $wpdb );
		$this->translations = Translation_Service_Test_Factory::terms( $term_repository, $this->languages->catalog, $this->languages->availability, new Cache_Versions(), $wpdb );
		$mapper             = new Taxonomy_Assignment_Mapper( $wpdb, $this->languages->availability );

		$assignment_lock      = $this->configure_assignment_services( $mapper );
		$this->language_hooks = new Term_Language_Hooks(
			$this->types,
			$this->languages->catalog,
			$this->languages->availability,
			new Language_Mutation_Barrier( $wpdb ),
			$this->translations,
			new Transaction(
				$wpdb,
				array(
					$wpdb->terms,
					$wpdb->term_taxonomy,
					$wpdb->term_relationships,
					$wpdb->prefix . 'pwmlang_term_translations',
				)
			),
			$assignment_lock,
			$this->assignment_coordinator,
			$wpdb
		);
		$this->lifecycle      = $this->language_hooks;
		$this->collisions     = new Term_Collision_Filter( $this->types, $this->language_hooks );

		$term_id_mapper  = function ( int $term_id, string $taxonomy, string $language ) use ( $wpdb ): ?int {
			$query  = $wpdb->prepare(
				'SELECT term_taxonomy_id FROM %i WHERE term_id = %d AND taxonomy = %s',
				$wpdb->term_taxonomy,
				$term_id,
				$taxonomy
			);
			$source = (int) $wpdb->get_var( $query );
			$target = 0 < $source ? $this->translations->get_translation( $source, $language ) : null;
			if ( null === $target ) {
				return null;
			}
			$query = $wpdb->prepare(
				'SELECT term_id FROM %i WHERE term_taxonomy_id = %d',
				$wpdb->term_taxonomy,
				$target
			);

			return (int) $wpdb->get_var( $query ) ?: null;
		};
		$sync_plan       = new Sync_Plan(
			new Field_Registry( $wpdb, new Term_Identity_Reader( $wpdb ), term_id_mapper: $term_id_mapper ),
			Explicit_Dependency_Test_Factory::settings( $wpdb )
		);
		$post_repository = Explicit_Dependency_Test_Factory::posts( $wpdb );
		$group_lock      = new Group_Lock( $wpdb );
		$sync            = new Sync_Engine(
			$sync_plan,
			$post_repository,
			$term_repository,
			$this->languages->catalog,
			$this->languages->availability,
			$group_lock,
			$wpdb
		);
		$this->creator        = new Term_Translation_Creation_Service(
			$this->types,
			$this->translations,
			$sync,
			$this->language_hooks,
			$assignment_lock
		);
		$this->term_mutations = new Term_Translation_Mutation_Commands(
			$this->types,
			$this->translations,
			$term_repository,
			$this->assignment_coordinator,
			$this->language_hooks,
			$assignment_lock
		);
		$this->collisions->register_hooks();
		$this->assignment_coordinator->register_hooks();
		$this->translations->register_hooks();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down(): void {
		remove_filter( 'pre_insert_term', array( $this->language_hooks, 'begin_request_insert' ), PHP_INT_MIN );
		remove_filter( 'pre_insert_term', array( $this->collisions, 'reject_direct_collision' ), PHP_INT_MIN + 1 );
		remove_filter( 'pre_insert_term', array( $this->collisions, 'release_rejected_insert' ), PHP_INT_MAX );
		remove_filter( 'term_exists_default_query_args', array( $this->collisions, 'scope_exists_query' ), 10 );
		remove_filter( 'wp_insert_term_duplicate_term_check', array( $this->collisions, 'filter_confidence_check' ), 10 );
		remove_action( 'pre_get_terms', array( $this->collisions, 'scope_core_query' ), 0 );
		$this->remove_assignment_hooks( $this->assignment_coordinator );
		remove_action( 'created_term', array( $this->language_hooks, 'term_created' ), 1 );
		remove_action( 'edited_term', array( $this->language_hooks, 'term_edited' ), 1 );
		remove_action( 'created_term', array( $this->language_hooks, 'finish_request_write' ), PHP_INT_MAX );
		remove_action( 'edited_term', array( $this->language_hooks, 'finish_request_write' ), PHP_INT_MAX );
		remove_filter( 'terms_clauses', array( $this->collisions, 'scope_collision_query' ), 1 );
		remove_filter( 'wp_unique_term_slug', array( $this->collisions, 'restore_cross_language_slug' ), PHP_INT_MAX );
		remove_action( 'shutdown', array( $this->collisions, 'release_all_locks' ), PHP_INT_MAX );
		remove_action( 'delete_term', array( $this->translations, 'delete_term' ), 10 );
		parent::tear_down();
	}

	/**
	 * Build the shared assignment coordinator with explicit collaborators.
	 */
	protected function configure_assignment_services(
		Taxonomy_Assignment_Mapper $mapper,
		?Scoped_Context $context = null,
		?Transaction $transaction = null
	): Term_Assignment_Lock {
		global $wpdb;

		$assignment_lock                        = new Term_Assignment_Lock( $wpdb );
		$this->relationship_query_authorization = new Authoritative_Relationship_Query_Authorization();
		$this->assignment_coordinator           = new Term_Assignment_Coordinator(
			$this->types,
			$mapper,
			$this->languages->catalog,
			$this->languages->availability,
			$context ?? new Scoped_Context( new Language_Context( null, false, 'test' ) ),
			$wpdb,
			$transaction ?? new Transaction(
				$wpdb,
				array(
					$wpdb->terms,
					$wpdb->term_taxonomy,
					$wpdb->term_relationships,
					$wpdb->prefix . 'pwmlang_term_translations',
				)
			),
			$assignment_lock,
			$this->relationship_query_authorization
		);
		$this->assignments                      = $this->assignment_coordinator;

		return $assignment_lock;
	}

	protected function remove_assignment_hooks( Term_Assignment_Coordinator $coordinator ): void {
		remove_filter( 'wp_get_object_terms_args', array( $coordinator, 'expose_authoritative_relationships' ), PHP_INT_MIN );
		remove_action( 'pre_get_terms', array( $coordinator, 'scope_assignment_query' ), 0 );
		remove_action( 'rest_api_init', array( $coordinator, 'register_rest_validation' ) );
		remove_filter( 'rest_request_after_callbacks', array( $coordinator, 'finish_rest_assignment' ), PHP_INT_MAX );
		remove_filter( 'pwmlang_new_post_language', array( $coordinator, 'filter_new_post_language' ), PHP_INT_MIN );
		remove_filter( 'rest_pre_insert_post', array( $coordinator, 'validate_rest_assignments' ), 10 );
		remove_action( 'add_term_relationship', array( $coordinator, 'guard_core_relationship' ), PHP_INT_MIN );
		remove_action( 'added_term_relationship', array( $coordinator, 'remove_blocked_relationship' ), PHP_INT_MAX );
		remove_action( 'delete_term_relationships', array( $coordinator, 'guard_core_removal' ), PHP_INT_MIN );
		remove_action( 'set_object_terms', array( $coordinator, 'finish_core_assignment' ), PHP_INT_MAX );
		remove_filter( 'term_exists_default_query_args', array( $coordinator, 'expose_exact_term_identity' ), 0 );
		remove_action( 'shutdown', array( $coordinator, 'release_all_locks' ), PHP_INT_MAX );
	}

	/**
	 * @return array{term_id:int,term_taxonomy_id:int}
	 */
	protected function insert_term( string $name, string $taxonomy, string $language, array $args = array() ): array {
		$result = $this->lifecycle->with_language(
			$language,
			static fn(): array|WP_Error => wp_insert_term(
				$name,
				$taxonomy,
				array_merge( $args, array( 'pwmlang_language' => $language ) )
			)
		);
		self::assertIsArray( $result );

		return array_map( 'intval', $result );
	}

	protected function term_language( int $term_id ): string {
		global $wpdb;
		$query = $wpdb->prepare( 'SELECT language FROM %i WHERE term_id = %d', $wpdb->terms, $term_id );

		return (string) $wpdb->get_var( $query );
	}

	protected function term_by_taxonomy_id( int $term_taxonomy_id, string $taxonomy ): WP_Term {
		global $wpdb;
		$query   = $wpdb->prepare(
			'SELECT term_id FROM %i WHERE term_taxonomy_id = %d AND taxonomy = %s',
			$wpdb->term_taxonomy,
			$term_taxonomy_id,
			$taxonomy
		);
		$term_id = (int) $wpdb->get_var( $query );
		$term    = get_term( $term_id, $taxonomy );
		self::assertInstanceOf( WP_Term::class, $term );

		return $term;
	}
}
