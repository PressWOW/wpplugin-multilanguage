<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Integration;

use PressWOW\MultiLanguage\Content\Content_Editor_Access;
use PressWOW\MultiLanguage\Content\Post_Language_Changer;
use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Database\Object_Language_Reader;
use PressWOW\MultiLanguage\Database\Translation_Group_Read_Model;
use PressWOW\MultiLanguage\Languages\Flag_Registry;
use PressWOW\MultiLanguage\Languages\Language;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Menus\Nav_Menu_Locations;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Modes\Integrated\Language_Tag_Parser;
use PressWOW\MultiLanguage\Routing\Canonical;
use PressWOW\MultiLanguage\Routing\Hreflang;
use PressWOW\MultiLanguage\Routing\Link_Resolver;
use PressWOW\MultiLanguage\Terms\Term_Translation_Mutation_Commands;
use PressWOW\MultiLanguage\Translations\Term_Translations;
use Throwable;
use WP_Error;
use WP_Post;
use WP_Term;

final class Public_API {

	/** @var array<int, true> */
	private array $projecting_post_content         = array();
	private ?Mutation_Error_Normalizer $normalizer = null;

	public function __construct( private Language_Catalog $languages, private Scoped_Context $context, private Link_Resolver $links, private Translation_Visibility_Policy $visibility, private Hreflang $hreflang, private Translation_Group_Read_Model $translation_groups, private Term_Translations $term_translations, private Post_Language_Changer $post_changer, private Term_Translation_Mutation_Commands $term_mutations, private Canonical $canonical, private Content_Editor_Access $editor_access, private Content_Mode_Registry $modes, private Object_Language_Reader $post_languages, private Object_Language_Reader $term_languages, private Object_Language_Reader $comment_languages, private Language_Tag_Parser $integrated_parser, private ?Nav_Menu_Locations $nav_menus = null, private ?Flag_Registry $flags = null ) {}

	/** @return array<string, array<string, mixed>> */
	public function languages( bool $active_only = true ): array {
		$default = $this->default_language();
		return array_map( fn( Language $lang ): array => $this->format_language( $lang, $default ), $this->languages->all( $active_only || ! current_user_can( 'manage_options' ) ) );
	}

	/** @return array<string, mixed>|null */
	public function language( string $code ): ?array {
		$record = $this->resolve_language( $code, ! current_user_can( 'manage_options' ) );
		return null === $record ? null : $this->format_language( $record, $this->default_language() );
	}

	public function current_language(): string {
		return $this->context->current()->code ?? $this->default_language();
	}

	public function default_language(): string {
		return $this->languages->default()->code ?? '';
	}

	public function language_home_url( string $code ): string {
		return (string) ( $this->language( $code )['home_url'] ?? '' );
	}

	public function post_language( int $post_id ): string {
		return 0 < $post_id && $this->modes->is_linked_post_type( (string) get_post_type( $post_id ) ) ? $this->post_languages->language( $post_id ) : '';
	}

	public function term_language( int $term_id ): string {
		$term = 0 < $term_id ? get_term( $term_id ) : null;
		return $term instanceof WP_Term && $this->modes->is_linked_taxonomy( $term->taxonomy ) ? $this->term_languages->language( $term_id ) : '';
	}

	public function comment_language( int $comment_id ): string {
		$comment = 0 < $comment_id ? get_comment( $comment_id ) : null;
		return null !== $comment && $this->modes->is_linked_post_type( (string) get_post_type( (int) $comment->comment_post_ID ) ) ? $this->comment_languages->language( $comment_id ) : '';
	}

	public function post_type_mode( string $post_type ): string {
		return '' !== $post_type && post_type_exists( $post_type ) ? ( $this->modes->post_mode( $post_type )->value ?? 'off' ) : 'off';
	}

	public function taxonomy_mode( string $taxonomy ): string {
		return '' !== $taxonomy && taxonomy_exists( $taxonomy ) ? ( $this->modes->taxonomy_mode( $taxonomy )->value ?? 'off' ) : 'off';
	}

	public function projected_post_content( int $post_id, ?string $language = null ): string {
		if ( isset( $this->projecting_post_content[ $post_id ] ) ) {
			return '';
		}
		$this->projecting_post_content[ $post_id ] = true;
		try {
			$post       = 0 < $post_id ? get_post( $post_id ) : null;
			$language ??= $this->current_language();
			if ( ! $post instanceof WP_Post || ! post_type_exists( $post->post_type ) || null === $this->resolve_language( $language ) ) {
				return '';
			}
			$mode    = $this->modes->post_mode( $post->post_type );
			$visible = null === $mode ? $this->visibility->post_is_public_resource( $post_id ) : $this->visibility->post_is_visible( $post_id );
			if ( true !== apply_filters( 'pwmlang_can_read_projected_post_content', $visible, $post, $post_id, $language ) || ( ! $visible && ( 'publish' !== $post->post_status || $this->modes->is_linked_post_type( $post->post_type ) ) ) ) {
				return '';
			}
			return null !== $mode && $this->modes->is_integrated_post_type( $post->post_type ) ? $this->context->with_language( $language, fn(): string => $this->integrated_parser->resolve( $post->post_content, $language, $this->default_language(), array_keys( $this->languages->all() ) ) ) : $post->post_content;
		} catch ( Throwable ) {
			return '';
		} finally {
			unset( $this->projecting_post_content[ $post_id ] );
		}
	}

	/** @return array<string, int> */
	public function post_translations( int $post_id ): array {
		$post = get_post( $post_id );
		return $post instanceof WP_Post && $this->modes->is_linked_post_type( $post->post_type ) && $this->visibility->post_is_visible( $post_id ) ? $this->visibility->public_post_ids( $this->translation_groups->post_translations( $post_id ) ) : array();
	}

	/** @return array<string, int> */
	public function authoritative_post_translations( int $post_id ): array {
		try {
			$post = 0 < $post_id && current_user_can( 'manage_options' ) ? get_post( $post_id ) : null;
			$map  = $post instanceof WP_Post && 'trash' !== $post->post_status && post_type_exists( $post->post_type ) && $this->modes->is_linked_post_type( $post->post_type ) ? $this->translation_groups->post_translations( $post_id ) : array();
			if ( array() === $map || ! $this->visibility->can_edit_post_group( $post_id, $map ) ) {
				return array();
			}
			_prime_post_caches( array_values( $map ), false, false );
			foreach ( $map as $language => $member_id ) {
				$member = get_post( $member_id );
				if ( ! $member instanceof WP_Post || 'trash' === $member->post_status || $post->post_type !== $member->post_type || $language !== $this->visibility->post_language( $member_id ) ) {
					return array();
				}
			}
			return $map;
		} catch ( Throwable ) {
			return array();
		}
	}

	/** @return array<string, int> */
	public function term_translations( int $term_id, string $taxonomy ): array {
		$term = get_term( $term_id, $taxonomy );
		return $term instanceof WP_Term && $this->modes->is_linked_taxonomy( $term->taxonomy ) && $this->visibility->term_is_visible( (int) $term->term_taxonomy_id ) ? $this->visibility->public_term_ids( $this->translation_groups->term_translations( (int) $term->term_taxonomy_id ), $taxonomy ) : array();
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
			return true;
		} catch ( Throwable $error ) {
			return ( $this->normalizer ??= new Mutation_Error_Normalizer() )->normalize( Post_Language_Change_Error_Mapper::map( $error ) );
		}
	}

	public function set_term_language( int $term_id, string $taxonomy, string $language ): bool|WP_Error {
		$term = get_term( $term_id, $taxonomy );
		if ( $term instanceof WP_Term && $this->visibility->term_is_integrated( (int) $term->term_taxonomy_id ) ) {
			return $this->mode_error();
		}
		if ( ! $term instanceof WP_Term || ! current_user_can( 'edit_term', $term_id ) || ! $this->visibility->can_edit_term_group( (int) $term->term_taxonomy_id, $this->term_translations->get_map( (int) $term->term_taxonomy_id )->translations() ) ) {
			return new WP_Error( 'pwmlang_forbidden', __( 'You are not allowed to edit this term.', 'presswow-multilanguage' ), array( 'status' => 403 ) );
		}
		$result = $this->term_mutations->change_language( (int) $term->term_taxonomy_id, $language );
		return $result instanceof WP_Error ? ( $this->normalizer ??= new Mutation_Error_Normalizer() )->normalize( $result ) : true;
	}

	public function exact_post_url( int $post_id ): string {
		return $this->visibility->post_is_visible( $post_id ) ? $this->links->exact_post_url( $post_id ) : '';
	}

	public function exact_term_url( int $term_id, string $taxonomy ): string {
		$term = get_term( $term_id, $taxonomy );
		return $term instanceof WP_Term && $this->visibility->term_is_visible( (int) $term->term_taxonomy_id ) ? $this->links->exact_term_url( $term, $taxonomy ) : '';
	}

	/** @return array<string, string> */
	public function hreflang_entries( int $post_id = 0 ): array {
		return $this->hreflang->post_entries( 0 < $post_id ? $post_id : (int) get_queried_object_id(), false );
	}

	public function canonical_url(): string {
		return $this->canonical->url();
	}

	/** @return array<string, int> */
	public function nav_menu_locations( ?string $language = null ): array {
		return $this->nav_menus?->get_locations( $language ) ?? array();
	}

	public function set_nav_menu_location( string $location, int $menu_id, string $language ): bool {
		return null !== $this->nav_menus && current_user_can( 'edit_theme_options' ) && $this->nav_menus->set_location( $location, $menu_id, $language );
	}

	public function with_language( string $language, callable $callback ): mixed {
		return null !== $this->resolve_language( $language ) ? $this->context->with_language( $language, $callback ) : null;
	}

	public function with_all_languages( callable $callback ): mixed {
		return $this->editor_access->allowed() ? $this->context->with_all_languages( $callback ) : null;
	}

	private function resolve_language( string $code, bool $active_only = true ): ?Language {
		$record = 1 === preg_match( '/^[a-z]{2}$/D', $code ) ? $this->languages->get( $code ) : null;
		return null !== $record && ( $record->active || ! $active_only ) ? $record : null;
	}

	/** @return array<string, mixed> */
	private function format_language( Language $language, string $default_code ): array {
		$item             = $language->to_array();
		$item['flag_url'] = ( $this->flags ??= new Flag_Registry() )->path( $language->flag );
		$item['home_url'] = $this->context->with_language( $language->code, fn(): string => $this->links->contextual_url( home_url( '/' ) ) );
		$item['default']  = '' !== $default_code && $default_code === $language->code;
		return $item;
	}

	private function mode_error(): WP_Error {
		return new WP_Error( 'pwmlang_invalid_content_mode', __( 'Language mutations are available only for linked content.', 'presswow-multilanguage' ), array( 'status' => 409 ) );
	}
}
