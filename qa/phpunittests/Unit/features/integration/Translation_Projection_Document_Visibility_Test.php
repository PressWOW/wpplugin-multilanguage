<?php
/**
 * Document hreflang visibility tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PressWOW\MultiLanguage\Integration\Translation_Visibility_Policy;
use ReflectionClass;
use ReflectionMethod;
use WP_Post;

require_once dirname( __DIR__, 3 ) . '/Support/document-visibility-wordpress.php';

final class Translation_Projection_Document_Visibility_Test extends TestCase {

	public function test_document_visibility_rejects_drafts_and_accepts_published_posts(): void {
		$policy = ( new ReflectionClass( Translation_Visibility_Policy::class ) )->newInstanceWithoutConstructor();
		$method = new ReflectionMethod( Translation_Visibility_Policy::class, 'post_is_document_public' );
		if ( function_exists( 'wp_insert_post' ) ) {
			$post_id = wp_insert_post(
				array(
					'post_title'  => 'Projection visibility',
					'post_status' => 'draft',
				)
			);
			self::assertFalse( $method->invoke( $policy, $post_id ) );
			wp_update_post(
				array(
					'ID'          => $post_id,
					'post_status' => 'publish',
				)
			);
			self::assertTrue( $method->invoke( $policy, $post_id ) );
			wp_delete_post( $post_id, true );
			return;
		}
		$post            = ( new ReflectionClass( WP_Post::class ) )->newInstanceWithoutConstructor();
		$post->ID        = 1;
		$post->post_type = 'post';

		$GLOBALS['pwmlang_document_visibility_post']   = $post;
		$GLOBALS['pwmlang_document_visibility_public'] = true;

		$post->post_status = 'draft';
		self::assertFalse( $method->invoke( $policy, $post->ID ) );

		$post->post_status = 'publish';
		self::assertTrue( $method->invoke( $policy, $post->ID ) );
	}

	protected function tearDown(): void {
		unset(
			$GLOBALS['pwmlang_document_visibility_post'],
			$GLOBALS['pwmlang_document_visibility_public']
		);
		parent::tearDown();
	}
}
