<?php
/**
 * Frontend translation URL token replacement buffer.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Routing;

use Closure;
use PressWOW\MultiLanguage\Contracts\Hookable;
use PressWOW\MultiLanguage\Integration\Public_API;
use WP_Post;

/** Resolves translation URL tokens after frontend markup has rendered. */
final class Translation_URL_Token_Buffer implements Hookable {

	/** @var Closure(string, int): string */
	private Closure $resolve_url;

	/** @param Public_API|Closure(string, int): string $resolver */
	public function __construct( Public_API|Closure $resolver ) {
		$this->resolve_url = $resolver instanceof Public_API ? fn( string $language, int $post_id ): string => $this->resolve_from_api( $resolver, $language, $post_id ) : $resolver;
	}

	public function register_hooks(): void {
		add_action( 'template_redirect', array( $this, 'start' ), 10 );
	}

	public function start(): void {
		if ( ! is_feed() && ! is_embed() && ! is_robots() && ! wp_is_json_request() && ( ! function_exists( 'get_query_var' ) || '' === (string) get_query_var( 'sitemap', '' ) ) ) {
			ob_start( array( $this, 'replace' ) );
		}
	}

	public function replace( string $html ): string {
		if ( false === stripos( $html, '//translation-url-' ) ) {
			return $html;
		}
		$post_id  = is_singular() ? (int) get_queried_object_id() : 0;
		$resolved = array();
		return (string) preg_replace_callback(
			'#(?:https?:)?//translation-url-([a-z0-9_-]+)#i',
			function ( array $matches ) use ( $post_id, &$resolved ): string {
				$language = sanitize_key( $matches[1] );
				if ( ! array_key_exists( $language, $resolved ) ) {
					$url                   = ( $this->resolve_url )( $language, $post_id );
					$resolved[ $language ] = '' === $url ? '' : esc_url( $url );
				}
				return '' === $resolved[ $language ] ? $matches[0] : $resolved[ $language ];
			},
			$html
		);
	}

	private function resolve_from_api( Public_API $api, string $language, int $post_id ): string {
		$language = sanitize_key( $language );
		$record   = $api->language( $language );
		if ( null === $record || empty( $record['active'] ) ) {
			return '';
		}
		$home = $api->language_home_url( $language );
		$post = 0 < $post_id ? get_post( $post_id ) : null;
		if ( ! $post instanceof WP_Post ) {
			return $home;
		}
		$mode = $api->post_type_mode( $post->post_type );
		$url  = '';
		if ( 'linked' === $mode ) {
			$tid         = $api->post_translations( $post_id )[ $language ] ?? 0;
			$translation = 0 < $tid ? get_post( $tid ) : null;
			$url         = ( $translation instanceof WP_Post && is_post_publicly_viewable( $translation ) ) ? $api->exact_post_url( $tid ) : '';
		} elseif ( 'integrated' === $mode && is_post_publicly_viewable( $post ) ) {
			$resolved = $api->with_language( $language, static fn(): string => $api->exact_post_url( $post_id ) );
			$url      = is_string( $resolved ) ? $resolved : '';
		}
		return '' === $url ? $home : $url;
	}
}
