<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Database;

use wpdb;

final class Term_Language_Reader extends Object_Language_Reader {
	public function __construct( wpdb $wpdb ) {
		parent::__construct( $wpdb, $wpdb->terms, 'term_id' );
	}
}
