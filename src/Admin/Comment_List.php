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

	private bool $list_prefetched = false;

	public function __construct(
		private Language_Catalog $languages,
		private Language_Availability $availability,
		private Content_Mode_Registry $modes,
		private wpdb $wpdb
	) {}

	public function register_hooks(): void {
		add_filter( 'manage_edit-comments_columns', array( $this, 'columns' ) );
		add_action( 'manage_comments_custom_column', array( $this, 'render_column' ), 10, 2 );
	}

	public function prefetch( mixed $comments, mixed $query = null ): mixed {
		if ( ! is_array( $comments ) || ! is_admin() || null !== $query || ! $this->is_current_list_screen() ) {
			return $comments;
		}
		$ids = array_values( array_filter( array_map( static fn( mixed $comment ): int => $comment instanceof WP_Comment ? (int) $comment->comment_ID : 0, $comments ) ) );
		if ( array() === $ids ) {
			return $comments;
		}
		$this->list_prefetched = true;
		$placeholders          = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Dynamic list is bounded by the current comment screen.
		$query = $this->wpdb->prepare(
			"SELECT comments.comment_ID, comments.language, posts.post_type
			FROM %i AS comments
			LEFT JOIN %i AS posts ON posts.ID = comments.comment_post_ID
			WHERE comments.comment_ID IN ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Internal placeholder list.
			$this->wpdb->comments,
			$this->wpdb->posts,
			...$ids
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$rows = $this->wpdb->get_results( $query, ARRAY_A );
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$post_type = (string) ( $row['post_type'] ?? '' );
			$language  = (string) ( $row['language'] ?? '' );
			$this->languages_by_comment[ (int) $row['comment_ID'] ] = (
				$this->modes->is_linked_post_type( $post_type )
				&& 2 === strlen( $language )
			)
			? $this->availability->canonical_code( $language )
			: '';
		}

		return $comments;
	}

	public function columns( mixed $columns ): mixed {
		if ( ! is_array( $columns ) || array() === $this->languages->all( true ) ) {
			return $columns;
		}
		$columns['pwmlang_language'] = __( 'Language', 'presswow-multilanguage' );

		return $columns;
	}

	public function render_column( mixed $column, mixed $comment_id = 0 ): void {
		if ( 'pwmlang_language' !== $column || ! is_numeric( $comment_id ) ) {
			return;
		}
		$comment = get_comment( (int) $comment_id );
		if ( ! $comment instanceof WP_Comment ) {
			return;
		}
		$this->ensure_list_prefetched();
		$code   = $this->languages_by_comment[ $comment->comment_ID ] ?? '';
		$record = 2 === strlen( $code ) ? $this->languages->get( $this->availability->canonical_code( $code ) ) : null;
		echo esc_html( null === $record ? '—' : $record->native_name );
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

		return ! $screen instanceof \WP_Screen || 'edit-comments' === $screen->base;
	}
}
