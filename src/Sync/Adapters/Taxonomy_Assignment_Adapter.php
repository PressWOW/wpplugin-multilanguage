<?php
/**
 * Mapped taxonomy-assignment adapter.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Sync\Adapters;

use Closure;
use RuntimeException;
use WP_Error;
use WP_Post;

/**
 * Maps every assigned term to the target language and omits missing siblings.
 */
final class Taxonomy_Assignment_Adapter {

	private Closure $term_mapper;

	private ?Closure $batch_mapper;

	/** @var array<int, string> */
	private array $excluded_taxonomies;

	/**
	 * @param callable(int, string, string): ?int $term_mapper Term-ID mapper.
	 * @param callable(array<string, array<int, int>>, string): array<string, array<int, int>>|null $batch_mapper Batch mapper.
	 * @param array<int, string> $excluded_taxonomies Taxonomies owned by dedicated registered fields.
	 */
	public function __construct( callable $term_mapper, ?callable $batch_mapper = null, array $excluded_taxonomies = array() ) {
		$this->term_mapper         = Closure::fromCallable( $term_mapper );
		$this->batch_mapper        = null === $batch_mapper ? null : Closure::fromCallable( $batch_mapper );
		$this->excluded_taxonomies = array_values( array_unique( array_map( 'strval', $excluded_taxonomies ) ) );
	}

	/**
	 * @return array<string, array<int, int>>
	 */
	public function read( int $object_id ): array {
		$post = get_post( $object_id );
		if ( ! $post instanceof WP_Post ) {
			throw new RuntimeException( 'The synchronized post no longer exists.' );
		}

		$assignments = array();
		foreach ( get_object_taxonomies( $post->post_type, 'names' ) as $taxonomy ) {
			if ( in_array( $taxonomy, $this->excluded_taxonomies, true ) ) {
				continue;
			}
			$term_ids = wp_get_object_terms( $object_id, $taxonomy, array( 'fields' => 'ids' ) );
			if ( $term_ids instanceof WP_Error ) {
				throw new RuntimeException( 'The taxonomy assignments could not be read.' );
			}
			$assignments[ $taxonomy ] = array_map( 'intval', $term_ids );
		}
		ksort( $assignments, SORT_STRING );

		return $assignments;
	}

	public function write( int $object_id, mixed $value ): void {
		if ( ! is_array( $value ) ) {
			throw new RuntimeException( 'The stored taxonomy assignments are invalid.' );
		}

		foreach ( $value as $taxonomy => $term_ids ) {
			if ( ! is_string( $taxonomy ) || ! taxonomy_exists( $taxonomy ) || ! is_array( $term_ids ) ) {
				continue;
			}
			$result = wp_set_object_terms( $object_id, array_map( 'intval', $term_ids ), $taxonomy );
			if ( $result instanceof WP_Error ) {
				throw new RuntimeException( 'The mapped taxonomy assignments could not be written.' );
			}
		}
	}

	/**
	 * Map and omit untranslated terms before the target write.
	 *
	 * @param mixed $value Source assignments.
	 * @return array<string, array<int, int>>
	 */
	public function map( mixed $value, string $target_language ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}
		if ( null !== $this->batch_mapper ) {
			$mapped = ( $this->batch_mapper )( $value, $target_language );

			return is_array( $mapped ) ? $mapped : array();
		}

		$mapped = array();
		foreach ( $value as $taxonomy => $term_ids ) {
			if ( ! is_string( $taxonomy ) || ! is_array( $term_ids ) ) {
				continue;
			}
			$mapped[ $taxonomy ] = array();
			foreach ( $term_ids as $term_id ) {
				$target = ( $this->term_mapper )( (int) $term_id, $taxonomy, $target_language );
				if ( null !== $target && 0 < $target ) {
					$mapped[ $taxonomy ][] = $target;
				}
			}
		}

		return $mapped;
	}
}
