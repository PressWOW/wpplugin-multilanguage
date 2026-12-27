<?php
/**
 * Capability-gated test fixtures for the disposable Playwright environments.
 *
 * This file is mapped as an mu-plugin only by the test wp-env configurations.
 * Production code never loads or references it.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// The integration suite shares this wp-env mapping but owns its own fixtures.
if ( defined( 'WP_TESTS_TABLE_PREFIX' ) ) {
	return;
}

if ( ! defined( 'DISABLE_WP_CRON' ) ) {
	define( 'DISABLE_WP_CRON', true );
}

const PWMLANG_E2E_NAMESPACE          = 'pwmlang-e2e/v1';
const PWMLANG_E2E_MAX_BULK           = 10000;
const PWMLANG_E2E_FAULT_OPTION       = '_pwmlang_e2e_faults';
const PWMLANG_E2E_SEO_OPTION         = '_pwmlang_e2e_seo_owner';
const PWMLANG_E2E_MEDIA_FILES_OPTION = '_pwmlang_e2e_media_files';
const PWMLANG_E2E_LINKED_META        = 'pwmlang_e2e_linked_value';
const PWMLANG_E2E_TERM_META          = 'pwmlang_e2e_term_value';
const PWMLANG_E2E_ATTACHMENT_META    = 'pwmlang_e2e_attachment_note';
const PWMLANG_E2E_FAIL_SYNC_META     = 'pwmlang_e2e_fail_sync';

/*
* wp-env keeps WordPress core at the host root. In the isolated subdirectory
* project, translate only the fixed public-home prefix before core parses the
* request; admin, REST, assets, and production plugin code remain untouched.
*/
if (
	defined( 'PWMLANG_E2E_FRONTEND_PREFIX' )
	&& is_string( PWMLANG_E2E_FRONTEND_PREFIX )
	&& '/site' === PWMLANG_E2E_FRONTEND_PREFIX
	&& isset( $_SERVER['REQUEST_URI'] )
) {
	$pwmlang_e2e_request_uri = (string) wp_unslash( $_SERVER['REQUEST_URI'] );
	if (
		'/site' === $pwmlang_e2e_request_uri
		|| str_starts_with( $pwmlang_e2e_request_uri, '/site/' )
		|| str_starts_with( $pwmlang_e2e_request_uri, '/site?' )
	) {
		$translated_uri         = substr( $pwmlang_e2e_request_uri, 5 );
		$_SERVER['REQUEST_URI'] = false === $translated_uri || '' === $translated_uri ? '/' : $translated_uri;
	}
	unset( $pwmlang_e2e_request_uri );
}

/**
 * Register stable content types used across browser suites.
 */
add_action(
	'init',
	static function (): void {
		register_post_type(
			'pwmlang_e2e_book',
			array(
				'label'        => 'E2E Books',
				'public'       => true,
				'show_in_rest' => true,
				'has_archive'  => true,
				'rewrite'      => array( 'slug' => 'books' ),
				'supports'     => array( 'title', 'editor', 'excerpt', 'thumbnail', 'comments', 'multilanguage' ),
				'capabilities' => array( 'create_posts' => 'pwmlang_e2e_create_books' ),
				'map_meta_cap' => true,
			)
		);
		foreach ( array( 'administrator', 'editor' ) as $role_name ) {
			$role = get_role( $role_name );
			if ( $role instanceof WP_Role ) {
				$role->add_cap( 'pwmlang_e2e_create_books' );
			}
		}
		register_post_type(
			'pwmlang_e2e_classic',
			array(
				'label'        => 'E2E Classic',
				'public'       => true,
				'show_in_rest' => false,
				'has_archive'  => true,
				'rewrite'      => array( 'slug' => 'classic-records' ),
				'supports'     => array( 'title', 'editor' ),
			)
		);
		register_taxonomy(
			'pwmlang_e2e_topic',
			array( 'post', 'pwmlang_e2e_book' ),
			array(
				'label'              => 'E2E Topics',
				'public'             => true,
				'publicly_queryable' => true,
				'show_in_rest'       => true,
				'hierarchical'       => true,
				'rewrite'            => array( 'slug' => 'topics' ),
				'multilanguage'      => true,
			)
		);
		add_post_type_support( 'post', 'custom-fields' );
		register_post_meta(
			'post',
			PWMLANG_E2E_LINKED_META,
			array(
				'type'              => 'string',
				'single'            => true,
				'show_in_rest'      => array(
					'schema' => array(
						'type'    => 'string',
						'context' => array( 'view', 'embed', 'edit' ),
					),
				),
				'sanitize_callback' => 'sanitize_text_field',
				'auth_callback'     => static fn( bool $allowed, string $meta_key, int $post_id ): bool => $allowed || current_user_can( 'edit_post', $post_id ),
			)
		);
		register_post_meta(
			'post',
			PWMLANG_E2E_FAIL_SYNC_META,
			array(
				'type'              => 'boolean',
				'single'            => true,
				'show_in_rest'      => true,
				'sanitize_callback' => 'rest_sanitize_boolean',
				'auth_callback'     => static fn( bool $allowed, string $meta_key, int $post_id ): bool => $allowed || current_user_can( 'edit_post', $post_id ),
			)
		);
		add_post_type_support( 'attachment', 'custom-fields' );
		register_post_meta(
			'attachment',
			PWMLANG_E2E_ATTACHMENT_META,
			array(
				'type'              => 'string',
				'single'            => true,
				'show_in_rest'      => array(
					'schema' => array(
						'type'    => 'string',
						'context' => array( 'view', 'embed', 'edit' ),
					),
				),
				'sanitize_callback' => 'sanitize_text_field',
				'auth_callback'     => static fn( bool $allowed, string $meta_key, int $post_id ): bool => $allowed || current_user_can( 'edit_post', $post_id ),
			)
		);
		register_term_meta(
			'category',
			PWMLANG_E2E_TERM_META,
			array(
				'type'              => 'string',
				'single'            => true,
				'show_in_rest'      => array(
					'schema' => array(
						'type'    => 'string',
						'context' => array( 'view', 'embed', 'edit' ),
					),
				),
				'sanitize_callback' => 'sanitize_text_field',
				'auth_callback'     => static fn( bool $allowed ): bool => $allowed || current_user_can( 'manage_categories' ),
			)
		);
	},
	5
);

/**
 * Register explicit test-only fields through the public integration contract.
 */
add_filter(
	'pwmlang_post_fields',
	static function ( array $fields, string $post_type ): array {
		if ( 'post' === $post_type ) {
			$fields['e2e_linked_value'] = array(
				'key'      => 'e2e_linked_value',
				'label'    => 'E2E linked value',
				'storage'  => 'post_meta',
				'meta_key' => PWMLANG_E2E_LINKED_META,
				'copy'     => true,
				'link'     => true,
			);
		}

		return $fields;
	},
	10,
	2
);
add_filter(
	'pwmlang_attachment_fields',
	static function ( array $fields ): array {
		$fields['e2e_attachment_note'] = array(
			'key'      => 'e2e_attachment_note',
			'label'    => 'E2E attachment note',
			'storage'  => 'post_meta',
			'meta_key' => PWMLANG_E2E_ATTACHMENT_META,
			'copy'     => true,
			'link'     => true,
		);

		return $fields;
	}
);

/**
 * Deny one exact term member for the closed limited-member test profile.
 *
 * @param array<int, string> $caps Required primitive capabilities.
 * @param array<int, mixed>  $args Meta-capability arguments.
 * @return array<int, string>
 */
add_filter(
	'map_meta_cap',
	static function ( array $caps, string $cap, int $user_id, array $args ): array {
		if ( ! in_array( $cap, array( 'edit_term', 'delete_term' ), true ) ) {
			return $caps;
		}
		$denied = (int) get_user_meta( $user_id, '_pwmlang_e2e_denied_term', true );
		$term   = (int) ( $args[0] ?? 0 );

		return 0 < $denied && $denied === $term ? array( 'do_not_allow' ) : $caps;
	},
	5,
	4
);

/**
 * Simulate an SEO integration that truthfully owns canonical output.
 */
if ( '1' === get_option( PWMLANG_E2E_SEO_OPTION, '0' ) ) {
	if ( ! defined( 'PWSEO_VERSION' ) ) {
		define( 'PWSEO_VERSION', 'e2e-simulated' );
	}
	add_filter( 'pwmlang_canonical_is_owned', '__return_true', PHP_INT_MAX );
	add_action(
		'init',
		static function (): void {
			remove_action( 'wp_head', 'rel_canonical' );
		},
		PHP_INT_MAX
	);
	add_action(
		'wp_head',
		static function (): void {
			$url = function_exists( 'pwmlang_get_canonical_url' ) ? pwmlang_get_canonical_url() : '';
			if ( '' === $url ) {
				$path = isset( $GLOBALS['wp']->request ) ? (string) $GLOBALS['wp']->request : '';
				$url  = home_url( '/' . ltrim( $path, '/' ) );
			}
			printf(
				"<link rel=\"canonical\" data-pwmlang-e2e-owner=\"presswow-seo\" href=\"%s\" />\n",
				esc_url( $url )
			);
		},
		8
	);
}

/**
 * Enable deterministic, narrowly scoped failure seams.
 */
$pwmlang_e2e_faults = get_option( PWMLANG_E2E_FAULT_OPTION, array() );
if ( is_array( $pwmlang_e2e_faults ) ) {
	if ( ! empty( $pwmlang_e2e_faults['post_insert'] ) ) {
		add_filter(
			'wp_insert_post_empty_content',
			static function ( bool $maybe_empty, array $postarr ): bool {
				return str_starts_with( (string) ( $postarr['post_title'] ?? '' ), '[PWMLANG E2E FAULT]' ) ? true : $maybe_empty;
			},
			PHP_INT_MAX,
			2
		);
	}
	if ( ! empty( $pwmlang_e2e_faults['term_insert'] ) ) {
		add_filter(
			'pre_insert_term',
			static function ( string|\WP_Error $term ): string|\WP_Error {
				return is_string( $term ) && str_starts_with( $term, '[PWMLANG E2E FAULT]' )
					? new WP_Error( 'pwmlang_e2e_term_fault', 'Deterministic E2E term insertion fault.' )
					: $term;
			}
		);
	}
	if ( ! empty( $pwmlang_e2e_faults['upload'] ) ) {
		add_filter(
			'wp_handle_upload_prefilter',
			static function ( array $file ): array {
				if ( str_starts_with( (string) ( $file['name'] ?? '' ), 'pwmlang-e2e-fault-' ) ) {
					$file['error'] = 'Deterministic E2E upload fault.';
				}

				return $file;
			}
		);
	}
	if ( ! empty( $pwmlang_e2e_faults['translation_observer'] ) ) {
		add_action(
			'pwmlang_translation_created',
			static function (): void {
				throw new RuntimeException( 'Deterministic E2E translation observer fault.' );
			},
			1
		);
	}
	if ( ! empty( $pwmlang_e2e_faults['single_item_batches'] ) ) {
		add_filter( 'pwmlang_batch_size', static fn(): int => 1, PHP_INT_MAX );
	}
	if ( ! empty( $pwmlang_e2e_faults['attachment_opt_out'] ) ) {
		add_filter(
			'pwmlang_should_translate_attachment',
			static function ( bool $translate, int $attachment_id, array $post_data ): bool {
				unset( $attachment_id );

				return str_starts_with( (string) ( $post_data['post_title'] ?? '' ), '[PWMLANG E2E OPT OUT]' )
					? false
					: $translate;
			},
			10,
			3
		);
	}
	if ( ! empty( $pwmlang_e2e_faults['sync_meta'] ) ) {
		add_filter(
			'update_post_metadata',
			static function ( mixed $check, int $object_id, string $meta_key ): mixed {
				if (
					PWMLANG_E2E_LINKED_META === $meta_key
					&& (bool) get_post_meta( $object_id, PWMLANG_E2E_FAIL_SYNC_META, true )
				) {
					return false;
				}

				return $check;
			},
			10,
			3
		);
	}
}

/**
 * Return an authorization error without disclosing helper behavior.
 */
function pwmlang_e2e_permission( WP_REST_Request $request ): true|WP_Error {
	if ( ! is_user_logged_in() ) {
		return new WP_Error( 'pwmlang_e2e_unauthorized', 'Authentication is required.', array( 'status' => 401 ) );
	}
	if ( ! current_user_can( 'manage_options' ) ) {
		return new WP_Error( 'pwmlang_e2e_forbidden', 'Administrator access is required.', array( 'status' => 403 ) );
	}
	$nonce = (string) $request->get_header( 'X-WP-Nonce' );
	if ( '' === $nonce || ! wp_verify_nonce( $nonce, 'wp_rest' ) ) {
		return new WP_Error( 'pwmlang_e2e_nonce_required', 'A valid REST nonce is required.', array( 'status' => 403 ) );
	}

	return true;
}

/**
 * Require the additional fault-control secret.
 */
function pwmlang_e2e_fault_permission( WP_REST_Request $request ): true|WP_Error {
	$allowed = pwmlang_e2e_permission( $request );
	if ( $allowed instanceof WP_Error ) {
		return $allowed;
	}
	$expected = defined( 'PWMLANG_E2E_SECRET' ) ? (string) PWMLANG_E2E_SECRET : '';
	$actual   = (string) $request->get_header( 'X-PWMLANG-E2E-Secret' );
	if ( '' === $expected || '' === $actual || ! hash_equals( $expected, $actual ) ) {
		return new WP_Error( 'pwmlang_e2e_secret_required', 'The test-control secret is invalid.', array( 'status' => 403 ) );
	}

	return true;
}

/**
 * Reject undeclared JSON properties at the callback boundary.
 *
 * @param array<int, string> $allowed Allowed property names.
 */
function pwmlang_e2e_reject_unknown( WP_REST_Request $request, array $allowed ): ?WP_Error {
	$body = $request->get_json_params();
	if ( ! is_array( $body ) ) {
		$body = array();
	}
	$unknown = array_diff( array_keys( $body ), $allowed );

	return empty( $unknown )
	? null
	: new WP_Error( 'pwmlang_e2e_unknown_property', 'The request contains an unknown property.', array( 'status' => 400 ) );
}

/**
 * Shared strict identifier argument.
 *
 * @return array<string, mixed>
 */
function pwmlang_e2e_identifier_arg(): array {
	return array(
		'type'              => 'string',
		'pattern'           => '^[a-z][a-z0-9_-]{0,31}$',
		'maxLength'         => 32,
		'sanitize_callback' => 'sanitize_key',
		'validate_callback' => 'rest_validate_request_arg',
	);
}

/**
 * Shared bounded count argument.
 *
 * @return array<string, mixed>
 */
function pwmlang_e2e_count_arg( int $maximum = PWMLANG_E2E_MAX_BULK ): array {
	return array(
		'type'              => 'integer',
		'default'           => 1,
		'minimum'           => 1,
		'maximum'           => $maximum,
		'sanitize_callback' => 'absint',
		'validate_callback' => 'rest_validate_request_arg',
	);
}

/**
 * Shared optional language argument.
 *
 * @return array<string, mixed>
 */
function pwmlang_e2e_language_arg(): array {
	return array(
		'type'              => 'string',
		'default'           => '',
		'pattern'           => '^(?:[a-z]{2})?$',
		'sanitize_callback' => 'sanitize_key',
		'validate_callback' => 'rest_validate_request_arg',
	);
}

add_action(
	'rest_api_init',
	static function (): void {
		register_rest_route(
			PWMLANG_E2E_NAMESPACE,
			'/reset',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => 'pwmlang_e2e_reset_route',
				'permission_callback' => 'pwmlang_e2e_permission',
				'args'                => array(
					'baseline' => array(
						'type'              => 'boolean',
						'default'           => false,
						'sanitize_callback' => 'rest_sanitize_boolean',
						'validate_callback' => 'rest_validate_request_arg',
					),
				),
			)
		);
		register_rest_route(
			PWMLANG_E2E_NAMESPACE,
			'/fixtures/posts',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => 'pwmlang_e2e_posts_route',
				'permission_callback' => 'pwmlang_e2e_permission',
				'args'                => array(
					'count'        => pwmlang_e2e_count_arg(),
					'language'     => pwmlang_e2e_language_arg(),
					'unassigned'   => array(
						'type'              => 'boolean',
						'default'           => false,
						'sanitize_callback' => 'rest_sanitize_boolean',
						'validate_callback' => 'rest_validate_request_arg',
					),
					'post_type'    => pwmlang_e2e_identifier_arg(),
					'status'       => array(
						'type'              => 'string',
						'default'           => 'publish',
						'enum'              => array( 'draft', 'pending', 'private', 'publish' ),
						'sanitize_callback' => 'sanitize_key',
						'validate_callback' => 'rest_validate_request_arg',
					),
					'title_prefix' => array(
						'type'              => 'string',
						'default'           => 'Fixture post',
						'minLength'         => 1,
						'maxLength'         => 80,
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => 'rest_validate_request_arg',
					),
					'exact_title'  => array(
						'type'              => 'string',
						'default'           => '',
						'maxLength'         => 200,
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => 'rest_validate_request_arg',
					),
					'slug_prefix'  => array(
						'type'              => 'string',
						'default'           => 'fixture-post',
						'pattern'           => '^[a-z0-9][a-z0-9-]{0,79}$',
						'sanitize_callback' => static fn( mixed $value ): string => sanitize_title( (string) $value ),
						'validate_callback' => 'rest_validate_request_arg',
					),
					'exact_slug'   => array(
						'type'              => 'string',
						'default'           => '',
						'pattern'           => '^(?:[a-z0-9][a-z0-9-]{0,199})?$',
						'sanitize_callback' => static fn( mixed $value ): string => sanitize_title( (string) $value ),
						'validate_callback' => 'rest_validate_request_arg',
					),
					'content'      => array(
						'type'              => 'string',
						'default'           => '',
						'maxLength'         => 100000,
						'sanitize_callback' => static fn( mixed $value ): string => wp_kses_post( (string) $value ),
						'validate_callback' => 'rest_validate_request_arg',
					),
					'excerpt'      => array(
						'type'              => 'string',
						'default'           => '',
						'maxLength'         => 10000,
						'sanitize_callback' => static fn( mixed $value ): string => wp_kses_post( (string) $value ),
						'validate_callback' => 'rest_validate_request_arg',
					),
					'linked_meta'  => array(
						'type'              => 'string',
						'default'           => '',
						'maxLength'         => 10000,
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => 'rest_validate_request_arg',
					),
					'date'         => array(
						'type'              => 'string',
						'default'           => '',
						'pattern'           => '^(?:[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2})?$',
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => 'rest_validate_request_arg',
					),
					'author'       => array(
						'type'              => 'integer',
						'default'           => 0,
						'minimum'           => 0,
						'sanitize_callback' => 'absint',
						'validate_callback' => 'rest_validate_request_arg',
					),
					'taxonomy'     => pwmlang_e2e_identifier_arg(),
					'term_ids'     => array(
						'type'              => 'array',
						'default'           => array(),
						'maxItems'          => 32,
						'uniqueItems'       => true,
						'items'             => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'sanitize_callback' => static fn( mixed $value ): array => array_values( array_unique( array_map( 'absint', is_array( $value ) ? array_slice( $value, 0, 32 ) : array() ) ) ),
						'validate_callback' => 'rest_validate_request_arg',
					),
					'parent'       => array(
						'type'              => 'integer',
						'default'           => 0,
						'minimum'           => 0,
						'sanitize_callback' => 'absint',
						'validate_callback' => 'rest_validate_request_arg',
					),
				),
			)
		);
		register_rest_route(
			PWMLANG_E2E_NAMESPACE,
			'/fixtures/terms',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => 'pwmlang_e2e_terms_route',
				'permission_callback' => 'pwmlang_e2e_permission',
				'args'                => array(
					'count'       => pwmlang_e2e_count_arg(),
					'language'    => pwmlang_e2e_language_arg(),
					'taxonomy'    => pwmlang_e2e_identifier_arg(),
					'name_prefix' => array(
						'type'              => 'string',
						'default'           => 'Fixture term',
						'minLength'         => 1,
						'maxLength'         => 80,
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => 'rest_validate_request_arg',
					),
					'exact_name'  => array(
						'type'              => 'string',
						'default'           => '',
						'maxLength'         => 200,
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => 'rest_validate_request_arg',
					),
					'slug_prefix' => array(
						'type'              => 'string',
						'default'           => 'fixture-term',
						'pattern'           => '^[a-z0-9][a-z0-9-]{0,79}$',
						'sanitize_callback' => static fn( mixed $value ): string => sanitize_title( (string) $value ),
						'validate_callback' => 'rest_validate_request_arg',
					),
					'exact_slug'  => array(
						'type'              => 'string',
						'default'           => '',
						'pattern'           => '^(?:[a-z0-9][a-z0-9-]{0,199})?$',
						'sanitize_callback' => static fn( mixed $value ): string => sanitize_title( (string) $value ),
						'validate_callback' => 'rest_validate_request_arg',
					),
					'parent'      => array(
						'type'              => 'integer',
						'default'           => 0,
						'minimum'           => 0,
						'sanitize_callback' => 'absint',
						'validate_callback' => 'rest_validate_request_arg',
					),
				),
			)
		);
		register_rest_route(
			PWMLANG_E2E_NAMESPACE,
			'/fixtures/comments',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => 'pwmlang_e2e_comments_route',
				'permission_callback' => 'pwmlang_e2e_permission',
				'args'                => array(
					'count'   => pwmlang_e2e_count_arg( 1000 ),
					'post_id' => array(
						'required'          => true,
						'type'              => 'integer',
						'minimum'           => 1,
						'sanitize_callback' => 'absint',
						'validate_callback' => 'rest_validate_request_arg',
					),
					'status'  => array(
						'type'              => 'string',
						'default'           => '1',
						'enum'              => array( '0', '1', 'spam', 'trash' ),
						'sanitize_callback' => 'sanitize_key',
						'validate_callback' => 'rest_validate_request_arg',
					),
				),
			)
		);
		register_rest_route(
			PWMLANG_E2E_NAMESPACE,
			'/fixtures/attachments',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => 'pwmlang_e2e_attachments_route',
				'permission_callback' => 'pwmlang_e2e_permission',
				'args'                => array(
					'count'       => pwmlang_e2e_count_arg( 32 ),
					'language'    => pwmlang_e2e_language_arg(),
					'parent'      => array(
						'type'              => 'integer',
						'default'           => 0,
						'minimum'           => 0,
						'sanitize_callback' => 'absint',
						'validate_callback' => 'rest_validate_request_arg',
					),
					'shared_file' => array(
						'type'              => 'boolean',
						'default'           => false,
						'sanitize_callback' => 'rest_sanitize_boolean',
						'validate_callback' => 'rest_validate_request_arg',
					),
					'title'       => array(
						'type'              => 'string',
						'default'           => 'Fixture attachment',
						'minLength'         => 1,
						'maxLength'         => 200,
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => 'rest_validate_request_arg',
					),
					'slug'        => array(
						'type'              => 'string',
						'default'           => '',
						'pattern'           => '^(?:[a-z0-9][a-z0-9-]{0,199})?$',
						'sanitize_callback' => static fn( mixed $value ): string => sanitize_title( (string) $value ),
						'validate_callback' => 'rest_validate_request_arg',
					),
				),
			)
		);
		register_rest_route(
			PWMLANG_E2E_NAMESPACE,
			'/fixtures/jobs',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => 'pwmlang_e2e_jobs_route',
				'permission_callback' => 'pwmlang_e2e_fault_permission',
				'args'                => array(
					'count'    => pwmlang_e2e_count_arg( 20 ),
					'state'    => array(
						'type'              => 'string',
						'default'           => 'pending',
						'enum'              => array( 'pending', 'failed' ),
						'sanitize_callback' => 'sanitize_key',
						'validate_callback' => 'rest_validate_request_arg',
					),
					'marker'   => array(
						'type'              => 'string',
						'default'           => 'fixture',
						'minLength'         => 1,
						'maxLength'         => 80,
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => 'rest_validate_request_arg',
					),
					'language' => pwmlang_e2e_language_arg(),
				),
			)
		);
		register_rest_route(
			PWMLANG_E2E_NAMESPACE,
			'/inspect/(?P<resource>state|post|term|comment|attachment|jobs)',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => 'pwmlang_e2e_inspect_route',
				'permission_callback' => 'pwmlang_e2e_permission',
				'args'                => array(
					'resource' => array(
						'type'              => 'string',
						'enum'              => array( 'state', 'post', 'term', 'comment', 'attachment', 'jobs' ),
						'sanitize_callback' => 'sanitize_key',
						'validate_callback' => 'rest_validate_request_arg',
					),
					'id'       => array(
						'type'              => 'integer',
						'default'           => 0,
						'minimum'           => 0,
						'sanitize_callback' => 'absint',
						'validate_callback' => 'rest_validate_request_arg',
					),
				),
			)
		);
		register_rest_route(
			PWMLANG_E2E_NAMESPACE,
			'/site-config',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => 'pwmlang_e2e_site_config_route',
				'permission_callback' => 'pwmlang_e2e_permission',
				'args'                => array(
					'permalinks'       => array(
						'type'              => 'string',
						'default'           => 'pretty',
						'enum'              => array( 'pretty', 'plain' ),
						'sanitize_callback' => 'sanitize_key',
						'validate_callback' => 'rest_validate_request_arg',
					),
					'show_on_front'    => array(
						'type'              => 'string',
						'default'           => 'posts',
						'enum'              => array( 'posts', 'page' ),
						'sanitize_callback' => 'sanitize_key',
						'validate_callback' => 'rest_validate_request_arg',
					),
					'page_on_front'    => array(
						'type'              => 'integer',
						'default'           => 0,
						'minimum'           => 0,
						'sanitize_callback' => 'absint',
						'validate_callback' => 'rest_validate_request_arg',
					),
					'page_for_posts'   => array(
						'type'              => 'integer',
						'default'           => 0,
						'minimum'           => 0,
						'sanitize_callback' => 'absint',
						'validate_callback' => 'rest_validate_request_arg',
					),
					'posts_per_page'   => array(
						'type'              => 'integer',
						'default'           => 10,
						'minimum'           => 1,
						'maximum'           => 100,
						'sanitize_callback' => 'absint',
						'validate_callback' => 'rest_validate_request_arg',
					),
					'date_format'      => array(
						'type'              => 'string',
						'default'           => 'F j, Y',
						'enum'              => array( 'F j, Y', 'd.m.Y', 'Y-m-d' ),
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => 'rest_validate_request_arg',
					),
					'locale'           => array(
						'type'              => 'string',
						'default'           => 'en_US',
						'enum'              => array( 'en_US', 'de_DE', 'de_CH', 'fr_FR' ),
						'sanitize_callback' => 'sanitize_locale_name',
						'validate_callback' => 'rest_validate_request_arg',
					),
					'attachment_pages' => array(
						'type'              => 'boolean',
						'default'           => false,
						'sanitize_callback' => 'rest_sanitize_boolean',
						'validate_callback' => 'rest_validate_request_arg',
					),
				),
			)
		);
		register_rest_route(
			PWMLANG_E2E_NAMESPACE,
			'/faults',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => 'pwmlang_e2e_faults_route',
				'permission_callback' => 'pwmlang_e2e_fault_permission',
				'args'                => array(
					'fault'   => array(
						'required'          => true,
						'type'              => 'string',
						'enum'              => array( 'post_insert', 'term_insert', 'upload', 'translation_observer', 'single_item_batches', 'attachment_opt_out', 'sync_meta' ),
						'sanitize_callback' => 'sanitize_key',
						'validate_callback' => 'rest_validate_request_arg',
					),
					'enabled' => array(
						'required'          => true,
						'type'              => 'boolean',
						'sanitize_callback' => 'rest_sanitize_boolean',
						'validate_callback' => 'rest_validate_request_arg',
					),
				),
			)
		);
		register_rest_route(
			PWMLANG_E2E_NAMESPACE,
			'/media/action',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => 'pwmlang_e2e_media_action_route',
				'permission_callback' => 'pwmlang_e2e_fault_permission',
				'args'                => array(
					'action' => array(
						'required'          => true,
						'type'              => 'string',
						'enum'              => array( 'regenerate', 'rotate', 'prepare-deletion-paths', 'damage-membership', 'break-file-reference', 'restore-file-reference' ),
						'sanitize_callback' => 'sanitize_key',
						'validate_callback' => 'rest_validate_request_arg',
					),
					'id'     => array(
						'required'          => true,
						'type'              => 'integer',
						'minimum'           => 1,
						'sanitize_callback' => 'absint',
						'validate_callback' => 'rest_validate_request_arg',
					),
				),
			)
		);
		register_rest_route(
			PWMLANG_E2E_NAMESPACE,
			'/users/profile',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => 'pwmlang_e2e_user_profile_route',
				'permission_callback' => 'pwmlang_e2e_fault_permission',
				'args'                => array(
					'id'        => array(
						'required'          => true,
						'type'              => 'integer',
						'minimum'           => 2,
						'sanitize_callback' => 'absint',
						'validate_callback' => 'rest_validate_request_arg',
					),
					'profile'   => array(
						'required'          => true,
						'type'              => 'string',
						'enum'              => array( 'source_editor_no_create', 'target_editor', 'member_limited', 'term_member_limited' ),
						'sanitize_callback' => 'sanitize_key',
						'validate_callback' => 'rest_validate_request_arg',
					),
					'object_id' => array(
						'type'              => 'integer',
						'default'           => 0,
						'minimum'           => 0,
						'sanitize_callback' => 'absint',
						'validate_callback' => 'rest_validate_request_arg',
					),
				),
			)
		);
		register_rest_route(
			PWMLANG_E2E_NAMESPACE,
			'/seo-owner',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => 'pwmlang_e2e_seo_route',
				'permission_callback' => 'pwmlang_e2e_fault_permission',
				'args'                => array(
					'enabled' => array(
						'required'          => true,
						'type'              => 'boolean',
						'sanitize_callback' => 'rest_sanitize_boolean',
						'validate_callback' => 'rest_validate_request_arg',
					),
				),
			)
		);
	}
);

/**
 * Reset all browser-owned state through WordPress deletion APIs.
 */
function pwmlang_e2e_reset( bool $baseline = false ): array {
	global $wpdb;

	$post_ids = $wpdb->get_col(
		"SELECT ID FROM {$wpdb->posts}
		WHERE post_type IN ('post', 'page', 'attachment', 'revision', 'nav_menu_item', 'wp_block', 'wp_template', 'wp_template_part', 'wp_navigation', 'pwmlang_e2e_book', 'pwmlang_e2e_classic')
		ORDER BY ID DESC"
	);
	foreach ( $post_ids as $post_id ) {
		if ( 'attachment' === get_post_type( (int) $post_id ) ) {
			wp_delete_attachment( (int) $post_id, true );
		} else {
			wp_delete_post( (int) $post_id, true );
		}
	}

	$comments = get_comments(
		array(
			'status'  => 'all',
			'number'  => 0,
			'orderby' => 'comment_ID',
		)
	);
	foreach ( $comments as $comment ) {
		wp_delete_comment( $comment, true );
	}

	$get_terms = static fn(): array|WP_Error => get_terms(
		array(
			'taxonomy'   => array_values( get_taxonomies() ),
			'hide_empty' => false,
			'fields'     => 'all',
			'orderby'    => 'term_id',
			'order'      => 'DESC',
		)
	);
	$terms     = function_exists( 'pwmlang_with_all_languages' )
	? pwmlang_with_all_languages( $get_terms )
	: $get_terms();
	if ( is_array( $terms ) ) {
		foreach ( $terms as $term ) {
			if ( $term instanceof WP_Term ) {
				wp_delete_term( $term->term_id, $term->taxonomy );
			}
		}
	}

	if ( ! function_exists( 'wp_delete_user' ) ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
	}
	foreach ( get_users( array( 'fields' => array( 'ID' ) ) ) as $user ) {
		if ( 1 !== (int) $user->ID ) {
			wp_delete_user( (int) $user->ID, 1 );
		}
	}

	// Restore language-aware core options while the registry is still intact.
	update_option( 'posts_per_page', 10 );
	update_option( 'date_format', 'F j, Y' );
	update_option( 'WPLANG', '' );

	foreach (
		array(
			'pwmlang_settings',
			'pwmlang_jobs',
			'pwmlang_jobs_lock',
			'pwmlang_sync_operations',
			'pwmlang_option_values',
			'pwmlang_nav_menu_locations',
			'pwmlang_rewrite_fingerprint',
			'pwmlang_attachment_revision',
			PWMLANG_E2E_FAULT_OPTION,
			PWMLANG_E2E_SEO_OPTION,
			PWMLANG_E2E_MEDIA_FILES_OPTION,
		) as $option
	) {
		delete_option( $option );
	}
	remove_theme_mod( 'nav_menu_locations' );
	delete_user_meta( 1, 'pwmlang_admin_language' );
	wp_clear_scheduled_hook( 'pwmlang_run_jobs' );
	wp_clear_scheduled_hook( 'pwmlang_retry_comment_language' );

	foreach ( array( 'pwmlang_post_translations', 'pwmlang_term_translations' ) as $suffix ) {
		$table = $wpdb->prefix . $suffix;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed test-only allowlist above.
		$wpdb->query( "DELETE FROM {$table}" );
	}

	update_option( 'show_on_front', 'posts' );
	update_option( 'page_on_front', 0 );
	update_option( 'page_for_posts', 0 );
	update_option( 'permalink_structure', '/%postname%/' );
	update_option( 'wp_attachment_pages_enabled', '0' );
	wp_cache_flush();
	flush_rewrite_rules();

	$baseline_id = 0;
	if ( $baseline ) {
		$baseline_id = (int) wp_insert_post(
			array(
				'post_type'    => 'post',
				'post_status'  => 'publish',
				'post_title'   => 'Hello world!',
				'post_name'    => 'hello-world',
				'post_content' => 'Welcome to WordPress. This ordinary page is unchanged.',
			)
		);
	}

	return array(
		'baseline_id' => $baseline_id,
		'state'       => pwmlang_e2e_state(),
	);
}

/**
 * REST reset callback.
 */
function pwmlang_e2e_reset_route( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$error = pwmlang_e2e_reject_unknown( $request, array( 'baseline' ) );
	if ( $error instanceof WP_Error ) {
		return $error;
	}

	return rest_ensure_response( pwmlang_e2e_reset( (bool) $request['baseline'] ) );
}

/**
 * Create bounded post fixtures.
 */
function pwmlang_e2e_posts_route( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	global $wpdb;

	$allowed = array( 'count', 'language', 'unassigned', 'post_type', 'status', 'title_prefix', 'exact_title', 'slug_prefix', 'exact_slug', 'content', 'excerpt', 'linked_meta', 'date', 'author', 'taxonomy', 'term_ids', 'parent' );
	$error   = pwmlang_e2e_reject_unknown( $request, $allowed );
	if ( $error instanceof WP_Error ) {
		return $error;
	}
	$post_type = (string) $request['post_type'];
	if ( ! in_array( $post_type, array( 'post', 'page', 'pwmlang_e2e_book', 'pwmlang_e2e_classic' ), true ) ) {
		return new WP_Error( 'pwmlang_e2e_invalid_post_type', 'That fixture post type is not allowlisted.', array( 'status' => 400 ) );
	}
	if ( 1 < (int) $request['count'] && ( '' !== (string) $request['exact_title'] || '' !== (string) $request['exact_slug'] ) ) {
		return new WP_Error( 'pwmlang_e2e_exact_bulk', 'Exact title and slug fixtures require count one.', array( 'status' => 400 ) );
	}
	$taxonomy = (string) $request['taxonomy'];
	$term_ids = (array) $request['term_ids'];
	if ( ! empty( $term_ids ) && ! in_array( $taxonomy, array( 'category', 'post_tag', 'pwmlang_e2e_topic' ), true ) ) {
		return new WP_Error( 'pwmlang_e2e_invalid_taxonomy', 'Taxonomy assignments require an allowlisted taxonomy.', array( 'status' => 400 ) );
	}
	$ids  = array();
	$urls = array();
	for ( $index = 1; $index <= (int) $request['count']; ++$index ) {
		$title   = '' !== (string) $request['exact_title'] ? (string) $request['exact_title'] : (string) $request['title_prefix'] . ' ' . $index;
		$content = '' !== (string) $request['content'] ? (string) $request['content'] : 'Fixture content ' . $index;
		$excerpt = '' !== (string) $request['excerpt'] ? (string) $request['excerpt'] : 'Fixture excerpt ' . $index;
		$slug    = '' !== (string) $request['exact_slug'] ? 'pwmlang-e2e-staging-' . wp_generate_uuid4() : (string) $request['slug_prefix'] . '-' . $index;
		$data    = array(
			'post_type'    => $post_type,
			'post_status'  => (string) $request['status'],
			'post_title'   => $title,
			'post_name'    => $slug,
			'post_content' => $content,
			'post_excerpt' => $excerpt,
			'post_parent'  => (int) $request['parent'],
		);
		if ( '' !== (string) $request['date'] ) {
			$data['post_date']     = (string) $request['date'];
			$data['post_date_gmt'] = get_gmt_from_date( (string) $request['date'] );
		}
		if ( 0 < (int) $request['author'] ) {
			if ( ! get_user_by( 'id', (int) $request['author'] ) ) {
				return new WP_Error( 'pwmlang_e2e_invalid_author', 'The fixture author does not exist.', array( 'status' => 400 ) );
			}
			$data['post_author'] = (int) $request['author'];
		}
		$id = wp_insert_post(
			$data,
			true
		);
		if ( $id instanceof WP_Error ) {
			return $id;
		}
		if ( '' !== (string) $request['linked_meta'] ) {
			update_post_meta( $id, PWMLANG_E2E_LINKED_META, (string) $request['linked_meta'] );
		}
		if ( (bool) $request['unassigned'] ) {
			$wpdb->update( $wpdb->posts, array( 'language' => null ), array( 'ID' => $id ) );
			clean_post_cache( $id );
			$error = null;
		} else {
			$error = pwmlang_e2e_set_post_language( $id, (string) $request['language'] );
		}
		if ( $error instanceof WP_Error ) {
			wp_delete_post( $id, true );
			return $error;
		}
		if ( '' !== (string) $request['exact_slug'] ) {
			$updated = wp_update_post(
				array(
					'ID'        => $id,
					'post_name' => (string) $request['exact_slug'],
				),
				true
			);
			if ( $updated instanceof WP_Error ) {
				wp_delete_post( $id, true );
				return $updated;
			}
		}
		if ( ! empty( $term_ids ) ) {
			$assigned = wp_set_object_terms( $id, array_map( 'absint', $term_ids ), $taxonomy, false );
			if ( $assigned instanceof WP_Error ) {
				wp_delete_post( $id, true );
				return $assigned;
			}
		}
		$ids[]                = $id;
		$urls[ (string) $id ] = (string) get_permalink( $id );
	}

	return rest_ensure_response(
		array(
			'ids'  => $ids,
			'urls' => $urls,
		)
	);
}

/**
 * Create bounded term fixtures.
 */
function pwmlang_e2e_terms_route( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$allowed = array( 'count', 'language', 'taxonomy', 'name_prefix', 'exact_name', 'slug_prefix', 'exact_slug', 'parent', 'linked_meta' );
	$error   = pwmlang_e2e_reject_unknown( $request, $allowed );
	if ( $error instanceof WP_Error ) {
		return $error;
	}
	$taxonomy = (string) $request['taxonomy'];
	if ( ! in_array( $taxonomy, array( 'category', 'post_tag', 'pwmlang_e2e_topic' ), true ) ) {
		return new WP_Error( 'pwmlang_e2e_invalid_taxonomy', 'That fixture taxonomy is not allowlisted.', array( 'status' => 400 ) );
	}
	if ( 1 < (int) $request['count'] && ( '' !== (string) $request['exact_name'] || '' !== (string) $request['exact_slug'] ) ) {
		return new WP_Error( 'pwmlang_e2e_exact_bulk', 'Exact term fixtures require count one.', array( 'status' => 400 ) );
	}
	$ids = array();
	for ( $index = 1; $index <= (int) $request['count']; ++$index ) {
		$name   = '' !== (string) $request['exact_name'] ? (string) $request['exact_name'] : (string) $request['name_prefix'] . ' ' . $index;
		$slug   = '' !== (string) $request['exact_slug'] ? (string) $request['exact_slug'] : (string) $request['slug_prefix'] . '-' . $index;
		$result = wp_insert_term(
			$name,
			$taxonomy,
			array(
				'slug'             => $slug,
				'parent'           => (int) $request['parent'],
				'pwmlang_language' => (string) $request['language'],
			)
		);
		if ( $result instanceof WP_Error ) {
			return $result;
		}
		$term_id = (int) $result['term_id'];
		if ( '' !== (string) $request['linked_meta'] ) {
			update_term_meta( $term_id, PWMLANG_E2E_TERM_META, (string) $request['linked_meta'] );
		}
		$error   = pwmlang_e2e_set_term_language( $term_id, $taxonomy, (string) $request['language'] );
		if ( $error instanceof WP_Error ) {
			wp_delete_term( $term_id, $taxonomy );
			return $error;
		}
		$ids[] = $term_id;
	}

	return rest_ensure_response( array( 'ids' => $ids ) );
}

/**
 * Create bounded comment fixtures.
 */
function pwmlang_e2e_comments_route( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$error = pwmlang_e2e_reject_unknown( $request, array( 'count', 'post_id', 'status' ) );
	if ( $error instanceof WP_Error ) {
		return $error;
	}
	if ( ! get_post( (int) $request['post_id'] ) ) {
		return new WP_Error( 'pwmlang_e2e_missing_post', 'The comment fixture post does not exist.', array( 'status' => 400 ) );
	}
	$ids = array();
	for ( $index = 1; $index <= (int) $request['count']; ++$index ) {
		$id = wp_insert_comment(
			array(
				'comment_post_ID'      => (int) $request['post_id'],
				'comment_author'       => 'Fixture Author ' . $index,
				'comment_author_email' => 'fixture-' . $index . '@example.test',
				'comment_content'      => 'Fixture comment ' . $index,
				'comment_approved'     => (string) $request['status'],
			)
		);
		if ( false === $id ) {
			return new WP_Error( 'pwmlang_e2e_comment_failed', 'The comment fixture could not be created.', array( 'status' => 500 ) );
		}
		$ids[] = (int) $id;
	}

	return rest_ensure_response( array( 'ids' => $ids ) );
}

/**
 * Create bounded attachment records backed by deterministic PNG files.
 */
function pwmlang_e2e_attachments_route( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$error = pwmlang_e2e_reject_unknown( $request, array( 'count', 'language', 'parent', 'shared_file', 'title', 'slug', 'linked_meta' ) );
	if ( $error instanceof WP_Error ) {
		return $error;
	}
	if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
		require_once ABSPATH . 'wp-admin/includes/image.php';
	}
	$ids         = array();
	$shared_path = '';
	// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Fixed transparent PNG test fixture.
	$png = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true );
	if ( ! is_string( $png ) ) {
		return new WP_Error( 'pwmlang_e2e_fixture_invalid', 'The attachment fixture is unavailable.', array( 'status' => 500 ) );
	}
	for ( $index = 1; $index <= (int) $request['count']; ++$index ) {
		if ( '' === $shared_path || ! (bool) $request['shared_file'] ) {
			$upload = wp_upload_bits( 'pwmlang-e2e-' . wp_generate_uuid4() . '.png', null, $png );
			if ( ! empty( $upload['error'] ) ) {
				return new WP_Error( 'pwmlang_e2e_upload_failed', (string) $upload['error'], array( 'status' => 500 ) );
			}
			$shared_path = (string) $upload['file'];
		}
		$id = wp_insert_attachment(
			array(
				'post_title'     => (string) $request['title'] . ( 1 < (int) $request['count'] ? ' ' . $index : '' ),
				'post_name'      => '' === (string) $request['slug'] ? '' : 'pwmlang-e2e-staging-' . wp_generate_uuid4(),
				'post_status'    => 'inherit',
				'post_mime_type' => 'image/png',
				'post_parent'    => (int) $request['parent'],
			),
			$shared_path,
			(int) $request['parent'],
			true
		);
		if ( $id instanceof WP_Error ) {
			return $id;
		}
		update_post_meta( $id, '_wp_attachment_metadata', wp_generate_attachment_metadata( $id, $shared_path ) );
		if ( '' !== (string) $request['linked_meta'] ) {
			update_post_meta( $id, PWMLANG_E2E_ATTACHMENT_META, (string) $request['linked_meta'] );
		}
		$error = pwmlang_e2e_set_post_language( $id, (string) $request['language'] );
		if ( $error instanceof WP_Error ) {
			wp_delete_attachment( $id, true );
			return $error;
		}
		if ( '' !== (string) $request['slug'] ) {
			$updated = wp_update_post(
				array(
					'ID'        => $id,
					'post_name' => (string) $request['slug'],
				),
				true
			);
			if ( $updated instanceof WP_Error ) {
				wp_delete_attachment( $id, true );
				return $updated;
			}
		}
		$ids[] = $id;
	}

	return rest_ensure_response( array( 'ids' => $ids ) );
}

/**
 * Seed only inert, explicitly marked jobs for store/recovery tests.
 */
function pwmlang_e2e_jobs_route( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$error = pwmlang_e2e_reject_unknown( $request, array( 'count', 'state', 'marker', 'language' ) );
	if ( $error instanceof WP_Error ) {
		return $error;
	}
	if ( ! class_exists( '\PressWOW\MultiLanguage\Jobs\Job' ) || ! class_exists( '\PressWOW\MultiLanguage\Jobs\Job_Store' ) ) {
		return new WP_Error( 'pwmlang_e2e_plugin_inactive', 'The plugin must be active to seed jobs.', array( 'status' => 409 ) );
	}
	global $wpdb;
	$store = new \PressWOW\MultiLanguage\Jobs\Job_Store( $wpdb );
	$ids   = array();
	for ( $index = 1; $index <= (int) $request['count']; ++$index ) {
		$job = \PressWOW\MultiLanguage\Jobs\Job::create(
			'e2e_probe',
			array(
				'marker'   => (string) $request['marker'],
				'index'    => $index,
				'language' => (string) $request['language'],
			)
		);
		if ( 'failed' === (string) $request['state'] ) {
			$job = $job->start()->record_error( 'Deterministic E2E failure.', true );
		}
		try {
			$store->save( $job );
		} catch ( Throwable ) {
			return new WP_Error( 'pwmlang_e2e_job_store_full', 'The bounded job fixture could not be persisted.', array( 'status' => 409 ) );
		}
		$ids[] = $job->id();
	}

	return rest_ensure_response( array( 'ids' => $ids ) );
}

/**
 * Apply a bounded core routing configuration and flush its rewrites.
 */
function pwmlang_e2e_site_config_route( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$allowed = array( 'permalinks', 'show_on_front', 'page_on_front', 'page_for_posts', 'posts_per_page', 'date_format', 'locale', 'attachment_pages' );
	$error   = pwmlang_e2e_reject_unknown( $request, $allowed );
	if ( $error instanceof WP_Error ) {
		return $error;
	}
	foreach ( array( 'page_on_front', 'page_for_posts' ) as $page_key ) {
		$page_id = (int) $request[ $page_key ];
		if ( 0 < $page_id && 'page' !== get_post_type( $page_id ) ) {
			return new WP_Error( 'pwmlang_e2e_invalid_page', 'Front-page settings require existing pages.', array( 'status' => 400 ) );
		}
	}
	update_option( 'permalink_structure', 'plain' === (string) $request['permalinks'] ? '' : '/%postname%/' );
	update_option( 'show_on_front', (string) $request['show_on_front'] );
	update_option( 'page_on_front', (int) $request['page_on_front'] );
	update_option( 'page_for_posts', (int) $request['page_for_posts'] );
	update_option( 'posts_per_page', (int) $request['posts_per_page'] );
	update_option( 'date_format', (string) $request['date_format'] );
	update_option( 'WPLANG', 'en_US' === (string) $request['locale'] ? '' : (string) $request['locale'] );
	update_option( 'wp_attachment_pages_enabled', (bool) $request['attachment_pages'] ? '1' : '0' );
	wp_cache_flush();
	flush_rewrite_rules();

	return rest_ensure_response(
		array(
			'permalink_structure' => (string) get_option( 'permalink_structure' ),
			'show_on_front'       => (string) get_option( 'show_on_front' ),
			'page_on_front'       => (int) get_option( 'page_on_front' ),
			'page_for_posts'      => (int) get_option( 'page_for_posts' ),
			'posts_per_page'      => (int) get_option( 'posts_per_page' ),
			'date_format'         => (string) get_option( 'date_format' ),
			'locale'              => get_locale(),
			'attachment_pages'    => '1' === get_option( 'wp_attachment_pages_enabled', '0' ),
		)
	);
}

/**
 * Apply an explicit language through the public production contract.
 */
function pwmlang_e2e_set_post_language( int $post_id, string $language ): ?WP_Error {
	if ( '' === $language ) {
		return null;
	}
	if ( ! function_exists( 'pwmlang_set_post_language' ) ) {
		return new WP_Error( 'pwmlang_e2e_plugin_inactive', 'The plugin must be active to assign a language.', array( 'status' => 409 ) );
	}
	$result = pwmlang_set_post_language( $post_id, $language );

	return $result instanceof WP_Error ? $result : null;
}

/**
 * Apply an explicit term language through the public production contract.
 */
function pwmlang_e2e_set_term_language( int $term_id, string $taxonomy, string $language ): ?WP_Error {
	if ( '' === $language ) {
		return null;
	}
	if ( ! function_exists( 'pwmlang_set_term_language' ) ) {
		return new WP_Error( 'pwmlang_e2e_plugin_inactive', 'The plugin must be active to assign a language.', array( 'status' => 409 ) );
	}
	$result = pwmlang_set_term_language( $term_id, $taxonomy, $language );

	return $result instanceof WP_Error ? $result : null;
}

/**
 * Return bounded diagnostic state.
 *
 * @return array<string, mixed>
 */
function pwmlang_e2e_state(): array {
	global $wpdb;
	$settings = get_option( 'pwmlang_settings', array() );

	return array(
		'languages'          => is_array( $settings['languages'] ?? null ) ? array_keys( $settings['languages'] ) : array(),
		'default_language'   => is_string( $settings['default_language'] ?? null ) ? $settings['default_language'] : '',
		'post_type_modes'    => is_array( $settings['post_type_modes'] ?? null ) ? $settings['post_type_modes'] : array(),
		'taxonomy_modes'     => is_array( $settings['taxonomy_modes'] ?? null ) ? $settings['taxonomy_modes'] : array(),
		'posts'              => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type IN ('post', 'page', 'attachment', 'pwmlang_e2e_book', 'pwmlang_e2e_classic')" ),
		'terms'              => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->terms}" ),
		'comments'           => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->comments}" ),
		'post_memberships'   => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}pwmlang_post_translations" ),
		'term_memberships'   => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}pwmlang_term_translations" ),
		'jobs'               => is_array( get_option( 'pwmlang_jobs', array() ) ) ? count( get_option( 'pwmlang_jobs', array() ) ) : 0,
		'seo_version'        => defined( 'PWSEO_VERSION' ) ? (string) PWSEO_VERSION : '',
		'simulated_seo'      => '1' === get_option( PWMLANG_E2E_SEO_OPTION, '0' ),
		'posts_per_page'     => (int) get_option( 'posts_per_page', 10 ),
		'date_format'        => (string) get_option( 'date_format', 'F j, Y' ),
		'locale'             => (string) get_option( 'WPLANG', '' ),
	);
}

/**
 * Return a closed inspection response.
 */
function pwmlang_e2e_inspect_route( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	global $wpdb;
	$resource = (string) $request['resource'];
	$id       = (int) $request['id'];
	if ( 'state' === $resource ) {
		return rest_ensure_response( pwmlang_e2e_state() );
	}
	if ( 'jobs' === $resource ) {
		$jobs = get_option( 'pwmlang_jobs', array() );
		return rest_ensure_response( array( 'jobs' => is_array( $jobs ) ? array_values( $jobs ) : array() ) );
	}
	if ( 1 > $id ) {
		return new WP_Error( 'pwmlang_e2e_id_required', 'A positive object ID is required.', array( 'status' => 400 ) );
	}
	if ( 'post' === $resource || 'attachment' === $resource ) {
		$post = get_post( $id );
		if ( ! $post instanceof WP_Post || ( 'attachment' === $resource && 'attachment' !== $post->post_type ) ) {
			return new WP_Error( 'pwmlang_e2e_missing_object', 'The requested object does not exist.', array( 'status' => 404 ) );
		}
		$stored_language = $wpdb->get_var(
			$wpdb->prepare( 'SELECT language FROM %i WHERE ID = %d', $wpdb->posts, $post->ID )
		);
		$post_tag_ids = array_map(
			'intval',
			$wpdb->get_col(
				$wpdb->prepare(
					'SELECT tt.term_id FROM %i AS tr INNER JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id = %d AND tt.taxonomy = %s ORDER BY tt.term_id',
					$wpdb->term_relationships,
					$wpdb->term_taxonomy,
					$post->ID,
					'post_tag'
				)
			)
		);
		$contextual_urls = array();
		if ( function_exists( 'pwmlang_get_languages' ) && function_exists( 'pwmlang_with_language' ) ) {
			foreach ( pwmlang_get_languages( true ) as $code => $language ) {
				unset( $language );
				$contextual_urls[ $code ] = (string) pwmlang_with_language(
					(string) $code,
					static fn(): string => (string) get_permalink( $post )
				);
			}
		}
		$response = array(
			'id'              => $post->ID,
			'type'            => $post->post_type,
			'status'          => $post->post_status,
			'title'           => $post->post_title,
			'slug'            => $post->post_name,
			'language'        => is_string( $stored_language ) && 1 === preg_match( '/^[a-z]{2}$/D', $stored_language ) ? $stored_language : '',
			'translations'    => function_exists( 'pwmlang_get_post_translations' ) ? pwmlang_get_post_translations( $post->ID ) : array(),
			'exact_url'       => function_exists( 'pwmlang_get_exact_post_url' ) ? pwmlang_get_exact_post_url( $post->ID ) : (string) get_permalink( $post ),
			'preview_url'     => (string) get_preview_post_link( $post ),
			'contextual_urls' => $contextual_urls,
			'post_tag_ids'    => $post_tag_ids,
			'file'            => 'attachment' === $post->post_type ? (string) get_post_meta( $post->ID, '_wp_attached_file', true ) : '',
		);
		if ( 'attachment' === $post->post_type ) {
			$response['metadata'] = wp_get_attachment_metadata( $post->ID );
			$response['paths']    = pwmlang_e2e_attachment_paths( $post->ID );
		}

		return rest_ensure_response( $response );
	}
	if ( 'term' === $resource ) {
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT t.term_id, t.name, t.slug, t.language, tt.term_taxonomy_id, tt.taxonomy, tt.parent
				FROM {$wpdb->terms} t INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id
				WHERE t.term_id = %d ORDER BY tt.term_taxonomy_id ASC LIMIT 1",
				$id
			),
			ARRAY_A
		);
		if ( ! is_array( $row ) ) {
			return new WP_Error( 'pwmlang_e2e_missing_object', 'The requested term does not exist.', array( 'status' => 404 ) );
		}
		$term            = get_term( (int) $row['term_id'], (string) $row['taxonomy'] );
		$contextual_urls = array();
		if ( $term instanceof WP_Term && function_exists( 'pwmlang_get_languages' ) && function_exists( 'pwmlang_with_language' ) ) {
			foreach ( pwmlang_get_languages( true ) as $code => $language ) {
				unset( $language );
				$url                      = pwmlang_with_language(
					(string) $code,
					static fn(): string|WP_Error => get_term_link( $term )
				);
				$contextual_urls[ $code ] = $url instanceof WP_Error ? '' : (string) $url;
			}
		}
		$row['exact_url']       = $term instanceof WP_Term && function_exists( 'pwmlang_get_exact_term_url' )
		? pwmlang_get_exact_term_url( $term->term_id, $term->taxonomy )
		: '';
		$row['contextual_urls'] = $contextual_urls;

		return rest_ensure_response( $row );
	}
	$comment = get_comment( $id );
	if ( ! $comment instanceof WP_Comment ) {
		return new WP_Error( 'pwmlang_e2e_missing_object', 'The requested comment does not exist.', array( 'status' => 404 ) );
	}

	return rest_ensure_response(
		array(
			'id'       => $comment->comment_ID,
			'post_id'  => $comment->comment_post_ID,
			'status'   => wp_get_comment_status( $comment ),
			'language' => function_exists( 'pwmlang_get_comment_language' ) ? pwmlang_get_comment_language( (int) $comment->comment_ID ) : '',
		)
	);
}

/**
 * Return upload-confined paths derived exclusively from one attachment.
 *
 * @return array<int, array<string, mixed>>
 */
function pwmlang_e2e_attachment_paths( int $attachment_id ): array {
	$main = get_attached_file( $attachment_id, true );
	if ( ! is_string( $main ) || '' === $main ) {
		return array();
	}
	$uploads = wp_get_upload_dir();
	$paths   = array( 'main' => $main );
	$meta    = wp_get_attachment_metadata( $attachment_id );
	if ( is_array( $meta['sizes'] ?? null ) ) {
		foreach ( $meta['sizes'] as $key => $size ) {
			if ( is_array( $size ) && is_string( $size['file'] ?? null ) ) {
				$paths[ 'size:' . sanitize_key( (string) $key ) ] = trailingslashit( dirname( $main ) ) . wp_basename( $size['file'] );
			}
		}
	}
	$backups = get_post_meta( $attachment_id, '_wp_attachment_backup_sizes', true );
	if ( is_array( $backups ) ) {
		foreach ( $backups as $key => $backup ) {
			if ( is_array( $backup ) && is_string( $backup['file'] ?? null ) ) {
				$paths[ 'backup:' . sanitize_key( (string) $key ) ] = trailingslashit( dirname( $main ) ) . wp_basename( $backup['file'] );
			}
		}
	}

	$response = array();
	foreach ( $paths as $role => $path ) {
		$relative   = ltrim( str_replace( wp_normalize_path( (string) $uploads['basedir'] ), '', wp_normalize_path( $path ) ), '/' );
		$response[] = array(
			'role'   => $role,
			'file'   => wp_basename( $path ),
			'url'    => trailingslashit( (string) $uploads['baseurl'] ) . $relative,
			'exists' => is_file( $path ),
			'sha256' => is_file( $path ) ? hash_file( 'sha256', $path ) : '',
		);
	}

	return $response;
}

/**
 * Apply one allowlisted role/capability profile to a disposable test user.
 */
function pwmlang_e2e_user_profile_route( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$error = pwmlang_e2e_reject_unknown( $request, array( 'id', 'profile', 'object_id' ) );
	if ( $error instanceof WP_Error ) {
		return $error;
	}
	$user = get_user_by( 'id', (int) $request['id'] );
	if ( ! $user instanceof WP_User || 1 === $user->ID ) {
		return new WP_Error( 'pwmlang_e2e_missing_user', 'The requested disposable user does not exist.', array( 'status' => 404 ) );
	}
	$profile   = (string) $request['profile'];
	$object_id = (int) $request['object_id'];
	if ( 'term_member_limited' === $profile && ( 1 > $object_id || ! get_term( $object_id ) instanceof WP_Term ) ) {
		return new WP_Error( 'pwmlang_e2e_term_required', 'The limited-member profile requires one existing term.', array( 'status' => 400 ) );
	}
	foreach ( array( 'create_posts', 'create_pages', 'pwmlang_e2e_create_books' ) as $capability ) {
		$user->remove_cap( $capability );
	}
	delete_user_meta( $user->ID, '_pwmlang_e2e_denied_term' );
	if ( 'member_limited' === $profile ) {
		$user->set_role( 'contributor' );
	} else {
		$user->set_role( 'editor' );
		if ( 'source_editor_no_create' === $profile ) {
			$user->add_cap( 'create_posts', false );
			$user->add_cap( 'create_pages', false );
			$user->add_cap( 'pwmlang_e2e_create_books', false );
		} elseif ( 'term_member_limited' === $profile ) {
			update_user_meta( $user->ID, '_pwmlang_e2e_denied_term', $object_id );
		}
	}
	clean_user_cache( $user->ID );

	return rest_ensure_response(
		array(
			'id'        => $user->ID,
			'profile'   => $profile,
			'roles'     => array_values( $user->roles ),
			'object_id' => 'term_member_limited' === $profile ? $object_id : 0,
		)
	);
}

/**
 * Exercise closed core media workflows and impossible damaged-state fixtures.
 */
function pwmlang_e2e_media_action_route( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	global $wpdb;
	$error = pwmlang_e2e_reject_unknown( $request, array( 'action', 'id' ) );
	if ( $error instanceof WP_Error ) {
		return $error;
	}
	$id     = (int) $request['id'];
	$action = (string) $request['action'];
	$post   = get_post( $id );
	if ( ! $post instanceof WP_Post || 'attachment' !== $post->post_type ) {
		return new WP_Error( 'pwmlang_e2e_missing_attachment', 'The requested attachment does not exist.', array( 'status' => 404 ) );
	}

	if ( 'damage-membership' === $action ) {
		$query = $wpdb->prepare( 'DELETE FROM %i WHERE post_id = %d', $wpdb->prefix . 'pwmlang_post_translations', $id );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared immediately above.
		$wpdb->query( $query );
		wp_cache_flush_group( 'pwmlang_database' );
		return rest_ensure_response(
			array(
				'id'           => $id,
				'translations' => function_exists( 'pwmlang_get_post_translations' ) ? pwmlang_get_post_translations( $id ) : array(),
			)
		);
	}

	$file = get_attached_file( $id, true );
	if ( 'break-file-reference' === $action ) {
		if ( ! is_string( $file ) || '' === $file ) {
			return new WP_Error( 'pwmlang_e2e_missing_file', 'The attachment file reference does not exist.', array( 'status' => 409 ) );
		}
		$files        = get_option( PWMLANG_E2E_MEDIA_FILES_OPTION, array() );
		$files        = is_array( $files ) ? $files : array();
		$files[ $id ] = (string) get_post_meta( $id, '_wp_attached_file', true );
		update_option( PWMLANG_E2E_MEDIA_FILES_OPTION, $files, false );
		delete_post_meta( $id, '_wp_attached_file' );
		return rest_ensure_response(
			array(
				'id'   => $id,
				'file' => '',
			)
		);
	}
	if ( 'restore-file-reference' === $action ) {
		$files = get_option( PWMLANG_E2E_MEDIA_FILES_OPTION, array() );
		if ( ! is_array( $files ) || ! is_string( $files[ $id ] ?? null ) || '' === $files[ $id ] ) {
			return new WP_Error( 'pwmlang_e2e_missing_stash', 'No attachment file reference is available to restore.', array( 'status' => 409 ) );
		}
		update_post_meta( $id, '_wp_attached_file', $files[ $id ] );
		unset( $files[ $id ] );
		update_option( PWMLANG_E2E_MEDIA_FILES_OPTION, $files, false );
		return rest_ensure_response(
			array(
				'id'   => $id,
				'file' => (string) get_post_meta( $id, '_wp_attached_file', true ),
			)
		);
	}
	if ( ! is_string( $file ) || ! is_file( $file ) ) {
		return new WP_Error( 'pwmlang_e2e_missing_file', 'The attachment file does not exist.', array( 'status' => 409 ) );
	}
	require_once ABSPATH . 'wp-admin/includes/image.php';
	require_once ABSPATH . 'wp-admin/includes/image-edit.php';
	require_once ABSPATH . 'wp-admin/includes/media.php';

	if ( 'regenerate' === $action ) {
		$metadata = wp_generate_attachment_metadata( $id, $file );
		if ( ! is_array( $metadata ) ) {
			return new WP_Error( 'pwmlang_e2e_regenerate_failed', 'Core metadata regeneration failed.', array( 'status' => 500 ) );
		}
		wp_update_attachment_metadata( $id, $metadata );
	} elseif ( 'rotate' === $action ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Secret-gated REST nonce; this preserves prior request state.
		$previous_request = $_REQUEST;
		$_REQUEST         = array(
			'action'      => 'image-editor',
			'do'          => 'save',
			'postid'      => (string) $id,
			'_ajax_nonce' => wp_create_nonce( 'image_editor-' . $id ),
			'history'     => wp_json_encode( array( array( 'r' => 90 ) ) ),
			'target'      => 'all',
		);
		$result           = wp_save_image( $id );
		$_REQUEST         = $previous_request;
		if ( isset( $result->error ) ) {
			return new WP_Error( 'pwmlang_e2e_rotate_failed', (string) $result->error, array( 'status' => 500 ) );
		}
	} else {
		$metadata = wp_get_attachment_metadata( $id );
		if ( ! is_array( $metadata ) ) {
			return new WP_Error( 'pwmlang_e2e_metadata_required', 'Image metadata is required.', array( 'status' => 409 ) );
		}
		$derivative = dirname( $file ) . '/pwmlang-e2e-derivative-' . $id . '.' . pathinfo( $file, PATHINFO_EXTENSION );
		$backup     = dirname( $file ) . '/pwmlang-e2e-backup-' . $id . '.' . pathinfo( $file, PATHINFO_EXTENSION );
		if ( ! copy( $file, $derivative ) || ! copy( $file, $backup ) ) {
			return new WP_Error( 'pwmlang_e2e_path_fixture_failed', 'Physical media paths could not be prepared.', array( 'status' => 500 ) );
		}
		$metadata['sizes']['pwmlang-e2e'] = array(
			'file'      => wp_basename( $derivative ),
			'width'     => (int) ( $metadata['width'] ?? 1 ),
			'height'    => (int) ( $metadata['height'] ?? 1 ),
			'mime-type' => $post->post_mime_type,
			'filesize'  => filesize( $derivative ),
		);
		wp_update_attachment_metadata( $id, $metadata );
		update_post_meta(
			$id,
			'_wp_attachment_backup_sizes',
			array(
				'pwmlang-e2e' => array(
					'file'      => wp_basename( $backup ),
					'width'     => (int) ( $metadata['width'] ?? 1 ),
					'height'    => (int) ( $metadata['height'] ?? 1 ),
					'mime-type' => $post->post_mime_type,
					'filesize'  => filesize( $backup ),
				),
			)
		);
	}

	return rest_ensure_response(
		array(
			'id'    => $id,
			'paths' => pwmlang_e2e_attachment_paths( $id ),
		)
	);
}

/**
 * Store one bounded failure mode for the next request.
 */
function pwmlang_e2e_faults_route( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$error = pwmlang_e2e_reject_unknown( $request, array( 'fault', 'enabled' ) );
	if ( $error instanceof WP_Error ) {
		return $error;
	}
	$faults = get_option( PWMLANG_E2E_FAULT_OPTION, array() );
	$faults = is_array( $faults ) ? $faults : array();
	$fault  = (string) $request['fault'];
	if ( (bool) $request['enabled'] ) {
		$faults[ $fault ] = true;
	} else {
		unset( $faults[ $fault ] );
	}
	update_option( PWMLANG_E2E_FAULT_OPTION, $faults, false );

	return rest_ensure_response( array( 'faults' => array_keys( $faults ) ) );
}

/**
 * Toggle simulated canonical ownership for the next frontend request.
 */
function pwmlang_e2e_seo_route( WP_REST_Request $request ): WP_REST_Response|WP_Error {
	$error = pwmlang_e2e_reject_unknown( $request, array( 'enabled' ) );
	if ( $error instanceof WP_Error ) {
		return $error;
	}
	update_option( PWMLANG_E2E_SEO_OPTION, (bool) $request['enabled'] ? '1' : '0', false );

	return rest_ensure_response( array( 'enabled' => (bool) $request['enabled'] ) );
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	WP_CLI::add_command(
		'pwmlang-e2e reset',
		static function ( array $args, array $assoc_args ): void {
			unset( $args );
			$result = pwmlang_e2e_reset( isset( $assoc_args['baseline'] ) );
			WP_CLI::line( (string) wp_json_encode( $result ) );
		}
	);
}
