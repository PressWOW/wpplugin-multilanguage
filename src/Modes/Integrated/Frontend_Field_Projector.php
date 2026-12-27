<?php
/**
 * Integrated frontend core-field projection.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Modes\Integrated;

use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use WP_Post;
use WP_Term;

/**
 * Projects tagged post and term fields at WordPress presentation filters.
 */
final class Frontend_Field_Projector implements Hookable {

	/** @var array<string,true> */
	private array $active = array();

	/** @var array<int,WP_Post> */
	private array $excerpt_owners = array();

	public function __construct(
		private Content_Mode_Registry $modes,
		private Language_Catalog $languages,
		private Scoped_Context $language_context,
		private Language_Tag_Parser $parser,
		private Projection_Context $projection_context
	) {}

	/**
	 * Register projection before block and shortcode rendering.
	 */
	public function register_hooks(): void {
		add_filter( 'the_title', array( $this, 'project_title' ), 8, 2 );
		add_filter( 'the_content', array( $this, 'project_content' ), 8, 2 );
		add_filter( 'get_the_excerpt', array( $this, 'project_excerpt' ), 8, 2 );
		remove_filter( 'get_the_excerpt', 'wp_trim_excerpt', 10 );
		add_filter( 'get_the_excerpt', array( $this, 'trim_excerpt' ), 10, 2 );
		add_filter( 'wp_get_attachment_caption', array( $this, 'project_attachment_caption' ), 8, 2 );
		add_filter( 'get_term', array( $this, 'project_term' ), 8, 2 );
	}

	/**
	 * Project one post title.
	 */
	public function project_title( mixed $title, mixed $post_id = 0 ): mixed {
		if ( ! is_string( $title ) ) {
			return $title;
		}
		$post = $post_id instanceof WP_Post ? $post_id : $this->post( is_numeric( $post_id ) ? (int) $post_id : 0 );

		return $this->project_post_value( 'title', $title, $post );
	}

	/**
	 * Project one post body before core renders blocks and shortcodes.
	 */
	public function project_content( mixed $content, mixed $post_id = 0 ): mixed {
		if ( ! is_string( $content ) ) {
			return $content;
		}
		$post = $post_id instanceof WP_Post ? $post_id : $this->post( is_numeric( $post_id ) ? (int) $post_id : 0 );

		return $this->project_post_value( 'content', $content, $post );
	}

	/**
	 * Project one explicit or generated excerpt.
	 */
	public function project_excerpt( mixed $excerpt, mixed $post = null ): mixed {
		if ( ! is_string( $excerpt ) ) {
			return $excerpt;
		}
		$owner = $post instanceof WP_Post ? $post : ( is_numeric( $post ) ? $this->post( (int) $post ) : null );

		return $this->project_post_value( 'excerpt', $excerpt, $owner );
	}

	/**
	 * Project one attachment caption.
	 */
	public function project_attachment_caption( mixed $caption, mixed $post_id = 0 ): mixed {
		if ( ! is_string( $caption ) ) {
			return $caption;
		}
		$post = $post_id instanceof WP_Post ? $post_id : $this->post( is_numeric( $post_id ) ? (int) $post_id : 0 );

		return $this->project_post_value( 'caption', $caption, $post );
	}

	/**
	 * Run core excerpt generation inside an exception-safe owner scope.
	 */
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

	/**
	 * Project a cloned integrated term.
	 */
	public function project_term( mixed $term, mixed $taxonomy = '' ): mixed {
		if ( ! $term instanceof WP_Term ) {
			return $term;
		}
		$resolved_taxonomy = is_string( $taxonomy ) && '' !== $taxonomy ? $taxonomy : $term->taxonomy;
		if (
			! $this->projection_context->is_frontend()
			|| $this->language_context->current()->all_languages
			|| ! $this->modes->is_integrated_taxonomy( $resolved_taxonomy )
		) {
			return $term;
		}

		$key = 'term:' . $term->term_taxonomy_id;
		if ( isset( $this->active[ $key ] ) ) {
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

	/**
	 * Project a value only when its owning post is integrated.
	 */
	private function project_post_value( string $field, string $value, ?WP_Post $post ): string {
		if (
			! $post instanceof WP_Post
			|| ! $this->projection_context->is_frontend()
			|| $this->language_context->current()->all_languages
			|| ! $this->modes->is_integrated_post_type( $post->post_type )
		) {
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

	/**
	 * Resolve the post that owns the current presentation value.
	 */
	private function post( int $post_id ): ?WP_Post {
		if ( 0 < $post_id ) {
			$post = get_post( $post_id );

			return $post instanceof WP_Post ? $post : null;
		}

		if ( array() !== $this->excerpt_owners ) {
			return $this->excerpt_owners[ count( $this->excerpt_owners ) - 1 ];
		}

		$post = $GLOBALS['post'] ?? null;

		return $post instanceof WP_Post ? $post : null;
	}

	/**
	 * Resolve one raw value from the current, default, and configured languages.
	 */
	private function resolve( string $value ): string {
		$current          = $this->language_context->current()->code ?? '';
		$default_language = $this->languages->default();
		$default          = null === $default_language ? '' : $default_language->code;
		$languages        = array_keys( $this->languages->all() );

		return $this->parser->resolve( $value, $current, $default, $languages );
	}
}
