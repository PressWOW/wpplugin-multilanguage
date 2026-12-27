<?php
/**
 * Translation service integration-test composition.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Database\Post_Translation_Repository;
use PressWOW\MultiLanguage\Database\Term_Translation_Repository;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Languages\Language_Mutation_Barrier;
use PressWOW\MultiLanguage\Translations\Post_Translations;
use PressWOW\MultiLanguage\Translations\Term_Translations;

/** Builds explicit translation graphs for integration tests. */
final class Translation_Service_Test_Factory {

	public static function posts(
		Post_Translation_Repository $repository,
		Language_Catalog $languages,
		Language_Availability $availability,
		Cache_Versions $cache_versions,
		?wpdb $database = null,
		?callable $type_validation_checkpoint = null
	): Post_Translations {
		if ( null === $database ) {
			global $wpdb;
			$database = $wpdb;
		}

		return new Post_Translations(
			$repository,
			$languages,
			$availability,
			$cache_versions,
			$database,
			new Language_Mutation_Barrier( $database ),
			type_validation_checkpoint: $type_validation_checkpoint
		);
	}

	public static function terms(
		Term_Translation_Repository $repository,
		Language_Catalog $languages,
		Language_Availability $availability,
		Cache_Versions $cache_versions,
		?wpdb $database = null
	): Term_Translations {
		if ( null === $database ) {
			global $wpdb;
			$database = $wpdb;
		}

		return new Term_Translations(
			$repository,
			$languages,
			$availability,
			$cache_versions,
			$database,
			new Language_Mutation_Barrier( $database )
		);
	}
}
