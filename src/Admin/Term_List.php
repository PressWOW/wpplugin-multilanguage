<?php
/**
 * Term-list translation columns and actions.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Admin;

use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Database\Term_Language_Reader;
use PressWOW\MultiLanguage\Database\Translation_Group_Read_Model;
use PressWOW\MultiLanguage\Integration\Translation_Member_State;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use WP_Error;
use WP_Term;

final class Term_List implements Hookable {

	/** @var array<int, array<string, int>> Term IDs by term-taxonomy ID and language. */
	private array $maps = array();

	private bool $list_prefetched = false;

	public function __construct(
		private Language_Catalog $languages,
		private Content_Mode_Registry $types,
		private Term_Language_Reader $term_languages,
		private Translation_Group_Read_Model $translations,
		private Language_Availability $availability,
		private Term_Translation_Creation_Action $creation
	) {}

	public function register_hooks(): void {
		add_action( 'current_screen', array( $this, 'register_screen_hooks' ) );
		add_action( 'admin_post_pwmlang_create_term_translation', array( $this->creation, 'handle' ) );
	}

	public function register_screen_hooks( mixed $screen ): void {
		if ( ! $screen instanceof \WP_Screen ) {
			return;
		}
		$taxonomy = sanitize_key( (string) $screen->taxonomy );
		if ( '' === $taxonomy || ! $this->types->is_linked_taxonomy( $taxonomy ) ) {
			return;
		}
		add_filter( 'manage_edit-' . $taxonomy . '_columns', array( $this, 'columns' ) );
		add_filter( 'manage_' . $taxonomy . '_custom_column', array( $this, 'render_column' ), 10, 3 );
		add_filter( $taxonomy . '_row_actions', array( $this, 'row_actions' ), 10, 2 );
	}

	public function columns( mixed $columns ): mixed {
		if ( ! is_array( $columns ) ) {
			return $columns;
		}
		foreach ( $this->languages->all( true ) as $language ) {
			$columns[ 'pwmlang_' . $language->code ] = sprintf(
				/* translators: %s: Language name. */
				__( '%s translation', 'presswow-multilanguage' ),
				$language->native_name
			);
		}

		return $columns;
	}

	public function prefetch( mixed $terms, mixed $taxonomies = array(), mixed $args = array(), mixed $query = null ): mixed {
		unset( $args );
		if (
			! is_array( $terms )
			|| ! is_admin()
			|| null !== $query
			|| ! $this->is_current_list_screen( is_array( $taxonomies ) ? $taxonomies : ( is_string( $taxonomies ) && '' !== $taxonomies ? array( $taxonomies ) : array() ) )
		) {
			return $terms;
		}
		$ids = array();
		foreach ( $terms as $term ) {
			if ( ! $term instanceof WP_Term ) {
				return $terms;
			}
			$ids[ $term->term_taxonomy_id ] = $term->term_id;
		}
		$ids = array_filter( $ids );
		if ( array() === $ids ) {
			return $terms;
		}
		$this->list_prefetched = true;
		$this->maps            = array_replace( $this->maps, $this->prepare_maps( $ids ) );

		return $terms;
	}

	/**
	 * Prepare canonical public-term maps and prime sibling caches for displayed terms.
	 *
	 * @param array<int, int> $term_ids Public term IDs keyed by term-taxonomy ID.
	 * @return array<int, array<string, int>> Public term maps keyed by term-taxonomy ID.
	 */
	private function prepare_maps( array $term_ids ): array {
		$term_ids  = array_filter( $term_ids, static fn( int $term_id, int $taxonomy_id ): bool => 0 < $term_id && 0 < $taxonomy_id, ARRAY_FILTER_USE_BOTH );
		$maps      = $this->translations->term_translation_maps( array_keys( $term_ids ) );
		$languages = $this->term_languages->languages( array_values( $term_ids ) );
		foreach ( $term_ids as $taxonomy_id => $term_id ) {
			$language = $languages[ $term_id ] ?? '';
			if ( '' === $language ) {
				continue;
			}
			$canonical                          = $this->availability->canonical_code( $language );
			$maps[ $taxonomy_id ][ $canonical ] = $term_id;
			$maps[ $taxonomy_id ]               = $this->availability->canonicalize_map( $maps[ $taxonomy_id ] );
		}
		$member_ids = array_values(
			array_unique(
				array_merge( ...array_map( 'array_values', array_values( $maps ) ) )
			)
		);
		if ( array() !== $member_ids ) {
			_prime_term_caches( $member_ids, false );
		}

		return $maps;
	}

	public function render_column( mixed $content, mixed $column = '', mixed $term_id = 0 ): mixed {
		if ( ! is_string( $column ) || ! is_numeric( $term_id ) || ! str_starts_with( $column, 'pwmlang_' ) ) {
			return $content;
		}
		$term_id = (int) $term_id;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list-screen taxonomy.
		$raw_taxonomy = $_GET['taxonomy'] ?? null;
		$taxonomy     = is_string( $raw_taxonomy ) ? sanitize_key( wp_unslash( $raw_taxonomy ) ) : '';
		if ( '' === $taxonomy ) {
			return $content;
		}
		$term = get_term( $term_id, $taxonomy );
		if ( ! $term instanceof WP_Term ) {
			return $content;
		}
		$taxonomy = $term->taxonomy;
		$language = substr( $column, 8 );
		$record   = $this->languages->get( $language );
		if ( null === $record ) {
			return $content;
		}
		$this->ensure_list_prefetched();
		$target = $this->maps[ $term->term_taxonomy_id ][ $language ] ?? null;
		if ( null !== $target ) {
			$target_term = get_term( $target, $taxonomy );
			$state       = Translation_Member_State::project(
				$target_term instanceof WP_Term,
				false,
				$target_term instanceof WP_Term && $this->can_edit_terms( $taxonomy ),
				false
			);
			if ( Translation_Member_State::ACTIVE_EDITABLE !== $state ) {
				return $this->unavailable( $record->name );
			}
			$edit_url = get_edit_term_link( $target, $taxonomy );
			if ( null === $edit_url ) {
				return $this->unavailable( $record->name );
			}
			return sprintf(
				'<a class="pwmlang-list-action pwmlang-list-action--edit" href="%1$s" aria-label="%2$s">%3$s</a>',
				esc_url( $edit_url ),
				/* translators: %s: Language name. */
				esc_attr( sprintf( __( 'Edit %s translation', 'presswow-multilanguage' ), $record->name ) ),
				esc_html__( 'Edit', 'presswow-multilanguage' )
			);
		}
		if ( ! $this->creation->can_create( $taxonomy ) ) {
			return $content;
		}

		return sprintf(
			'<a class="pwmlang-list-action pwmlang-list-action--create" href="%1$s" aria-label="%2$s">%3$s</a>',
			esc_url( $this->creation->url( $term_id, $taxonomy, $language ) ),
			/* translators: %s: Language name. */
			esc_attr( sprintf( __( 'Create %s translation', 'presswow-multilanguage' ), $record->name ) ),
			esc_html__( 'Create', 'presswow-multilanguage' )
		);
	}

	public function row_actions( mixed $actions, mixed $term = null ): mixed {
		if ( ! is_array( $actions ) || ! $term instanceof WP_Term || ! $this->creation->can_create( $term->taxonomy ) ) {
			return $actions;
		}
		$this->ensure_list_prefetched();
		foreach ( $this->languages->all( true ) as $language ) {
			if ( null === ( $this->maps[ $term->term_taxonomy_id ][ $language->code ] ?? null ) ) {
				$actions[ 'pwmlang_create_' . $language->code ] = sprintf(
					'<a href="%1$s">%2$s</a>',
					esc_url( $this->creation->url( $term->term_id, $term->taxonomy, $language->code ) ),
					/* translators: %s: Language name. */
					esc_html( sprintf( __( 'Create %s translation', 'presswow-multilanguage' ), $language->name ) )
				);
			}
		}

		return $actions;
	}

	private function can_edit_terms( string $taxonomy ): bool {
		$object = get_taxonomy( $taxonomy );

		return false !== $object && current_user_can( $object->cap->edit_terms );
	}

	private function unavailable( string $language_name ): string {
		return sprintf(
			'<span class="pwmlang-list-action pwmlang-list-action--unavailable" aria-label="%1$s">%2$s</span>',
			/* translators: %s: Language name. */
			esc_attr( sprintf( __( '%s translation is unavailable', 'presswow-multilanguage' ), $language_name ) ),
			esc_html__( 'Unavailable', 'presswow-multilanguage' )
		);
	}

	private function ensure_list_prefetched(): void {
		if ( $this->list_prefetched ) {
			return;
		}
		global $wp_list_table;
		$items  = is_object( $wp_list_table ) && isset( $wp_list_table->items ) && is_array( $wp_list_table->items )
		? $wp_list_table->items
		: array();
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$this->prefetch( $items, array( $screen instanceof \WP_Screen ? (string) $screen->taxonomy : '' ), array(), null );
	}

	/** @param array<int, string> $taxonomies */
	private function is_current_list_screen( array $taxonomies ): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen instanceof \WP_Screen ) {
			return true;
		}
		$taxonomy = (string) $screen->taxonomy;

		return 'edit-tags' === $screen->base
		&& '' !== $taxonomy
		&& $this->types->is_linked_taxonomy( $taxonomy )
		&& ( array() === $taxonomies || in_array( $taxonomy, $taxonomies, true ) );
	}
}
