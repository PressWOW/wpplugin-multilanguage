<?php
/**
 * Explicit link-resolver test composition.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Database\Cache_Versions;
use PressWOW\MultiLanguage\Database\Term_Identity_Reader;
use PressWOW\MultiLanguage\Database\Term_Language_Reader;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Routing\Canonical_Redirect_Policy;
use PressWOW\MultiLanguage\Routing\Language_Path;
use PressWOW\MultiLanguage\Routing\Link_Resolver;
use PressWOW\MultiLanguage\Translations\Post_Translations;
use PressWOW\MultiLanguage\Translations\Term_Translations;

/** Builds the production routing graph with test-selected dependencies. */
final class Link_Resolver_Test_Factory {

	public static function create(
		Language_Catalog $languages,
		Language_Availability $availability,
		Content_Mode_Registry $types,
		Post_Translations $post_translations,
		Term_Translations $term_translations,
		Scoped_Context $context,
		Language_Path $paths,
		Canonical_Redirect_Policy $public_origin,
		?wpdb $wpdb = null,
		?Cache_Versions $cache_versions = null
	): Link_Resolver {
		$wpdb ??= Test_Service_Factory::database();

		return new Link_Resolver(
			$languages,
			$availability,
			$types,
			$post_translations,
			$term_translations,
			$context,
			$paths,
			$public_origin,
			new Term_Language_Reader( $wpdb ),
			new Term_Identity_Reader( $wpdb ),
			$cache_versions
		);
	}
}
