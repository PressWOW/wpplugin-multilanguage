<?php
/**
 * WordPress option read/write interception.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Options;

use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use RuntimeException;
use Throwable;

/**
 * Translates only registered options in the current language context.
 */
final class Option_Interceptor implements Hookable {

	/** @var array<string, array<int, Option_Definition>> */
	private array $registered = array();

	/** @var array<string, int> */
	private array $depth = array();

	/** @var array<string, true> */
	private array $emitted_errors = array();

	public function __construct(
		private Option_Registry $registry,
		private Option_Value_Repository $values,
		private Language_Catalog $languages,
		private Scoped_Context $context
	) {}

	public function register_hooks(): void {
		$this->bind_registrations();
		add_action( 'add_option', array( $this, 'reject_core_add' ), PHP_INT_MAX, 2 );
		add_action( 'after_setup_theme', array( $this, 'refresh_registrations' ), PHP_INT_MAX );
		add_action( 'init', array( $this, 'refresh_registrations' ), 0 );
		add_action( 'init', array( $this, 'refresh_registrations' ), PHP_INT_MAX );
	}

	/**
	 * Refresh late pwmlang_option_paths registrations from themes and plugins.
	 */
	public function refresh_registrations(): void {
		$this->registry->refresh();
		$this->bind_registrations();
	}

	/**
	 * Remove this instance's dynamic hooks.
	 */
	public function unregister_hooks(): void {
		foreach ( array_keys( $this->registered ) as $option ) {
			remove_filter( 'option_' . $option, array( $this, 'read_option' ), 10 );
			remove_filter( 'default_option_' . $option, array( $this, 'read_missing_option' ), 10 );
			remove_filter( 'pre_update_option_' . $option, array( $this, 'write_option' ), 10 );
		}
		remove_action( 'add_option', array( $this, 'reject_core_add' ), PHP_INT_MAX );
		remove_action( 'after_setup_theme', array( $this, 'refresh_registrations' ), PHP_INT_MAX );
		remove_action( 'init', array( $this, 'refresh_registrations' ), 0 );
		remove_action( 'init', array( $this, 'refresh_registrations' ), PHP_INT_MAX );
		$this->registered     = array();
		$this->emitted_errors = array();
	}

	/**
	 * Resolve current, default, then raw values.
	 */
	public function read_option( mixed $raw, mixed $option = '' ): mixed {
		if ( ! is_string( $option ) || ! isset( $this->registered[ $option ] ) || 0 < ( $this->depth[ $option ] ?? 0 ) ) {
			return $raw;
		}

		$this->enter( $option );
		try {
			$context      = $this->context->current();
			$default      = $this->languages->default();
			$default_code = null === $default ? '' : $default->code;
			$language     = $context->all_languages ? $default_code : ( $context->code ?? '' );
			if ( '' === $language || $language === $default_code ) {
				return $raw;
			}

			$value = $raw;
			foreach ( $this->registered[ $option ] as $definition ) {
				list( $found, $translated ) = $this->values->read( $language, $option, $definition->path() );
				$valid                      = $found && $definition->accepts( $translated );
				if ( ! $valid && null !== $default ) {
					list( $found, $translated ) = $this->values->read( $default->code, $option, $definition->path() );
					$valid                      = $found && $definition->accepts( $translated );
				}
				if ( $valid ) {
					$value = $definition->inject( $value, $translated );
				}
			}

			return $value;
		} finally {
			$this->leave( $option );
		}
	}

	/**
	 * Translate a missing option while preserving its caller-supplied default.
	 */
	public function read_missing_option( mixed $default_value, mixed $option = '', mixed $passed_default = false ): mixed {
		unset( $passed_default );

		return $this->read_option( $default_value, $option );
	}

	/**
	 * Reject a core add before it can create the real default-language row.
	 */
	public function reject_core_add( mixed $option, mixed $value = null ): void {
		unset( $value );
		if ( ! is_string( $option ) || ! isset( $this->registered[ $option ] ) || 0 < ( $this->depth[ $option ] ?? 0 ) ) {
			return;
		}
		$target = $this->target_language();
		if ( $target['is_default'] ) {
			return;
		}

		throw new RuntimeException(
			'Core add_option() cannot add a registered option in a non-default language. Use Option_Interceptor::add().'
		);
	}

	/**
	 * Store non-default values and keep the real option unchanged.
	 */
	public function write_option( mixed $value, mixed $old_value, mixed $option = '' ): mixed {
		if ( ! is_string( $option ) || ! isset( $this->registered[ $option ] ) || 0 < ( $this->depth[ $option ] ?? 0 ) ) {
			return $value;
		}

		$this->enter( $option );
		try {
			$target = $this->target_language();
			if ( $target['is_default'] ) {
				return $value;
			}

			$updates = $this->validated_updates( $option, $value );
			$changed = $this->values->write_many( $target['code'], $option, $updates );
			if ( $changed ) {
				$effective = $this->apply_updates( $option, $old_value, $updates );
				$this->publish_change( 'pwmlang_option_updated', $option, $target['code'], $old_value, $effective );
			}

			return $old_value;
		} finally {
			$this->leave( $option );
		}
	}

	/**
	 * Update a registered value with truthful translated-storage semantics.
	 */
	public function update( string $option, mixed $value ): bool {
		if ( ! isset( $this->registered[ $option ] ) ) {
			throw new \InvalidArgumentException( 'The option is not registered for language-aware storage.' );
		}
		$target = $this->target_language();
		if ( $target['is_default'] ) {
			return update_option( $option, $value );
		}

		$old_value = get_option( $option );
		$sanitized = sanitize_option( $option, $value );
		$updates   = $this->validated_updates( $option, $sanitized );
		$changed   = $this->values->write_many( $target['code'], $option, $updates );
		if ( $changed ) {
			$effective = $this->apply_updates( $option, $old_value, $updates );
			$this->publish_change( 'pwmlang_option_updated', $option, $target['code'], $old_value, $effective );
		}

		return $changed;
	}

	/**
	 * Add a registered value with truthful translated-storage semantics.
	 */
	public function add( string $option, mixed $value ): bool {
		if ( ! isset( $this->registered[ $option ] ) ) {
			throw new \InvalidArgumentException( 'The option is not registered for language-aware storage.' );
		}
		$target = $this->target_language();
		if ( $target['is_default'] ) {
			return add_option( $option, $value, '', false );
		}

		$old_value = get_option( $option );
		$sanitized = sanitize_option( $option, $value );
		$updates   = $this->validated_updates( $option, $sanitized );
		$changed   = $this->values->add_many( $target['code'], $option, $updates );
		if ( $changed ) {
			$effective = $this->apply_updates( $option, $old_value, $updates );
			$this->publish_change( 'pwmlang_option_added', $option, $target['code'], $old_value, $effective );
		}

		return $changed;
	}

	private function bind_registrations(): void {
		$by_option = array();
		foreach ( $this->registry->all() as $definition ) {
			$by_option[ $definition->option() ][] = $definition;
		}

		foreach ( array_keys( $this->registered ) as $option ) {
			if ( isset( $by_option[ $option ] ) ) {
				continue;
			}
			remove_filter( 'option_' . $option, array( $this, 'read_option' ), 10 );
			remove_filter( 'default_option_' . $option, array( $this, 'read_missing_option' ), 10 );
			remove_filter( 'pre_update_option_' . $option, array( $this, 'write_option' ), 10 );
			unset( $this->registered[ $option ] );
		}

		foreach ( $by_option as $option => $definitions ) {
			if ( ! isset( $this->registered[ $option ] ) ) {
				add_filter( 'option_' . $option, array( $this, 'read_option' ), 10, 2 );
				add_filter( 'default_option_' . $option, array( $this, 'read_missing_option' ), 10, 3 );
				add_filter( 'pre_update_option_' . $option, array( $this, 'write_option' ), 10, 3 );
			}
			$this->registered[ $option ] = $definitions;
		}

		foreach ( $this->registry->errors() as $error ) {
			$signature = $error['code'] . "\0" . $error['message'];
			if ( isset( $this->emitted_errors[ $signature ] ) ) {
				continue;
			}
			$this->emitted_errors[ $signature ] = true;
			try {
				/**
				 * Fires when an option-path registration is rejected.
				 *
				 * @param string $code    Stable registration error code.
				 * @param string $message Human-readable diagnostic.
				 */
				do_action( 'pwmlang_option_registration_error', $error['code'], $error['message'] );
			} catch ( Throwable ) {
				// Registration diagnostics must never make the plugin unavailable.
				continue;
			}
		}
	}

	private function enter( string $option ): void {
		$this->depth[ $option ] = ( $this->depth[ $option ] ?? 0 ) + 1;
	}

	private function leave( string $option ): void {
		--$this->depth[ $option ];
		if ( 0 === $this->depth[ $option ] ) {
			unset( $this->depth[ $option ] );
		}
	}

	/**
	 * @return array{code: string, is_default: bool}
	 */
	private function target_language(): array {
		$context      = $this->context->current();
		$default      = $this->languages->default();
		$default_code = null === $default ? '' : $default->code;
		$language     = $context->all_languages ? $default_code : ( $context->code ?? '' );

		return array(
			'code'       => $language,
			'is_default' => '' === $language || $language === $default_code,
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function validated_updates( string $option, mixed $value ): array {
		$updates = array();
		foreach ( $this->registered[ $option ] as $definition ) {
			list( $found, $candidate ) = $definition->extract( $value );
			if ( $found && $definition->accepts( $candidate ) ) {
				$updates[ $definition->path() ] = $candidate;
			}
		}

		return $updates;
	}

	/**
	 * Reconstruct the effective persisted option from its registered paths only.
	 *
	 * @param array<string, mixed> $updates Persisted path-value map.
	 */
	private function apply_updates( string $option, mixed $base, array $updates ): mixed {
		$effective = $base;
		foreach ( $this->registered[ $option ] as $definition ) {
			$path = $definition->path();
			if ( array_key_exists( $path, $updates ) ) {
				$effective = $definition->inject( $effective, $updates[ $path ] );
			}
		}

		return $effective;
	}

	private function publish_change(
		string $hook,
		string $option,
		string $language,
		mixed $old_value,
		mixed $new_value
	): void {
		try {
			/**
			 * Fires after a translated option value is durably changed.
			 *
			 * The hook is `pwmlang_option_added` or `pwmlang_option_updated`.
			 *
			 * @param string $option    Option name.
			 * @param string $language  Language code.
			 * @param mixed  $old_value Previous effective value.
			 * @param mixed  $new_value New effective value.
			 */
			do_action( $hook, $option, $language, $old_value, $new_value );
		} catch ( Throwable ) {
			// A diagnostic observer cannot roll back an already durable CAS write.
			return;
		}
	}
}
