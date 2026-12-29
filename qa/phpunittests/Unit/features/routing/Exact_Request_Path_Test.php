<?php
/**
 * Exact request path tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Tests\Unit\Routing;

use PHPUnit\Framework\TestCase;
use PressWOW\MultiLanguage\Routing\Request_Context;

final class Exact_Request_Path_Test extends TestCase {
	/** @dataProvider exact_path_provider */
	public function test_it_recognizes_language_root_id_request_paths( string $request_uri, string $home_url, bool $expected ): void {
		self::assertSame( $expected, Request_Context::is_exact_id_path( $request_uri, $home_url ) );
	}

	/** @return array<string,array{string,string,bool}> */
	public function exact_path_provider(): array {
		return array(
			'root'                => array( '/en/?p=42', 'https://example.test/', true ),
			'index'               => array( '/de/index.php?p=42', 'https://example.test/', true ),
			'subdirectory root'   => array( '/site/en/?p=42', 'https://example.test/site/', true ),
			'subdirectory index'  => array( '/site/de/index.php?p=42', 'https://example.test/site/', true ),
			'core language root'  => array( '/en/?p=42', 'https://example.test/site/', true ),
			'ordinary slug'       => array( '/en/article/', 'https://example.test/', false ),
			'outside home path'   => array( '/other/en/?p=42', 'https://example.test/site/', false ),
			'language-like extra' => array( '/en/index.php/extra?p=42', 'https://example.test/', false ),
		);
	}
}
