<?php
/**
 * Language path tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\MultiLanguage\Routing\Language_Path;

final class Language_Path_Test extends TestCase {

	public function test_subdirectory_paths_are_parsed_and_prefixed_without_losing_slashes(): void {
		$path = new Language_Path( '/site' );

		self::assertSame( 'de', $path->language( '/site/de/services/?a=1', array( 'de', 'en' ) ) );
		self::assertSame( '/services/', $path->unprefixed( '/site/de/services/', array( 'de', 'en' ) ) );
		self::assertSame( '/site/en/services/', $path->prefix( '/site/services/', 'en', array( 'de', 'en' ) ) );
		self::assertSame( '/site/en/', $path->prefix( '/site/', 'en', array( 'de', 'en' ) ) );
	}

	public function test_existing_language_prefix_is_replaced(): void {
		$path = new Language_Path();

		self::assertSame( '/de/services', $path->prefix( '/en/services', 'de', array( 'de', 'en' ) ) );
		self::assertNull( $path->language( '/english/services', array( 'de', 'en' ) ) );
	}

	/**
	 * @dataProvider excluded_paths
	 */
	public function test_non_frontend_paths_are_excluded( string $request_path ): void {
		$path = new Language_Path( '/site', '/site/wp-content/uploads' );

		self::assertTrue( $path->is_excluded( $request_path ) );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public function excluded_paths(): array {
		return array(
			'admin'   => array( '/site/wp-admin/edit.php' ),
			'login'   => array( '/site/wp-login.php' ),
			'rest'    => array( '/site/wp-json/wp/v2/posts' ),
			'cron'    => array( '/site/wp-cron.php' ),
			'xmlrpc'  => array( '/site/xmlrpc.php' ),
			'robots'  => array( '/site/robots.txt' ),
			'sitemap'     => array( '/site/wp-sitemap-posts-post-1.xml' ),
			'news'        => array( '/site/news-sitemap.xml' ),
			'video'       => array( '/site/de/video-sitemap.xml' ),
			'xsl'         => array( '/site/pwseo-sitemap-news.xsl' ),
			'well-known'  => array( '/.well-known/change-password' ),
			'well-acme'   => array( '/site/.well-known/acme-challenge/token123' ),
			'llms-txt'    => array( '/llms.txt' ),
			'llms-subdir' => array( '/site/de/llms.txt' ),
			'static'      => array( '/site/wp-content/themes/theme/app.css' ),
			'uploads'     => array( '/site/wp-content/uploads/photo' ),
		);
	}

	public function test_html_permalink_is_frontend_content_not_a_static_asset(): void {
		$path = new Language_Path( '/site', '/site/wp-content/uploads' );

		self::assertFalse( $path->is_excluded( '/site/services.html' ) );
		self::assertFalse( $path->is_excluded( '/site/sitemap-news/article/' ) );
		self::assertFalse( $path->is_excluded( '/site/robots-guide/article/' ) );
		self::assertSame( '/site/de/services.html', $path->prefix( '/site/services.html', 'de', array( 'de' ) ) );
	}
}
