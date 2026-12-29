<?php
/**
 * Test-only bundle exposing narrow language services from one shared repository.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Languages\Language_Commands;
use PressWOW\MultiLanguage\Languages\Language_Mutation_Commands;
use PressWOW\MultiLanguage\Options\Settings_Repository;

/** Bundles narrow language services backed by one Settings_Repository instance. */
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
}
