<?php
/**
 * Minimal guarded WordPress stubs for pure PHP unit tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

// phpcs:disable Universal.Files.SeparateFunctionsFromOO.Mixed, Generic.Files.OneObjectStructurePerFile.MultipleFound, PEAR.NamingConventions.ValidClassName.StartWithCapital, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound, WordPress.WP.GlobalVariablesOverride.Prohibited -- Minimal global WordPress test doubles.

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', '/wordpress/' );
}
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

if ( ! class_exists( 'wpdb' ) ) {
	class wpdb {
		public $prefix             = 'wp_';
		public $posts              = 'wp_posts';
		public $postmeta           = 'wp_postmeta';
		public $terms              = 'wp_terms';
		public $term_taxonomy      = 'wp_term_taxonomy';
		public $term_relationships = 'wp_term_relationships';
		public $termmeta           = 'wp_termmeta';
		public $options            = 'wp_options';
		public $comments           = 'wp_comments';
		public $commentmeta        = 'wp_commentmeta';
		public $last_error         = '';
		private bool $suppressed   = false;

		public function suppress_errors( $suppress = true ) {
			$previous         = $this->suppressed;
			$this->suppressed = (bool) $suppress;
			return $previous;
		}
	}
}

if ( ! isset( $GLOBALS['wpdb'] ) || ! $GLOBALS['wpdb'] instanceof wpdb ) {
	$GLOBALS['wpdb'] = new wpdb();
}

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public function __construct(
			private string|int $code = '',
			private string $message = '',
			private mixed $data = ''
		) {}

		public function get_error_code(): string|int {
			return $this->code;
		}

		public function get_error_message( string|int $code = '' ): string {
			unset( $code );
			return $this->message;
		}

		public function get_error_data( string|int $code = '' ): mixed {
			unset( $code );
			return $this->data;
		}
	}
}

if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( string $key ): string {
		return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) );
	}
}
if ( ! function_exists( 'wp_unslash' ) ) {
	function wp_unslash( mixed $value ): mixed {
		return $value;
	}
}
if ( ! function_exists( 'is_ssl' ) ) {
	function is_ssl(): bool {
		return false;
	}
}
if ( ! function_exists( 'is_admin' ) ) {
	function is_admin(): bool {
		return (bool) ( $GLOBALS['pwmlang_unit_is_admin'] ?? false );
	}
}
if ( ! function_exists( 'is_user_logged_in' ) ) {
	function is_user_logged_in(): bool {
		return (bool) ( $GLOBALS['pwmlang_unit_is_logged_in'] ?? false );
	}
}
if ( ! function_exists( '__' ) ) {
	function __( string $text, string $domain = 'default' ): string {
		unset( $domain );
		return $text;
	}
}
if ( ! function_exists( 'esc_html__' ) ) {
	function esc_html__( string $text, string $domain = 'default' ): string {
		unset( $domain );
		return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
	}
}
if ( ! function_exists( 'wp_parse_args' ) ) {
	function wp_parse_args( string|array|object $args, array $defaults = array() ): array {
		if ( is_object( $args ) ) {
			$parsed = get_object_vars( $args );
		} elseif ( is_array( $args ) ) {
			$parsed = $args;
		} else {
			$parsed = array();
			parse_str( $args, $parsed );
		}
		return array_merge( $defaults, $parsed );
	}
}
if ( ! function_exists( 'wp_normalize_path' ) ) {
	function wp_normalize_path( string $path ): string {
		return (string) preg_replace( '|(?<=.)/+|', '/', str_replace( '\\', '/', $path ) );
	}
}
if ( ! function_exists( 'maybe_serialize' ) ) {
	function maybe_serialize( mixed $data ): mixed {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Mirrors WordPress option serialization in pure unit tests.
		return ( is_array( $data ) || is_object( $data ) ) ? serialize( $data ) : $data;
	}
}
if ( ! function_exists( 'maybe_unserialize' ) ) {
	function maybe_unserialize( mixed $data ): mixed {
		if ( ! is_string( $data ) ) {
			return $data;
		}
		$trimmed = trim( $data );
		if ( '' === $trimmed ) {
			return $data;
		}
		if ( 'N;' === $trimmed ) {
			return null;
		}
		if ( 1 === preg_match( '/^[aObis]:/', $trimmed ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Suppresses unserialize notices in pure PHP unit stub.
			set_error_handler( static fn(): bool => true );
			try {
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Mirrors WordPress option deserialization in pure unit tests.
				$unserialized = unserialize( $trimmed );
			} finally {
				restore_error_handler();
			}
			if ( false !== $unserialized || 'b:0;' === $trimmed ) {
				return $unserialized;
			}
		}
		return $data;
	}
}
if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( string $hook_name, mixed $value, mixed ...$args ): mixed {
		$callback = $GLOBALS['pwmlang_unit_filters'][ $hook_name ] ?? null;
		return is_callable( $callback ) ? $callback( $value, ...$args ) : $value;
	}
}
if ( ! function_exists( 'do_action' ) ) {
	function do_action( string $hook_name, mixed ...$args ): void {
		unset( $hook_name, $args );
	}
}
if ( ! function_exists( 'wp_cache_get' ) ) {
	function wp_cache_get( int|string $key, string $group = '', bool $force = false, ?bool &$found = null ): mixed {
		unset( $key, $group, $force );
		$found = false;
		return false;
	}
}
if ( ! function_exists( 'wp_cache_delete' ) ) {
	function wp_cache_delete( int|string $key, string $group = '' ): bool {
		unset( $key, $group );
		return true;
	}
}
// phpcs:enable
