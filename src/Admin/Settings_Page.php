<?php
/**
 * Native multilingual settings page coordinator.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Admin;

use DomainException;
use PressWOW\MultiLanguage\Admin\Settings\Settings_Tab;
use PressWOW\MultiLanguage\Contracts\Hookable;
use Throwable;

/** Coordinates the four-tab settings page and delegates tab rendering and form actions. */
final class Settings_Page implements Hookable {
	public const MENU_SLUG    = 'pwmlang-settings';
	public const NONCE_ACTION = 'pwmlang_save_settings';
	/** @var array<string, Settings_Tab> */
	private array $tabs = array();

	/** @param array<int|string, Settings_Tab> $tabs Settings tabs. */
	public function __construct( array $tabs ) {
		foreach ( $tabs as $key => $tab ) {
			if ( is_string( $key ) && $key !== $tab->slug() ) {
				throw new DomainException( 'Settings tabs must be keyed by their slug.' );
			}
			$this->tabs[ $tab->slug() ] = $tab;
		}
	}
	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_post_pwmlang_save_settings', array( $this, 'handle_save' ) );
	}
	public function register_menu(): void {
		add_options_page( __( 'Multi-Language', 'presswow-multilanguage' ), __( 'Multi-Language', 'presswow-multilanguage' ), 'manage_options', self::MENU_SLUG, array( $this, 'render_page' ) );
	}
	public function handle_save(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage multilingual settings.', 'presswow-multilanguage' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::NONCE_ACTION );
		$tab = $this->valid_tab( $_POST['tab'] ?? null );
		try {
			$this->process_action( $tab, is_string( $_POST['pwmlang_action'] ?? null ) ? sanitize_key( wp_unslash( $_POST['pwmlang_action'] ) ) : '' );
			$args = array(
				'pwmlang_notice' => 'updated',
				'message'        => '',
			);
		} catch ( Throwable $error ) {
			$args = array(
				'pwmlang_notice' => 'error',
				'message'        => $error instanceof DomainException ? $error->getMessage() : __( 'The settings change could not be saved.', 'presswow-multilanguage' ),
			);
		}
		wp_safe_redirect( self::tab_url( $tab, $args ) );
		exit;
	}
	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab selection.
		$tab = $this->valid_tab( $_GET['tab'] ?? null );
		echo '<div class="wrap pwmlang-settings" data-pwmlang-settings><h1>' . esc_html__( 'Multi-Language', 'presswow-multilanguage' ) . '</h1>';
		self::render_notice();
		echo '<nav class="nav-tab-wrapper pwmlang-settings__tabs" role="tablist" aria-label="' . esc_attr__( 'Multi-Language settings', 'presswow-multilanguage' ) . '" data-pwmlang-tabs>';
		foreach ( $this->tabs as $slug => $renderer ) {
			printf( '<a role="tab" class="nav-tab%1$s" aria-selected="%2$s" aria-controls="pwmlang-settings-panel" tabindex="%3$s" href="%4$s">%5$s</a>', $tab === $slug ? ' nav-tab-active' : '', $tab === $slug ? 'true' : 'false', $tab === $slug ? '0' : '-1', esc_url( self::tab_url( $slug ) ), esc_html( $renderer->label() ) );
		}
		echo '</nav><section id="pwmlang-settings-panel" class="pwmlang-settings__panel" role="tabpanel" tabindex="-1">';
		$this->tabs[ $tab ]->render();
		echo '</section></div>';
	}
	public function process_action( string $tab, string $action ): void {
		if ( ! isset( $this->tabs[ $tab ] ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped at the output boundary.
			throw new DomainException( __( 'The requested settings action is invalid.', 'presswow-multilanguage' ) );
		}
		$this->tabs[ $tab ]->process( $action );
	}
	public static function open_form( string $tab ): void {
		printf( '<form method="post" action="%1$s"><input type="hidden" name="action" value="pwmlang_save_settings"><input type="hidden" name="tab" value="%2$s">', esc_url( admin_url( 'admin-post.php' ) ), esc_attr( $tab ) );
		wp_nonce_field( self::NONCE_ACTION );
	}
	/** @param array<string, string> $extra */
	public static function tab_url( string $tab, array $extra = array() ): string {
		return add_query_arg(
			array_merge(
				array(
					'page' => self::MENU_SLUG,
					'tab'  => $tab,
				),
				$extra
			),
			admin_url( 'options-general.php' )
		);
	}
	/** @param list<string> $classes */
	public static function notice( string $html, string $type, array $classes = array(), bool $focus_error = false ): void {
		$args = array( 'type' => $type );
		if ( array() !== $classes ) {
			$args['additional_classes'] = $classes;
		}
		if ( $focus_error ) {
			$args['attributes'] = array(
				'data-pwmlang-error' => '1',
				'tabindex'           => '-1',
			);
		}
		wp_admin_notice( $html, $args );
	}
	public static function render_notice( bool $allow_updated = true ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only post-redirect notice.
		$status  = is_string( $_GET['pwmlang_notice'] ?? null ) ? sanitize_key( wp_unslash( $_GET['pwmlang_notice'] ) ) : '';
		$message = is_string( $_GET['message'] ?? null ) ? sanitize_text_field( wp_unslash( $_GET['message'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( ( 'error' === $status && ( $allow_updated || '' !== $message ) ) || ( $allow_updated && 'updated' === $status ) ) {
			self::notice( esc_html( '' !== $message ? $message : ( 'updated' === $status ? __( 'Settings saved.', 'presswow-multilanguage' ) : __( 'Settings could not be saved.', 'presswow-multilanguage' ) ) ), 'updated' === $status ? 'success' : 'error', array(), 'error' === $status );
		}
	}
	public static function empty_state( string $icon, string $heading, string $body, string $cta_url = '', string $cta_label = '' ): void {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Core SVG icon and escaped CTA markup.
		echo '<div class="pwmlang-empty-state"><span class="pwmlang-icon" aria-hidden="true">' . wp_get_icon( $icon, array( 'size' => 36 ) ) . '</span><h2>' . esc_html( $heading ) . '</h2><p>' . esc_html( $body ) . '</p>' . ( '' === $cta_url ? '' : sprintf( '<p><a class="button" href="%1$s">%2$s</a></p>', esc_url( $cta_url ), esc_html( $cta_label ) ) ) . '</div>';
	}
	private function valid_tab( mixed $raw ): string {
		$tab = is_string( $raw ) ? sanitize_key( wp_unslash( $raw ) ) : '';
		return isset( $this->tabs[ $tab ] ) ? $tab : 'languages';
	}
}
