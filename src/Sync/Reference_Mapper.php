<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Sync;

use PressWOW\MultiLanguage\Database\Term_Identity_Reader;
use PressWOW\MultiLanguage\Translations\Post_Translations;
use PressWOW\MultiLanguage\Translations\Term_Translations;
use wpdb;

/** Maps stored WordPress object references to a target-language member. */
final class Reference_Mapper {

	private Term_Identity_Reader $term_identities;

	public function __construct( private Post_Translations $post_translations, private Term_Translations $term_translations, wpdb $wpdb, ?Term_Identity_Reader $term_identities = null ) {
		$this->term_identities = $term_identities ?? new Term_Identity_Reader( $wpdb );
	}

	public function map_post( mixed $value, int $_source_id, int $_target_id, string $language ): int {
		unset( $_source_id, $_target_id );
		$post_id = (int) $value;

		return 1 > $post_id ? 0 : ( $this->post_translations->get_translation( $post_id, $language ) ?? 0 );
	}

	public function map_term( int $term_id, string $taxonomy, string $language ): ?int {
		$tt_id = 1 > $term_id || '' === $taxonomy ? 0 : $this->term_identities->taxonomy_id( $term_id, $taxonomy );
		if ( 1 > $tt_id ) {
			return null;
		}
		$target_tt_id   = $this->term_translations->get_translation( $tt_id, $language );
		$target_term_id = null === $target_tt_id ? 0 : $this->term_identities->term_id( $target_tt_id, $taxonomy );

		return 0 < $target_term_id ? $target_term_id : null;
	}
}
