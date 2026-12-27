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
		$codes  = array( 'de', 'en' );

		self::assertSame(
			'https://public.example:443/site/en/article/?a=1#details',
			$policy->repair_public_path(
				'https://public.example:443/en/article/?a=1#details',
				'https://public.example/site',
				$codes
			)
		);
		self::assertSame(
			'https://external.example/en/article/',
			$policy->repair_public_path(
				'https://external.example/en/article/',
				'https://public.example/site',
				$codes
			)
		);
		self::assertSame(
			'https://public.example:8443/en/article/',
			$policy->repair_public_path(
				'https://public.example:8443/en/article/',
				'https://public.example/site',
				$codes
			)
		);
	}

	public function test_public_origin_requires_scheme_effective_port_host_and_no_userinfo(): void {
		$policy = new Canonical_Redirect_Policy( new Language_Path( '/site' ) );
		$home   = 'https://public.example/site';

		self::assertTrue( $policy->is_public_origin( 'https://public.example:443/article/', $home ) );
		self::assertFalse( $policy->is_public_origin( 'http://public.example/article/', $home ) );
		self::assertFalse( $policy->is_public_origin( 'https://public.example:8443/article/', $home ) );
		self::assertFalse( $policy->is_public_origin( 'https://editor@public.example/article/', $home ) );
		self::assertFalse( $policy->is_public_origin( 'https://editor:secret@public.example/article/', $home ) );
	}

	public function test_self_redirect_compares_canonical_nested_queries_and_preserves_list_order(): void {
		$policy = new Canonical_Redirect_Policy( new Language_Path( '/site' ) );

		self::assertTrue(
			$policy->is_self_redirect(
				'https://public.example/site/en/article?filter%5Bpage%5D=2&filter%5Btags%5D%5B0%5D=a&filter%5Btags%5D%5B1%5D=b',
				'/en/article/?filter%5Btags%5D%5B0%5D=a&filter%5Btags%5D%5B1%5D=b&filter%5Bpage%5D=2'
			)
		);
		self::assertFalse(
			$policy->is_self_redirect(
				'https://public.example/site/en/article?filter%5Btags%5D%5B0%5D=b&filter%5Btags%5D%5B1%5D=a',
				'/en/article/?filter%5Btags%5D%5B0%5D=a&filter%5Btags%5D%5B1%5D=b'
			)
		);
	}
}
