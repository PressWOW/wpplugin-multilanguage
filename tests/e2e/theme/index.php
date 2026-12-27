<?php
/**
 * Fallback and collection template.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

pwmlang_e2e_theme_header();

if ( is_404() ) {
	?>
	<h1 data-pwmlang-test-title>Not Found</h1>
	<?php
} elseif ( have_posts() ) {
	?>
	<h1 data-pwmlang-test-title><?php echo esc_html( wp_get_document_title() ); ?></h1>
	<div data-pwmlang-test-collection>
	<?php
	while ( have_posts() ) {
		the_post();
		?>
		<article data-pwmlang-test-item data-post-id="<?php the_ID(); ?>">
			<h2><a href="<?php the_permalink(); ?>"><?php the_title(); ?></a></h2>
			<div data-pwmlang-test-content><?php the_excerpt(); ?></div>
		</article>
		<?php
	}
	?>
	</div>
	<?php the_posts_pagination(); ?>
	<?php
} else {
	?>
	<h1 data-pwmlang-test-title><?php echo esc_html( wp_get_document_title() ); ?></h1>
	<p data-pwmlang-test-empty>No content.</p>
	<?php
}

pwmlang_e2e_theme_footer();
