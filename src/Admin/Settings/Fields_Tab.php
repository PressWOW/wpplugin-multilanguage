<?php
/**
 * Copy and link fields settings tab and form handler.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Admin\Settings;

use DomainException;
use PressWOW\MultiLanguage\Admin\Settings_Page;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Options\Settings_Repository;
use PressWOW\MultiLanguage\Settings\Settings_Commands;
use PressWOW\MultiLanguage\Sync\Field_Definition;
use PressWOW\MultiLanguage\Sync\Field_Registry;
use PressWOW\MultiLanguage\Sync\Sync_Plan;

final class Fields_Tab implements Settings_Tab {
	public function __construct( private Content_Mode_Registry $types, private Field_Registry $fields, private Settings_Repository $settings, private Settings_Commands $commands ) {}
	public function slug(): string {
		return 'fields';
	}
	public function label(): string {
		return __( 'Copy Rules', 'presswow-multilanguage' );
	}
	public function process( string $action ): void {
		if ( 'save_fields' !== $action ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped at the output boundary.
			throw new DomainException( __( 'The requested field action is invalid.', 'presswow-multilanguage' ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Settings_Page verifies the nonce before dispatch.
		$submitted = is_array( $_POST['fields'] ?? null ) ? wp_unslash( $_POST['fields'] ) : array();
		$updates   = array();
		foreach ( $this->enabled_targets() as $target ) {
			$kind_input = $submitted[ $target['kind'] ] ?? null;
			$input      = is_array( $kind_input ) && is_array( $kind_input[ $target['type'] ] ?? null ) ? $kind_input[ $target['type'] ] : array();
			foreach ( array( 'copy', 'link' ) as $mode ) {
				$raw  = is_array( $input[ $mode ] ?? null ) ? $input[ $mode ] : array();
				$keys = array();
				foreach ( $raw as $item ) {
					if ( ! is_scalar( $item ) ) {
						continue;
					}
					$key = strtolower( trim( (string) $item ) );
					if ( 1 !== preg_match( '/^[a-z][a-z0-9_.:-]*$/D', $key ) ) {
						continue;
					}
					$def = $target['definitions'][ $key ] ?? null;
					if ( null !== $def && ( 'copy' === $mode ? $def->copy_allowed() : $def->link_allowed() ) ) {
						$keys[ $key ] = $key;
					}
				}
				$updates[ $target['kind'] ][ $target['type'] ][ $mode ] = array_values( $keys );
			}
		}
		$this->commands->update_field_selections( $updates );
	}
	public function render(): void {
		$targets = $this->enabled_targets();
		if ( array() === $targets ) {
			Settings_Page::empty_state( 'core-admin/link', __( 'No copy rules yet', 'presswow-multilanguage' ), __( 'Enable separate translations for a content type first.', 'presswow-multilanguage' ), Settings_Page::tab_url( 'content' ), __( 'Choose content types', 'presswow-multilanguage' ) );
			return;
		}
		$plan     = new Sync_Plan( $this->fields, $this->settings );
		$locked   = array_flip( $this->fields->attachment_locked_keys() );
		$copy_col = __( 'Copy to new translation', 'presswow-multilanguage' );
		$link_col = __( 'Keep synchronized', 'presswow-multilanguage' );
		Settings_Page::open_form( $this->slug() );
		foreach ( $targets as $target ) {
			$copy_fields = $plan->copy_fields( $target['kind'], $target['type'] );
			$link_fields = $plan->linked_fields( $target['kind'], $target['type'] );
			$mandatory   = 'attachment' === $target['kind'] ? $locked : array();
			printf( '<section class="pwmlang-fields"><h2>%1$s</h2><div class="pwmlang-table-wrap" tabindex="0" aria-label="%2$s"><table class="widefat striped pwmlang-fields-table"><thead><tr><th scope="col">%3$s</th><th scope="col">%4$s</th><th scope="col">%5$s</th></tr></thead><tbody>', esc_html( $target['label'] ), esc_attr( $target['label'] ), esc_html__( 'Field', 'presswow-multilanguage' ), esc_html( $copy_col ), esc_html( $link_col ) );
			foreach ( $target['definitions'] as $def ) {
				$key   = $def->key();
				$label = $def->label();
				echo '<tr><th scope="row">' . esc_html( $label ) . '</th>';
				/* translators: %s: Field label. */
				$this->render_cell( $copy_col, $def->copy_allowed(), "fields[{$target['kind']}][{$target['type']}][copy][]", $key, sprintf( __( 'Copy %s to a new translation', 'presswow-multilanguage' ), $label ), isset( $copy_fields[ $key ] ) );
				/* translators: %s: Field label. */
				$this->render_cell( $link_col, $def->link_allowed(), "fields[{$target['kind']}][{$target['type']}][link][]", $key, sprintf( __( 'Keep %s synchronized', 'presswow-multilanguage' ), $label ), isset( $link_fields[ $key ] ), isset( $mandatory[ $key ] ) );
				echo '</tr>';
			}
			echo '</tbody></table></div></section>';
		}
		echo '<p class="submit"><button class="button button-primary" type="submit" name="pwmlang_action" value="save_fields">' . esc_html__( 'Save field behavior', 'presswow-multilanguage' ) . '</button></p></form>';
	}
	/** @return array<int, array{kind: 'attachment'|'post'|'term', type: string, label: string, definitions: array<string, Field_Definition>}> */
	public function enabled_targets(): array {
		$targets = array();
		foreach ( $this->types->linked_post_types() as $type ) {
			$kind      = 'attachment' === $type ? 'attachment' : 'post';
			$targets[] = array(
				'kind'        => $kind,
				'type'        => $type,
				'label'       => (string) ( get_post_type_object( $type )?->labels->name ?? $type ),
				'definitions' => 'attachment' === $kind ? $this->fields->attachment_fields() : $this->fields->post_fields( $type ),
			);
		}
		foreach ( $this->types->linked_taxonomies() as $taxonomy ) {
			$object    = get_taxonomy( $taxonomy );
			$targets[] = array(
				'kind'        => 'term',
				'type'        => $taxonomy,
				'label'       => false === $object ? $taxonomy : (string) $object->labels->name,
				'definitions' => $this->fields->term_fields( $taxonomy ),
			);
		}
		return $targets;
	}
	private function render_cell( string $colname, bool $allowed, string $name, string $value, string $label, bool $checked, bool $disabled = false ): void {
		echo '<td data-colname="' . esc_attr( $colname ) . '">';
		echo ! $allowed
		? '<span aria-hidden="true">—</span><span class="screen-reader-text">' . esc_html__( 'Not available', 'presswow-multilanguage' ) . '</span></td>'
		: ( $disabled && $checked ? sprintf( '<input type="hidden" name="%1$s" value="%2$s">', esc_attr( $name ), esc_attr( $value ) ) : '' ) . sprintf( '<label class="pwmlang-checkbox"><input type="checkbox" name="%1$s" value="%2$s" %3$s %4$s> <span>%5$s</span></label></td>', esc_attr( $name ), esc_attr( $value ), checked( $checked, true, false ), disabled( $disabled, true, false ), esc_html( $label ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in sprintf above.
	}
}
