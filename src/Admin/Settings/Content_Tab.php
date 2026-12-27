<?php
/**
 * Content types settings tab.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Admin\Settings;

use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Modes\Configuration\Taxonomy_Registry;
use PressWOW\MultiLanguage\Modes\Configuration\Type_Registry;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;

final class Content_Tab implements Tab_Renderer {

	public function __construct(
		private Content_Mode_Registry $modes,
		private Type_Registry $post_types,
		private Taxonomy_Registry $taxonomies,
		private Form_View $form,
		private Language_Catalog $languages
	) {}

	public function slug(): string {
		return 'content';
	}

	public function label(): string {
		return __( 'Content Types', 'presswow-multilanguage' );
	}

	public function render(): void {
		$post_types = array_values( array_filter( get_post_types( array( 'show_ui' => true ), 'objects' ), fn( \WP_Post_Type $type ): bool => $this->post_types->can_enable( $type->name ) ) );
		$taxonomies = array_values( array_filter( get_taxonomies( array( 'show_ui' => true ), 'objects' ), fn( \WP_Taxonomy $taxonomy ): bool => $this->taxonomies->can_configure( $taxonomy->name ) ) );
		$default    = $this->languages->default();
		$can_enable = null !== $default && $default->active;

		if ( ! $can_enable ) {
			printf(
				'<div class="notice notice-info inline pwmlang-inline-notice"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
				esc_html__( 'Add an active default language before enabling multilingual content.', 'presswow-multilanguage' ),
				esc_url(
					add_query_arg(
						array(
							'page' => 'pwmlang-settings',
							'tab'  => 'languages',
						),
						admin_url( 'options-general.php' )
					)
				),
				esc_html__( 'Go to Languages', 'presswow-multilanguage' )
			);
		}

		$this->form->open( $this->slug() );
		$this->render_mode_table( __( 'Post types', 'presswow-multilanguage' ), 'post_type_modes', $post_types, $can_enable );
		$this->render_mode_table( __( 'Taxonomies', 'presswow-multilanguage' ), 'taxonomy_modes', $taxonomies, $can_enable );
		echo '<p class="submit"><button class="button button-primary" type="submit" name="pwmlang_action" value="save_content_types">' . esc_html__( 'Save content types', 'presswow-multilanguage' ) . '</button></p>';
		$this->form->close();
	}

	/**
	 * @param list<\WP_Post_Type|\WP_Taxonomy> $objects Registered objects.
	 */
	private function render_mode_table( string $heading, string $field, array $objects, bool $can_enable ): void {
		?>
		<section class="pwmlang-content-section">
			<h2><?php echo esc_html( $heading ); ?></h2>
			<div class="pwmlang-table-wrap" tabindex="0" aria-label="<?php echo esc_attr( $heading ); ?>">
				<table class="widefat striped pwmlang-mode-table">
					<thead><tr><th scope="col"><?php esc_html_e( 'Content type', 'presswow-multilanguage' ); ?></th><th scope="col"><?php esc_html_e( 'Off', 'presswow-multilanguage' ); ?></th><th scope="col"><?php esc_html_e( 'Separate translations', 'presswow-multilanguage' ); ?></th><th scope="col"><?php esc_html_e( 'One shared item', 'presswow-multilanguage' ); ?></th></tr></thead>
					<tbody>
		<?php foreach ( $objects as $object ) : ?>
			<?php
			$is_post = $object instanceof \WP_Post_Type;
			$mode    = $is_post ? $this->modes->post_mode( $object->name ) : $this->modes->taxonomy_mode( $object->name );
			$current = null === $mode ? 'off' : $mode->value;
			$name    = $field . '[' . $object->name . ']';
			$label   = $object->labels->name;
			?>
						<tr>
							<th scope="row"><?php echo esc_html( $label ); ?></th>
			<?php foreach ( array( 'off', 'linked', 'integrated' ) as $value ) : ?>
				<?php /* translators: 1: Content type label. 2: Multilingual mode label. */ ?>
								<td data-colname="<?php echo esc_attr( $this->mode_label( $value ) ); ?>"><label><input type="radio" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $value ); ?>" <?php checked( $current, $value ); ?> <?php disabled( ! $can_enable && 'off' !== $value ); ?> aria-label="<?php echo esc_attr( sprintf( __( '%1$s: %2$s', 'presswow-multilanguage' ), $label, $this->mode_label( $value ) ) ); ?>"><span class="screen-reader-text"><?php echo esc_html( $this->mode_label( $value ) ); ?></span></label></td>
							<?php endforeach; ?>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		</section>
		<?php
	}

	private function mode_label( string $mode ): string {
		return match ( $mode ) {
			'linked' => __( 'Separate translations', 'presswow-multilanguage' ),
			'integrated' => __( 'One shared item', 'presswow-multilanguage' ),
			default => __( 'Off', 'presswow-multilanguage' ),
		};
	}
}
