<?php
/**
 * Canonical redirect policy tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use PressWOW\MultiLanguage\Routing\Canonical_Redirect_Policy;
use PressWOW\MultiLanguage\Routing\Language_Path;

require_once dirname( __DIR__, 3 ) . '/Support/wordpress-url-functions.php';

final class Canonical_Redirect_Policy_Test extends TestCase {
	public function test_repairs_only_same_public_origin_language_paths(): void {
		$policy = new Canonical_Redirect_Policy( new Language_Path( '/site' ) );
		foreach (
			array(
				array( 'https://public.example:443/en/article/?a=1#details', 'https://public.example:443/site/en/article/?a=1#details' ),
				array( 'https://external.example/en/article/', 'https://external.example/en/article/' ),
				array( 'https://public.example:8443/en/article/', 'https://public.example:8443/en/article/' ),
			) as $case
		) {
			self::assertSame( $case[1], $policy->repair_public_path( $case[0], 'https://public.example/site', array( 'de', 'en' ) ) );
		}
	}

	public function test_public_origin_requires_scheme_effective_port_host_and_no_userinfo(): void {
		$policy = new Canonical_Redirect_Policy( new Language_Path( '/site' ) );
		$home   = 'https://public.example/site';

		self::assertTrue( $policy->is_public_origin( 'https://public.example:443/article/', $home ) );
		foreach ( array( 'http://public.example/article/', 'https://public.example:8443/article/', 'https://editor@public.example/article/', 'https://editor:secret@public.example/article/' ) as $url ) {
			self::assertFalse( $policy->is_public_origin( $url, $home ), $url );
		}
	}

	/** @dataProvider self_redirect_cases */
	public function test_self_redirect_compares_canonical_nested_queries_and_preserves_list_order( string $target, string $request, bool $expected ): void {
		self::assertSame( $expected, ( new Canonical_Redirect_Policy( new Language_Path( '/site' ) ) )->is_self_redirect( $target, $request ) );
	}

	/** @return array<string, array{string, string, bool}> */
	public function self_redirect_cases(): array {
		return array(
			'reordered keys match'   => array( 'https://public.example/site/en/article?filter%5Bpage%5D=2&filter%5Btags%5D%5B0%5D=a&filter%5Btags%5D%5B1%5D=b', '/en/article/?filter%5Btags%5D%5B0%5D=a&filter%5Btags%5D%5B1%5D=b&filter%5Bpage%5D=2', true ),
			'list order differs'     => array( 'https://public.example/site/en/article?filter%5Btags%5D%5B0%5D=b&filter%5Btags%5D%5B1%5D=a', '/en/article/?filter%5Btags%5D%5B0%5D=a&filter%5Btags%5D%5B1%5D=b', false ),
			'xml sitemap matches'    => array( 'https://public.example/site/wp-sitemap-posts-post-1.xml', '/wp-sitemap-posts-post-1.xml', true ),
			'trailing slash differs' => array( 'https://public.example/site/en/article/', '/en/article', false ),
		);
	}
}
