<?php
/**
 * Focused production-service composition for integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Context\Language_Context;
use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Database\Post_Language_Reader;
use PressWOW\MultiLanguage\Database\Term_Identity_Reader;
use PressWOW\MultiLanguage\Database\Term_Language_Reader;
use PressWOW\MultiLanguage\Database\Translation_Group_Read_Model;
use PressWOW\MultiLanguage\Integration\Translation_Visibility_Policy;
use PressWOW\MultiLanguage\Jobs\Job_Store;
use PressWOW\MultiLanguage\Languages\Flag_Registry;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Languages\Language_Commands;
use PressWOW\MultiLanguage\Languages\Language_Mutation_Commands;
use PressWOW\MultiLanguage\Languages\Language_Validator;
use PressWOW\MultiLanguage\Modes\Configuration\Taxonomy_Registry;
use PressWOW\MultiLanguage\Modes\Configuration\Type_Registry;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Modes\Linked\Backfill_Coordination_Repository;
use PressWOW\MultiLanguage\Modes\Linked\Linked_Backfill_Coordinator;
use PressWOW\MultiLanguage\Modes\Linked\Linked_Mode_Transitioner;
use PressWOW\MultiLanguage\Options\Multilingual_Settings_Validator;
use PressWOW\MultiLanguage\Options\Settings_Repository;
use PressWOW\MultiLanguage\Routing\Hreflang;
use PressWOW\MultiLanguage\Routing\Link_Resolver;

/** Builds focused production service graphs for integration tests. */
final class Test_Service_Factory {

	public static function database(): wpdb {
		global $wpdb;

		return $wpdb;
	}

	public static function languages(
		?wpdb $database = null,
		?Closure $before_compare_and_swap = null,
		?callable $default_transition = null,
		?Closure $control_query_executor = null
	): Test_Language_Runtime {
		$database ??= self::database();
		$settings   = Explicit_Dependency_Test_Factory::settings(
			$database,
			$before_compare_and_swap,
			$control_query_executor
		);

		$validator          = new Language_Validator( new Flag_Registry() );
		$settings_validator = new Multilingual_Settings_Validator();

		return new Test_Language_Runtime(
			new Language_Catalog( $validator, $settings ),
			new Language_Availability( $settings ),
			new Language_Commands( $validator, $settings, $settings_validator, $default_transition ),
			new Language_Mutation_Commands( $validator, $settings, $settings_validator ),
			$settings
		);
	}

	public static function modes(
		?wpdb $database = null,
		?Settings_Repository $settings_repository = null
	): Content_Mode_Registry {
		$database ??= self::database();

		return new Content_Mode_Registry(
			new Type_Registry(),
			new Taxonomy_Registry(),
			$settings_repository ?? Explicit_Dependency_Test_Factory::settings( $database )
		);
	}

	public static function linked_activator(
		Language_Catalog|Test_Language_Runtime $languages,
		Job_Store $jobs,
		?wpdb $database = null,
		?callable $after_type_lock = null,
		?Settings_Repository $settings_repository = null,
		?Content_Mode_Registry $modes = null
	): Test_Linked_Mode_Runtime {
		$database            ??= self::database();
		$settings_repository ??= Explicit_Dependency_Test_Factory::settings( $database );
		$modes               ??= self::modes( $database, $settings_repository );
		$catalog               = $languages instanceof Test_Language_Runtime ? $languages->catalog : $languages;

		$coordination = new Backfill_Coordination_Repository(
			$settings_repository,
			$jobs,
			new Multilingual_Settings_Validator()
		);
		$backfills    = new Linked_Backfill_Coordinator(
			$modes,
			$coordination,
			$jobs,
			static fn(): ?string => $catalog->default()?->code,
			static fn(): array => array_keys( $catalog->all( true ) )
		);
		$transitions  = new Linked_Mode_Transitioner(
			$modes,
			new Type_Registry(),
			new Taxonomy_Registry(),
			$database,
			$backfills,
			$after_type_lock
		);

		return new Test_Linked_Mode_Runtime(
			$transitions,
			$coordination,
			$backfills
		);
	}

	public static function mode_runtime(
		Language_Catalog|Test_Language_Runtime $languages,
		Job_Store $jobs,
		?wpdb $database = null,
		?Settings_Repository $settings_repository = null
	): Test_Mode_Runtime {
		$database            ??= self::database();
		$settings_repository ??= Explicit_Dependency_Test_Factory::settings( $database );
		$modes                 = self::modes( $database, $settings_repository );

		return new Test_Mode_Runtime(
			$modes,
			self::linked_activator(
				$languages,
				$jobs,
				$database,
				settings_repository: $settings_repository,
				modes: $modes
			)
		);
	}

	public static function hreflang(
		Content_Mode_Registry $modes,
		Language_Catalog|Test_Language_Runtime $languages,
		Link_Resolver $links,
		?Scoped_Context $context = null,
		?wpdb $database = null
	): Hreflang {
		$database   ??= self::database();
		$catalog      = $languages instanceof Test_Language_Runtime ? $languages->catalog : $languages;
		$availability = $languages instanceof Test_Language_Runtime
		? $languages->availability
		: new Language_Availability( Explicit_Dependency_Test_Factory::settings( $database ) );
		$identities   = new Term_Identity_Reader( $database );
		$visibility   = new Translation_Visibility_Policy(
			$modes,
			$availability,
			new Post_Language_Reader( $database ),
			new Term_Language_Reader( $database ),
			$identities
		);

		return new Hreflang(
			$catalog,
			new Translation_Group_Read_Model( $database, $availability, $identities ),
			$visibility,
			$links,
			$context ?? new Scoped_Context( new Language_Context( null, false, 'default' ) ),
			new Cache_Versions()
		);
	}
}
