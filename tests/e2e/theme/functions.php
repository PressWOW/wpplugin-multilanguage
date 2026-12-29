<?php
/**
 * Deterministic test-theme helpers.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action(
	'after_setup_theme',
	static function (): void {
		add_theme_support( 'title-tag' );
		add_theme_support( 'post-thumbnails' );
		add_theme_support( 'html5', array( 'comment-list', 'comment-form', 'search-form', 'gallery', 'caption', 'style', 'script' ) );
		register_nav_menus(
			array(
				'primary' => 'Primary Menu',
			)
		);
	}
);

$GLOBALS['pwmlang_e2e_init_state'] = array(
	'language' => '',
	'locale'   => '',
);
add_action(
	'init',
	static function (): void {
		$GLOBALS['pwmlang_e2e_init_state'] = array(
			'language' => function_exists( 'pwmlang_get_current_language' ) ? pwmlang_get_current_language() : '',
			'locale'   => determine_locale(),
		);
	},
	10
);

/**
 * Resolve one stable view identifier.
 */
function pwmlang_e2e_theme_view(): string {
	if ( is_404() ) {
		return '404';
	}
	if ( is_front_page() ) {
		return 'front-page';
	}
	if ( is_home() ) {
		return 'posts-home';
	}
	if ( is_search() ) {
		return 'search';
	}
	if ( is_feed() ) {
		return 'feed';
	}
	if ( is_singular() ) {
		return 'singular';
	}
	if ( is_category() || is_tag() || is_tax() ) {
		return 'taxonomy';
	}
	if ( is_post_type_archive() ) {
		return 'post-type-archive';
	}
	if ( is_author() ) {
		return 'author';
	}
	if ( is_date() ) {
		return 'date';
	}

	return 'archive';
}

/**
 * Print the common document opening and routing diagnostics.
 */
function pwmlang_e2e_theme_header(): void {
	$language = function_exists( 'pwmlang_get_current_language' ) ? pwmlang_get_current_language() : '';
	$locale   = determine_locale();
	$object   = get_queried_object_id();
	?>
	<!doctype html>
	<html <?php language_attributes(); ?>>
	<head>
		<meta charset="<?php bloginfo( 'charset' ); ?>">
		<meta name="viewport" content="width=device-width, initial-scale=1">
	<?php wp_head(); ?>
	</head>
	<body <?php body_class(); ?>>
	<?php wp_body_open(); ?>
	<header data-pwmlang-test-header>
		<a data-pwmlang-link-family="home" href="<?php echo esc_url( home_url( '/' ) ); ?>">Home</a>
	<?php $posts_archive_url = get_post_type_archive_link( 'post' ); ?>
		<a data-pwmlang-link-family="posts" href="<?php echo esc_url( is_string( $posts_archive_url ) && '' !== $posts_archive_url ? $posts_archive_url : home_url( '/' ) ); ?>">Posts</a>
		<a data-pwmlang-link-family="feed" href="<?php echo esc_url( get_feed_link() ); ?>">Feed</a>
		<a data-pwmlang-link-family="search" href="<?php echo esc_url( add_query_arg( 's', 'fixture', home_url( '/' ) ) ); ?>">Search</a>
	<?php if ( has_nav_menu( 'primary' ) ) : ?>
			<nav data-pwmlang-test-nav aria-label="Primary">
		<?php
		wp_nav_menu(
			array(
				'theme_location' => 'primary',
				'container'      => false,
				'fallback_cb'    => false,
			)
		);
		?>
			</nav>
		<?php endif; ?>
	</header>
	<main
		data-pwmlang-test-view="<?php echo esc_attr( pwmlang_e2e_theme_view() ); ?>"
		data-pwmlang-object-id="<?php echo esc_attr( (string) $object ); ?>"
		data-pwmlang-language="<?php echo esc_attr( $language ); ?>"
		data-pwmlang-locale="<?php echo esc_attr( $locale ); ?>"
		data-pwmlang-init-language="<?php echo esc_attr( (string) ( $GLOBALS['pwmlang_e2e_init_state']['language'] ?? '' ) ); ?>"
		data-pwmlang-init-locale="<?php echo esc_attr( (string) ( $GLOBALS['pwmlang_e2e_init_state']['locale'] ?? '' ) ); ?>"
		data-pwmlang-date="<?php echo esc_attr( wp_date( 'Y-m-d' ) ); ?>"
	>
	<?php
}

/**
 * Print the common document closing.
 */
function pwmlang_e2e_theme_footer(): void {
	?>
	</main>
	<?php wp_footer(); ?>
	</body>
	</html>
	<?php
}
