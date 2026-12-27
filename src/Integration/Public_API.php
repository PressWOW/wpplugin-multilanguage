<?php
/**
 * Stable namespaced facade behind global PHP helpers.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Integration;

use PressWOW\MultiLanguage\Content\Post_Language_Changer;
use PressWOW\MultiLanguage\Content\Content_Editor_Access;
use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Database\Comment_Language_Reader;
use PressWOW\MultiLanguage\Database\Post_Language_Reader;
use PressWOW\MultiLanguage\Database\Term_Language_Reader;
use PressWOW\MultiLanguage\Database\Translation_Group_Read_Model;
use PressWOW\MultiLanguage\Languages\Flag_Registry;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Menus\Nav_Menu_Locations;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Modes\Integrated\Language_Tag_Parser;
use PressWOW\MultiLanguage\Routing\Canonical;
use PressWOW\MultiLanguage\Routing\Hreflang;
use PressWOW\MultiLanguage\Routing\Link_Resolver;
use PressWOW\MultiLanguage\Terms\Term_Translation_Mutation_Commands;
use PressWOW\MultiLanguage\Translations\Term_Translations;
use WP_Error;
use WP_Post;
use WP_Term;

/**
 * Publishes values and operations without exposing concrete domain services.
 */
final class Public_API {

	/** @var array<int,true> */
	private array $projecting_post_content = array();

	public function __construct(
		private Language_Catalog $languages,
		private Scoped_Context $context,
		private Link_Resolver $links,
		private Translation_Visibility_Policy $visibility,
		private Hreflang $hreflang,
		private Translation_Group_Read_Model $translation_groups,
		private Term_Translations $term_translations,
		private Post_Language_Changer $post_changer,
		private Term_Translation_Mutation_Commands $term_mutations,
		private Canonical $canonical,
		private Content_Editor_Access $editor_access,
		private Content_Mode_Registry $modes,
		private Post_Language_Reader $post_languages,
		private Term_Language_Reader $term_languages,
		private Comment_Language_Reader $comment_languages,
		private Language_Tag_Parser $integrated_parser,
		private ?Nav_Menu_Locations $nav_menus = null
	) {}

	/** @return array<string, array<string, mixed>> */
	public function languages( bool $active_only = true ): array {
		if ( ! $active_only && ! current_user_can( 'manage_options' ) ) {
			$active_only = true;
		}
		$default = $this->languages->default();
		$flags   = new Flag_Registry();
		$items   = array();
		foreach ( $this->languages->all( $active_only ) as $code => $language ) {
			$item             = $language->to_array();
			$item['flag_url'] = $flags->path( $language->flag );
			$item['home_url'] = $this->context->with_language( $code, fn(): string => $this->links->contextual_url( home_url( '/' ) ) );
			$item['default']  = null !== $default && $default->code === $code;
			$items[ $code ]   = $item;
		}

		return $items;
	}

	/** @return array<string, mixed>|null */
	public function language( string $code ): ?array {
		if ( 1 !== preg_match( '/^[a-z]{2}$/D', $code ) ) {
			return null;
		}
		$all = $this->languages( ! current_user_can( 'manage_options' ) );

		return $all[ $code ] ?? null;
	}

	public function current_language(): string {
		return $this->context->current()->code ?? $this->default_language();
	}

	public function default_language(): string {
		$default = $this->languages->default();

		return null === $default ? '' : $default->code;
	}

	public function language_home_url( string $code ): string {
		$language = $this->language( $code );

		return null === $language ? '' : (string) $language['home_url'];
	}

	public function post_language( int $post_id ): string {
		$post_type = 0 < $post_id ? get_post_type( $post_id ) : false;
		if ( ! is_string( $post_type ) || ! $this->modes->is_linked_post_type( $post_type ) ) {
			return '';
		}
		return $this->post_languages->language( $post_id );
	}

	public function term_language( int $term_id ): string {
		if ( 1 > $term_id ) {
			return '';
		}
		$term = get_term( $term_id );
		if ( ! $term instanceof WP_Term || ! $this->modes->is_linked_taxonomy( $term->taxonomy ) ) {
			return '';
		}
		return $this->term_languages->language( $term_id );
	}

	public function comment_language( int $comment_id ): string {
		$comment   = 0 < $comment_id ? get_comment( $comment_id ) : null;
		$post_type = null !== $comment ? get_post_type( (int) $comment->comment_post_ID ) : false;
		if ( ! is_string( $post_type ) || ! $this->modes->is_linked_post_type( $post_type ) ) {
			return '';
		}

		return $this->comment_languages->language( $comment_id );
	}

	public function post_type_mode( string $post_type ): string {
		$mode = '' === $post_type || ! post_type_exists( $post_type ) ? null : $this->modes->post_mode( $post_type );

		return null === $mode ? 'off' : $mode->value;
	}

	public function taxonomy_mode( string $taxonomy ): string {
		$mode = '' === $taxonomy || ! taxonomy_exists( $taxonomy ) ? null : $this->modes->taxonomy_mode( $taxonomy );

		return null === $mode ? 'off' : $mode->value;
	}

	/**
	 * Return one visible post's raw block content projected for an active language.
	 */
	public function projected_post_content( int $post_id, ?string $language = null ): string {
		if ( isset( $this->projecting_post_content[ $post_id ] ) ) {
			return '';
		}

		$this->projecting_post_content[ $post_id ] = true;
		try {
			return $this->projected_post_content_once( $post_id, $language );
		} catch ( \Throwable ) {
			return '';
		} finally {
			unset( $this->projecting_post_content[ $post_id ] );
		}
	}

	private function projected_post_content_once( int $post_id, ?string $language ): string {
		$post = 0 < $post_id ? get_post( $post_id ) : null;
		if ( ! $post instanceof WP_Post || ! post_type_exists( $post->post_type ) ) {
			return '';
		}

		$mode       = $this->modes->post_mode( $post->post_type );
		$language ??= $this->context->current()->code ?? $this->default_language();
		$record     = 1 === preg_match( '/^[a-z]{2}$/D', $language ) ? $this->languages->get( $language ) : null;
		if ( null === $record || ! $record->active ) {
			return '';
		}

		$visible = null === $mode
		? $this->visibility->post_is_public_resource( $post_id )
		: $this->visibility->post_is_visible( $post_id );

		/**
		 * Filters whether a published non-public reusable post may expose projected raw content.
		 *
		 * A consumer grant beyond the default policy is honored only for published integrated
		 * or off-mode records. Linked-object language visibility remains provider-owned.
		 *
		 * @param bool    $visible  Default edit-or-public visibility decision.
		 * @param WP_Post $post     Exact post object being read.
		 * @param int     $post_id  Exact post ID being read.
		 * @param string  $language Validated active projection language.
		 */
		$authorized = apply_filters( 'pwmlang_can_read_projected_post_content', $visible, $post, $post_id, $language );
		if ( true !== $authorized ) {
			return '';
		}
		if (
			! $visible
			&& ( 'publish' !== $post->post_status || $this->modes->is_linked_post_type( $post->post_type ) )
		) {
			return '';
		}

		if ( null === $mode || ! $this->modes->is_integrated_post_type( $post->post_type ) ) {
			return $post->post_content;
		}

		$default   = $this->languages->default();
		$projected = $this->context->with_language(
			$language,
			fn(): string => $this->integrated_parser->resolve(
				$post->post_content,
				$language,
				null === $default ? '' : $default->code,
				array_keys( $this->languages->all() )
			)
		);

		return $projected;
	}

	/** @return array<string, int> */
	public function post_translations( int $post_id ): array {
		$post = get_post( $post_id );

		return $post instanceof \WP_Post
		&& $this->modes->is_linked_post_type( $post->post_type )
		&& $this->visibility->post_is_visible( $post_id )
		? $this->visibility->public_post_ids( $this->translation_groups->post_translations( $post_id ) )
		: array();
	}

	/**
	 * Return the exact editable post translation group for privileged repair work.
	 *
	 * @return array<string, int>
	 */
	public function authoritative_post_translations( int $post_id ): array {
		try {
			return $this->authoritative_post_translations_once( $post_id );
		} catch ( \Throwable ) {
			return array();
		}
	}

	/** @return array<string, int> */
	private function authoritative_post_translations_once( int $post_id ): array {
		if ( 1 > $post_id || ! current_user_can( 'manage_options' ) ) {
			return array();
		}

		$post = get_post( $post_id );
		if (
			! $post instanceof WP_Post
			|| 'trash' === $post->post_status
			|| ! post_type_exists( $post->post_type )
			|| ! $this->modes->is_linked_post_type( $post->post_type )
		) {
			return array();
		}

		$map = $this->translation_groups->post_translations( $post_id );
		if ( array() === $map || ! $this->visibility->can_edit_post_group( $post_id, $map ) ) {
			return array();
		}

		_prime_post_caches( array_values( $map ), false, false );
		foreach ( $map as $language => $member_id ) {
			$member = get_post( $member_id );
			if (
				! $member instanceof WP_Post
				|| 'trash' === $member->post_status
				|| $post->post_type !== $member->post_type
				|| $language !== $this->visibility->post_language( $member_id )
			) {
				return array();
			}
		}

		return $map;
	}

	/** @return array<string, int> */
	public function term_translations( int $term_id, string $taxonomy ): array {
		$term = get_term( $term_id, $taxonomy );
		if (
			! $term instanceof WP_Term
			|| ! $this->modes->is_linked_taxonomy( $term->taxonomy )
			|| ! $this->visibility->term_is_visible( (int) $term->term_taxonomy_id )
		) {
			return array();
		}

		return $this->visibility->public_term_ids(
			$this->translation_groups->term_translations( (int) $term->term_taxonomy_id ),
			$taxonomy
		);
	}

	public function set_post_language( int $post_id, string $language ): bool|WP_Error {
		if ( $this->visibility->post_is_integrated( $post_id ) ) {
			return $this->mode_error();
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return new WP_Error( 'pwmlang_forbidden', __( 'You are not allowed to edit this post.', 'presswow-multilanguage' ), array( 'status' => 403 ) );
		}
		try {
			$this->post_changer->change( $post_id, $language );
		} catch ( \Throwable $error ) {
			return $this->normalize_mutation_error( Post_Language_Change_Error_Mapper::map( $error ) );
		}

		return true;
	}

	public function set_term_language( int $term_id, string $taxonomy, string $language ): bool|WP_Error {
		$term = get_term( $term_id, $taxonomy );
		if ( $term instanceof WP_Term && $this->visibility->term_is_integrated( (int) $term->term_taxonomy_id ) ) {
			return $this->mode_error();
		}
		if (
			! $term instanceof WP_Term
			|| ! current_user_can( 'edit_term', $term_id )
			|| ! $this->visibility->can_edit_term_group(
				(int) $term->term_taxonomy_id,
				$this->term_translations->get_map( (int) $term->term_taxonomy_id )->translations()
			)
		) {
			return new WP_Error( 'pwmlang_forbidden', __( 'You are not allowed to edit this term.', 'presswow-multilanguage' ), array( 'status' => 403 ) );
		}
		$result = $this->term_mutations->change_language( (int) $term->term_taxonomy_id, $language );

		return $result instanceof WP_Error ? $this->normalize_mutation_error( $result ) : true;
	}

	public function exact_post_url( int $post_id ): string {
		return $this->visibility->post_is_visible( $post_id ) ? $this->links->exact_post_url( $post_id ) : '';
	}

	public function exact_term_url( int $term_id, string $taxonomy ): string {
		$term = get_term( $term_id, $taxonomy );

		return $term instanceof WP_Term && $this->visibility->term_is_visible( (int) $term->term_taxonomy_id )
		? $this->links->exact_term_url( $term, $taxonomy )
		: '';
	}

	/** @return array<string, string> */
	public function hreflang_entries( int $post_id = 0 ): array {
		$post_id = 0 < $post_id ? $post_id : (int) get_queried_object_id();

		return $this->hreflang->post_entries( $post_id, false );
	}

	public function canonical_url(): string {
		return $this->canonical->url();
	}

	/** @return array<string, int> */
	public function nav_menu_locations( ?string $language = null ): array {
		return $this->nav_menus?->get_locations( $language ) ?? array();
	}

	public function set_nav_menu_location( string $location, int $menu_id, string $language ): bool {
		if ( null === $this->nav_menus || ! current_user_can( 'edit_theme_options' ) ) {
			return false;
		}

		return $this->nav_menus->set_location( $location, $menu_id, $language );
	}

	public function with_language( string $language, callable $callback ): mixed {
		$record = 1 === preg_match( '/^[a-z]{2}$/D', $language ) ? $this->languages->get( $language ) : null;
		if ( null === $record || ! $record->active ) {
			return null;
		}

		return $this->context->with_language( $language, $callback );
	}

	public function with_all_languages( callable $callback ): mixed {
		if ( ! $this->editor_access->allowed() ) {
			return null;
		}

		return $this->context->with_all_languages( $callback );
	}

	private function normalize_mutation_error( WP_Error $error ): WP_Error {
		return ( new Mutation_Error_Normalizer() )->normalize( $error );
	}

	private function mode_error(): WP_Error {
		return new WP_Error(
			'pwmlang_invalid_content_mode',
			__( 'Language mutations are available only for linked content.', 'presswow-multilanguage' ),
			array( 'status' => 409 )
		);
	}
}
