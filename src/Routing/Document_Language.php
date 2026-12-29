<?php
/**
 * Frontend document locale and direction.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Routing;

use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Languages\Language;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use WP_Locale_Switcher;

/** Exposes the current configured locale to WordPress and HTML. */
final class Document_Language implements Hookable {

	private static int $locale_transition_depth = 0;
	private ?string $owned_locale               = null;

	public function __construct( private Language_Catalog $languages, private Scoped_Context $context, private ?Request_Context $request = null ) {}

	public function register_hooks(): void {
		foreach ( array( array( 'language_attributes', 'attributes', 20, 1 ), array( 'locale', 'locale', 20, 1 ), array( 'init', 'on_init', 1, 0 ), array( 'parse_request', 'on_parse_request', 2, 0 ), array( 'shutdown', 'on_shutdown', PHP_INT_MAX, 0 ) ) as list( $hook, $method, $prio, $args ) ) {
			add_filter( $hook, array( $this, $method ), $prio, $args );
		}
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
		global $wp_locale_switcher;
		if ( ! is_string( $locale ) || 0 < self::$locale_transition_depth || ( $wp_locale_switcher instanceof WP_Locale_Switcher && $wp_locale_switcher->is_switched() ) ) {
			return $locale;
		}
		$language = $this->is_frontend() ? $this->current_language() : null;
		return null === $language ? $locale : $language->locale;
	}

	public function switch_frontend_locale(): bool {
		$language = $this->is_frontend() ? $this->current_language() : null;
		if ( null === $language || $this->owned_locale === $language->locale || ( null !== $this->owned_locale && ! $this->restore_frontend_locale() ) ) {
			return false;
		}
		$switched = $this->in_transition( static fn(): bool => switch_to_locale( $language->locale ) );
		if ( $switched ) {
			$this->owned_locale = $language->locale;
		}
		return $switched;
	}

	public function restore_frontend_locale(): bool {
		global $wp_locale_switcher;
		if ( null === $this->owned_locale || ! $wp_locale_switcher instanceof WP_Locale_Switcher || $this->owned_locale !== $wp_locale_switcher->get_switched_locale() || false === $this->in_transition( static fn(): string|false => restore_previous_locale() ) ) {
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
		$language = is_string( $attributes ) && $this->is_frontend() ? $this->current_language() : null;
		return null === $language ? $attributes : trim( sprintf( 'lang="%s" dir="%s" %s', esc_attr( str_replace( '_', '-', $language->locale ) ), esc_attr( $language->direction ), trim( (string) preg_replace( "/(?:^|\\s)(?:lang|dir)=([\"']).*?\\1/i", '', $attributes ) ) ) );
	}

	/**
	 * @template T
	 * @param callable(): T $callback Transition call.
	 * @return T
	 */
	private function in_transition( callable $callback ): mixed {
		++self::$locale_transition_depth;
		try {
			return $callback();
		} finally {
			--self::$locale_transition_depth;
		}
	}

	private function current_language(): ?Language {
		$current = $this->context->current();
		return ( $current->all_languages || null === $current->code ) ? null : $this->languages->get( $current->code );
	}

	private function is_frontend(): bool {
		return $this->request?->is_frontend_request() ?? Request_Context::is_current_frontend_request();
	}
}
