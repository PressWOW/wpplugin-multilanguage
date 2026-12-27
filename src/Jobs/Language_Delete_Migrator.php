<?php
/**
 * Core object migration and slug allocation for language deletion.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Jobs;

use PressWOW\MultiLanguage\Database\Cache_Versions;
use wpdb;

/**
 * Reassigns individual posts, terms, and comments and resolves route slug collisions.
 */
final class Language_Delete_Migrator {

	private Cache_Versions $cache_versions;

	public function __construct(
		private wpdb $wpdb,
		?Cache_Versions $cache_versions = null
	) {
		$this->cache_versions = $cache_versions ?? new Cache_Versions();
	}

	/**
	 * Reassign one post and resolve its translation-group slot.
	 */
	public function migrate_post( int $object_id, string $language, string $replacement ): bool {
		if ( ! $this->allocate_post_slug( $object_id, $replacement ) ) {
			return false;
		}
		$table     = $this->wpdb->prefix . 'pwmlang_post_translations';
		$row_query = $this->wpdb->prepare(
			'SELECT id, group_id FROM %i WHERE post_id = %d AND language = %s',
			$table,
			$object_id,
			$language
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$row = $this->wpdb->get_row( $row_query, ARRAY_A );
		if ( is_array( $row ) ) {
			$occupied_query = $this->wpdb->prepare(
				'SELECT post_id FROM %i WHERE group_id = %s AND language = %s AND post_id <> %d LIMIT 1',
				$table,
				$row['group_id'],
				$replacement,
				$object_id
			);
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
			$occupied = (int) $this->wpdb->get_var( $occupied_query );
			$query    = 0 < $occupied
			? $this->wpdb->prepare( 'DELETE FROM %i WHERE id = %d AND language = %s', $table, $row['id'], $language )
			: $this->wpdb->prepare( 'UPDATE %i SET language = %s WHERE id = %d AND language = %s', $table, $replacement, $row['id'], $language );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
			if ( false === $this->wpdb->query( $query ) ) {
				return false;
			}
		}
		$query = $this->wpdb->prepare(
			'UPDATE %i SET language = %s WHERE ID = %d AND language = %s',
			$this->wpdb->posts,
			$replacement,
			$object_id,
			$language
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$result = $this->wpdb->query( $query );
		clean_post_cache( $object_id );
		$this->cache_versions->bump( 'posts' );

		return false !== $result;
	}

	/**
	 * Reassign one term and resolve each valid translation-group slot.
	 */
	public function migrate_term( int $object_id, string $language, string $replacement ): bool {
		if ( ! $this->allocate_term_slug( $object_id, $replacement ) ) {
			return false;
		}
		$table      = $this->wpdb->prefix . 'pwmlang_term_translations';
		$rows_query = $this->wpdb->prepare(
			'SELECT id, group_id, term_taxonomy_id, term_id, taxonomy FROM %i WHERE term_id = %d AND language = %s',
			$table,
			$object_id,
			$language
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$rows = $this->wpdb->get_results( $rows_query, ARRAY_A );
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$identity_query = $this->wpdb->prepare(
				'SELECT 1 FROM %i
				WHERE term_taxonomy_id = %d AND term_id = %d AND taxonomy = %s LIMIT 1',
				$this->wpdb->term_taxonomy,
				(int) $row['term_taxonomy_id'],
				(int) $row['term_id'],
				(string) $row['taxonomy']
			);
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
			if ( null === $this->wpdb->get_var( $identity_query ) ) {
				$delete = $this->wpdb->prepare( 'DELETE FROM %i WHERE id = %d', $table, (int) $row['id'] );
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
				if ( false === $this->wpdb->query( $delete ) ) {
					return false;
				}
				continue;
			}
			$occupied_query = $this->wpdb->prepare(
				'SELECT term_id FROM %i WHERE group_id = %s AND language = %s AND term_id <> %d LIMIT 1',
				$table,
				$row['group_id'],
				$replacement,
				$object_id
			);
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
			$occupied = (int) $this->wpdb->get_var( $occupied_query );
			$query    = 0 < $occupied
			? $this->wpdb->prepare( 'DELETE FROM %i WHERE id = %d AND language = %s', $table, $row['id'], $language )
			: $this->wpdb->prepare( 'UPDATE %i SET language = %s WHERE id = %d AND language = %s', $table, $replacement, $row['id'], $language );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
			if ( false === $this->wpdb->query( $query ) ) {
				return false;
			}
		}
		$query = $this->wpdb->prepare(
			'UPDATE %i SET language = %s WHERE term_id = %d AND language = %s',
			$this->wpdb->terms,
			$replacement,
			$object_id,
			$language
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$result = $this->wpdb->query( $query );
		clean_term_cache( $object_id );
		$this->cache_versions->bump( 'terms' );

		return false !== $result;
	}

	/**
	 * Reassign one comment and invalidate its query caches.
	 */
	public function migrate_comment( int $object_id, string $language, string $replacement ): bool {
		$query = $this->wpdb->prepare(
			'UPDATE %i SET language = %s WHERE comment_ID = %d AND language = %s',
			$this->wpdb->comments,
			$replacement,
			$object_id,
			$language
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$result = $this->wpdb->query( $query );
		clean_comment_cache( $object_id );
		wp_cache_set_comments_last_changed();

		return false !== $result;
	}

	/**
	 * Allocate a deterministic non-colliding post slug in the replacement language.
	 */
	public function allocate_post_slug( int $post_id, string $replacement ): bool {
		$query = $this->wpdb->prepare(
			'SELECT post_name, post_type, post_parent FROM %i WHERE ID = %d',
			$this->wpdb->posts,
			$post_id
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$post = $this->wpdb->get_row( $query, ARRAY_A );
		if ( ! is_array( $post ) || '' === (string) $post['post_name'] ) {
			return true;
		}

		$original   = (string) $post['post_name'];
		$max_suffix = $this->post_slug_suffix_max(
			$original,
			$post_id,
			(string) $post['post_type'],
			(int) $post['post_parent'],
			$replacement
		);
		if ( 0 === $max_suffix ) {
			return true;
		}
		$suffix    = $max_suffix + 1;
		$candidate = wp_truncate_slug( $original, 200 - ( strlen( (string) $suffix ) + 1 ) ) . '-' . $suffix;

		$update = $this->wpdb->prepare(
			'UPDATE %i SET post_name = %s WHERE ID = %d AND post_name = %s',
			$this->wpdb->posts,
			$candidate,
			$post_id,
			$original
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		return 1 === $this->wpdb->query( $update );
	}

	/**
	 * Allocate a deterministic non-colliding term slug in the replacement language.
	 */
	public function allocate_term_slug( int $term_id, string $replacement ): bool {
		$query = $this->wpdb->prepare( 'SELECT slug FROM %i WHERE term_id = %d', $this->wpdb->terms, $term_id );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$slug = $this->wpdb->get_var( $query );
		if ( ! is_string( $slug ) || '' === trim( $slug ) ) {
			return true;
		}

		$max_suffix = $this->term_slug_suffix_max( $slug, $term_id, $replacement );
		if ( 0 === $max_suffix ) {
			return true;
		}
		$suffix    = $max_suffix + 1;
		$candidate = wp_truncate_slug( $slug, 200 - ( strlen( (string) $suffix ) + 1 ) ) . '-' . $suffix;

		$update = $this->wpdb->prepare(
			'UPDATE %i SET slug = %s WHERE term_id = %d AND slug = %s',
			$this->wpdb->terms,
			$candidate,
			$term_id,
			$slug
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		return 1 === $this->wpdb->query( $update );
	}

	private function post_slug_suffix_max(
		string $slug,
		int $post_id,
		string $post_type,
		int $post_parent,
		string $language
	): int {
		$like = $this->wpdb->esc_like( substr( $slug, 0, 180 ) ) . '%';
		if ( 'attachment' === $post_type ) {
			$query = $this->wpdb->prepare(
				'SELECT MAX(CASE
					WHEN post_name = %s THEN 1
					WHEN SUBSTRING_INDEX(post_name, \'-\', -1) REGEXP \'^[0-9]+$\'
						AND CAST(SUBSTRING_INDEX(post_name, \'-\', -1) AS UNSIGNED) >= 2
						AND post_name = CONCAT(
							LEFT(%s, 200 - CHAR_LENGTH(SUBSTRING_INDEX(post_name, \'-\', -1)) - 1),
							\'-\',
							SUBSTRING_INDEX(post_name, \'-\', -1)
						)
						THEN CAST(SUBSTRING_INDEX(post_name, \'-\', -1) AS UNSIGNED)
					ELSE 0 END)
				FROM %i
				WHERE (post_name = %s OR post_name LIKE %s)
					AND language = %s AND ID <> %d',
				$slug,
				$slug,
				$this->wpdb->posts,
				$slug,
				$like,
				$language,
				$post_id
			);
		} elseif ( is_post_type_hierarchical( $post_type ) ) {
			$query = $this->wpdb->prepare(
				'SELECT MAX(CASE
					WHEN post_name = %s THEN 1
					WHEN SUBSTRING_INDEX(post_name, \'-\', -1) REGEXP \'^[0-9]+$\'
						AND CAST(SUBSTRING_INDEX(post_name, \'-\', -1) AS UNSIGNED) >= 2
						AND post_name = CONCAT(
							LEFT(%s, 200 - CHAR_LENGTH(SUBSTRING_INDEX(post_name, \'-\', -1)) - 1),
							\'-\',
							SUBSTRING_INDEX(post_name, \'-\', -1)
						)
						THEN CAST(SUBSTRING_INDEX(post_name, \'-\', -1) AS UNSIGNED)
					ELSE 0 END)
				FROM %i
				WHERE (post_name = %s OR post_name LIKE %s)
					AND language = %s AND ID <> %d AND post_parent = %d
					AND post_type IN (%s, %s)',
				$slug,
				$slug,
				$this->wpdb->posts,
				$slug,
				$like,
				$language,
				$post_id,
				$post_parent,
				$post_type,
				'attachment'
			);
		} else {
			$query = $this->wpdb->prepare(
				'SELECT MAX(CASE
					WHEN post_name = %s THEN 1
					WHEN SUBSTRING_INDEX(post_name, \'-\', -1) REGEXP \'^[0-9]+$\'
						AND CAST(SUBSTRING_INDEX(post_name, \'-\', -1) AS UNSIGNED) >= 2
						AND post_name = CONCAT(
							LEFT(%s, 200 - CHAR_LENGTH(SUBSTRING_INDEX(post_name, \'-\', -1)) - 1),
							\'-\',
							SUBSTRING_INDEX(post_name, \'-\', -1)
						)
						THEN CAST(SUBSTRING_INDEX(post_name, \'-\', -1) AS UNSIGNED)
					ELSE 0 END)
				FROM %i
				WHERE (post_name = %s OR post_name LIKE %s)
					AND language = %s AND ID <> %d AND post_type = %s',
				$slug,
				$slug,
				$this->wpdb->posts,
				$slug,
				$like,
				$language,
				$post_id,
				$post_type
			);
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared in each branch above.
		return (int) $this->wpdb->get_var( $query );
	}

	private function term_slug_suffix_max( string $slug, int $term_id, string $language ): int {
		$like  = $this->wpdb->esc_like( substr( $slug, 0, 180 ) ) . '%';
		$query = $this->wpdb->prepare(
			'SELECT MAX(CASE
				WHEN target_term.slug = %s THEN 1
				WHEN SUBSTRING_INDEX(target_term.slug, \'-\', -1) REGEXP \'^[0-9]+$\'
					AND CAST(SUBSTRING_INDEX(target_term.slug, \'-\', -1) AS UNSIGNED) >= 2
					AND target_term.slug = CONCAT(
						LEFT(%s, 200 - CHAR_LENGTH(SUBSTRING_INDEX(target_term.slug, \'-\', -1)) - 1),
						\'-\',
						SUBSTRING_INDEX(target_term.slug, \'-\', -1)
					)
					THEN CAST(SUBSTRING_INDEX(target_term.slug, \'-\', -1) AS UNSIGNED)
				ELSE 0 END)
			FROM %i AS source_tt
			INNER JOIN %i AS target_tt
				ON target_tt.taxonomy = source_tt.taxonomy
				AND target_tt.parent = source_tt.parent
				AND target_tt.term_id <> source_tt.term_id
			INNER JOIN %i AS target_term ON target_term.term_id = target_tt.term_id
			WHERE source_tt.term_id = %d
				AND target_term.language = %s
				AND (target_term.slug = %s OR target_term.slug LIKE %s)',
			$slug,
			$slug,
			$this->wpdb->term_taxonomy,
			$this->wpdb->term_taxonomy,
			$this->wpdb->terms,
			$term_id,
			$language,
			$slug,
			$like
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		return (int) $this->wpdb->get_var( $query );
	}
}
