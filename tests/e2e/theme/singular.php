<?php
/**
 * Singular template.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

pwmlang_e2e_theme_header();

while ( have_posts() ) {
	the_post();
	?>
	<article data-pwmlang-test-item data-post-id="<?php the_ID(); ?>">
		<h1 data-pwmlang-test-title><?php the_title(); ?></h1>
		<time data-pwmlang-test-published datetime="<?php echo esc_attr( get_the_date( DATE_W3C ) ); ?>"><?php echo esc_html( get_the_date() ); ?></time>
		<div data-pwmlang-test-content><?php the_content(); ?></div>
		<div data-pwmlang-test-meta><?php echo esc_html( (string) get_post_meta( get_the_ID(), 'pwmlang_e2e_linked_value', true ) ); ?></div>
	</article>
	<?php
	if ( comments_open() || get_comments_number() ) {
		comments_template();
	}
}

pwmlang_e2e_theme_footer();
