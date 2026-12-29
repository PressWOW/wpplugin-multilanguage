<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Modes\Configuration;

abstract class Abstract_Object_Registry {

	abstract public function registration_opted_in( string $name ): bool;
	abstract protected function filter_hook(): string;
	abstract protected function exists( string $name ): bool;
	/** @return array<int, string> */
	abstract protected function all_registered_names(): array;

	/** @return array<int, string> */
	public function registration_opt_ins(): array {
		$names = $this->filtered( array_values( array_filter( $this->all_registered_names(), $this->registration_opted_in( ... ) ) ), false );
		sort( $names );
		return $names;
	}

	/**
	 * @param array<int, string> $names Eligible names.
	 * @return array<int, string>
	 */
	protected function filtered( array $names, bool $for_settings ): array {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Hook name is a fixed pwmlang_supported_* constant from subclasses.
		$filtered = apply_filters( $this->filter_hook(), $names, $for_settings );
		return is_array( $filtered ) ? array_values( array_unique( array_filter( $filtered, fn( mixed $name ): bool => is_string( $name ) && $this->exists( $name ) ) ) ) : array();
	}
}
