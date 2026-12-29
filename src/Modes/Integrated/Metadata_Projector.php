<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Modes\Integrated;

use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use WP_Term;

final class Metadata_Projector implements Hookable {

	private const PROJECTION_CACHE_LIMIT = 256;

	/** @var array<string, string> */
	private array $projection_cache = array();

	public function __construct( private Content_Mode_Registry $modes, private Language_Catalog $languages, private Scoped_Context $context, private Language_Tag_Parser $parser, private Projection_Context $projection_context ) {}

	public function register_hooks(): void {
		add_filter( 'get_post_metadata', array( $this, 'project_post_metadata' ), 20, 5 );
		add_filter( 'get_term_metadata', array( $this, 'project_term_metadata' ), 20, 5 );
	}

	public function project_post_metadata( mixed $value, mixed $object_id = 0, mixed $meta_key = '', mixed $single = false, mixed $meta_type = 'post' ): mixed {
		return array() !== $this->modes->integrated_post_types() && is_numeric( $object_id ) && $this->modes->is_integrated_post_type( (string) get_post_type( (int) $object_id ) )
		? $this->project_metadata( $value, 'post', $meta_type, (int) $object_id, $meta_key, (bool) $single )
		: $value;
	}

	public function project_term_metadata( mixed $value, mixed $object_id = 0, mixed $meta_key = '', mixed $single = false, mixed $meta_type = 'term' ): mixed {
		$term = array() !== $this->modes->integrated_taxonomies() && is_numeric( $object_id ) ? WP_Term::get_instance( (int) $object_id ) : null;
		return $term instanceof WP_Term && $this->modes->is_integrated_taxonomy( $term->taxonomy )
		? $this->project_metadata( $value, 'term', $meta_type, (int) $object_id, $meta_key, (bool) $single )
		: $value;
	}

	private function project_metadata( mixed $value, string $expected_type, mixed $meta_type, int $object_id, mixed $meta_key, bool $single ): mixed {
		if ( ! is_string( $meta_key ) || $expected_type !== $meta_type || ! $this->projection_context->is_frontend() ) {
			return $value;
		}
		if ( null !== $value ) {
			$value = $single && is_array( $value ) ? ( $value[0] ?? null ) : $value;
		} else {
			$cache = wp_cache_get( $object_id, $expected_type . '_meta' );
			if ( ! $cache ) {
				$cached = update_meta_cache( $expected_type, array( $object_id ) );
				$cache  = is_array( $cached ) ? ( $cached[ $object_id ] ?? null ) : null;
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
		if ( $current->all_languages ) {
			return $single ? array( $value ) : $value;
		}
		$default   = $this->languages->default()->code ?? '';
		$projected = $this->project_value( $value, $current->code ?? $default, $default, array_keys( $this->languages->all() ) );
		return $single ? array( $projected ) : $projected;
	}

	/** @param array<int, string> $language_order Complete configured language order. */
	public function project_value( mixed $value, string $current_language, string $default_language, array $language_order ): mixed {
		if ( is_string( $value ) ) {
			if ( ! str_contains( $value, '[/' ) ) {
				return $value;
			}
			$cache_key = hash( 'xxh128', $value ) . ':' . $current_language . ':' . $default_language . ':' . implode( ',', $language_order );
			if ( array_key_exists( $cache_key, $this->projection_cache ) ) {
				return $this->projection_cache[ $cache_key ];
			}
			if ( function_exists( 'is_serialized' ) && is_serialized( $value ) ) {
				$unserialized = maybe_unserialize( $value );
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Preserve the deliberate metadata serialization boundary.
				$projected = is_string( $unserialized ) || is_array( $unserialized ) ? serialize( $this->project_value( $unserialized, $current_language, $default_language, $language_order ) ) : $value;
			} else {
				$projected = $this->parser->resolve( $value, $current_language, $default_language, $language_order );
			}
			if ( self::PROJECTION_CACHE_LIMIT > count( $this->projection_cache ) ) {
				$this->projection_cache[ $cache_key ] = $projected;
			}
			return $projected;
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $key => $item ) {
				$value[ $key ] = $this->project_value( $item, $current_language, $default_language, $language_order );
			}
		}
		return $value;
	}
}
