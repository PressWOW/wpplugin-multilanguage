<?php
/**
 * Focused production-service composition for integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Modes\Configuration\Type_Registry;
use PressWOW\MultiLanguage\Jobs\Job_Store;
use PressWOW\MultiLanguage\Database\Post_Language_Reader;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Database\Term_Language_Reader;
use PressWOW\MultiLanguage\Database\Term_Identity_Reader;
use PressWOW\MultiLanguage\Database\Translation_Group_Read_Model;
use PressWOW\MultiLanguage\Integration\Translation_Visibility_Policy;
use PressWOW\MultiLanguage\Context\Language_Context;
use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Languages\Flag_Registry;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Languages\Language_Commands;
use PressWOW\MultiLanguage\Languages\Language_Mutation_Commands;
use PressWOW\MultiLanguage\Languages\Language_Validator;
use PressWOW\MultiLanguage\Options\Multilingual_Settings_Validator;
use PressWOW\MultiLanguage\Options\Settings_Repository;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Modes\Content_Mode;
use PressWOW\MultiLanguage\Modes\Linked\Backfill_Coordination_Repository;
use PressWOW\MultiLanguage\Modes\Linked\Linked_Backfill_Coordinator;
use PressWOW\MultiLanguage\Modes\Linked\Linked_Mode_Transitioner;
use PressWOW\MultiLanguage\Modes\Linked\Linked_Object_Type;
use PressWOW\MultiLanguage\Modes\Linked\Registration_Opt_In_Activator;
use PressWOW\MultiLanguage\Routing\Hreflang;
use PressWOW\MultiLanguage\Routing\Link_Resolver;
use PressWOW\MultiLanguage\Modes\Configuration\Taxonomy_Registry;

final class Test_Mode_Runtime {

	public function __construct(
		public readonly Content_Mode_Registry $modes,
		public readonly Test_Linked_Mode_Runtime $activator
	) {}
}

final class Test_Linked_Mode_Runtime {

	public function __construct(
		private Linked_Mode_Transitioner $transitions,
		private Backfill_Coordination_Repository $coordination,
		private Linked_Backfill_Coordinator $backfills,
		private Registration_Opt_In_Activator $registration
	) {}

	public function transition_post_type( string $post_type, ?Content_Mode $mode ): void {
		$this->transitions->transition( Linked_Object_Type::post_type( $post_type ), $mode );
	}

	public function transition_taxonomy( string $taxonomy, ?Content_Mode $mode ): void {
		$this->transitions->transition( Linked_Object_Type::taxonomy( $taxonomy ), $mode );
	}

	public function activate_post_type( string $post_type, bool $internal = false ): string {
		return $this->transitions->activate( Linked_Object_Type::post_type( $post_type ), $internal );
	}

	public function activate_taxonomy( string $taxonomy, bool $opt_in = false ): string {
		return $this->transitions->activate( Linked_Object_Type::taxonomy( $taxonomy ), $opt_in );
	}

	public function leave_post_type( string $post_type, ?Content_Mode $mode ): void {
		$this->transitions->leave( Linked_Object_Type::post_type( $post_type ), $mode );
	}

	public function leave_taxonomy( string $taxonomy, ?Content_Mode $mode ): void {
		$this->transitions->leave( Linked_Object_Type::taxonomy( $taxonomy ), $mode );
	}

	public function is_internal_gutenberg_type( string $post_type ): bool {
		return $this->coordination->is_internal_gutenberg_type( $post_type );
	}

	public function is_backfilling_post_type( string $post_type ): bool {
		return $this->coordination->is_backfilling( Linked_Object_Type::post_type( $post_type ) );
	}

	public function is_backfilling_taxonomy( string $taxonomy ): bool {
		return $this->coordination->is_backfilling( Linked_Object_Type::taxonomy( $taxonomy ) );
	}

	public function backfill_job_id( string $type, string $kind = 'post' ): string {
		return $this->coordination->job_id( $this->object_type( $kind, $type ) );
	}

	public function generation( string $type, string $kind = 'post' ): string {
		return $this->coordination->generation( $this->object_type( $kind, $type ) );
	}

	public function synchronize_registration_opt_ins(): void {
		$this->registration->synchronize();
	}

	public function transitioner(): Linked_Mode_Transitioner {
		return $this->transitions;
	}

	public function coordination_repository(): Backfill_Coordination_Repository {
		return $this->coordination;
	}

	public function backfill_coordinator(): Linked_Backfill_Coordinator {
		return $this->backfills;
	}

	private function object_type( string $kind, string $type ): Linked_Object_Type {
		return 'term' === $kind ? Linked_Object_Type::taxonomy( $type ) : Linked_Object_Type::post_type( $type );
	}
}

/** Test-only bundle exposing the narrow language services from one shared repository. */
final class Test_Language_Runtime {

	public const OPTION = Settings_Repository::OPTION;

	public const CACHE_GROUP = 'pwmlang_languages';

	public function __construct(
		public readonly Language_Catalog $catalog,
		public readonly Language_Availability $availability,
		public readonly Language_Commands $commands,
		public readonly Language_Mutation_Commands $mutations,
		public readonly Settings_Repository $settings
	) {}

	public function __call( string $method, array $arguments ): mixed {
		$legacy = array(
			'cancel_mutation'                => array( $this->mutations, 'cancel' ),
			'rollback_planned_mutation'      => array( $this->mutations, 'rollback_planned' ),
			'finalize_verified_cancellation' => array( $this->mutations, 'finalize_cancellation' ),
			'finalize_verified_code_change'  => array( $this->mutations, 'finalize_code_change' ),
			'finalize_verified_deletion'     => array( $this->mutations, 'finalize_deletion' ),
		);
		if ( isset( $legacy[ $method ] ) ) {
			return $legacy[ $method ]( ...$arguments );
		}
		foreach ( array( $this->catalog, $this->availability, $this->commands, $this->mutations ) as $service ) {
			if ( method_exists( $service, $method ) ) {
				return $service->$method( ...$arguments );
			}
		}

		throw new BadMethodCallException( 'Unknown test language service method.' );
	}
}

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
		$catalog = $languages instanceof Test_Language_Runtime ? $languages->catalog : $languages;

		$coordination = new Backfill_Coordination_Repository(
			$settings_repository,
			$jobs,
			new Multilingual_Settings_Validator()
		);
		$backfills = new Linked_Backfill_Coordinator(
			$modes,
			$coordination,
			$jobs,
			static fn(): ?string => $catalog->default()?->code,
			static fn(): array => array_keys( $catalog->all( true ) )
		);
		$transitions = new Linked_Mode_Transitioner(
			$modes,
			new Type_Registry(),
			new Taxonomy_Registry(),
			$database,
			$backfills,
			$after_type_lock
		);
		$registration = new Registration_Opt_In_Activator(
			$modes,
			new Type_Registry(),
			new Taxonomy_Registry(),
			$transitions,
			static fn(): bool => null !== $catalog->default()
		);

		return new Test_Linked_Mode_Runtime(
			$transitions,
			$coordination,
			$backfills,
			$registration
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
