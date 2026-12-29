<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Database;

use wpdb;

final class Comment_Language_Reader extends Object_Language_Reader {
	public function __construct( wpdb $wpdb ) {
		parent::__construct( $wpdb, $wpdb->comments, 'comment_ID' );
	}
}
