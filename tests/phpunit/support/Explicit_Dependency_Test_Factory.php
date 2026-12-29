<?php
/**
 * Explicit production dependency graphs for integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Admin\Comment_List;
use PressWOW\MultiLanguage\Admin\Post_List;
use PressWOW\MultiLanguage\Admin\Post_Translation_Creation_Action;
use PressWOW\MultiLanguage\Admin\Term_List;
use PressWOW\MultiLanguage\Admin\Term_Translation_Creation_Action;
use PressWOW\MultiLanguage\Content\Pending_Remapping_Migrator;
use PressWOW\MultiLanguage\Content\Pending_Remapping_Runner;
use PressWOW\MultiLanguage\Content\Post_Language_Changer;
use PressWOW\MultiLanguage\Content\Post_Language_Lifecycle;
use PressWOW\MultiLanguage\Content\Post_Reference_Remapper;
use PressWOW\MultiLanguage\Content\Post_Translation_Creator;
use PressWOW\MultiLanguage\Contracts\Post_Language_Remapper;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Database\Group_Lock;
use PressWOW\MultiLanguage\Database\Group_Membership_Store;
use PressWOW\MultiLanguage\Database\Post_Language_Reader;
use PressWOW\MultiLanguage\Database\Post_Translation_Repository;
use PressWOW\MultiLanguage\Database\Schema;
use PressWOW\MultiLanguage\Database\Term_Identity_Reader;
use PressWOW\MultiLanguage\Database\Term_Language_Reader;
use PressWOW\MultiLanguage\Database\Term_Translation_Repository;
use PressWOW\MultiLanguage\Database\Transaction;
use PressWOW\MultiLanguage\Database\Translation_Group_Read_Model;
use PressWOW\MultiLanguage\Jobs\Attachment_Backfill_Handler;
use PressWOW\MultiLanguage\Jobs\Attachment_Reference_Backfill_Handler;
use PressWOW\MultiLanguage\Jobs\Job_Runner;
use PressWOW\MultiLanguage\Jobs\Job_Store;
use PressWOW\MultiLanguage\Jobs\Type_Backfill_Handler;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Languages\Language_Mutation_Barrier;
use PressWOW\MultiLanguage\Media\Attachment_Deletion_Protector;
use PressWOW\MultiLanguage\Media\Attachment_Edit_Coordinator;
use PressWOW\MultiLanguage\Media\Attachment_Metadata_Synchronizer;
use PressWOW\MultiLanguage\Media\Attachment_Reference_Index;
use PressWOW\MultiLanguage\Media\Attachment_Translator;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Modes\Linked\Linked_Backfill_Coordinator;
use PressWOW\MultiLanguage\Options\Default_Language_Transition;
use PressWOW\MultiLanguage\Options\Option_Registry;
use PressWOW\MultiLanguage\Options\Option_Value_Repository;
use PressWOW\MultiLanguage\Options\Settings_Repository;
use PressWOW\MultiLanguage\Routing\Attachment_Slug_Policy;
use PressWOW\MultiLanguage\Sync\Field_Registry;
use PressWOW\MultiLanguage\Sync\Sync_Engine;
use PressWOW\MultiLanguage\Sync\Sync_Plan;
use PressWOW\MultiLanguage\Terms\Term_Translation_Creation_Service;
use PressWOW\MultiLanguage\Translations\Post_Translations;

/** Keeps test conveniences outside production constructors. */
final class Explicit_Dependency_Test_Factory {

	/** @var WeakMap<Post_Language_Changer, Pending_Remapping_Runner>|null */
	private static ?WeakMap $post_remapping_runners = null;

	public static function settings(
		?wpdb $database = null,
		?Closure $before_compare_and_swap = null,
		?Closure $control_query_executor = null
	): Settings_Repository {
		$database ??= Test_Service_Factory::database();

		return new Settings_Repository( $database, $before_compare_and_swap, $control_query_executor );
	}

	public static function posts(
		?wpdb $database = null,
		?Closure $uuid_generator = null,
		?Closure $mutation_checkpoint = null,
		?Closure $transaction_support = null,
		?Closure $transaction_state = null,
		?Group_Lock $group_lock = null
	): Post_Translation_Repository {
		$database   ??= Test_Service_Factory::database();
		$group_lock ??= new Group_Lock( $database );

		return new Post_Translation_Repository(
			$database,
			$group_lock,
			new Cache_Versions(),
			$uuid_generator,
			$mutation_checkpoint,
			$transaction_support,
			$transaction_state
		);
	}

	public static function terms(
		?wpdb $database = null,
		?Closure $uuid_generator = null,
		?Closure $mutation_checkpoint = null,
		?Closure $transaction_support = null,
		?Closure $transaction_state = null,
		?Group_Lock $group_lock = null
	): Term_Translation_Repository {
		$database   ??= Test_Service_Factory::database();
		$group_lock ??= new Group_Lock( $database );

		return new Term_Translation_Repository(
			$database,
			$group_lock,
			new Cache_Versions(),
			$uuid_generator,
			$mutation_checkpoint,
			$transaction_support,
			$transaction_state
		);
	}

	public static function schema( ?wpdb $database = null ): Schema {
		return new Schema( $database ?? Test_Service_Factory::database() );
	}

	public static function group_store(
		wpdb $database,
		string $table,
		string $object_column,
		string $order_column,
		?Closure $uuid_generator = null,
		?Closure $mutation_checkpoint = null,
		?Group_Lock $group_lock = null,
		?Cache_Versions $cache_versions = null,
		string $write_conflict_message = 'The requested translation membership conflicts with existing data.'
	): Group_Membership_Store {
		return new Group_Membership_Store(
			$database,
			$table,
			$object_column,
			$order_column,
			$group_lock ?? new Group_Lock( $database ),
			$cache_versions ?? new Cache_Versions(),
			$uuid_generator,
			$mutation_checkpoint,
			$write_conflict_message
		);
	}

	public static function option_values(
		?wpdb $database = null,
		?Closure $before_compare_and_swap = null,
		?Closure $query_executor = null,
		?Language_Mutation_Barrier $barrier = null,
		?Language_Availability $languages = null
	): Option_Value_Repository {
		$database  ??= Test_Service_Factory::database();
		$barrier   ??= new Language_Mutation_Barrier( $database );
		$languages ??= Test_Service_Factory::languages()->availability;

		return new Option_Value_Repository( $database, $barrier, $languages, $before_compare_and_swap, $query_executor );
	}

	public static function type_backfill(
		Linked_Backfill_Coordinator $backfills,
		?callable $before_write = null,
		?wpdb $database = null,
		?callable $after_write = null
	): Type_Backfill_Handler {
		return new Type_Backfill_Handler(
			$backfills,
			$database ?? Test_Service_Factory::database(),
			$before_write,
			$after_write
		);
	}

	public static function fields(
		?callable $filter = null,
		?callable $post_id_mapper = null,
		?callable $term_id_mapper = null,
		bool $allow_object_registrations = false,
		?callable $term_assignment_mapper = null,
		?Term_Identity_Reader $term_identities = null,
		?callable $taxonomy_is_linked = null
	): Field_Registry {
		$database          = Test_Service_Factory::database();
		$term_identities ??= new Term_Identity_Reader( $database );

		return new Field_Registry(
			$database,
			$term_identities,
			$filter,
			$post_id_mapper,
			$term_id_mapper,
			$allow_object_registrations,
			$term_assignment_mapper,
			$taxonomy_is_linked
		);
	}

	public static function attachment_metadata(
		Post_Translations $translations,
		?Sync_Plan $fields = null,
		?wpdb $database = null,
		?Content_Mode_Registry $modes = null
	): Attachment_Metadata_Synchronizer {
		$database ??= Test_Service_Factory::database();
		$fields   ??= new Sync_Plan( self::fields(), self::settings( $database ) );

		return new Attachment_Metadata_Synchronizer(
			$translations,
			$fields,
			$database,
			modes: $modes
		);
	}

	public static function attachment_translator(
		Content_Mode_Registry $types,
		Language_Catalog $languages,
		Language_Availability $availability,
		Post_Translations $translations,
		Post_Language_Lifecycle $lifecycle,
		Attachment_Metadata_Synchronizer $metadata,
		?wpdb $database = null
	): Attachment_Translator {
		$database  ??= Test_Service_Factory::database();
		$barrier     = new Language_Mutation_Barrier( $database );
		$post_reader = new Post_Language_Reader( $database );
		$references  = new Attachment_Reference_Index( $database, new Schema( $database ), $types );
		$deletion    = new Attachment_Deletion_Protector( $database, $references, $types );
		$slugs       = new Attachment_Slug_Policy( $types, $availability, $post_reader, $database );

		return new Attachment_Translator(
			$types,
			$languages,
			$availability,
			$translations,
			$lifecycle,
			$barrier,
			$metadata,
			$references,
			$deletion,
			$slugs,
			$database,
			post_languages: $post_reader
		);
	}

	public static function attachment_edit(
		Post_Translations $translations,
		Attachment_Metadata_Synchronizer $metadata,
		mixed $normalizer = null,
		?wpdb $database = null,
		?Content_Mode_Registry $modes = null
	): Attachment_Edit_Coordinator {
		return new Attachment_Edit_Coordinator(
			$translations,
			$metadata,
			$database ?? Test_Service_Factory::database(),
			$normalizer,
			$modes
		);
	}

	public static function attachment_backfill(
		Content_Mode_Registry $types,
		Language_Catalog $languages,
		Attachment_Translator $translator,
		?wpdb $database = null
	): Attachment_Backfill_Handler {
		return new Attachment_Backfill_Handler(
			$types,
			$languages,
			$translator,
			$database ?? Test_Service_Factory::database()
		);
	}

	public static function attachment_reference_backfill(
		Attachment_Reference_Index $index,
		Job_Store $jobs,
		?wpdb $database = null,
		?Content_Mode_Registry $modes = null,
		?Job_Runner $runner = null
	): Attachment_Reference_Backfill_Handler {
		return new Attachment_Reference_Backfill_Handler(
			$index,
			$jobs,
			$database ?? Test_Service_Factory::database(),
			$modes,
			$runner
		);
	}

	public static function post_changer(
		Content_Mode_Registry $types,
		Post_Translations $translations,
		Pending_Remapping_Migrator $pending,
		?callable $term_remapper = null,
		?callable $comment_updater = null,
		?wpdb $database = null,
		?Pending_Remapping_Runner &$runner = null
	): Post_Language_Changer {
		$database ??= Test_Service_Factory::database();
		$runner     = new Pending_Remapping_Runner(
			$translations,
			$pending,
			$types,
			$database,
			self::remapper( $term_remapper ),
			self::remapper( $comment_updater ),
			null,
			null,
			new Post_Reference_Remapper( $translations, $database, $types )
		);

		$changer                                  = new Post_Language_Changer(
			$translations,
			$runner,
			$types
		);
		self::$post_remapping_runners           ??= new WeakMap();
		self::$post_remapping_runners[ $changer ] = $runner;

		return $changer;
	}

	public static function remapping_runner( Post_Language_Changer $changer ): Pending_Remapping_Runner {
		$runner = self::$post_remapping_runners[ $changer ] ?? null;
		if ( ! $runner instanceof Pending_Remapping_Runner ) {
			throw new RuntimeException( 'The test post-language runner is unavailable.' );
		}

		return $runner;
	}

	private static function remapper( ?callable $callback ): ?Post_Language_Remapper {
		if ( null === $callback ) {
			return null;
		}

		return new class( $callback ) implements Post_Language_Remapper {
			private Closure $callback;

			public function __construct( callable $callback ) {
				$this->callback = Closure::fromCallable( $callback );
			}

			public function remap_post( int $post_id, string $old_language, string $new_language ): void {
				( $this->callback )( $post_id, $old_language, $new_language );
			}
		};
	}

	public static function comment_list(
		Language_Catalog $languages,
		Language_Availability $availability,
		Content_Mode_Registry $modes,
		?wpdb $database = null
	): Comment_List {
		return new Comment_List( $languages, $availability, $modes, $database ?? Test_Service_Factory::database() );
	}

	public static function default_transition(
		Option_Registry $registry,
		?wpdb $database = null,
		?Closure $after_storage_lock = null
	): Default_Language_Transition {
		return new Default_Language_Transition( $registry, $database ?? Test_Service_Factory::database(), $after_storage_lock );
	}

	public static function post_list(
		Language_Catalog $languages,
		Language_Availability $availability,
		Content_Mode_Registry $types,
		?Post_Translation_Creator $creator = null,
		?wpdb $database = null,
		?Attachment_Translator $attachments = null
	): Post_List {
		$database    ??= Test_Service_Factory::database();
		$creator     ??= ( new ReflectionClass( Post_Translation_Creator::class ) )->newInstanceWithoutConstructor();
		$attachments ??= ( new ReflectionClass( Attachment_Translator::class ) )->newInstanceWithoutConstructor();
		$identities    = new Term_Identity_Reader( $database );
		$groups        = new Translation_Group_Read_Model( $database, $availability, $identities );

		return new Post_List(
			$languages,
			$types,
			new Post_Language_Reader( $database ),
			$groups,
			$availability,
			new Post_Translation_Creation_Action( $types, $creator, $attachments )
		);
	}

	public static function post_creation_action(
		Content_Mode_Registry $types,
		?Post_Translation_Creator $creator = null,
		?Attachment_Translator $attachments = null
	): Post_Translation_Creation_Action {
		$creator     ??= ( new ReflectionClass( Post_Translation_Creator::class ) )->newInstanceWithoutConstructor();
		$attachments ??= ( new ReflectionClass( Attachment_Translator::class ) )->newInstanceWithoutConstructor();

		return new Post_Translation_Creation_Action( $types, $creator, $attachments );
	}

	public static function term_list(
		Language_Catalog $languages,
		Language_Availability $availability,
		Content_Mode_Registry $types,
		Term_Translation_Creation_Service $creator,
		?wpdb $database = null
	): Term_List {
		$database ??= Test_Service_Factory::database();
		$identities = new Term_Identity_Reader( $database );
		$groups     = new Translation_Group_Read_Model( $database, $availability, $identities );

		return new Term_List(
			$languages,
			$types,
			new Term_Language_Reader( $database ),
			$groups,
			$availability,
			new Term_Translation_Creation_Action( $types, $creator, $identities )
		);
	}

	public static function term_creation_action(
		Content_Mode_Registry $types,
		Term_Translation_Creation_Service $creator,
		?wpdb $database = null
	): Term_Translation_Creation_Action {
		return new Term_Translation_Creation_Action( $types, $creator, new Term_Identity_Reader( $database ?? Test_Service_Factory::database() ) );
	}

	public static function sync_engine(
		Sync_Plan $plan,
		Post_Translation_Repository $posts,
		Term_Translation_Repository $terms,
		Language_Catalog $catalog,
		Language_Availability $availability,
		Group_Lock $group_lock,
		?wpdb $database = null,
		?Transaction $transaction = null
	): Sync_Engine {
		return new Sync_Engine(
			$plan,
			$posts,
			$terms,
			$catalog,
			$availability,
			$group_lock,
			$database ?? Test_Service_Factory::database(),
			$transaction
		);
	}
}
