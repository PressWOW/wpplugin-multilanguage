<?php
/**
 * Isolated runtime-constant worker for integrated projection tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Context\Language_Context;
use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Modes\Integrated\Frontend_Field_Projector;
use PressWOW\MultiLanguage\Modes\Integrated\Language_Tag_Parser;
use PressWOW\MultiLanguage\Modes\Integrated\Metadata_Projector;
use PressWOW\MultiLanguage\Modes\Integrated\Projection_Context;

require_once __DIR__ . '/support/worker-barrier.php';

$args = pwmlang_worker_argv( array( 12 ) );
[ $runtime, $worker_post_id, $worker_term_id, $worker_attachment_id ] = array_slice( $args, 8 );

$pwmlang_wp_worker = array(
	'args'        => $args,
	'salt_prefix' => 'projection-worker',
);
require __DIR__ . '/support/wp-worker-bootstrap.php';

if ( 'cli' === $runtime ) {
	define( 'WP_CLI', true );
} elseif ( 'cron' === $runtime ) {
	define( 'DOING_CRON', true );
} else {
	exit( 3 );
}

[ , $languages, , $modes ] = pwmlang_worker_language_services( $GLOBALS['wpdb'] );
$context                   = new Projection_Context();
$scoped_context            = new Scoped_Context( new Language_Context( 'de', false, 'worker' ) );
$parser                    = new Language_Tag_Parser();
$projector                 = new Frontend_Field_Projector( $modes, $languages, $scoped_context, $parser, $context );
( new Metadata_Projector( $modes, $languages, $scoped_context, $parser, $context ) )->register_hooks();

$worker_post = get_post( (int) $worker_post_id );
$worker_term = WP_Term::get_instance( (int) $worker_term_id, 'category' );
if ( ! $worker_post instanceof WP_Post || ! $worker_term instanceof WP_Term ) {
	exit( 4 );
}

$projected_term = $projector->project_term( $worker_term, 'category' );
// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON stdout payload for PHPUnit parent process.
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
