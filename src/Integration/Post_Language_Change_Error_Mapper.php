<?php
/**
 * WordPress transport mapping for post-language command failures.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Integration;

use PressWOW\MultiLanguage\Content\Post_Language_Change_Exception;
use Throwable;
use WP_Error;

final class Post_Language_Change_Error_Mapper {

	public static function map( Throwable $error ): WP_Error {
		$reason = $error instanceof Post_Language_Change_Exception ? $error->reason() : Post_Language_Change_Exception::FAILED;
		if ( Post_Language_Change_Exception::REMAPPING_PENDING === $reason ) {
			$result = $error instanceof Post_Language_Change_Exception ? $error->result() : null;

			return new WP_Error(
				'pwmlang_language_remapping_pending',
				__( 'The previous language change still has dependent work to retry.', 'presswow-multilanguage' ),
				array(
					'status'            => 409,
					'current_language'  => null === $result ? '' : $result->new_language(),
					'remapping_pending' => true,
				)
			);
		}

		[ $code, $message, $status ] = match ( $reason ) {
			Post_Language_Change_Exception::INVALID_POST => array( 'pwmlang_invalid_post', __( 'The post is unavailable for a language change.', 'presswow-multilanguage' ), 400 ),
			Post_Language_Change_Exception::POST_TYPE_DISABLED => array( 'pwmlang_post_type_disabled', __( 'This post type is not enabled for language changes.', 'presswow-multilanguage' ), 400 ),
			Post_Language_Change_Exception::FORBIDDEN => array( 'pwmlang_forbidden', __( 'You are not allowed to edit every affected post.', 'presswow-multilanguage' ), 403 ),
			Post_Language_Change_Exception::INVALID_LANGUAGE => array( 'pwmlang_invalid_language', __( 'The requested language is unavailable.', 'presswow-multilanguage' ), 400 ),
			Post_Language_Change_Exception::NO_PENDING_REMAPPING => array( 'pwmlang_no_pending_remapping', __( 'This post has no pending language remapping.', 'presswow-multilanguage' ), 409 ),
			Post_Language_Change_Exception::CONFLICT => array( 'pwmlang_language_conflict', __( 'The post language conflicts with its translation group.', 'presswow-multilanguage' ), 409 ),
			default => array( 'pwmlang_language_change_failed', __( 'The post language could not be changed.', 'presswow-multilanguage' ), 500 ),
		};

		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
