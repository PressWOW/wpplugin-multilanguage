<?php
/**
 * Complete plugin runtime composition.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Bootstrap;

use PressWOW\MultiLanguage\Admin\Admin_Assets;
use PressWOW\MultiLanguage\Admin\Admin_Bar;
use PressWOW\MultiLanguage\Admin\Admin_Context;
use PressWOW\MultiLanguage\Admin\Comment_List;
use PressWOW\MultiLanguage\Admin\Comment_Status_Counts;
use PressWOW\MultiLanguage\Admin\Entity_Fields;
use PressWOW\MultiLanguage\Admin\Language_Deletion_Page;
use PressWOW\MultiLanguage\Admin\Media_List;
use PressWOW\MultiLanguage\Admin\Native_Inline_Edit_Taxonomies;
use PressWOW\MultiLanguage\Admin\Operations_Status;
use PressWOW\MultiLanguage\Admin\Post_List;
use PressWOW\MultiLanguage\Admin\Post_Parent_Dropdown;
use PressWOW\MultiLanguage\Admin\Post_Status_Counts;
use PressWOW\MultiLanguage\Admin\Post_Translation_Creation_Action;
use PressWOW\MultiLanguage\Admin\Settings\Content_Actions;
use PressWOW\MultiLanguage\Admin\Settings\Content_Tab;
use PressWOW\MultiLanguage\Admin\Settings\Field_Target_Catalog;
use PressWOW\MultiLanguage\Admin\Settings\Fields_Actions;
use PressWOW\MultiLanguage\Admin\Settings\Fields_Tab;
use PressWOW\MultiLanguage\Admin\Settings\Form_View;
use PressWOW\MultiLanguage\Admin\Settings\Languages_Actions;
use PressWOW\MultiLanguage\Admin\Settings\Languages_Tab;
use PressWOW\MultiLanguage\Admin\Settings\Operations_Actions;
use PressWOW\MultiLanguage\Admin\Settings\Operations_Tab;
use PressWOW\MultiLanguage\Admin\Settings_Page;
use PressWOW\MultiLanguage\Admin\Settings_Validator;
use PressWOW\MultiLanguage\Admin\Term_List;
use PressWOW\MultiLanguage\Admin\Term_Parent_Dropdown;
use PressWOW\MultiLanguage\Admin\Term_Translation_Creation_Action;
use PressWOW\MultiLanguage\Comments\Comment_Language_Lifecycle;
use PressWOW\MultiLanguage\Content\Content_Editor_Access;
use PressWOW\MultiLanguage\Content\Pending_Remapping_Migrator;
use PressWOW\MultiLanguage\Content\Pending_Remapping_Runner;
use PressWOW\MultiLanguage\Content\Post_Language_Changer;
use PressWOW\MultiLanguage\Content\Post_Language_Lifecycle;
use PressWOW\MultiLanguage\Content\Post_Reference_Remapper;
use PressWOW\MultiLanguage\Content\Post_Translation_Creator;
use PressWOW\MultiLanguage\Content\Reference\Reference_Resolution_Policy;
use PressWOW\MultiLanguage\Context\Context_Resolver;
use PressWOW\MultiLanguage\Context\Query_Guard;
use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Database\After_Commit_Publications;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Database\Comment_Language_Reader;
use PressWOW\MultiLanguage\Database\Group_Lock;
use PressWOW\MultiLanguage\Database\Post_Language_Reader;
use PressWOW\MultiLanguage\Database\Post_Translation_Repository;
use PressWOW\MultiLanguage\Database\Schema;
use PressWOW\MultiLanguage\Database\Term_Identity_Reader;
use PressWOW\MultiLanguage\Database\Term_Language_Reader;
use PressWOW\MultiLanguage\Database\Term_Translation_Repository;
use PressWOW\MultiLanguage\Database\Transaction;
use PressWOW\MultiLanguage\Database\Translation_Group_Read_Model;
use PressWOW\MultiLanguage\Editor\Auto_Draft_Promotion;
use PressWOW\MultiLanguage\Editor\Editor_Assets;
use PressWOW\MultiLanguage\Integration\Abilities_Registrar;
use PressWOW\MultiLanguage\Integration\Mutation_Error_Normalizer;
use PressWOW\MultiLanguage\Integration\Public_API;
use PressWOW\MultiLanguage\Integration\Translation_Resource_Projector;
use PressWOW\MultiLanguage\Integration\Translation_URL_Shortcode;
use PressWOW\MultiLanguage\Integration\Translation_Visibility_Policy;
use PressWOW\MultiLanguage\Jobs\Attachment_Backfill_Handler;
use PressWOW\MultiLanguage\Jobs\Attachment_Reference_Backfill_Handler;
use PressWOW\MultiLanguage\Jobs\Job_Controller;
use PressWOW\MultiLanguage\Jobs\Job_Runner;
use PressWOW\MultiLanguage\Jobs\Job_Store;
use PressWOW\MultiLanguage\Jobs\Language_Code_Change_Handler;
use PressWOW\MultiLanguage\Jobs\Language_Delete_Handler;
use PressWOW\MultiLanguage\Jobs\New_Language_Attachment_Scheduler;
use PressWOW\MultiLanguage\Jobs\Type_Backfill_Handler;
use PressWOW\MultiLanguage\Languages\Flag_Registry;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Languages\Language_Commands;
use PressWOW\MultiLanguage\Languages\Language_Mutation_Barrier;
use PressWOW\MultiLanguage\Languages\Language_Mutation_Commands;
use PressWOW\MultiLanguage\Languages\Language_Settings_Updater;
use PressWOW\MultiLanguage\Languages\Language_Validator;
use PressWOW\MultiLanguage\Media\Attachment_Deletion_Protector;
use PressWOW\MultiLanguage\Media\Attachment_Edit_Coordinator;
use PressWOW\MultiLanguage\Media\Attachment_Field_Registry;
use PressWOW\MultiLanguage\Media\Attachment_Language_Store;
use PressWOW\MultiLanguage\Media\Attachment_Metadata_Synchronizer;
use PressWOW\MultiLanguage\Media\Attachment_Reference_Index;
use PressWOW\MultiLanguage\Media\Attachment_Reference_Index_Initializer;
use PressWOW\MultiLanguage\Media\Attachment_Translator;
use PressWOW\MultiLanguage\Media\Featured_Image_Language_Boundary;
use PressWOW\MultiLanguage\Menus\Nav_Menu_Locations;
use PressWOW\MultiLanguage\Menus\Nav_Menu_Locations_Admin;
use PressWOW\MultiLanguage\Modes\Configuration\Taxonomy_Registry;
use PressWOW\MultiLanguage\Modes\Configuration\Type_Registry;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Modes\Integrated\Frontend_Field_Projector;
use PressWOW\MultiLanguage\Modes\Integrated\Integrated_Link_Projector;
use PressWOW\MultiLanguage\Modes\Integrated\Integrated_Slug_Generator;
use PressWOW\MultiLanguage\Modes\Integrated\Language_Tag_Parser;
use PressWOW\MultiLanguage\Modes\Integrated\Metadata_Projector;
use PressWOW\MultiLanguage\Modes\Integrated\Projection_Context;
use PressWOW\MultiLanguage\Modes\Linked\Backfill_Coordination_Repository;
use PressWOW\MultiLanguage\Modes\Linked\Linked_Backfill_Coordinator;
use PressWOW\MultiLanguage\Modes\Linked\Linked_Mode_Transitioner;
use PressWOW\MultiLanguage\Modes\Linked\Registration_Opt_In_Activator;
use PressWOW\MultiLanguage\Options\Default_Language_Transition;
use PressWOW\MultiLanguage\Options\Multilingual_Settings_Validator;
use PressWOW\MultiLanguage\Options\Option_Interceptor;
use PressWOW\MultiLanguage\Options\Option_Registry;
use PressWOW\MultiLanguage\Options\Option_Value_Repository;
use PressWOW\MultiLanguage\Options\Settings_Repository;
use PressWOW\MultiLanguage\Query\Comment_Query_Filter;
use PressWOW\MultiLanguage\Query\Language_Query_Context;
use PressWOW\MultiLanguage\Query\Post_Query_Filter;
use PressWOW\MultiLanguage\Query\Post_Slug_Filter;
use PressWOW\MultiLanguage\Query\Rest_Query_Filter;
use PressWOW\MultiLanguage\Query\Term_Query_Filter;
use PressWOW\MultiLanguage\REST\Context_Controller;
use PressWOW\MultiLanguage\REST\Fields_Controller;
use PressWOW\MultiLanguage\REST\Jobs_Controller;
use PressWOW\MultiLanguage\REST\Languages_Controller;
use PressWOW\MultiLanguage\REST\Object_Language_Controller;
use PressWOW\MultiLanguage\REST\Post_Translations_Controller;
use PressWOW\MultiLanguage\REST\Resource_Fields;
use PressWOW\MultiLanguage\REST\Settings_Controller;
use PressWOW\MultiLanguage\REST\Settings_REST_Schema;
use PressWOW\MultiLanguage\REST\Term_Translations_Controller;
use PressWOW\MultiLanguage\REST\Translation_REST_Errors;
use PressWOW\MultiLanguage\Routing\Attachment_Slug_Policy;
use PressWOW\MultiLanguage\Routing\Browser_Language_Parser;
use PressWOW\MultiLanguage\Routing\Canonical;
use PressWOW\MultiLanguage\Routing\Canonical_Redirect_Policy;
use PressWOW\MultiLanguage\Routing\Document_Language;
use PressWOW\MultiLanguage\Routing\Exact_Request_Path;
use PressWOW\MultiLanguage\Routing\Hierarchical_Page_Resolver;
use PressWOW\MultiLanguage\Routing\Hreflang;
use PressWOW\MultiLanguage\Routing\Language_Path;
use PressWOW\MultiLanguage\Routing\Link_Resolver;
use PressWOW\MultiLanguage\Routing\Preference_Cookie;
use PressWOW\MultiLanguage\Routing\Request_Context;
use PressWOW\MultiLanguage\Routing\Request_Router;
use PressWOW\MultiLanguage\Routing\Rewrite_Manager;
use PressWOW\MultiLanguage\Routing\Sitemap_Integration;
use PressWOW\MultiLanguage\Routing\Translation_URL_Token_Buffer;
use PressWOW\MultiLanguage\Settings\Settings_Authorization;
use PressWOW\MultiLanguage\Settings\Settings_Commands;
use PressWOW\MultiLanguage\Sync\Field_Registry;
use PressWOW\MultiLanguage\Sync\Reference_Mapper;
use PressWOW\MultiLanguage\Sync\Sync_Engine;
use PressWOW\MultiLanguage\Sync\Sync_Hooks;
use PressWOW\MultiLanguage\Sync\Sync_Plan;
use PressWOW\MultiLanguage\Sync\Taxonomy_Assignment_Mapper;
use PressWOW\MultiLanguage\Terms\Authoritative_Relationship_Query_Authorization;
use PressWOW\MultiLanguage\Terms\Term_Assignment_Coordinator;
use PressWOW\MultiLanguage\Terms\Term_Assignment_Lock;
use PressWOW\MultiLanguage\Terms\Term_Collision_Filter;
use PressWOW\MultiLanguage\Terms\Term_Language_Hooks;
use PressWOW\MultiLanguage\Terms\Term_Translation_Creation_Service;
use PressWOW\MultiLanguage\Terms\Term_Translation_Mutation_Commands;
use PressWOW\MultiLanguage\Translations\Post_Link_Candidate_Search;
use PressWOW\MultiLanguage\Translations\Post_Link_Confirmation;
use PressWOW\MultiLanguage\Translations\Post_Translations;
use PressWOW\MultiLanguage\Translations\Term_Translations;
use wpdb;

/** Composes the plugin runtime graph with explicit dependency injection and ordered request-audience hook groups. */
final class Runtime_Module {

	public function compose( wpdb $wpdb ): Runtime_Composition {
		// 1. Storage, languages, modes, context, options, and background jobs.
		$transaction                      = new Transaction( $wpdb );
		$after_commit                     = new After_Commit_Publications( $wpdb, $transaction );
		$settings                         = new Settings_Repository( $wpdb, transaction: $transaction, publications: $after_commit );
		$cache_versions                   = new Cache_Versions();
		$schema                           = new Schema( $wpdb );
		$attachment_references            = new Attachment_Reference_Index( $wpdb, $schema );
		$attachment_reference_initializer = new Attachment_Reference_Index_Initializer( $wpdb, $attachment_references );
		$post_languages                   = new Post_Language_Reader( $wpdb );
		$term_languages                   = new Term_Language_Reader( $wpdb );
		$comment_languages                = new Comment_Language_Reader( $wpdb );
		$term_identities                  = new Term_Identity_Reader( $wpdb );

		$flag_registry         = new Flag_Registry();
		$language_validator    = new Language_Validator( $flag_registry );
		$settings_validator    = new Multilingual_Settings_Validator();
		$language_catalog      = new Language_Catalog( $language_validator, $settings );
		$language_availability = new Language_Availability( $settings );
		$reference_policy      = new Reference_Resolution_Policy(
			array( $language_availability, 'canonical_code' ),
			array( $language_availability, 'is_registered_storage_readable' )
		);
		$translation_groups    = new Translation_Group_Read_Model( $wpdb, $language_availability, $term_identities );
		$option_registry       = new Option_Registry();
		$mutation_barrier      = new Language_Mutation_Barrier( $wpdb );
		$option_values         = new Option_Value_Repository( $wpdb, $mutation_barrier, $language_availability );
		$jobs                  = new Job_Store( $wpdb );
		$post_types            = new Type_Registry();
		$taxonomies            = new Taxonomy_Registry();
		$modes                 = new Content_Mode_Registry( $post_types, $taxonomies, $settings );
		$query_guard           = new Query_Guard();
		$resolver              = new Context_Resolver(
			static fn( string $code ): bool => null !== $language_catalog->get( $code ),
			static function () use ( $language_catalog ): string {
				$default = $language_catalog->default();

				return null === $default ? '' : $default->code;
			},
			$query_guard
		);
		$scoped_context        = new Scoped_Context( $resolver->resolve() );
		$nav_menus             = new Nav_Menu_Locations( $language_catalog, $scoped_context );
		$runner                = new Job_Runner( $jobs, $wpdb );
		$pending_remappings    = new Pending_Remapping_Migrator( $wpdb );

		$query_context   = new Language_Query_Context( $language_catalog, $language_availability, $resolver, $scoped_context );
		$uploads         = wp_upload_dir( null, false );
		$language_path   = new Language_Path(
			(string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ),
			(string) wp_parse_url( $uploads['baseurl'], PHP_URL_PATH )
		);
		$rewrite_manager = new Rewrite_Manager( $language_catalog, $modes, $wpdb );
		$admin_context   = new Admin_Context( $language_catalog, $scoped_context, $modes, $post_languages );

		// 2. Linked-mode transitions, translations, and synchronization.
		$backfill_coordination = new Backfill_Coordination_Repository( $settings, $jobs, $settings_validator );

		$group_lock        = new Group_Lock( $wpdb, $transaction, $after_commit );
		$post_repository   = new Post_Translation_Repository( $wpdb, $group_lock, $cache_versions, transaction: $transaction, publications: $after_commit );
		$term_repository   = new Term_Translation_Repository( $wpdb, $group_lock, $cache_versions, transaction: $transaction, publications: $after_commit );
		$post_link_confirm = new Post_Link_Confirmation();
		$post_transaction  = $transaction->with_tables( array( $wpdb->posts, $wpdb->postmeta, $wpdb->prefix . 'pwmlang_post_translations' ) );
		$term_transaction  = $transaction->with_tables(
			array( $wpdb->terms, $wpdb->term_taxonomy, $wpdb->term_relationships, $wpdb->prefix . 'pwmlang_term_translations' )
		);
		$post_translations = new Post_Translations(
			$post_repository,
			$language_catalog,
			$language_availability,
			$cache_versions,
			$wpdb,
			$mutation_barrier,
			$post_transaction,
			$after_commit,
			$post_link_confirm
		);
		$term_translations = new Term_Translations(
			$term_repository,
			$language_catalog,
			$language_availability,
			$cache_versions,
			$wpdb,
			$mutation_barrier,
			$term_transaction,
			$after_commit
		);
		$reference_mapper  = new Reference_Mapper( $post_translations, $term_translations, $wpdb );
		$term_mapper       = new Taxonomy_Assignment_Mapper( $wpdb, $language_availability );
		$assignment_lock   = new Term_Assignment_Lock( $wpdb );
		$field_registry    = new Field_Registry(
			$wpdb,
			$term_identities,
			post_id_mapper: array( $reference_mapper, 'map_post' ),
			term_id_mapper: array( $reference_mapper, 'map_term' ),
			term_assignment_mapper: array( $term_mapper, 'map' ),
			taxonomy_is_linked: array( $modes, 'is_linked_taxonomy' )
		);
		$sync_plan         = new Sync_Plan( $field_registry, $settings );
		$sync_engine       = new Sync_Engine(
			$sync_plan,
			$post_repository,
			$term_repository,
			$language_catalog,
			$language_availability,
			$group_lock,
			$wpdb,
			$transaction,
			$after_commit,
			$assignment_lock
		);
		$sync_hooks        = new Sync_Hooks( $sync_engine, $field_registry, $modes );
		$post_lifecycle    = new Post_Language_Lifecycle(
			$modes,
			$language_catalog,
			$language_availability,
			$wpdb,
			$mutation_barrier,
			$post_languages,
			$scoped_context,
			$post_translations,
			$reference_policy
		);

		// 3. Linked terms, media, comments, and object-language changes.
		$relationship_query_auth = new Authoritative_Relationship_Query_Authorization();
		$assignment_coordinator  = new Term_Assignment_Coordinator(
			$modes,
			$term_mapper,
			$language_catalog,
			$language_availability,
			$scoped_context,
			$wpdb,
			$term_transaction,
			$assignment_lock,
			$relationship_query_auth,
			array( $sync_hooks, 'post_taxonomy_assignment_changed' ),
			$reference_policy
		);
		$term_hooks              = new Term_Language_Hooks(
			$modes,
			$language_catalog,
			$language_availability,
			$mutation_barrier,
			$term_translations,
			$term_transaction,
			$assignment_lock,
			$assignment_coordinator,
			$wpdb,
			$after_commit,
			$reference_policy
		);
		$term_collisions         = new Term_Collision_Filter( $modes, $term_hooks );
		$term_mutations          = new Term_Translation_Mutation_Commands(
			$modes,
			$term_translations,
			$term_repository,
			$assignment_coordinator,
			$term_hooks,
			$assignment_lock
		);

		$attachment_fields     = new Attachment_Field_Registry( null, $settings, array( $reference_mapper, 'map_post' ) );
		$attachment_metadata   = new Attachment_Metadata_Synchronizer( $post_translations, $attachment_fields, $wpdb, $transaction, $after_commit );
		$attachment_deletion   = new Attachment_Deletion_Protector( $wpdb, $attachment_references );
		$attachment_languages  = new Attachment_Language_Store( $wpdb, $language_availability, $mutation_barrier );
		$attachment_slugs      = new Attachment_Slug_Policy( $modes, $language_availability, $attachment_languages, $wpdb );
		$attachment_translator = new Attachment_Translator(
			$modes,
			$language_catalog,
			$language_availability,
			$post_translations,
			$post_lifecycle,
			$attachment_languages,
			$attachment_metadata,
			$attachment_references,
			$attachment_deletion,
			$attachment_slugs,
			$wpdb,
			$reference_policy
		);

		$attachment_scheduler    = new New_Language_Attachment_Scheduler( $modes, $language_catalog, $language_availability, $jobs, $runner );
		$attachment_edits        = new Attachment_Edit_Coordinator( $post_translations, $attachment_metadata, $wpdb, array( $attachment_references, 'normalize' ) );
		$featured_image_boundary = new Featured_Image_Language_Boundary( $modes, $post_languages, $post_translations, $reference_policy );
		$comment_lifecycle       = new Comment_Language_Lifecycle( $wpdb, $modes, $mutation_barrier, transaction: $transaction, publications: $after_commit );
		$remapping_runner        = new Pending_Remapping_Runner(
			$post_translations,
			$pending_remappings,
			$modes,
			$wpdb,
			$assignment_coordinator,
			$comment_lifecycle,
			$transaction,
			$after_commit,
			new Post_Reference_Remapper( $post_translations, $wpdb, $modes, $reference_policy )
		);
		$post_changer            = new Post_Language_Changer( $post_translations, $remapping_runner, $modes );
		$editor_access           = new Content_Editor_Access( $modes );

		// 4. Integrated mode, routing, queries, and public API.
		$tag_parser                = new Language_Tag_Parser();
		$slug_generator            = new Integrated_Slug_Generator( $modes, $language_catalog, $tag_parser );
		$integrated_link_projector = new Integrated_Link_Projector( $language_catalog, $language_availability, $scoped_context, $language_path );

		$canonical_redirects = new Canonical_Redirect_Policy( $language_path );
		$link_resolver       = new Link_Resolver(
			$language_catalog,
			$language_availability,
			$modes,
			$post_translations,
			$term_translations,
			$scoped_context,
			$language_path,
			$canonical_redirects,
			$integrated_link_projector,
			$term_languages,
			$term_identities
		);
		$visibility          = new Translation_Visibility_Policy( $modes, $language_availability, $post_languages, $term_languages, $term_identities );
		$hreflang            = new Hreflang( $language_catalog, $translation_groups, $visibility, $link_resolver, $scoped_context, $cache_versions );
		$canonical           = new Canonical( $link_resolver );
		$request_context     = new Request_Context( $language_catalog, $rewrite_manager, $language_path );
		$exact_paths         = new Exact_Request_Path();
		$request_router      = new Request_Router(
			$request_context,
			$language_catalog,
			$scoped_context,
			$post_translations,
			$modes,
			$canonical_redirects,
			new Browser_Language_Parser(),
			new Preference_Cookie(),
			array( $link_resolver, 'exact_post_url' ),
			$exact_paths
		);
		$hierarchical_pages  = new Hierarchical_Page_Resolver( $modes, $query_context, $wpdb );
		$sitemap_integration = new Sitemap_Integration( $language_catalog, $modes, $rewrite_manager, $link_resolver, $scoped_context );

		$public_api = new Public_API(
			$language_catalog,
			$scoped_context,
			$link_resolver,
			$visibility,
			$hreflang,
			$translation_groups,
			$term_translations,
			$post_changer,
			$term_mutations,
			$canonical,
			$editor_access,
			$modes,
			$post_languages,
			$term_languages,
			$comment_languages,
			$tag_parser,
			$nav_menus
		);

		// 5. Lazy factories for audience-scoped admin, background job, and REST services.
		$attachment_reference_initializer = null;
		$language_mutations               = null;
		$language_commands                = null;
		$linked_backfills                 = null;
		$linked_transitions               = null;
		$reference_backfill               = null;
		$handlers_registered              = false;
		$job_controller                   = null;
		$settings_commands                = null;
		$post_creator                     = null;
		$term_creation                    = null;
		$resources                        = null;
		$rest_errors                      = null;

		$get_language_mutations = static function () use ( &$language_mutations, $language_validator, $settings, $settings_validator ): Language_Mutation_Commands {
			return $language_mutations ??= new Language_Mutation_Commands( $language_validator, $settings, $settings_validator );
		};

		$get_language_commands = static function () use ( &$language_commands, $language_validator, $settings, $settings_validator, $option_registry, $wpdb ): Language_Commands {
			if ( null === $language_commands ) {
				$option_transition = new Default_Language_Transition( $option_registry, $wpdb );
				$language_commands = new Language_Commands(
					$language_validator,
					$settings,
					$settings_validator,
					array( $option_transition, 'prepare' )
				);
			}

			return $language_commands;
		};

		$get_linked_backfills = static function () use ( &$linked_backfills, $modes, $backfill_coordination, $jobs, $language_catalog ): Linked_Backfill_Coordinator {
			return $linked_backfills ??= new Linked_Backfill_Coordinator(
				$modes,
				$backfill_coordination,
				$jobs,
				static fn(): ?string => $language_catalog->default()?->code,
				static fn(): array => array_keys( $language_catalog->all( true ) )
			);
		};

		$get_linked_transitions = static function () use ( &$linked_transitions, $modes, $post_types, $taxonomies, $wpdb, $get_linked_backfills ): Linked_Mode_Transitioner {
			return $linked_transitions ??= new Linked_Mode_Transitioner( $modes, $post_types, $taxonomies, $wpdb, $get_linked_backfills() );
		};

		$get_reference_backfill = static function () use ( &$reference_backfill, $attachment_references, $jobs, $wpdb ): Attachment_Reference_Backfill_Handler {
			return $reference_backfill ??= new Attachment_Reference_Backfill_Handler( $attachment_references, $jobs, $wpdb );
		};

		$get_job_runner = static function () use (
			&$handlers_registered,
			$runner,
			$get_language_mutations,
			$jobs,
			$option_values,
			$wpdb,
			$pending_remappings,
			$nav_menus,
			$get_linked_backfills,
			$get_reference_backfill,
			$modes,
			$language_catalog,
			$attachment_translator
		): Job_Runner {
			if ( ! $handlers_registered ) {
				$language_mutations = $get_language_mutations();
				$runner->register_handler(
					'language-code-change',
					new Language_Code_Change_Handler( $language_mutations, $jobs, $option_values, $wpdb, $pending_remappings, $nav_menus )
				);
				$runner->register_handler(
					'language-delete',
					new Language_Delete_Handler( $language_mutations, $jobs, $option_values, $wpdb, $pending_remappings, $nav_menus )
				);
				$runner->register_handler(
					'type-backfill',
					new Type_Backfill_Handler( $get_linked_backfills(), $wpdb )
				);
				$runner->register_handler( 'attachment-reference-backfill', $get_reference_backfill() );
				$attachment_backfill = new Attachment_Backfill_Handler( $modes, $language_catalog, $attachment_translator, $jobs, $wpdb );
				$runner->register_handler( 'attachment-backfill', $attachment_backfill );
				$runner->register_handler( 'new-language-attachment', $attachment_backfill );
				$handlers_registered = true;
			}

			return $runner;
		};

		$get_job_controller = static function () use (
			&$job_controller,
			$get_language_commands,
			$get_language_mutations,
			$language_validator,
			$jobs,
			$get_job_runner,
			$attachment_scheduler,
			$wpdb
		): Job_Controller {
			return $job_controller ??= new Job_Controller(
				$get_language_commands(),
				$get_language_mutations(),
				new Language_Settings_Updater( $language_validator ),
				$jobs,
				$get_job_runner(),
				$attachment_scheduler,
				$wpdb
			);
		};

		$get_settings_commands = static function () use (
			&$settings_commands,
			$get_language_commands,
			$get_job_controller,
			$get_linked_transitions,
			$settings
		): Settings_Commands {
			return $settings_commands ??= new Settings_Commands(
				new Settings_Authorization(),
				$get_language_commands(),
				$get_job_controller(),
				$get_linked_transitions(),
				$settings
			);
		};

		$get_post_creator = static function () use (
			&$post_creator,
			$modes,
			$language_catalog,
			$language_availability,
			$post_translations,
			$sync_engine,
			$post_lifecycle,
			$wpdb,
			$transaction,
			$after_commit
		): Post_Translation_Creator {
			return $post_creator ??= new Post_Translation_Creator(
				$modes,
				$language_catalog,
				$language_availability,
				$post_translations,
				$sync_engine,
				$post_lifecycle,
				$wpdb,
				transaction: $transaction,
				publications: $after_commit
			);
		};

		$get_term_creation = static function () use (
			&$term_creation,
			$modes,
			$term_translations,
			$sync_engine,
			$term_hooks,
			$assignment_lock,
			$reference_policy
		): Term_Translation_Creation_Service {
			return $term_creation ??= new Term_Translation_Creation_Service(
				$modes,
				$term_translations,
				$sync_engine,
				$term_hooks,
				$assignment_lock,
				$reference_policy
			);
		};

		$get_resources = static function () use ( &$resources, $visibility, $link_resolver, $term_identities ): Translation_Resource_Projector {
			return $resources ??= new Translation_Resource_Projector( $visibility, $link_resolver, $term_identities );
		};

		$get_rest_errors = static function () use ( &$rest_errors, $language_catalog, $language_availability ): Translation_REST_Errors {
			return $rest_errors ??= new Translation_REST_Errors( $language_catalog, $language_availability, new Mutation_Error_Normalizer() );
		};

		return new Runtime_Composition(
			$public_api,
			array(
				new Service_Group(
					Service_Group::ALWAYS,
					array(
						$admin_context,
						$post_lifecycle,
						$attachment_deletion,
						$comment_lifecycle,
						$term_hooks,
						$term_collisions,
						$assignment_coordinator,
						new Post_Query_Filter(
							$modes,
							$query_context,
							$query_guard,
							$wpdb,
							$backfill_coordination,
							$hierarchical_pages,
							array( $sitemap_integration, 'authorizes_active_languages' ),
							$exact_paths
						),
						new Post_Slug_Filter( $modes, $wpdb, $language_catalog, $language_availability ),
						new Term_Query_Filter(
							$modes,
							$query_context,
							$query_guard,
							$wpdb,
							$backfill_coordination,
							$relationship_query_auth,
							array( $sitemap_integration, 'authorizes_active_languages' )
						),
						new Comment_Query_Filter( $query_context, $query_guard, $wpdb, $modes ),
					)
				),
				new Service_Group(
					Service_Group::FRONTEND,
					static function () use ( $modes, $language_catalog, $scoped_context, $tag_parser, $public_api ): array {
						$projection_context = new Projection_Context();

						return array(
							new Frontend_Field_Projector( $modes, $language_catalog, $scoped_context, $tag_parser, $projection_context ),
							new Metadata_Projector( $modes, $language_catalog, $scoped_context, $tag_parser, $projection_context ),
							new Translation_URL_Token_Buffer( $public_api ),
						);
					}
				),
				new Service_Group(
					Service_Group::ALWAYS,
					array(
						$slug_generator,
						$rewrite_manager,
						$request_router,
						$link_resolver,
						$sitemap_integration,
						new Document_Language( $language_catalog, $scoped_context ),
						$hreflang,
						$canonical,
						new Translation_URL_Shortcode(),
						new Option_Interceptor( $option_registry, $option_values, $language_catalog, $scoped_context ),
						$nav_menus,
						$attachment_scheduler,
						$post_translations,
						$term_translations,
						$sync_hooks,
						$attachment_metadata,
						$attachment_translator,
						$attachment_edits,
						$featured_image_boundary,
						new Abilities_Registrar( $language_availability ),
						new Entity_Fields( $modes, $language_catalog ),
					)
				),
				new Service_Group(
					Service_Group::JOBS,
					static function () use (
						$schema,
						&$attachment_reference_initializer,
						$wpdb,
						$attachment_references,
						$modes,
						$post_types,
						$taxonomies,
						$get_linked_transitions,
						$language_catalog,
						$get_job_runner,
						$get_reference_backfill,
						$get_job_controller
					): array {
						$attachment_reference_initializer ??= new Attachment_Reference_Index_Initializer( $wpdb, $attachment_references );
						$registration_opt_ins               = new Registration_Opt_In_Activator(
							$modes,
							$post_types,
							$taxonomies,
							$get_linked_transitions(),
							static fn(): bool => null !== $language_catalog->default()
						);

						return array(
							$schema,
							$attachment_reference_initializer,
							$registration_opt_ins,
							$get_job_runner(),
							$get_reference_backfill(),
							$get_job_controller(),
						);
					}
				),
				new Service_Group(
					Service_Group::ADMIN,
					static function () use (
						$language_catalog,
						$admin_context,
						$flag_registry,
						$modes,
						$post_languages,
						$translation_groups,
						$language_availability,
						$get_post_creator,
						$attachment_translator,
						$query_context,
						$backfill_coordination,
						$wpdb,
						$term_languages,
						$get_term_creation,
						$term_identities,
						$scoped_context,
						$get_settings_commands,
						$jobs,
						$get_job_runner,
						$field_registry,
						$attachment_fields,
						$post_types,
						$taxonomies,
						$settings,
						$get_job_controller,
						$get_language_mutations,
						$nav_menus
					): array {
						$post_list = new Post_List(
							$language_catalog,
							$modes,
							$post_languages,
							$translation_groups,
							$language_availability,
							new Post_Translation_Creation_Action( $modes, $get_post_creator(), $attachment_translator )
						);
						$term_list = new Term_List(
							$language_catalog,
							$modes,
							$term_languages,
							$translation_groups,
							$language_availability,
							new Term_Translation_Creation_Action( $modes, $get_term_creation(), $term_identities )
						);

						$settings_commands = $get_settings_commands();
						$job_controller    = $get_job_controller();
						$runner            = $get_job_runner();
						$form              = new Form_View();
						$operations        = new Operations_Status( $jobs, $runner );
						$field_targets     = new Field_Target_Catalog( $modes, $field_registry, $attachment_fields );
						$validator         = new Settings_Validator();
						$tabs              = array();
						foreach (
							array(
								new Languages_Tab( $language_catalog, $form ),
								new Content_Tab( $modes, $post_types, $taxonomies, $form, $language_catalog ),
								new Fields_Tab( $field_targets, $field_registry, $attachment_fields, $form, $settings ),
								new Operations_Tab( $operations ),
							) as $tab
						) {
							$tabs[ $tab->slug() ] = $tab;
						}
						$tab_actions = array(
							'languages'  => new Languages_Actions( $settings_commands, $validator ),
							'content'    => new Content_Actions( $settings_commands, $post_types, $taxonomies ),
							'fields'     => new Fields_Actions( $settings_commands, $field_targets, $validator ),
							'operations' => new Operations_Actions( $operations, $job_controller ),
						);

						return array(
							new Admin_Bar( $language_catalog, $admin_context, $flag_registry ),
							$post_list,
							new Native_Inline_Edit_Taxonomies( $modes, $post_languages, $language_availability ),
							new Post_Status_Counts( $modes, $query_context, $backfill_coordination, $wpdb ),
							new Media_List( $post_list, $modes, $post_languages ),
							$term_list,
							new Comment_Status_Counts( $modes, $query_context ),
							new Comment_List( $language_catalog, $language_availability, $modes, $wpdb ),
							new Editor_Assets( $modes ),
							new Admin_Assets( $modes ),
							new Post_Parent_Dropdown( $modes ),
							new Term_Parent_Dropdown( $modes, $language_catalog, $scoped_context, $term_languages ),
							new Settings_Page( $tabs, $tab_actions, $settings ),
							new Language_Deletion_Page( $language_catalog, $get_language_mutations(), $settings_commands ),
							new Nav_Menu_Locations_Admin( $nav_menus, $language_catalog ),
						);
					}
				),
				new Service_Group(
					Service_Group::REST,
					static function () use (
						$modes,
						$language_catalog,
						$language_availability,
						$post_languages,
						$wpdb,
						$visibility,
						$get_resources,
						$term_languages,
						$translation_groups,
						$scoped_context,
						$editor_access,
						$post_translations,
						$get_post_creator,
						$post_changer,
						$flag_registry,
						$post_link_confirm,
						$get_rest_errors,
						$term_translations,
						$get_term_creation,
						$term_mutations,
						$term_identities,
						$get_settings_commands,
						$field_registry,
						$attachment_fields,
						$option_registry,
						$jobs,
						$get_job_runner
					): array {
						$resources       = $get_resources();
						$rest_errors     = $get_rest_errors();
						$post_candidates = new Post_Link_Candidate_Search( $scoped_context, $language_availability, $language_catalog, $flag_registry, $post_translations );

						return array(
							new Auto_Draft_Promotion( $modes ),
							new Rest_Query_Filter( $modes, $language_catalog, $language_availability, $post_languages, $wpdb ),
							new Resource_Fields( $modes, $visibility, $resources, $term_languages, $translation_groups ),
							new Languages_Controller( $language_availability ),
							new Context_Controller( $scoped_context, $language_catalog, $editor_access ),
							new Post_Translations_Controller(
								$modes,
								$language_availability,
								$post_translations,
								$get_post_creator(),
								$post_changer,
								$visibility,
								$resources,
								$post_candidates,
								$post_link_confirm,
								$rest_errors
							),
							new Term_Translations_Controller(
								$modes,
								$term_translations,
								$get_term_creation(),
								$term_mutations,
								$visibility,
								$resources,
								$term_identities,
								$rest_errors
							),
							new Object_Language_Controller(
								$modes,
								$post_changer,
								$term_mutations,
								$term_translations,
								$term_identities,
								$rest_errors
							),
							new Settings_Controller( $language_catalog, $modes, $get_settings_commands(), new Settings_REST_Schema() ),
							new Fields_Controller( $field_registry, $attachment_fields, $option_registry ),
							new Jobs_Controller( $jobs, $get_job_runner() ),
						);
					}
				),
			)
		);
	}
}
