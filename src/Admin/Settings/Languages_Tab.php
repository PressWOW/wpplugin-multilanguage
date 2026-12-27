<?php
/**
 * Languages settings tab.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Admin\Settings;

use PressWOW\MultiLanguage\Admin\Language_Deletion_Page;
use PressWOW\MultiLanguage\Languages\Flag_Registry;
use PressWOW\MultiLanguage\Languages\Language;
use PressWOW\MultiLanguage\Languages\Language_Catalog;

final class Languages_Tab implements Tab_Renderer {

	public function __construct(
		private Language_Catalog $languages,
		private Form_View $form,
		private Language_Preset_Catalog $presets = new Language_Preset_Catalog()
	) {}

	public function slug(): string {
		return 'languages';
	}

	public function label(): string {
		return __( 'Languages', 'presswow-multilanguage' );
	}

	public function render(): void {
		$languages    = $this->languages->all( false );
		$flags        = new Flag_Registry();
		$default_code = $this->languages->default()?->code;

		if ( array() === $languages ) {
			$this->render_empty_state();
		} else {
			$this->render_language_table( $languages, $flags, $default_code );
		}
		$this->render_add_language( $flags, array() === $languages );
	}

	/** @param array<string, Language> $languages */
	private function render_language_table( array $languages, Flag_Registry $flags, ?string $default_code ): void {
		?>
		<div data-pwmlang-language-settings>
			<div class="notice inline pwmlang-settings-save-status" data-pwmlang-settings-status role="status" tabindex="-1" hidden><p></p></div>
		<div class="pwmlang-table-wrap" tabindex="0" aria-label="<?php esc_attr_e( 'Configured languages', 'presswow-multilanguage' ); ?>">
			<table class="wp-list-table widefat striped table-view-list pwmlang-languages" data-pwmlang-language-order>
				<caption class="screen-reader-text"><?php esc_html_e( 'Configured languages', 'presswow-multilanguage' ); ?></caption>
				<thead><tr><th scope="col" class="pwmlang-column-order"><span class="screen-reader-text"><?php esc_html_e( 'Order', 'presswow-multilanguage' ); ?></span></th><th scope="col" class="column-primary"><?php esc_html_e( 'Language', 'presswow-multilanguage' ); ?></th><th scope="col"><?php esc_html_e( 'Locale', 'presswow-multilanguage' ); ?></th><th scope="col" class="pwmlang-column-state"><?php esc_html_e( 'Active', 'presswow-multilanguage' ); ?></th><th scope="col" class="pwmlang-column-state"><?php esc_html_e( 'Default', 'presswow-multilanguage' ); ?></th><th scope="col"><?php esc_html_e( 'Actions', 'presswow-multilanguage' ); ?></th></tr></thead>
				<tbody>
		<?php foreach ( $languages as $language ) : ?>
					<tr id="pwmlang-language-<?php echo esc_attr( $language->code ); ?>" data-pwmlang-language-row="<?php echo esc_attr( $language->code ); ?>">
						<td class="pwmlang-column-order">
			<?php /* translators: %s: Language name. */ ?>
							<button type="button" class="button-link pwmlang-drag-handle" data-pwmlang-drag-handle aria-label="<?php echo esc_attr( sprintf( __( 'Drag to reorder %s', 'presswow-multilanguage' ), $language->name ) ); ?>"><span class="dashicons dashicons-menu" aria-hidden="true"></span></button>
							<input type="hidden" name="language_order[]" value="<?php echo esc_attr( $language->code ); ?>">
						</td>
						<td class="column-primary" data-colname="<?php esc_attr_e( 'Language', 'presswow-multilanguage' ); ?>">
							<div class="pwmlang-language-name">
			<?php $this->render_flag( $flags, $language->flag, $language->name ); ?>
								<span><strong data-pwmlang-language-native><?php echo esc_html( $language->native_name ); ?></strong><span class="pwmlang-language-meta" data-pwmlang-language-meta><?php echo esc_html( $language->name . ' · ' . strtoupper( $language->code ) ); ?></span></span>
							</div>
							<button type="button" class="toggle-row"><span class="screen-reader-text"><?php esc_html_e( 'Show more details', 'presswow-multilanguage' ); ?></span></button>
						</td>
						<td data-colname="<?php esc_attr_e( 'Locale', 'presswow-multilanguage' ); ?>"><code data-pwmlang-language-locale><?php echo esc_html( $language->locale ); ?></code></td>
			<?php /* translators: %s: Language name. */ ?>
						<td class="pwmlang-column-state" data-colname="<?php esc_attr_e( 'Active', 'presswow-multilanguage' ); ?>"><input type="checkbox" name="active[]" value="<?php echo esc_attr( $language->code ); ?>" <?php checked( $language->active ); ?> data-pwmlang-active-language="<?php echo esc_attr( $language->code ); ?>" aria-label="<?php echo esc_attr( sprintf( __( '%s active', 'presswow-multilanguage' ), $language->name ) ); ?>"></td>
			<?php /* translators: %s: Language name. */ ?>
						<td class="pwmlang-column-state" data-colname="<?php esc_attr_e( 'Default', 'presswow-multilanguage' ); ?>"><input type="radio" name="default_language" value="<?php echo esc_attr( $language->code ); ?>" <?php checked( $default_code, $language->code ); ?> data-pwmlang-default-language="<?php echo esc_attr( $language->code ); ?>" aria-label="<?php echo esc_attr( sprintf( __( 'Use %s as default', 'presswow-multilanguage' ), $language->name ) ); ?>"></td>
						<td data-colname="<?php esc_attr_e( 'Actions', 'presswow-multilanguage' ); ?>"><button type="button" class="button-link" data-pwmlang-edit-language="<?php echo esc_attr( $language->code ); ?>" aria-expanded="false" aria-controls="pwmlang-language-editor-<?php echo esc_attr( $language->code ); ?>"><?php esc_html_e( 'Edit', 'presswow-multilanguage' ); ?></button></td>
					</tr>
					<tr id="pwmlang-language-editor-<?php echo esc_attr( $language->code ); ?>" class="pwmlang-language-editor" data-pwmlang-language-editor="<?php echo esc_attr( $language->code ); ?>">
						<td colspan="6"><?php $this->render_language_editor( $language, $flags, $default_code ); ?></td>
					</tr>
		<?php endforeach; ?>
				</tbody>
				<tfoot><tr><th scope="col" class="pwmlang-column-order"><span class="screen-reader-text"><?php esc_html_e( 'Order', 'presswow-multilanguage' ); ?></span></th><th scope="col" class="column-primary"><?php esc_html_e( 'Language', 'presswow-multilanguage' ); ?></th><th scope="col"><?php esc_html_e( 'Locale', 'presswow-multilanguage' ); ?></th><th scope="col" class="pwmlang-column-state"><?php esc_html_e( 'Active', 'presswow-multilanguage' ); ?></th><th scope="col" class="pwmlang-column-state"><?php esc_html_e( 'Default', 'presswow-multilanguage' ); ?></th><th scope="col"><?php esc_html_e( 'Actions', 'presswow-multilanguage' ); ?></th></tr></tfoot>
			</table>
		</div>
		</div>
		<?php
	}

	private function render_language_editor( Language $language, Flag_Registry $flags, ?string $default_code ): void {
		$prefix = 'languages[' . $language->code . ']';
		?>
		<div class="pwmlang-inline-editor">
			<div class="pwmlang-form-grid">
		<?php /* translators: %s: Language name. */ ?>
		<?php $this->text_field( $prefix . '[code]', __( 'Language URL code', 'presswow-multilanguage' ), $language->code, 2, sprintf( __( '%s code', 'presswow-multilanguage' ), $language->name ) ); ?>
		<?php /* translators: %s: Language name. */ ?>
		<?php $this->text_field( $prefix . '[locale]', __( 'WordPress locale', 'presswow-multilanguage' ), $language->locale, 32, sprintf( __( '%s locale', 'presswow-multilanguage' ), $language->name ) ); ?>
		<?php /* translators: %s: Language name. */ ?>
		<?php $this->text_field( $prefix . '[name]', __( 'English name', 'presswow-multilanguage' ), $language->name, 100, sprintf( __( '%s name', 'presswow-multilanguage' ), $language->name ) ); ?>
		<?php /* translators: %s: Language name. */ ?>
		<?php $this->text_field( $prefix . '[native_name]', __( 'Name in this language', 'presswow-multilanguage' ), $language->native_name, 100, sprintf( __( '%s native name', 'presswow-multilanguage' ), $language->name ) ); ?>
		<?php
		$this->select_field(
			$prefix . '[direction]',
			__( 'Text direction', 'presswow-multilanguage' ),
			array(
				'ltr' => __( 'Left to right', 'presswow-multilanguage' ),
				'rtl' => __( 'Right to left', 'presswow-multilanguage' ),
			),
			$language->direction,
			/* translators: %s: Language name. */
			sprintf( __( '%s direction', 'presswow-multilanguage' ), $language->name )
		);
		?>
		<?php /* translators: %s: Language name. */ ?>
		<?php $this->flag_field( $prefix . '[flag]', $language->flag, $flags, sprintf( __( '%s flag', 'presswow-multilanguage' ), $language->name ) ); ?>
			</div>
			<div class="pwmlang-inline-editor__footer">
				<button type="button" class="button button-primary" data-pwmlang-save-language="<?php echo esc_attr( $language->code ); ?>"><?php esc_html_e( 'Done', 'presswow-multilanguage' ); ?></button>
				<p class="description pwmlang-delete-language-note" data-pwmlang-default-delete-note="<?php echo esc_attr( $language->code ); ?>" <?php echo $default_code === $language->code ? '' : 'hidden'; ?>><?php esc_html_e( 'Choose another default language before deleting this language.', 'presswow-multilanguage' ); ?></p>
				<a class="button-link button-link-delete" data-pwmlang-delete-language="<?php echo esc_attr( $language->code ); ?>" href="<?php echo esc_url( Language_Deletion_Page::url( $language->code ) ); ?>" <?php echo $default_code === $language->code ? 'hidden' : ''; ?>><?php esc_html_e( 'Delete language', 'presswow-multilanguage' ); ?></a>
			</div>
		</div>
		<?php
	}

	private function render_add_language( Flag_Registry $flags, bool $open ): void {
		?>
		<details class="pwmlang-add-language" <?php echo $open ? 'open' : ''; ?>>
			<summary class="button button-primary"><?php esc_html_e( 'Add language', 'presswow-multilanguage' ); ?></summary>
			<div class="pwmlang-add-language__body">
		<?php $this->form->open( $this->slug() ); ?>
				<label class="pwmlang-preset-field" for="pwmlang-language-preset"><span><?php esc_html_e( 'Choose a language', 'presswow-multilanguage' ); ?></span>
					<select id="pwmlang-language-preset" name="language[preset]" data-pwmlang-language-preset required>
						<option value=""><?php esc_html_e( 'Select a language…', 'presswow-multilanguage' ); ?></option>
		<?php
		foreach ( $this->presets->groups() as $group ) :
			?>
			<optgroup label="<?php echo esc_attr( $group['label'] ); ?>">
			<?php
			foreach ( $group['choices'] as $key => $choice ) :
				?>
				<option value="<?php echo esc_attr( $key ); ?>" data-language="<?php echo esc_attr( wp_json_encode( $choice ) ); ?>"><?php echo esc_html( $choice['label'] ); ?></option><?php endforeach; ?>
						</optgroup><?php endforeach; ?>
						<option value="custom"><?php esc_html_e( 'Custom language', 'presswow-multilanguage' ); ?></option>
					</select>
				</label>
				<details class="pwmlang-language-details" data-pwmlang-language-details>
					<summary><?php esc_html_e( 'Advanced settings', 'presswow-multilanguage' ); ?></summary>
					<div class="pwmlang-form-grid">
		<?php $this->text_field( 'language[code]', __( 'Language URL code', 'presswow-multilanguage' ), '', 2, __( 'Language URL code', 'presswow-multilanguage' ), 'de' ); ?>
		<?php $this->text_field( 'language[locale]', __( 'WordPress locale', 'presswow-multilanguage' ), '', 32, __( 'WordPress locale', 'presswow-multilanguage' ), 'de_CH' ); ?>
		<?php $this->text_field( 'language[name]', __( 'English name', 'presswow-multilanguage' ), '', 100, __( 'English name', 'presswow-multilanguage' ), 'German' ); ?>
		<?php $this->text_field( 'language[native_name]', __( 'Name in this language', 'presswow-multilanguage' ), '', 100, __( 'Name in this language', 'presswow-multilanguage' ), 'Deutsch' ); ?>
		<?php
		$this->select_field(
			'language[direction]',
			__( 'Text direction', 'presswow-multilanguage' ),
			array(
				'ltr' => __( 'Left to right', 'presswow-multilanguage' ),
				'rtl' => __( 'Right to left', 'presswow-multilanguage' ),
			),
			'ltr',
			__( 'Text direction', 'presswow-multilanguage' )
		);
		?>
		<?php $this->flag_field( 'language[flag]', '', $flags, __( 'Flag', 'presswow-multilanguage' ) ); ?>
					</div>
				</details>
				<label class="pwmlang-checkbox pwmlang-add-language__active"><input type="checkbox" name="language[active]" value="1" checked> <span><?php esc_html_e( 'Activate this language', 'presswow-multilanguage' ); ?></span></label>
				<p class="submit"><button class="button button-primary" type="submit" name="pwmlang_action" value="add_language"><?php esc_html_e( 'Add language', 'presswow-multilanguage' ); ?></button></p>
		<?php $this->form->close(); ?>
			</div>
		</details>
		<?php
	}

	private function render_empty_state(): void {
		echo '<div class="pwmlang-empty-state"><span class="dashicons dashicons-translation" aria-hidden="true"></span><h2>' . esc_html__( 'Add your first language', 'presswow-multilanguage' ) . '</h2><p>' . esc_html__( 'Choose a language below to start.', 'presswow-multilanguage' ) . '</p></div>';
	}

	private function render_flag( Flag_Registry $flags, string $flag, string $name ): void {
		$url = $flags->path( $flag );
		if ( '' !== $url ) {
			/* translators: %s: Language name. */
			printf( '<img class="pwmlang-flag" src="%1$s" alt="%2$s">', esc_url( $url ), esc_attr( sprintf( __( '%s flag', 'presswow-multilanguage' ), $name ) ) );
			return;
		}
		echo '<span class="pwmlang-flag pwmlang-flag--empty" aria-hidden="true"></span>';
	}

	private function text_field( string $name, string $label, string $value, int $maxlength, string $aria_label, string $placeholder = '' ): void {
		printf( '<label><span>%1$s</span><input type="text" name="%2$s" value="%3$s" maxlength="%4$s" aria-label="%5$s" placeholder="%6$s"></label>', esc_html( $label ), esc_attr( $name ), esc_attr( $value ), esc_attr( (string) $maxlength ), esc_attr( $aria_label ), esc_attr( $placeholder ) );
	}

	/** @param array<string, string> $options */
	private function select_field( string $name, string $label, array $options, string $selected_value, string $aria_label ): void {
		printf( '<label><span>%1$s</span><select name="%2$s" aria-label="%3$s">', esc_html( $label ), esc_attr( $name ), esc_attr( $aria_label ) );
		foreach ( $options as $value => $option_label ) {
			printf( '<option value="%1$s" %2$s>%3$s</option>', esc_attr( $value ), selected( $selected_value, $value, false ), esc_html( $option_label ) );
		}
		echo '</select></label>';
	}

	private function flag_field( string $name, string $selected_flag, Flag_Registry $flags, string $aria_label ): void {
		$field_id = 'pwmlang-flag-' . substr( md5( $name ), 0, 10 );
		?>
		<fieldset class="pwmlang-flag-picker" aria-label="<?php echo esc_attr( $aria_label ); ?>">
			<legend><?php esc_html_e( 'Flag', 'presswow-multilanguage' ); ?></legend>
			<div class="pwmlang-flag-picker__options">
				<label class="pwmlang-flag-option" for="<?php echo esc_attr( $field_id . '-none' ); ?>">
					<input id="<?php echo esc_attr( $field_id . '-none' ); ?>" type="radio" name="<?php echo esc_attr( $name ); ?>" value="" <?php checked( '', $selected_flag ); ?>>
					<span class="pwmlang-flag-option__preview pwmlang-flag-option__preview--empty" aria-hidden="true"></span>
					<span class="pwmlang-flag-option__label"><?php esc_html_e( 'No flag', 'presswow-multilanguage' ); ?></span>
				</label>
		<?php
		foreach ( $flags->identifiers() as $flag ) {
			$option_id = $field_id . '-' . $flag;
			?>
				<label class="pwmlang-flag-option" for="<?php echo esc_attr( $option_id ); ?>">
					<input id="<?php echo esc_attr( $option_id ); ?>" type="radio" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $flag ); ?>" <?php checked( $selected_flag, $flag ); ?>>
					<img class="pwmlang-flag-option__preview" src="<?php echo esc_url( $flags->path( $flag ) ); ?>" alt="">
					<span class="pwmlang-flag-option__label"><?php echo esc_html( strtoupper( $flag ) ); ?></span>
				</label>
			<?php
		}
		?>
			</div>
		</fieldset>
		<?php
	}
}
