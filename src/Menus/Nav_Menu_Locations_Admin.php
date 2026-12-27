<?php
/**
 * Administration UI for per-language classic navigation menu locations.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Menus;

use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Languages\Language;
use PressWOW\MultiLanguage\Languages\Language_Catalog;

/**
 * Exposes per-language menu location controls on Appearance -> Menus.
 */
final class Nav_Menu_Locations_Admin implements Hookable {

	public const SAVE_ACTION = 'pwmlang_save_nav_menu_locations';

	public const LOCATIONS_NONCE_ACTION = 'pwmlang_save_nav_menu_locations';

	public const LOCATIONS_NONCE_NAME = 'pwmlang_nav_menu_locations_nonce';

	public const EDIT_NONCE_ACTION = 'pwmlang_edit_menu_locations';

	public const EDIT_NONCE_NAME = 'pwmlang_edit_menu_locations_nonce';

	public function __construct(
		private Nav_Menu_Locations $locations,
		private Language_Catalog $languages
	) {}

	public function register_hooks(): void {
		add_action( 'after_menu_locations_table', array( $this, 'render_manage_locations_table' ) );
		add_action( 'admin_post_' . self::SAVE_ACTION, array( $this, 'handle_manage_locations_save' ) );
		add_action( 'admin_notices', array( $this, 'render_updated_notice' ) );
		add_action( 'admin_footer-nav-menus.php', array( $this, 'render_edit_menu_locations' ) );
		add_action( 'wp_create_nav_menu', array( $this, 'handle_edit_menu_save' ), 10, 1 );
		add_action( 'wp_update_nav_menu', array( $this, 'handle_edit_menu_save' ), 10, 1 );
	}

	/**
	 * Render per-language location dropdowns below WordPress's Manage Locations table.
	 */
	public function render_manage_locations_table(): void {
		if ( ! current_user_can( 'edit_theme_options' ) ) {
			return;
		}
		$registered  = get_registered_nav_menus();
		$non_default = $this->non_default_active_languages();
		if ( array() === $registered || array() === $non_default ) {
			return;
		}
		$nav_menus     = wp_get_nav_menus();
		$overrides     = $this->locations->raw_overrides();
		$default       = $this->languages->default();
		$default_label = null === $default ? __( 'Default language', 'presswow-multilanguage' ) : $default->native_name;
		?>
		<div id="pwmlang-menu-locations-wrap" class="pwmlang-menu-locations-wrap">
			<h2><?php esc_html_e( 'Menu Locations by Language', 'presswow-multilanguage' ); ?></h2>
			<p>
		<?php
		printf(
					/* translators: %s: Default language native name. */
			esc_html__( 'The table above controls the default language: %s. Assign alternate menus below for additional active languages.', 'presswow-multilanguage' ),
			esc_html( $default_label )
		);
		?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::SAVE_ACTION ); ?>" />
		<?php wp_nonce_field( self::LOCATIONS_NONCE_ACTION, self::LOCATIONS_NONCE_NAME ); ?>
				<table class="widefat fixed" id="pwmlang-menu-locations-table">
					<thead>
						<tr>
							<th scope="col" class="manage-column column-locations"><?php esc_html_e( 'Menu Location', 'presswow-multilanguage' ); ?></th>
							<th scope="col" class="manage-column"><?php esc_html_e( 'Language', 'presswow-multilanguage' ); ?></th>
							<th scope="col" class="manage-column column-menus"><?php esc_html_e( 'Assigned Menu', 'presswow-multilanguage' ); ?></th>
						</tr>
					</thead>
					<tbody>
		<?php foreach ( $registered as $location => $description ) : ?>
			<?php foreach ( $non_default as $language ) : ?>
				<?php
				$assigned = (int) ( $overrides[ $location ][ $language->code ] ?? 0 );
				$field_id = 'pwmlang-locations-' . $location . '-' . $language->code;
				?>
								<tr>
									<td class="menu-location-title">
										<label for="<?php echo esc_attr( $field_id ); ?>"><?php echo esc_html( $description ); ?></label>
									</td>
									<td><?php echo esc_html( $language->native_name ); ?></td>
									<td class="menu-location-menus">
										<select name="pwmlang_menu_locations[<?php echo esc_attr( $location ); ?>][<?php echo esc_attr( $language->code ); ?>]" id="<?php echo esc_attr( $field_id ); ?>">
											<option value="0">
				<?php
				printf(
													/* translators: %s: Default language native name. */
					esc_html__( '— Fallback to default language: %s —', 'presswow-multilanguage' ),
					esc_html( $default_label )
				);
				?>
											</option>
				<?php foreach ( $nav_menus as $menu ) : ?>
												<option value="<?php echo esc_attr( (string) $menu->term_id ); ?>" <?php selected( $assigned, $menu->term_id ); ?>>
					<?php echo esc_html( wp_html_excerpt( $menu->name, 40, '…' ) ); ?>
												</option>
											<?php endforeach; ?>
										</select>
									</td>
								</tr>
							<?php endforeach; ?>
						<?php endforeach; ?>
					</tbody>
				</table>
				<p class="button-controls wp-clearfix">
		<?php submit_button( __( 'Save Language Menu Locations', 'presswow-multilanguage' ), 'primary left', 'pwmlang_save_nav_menu_locations', false ); ?>
				</p>
			</form>
		</div>
		<?php
	}

	/**
	 * Persist per-language assignments submitted from Manage Locations.
	 */
	public function handle_manage_locations_save(): void {
		if ( ! current_user_can( 'edit_theme_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage menu locations.', 'presswow-multilanguage' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::LOCATIONS_NONCE_ACTION, self::LOCATIONS_NONCE_NAME );

		$submitted = isset( $_POST['pwmlang_menu_locations'] ) && is_array( $_POST['pwmlang_menu_locations'] )
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nested IDs are validated via absint() per registered location and active language below.
		? wp_unslash( $_POST['pwmlang_menu_locations'] )
		: array();
		$this->save_location_map( $submitted );

		wp_safe_redirect(
			add_query_arg(
				array(
					'action'                    => 'locations',
					'pwmlang_locations_updated' => '1',
				),
				admin_url( 'nav-menus.php' )
			)
		);
		exit;
	}

	/**
	 * Save submitted per-language menu assignments without touching native default theme mods.
	 *
	 * @param array<mixed, mixed> $submitted Submitted `pwmlang_menu_locations` array.
	 */
	public function save_location_map( array $submitted ): void {
		$registered  = get_registered_nav_menus();
		$non_default = $this->non_default_active_languages();
		foreach ( array_keys( $registered ) as $location ) {
			$row = is_array( $submitted[ $location ] ?? null ) ? $submitted[ $location ] : array();
			foreach ( $non_default as $language ) {
				$raw     = $row[ $language->code ] ?? 0;
				$menu_id = is_scalar( $raw ) ? absint( (string) $raw ) : 0;
				$this->locations->set_location( $location, $menu_id, $language->code );
			}
		}
	}

	/**
	 * Show a confirmation notice after saving language menu locations.
	 */
	public function render_updated_notice(): void {
		global $pagenow;

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only redirect notice flag.
		$raw_updated = $_GET['pwmlang_locations_updated'] ?? '';
		$updated     = is_scalar( $raw_updated ) ? wp_unslash( (string) $raw_updated ) : '';
		if ( 'nav-menus.php' !== $pagenow || ! current_user_can( 'edit_theme_options' ) || '1' !== $updated ) {
			return;
		}
		printf(
			'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
			esc_html__( 'Language menu locations updated.', 'presswow-multilanguage' )
		);
	}

	/**
	 * Inject per-language Display location checkboxes inside the Edit Menus form.
	 */
	public function render_edit_menu_locations(): void {
		if ( ! current_user_can( 'edit_theme_options' ) || ! current_theme_supports( 'menus' ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab check on nav-menus.php.
		$action = isset( $_GET['action'] ) && is_scalar( $_GET['action'] ) ? sanitize_key( (string) wp_unslash( $_GET['action'] ) ) : '';
		if ( 'locations' === $action ) {
			return;
		}
		$registered  = get_registered_nav_menus();
		$non_default = $this->non_default_active_languages();
		if ( array() === $registered || array() === $non_default ) {
			return;
		}

		global $nav_menu_selected_id;
		$selected_id = is_numeric( $nav_menu_selected_id ?? null ) ? absint( $nav_menu_selected_id ) : 0;
		$overrides   = $this->locations->raw_overrides();
		?>
		<template id="pwmlang-edit-menu-locations-template">
			<fieldset class="menu-settings-group pwmlang-menu-theme-locations">
				<legend class="menu-settings-group-name howto"><?php esc_html_e( 'Language menu locations', 'presswow-multilanguage' ); ?></legend>
				<input type="hidden" name="pwmlang_edit_menu_locations_present" value="1" />
		<?php wp_nonce_field( self::EDIT_NONCE_ACTION, self::EDIT_NONCE_NAME, false ); ?>
		<?php foreach ( $registered as $location => $description ) : ?>
			<?php foreach ( $non_default as $language ) : ?>
				<?php
				$assigned   = (int) ( $overrides[ $location ][ $language->code ] ?? 0 );
				$checked    = 0 < $selected_id && $assigned === $selected_id;
				$other_menu = 0 < $assigned && $assigned !== $selected_id ? wp_get_nav_menu_object( $assigned ) : false;
				$field_id   = 'pwmlang-edit-locations-' . $location . '-' . $language->code;
				?>
						<div class="menu-settings-input checkbox-input">
							<input
								type="checkbox"
				<?php checked( $checked ); ?>
								name="pwmlang_menu_locations[<?php echo esc_attr( $location ); ?>][<?php echo esc_attr( $language->code ); ?>]"
								id="<?php echo esc_attr( $field_id ); ?>"
								value="1"
							/>
							<label for="<?php echo esc_attr( $field_id ); ?>">
				<?php
				printf(
									/* translators: 1: Menu location name. 2: Language native name. */
					esc_html__( '%1$s — %2$s', 'presswow-multilanguage' ),
					esc_html( $description ),
					esc_html( $language->native_name )
				);
				?>
							</label>
				<?php if ( $other_menu instanceof \WP_Term ) : ?>
								<span class="theme-location-set">
					<?php
					printf(
										/* translators: %s: Menu name. */
						esc_html__( 'Currently set to: %s', 'presswow-multilanguage' ),
						esc_html( $other_menu->name )
					);
					?>
								</span>
							<?php endif; ?>
						</div>
					<?php endforeach; ?>
				<?php endforeach; ?>
			</fieldset>
		</template>
		<?php
		wp_print_inline_script_tag(
			'(function(){var t=document.getElementById("pwmlang-edit-menu-locations-template");var g=document.querySelector("#update-nav-menu .menu-theme-locations");if(t&&g){g.after(t.content.cloneNode(true));t.remove();}})();'
		);
	}

	/**
	 * Persist per-language Display location checkboxes submitted from Edit Menus.
	 */
	public function handle_edit_menu_save( mixed $menu_id ): void {
		if ( ! is_numeric( $menu_id ) ) {
			return;
		}
		$menu_id = (int) $menu_id;
		if ( 1 > $menu_id || ! current_user_can( 'edit_theme_options' ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Presence marker checked immediately before nonce verification.
		if ( empty( $_POST['pwmlang_edit_menu_locations_present'] ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce is read and verified here.
		$nonce = isset( $_POST[ self::EDIT_NONCE_NAME ] ) && is_scalar( $_POST[ self::EDIT_NONCE_NAME ] )
		? sanitize_text_field( wp_unslash( (string) $_POST[ self::EDIT_NONCE_NAME ] ) )
		: '';
		if ( '' === $nonce || false === wp_verify_nonce( $nonce, self::EDIT_NONCE_ACTION ) ) {
			return;
		}

		$submitted = isset( $_POST['pwmlang_menu_locations'] ) && is_array( $_POST['pwmlang_menu_locations'] )
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only boolean presence per registered location and active language is read.
		? wp_unslash( $_POST['pwmlang_menu_locations'] )
		: array();
		$overrides = $this->locations->raw_overrides();

		foreach ( array_keys( get_registered_nav_menus() ) as $location ) {
			$row = is_array( $submitted[ $location ] ?? null ) ? $submitted[ $location ] : array();
			foreach ( $this->non_default_active_languages() as $language ) {
				$checked  = ! empty( $row[ $language->code ] );
				$assigned = (int) ( $overrides[ $location ][ $language->code ] ?? 0 );
				if ( $checked ) {
					$this->locations->set_location( $location, $menu_id, $language->code );
				} elseif ( $assigned === $menu_id ) {
					$this->locations->set_location( $location, 0, $language->code );
				}
			}
		}
	}

	/** @return array<int, Language> */
	private function non_default_active_languages(): array {
		$default = $this->languages->default();
		$items   = array();
		foreach ( $this->languages->all( true ) as $language ) {
			if ( null !== $default && $default->code === $language->code ) {
				continue;
			}
			$items[] = $language;
		}

		return $items;
	}
}
