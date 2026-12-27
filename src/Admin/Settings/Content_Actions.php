<?php
/**
 * Content mode settings form actions.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Admin\Settings;

use DomainException;
use PressWOW\MultiLanguage\Modes\Configuration\Type_Registry;
use PressWOW\MultiLanguage\Modes\Content_Mode;
use PressWOW\MultiLanguage\Settings\Settings_Commands;
use PressWOW\MultiLanguage\Modes\Configuration\Taxonomy_Registry;

final class Content_Actions implements Tab_Action_Handler {

	public function __construct(
		private Settings_Commands $commands,
		private Type_Registry $post_types,
		private Taxonomy_Registry $taxonomies
	) {}

	public function process( string $action ): void {
		if ( 'save_content_types' !== $action ) {
			throw new DomainException( esc_html__( 'The requested content action is invalid.', 'presswow-multilanguage' ) );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Settings_Page verifies the nonce before dispatch.
		$allowed_posts = array_values( array_filter( get_post_types( array( 'show_ui' => true ), 'names' ), fn( string $type ): bool => $this->post_types->can_enable( $type ) ) );
		$allowed_terms = array_values( array_filter( get_taxonomies( array( 'show_ui' => true ), 'names' ), fn( string $taxonomy ): bool => $this->taxonomies->can_configure( $taxonomy ) ) );
		$raw_posts     = $_POST['post_type_modes'] ?? array();
		$raw_terms     = $_POST['taxonomy_modes'] ?? array();
		$posts         = $this->mode_map( is_array( $raw_posts ) ? wp_unslash( $raw_posts ) : null, $allowed_posts );
		$terms         = $this->mode_map( is_array( $raw_terms ) ? wp_unslash( $raw_terms ) : null, $allowed_terms );
		$this->commands->transition_content_modes( $posts, $terms );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	/**
	 * @param mixed             $submitted Submitted map.
	 * @param array<int,string> $allowed Allowed registered types.
	 * @return array<string,Content_Mode|null>
	 */
	private function mode_map( mixed $submitted, array $allowed ): array {
		if ( ! is_array( $submitted ) ) {
			throw new DomainException( esc_html__( 'The submitted content modes are invalid.', 'presswow-multilanguage' ) );
		}
		$submitted_keys = array_keys( $submitted );
		sort( $submitted_keys );
		sort( $allowed );
		if ( $submitted_keys !== $allowed ) {
			throw new DomainException( esc_html__( 'The submitted content modes are invalid.', 'presswow-multilanguage' ) );
		}
		$modes = array();
		foreach ( $submitted as $raw_type => $raw_mode ) {
			if ( ! is_scalar( $raw_mode ) ) {
				throw new DomainException( esc_html__( 'The submitted content modes are invalid.', 'presswow-multilanguage' ) );
			}
			$type = sanitize_key( (string) $raw_type );
			$mode = sanitize_key( (string) $raw_mode );
			if ( ! in_array( $type, $allowed, true ) || ! in_array( $mode, array( 'off', 'linked', 'integrated' ), true ) ) {
				throw new DomainException( esc_html__( 'The submitted content modes are invalid.', 'presswow-multilanguage' ) );
			}
			$modes[ $type ] = 'off' === $mode ? null : Content_Mode::from( $mode );
		}

		return $modes;
	}
}
