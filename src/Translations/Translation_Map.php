<?php
declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Translations;

use DomainException;

/** Immutable, fully prefetched post or term translation group. */
final readonly class Translation_Map {

	/** @var array<string, int> */
	private array $translations;

	/** @param array<array-key, mixed> $translations Untrusted language-to-object map. */
	public function __construct( private string $object_kind, private ?string $group_id, array $translations, private ?string $taxonomy = null ) {
		if ( 'post' !== $this->object_kind && 'term' !== $this->object_kind ) {
			throw new DomainException( 'Translation maps support only posts and terms.' );
		}
		if ( 'post' === $this->object_kind && null !== $this->taxonomy ) {
			throw new DomainException( 'Post translation maps cannot have a taxonomy.' );
		}
		if ( 'term' === $this->object_kind && ( array() !== $translations || null !== $this->taxonomy ) && ( null === $this->taxonomy || 1 !== preg_match( '/^[a-z0-9_-]{1,32}$/D', $this->taxonomy ) ) ) {
			throw new DomainException( 'Term translation maps require a valid taxonomy.' );
		}
		if ( array() === $translations && null !== $this->group_id ) {
			throw new DomainException( 'An empty translation map cannot retain a group ID.' );
		}
		if ( array() !== $translations && ( null === $this->group_id || 1 !== preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $this->group_id ) ) ) {
			throw new DomainException( 'A populated translation map requires a canonical UUIDv4 group ID.' );
		}

		$validated = array();
		foreach ( $translations as $language => $object_id ) {
			if ( ! is_string( $language ) || ! is_int( $object_id ) || 1 !== preg_match( '/^[a-z]{2}$/D', $language ) || 1 > $object_id ) {
				throw new DomainException( 'Translation map members require canonical languages and positive object IDs.' );
			}
			$validated[ $language ] = $object_id;
		}
		ksort( $validated, SORT_STRING );
		$this->translations = $validated;
	}

	public static function empty( string $object_kind, ?string $taxonomy = null ): self {
		return new self( $object_kind, null, array(), $taxonomy );
	}

	public function object_kind(): string {
		return $this->object_kind;
	}

	public function group_id(): ?string {
		return $this->group_id;
	}

	public function taxonomy(): ?string {
		return $this->taxonomy;
	}

	/** @return array<string, int> */
	public function translations(): array {
		return $this->translations;
	}

	public function get( string $language ): ?int {
		return $this->translations[ $language ] ?? null;
	}

	public function is_empty(): bool {
		return array() === $this->translations;
	}
}
