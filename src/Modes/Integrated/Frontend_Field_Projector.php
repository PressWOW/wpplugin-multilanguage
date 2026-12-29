<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Modes\Integrated;

use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use WP_Post;
use WP_Term;

final class Frontend_Field_Projector implements Hookable {

	/** @var array<string, true> */
	private array $active = array();

	/** @var array<int, WP_Post> */
	private array $excerpt_owners = array();

	public function __construct( private Content_Mode_Registry $modes, private Language_Catalog $languages, private Scoped_Context $language_context, private Language_Tag_Parser $parser, private Projection_Context $projection_context ) {}

	public function register_hooks(): void {
		add_filter( 'the_title', array( $this, 'project_title' ), 8, 2 );
		add_filter( 'the_content', array( $this, 'project_content' ), 8, 2 );
		add_filter( 'get_the_excerpt', array( $this, 'project_excerpt' ), 8, 2 );
		remove_filter( 'get_the_excerpt', 'wp_trim_excerpt', 10 );
		add_filter( 'get_the_excerpt', array( $this, 'trim_excerpt' ), 10, 2 );
		add_filter( 'wp_get_attachment_caption', array( $this, 'project_attachment_caption' ), 8, 2 );
		add_filter( 'get_term', array( $this, 'project_term' ), 8, 2 );
	}

	public function project_title( mixed $title, mixed $post_id = 0 ): mixed {
		return $this->project_post_field( 'title', $title, $post_id );
	}

	public function project_content( mixed $content, mixed $post_id = 0 ): mixed {
		return $this->project_post_field( 'content', $content, $post_id );
	}

	public function project_excerpt( mixed $excerpt, mixed $post = null ): mixed {
		return $this->project_post_field( 'excerpt', $excerpt, $post, false );
	}

	public function project_attachment_caption( mixed $caption, mixed $post_id = 0 ): mixed {
		return $this->project_post_field( 'caption', $caption, $post_id );
	}

	public function trim_excerpt( mixed $excerpt, mixed $post = null ): mixed {
		if ( ! is_string( $excerpt ) || ! $post instanceof WP_Post ) {
			return $excerpt;
		}
		if ( '' !== trim( $excerpt ) ) {
			return wp_trim_excerpt( $excerpt, $post );
		}
		$this->excerpt_owners[] = $post;
		try {
			return wp_trim_excerpt( $excerpt, $post );
		} finally {
			array_pop( $this->excerpt_owners );
		}
	}

	public function project_term( mixed $term, mixed $taxonomy = '' ): mixed {
		$resolved = $term instanceof WP_Term && is_string( $taxonomy ) && '' !== $taxonomy ? $taxonomy : ( $term instanceof WP_Term ? $term->taxonomy : '' );
		$key      = $term instanceof WP_Term ? 'term:' . $term->term_taxonomy_id : '';
		if ( ! $term instanceof WP_Term || array() === $this->modes->integrated_taxonomies() || ! $this->modes->is_integrated_taxonomy( $resolved ) || $this->language_context->current()->all_languages || ! $this->projection_context->is_frontend() || isset( $this->active[ $key ] ) ) {
			return $term;
		}
		$this->active[ $key ] = true;
		try {
			$projected              = clone $term;
			$projected->name        = $this->resolve( $term->name );
			$projected->description = $this->resolve( $term->description );
			return $projected;
		} finally {
			unset( $this->active[ $key ] );
		}
	}

	private function project_post_field( string $field, mixed $value, mixed $post_ref, bool $fallback_global = true ): mixed {
		if ( ! is_string( $value ) || array() === $this->modes->integrated_post_types() ) {
			return $value;
		}
		if ( $post_ref instanceof WP_Post ) {
			$post = $post_ref;
		} elseif ( is_numeric( $post_ref ) && 0 < (int) $post_ref ) {
			$post = get_post( (int) $post_ref );
		} elseif ( is_numeric( $post_ref ) || $fallback_global ) {
			$post = array() !== $this->excerpt_owners ? $this->excerpt_owners[ count( $this->excerpt_owners ) - 1 ] : ( $GLOBALS['post'] ?? null );
		} else {
			$post = null;
		}
		if ( ! $post instanceof WP_Post || ! $this->modes->is_integrated_post_type( $post->post_type ) || $this->language_context->current()->all_languages || ! $this->projection_context->is_frontend() ) {
			return $value;
		}
		$key = 'post:' . $post->ID . ':' . $field;
		if ( isset( $this->active[ $key ] ) ) {
			return $value;
		}
		$this->active[ $key ] = true;
		try {
			return $this->resolve( $value );
		} finally {
			unset( $this->active[ $key ] );
		}
	}

	private function resolve( string $value ): string {
		return $this->parser->resolve( $value, $this->language_context->current()->code ?? '', $this->languages->default()->code ?? '', array_keys( $this->languages->all() ) );
	}
}
