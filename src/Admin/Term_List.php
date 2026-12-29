<?php
/**
 * Term-list translation columns and actions.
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
use WP_Screen;
use WP_Term;

final class Term_List implements Hookable {

	/** @var array<int, array<string, int>> */
	private array $maps           = array();
	private bool $list_prefetched = false;

	public function __construct( private Language_Catalog $languages, private Content_Mode_Registry $types, private Object_Language_Reader $term_languages, private Translation_Group_Read_Model $translations, private Language_Availability $availability, private Term_Translation_Creation_Action $creation ) {}

	public function register_hooks(): void {
		add_action( 'current_screen', array( $this, 'register_screen_hooks' ) );
		add_action( 'admin_post_pwmlang_create_term_translation', array( $this->creation, 'handle' ) );
	}

	public function register_screen_hooks( mixed $screen ): void {
		$taxonomy = $screen instanceof WP_Screen ? sanitize_key( (string) $screen->taxonomy ) : '';
		if ( '' !== $taxonomy && $this->types->is_linked_taxonomy( $taxonomy ) ) {
			add_filter( "manage_edit-{$taxonomy}_columns", array( $this, 'columns' ) );
			add_filter( "manage_{$taxonomy}_custom_column", array( $this, 'render_column' ), 10, 3 );
			add_filter( "{$taxonomy}_row_actions", array( $this, 'row_actions' ), 10, 2 );
		}
	}

	public function columns( mixed $columns ): mixed {
		return is_array( $columns ) ? List_Table_Support::columns( $columns, $this->languages->all( true ) ) : $columns;
	}

	public function prefetch( mixed $terms, mixed $taxonomies = array(), mixed $args = array(), mixed $query = null ): mixed {
		$screen   = List_Table_Support::screen();
		$tax_list = is_array( $taxonomies ) ? $taxonomies : ( is_string( $taxonomies ) && '' !== $taxonomies ? array( $taxonomies ) : array() );
		if ( is_array( $terms ) && is_admin() && null === $query && ( null === $screen || ( List_Table_Support::is_linked_screen( $this->types, $screen, false, true ) && ( array() === $tax_list || in_array( (string) $screen->taxonomy, $tax_list, true ) ) ) ) ) {
			$ids = array();
			foreach ( $terms as $term ) {
				if ( ! $term instanceof WP_Term ) {
					return $terms;
				}
				if ( 0 < $term->term_id && 0 < $term->term_taxonomy_id ) {
					$ids[ $term->term_taxonomy_id ] = $term->term_id;
				}
			}
			if ( array() !== $ids ) {
				$this->list_prefetched = true;
				$this->load( $ids );
			}
		}
		return $terms;
	}

	public function render_column( mixed $content, mixed $column = '', mixed $term_id = 0 ): mixed {
		$record   = is_numeric( $term_id ) ? List_Table_Support::column_language( $this->languages, $column ) : null;
		$raw_tax  = $_REQUEST['taxonomy'] ?? null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list-screen or AJAX taxonomy identifier.
		$taxonomy = is_string( $raw_tax ) && '' !== $raw_tax ? sanitize_key( wp_unslash( $raw_tax ) ) : sanitize_key( (string) ( List_Table_Support::screen()->taxonomy ?? '' ) );
		$term     = null !== $record && '' !== $taxonomy ? get_term( (int) $term_id, $taxonomy ) : null;
		if ( null === $record || ! $term instanceof WP_Term ) {
			return $content;
		}
		$this->ensure_loaded( $term );
		$taxonomy   = $term->taxonomy;
		$target     = $this->maps[ $term->term_taxonomy_id ][ $record->code ] ?? null;
		$tax_obj    = get_taxonomy( $taxonomy );
		$edit_url   = null !== $target && get_term( $target, $taxonomy ) instanceof WP_Term && false !== $tax_obj && current_user_can( $tax_obj->cap->edit_terms ) ? get_edit_term_link( $target, $taxonomy ) : null;
		$create_url = null === $target && $this->creation->can_create( $taxonomy ) ? $this->creation->url( (int) $term_id, $taxonomy, $record->code ) : null;
		$cell       = List_Table_Support::translation_cell( null !== $target, $edit_url, $record->name, $create_url );
		return '' === $cell ? $content : $cell;
	}

	public function row_actions( mixed $actions, mixed $term = null ): mixed {
		if ( is_array( $actions ) && $term instanceof WP_Term && $this->creation->can_create( $term->taxonomy ) ) {
			$this->ensure_loaded( $term );
			return List_Table_Support::row_create_actions( $actions, $this->languages->all( true ), $this->maps[ $term->term_taxonomy_id ] ?? array(), fn( string $code ): string => $this->creation->url( $term->term_id, $term->taxonomy, $code ) );
		}
		return $actions;
	}

	/** @param array<int, int> $term_ids */
	private function load( array $term_ids ): void {
		$this->maps = array_replace( $this->maps, List_Table_Support::build_maps( $term_ids, $this->translations->term_translation_maps( array_keys( $term_ids ) ), $this->term_languages->languages( array_values( $term_ids ) ), $this->availability, true ) );
	}

	private function ensure_loaded( WP_Term $term ): void {
		if ( ! $this->list_prefetched ) {
			$this->prefetch( List_Table_Support::current_list_items(), array( (string) ( List_Table_Support::screen()->taxonomy ?? '' ) ) );
		}
		if ( ! array_key_exists( $term->term_taxonomy_id, $this->maps ) ) {
			$this->load( array( $term->term_taxonomy_id => $term->term_id ) );
		}
	}
}
