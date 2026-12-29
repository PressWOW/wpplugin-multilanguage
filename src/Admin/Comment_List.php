<?php
/**
 * Comment-list language column.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Admin;

use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use WP_Comment;
use wpdb;

final class Comment_List implements Hookable {

	/** @var array<int, string> */
	private array $languages_by_comment = array();
	private bool $list_prefetched       = false;

	public function __construct( private Language_Catalog $languages, private Language_Availability $availability, private Content_Mode_Registry $modes, private wpdb $wpdb ) {}

	public function register_hooks(): void {
		add_filter( 'manage_edit-comments_columns', array( $this, 'columns' ) );
		add_action( 'manage_comments_custom_column', array( $this, 'render_column' ), 10, 2 );
	}

	public function prefetch( mixed $comments, mixed $query = null ): mixed {
		$screen = List_Table_Support::screen();
		if ( is_array( $comments ) && is_admin() && null === $query && ( null === $screen || 'edit-comments' === $screen->base ) ) {
			$this->load_comments( $comments, true );
		}
		return $comments;
	}

	public function columns( mixed $columns ): mixed {
		if ( is_array( $columns ) && array() !== $this->languages->all( true ) ) {
			$columns['pwmlang_language'] = __( 'Language', 'presswow-multilanguage' );
		}
		return $columns;
	}

	public function render_column( mixed $column, mixed $comment_id = 0 ): void {
		$comment = 'pwmlang_language' === $column && is_numeric( $comment_id ) ? get_comment( (int) $comment_id ) : null;
		if ( $comment instanceof WP_Comment ) {
			if ( ! $this->list_prefetched ) {
				$this->prefetch( List_Table_Support::current_list_items() );
			}
			$id = (int) $comment->comment_ID;
			if ( ! array_key_exists( $id, $this->languages_by_comment ) ) {
				$this->load_comments( array( $comment ), false );
			}
			$code   = $this->languages_by_comment[ $id ] ?? '';
			$record = 2 === strlen( $code ) ? $this->languages->get( $this->availability->canonical_code( $code ) ) : null;
			echo esc_html( null === $record ? '—' : $record->native_name );
		}
	}

	/** @param array<int, mixed> $comments */
	private function load_comments( array $comments, bool $mark_prefetched ): void {
		$ids = array();
		foreach ( $comments as $comment ) {
			if ( $comment instanceof WP_Comment && 0 < (int) $comment->comment_ID ) {
				$ids[] = (int) $comment->comment_ID;
			}
		}
		if ( array() === $ids ) {
			return;
		}
		$this->languages_by_comment = array_replace( $this->languages_by_comment, array_fill_keys( $ids, '' ) );
		$this->list_prefetched      = $this->list_prefetched || $mark_prefetched;
		$rows                       = (array) $this->wpdb->get_results( $this->wpdb->prepare( 'SELECT comments.comment_ID, comments.language, posts.post_type FROM %i AS comments LEFT JOIN %i AS posts ON posts.ID = comments.comment_post_ID WHERE comments.comment_ID IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')', $this->wpdb->comments, $this->wpdb->posts, ...$ids ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Internal placeholder list bounded by current comment screen.
		foreach ( $rows as $row ) {
			$language = (string) ( $row['language'] ?? '' );
			$this->languages_by_comment[ (int) $row['comment_ID'] ] = $this->modes->is_linked_post_type( (string) ( $row['post_type'] ?? '' ) ) && 2 === strlen( $language ) ? $this->availability->canonical_code( $language ) : '';
		}
	}
}
