<?php
/**
 * Request router composition for integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Database\Post_Language_Reader;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Options\Settings_Repository;
use PressWOW\MultiLanguage\Routing\Browser_Language_Parser;
use PressWOW\MultiLanguage\Routing\Canonical_Redirect_Policy;
use PressWOW\MultiLanguage\Routing\Language_Path;
use PressWOW\MultiLanguage\Routing\Preference_Cookie;
use PressWOW\MultiLanguage\Routing\Request_Context;
use PressWOW\MultiLanguage\Routing\Request_Router;
use PressWOW\MultiLanguage\Routing\Rewrite_Manager;
use PressWOW\MultiLanguage\Translations\Post_Translations;

/** Builds Request_Router with explicit collaborators for integration tests. */
final class Request_Router_Test_Factory {

	/** @param callable(\WP_Post): string $exact_post_url */
	public static function create(
		Language_Catalog $languages,
		Rewrite_Manager $rewrites,
		Language_Path $paths,
		Canonical_Redirect_Policy $canonical,
		Browser_Language_Parser $browser,
		Preference_Cookie $cookie,
		Post_Translations $translations,
		Content_Mode_Registry $types,
		Scoped_Context $context,
		callable $exact_post_url,
		?Language_Availability $availability = null,
		?Post_Language_Reader $post_languages = null,
		?Cache_Versions $cache_versions = null,
		?Settings_Repository $settings = null
	): Request_Router {
		return new Request_Router(
			new Request_Context( $languages, $rewrites, $paths, $settings ),
			$languages,
			$context,
			$translations,
			$types,
			$canonical,
			$browser,
			$cookie,
			$exact_post_url,
			$availability,
			$post_languages,
			$cache_versions
		);
	}
}
