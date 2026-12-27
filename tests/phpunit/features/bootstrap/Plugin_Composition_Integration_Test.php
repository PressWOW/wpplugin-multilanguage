<?php
/**
 * Plugin composition-root integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Bootstrap\Runtime_Composition;
use PressWOW\MultiLanguage\Bootstrap\Runtime_Module;
use PressWOW\MultiLanguage\Bootstrap\Service_Group;
use PressWOW\MultiLanguage\Content\Pending_Remapping_Runner;
use PressWOW\MultiLanguage\Content\Post_Language_Changer;
use PressWOW\MultiLanguage\Content\Post_Reference_Remapper;
use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Database\Schema;
use PressWOW\MultiLanguage\Integration\Public_API;
use PressWOW\MultiLanguage\Jobs\Attachment_Reference_Backfill_Handler;
use PressWOW\MultiLanguage\Jobs\Job_Runner;
use PressWOW\MultiLanguage\Media\Attachment_Reference_Index_Initializer;
use PressWOW\MultiLanguage\Media\Attachment_Translator;
use PressWOW\MultiLanguage\Media\Featured_Image_Language_Boundary;
use PressWOW\MultiLanguage\Modes\Linked\Registration_Opt_In_Activator;
use PressWOW\MultiLanguage\Plugin;
use PressWOW\MultiLanguage\Routing\Request_Router;
use PressWOW\MultiLanguage\Routing\Rewrite_Manager;
use PressWOW\MultiLanguage\Routing\Translation_URL_Token_Buffer;

/**
 * Locks the runtime service sequence that determines WordPress hook order.
 */
final class Plugin_Composition_Integration_Test extends WP_UnitTestCase {

	/**
	 * Feature assembly must retain the established service order across lazy audiences.
	 */
	public function test_feature_assembly_preserves_service_registration_order(): void {
		$plugin = Plugin::initialized();

		self::assertInstanceOf( Plugin::class, $plugin );

		$runtime_property = new ReflectionProperty( Plugin::class, 'runtime' );
		$runtime          = $runtime_property->getValue( $plugin );
		self::assertInstanceOf( Runtime_Composition::class, $runtime );
		self::assertSame(
			array( Service_Group::ALWAYS, Service_Group::FRONTEND, Service_Group::ALWAYS, Service_Group::JOBS, Service_Group::ADMIN, Service_Group::REST ),
			array_map( static fn( Service_Group $group ): string => $group->audience, $runtime->service_groups )
		);

		$registered_services = array_merge(
			...array_map(
				static fn( Service_Group $group ): array => $group->services(),
				$runtime->service_groups
			)
		);
		$classes             = array_map( 'get_class', $registered_services );
		$services_by_class   = array_combine( $classes, $registered_services );

		foreach ( $registered_services as $service ) {
			self::assertInstanceOf( Hookable::class, $service );
		}

		self::assertSame(
			array(
				PressWOW\MultiLanguage\Admin\Admin_Context::class,
				PressWOW\MultiLanguage\Content\Post_Language_Lifecycle::class,
				PressWOW\MultiLanguage\Media\Attachment_Deletion_Protector::class,
				PressWOW\MultiLanguage\Comments\Comment_Language_Lifecycle::class,
				PressWOW\MultiLanguage\Terms\Term_Language_Hooks::class,
				PressWOW\MultiLanguage\Terms\Term_Collision_Filter::class,
				PressWOW\MultiLanguage\Terms\Term_Assignment_Coordinator::class,
				PressWOW\MultiLanguage\Query\Post_Query_Filter::class,
				PressWOW\MultiLanguage\Query\Post_Slug_Filter::class,
				PressWOW\MultiLanguage\Query\Term_Query_Filter::class,
				PressWOW\MultiLanguage\Query\Comment_Query_Filter::class,
				PressWOW\MultiLanguage\Modes\Integrated\Frontend_Field_Projector::class,
				PressWOW\MultiLanguage\Modes\Integrated\Metadata_Projector::class,
				Translation_URL_Token_Buffer::class,
				PressWOW\MultiLanguage\Modes\Integrated\Integrated_Slug_Generator::class,
				Rewrite_Manager::class,
				Request_Router::class,
				PressWOW\MultiLanguage\Routing\Link_Resolver::class,
				PressWOW\MultiLanguage\Routing\Sitemap_Integration::class,
				PressWOW\MultiLanguage\Routing\Document_Language::class,
				PressWOW\MultiLanguage\Routing\Hreflang::class,
				PressWOW\MultiLanguage\Routing\Canonical::class,
				PressWOW\MultiLanguage\Integration\Translation_URL_Shortcode::class,
				PressWOW\MultiLanguage\Options\Option_Interceptor::class,
				PressWOW\MultiLanguage\Menus\Nav_Menu_Locations::class,
				PressWOW\MultiLanguage\Jobs\New_Language_Attachment_Scheduler::class,
				PressWOW\MultiLanguage\Translations\Post_Translations::class,
				PressWOW\MultiLanguage\Translations\Term_Translations::class,
				PressWOW\MultiLanguage\Sync\Sync_Hooks::class,
				PressWOW\MultiLanguage\Media\Attachment_Metadata_Synchronizer::class,
				Attachment_Translator::class,
				PressWOW\MultiLanguage\Media\Attachment_Edit_Coordinator::class,
				Featured_Image_Language_Boundary::class,
				PressWOW\MultiLanguage\Integration\Abilities_Registrar::class,
				PressWOW\MultiLanguage\Admin\Entity_Fields::class,
				Schema::class,
				Attachment_Reference_Index_Initializer::class,
				Registration_Opt_In_Activator::class,
				Job_Runner::class,
				Attachment_Reference_Backfill_Handler::class,
				PressWOW\MultiLanguage\Jobs\Job_Controller::class,
				PressWOW\MultiLanguage\Admin\Admin_Bar::class,
				PressWOW\MultiLanguage\Admin\Post_List::class,
				PressWOW\MultiLanguage\Admin\Native_Inline_Edit_Taxonomies::class,
				PressWOW\MultiLanguage\Admin\Post_Status_Counts::class,
				PressWOW\MultiLanguage\Admin\Media_List::class,
				PressWOW\MultiLanguage\Admin\Term_List::class,
				PressWOW\MultiLanguage\Admin\Comment_Status_Counts::class,
				PressWOW\MultiLanguage\Admin\Comment_List::class,
				PressWOW\MultiLanguage\Editor\Editor_Assets::class,
				PressWOW\MultiLanguage\Admin\Admin_Assets::class,
				PressWOW\MultiLanguage\Admin\Post_Parent_Dropdown::class,
				PressWOW\MultiLanguage\Admin\Term_Parent_Dropdown::class,
				PressWOW\MultiLanguage\Admin\Settings_Page::class,
				PressWOW\MultiLanguage\Admin\Language_Deletion_Page::class,
				PressWOW\MultiLanguage\Menus\Nav_Menu_Locations_Admin::class,
				PressWOW\MultiLanguage\Editor\Auto_Draft_Promotion::class,
				PressWOW\MultiLanguage\Query\Rest_Query_Filter::class,
				PressWOW\MultiLanguage\REST\Resource_Fields::class,
				PressWOW\MultiLanguage\REST\Languages_Controller::class,
				PressWOW\MultiLanguage\REST\Context_Controller::class,
				PressWOW\MultiLanguage\REST\Post_Translations_Controller::class,
				PressWOW\MultiLanguage\REST\Term_Translations_Controller::class,
				PressWOW\MultiLanguage\REST\Object_Language_Controller::class,
				PressWOW\MultiLanguage\REST\Settings_Controller::class,
				PressWOW\MultiLanguage\REST\Fields_Controller::class,
				PressWOW\MultiLanguage\REST\Jobs_Controller::class,
			),
			$classes
		);
		self::assertTrue( shortcode_exists( 'translation-url' ) );
		self::assertSame(
			10,
			has_action(
				'template_redirect',
				array( $services_by_class[ Translation_URL_Token_Buffer::class ], 'start' )
			)
		);
		self::assertSame(
			0,
			has_action(
				'template_redirect',
				array( $services_by_class[ Request_Router::class ], 'dispatch' )
			)
		);
	}

	public function test_fresh_composition_defers_audience_groups_shares_reference_policy_and_omits_test_or_housekeeping_hooks(): void {
		global $wpdb, $wp_filter;

		$fresh = ( new Runtime_Module() )->compose( $wpdb );
		self::assertSame(
			array( true, false, true, false, false, false ),
			array_map( static fn( Service_Group $group ): bool => $group->is_resolved(), $fresh->service_groups )
		);

		$always_services   = array_merge( $fresh->service_groups[0]->services(), $fresh->service_groups[2]->services() );
		$services_by_class = array_combine( array_map( 'get_class', $always_services ), $always_services );
		$translator        = $services_by_class[ Attachment_Translator::class ];
		$featured          = $services_by_class[ Featured_Image_Language_Boundary::class ];
		self::assertInstanceOf( Attachment_Translator::class, $translator );
		self::assertInstanceOf( Featured_Image_Language_Boundary::class, $featured );

		$translator_policy = ( new ReflectionProperty( Attachment_Translator::class, 'reference_policy' ) )->getValue( $translator );
		$featured_policy   = ( new ReflectionProperty( Featured_Image_Language_Boundary::class, 'references' ) )->getValue( $featured );
		$changer           = ( new ReflectionProperty( Public_API::class, 'post_changer' ) )->getValue( $fresh->public_api );
		self::assertInstanceOf( Post_Language_Changer::class, $changer );
		$runner   = ( new ReflectionProperty( Post_Language_Changer::class, 'runner' ) )->getValue( $changer );
		self::assertInstanceOf( Pending_Remapping_Runner::class, $runner );
		$remapper = ( new ReflectionProperty( Pending_Remapping_Runner::class, 'reference_remapper' ) )->getValue( $runner );
		self::assertInstanceOf( Post_Reference_Remapper::class, $remapper );
		$remapper_policy = ( new ReflectionProperty( Post_Reference_Remapper::class, 'references' ) )->getValue( $remapper );

		self::assertSame( $translator_policy, $featured_policy );
		self::assertSame( $translator_policy, $remapper_policy );

		self::assertFalse( has_action( 'pwmlang_render_settings_test' ) );
		self::assertFalse( has_action( 'pwmlang_render_language_deletion_test' ) );

		$init_callbacks = array();
		if ( isset( $wp_filter['init'] ) && $wp_filter['init'] instanceof WP_Hook ) {
			foreach ( $wp_filter['init']->callbacks as $priority_callbacks ) {
				foreach ( $priority_callbacks as $entry ) {
					$function = $entry['function'] ?? null;
					if ( is_array( $function ) && is_object( $function[0] ?? null ) ) {
						$init_callbacks[] = get_class( $function[0] ) . '::' . (string) ( $function[1] ?? '' );
					}
				}
			}
		}

		foreach (
			array(
				Schema::class,
				Attachment_Reference_Index_Initializer::class,
				Registration_Opt_In_Activator::class,
				Job_Runner::class,
				Attachment_Reference_Backfill_Handler::class,
			) as $excluded_class
		) {
			foreach ( $init_callbacks as $registered_callback ) {
				self::assertStringStartsNotWith( $excluded_class . '::', $registered_callback );
			}
		}
		self::assertNotContains( Rewrite_Manager::class . '::maybe_flush', $init_callbacks );
	}
}
