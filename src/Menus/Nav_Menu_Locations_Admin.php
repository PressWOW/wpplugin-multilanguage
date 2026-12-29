<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Menus;

use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Languages\Language;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use WP_Term;

final class Nav_Menu_Locations_Admin implements Hookable {

	public const SAVE_ACTION            = 'pwmlang_save_nav_menu_locations';
	public const LOCATIONS_NONCE_ACTION = 'pwmlang_save_nav_menu_locations';
	public const LOCATIONS_NONCE_NAME   = 'pwmlang_nav_menu_locations_nonce';
	public const EDIT_NONCE_ACTION      = 'pwmlang_edit_menu_locations';
	public const EDIT_NONCE_NAME        = 'pwmlang_edit_menu_locations_nonce';

	public function __construct( private Nav_Menu_Locations $locations, private Language_Catalog $languages ) {}

	public function register_hooks(): void {
		add_action( 'after_menu_locations_table', array( $this, 'render_manage_locations_table' ) );
		add_action( 'admin_post_' . self::SAVE_ACTION, array( $this, 'handle_manage_locations_save' ) );
		add_action( 'admin_notices', array( $this, 'render_updated_notice' ) );
		add_action( 'admin_footer-nav-menus.php', array( $this, 'render_edit_menu_locations' ) );
		add_action( 'wp_create_nav_menu', array( $this, 'handle_edit_menu_save' ), 10, 1 );
		add_action( 'wp_update_nav_menu', array( $this, 'handle_edit_menu_save' ), 10, 1 );
	}

	public function render_manage_locations_table(): void {
		$ctx = $this->render_context();
		if ( null === $ctx ) {
			return;
		}
		[ $registered, $non_default, $overrides ] = $ctx;
		$nav_menus                                = wp_get_nav_menus();
		$default_label                            = $this->languages->default()->native_name ?? __( 'Default language', 'presswow-multilanguage' );
		/* translators: %s: Default language native name. */
		$intro = sprintf( esc_html__( 'The table above controls the default language: %s. Assign alternate menus below for additional active languages.', 'presswow-multilanguage' ), esc_html( $default_label ) );
		/* translators: %s: Default language native name. */
		$fallback = sprintf( esc_html__( '— Fallback to default language: %s —', 'presswow-multilanguage' ), esc_html( $default_label ) );

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $intro is pre-escaped via esc_html__() and esc_html().
		printf( '<div id="pwmlang-menu-locations-wrap" class="pwmlang-menu-locations-wrap"><h2>%s</h2><p>%s</p><form method="post" action="%s"><input type="hidden" name="action" value="%s" />', esc_html__( 'Menu Locations by Language', 'presswow-multilanguage' ), $intro, esc_url( admin_url( 'admin-post.php' ) ), esc_attr( self::SAVE_ACTION ) );
		wp_nonce_field( self::LOCATIONS_NONCE_ACTION, self::LOCATIONS_NONCE_NAME );
		printf( '<table class="widefat fixed" id="pwmlang-menu-locations-table"><thead><tr><th scope="col" class="manage-column column-locations">%s</th><th scope="col" class="manage-column">%s</th><th scope="col" class="manage-column column-menus">%s</th></tr></thead><tbody>', esc_html__( 'Menu Location', 'presswow-multilanguage' ), esc_html__( 'Language', 'presswow-multilanguage' ), esc_html__( 'Assigned Menu', 'presswow-multilanguage' ) );
		foreach ( $registered as $location => $description ) {
			foreach ( $non_default as $language ) {
				$assigned = (int) ( $overrides[ $location ][ $language->code ] ?? 0 );
				$field_id = 'pwmlang-locations-' . $location . '-' . $language->code;
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $fallback is pre-escaped via esc_html__() and esc_html().
				printf( '<tr><td class="menu-location-title"><label for="%1$s">%2$s</label></td><td>%3$s</td><td class="menu-location-menus"><select name="pwmlang_menu_locations[%4$s][%5$s]" id="%1$s"><option value="0">%6$s</option>', esc_attr( $field_id ), esc_html( $description ), esc_html( $language->native_name ), esc_attr( $location ), esc_attr( $language->code ), $fallback );
				foreach ( $nav_menus as $menu ) {
					printf( '<option value="%s" %s>%s</option>', esc_attr( (string) $menu->term_id ), selected( $assigned, $menu->term_id, false ), esc_html( wp_html_excerpt( $menu->name, 40, '…' ) ) );
				}
				echo '</select></td></tr>';
			}
		}
		echo '</tbody></table><p class="button-controls wp-clearfix">';
		submit_button( __( 'Save Language Menu Locations', 'presswow-multilanguage' ), 'primary left', 'pwmlang_save_nav_menu_locations', false );
		echo '</p></form></div>';
	}

	public function handle_manage_locations_save(): void {
		if ( ! current_user_can( 'edit_theme_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage menu locations.', 'presswow-multilanguage' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::LOCATIONS_NONCE_ACTION, self::LOCATIONS_NONCE_NAME );
		$this->save_location_map( $this->submitted_locations() );
		wp_safe_redirect( admin_url( 'nav-menus.php?action=locations&pwmlang_locations_updated=1' ) );
		exit;
	}

	/** @param array<mixed, mixed> $submitted Submitted `pwmlang_menu_locations` array. */
	public function save_location_map( array $submitted ): void {
		$this->save_batch( $submitted, static fn( mixed $raw ): int => is_scalar( $raw ) ? absint( (string) $raw ) : 0 );
	}

	public function render_updated_notice(): void {
		global $pagenow;
		if ( 'nav-menus.php' === $pagenow && current_user_can( 'edit_theme_options' ) && '1' === $this->get_param( 'pwmlang_locations_updated' ) ) {
			wp_admin_notice(
				esc_html__( 'Language menu locations updated.', 'presswow-multilanguage' ),
				array(
					'type'        => 'success',
					'dismissible' => true,
				)
			);
		}
	}

	public function render_edit_menu_locations(): void {
		$ctx = current_theme_supports( 'menus' ) && 'locations' !== sanitize_key( $this->get_param( 'action' ) ) ? $this->render_context() : null;
		if ( null === $ctx ) {
			return;
		}
		global $nav_menu_selected_id;
		[ $registered, $non_default, $overrides ] = $ctx;
		$selected_id                              = is_numeric( $nav_menu_selected_id ?? null ) ? absint( $nav_menu_selected_id ) : 0;

		printf( '<template id="pwmlang-edit-menu-locations-template"><fieldset class="menu-settings-group pwmlang-menu-theme-locations"><legend class="menu-settings-group-name howto">%s</legend><input type="hidden" name="pwmlang_edit_menu_locations_present" value="1" />', esc_html__( 'Language menu locations', 'presswow-multilanguage' ) );
		wp_nonce_field( self::EDIT_NONCE_ACTION, self::EDIT_NONCE_NAME, false );
		foreach ( $registered as $location => $description ) {
			foreach ( $non_default as $language ) {
				$assigned   = (int) ( $overrides[ $location ][ $language->code ] ?? 0 );
				$other_menu = 0 < $assigned && $assigned !== $selected_id ? wp_get_nav_menu_object( $assigned ) : false;
				$field_id   = 'pwmlang-edit-locations-' . $location . '-' . $language->code;
				/* translators: 1: Menu location name. 2: Language native name. */
				$label = sprintf( esc_html__( '%1$s — %2$s', 'presswow-multilanguage' ), esc_html( $description ), esc_html( $language->native_name ) );
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $label is pre-escaped via esc_html__() and esc_html().
				printf( '<div class="menu-settings-input checkbox-input"><input type="checkbox" %1$s name="pwmlang_menu_locations[%2$s][%3$s]" id="%4$s" value="1" /><label for="%4$s">%5$s</label>', checked( 0 < $selected_id && $assigned === $selected_id, true, false ), esc_attr( $location ), esc_attr( $language->code ), esc_attr( $field_id ), $label );
				if ( $other_menu instanceof WP_Term ) {
					/* translators: %s: Menu name. */
					printf( '<span class="theme-location-set">%s</span>', sprintf( esc_html__( 'Currently set to: %s', 'presswow-multilanguage' ), esc_html( $other_menu->name ) ) );
				}
				echo '</div>';
			}
		}
		echo '</fieldset></template>';
		wp_print_inline_script_tag( '(()=>{const t=document.getElementById("pwmlang-edit-menu-locations-template"),g=document.querySelector("#update-nav-menu .menu-theme-locations");if(t&&g){g.after(t.content.cloneNode(true));t.remove();}})();' );
	}

	public function handle_edit_menu_save( mixed $menu_id ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Presence marker checked and nonce verified below.
		$nonce = is_numeric( $menu_id ) && 0 < (int) $menu_id && current_user_can( 'edit_theme_options' ) && ! empty( $_POST['pwmlang_edit_menu_locations_present'] ) && isset( $_POST[ self::EDIT_NONCE_NAME ] ) && is_scalar( $_POST[ self::EDIT_NONCE_NAME ] ) ? sanitize_text_field( wp_unslash( (string) $_POST[ self::EDIT_NONCE_NAME ] ) ) : '';
		if ( '' === $nonce || false === wp_verify_nonce( $nonce, self::EDIT_NONCE_ACTION ) ) {
			return;
		}
		$menu_id   = (int) $menu_id;
		$overrides = $this->locations->raw_overrides();
		$this->save_batch( $this->submitted_locations(), static fn( mixed $raw, string $loc, string $code ): ?int => ! empty( $raw ) ? $menu_id : ( (int) ( $overrides[ $loc ][ $code ] ?? 0 ) === $menu_id ? 0 : null ) );
	}

	/**
	 * @param array<mixed, mixed>                   $submitted
	 * @param callable(mixed, string, string): ?int $resolve
	 */
	private function save_batch( array $submitted, callable $resolve ): void {
		$batch       = array();
		$non_default = $this->non_default_active_languages();
		foreach ( array_keys( get_registered_nav_menus() ) as $location ) {
			$row = is_array( $submitted[ $location ] ?? null ) ? $submitted[ $location ] : array();
			foreach ( $non_default as $lang ) {
				$menu_id = $resolve( $row[ $lang->code ] ?? null, $location, $lang->code );
				if ( null !== $menu_id ) {
					$language = $lang->code;
					$batch[]  = compact( 'location', 'menu_id', 'language' );
				}
			}
		}
		$this->locations->set_locations_batch( $batch );
	}

	/** @return array{array<string, string>, array<int, Language>, array<string, array<string, int>>}|null */
	private function render_context(): ?array {
		$registered  = current_user_can( 'edit_theme_options' ) ? get_registered_nav_menus() : array();
		$non_default = array() !== $registered ? $this->non_default_active_languages() : array();
		return array() !== $non_default ? array( $registered, $non_default, $this->locations->raw_overrides() ) : null;
	}

	private function get_param( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Callers strictly compare or sanitize.
		return isset( $_GET[ $key ] ) && is_scalar( $_GET[ $key ] ) ? wp_unslash( (string) $_GET[ $key ] ) : '';
	}

	/** @return array<mixed, mixed> */
	private function submitted_locations(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Callers verify nonces and validate IDs per location/language.
		return isset( $_POST['pwmlang_menu_locations'] ) && is_array( $_POST['pwmlang_menu_locations'] ) ? wp_unslash( $_POST['pwmlang_menu_locations'] ) : array();
	}

	/** @return array<int, Language> */
	private function non_default_active_languages(): array {
		$default = $this->languages->default()?->code;
		return array_values( array_filter( $this->languages->all( true ), static fn( Language $language ): bool => $default !== $language->code ) );
	}
}
