<?php
/**
 * Guarded public helper functions.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** @return array<string, array<string, mixed>> */
function pwmlang_get_languages( bool $active_only = true ): array {
	return Plugin::initialized()?->public_api()->languages( $active_only ) ?? array();
}

/** @return array<string, mixed>|null */
function pwmlang_get_language( string $code ): ?array {
	return Plugin::initialized()?->public_api()->language( $code );
}

function pwmlang_get_current_language(): string {
	return Plugin::initialized()?->public_api()->current_language() ?? '';
}

function pwmlang_get_default_language(): string {
	return Plugin::initialized()?->public_api()->default_language() ?? '';
}

function pwmlang_get_language_home_url( string $code ): string {
	return Plugin::initialized()?->public_api()->language_home_url( $code ) ?? '';
}

function pwmlang_get_post_language( int $post_id ): string {
	return Plugin::initialized()?->public_api()->post_language( $post_id ) ?? '';
}

function pwmlang_get_term_language( int $term_id ): string {
	return Plugin::initialized()?->public_api()->term_language( $term_id ) ?? '';
}

function pwmlang_get_comment_language( int $comment_id ): string {
	return Plugin::initialized()?->public_api()->comment_language( $comment_id ) ?? '';
}

function pwmlang_get_post_type_mode( string $post_type ): string {
	return Plugin::initialized()?->public_api()->post_type_mode( $post_type ) ?? 'off';
}

function pwmlang_get_taxonomy_mode( string $taxonomy ): string {
	return Plugin::initialized()?->public_api()->taxonomy_mode( $taxonomy ) ?? 'off';
}

function pwmlang_get_projected_post_content( int $post_id, ?string $language = null ): string {
	return Plugin::initialized()?->public_api()->projected_post_content( $post_id, $language ) ?? '';
}

function pwmlang_set_post_language( int $post_id, string $language ): bool|WP_Error {
	return Plugin::initialized()?->public_api()->set_post_language( $post_id, $language ) ?? false;
}

function pwmlang_set_term_language( int $term_id, string $taxonomy, string $language ): bool|WP_Error {
	return Plugin::initialized()?->public_api()->set_term_language( $term_id, $taxonomy, $language ) ?? false;
}

/** @return array<string, int> */
function pwmlang_get_post_translations( int $post_id ): array {
	return Plugin::initialized()?->public_api()->post_translations( $post_id ) ?? array();
}

/** @return array<string, int> */
function pwmlang_get_authoritative_post_translations( int $post_id ): array {
	return Plugin::initialized()?->public_api()->authoritative_post_translations( $post_id ) ?? array();
}

/** @return array<string, int> */
function pwmlang_get_term_translations( int $term_id, string $taxonomy ): array {
	return Plugin::initialized()?->public_api()->term_translations( $term_id, $taxonomy ) ?? array();
}

function pwmlang_get_post_translation( int $post_id, string $language ): int {
	return pwmlang_get_post_translations( $post_id )[ $language ] ?? 0;
}

function pwmlang_get_term_translation( int $term_id, string $taxonomy, string $language ): int {
	return pwmlang_get_term_translations( $term_id, $taxonomy )[ $language ] ?? 0;
}

function pwmlang_get_exact_post_url( int $post_id ): string {
	return Plugin::initialized()?->public_api()->exact_post_url( $post_id ) ?? '';
}

function pwmlang_get_exact_term_url( int $term_id, string $taxonomy ): string {
	return Plugin::initialized()?->public_api()->exact_term_url( $term_id, $taxonomy ) ?? '';
}

/** @return array<string, string> */
function pwmlang_get_hreflang_entries( int $post_id = 0 ): array {
	return Plugin::initialized()?->public_api()->hreflang_entries( $post_id ) ?? array();
}

function pwmlang_get_canonical_url(): string {
	return Plugin::initialized()?->public_api()->canonical_url() ?? '';
}

/** @return array<string, int> */
function pwmlang_get_nav_menu_locations( ?string $language = null ): array {
	return Plugin::initialized()?->public_api()->nav_menu_locations( $language ) ?? array();
}

function pwmlang_set_nav_menu_location( string $location, int $menu_id, string $language ): bool {
	return Plugin::initialized()?->public_api()->set_nav_menu_location( $location, $menu_id, $language ) ?? false;
}

function pwmlang_with_language( string $language, callable $callback ): mixed {
	return Plugin::initialized()?->public_api()->with_language( $language, $callback );
}

function pwmlang_with_all_languages( callable $callback ): mixed {
	return Plugin::initialized()?->public_api()->with_all_languages( $callback );
}
