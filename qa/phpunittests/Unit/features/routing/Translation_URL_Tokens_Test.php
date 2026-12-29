<?php
/**
 * Translation URL shortcode and token-buffer tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

// phpcs:disable Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Guarded WordPress request doubles.

require_once dirname( __DIR__, 3 ) . '/Support/wordpress-stubs.php';

if ( ! function_exists( 'esc_url' ) ) {
	function esc_url( string $url ): string {
		return $url;
	}
}
if ( ! function_exists( 'is_feed' ) ) {
	function is_feed(): bool {
		return (bool) ( $GLOBALS['pwmlang_translation_url_request']['feed'] ?? false );
	}
}
if ( ! function_exists( 'is_embed' ) ) {
	function is_embed(): bool {
		return (bool) ( $GLOBALS['pwmlang_translation_url_request']['embed'] ?? false );
	}
}
if ( ! function_exists( 'is_robots' ) ) {
	function is_robots(): bool {
		return (bool) ( $GLOBALS['pwmlang_translation_url_request']['robots'] ?? false );
	}
}
if ( ! function_exists( 'wp_is_json_request' ) ) {
	function wp_is_json_request(): bool {
		return (bool) ( $GLOBALS['pwmlang_translation_url_request']['json'] ?? false );
	}
}
if ( ! function_exists( 'is_singular' ) ) {
	function is_singular(): bool {
		return (bool) ( $GLOBALS['pwmlang_translation_url_request']['singular'] ?? false );
	}
}
if ( ! function_exists( 'get_queried_object_id' ) ) {
	function get_queried_object_id(): int {
		return (int) ( $GLOBALS['pwmlang_translation_url_request']['queried_object_id'] ?? 0 );
	}
}

use PHPUnit\Framework\TestCase;
use PressWOW\MultiLanguage\Integration\Translation_URL_Shortcode;
use PressWOW\MultiLanguage\Routing\Translation_URL_Token_Buffer;

final class Translation_URL_Tokens_Test extends TestCase {
	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['pwmlang_translation_url_request'] = array();
	}

	public function test_shortcode_renders_valid_attributes_and_ignores_invalid(): void {
		$shortcode = new Translation_URL_Shortcode();

		self::assertSame( '//translation-url-de', $shortcode->render( array( 'DE' ) ) );
		self::assertSame( '//translation-url-fr', $shortcode->render( array_merge( array( 'de' ), array( 'lang' => 'fr' ) ) ) );
		self::assertSame( '', $shortcode->render( array( '###' ) ) );
		self::assertSame( '', $shortcode->render( '' ) );
	}

	public function test_buffer_leaves_plain_html_and_unresolved_tokens_unchanged(): void {
		$buffer = $this->empty_buffer();

		self::assertSame( '<a href="/plain/">Plain</a>', $buffer->replace( '<a href="/plain/">Plain</a>' ) );
		self::assertSame( '//translation-url-xx', $buffer->replace( '//translation-url-xx' ) );
	}

	public function test_buffer_replaces_optional_scheme_tokens_for_the_main_queried_object(): void {
		$restore = $this->configure_request( 'singular', 42 );
		$lookups = array();
		$buffer  = new Translation_URL_Token_Buffer(
			static function ( string $language, int $post_id ) use ( &$lookups ): string {
				$lookups[] = array( $language, $post_id );
				return 'de' === $language && 42 === $post_id ? 'https://example.test/de/ziel/' : '';
			}
		);
		try {
			self::assertSame( '<a href="https://example.test/de/ziel/">DE</a>', $buffer->replace( '<a href="http://translation-url-de">DE</a>' ) );
			self::assertSame( 'https://example.test/de/ziel/', $buffer->replace( 'https://translation-url-DE' ) );
			self::assertSame( 'https://example.test/de/ziel/', $buffer->replace( '//translation-url-de' ) );
			self::assertSame( array( array( 'de', 42 ), array( 'de', 42 ), array( 'de', 42 ) ), $lookups );
		} finally {
			$restore();
		}
	}

	public function test_buffer_starts_only_for_html_responses(): void {
		foreach ( array( array( 'feed', 0 ), array( 'embed', 0 ), array( 'robots', 0 ), array( 'json', 0 ), array( '', 1 ) ) as $case ) {
			$restore = $this->configure_request( $case[0] );
			$level   = ob_get_level();
			try {
				$this->empty_buffer()->start();
				$after = ob_get_level();
			} finally {
				while ( ob_get_level() > $level ) {
					ob_end_clean();
				}
				$restore();
			}
			self::assertSame( $level + $case[1], $after, '' === $case[0] ? 'html' : $case[0] );
		}
	}

	private function empty_buffer(): Translation_URL_Token_Buffer {
		// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Resolver doubles retain the production callable signature.
		return new Translation_URL_Token_Buffer( static fn( string $unused_language, int $unused_post_id ): string => '' );
	}

	/** @return Closure(): void */
	private function configure_request( string $flag = '', int $queried_id = 0 ): Closure {
		$request                                    = '' === $flag ? array() : array( $flag => true );
		$request['queried_object_id']               = $queried_id;
		$prev_req                                   = $GLOBALS['pwmlang_translation_url_request'] ?? array();
		$GLOBALS['pwmlang_translation_url_request'] = $request;
		if ( ! class_exists( 'WP_Query' ) ) {
			return static function () use ( $prev_req ): void {
				$GLOBALS['pwmlang_translation_url_request'] = $prev_req;
			};
		}

		$had_query                = array_key_exists( 'wp_query', $GLOBALS );
		$prev_query               = $GLOBALS['wp_query'] ?? null;
		$prev_accept              = $_SERVER['HTTP_ACCEPT'] ?? null;
		$query                    = new WP_Query();
		$query->is_page           = 'singular' === $flag;
		$query->is_singular       = 'singular' === $flag;
		$query->is_feed           = 'feed' === $flag;
		$query->is_embed          = 'embed' === $flag;
		$query->is_robots         = 'robots' === $flag;
		$query->queried_object    = (object) array( 'ID' => $queried_id );
		$query->queried_object_id = $queried_id;
		$GLOBALS['wp_query']      = $query;
		if ( 'json' === $flag ) {
			$_SERVER['HTTP_ACCEPT'] = 'application/json';
		} else {
			unset( $_SERVER['HTTP_ACCEPT'] );
		}

		return static function () use ( $had_query, $prev_query, $prev_accept, $prev_req ): void {
			$GLOBALS['pwmlang_translation_url_request'] = $prev_req;
			if ( $had_query ) {
				$GLOBALS['wp_query'] = $prev_query;
			} else {
				unset( $GLOBALS['wp_query'] );
			}
			if ( is_string( $prev_accept ) ) {
				$_SERVER['HTTP_ACCEPT'] = $prev_accept;
			} else {
				unset( $_SERVER['HTTP_ACCEPT'] );
			}
		};
	}
}
