<?php
/**
 * Languages settings tab and add-language form handler.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Admin\Settings;

use DomainException;
use PressWOW\MultiLanguage\Admin\Language_Deletion_Page;
use PressWOW\MultiLanguage\Admin\Settings_Page;
use PressWOW\MultiLanguage\Languages\Flag_Registry;
use PressWOW\MultiLanguage\Languages\Language;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Settings\Settings_Commands;

final class Languages_Tab implements Settings_Tab {

	public function __construct( private Language_Catalog $languages, private Settings_Commands $commands, private Language_Preset_Catalog $presets = new Language_Preset_Catalog() ) {}

	public function slug(): string {
		return 'languages';
	}

	public function label(): string {
		return __( 'Languages', 'presswow-multilanguage' );
	}

	public function process( string $action ): void {
		if ( 'add_language' !== $action ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped at the output boundary.
			throw new DomainException( __( 'The requested language action is invalid.', 'presswow-multilanguage' ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Settings_Page verifies the nonce before dispatch.
		$input = is_array( $_POST['language'] ?? null ) ? wp_unslash( $_POST['language'] ) : array();
		foreach ( $this->presets->find( is_scalar( $input['preset'] ?? null ) ? sanitize_key( (string) $input['preset'] ) : '' ) ?? array() as $key => $value ) {
			if ( ! isset( $input[ $key ] ) || ! is_scalar( $input[ $key ] ) || '' === trim( (string) $input[ $key ] ) ) {
				$input[ $key ] = $value;
			}
		}
		$this->commands->add_language(
			array(
				'code'        => sanitize_key( (string) ( $input['code'] ?? '' ) ),
				'locale'      => sanitize_text_field( (string) ( $input['locale'] ?? '' ) ),
				'name'        => sanitize_text_field( (string) ( $input['name'] ?? '' ) ),
				'native_name' => sanitize_text_field( (string) ( $input['native_name'] ?? '' ) ),
				'direction'   => 'rtl' === ( $input['direction'] ?? '' ) ? 'rtl' : 'ltr',
				'position'    => absint( $input['position'] ?? 0 ),
				'active'      => ! empty( $input['active'] ),
				'flag'        => sanitize_key( (string) ( $input['flag'] ?? '' ) ),
			)
		);
	}

	public function render(): void {
		$languages = $this->languages->all( false );
		$flags     = new Flag_Registry();
		if ( array() === $languages ) {
			Settings_Page::empty_state( 'core-admin/language', __( 'Add your first language', 'presswow-multilanguage' ), __( 'Choose a language below to start.', 'presswow-multilanguage' ) );
		} else {
			$this->render_language_table( $languages, $flags, $this->languages->default()?->code );
		}
		$this->render_add_language( $flags, array() === $languages );
	}

	/** @param array<string, Language> $languages */
	private function render_language_table( array $languages, Flag_Registry $flags, ?string $default_code ): void {
		$drag_icon = wp_get_icon( 'core-admin/menu', array( 'size' => 20 ) );
		$columns   = '<tr><th scope="col" class="pwmlang-column-order"><span class="screen-reader-text">' . esc_html__( 'Order', 'presswow-multilanguage' ) . '</span></th><th scope="col" class="column-primary">' . esc_html__( 'Language', 'presswow-multilanguage' ) . '</th><th scope="col">' . esc_html__( 'Locale', 'presswow-multilanguage' ) . '</th><th scope="col" class="pwmlang-column-state">' . esc_html__( 'Active', 'presswow-multilanguage' ) . '</th><th scope="col" class="pwmlang-column-state">' . esc_html__( 'Default', 'presswow-multilanguage' ) . '</th><th scope="col">' . esc_html__( 'Actions', 'presswow-multilanguage' ) . '</th></tr>';
		$caption   = __( 'Configured languages', 'presswow-multilanguage' );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $columns escaped above.
		echo '<div data-pwmlang-language-settings><div class="notice inline pwmlang-settings-save-status" data-pwmlang-settings-status role="status" tabindex="-1" hidden><p></p></div><div class="pwmlang-table-wrap" tabindex="0" aria-label="' . esc_attr( $caption ) . '"><table class="wp-list-table widefat striped table-view-list pwmlang-languages" data-pwmlang-language-order><caption class="screen-reader-text">' . esc_html( $caption ) . '</caption><thead>' . $columns . '</thead><tbody>';
		foreach ( $languages as $language ) {
			$code       = $language->code;
			$is_default = $default_code === $code;
			$flag_url   = $flags->path( $language->flag );
			/* translators: %s: Language name. */
			$flag_html = '' !== $flag_url ? sprintf( '<img class="pwmlang-flag" src="%1$s" alt="%2$s">', esc_url( $flag_url ), esc_attr( sprintf( __( '%s flag', 'presswow-multilanguage' ), $language->name ) ) ) : '<span class="pwmlang-flag pwmlang-flag--empty" aria-hidden="true"></span>';
			/* translators: %s: Language name. */
			printf( '<tr id="pwmlang-language-%1$s" data-pwmlang-language-row="%1$s"><td class="pwmlang-column-order"><button type="button" class="button-link pwmlang-drag-handle" data-pwmlang-drag-handle aria-label="%2$s"><span class="pwmlang-icon" aria-hidden="true">%3$s</span></button></td><td class="column-primary" data-colname="%4$s"><div class="pwmlang-language-name">%5$s<span><strong data-pwmlang-language-native>%6$s</strong><span class="pwmlang-language-meta" data-pwmlang-language-meta>%7$s</span></span></div><button type="button" class="toggle-row"><span class="screen-reader-text">%8$s</span></button></td><td data-colname="%9$s"><code data-pwmlang-language-locale>%10$s</code></td><td class="pwmlang-column-state" data-colname="%11$s"><input type="checkbox" name="active[]" value="%1$s" %12$s data-pwmlang-active-language="%1$s" aria-label="%13$s"></td><td class="pwmlang-column-state" data-colname="%14$s"><input type="radio" name="default_language" value="%1$s" %15$s data-pwmlang-default-language="%1$s" aria-label="%16$s"></td><td data-colname="%17$s"><button type="button" class="button-link" data-pwmlang-edit-language="%1$s" aria-expanded="false" aria-controls="pwmlang-language-editor-%1$s">%18$s</button></td></tr><tr id="pwmlang-language-editor-%1$s" class="pwmlang-language-editor" data-pwmlang-language-editor="%1$s"><td colspan="6"><div class="pwmlang-inline-editor"><div class="pwmlang-form-grid">', esc_attr( $code ), esc_attr( sprintf( __( 'Drag to reorder %s', 'presswow-multilanguage' ), $language->name ) ), $drag_icon, esc_attr__( 'Language', 'presswow-multilanguage' ), $flag_html, esc_html( $language->native_name ), esc_html( $language->name . ' · ' . strtoupper( $code ) ), esc_html__( 'Show more details', 'presswow-multilanguage' ), esc_attr__( 'Locale', 'presswow-multilanguage' ), esc_html( $language->locale ), esc_attr__( 'Active', 'presswow-multilanguage' ), checked( $language->active, true, false ), esc_attr( sprintf( __( '%s active', 'presswow-multilanguage' ), $language->name ) ), esc_attr__( 'Default', 'presswow-multilanguage' ), checked( $default_code, $code, false ), esc_attr( sprintf( __( 'Use %s as default', 'presswow-multilanguage' ), $language->name ) ), esc_attr__( 'Actions', 'presswow-multilanguage' ), esc_html__( 'Edit', 'presswow-multilanguage' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $drag_icon is core SVG and $flag_html is escaped above.
			$this->render_fields( 'languages[' . $code . ']', $flags, $language );
			printf( '</div><div class="pwmlang-inline-editor__footer"><button type="button" class="button button-primary" data-pwmlang-save-language="%1$s">%2$s</button><p class="description pwmlang-delete-language-note" data-pwmlang-default-delete-note="%1$s" %3$s>%4$s</p><a class="button-link button-link-delete" data-pwmlang-delete-language="%1$s" href="%5$s" %6$s>%7$s</a></div></div></td></tr>', esc_attr( $code ), esc_html__( 'Done', 'presswow-multilanguage' ), $is_default ? '' : 'hidden', esc_html__( 'Choose another default language before deleting this language.', 'presswow-multilanguage' ), esc_url( Language_Deletion_Page::url( $code ) ), $is_default ? 'hidden' : '', esc_html__( 'Delete language', 'presswow-multilanguage' ) );
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $columns escaped above.
		echo '</tbody><tfoot>' . $columns . '</tfoot></table></div></div>';
	}

	private function render_add_language( Flag_Registry $flags, bool $open ): void {
		echo '<details class="pwmlang-add-language"' . ( $open ? ' open' : '' ) . '><summary class="button button-primary">' . esc_html__( 'Add language', 'presswow-multilanguage' ) . '</summary><div class="pwmlang-add-language__body">';
		Settings_Page::open_form( $this->slug() );
		echo '<label class="pwmlang-preset-field" for="pwmlang-language-preset"><span>' . esc_html__( 'Choose a language', 'presswow-multilanguage' ) . '</span><select id="pwmlang-language-preset" name="language[preset]" data-pwmlang-language-preset required><option value="">' . esc_html__( 'Select a language…', 'presswow-multilanguage' ) . '</option>';
		foreach ( $this->presets->groups() as $group ) {
			echo '<optgroup label="' . esc_attr( $group['label'] ) . '">';
			foreach ( $group['choices'] as $key => $choice ) {
				printf( '<option value="%1$s" data-language="%2$s">%3$s</option>', esc_attr( $key ), esc_attr( (string) wp_json_encode( $choice ) ), esc_html( $choice['label'] ) );
			}
			echo '</optgroup>';
		}
		echo '<option value="custom">' . esc_html__( 'Custom language', 'presswow-multilanguage' ) . '</option></select></label><details class="pwmlang-language-details" data-pwmlang-language-details><summary>' . esc_html__( 'Advanced settings', 'presswow-multilanguage' ) . '</summary><div class="pwmlang-form-grid">';
		$this->render_fields( 'language', $flags );
		echo '</div></details><label class="pwmlang-checkbox pwmlang-add-language__active"><input type="checkbox" name="language[active]" value="1" checked> <span>' . esc_html__( 'Activate this language', 'presswow-multilanguage' ) . '</span></label><p class="submit"><button class="button button-primary" type="submit" name="pwmlang_action" value="add_language">' . esc_html__( 'Add language', 'presswow-multilanguage' ) . '</button></p></form></div></details>';
	}

	private function render_fields( string $prefix, Flag_Registry $flags, ?Language $language = null ): void {
		$name = $language?->name;
		$text = array(
			/* translators: %s: Language name. */
			array( 'code', __( 'Language URL code', 'presswow-multilanguage' ), $language->code ?? '', 2, null === $name ? __( 'Language URL code', 'presswow-multilanguage' ) : sprintf( __( '%s code', 'presswow-multilanguage' ), $name ), null === $name ? 'de' : '' ),
			/* translators: %s: Language name. */
			array( 'locale', __( 'WordPress locale', 'presswow-multilanguage' ), $language->locale ?? '', 32, null === $name ? __( 'WordPress locale', 'presswow-multilanguage' ) : sprintf( __( '%s locale', 'presswow-multilanguage' ), $name ), null === $name ? 'de_CH' : '' ),
			/* translators: %s: Language name. */
			array( 'name', __( 'English name', 'presswow-multilanguage' ), $language->name ?? '', 100, null === $name ? __( 'English name', 'presswow-multilanguage' ) : sprintf( __( '%s name', 'presswow-multilanguage' ), $name ), null === $name ? 'German' : '' ),
			/* translators: %s: Language name. */
			array( 'native_name', __( 'Name in this language', 'presswow-multilanguage' ), $language->native_name ?? '', 100, null === $name ? __( 'Name in this language', 'presswow-multilanguage' ) : sprintf( __( '%s native name', 'presswow-multilanguage' ), $name ), null === $name ? 'Deutsch' : '' ),
		);
		foreach ( $text as [ $key, $label, $value, $max, $aria, $placeholder ] ) {
			printf( '<label><span>%1$s</span><input type="text" name="%2$s" value="%3$s" maxlength="%4$s" aria-label="%5$s" placeholder="%6$s"></label>', esc_html( $label ), esc_attr( "{$prefix}[{$key}]" ), esc_attr( $value ), esc_attr( (string) $max ), esc_attr( $aria ), esc_attr( $placeholder ) );
		}
		/* translators: %s: Language name. */
		printf( '<label><span>%1$s</span><select name="%2$s" aria-label="%3$s"><option value="ltr" %4$s>%5$s</option><option value="rtl" %6$s>%7$s</option></select></label>', esc_html__( 'Text direction', 'presswow-multilanguage' ), esc_attr( "{$prefix}[direction]" ), esc_attr( null === $name ? __( 'Text direction', 'presswow-multilanguage' ) : sprintf( __( '%s direction', 'presswow-multilanguage' ), $name ) ), selected( $language->direction ?? 'ltr', 'ltr', false ), esc_html__( 'Left to right', 'presswow-multilanguage' ), selected( $language->direction ?? 'ltr', 'rtl', false ), esc_html__( 'Right to left', 'presswow-multilanguage' ) );
		$flag_name = "{$prefix}[flag]";
		$selected  = $language->flag ?? '';
		$field_id  = 'pwmlang-flag-' . substr( md5( $flag_name ), 0, 10 );
		/* translators: %s: Language name. */
		echo '<fieldset class="pwmlang-flag-picker" aria-label="' . esc_attr( null === $name ? __( 'Flag', 'presswow-multilanguage' ) : sprintf( __( '%s flag', 'presswow-multilanguage' ), $name ) ) . '"><legend>' . esc_html__( 'Flag', 'presswow-multilanguage' ) . '</legend><div class="pwmlang-flag-picker__options">';
		foreach ( array_merge( array( '' ), $flags->identifiers() ) as $flag ) {
			$preview = '' === $flag ? '<span class="pwmlang-flag-option__preview pwmlang-flag-option__preview--empty" aria-hidden="true"></span>' : sprintf( '<img class="pwmlang-flag-option__preview" src="%s" alt="">', esc_url( $flags->path( $flag ) ) );
			printf( '<label class="pwmlang-flag-option" for="%1$s"><input id="%1$s" type="radio" name="%2$s" value="%3$s" %4$s>%5$s<span class="pwmlang-flag-option__label">%6$s</span></label>', esc_attr( $field_id . '-' . ( '' === $flag ? 'none' : $flag ) ), esc_attr( $flag_name ), esc_attr( $flag ), checked( $selected, $flag, false ), $preview, esc_html( '' === $flag ? __( 'No flag', 'presswow-multilanguage' ) : strtoupper( $flag ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $preview escaped above.
		}
		echo '</div></fieldset>';
	}
}
