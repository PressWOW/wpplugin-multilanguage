<?php
/**
 * Translated post and term reference mapping.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Sync;

use PressWOW\MultiLanguage\Translations\Post_Translations;
use PressWOW\MultiLanguage\Translations\Term_Translations;
use wpdb;

/**
 * Maps stored WordPress object references to a target-language member.
 */
final class Reference_Mapper {

	public function __construct(
		private Post_Translations $post_translations,
		private Term_Translations $term_translations,
		private wpdb $wpdb
	) {}

	/**
	 * Map a post ID for a synchronization field.
	 */
	public function map_post(
		mixed $value,
		int $_source_id,
		int $_target_id,
		string $language
	): int {
		unset( $_source_id, $_target_id );
		$post_id = (int) $value;
		if ( 1 > $post_id ) {
			return 0;
		}

		return $this->post_translations->get_translation( $post_id, $language ) ?? 0;
	}

	/**
	 * Map a public term ID while preserving its taxonomy identity.
	 */
	public function map_term( int $term_id, string $taxonomy, string $language ): ?int {
		if ( 1 > $term_id || '' === $taxonomy ) {
			return null;
		}

		$query = $this->wpdb->prepare(
			'SELECT term_taxonomy_id FROM %i WHERE term_id = %d AND taxonomy = %s',
			$this->wpdb->term_taxonomy,
			$term_id,
			$taxonomy
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$term_taxonomy_id = (int) $this->wpdb->get_var( $query );
		if ( 1 > $term_taxonomy_id ) {
			return null;
		}

		$target_term_taxonomy_id = $this->term_translations->get_translation( $term_taxonomy_id, $language );
		if ( null === $target_term_taxonomy_id ) {
			return null;
		}

		$target_query = $this->wpdb->prepare(
			'SELECT term_id FROM %i WHERE term_taxonomy_id = %d AND taxonomy = %s',
			$this->wpdb->term_taxonomy,
			$target_term_taxonomy_id,
			$taxonomy
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$target_term_id = (int) $this->wpdb->get_var( $target_query );

		return 0 < $target_term_id ? $target_term_id : null;
	}
}
