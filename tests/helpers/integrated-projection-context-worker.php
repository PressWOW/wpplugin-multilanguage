<?php
/**
 * Isolated runtime-constant worker for integrated projection tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

if ( 12 !== $argc ) {
	exit( 2 );
}

[
	,
	$wp_root,
	$plugin_root,
	$db_host,
	$db_user,
	$db_password,
	$db_name,
	$worker_table_prefix,
	$runtime,
	$worker_post_id,
	$worker_term_id,
	$worker_attachment_id,
] = $argv;

define( 'ABSPATH', rtrim( $wp_root, '/\\' ) . '/' );
define( 'DB_NAME', $db_name );
define( 'DB_USER', $db_user );
define( 'DB_PASSWORD', $db_password );
define( 'DB_HOST', $db_host );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );
define( 'AUTH_KEY', 'projection-worker-auth-key' );
define( 'SECURE_AUTH_KEY', 'projection-worker-secure-auth-key' );
define( 'LOGGED_IN_KEY', 'projection-worker-logged-in-key' );
define( 'NONCE_KEY', 'projection-worker-nonce-key' );
define( 'AUTH_SALT', 'projection-worker-auth-salt' );
define( 'SECURE_AUTH_SALT', 'projection-worker-secure-auth-salt' );
define( 'LOGGED_IN_SALT', 'projection-worker-logged-in-salt' );
define( 'NONCE_SALT', 'projection-worker-nonce-salt' );
define( 'WP_DEBUG', false );
define( 'WP_DEBUG_DISPLAY', false );
define( 'WP_USE_THEMES', false );

// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated worker must use the parent integration-test tables.
$GLOBALS['table_prefix'] = $worker_table_prefix;
require ABSPATH . 'wp-settings.php';
require rtrim( $plugin_root, '/\\' ) . '/vendor/autoload.php';

if ( 'cli' === $runtime ) {
	define( 'WP_CLI', true );
} elseif ( 'cron' === $runtime ) {
	define( 'DOING_CRON', true );
} else {
	exit( 3 );
}

$settings    = new PressWOW\MultiLanguage\Options\Settings_Repository( $GLOBALS['wpdb'] );
$languages   = new PressWOW\MultiLanguage\Languages\Language_Catalog(
	new PressWOW\MultiLanguage\Languages\Language_Validator(
		new PressWOW\MultiLanguage\Languages\Flag_Registry()
	),
	$settings
);
$modes       = new PressWOW\MultiLanguage\Modes\Content_Mode_Registry(
	new PressWOW\MultiLanguage\Modes\Configuration\Type_Registry(),
	new PressWOW\MultiLanguage\Modes\Configuration\Taxonomy_Registry(),
	$settings
);
$context     = new PressWOW\MultiLanguage\Modes\Integrated\Projection_Context();
$scoped_context = new PressWOW\MultiLanguage\Context\Scoped_Context(
	new PressWOW\MultiLanguage\Context\Language_Context( 'de', false, 'worker' )
);
$parser      = new PressWOW\MultiLanguage\Modes\Integrated\Language_Tag_Parser();
$projector   = new PressWOW\MultiLanguage\Modes\Integrated\Frontend_Field_Projector(
	$modes,
	$languages,
	$scoped_context,
	$parser,
	$context
);
$metadata    = new PressWOW\MultiLanguage\Modes\Integrated\Metadata_Projector(
	$modes,
	$languages,
	$scoped_context,
	$parser,
	$context
);
$metadata->register_hooks();
$worker_post = get_post( (int) $worker_post_id );
$worker_term = WP_Term::get_instance( (int) $worker_term_id, 'category' );

if ( ! $worker_post instanceof WP_Post || ! $worker_term instanceof WP_Term ) {
	exit( 4 );
}

$projected_term = $projector->project_term( $worker_term, 'category' );

echo wp_json_encode(
	array(
		'is_frontend'      => $context->is_frontend(),
		'title'            => $projector->project_title( $worker_post->post_title, $worker_post->ID ),
		'content'          => $projector->project_content( $worker_post->post_content, $worker_post->ID ),
		'excerpt'          => $projector->project_excerpt( $worker_post->post_excerpt, $worker_post ),
		'term_name'        => $projected_term->name,
		'term_description' => $projected_term->description,
		'post_meta'        => get_post_meta( (int) $worker_post_id, 'integrated_worker_meta', true ),
		'term_meta'        => get_term_meta( (int) $worker_term_id, 'integrated_worker_meta', true ),
		'attachment_meta'  => get_post_meta( (int) $worker_attachment_id, '_wp_attachment_image_alt', true ),
	),
	JSON_THROW_ON_ERROR
);
