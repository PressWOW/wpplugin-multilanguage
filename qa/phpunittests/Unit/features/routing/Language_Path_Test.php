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
	public function test_subdirectory_and_root_paths_are_parsed_and_prefixed(): void {
		$subdir = new Language_Path( '/site' );
		$root   = new Language_Path();
		$codes  = array( 'de', 'en' );

		self::assertSame( 'de', $subdir->language( '/site/de/services/?a=1', $codes ) );
		self::assertSame( '/services/', $subdir->unprefixed( '/site/de/services/', $codes ) );
		self::assertSame( '/site/en/services/', $subdir->prefix( '/site/services/', 'en', $codes ) );
		self::assertSame( '/site/en/', $subdir->prefix( '/site/', 'en', $codes ) );
		self::assertSame( '/de/services', $root->prefix( '/en/services', 'de', $codes ) );
		self::assertNull( $root->language( '/english/services', $codes ) );
	}

	/** @dataProvider excluded_paths */
	public function test_non_frontend_paths_are_excluded( string $request_path ): void {
		self::assertTrue( ( new Language_Path( '/site', '/site/wp-content/uploads' ) )->is_excluded( $request_path ) );
	}

	/** @return array<string, array{string}> */
	public function excluded_paths(): array {
		return array(
			'admin'       => array( '/site/wp-admin/edit.php' ),
			'login'       => array( '/site/wp-login.php' ),
			'rest'        => array( '/site/wp-json/wp/v2/posts' ),
			'cron'        => array( '/site/wp-cron.php' ),
			'xmlrpc'      => array( '/site/xmlrpc.php' ),
			'robots'      => array( '/site/robots.txt' ),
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

		foreach ( array( '/site/services.html', '/site/sitemap-news/article/', '/site/robots-guide/article/' ) as $url ) {
			self::assertFalse( $path->is_excluded( $url ), $url );
		}
		self::assertSame( '/site/de/services.html', $path->prefix( '/site/services.html', 'de', array( 'de' ) ) );
	}
}
