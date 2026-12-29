<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Options;

use InvalidArgumentException;
use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use RuntimeException;
use Throwable;

final class Option_Interceptor implements Hookable {

	/** @var array<string, array<int, Option_Definition>> */
	private array $registered = array();
	/** @var array<string, int> */
	private array $depth = array();
	/** @var array<string, true> */
	private array $emitted_errors = array();

	public function __construct( private Option_Registry $registry, private Option_Value_Repository $values, private Language_Catalog $languages, private Scoped_Context $context ) {}

	public function register_hooks(): void {
		$this->bind_registrations();
		$this->toggle_lifecycle_hooks( true );
	}

	public function refresh_registrations(): void {
		$this->registry->refresh();
		$this->bind_registrations();
	}

	public function unregister_hooks(): void {
		foreach ( array_keys( $this->registered ) as $option ) {
			$this->toggle_option_hooks( $option, false );
		}
		$this->toggle_lifecycle_hooks( false );
		$this->registered     = array();
		$this->depth          = array();
		$this->emitted_errors = array();
	}

	public function read_option( mixed $raw, mixed $option = '' ): mixed {
		$target = $this->resolve_target( $option );
		if ( null === $target || $this->values->is_empty() ) {
			return $raw;
		}
		list( $language, $default_code, $name ) = $target;
		$this->depth[ $name ]                   = ( $this->depth[ $name ] ?? 0 ) + 1;
		try {
			$fallbacks = '' !== $default_code ? array( $language, $default_code ) : array( $language );
			$value     = $raw;
			foreach ( $this->registered[ $name ] as $definition ) {
				foreach ( $fallbacks as $code ) {
					list( $found, $translated ) = $this->values->read( $code, $name, $definition->path() );
					if ( $found && $definition->accepts( $translated ) ) {
						$value = $definition->inject( $value, $translated );
						break;
					}
				}
			}
			return $value;
		} finally {
			--$this->depth[ $name ];
		}
	}

	public function read_missing_option( mixed $default_value, mixed $option = '', mixed $passed_default = false ): mixed {
		return $this->read_option( $default_value, $option );
	}

	public function reject_core_add( mixed $option, mixed $value = null ): void {
		if ( null !== $this->resolve_target( $option ) ) {
			throw new RuntimeException( 'Core add_option() cannot add a registered option in a non-default language. Use Option_Interceptor::add().' );
		}
	}

	public function write_option( mixed $value, mixed $old_value, mixed $option = '' ): mixed {
		$target = $this->resolve_target( $option );
		if ( null === $target ) {
			return $value;
		}
		list( $language, , $name ) = $target;
		$this->depth[ $name ]      = ( $this->depth[ $name ] ?? 0 ) + 1;
		try {
			$this->persist_translated( $name, $language, $value, $old_value, false );
			return $old_value;
		} finally {
			--$this->depth[ $name ];
		}
	}

	public function update( string $option, mixed $value ): bool {
		return $this->mutate_option( $option, $value, false );
	}

	public function add( string $option, mixed $value ): bool {
		return $this->mutate_option( $option, $value, true );
	}

	private function mutate_option( string $option, mixed $value, bool $add_only ): bool {
		if ( ! isset( $this->registered[ $option ] ) ) {
			throw new InvalidArgumentException( 'The option is not registered for language-aware storage.' );
		}
		$target = $this->resolve_target();
		if ( null === $target ) {
			return $add_only ? add_option( $option, $value, '', false ) : update_option( $option, $value );
		}
		return $this->persist_translated( $option, $target[0], sanitize_option( $option, $value ), get_option( $option ), $add_only );
	}

	private function persist_translated( string $option, string $language, mixed $value, mixed $old_value, bool $add_only ): bool {
		$updates   = array();
		$effective = $old_value;
		foreach ( $this->registered[ $option ] as $definition ) {
			list( $found, $candidate ) = $definition->extract( $value );
			if ( $found && $definition->accepts( $candidate ) ) {
				$updates[ $definition->path() ] = $candidate;
				$effective                      = $definition->inject( $effective, $candidate );
			}
		}
		$changed = $add_only ? $this->values->add_many( $language, $option, $updates ) : $this->values->write_many( $language, $option, $updates );
		if ( $changed ) {
			$this->safe_action( $add_only ? 'pwmlang_option_added' : 'pwmlang_option_updated', $option, $language, $old_value, $effective );
		}
		return $changed;
	}

	private function bind_registrations(): void {
		$by_option = array();
		foreach ( $this->registry->all() as $definition ) {
			$by_option[ $definition->option() ][] = $definition;
		}
		foreach ( array_keys( array_diff_key( $this->registered, $by_option ) ) as $option ) {
			$this->toggle_option_hooks( $option, false );
		}
		foreach ( array_keys( array_diff_key( $by_option, $this->registered ) ) as $option ) {
			$this->toggle_option_hooks( $option, true );
		}
		$this->registered = $by_option;
		foreach ( $this->registry->errors() as $error ) {
			$signature = $error['code'] . "\0" . $error['message'];
			if ( ! isset( $this->emitted_errors[ $signature ] ) ) {
				$this->emitted_errors[ $signature ] = true;
				$this->safe_action( 'pwmlang_option_registration_error', $error['code'], $error['message'] );
			}
		}
	}

	private function toggle_lifecycle_hooks( bool $add ): void {
		foreach ( array( array( 'add_option', 'reject_core_add', PHP_INT_MAX, 2 ), array( 'after_setup_theme', 'refresh_registrations', PHP_INT_MAX, 1 ), array( 'init', 'refresh_registrations', 0, 1 ), array( 'init', 'refresh_registrations', PHP_INT_MAX, 1 ) ) as list( $hook, $method, $priority, $args ) ) {
			$add ? add_action( $hook, array( $this, $method ), $priority, $args ) : remove_action( $hook, array( $this, $method ), $priority );
		}
	}

	private function toggle_option_hooks( string $option, bool $add ): void {
		foreach ( array( array( 'option_', 'read_option', 2 ), array( 'default_option_', 'read_missing_option', 3 ), array( 'pre_update_option_', 'write_option', 3 ) ) as list( $prefix, $method, $args ) ) {
			$add ? add_filter( $prefix . $option, array( $this, $method ), 10, $args ) : remove_filter( $prefix . $option, array( $this, $method ), 10 );
		}
	}

	/** @return array{0: string, 1: string, 2: string}|null */
	private function resolve_target( mixed $option = null ): ?array {
		if ( null !== $option && ( ! is_string( $option ) || ! isset( $this->registered[ $option ] ) || 0 < ( $this->depth[ $option ] ?? 0 ) ) ) {
			return null;
		}
		$context      = $this->context->current();
		$default_code = $this->languages->default()->code ?? '';
		$language     = $context->all_languages ? $default_code : ( $context->code ?? '' );
		return ( '' === $language || $language === $default_code ) ? null : array( $language, $default_code, is_string( $option ) ? $option : '' );
	}

	private function safe_action( string $hook, mixed ...$args ): void {
		try {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Callers pass fixed pwmlang_* option hook names.
			do_action( $hook, ...array_values( $args ) );
		} catch ( Throwable ) {
			return;
		}
	}
}
