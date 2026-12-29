<?php
/** @package PressWOW\MultiLanguage */

declare( strict_types=1 );

namespace PressWOW\MultiLanguage\Lifecycle;

use PressWOW\MultiLanguage\Comments\Comment_Language_Lifecycle;
use PressWOW\MultiLanguage\Jobs\Job_Runner;
use PressWOW\MultiLanguage\Languages\Language_Availability;
use PressWOW\MultiLanguage\Languages\Language_Catalog;
use PressWOW\MultiLanguage\Routing\Rewrite_Manager;
use wpdb;

final class Deactivation_Service {

	public function __construct( private wpdb $wpdb, private Language_Catalog $languages, private Language_Availability $availability ) {}

	public function run(): void {
		Job_Runner::deactivate( $this->wpdb );
		wp_unschedule_hook( Comment_Language_Lifecycle::REPAIR_HOOK );
		$codes = array_merge( $this->languages->retired_codes(), ...array_map( $this->availability->storage_codes( ... ), array_keys( $this->languages->all() ) ) );
		Rewrite_Manager::suspend_prefixing( array_values( array_unique( $codes ) ) );
		try {
			flush_rewrite_rules();
		} finally {
			Rewrite_Manager::resume_prefixing();
		}
	}
}
