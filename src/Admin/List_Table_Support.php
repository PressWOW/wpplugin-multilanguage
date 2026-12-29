<?php
/**
 * Shared translation list-table markup and action helpers.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Admin;

use PressWOW\MultiLanguage\Languages\Language;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use WP_Error;
use WP_Screen;

final class List_Table_Support {

	public static function screen(): ?WP_Screen {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return $screen instanceof WP_Screen ? $screen : null;
	}

	public static function is_linked_screen( Content_Mode_Registry $types, ?WP_Screen $screen, bool $posts = true, bool $terms = true ): bool {
		return null !== $screen && match ( $screen->base ) {
			'edit', 'upload' => $posts && $types->is_linked_post_type( '' === (string) $screen->post_type ? 'attachment' : (string) $screen->post_type ),
			'edit-tags'      => $terms && '' !== (string) $screen->taxonomy && $types->is_linked_taxonomy( (string) $screen->taxonomy ),
			default          => false,
		};
	}

	public static function column_language( Language_Catalog $languages, mixed $column, bool $require_active = false ): ?Language {
		$record = is_string( $column ) && str_starts_with( $column, 'pwmlang_' ) ? $languages->get( substr( $column, 8 ) ) : null;
		return null !== $record && ( ! $require_active || $record->active ) ? $record : null;
	}

	/**
	 * @param array<string, mixed>    $columns   Existing table columns.
	 * @param array<string, Language> $languages Active languages.
	 * @return array<string, mixed>
	 */
	public static function columns( array $columns, array $languages ): array {
		foreach ( $languages as $language ) {
			/* translators: %s: Language name. */
			$columns[ 'pwmlang_' . $language->code ] = sprintf( __( '%s translation', 'presswow-multilanguage' ), $language->native_name );
		}
		return $columns;
	}

	public static function translation_cell( bool $has_target, ?string $edit_url, string $language_name, ?string $create_url ): string {
		if ( $has_target && null === $edit_url ) {
			/* translators: %s: Language name. */
			return sprintf( '<span class="pwmlang-list-action pwmlang-list-action--unavailable" aria-label="%1$s">%2$s</span>', esc_attr( sprintf( __( '%s translation is unavailable', 'presswow-multilanguage' ), $language_name ) ), esc_html__( 'Unavailable', 'presswow-multilanguage' ) );
		}
		$url = $has_target ? $edit_url : $create_url;
		/* translators: %s: Language name. */
		$label = $has_target ? __( 'Edit %s translation', 'presswow-multilanguage' ) : __( 'Create %s translation', 'presswow-multilanguage' );
		return null === $url ? '' : sprintf( '<a class="pwmlang-list-action pwmlang-list-action--%1$s" href="%2$s" aria-label="%3$s">%4$s</a>', $has_target ? 'edit' : 'create', esc_url( $url ), esc_attr( sprintf( $label, $language_name ) ), esc_html( $has_target ? __( 'Edit', 'presswow-multilanguage' ) : __( 'Create', 'presswow-multilanguage' ) ) );
	}

	/**
	 * @param array<string, mixed>    $actions   Existing row actions.
	 * @param array<string, Language> $languages Active languages.
	 * @param array<string, int>      $map       Existing translation map.
	 * @param callable(string):string $url_for   URL builder for a language code.
	 * @return array<string, mixed>
	 */
	public static function row_create_actions( array $actions, array $languages, array $map, callable $url_for ): array {
		foreach ( $languages as $language ) {
			if ( ! isset( $map[ $language->code ] ) ) {
				/* translators: %s: Language name. */
				$actions[ 'pwmlang_create_' . $language->code ] = sprintf( '<a href="%1$s">%2$s</a>', esc_url( $url_for( $language->code ) ), esc_html( sprintf( __( 'Create %s translation', 'presswow-multilanguage' ), $language->name ) ) );
			}
		}
		return $actions;
	}

	/**
	 * @param array<int, int>                $object_ids       Object IDs keyed by map key.
	 * @param array<int, array<string, int>> $translation_maps Preloaded translation maps.
	 * @param array<int, string>             $languages        Stored languages keyed by object ID.
	 * @return array<int, array<string, int>>
	 */
	public static function build_maps( array $object_ids, array $translation_maps, array $languages, Language_Availability $availability, bool $terms = false ): array {
		$maps    = array_replace( array_fill_keys( array_keys( $object_ids ), array() ), $translation_maps );
		$members = array();
		foreach ( $object_ids as $key => $object_id ) {
			$language = $languages[ $object_id ] ?? '';
			if ( '' !== $language ) {
				$maps[ $key ][ $availability->canonical_code( $language ) ] = $object_id;
				$maps[ $key ] = $availability->canonicalize_map( $maps[ $key ] );
			}
			foreach ( $maps[ $key ] as $member_id ) {
				$members[ $member_id ] = $member_id;
			}
		}
		if ( array() !== $members ) {
			$terms ? _prime_term_caches( array_values( $members ), false ) : _prime_post_caches( array_values( $members ), false, false );
		}
		return $maps;
	}

	public static function creation_url( string $kind, int $id, string $language, string $taxonomy = '' ): string {
		$action = "pwmlang_create_{$kind}_translation";
		$params = array(
			'action'     => $action,
			"{$kind}_id" => $id,
			'language'   => $language,
		);
		if ( '' !== $taxonomy ) {
			$params['taxonomy'] = $taxonomy;
		}
		return wp_nonce_url( add_query_arg( $params, admin_url( 'admin-post.php' ) ), "{$action}_{$id}_" . ( '' !== $taxonomy ? "{$taxonomy}_" : '' ) . $language );
	}

	/** @param callable(int): ?string $edit_url_for */
	public static function finish_creation( int|WP_Error $result, callable $edit_url_for, string $fallback_path ): never {
		if ( $result instanceof WP_Error ) {
			wp_die( esc_html( $result->get_error_message() ), '', array( 'response' => 400 ) );
		}
		wp_safe_redirect( $edit_url_for( $result ) ?? admin_url( $fallback_path ) );
		exit;
	}

	public static function normalize_nonce(): void {
		$nonce                = $_REQUEST['_wpnonce'] ?? null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Normalized immediately before check_admin_referer().
		$_REQUEST['_wpnonce'] = is_string( $nonce ) ? sanitize_text_field( wp_unslash( $nonce ) ) : '';
	}

	/** @return array<int, mixed> */
	public static function current_list_items(): array {
		global $wp_list_table;
		return is_object( $wp_list_table ) && isset( $wp_list_table->items ) && is_array( $wp_list_table->items ) ? $wp_list_table->items : array();
	}

	public static function canonical_language( Language_Availability $availability, string $language ): string {
		return $availability->is_registered_storage_readable( $language ) ? $availability->canonical_code( $language ) : '';
	}
}
