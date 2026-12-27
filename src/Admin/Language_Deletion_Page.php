<?php
/**
 * Dedicated language deletion confirmation page.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Admin;

use DomainException;
use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Languages\Language;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Languages\Language_Mutation_Commands;
use PressWOW\MultiLanguage\Settings\Settings_Commands;
use Throwable;

/** Owns the destructive language-deletion confirmation boundary. */
final class Language_Deletion_Page implements Hookable {

	public const MENU_SLUG = 'pwmlang-delete-language';

	public const POST_ACTION = 'pwmlang_delete_language';

	public function __construct(
		private Language_Catalog $languages,
		private Language_Mutation_Commands $mutations,
		private Settings_Commands $commands
	) {}

	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'register_page' ) );
		add_action( 'admin_post_' . self::POST_ACTION, array( $this, 'handle_delete' ) );
	}

	public function register_page(): void {
		add_submenu_page(
			'',
			__( 'Delete language', 'presswow-multilanguage' ),
			__( 'Delete language', 'presswow-multilanguage' ),
			'manage_options',
			self::MENU_SLUG,
			array( $this, 'render' )
		);
	}

	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to delete multilingual languages.', 'presswow-multilanguage' ), '', array( 'response' => 403 ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page selection.
		$raw_code = $_GET['language'] ?? '';
		$code     = is_string( $raw_code ) ? sanitize_key( wp_unslash( $raw_code ) ) : '';
		$context  = $this->deletion_context( $code );
		?>
		<div class="wrap pwmlang-settings pwmlang-language-deletion" data-pwmlang-language-deletion-page>
			<h1><?php esc_html_e( 'Delete language', 'presswow-multilanguage' ); ?></h1>
		<?php $this->render_notice(); ?>
		<?php if ( isset( $context['error'] ) ) : ?>
			<div class="notice notice-error inline" data-pwmlang-error tabindex="-1"><p><?php echo esc_html( $context['error'] ); ?></p></div>
			<p><a class="button" href="<?php echo esc_url( self::languages_url() ); ?>"><?php esc_html_e( 'Back to Languages', 'presswow-multilanguage' ); ?></a></p>
		<?php else : ?>
			<?php $language = $context['language']; ?>
			<p class="pwmlang-language-deletion__lead">
			<?php
			printf(
				/* translators: %s: Language name. */
				esc_html__( '%s becomes inactive immediately. A background task then moves its content before removing the language.', 'presswow-multilanguage' ),
				esc_html( $language->native_name )
			);
			?>
			</p>
			<div class="notice notice-warning inline"><p><?php esc_html_e( 'Posts, pages, media, terms, and comments are preserved. If the destination already has a translation in the same group, the moved item is kept and detached from that group. Language-specific option values are removed.', 'presswow-multilanguage' ); ?></p></div>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-pwmlang-confirm-language-deletion data-pwmlang-language-name="<?php echo esc_attr( $language->native_name ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::POST_ACTION ); ?>">
				<input type="hidden" name="language" value="<?php echo esc_attr( $language->code ); ?>">
			<?php wp_nonce_field( Settings_Page::NONCE_ACTION ); ?>
				<label class="pwmlang-language-deletion__replacement" for="pwmlang-deletion-replacement">
					<span><?php esc_html_e( 'Move existing content to', 'presswow-multilanguage' ); ?></span>
					<select id="pwmlang-deletion-replacement" name="replacement" required>
						<option value=""><?php esc_html_e( 'Select a language…', 'presswow-multilanguage' ); ?></option>
			<?php foreach ( $context['replacements'] as $replacement ) : ?>
						<option value="<?php echo esc_attr( $replacement->code ); ?>"><?php echo esc_html( $replacement->native_name ); ?></option>
					<?php endforeach; ?>
					</select>
				</label>
				<p class="description"><?php esc_html_e( 'The migration runs in the background. You can cancel it only before content reassignment starts.', 'presswow-multilanguage' ); ?></p>
				<p class="submit pwmlang-language-deletion__actions">
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Confirm deletion', 'presswow-multilanguage' ); ?></button>
					<a class="button" href="<?php echo esc_url( self::languages_url() ); ?>"><?php esc_html_e( 'Cancel', 'presswow-multilanguage' ); ?></a>
				</p>
			</form>
		<?php endif; ?>
		</div>
		<?php
	}

	public function handle_delete(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to delete multilingual languages.', 'presswow-multilanguage' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( Settings_Page::NONCE_ACTION );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified immediately above.
		$raw_code        = $_POST['language'] ?? '';
		$raw_replacement = $_POST['replacement'] ?? '';
		$code            = is_string( $raw_code ) ? sanitize_key( wp_unslash( $raw_code ) ) : '';
		$replacement     = is_string( $raw_replacement ) ? sanitize_key( wp_unslash( $raw_replacement ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		try {
			$this->process_deletion( $code, $replacement );
			$this->redirect_to_operations();
		} catch ( DomainException $error ) {
			$this->redirect_to_confirmation( $code, $error->getMessage() );
		} catch ( Throwable ) {
			$this->redirect_to_confirmation( $code, __( 'The language deletion could not be started.', 'presswow-multilanguage' ) );
		}
	}

	public function process_deletion( string $code, string $replacement ): void {
		$context = $this->deletion_context( $code );
		if ( isset( $context['error'] ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The caller escapes this message at its output boundary.
			throw new DomainException( $context['error'] );
		}
		if ( ! isset( $context['replacements'][ $replacement ] ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The caller escapes this message at its output boundary.
			throw new DomainException( __( 'Choose a different active language for the existing content.', 'presswow-multilanguage' ) );
		}
		$this->commands->delete_language( $code, $replacement );
	}

	public static function url( string $code ): string {
		return add_query_arg(
			array(
				'page'     => self::MENU_SLUG,
				'language' => $code,
			),
			admin_url( 'admin.php' )
		);
	}

	/** @return array{language?: Language, replacements?: array<string, Language>, error?: string} */
	private function deletion_context( string $code ): array {
		try {
			$language = $this->languages->get( $code );
		} catch ( DomainException ) {
			$language = null;
		}
		if ( null === $language ) {
			return array( 'error' => __( 'The requested language is not registered.', 'presswow-multilanguage' ) );
		}
		if ( $this->languages->default()?->code === $code ) {
			return array( 'error' => __( 'Choose another active default language before deleting this language.', 'presswow-multilanguage' ) );
		}

		$mutations = $this->mutations->mutations();
		foreach ( $mutations as $source => $mutation ) {
			if (
				$source === $code
				|| (string) ( $mutation['target_code'] ?? '' ) === $code
				|| (string) ( $mutation['replacement_code'] ?? '' ) === $code
			) {
				return array( 'error' => __( 'This language is unavailable while a background language operation is running.', 'presswow-multilanguage' ) );
			}
		}

		$replacements = array();
		foreach ( $this->languages->all( true ) as $replacement ) {
			if ( $replacement->code === $code || $this->is_directly_frozen( $replacement->code, $mutations ) ) {
				continue;
			}
			$replacements[ $replacement->code ] = $replacement;
		}
		if ( array() === $replacements ) {
			return array( 'error' => __( 'Add or activate another language before deleting this language.', 'presswow-multilanguage' ) );
		}

		return array(
			'language'     => $language,
			'replacements' => $replacements,
		);
	}

	/** @param array<string, array<string, mixed>> $mutations */
	private function is_directly_frozen( string $code, array $mutations ): bool {
		if ( isset( $mutations[ $code ] ) ) {
			return true;
		}
		foreach ( $mutations as $mutation ) {
			if ( (string) ( $mutation['target_code'] ?? '' ) === $code ) {
				return true;
			}
		}

		return false;
	}

	private function render_notice(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only post-redirect notice.
		$raw_status  = $_GET['pwmlang_notice'] ?? '';
		$raw_message = $_GET['message'] ?? '';
		$status      = is_string( $raw_status ) ? sanitize_key( wp_unslash( $raw_status ) ) : '';
		$message     = is_string( $raw_message ) ? sanitize_text_field( wp_unslash( $raw_message ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( 'error' !== $status || '' === $message ) {
			return;
		}
		printf( '<div class="notice notice-error" data-pwmlang-error tabindex="-1"><p>%s</p></div>', esc_html( $message ) );
	}

	private function redirect_to_operations(): never {
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'           => Settings_Page::MENU_SLUG,
					'tab'            => 'operations',
					'pwmlang_notice' => 'updated',
					'message'        => __( 'Language deletion started.', 'presswow-multilanguage' ),
				),
				admin_url( 'options-general.php' )
			)
		);
		exit;
	}

	private function redirect_to_confirmation( string $code, string $message ): never {
		wp_safe_redirect(
			add_query_arg(
				array(
					'pwmlang_notice' => 'error',
					'message'        => $message,
				),
				self::url( $code )
			)
		);
		exit;
	}

	private static function languages_url(): string {
		return add_query_arg(
			array(
				'page' => Settings_Page::MENU_SLUG,
				'tab'  => 'languages',
			),
			admin_url( 'options-general.php' )
		);
	}
}
