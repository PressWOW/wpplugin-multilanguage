<?php
/**
 * Term synchronization integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Database\After_Commit_Publications;
use PressWOW\MultiLanguage\Database\Group_Lock;
use PressWOW\MultiLanguage\Database\Term_Identity_Reader;
use PressWOW\MultiLanguage\Database\Term_Translation_Repository;
use PressWOW\MultiLanguage\Database\Transaction;
use PressWOW\MultiLanguage\Sync\Adapters\Term_Field_Adapter;
use PressWOW\MultiLanguage\Sync\Field_Registry;
use PressWOW\MultiLanguage\Sync\Sync_Engine;
use PressWOW\MultiLanguage\Sync\Sync_Plan;

final class Term_Synchronization_Integration_Test extends Integration_Test_Case {

	use After_Commit_Assertion_Trait;

	private Test_Language_Runtime $languages;

	private Term_Translation_Repository $terms;

	public function set_up(): void {
		global $wpdb;

		parent::set_up();
		wp_cache_flush();
		$wpdb->query( "DELETE FROM {$wpdb->prefix}pwmlang_term_translations" );
		$this->seed_languages( array( 'de', 'en' ), 'de' );

		$this->languages = Test_Service_Factory::languages();
		$this->terms     = Explicit_Dependency_Test_Factory::terms( $wpdb );
	}

	public function test_term_copy_and_bidirectional_text_link_preserve_stored_values(): void {
		global $wpdb;

		$pair = $this->create_linked_term_pair( 'Möbel & Mehr', 'Furniture', '<strong>Exact</strong> &amp;', 'Old', 'moebel', 'furniture' );
		$this->set_fields( array( 'name', 'description' ), array( 'name', 'description' ) );

		$exact = 'Path C:\\Docs\\file "Quoted"';
		$this->set_raw_description( $pair['de']->term_id, $pair['de_tt'], $exact );
		$engine = $this->engine();

		$engine->copy_term( $pair['de_tt'], $pair['en_tt'], 'category' );
		$original = get_term( $pair['de']->term_id, 'category' );
		$copied   = get_term( $pair['en']->term_id, 'category' );
		self::assertSame( $original->name, $copied->name );
		self::assertSame( $original->description, $copied->description );
		self::assertSame( $exact, (string) $wpdb->get_var( $wpdb->prepare( 'SELECT description FROM %i WHERE term_taxonomy_id = %d', $wpdb->term_taxonomy, $pair['en_tt'] ) ) );

		$this->set_raw_description( $pair['en']->term_id, $pair['en_tt'], 'English &amp; exact' );
		$engine->synchronize_term_as_system( $pair['en_tt'], 'category', array( 'description' ) );
		self::assertSame( 'English &amp; exact', get_term( $pair['de']->term_id, 'category' )->description );
	}

	public function test_wp_update_term_propagates_linked_fields_through_sync_hooks(): void {
		$fields = array( 'term' => array( 'category' => array_combine( array( 'copy', 'link' ), array( array(), array( 'description' ) ) ) ) );
		$this->seed_languages( array( 'de', 'en' ), 'de', array(), array( 'category' => 'linked' ), $fields );
		wp_cache_flush();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$de = self::factory()->term->create_and_get( array_combine( array( 'taxonomy', 'name', 'description' ), array( 'category', 'Hook DE', 'Initial DE' ) ) );
		$en = self::factory()->term->create_and_get( array_combine( array( 'taxonomy', 'name', 'description' ), array( 'category', 'Hook EN', 'Initial EN' ) ) );
		self::assertInstanceOf( WP_Term::class, $de );
		self::assertInstanceOf( WP_Term::class, $en );
		$this->seed_term_group( 'category', array_combine( array( 'de', 'en' ), array( $de->term_id, $en->term_id ) ) );

		self::assertIsArray( wp_update_term( $de->term_id, 'category', array( 'description' => 'Propagated via edited_term hook' ) ) );
		self::assertSame( 'Propagated via edited_term hook', get_term( $en->term_id, 'category' )->description );
		self::assertSame( 'Hook EN', get_term( $en->term_id, 'category' )->name );

		$this->seed_languages( array( 'de', 'en' ), 'de', array(), array( 'category' => 'integrated' ), $fields );
		wp_cache_flush();
		self::assertIsArray( wp_update_term( $de->term_id, 'category', array( 'description' => 'Not propagated in integrated mode' ) ) );
		self::assertSame( 'Propagated via edited_term hook', get_term( $en->term_id, 'category' )->description );
	}

	public function test_user_term_propagation_requires_the_exact_target_edit_capability(): void {
		$pair = $this->create_linked_term_pair( '', '', 'Source value', 'Target value' );
		$this->set_fields( array(), array( 'description' ) );

		$user_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $user_id );
		$denied = $this->with_filter(
			'map_meta_cap',
			static fn( array $caps, string $cap, int $mapped_user_id, array $args ): array => ( 'edit_term' === $cap && $mapped_user_id === $user_id && (int) ( $args[0] ?? 0 ) === $pair['en']->term_id )
				? array( 'do_not_allow' )
				: $caps,
			fn(): ?array => $this->engine()->synchronize_term( $pair['de_tt'], 'category', array( 'description' ) ),
			10,
			4
		);
		self::assertNull( $denied );
		self::assertSame( 'Target value', get_term( $pair['en']->term_id, 'category' )->description );

		self::assertIsArray( $this->engine()->synchronize_term_as_system( $pair['de_tt'], 'category', array( 'description' ) ) );
		self::assertSame( 'Source value', get_term( $pair['en']->term_id, 'category' )->description );
	}

	public function test_linked_name_write_preserves_an_intentional_duplicate_slug(): void {
		global $wpdb;

		$source = self::factory()->term->create_and_get( array_combine( array( 'taxonomy', 'name', 'slug' ), array( 'category', 'Linked source', 'linked-source' ) ) );
		$target = self::factory()->term->create_and_get( array_combine( array( 'taxonomy', 'name', 'slug' ), array( 'category', 'Linked target', 'linked-target' ) ) );
		$wpdb->update( $wpdb->terms, array_combine( array( 'slug', 'language' ), array( 'linked-source', 'en' ) ), array( 'term_id' => $target->term_id ) );
		$this->set_term_language( $source->term_id, 'category', 'de' );
		clean_term_cache( $target->term_id, 'category' );

		( new Term_Field_Adapter( 'name', $wpdb ) )->write( $this->term_taxonomy_id( $target->term_id, 'category' ), 'Linked source' );
		$updated = get_term( $target->term_id, 'category' );
		self::assertInstanceOf( WP_Term::class, $updated );
		self::assertSame( 'Linked source', $updated->name );
		self::assertSame( 'linked-source', $updated->slug );
		self::assertSame( 'linked-source', $source->slug );
	}

	public function test_term_synchronized_event_uses_public_ids_and_taxonomy(): void {
		global $wpdb;

		$pair = $this->create_linked_term_pair( 'Ereignis DE', 'Event EN' );
		$this->set_fields( array(), array( 'description' ) );
		$wpdb->query( 'COMMIT' );
		After_Commit_Publications::flush_deferred( $wpdb );
		$this->set_raw_description( $pair['de']->term_id, $pair['de_tt'], 'Synchronized' );

		try {
			$events = $this->record_actions(
				array( 'pwmlang_object_synchronized' ),
				function () use ( $wpdb, $pair ): void {
					self::assertIsArray( $this->engine()->synchronize_term_as_system( $pair['de_tt'], 'category', array( 'description' ) ) );
					if ( ( new Transaction( $wpdb ) )->is_active() ) {
						$wpdb->query( 'COMMIT' );
					}
					After_Commit_Publications::flush_deferred( $wpdb );
				}
			);
			self::assertCount( 1, $events );
			self::assertSame( array( 'term', $pair['de']->term_id, array( $pair['en']->term_id ), array( 'description' ) ), array_slice( $events[0]['args'], 0, 4 ) );
			self::assertNotSame( '', $events[0]['args'][4] );
			self::assertSame( 'category', $events[0]['args'][5] );
			wp_delete_term( $pair['en']->term_id, 'category' );
			wp_delete_term( $pair['de']->term_id, 'category' );
		} finally {
			$wpdb->query( 'START TRANSACTION' );
		}
	}

	public function test_registered_term_mapper_receives_public_term_ids_and_filter_taxonomy(): void {
		global $wpdb;

		$pair = $this->create_linked_term_pair( 'Mapper DE', 'Mapper EN' );
		update_term_meta( $pair['de']->term_id, '_mapped_reference', 'stored' );
		$this->set_fields( array( 'mapped_reference' ), array() );

		$received = array();
		$this->with_filter(
			'pwmlang_term_fields',
			static function ( array $fields, string $taxonomy ) use ( &$received ): array {
				$mapper                     = static function ( mixed $value, int $source_id, int $target_id, string $language ) use ( &$received, $taxonomy ): string {
					$received = compact( 'value', 'source_id', 'target_id', 'language', 'taxonomy' );

					return (string) $value . ':' . $taxonomy . ':' . $language;
				};
				$fields['mapped_reference'] = array_combine( array( 'key', 'label', 'storage', 'meta_key', 'copy', 'link', 'mapper' ), array( 'mapped_reference', 'Mapped reference', 'term_meta', '_mapped_reference', true, true, $mapper ) );

				return $fields;
			},
			function () use ( $wpdb, $pair ): void {
				$this->engine( new Field_Registry( $wpdb, new Term_Identity_Reader( $wpdb ) ) )->copy_term( $pair['de_tt'], $pair['en_tt'], 'category' );
			},
			10,
			2
		);

		self::assertSame( array_combine( array( 'value', 'source_id', 'target_id', 'language', 'taxonomy' ), array( 'stored', $pair['de']->term_id, $pair['en']->term_id, 'en', 'category' ) ), $received );
		self::assertSame( 'stored:category:en', get_term_meta( $pair['en']->term_id, '_mapped_reference', true ) );
	}

	public function test_term_parent_maps_to_target_language_and_missing_parent_becomes_zero(): void {
		$parents = $this->create_linked_term_pair();
		$child   = $this->create_linked_term_pair( '', '', '', '', '', '', $parents['de']->term_id );
		$this->set_fields( array( 'parent' ), array() );

		$this->engine()->copy_term( $child['de_tt'], $child['en_tt'], 'category' );
		self::assertSame( $parents['en']->term_id, get_term( $child['en']->term_id, 'category' )->parent );

		$ungrouped = self::factory()->term->create( array( 'taxonomy' => 'category' ) );
		wp_update_term( $child['de']->term_id, 'category', array( 'parent' => $ungrouped ) );
		$this->engine()->copy_term( $child['de_tt'], $child['en_tt'], 'category' );
		self::assertSame( 0, get_term( $child['en']->term_id, 'category' )->parent );
	}

	/** @return array{de: WP_Term, en: WP_Term, de_tt: int, en_tt: int} */
	private function create_linked_term_pair( string $de_name = '', string $en_name = '', string $de_desc = '', string $en_desc = '', string $de_slug = '', string $en_slug = '', int $de_parent = 0 ): array {
		$de_args = array_filter( array_combine( array( 'taxonomy', 'name', 'description', 'slug', 'parent' ), array( 'category', $de_name, $de_desc, $de_slug, $de_parent ) ) );
		$en_args = array_filter( array_combine( array( 'taxonomy', 'name', 'description', 'slug' ), array( 'category', $en_name, $en_desc, $en_slug ) ) );
		$de      = self::factory()->term->create_and_get( $de_args );
		$en      = self::factory()->term->create_and_get( $en_args );
		$de_tt   = $this->term_taxonomy_id( $de->term_id, 'category' );
		$en_tt   = $this->term_taxonomy_id( $en->term_id, 'category' );
		$group   = $this->terms->insert_member( $de_tt, $de->term_id, 'category', 'de' );
		$this->terms->insert_member( $en_tt, $en->term_id, 'category', 'en', $group );

		return compact( 'de', 'en', 'de_tt', 'en_tt' );
	}

	private function set_raw_description( int $term_id, int $tt_id, string $description ): void {
		global $wpdb;

		$wpdb->update( $wpdb->term_taxonomy, array( 'description' => $description ), array( 'term_taxonomy_id' => $tt_id ) );
		clean_term_cache( $term_id, 'category' );
	}

	private function engine( ?Field_Registry $registry = null ): Sync_Engine {
		global $wpdb;

		$term_mapper = function ( int $term_id, string $taxonomy, string $language ): ?int {
			$row = $this->terms->find_by_object( $this->term_taxonomy_id( $term_id, $taxonomy ) );
			foreach ( null === $row ? array() : $this->terms->find_group( (string) $row['group_id'] ) as $member ) {
				if ( $language === (string) $member['language'] ) {
					return (int) $member['term_id'];
				}
			}

			return null;
		};

		return new Sync_Engine(
			new Sync_Plan( $registry ?? new Field_Registry( $wpdb, new Term_Identity_Reader( $wpdb ), term_id_mapper: $term_mapper ), Explicit_Dependency_Test_Factory::settings() ),
			Explicit_Dependency_Test_Factory::posts( $wpdb ),
			$this->terms,
			$this->languages->catalog,
			$this->languages->availability,
			new Group_Lock( $wpdb ),
			$wpdb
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
}
