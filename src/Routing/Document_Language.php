<?php
/**
 * Frontend document locale and direction.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Routing;

use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Languages\Language;
use PressWOW\MultiLanguage\Languages\Language_Catalog;

/**
 * Exposes the current configured locale to WordPress and HTML.
 */
final class Document_Language implements Hookable {

	private static int $locale_transition_depth = 0;

	private ?string $owned_locale = null;

	public function __construct(
		private Language_Catalog $languages,
		private Scoped_Context $context
	) {}

	public function register_hooks(): void {
		add_filter( 'language_attributes', array( $this, 'attributes' ), 20 );
		add_filter( 'locale', array( $this, 'locale' ), 20 );
		add_action( 'init', array( $this, 'on_init' ), 1, 0 );
		add_action( 'parse_request', array( $this, 'on_parse_request' ), 2, 0 );
		add_action( 'shutdown', array( $this, 'on_shutdown' ), PHP_INT_MAX, 0 );
	}

	public function on_init(): void {
		if ( 'folder' === $this->context->current()->source ) {
			$this->switch_frontend_locale();
			return;
		}
		$this->restore_frontend_locale();
	}

	public function on_parse_request(): void {
		$this->switch_frontend_locale();
	}

	public function on_shutdown(): void {
		$this->restore_frontend_locale();
	}

	public function locale( mixed $locale ): mixed {
		if ( ! is_string( $locale ) || 0 < self::$locale_transition_depth || $this->locale_is_switched() ) {
			return $locale;
		}
		$language = $this->current_language();

		return null === $language || ! $this->is_frontend() ? $locale : $language->locale;
	}

	/**
	 * Load the folder language's translations and WP_Locale after routing.
	 */
	public function switch_frontend_locale(): bool {
		if ( ! $this->is_frontend() ) {
			return false;
		}
		$language = $this->current_language();
		if ( null === $language ) {
			return false;
		}
		if ( $this->owned_locale === $language->locale ) {
			return false;
		}
		if ( null !== $this->owned_locale && ! $this->restore_frontend_locale() ) {
			return false;
		}

		++self::$locale_transition_depth;
		try {
			$switched = switch_to_locale( $language->locale );
		} finally {
			--self::$locale_transition_depth;
		}
		if ( $switched ) {
			$this->owned_locale = $language->locale;
		}

		return $switched;
	}

	/**
	 * Restore only this service's stack entry without consuming nested switches.
	 */
	public function restore_frontend_locale(): bool {
		if ( null === $this->owned_locale ) {
			return false;
		}
		global $wp_locale_switcher;
		if (
			! $wp_locale_switcher instanceof \WP_Locale_Switcher
			|| $this->owned_locale !== $wp_locale_switcher->get_switched_locale()
		) {
			return false;
		}

		++self::$locale_transition_depth;
		try {
			$restored = restore_previous_locale();
		} finally {
			--self::$locale_transition_depth;
		}
		if ( false === $restored ) {
			return false;
		}
		$this->owned_locale = null;

		return true;
	}

	public function bcp47(): string {
		$language = $this->current_language();

		return null === $language ? '' : str_replace( '_', '-', $language->locale );
	}

	public function attributes( mixed $attributes ): mixed {
		if ( ! is_string( $attributes ) ) {
			return $attributes;
		}
		$language = $this->current_language();
		if ( null === $language || ! $this->is_frontend() ) {
			return $attributes;
		}
		$attributes = (string) preg_replace( "/(?:^|\\s)lang=([\"']).*?\\1/i", '', $attributes );
		$attributes = (string) preg_replace( "/(?:^|\\s)dir=([\"']).*?\\1/i", '', $attributes );

		return trim(
			sprintf(
				'lang="%s" dir="%s" %s',
				esc_attr( str_replace( '_', '-', $language->locale ) ),
				esc_attr( $language->direction ),
				trim( $attributes )
			)
		);
	}

	private function current_language(): ?Language {
		$current = $this->context->current();
		if ( $current->all_languages || null === $current->code ) {
			return null;
		}

		return $this->languages->get( $current->code );
	}

	private function is_frontend(): bool {
		return ! is_admin()
		&& ! wp_doing_ajax()
		&& ! wp_doing_cron()
		&& ! $this->is_rest_request()
		&& ! ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST );
	}

	/**
	 * Detect REST requests before core defines REST_REQUEST during parse_request.
	 */
	private function is_rest_request(): bool {
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return true;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only request classification before core defines REST_REQUEST.
		$raw_rest_route = $_GET['rest_route'] ?? '';
		$rest_route     = is_string( $raw_rest_route ) ? sanitize_text_field( wp_unslash( $raw_rest_route ) ) : '';
		if ( '' !== trim( $rest_route ) ) {
			return true;
		}
		$request_uri = $_SERVER['REQUEST_URI'] ?? '';
		if ( ! is_string( $request_uri ) || '' === $request_uri ) {
			return false;
		}
		$request_path = (string) wp_parse_url( $request_uri, PHP_URL_PATH );
		$home_path    = (string) wp_parse_url( (string) get_option( 'home' ), PHP_URL_PATH );
		$rest_prefix  = function_exists( 'rest_get_url_prefix' ) ? rest_get_url_prefix() : 'wp-json';
		$rest_path    = '/' . trim( $home_path . '/' . $rest_prefix, '/' );

		return $request_path === $rest_path || str_starts_with( $request_path, $rest_path . '/' );
	}

	private function locale_is_switched(): bool {
		global $wp_locale_switcher;

		return $wp_locale_switcher instanceof \WP_Locale_Switcher
		&& $wp_locale_switcher->is_switched();
	}
}
