<?php
/**
 * Post-list translation columns and actions.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Admin;

use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Database\Post_Language_Reader;
use PressWOW\MultiLanguage\Database\Translation_Group_Read_Model;
use PressWOW\MultiLanguage\Integration\Translation_Member_State;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use WP_Post;

/**
 * Uses a bounded query count for memberships and complete sibling object caches.
 */
class Post_List implements Hookable {

	/** @var array<int, array<string, int>> */
	private array $maps = array();

	private bool $list_prefetched = false;

	public function __construct(
		private Language_Catalog $languages,
		private Content_Mode_Registry $types,
		private Post_Language_Reader $post_languages,
		private Translation_Group_Read_Model $translations,
		private Language_Availability $availability,
		private Post_Translation_Creation_Action $creation
	) {}

	public function register_hooks(): void {
		add_filter( 'manage_posts_columns', array( $this, 'columns' ) );
		add_filter( 'manage_pages_columns', array( $this, 'columns' ) );
		add_action( 'manage_posts_custom_column', array( $this, 'render_column' ), 10, 2 );
		add_action( 'manage_pages_custom_column', array( $this, 'render_column' ), 10, 2 );
		add_filter( 'post_row_actions', array( $this, 'row_actions' ), 10, 2 );
		add_filter( 'page_row_actions', array( $this, 'row_actions' ), 10, 2 );
		add_action( 'current_screen', array( $this, 'register_screen_hooks' ) );
		add_action( 'admin_post_pwmlang_create_post_translation', array( $this->creation, 'handle' ) );
	}

	public function register_screen_hooks( mixed $screen ): void {
		if ( ! $screen instanceof \WP_Screen ) {
			return;
		}
		$post_type = sanitize_key( (string) $screen->post_type );
		if ( '' === $post_type || ! $this->type_enabled( $post_type ) ) {
			return;
		}
		if ( in_array( $screen->base, array( 'edit', 'upload' ), true ) ) {
			add_filter( 'the_posts', array( $this, 'prefetch' ), 20, 2 );
		}
		if ( in_array( $post_type, array( 'post', 'page', 'attachment' ), true ) ) {
			return;
		}
		add_filter( 'manage_' . $post_type . '_posts_columns', array( $this, 'columns' ) );
	}

	public function columns( mixed $columns ): mixed {
		if ( ! is_array( $columns ) ) {
			return $columns;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen instanceof \WP_Screen && '' !== (string) $screen->post_type && ! $this->type_enabled( (string) $screen->post_type ) ) {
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

	public function prefetch( mixed $posts, mixed $_query = null ): mixed {
		if (
			! is_array( $posts )
			|| ! is_admin()
			|| ( $_query instanceof \WP_Query && ! $_query->is_main_query() )
			|| ! $this->is_current_list_screen()
		) {
			return $posts;
		}
		$ids = array_values(
			array_filter(
				array_map( fn( mixed $post ): int => $post instanceof WP_Post && $this->type_enabled( $post->post_type ) ? $post->ID : 0, $posts )
			)
		);
		if ( array() === $ids ) {
			return $posts;
		}
		$this->list_prefetched = true;
		$this->maps            = array_replace( $this->maps, $this->prepare_maps( $ids ) );

		return $posts;
	}

	/**
	 * Prepare canonical translation maps and prime sibling caches for displayed posts.
	 *
	 * @param array<int, int> $post_ids Displayed post IDs.
	 * @return array<int, array<string, int>> Translation maps keyed by displayed post ID.
	 */
	private function prepare_maps( array $post_ids ): array {
		$post_ids = array_values( array_unique( array_filter( array_map( 'intval', $post_ids ), static fn( int $id ): bool => 0 < $id ) ) );
		$maps     = $this->translations->post_translation_maps( $post_ids );
		foreach ( $this->post_languages->languages( $post_ids ) as $post_id => $language ) {
			if ( '' === $language ) {
				continue;
			}
			$canonical                      = $this->availability->canonical_code( $language );
			$maps[ $post_id ][ $canonical ] = $post_id;
			$maps[ $post_id ]               = $this->availability->canonicalize_map( $maps[ $post_id ] );
		}
		$member_ids = array_values(
			array_unique(
				array_merge( ...array_map( 'array_values', array_values( $maps ) ) )
			)
		);
		if ( array() !== $member_ids ) {
			_prime_post_caches( $member_ids, false, false );
		}

		return $maps;
	}

	public function render_column( mixed $column, mixed $post_id = 0 ): void {
		if ( ! is_string( $column ) || ! is_numeric( $post_id ) || ! str_starts_with( $column, 'pwmlang_' ) ) {
			return;
		}
		$post_id  = (int) $post_id;
		$language = substr( $column, 8 );
		$record   = $this->languages->get( $language );
		if ( null === $record || ! $record->active ) {
			return;
		}
		$this->ensure_list_prefetched();
		$target = $this->maps[ $post_id ][ $language ] ?? null;
		if ( null !== $target ) {
			$post  = get_post( $target );
			$state = Translation_Member_State::project(
				$post instanceof WP_Post,
				$post instanceof WP_Post && 'trash' === $post->post_status,
				$post instanceof WP_Post && current_user_can( 'edit_post', $target ),
				$post instanceof WP_Post && current_user_can( 'read_post', $target )
			);
			if ( Translation_Member_State::ACTIVE_EDITABLE !== $state ) {
				$this->render_unavailable( $record->name );
				return;
			}
			$edit_url = get_edit_post_link( $target, 'raw' );
			if ( null === $edit_url ) {
				$this->render_unavailable( $record->name );
				return;
			}
			printf(
				'<a class="pwmlang-list-action pwmlang-list-action--edit" href="%1$s" aria-label="%2$s">%3$s</a>',
				esc_url( $edit_url ),
				/* translators: %s: Language name. */
				esc_attr( sprintf( __( 'Edit %s translation', 'presswow-multilanguage' ), $record->name ) ),
				esc_html__( 'Edit', 'presswow-multilanguage' )
			);
			return;
		}
		if ( $this->creation->can_create( $post_id ) ) {
			printf(
				'<a class="pwmlang-list-action pwmlang-list-action--create" href="%1$s" aria-label="%2$s">%3$s</a>',
				esc_url( $this->creation->url( $post_id, $language ) ),
				/* translators: %s: Language name. */
				esc_attr( sprintf( __( 'Create %s translation', 'presswow-multilanguage' ), $record->name ) ),
				esc_html__( 'Create', 'presswow-multilanguage' )
			);
		}
	}

	public function row_actions( mixed $actions, mixed $post = null ): mixed {
		if ( ! is_array( $actions ) || ! $post instanceof WP_Post || ! $this->type_enabled( $post->post_type ) || ! $this->creation->can_create( $post->ID ) ) {
			return $actions;
		}
		$this->ensure_list_prefetched();
		foreach ( $this->languages->all( true ) as $language ) {
			if ( ( $this->maps[ $post->ID ][ $language->code ] ?? null ) === null ) {
				$actions[ 'pwmlang_create_' . $language->code ] = sprintf(
					'<a href="%1$s">%2$s</a>',
					esc_url( $this->creation->url( $post->ID, $language->code ) ),
					/* translators: %s: Language name. */
					esc_html( sprintf( __( 'Create %s translation', 'presswow-multilanguage' ), $language->name ) )
				);
			}
		}

		return $actions;
	}

	private function type_enabled( string $post_type ): bool {
		return $this->types->is_linked_post_type( $post_type );
	}

	private function render_unavailable( string $language_name ): void {
		printf(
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
		$items = is_object( $wp_list_table ) && isset( $wp_list_table->items ) && is_array( $wp_list_table->items )
		? $wp_list_table->items
		: array();
		$this->prefetch( $items );
	}

	private function is_current_list_screen(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen instanceof \WP_Screen ) {
			return true;
		}
		if ( ! in_array( $screen->base, array( 'edit', 'upload' ), true ) ) {
			return false;
		}
		$post_type = '' === (string) $screen->post_type ? 'attachment' : (string) $screen->post_type;

		return $this->type_enabled( $post_type );
	}
}
