<?php
/**
 * Explicit job-runtime composition for integration tests.
 *
 * @package PressWOW\MultiLanguage\Tests
 */

declare( strict_types=1 );

use PressWOW\MultiLanguage\Content\Pending_Remapping_Migrator;
use PressWOW\MultiLanguage\Context\Language_Context;
use PressWOW\MultiLanguage\Context\Scoped_Context;
use PressWOW\MultiLanguage\Jobs\Attachment_Backfill_Handler;
use PressWOW\MultiLanguage\Jobs\Job_Controller;
use PressWOW\MultiLanguage\Jobs\Job_Runner;
use PressWOW\MultiLanguage\Jobs\Job_Store;
use PressWOW\MultiLanguage\Jobs\Language_Code_Change_Handler;
use PressWOW\MultiLanguage\Jobs\Language_Delete_Handler;
use PressWOW\MultiLanguage\Jobs\New_Language_Attachment_Scheduler;
use PressWOW\MultiLanguage\Languages\Language_Settings_Updater;
use PressWOW\MultiLanguage\Languages\Language_Validator;
use PressWOW\MultiLanguage\Languages\Flag_Registry;
use PressWOW\MultiLanguage\Media\Attachment_Translator;
use PressWOW\MultiLanguage\Menus\Nav_Menu_Locations;
use PressWOW\MultiLanguage\Options\Option_Value_Repository;
use PressWOW\MultiLanguage\Modes\Content_Mode_Registry;

final class Job_Test_Runtime {

	public function __construct(
		public readonly Job_Controller $controller,
		public readonly Job_Runner $runner,
		public readonly New_Language_Attachment_Scheduler $scheduler
	) {}
}

final class Job_Runtime_Factory {

	public static function create(
		Test_Language_Runtime $languages,
		Job_Store $jobs,
		?Content_Mode_Registry $modes = null,
		?Attachment_Translator $attachments = null,
		?Job_Runner $runner = null
	): Job_Test_Runtime {
		global $wpdb;

		$modes  ??= Test_Service_Factory::modes();
		$runner ??= new Job_Runner( $jobs, Test_Service_Factory::database() );
		$options = Explicit_Dependency_Test_Factory::option_values(
			database: $wpdb,
			languages: $languages->availability
		);
		$pending   = new Pending_Remapping_Migrator( $wpdb );
		$nav_menus = new Nav_Menu_Locations( $languages->catalog, new Scoped_Context( new Language_Context( null, false, 'default' ) ) );
		$runner->register_handler(
			'language-code-change',
			new Language_Code_Change_Handler( $languages->mutations, $jobs, $options, $wpdb, $pending, $nav_menus )
		);
		$runner->register_handler(
			'language-delete',
			new Language_Delete_Handler(
				$languages->mutations,
				$jobs,
				$options,
				$wpdb,
				$pending,
				$nav_menus
			)
		);
		if ( null !== $attachments ) {
			$backfill = Explicit_Dependency_Test_Factory::attachment_backfill( $modes, $languages->catalog, $attachments, $jobs, $wpdb );
			$runner->register_handler( 'new-language-attachment', $backfill );
		}
		$scheduler = new New_Language_Attachment_Scheduler(
			$modes,
			$languages->catalog,
			$languages->availability,
			$jobs,
			$runner
		);

		return new Job_Test_Runtime(
			new Job_Controller(
				$languages->commands,
				$languages->mutations,
				new Language_Settings_Updater( new Language_Validator( new Flag_Registry() ) ),
				$jobs,
				$runner,
				$scheduler,
				$wpdb
			),
			$runner,
			$scheduler
		);
	}
}
