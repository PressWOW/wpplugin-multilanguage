<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Content;

use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;
use PressWOW\MultiLanguage\Translations\Post_Translations;

final class Post_Language_Changer {

	public function __construct( private Post_Translations $translations, private Pending_Remapping_Runner $runner, ?Content_Mode_Registry $access = null ) {
		unset( $access );
	}

	public function change( int $post_id, string $language ): Post_Language_Change_Result {
		return $this->runner->execute_change( $post_id, $language, $this->translations );
	}
}
