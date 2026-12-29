<?php
/**
 * Capability-gated test fixtures for the disposable Playwright environments.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) || defined( 'WP_TESTS_TABLE_PREFIX' ) ) {
	return;
}
defined( 'DISABLE_WP_CRON' ) || define( 'DISABLE_WP_CRON', true );

const PWMLANG_E2E_NAMESPACE       = 'pwmlang-e2e/v1';
const PWMLANG_E2E_LINKED_META     = 'pwmlang_e2e_linked_value';
const PWMLANG_E2E_TERM_META       = 'pwmlang_e2e_term_value';
const PWMLANG_E2E_ATTACHMENT_META = 'pwmlang_e2e_attachment_note';

if ( defined( 'PWMLANG_E2E_FRONTEND_PREFIX' ) && '/site' === PWMLANG_E2E_FRONTEND_PREFIX && isset( $_SERVER['REQUEST_URI'] ) ) {
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Core parses REQUEST_URI directly.
	$pwmlang_e2e_uri = (string) wp_unslash( $_SERVER['REQUEST_URI'] );
	if ( '/site' === $pwmlang_e2e_uri || str_starts_with( $pwmlang_e2e_uri, '/site/' ) || str_starts_with( $pwmlang_e2e_uri, '/site?' ) ) {
		$translated             = substr( $pwmlang_e2e_uri, 5 );
		$_SERVER['REQUEST_URI'] = false === $translated || '' === $translated ? '/' : $translated;
	}
	unset( $pwmlang_e2e_uri, $translated );
}

function pwmlang_e2e_err( string $code, string $message, int $status = 400 ): WP_Error {
	return new WP_Error( $code, $message, array( 'status' => $status ) );
}

add_action(
	'init',
	static function (): void {
		register_post_type( 'pwmlang_e2e_book', array_combine( array( 'label', 'public', 'show_in_rest', 'has_archive', 'rewrite', 'supports', 'capabilities', 'map_meta_cap' ), array( 'E2E Books', true, true, true, array( 'slug' => 'books' ), array( 'title', 'editor', 'excerpt', 'thumbnail', 'comments', 'multilanguage' ), array( 'create_posts' => 'pwmlang_e2e_create_books' ), true ) ) );
		array_map( static fn( string $r ) => get_role( $r )?->add_cap( 'pwmlang_e2e_create_books' ), array( 'administrator', 'editor' ) );
		register_post_type( 'pwmlang_e2e_classic', array_combine( array( 'label', 'public', 'show_in_rest', 'has_archive', 'rewrite', 'supports' ), array( 'E2E Classic', true, false, true, array( 'slug' => 'classic-records' ), array( 'title', 'editor' ) ) ) );
		register_taxonomy( 'pwmlang_e2e_topic', array( 'post', 'pwmlang_e2e_book' ), array_combine( array( 'label', 'public', 'publicly_queryable', 'show_in_rest', 'hierarchical', 'rewrite', 'multilanguage' ), array( 'E2E Topics', true, true, true, true, array( 'slug' => 'topics' ), true ) ) );
		$meta = array_combine( array( 'type', 'single', 'show_in_rest', 'sanitize_callback', 'auth_callback' ), array( 'string', true, array( 'schema' => array_combine( array( 'type', 'context' ), array( 'string', array( 'view', 'embed', 'edit' ) ) ) ), 'sanitize_text_field', static fn( bool $ok, string $k, int $id ): bool => $ok || current_user_can( 'edit_post', $id ) ) );
		array_map( static fn( string $t ) => add_post_type_support( $t, 'custom-fields' ), array( 'post', 'attachment' ) );
		register_post_meta( 'post', PWMLANG_E2E_LINKED_META, $meta );
		register_post_meta( 'attachment', PWMLANG_E2E_ATTACHMENT_META, $meta );
		$meta['auth_callback'] = static fn( bool $ok ): bool => $ok || current_user_can( 'manage_categories' );
		register_term_meta( 'category', PWMLANG_E2E_TERM_META, $meta );
	},
	5
);

$pwmlang_e2e_field = static fn( string $k, string $l, string $s, string $m ): array => array_combine( array( 'key', 'label', 'storage', 'meta_key', 'copy', 'link' ), array( $k, $l, $s, $m, true, true ) );
add_filter( 'pwmlang_post_fields', static fn( array $f, string $t ): array => 'post' === $t ? $f + array( 'e2e_linked_value' => $pwmlang_e2e_field( 'e2e_linked_value', 'E2E linked value', 'post_meta', PWMLANG_E2E_LINKED_META ) ) : $f, 10, 2 );
add_filter( 'pwmlang_term_fields', static fn( array $f, string $t ): array => 'category' === $t ? $f + array( 'e2e_term_value' => $pwmlang_e2e_field( 'e2e_term_value', 'E2E term value', 'term_meta', PWMLANG_E2E_TERM_META ) ) : $f, 10, 2 );
add_filter( 'pwmlang_attachment_fields', static fn( array $f ): array => $f + array( 'e2e_attachment_note' => $pwmlang_e2e_field( 'e2e_attachment_note', 'E2E attachment note', 'post_meta', PWMLANG_E2E_ATTACHMENT_META ) ) );
unset( $pwmlang_e2e_field );

function pwmlang_e2e_permission( WP_REST_Request $r, bool $secret = false ): true|WP_Error {
	if ( ! is_user_logged_in() ) {
		return pwmlang_e2e_err( 'pwmlang_e2e_unauthorized', 'Authentication is required.', 401 );
	}
	if ( ! current_user_can( 'manage_options' ) ) {
		return pwmlang_e2e_err( 'pwmlang_e2e_forbidden', 'Administrator access is required.', 403 );
	}
	$nonce = (string) $r->get_header( 'X-WP-Nonce' );
	if ( '' === $nonce || ! wp_verify_nonce( $nonce, 'wp_rest' ) ) {
		return pwmlang_e2e_err( 'pwmlang_e2e_nonce_required', 'A valid REST nonce is required.', 403 );
	}
	$exp = defined( 'PWMLANG_E2E_SECRET' ) ? (string) PWMLANG_E2E_SECRET : '';
	$act = (string) $r->get_header( 'X-PWMLANG-E2E-Secret' );
	return ! $secret || ( '' !== $exp && '' !== $act && hash_equals( $exp, $act ) ) ? true : pwmlang_e2e_err( 'pwmlang_e2e_secret_required', 'The test-control secret is invalid.', 403 );
}

add_action(
	'rest_api_init',
	static function (): void {
		$routes = array(
			array( '/reset', 'pwmlang_e2e_reset', false, array( 'baseline', 'languages', 'defaultLanguage', 'postTypes', 'taxonomies', 'postTypeModes', 'taxonomyModes', 'siteConfig' ) ),
			array( '/fixtures/posts', 'pwmlang_e2e_posts_route', false, array( 'count', 'language', 'unassigned', 'post_type', 'post_status', 'status', 'post_title', 'exact_title', 'title_prefix', 'post_name', 'exact_slug', 'slug_prefix', 'post_content', 'content', 'post_excerpt', 'excerpt', 'post_parent', 'parent', 'meta', 'terms', 'taxonomy', 'term_ids', 'linked_meta', 'date', 'author' ) ),
			array( '/fixtures/terms', 'pwmlang_e2e_terms_route', false, array( 'count', 'language', 'taxonomy', 'name', 'exact_name', 'name_prefix', 'slug', 'exact_slug', 'slug_prefix', 'parent', 'description', 'linked_meta' ) ),
			array( '/fixtures/comments', 'pwmlang_e2e_comments_route', false, array( 'count', 'post_id', 'content', 'author', 'status' ) ),
			array( '/fixtures/attachments', 'pwmlang_e2e_attachments_route', false, array( 'count', 'language', 'post_parent', 'parent', 'title', 'slug', 'caption', 'description', 'alt', 'shared_file', 'linked_meta' ) ),
			array( '/fixtures/jobs', 'pwmlang_e2e_jobs_route', true, array( 'count', 'state', 'marker', 'language' ) ),
			array( '/site-config', 'pwmlang_e2e_site_config_route', false, array( 'permalinks', 'permalink_structure', 'show_on_front', 'page_on_front', 'page_for_posts', 'posts_per_page', 'date_format', 'locale', 'WPLANG', 'attachment_pages', 'wp_attachment_pages_enabled' ) ),
		);
		foreach ( $routes as [$route, $handler, $secret, $allowed] ) {
			$cb = static function ( WP_REST_Request $r ) use ( $handler, $allowed ): WP_REST_Response|WP_Error {
				$body = is_array( $r->get_json_params() ) ? $r->get_json_params() : array();
				$res  = array_diff( array_keys( $body ), $allowed ) ? pwmlang_e2e_err( 'pwmlang_e2e_unknown_property', 'The request contains an unknown property.' ) : $handler( $body );
				return $res instanceof WP_Error ? $res : rest_ensure_response( $res );
			};
			register_rest_route( PWMLANG_E2E_NAMESPACE, $route, array_combine( array( 'methods', 'permission_callback', 'callback' ), array( WP_REST_Server::CREATABLE, static fn( WP_REST_Request $r ): true|WP_Error => pwmlang_e2e_permission( $r, $secret ), $cb ) ) );
		}
	}
);

function pwmlang_e2e_cleanup_uploads(): void {
	global $wpdb;
	$basedir = wp_normalize_path( (string) ( wp_get_upload_dir()['basedir'] ?? '' ) );
	if ( '' === $basedir ) {
		return;
	}
	$prefix = trailingslashit( $basedir );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Test-only reset.
	$rows  = $wpdb->get_results( "SELECT meta_key, meta_value FROM {$wpdb->postmeta} WHERE meta_key IN ('_wp_attached_file', '_wp_attachment_metadata')", ARRAY_A );
	$paths = array();
	foreach ( is_array( $rows ) ? $rows : array() as $row ) {
		if ( '_wp_attached_file' === $row['meta_key'] && is_string( $row['meta_value'] ) && '' !== $row['meta_value'] ) {
			$paths[] = $prefix . ltrim( $row['meta_value'], '/' );
			continue;
		}
		$meta = maybe_unserialize( $row['meta_value'] );
		$dir  = is_array( $meta ) && ! empty( $meta['file'] ) ? dirname( (string) $meta['file'] ) : '';
		foreach ( is_array( $meta['sizes'] ?? null ) ? $meta['sizes'] : array() as $size ) {
			if ( is_array( $size ) && ! empty( $size['file'] ) ) {
				$paths[] = $prefix . ( '.' === $dir ? '' : $dir . '/' ) . wp_basename( (string) $size['file'] );
			}
		}
	}
	array_map( static fn( string $p ) => str_starts_with( wp_normalize_path( $p ), $prefix ) && is_file( wp_normalize_path( $p ) ) && wp_delete_file( wp_normalize_path( $p ) ), array_unique( $paths ) );
}

function pwmlang_e2e_write_raw_option( string $option, mixed $value ): void {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Test-only raw option write bypassing Option_Interceptor.
	$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)', $wpdb->options, $option, maybe_serialize( $value ), 'yes' ) );
	array_map( static fn( string $k ) => wp_cache_delete( $k, 'options' ), array( $option, 'alloptions', 'notoptions' ) );
}

function pwmlang_e2e_rewrite_fp(): string {
	$opt   = get_option( 'pwmlang_settings', array() );
	$s     = is_array( $opt ) ? $opt : array();
	$codes = array_values( array_filter( array_map( static fn( $l ) => is_array( $l ) && ! empty( $l['active'] ) ? (string) ( $l['code'] ?? '' ) : '', (array) ( $s['languages'] ?? array() ) ) ) );
	sort( $codes );
	$pt  = (array) ( $s['post_type_modes'] ?? array() );
	$tax = (array) ( $s['taxonomy_modes'] ?? array() );
	ksort( $pt );
	ksort( $tax );
	return (string) wp_json_encode( array( (string) get_option( 'permalink_structure', '' ), (string) get_option( 'wp_attachment_pages_enabled', '0' ), (string) get_option( 'show_on_front', 'posts' ), $codes, $pt, $tax ) );
}

function pwmlang_e2e_apply_site_config( array $c ): bool|WP_Error {
	$prev = (string) get_option( 'permalink_structure', '' );
	foreach ( array( 'page_on_front', 'page_for_posts' ) as $k ) {
		if ( isset( $c[ $k ] ) && 0 < absint( $c[ $k ] ) && 'page' !== get_post_type( absint( $c[ $k ] ) ) ) {
			return pwmlang_e2e_err( 'pwmlang_e2e_invalid_page', 'Front-page settings require existing pages.' );
		}
		array_key_exists( $k, $c ) && update_option( $k, absint( $c[ $k ] ) );
	}
	( array_key_exists( 'permalink_structure', $c ) || array_key_exists( 'permalinks', $c ) ) && update_option( 'permalink_structure', array_key_exists( 'permalink_structure', $c ) ? sanitize_text_field( (string) $c['permalink_structure'] ) : ( 'plain' === (string) $c['permalinks'] ? '' : '/%postname%/' ) );
	array_key_exists( 'show_on_front', $c ) && update_option( 'show_on_front', 'page' === (string) $c['show_on_front'] ? 'page' : 'posts' );
	array_key_exists( 'posts_per_page', $c ) && update_option( 'posts_per_page', max( 1, min( 100, absint( $c['posts_per_page'] ) ) ) );
	array_key_exists( 'date_format', $c ) && pwmlang_e2e_write_raw_option( 'date_format', sanitize_text_field( (string) $c['date_format'] ) );
	$loc = array_key_exists( 'WPLANG', $c ) || array_key_exists( 'locale', $c ) ? sanitize_locale_name( (string) ( $c['WPLANG'] ?? $c['locale'] ?? '' ) ) : null;
	null !== $loc && update_option( 'WPLANG', 'en_US' === $loc ? '' : $loc );
	( array_key_exists( 'wp_attachment_pages_enabled', $c ) || array_key_exists( 'attachment_pages', $c ) ) && update_option( 'wp_attachment_pages_enabled', rest_sanitize_boolean( $c['wp_attachment_pages_enabled'] ?? $c['attachment_pages'] ?? false ) ? '1' : '0' );
	return (string) get_option( 'permalink_structure', '' ) !== $prev;
}

function pwmlang_e2e_reset( array $params = array() ): array|WP_Error {
	global $wpdb;
	$prev_permalink = (string) get_option( 'permalink_structure', '' );
	$prev_fp        = pwmlang_e2e_rewrite_fp();
	pwmlang_e2e_cleanup_uploads();
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Test-only bulk reset over fixed tables.
	array_map( static fn( string $sql ) => $wpdb->query( $sql ), array( "DELETE FROM {$wpdb->posts}", "DELETE FROM {$wpdb->postmeta}", "DELETE FROM {$wpdb->comments}", "DELETE FROM {$wpdb->commentmeta}", "DELETE FROM {$wpdb->term_relationships}", "DELETE FROM {$wpdb->termmeta}", "DELETE FROM {$wpdb->term_taxonomy} WHERE term_id <> 1", "DELETE FROM {$wpdb->terms} WHERE term_id <> 1", "UPDATE {$wpdb->term_taxonomy} SET count = 0, parent = 0, description = '' WHERE term_id = 1", "DELETE FROM {$wpdb->usermeta} WHERE user_id <> 1", "DELETE FROM {$wpdb->users} WHERE ID <> 1" ) );
	empty( $wpdb->get_results( "SHOW COLUMNS FROM {$wpdb->terms} LIKE 'language'" ) ) || $wpdb->query( "UPDATE {$wpdb->terms} SET language = NULL WHERE term_id = 1" );
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->usermeta} WHERE user_id = 1 AND meta_key = %s", 'pwmlang_admin_language' ) );
	foreach ( array( 'pwmlang_post_translations', 'pwmlang_term_translations', 'pwmlang_attachment_file_references' ) as $suffix ) {
		$t = $wpdb->prefix . $suffix;
		$wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) === $t && $wpdb->query( "DELETE FROM {$t}" );
	}
	array_map( 'delete_option', array( 'pwmlang_settings', 'pwmlang_option_values' ) );
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND option_name NOT IN (%s, %s, %s)", $wpdb->esc_like( 'pwmlang_' ) . '%', 'pwmlang_schema_version', 'pwmlang_attachment_reference_index_version', 'pwmlang_attachment_reference_index_generation' ) );
	// phpcs:enable
	wp_cache_flush();
	class_exists( '\PressWOW\MultiLanguage\Media\Attachment_Reference_Index' ) && update_option( \PressWOW\MultiLanguage\Media\Attachment_Reference_Index::VERSION_OPTION, \PressWOW\MultiLanguage\Media\Attachment_Reference_Index::VERSION, false );
	$api = class_exists( '\PressWOW\MultiLanguage\Plugin' ) ? \PressWOW\MultiLanguage\Plugin::initialized()?->public_api() : null;
	$ctx = null !== $api ? ( new ReflectionProperty( $api, 'context' ) )->getValue( $api ) : null;
	$ctx = $ctx instanceof \PressWOW\MultiLanguage\Context\Scoped_Context ? $ctx : null;
	$ctx?->replace( new \PressWOW\MultiLanguage\Context\Language_Context( null, true, 'reset' ) );

	$finish = static function () use ( $params, $prev_permalink, $prev_fp ): array|WP_Error {
		remove_theme_mod( 'nav_menu_locations' );
		array_map( 'wp_clear_scheduled_hook', array( 'pwmlang_run_jobs', 'pwmlang_retry_comment_language' ) );
		array_map( static fn( array $p ) => pwmlang_e2e_write_raw_option( $p[0], $p[1] ), array( array( 'blogname', 'Test Site' ), array( 'blogdescription', '' ), array( 'date_format', 'F j, Y' ), array( 'time_format', 'g:i a' ) ) );
		array_map( static fn( array $p ) => update_option( $p[0], $p[1] ), array( array( 'permalink_structure', '/%postname%/' ), array( 'show_on_front', 'posts' ), array( 'page_on_front', 0 ), array( 'page_for_posts', 0 ), array( 'posts_per_page', 10 ), array( 'WPLANG', '' ), array( 'wp_attachment_pages_enabled', '0' ), array( 'sticky_posts', array() ) ) );
		wp_cache_flush();
		$mutations = array_map( static fn( $l ) => array_combine( array( 'action', 'language' ), array( 'add_language', (array) $l ) ), (array) ( $params['languages'] ?? array() ) );
		if ( ! empty( $params['defaultLanguage'] ) ) {
			$mutations[] = array_combine( array( 'action', 'code' ), array( 'set_default', (string) $params['defaultLanguage'] ) );
		}
		foreach ( array( array( 'postTypes', 'set_post_type_mode', false ), array( 'postTypeModes', 'set_post_type_mode', true ), array( 'taxonomies', 'set_taxonomy_mode', false ), array( 'taxonomyModes', 'set_taxonomy_mode', true ) ) as [$k, $act, $mapped] ) {
			foreach ( (array) ( $params[ $k ] ?? array() ) as $a => $b ) {
				$mutations[] = array_combine( array( 'action', 'object_type', 'mode' ), array( $act, (string) ( $mapped ? $a : $b ), $mapped ? (string) $b : 'linked' ) );
			}
		}
		foreach ( $mutations as $payload ) {
			$sub = new WP_REST_Request( 'POST', '/pwmlang/v1/settings' );
			$sub->set_header( 'Content-Type', 'application/json' );
			$sub->set_body( (string) wp_json_encode( $payload ) );
			$res = rest_do_request( $sub );
			if ( $res->is_error() ) {
				return $res->as_error();
			}
		}
		if ( ! empty( $params['siteConfig'] ) && is_array( $params['siteConfig'] ) ) {
			$site_err = pwmlang_e2e_apply_site_config( $params['siteConfig'] );
			if ( $site_err instanceof WP_Error ) {
				return $site_err;
			}
		}
		$new_permalink = (string) get_option( 'permalink_structure', '' );
		if ( $prev_permalink !== $new_permalink ) {
			flush_rewrite_rules( true );
		} elseif ( pwmlang_e2e_rewrite_fp() !== $prev_fp || ( '' !== $new_permalink && empty( get_option( 'rewrite_rules' ) ) ) ) {
			flush_rewrite_rules( false );
		}
		$baseline_id = empty( $params['baseline'] ) ? 0 : (int) wp_insert_post( array_combine( array( 'post_type', 'post_status', 'post_title', 'post_name', 'post_content' ), array( 'post', 'publish', 'Hello world!', 'hello-world', 'Welcome to WordPress. This ordinary page is unchanged.' ) ) );
		return array_combine( array( 'baseline_id', 'reset' ), array( $baseline_id, true ) );
	};
	return null !== $ctx ? $ctx->with_all_languages( $finish ) : $finish();
}

function pwmlang_e2e_assign_post( int $id, string $lang, string $slug, string $mkey, string $mval, bool $unassigned = false, bool $att = false ): true|WP_Error {
	global $wpdb;
	'' !== $mval && update_post_meta( $id, $mkey, sanitize_text_field( $mval ) );
	if ( $unassigned ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Test fixture for unassigned post.
		$wpdb->update( $wpdb->posts, array( 'language' => null ), array( 'ID' => $id ) );
		clean_post_cache( $id );
	} elseif ( '' !== $lang && function_exists( 'pwmlang_set_post_language' ) ) {
		$ok = pwmlang_set_post_language( $id, $lang );
		if ( $ok instanceof WP_Error ) {
			$att ? wp_delete_attachment( $id, true ) : wp_delete_post( $id, true );
			return $ok;
		}
	}
	if ( '' !== $slug ) {
		$up = wp_update_post( array_combine( array( 'ID', 'post_name' ), array( $id, $slug ) ), true );
		if ( ! $att && $up instanceof WP_Error ) {
			wp_delete_post( $id, true );
			return $up;
		}
	}
	return true;
}

function pwmlang_e2e_posts_route( array $b ): array|WP_Error {
	$type = sanitize_key( (string) ( $b['post_type'] ?? 'post' ) );
	if ( ! in_array( $type, array( 'post', 'page', 'pwmlang_e2e_book', 'pwmlang_e2e_classic' ), true ) ) {
		return pwmlang_e2e_err( 'pwmlang_e2e_invalid_post_type', 'That fixture post type is not allowlisted.' );
	}
	$count  = max( 1, min( 500, absint( $b['count'] ?? 1 ) ) );
	$status = sanitize_key( (string) ( $b['post_status'] ?? $b['status'] ?? 'publish' ) );
	$title  = sanitize_text_field( (string) ( $b['post_title'] ?? $b['exact_title'] ?? '' ) );
	$slug   = sanitize_title( (string) ( $b['post_name'] ?? $b['exact_slug'] ?? '' ) );
	$lang   = sanitize_key( (string) ( $b['language'] ?? '' ) );
	$ids    = array();
	$urls   = array();
	for ( $i = 1; $i <= $count; ++$i ) {
		$data = array_combine( array( 'post_type', 'post_status', 'post_title', 'post_name', 'post_content', 'post_excerpt', 'post_parent' ), array( $type, in_array( $status, array( 'draft', 'pending', 'private', 'publish' ), true ) ? $status : 'publish', '' !== $title ? $title : sanitize_text_field( (string) ( $b['title_prefix'] ?? 'Fixture post' ) ) . ' ' . $i, '' !== $slug ? 'pwmlang-e2e-staging-' . wp_generate_uuid4() : sanitize_title( (string) ( $b['slug_prefix'] ?? 'fixture-post' ) ) . '-' . $i, wp_kses_post( (string) ( $b['post_content'] ?? $b['content'] ?? 'Fixture content ' . $i ) ), wp_kses_post( (string) ( $b['post_excerpt'] ?? $b['excerpt'] ?? 'Fixture excerpt ' . $i ) ), absint( $b['post_parent'] ?? $b['parent'] ?? 0 ) ) );
		if ( ! empty( $b['date'] ) ) {
			$data['post_date']     = sanitize_text_field( (string) $b['date'] );
			$data['post_date_gmt'] = get_gmt_from_date( $data['post_date'] );
		}
		if ( ! empty( $b['author'] ) ) {
			$data['post_author'] = absint( $b['author'] );
		}
		$id = wp_insert_post( $data, true );
		if ( $id instanceof WP_Error ) {
			return $id;
		}
		array_map( static fn( $mv, $mk ) => update_post_meta( $id, sanitize_key( (string) $mk ), $mv ), (array) ( $b['meta'] ?? array() ), array_keys( (array) ( $b['meta'] ?? array() ) ) );
		$ok = pwmlang_e2e_assign_post( $id, $lang, $slug, PWMLANG_E2E_LINKED_META, (string) ( $b['linked_meta'] ?? '' ), ! empty( $b['unassigned'] ) );
		if ( $ok instanceof WP_Error ) {
			return $ok;
		}
		$terms = ! empty( $b['terms'] ) && is_array( $b['terms'] ) ? $b['terms'] : ( ! empty( $b['taxonomy'] ) && ! empty( $b['term_ids'] ) ? array( (string) $b['taxonomy'] => $b['term_ids'] ) : array() );
		array_map( static fn( $tids, $tax ) => wp_set_object_terms( $id, array_map( 'absint', (array) $tids ), sanitize_key( (string) $tax ), false ), $terms, array_keys( $terms ) );
		$ids[]                = $id;
		$urls[ (string) $id ] = (string) get_permalink( $id );
	}
	return array_combine( array( 'ids', 'urls' ), array( $ids, $urls ) );
}

function pwmlang_e2e_terms_route( array $b ): array|WP_Error {
	$tax = sanitize_key( (string) ( $b['taxonomy'] ?? 'category' ) );
	if ( ! in_array( $tax, array( 'category', 'post_tag', 'pwmlang_e2e_topic' ), true ) ) {
		return pwmlang_e2e_err( 'pwmlang_e2e_invalid_taxonomy', 'That fixture taxonomy is not allowlisted.' );
	}
	$count = max( 1, min( 500, absint( $b['count'] ?? 1 ) ) );
	$lang  = sanitize_key( (string) ( $b['language'] ?? '' ) );
	$name  = sanitize_text_field( (string) ( $b['name'] ?? $b['exact_name'] ?? '' ) );
	$slug  = sanitize_title( (string) ( $b['slug'] ?? $b['exact_slug'] ?? '' ) );
	$ids   = array();
	for ( $i = 1; $i <= $count; ++$i ) {
		$res = wp_insert_term( '' !== $name ? $name : sanitize_text_field( (string) ( $b['name_prefix'] ?? 'Fixture term' ) ) . ' ' . $i, $tax, array_combine( array( 'slug', 'parent', 'description', 'pwmlang_language' ), array( '' !== $slug ? $slug : sanitize_title( (string) ( $b['slug_prefix'] ?? 'fixture-term' ) ) . '-' . $i, absint( $b['parent'] ?? 0 ), sanitize_text_field( (string) ( $b['description'] ?? '' ) ), $lang ) ) );
		if ( $res instanceof WP_Error ) {
			return $res;
		}
		$tid = (int) $res['term_id'];
		'' !== (string) ( $b['linked_meta'] ?? '' ) && update_term_meta( $tid, PWMLANG_E2E_TERM_META, sanitize_text_field( (string) $b['linked_meta'] ) );
		if ( '' !== $lang && function_exists( 'pwmlang_set_term_language' ) ) {
			$ok = pwmlang_set_term_language( $tid, $tax, $lang );
			if ( $ok instanceof WP_Error ) {
				wp_delete_term( $tid, $tax );
				return $ok;
			}
		}
		$ids[] = $tid;
	}
	return array( 'ids' => $ids );
}

function pwmlang_e2e_comments_route( array $b ): array|WP_Error {
	$post_id = absint( $b['post_id'] ?? 0 );
	if ( ! get_post( $post_id ) ) {
		return pwmlang_e2e_err( 'pwmlang_e2e_missing_post', 'The comment fixture post does not exist.' );
	}
	$count  = max( 1, min( 200, absint( $b['count'] ?? 1 ) ) );
	$status = (string) ( $b['status'] ?? '1' );
	$ids    = array();
	for ( $i = 1; $i <= $count; ++$i ) {
		$id = wp_insert_comment( array_combine( array( 'comment_post_ID', 'comment_author', 'comment_author_email', 'comment_content', 'comment_approved' ), array( $post_id, sanitize_text_field( (string) ( $b['author'] ?? 'Fixture Author ' . $i ) ), 'fixture-' . $i . '@example.test', sanitize_text_field( (string) ( $b['content'] ?? 'Fixture comment ' . $i ) ), in_array( $status, array( '0', '1', 'spam', 'trash' ), true ) ? $status : '1' ) ) );
		if ( false === $id ) {
			return pwmlang_e2e_err( 'pwmlang_e2e_comment_failed', 'The comment fixture could not be created.', 500 );
		}
		$ids[] = (int) $id;
	}
	return array( 'ids' => $ids );
}
function pwmlang_e2e_attachments_route( array $b ): array|WP_Error {
	function_exists( 'wp_generate_attachment_metadata' ) || require_once ABSPATH . 'wp-admin/includes/image.php';
	// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Fixed 1x1 transparent PNG fixture.
	$png    = (string) base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true );
	$count  = max( 1, min( 32, absint( $b['count'] ?? 1 ) ) );
	$parent = absint( $b['post_parent'] ?? $b['parent'] ?? 0 );
	$lang   = sanitize_key( (string) ( $b['language'] ?? '' ) );
	$slug   = sanitize_title( (string) ( $b['slug'] ?? '' ) );
	$path   = '';
	$ids    = array();
	for ( $i = 1; $i <= $count; ++$i ) {
		if ( '' === $path || empty( $b['shared_file'] ) ) {
			$up = wp_upload_bits( 'pwmlang-e2e-' . wp_generate_uuid4() . '.png', null, $png );
			if ( ! empty( $up['error'] ) ) {
				return pwmlang_e2e_err( 'pwmlang_e2e_upload_failed', (string) $up['error'], 500 );
			}
			$path = (string) $up['file'];
		}
		$id = wp_insert_attachment( array_combine( array( 'post_title', 'post_name', 'post_excerpt', 'post_content', 'post_status', 'post_mime_type', 'post_parent' ), array( sanitize_text_field( (string) ( $b['title'] ?? 'Fixture attachment' ) ) . ( 1 < $count ? ' ' . $i : '' ), '' === $slug ? '' : 'pwmlang-e2e-staging-' . wp_generate_uuid4(), sanitize_text_field( (string) ( $b['caption'] ?? '' ) ), wp_kses_post( (string) ( $b['description'] ?? '' ) ), 'inherit', 'image/png', $parent ) ), $path, $parent, true );
		if ( $id instanceof WP_Error ) {
			return $id;
		}
		update_post_meta( $id, '_wp_attachment_metadata', wp_generate_attachment_metadata( $id, $path ) );
		'' !== (string) ( $b['alt'] ?? '' ) && update_post_meta( $id, '_wp_attachment_image_alt', sanitize_text_field( (string) $b['alt'] ) );
		$ok = pwmlang_e2e_assign_post( $id, $lang, $slug, PWMLANG_E2E_ATTACHMENT_META, (string) ( $b['linked_meta'] ?? '' ), false, true );
		if ( $ok instanceof WP_Error ) {
			return $ok;
		}
		$ids[] = $id;
	}
	return array( 'ids' => $ids );
}
function pwmlang_e2e_jobs_route( array $b ): array|WP_Error {
	if ( ! class_exists( '\PressWOW\MultiLanguage\Jobs\Job' ) || ! class_exists( '\PressWOW\MultiLanguage\Jobs\Job_Store' ) ) {
		return pwmlang_e2e_err( 'pwmlang_e2e_plugin_inactive', 'The plugin must be active to seed jobs.', 409 );
	}
	global $wpdb;
	$store = new \PressWOW\MultiLanguage\Jobs\Job_Store( $wpdb );
	$count = max( 1, min( 20, absint( $b['count'] ?? 1 ) ) );
	$state = sanitize_key( (string) ( $b['state'] ?? 'pending' ) );
	$ids   = array();
	for ( $i = 1; $i <= $count; ++$i ) {
		$job = \PressWOW\MultiLanguage\Jobs\Job::create( 'e2e_probe', array_combine( array( 'marker', 'index', 'language' ), array( sanitize_text_field( (string) ( $b['marker'] ?? 'fixture' ) ), $i, sanitize_key( (string) ( $b['language'] ?? '' ) ) ) ) );
		$job = 'failed' === $state ? $job->start()->record_error( 'Deterministic E2E failure.', true ) : $job;
		$store->save( $job );
		$ids[] = $job->id();
	}
	return array( 'ids' => $ids );
}
function pwmlang_e2e_site_config_route( array $b ): array|WP_Error {
	$changed = pwmlang_e2e_apply_site_config( $b );
	if ( $changed instanceof WP_Error ) {
		return $changed;
	}
	wp_cache_flush();
	( $changed || array_intersect( array_keys( $b ), array( 'show_on_front', 'page_on_front', 'page_for_posts', 'attachment_pages', 'wp_attachment_pages_enabled' ) ) ) && flush_rewrite_rules( $changed );
	return array_combine( array( 'permalink_structure', 'show_on_front', 'page_on_front', 'page_for_posts', 'posts_per_page', 'date_format', 'locale', 'attachment_pages' ), array( (string) get_option( 'permalink_structure' ), (string) get_option( 'show_on_front' ), (int) get_option( 'page_on_front' ), (int) get_option( 'page_for_posts' ), (int) get_option( 'posts_per_page' ), (string) get_option( 'date_format' ), get_locale(), '1' === get_option( 'wp_attachment_pages_enabled', '0' ) ) );
}

defined( 'WP_CLI' ) && WP_CLI && WP_CLI::add_command( 'pwmlang-e2e reset', static fn( array $a, array $assoc ) => WP_CLI::line( (string) wp_json_encode( pwmlang_e2e_reset( array( 'baseline' => isset( $assoc['baseline'] ) ) ) ) ) );
