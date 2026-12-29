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

	public const MENU_SLUG   = 'pwmlang-delete-language';
	public const POST_ACTION = 'pwmlang_delete_language';

	public function __construct( private Language_Catalog $languages, private Language_Mutation_Commands $mutations, private Settings_Commands $commands ) {}

	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'register_page' ) );
		add_action( 'admin_post_' . self::POST_ACTION, array( $this, 'handle_delete' ) );
	}

	public function register_page(): void {
		add_submenu_page( '', __( 'Delete language', 'presswow-multilanguage' ), __( 'Delete language', 'presswow-multilanguage' ), 'manage_options', self::MENU_SLUG, array( $this, 'render' ) );
	}

	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to delete multilingual languages.', 'presswow-multilanguage' ), '', array( 'response' => 403 ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page selection.
		$code    = is_string( $_GET['language'] ?? null ) ? sanitize_key( wp_unslash( $_GET['language'] ) ) : '';
		$context = $this->deletion_context( $code );
		echo '<div class="wrap pwmlang-settings pwmlang-language-deletion" data-pwmlang-language-deletion-page><h1>' . esc_html__( 'Delete language', 'presswow-multilanguage' ) . '</h1>';
		Settings_Page::render_notice( false );
		if ( isset( $context['error'] ) ) {
			Settings_Page::notice( esc_html( $context['error'] ), 'error', array( 'inline' ), true );
			printf( '<p><a class="button" href="%1$s">%2$s</a></p></div>', esc_url( Settings_Page::tab_url( 'languages' ) ), esc_html__( 'Back to Languages', 'presswow-multilanguage' ) );
			return;
		}
		$language = $context['language'];
		/* translators: %s: Language name. */
		echo '<p class="pwmlang-language-deletion__lead">' . sprintf( esc_html__( '%s becomes inactive immediately. A background task then moves its content before removing the language.', 'presswow-multilanguage' ), esc_html( $language->native_name ) ) . '</p>';
		Settings_Page::notice( esc_html__( 'Posts, pages, media, terms, and comments are preserved. If the destination already has a translation in the same group, the moved item is kept and detached from that group. Language-specific option values are removed.', 'presswow-multilanguage' ), 'warning', array( 'inline' ) );
		printf( '<form method="post" action="%1$s" data-pwmlang-confirm-language-deletion data-pwmlang-language-name="%2$s"><input type="hidden" name="action" value="%3$s"><input type="hidden" name="language" value="%4$s">', esc_url( admin_url( 'admin-post.php' ) ), esc_attr( $language->native_name ), esc_attr( self::POST_ACTION ), esc_attr( $language->code ) );
		wp_nonce_field( Settings_Page::NONCE_ACTION );
		printf( '<label class="pwmlang-language-deletion__replacement" for="pwmlang-deletion-replacement"><span>%1$s</span><select id="pwmlang-deletion-replacement" name="replacement" required><option value="">%2$s</option>', esc_html__( 'Move existing content to', 'presswow-multilanguage' ), esc_html__( 'Select a language…', 'presswow-multilanguage' ) );
		foreach ( $context['replacements'] as $replacement ) {
			printf( '<option value="%1$s">%2$s</option>', esc_attr( $replacement->code ), esc_html( $replacement->native_name ) );
		}
		printf( '</select></label><p class="description">%1$s</p><p class="submit pwmlang-language-deletion__actions"><button type="submit" class="button button-primary">%2$s</button> <a class="button" href="%3$s">%4$s</a></p></form></div>', esc_html__( 'The migration runs in the background. You can cancel it only before content reassignment starts.', 'presswow-multilanguage' ), esc_html__( 'Confirm deletion', 'presswow-multilanguage' ), esc_url( Settings_Page::tab_url( 'languages' ) ), esc_html__( 'Cancel', 'presswow-multilanguage' ) );
	}

	public function handle_delete(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to delete multilingual languages.', 'presswow-multilanguage' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( Settings_Page::NONCE_ACTION );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified immediately above.
		$code        = is_string( $_POST['language'] ?? null ) ? sanitize_key( wp_unslash( $_POST['language'] ) ) : '';
		$replacement = is_string( $_POST['replacement'] ?? null ) ? sanitize_key( wp_unslash( $_POST['replacement'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		try {
			$this->process_deletion( $code, $replacement );
			$url = Settings_Page::tab_url(
				'operations',
				array(
					'pwmlang_notice' => 'updated',
					'message'        => __( 'Language deletion started.', 'presswow-multilanguage' ),
				)
			);
		} catch ( Throwable $error ) {
			$message = $error instanceof DomainException ? $error->getMessage() : __( 'The language deletion could not be started.', 'presswow-multilanguage' );
			$url     = add_query_arg(
				array(
					'pwmlang_notice' => 'error',
					'message'        => $message,
				),
				self::url( $code )
			);
		}
		wp_safe_redirect( $url );
		exit;
	}

	public function process_deletion( string $code, string $replacement ): void {
		$context = $this->deletion_context( $code );
		if ( isset( $context['error'] ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped at the output boundary.
			throw new DomainException( $context['error'] );
		}
		if ( ! isset( $context['replacements'][ $replacement ] ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped at the output boundary.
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
		$frozen = array();
		$busy   = array();
		foreach ( $this->mutations->mutations() as $source => $m ) {
			$target            = (string) ( $m['target_code'] ?? '' );
			$frozen[ $source ] = true;
			$frozen[ $target ] = true;
			$busy[ $source ]   = true;
			$busy[ $target ]   = true;
			$busy[ (string) ( $m['replacement_code'] ?? '' ) ] = true;
		}
		if ( isset( $busy[ $code ] ) ) {
			return array( 'error' => __( 'This language is unavailable while a background language operation is running.', 'presswow-multilanguage' ) );
		}
		$replacements = array_filter( $this->languages->all( true ), static fn( Language $candidate ): bool => $candidate->code !== $code && ! isset( $frozen[ $candidate->code ] ) );
		return array() === $replacements
		? array( 'error' => __( 'Add or activate another language before deleting this language.', 'presswow-multilanguage' ) )
		: array(
			'language'     => $language,
			'replacements' => $replacements,
		);
	}
}
