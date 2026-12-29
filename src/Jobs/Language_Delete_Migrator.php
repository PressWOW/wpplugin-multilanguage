<?php
declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Jobs;

use PressWOW\MultiLanguage\Database\Cache_Versions;
use wpdb;

final class Language_Delete_Migrator {

	private Cache_Versions $cache_versions;

	public function __construct( private wpdb $wpdb, ?Cache_Versions $cache_versions = null ) {
		$this->cache_versions = $cache_versions ?? new Cache_Versions();
	}

	public function migrate_post( int $object_id, string $language, string $replacement, bool $invalidate_group_cache = true ): bool {
		if ( ! $this->allocate_post_slug( $object_id, $replacement ) ) {
			return false;
		}
		$wpdb  = $this->wpdb;
		$table = $wpdb->prefix . 'pwmlang_post_translations';
		$row   = $wpdb->get_row( $wpdb->prepare( 'SELECT id, group_id FROM %i WHERE post_id = %d AND language = %s', $table, $object_id, $language ), ARRAY_A );
		if ( is_array( $row ) && ! Language_Migration_Helper::resolve_membership_slot( $wpdb, $table, (int) $row['id'], (string) $row['group_id'], $language, $replacement ) ) {
			return false;
		}
		$ok = $this->reassign_row( $wpdb->posts, 'ID', $object_id, $language, $replacement );
		clean_post_cache( $object_id );
		if ( $invalidate_group_cache ) {
			$this->cache_versions->bump( 'posts' );
		}
		return $ok;
	}

	public function migrate_term( int $object_id, string $language, string $replacement, bool $invalidate_group_cache = true ): bool {
		if ( ! $this->allocate_term_slug( $object_id, $replacement ) ) {
			return false;
		}
		$wpdb  = $this->wpdb;
		$table = $wpdb->prefix . 'pwmlang_term_translations';
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT id, group_id, term_taxonomy_id, term_id, taxonomy FROM %i WHERE term_id = %d AND language = %s', $table, $object_id, $language ), ARRAY_A );
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$row_id = (int) $row['id'];
			$ok     = Language_Migration_Helper::term_taxonomy_exists( $wpdb, (int) $row['term_taxonomy_id'], (int) $row['term_id'], (string) $row['taxonomy'] )
			? Language_Migration_Helper::resolve_membership_slot( $wpdb, $table, $row_id, (string) $row['group_id'], $language, $replacement )
			: false !== $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id = %d', $table, $row_id ) );
			if ( ! $ok ) {
				return false;
			}
		}
		$ok = $this->reassign_row( $wpdb->terms, 'term_id', $object_id, $language, $replacement );
		clean_term_cache( $object_id );
		if ( $invalidate_group_cache ) {
			$this->cache_versions->bump( 'terms' );
		}
		return $ok;
	}

	public function migrate_comment( int $object_id, string $language, string $replacement, bool $invalidate_group_cache = true ): bool {
		$ok = $this->reassign_row( $this->wpdb->comments, 'comment_ID', $object_id, $language, $replacement );
		clean_comment_cache( $object_id );
		if ( $invalidate_group_cache ) {
			wp_cache_set_comments_last_changed();
		}
		return $ok;
	}

	public function allocate_post_slug( int $post_id, string $replacement ): bool {
		$wpdb = $this->wpdb;
		$post = $wpdb->get_row( $wpdb->prepare( 'SELECT post_name, post_type, post_parent FROM %i WHERE ID = %d', $wpdb->posts, $post_id ), ARRAY_A );
		if ( ! is_array( $post ) || '' === (string) $post['post_name'] ) {
			return true;
		}
		$original = (string) $post['post_name'];
		return $this->update_slug( $wpdb->posts, 'post_name', 'ID', $post_id, $original, $this->post_slug_suffix_max( $original, $post_id, (string) $post['post_type'], (int) $post['post_parent'], $replacement ) );
	}

	public function allocate_term_slug( int $term_id, string $replacement ): bool {
		$wpdb = $this->wpdb;
		$slug = $wpdb->get_var( $wpdb->prepare( 'SELECT slug FROM %i WHERE term_id = %d', $wpdb->terms, $term_id ) );
		return ! is_string( $slug ) || '' === trim( $slug ) || $this->update_slug( $wpdb->terms, 'slug', 'term_id', $term_id, $slug, $this->term_slug_suffix_max( $slug, $term_id, $replacement ) );
	}

	private function reassign_row( string $table, string $id_col, int $id, string $language, string $replacement ): bool {
		$wpdb = $this->wpdb;
		return false !== $wpdb->query( $wpdb->prepare( 'UPDATE %i SET language = %s WHERE %i = %d AND language = %s', $table, $replacement, $id_col, $id, $language ) );
	}

	private function update_slug( string $table, string $slug_col, string $id_col, int $id, string $original, int $max_suffix ): bool {
		if ( 0 === $max_suffix ) {
			return true;
		}
		$wpdb      = $this->wpdb;
		$suffix    = $max_suffix + 1;
		$candidate = wp_truncate_slug( $original, 200 - ( strlen( (string) $suffix ) + 1 ) ) . '-' . $suffix;
		return 1 === $wpdb->query( $wpdb->prepare( 'UPDATE %i SET %i = %s WHERE %i = %d AND %i = %s', $table, $slug_col, $candidate, $id_col, $id, $slug_col, $original ) );
	}

	private function post_slug_suffix_max( string $slug, int $post_id, string $post_type, int $post_parent, string $language ): int {
		$wpdb   = $this->wpdb;
		$like   = $wpdb->esc_like( substr( $slug, 0, 180 ) ) . '%';
		$select = self::slug_max_case_sql( 'post_name' );
		$args   = array( $slug, $slug, $wpdb->posts, $slug, $like, $language, $post_id );
		if ( 'attachment' === $post_type ) {
			$extra = '';
		} elseif ( is_post_type_hierarchical( $post_type ) ) {
			$extra = ' AND post_parent = %d AND post_type IN (%s, %s)';
			array_push( $args, $post_parent, $post_type, 'attachment' );
		} else {
			$extra  = ' AND post_type = %s';
			$args[] = $post_type;
		}
		$sql = "{$select} FROM %i WHERE (post_name = %s OR post_name LIKE %s) AND language = %s AND ID <> %d{$extra}";
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Fixed column and clause templates prepared below.
		$query = $wpdb->prepare( $sql, $args );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		return (int) $wpdb->get_var( $query );
	}

	private function term_slug_suffix_max( string $slug, int $term_id, string $language ): int {
		$wpdb   = $this->wpdb;
		$like   = $wpdb->esc_like( substr( $slug, 0, 180 ) ) . '%';
		$select = self::slug_max_case_sql( 'target_term.slug' );
		$sql    = "{$select} FROM %i AS source_tt INNER JOIN %i AS target_tt ON target_tt.taxonomy = source_tt.taxonomy AND target_tt.parent = source_tt.parent AND target_tt.term_id <> source_tt.term_id INNER JOIN %i AS target_term ON target_term.term_id = target_tt.term_id WHERE source_tt.term_id = %d AND target_term.language = %s AND (target_term.slug = %s OR target_term.slug LIKE %s)";
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Fixed column template prepared below.
		$query = $wpdb->prepare( $sql, $slug, $slug, $wpdb->term_taxonomy, $wpdb->term_taxonomy, $wpdb->terms, $term_id, $language, $slug, $like );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		return (int) $wpdb->get_var( $query );
	}

	private static function slug_max_case_sql( string $column ): string {
		return "SELECT MAX(CASE WHEN {$column} = %s THEN 1 WHEN SUBSTRING_INDEX({$column}, '-', -1) REGEXP '^[0-9]+$' AND CAST(SUBSTRING_INDEX({$column}, '-', -1) AS UNSIGNED) >= 2 AND {$column} = CONCAT(LEFT(%s, 200 - CHAR_LENGTH(SUBSTRING_INDEX({$column}, '-', -1)) - 1), '-', SUBSTRING_INDEX({$column}, '-', -1)) THEN CAST(SUBSTRING_INDEX({$column}, '-', -1) AS UNSIGNED) ELSE 0 END)";
	}
}
