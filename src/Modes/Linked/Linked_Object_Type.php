<?php
/**
 * Typed linked-mode object kind and identifier.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Modes\Linked;

use DomainException;

/** Immutable identity for one post type or taxonomy transition. */
final class Linked_Object_Type {

	private const POST = 'post';

	private const TERM = 'term';

	private function __construct(
		private string $kind,
		private string $identifier
	) {
		if ( 1 !== preg_match( '/^[a-z0-9_-]+$/D', $identifier ) ) {
			throw new DomainException( 'The content type identifier is invalid.' );
		}
	}

	public static function post_type( string $post_type ): self {
		return new self( self::POST, $post_type );
	}

	public static function taxonomy( string $taxonomy ): self {
		return new self( self::TERM, $taxonomy );
	}

	public function kind(): string {
		return $this->kind;
	}

	public function identifier(): string {
		return $this->identifier;
	}

	public function is_post_type(): bool {
		return self::POST === $this->kind;
	}

	public function mode_section(): string {
		return $this->is_post_type() ? 'post_type_modes' : 'taxonomy_modes';
	}
}
