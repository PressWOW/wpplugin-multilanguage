<?php
/**
 * Query language resolution and shared SQL predicate builders.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Query;

use DomainException;
use PressWOW\MultiLanguage\Context\Context_Resolver;
use PressWOW\MultiLanguage\Context\Language_Context;
use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use wpdb;

/** Resolves untrusted query values and builds direct-column language SQL predicates. */
final class Language_Query_Context {

	public function __construct( private Language_Catalog $languages, private Language_Availability $availability, private Context_Resolver $resolver, private Scoped_Context $scoped ) {}

	public function resolve( bool $has_value, mixed $value, bool $rest, bool $can_edit ): Language_Context {
		$admin = is_admin() && ! $rest;
		if ( $has_value ) {
			$code = is_string( $value ) ? strtolower( trim( $value ) ) : '';
			if ( '' !== $code && 'all' !== $code ) {
				$valid = 1 === preg_match( '/^[a-z]{2}$/D', $code );
				$code  = $valid ? $this->availability->canonical_code( $code ) : '';
				if ( ! $valid || null === $this->languages->get( $code ) ) {
					return new Language_Context( null, false, 'invalid' );
				}
			}
			try {
				return $this->resolver->resolve( $code, null, null, null, array(), false, $admin, $rest && is_user_logged_in(), $can_edit );
			} catch ( DomainException ) {
				$current = $this->current();
				return $current->all_languages ? $this->resolver->resolve() : $current;
			}
		}
		$current = $this->current();
		if ( $admin && 'default' === $current->source ) {
			try {
				return $this->resolver->resolve( null, null, 'all', null, array(), false, true, false, $can_edit );
			} catch ( DomainException ) {
				return $current;
			}
		}
		return $current;
	}

	public function is_active( Language_Context $context ): bool {
		return null === $context->code || true === $this->languages->get( $context->code )?->active;
	}

	public function scoped(): Scoped_Context {
		return $this->scoped;
	}

	/** @return array<int, string> */
	public function active_codes(): array {
		return array_keys( $this->languages->all( true ) );
	}

	/** @return array<int, string> */
	public function active_storage_codes(): array {
		return array_values( array_unique( array_merge( array(), ...array_map( $this->storage_codes( ... ), $this->active_codes() ) ) ) );
	}

	/** @return array<int, string> */
	public function storage_codes( string $code ): array {
		return $this->availability->storage_codes( $code );
	}

	public function default_code(): string {
		return $this->languages->default()->code ?? '';
	}

	public function qualified_identifier( wpdb $wpdb, string $identifier ): string {
		$parts = explode( '.', $identifier, 2 );
		return 2 === count( $parts ) ? (string) $wpdb->prepare( '%i.%i', $parts[0], $parts[1] ) : (string) $wpdb->prepare( '%i', $identifier );
	}

	/** @param array<int, string> $values Non-empty string values. */
	public function in_clause( wpdb $wpdb, string $column, array $values, bool $negate = false ): string {
		$parts    = explode( '.', $column, 2 );
		$col_sql  = 2 === count( $parts ) ? '%i.%i' : '%i';
		$slots    = implode( ', ', array_fill( 0, count( $values ), '%s' ) );
		$operator = $negate ? 'NOT IN' : 'IN';
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- Placeholder count matches bounded values array.
		return (string) $wpdb->prepare( "{$col_sql} {$operator} ({$slots})", ...array_merge( $parts, array_values( $values ) ) );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
	}

	/** @param array<int, string> $values Non-empty string values. */
	public function not_in_clause( wpdb $wpdb, string $column, array $values ): string {
		return $this->in_clause( $wpdb, $column, $values, true );
	}

	public function language_clause( wpdb $wpdb, string $column, string $language ): string {
		$codes = $this->storage_codes( $language );
		return 1 === count( $codes ) ? $this->qualified_identifier( $wpdb, $column ) . (string) $wpdb->prepare( ' = %s', $codes[0] ) : $this->in_clause( $wpdb, $column, $codes );
	}

	/** @param array<int, string> $linked_types Linked object types in scope. */
	public function mixed_type_clause( wpdb $wpdb, string $type_column, array $linked_types, string $language_clause ): string {
		return '(' . $this->not_in_clause( $wpdb, $type_column, $linked_types ) . ' OR (' . $this->in_clause( $wpdb, $type_column, $linked_types ) . ' AND ' . $language_clause . '))';
	}

	/** @param array<int, string> $backfilling_types Types currently backfilling. */
	public function apply_backfill_clause( wpdb $wpdb, string $language_column, string $type_column, string $language_clause, array $backfilling_types ): string {
		return array() === $backfilling_types ? $language_clause : '(' . $language_clause . ' OR (' . $this->qualified_identifier( $wpdb, $language_column ) . ' IS NULL AND ' . $this->in_clause( $wpdb, $type_column, $backfilling_types ) . '))';
	}

	/**
	 * @param array<int, string>      $linked  Linked types/taxonomies.
	 * @param array<int, string>|null $queried Queried types/taxonomies, or null/empty for all linked.
	 */
	public function can_edit_all( array $linked, ?array $queried, bool $is_taxonomy = false ): bool {
		$targets = is_user_logged_in() ? ( ( null === $queried || array() === $queried ) ? $linked : array_values( array_intersect( $queried, $linked ) ) ) : array();
		if ( array() === $targets ) {
			return false;
		}
		foreach ( $targets as $name ) {
			if ( $is_taxonomy ) {
				$tax = get_taxonomy( $name );
				$cap = false !== $tax ? $tax->cap->edit_terms : null;
			} else {
				$cap = get_post_type_object( $name )?->cap->edit_posts;
			}
			if ( ! is_string( $cap ) || ! current_user_can( $cap ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * @param array<int, string>     $enabled        Linked types/taxonomies in scope.
	 * @param callable(string): bool $is_backfilling Whether a type/taxonomy is currently backfilling.
	 */
	public function scoped_predicate( wpdb $wpdb, string $lang_column, string $type_column, array $enabled, bool $has_mixed_types, bool $active_languages, string $language, bool $reject_inactive, callable $is_backfilling ): string {
		if ( $active_languages ) {
			$codes           = $this->active_storage_codes();
			$clause          = array() === $codes ? '1 = 0' : $this->in_clause( $wpdb, $lang_column, $codes );
			$include_default = array() !== $codes && '' !== $this->default_code();
		} else {
			$reject          = '' === $language || $reject_inactive;
			$clause          = $reject ? '1 = 0' : $this->language_clause( $wpdb, $lang_column, $language );
			$include_default = ! $reject && $this->default_code() === $language;
		}
		if ( $include_default ) {
			$clause = $this->apply_backfill_clause( $wpdb, $lang_column, $type_column, $clause, array_values( array_filter( $enabled, $is_backfilling ) ) );
		}
		return $has_mixed_types ? $this->mixed_type_clause( $wpdb, $type_column, $enabled, $clause ) : $clause;
	}

	private function current(): Language_Context {
		$current = $this->scoped->current();
		return 'default' === $current->source ? $this->resolver->resolve() : $current;
	}
}
