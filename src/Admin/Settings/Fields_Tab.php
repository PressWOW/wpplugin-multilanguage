<?php
/**
 * Copy and link fields settings tab.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Admin\Settings;

use PressWOW\MultiLanguage\Media\Attachment_Field_Registry;
use PressWOW\MultiLanguage\Options\Settings_Repository;
use PressWOW\MultiLanguage\Sync\Field_Registry;
use PressWOW\MultiLanguage\Sync\Sync_Plan;

final class Fields_Tab implements Tab_Renderer {

	public function __construct(
		private Field_Target_Catalog $field_targets,
		private Field_Registry $fields,
		private Attachment_Field_Registry $attachment_fields,
		private Form_View $form,
		private Settings_Repository $settings
	) {}

	public function slug(): string {
		return 'fields';
	}

	public function label(): string {
		return __( 'Copy Rules', 'presswow-multilanguage' );
	}

	public function render(): void {
		$targets = $this->field_targets->enabled_targets();
		if ( array() === $targets ) {
			printf(
				'<div class="pwmlang-empty-state"><span class="dashicons dashicons-admin-links" aria-hidden="true"></span><h2>%1$s</h2><p>%2$s</p><p><a class="button" href="%3$s">%4$s</a></p></div>',
				esc_html__( 'No copy rules yet', 'presswow-multilanguage' ),
				esc_html__( 'Enable separate translations for a content type first.', 'presswow-multilanguage' ),
				esc_url(
					add_query_arg(
						array(
							'page' => 'pwmlang-settings',
							'tab'  => 'content',
						),
						admin_url( 'options-general.php' )
					)
				),
				esc_html__( 'Choose content types', 'presswow-multilanguage' )
			);
			return;
		}

		$plan = new Sync_Plan( $this->fields, $this->settings );
		$this->form->open( $this->slug() );
		foreach ( $targets as $target ) {
			if ( 'attachment' === $target['kind'] ) {
				$effective_copy = array_keys( $this->attachment_fields->copy_fields() );
				$effective_link = array_keys( $this->attachment_fields->linked_fields() );
				$mandatory_link = array( 'attached_file', 'mime_type', 'metadata', 'original_image', 'backup_sizes' );
			} else {
				$effective_copy = array_keys( $plan->copy_fields( $target['kind'], $target['type'] ) );
				$effective_link = array_keys( $plan->linked_fields( $target['kind'], $target['type'] ) );
				$mandatory_link = array();
			}
			printf( '<section class="pwmlang-fields"><h2>%s</h2><div class="pwmlang-table-wrap" tabindex="0" aria-label="%s"><table class="widefat striped pwmlang-fields-table"><thead><tr><th scope="col">%s</th><th scope="col">%s</th><th scope="col">%s</th></tr></thead><tbody>', esc_html( $target['label'] ), esc_attr( $target['label'] ), esc_html__( 'Field', 'presswow-multilanguage' ), esc_html__( 'Copy to new translation', 'presswow-multilanguage' ), esc_html__( 'Keep synchronized', 'presswow-multilanguage' ) );
			foreach ( $target['definitions'] as $definition ) {
				echo '<tr><th scope="row">' . esc_html( $definition->label() ) . '</th><td data-colname="' . esc_attr__( 'Copy to new translation', 'presswow-multilanguage' ) . '">';
				if ( $definition->copy_allowed() ) {
					/* translators: %s: Field label. */
					$this->form->checkbox( "fields[{$target['kind']}][{$target['type']}][copy][]", $definition->key(), sprintf( __( 'Copy %s to a new translation', 'presswow-multilanguage' ), $definition->label() ), in_array( $definition->key(), $effective_copy, true ) );
				} else {
					echo '<span aria-hidden="true">—</span><span class="screen-reader-text">' . esc_html__( 'Not available', 'presswow-multilanguage' ) . '</span>';
				}
				echo '</td><td data-colname="' . esc_attr__( 'Keep synchronized', 'presswow-multilanguage' ) . '">';
				if ( $definition->link_allowed() ) {
					/* translators: %s: Field label. */
					$this->form->checkbox( "fields[{$target['kind']}][{$target['type']}][link][]", $definition->key(), sprintf( __( 'Keep %s synchronized', 'presswow-multilanguage' ), $definition->label() ), in_array( $definition->key(), $effective_link, true ), in_array( $definition->key(), $mandatory_link, true ) );
				} else {
					echo '<span aria-hidden="true">—</span><span class="screen-reader-text">' . esc_html__( 'Not available', 'presswow-multilanguage' ) . '</span>';
				}
				echo '</td></tr>';
			}
			echo '</tbody></table></div></section>';
		}
		echo '<p class="submit"><button class="button button-primary" type="submit" name="pwmlang_action" value="save_fields">' . esc_html__( 'Save field behavior', 'presswow-multilanguage' ) . '</button></p>';
		$this->form->close();
	}
}
