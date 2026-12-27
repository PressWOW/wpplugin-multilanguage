<?php
/**
 * Translation URL shortcode and token-buffer tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

// phpcs:disable Universal.Files.SeparateFunctionsFromOO.Mixed


if ( ! function_exists( 'add_shortcode' ) ) {
	function add_shortcode( string $tag, callable $callback ): void {
		$GLOBALS['pwmlang_translation_url_shortcodes'][ $tag ] = $callback;
	}
}


if ( ! function_exists( 'add_action' ) ) {
	function add_action( string $hook, callable $callback, int $priority = 10 ): void {
		$GLOBALS['pwmlang_translation_url_actions'][ $hook ][] = array( $callback, $priority );
	}
}


if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( string $value ): string {
		$value = strtolower( $value );

		return (string) preg_replace( '/[^a-z0-9_-]/', '', $value );
	}
}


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

		$GLOBALS['pwmlang_translation_url_actions']    = array();
		$GLOBALS['pwmlang_translation_url_shortcodes'] = array();
		$GLOBALS['pwmlang_translation_url_request']    = array();
	}

	public function test_shortcode_accepts_positional_and_named_attributes_with_named_precedence(): void {
		$shortcode = new Translation_URL_Shortcode();

		self::assertSame( '//translation-url-de', $shortcode->render( array( 0 => 'DE' ) ) );
		self::assertSame(
			'//translation-url-fr',
			$shortcode->render(
				array(
					0      => 'de',
					'lang' => 'fr',
				)
			)
		);
	}

	public function test_shortcode_returns_empty_string_for_empty_or_invalid_values(): void {
		$shortcode = new Translation_URL_Shortcode();

		self::assertSame( '', $shortcode->render( array( 0 => '###' ) ) );
		self::assertSame( '', $shortcode->render( '' ) );
	}

	public function test_shortcode_registers_the_translation_url_tag(): void {
		$shortcode = new Translation_URL_Shortcode();
		if ( isset( $GLOBALS['shortcode_tags'] ) && is_array( $GLOBALS['shortcode_tags'] ) ) {
			$had_previous = isset( $GLOBALS['shortcode_tags']['translation-url'] );
			$previous     = $GLOBALS['shortcode_tags']['translation-url'] ?? null;
			try {
				$shortcode->register_hooks();
				self::assertSame( array( $shortcode, 'render' ), $GLOBALS['shortcode_tags']['translation-url'] );
			} finally {
				if ( $had_previous && is_callable( $previous ) ) {
					add_shortcode( 'translation-url', $previous );
				} else {
					remove_shortcode( 'translation-url' );
				}
			}
			return;
		}

		$shortcode->register_hooks();
		self::assertArrayHasKey( 'translation-url', $GLOBALS['pwmlang_translation_url_shortcodes'] );
	}

	public function test_buffer_leaves_html_without_tokens_unchanged(): void {
		// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Resolver doubles retain the production callable signature.
		$buffer = new Translation_URL_Token_Buffer( static fn( string $unused_language, int $unused_post_id ): string => '' );

		self::assertSame( '<a href="/plain/">Plain</a>', $buffer->replace( '<a href="/plain/">Plain</a>' ) );
	}

	public function test_buffer_replaces_optional_scheme_tokens_for_the_main_queried_object(): void {
		$restore = $this->configure_request(
			array(
			'singular'          => true,
			'queried_object_id' => 42,
			)
		);
		$lookups                                    = array();
		$buffer                                     = new Translation_URL_Token_Buffer(
			static function ( string $language, int $post_id ) use ( &$lookups ): string {
				$lookups[] = array( $language, $post_id );

				return 'de' === $language && 42 === $post_id ? 'https://example.test/de/ziel/' : '';
			}
		);

		try {
			self::assertSame(
				'<a href="https://example.test/de/ziel/">DE</a>',
				$buffer->replace( '<a href="http://translation-url-de">DE</a>' )
			);
			self::assertSame( 'https://example.test/de/ziel/', $buffer->replace( 'https://translation-url-DE' ) );
			self::assertSame( 'https://example.test/de/ziel/', $buffer->replace( '//translation-url-de' ) );
			self::assertSame( array( array( 'de', 42 ), array( 'de', 42 ), array( 'de', 42 ) ), $lookups );
		} finally {
			$restore();
		}
	}

	public function test_buffer_leaves_unresolved_tokens_unchanged(): void {
		// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Resolver doubles retain the production callable signature.
		$buffer = new Translation_URL_Token_Buffer( static fn( string $unused_language, int $unused_post_id ): string => '' );

		self::assertSame( '//translation-url-xx', $buffer->replace( '//translation-url-xx' ) );
	}

	/** @dataProvider excluded_response_provider */
	public function test_buffer_does_not_start_for_excluded_responses( string $condition ): void {
		$restore = $this->configure_request( array( $condition => true ) );
		// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Resolver doubles retain the production callable signature.
		$buffer = new Translation_URL_Token_Buffer( static fn( string $unused_language, int $unused_post_id ): string => '' );
		$level  = ob_get_level();

		try {
			$buffer->start();
			$after = ob_get_level();
		} finally {
			while ( ob_get_level() > $level ) {
				ob_end_clean();
			}
			$restore();
		}

		self::assertSame( $level, $after );
	}

	/** @return array<string,array{string}> */
	public function excluded_response_provider(): array {
		return array(
			'feed'   => array( 'feed' ),
			'embed'  => array( 'embed' ),
			'robots' => array( 'robots' ),
			'json'   => array( 'json' ),
		);
	}

	public function test_buffer_registers_at_template_redirect_and_starts_for_an_html_response(): void {
		// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Resolver doubles retain the production callable signature.
		$buffer = new Translation_URL_Token_Buffer( static fn( string $unused_language, int $unused_post_id ): string => '' );
		$restore = $this->configure_request( array() );
		$level   = ob_get_level();
		try {
			$buffer->register_hooks();
			if ( function_exists( 'has_action' ) ) {
				self::assertSame( 10, has_action( 'template_redirect', array( $buffer, 'start' ) ) );
			} else {
				self::assertSame( array( array( array( $buffer, 'start' ), 10 ) ), $GLOBALS['pwmlang_translation_url_actions']['template_redirect'] );
			}

			$buffer->start();
			self::assertSame( $level + 1, ob_get_level() );
		} finally {
			while ( ob_get_level() > $level ) {
				ob_end_clean();
			}
			if ( function_exists( 'remove_action' ) ) {
				remove_action( 'template_redirect', array( $buffer, 'start' ), 10 );
			}
			$restore();
		}
	}

	/**
	 * Configure the request functions in both pure and WordPress-loaded test runs.
	 *
	 * @param array<string,bool|int> $request Request flags and queried object ID.
	 * @return Closure(): void
	 */
	private function configure_request( array $request ): Closure {
		$previous_request = $GLOBALS['pwmlang_translation_url_request'] ?? array();
		$GLOBALS['pwmlang_translation_url_request'] = $request;
		if ( ! class_exists( 'WP_Query' ) ) {
			return static function () use ( $previous_request ): void {
				$GLOBALS['pwmlang_translation_url_request'] = $previous_request;
			};
		}

		$had_query       = isset( $GLOBALS['wp_query'] );
		$previous_query  = $GLOBALS['wp_query'] ?? null;
		$had_accept      = isset( $_SERVER['HTTP_ACCEPT'] );
		$previous_accept = $_SERVER['HTTP_ACCEPT'] ?? null;
		$query           = new WP_Query();
		$query->is_page           = ! empty( $request['singular'] );
		$query->is_singular       = ! empty( $request['singular'] );
		$query->is_feed           = ! empty( $request['feed'] );
		$query->is_embed          = ! empty( $request['embed'] );
		$query->is_robots         = ! empty( $request['robots'] );
		$query->queried_object    = (object) array( 'ID' => (int) ( $request['queried_object_id'] ?? 0 ) );
		$query->queried_object_id = (int) ( $request['queried_object_id'] ?? 0 );
		$GLOBALS['wp_query']      = $query;
		if ( ! empty( $request['json'] ) ) {
			$_SERVER['HTTP_ACCEPT'] = 'application/json';
		} else {
			unset( $_SERVER['HTTP_ACCEPT'] );
		}

		return static function () use ( $had_query, $previous_query, $had_accept, $previous_accept, $previous_request ): void {
			$GLOBALS['pwmlang_translation_url_request'] = $previous_request;
			if ( $had_query ) {
				$GLOBALS['wp_query'] = $previous_query;
			} else {
				unset( $GLOBALS['wp_query'] );
			}
			if ( $had_accept && is_string( $previous_accept ) ) {
				$_SERVER['HTTP_ACCEPT'] = $previous_accept;
			} else {
				unset( $_SERVER['HTTP_ACCEPT'] );
			}
		};
	}
}
