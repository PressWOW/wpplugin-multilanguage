<?php
/**
 * Automatic slug generation for integrated content.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Modes\Integrated;

use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;

final class Integrated_Slug_Generator implements Hookable {

	public function __construct(
		private Content_Mode_Registry $modes,
		private Language_Catalog $languages,
		private Language_Tag_Parser $parser
	) {}

	public function register_hooks(): void {
		add_filter( 'wp_insert_post_data', array( $this, 'post_data' ), 20, 4 );
		add_filter( 'wp_insert_attachment_data', array( $this, 'post_data' ), 20, 4 );
		add_filter( 'wp_insert_term_data', array( $this, 'term_data' ), 20, 3 );
		add_filter( 'wp_update_term_data', array( $this, 'update_term_data' ), 20, 4 );
	}

	public function post_data(
		mixed $data,
		mixed $postarr = array(),
		mixed $unsanitized_postarr = array(),
		mixed $update = false
	): mixed {
		if ( ! is_array( $data ) || ! is_array( $postarr ) || ! is_array( $unsanitized_postarr ) ) {
			return $data;
		}
		$update    = (bool) $update;
		$post_type = (string) ( $data['post_type'] ?? '' );
		$explicit  = (
			isset( $unsanitized_postarr['post_name'] )
			&& '' !== (string) $unsanitized_postarr['post_name']
		);
		if (
			$explicit
			|| ! $this->modes->is_integrated_post_type( $post_type )
		) {
			return $data;
		}

		$post_id = (int) ( $postarr['ID'] ?? 0 );
		if ( $update && ! array_key_exists( 'post_name', $unsanitized_postarr ) ) {
			$stored_slug = get_post_field( 'post_name', $post_id, 'raw' );
			if ( '' !== $stored_slug ) {
				return $data;
			}
		}

		$status = (string) ( $data['post_status'] ?? '' );
		if ( in_array( $status, array( 'draft', 'pending', 'auto-draft' ), true ) ) {
			return $data;
		}

		$title = $this->default_value( wp_unslash( (string) ( $data['post_title'] ?? '' ) ) );
		$slug  = sanitize_title( $title );

		$data['post_name'] = wp_unique_post_slug(
			$slug,
			$post_id,
			$status,
			$post_type,
			(int) ( $data['post_parent'] ?? 0 )
		);

		return $data;
	}

	public function update_term_data( mixed $data, mixed $term_id = 0, mixed $taxonomy = '', mixed $args = array() ): mixed {
		unset( $term_id );

		return $this->term_data( $data, $taxonomy, $args );
	}

	public function term_data( mixed $data, mixed $taxonomy = '', mixed $args = array() ): mixed {
		if ( ! is_array( $data ) || ! is_string( $taxonomy ) || ! is_array( $args ) ) {
			return $data;
		}
		$explicit = isset( $args['slug'] ) && '' !== (string) $args['slug'];
		if ( $explicit || ! $this->modes->is_integrated_taxonomy( $taxonomy ) ) {
			return $data;
		}

		$args['taxonomy'] = $taxonomy;
		$data['slug']     = wp_unique_term_slug(
			sanitize_title( $this->default_value( (string) ( $data['name'] ?? '' ) ) ),
			(object) $args
		);

		return $data;
	}

	private function default_value( string $value ): string {
		$default      = $this->languages->default();
		$default_code = null === $default ? '' : $default->code;

		return $this->parser->resolve(
			$value,
			$default_code,
			$default_code,
			array_keys( $this->languages->all() )
		);
	}
}
