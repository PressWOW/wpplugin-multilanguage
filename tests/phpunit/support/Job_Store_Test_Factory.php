<?php
/**
 * Explicit job-store composition for integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Jobs\Job_Store;

final class Job_Store_Test_Factory {

	public static function create( ?wpdb $database = null ): Job_Store {
		if ( null === $database ) {
			global $wpdb;
			$database = $wpdb;
		}

		return new Job_Store( $database );
	}
}
