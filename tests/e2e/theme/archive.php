<?php
/**
 * Archive template.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

pwmlang_e2e_theme_header();
?>
<h1 data-pwmlang-test-title><?php the_archive_title(); ?></h1>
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
pwmlang_e2e_theme_footer();
