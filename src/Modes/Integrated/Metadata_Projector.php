<?php
/**
 * Frontend metadata projection for integrated content.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Modes\Integrated;

use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;

final class Metadata_Projector implements Hookable {

	private const PROJECTION_CACHE_LIMIT = 256;

	/** @var array<string,string> */
	private array $projection_cache = array();

	public function __construct(
		private Content_Mode_Registry $modes,
		private Language_Catalog $languages,
		private Scoped_Context $context,
		private Language_Tag_Parser $parser,
		private Projection_Context $projection_context
	) {}

	public function register_hooks(): void {
		add_filter( 'get_post_metadata', array( $this, 'project_post_metadata' ), 20, 5 );
		add_filter( 'get_term_metadata', array( $this, 'project_term_metadata' ), 20, 5 );
	}

	public function project_post_metadata(
		mixed $value,
		mixed $object_id = 0,
		mixed $meta_key = '',
		mixed $single = false,
		mixed $meta_type = 'post'
	): mixed {
		if (
			! is_numeric( $object_id )
			|| ! is_string( $meta_key )
			|| 'post' !== $meta_type
			|| ! $this->projection_context->is_frontend()
			|| ! $this->modes->is_integrated_post_type( (string) get_post_type( (int) $object_id ) )
		) {
			return $value;
		}

		return $this->project_metadata( $value, 'post', (int) $object_id, $meta_key, (bool) $single );
	}

	public function project_term_metadata(
		mixed $value,
		mixed $object_id = 0,
		mixed $meta_key = '',
		mixed $single = false,
		mixed $meta_type = 'term'
	): mixed {
		if (
			! is_numeric( $object_id )
			|| ! is_string( $meta_key )
			|| 'term' !== $meta_type
			|| ! $this->projection_context->is_frontend()
		) {
			return $value;
		}
		$object_id = (int) $object_id;

		$term = \WP_Term::get_instance( $object_id );
		if (
			! $term instanceof \WP_Term
			|| ! $this->modes->is_integrated_taxonomy( $term->taxonomy )
		) {
			return $value;
		}

		return $this->project_metadata( $value, 'term', $object_id, $meta_key, (bool) $single );
	}

	private function project_metadata(
		mixed $value,
		string $meta_type,
		int $object_id,
		string $meta_key,
		bool $single
	): mixed {
		$short_circuited = null !== $value;
		if ( $short_circuited && $single && is_array( $value ) ) {
			$value = $value[0] ?? null;
		}

		if ( ! $short_circuited ) {
			$cache = wp_cache_get( $object_id, $meta_type . '_meta' );
			if ( ! $cache ) {
				$cached = update_meta_cache( $meta_type, array( $object_id ) );
				$cache  = $cached[ $object_id ] ?? null;
			}

			if ( '' === $meta_key ) {
				$value = is_array( $cache ) ? $cache : array();
			} elseif ( is_array( $cache ) && isset( $cache[ $meta_key ] ) ) {
				$value = $single ? maybe_unserialize( $cache[ $meta_key ][0] ) : array_map( 'maybe_unserialize', $cache[ $meta_key ] );
			} else {
				return null;
			}
		}

		$current = $this->context->current();
		$default = $this->languages->default();
		if ( $current->all_languages ) {
			return $single ? array( $value ) : $value;
		}

		$default_code = null === $default ? '' : $default->code;
		$projected    = $this->project_value(
			$value,
			$current->code ?? $default_code,
			$default_code,
			array_keys( $this->languages->all() )
		);

		return $single ? array( $projected ) : $projected;
	}

	/**
	 * Project strings at every array depth while retaining all other values.
	 *
	 * @param array<int,string> $language_order Complete configured language order.
	 */
	private function project_value(
		mixed $value,
		string $current_language,
		string $default_language,
		array $language_order
	): mixed {
		if ( is_string( $value ) ) {
			if ( ! str_contains( $value, '[' ) ) {
				return $value;
			}

			$cache_key = sprintf( '%s:%s:%s:%s', hash( 'sha256', $value ), $current_language, $default_language, implode( ',', $language_order ) );
			if ( array_key_exists( $cache_key, $this->projection_cache ) ) {
				return $this->projection_cache[ $cache_key ];
			}

			if ( function_exists( 'is_serialized' ) && is_serialized( $value ) ) {
				$unserialized = maybe_unserialize( $value );
				if ( is_string( $unserialized ) || is_array( $unserialized ) ) {
					// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Preserve the deliberate metadata serialization boundary.
					$projected = serialize(
						$this->project_value(
							$unserialized,
							$current_language,
							$default_language,
							$language_order
						)
					);
				} else {
					$projected = $value;
				}
			} else {
				$projected = $this->parser->resolve(
					$value,
					$current_language,
					$default_language,
					$language_order
				);
			}

			if ( self::PROJECTION_CACHE_LIMIT > count( $this->projection_cache ) ) {
				$this->projection_cache[ $cache_key ] = $projected;
			}

			return $projected;
		}

		if ( is_array( $value ) ) {
			foreach ( $value as $key => $item ) {
				$value[ $key ] = $this->project_value(
					$item,
					$current_language,
					$default_language,
					$language_order
				);
			}
		}

		return $value;
	}
}
