<?php
/**
 * Post-list translation columns and actions.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Admin;

use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Database\Object_Language_Reader;
use PressWOW\MultiLanguage\Database\Translation_Group_Read_Model;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use WP_Post;
use WP_Query;
use WP_Screen;

class Post_List implements Hookable {

	/** @var array<int, array<string, int>> */
	private array $maps           = array();
	private bool $list_prefetched = false;

	public function __construct( private Language_Catalog $languages, private Content_Mode_Registry $types, private Object_Language_Reader $post_languages, private Translation_Group_Read_Model $translations, private Language_Availability $availability, private Post_Translation_Creation_Action $creation ) {}

	public function register_hooks(): void {
		foreach ( array( array( 'posts', 'post' ), array( 'pages', 'page' ) ) as [ $plural, $singular ] ) {
			add_filter( "manage_{$plural}_columns", array( $this, 'columns' ) );
			add_action( "manage_{$plural}_custom_column", array( $this, 'render_column' ), 10, 2 );
			add_filter( "{$singular}_row_actions", array( $this, 'row_actions' ), 10, 2 );
		}
		add_action( 'current_screen', array( $this, 'register_screen_hooks' ) );
		add_action( 'admin_post_pwmlang_create_post_translation', array( $this->creation, 'handle' ) );
	}

	public function register_screen_hooks( mixed $screen ): void {
		$post_type = $screen instanceof WP_Screen ? sanitize_key( (string) $screen->post_type ) : '';
		if ( $screen instanceof WP_Screen && '' !== $post_type && $this->types->is_linked_post_type( $post_type ) ) {
			if ( in_array( $screen->base, array( 'edit', 'upload' ), true ) ) {
				add_filter( 'the_posts', array( $this, 'prefetch' ), 20, 2 );
			}
			if ( ! in_array( $post_type, array( 'post', 'page', 'attachment' ), true ) ) {
				add_filter( "manage_{$post_type}_posts_columns", array( $this, 'columns' ) );
			}
		}
	}

	public function columns( mixed $columns ): mixed {
		$post_type = (string) ( List_Table_Support::screen()->post_type ?? '' );
		return is_array( $columns ) && ( '' === $post_type || $this->types->is_linked_post_type( $post_type ) ) ? List_Table_Support::columns( $columns, $this->languages->all( true ) ) : $columns;
	}

	public function prefetch( mixed $posts, mixed $query = null ): mixed {
		$screen = List_Table_Support::screen();
		if ( is_array( $posts ) && is_admin() && ( ! $query instanceof WP_Query || $query->is_main_query() ) && ( null === $screen || List_Table_Support::is_linked_screen( $this->types, $screen, true, false ) ) ) {
			$ids = array();
			foreach ( $posts as $post ) {
				if ( $post instanceof WP_Post && $this->types->is_linked_post_type( $post->post_type ) && 0 < $post->ID ) {
					$ids[ $post->ID ] = $post->ID;
				}
			}
			if ( array() !== $ids ) {
				$this->load( $ids, true );
			}
		}
		return $posts;
	}

	public function render_column( mixed $column, mixed $post_id = 0 ): void {
		$record = is_numeric( $post_id ) ? List_Table_Support::column_language( $this->languages, $column, true ) : null;
		if ( null !== $record ) {
			$post_id = (int) $post_id;
			$this->ensure_loaded( $post_id );
			$target     = $this->maps[ $post_id ][ $record->code ] ?? null;
			$post       = null !== $target ? get_post( $target ) : null;
			$edit_url   = $post instanceof WP_Post && 'trash' !== $post->post_status && current_user_can( 'edit_post', $target ) ? get_edit_post_link( $target, 'raw' ) : null;
			$create_url = null === $target && $this->creation->can_create( $post_id ) ? $this->creation->url( $post_id, $record->code ) : null;
			echo List_Table_Support::translation_cell( null !== $target, $edit_url, $record->name, $create_url ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside List_Table_Support.
		}
	}

	public function row_actions( mixed $actions, mixed $post = null ): mixed {
		if ( is_array( $actions ) && $post instanceof WP_Post && $this->types->is_linked_post_type( $post->post_type ) && $this->creation->can_create( $post->ID ) ) {
			$this->ensure_loaded( $post->ID );
			return List_Table_Support::row_create_actions( $actions, $this->languages->all( true ), $this->maps[ $post->ID ] ?? array(), fn( string $code ): string => $this->creation->url( $post->ID, $code ) );
		}
		return $actions;
	}

	/** @param array<int, int> $object_ids */
	private function load( array $object_ids, bool $from_list = false ): void {
		$this->list_prefetched = $this->list_prefetched || $from_list;
		$ids                   = array_values( $object_ids );
		$this->maps            = array_replace( $this->maps, List_Table_Support::build_maps( $object_ids, $this->translations->post_translation_maps( $ids ), $this->post_languages->languages( $ids ), $this->availability ) );
	}

	private function ensure_loaded( int $post_id ): void {
		if ( ! $this->list_prefetched ) {
			$this->prefetch( List_Table_Support::current_list_items() );
		}
		if ( 0 < $post_id && ! array_key_exists( $post_id, $this->maps ) ) {
			$this->load( array( $post_id => $post_id ) );
		}
	}
}
