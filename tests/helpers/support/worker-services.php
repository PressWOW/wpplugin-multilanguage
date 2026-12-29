<?php
/**
 * Shared service-wiring factories for integration test workers.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Database\Group_Lock;
use PressWOW\MultiLanguage\Database\Post_Translation_Repository;
use PressWOW\MultiLanguage\Database\Term_Identity_Reader;
use PressWOW\MultiLanguage\Database\Term_Translation_Repository;
use PressWOW\MultiLanguage\Languages\Flag_Registry;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Languages\Language_Validator;
use PressWOW\MultiLanguage\Modes\Configuration\Taxonomy_Registry;
use PressWOW\MultiLanguage\Modes\Configuration\Type_Registry;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Options\Settings_Repository;
use PressWOW\MultiLanguage\Sync\Field_Registry;
use PressWOW\MultiLanguage\Sync\Sync_Engine;
use PressWOW\MultiLanguage\Sync\Sync_Plan;

/** @return array{Settings_Repository, Language_Catalog, Language_Availability, Content_Mode_Registry, Type_Registry, Taxonomy_Registry} */
function pwmlang_worker_language_services( wpdb $db ): array {
	$settings   = new Settings_Repository( $db );
	$languages  = new Language_Catalog( new Language_Validator( new Flag_Registry() ), $settings );
	$post_types = new Type_Registry();
	$taxonomies = new Taxonomy_Registry();
	$modes      = new Content_Mode_Registry( $post_types, $taxonomies, $settings );

	return array( $settings, $languages, new Language_Availability( $settings ), $modes, $post_types, $taxonomies );
}

/** @return array{Group_Lock, Cache_Versions, Post_Translation_Repository, Term_Translation_Repository} */
function pwmlang_worker_repos( wpdb $db, ?callable $checkpoint = null ): array {
	$lock     = new Group_Lock( $db );
	$versions = new Cache_Versions();

	return array(
		$lock,
		$versions,
		new Post_Translation_Repository( $db, $lock, $versions, null, $checkpoint ),
		new Term_Translation_Repository( $db, $lock, $versions, null, $checkpoint ),
	);
}

/** @return array{Sync_Plan, Sync_Engine} */
function pwmlang_worker_sync_engine(
	wpdb $db,
	Settings_Repository $settings,
	Language_Catalog $languages,
	Language_Availability $availability,
	Group_Lock $lock,
	Post_Translation_Repository $posts,
	Term_Translation_Repository $terms,
	?callable $filter = null,
	bool $allow_objects = false
): array {
	$registry = new Field_Registry( $db, new Term_Identity_Reader( $db ), $filter, allow_object_registrations: $allow_objects );
	$plan     = new Sync_Plan( $registry, $settings );

	return array( $plan, new Sync_Engine( $plan, $posts, $terms, $languages, $availability, $lock, $db ) );
}
