<?php
/**
 * Shared settings form controls.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Admin\Settings;

use PressWOW\MultiLanguage\Admin\Settings_Page;

final class Form_View {

	public function open( string $tab ): void {
		printf(
			'<form method="post" action="%1$s"><input type="hidden" name="action" value="pwmlang_save_settings"><input type="hidden" name="tab" value="%2$s">',
			esc_url( admin_url( 'admin-post.php' ) ),
			esc_attr( $tab )
		);
		wp_nonce_field( Settings_Page::NONCE_ACTION );
	}

	public function close(): void {
		echo '</form>';
	}

	public function text_input( string $name, string $label, int $maxlength ): void {
		printf(
			'<label><span>%1$s</span><input type="text" name="%2$s" maxlength="%3$d" required></label>',
			esc_html( $label ),
			esc_attr( $name ),
			esc_attr( (string) $maxlength )
		);
	}

	public function checkbox( string $name, string $value, string $label, bool $checked, bool $disabled = false ): void {
		if ( $disabled && $checked ) {
			printf( '<input type="hidden" name="%1$s" value="%2$s">', esc_attr( $name ), esc_attr( $value ) );
		}
		printf(
			'<label class="pwmlang-checkbox"><input type="checkbox" name="%1$s" value="%2$s" %3$s %4$s> <span>%5$s</span></label>',
			esc_attr( $name ),
			esc_attr( $value ),
			checked( $checked, true, false ),
			disabled( $disabled, true, false ),
			esc_html( $label )
		);
	}

	/**
	 * @param array<string,string> $options Allowed values and labels.
	 */
	public function select( string $name, string $label, array $options, string $selected ): void {
		printf(
			'<label><span>%1$s</span><select name="%2$s">',
			esc_html( $label ),
			esc_attr( $name )
		);
		foreach ( $options as $value => $option_label ) {
			printf(
				'<option value="%1$s" %2$s>%3$s</option>',
				esc_attr( $value ),
				selected( $selected, $value, false ),
				esc_html( $option_label )
			);
		}
		echo '</select></label>';
	}
}
