<?php
/**
 * Content types settings tab and form handler.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Admin\Settings;

use DomainException;
use PressWOW\MultiLanguage\Admin\Settings_Page;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Modes\Configuration\Taxonomy_Registry;
use PressWOW\MultiLanguage\Modes\Configuration\Type_Registry;
use PressWOW\MultiLanguage\Modes\Content_Mode;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Settings\Settings_Commands;
use WP_Post_Type;
use WP_Taxonomy;

final class Content_Tab implements Settings_Tab {
	public function __construct( private Content_Mode_Registry $modes, private Type_Registry $post_types, private Taxonomy_Registry $taxonomies, private Language_Catalog $languages, private Settings_Commands $commands ) {}
	public function slug(): string {
		return 'content';
	}
	public function label(): string {
		return __( 'Content Types', 'presswow-multilanguage' );
	}
	public function process( string $action ): void {
		if ( 'save_content_types' !== $action ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped at the output boundary.
			throw new DomainException( __( 'The requested content action is invalid.', 'presswow-multilanguage' ) );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Settings_Page verifies the nonce before dispatch.
		$posts = $this->mode_map( is_array( $_POST['post_type_modes'] ?? null ) ? wp_unslash( $_POST['post_type_modes'] ) : null, array_values( array_filter( get_post_types( array( 'show_ui' => true ), 'names' ), fn( string $type ): bool => $this->post_types->can_enable( $type ) ) ) );
		$terms = $this->mode_map( is_array( $_POST['taxonomy_modes'] ?? null ) ? wp_unslash( $_POST['taxonomy_modes'] ) : null, array_values( array_filter( get_taxonomies( array( 'show_ui' => true ), 'names' ), fn( string $taxonomy ): bool => $this->taxonomies->can_configure( $taxonomy ) ) ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$this->commands->transition_content_modes( $posts, $terms );
	}
	public function render(): void {
		$can_enable = true === $this->languages->default()?->active;
		if ( ! $can_enable ) {
			Settings_Page::notice( sprintf( '%1$s <a href="%2$s">%3$s</a>', esc_html__( 'Add an active default language before enabling multilingual content.', 'presswow-multilanguage' ), esc_url( Settings_Page::tab_url( 'languages' ) ), esc_html__( 'Go to Languages', 'presswow-multilanguage' ) ), 'info', array( 'inline', 'pwmlang-inline-notice' ) );
		}
		Settings_Page::open_form( $this->slug() );
		$this->render_mode_table( __( 'Post types', 'presswow-multilanguage' ), 'post_type_modes', array_values( array_filter( get_post_types( array( 'show_ui' => true ), 'objects' ), fn( WP_Post_Type $type ): bool => $this->post_types->can_enable( $type->name ) ) ), $can_enable );
		$this->render_mode_table( __( 'Taxonomies', 'presswow-multilanguage' ), 'taxonomy_modes', array_values( array_filter( get_taxonomies( array( 'show_ui' => true ), 'objects' ), fn( WP_Taxonomy $taxonomy ): bool => $this->taxonomies->can_configure( $taxonomy->name ) ) ), $can_enable );
		echo '<p class="submit"><button class="button button-primary" type="submit" name="pwmlang_action" value="save_content_types">' . esc_html__( 'Save content types', 'presswow-multilanguage' ) . '</button></p></form>';
	}
	/** @param list<WP_Post_Type|WP_Taxonomy> $objects */
	private function render_mode_table( string $heading, string $field, array $objects, bool $can_enable ): void {
		$labels = array(
			'off'        => __( 'Off', 'presswow-multilanguage' ),
			'linked'     => __( 'Separate translations', 'presswow-multilanguage' ),
			'integrated' => __( 'One shared item', 'presswow-multilanguage' ),
		);
		printf( '<section class="pwmlang-content-section"><h2>%1$s</h2><div class="pwmlang-table-wrap" tabindex="0" aria-label="%2$s"><table class="widefat striped pwmlang-mode-table"><thead><tr><th scope="col">%3$s</th><th scope="col">%4$s</th><th scope="col">%5$s</th><th scope="col">%6$s</th></tr></thead><tbody>', esc_html( $heading ), esc_attr( $heading ), esc_html__( 'Content type', 'presswow-multilanguage' ), esc_html( $labels['off'] ), esc_html( $labels['linked'] ), esc_html( $labels['integrated'] ) );
		foreach ( $objects as $object ) {
			$current = ( $object instanceof WP_Post_Type ? $this->modes->post_mode( $object->name ) : $this->modes->taxonomy_mode( $object->name ) )->value ?? 'off';
			$label   = (string) $object->labels->name;
			echo '<tr><th scope="row">' . esc_html( $label ) . '</th>';
			foreach ( $labels as $value => $mode_label ) {
				/* translators: 1: Content type label. 2: Multilingual mode label. */
				printf( '<td data-colname="%1$s"><label><input type="radio" name="%2$s" value="%3$s" %4$s %5$s aria-label="%6$s"><span class="screen-reader-text">%7$s</span></label></td>', esc_attr( $mode_label ), esc_attr( "{$field}[{$object->name}]" ), esc_attr( $value ), checked( $current, $value, false ), disabled( ! $can_enable && 'off' !== $value, true, false ), esc_attr( sprintf( __( '%1$s: %2$s', 'presswow-multilanguage' ), $label, $mode_label ) ), esc_html( $mode_label ) );
			}
			echo '</tr>';
		}
		echo '</tbody></table></div></section>';
	}
	/**
	 * @param array<int, string> $allowed
	 * @return array<string, Content_Mode|null>
	 */
	private function mode_map( mixed $submitted, array $allowed ): array {
		$error = __( 'The submitted content modes are invalid.', 'presswow-multilanguage' );
		if ( ! is_array( $submitted ) || count( $submitted ) !== count( $allowed ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped at the output boundary.
			throw new DomainException( $error );
		}
		$allowed_set = array_flip( $allowed );
		$map         = array(
			'off'        => null,
			'linked'     => Content_Mode::LINKED,
			'integrated' => Content_Mode::INTEGRATED,
		);
		$modes       = array();
		foreach ( $submitted as $raw_type => $raw_mode ) {
			$type = is_string( $raw_type ) ? sanitize_key( $raw_type ) : '';
			$mode = is_scalar( $raw_mode ) ? sanitize_key( (string) $raw_mode ) : '';
			if ( $type !== $raw_type || ! isset( $allowed_set[ $type ] ) || isset( $modes[ $type ] ) || ! array_key_exists( $mode, $map ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped at the output boundary.
				throw new DomainException( $error );
			}
			$modes[ $type ] = $map[ $mode ];
		}
		return $modes;
	}
}
