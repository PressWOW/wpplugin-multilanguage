<?php
/**
 * Native multilingual settings page coordinator.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Admin;

use DomainException;
use PressWOW\MultiLanguage\Admin\Settings\Tab_Action_Handler;
use PressWOW\MultiLanguage\Admin\Settings\Tab_Renderer;
use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Options\Settings_Repository;
use Throwable;

/**
 * Coordinates the four-tab settings page and delegates focused behavior.
 */
final class Settings_Page implements Hookable {

	public const MENU_SLUG = 'pwmlang-settings';

	public const NONCE_ACTION = 'pwmlang_save_settings';

	/**
	 * @param array<string, Tab_Renderer>       $tabs    Settings tabs keyed by slug.
	 * @param array<string, Tab_Action_Handler> $actions Action handlers keyed by tab slug.
	 */
	public function __construct(
		private array $tabs,
		private array $actions,
		private Settings_Repository $settings
	) {
		foreach ( $tabs as $slug => $tab ) {
			if ( $slug !== $tab->slug() ) {
				throw new DomainException( 'Settings tabs must be keyed by their slug.' );
			}
		}
	}

	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_post_pwmlang_save_settings', array( $this, 'handle_save' ) );
	}

	public function register_menu(): void {
		add_options_page(
			__( 'Multi-Language', 'presswow-multilanguage' ),
			__( 'Multi-Language', 'presswow-multilanguage' ),
			'manage_options',
			self::MENU_SLUG,
			array( $this, 'render_page' )
		);
	}

	public function register_settings(): void {
		$settings = $this->settings;
		register_setting(
			'pwmlang_settings',
			Settings_Repository::OPTION,
			array(
				'type'              => 'array',
				'show_in_rest'      => false,
				'sanitize_callback' => static function () use ( $settings ): array {
					return $settings->read();
				},
			)
		);
		foreach ( $this->tabs as $tab ) {
			$page    = self::MENU_SLUG . '-' . $tab->slug();
			$section = 'pwmlang_' . $tab->slug();
			add_settings_section(
				$section,
				$tab->label(),
				'__return_empty_string',
				$page
			);
			add_settings_field(
				$section . '_controls',
				'',
				array( $this, 'render_registered_tab' ),
				$page,
				$section,
				array(
					'tab'       => $tab->slug(),
					'label_for' => '',
					'class'     => 'pwmlang-settings-api-field',
				)
			);
		}
	}

	/** @param array<string, mixed> $args */
	public function render_registered_tab( array $args ): void {
		$this->tabs[ $this->valid_tab( sanitize_key( (string) ( $args['tab'] ?? '' ) ) ) ]->render();
	}

	public function handle_save(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage multilingual settings.', 'presswow-multilanguage' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::NONCE_ACTION );
		$raw_tab    = $_POST['tab'] ?? '';
		$raw_action = $_POST['pwmlang_action'] ?? '';
		$tab        = $this->valid_tab( is_string( $raw_tab ) ? sanitize_key( wp_unslash( $raw_tab ) ) : '' );
		$action     = is_string( $raw_action ) ? sanitize_key( wp_unslash( $raw_action ) ) : '';
		try {
			$this->process_action( $tab, $action );
			$this->redirect( $tab, 'updated' );
		} catch ( DomainException $error ) {
			$this->redirect( $tab, 'error', $error->getMessage() );
		} catch ( Throwable ) {
			$this->redirect( $tab, 'error', __( 'The settings change could not be saved.', 'presswow-multilanguage' ) );
		}
	}

	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab selection.
		$raw_tab = $_GET['tab'] ?? '';
		$tab     = $this->valid_tab( is_string( $raw_tab ) ? sanitize_key( wp_unslash( $raw_tab ) ) : '' );
		?>
		<div class="wrap pwmlang-settings" data-pwmlang-settings>
			<h1><?php esc_html_e( 'Multi-Language', 'presswow-multilanguage' ); ?></h1>
		<?php $this->render_notice(); ?>
			<nav class="nav-tab-wrapper pwmlang-settings__tabs" role="tablist" aria-label="<?php esc_attr_e( 'Multi-Language settings', 'presswow-multilanguage' ); ?>" data-pwmlang-tabs>
		<?php foreach ( $this->tabs as $candidate => $renderer ) : ?>
				<a role="tab" class="nav-tab<?php echo $tab === $candidate ? ' nav-tab-active' : ''; ?>" aria-selected="<?php echo $tab === $candidate ? 'true' : 'false'; ?>" aria-controls="pwmlang-settings-panel" tabindex="<?php echo $tab === $candidate ? '0' : '-1'; ?>" href="<?php echo esc_url( $this->tab_url( $candidate ) ); ?>"><?php echo esc_html( $renderer->label() ); ?></a>
		<?php endforeach; ?>
			</nav>
			<section id="pwmlang-settings-panel" class="pwmlang-settings__panel" role="tabpanel" tabindex="-1">
		<?php do_settings_sections( self::MENU_SLUG . '-' . $tab ); ?>
			</section>
		</div>
		<?php
	}

	public function process_action( string $tab, string $action ): void {
		if ( ! isset( $this->actions[ $tab ] ) ) {
			throw new DomainException( esc_html__( 'The requested settings action is invalid.', 'presswow-multilanguage' ) );
		}
		$this->actions[ $tab ]->process( $action );
	}

	private function render_notice(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only post-redirect notice.
		$raw_status = $_GET['pwmlang_notice'] ?? '';
		$status     = is_string( $raw_status ) ? sanitize_key( wp_unslash( $raw_status ) ) : '';
		if ( ! in_array( $status, array( 'updated', 'error' ), true ) ) {
			return;
		}
		$raw_message = $_GET['message'] ?? '';
		$message     = is_string( $raw_message ) ? sanitize_text_field( wp_unslash( $raw_message ) ) : '';
		if ( '' === $message ) {
			$message = 'updated' === $status ? __( 'Settings saved.', 'presswow-multilanguage' ) : __( 'Settings could not be saved.', 'presswow-multilanguage' );
		}
		printf(
			'<div class="notice notice-%1$s" %2$s %3$s><p>%4$s</p></div>',
			esc_attr( 'updated' === $status ? 'success' : 'error' ),
			'error' === $status ? 'data-pwmlang-error="1"' : '',
			'error' === $status ? 'tabindex="-1"' : '',
			esc_html( $message )
		);
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
	}

	private function redirect( string $tab, string $status, string $message = '' ): never {
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'           => self::MENU_SLUG,
					'tab'            => $tab,
					'pwmlang_notice' => $status,
					'message'        => $message,
				),
				admin_url( 'options-general.php' )
			)
		);
		exit;
	}

	private function tab_url( string $tab ): string {
		return add_query_arg(
			array(
				'page' => self::MENU_SLUG,
				'tab'  => $tab,
			),
			admin_url( 'options-general.php' )
		);
	}

	private function valid_tab( string $tab ): string {
		return isset( $this->tabs[ $tab ] ) ? $tab : 'languages';
	}
}
