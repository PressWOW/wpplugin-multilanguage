<?php
/**
 * Immutable translation map.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Translations;

use DomainException;

/**
 * Carries one fully prefetched post or term translation group.
 */
final class Translation_Map {

	/**
	 * Canonically sorted language-to-object map.
	 *
	 * @var array<string, int>
	 */
	private array $translations;

	/**
	 * Constructor.
	 *
	 * @param array<array-key, mixed> $translations Untrusted language-to-object map.
	 */
	public function __construct(
		private string $object_kind,
		private ?string $group_id,
		array $translations,
		private ?string $taxonomy = null
	) {
		if ( ! in_array( $this->object_kind, array( 'post', 'term' ), true ) ) {
			throw new DomainException( 'Translation maps support only posts and terms.' );
		}

		if ( 'post' === $this->object_kind && null !== $this->taxonomy ) {
			throw new DomainException( 'Post translation maps cannot have a taxonomy.' );
		}

		if (
			'term' === $this->object_kind
			&& (
				( array() !== $translations && ! $this->valid_taxonomy( $this->taxonomy ) )
				|| ( null !== $this->taxonomy && ! $this->valid_taxonomy( $this->taxonomy ) )
			)
		) {
			throw new DomainException( 'Term translation maps require a valid taxonomy.' );
		}

		if ( array() === $translations ) {
			if ( null !== $this->group_id ) {
				throw new DomainException( 'An empty translation map cannot retain a group ID.' );
			}
		} elseif ( null === $this->group_id || ! $this->valid_group_id( $this->group_id ) ) {
			throw new DomainException( 'A populated translation map requires a canonical UUIDv4 group ID.' );
		}

		$validated = array();
		foreach ( $translations as $language => $object_id ) {
			if (
				! is_string( $language )
				|| ! is_int( $object_id )
				|| 1 !== preg_match( '/^[a-z]{2}$/D', $language )
				|| 1 > $object_id
			) {
				throw new DomainException( 'Translation map members require canonical languages and positive object IDs.' );
			}
			$validated[ $language ] = $object_id;
		}

		ksort( $validated, SORT_STRING );
		$this->translations = $validated;
	}

	/**
	 * Create an empty result for an ungrouped object.
	 */
	public static function empty( string $object_kind, ?string $taxonomy = null ): self {
		return new self( $object_kind, null, array(), $taxonomy );
	}

	/**
	 * Return the object kind.
	 */
	public function object_kind(): string {
		return $this->object_kind;
	}

	/**
	 * Return the independent UUIDv4 group identifier.
	 */
	public function group_id(): ?string {
		return $this->group_id;
	}

	/**
	 * Return the taxonomy for term groups.
	 */
	public function taxonomy(): ?string {
		return $this->taxonomy;
	}

	/**
	 * Return the canonical language-to-object map.
	 *
	 * @return array<string, int>
	 */
	public function translations(): array {
		return $this->translations;
	}

	/**
	 * Resolve one language without another repository query.
	 */
	public function get( string $language ): ?int {
		return $this->translations[ $language ] ?? null;
	}

	/**
	 * Determine whether no durable group exists.
	 */
	public function is_empty(): bool {
		return array() === $this->translations;
	}

	/**
	 * Validate group identifiers without normalizing them.
	 */
	private function valid_group_id( string $group_id ): bool {
		return 1 === preg_match(
			'/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D',
			$group_id
		);
	}

	/**
	 * Validate a stored taxonomy identifier.
	 */
	private function valid_taxonomy( ?string $taxonomy ): bool {
		return null !== $taxonomy
		&& 1 === preg_match( '/^[a-z0-9_-]{1,32}$/D', $taxonomy );
	}
}
