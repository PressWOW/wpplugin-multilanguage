<?php
/**
 * Term synchronization integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Database\Group_Lock;
use PressWOW\MultiLanguage\Database\Schema;
use PressWOW\MultiLanguage\Database\Term_Identity_Reader;
use PressWOW\MultiLanguage\Database\Term_Translation_Repository;
use PressWOW\MultiLanguage\Database\Transaction;
use PressWOW\MultiLanguage\Sync\Adapters\Term_Field_Adapter;
use PressWOW\MultiLanguage\Sync\Field_Registry;
use PressWOW\MultiLanguage\Sync\Sync_Engine;
use PressWOW\MultiLanguage\Sync\Sync_Plan;

final class Term_Synchronization_Integration_Test extends WP_UnitTestCase {

	private Test_Language_Runtime $languages;

	private Term_Translation_Repository $terms;

	public function set_up(): void {
		global $wpdb;

		parent::set_up();
		delete_option( Test_Language_Runtime::OPTION );
		delete_option( Sync_Engine::OPTION );
		wp_cache_flush();
		delete_option( Schema::VERSION_OPTION );
		pwmlang_activate();
		$wpdb->query( "DELETE FROM {$wpdb->prefix}pwmlang_term_translations" );
		$this->languages = Test_Service_Factory::languages();
		foreach ( array( 'de', 'en' ) as $position => $code ) {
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
		$this->terms = Explicit_Dependency_Test_Factory::terms( $wpdb );
	}

	public function test_term_copy_and_bidirectional_text_link_preserve_stored_values(): void {
		$de    = self::factory()->term->create_and_get(
			array(
				'taxonomy'    => 'category',
				'name'        => 'Möbel & Mehr',
				'slug'        => 'moebel',
				'description' => '<strong>Exact</strong> &amp;',
			)
		);
		$en    = self::factory()->term->create_and_get(
			array(
				'taxonomy'    => 'category',
				'name'        => 'Furniture',
				'slug'        => 'furniture',
				'description' => 'Old',
			)
		);
		$de_tt = $this->tt_id( $de->term_id );
		$en_tt = $this->tt_id( $en->term_id );
		$this->terms->insert_member( $de_tt, $de->term_id, 'category', 'de' );
		$this->terms->insert_member(
			$en_tt,
			$en->term_id,
			'category',
			'en',
			(string) $this->terms->find_by_object( $de_tt )['group_id']
		);
		$this->set_fields( array( 'name', 'description' ), array( 'name', 'description' ) );
		global $wpdb;
		$exact = 'Path C:\\Docs\\file "Quoted"';
		$wpdb->update(
			$wpdb->term_taxonomy,
			array( 'description' => $exact ),
			array( 'term_taxonomy_id' => $de_tt )
		);
		clean_term_cache( $de->term_id, 'category' );
		$engine = $this->engine();

		$engine->copy_term( $de_tt, $en_tt, 'category' );
		$original = get_term( $de->term_id, 'category' );
		$copied   = get_term( $en->term_id, 'category' );
		self::assertSame( $original->name, $copied->name );
		self::assertSame( $original->description, $copied->description );
		self::assertSame(
			$exact,
			(string) $wpdb->get_var(
				$wpdb->prepare( 'SELECT description FROM %i WHERE term_taxonomy_id = %d', $wpdb->term_taxonomy, $en_tt )
			)
		);

		$wpdb->update(
			$wpdb->term_taxonomy,
			array( 'description' => 'English &amp; exact' ),
			array( 'term_taxonomy_id' => $en_tt )
		);
		clean_term_cache( $en->term_id, 'category' );
		$engine->synchronize_term_as_system( $en_tt, 'category', array( 'description' ) );
		self::assertSame( 'English &amp; exact', get_term( $de->term_id, 'category' )->description );
	}

	public function test_user_term_propagation_requires_the_exact_target_edit_capability(): void {
		$source    = self::factory()->term->create_and_get(
			array(
				'taxonomy'    => 'category',
				'description' => 'Source value',
			)
		);
		$target    = self::factory()->term->create_and_get(
			array(
				'taxonomy'    => 'category',
				'description' => 'Target value',
			)
		);
		$source_tt = $this->tt_id( $source->term_id );
		$target_tt = $this->tt_id( $target->term_id );
		$this->group_terms( $source_tt, $source->term_id, $target_tt, $target->term_id );
		$this->set_fields( array(), array( 'description' ) );

		$user_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $user_id );
		$deny_exact = static function ( array $caps, string $cap, int $mapped_user_id, array $args ) use ( $target, $user_id ): array {
			if ( 'edit_term' === $cap && $mapped_user_id === $user_id && (int) ( $args[0] ?? 0 ) === $target->term_id ) {
				return array( 'do_not_allow' );
			}

			return $caps;
		};
		add_filter( 'map_meta_cap', $deny_exact, 10, 4 );
		try {
			self::assertNull(
				$this->engine()->synchronize_term( $source_tt, 'category', array( 'description' ) )
			);
		} finally {
			remove_filter( 'map_meta_cap', $deny_exact, 10 );
		}
		self::assertSame( 'Target value', get_term( $target->term_id, 'category' )->description );

		$system_result = $this->engine()->synchronize_term_as_system( $source_tt, 'category', array( 'description' ) );
		self::assertIsArray( $system_result );
		self::assertSame( 'Source value', get_term( $target->term_id, 'category' )->description );
	}

	public function test_linked_name_write_preserves_an_intentional_duplicate_slug(): void {
		global $wpdb;

		$source = self::factory()->term->create_and_get(
			array(
				'taxonomy' => 'category',
				'name'     => 'Linked source',
				'slug'     => 'linked-source',
			)
		);
		$target = self::factory()->term->create_and_get(
			array(
				'taxonomy' => 'category',
				'name'     => 'Linked target',
				'slug'     => 'linked-target',
			)
		);
		$wpdb->update(
			$wpdb->terms,
			array(
				'slug'     => 'linked-source',
				'language' => 'en',
			),
			array( 'term_id' => $target->term_id )
		);
		$wpdb->update(
			$wpdb->terms,
			array( 'language' => 'de' ),
			array( 'term_id' => $source->term_id )
		);
		clean_term_cache( $source->term_id, 'category' );
		clean_term_cache( $target->term_id, 'category' );

		$adapter = new Term_Field_Adapter( 'name', $wpdb );
		$adapter->write( $this->tt_id( $target->term_id ), 'Linked source' );

		$updated = get_term( $target->term_id, 'category' );
		self::assertInstanceOf( WP_Term::class, $updated );
		self::assertSame( 'Linked source', $updated->name );
		self::assertSame( 'linked-source', $updated->slug );
		self::assertSame( 'linked-source', $source->slug );
	}

	public function test_term_synchronized_event_uses_public_ids_and_taxonomy(): void {
		global $wpdb;

		$de    = self::factory()->term->create_and_get(
			array(
				'taxonomy' => 'category',
				'name'     => 'Ereignis DE',
			)
		);
		$en    = self::factory()->term->create_and_get(
			array(
				'taxonomy' => 'category',
				'name'     => 'Event EN',
			)
		);
		$de_tt = $this->tt_id( $de->term_id );
		$en_tt = $this->tt_id( $en->term_id );
		$this->group_terms( $de_tt, $de->term_id, $en_tt, $en->term_id );
		$this->set_fields( array(), array( 'description' ) );
		$wpdb->query( 'COMMIT' );
		\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
		$events = array();
		$listen = static function ( string $kind, int $source, array $targets, array $fields, string $operation, string $taxonomy ) use ( &$events ): void {
			$events[] = array(
				'kind'      => $kind,
				'source'    => $source,
				'targets'   => $targets,
				'fields'    => $fields,
				'operation' => $operation,
				'taxonomy'  => $taxonomy,
			);
		};
		add_action( 'pwmlang_object_synchronized', $listen, 10, 6 );
		$wpdb->update(
			$wpdb->term_taxonomy,
			array( 'description' => 'Synchronized' ),
			array( 'term_taxonomy_id' => $de_tt )
		);
		clean_term_cache( $de->term_id, 'category' );
		try {
			$result = $this->engine()->synchronize_term_as_system( $de_tt, 'category', array( 'description' ) );
			self::assertIsArray( $result );
			if ( ( new Transaction( $wpdb ) )->is_active() ) {
				$wpdb->query( 'COMMIT' );
			}
			\PressWOW\MultiLanguage\Database\After_Commit_Publications::flush_deferred( $wpdb );
			self::assertCount( 1, $events );
			self::assertSame( 'term', $events[0]['kind'] );
			self::assertSame( $de->term_id, $events[0]['source'] );
			self::assertSame( array( $en->term_id ), $events[0]['targets'] );
			self::assertSame( array( 'description' ), $events[0]['fields'] );
			self::assertNotSame( '', $events[0]['operation'] );
			self::assertSame( 'category', $events[0]['taxonomy'] );
			wp_delete_term( $en->term_id, 'category' );
			wp_delete_term( $de->term_id, 'category' );
		} finally {
			remove_action( 'pwmlang_object_synchronized', $listen, 10 );
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_registered_term_mapper_receives_public_term_ids_and_filter_taxonomy(): void {
		$de    = self::factory()->term->create_and_get(
			array(
				'taxonomy' => 'category',
				'name'     => 'Mapper DE',
			)
		);
		$en    = self::factory()->term->create_and_get(
			array(
				'taxonomy' => 'category',
				'name'     => 'Mapper EN',
			)
		);
		$de_tt = $this->tt_id( $de->term_id );
		$en_tt = $this->tt_id( $en->term_id );
		$this->group_terms( $de_tt, $de->term_id, $en_tt, $en->term_id );
		update_term_meta( $de->term_id, '_mapped_reference', 'stored' );
		$this->set_fields( array( 'mapped_reference' ), array() );

		$received = array();
		$filter   = static function ( array $fields, string $taxonomy ) use ( &$received ): array {
			$fields['mapped_reference'] = array(
				'key'      => 'mapped_reference',
				'label'    => 'Mapped reference',
				'storage'  => 'term_meta',
				'meta_key' => '_mapped_reference',
				'copy'     => true,
				'link'     => true,
				'mapper'   => static function ( mixed $value, int $source_id, int $target_id, string $language ) use ( &$received, $taxonomy ): string {
					$received = array(
						'value'     => $value,
						'source_id' => $source_id,
						'target_id' => $target_id,
						'language'  => $language,
						'taxonomy'  => $taxonomy,
					);

					return (string) $value . ':' . $taxonomy . ':' . $language;
				},
			);

			return $fields;
		};
		add_filter( 'pwmlang_term_fields', $filter, 10, 2 );
		try {
			global $wpdb;
			$this->engine(
				new Field_Registry( $wpdb, new Term_Identity_Reader( $wpdb ) )
			)->copy_term( $de_tt, $en_tt, 'category' );
		} finally {
			remove_filter( 'pwmlang_term_fields', $filter, 10 );
		}

		self::assertSame( 'stored', $received['value'] );
		self::assertSame( $de->term_id, $received['source_id'] );
		self::assertSame( $en->term_id, $received['target_id'] );
		self::assertSame( 'en', $received['language'] );
		self::assertSame( 'category', $received['taxonomy'] );
		self::assertSame( 'stored:category:en', get_term_meta( $en->term_id, '_mapped_reference', true ) );
	}

	public function test_term_parent_maps_to_target_language_and_missing_parent_becomes_zero(): void {
		$parent_de    = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$parent_en    = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$child_de     = self::factory()->term->create_and_get(
			array(
				'taxonomy' => 'category',
				'parent'   => $parent_de->term_id,
			)
		);
		$child_en     = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		$parent_de_tt = $this->tt_id( $parent_de->term_id );
		$parent_en_tt = $this->tt_id( $parent_en->term_id );
		$child_de_tt  = $this->tt_id( $child_de->term_id );
		$child_en_tt  = $this->tt_id( $child_en->term_id );
		$this->group_terms( $parent_de_tt, $parent_de->term_id, $parent_en_tt, $parent_en->term_id );
		$this->group_terms( $child_de_tt, $child_de->term_id, $child_en_tt, $child_en->term_id );
		$this->set_fields( array( 'parent' ), array() );

		$this->engine()->copy_term( $child_de_tt, $child_en_tt, 'category' );
		self::assertSame( $parent_en->term_id, get_term( $child_en->term_id, 'category' )->parent );

		$ungrouped = self::factory()->term->create_and_get( array( 'taxonomy' => 'category' ) );
		wp_update_term( $child_de->term_id, 'category', array( 'parent' => $ungrouped->term_id ) );
		$this->engine()->copy_term( $child_de_tt, $child_en_tt, 'category' );
		self::assertSame( 0, get_term( $child_en->term_id, 'category' )->parent );
	}

	private function engine( ?Field_Registry $registry = null ): Sync_Engine {
		global $wpdb;

		$term_mapper = function ( int $term_id, string $taxonomy, string $language ): ?int {
			$tt_id = $this->tt_id( $term_id, $taxonomy );
			$row   = $this->terms->find_by_object( $tt_id );
			if ( null === $row ) {
				return null;
			}
			foreach ( $this->terms->find_group( (string) $row['group_id'] ) as $member ) {
				if ( $language === (string) $member['language'] ) {
					return (int) $member['term_id'];
				}
			}

			return null;
		};
		$registry   = $registry ?? new Field_Registry(
			$wpdb,
			new Term_Identity_Reader( $wpdb ),
			term_id_mapper: $term_mapper
		);
		$plan       = new Sync_Plan( $registry, Explicit_Dependency_Test_Factory::settings() );
		$posts      = Explicit_Dependency_Test_Factory::posts( $wpdb );
		$group_lock = new Group_Lock( $wpdb );
		return new Sync_Engine(
			$plan,
			$posts,
			$this->terms,
			$this->languages->catalog,
			$this->languages->availability,
			$group_lock,
			$wpdb
		);
	}

	private function group_terms( int $de_tt, int $de_id, int $en_tt, int $en_id ): void {
		$this->terms->insert_member( $de_tt, $de_id, 'category', 'de' );
		$this->terms->insert_member(
			$en_tt,
			$en_id,
			'category',
			'en',
			(string) $this->terms->find_by_object( $de_tt )['group_id']
		);
	}

	/**
	 * @param array<int, string> $copy Copy selections.
	 * @param array<int, string> $link Link selections.
	 */
	private function set_fields( array $copy, array $link ): void {
		$settings = get_option( Test_Language_Runtime::OPTION, array() );
		$settings['field_selections']['term']['category'] = compact( 'copy', 'link' );
		update_option( Test_Language_Runtime::OPTION, $settings, false );
	}

	private function tt_id( int $term_id, string $taxonomy = 'category' ): int {
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT term_taxonomy_id FROM %i WHERE term_id = %d AND taxonomy = %s',
				$wpdb->term_taxonomy,
				$term_id,
				$taxonomy
			)
		);
	}
}
