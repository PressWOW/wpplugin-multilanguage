<?php
/**
 * Attachment deletion integration-test composition.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Database\Schema;
use PressWOW\MultiLanguage\Media\Attachment_Deletion_Protector;
use PressWOW\MultiLanguage\Media\Attachment_Reference_Index;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;

/** Builds the explicit media deletion graph for integration tests. */
final class Attachment_Deletion_Test_Factory {

	public static function create(
		?wpdb $database = null,
		?Attachment_Reference_Index $references = null,
		?Content_Mode_Registry $modes = null
	): Attachment_Deletion_Protector {
		if ( null === $database ) {
			global $wpdb;
			$database = $wpdb;
		}
		$references = $references ?? new Attachment_Reference_Index( $database, new Schema( $database ), $modes );

		return new Attachment_Deletion_Protector( $database, $references, $modes );
	}
}
