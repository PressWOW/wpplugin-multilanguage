<?php
/**
 * Plugin deactivation lifecycle.
 *
 * @package PressWOW\MultiLanguage
 */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Lifecycle;

use PressWOW\MultiLanguage\Comments\Comment_Language_Lifecycle;
use PressWOW\MultiLanguage\Jobs\Job_Runner;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Routing\Rewrite_Manager;
use wpdb;

/** Clears ephemeral execution state and persists a safe deactivated ruleset. */
final class Deactivation_Service {

	public function __construct(
		private wpdb $wpdb,
		private Language_Catalog $languages,
		private Language_Availability $availability
	) {}

	public function run(): void {
		Job_Runner::deactivate( $this->wpdb );
		wp_unschedule_hook( Comment_Language_Lifecycle::REPAIR_HOOK );
		Rewrite_Manager::suspend_prefixing( $this->storage_codes() );

		try {
			flush_rewrite_rules();
		} finally {
			Rewrite_Manager::resume_prefixing();
		}
	}

	/** @return array<int,string> */
	private function storage_codes(): array {
		$codes = array();
		foreach ( array_keys( $this->languages->all() ) as $code ) {
			$codes = array_merge( $codes, $this->availability->storage_codes( $code ) );
		}

		return array_values( array_unique( array_merge( $codes, $this->languages->retired_codes() ) ) );
	}
}
